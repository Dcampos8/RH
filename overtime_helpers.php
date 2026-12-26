<?php
declare(strict_types=1);

function overtime_signatures(PDO $pdo): array
{
    $defaults = [
        'rh' => ["RECURSOS HUMANOS\nLIC. JAIME CASTAÑEDA", ''],
        'mantenimiento' => ["JEFE DE TALLER\nMARTÍN CALZADA", "GTE. MANTTO.\nING. RICARDO MENDOZA"],
        'neumaticos' => ['NÉSTOR LOSOYA', ''],
    ];
    $ready = (bool)$pdo->query("SELECT OBJECT_ID(N'H_EXTRAS.dbo.rh_overtime_signatures', N'U')")->fetchColumn();
    if ($ready) {
        foreach ($pdo->query('SELECT area, first_signature, second_signature FROM H_EXTRAS.dbo.rh_overtime_signatures') as $row) {
            $defaults[$row['area']] = [$row['first_signature'], $row['second_signature']];
        }
    }
    return [$defaults, $ready];
}

function overtime_departments(): array
{
    return db_admp24()->query('SELECT id_departamento, departamento FROM dbo.cat_departamentos ORDER BY departamento')
        ->fetchAll(PDO::FETCH_KEY_PAIR);
}

function overtime_employee_columns(bool $qualified = false): array
{
    $configPath = __DIR__ . '/config.php';
    $config = require is_file($configPath) ? $configPath : __DIR__ . '/config.example.php';
    $nameColumns = $config['overtime_employee_name_columns'] ?? ['nombre'];
    if (!is_array($nameColumns) || !$nameColumns) {
        throw new RuntimeException('Configura al menos una columna para el nombre del empleado.');
    }
    $columns = [];
    foreach ([$config['overtime_employee_id_column'] ?? 'id_empleado', ...$nameColumns] as $column) {
        if (!is_string($column) || !preg_match('/^[a-zA-Z_][a-zA-Z_0-9]*$/D', $column)) {
            throw new RuntimeException('Configuración de columnas de empleados inválida.');
        }
        $columns[] = ($qualified ? 'e.' : '') . '[' . $column . ']';
    }
    $id = array_shift($columns);
    $parts = array_map(static fn(string $column): string => "COALESCE(NULLIF(LTRIM(RTRIM($column)), '') + N' ', N'')", $columns);
    $name = 'LTRIM(RTRIM(' . implode(' + ', $parts) . '))';
    return [$id, $name];
}

function overtime_exceptions_ready(PDO $pdo): bool
{
    return (bool)$pdo->query("SELECT OBJECT_ID(N'dbo.rh_overtime_employee_exceptions', N'U')")->fetchColumn();
}

function overtime_exception_ids(PDO $pdo, int $userId): array
{
    $stmt = $pdo->prepare('SELECT employee_id FROM dbo.rh_overtime_employee_exceptions WHERE user_id = ?');
    $stmt->execute([$userId]);
    return array_map('intval', $stmt->fetchAll(PDO::FETCH_COLUMN));
}

function overtime_employees(int $departmentId, array $exceptions = []): array
{
    [$id, $name] = overtime_employee_columns();
    $extra = $exceptions ? ' OR ' . $id . ' IN (' . implode(', ', array_fill(0, count($exceptions), '?')) . ')' : '';
    $stmt = db_admp24()->prepare(
        "SELECT $id, $name FROM dbo.cat_empleados WHERE estatus = 'A' AND (id_departamento = ?$extra) ORDER BY 2, 1"
    );
    $stmt->execute([$departmentId, ...$exceptions]);
    return $stmt->fetchAll(PDO::FETCH_KEY_PAIR);
}

function overtime_report_employee_ids(PDO $catalog, array $rows): array
{
    $normalize = static fn(string $value): string =>
        mb_strtoupper(preg_replace('/\s+/u', ' ', trim($value)) ?? trim($value), 'UTF-8');
    [$id, $name] = overtime_employee_columns(true);
    $stmt = $catalog->query("SELECT $id AS employee_id, $name AS employee_name,
        e.id_departamento, d.departamento
        FROM dbo.cat_empleados e
        LEFT JOIN dbo.cat_departamentos d ON d.id_departamento = e.id_departamento
        WHERE e.estatus = 'A'");
    $names = $byDepartment = [];
    while ($employee = $stmt->fetch(PDO::FETCH_ASSOC)) {
        $name = $normalize((string)$employee['employee_name']);
        if ($name === '' || $employee['employee_id'] === null) continue;
        $employeeId = $employee['employee_id'];
        $names[$name][$employeeId] = $employeeId;
        $byDepartment[$name]['id:' . $employee['id_departamento']][$employeeId] = $employeeId;
        $byDepartment[$name]['area:' . $normalize((string)$employee['departamento'])][$employeeId] = $employeeId;
    }
    foreach ($rows as &$row) {
        $name = $normalize((string)$row['nombre_empleado']);
        $matches = $names[$name] ?? [];
        if (count($matches) > 1) {
            $department = isset($row['rh_department_id']) ? 'id:' . $row['rh_department_id'] : 'area:' . $normalize((string)$row['area']);
            $matches = $byDepartment[$name][$department] ?? [];
        }
        $row['report_employee_id'] = count($matches) === 1 ? reset($matches) : null;
    }
    unset($row);
    return $rows;
}

function overtime_date(string $input): DateTimeImmutable
{
    $date = DateTimeImmutable::createFromFormat('!Y-m-d', $input);
    if (!$date || $date->format('Y-m-d') !== $input) {
        throw new InvalidArgumentException('Selecciona una fecha válida.');
    }
    return $date;
}

function overtime_weekdays(): array
{
    return [1 => 'Lunes', 'Martes', 'Miércoles', 'Jueves', 'Viernes', 'Sábado', 'Domingo'];
}

function overtime_week_start(DateTimeImmutable $date, int $weekday): DateTimeImmutable
{
    $offset = ((int)$date->format('N') - $weekday + 7) % 7;
    return $date->modify('-' . $offset . ' days');
}

function overtime_department_rules(PDO $pdo, ?int $departmentId = null, bool $lock = false): array
{
    $hint = $lock ? ' WITH (UPDLOCK, HOLDLOCK)' : '';
    $where = $departmentId === null ? '' : ' WHERE department_id = ?';
    $stmt = $pdo->prepare('SELECT department_id, CONVERT(char(10), starts_on, 23) AS starts_on, start_weekday, weeks_enabled, updated_by, updated_at
        FROM H_EXTRAS.dbo.rh_overtime_department_windows' . $hint . $where . ' ORDER BY starts_on DESC, department_id');
    $stmt->execute($departmentId === null ? [] : [$departmentId]);
    return $stmt->fetchAll(PDO::FETCH_ASSOC);
}

function overtime_department_rule(array $rules, int $departmentId, DateTimeImmutable $date): array
{
    foreach ($rules as $rule) {
        if ((int)$rule['department_id'] === $departmentId && $rule['starts_on'] <= $date->format('Y-m-d')) {
            return [(int)$rule['start_weekday'], (int)$rule['weeks_enabled']];
        }
    }
    // ADMP24: 5 = Mantenimiento. Los demás departamentos inician el lunes.
    return [$departmentId === 5 ? 4 : 1, null];
}

function overtime_window(PDO $pdo, DateTimeImmutable $today, int $departmentId, bool $lock = false): array
{
    [$weekday, $weeks] = overtime_department_rule(overtime_department_rules($pdo, $departmentId, $lock), $departmentId, $today);
    if ($weeks === null) {
        $hint = $lock ? ' WITH (UPDLOCK, HOLDLOCK)' : '';
        $stmt = $pdo->prepare('SELECT TOP (1) weeks_enabled FROM H_EXTRAS.dbo.rh_overtime_windows'
            . $hint . ' WHERE starts_on <= ? ORDER BY starts_on DESC');
        $stmt->execute([$today->format('Y-m-d')]);
        $weeks = (int)($stmt->fetchColumn() ?: 1);
        $stmt->closeCursor();
    }
    $start = overtime_week_start($today, $weekday);
    return [
        $start->modify('-' . ($weeks - 1) . ' weeks')->format('Y-m-d'),
        $start->modify('+6 days')->format('Y-m-d'),
    ];
}
