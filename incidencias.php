<?php
declare(strict_types=1);
require_once __DIR__.'/auth.php';
require_permission('incident_manage');
require_once __DIR__.'/branding.php';
require_once __DIR__.'/module_tabs.php';
require_once __DIR__.'/attendance_report.php';
header('Cache-Control: private, no-store');
$types=['falta'=>'Falta justificada','retardo'=>'Retardo justificado','permiso'=>'Permiso','incapacidad'=>'Incapacidad'];
$branding=branding_settings();
$today=date('Y-m-d');
$emp=(int)($_GET['emp']??0);
$from=(string)($_GET['desde']??date('Y-m-01'));
$to=(string)($_GET['hasta']??$today);
$rows=$staff=[];
$error='';
$ready=false;
function incidentDate(string $value): DateTimeImmutable {
    $d=DateTimeImmutable::createFromFormat('!Y-m-d',$value);
    if (!$d || $d->format('Y-m-d')!==$value) throw new DomainException('Revisa las fechas.');
    return $d;
}
try {
    $pdo=db();
    if (!$pdo->query("SELECT OBJECT_ID('dbo.rh_attendance_incident','U')")->fetchColumn()) {
        throw new DomainException('Ejecuta sql/incidencias.sql en CHECADOR para habilitar esta sección.');
    }
    $staff=$pdo->query("SELECT id,emp_pin,emp_firstname,emp_lastname,emp_active FROM dbo.hr_employee WHERE emp_active=1 ORDER BY emp_firstname,emp_lastname")->fetchAll(PDO::FETCH_UNIQUE|PDO::FETCH_ASSOC);
    $ready=true;
    if ($_SERVER['REQUEST_METHOD']==='POST') {
        if (!hash_equals(csrf_token(),(string)($_POST['csrf']??''))) { http_response_code(403); exit('Recarga la página.'); }
        $reason=trim((string)($_POST['reason']??''));
        if ($reason==='' || mb_strlen($reason)>500) throw new DomainException('Indica un motivo de hasta 500 caracteres.');
        $actor=$_SESSION['app_username'];
        $uid=$_SESSION['app_user_id'];
        $pdo->beginTransaction();
        if (($_POST['action']??'')==='cancel') {
            $q=$pdo->prepare('UPDATE dbo.rh_attendance_incident SET canceled_utc=SYSUTCDATETIME(),canceled_by=?,canceled_id=?,cancel_reason=?
                OUTPUT inserted.emp,CONVERT(char(10),inserted.work_day,23) AS dia WHERE id=? AND canceled_utc IS NULL AND emp IN (SELECT id FROM dbo.hr_employee WHERE emp_active=1)');
            $q->execute([$actor,$uid,$reason,(int)($_POST['id']??0)]);
            $record=$q->fetch(PDO::FETCH_ASSOC);
            $q->closeCursor();
            if (!$record) throw new DomainException('La incidencia ya se canceló o no existe.');
            $emp=$record['emp'];
            $from=$to=$record['dia'];
        } elseif (($_POST['action']??'')==='add') {
            $emp=(int)($_POST['emp']??0);
            $kind=(string)($_POST['kind']??'');
            $from=(string)($_POST['start']??'');
            $to=(string)($_POST['end']??'');
            $start=incidentDate($from);
            $end=incidentDate($to);
            if (!isset($staff[$emp],$types[$kind]) || $end<$start || $start->diff($end)->days>366)
                throw new DomainException('Selecciona empleado, tipo y un periodo válido de hasta 367 días.');
            if (in_array($kind,['falta','retardo'],true) && ($from!==$to || $from>$today))
                throw new DomainException('Justifica una falta o retardo por fecha, sin días futuros.');
            if ($kind==='falta' || $kind==='retardo') {
                $expected=$kind==='falta'?'Ausentismo':'Retardo';
                $matched=false;
                foreach (build_attendance_report($pdo,$from,$to)['rows'] as $entry) {
                    if ((int)$entry['employee_id']===$emp && $entry['estado']===$expected) {
                        $matched=true;
                        break;
                    }
                }
                if (!$matched) throw new DomainException("El reporte no indica $expected para esta persona y fecha. Revisa las checadas.");
            }
            $active=$pdo->prepare('SELECT id FROM dbo.hr_employee WITH (UPDLOCK,HOLDLOCK) WHERE id=? AND emp_active=1');
            $active->execute([$emp]);
            if (!$active->fetchColumn()) throw new DomainException('El empleado ya no está activo.');
            $active->closeCursor();
            $check=$pdo->prepare('SELECT TOP 1 work_day FROM dbo.rh_attendance_incident WITH (UPDLOCK,HOLDLOCK)
                WHERE emp=? AND work_day BETWEEN ? AND ? AND canceled_utc IS NULL');
            $check->execute([$emp,$from,$to]);
            $conflict=$check->fetchColumn();
            $check->closeCursor();
            if ($conflict) throw new DomainException("Ya hay una incidencia vigente el $conflict. Revisa el periodo.");
            $q=$pdo->prepare('INSERT dbo.rh_attendance_incident(emp,work_day,kind,reason,actor,actor_id) VALUES(?,?,?,?,?,?)');
            for ($day=$start;$day<=$end;$day=$day->modify('+1 day')) {
                $q->execute([$emp,$day->format('Y-m-d'),$kind,$reason,$actor,$uid]);
            }
        } else throw new DomainException('Acción inválida.');
        $pdo->commit();
        header('Location: incidencias.php?'.http_build_query(['desde'=>$from,'hasta'=>$to,'emp'=>$emp,'ok'=>1]),true,303);
        exit;
    }
    $start=incidentDate($from);
    $end=incidentDate($to);
    if ($end<$start || $start->diff($end)->days>366) throw new DomainException('Consulta hasta 367 días por periodo.');
    $q=$pdo->prepare('SELECT * FROM dbo.rh_attendance_incident WHERE emp IN (SELECT id FROM dbo.hr_employee WHERE emp_active=1) AND work_day BETWEEN ? AND ? AND (?=0 OR emp=?) ORDER BY work_day DESC,id DESC');
    $q->execute([$from,$to,$emp,$emp]);
    $rows=$q->fetchAll(PDO::FETCH_ASSOC);
} catch (Throwable $e) {
    if (isset($pdo) && $pdo->inTransaction()) $pdo->rollBack();
    $error=$e instanceof DomainException?$e->getMessage():'No se pudo procesar la operación. Revisa la conexión y permisos de CHECADOR.';
    if (!$e instanceof DomainException) error_log('[Incidencias] '.$e->getCode());
}
$employeeName=static fn($s)=>trim($s['emp_pin'].' · '.$s['emp_firstname'].' '.$s['emp_lastname']);
?>
<!doctype html><html lang="es"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">
<title>Incidencias de asistencia</title><link rel="stylesheet" href="assets/app.css"></head>
<body class="portal-page" style="--brand:<?=h($branding['accent_color'])?>"><main>
<?php render_module_tabs('checador'); ?><h1>Incidencias de asistencia</h1>
<nav><a href="dashboard_checador.php?<?=h(http_build_query(['desde'=>$from,'hasta'=>$to]))?>">Dashboard</a><a href="index.php">Reporte diario</a></nav>
<?php if ($error): ?><p class="error" role="alert"><?=h($error)?></p><?php elseif (isset($_GET['ok'])): ?><p role="status">Movimiento registrado.</p><?php endif; ?>
<?php if ($ready): ?>
<section class="card"><h2>Registrar incidencia</h2>
<p class="hint">Se guarda un registro por día natural, incluidos descansos. Las justificaciones de faltas y retardos son individuales. No modifica marcas ni importes de prenómina.</p>
<form method="post" class="filters">
<input type="hidden" name="csrf" value="<?=h(csrf_token())?>">
<label>Empleado<select required name="emp"><option value="">Seleccionar</option>
<?php foreach ($staff as $id=>$s): ?><option value="<?=h($id)?>" <?=$id==$emp?'selected':''?>><?=h($employeeName($s))?></option><?php endforeach; ?></select></label>
<label>Incidencia<select required name="kind"><option value="">Seleccionar</option>
<?php foreach ($types as $key=>$label): ?><option value="<?=$key?>"><?=$label?></option><?php endforeach; ?></select></label>
<label>Desde<input type="date" name="start" value="<?=h($from===$to?$from:$today)?>" onchange="this.form.elements.end.value=this.value" required></label>
<label>Hasta<input type="date" name="end" value="<?=h($from===$to?$to:$today)?>" required></label>
<label>Motivo o folio, sin diagnóstico<textarea name="reason" maxlength="500" required></textarea></label>
<button name="action" value="add">Registrar</button></form></section>
<section class="card"><h2>Historial</h2><form class="filters" method="get">
<label>Empleado<select name="emp"><option value="0">Todos</option>
<?php foreach ($staff as $id=>$s): ?><option value="<?=h($id)?>" <?=$id==$emp?'selected':''?>><?=h($employeeName($s))?></option><?php endforeach; ?></select></label>
<label>Desde<input type="date" name="desde" value="<?=h($from)?>" required></label>
<label>Hasta<input type="date" name="hasta" value="<?=h($to)?>" required></label><button>Consultar</button></form>
<?php if (!$rows && !$error): ?><p>Sin incidencias en este periodo.</p><?php endif; ?>
<div class="table-wrap"><table><thead><tr><th>Fecha</th><th>Empleado</th><th>Incidencia</th><th>Registro UTC</th><th>Estado</th></tr></thead><tbody>
<?php foreach ($rows as $r): ?><tr><td><?=h($r['work_day'])?></td><td><?=h($employeeName($staff[$r['emp']]))?></td>
<td><?=h($types[$r['kind']])?><br><?=h($r['reason'])?></td><td><?=h($r['actor'].' · '.$r['created_utc'])?></td><td>
<?php if ($r['canceled_utc']): ?>Cancelada · <?=h($r['canceled_by'].' · '.$r['canceled_utc'].' · '.$r['cancel_reason'])?>
<?php else: ?><details><summary>Vigente · Cancelar</summary><form method="post">
<input type="hidden" name="csrf" value="<?=h(csrf_token())?>"><input type="hidden" name="id" value="<?=h($r['id'])?>">
<label>Motivo de cancelación<input name="reason" maxlength="500" required></label><button name="action" value="cancel">Confirmar cancelación</button></form></details>
<?php endif; ?></td></tr><?php endforeach; ?></tbody></table></div></section><?php endif; ?></main></body></html>
