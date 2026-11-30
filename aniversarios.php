<?php
declare(strict_types=1);

require_once __DIR__ . '/auth.php';
require_once __DIR__ . '/branding.php';
require_once __DIR__ . '/module_tabs.php';
require_once __DIR__ . '/staff_helpers.php';
require_once __DIR__ . '/staff_xlsx.php';

require_permission('anniversaries_view');

$branding = branding_settings();
$today = new DateTimeImmutable('today');
$months = [1 => 'Enero', 'Febrero', 'Marzo', 'Abril', 'Mayo', 'Junio', 'Julio',
    'Agosto', 'Septiembre', 'Octubre', 'Noviembre', 'Diciembre'];
$month = filter_input(INPUT_GET, 'mes', FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 12]])
    ?: (int)$today->format('n');
$department = trim((string)($_GET['departamento'] ?? ''));
$days = (int)($_GET['proximos'] ?? 0);
$days = in_array($days, [7,30], true) ? $days : 0;
$lastDay = $today->modify('+' . max(0, $days - 1) . ' days');
$eventDate = static function (int $m, int $d) use ($today, $lastDay, $days, $month): ?DateTimeImmutable {
    foreach ([(int)$today->format('Y'), (int)$lastDay->format('Y')] as $year) {
        if (!checkdate($m, $d, $year)) continue;
        $date = $today->setDate($year, $m, $d);
        if ($days ? ($date >= $today && $date <= $lastDay) : ($m === $month)) return $date;
    }
    return null;
};
$events = ['birthdays' => [], 'anniversaries' => []];
$error = '';

try {
    $stmt = active_staff(db_admp24(), true);
    while ($row = $stmt->fetch(PDO::FETCH_ASSOC)) {
        if ($department !== '' && stripos((string)$row['departamento'], $department) === false) continue;
        $person = ['name' => $row['empleado'], 'department' => $row['departamento'] ?? '—'];
        $birth = (string)$row['nacimiento_rfc'];
        if (preg_match('/^[0-9]{6}$/D', $birth)) {
            $birthMonth = (int)substr($birth, 2, 2);
            $birthDay = (int)substr($birth, 4, 2);
            if (checkdate($birthMonth, $birthDay, 2000 + (int)substr($birth, 0, 2)) && ($date = $eventDate($birthMonth, $birthDay))) {
                $events['birthdays'][] = $person + ['date' => $date];
            }
        }
        $hired = staff_hire_date($row['ingreso']);
        if ($hired !== null && ($date = $eventDate((int)$hired->format('n'), (int)$hired->format('j')))) {
            $years = (int)$date->format('Y') - (int)$hired->format('Y');
            if ($years > 0) {
                $events['anniversaries'][] = $person + ['date' => $date, 'years' => $years];
            }
        }
    }
    foreach ($events as &$list) {
        usort($list, static fn(array $a, array $b): int => ($a['date'] <=> $b['date']) ?: strnatcasecmp($a['name'], $b['name']));
    }
    unset($list);
} catch (Throwable $exception) {
    error_log('Cumpleaños y aniversarios: ' . $exception->getMessage());
    $error = 'No se pudo consultar el catálogo de empleados de ADMP24.';
    if (is_admin_user()) {
        $sqlCode = $exception instanceof PDOException ? (int)($exception->errorInfo[1] ?? 0) : 0;
        $error .= match ($sqlCode) {
            207 => ' Revisa los nombres de RFC, fecha_ingreso_t y las columnas de nombre configuradas para Horas extras.',
            208 => ' Revisa que la conexión apunte a ADMP24 y que existan dbo.cat_empleados y dbo.cat_departamentos.',
            229 => ' El usuario de SQL Server necesita permiso SELECT en los catálogos de ADMP24.',
            default => ' Revisa el registro de errores de PHP para ver el detalle.',
        };
    }
}
$sections = ['birthdays' => 'Cumpleaños', 'anniversaries' => 'Aniversarios laborales'];
$exportError = '';
if ($error === '' && ($_GET['exportar'] ?? '') === 'excel') {
    $tables = [];
    foreach ($sections as $type => $title) {
        $header = ['Fecha', 'Empleado', 'Departamento'];
        if ($type === 'anniversaries') {
            $header[] = 'Años cumplidos';
        }
        $tables[$title][] = $header;
        foreach ($events[$type] as $event) {
            $row = [$event['date']->format('d/m/Y'), $event['name'], $event['department']];
            if ($type === 'anniversaries') {
                $row[] = $event['years'];
            }
            $tables[$title][] = $row;
        }
    }
    try {
        download_staff_xlsx(($days ? 'aniversarios_proximos_' . $days . '.xlsx' : sprintf('aniversarios_%02d.xlsx', $month)), $tables);
    } catch (RuntimeException $exception) {
        $exportError = $exception->getMessage();
    }
}

?>
<!doctype html>
<html lang="es">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>Cumpleaños y aniversarios</title>
<link rel="stylesheet" href="assets/app.css">
<style>
.anniversary-columns { display:grid; grid-template-columns:repeat(2,minmax(0,1fr)); gap:16px; align-items:start; }
.anniversary-columns .table-wrap { overflow-x:auto; }
@media (max-width:850px) { .anniversary-columns { grid-template-columns:1fr; } }
</style>
<link rel="icon" href="favicon.php" sizes="any">
</head>
<body class="portal-page" style="--brand:<?=h($branding['accent_color'])?>;--brand-dark:<?=h($branding['dark_color'])?>">
<main>
<div class="brandbar"><img src="logo.php" alt="<?=h($branding['brand_name'])?>"><div class="brand-caption"><strong><?=h($branding['brand_name'])?></strong><?=h($_SESSION['app_username'] ?? '')?></div></div>
<?php render_module_tabs('anniversaries'); ?>
<h1>Cumpleaños y aniversarios</h1>
<form method="get" class="filters">
<label>Mes<select name="mes">
<?php foreach ($months as $number => $name): ?>
<option value="<?=h($number)?>" <?=$month === $number ? 'selected' : ''?>><?=h($name)?></option>
<?php endforeach; ?>
</select></label>
<label>Periodo<select name="proximos"><?php foreach ([0=>'Mes seleccionado',7=>'Próximos 7 días',30=>'Próximos 30 días'] as $value=>$label): ?><option value="<?=h($value)?>" <?=$days === $value ? 'selected' : ''?>><?=h($label)?></option><?php endforeach; ?></select></label>
<label>Departamento<input name="departamento" value="<?=h($department)?>"></label>
<button type="submit">Consultar</button>
<button type="submit" name="exportar" value="excel">Descargar Excel</button>
</form>
<?php if ($exportError): ?><p class="error" role="alert"><?=h($exportError)?></p><?php endif; ?>
<?php if ($error): ?>
<p class="error" role="alert"><?=h($error)?></p>
<?php else: ?>
<div class="anniversary-columns">
<?php foreach ($sections as $type => $title): ?>
<section class="card">
<h2><?=h($title)?></h2>
<?php if ($events[$type]): ?>
<div class="table-wrap"><table>
<thead><tr><th>Fecha</th><th>Empleado</th><th>Departamento</th><?php if ($type === 'anniversaries'): ?><th>Años cumplidos</th><?php endif; ?></tr></thead>
<tbody>
<?php foreach ($events[$type] as $event): ?>
<tr><td><?=h($event['date']->format('d/m/Y'))?></td><td><?=h($event['name'])?></td><td><?=h($event['department'])?></td>
<?php if ($type === 'anniversaries'): ?><td><?=h($event['years'])?></td><?php endif; ?></tr>
<?php endforeach; ?>
</tbody>
</table></div>
<?php else: ?><p>No hay registros para el mes seleccionado.</p><?php endif; ?>
</section>
<?php endforeach; ?>
</div>
<?php endif; ?>
</main>
</body>
</html>
