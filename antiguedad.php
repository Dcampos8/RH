<?php
declare(strict_types=1);
require_once __DIR__ . '/auth.php';
require_once __DIR__ . '/branding.php';
require_once __DIR__ . '/module_tabs.php';
require_once __DIR__ . '/staff_helpers.php';
require_once __DIR__ . '/staff_xlsx.php';

require_permission('seniority_view');

$branding = branding_settings();
$cutoffInput = $_GET['corte'] ?? (new DateTimeImmutable('today'))->format('Y-m-d');
$cutoff = is_string($cutoffInput) ? DateTimeImmutable::createFromFormat('!Y-m-d', $cutoffInput) : false;
$headings = ['Empleado', 'Departamento', 'Fecha de ingreso', 'Años', 'Meses', 'Días'];
$rows = [];
$missing = [];
$department = trim((string)($_GET['departamento'] ?? ''));
$minimum = max(0, (int)($_GET['anios'] ?? 0));
$error = '';
$exportError = '';

if (!$cutoff || $cutoff->format('Y-m-d') !== $cutoffInput) {
    $error = 'Selecciona una fecha de corte válida.';
} else {
    try {
        $stmt = active_staff(db_admp24());
        while ($employee = $stmt->fetch(PDO::FETCH_ASSOC)) {
            if ($department !== '' && stripos((string)$employee['departamento'], $department) === false) continue;
            $hired = staff_hire_date($employee['ingreso']);
            if ($hired === null) {
                $missing[] = [$employee['empleado'], $employee['departamento'] ?? '—'];
                continue;
            }
            if ($hired > $cutoff) {
                continue;
            }
            $elapsed = $hired->diff($cutoff);
            if ($elapsed->y < $minimum) continue;
            $rows[] = [$employee['empleado'], $employee['departamento'] ?? '—', $hired->format('d/m/Y'),
                $elapsed->y, $elapsed->m, $elapsed->d];
        }
    } catch (Throwable $exception) {
        error_log('Antigüedad del personal: ' . $exception->getMessage());
        $error = 'No se pudo consultar el catálogo de empleados de ADMP24.';
    }
    if ($error === '' && ($_GET['exportar'] ?? '') === 'excel') {
        try {
            download_staff_xlsx('antiguedad_' . $cutoffInput . '.xlsx', ['Antigüedad' => [$headings, ...$rows], 'Fechas por corregir' => [['Empleado','Departamento'], ...$missing]]);
        } catch (RuntimeException $exception) {
            $exportError = $exception->getMessage();
        }
    }
}
?>
<!doctype html>
<html lang="es">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>Antigüedad del personal</title>
<link rel="stylesheet" href="assets/app.css">
<link rel="icon" href="favicon.php" sizes="any">
</head>
<body class="portal-page" style="--brand:<?=h($branding['accent_color'])?>;--brand-dark:<?=h($branding['dark_color'])?>">
<main>
<div class="brandbar"><img src="logo.php" alt="<?=h($branding['brand_name'])?>"><div class="brand-caption"><strong><?=h($branding['brand_name'])?></strong><?=h($_SESSION['app_username'] ?? '')?></div></div>
<?php render_module_tabs('seniority'); ?>
<h1>Antigüedad del personal</h1>
<form method="get" class="filters">
<label>Fecha de corte<input type="date" name="corte" value="<?=h($cutoff ? $cutoff->format('Y-m-d') : '')?>" required></label>
<label>Departamento<input name="departamento" value="<?=h($department)?>"></label>
<label>Años mínimos<input type="number" name="anios" min="0" value="<?=h($minimum)?>"></label>
<button type="submit">Consultar</button>
<button type="submit" name="exportar" value="excel">Descargar Excel</button>
</form>
<?php if ($exportError): ?><p class="error" role="alert"><?=h($exportError)?></p><?php endif; ?>
<?php if ($error): ?>
<p class="error" role="alert"><?=h($error)?></p>
<?php elseif ($rows): ?>
<section class="card">
<div class="table-wrap"><table>
<thead><tr><?php foreach ($headings as $heading): ?><th scope="col"><?=h($heading)?></th><?php endforeach; ?></tr></thead>
<tbody><?php foreach ($rows as $row): ?><tr><?php foreach ($row as $value): ?><td><?=h($value)?></td><?php endforeach; ?></tr><?php endforeach; ?></tbody>
</table></div>
</section>
<?php else: ?>
<p>No hay empleados activos con fecha de ingreso válida al corte seleccionado.</p>
<?php endif; ?>
<?php if (!$error && $missing): ?>
<section class="card"><h2>Fechas de ingreso por corregir</h2>
<ul><?php foreach ($missing as [$name,$dept]): ?><li><?=h($name)?> · <?=h($dept)?></li><?php endforeach; ?></ul>
</section>
<?php endif; ?>
</main>
</body>
</html>
