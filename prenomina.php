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
    $issues = $catalog = $paid = $notes = [];
    if ($closed) {
        foreach ($state['required'] ?? [] as $permission) require_permission($permission);
        $entries = $state['snapshot'];
        $catalog = $state['catalog'] ?? [];
        $paid = $state['paid'] ?? [];
        $notes = $state['notes'] ?? [];
    } else {
        [$catalog,$entries,$issues,$notes] = payroll_sources($pdo,$from,$to);
        $manual = [];
        foreach ($state['manual'] as $key=>$item) {
            if (!isset($catalog[$item[1]])) {
                $notes[] = "Movimiento RH excluido. Nómina {$item[1]} sin empleado activo.";
                continue;
            }
            $manual[$key] = $item;
        }
        $vacations = [];
        $admp = db_admp24();
        $required = [];
        if ($admp->query("SELECT OBJECT_ID('dbo.vacaciones_periodos','U')")->fetchColumn()) {
            $required[] = 'vacations_view';
            if (!has_permission('vacations_view')) $issues[] = 'Falta permiso para consultar vacaciones. Reporte parcial.';
            else [$vacations,$paid] = payroll_vacations($admp,$from,$to,$catalog);
        } else $notes[] = 'Vacaciones no disponibles en ADMP24.';
        $entries += $vacations;
        if ($pdo->query("SELECT OBJECT_ID('dbo.rh_employee_schedule','U')")->fetchColumn()) {
            $required[] = 'report_view';
            if (!has_permission('report_view')) $issues[] = 'Falta permiso de consulta del checador. Reporte parcial.';
            elseif (!in_array('vacations_view',$required,true) || has_permission('vacations_view')) {
                $duplicates = $pdo->query("SELECT emp_pin,COUNT(*) FROM dbo.hr_employee WHERE emp_active=1
                    GROUP BY emp_pin HAVING COUNT(*)>1")->fetchAll(PDO::FETCH_KEY_PAIR);
                $rows = build_attendance_report($pdo,$from,$to)['rows'];
                $entries += payroll_incidents($rows,$catalog,$duplicates,$vacations,$manual,$state['excused'] ?? [],$notes);
            }
        } else $notes[] = 'Checador no disponible.';
        $entries += $manual;
        uasort($entries,static fn($a,$b)=>[$a[2],$a[0],$a[4]] <=> [$b[2],$b[0],$b[4]]);
        sort($notes);
    }
    $version = hash('sha256',serialize([$from,$to,$revision,$entries,$issues,$catalog,$paid,$notes]));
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
            case 'excuse':
            case 'restore':
                $key = (string)($_POST['key'] ?? '');
                if (!str_starts_with($key,'clock|') || !isset($entries[$key])) throw new InvalidArgumentException('Incidencia inválida.');
                if ($action==='restore') unset($state['excused'][$key]);
                else {
                    $reason = trim((string)($_POST['reason'] ?? ''));
                    if ($reason==='' || mb_strlen($reason)>200) throw new InvalidArgumentException('Indica el motivo de justificación.');
                    $state['excused'][$key] = "$reason (RH #$uid)";
                }
                break;
            case 'remove':
                $key = (string)($_POST['key'] ?? '');
                if (!isset($state['manual'][$key])) throw new InvalidArgumentException('Movimiento inválido.');
                unset($state['manual'][$key]);
                break;
            case 'close':
                if (!$authorize || (!$entries && !$catalog) || $issues) throw new InvalidArgumentException('No se puede cerrar el periodo.');
                $state['snapshot'] = $entries;
                $state['required'] = $required;
                $state['catalog'] = $catalog;
                $state['paid'] = $paid;
                $state['notes'] = $notes;
                break;
            case 'open':
                if (!$authorize || !$closed) throw new InvalidArgumentException('Reapertura no permitida.');
                unset($state['snapshot'],$state['catalog'],$state['paid'],$state['notes']);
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
    $tables = payroll_tables($entries,$catalog);
    if ($paid) $tables['Vacaciones ya pagadas'] = [['Fecha','ID ADMP','Empleado','Departamento','Ya pagado MXN'],...$paid];
    if ($notes) $tables['Observaciones'] = [['Registros fuera de los totales'],...array_map(static fn($n)=>[$n],$notes)];
    $status = $closed ? 'Cerrado' : 'Borrador';
    if (isset($_GET['excel'])) {
        if ((!$entries && !$catalog) || $issues) throw new InvalidArgumentException('Reporte vacío o con incidencias por corregir.');
        download_staff_xlsx("Nominas_{$from}_{$to}_{$status}.xlsx",$tables,false,"$status · $from al $to · Reporte semanal (MXN)");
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
<div><b><?=$total[6]?></b><br>Retardos</div>
<div><b><?=$total[8]?></b><br>Faltas</div>
<div><b><?=$total[9]+$total[10]?></b><br>Omisiones</div>
<div><b><?=payroll_money($total[3])?></b><br>Pagos</div>
<div><b><?=payroll_money($total[4])?></b><br>Descuentos</div>
<div><b><?=payroll_money($total[5])?></b><br>Diferencia MXN</div>
</section>
<p>Personal activo de ADMP24 · Extras aprobadas, movimientos de RH y descuentos por retardo. Faltas y omisiones quedan sin importe. Las vacaciones ya pagadas se muestran aparte.</p>
<?php if ($notes): ?><p role="alert"><?=count($notes)?> observaciones fuera de los totales. <a href="#notas">Revisar</a></p><?php endif ?>
<label>Buscar en el corte <input type="search" id="buscar" placeholder="Nómina, nombre, concepto o departamento"></label>
<p>Los totales y el Excel incluyen todo el corte.</p>
<?php foreach ($issues as $issue): ?><p role="alert"><?=h($issue)?></p><?php endforeach ?>
<form class="cut" method="post" action="?desde=<?=h($from)?>">
<?php payroll_fields($version); if (($entries || $catalog) && !$issues): ?>
<a href="?desde=<?=h($from)?>&amp;excel=1">Descargar Excel · <?=h($status)?></a>
<?php if ($authorize): ?>
<button name="action" value="<?=$closed?'open':'close'?>" onclick="return confirm('<?=$closed?'¿Reabrir y actualizar todos los movimientos desde el origen?':'¿Autorizar estos importes y bloquear el corte?'?>')"><?=$closed?'Reabrir corte':'Autorizar y cerrar'?></button>
<?php endif; endif ?>
</form>
<?php if (!$closed): ?>
<details class="card" id="captura"><summary>Agregar un movimiento extraordinario</summary>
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
<button name="action" value="add">Agregar</button></form></details>
<?php endif ?>
<?php foreach ($tables as $title=>$rows):
$detail = $title==='Movimientos';
$keys = array_keys($entries);
$headers = array_shift($rows); ?>
<section class="card" <?=$title==='Observaciones'?'id="notas"':''?>><h2><?=h($title)?></h2>
<div class="sheet"><table><thead><tr>
<?php foreach ($headers as $label): ?><th><?=h($label)?></th><?php endforeach ?>
<?php if ($detail && !$closed): ?><th>Acción</th><?php endif ?>
</tr></thead><tbody>
<?php foreach ($rows as $index=>$row): ?><tr <?=($detail || $index<count($rows)-1 || $title!=='Resumen')?'data-search="'.h(implode(' ', $row)).'"':''?>>
<?php foreach ($row as $col=>$cell):
$money = str_ends_with($headers[$col],'MXN'); ?>
<td class="<?=$money?'money':''?>"><?=h($money?payroll_money($cell):$cell)?></td>
<?php endforeach ?>
<?php if ($detail && !$closed): ?><td>
<?php if (isset($state['manual'][$keys[$index]])): ?>
<form method="post" action="?desde=<?=h($from)?>" onsubmit="return confirm('¿Quitar este movimiento?')">
<?php payroll_fields($version); ?><input type="hidden" name="key" value="<?=h($keys[$index])?>">
<button name="action" value="remove">Quitar</button></form>
<?php elseif (str_starts_with((string)$keys[$index],'clock|')): ?>
<form method="post" action="?desde=<?=h($from)?>">
<?php payroll_fields($version); ?><input type="hidden" name="key" value="<?=h($keys[$index])?>">
<?php if ($row[9]==='Justificado'): ?><button name="action" value="restore">Restablecer</button>
<?php else: ?><input required name="reason" placeholder="Motivo" maxlength="200" aria-label="Motivo de justificación"><button name="action" value="excuse">Justificar</button>
<?php endif ?></form>
<?php else: ?>Automático<?php endif ?></td><?php endif ?>
</tr><?php endforeach ?>
</tbody></table></div>
<?php if ($detail && !$entries): ?><p>Sin movimientos en este corte.</p><?php endif ?>
</section>
<?php endforeach; endif ?>
<script>
document.getElementById('buscar')?.addEventListener('input',function(){
    const term=this.value.toLocaleLowerCase().trim();
    document.querySelectorAll('[data-search]').forEach(row=>row.hidden=!row.dataset.search.toLocaleLowerCase().includes(term));
});
</script>
</main></body></html>
