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
            SUBSTRING(LTRIM(RTRIM(CONVERT(nvarchar(64), e.[RFC]))), 5, 6) AS nacimiento_rfc,
            CONVERT(nvarchar(64), e.[fecha_ingreso_t], 126) AS ingreso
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
        $ingreso = trim((string)$row['ingreso']);
        if (preg_match('/^(\d{4})-(\d{2})-(\d{2})(?:$|[T ])/D', $ingreso, $date)
            || preg_match('/^(\d{4})(\d{2})(\d{2})$/D', $ingreso, $date)) {
            [, $year, $hiredMonth, $hiredDay] = array_map('intval', $date);
        } elseif (preg_match('~^(\d{1,2})/(\d{1,2})/(\d{4})$~D', $ingreso, $date)) {
            [, $hiredDay, $hiredMonth, $year] = array_map('intval', $date);
        } else {
            continue;
        }
        if (checkdate($hiredMonth, $hiredDay, $year)) {
            $years = (int)$today->format('Y') - $year;
            if ($years > 0 && $hiredMonth === $month) {
                $events['anniversaries'][] = $person + ['day' => $hiredDay, 'years' => $years];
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
