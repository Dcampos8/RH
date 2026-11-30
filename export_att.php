<?php
declare(strict_types=1);
require_once __DIR__ . '/auth.php';
require_once __DIR__ . '/attendance_report.php';
require_permission('report_view');

$today = (new DateTimeImmutable('today'))->format('Y-m-d');
$from = (string)($_GET['desde'] ?? $today);
$to = (string)($_GET['hasta'] ?? $today);
$filters = [
    'estado' => (string)($_GET['estado'] ?? 'todos'),
    'empleado' => (string)($_GET['empleado'] ?? ''),
    'departamento' => (string)($_GET['departamento'] ?? ''),
];

$raw = ($_GET['modo'] ?? '') === 'marcas';

try {
    if (!extension_loaded('pdo_sqlsrv')) {
        throw new RuntimeException('Falta habilitar la extensión PDO_SQLSRV de PHP.');
    }
    if ($raw) {
        $start = DateTimeImmutable::createFromFormat('!Y-m-d', $from);
        $end = DateTimeImmutable::createFromFormat('!Y-m-d', $to);
        if (!$start || !$end || $start->format('Y-m-d') !== $from || $end->format('Y-m-d') !== $to || $end < $start) {
            throw new InvalidArgumentException('Selecciona un rango de fechas válido.');
        }
        $marks = db()->prepare('SELECT p.id, CONVERT(varchar(30), p.punch_time, 121) AS marca,
            e.emp_pin, e.emp_firstname, e.emp_lastname, d.dept_name, p.punch_type, p.workstate, p.workcode,
            p.terminal_id, t.terminal_name
            FROM dbo.att_punches p
            LEFT JOIN dbo.hr_employee e ON e.id = p.emp_id
            LEFT JOIN dbo.hr_department d ON d.id = e.emp_dept
            LEFT JOIN dbo.att_terminal t ON t.id = p.terminal_id
            WHERE p.punch_time >= ? AND p.punch_time < ?
            ORDER BY p.punch_time, p.id');
        $marks->execute([$from, $end->modify('+1 day')->format('Y-m-d')]);
    } else {
        $report = build_attendance_report(db(), $from, $to, $filters);
    }
} catch (Throwable $exception) {
    http_response_code($exception instanceof InvalidArgumentException ? 400 : 500);
    header('Content-Type: text/plain; charset=utf-8');
    echo $exception instanceof InvalidArgumentException || $exception instanceof RuntimeException
        ? $exception->getMessage() : 'No se pudo consultar CHECADOR. Revisa la conexión y los permisos de SQL.';
    exit;
}

// Evita que Excel interprete textos como fórmulas (=, +, -, @).
$cell = static function (mixed $value): string {
    $value = (string)($value ?? '');
    return preg_match('/^[=+\-@\t\r]/', $value) ? "'" . $value : $value;
};

$statusSuffix = $filters['estado'] !== 'todos' ? '_' . preg_replace('/[^a-z_]/', '', $filters['estado']) : '';
$filename = sprintf('checador_%s_a_%s%s.csv', $from, $to, $statusSuffix);

if ($raw) {
    $filename = sprintf('checadas_originales_%s_a_%s.csv', $from, $to);
}

header('Content-Type: text/csv; charset=utf-8');
header('Content-Disposition: attachment; filename="' . $filename . '"');
header('Cache-Control: no-store');

$out = fopen('php://output', 'wb');
fwrite($out, "\xEF\xBB\xBF"); // BOM para que Excel respete acentos
if ($raw) {
    fputcsv($out, ['Folio', 'Fecha y hora original', 'PIN', 'Nombre', 'Apellidos', 'Departamento',
        'Tipo de marca', 'Estado del reloj', 'Código del reloj', 'ID terminal', 'Terminal'], ',', '"', '');
    while ($mark = $marks->fetch(PDO::FETCH_NUM)) {
        fputcsv($out, array_map($cell, $mark), ',', '"', '');
    }
    fclose($out);
    exit;
}

fputcsv($out, [
    'Fecha', 'Empleado', 'PIN', 'Departamento', 'Horario', 'Entrada',
    'Salida comida', 'Regreso comida', 'Duración comida', 'Salida',
    'Entrada extra', 'Salida extra', 'Tiempo extra', 'Checadas',
    'Estado', 'Min. tarde', 'Descuento', 'Detalle de checadas',
], ',', '"', '');

foreach ($report['rows'] as $row) {
    fputcsv($out, [
        $row['fecha'],
        $cell($row['empleado']),
        $cell($row['pin']),
        $cell($row['departamento']),
        $cell($row['horario']),
        $row['entrada'],
        $row['salida_comida'],
        $row['regreso_comida'],
        $row['comida'],
        $row['salida'],
        $row['entrada_extra'],
        $row['salida_extra'],
        $row['tiempo_extra'],
        $row['cantidad'],
        $row['estado'],
        $row['minutos'] ?? '',
        number_format((float)$row['descuento'], 2, '.', ''),
        implode(' | ', $row['detalle_marcas']),
    ], ',', '"', '');
}
fclose($out);
