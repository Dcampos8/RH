<?php
if (empty($user) || !empty($kiosk)) { http_response_code(403); exit; }
$tabs=[
    'checar'=>['Checar','M12 2a10 10 0 1 0 0 20 10 10 0 1 0 0-20M12 6v6l4 2'],
    'historial'=>['Historial','M5 5h14q2 0 2 2v13H3V7q0-2 2-2M7 3v4m10-4v4M3 10h18M7 14h3m4 0h3M7 17h3'],
    'aclaraciones'=>['Aclaraciones','M3 4h18v13H9l-6 4V4M7 9h10M7 13h6'],
    'perfil'=>['Perfil','M12 3a4 4 0 1 0 0 8 4 4 0 1 0 0-8M4 21a8 7 0 0 1 16 0Z'],
];
$view=is_string($_GET['vista']??null) && isset($tabs[$_GET['vista']])?$_GET['vista']:'checar';
$today=date('Y-m-d');
$since??=date('Y-m-d',strtotime('-29 days'));
$validDay=static function($value,$fallback) use ($since,$today) {
    if (!is_string($value) || !preg_match('/^\d{4}-\d{2}-\d{2}$/D',$value)) return $fallback;
    return $value>=$since && $value<=$today && date('Y-m-d',strtotime($value))===$value?$value:$fallback;
};
$from=$validDay($_GET['desde']??null,date('Y-m-d',strtotime('-6 days')));
$to=$validDay($_GET['hasta']??null,$today);
$day=$validDay($_GET['dia']??null,$today);
$dateLabel=static function($date) {
    $stamp=strtotime($date);
    return ['Domingo','Lunes','Martes','Miércoles','Jueves','Viernes','Sábado'][date('w',$stamp)].' '.date('j',$stamp).' de '.
        ['enero','febrero','marzo','abril','mayo','junio','julio','agosto','septiembre','octubre','noviembre','diciembre'][date('n',$stamp)-1];
};
$groups=[];
$prefill='';
foreach ($history??[] as $item) {
    $key=substr($item['punch_time'],0,10);
    $groups[$key][]=$item;
    if ($key===$day && isset($item['folio']) && (string)$item['folio']===($_GET['folio']??null)) {
        $prefill='Folio #'.$item['folio'].' · '.substr($item['punch_time'],11,8).' · ';
    }
}
$marksToday=$groups[$today]??[];
$label=static fn($item)=>MOVES[$item['movimiento']??-1]??'Marca de reloj';
$message=$error??$_SESSION['mvResult']??'';
unset($_SESSION['mvResult']);
?>
<!doctype html><html lang="es"><head><meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">
<meta name="theme-color" content="#15263d"><link rel="manifest" href="movil.webmanifest">
<link rel="stylesheet" href="assets/panel.css?v=2"><title><?=$tabs[$view][0]?> · Mi checador</title></head>
<body><main>
<header><div><small>TRANSPORTES VALADEZ</small>
<h1><?=$view==='checar'?'Hola, '.mvHtml(mvFullName($user)):$tabs[$view][0]?></h1>
<?php if ($view!=='checar'): ?><p><?=mvHtml(mvFullName($user))?></p><?php endif; ?></div>
<a aria-label="Mi perfil" class="avatar" href="?vista=perfil"><?=mvHtml(mb_substr($user['emp_firstname'],0,1))?></a></header>
<p role="status"><?=mvHtml($message)?></p>
<?php if ($view==='checar'): ?>
<section class="hero">
<div><?=mvHtml($dateLabel($today))?></div><h2><?=mvHtml($user['nombre'])?></h2>
<div class="stats"><div>Checadas hoy<strong><?=count($marksToday)?></strong></div>
<div>Última de hoy<strong><?=$marksToday?mvHtml(substr($marksToday[0]['punch_time'],11,5)):'—'?></strong></div></div>
<a href="?vista=historial&amp;desde=<?=$today?>&amp;hasta=<?=$today?>">Ver movimientos de hoy →</a></section>
<section><h2>Registrar checada</h2>
<?php if ($user['gps']||$user['qr']): mvForm('punch'); ?>
<label>Movimiento<select name="move"><?php foreach(MOVES as $k=>$v): ?><option value="<?=$k?>"><?=$v?></option><?php endforeach; ?></select></label>
<label>Verificación<select name="mode">
<?php if ($user['gps']): ?><option value="gps">GPS + selfie</option><?php endif; ?>
<?php if ($user['qr']): ?><option value="qr">Escanear QR</option><?php endif; ?>
</select></label>
<video hidden muted playsinline autoplay></video><script src="assets/dist/jsQR.js?v=2"></script>
<p id="modeHelp"></p><button>Registrar checada</button></form>
<?php else: ?><p>Consulta con RH para activar las checadas móviles en esta sucursal.</p><?php endif; ?></section>
<?php elseif ($view==='historial'): ?>
<section><h2>Mis checadas</h2><p>Consulta los últimos 30 días. Las marcas del reloj aparecen después de sincronizar.</p>
<form method="get"><input type="hidden" name="vista" value="historial">
<div class="dates"><label>Desde<input name="desde" type="date" min="<?=$since?>" max="<?=$today?>" value="<?=$from?>" required></label>
<label>Hasta<input name="hasta" type="date" min="<?=$since?>" max="<?=$today?>" value="<?=$to?>" required></label></div>
<div class="quick"><?php foreach([1=>'Hoy',7=>'7 días',30=>'30 días'] as $n=>$text):
    $first=date('Y-m-d',strtotime('-'.($n-1).' days')); ?>
<a class="<?=$from===$first && $today===$to?'active':''?>" href="?vista=historial&amp;desde=<?=$first?>&amp;hasta=<?=$today?>"><?=$text?></a>
<?php endforeach; ?></div><button>Consultar fechas</button></form></section>
<?php if ($from>$to): ?><section>La fecha inicial debe ser anterior o igual a la final.</section>
<?php else:
$days=array_filter($groups,fn($key)=>$key>=$from && $key<=$to,ARRAY_FILTER_USE_KEY);
?>
<h2 class="count"><?=array_sum(array_map('count',$days))?> checadas · <?=count($days)?> días con registro</h2>
<?php if (!$days): ?><section>Sin registros para estas fechas.</section><?php endif; ?>
<?php foreach ($days as $key=>$items): ?>
<section><h2><?=$dateLabel($key)?></h2>
<?php foreach (array_reverse($items) as $item): ?>
<details><summary><time><?=mvHtml(substr($item['punch_time'],11,5))?></time> <?=mvHtml($label($item))?></summary>
<p><?=mvHtml(substr($item['punch_time'],11,8))?> · <?=mvHtml(['gps'=>'GPS + selfie','qr'=>'Código QR','tablet'=>'Tablet'][$item['modo']??'']??'Reloj físico')?></p>
<p><?=isset($item['folio'])?'Folio #'.mvHtml($item['folio']):'Folio pendiente de sincronización'?></p>
<a href="?<?=mvHtml(http_build_query(['vista'=>'aclaraciones','dia'=>$key,'folio'=>$item['folio']??null]))?>">Aclarar esta checada →</a></details>
<?php endforeach; ?></section><?php endforeach; ?>
<a class="missing" href="?vista=aclaraciones&amp;dia=<?=$from?>">Reportar una checada faltante →</a>
<?php endif; ?>
<?php elseif ($view==='aclaraciones'): ?>
<?php if (isset($requests)): ?>
<section><h2>Nueva aclaración</h2><?php mvForm('request'); ?>
<label>Fecha del turno<input type="date" name="day" min="<?=$since?>" max="<?=$today?>" value="<?=$day?>" required></label>
<label>¿Qué ocurrió?<textarea name="reason" rows="4" maxlength="500" required placeholder="Indica la hora y el movimiento que debe revisar RH."><?=mvHtml($prefill)?></textarea></label>
<button>Enviar a RH</button></form></section>
<section><h2>Mis solicitudes · <?=count($requests)?></h2>
<?php if (!$requests): ?><p>Aquí aparecerán tus solicitudes y las respuestas de RH.</p><?php endif; ?>
<?php foreach ($requests as $req): ?><details><summary><?=mvHtml(date('d/m/Y',strtotime($req['work_day'])))?> <span class="tag"><?=$req['answer']!==null?'Respondida':($req['received']?'En revisión':'Por sincronizar')?></span></summary>
<p><?=mvHtml('#'.substr($req['uuid'],0,10).' · '.$req['reason'])?></p>
<?php if ($req['answer']!==null): ?><p class="answer"><b>Respuesta de RH</b><br><?=mvHtml($req['answer'])?></p><?php endif; ?></details><?php endforeach; ?></section>
<?php else: ?><section>Aclaraciones no disponibles. Contacta a RH.</section><?php endif; ?>
<?php else: ?>
<section><h2>Mi información</h2><dl>
<dt>Nombre completo</dt><dd><?=mvHtml(mvFullName($user))?></dd>
<dt>Número de empleado</dt><dd><?=mvHtml($user['emp_pin'])?></dd>
<dt>Sucursal</dt><dd><?=mvHtml($user['nombre'])?></dd></dl>
<?php mvForm('logout'); ?><button class="logout">Cerrar sesión</button></form></section>
<?php endif; ?>
</main>
<nav aria-label="Navegación principal"><?php foreach($tabs as $slug=>[$title,$path]): ?>
<a href="?vista=<?=$slug?>" <?=$view===$slug?'aria-current="page"':''?>>
<svg aria-hidden="true" viewBox="0 0 24 24"><path d="<?=$path?>"/></svg><?=$title?></a>
<?php endforeach; ?></nav>
<script src="assets/movil.js?v=5"></script></body></html>
