<?php
declare(strict_types=1);
require_once __DIR__ . '/auth.php';
require_once __DIR__ . '/module_tabs.php';
require_once __DIR__ . '/branding.php';
require_once __DIR__ . '/attendance_helpers.php';
require_once __DIR__ . '/attendance_report.php';
require_permission('report_view');
$branding = branding_settings();
$today = (new DateTimeImmutable('today'))->format('Y-m-d');
$from = $_GET['desde'] ?? $today;
$to = $_GET['hasta'] ?? $today;
$filterStatus = (string)($_GET['estado'] ?? 'todos');
$filterEmployee = trim((string)($_GET['empleado'] ?? ''));
$filterDepartment = trim((string)($_GET['departamento'] ?? ''));
$rows = [];
$graceMinutes = 10;
$departments = [];
$error = '';

try {
    $start = DateTimeImmutable::createFromFormat('!Y-m-d', $from);
    $end = DateTimeImmutable::createFromFormat('!Y-m-d', $to);
    if (!$start || !$end || $end < $start || $start->diff($end)->days > 366) {
        throw new InvalidArgumentException('El rango de fechas no es válido o excede 367 días.');
    }
    if (!extension_loaded('pdo_sqlsrv')) {
        throw new RuntimeException('Falta habilitar la extensión PDO_SQLSRV de PHP.');
    }
    $pdo = db();
    $report = build_attendance_report($pdo, $from, $to, [
        'estado' => $filterStatus,
        'empleado' => $filterEmployee,
        'departamento' => $filterDepartment,
        'locations' => true,
    ]);
    $rows = $report['rows'];
    $graceMinutes = $report['grace_minutes'];
    $departments = $report['departments'];
} catch (Throwable $exception) {
    error_log(sprintf('[Reporte CHECADOR] %s (%s) %s:%d',get_class($exception),
        $exception->getCode(),basename($exception->getFile()),$exception->getLine()));
    if ($exception instanceof PDOException) {
        $error = 'No se pudo consultar CHECADOR. Código SQL: '.$exception->getCode();
    } elseif ($exception instanceof InvalidArgumentException || $exception instanceof RuntimeException) {
        $error = $exception->getMessage();
    } else {
        $error = 'No se pudo generar el reporte de checador.';
        if (is_admin_user()) $error .= sprintf(' %s en %s, línea %d.',get_class($exception),
            basename($exception->getFile()),$exception->getLine());
    }
}

$syncMessage = null;
try {
    $syncMessage = db()->query("SELECT TOP (1) detalles_nuevos AS result_text, accion AS status, fecha_registro AS finished_at FROM dbo.sys_logs_auditoria WHERE accion IN ('SYNC_OK', 'SYNC_ERROR') ORDER BY id DESC")->fetch(PDO::FETCH_ASSOC) ?: null;
    if ($syncMessage && $syncMessage['finished_at'] !== null) $syncMessage['finished_at'] = format_utc_local($syncMessage['finished_at']);
} catch (Throwable $exception) { /* Los logs usan la tabla de auditoría existente. */ }
$totalPenalty = array_sum(array_column($rows, 'descuento'));
$totalPunches = array_sum(array_column($rows, 'cantidad'));
$lateRows = array_filter($rows, static fn($row) => (int)($row['minutos'] ?? 0) > 0);
$lateDays = count($lateRows);
$totalLateMinutes = array_sum(array_map(static fn($row) => (int)($row['minutos'] ?? 0), $rows));
?>
<!doctype html>
<html lang="es"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">
<title>Reloj checador</title><style>
:root{font:15px system-ui,Segoe UI,sans-serif;color:#17202a;background:#f3f5f8}body{margin:0}main{width:auto;max-width:none;box-sizing:border-box;margin:24px 0;padding:0 24px}h1{margin-bottom:4px}.muted,.hint{color:#637083}.card{background:#fff;border:1px solid #dce2e9;border-radius:12px;padding:18px;margin:18px 0}form{display:flex;gap:12px;align-items:end;flex-wrap:wrap}label{display:grid;gap:6px}input,select,button,a.button{font:inherit;padding:9px 12px;border:1px solid #bcc7d3;border-radius:7px;background:#fff}button,a.button{background:#173b67;color:#fff;border:0;text-decoration:none;cursor:pointer}a.button-secondary{background:#526071}.scroll{overflow:auto}table{width:100%;border-collapse:collapse}th,td{text-align:left;padding:9px;border-bottom:1px solid #e5e9ee;vertical-align:top}th{background:#edf2f7;white-space:nowrap}.details{min-width:360px;font-size:13px;color:#475569}.error{color:#a32323;background:#fff0f0;padding:12px;border-radius:8px}.stats{display:flex;gap:26px;flex-wrap:wrap}.hint{font-size:13px}.sync{display:inline}.sync button{background:#277341}
</style><link rel="stylesheet" href="assets/app.css"><link rel="stylesheet" href="assets/reporte.css"><link rel="icon" href="favicon.php?v=<?=time()?>" sizes="any"></head><body class="portal-page" style="--brand:<?=h($branding['accent_color'])?>;--brand-dark:<?=h($branding['dark_color'])?>"><main>
<div class="brandbar"><img src="logo.php" alt="<?=h($branding['brand_name'])?>"><div class="brand-caption"><strong><?=h($branding['brand_name'])?></strong><?=h($_SESSION['app_username'] ?? '')?></div></div><?php render_module_tabs('checador'); ?><h1>Reporte de checador</h1><nav><a href="dashboard_checador.php">Dashboard</a><a href="jornada_semanal.php">Jornada semanal</a>
<?php if (has_permission('incident_manage')): ?><a href="incidencias.php?<?=h(http_build_query(['desde'=>$from,'hasta'=>$to]))?>">Incidencias</a><?php endif; ?>
<?php if (is_admin_user()): ?><a href="aclaraciones.php">Aclaraciones</a><?php endif; ?>
<?php if (has_permission('employee_view')): ?><a href="empleados.php">Empleados</a><?php endif; ?> <?php if (has_permission('schedule_view')): ?><a href="horarios.php">Horarios</a><?php endif; ?></nav>
<?php if ($error): ?><p class="error"><?=h($error)?></p><?php endif; ?>
<section class="card report-controls">
<div class="range-links">
<?php foreach (['Hoy'=>[$today,$today],'Ayer'=>[date('Y-m-d',strtotime('yesterday')),date('Y-m-d',strtotime('yesterday'))],'Esta semana'=>[date('Y-m-d',strtotime('monday this week')),$today],'Este mes'=>[date('Y-m-01'),$today]] as $title=>[$a,$b]): ?>
<a <?=$from===$a && $to===$b?'aria-current="true"':''?> href="?<?=h(http_build_query(['desde'=>$a,'hasta'=>$b,'empleado'=>$filterEmployee,'departamento'=>$filterDepartment,'estado'=>$filterStatus]))?>"><?=h($title)?></a>
<?php endforeach; ?></div><form method="get" class="report-search">
  <label>Desde<input type="date" name="desde" value="<?=h($from)?>" required></label>
  <label>Hasta<input type="date" name="hasta" value="<?=h($to)?>" required></label>
  <label>Filtro / Estado
    <select name="estado">
      <option value="todos" <?=$filterStatus === 'todos' ? 'selected' : ''?>>Todos</option>
      <option value="sin_checadas" <?=$filterStatus === 'sin_checadas' ? 'selected' : ''?>>Sin checadas</option>
      <option value="sin_entrada" <?=$filterStatus === 'sin_entrada' ? 'selected' : ''?>>Sin entrada registrada</option>
      <option value="ausencia" <?=$filterStatus === 'ausencia' ? 'selected' : ''?>>Ausentismo</option>
      <option value="retardo" <?=$filterStatus === 'retardo' ? 'selected' : ''?>>Retardos</option>
      <option value="a_tiempo" <?=$filterStatus === 'a_tiempo' ? 'selected' : ''?>>A tiempo</option>
      <option value="extras" <?=$filterStatus === 'extras' ? 'selected' : ''?>>Con tiempo extra</option>
      <option value="comida" <?=$filterStatus === 'comida' ? 'selected' : ''?>>Con comida registrada</option>
      <option value="sin_horario" <?=$filterStatus === 'sin_horario' ? 'selected' : ''?>>Sin horario</option>
    </select>
  </label>
  <label>Departamento
    <select name="departamento">
      <option value="">Todos los departamentos</option>
      <?php foreach ($departments as $dept): ?>
        <option value="<?=h($dept)?>" <?=$filterDepartment === $dept ? 'selected' : ''?>><?=h($dept)?></option>
      <?php endforeach; ?>
    </select>
  </label>
  <label>Empleado o PIN
    <input type="search" name="empleado" value="<?=h($filterEmployee)?>" placeholder="Nombre o número de nómina">
  </label>
  <div class="report-actions"><button>Consultar</button>
  <a class="button button-secondary" href="index.php?desde=<?=h($today)?>&amp;hasta=<?=h($today)?>">Limpiar</a>
  <button type="submit" formaction="export_att.php" name="modo" value="excel">Reporte general · Excel</button>
  <button type="submit" formaction="export_att.php" name="modo" value="incidencias">Incidencias · Excel</button>
  <button type="submit" class="button-secondary" formaction="export_att.php" name="modo" value="ver">Originales de personal activo</button></div>
  <small class="hint report-actions">Ambos Excel respetan los filtros. Incidencias muestra una hoja por día con fecha, hora de entrada, PIN, empleado, jornada, estatus, minutos de retardo y descuento.</small>
</form>
<details class="guide"><summary>Cómo se calcula la asistencia</summary><p class="hint">El conteo inicia cuando empieza el turno o al checar si se llega después. Sin horario se toma la entrada. La comida está incluida. Los turnos sin salida quedan sin total.</p><p class="hint">«Todos» incluye a todo el personal activo hasta hoy. «Sin checadas» muestra a quienes no tienen entrada ni salida. «Sin entrada registrada» muestra todas las filas sin hora de entrada. Sin checadas, el ausentismo se muestra al vencer la tolerancia de entrada o desde el inicio del día si no hay hora asignada. Se excluyen las salidas nocturnas y los días no laborables.</p>
<p class="hint">Tolerancia de entrada de <?=h($graceMinutes)?> minutos. Cada minuto completo que exceda la tolerancia se calcula a $3 MXN. La salida es la checada más cercana al fin del turno asignado. La comida se identifica con sus dos marcas intermedias cuando hay al menos cuatro checadas en el día.</p></details></section>
<div class="sync-strip"><?php if (!empty($syncMessage)): ?><details><summary>Última sincronización · <?=h($syncMessage['status'])?> · <?=h($syncMessage['finished_at'])?></summary><?=h($syncMessage['result_text'])?></details><?php endif; ?>

<?php if (has_permission('sync_run')): ?><form class="sync" method="post" action="sync.php" onsubmit="return confirm('Sincronizar checadas y usuarios entre CHECADOR y el F19. ¿Continuar?')"><input type="hidden" name="csrf" value="<?=h(csrf_token())?>"><button>Sincronizar ahora</button></form><?php endif; ?></div>
<section class="card stats"><div><b><?=count($rows)?></b><br>registros empleado/día</div><div><b><?=$totalPunches?></b><br>checadas</div><div><b><?=$lateDays?></b><br>días con retardo</div><div><b><?=$totalLateMinutes?></b><br>minutos cobrables</div><div><b>$<?=number_format((float)$totalPenalty, 2)?></b><br>descuento calculado</div></section>
<?php
$attendanceColumns = [
    'empleado'=>'Empleado', 'fecha'=>'Fecha', 'jornada'=>'Turno', 'entrada'=>'Entrada',
    'inicio_conteo'=>'Cuenta desde', 'salida'=>'Salida', 'trabajado'=>'Trabajado', 'estado'=>'Estado', 'detalle'=>'Detalle'
];
?>
<section class="card attendance-results">
<table class="attendance-table" role="table" aria-label="Resultados de asistencia">
<thead role="rowgroup"><tr role="row">
<?php foreach ($attendanceColumns as $key => $label): ?>
<th scope="col" role="columnheader" class="attendance-<?=h($key)?>"><?=h($label)?></th>
<?php endforeach; ?>
</tr></thead>
<tbody role="rowgroup">
<?php foreach ($rows as $i=>$row): ?>
<tr role="row">
<?php foreach ($attendanceColumns as $key => $label): ?>
<td role="cell" class="attendance-<?=h($key)?>">
<span class="attendance-field-label" aria-hidden="true"><?=h($label)?></span>
<?php if ($key === 'estado'): ?>
<span class="badge <?=($row['estado'] === 'Retardo' ? 'badge-late' : ($row['estado'] === 'A tiempo' ? 'badge-ok' : 'badge-muted'))?>"><?=h($row['estado'])?></span>
<?php elseif ($key === 'empleado'): ?>
<strong><?=h($row['empleado'])?></strong><small><?=h($row['pin'].' · '.$row['departamento'])?></small>
<?php if (array_filter(array_column($row['ubicaciones']??[],'fuera'))): ?><small class="outside">Fuera de rango</small><?php endif; ?>
<?php elseif ($key==='detalle'): ?>
<button type="button" aria-expanded="false" aria-controls="row-<?=$i?>" onclick="const d=document.getElementById(this.getAttribute('aria-controls'));d.hidden=!d.hidden;this.setAttribute('aria-expanded',String(!d.hidden));this.textContent=d.hidden?'Ver +':'Cerrar'">Ver +</button>
<?php elseif ($key==='jornada'): ?><?=h($row['jornada']??$row['horario'])?>
<?php elseif ($key==='fecha'): ?><?=h(date('d/m/Y',strtotime($row['fecha'])))?>
<?php else: ?><?=h($row[$key]??'—')?><?php endif; ?>
</td><?php endforeach; ?></tr>
<tr class="report-more" id="row-<?=$i?>" hidden><td colspan="<?=count($attendanceColumns)?>">
<div class="facts">
<?php if (has_permission('incident_manage')): ?><a href="incidencias.php?<?=h(http_build_query(['emp'=>$row['employee_id'],'desde'=>$row['fecha'],'hasta'=>$row['fecha']]))?>">Gestionar incidencia</a><?php endif; ?>
<?php foreach (['salida_comida'=>'Sale a comer','regreso_comida'=>'Regreso','comida'=>'Comida','entrada_extra'=>'Entrada extra','salida_extra'=>'Salida extra','tiempo_extra'=>'Tiempo extra','minutos'=>'Min. cobrables','descuento'=>'Descuento','estado_salida'=>'Estado de salida'] as $field=>$title): ?>
<div><?=h($title)?><b><?=h($field==='descuento'?'$'.number_format((float)$row[$field],2):($row[$field]??'—'))?></b></div>
<?php endforeach; ?></div>
<?php if (!empty($row['ubicaciones'])): ?>
<?php $outside=count(array_filter(array_column($row['ubicaciones'],'fuera'))); ?>
<details><summary><span class="badge <?=$outside?'badge-late':'badge-ok'?>"><?=$outside?'Fuera de rango ('.$outside.')':'Dentro de rango'?></span> Ver ubicación (<?=count($row['ubicaciones'])?>)</summary>
<ul><?php foreach ($row['ubicaciones'] as $location): ?>
<li><?=h($location['hora'].' · '.$location['modo'])?><br>
<?=h($location['sucursal'])?> · <b><?=$location['fuera']?'Fuera de rango':'Dentro de rango'?></b><br>
<?=h($location['distancia'])?> m del centro · Radio <?=h($location['radio'])?> m<br>
<?php if (!$location['historico']): ?>Calculado con la configuración actual<br><?php endif ?>
<?php if ($location['precision']!==null): ?>Precisión estimada ±<?=h($location['precision'])?> m<br><?php endif ?>
<?=h($location['coordenadas'])?><br>
<a target="_blank" rel="noopener noreferrer" href="https://www.google.com/maps/search/?api=1&amp;query=<?=rawurlencode($location['coordenadas'])?>">Abrir en Google Maps</a></li>
<?php endforeach ?></ul></details>
<?php endif ?>
<details><summary>Ver cálculo</summary>
<dl><?php foreach ($row['diagnostico'] as $label => $value): ?><dt><?=h($label)?></dt><dd><?=h($value)?></dd><?php endforeach; ?></dl>
<ul><?php foreach ($row['marcas_originales'] as $mark): ?><li><?=h($mark)?></li><?php endforeach; ?></ul>
</details>
</td></tr>
<?php endforeach; ?>
</tbody></table>
<?php if (!$rows && !$error): ?><p>Sin resultados. Prueba otro periodo o limpia los filtros.</p><?php endif; ?>
</section></main></body></html>
