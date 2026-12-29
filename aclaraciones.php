<?php
declare(strict_types=1);
require_once __DIR__.'/auth.php';
require_admin();
require_once __DIR__.'/branding.php';
require_once __DIR__.'/module_tabs.php';
header('Cache-Control: private, no-store');
$branding=branding_settings();
$closed=isset($_GET['respondidas']);
$error='';
$rows=[];
try {
    $pdo=db();
    if (!$pdo->query("SELECT OBJECT_ID('dbo.rh_mobile_request','U')")->fetchColumn()) {
        throw new DomainException('Instala sql/mobile_requests.sql en CHECADOR.');
    }
    if ($_SERVER['REQUEST_METHOD']==='POST') {
        if (!is_string($_POST['csrf']??null) || !hash_equals(csrf_token(),$_POST['csrf'])) {
            http_response_code(403);
            exit('Sesión vencida. Recarga la página.');
        }
        $answer=trim((string)($_POST['answer']??''));
        $uuid=(string)($_POST['uuid']??'');
        if ($answer==='' || mb_strlen($answer)>500 || !preg_match('/^[0-9a-f]{32}$/D',$uuid)) {
            $error='Revisa la solicitud y escribe una respuesta de hasta 500 caracteres.';
        } else {
            $stmt=$pdo->prepare('UPDATE dbo.rh_mobile_request SET answer=?,actor_id=?,actor=?,answered_utc=SYSUTCDATETIME()
                OUTPUT inserted.uuid WHERE uuid=? AND answered_utc IS NULL AND emp IN (SELECT id FROM dbo.hr_employee WHERE emp_active=1)');
            $stmt->execute([$answer,$_SESSION['app_user_id'],$_SESSION['app_username'],$uuid]);
            if ($stmt->fetchColumn()) {
                header('Location: aclaraciones.php?respondidas=1',true,303);
                exit;
            }
            $error='La solicitud ya fue atendida o no existe.';
        }
    }
    $condition=$closed?'IS NOT NULL ORDER BY r.answered_utc DESC':'IS NULL ORDER BY r.created_utc';
    $rows=$pdo->query("SELECT r.*,e.emp_pin,e.emp_firstname,e.emp_lastname FROM dbo.rh_mobile_request r
        JOIN dbo.hr_employee e ON e.id=r.emp AND e.emp_active=1 WHERE r.answered_utc $condition")->fetchAll(PDO::FETCH_ASSOC);
} catch (DomainException $e) {
    $error=$e->getMessage();
} catch (Throwable $e) {
    error_log('[Aclaraciones] '.$e->getCode());
    $error='No se pudieron consultar las solicitudes. Verifica CHECADOR.';
}
?>
<!doctype html><html lang="es"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">
<title>Aclaraciones de asistencia</title><link rel="stylesheet" href="assets/app.css"></head>
<body class="portal-page" style="--brand:<?=h($branding['accent_color'])?>"><main>
<?php render_module_tabs('checador'); ?>
<h1>Aclaraciones de asistencia</h1>
<nav><a href="index.php">Checador</a><a href="aclaraciones.php">Pendientes</a><a href="?respondidas=1">Respondidas</a></nav>
<p>Responder comunica la resolución al empleado. Para documentar una corrección, abre el folio en las marcas originales.</p>
<?php if ($error): ?><p role="alert"><?=h($error)?></p><?php elseif (!$rows): ?><p>Sin solicitudes en esta bandeja.</p><?php endif; ?>
<?php foreach ($rows as $r):
    $day=$r['work_day'];
    $range=['desde'=>$day,'hasta'=>(new DateTimeImmutable($day))->modify('+1 day')->format('Y-m-d')];
?>
<section class="card">
<h2><?=h($r['emp_pin'].' · '.$r['emp_firstname'].' '.$r['emp_lastname'])?></h2>
<p><strong><?=h($day)?></strong> · #<?=h(substr($r['uuid'],0,10))?> · Recibida <?=h($r['created_utc'])?> UTC</p>
<p><?=nl2br(h($r['reason']))?></p>
<a href="index.php?<?=h(http_build_query($range+['empleado'=>$r['emp_pin']]))?>">Ver asistencia</a> ·
<a href="export_att.php?<?=h(http_build_query($range+['modo'=>'ver']))?>">Originales del periodo</a>
<?php if ($closed): ?>
<p><strong><?=h($r['actor'])?></strong> · <?=h($r['answered_utc'])?> UTC · <?=$r['cloud']?($r['delivered']?'Sincronizada':'Por sincronizar'):'Local'?></p>
<p><?=nl2br(h($r['answer']))?></p>
<?php else: ?>
<form method="post" class="filters">
<input type="hidden" name="csrf" value="<?=h(csrf_token())?>">
<input type="hidden" name="uuid" value="<?=h($r['uuid'])?>">
<label>Respuesta visible para el empleado<textarea name="answer" required maxlength="500" rows="3"></textarea></label>
<button>Responder y cerrar</button></form>
<?php endif; ?></section><?php endforeach; ?></main></body></html>
