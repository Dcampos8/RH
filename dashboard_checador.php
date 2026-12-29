<?php
declare(strict_types=1);
require_once __DIR__ . '/auth.php';
require_once __DIR__ . '/branding.php';
require_once __DIR__ . '/module_tabs.php';
require_once __DIR__ . '/attendance_report.php';
require_once __DIR__ . '/dashboard_asistencia.php';

require_permission('report_view');
$branding = branding_settings();
$today = date('Y-m-d');
$from = is_string($_GET['desde'] ?? null) ? $_GET['desde'] : $today;
$to = is_string($_GET['hasta'] ?? null) ? $_GET['hasta'] : $today;
$states = [
    'A tiempo' => '#187b68', 'Retardo' => '#ad5516', 'Ausentismo' => '#b33449',
    'Entrada pendiente' => '#997000', 'Salida nocturna' => '#345987',
    'No laborable' => '#627342',
    'Sin entrada' => '#7555a8', 'Sin horario' => '#52677f',
];
$manage=has_permission('incident_manage');
$cards=['Con entrada'=>'#12745e','Faltas por revisar'=>'#b33449','Retardos por revisar'=>'#b15a15',
    'Sin salida'=>'#6451a1','Fuera de rango'=>'#ae3e60'];
$incidents=$vacations=$warnings=[];
$requests=null;
$counts = array_fill_keys(array_keys($states), 0);
$departments = $details = [];
$total = $marks = $discount = 0;
$error = '';
try {
    $pdo = db();
    $report = build_attendance_report($pdo, $from, $to,['locations'=>true]);
    try {
        $q=$pdo->prepare('SELECT emp,CONVERT(char(10),work_day,23) AS dia,kind FROM dbo.rh_attendance_incident
            WHERE canceled_utc IS NULL AND work_day BETWEEN ? AND ?');
        $q->execute([$from,$to]);
        while ($item=$q->fetch(PDO::FETCH_ASSOC)) $incidents[$item['emp'].'|'.$item['dia']]=$item['kind'];
        if ($manage) $cards+=['Permisos'=>'#2765a0','Incapacidades'=>'#795490','Justificaciones'=>'#387760'];
    } catch (Throwable $e) { $warnings[]='Incidencias no disponibles. Revisión parcial.'; }
    if (has_permission('vacations_view')) {
        try {
            $vacations=dashboard_vacations(db_admp24(),$from,$to);
            $cards['Vacaciones']='#14688a';
        } catch (Throwable $e) { $warnings[]='No se pudieron verificar vacaciones en ADMP24.'; }
    } else $warnings[]='Las faltas no se cruzaron con vacaciones por permisos de consulta.';
    if (is_admin_user()) {
        try { $requests=(int)$pdo->query('SELECT COUNT(*) FROM dbo.rh_mobile_request r JOIN dbo.hr_employee e ON e.id=r.emp AND e.emp_active=1 WHERE r.answered_utc IS NULL')->fetchColumn(); }
        catch (Throwable $e) { $warnings[]='Aclaraciones móviles no disponibles.'; }
    }
    $selected=is_string($_GET['estatus']??null) && isset(($states+$cards)[$_GET['estatus']]) ? $_GET['estatus'] : '';
    $counts+=array_fill_keys(array_keys($cards),0);
    foreach ($report['rows'] as $row) {
        $flags=dashboard_flags($row,$incidents,$vacations);
        foreach ($cards as $key=>$_color) if ($flags[$key]) ++$counts[$key];
        $state = $row['estado'];
        $counts[$state] = ($counts[$state] ?? 0) + 1;
        ++$total;
        $discount += $row['descuento'];
        if ($state === $selected || ($flags[$selected]??false)) $details[] = $row;
    }
    $stmt = $pdo->prepare("SELECT COALESCE(NULLIF(LTRIM(RTRIM(d.dept_name)), ''), N'Sin departamento') AS departamento,
        COUNT_BIG(*) AS checadas
        FROM dbo.att_punches p JOIN dbo.hr_employee e ON e.id=p.emp_id AND e.emp_active = 1
        LEFT JOIN dbo.hr_department d ON d.id=e.emp_dept
        WHERE p.punch_time>=? AND p.punch_time<? GROUP BY COALESCE(NULLIF(LTRIM(RTRIM(d.dept_name)), ''), N'Sin departamento')
        ORDER BY checadas DESC, departamento");
    $stmt->execute([$from,(new DateTimeImmutable($to))->modify('+1 day')->format('Y-m-d')]);
    $departments = $stmt->fetchAll(PDO::FETCH_KEY_PAIR);
    $marks = array_sum($departments);
} catch (Throwable $exception) {
    error_log('[Dashboard Checador] ' . $exception->getMessage());
    $error = $exception instanceof InvalidArgumentException ? $exception->getMessage() : 'No se pudo consultar Checador.';
}
$filters = ['desde'=>$from,'hasta'=>$to];
$segments = [];
foreach ($states as $state => $color) {
    if ($counts[$state] > 0) {
        $segments[] = ['count'=>$counts[$state], 'color'=>$color,
            'url'=>'dashboard_checador.php?' . http_build_query($filters + ['estatus'=>$state]) . '#detalle'];
    }
}
?>
<!doctype html>
<html lang="es"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">
<title>Dashboard de Checador</title><link rel="stylesheet" href="assets/app.css"><link rel="stylesheet" href="assets/attendance-dashboard.css?v=2">
<link rel="icon" href="favicon.php" sizes="any"></head>
<body class="portal-page" style="--brand:<?=h($branding['accent_color'])?>;--brand-dark:<?=h($branding['dark_color'])?>"><main>
<div class="brandbar"><img src="logo.php" alt="<?=h($branding['brand_name'])?>"><div class="brand-caption"><strong><?=h($branding['brand_name'])?></strong><?=h($_SESSION['app_username'] ?? '')?></div></div>
<?php render_module_tabs('checador'); ?>
<h1>Panel de asistencia</h1>
<nav><a href="index.php?<?=h(http_build_query($filters))?>">Reporte diario</a>
<a href="jornada_semanal.php?fecha=<?=h($from)?>">Jornada semanal</a>
<?php if (has_permission('employee_view')): ?><a href="empleados.php">Empleados</a><?php endif; ?>
<?php if (has_permission('schedule_view')): ?><a href="horarios.php">Horarios</a><?php endif; ?>
<?php if ($manage): ?><a href="incidencias.php?<?=h(http_build_query($filters))?>">Gestionar incidencias</a><?php endif; ?>
<?php if ($requests!==null): ?><a href="aclaraciones.php">Aclaraciones pendientes · <?=$requests?> en total</a><?php endif; ?></nav>
<form method="get" class="filters">
<label>Desde<input type="date" name="desde" value="<?=h($from)?>" required></label>
<label>Hasta<input type="date" name="hasta" value="<?=h($to)?>" required></label>
<button>Consultar</button><a class="button button-secondary" href="dashboard_checador.php">Hoy</a>
<a class="button button-secondary" href="?desde=<?=date('Y-m-d',strtotime('monday this week'))?>&amp;hasta=<?=$today?>">Esta semana</a>
<a class="button button-secondary" href="?desde=<?=date('Y-m-01')?>&amp;hasta=<?=$today?>">Este mes</a>
</form>
<?php if ($error): ?><p class="error" role="alert"><?=h($error)?></p><?php else: ?>
<section class="daily-band"><strong><?=h($marks)?> checadas</strong> · <?=$total?> registros de personal activo · Consulta de las <?=date('H:i:s')?>
<?php if ($from<=$today && $today<=$to): ?><label><input type="checkbox" id="refresh-live" checked> Actualizar cada minuto</label><?php endif; ?></section>
<?php foreach ($warnings as $notice): ?><p class="hint"><?=h($notice)?></p><?php endforeach; ?>
<section class="daily-cards" aria-label="Indicadores de asistencia">
<?php foreach ($cards as $key=>$color): ?>
<a href="?<?=h(http_build_query($filters+['estatus'=>$key]))?>#detalle" style="--signal:<?=$color?>">
<span><?=h($key)?></span><strong><?=$counts[$key]?></strong><span aria-hidden="true">↗</span></a>
<?php endforeach; ?>
</section>
<p class="hint">Selecciona un indicador para ver los empleados. Se cuenta cada día por persona. Sin salida incluye turnos en curso. Las incidencias aparecen al coincidir con un registro del reporte. La gráfica conserva los estados originales.</p>
<details><summary>Resumen de retardos y descuentos</summary><?=$counts['Retardo']?> retardos · $<?=h(number_format((float)$discount,2))?> calculados antes de justificaciones de prenómina.</details>
<div class="dashboard-grid">
<section class="card"><h2>Estatus de asistencia</h2>
<p class="hint">Selecciona un segmento o un estatus para ver sus registros.</p>
<div class="dashboard-chart">
<canvas id="attendance-donut" width="260" height="260" aria-label="Gráfica de dona de estatus de asistencia" role="img"></canvas>
<ul class="dashboard-legend">
<?php foreach ($states as $state=>$color): ?>
<li><a href="dashboard_checador.php?<?=h(http_build_query($filters + ['estatus'=>$state]))?>#detalle" <?=$selected === $state ? 'aria-current="true"' : ''?>>
<span class="dashboard-dot" style="background:<?=h($color)?>"></span><span><?=h($state)?></span><strong><?=h($counts[$state])?></strong></a></li>
<?php endforeach; ?>
</ul>
</div></section>
<section class="card"><h2>Checadas por departamento</h2><p class="hint">Marcas originales guardadas en las fechas seleccionadas.</p>
<?php if (!$departments): ?><p>No hay checadas en este rango.</p><?php else: ?>
<ol class="dashboard-ranking">
<?php $max = max($departments); foreach ($departments as $department=>$count): ?>
<li><div><span><?=h($department)?></span><strong><?=h($count)?></strong></div><progress max="<?=h($max)?>" value="<?=h($count)?>" aria-label="<?=h($department)?>"></progress></li>
<?php endforeach; ?>
</ol><?php endif; ?>
</section></div>
<?php if ($selected !== ''): ?>
<dialog class="dashboard-detail card" id="detalle" aria-labelledby="dashboard-detail-title" open><header><h2 id="dashboard-detail-title"><?=h($selected)?> · <?=h(count($details))?> registros</h2><form method="dialog"><button type="submit">Cerrar</button></form></header>
<?php if (!$details): ?><p>No hay registros con este estatus.</p><?php else: ?>
<div class="table-wrap"><table><thead><tr><th>Fecha</th><th>Empleado</th><th>Departamento</th><th>Entrada</th><th>Salida</th><th>Checadas</th><th>Min. cobrables</th></tr></thead>
<tbody><?php foreach ($details as $row): ?><tr>
<?php foreach (['fecha','empleado','departamento','entrada','salida','cantidad','minutos'] as $key): ?><td>
<?php if ($key==='empleado'): $day=['desde'=>$row['fecha'],'hasta'=>$row['fecha']]; ?>
<a href="index.php?<?=h(http_build_query($day+['empleado'=>$row['pin']]))?>"><?=h($row['pin'].' · '.$row['empleado'])?></a>
<?php if ($manage): ?><a href="incidencias.php?<?=h(http_build_query($day+['emp'=>$row['employee_id']]))?>">Incidencia</a><?php endif; ?>
<?php else: ?><?=h($row[$key] ?? '—')?><?php endif; ?></td><?php endforeach; ?></tr><?php endforeach; ?></tbody></table></div>
<?php endif; ?></dialog><?php endif; ?>
<script>
const detail = document.getElementById('detalle');
const refreshLive = document.getElementById('refresh-live');
if (refreshLive) {
    document.querySelector('form.filters').addEventListener('input',()=>{refreshLive.checked=false});
    setInterval(()=>{
        if (refreshLive.checked && !document.hidden && !detail?.open && !document.querySelector('details[open]')) {
            const target = new URL(location.href);
            target.searchParams.delete('estatus');
            target.hash='';
            location.replace(target.href);
        }
    },60000);
}
if (detail && typeof detail.showModal === 'function') {
    detail.removeAttribute('open');
    detail.showModal();
    detail.addEventListener('close', () => {
        const url = new URL(window.location.href);
        url.searchParams.delete('estatus');
        url.hash = '';
        history.replaceState(null, '', url);
    });
}

const canvas = document.getElementById('attendance-donut');
const ctx = canvas.getContext('2d');
const segments = <?=json_encode($segments, JSON_HEX_TAG | JSON_THROW_ON_ERROR)?>;
const total = <?=(int)$total?>;
const full = 2 * Math.PI;
const center = canvas.width / 2;
let offset = 0;
for (const segment of segments.length ? segments : [{ count: 1, color: '#dce5ef' }]) {
    segment.start = offset;
    offset += segment.count / (total || 1) * full;
    segment.end = offset;
    ctx.beginPath();
    ctx.strokeStyle = segment.color;
    ctx.lineWidth = 34;
    ctx.arc(center, center, 97, segment.start - Math.PI / 2, segment.end - Math.PI / 2);
    ctx.stroke();
}
ctx.textAlign = 'center';
ctx.fillStyle = '#142235';
ctx.font = '700 37px Segoe UI, sans-serif';
ctx.fillText(total.toLocaleString('es-MX'), center, center + 5);
ctx.fillStyle = '#51637a';
ctx.font = '14px Segoe UI, sans-serif';
ctx.fillText('registros', center, center + 28);
function hitSegment(event) {
    const bounds = canvas.getBoundingClientRect();
    const x = (event.clientX - bounds.left) * canvas.width / bounds.width - center;
    const y = (event.clientY - bounds.top) * canvas.height / bounds.height - center;
    const radius = Math.hypot(x, y);
    if (radius < 80 || radius > 114) return undefined;
    const angle = (Math.atan2(y,x) + Math.PI / 2 + full) % full;
    return segments.find(segment => angle >= segment.start && angle < segment.end);
}
canvas.addEventListener('mousemove', event => { canvas.style.cursor = hitSegment(event) ? 'pointer' : 'default'; });
canvas.addEventListener('click', event => {
    const segment = hitSegment(event);
    if (segment) window.location.assign(segment.url);
});
</script>
<?php endif; ?>
</main></body></html>
