<?php
declare(strict_types=1);

require_once __DIR__ . '/overtime_helpers.php';

function staff_hire_date(?string $value): ?DateTimeImmutable
{
    $value = trim((string)$value);
    if (preg_match('/^(\d{4})-(\d{2})-(\d{2})(?:$|[T ])/D', $value, $match)
        || preg_match('/^(\d{4})(\d{2})(\d{2})$/D', $value, $match)) {
        [, $year, $month, $day] = array_map('intval', $match);
    } elseif (preg_match('~^(\d{1,2})/(\d{1,2})/(\d{4})$~D', $value, $match)) {
        [, $day, $month, $year] = array_map('intval', $match);
    } else {
        return null;
    }
    return checkdate($month, $day, $year)
        ? new DateTimeImmutable(sprintf('%04d-%02d-%02d', $year, $month, $day))
        : null;
}

function active_staff(PDO $pdo, bool $birthdays = false): PDOStatement
{
    [, $name] = overtime_employee_columns(true);
    $birth = $birthdays ? 'SUBSTRING(LTRIM(RTRIM(CONVERT(nvarchar(64), e.[RFC]))), 5, 6) AS nacimiento_rfc,' : '';
    return $pdo->query("SELECT $name AS empleado, d.departamento, $birth
            CONVERT(nvarchar(64), e.[fecha_ingreso_t], 126) AS ingreso
        FROM dbo.cat_empleados AS e
        LEFT JOIN dbo.cat_departamentos AS d ON d.id_departamento = e.id_departamento
        WHERE e.estatus = 'A'
        ORDER BY empleado, d.departamento");
}
