<?php
declare(strict_types=1);
require_once __DIR__.'/auth.php';
require_admin();
require_once __DIR__.'/branding.php';
require_once __DIR__.'/module_tabs.php';
header('Cache-Control: private, no-store');
$folio=filter_var($_GET['folio']??null,FILTER_VALIDATE_INT);
if (!$folio) { http_response_code(400); exit('Folio inválido.'); }
$post=$_SERVER['REQUEST_METHOD']==='POST';
if ($post && (!is_string($_POST['csrf']??null) || !hash_equals(csrf_token(),$_POST['csrf']))) {
    http_response_code(403);
    exit('Sesión vencida. Vuelve a abrir la marca.');
}
$error='';
try {
    $pdo=db();
    if (!$pdo->query("SELECT OBJECT_ID('dbo.rh_punch_correction','U')")->fetchColumn()) {
        http_response_code(503);
        exit('Instala sql/punch_corrections.sql en CHECADOR para habilitar la bitácora.');
    }
    if ($post) $pdo->beginTransaction();
    $lock=$post?'WITH (UPDLOCK,HOLDLOCK)':'';
    $q=$pdo->prepare("SELECT emp_pin,emp_firstname,emp_lastname,CONVERT(varchar(33),punch_time,126) AS original
        FROM dbo.rh_punch_history h $lock WHERE h.id=? AND EXISTS (SELECT 1 FROM dbo.hr_employee e WHERE e.id=h.emp_id AND e.emp_active=1)");
    $q->execute([$folio]);
    $mark=$q->fetch(PDO::FETCH_ASSOC);
    $q->closeCursor();
    if (!$mark) {
        if ($post) $pdo->rollBack();
        http_response_code(404);
        exit('No existe el folio en el historial.');
    }
    $q=$pdo->prepare("SELECT id,actor,reason,restored,CONVERT(varchar(33),previous_time,126) AS anterior,
        CONVERT(varchar(33),corrected_time,126) AS nueva,CONVERT(varchar(33),created_utc,126) AS fecha
        FROM dbo.rh_punch_correction WHERE punch=? ORDER BY id DESC");
    $q->execute([$folio]);
    $log=$q->fetchAll(PDO::FETCH_ASSOC);
    $version=(string)($log[0]['id']??0);
    $current=$log[0]['nueva']??$mark['original'];
    if ($post) {
        $restore=($_POST['accion']??'')==='restaurar';
        $reason=trim((string)($_POST['motivo']??''));
        $value=$restore?$mark['original']:(string)($_POST['hora']??'');
        if (strlen($value)===16) $value.=':00';
        $date=DateTimeImmutable::createFromFormat('!Y-m-d\TH:i:s',substr($value,0,19));
        if (($_POST['version']??null)!==$version || ($_POST['folio']??null)!==(string)$folio) {
            $error='La marca cambió. Revisa la última aclaración antes de continuar.';
        } elseif ($reason==='' || mb_strlen($reason)>500) {
            $error='Escribe un motivo de hasta 500 caracteres.';
        } elseif (!$restore && (!$date || $date->format('Y-m-d\TH:i:s')!==$value || $date>new DateTimeImmutable())) {
            $error='Indica una fecha y hora válidas que no sean futuras.';
        } elseif ($value===$current || (!$restore && $value===substr($current,0,19))) {
            $error='La hora indicada ya está vigente.';
        } else {
            $q=$pdo->prepare('INSERT dbo.rh_punch_correction
                (punch,previous_time,corrected_time,restored,reason,actor_id,actor)
                VALUES (?,CONVERT(datetime2,?,126),CONVERT(datetime2,?,126),?,?,?,?)');
            $q->execute([$folio,$current,$value,(int)$restore,$reason,$_SESSION['app_user_id'],$_SESSION['app_username']]);
            $pdo->commit();
            header('Location: correccion.php?'.http_build_query(['folio'=>$folio,'desde'=>$_GET['desde']??'','hasta'=>$_GET['hasta']??'']),true,303);
            exit;
        }
        $pdo->rollBack();
    }
} catch (Throwable $e) {
    if (isset($pdo) && $pdo->inTransaction()) $pdo->rollBack();
    error_log('[Aclaración checador] '.$e->getCode());
    http_response_code(500);
    exit('No se pudo procesar la bitácora. Revisa la conexión y permisos de CHECADOR.');
}
$branding=branding_settings();
$day=substr($mark['original'],0,10);
$back=['modo'=>'ver','desde'=>$_GET['desde']??$day,'hasta'=>$_GET['hasta']??$day];
?>
<!doctype html><html lang="es"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">
<title>Bitácora de checada</title><link rel="stylesheet" href="assets/app.css"></head>
<body class="portal-page" style="--brand:<?=h($branding['accent_color'])?>"><main>
<?php render_module_tabs('checador'); ?>
<h1>Bitácora de checada #<?=h($folio)?></h1>
<a href="export_att.php?<?=h(http_build_query($back))?>">Volver a originales</a>
<section class="card"><h2><?=h($mark['emp_pin'].' · '.$mark['emp_firstname'].' '.$mark['emp_lastname'])?></h2>
<p>Original <strong><?=h($mark['original'])?></strong> · Hora documentada <strong><?=h($current)?></strong></p>
<p>La aclaración aparece en el expediente de la semana original. Los cálculos de asistencia y nómina se mantienen sin cambios.</p>
<?php if ($error): ?><p role="alert"><?=h($error)?></p><?php endif; ?>
<form method="post" class="filters">
<input type="hidden" name="csrf" value="<?=h(csrf_token())?>">
<input type="hidden" name="version" value="<?=h($version)?>">
<input type="hidden" name="folio" value="<?=h($folio)?>">
<label>Fecha y hora local<input type="datetime-local" name="hora" required step="1" value="<?=h(substr($current,0,19))?>"></label>
<label>Motivo obligatorio<textarea name="motivo" maxlength="500" required></textarea></label>
<button name="accion" value="corregir">Registrar aclaración</button>
<?php if ($current!==$mark['original']): ?><button name="accion" value="restaurar">Restaurar hora original</button><?php endif; ?>
</form></section>
<section class="card table-wrap"><h2>Historial de cambios</h2>
<?php if (!$log): ?><p>Sin aclaraciones.</p><?php else: ?>
<table><thead><tr><th>Registro UTC</th><th>Usuario</th><th>Anterior</th><th>Documentada</th><th>Motivo</th></tr></thead><tbody>
<?php foreach ($log as $entry): ?><tr><td><?=h($entry['fecha'])?></td><td><?=h($entry['actor'])?></td>
<td><?=h($entry['anterior'])?></td><td><?=h($entry['nueva'])?> <?=$entry['restored']?'· Restaurada':''?></td><td><?=h($entry['reason'])?></td></tr><?php endforeach; ?>
</tbody></table><?php endif; ?></section></main></body></html>
