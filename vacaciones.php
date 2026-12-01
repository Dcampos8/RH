<?php
declare(strict_types=1);
require_once __DIR__ . '/auth.php';
require_once __DIR__ . '/branding.php';
require_once __DIR__ . '/module_tabs.php';
require_once __DIR__ . '/staff_xlsx.php';

require_permission('vacations_view');

$branding = branding_settings();
$today = new DateTimeImmutable('today');
$input = $_GET['semana'] ?? $today->format('Y-m-d');
$date = is_string($input) && preg_match('/^\d{4}-\d{2}-\d{2}$/D', $input)
    ? DateTimeImmutable::createFromFormat('!Y-m-d', $input) : false;
if (!$date || $date->format('Y-m-d') !== $input || (int)$date->format('Y') < 1754 || (int)$date->format('Y') > 9998) {
    $date = $today;
}
$start = $date->modify('monday this week');
$end = $start->modify('+6 days');
$search = is_string($_GET['q'] ?? null) ? trim($_GET['q']) : '';
$detailHeaders = ['ID empleado', 'Nombre del colaborador', 'Departamento', 'Inicio autorizado',
    'Fin autorizado', 'Días autorizados del periodo', 'Estatus (ADMP24)'];
$details = [];
$error = '';
$format = static fn(?string $date): string => $date === null ? '' : (new DateTimeImmutable($date))->format('d/m/Y');

try {
    $sql = <<<'SQL'
SELECT p.id_empleado, COALESCE(NULLIF(LTRIM(RTRIM(e.nombre)), ''), CONVERT(varchar(20), p.id_empleado)) AS empleado,
    d.departamento, CONVERT(char(10), p.inicio_autorizado, 23) AS inicio,
    CONVERT(char(10), p.fin_autorizado, 23) AS fin, p.dias_autorizados, p.estatus
FROM dbo.vacaciones_periodos p
LEFT JOIN dbo.cat_empleados e ON e.id_empleado = p.id_empleado
LEFT JOIN dbo.cat_departamentos d ON d.id_departamento = e.id_departamento
WHERE p.inicio_autorizado < ? AND p.fin_autorizado >= ?
  AND NULLIF(LTRIM(RTRIM(p.motivo_cancelacion)), '') IS NULL
  AND (? = N'' OR e.nombre LIKE ? OR d.departamento LIKE ? OR CONVERT(varchar(20), p.id_empleado) = ?)
ORDER BY p.inicio_autorizado, empleado, p.id_empleado, p.fin_autorizado
SQL;
    $query = db_admp24()->prepare($sql);
    $query->execute([$end->modify('+1 day')->format('Y-m-d'), $start->format('Y-m-d'),
        $search, '%' . $search . '%', '%' . $search . '%', $search]);
    while ($row = $query->fetch(PDO::FETCH_ASSOC)) {
        $details[] = [(int)$row['id_empleado'], $row['empleado'], $row['departamento'] ?? '',
            $format($row['inicio']), $format($row['fin']),
            $row['dias_autorizados'] === null ? '' : (int)$row['dias_autorizados'], $row['estatus']];
    }
} catch (Throwable $exception) {
    error_log('[Vacaciones] ' . $exception->getMessage());
    $error = 'No se pudieron consultar las vacaciones en ADMP24.';
}
if ($error === '' && ($_GET['exportar'] ?? '') === 'excel') {
    try {
        download_staff_xlsx('vacaciones_' . $start->format('Y-m-d') . '_al_' . $end->format('Y-m-d') . '.xlsx',
            ['Vacaciones programadas' => [$detailHeaders, ...$details]], false,
            'VACACIONES PROGRAMADAS DEL ' . $start->format('d/m/Y') . ' AL ' . $end->format('d/m/Y'));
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
<label>Semana<input name="semana" type="date" value="<?=h($date->format('Y-m-d'))?>" required></label>
<label>Colaborador o departamento<input type="search" name="q" value="<?=h($search)?>" placeholder="Nombre, departamento o ID"></label>
<button type="submit">Consultar</button>
<button type="submit" name="exportar" value="excel">Descargar Excel</button>
</form>
<?php if ($error): ?><p class="error" role="alert"><?=h($error)?></p><?php endif; ?>
<p>Semana del <strong><?=h($start->format('d/m/Y'))?></strong> al <strong><?=h($end->format('d/m/Y'))?></strong>.</p>
<?php if ($details): ?>
<section class="card"><h2>Vacaciones programadas</h2><div class="table-wrap"><table>
<thead><tr><?php foreach ($detailHeaders as $header): ?><th scope="col"><?=h($header)?></th><?php endforeach; ?></tr></thead>
<tbody><?php foreach ($details as $row): ?><tr><?php foreach ($row as $value): ?><td><?=h($value === '' ? '—' : $value)?></td><?php endforeach; ?></tr><?php endforeach; ?></tbody>
</table></div></section>
<?php elseif (!$error): ?><p>No hay vacaciones programadas para esta semana y búsqueda.</p><?php endif; ?>
</main></body></html>
