<?php
declare(strict_types=1);
require_once __DIR__ . '/auth.php';
require_once __DIR__ . '/branding.php';
require_once __DIR__ . '/module_tabs.php';
require_once __DIR__ . '/staff_xlsx.php';

require_permission('vacations_view');

$branding = branding_settings();
$year = filter_input(INPUT_GET, 'anio', FILTER_VALIDATE_INT, ['options' => ['min_range' => 1753, 'max_range' => 9998]]) ?: (int)date('Y');
$search = is_string($_GET['q'] ?? null) ? trim($_GET['q']) : '';
$months = ['Enero', 'Febrero', 'Marzo', 'Abril', 'Mayo', 'Junio', 'Julio', 'Agosto', 'Septiembre', 'Octubre', 'Noviembre', 'Diciembre'];
$summaryHeaders = ['Nombre del colaborador', 'Departamento', 'Fecha de ingreso', 'Días correspondientes',
    'Días autorizados para gozar', 'Días pendientes (ADMP24)', ...$months];
$detailHeaders = ['ID empleado', 'Nombre del colaborador', 'Departamento', 'Fecha de solicitud',
    'Inicio solicitado', 'Fin solicitado', 'Días solicitados', 'Inicio autorizado', 'Fin autorizado',
    'Días autorizados', 'Días a gozar', 'Días a pagar', 'Estatus (ADMP24)', 'Tipo de vacaciones'];
$summary = $details = [];
$error = '';
$format = static fn(?string $date): string => $date === null ? '' : (new DateTimeImmutable($date))->format('d/m/Y');

try {
    $sql = <<<'SQL'
SELECT p.id_empleado, COALESCE(NULLIF(LTRIM(RTRIM(e.nombre)), ''), CONVERT(varchar(20), p.id_empleado)) AS empleado,
    d.departamento, CONVERT(char(10), e.fecha_ingreso_t, 23) AS ingreso,
    saldo.pendiente, CONVERT(char(10), p.fecha_solicitud, 23) AS solicitud,
    CONVERT(char(10), p.inicio_solicitado, 23) AS inicio, CONVERT(char(10), p.fin_solicitado, 23) AS fin,
    p.dias_solicitados, CONVERT(char(10), p.inicio_autorizado, 23) AS inicio_autorizado,
    CONVERT(char(10), p.fin_autorizado, 23) AS fin_autorizado, p.dias_autorizados, p.dias_gozar, p.dias_pagar,
    p.estatus, p.tipo_vacaciones
FROM dbo.vacaciones_periodos p
LEFT JOIN dbo.cat_empleados e ON e.id_empleado = p.id_empleado
LEFT JOIN dbo.cat_departamentos d ON d.id_departamento = e.id_departamento
OUTER APPLY (
    SELECT CASE WHEN COUNT(DISTINCT s.saldo_pendiente_pen) = 1 THEN MAX(s.saldo_pendiente_pen) END AS pendiente
    FROM dbo.vacaciones_saldos s WHERE s.id_empleado = p.id_empleado AND s.anio_vigente = p.anio
) saldo
WHERE p.anio = ?
  AND (? = N'' OR e.nombre LIKE ? OR d.departamento LIKE ? OR CONVERT(varchar(20), p.id_empleado) = ?)
ORDER BY d.departamento, empleado, p.id_empleado, p.inicio_solicitado, p.fin_solicitado, p.fecha_solicitud
SQL;
    $query = db_admp24()->prepare($sql);
    $query->execute([$year, $search, '%' . $search . '%', '%' . $search . '%', $search]);
    while ($row = $query->fetch(PDO::FETCH_ASSOC)) {
        $id = (int)$row['id_empleado'];
        $summary[$id] ??= [$row['empleado'], $row['departamento'] ?? '', $format($row['ingreso']), '',
            '', $row['pendiente'] === null ? '' : (int)$row['pendiente'], ...array_fill(0, 12, '')];
        if ($row['inicio_autorizado'] !== null && $row['fin_autorizado'] !== null && $row['dias_gozar'] !== null
            && trim((string)$row['estatus']) !== '' && $row['dias_autorizados'] !== null) {
            $summary[$id][4] = (int)$summary[$id][4] + (int)$row['dias_gozar'];
        }
        if ($row['inicio'] !== null && substr($row['inicio'], 0, 4) === (string)$year) {
            $column = 5 + (int)substr($row['inicio'], 5, 2);
            $summary[$id][$column] = (int)$summary[$id][$column] + (int)$row['dias_solicitados'];
        }
        $details[] = [$id, $row['empleado'], $row['departamento'] ?? '', $format($row['solicitud']),
            $format($row['inicio']), $format($row['fin']), (int)$row['dias_solicitados'], $format($row['inicio_autorizado']),
            $format($row['fin_autorizado']), $row['dias_autorizados'] === null ? '' : (int)$row['dias_autorizados'],
            $row['dias_gozar'] === null ? '' : (int)$row['dias_gozar'], $row['dias_pagar'] === null ? '' : (int)$row['dias_pagar'],
            $row['estatus'], $row['tipo_vacaciones']];
    }
} catch (Throwable $exception) {
    error_log('[Vacaciones] ' . $exception->getMessage());
    $error = 'No se pudieron consultar las vacaciones en ADMP24.';
}
if ($error === '' && ($_GET['exportar'] ?? '') === 'excel') {
    try {
        download_staff_xlsx('vacaciones_' . $year . '.xlsx', [
            'Control mensual' => [$summaryHeaders, ...array_values($summary)],
            'Solicitudes' => [$detailHeaders, ...$details],
        ], false, 'CONTROL DE VACACIONES EMPLEADOS TV');
    } catch (RuntimeException $exception) {
        $error = $exception->getMessage();
    }
}
?>
<!doctype html>
<html lang="es"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">
<title>Vacaciones</title><link rel="stylesheet" href="assets/app.css"><link rel="icon" href="favicon.php" sizes="any"></head>
<body class="portal-page" style="--brand:<?=h($branding['accent_color'])?>;--brand-dark:<?=h($branding['dark_color'])?>"><main>
<div class="brandbar"><img src="logo.php" alt="<?=h($branding['brand_name'])?>"><div class="brand-caption"><strong><?=h($branding['brand_name'])?></strong><?=h($_SESSION['app_username'] ?? '')?></div></div>
<?php render_module_tabs('vacations'); ?>
<h1>Control de vacaciones</h1>
<form method="get" class="filters">
<label>Año del periodo<input name="anio" type="number" min="1753" max="9998" value="<?=h($year)?>" required></label>
<label>Colaborador o departamento<input type="search" name="q" value="<?=h($search)?>" placeholder="Nombre, departamento o ID"></label>
<button type="submit">Consultar</button>
<button type="submit" name="exportar" value="excel">Descargar Excel</button>
</form>
<?php if ($error): ?><p class="error" role="alert"><?=h($error)?></p><?php endif; ?>
<?php if ($details): ?>
<p class="hint">El control mensual agrupa los días solicitados por mes de inicio. La hoja Solicitudes conserva las fechas y el estatus de ADMP24.</p>
<?php foreach ([['Control mensual', $summaryHeaders, $summary], ['Solicitudes', $detailHeaders, $details]] as [$title, $headers, $rows]): ?>
<section class="card"><h2><?=h($title)?></h2><div class="table-wrap"><table>
<thead><tr><?php foreach ($headers as $header): ?><th scope="col"><?=h($header)?></th><?php endforeach; ?></tr></thead>
<tbody><?php foreach ($rows as $row): ?><tr><?php foreach ($row as $value): ?><td><?=h($value === '' ? '—' : $value)?></td><?php endforeach; ?></tr><?php endforeach; ?></tbody>
</table></div></section>
<?php endforeach; ?>
<?php elseif (!$error): ?><p>No hay solicitudes para el periodo y la búsqueda seleccionados.</p><?php endif; ?>
</main></body></html>
