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
        WHERE e.estatus = 'A' ORDER BY nombre, e.id_empleado")->fetchAll(PDO::FETCH_UNIQUE | PDO::FETCH_ASSOC);
}
