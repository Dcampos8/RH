<?php
declare(strict_types=1);

require_once __DIR__ . '/auth.php';
require_once __DIR__ . '/branding.php';
require_once __DIR__ . '/module_tabs.php';
require_once __DIR__ . '/overtime_helpers.php';

require_permission('anniversaries_view');

$branding = branding_settings();
$today = new DateTimeImmutable('today');
$months = [1 => 'Enero', 'Febrero', 'Marzo', 'Abril', 'Mayo', 'Junio', 'Julio',
    'Agosto', 'Septiembre', 'Octubre', 'Noviembre', 'Diciembre'];
$month = filter_input(INPUT_GET, 'mes', FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 12]])
    ?: (int)$today->format('n');
$events = ['birthdays' => [], 'anniversaries' => []];
$error = '';

try {
    [, $name] = overtime_employee_columns(true);
    $stmt = db_admp24()->query("SELECT $name AS empleado, d.departamento,
            SUBSTRING(LTRIM(RTRIM(e.RFC)), 5, 6) AS nacimiento_rfc,
            CONVERT(char(10), TRY_CONVERT(date, e.fecha_ingreso_t), 23) AS ingreso
        FROM dbo.cat_empleados AS e
        LEFT JOIN dbo.cat_departamentos AS d ON d.id_departamento = e.id_departamento
        WHERE e.estatus = 'A'");
    while ($row = $stmt->fetch(PDO::FETCH_ASSOC)) {
        $person = ['name' => $row['empleado'], 'department' => $row['departamento'] ?? '—'];
        $birth = (string)$row['nacimiento_rfc'];
        if (preg_match('/^[0-9]{6}$/D', $birth)) {
            $birthMonth = (int)substr($birth, 2, 2);
            $birthDay = (int)substr($birth, 4, 2);
            if ($birthMonth === $month && checkdate($birthMonth, $birthDay, 2000 + (int)substr($birth, 0, 2))) {
                $events['birthdays'][] = $person + ['day' => $birthDay];
            }
        }
        if ($row['ingreso'] !== null) {
            $hired = new DateTimeImmutable($row['ingreso']);
            $years = (int)$today->format('Y') - (int)$hired->format('Y');
            if ($years > 0 && (int)$hired->format('n') === $month) {
                $events['anniversaries'][] = $person + ['day' => (int)$hired->format('j'), 'years' => $years];
            }
        }
    }
    foreach ($events as &$list) {
        usort($list, static fn(array $a, array $b): int => ($a['day'] <=> $b['day']) ?: strnatcasecmp($a['name'], $b['name']));
    }
    unset($list);
} catch (Throwable $exception) {
    error_log('Cumpleaños y aniversarios: ' . $exception->getMessage());
    $error = 'No se pudo consultar el catálogo de empleados de ADMP24.';
}
?>
<!doctype html>
<html lang="es">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>Cumpleaños y aniversarios</title>
<link rel="stylesheet" href="assets/app.css">
<link rel="icon" href="favicon.php" sizes="any">
</head>
<body style="--brand:<?=h($branding['accent_color'])?>;--brand-dark:<?=h($branding['dark_color'])?>">
<main>
<div class="brandbar"><img src="logo.php" alt="<?=h($branding['brand_name'])?>"><div class="brand-caption"><strong><?=h($branding['brand_name'])?></strong>Recursos Humanos</div></div>
<?php render_module_tabs('anniversaries'); ?>
<h1>Cumpleaños y aniversarios</h1>
<form method="get" class="filters">
<label>Mes<select name="mes">
<?php foreach ($months as $number => $name): ?>
<option value="<?=h($number)?>" <?=$month === $number ? 'selected' : ''?>><?=h($name)?></option>
<?php endforeach; ?>
</select></label>
<button type="submit">Consultar</button>
</form>
<?php if ($error): ?>
<p class="error" role="alert"><?=h($error)?></p>
<?php else: ?>
<?php foreach (['birthdays' => 'Cumpleaños', 'anniversaries' => 'Aniversarios laborales'] as $type => $title): ?>
<section class="card">
<h2><?=h($title)?></h2>
<?php if ($events[$type]): ?>
<div class="table-wrap"><table>
<thead><tr><th>Fecha</th><th>Empleado</th><th>Departamento</th><?php if ($type === 'anniversaries'): ?><th>Años en <?=h($today->format('Y'))?></th><?php endif; ?></tr></thead>
<tbody>
<?php foreach ($events[$type] as $event): ?>
<tr><td><?=h(sprintf('%02d/%02d', $event['day'], $month))?></td><td><?=h($event['name'])?></td><td><?=h($event['department'])?></td>
<?php if ($type === 'anniversaries'): ?><td><?=h($event['years'])?></td><?php endif; ?></tr>
<?php endforeach; ?>
</tbody>
</table></div>
<?php else: ?><p>No hay registros para el mes seleccionado.</p><?php endif; ?>
</section>
<?php endforeach; ?>
<?php endif; ?>
</main>
</body>
</html>
