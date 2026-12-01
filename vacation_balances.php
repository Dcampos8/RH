<?php
declare(strict_types=1);

function vacation_date(mixed $value): ?DateTimeImmutable
{
    if (!is_string($value) || !preg_match('/^\d{4}-\d{2}-\d{2}$/D', $value)) return null;
    $date = DateTimeImmutable::createFromFormat('!Y-m-d', $value);
    return $date && $date->format('Y-m-d') === $value && (int)$date->format('Y') >= 1900
        && (int)$date->format('Y') <= 9998 ? $date : null;
}

function vacation_integer(mixed $value, int $min, int $max): int
{
    $number = filter_var($value, FILTER_VALIDATE_INT, ['options' => ['min_range' => $min, 'max_range' => $max]]);
    if ($number === false) throw new InvalidArgumentException('Revisa los números del formulario o archivo.');
    return $number;
}

function vacation_employees(): array
{
    return db_admp24()->query("SELECT e.id_empleado, LTRIM(RTRIM(e.nombre)) AS nombre, d.departamento
        FROM dbo.cat_empleados e LEFT JOIN dbo.cat_departamentos d ON d.id_departamento = e.id_departamento
        ORDER BY nombre, e.id_empleado")->fetchAll(PDO::FETCH_UNIQUE | PDO::FETCH_ASSOC);
}

function vacation_import(PDO $pdo, array $employees, array $file, int $actor): void
{
    $path = $file['tmp_name'] ?? '';
    if (($file['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK || !is_uploaded_file($path)
        || filesize($path) > 2 * 1024 * 1024) {
        throw new InvalidArgumentException('Selecciona un CSV de hasta 2 MB.');
    }
    $stream = fopen($path, 'rb');
    if (!$stream) throw new InvalidArgumentException('No se pudo abrir el CSV.');
    try {
        $header = ltrim((string)fgets($stream), "\xEF\xBB\xBF");
        $delimiter = str_contains($header, ';') ? ';' : ',';
        $expected = ['id_empleado','periodo','fecha_corte','correspondientes','gozados','pagados','pendientes'];
        if (array_map('trim', str_getcsv(trim($header), $delimiter, '"', '')) !== $expected) {
            throw new InvalidArgumentException('El CSV debe usar los encabezados de la plantilla.');
        }
        $insert = $pdo->prepare('INSERT INTO dbo.rh_vacation_opening
            (employee_id, period, cutoff, entitled, enjoyed, paid, remaining, created_by)
            SELECT ?, ?, ?, ?, ?, ?, ?, ?
            WHERE NOT EXISTS (SELECT 1 FROM dbo.rh_vacation_opening WITH (UPDLOCK,HOLDLOCK) WHERE employee_id = ? AND period = ?)');
        $count = 0;
        for ($line = 2; ($row = fgetcsv($stream, 0, $delimiter, '"', '')) !== false; ++$line) {
            if ($row === [null]) continue;
            if (count($row) !== 7) throw new InvalidArgumentException("Columnas incorrectas en la fila $line.");
            [$id, $period, $cutoff, $entitled, $enjoyed, $paid, $remaining] = array_map('trim', $row);
            $id = vacation_integer($id, 1, 2147483647);
            $period = vacation_integer($period, 1900, 9998);
            if (!isset($employees[$id]) || !vacation_date($cutoff)) {
                throw new InvalidArgumentException("Empleado o fecha de corte inválidos en la fila $line.");
            }
            $days = array_map(static fn($value) => vacation_integer($value, 0, 100000), [$entitled,$enjoyed,$paid,$remaining]);
            $insert->execute([$id,$period,$cutoff,...$days,$actor,$id,$period]);
            if ($insert->rowCount() !== 1) throw new InvalidArgumentException("El empleado y periodo de la fila $line ya tienen un saldo cargado.");
            ++$count;
        }
        if ($count === 0) throw new InvalidArgumentException('El CSV no contiene saldos.');
    } finally {
        fclose($stream);
    }
}

function vacation_move(PDO $pdo, string $action, int $actor, array $employees): void
{
    if (in_array($action, ['gozar','cancelar'], true)) {
        $id = vacation_integer($_POST['id'] ?? null, 1, 2147483647);
        $stmt = $pdo->prepare("UPDATE dbo.rh_vacation_movements SET status = ?, updated_by = ?, updated_at = SYSUTCDATETIME()
            WHERE id = ? AND status = 'programada' AND (? = 'cancelada' OR ends_on <= ?)");
        $status = $action === 'gozar' ? 'gozada' : 'cancelada';
        $stmt->execute([$status,$actor,$id,$status,date('Y-m-d')]);
        if ($stmt->rowCount() !== 1) throw new InvalidArgumentException('El movimiento cambió de estado o su periodo aún no termina.');
        return;
    }
    if (!in_array($action, ['programada','pagada','gozada'], true)) throw new InvalidArgumentException('Selecciona una acción válida.');
    $id = vacation_integer($_POST['employee_id'] ?? null, 1, 2147483647);
    $period = vacation_integer($_POST['period'] ?? null, 1900, 9998);
    $days = vacation_integer($_POST['days'] ?? null, 1, 366);
    $start = vacation_date($_POST['desde'] ?? null);
    $end = vacation_date($_POST['hasta'] ?? null);
    if (!isset($employees[$id]) || !$start || !$end || $start > $end || ($action !== 'pagada' && $days > $start->diff($end)->days + 1)
        || ($action !== 'programada' && $end > new DateTimeImmutable('today'))) {
        throw new InvalidArgumentException('Revisa el empleado, las fechas y los días del movimiento.');
    }
    $stmt = $pdo->prepare('SELECT remaining, CONVERT(char(10), cutoff, 23) AS cutoff FROM dbo.rh_vacation_opening
        WITH (UPDLOCK,HOLDLOCK) WHERE employee_id = ? AND period = ?');
    $stmt->execute([$id,$period]);
    $balance = $stmt->fetch(PDO::FETCH_ASSOC);
    $stmt->closeCursor();
    $from = $start->format('Y-m-d');
    $to = $end->format('Y-m-d');
    if (!$balance || $from <= $balance['cutoff']) throw new InvalidArgumentException('Carga el saldo y elige fechas posteriores a su corte.');
    $stmt = $pdo->prepare("SELECT COALESCE(SUM(days),0) FROM dbo.rh_vacation_movements WHERE employee_id = ? AND period = ? AND status <> 'cancelada'");
    $stmt->execute([$id,$period]);
    $used = (int)$stmt->fetchColumn();
    $stmt->closeCursor();
    if ($days > (int)$balance['remaining'] - $used) throw new InvalidArgumentException('El movimiento supera el saldo disponible.');
    if ($action !== 'pagada') {
        $stmt = $pdo->prepare("SELECT TOP (1) id FROM dbo.rh_vacation_movements WITH (UPDLOCK,HOLDLOCK)
            WHERE employee_id = ? AND status IN ('programada','gozada') AND starts_on <= ? AND ends_on >= ?");
        $stmt->execute([$id,$to,$from]);
        if ($stmt->fetchColumn() !== false) throw new InvalidArgumentException('Ya hay vacaciones registradas en esas fechas. Si fueron programadas, márcalas como gozadas.');
        $stmt->closeCursor();
    }
    $pdo->prepare('INSERT INTO dbo.rh_vacation_movements (employee_id, period, starts_on, ends_on, days, status, created_by)
        VALUES (?, ?, ?, ?, ?, ?, ?)')->execute([$id,$period,$from,$to,$days,$action,$actor]);
}
