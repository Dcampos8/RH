<?php
declare(strict_types=1);
require_once __DIR__ . '/auth.php';
require_once __DIR__ . '/branding.php';
require_once __DIR__ . '/module_tabs.php';
require_once __DIR__ . '/staff_xlsx.php';
require_once __DIR__ . '/vacation_balances.php';

require_permission('vacations_view');

$branding = branding_settings();
$today = new DateTimeImmutable('today');
$week = $today->modify('monday this week');
$start = vacation_date($_GET['desde'] ?? $week->format('Y-m-d'));
$end = vacation_date($_GET['hasta'] ?? $week->modify('+6 days')->format('Y-m-d'));
$search = is_string($_GET['q'] ?? null) ? trim($_GET['q']) : '';
$detailHeaders = ['ID empleado', 'Nombre del colaborador', 'Departamento', 'Inicio autorizado',
    'Fin autorizado', 'Días del movimiento', 'Estatus'];
$details = [];
$error = '';
$format = static fn(?string $date): string => $date === null ? '' : (new DateTimeImmutable($date))->format('d/m/Y');

try {
    if (!$start || !$end || $start > $end || $start->diff($end)->days > 366) {
        throw new InvalidArgumentException('Selecciona un rango válido de hasta 367 días.');
    }
    $sql = <<<'SQL'
SELECT p.id_empleado, COALESCE(NULLIF(LTRIM(RTRIM(e.nombre)), ''), CONVERT(varchar(20), p.id_empleado)) AS empleado,
    d.departamento, CONVERT(char(10), p.inicio_autorizado, 23) AS inicio,
    CONVERT(char(10), p.fin_autorizado, 23) AS fin, CASE WHEN p.tipo_vacaciones = 'MIXTO' THEN p.dias_gozar ELSE p.dias_autorizados END AS dias_autorizados, p.estatus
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
    $query->closeCursor();
    $local = db();
    if ($local->query("SELECT OBJECT_ID(N'dbo.rh_vacation_movements', N'U')")->fetchColumn() !== null) {
        $employees = vacation_employees();
        $stmt = $local->prepare("SELECT employee_id, CONVERT(char(10), starts_on, 23) AS inicio,
            CONVERT(char(10), ends_on, 23) AS fin, days, status FROM dbo.rh_vacation_movements
            WHERE status IN ('programada','gozada') AND starts_on <= ? AND ends_on >= ?");
        $stmt->execute([$end->format('Y-m-d'),$start->format('Y-m-d')]);
        $known = [];
        foreach ($details as $row) $known[$row[0] . '|' . $row[3] . '|' . $row[4]] = true;
        while ($row = $stmt->fetch(PDO::FETCH_ASSOC)) {
            $id = (int)$row['employee_id'];
            $name = $employees[$id]['nombre'] ?? (string)$id;
            $department = $employees[$id]['departamento'] ?? '';
            if ($search !== '' && stripos($name . ' ' . $department, $search) === false && (string)$id !== $search) continue;
            $from = $format($row['inicio']);
            $to = $format($row['fin']);
            if (isset($known[$id . '|' . $from . '|' . $to])) continue;
            $details[] = [$id,$name,$department,$from,$to,(int)$row['days'],ucfirst($row['status'])];
        }
    }
    usort($details, static fn(array $a,array $b): int =>
        [implode('',array_reverse(explode('/',$a[3]))),$a[1],$a[0]]
        <=> [implode('',array_reverse(explode('/',$b[3]))),$b[1],$b[0]]);
} catch (Throwable $exception) {
    error_log('[Vacaciones] ' . $exception->getMessage());
    $error = $exception instanceof InvalidArgumentException ? $exception->getMessage() : 'No se pudieron consultar las vacaciones.';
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
<nav class="module-tabs" aria-label="Vacaciones"><a href="vacaciones_personal.php">Personal activo</a><a href="vacaciones.php" aria-current="page">Programación y Excel</a></nav>
<form method="get" class="filters">
<label>Desde<input name="desde" type="date" value="<?=h($start?->format('Y-m-d') ?? '')?>" required></label>
<label>Hasta<input name="hasta" type="date" value="<?=h($end?->format('Y-m-d') ?? '')?>" required></label>
<label>Colaborador o departamento<input type="search" name="q" value="<?=h($search)?>" placeholder="Nombre, departamento o ID"></label>
<button type="submit">Consultar</button>
<button type="submit" name="exportar" value="excel">Descargar Excel</button>
</form>
<?php if ($error): ?><p class="error" role="alert"><?=h($error)?></p><?php endif; ?>
<?php if ($start && $end && !$error): ?><p>Periodo del <strong><?=h($start->format('d/m/Y'))?></strong> al <strong><?=h($end->format('d/m/Y'))?></strong>.</p><?php endif; ?>
<?php if ($details): ?>
<section class="card"><h2>Vacaciones programadas</h2><div class="table-wrap"><table>
<thead><tr><?php foreach ($detailHeaders as $header): ?><th scope="col"><?=h($header)?></th><?php endforeach; ?></tr></thead>
<tbody><?php foreach ($details as $row): ?><tr><?php foreach ($row as $value): ?><td><?=h($value === '' ? '—' : $value)?></td><?php endforeach; ?></tr><?php endforeach; ?></tbody>
</table></div></section>
<?php elseif (!$error): ?><p>No hay vacaciones programadas para este periodo y búsqueda.</p><?php endif; ?>
</main></body></html>
