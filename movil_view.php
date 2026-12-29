<?php
mvHeader($kiosk?'Estación de asistencia':'Mi checador');
?>
<p role="status"><?=mvHtml($error??$_SESSION['mvResult']??'')?></p>
<?php unset($_SESSION['mvResult']);
if ($kiosk && !$station): mvForm('pair'); ?>
<label>Código de estación de RH<input name="code" required></label><button>Vincular tablet</button></form>
<?php elseif (!$kiosk && !$user): ?>
<form method="post" autocomplete="on"><input type="hidden" name="csrf" value="<?=csrf_token()?>"><input type="hidden" name="action" value="login">
<label>Número de empleado<input name="pin" inputmode="numeric" autocomplete="username" required></label>
<label>Código de acceso del reloj<input type="password" name="pass" inputmode="numeric" autocomplete="current-password" required></label>
<label><input type="checkbox" name="remember"> Recordarme 30 días en este celular</label>
<button>Iniciar sesión</button></form>
<p>Usa tu código actual, incluidos los ceros iniciales. Si lo olvidaste, consulta a RH.</p>
<a href="?station=1">Configurar estación</a>
<?php else: $site=$station?:$user; ?>
<h2><?=mvHtml(($user?$user['emp_firstname'].' · ':'').$site['nombre'])?></h2>
<?php if ($station && $station['qr']): ?>
<div id="qr" data-value="<?=mvQr($site['station'],intdiv(time(),30))?>">Generando QR…</div>
<p>Escanea el QR desde Mi checador en tu celular. El código cambia cada 30 segundos.</p>
<script src="assets/qrcode.js?v=2"></script>
<?php elseif ($station): ?>
<p>Estación vinculada. Solicita a RH que active el QR de esta sucursal y recarga la pantalla.</p>
<?php endif;
if (!$kiosk && $user && ($user['gps']||$user['qr'])): mvForm('punch'); ?>
<label>Verificación<select name="mode">
<?php if ($user['gps']): ?><option value="gps">GPS + selfie</option><?php endif ?>
<?php if ($user['qr']): ?><option value="qr">Escanear QR</option><?php endif ?>
</select></label>
<p id="modeHelp" aria-live="polite"></p>
<video hidden muted playsinline autoplay></video><script src="assets/dist/jsQR.js?v=2"></script>
<label>Movimiento<select name="move"><?php foreach(MOVES as $k=>$v): ?><option value="<?=$k?>"><?=$v?></option><?php endforeach ?></select></label>
<button>Registrar checada</button></form>
<?php endif; if ($user): ?>
<h2>Mis checadas · 30 días</h2>
<?php if (empty($history)): ?><p>Sin checadas disponibles.</p><?php endif; ?>
<?php foreach($history??[] as $i=>$h): ?>
<?php if ($i===5): ?><details><summary>Ver anteriores</summary><?php endif; ?>
<p><?=mvHtml(substr($h['punch_time'],0,19).' · '.(MOVES[$h['movimiento']]??'Reloj').' '.($h['modo']??'').(isset($h['folio'])?' · #'.$h['folio']:''))?></p>
<?php endforeach; if(count($history??[])>5): ?></details><?php endif; ?>
<?php if(isset($requests)): ?>
<details><summary>Solicitar aclaración</summary>
<?php mvForm('request'); ?>
<label>Fecha del turno<input type="date" name="day" min="<?=$since?>" max="<?=date('Y-m-d')?>" value="<?=date('Y-m-d')?>" required></label>
<label>Indica la hora, el folio si lo tienes y qué ocurrió
<textarea style="width:100%;font:inherit" name="reason" rows="4" maxlength="500" required></textarea></label>
<button>Enviar a RH</button></form></details>
<h2>Mis solicitudes (<?=count($requests)?>)</h2>
<?php foreach ($requests as $req): ?><details><summary><?=mvHtml($req['work_day'].' · '.($req['answer']!==null?'Respondida':($req['received']?'En revisión':'Por sincronizar')))?></summary>
<p><?=mvHtml('#'.substr($req['uuid'],0,10).' · '.$req['reason'])?></p>
<?php if ($req['answer']!==null): ?><p><strong>Respuesta de RH</strong><br><?=mvHtml($req['answer'])?></p><?php endif; ?></details><?php endforeach; ?>
<?php else: ?><p>Aclaraciones no disponibles. Contacta a RH.</p><?php endif; ?>
<?php mvForm('logout') ?><button>Cerrar sesión</button></form>
<?php endif; endif ?>
<script src="assets/movil.js?v=5"></script></main></html>

