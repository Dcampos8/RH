<?php
declare(strict_types=1);
require_once __DIR__.'/auth.php';
require_once __DIR__.'/branding.php';
require_once __DIR__.'/module_tabs.php';
require_once __DIR__.'/overtime_helpers.php';
require_once __DIR__.'/attendance_report.php';
require_once __DIR__.'/payroll_report.php';
require_once __DIR__.'/staff_xlsx.php';

require_permission('payroll_manage');
header('Cache-Control: private, no-store');
$pdo = db();
$uid = (int)$_SESSION['app_user_id'];
$authorize = has_permission('payroll_close');
$from = (string)($_GET['desde'] ?? date('Y-m-d'));
$weekday = 5;
$periods = [];
$error = '';
try {
    if (!$pdo->query("SELECT OBJECT_ID('dbo.rh_payroll','U')")->fetchColumn()) {
        throw new InvalidArgumentException('Falta instalar sql/prenomina.sql en CHECADOR.');
    }
    $weekday = (int)$pdo->query('SELECT start_day FROM dbo.rh_payroll_settings WHERE id=1')->fetchColumn();
    $periods = $pdo->query("SELECT CONVERT(char(10),starts,23) AS a, CONVERT(char(10),ends,23) AS b, closed_by
        FROM dbo.rh_payroll ORDER BY starts DESC")->fetchAll(PDO::FETCH_ASSOC);
    [$from,$to] = payroll_window($from,$weekday,$periods);
    $post = $_SERVER['REQUEST_METHOD'] === 'POST';
    if ($post && !hash_equals(csrf_token(), (string)($_POST['csrf'] ?? ''))) {
        throw new InvalidArgumentException('Sesión vencida. Recarga la página.');
    }
    if ($post && ($_POST['action'] ?? '') === 'configure') {
        $newDay = (int)($_POST['weekday'] ?? 0);
        if (!$authorize || $newDay < 1 || $newDay > 7) throw new InvalidArgumentException('Configuración no permitida.');
        $pdo->prepare('UPDATE dbo.rh_payroll_settings SET start_day=? WHERE id=1')->execute([$newDay]);
        audit_event('PAYROLL_CONFIG',"Inicio semanal $newDay",$uid);
        header('Location: prenomina.php',true,303);
        exit;
    }
    $query = $pdo->prepare("SELECT payload,revision,closed_by,closed_at,CONVERT(char(10),starts,23) AS a,
        CONVERT(char(10),ends,23) AS b FROM dbo.rh_payroll WHERE starts<=? AND ends>=?");
    $query->execute([$to,$from]);
    $record = $query->fetch(PDO::FETCH_ASSOC);
    $query->closeCursor();
    if ($record && ($record['a'] !== $from || $record['b'] !== $to)) {
        throw new InvalidArgumentException("El rango se cruza con el periodo {$record['a']} al {$record['b']}. Selecciónalo en el historial.");
    }
    $closed = isset($record['closed_by']);
    $revision = (int)($record['revision'] ?? 0);
    $state = $record ? json_decode($record['payload'],true,512,JSON_THROW_ON_ERROR) : ['manual'=>[]];
    $issues = $catalog = $attendance = [];
    if ($closed) {
        $entries = $state['snapshot'];
    } else {
        [$catalog,$extras,$issues] = payroll_sources($pdo,$from,$to);
        $entries = $extras;
        foreach ($state['manual'] as $key=>$item) $entries[$key] = $item;
        if (has_permission('report_view') && !$post && !isset($_GET['excel']) && $pdo->query("SELECT OBJECT_ID('dbo.rh_employee_schedule','U')")->fetchColumn()) {
            foreach (build_attendance_report($pdo,$from,$to)['rows'] as $r) {
                if (in_array($r['estado'],['Retardo','Ausentismo','Sin entrada'],true)) {
                    $attendance[] = [$r['fecha'],$r['pin'],$r['empleado'],$r['departamento'],$r['estado'],$r['minutos'],$r['descuento']];
                }
            }
        }
    }
    $version = hash('sha256',serialize([$from,$to,$revision,$entries,$issues]));
    if ($post) {
        if (!hash_equals($version,(string)($_POST['version'] ?? ''))) {
            throw new InvalidArgumentException('El reporte cambió. Recarga y revisa los importes.');
        }
        $action = $_POST['action'] ?? '';
        if ($closed && $action !== 'open') throw new InvalidArgumentException('El periodo está cerrado.');
        switch ($action) {
            case 'add':
                $id = (string)($_POST['employee'] ?? '');
                $day = payroll_date((string)($_POST['day'] ?? ''));
                $type = $_POST['type'] ?? '';
                $concept = trim((string)($_POST['concept'] ?? ''));
                $reason = trim((string)($_POST['reason'] ?? ''));
                $amount = payroll_cents((string)($_POST['amount'] ?? ''));
                if (!isset($catalog[$id]) || $id === '' || $day < $from || $day > $to || !$amount
                    || !in_array($type,['pay','discount'],true) || !$concept || !$reason
                    || mb_strlen($concept)>80 || mb_strlen($reason)>255) {
                    throw new InvalidArgumentException('Revisa empleado, fecha, concepto, motivo e importe positivo.');
                }
                $item = [$day,$id,...$catalog[$id],$concept,$reason,'',$type==='pay'?$amount:0,$type==='discount'?$amount:0,"RH #$uid"];
                foreach ($state['manual'] as $prior) {
                    if (array_slice($prior,0,9) === array_slice($item,0,9)) throw new InvalidArgumentException('Ya existe este movimiento.');
                }
                $state['manual'][bin2hex(random_bytes(12))] = $item;
                break;
            case 'remove':
                $key = (string)($_POST['key'] ?? '');
                if (!isset($state['manual'][$key])) throw new InvalidArgumentException('Movimiento inválido.');
                unset($state['manual'][$key]);
                break;
            case 'close':
                if (!$authorize || !$entries || $issues) throw new InvalidArgumentException('No se puede cerrar el periodo.');
                $state['snapshot'] = $entries;
                break;
            case 'open':
                if (!$authorize || !$closed) throw new InvalidArgumentException('Reapertura no permitida.');
                unset($state['snapshot']);
                break;
            default: throw new InvalidArgumentException('Acción inválida.');
        }
        $json = json_encode($state,JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE);
        $owner = $action==='close' ? $uid : null;
        $pdo->beginTransaction();
        $lock = $pdo->prepare('SELECT revision FROM dbo.rh_payroll WITH (UPDLOCK,HOLDLOCK) WHERE starts<=? AND ends>=?');
        $lock->execute([$to,$from]);
        $current = (int)$lock->fetchColumn();
        $lock->closeCursor();
        if ($current !== $revision) throw new InvalidArgumentException('Periodo modificado. Recarga la página.');
        if (!$revision) {
            $pdo->prepare('INSERT dbo.rh_payroll(starts,ends,revision,payload,closed_by,closed_at)
                VALUES(?,?,1,?,?,CASE WHEN CAST(? AS int) IS NULL THEN NULL ELSE SYSUTCDATETIME() END)')
                ->execute([$from,$to,$json,$owner,$owner]);
        } else {
            $pdo->prepare('UPDATE dbo.rh_payroll SET revision=revision+1,payload=?,closed_by=?,
                closed_at=CASE WHEN CAST(? AS int) IS NULL THEN NULL ELSE SYSUTCDATETIME() END WHERE starts=? AND ends=?')
                ->execute([$json,$owner,$owner,$from,$to]);
        }
        $pdo->commit();
        audit_event('PAYROLL_'.strtoupper($action),"Reporte $from al $to, revisión ".($revision+1),$uid);
        header("Location: prenomina.php?desde=$from",true,303);
        exit;
    }
    $tables = payroll_tables($entries);
    $status = $closed ? 'Cerrado' : 'Borrador';
    if (isset($_GET['excel'])) {
        if (!$entries || $issues) throw new InvalidArgumentException('Reporte vacío o con extras por corregir.');
        download_staff_xlsx("Nominas_{$from}_{$to}_{$status}.xlsx",$tables,false,"$status · $from al $to · Solo movimientos RH (MXN)");
    }
} catch (Throwable $e) {
    if ($pdo->inTransaction()) $pdo->rollBack();
    if (!$e instanceof InvalidArgumentException) error_log($e->getMessage());
    $error = $e instanceof InvalidArgumentException ? $e->getMessage() : 'No se pudo generar el reporte. Verifica CHECADOR, ADMP24 y H_EXTRAS.';
}
function payroll_fields(string $version): void {
    echo '<input type="hidden" name="csrf" value="'.h(csrf_token()).'"><input type="hidden" name="version" value="'.h($version).'">';
}
function payroll_money($value): string { return '$'.number_format((float)$value,2); }
$days = overtime_weekdays();
$branding = branding_settings($pdo);
?>
<!doctype html><html lang="es"><head><meta charset="utf-8">
<meta name="viewport" content="width=device-width,initial-scale=1">
<title>Reporte para Nóminas</title><link rel="stylesheet" href="assets/app.css">
<style>
.cut{display:flex;align-items:end;gap:12px;flex-wrap:wrap;margin:12px 0}
.cut label{display:grid;gap:5px;flex:1;min-width:145px}
.cut input,.cut select{width:100%;min-width:0}
.sheet{overflow:auto;max-height:460px}
.sheet th{position:sticky;top:0;background:#edf3f8;color:#20364d}
.sheet td{font-variant-numeric:tabular-nums}
.sheet td.money{text-align:right;white-space:nowrap}
.sheet tfoot{font-weight:bold;background:#edf3f8}
summary{cursor:pointer;font-weight:600}
.cut a{padding:9px}
</style></head>
<body class="portal-page" style="--brand:<?=h($branding['accent_color'])?>;--brand-dark:<?=h($branding['dark_color'])?>">
<main><?php render_module_tabs('payroll'); ?>
<h1>Reporte para Nóminas</h1>
<section class="card">
<form class="cut" method="get">
<label>Fecha dentro del corte<input required type="date" name="desde" value="<?=h($from)?>"></label>
<button>Consultar</button>
<?php if (isset($to)): ?>
<a href="?desde=<?=(new DateTimeImmutable($from))->modify('-1 day')->format('Y-m-d')?>">← Anterior</a>
<a href="?desde=<?=(new DateTimeImmutable($to))->modify('+1 day')->format('Y-m-d')?>">Siguiente →</a>
<?php endif ?>
</form>
<details><summary>Corte semanal · <?=h($days[$weekday])?> a <?=h($days[($weekday+5)%7+1])?></summary>
<?php if ($authorize): ?>
<form method="post" class="cut">
<input type="hidden" name="csrf" value="<?=h(csrf_token())?>">
<label>Primer día de la semana<select name="weekday">
<?php foreach ($days as $i=>$label): ?><option value="<?=$i?>" <?=$weekday===$i?'selected':''?>><?=h($label)?></option><?php endforeach ?>
</select></label><button name="action" value="configure">Guardar corte general</button></form>
<p>Aplica a todo RH. Los periodos guardados conservan sus fechas. El corte de transición puede durar menos de siete días.</p>
<?php endif ?>
</details>
<?php if ($periods): ?><details><summary>Historial de cortes</summary>
<?php foreach ($periods as $period): ?><p><a href="?desde=<?=h($period['a'])?>"><?=h($period['a'].' al '.$period['b'])?></a> · <?=$period['closed_by']?'Cerrado':'Borrador'?></p><?php endforeach ?>
</details><?php endif ?>
</section>
<?php if ($error): ?><p class="card" role="alert"><?=h($error)?> <a href="prenomina.php">Volver al corte actual</a></p>
<?php else:
$total = end($tables['Resumen']);
?>
<h2><?=h(date('d/m/Y',strtotime($from)).' al '.date('d/m/Y',strtotime($to)))?> · <?=h($status)?></h2>
<?php if ($closed): ?><p>Autorizado por cuenta #<?=h($record['closed_by'])?> · <?=h(format_utc_local($record['closed_at']))?></p><?php endif ?>
<section class="card stats">
<div><b><?=count($tables['Resumen'])-2?></b><br>Personas</div>
<div><b><?=payroll_money($total[3])?></b><br>Pagos</div>
<div><b><?=payroll_money($total[4])?></b><br>Descuentos</div>
<div><b><?=payroll_money($total[5])?></b><br>Diferencia MXN</div>
</section>
<p>Incluye movimientos de RH y horas extras aprobadas. La diferencia excluye sueldo e impuestos.</p>
<?php foreach ($issues as $issue): ?><p role="alert"><?=h($issue)?></p><?php endforeach ?>
<form class="cut" method="post" action="?desde=<?=h($from)?>">
<?php payroll_fields($version); if ($entries && !$issues): ?>
<a href="?desde=<?=h($from)?>&amp;excel=1">Descargar Excel · <?=h($status)?></a>
<?php if ($authorize): ?>
<button name="action" value="<?=$closed?'open':'close'?>" onclick="return confirm('<?=$closed?'¿Reabrir y actualizar las extras desde el origen?':'¿Autorizar estos importes y bloquear el corte?'?>')"><?=$closed?'Reabrir corte':'Autorizar y cerrar'?></button>
<?php endif; endif ?>
</form>
<?php if (!$closed): ?>
<section class="card" id="captura"><h2>Registrar movimiento</h2>
<form class="cut" method="post" action="?desde=<?=h($from)?>">
<?php payroll_fields($version); ?>
<label style="flex:3;min-width:230px">Empleado ADMP<select name="employee" required><option value="">Seleccionar empleado</option>
<?php foreach ($catalog as $id=>[$name,$area]): ?><option value="<?=h($id)?>"><?=h("$name · $id · $area")?></option><?php endforeach ?>
</select></label>
<label>Fecha<input type="date" name="day" required min="<?=$from?>" max="<?=$to?>" value="<?=max($from,min($to,date('Y-m-d')))?>"></label>
<label>Tipo<select name="type"><option value="pay">Pago</option><option value="discount">Descuento</option></select></label>
<label>Importe MXN<input type="number" name="amount" min="0.01" step="0.01" max="99999999.99" required></label>
<label>Concepto<input name="concept" required maxlength="80" list="concepts"></label>
<datalist id="concepts"><?php foreach (['Bono','Comisión','Reembolso','Falta','Retardo','Préstamo','Permiso sin goce'] as $c): ?><option value="<?=$c?>"><?php endforeach ?></datalist>
<label style="flex:2">Motivo o referencia<input name="reason" required maxlength="255"></label>
<button name="action" value="add">Agregar</button></form></section>
<?php if ($attendance): ?>
<details class="card"><summary>Revisar incidencias del checador (<?=count($attendance)?>)</summary>
<p>Solo referencia. Verifica vacaciones, permisos y movimientos previos antes de registrar un descuento. El PIN del checador puede diferir del ID ADMP.</p>
<div class="sheet"><table><thead><tr><?php foreach (['Fecha','PIN','Empleado','Departamento','Incidencia','Minutos','Sugerido MXN'] as $label): ?><th><?=$label?></th><?php endforeach ?></tr></thead><tbody>
<?php foreach ($attendance as $row): ?><tr><?php foreach ($row as $cell): ?><td><?=h($cell)?></td><?php endforeach ?></tr><?php endforeach ?>
</tbody></table></div></details>
<?php endif; endif ?>
<?php foreach ($tables as $title=>$rows):
$detail = $title==='Movimientos';
$keys = array_keys($entries);
$headers = array_shift($rows); ?>
<section class="card"><h2><?=h($title)?></h2>
<div class="sheet"><table><thead><tr>
<?php foreach ($headers as $label): ?><th><?=h($label)?></th><?php endforeach ?>
<?php if ($detail && !$closed): ?><th>Acción</th><?php endif ?>
</tr></thead><tbody>
<?php foreach ($rows as $index=>$row): ?><tr>
<?php foreach ($row as $col=>$cell):
$money = str_ends_with($headers[$col],'MXN'); ?>
<td class="<?=$money?'money':''?>"><?=h($money?payroll_money($cell):$cell)?></td>
<?php endforeach ?>
<?php if ($detail && !$closed): ?><td>
<?php if (isset($state['manual'][$keys[$index]])): ?>
<form method="post" action="?desde=<?=h($from)?>" onsubmit="return confirm('¿Quitar este movimiento?')">
<?php payroll_fields($version); ?><input type="hidden" name="key" value="<?=h($keys[$index])?>">
<button name="action" value="remove">Quitar</button></form>
<?php else: ?>Horas extras<?php endif ?></td><?php endif ?>
</tr><?php endforeach ?>
</tbody></table></div>
<?php if (!$entries): ?><p>Sin movimientos en este corte.</p><?php endif ?>
</section>
<?php endforeach; endif ?>
</main></body></html>
