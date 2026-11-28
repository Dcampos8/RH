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
    ]);
    $rows = $report['rows'];
    $departments = $report['departments'];
} catch (Throwable $exception) {
    $error = $exception instanceof InvalidArgumentException || $exception instanceof RuntimeException
        ? $exception->getMessage() : 'No se pudo consultar CHECADOR. Revisa la conexión y los permisos de SQL.';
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
</style><link rel="stylesheet" href="assets/app.css"><link rel="icon" href="favicon.php?v=<?=time()?>" sizes="any"></head><body style="--brand:<?=h($branding['accent_color'])?>;--brand-dark:<?=h($branding['dark_color'])?>"><main>
<div class="brandbar"><img src="logo.php" alt="<?=h($branding['brand_name'])?>"><div class="brand-caption"><strong><?=h($branding['brand_name'])?></strong>Recursos Humanos · CHECADOR</div></div><?php render_module_tabs('checador'); ?><h1>Reporte de checador</h1><div class="muted">CHECADOR · SQL Server · ZKTeco F19 (192.168.10.149) · <?=h($_SESSION['app_username'])?></div>
<nav><?php if (has_permission('employee_view')): ?><a href="empleados.php">Empleados</a><?php endif; ?> <?php if (has_permission('schedule_view')): ?><a href="horarios.php">Horarios</a><?php endif; ?> <?php if (has_permission('platform_users_manage')): ?><a href="users.php">Usuarios de plataforma</a><?php endif; ?> <?php if (has_permission('settings_manage')): ?><a href="settings.php">Configuración</a><?php endif; ?></nav>
<?php if ($error): ?><p class="error"><?=h($error)?></p><?php endif; ?>
<?php if (!empty($syncMessage)): ?><p class="card">Última sincronización · <?=h($syncMessage['status'])?> · <?=h($syncMessage['finished_at'])?><br><?=h($syncMessage['result_text'])?></p><?php endif; ?>
<section class="card"><form method="get">
  <label>Desde<input type="date" name="desde" value="<?=h($from)?>" required></label>
  <label>Hasta<input type="date" name="hasta" value="<?=h($to)?>" required></label>
  <label>Filtro / Estado
    <select name="estado">
      <option value="todos" <?=$filterStatus === 'todos' ? 'selected' : ''?>>Todos</option>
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
  <button>Consultar</button>
  <a class="button button-secondary" href="index.php?desde=<?=h($today)?>&amp;hasta=<?=h($today)?>">Limpiar</a>
  <button type="submit" formaction="export_att.php">Descargar CSV</button>
</form>
<p class="hint">Se permiten 10 minutos de tolerancia. Desde el minuto 11 se calculan $3 MXN por cada minuto completo de retardo. La salida es la checada más cercana al fin del turno asignado. La comida se identifica con sus dos marcas intermedias cuando hay al menos cuatro checadas en el día.</p></section>
<?php if (has_permission('sync_run')): ?><section class="card"><form class="sync" method="post" action="sync.php" onsubmit="return confirm('Sincronizar checadas y usuarios entre CHECADOR y el F19. ¿Continuar?')"><input type="hidden" name="csrf" value="<?=h(csrf_token())?>"><button>Sincronizar ahora</button></form><p class="hint">La sincronización automática se configura en Configuración. No transfiere huellas ni limpia el reloj.</p></section><?php endif; ?>
<section class="card stats"><div><b><?=count($rows)?></b><br>registros empleado/día</div><div><b><?=$totalPunches?></b><br>checadas</div><div><b><?=$lateDays?></b><br>días con retardo</div><div><b><?=$totalLateMinutes?></b><br>minutos tarde</div><div><b>$<?=number_format((float)$totalPenalty, 2)?></b><br>descuento calculado</div></section>
<section class="card scroll"><table><thead><tr><th>Fecha</th><th>Empleado</th><th>Departamento</th><th>Horario</th><th>Entrada</th><th>Salida comida</th><th>Regreso comida</th><th>Duración comida</th><th>Salida</th><th>Entrada extra</th><th>Salida extra</th><th>Tiempo extra</th><th>Checadas del día</th><th>Estado</th><th>Min. tarde</th><th>Descuento</th></tr></thead><tbody>
<?php foreach ($rows as $row): ?><tr><td><?=h($row['fecha'])?></td><td><?=h($row['empleado'])?></td><td><?=h($row['departamento'])?></td><td><?=h($row['horario'])?></td><td><?=h($row['entrada'])?></td><td><?=h($row['salida_comida'])?></td><td><?=h($row['regreso_comida'])?></td><td><?=h($row['comida'])?></td><td><?=h($row['salida'])?></td><td><?=h($row['entrada_extra'])?></td><td><?=h($row['salida_extra'])?></td><td><?=h($row['tiempo_extra'])?></td><td><details><summary><?=h($row['cantidad'])?> marcas</summary><ol><?php foreach ($row['detalle_marcas'] as $markDetail): ?><li><?=h($markDetail)?></li><?php endforeach; ?></ol></details></td><td><span class="badge <?=($row['estado']==='Retardo'?'badge-late':($row['estado']==='A tiempo'?'badge-ok':'badge-muted'))?>"><?=h($row['estado'])?></span></td><td><?=h($row['minutos'] ?? '—')?></td><td>$<?=number_format((float)$row['descuento'], 2)?></td></tr><?php endforeach; ?>
</tbody></table></section></main></body></html>