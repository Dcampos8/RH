<?php
declare(strict_types=1);
// Los avisos de PHP deben ir al registro del servidor, nunca al binario XLSX.
$isExcel = in_array($_GET['modo'] ?? '', ['excel', 'retardos', 'incidencias'], true);
if ($isExcel) {
    ini_set('display_errors', '0');
    ini_set('log_errors', '1');
}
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

$mode = $_GET['modo'] ?? '';
$raw = in_array($mode, ['marcas', 'ver'], true);
$headings = ['Folio', 'Fecha y hora original', 'PIN', 'Nombre', 'Apellidos', 'Departamento',
    'Tipo de marca', 'Estado del reloj', 'Código del reloj', 'ID terminal', 'Terminal'];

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
        $archive = (bool)db()->query("SELECT OBJECT_ID('dbo.rh_punch_history','U')")->fetchColumn();
        if ($archive) {
            array_push($headings, 'Datos del empleado', 'Archivada en UTC');
            $marks = db()->prepare("SELECT id,CONVERT(varchar(33),punch_time,126),
                emp_pin,emp_firstname,emp_lastname,dept_name,punch_type,workstate,workcode,
                terminal_id,terminal_name,CASE WHEN imported=1 THEN N'Carga inicial' ELSE N'Al registrar en SQL' END,
                CONVERT(varchar(33),archived_utc,126)
                FROM dbo.rh_punch_history h WHERE EXISTS (SELECT 1 FROM dbo.hr_employee e WHERE e.id=h.emp_id AND e.emp_active=1) AND punch_time >= ? AND punch_time < ?
                ORDER BY punch_time,id");
        } else {
            $marks = db()->prepare('SELECT p.id, CONVERT(varchar(30), p.punch_time, 121) AS marca,
            e.emp_pin, e.emp_firstname, e.emp_lastname, d.dept_name, p.punch_type, p.workstate, p.workcode,
            p.terminal_id, t.terminal_name
            FROM dbo.att_punches p
            JOIN dbo.hr_employee e ON e.id = p.emp_id AND e.emp_active=1
            LEFT JOIN dbo.hr_department d ON d.id = e.emp_dept
            LEFT JOIN dbo.att_terminal t ON t.id = p.terminal_id
            WHERE p.punch_time >= ? AND p.punch_time < ?
            ORDER BY p.punch_time, p.id');
        }
        $marks->execute([$from, $end->modify('+1 day')->format('Y-m-d')]);
    } else {
        if ($mode === 'retardos') {
            $filters['estado'] = 'retardo';
        }
        $report = build_attendance_report(db(), $from, $to, $filters);
        if ($isExcel) {
            require_once __DIR__ . '/staff_xlsx.php';
            if ($mode === 'incidencias') {
                $columns = ['Fecha', 'Hora', 'PIN', 'Empleado', 'Jornada', 'Estatus', 'Minutos', 'Descuento ($3/min)'];
                $days = [];
                foreach ($report['rows'] as $row) {
                    $date = new DateTimeImmutable($row['fecha']);
                    $sheet = $date->format('d_m_Y');
                    $days[$sheet] ??= [$columns];
                    $days[$sheet][] = [
                        $date->format('d/m/Y'), $row['entrada'], (string)$row['pin'], $row['empleado'],
                        $row['jornada'] ?? $row['horario'], mb_strtoupper($row['estado'], 'UTF-8'),
                        $row['minutos'] ?? '', $row['descuento'],
                    ];
                }
                $heading = $filters['estado'] === 'retardo' ? 'RETARDOS' : 'INCIDENCIAS';
                download_staff_xlsx("incidencias_{$from}_a_{$to}.xlsx", $days ?: ['Sin resultados' => [$columns]],
                    true, $heading, true);
            }
            $rows = [['Fecha', 'PIN', 'Empleado', 'Turno', 'Entrada', 'Sale Comer', 'Regresa Comer',
                'Min Comida', 'Salida', 'Estatus Salida', 'Estatus Entrada', 'Minutos Retardo', 'Monto Descuento',
                '# Checadas', 'Todas las Checadas', 'Inicio del conteo', 'Tiempo trabajado']];
            foreach ($report['rows'] as $row) {
                $date = (new DateTimeImmutable($row['fecha']))->format('d/m/Y');
                if (!empty($row['entrada_nocturna'])) {
                    $date .= ' (ENTRADA NOCTURNA)';
                }
                $marks = array_map(static fn(string $mark): string =>
                    (new DateTimeImmutable($mark))->format('H:i:s'), $row['marcas_originales']);
                $meal = $row['comida'];
                if (preg_match('/^(\d+):(\d{2})$/D', $meal, $duration)) {
                    $meal = (int)$duration[1] * 60 + (int)$duration[2];
                }
                $rows[] = [$date, $row['pin'], $row['empleado'], $row['jornada'] ?? $row['horario'],
                    $row['entrada'], $row['salida_comida'], $row['regreso_comida'], $meal, $row['salida'],
                    mb_strtoupper($row['estado_salida'] ?? '—', 'UTF-8'), mb_strtoupper($row['estado'], 'UTF-8'),
                    $row['minutos'] ?? '', $row['descuento'], $row['total_marcas_turno'] ?? 0, implode(' | ', $marks),
                    $row['inicio_conteo']??'', $row['trabajado']??''];
            }
            $title = $mode === 'retardos' ? 'Retardos' : 'Reporte general';
            $prefix = $mode === 'retardos' ? 'retardos' : 'reporte_general';
            download_staff_xlsx("{$prefix}_{$from}_a_{$to}.xlsx", [$title => $rows], true);
        }
    }
} catch (Throwable $exception) {
    http_response_code($exception instanceof InvalidArgumentException ? 400 : 500);
    header('Content-Type: text/plain; charset=utf-8');
    echo $exception instanceof InvalidArgumentException || $exception instanceof RuntimeException
        ? $exception->getMessage() : 'No se pudo consultar CHECADOR. Revisa la conexión y los permisos de SQL.';
    exit;
}

if ($mode === 'ver') {
    require_once __DIR__ . '/branding.php';
    require_once __DIR__ . '/module_tabs.php';
    $branding = branding_settings();
    $query = ['desde' => $from, 'hasta' => $to];
    $audit = $archive && is_admin_user();
    if ($audit) array_unshift($headings,'Bitácora');
    ?>
<!doctype html><html lang="es"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>Checadas originales</title><link rel="stylesheet" href="assets/app.css"></head>
<body class="portal-page" style="--brand:<?=h($branding['accent_color'])?>;--brand-dark:<?=h($branding['dark_color'])?>"><main>
<?php render_module_tabs('checador'); ?>
<h1>Checadas originales</h1><p><?=h($from)?> al <?=h($to)?></p>
<p><?= $archive ? 'La carga inicial usa los datos del empleado disponibles al instalar el historial. Las marcas posteriores conservan los datos al ingresar en SQL.' : 'Historial protegido pendiente de instalación. Se muestran las marcas operativas con los datos actuales del empleado.' ?></p>
<p><a href="index.php?<?=h(http_build_query($query))?>">Volver al reporte</a>
<a class="button" href="export_att.php?<?=h(http_build_query($query + ['modo' => 'marcas']))?>">Descargar checadas de activos</a></p>
<section class="card table-wrap"><table><thead><tr><?php foreach ($headings as $heading): ?><th><?=h($heading)?></th><?php endforeach; ?></tr></thead><tbody>
<?php while ($mark = $marks->fetch(PDO::FETCH_NUM)): ?><tr>
<?php if ($audit): ?><td><a href="correccion.php?<?=h(http_build_query($query+['folio'=>$mark[0]]))?>">Revisar / corregir</a></td><?php endif; ?>
<?php foreach ($mark as $field): ?><td><?=h($field ?? '—')?></td><?php endforeach; ?></tr><?php endwhile; ?>
</tbody></table></section></main></body></html>
    <?php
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
    fputcsv($out, $headings, ',', '"', '');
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
    'Estado', 'Min. tarde', 'Descuento', 'Detalle de checadas', 'Inicio del conteo', 'Tiempo trabajado',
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
        $row['inicio_conteo']??'', $row['trabajado']??'',
    ], ',', '"', '');
}
fclose($out);
