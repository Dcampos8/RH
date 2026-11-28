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

try {
    if (!extension_loaded('pdo_sqlsrv')) {
        throw new RuntimeException('Falta habilitar la extensión PDO_SQLSRV de PHP.');
    }
    $report = build_attendance_report(db(), $from, $to, $filters);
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

header('Content-Type: text/csv; charset=utf-8');
header('Content-Disposition: attachment; filename="' . $filename . '"');
header('Cache-Control: no-store');

$out = fopen('php://output', 'wb');
fwrite($out, "\xEF\xBB\xBF"); // BOM para que Excel respete acentos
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
