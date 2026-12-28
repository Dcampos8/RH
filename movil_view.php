<?php
mvHeader($kiosk?'Estación de asistencia':'Mi checador');
?>
<p role="status"><?=mvHtml($error??$_SESSION['mvResult']??'')?></p>
<?php unset($_SESSION['mvResult']);
if ($kiosk && !$station): mvForm('pair'); ?>
<label>Código de estación de RH<input name="code" required></label><button>Vincular tablet</button></form>
<a href="movil.php">Acceso personal</a>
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
<div id="qr" data-value="<?=mvQr($site['station'],intdiv(time(),30))?>"></div>
<p>Escanea desde Mi checador. El código cambia cada 30 segundos.</p>
<script src="assets/qrcode.js"></script>
<?php endif;
if ($station?$station['tablet']:($user['gps']||$user['qr'])): mvForm('punch');
if ($station): ?>
<label>Número de empleado<input name="pin" inputmode="numeric" required autocomplete="off"></label>
<label>Código de acceso del reloj<input name="pass" type="password" inputmode="numeric" required autocomplete="new-password"></label>
<?php else: ?>
<label>Verificación<select name="mode">
<?php if ($user['gps']): ?><option value="gps">GPS + selfie</option><?php endif ?>
<?php if ($user['qr']): ?><option value="qr">Escanear QR</option><?php endif ?>
</select></label>
<p>En GPS se guardarán tu foto y ubicación al confirmar.</p>
<video hidden muted playsinline autoplay></video><script src="assets/dist/jsQR.js"></script>
<?php endif ?>
<label>Movimiento<select name="move"><?php foreach(MOVES as $k=>$v): ?><option value="<?=$k?>"><?=$v?></option><?php endforeach ?></select></label>
<button>Registrar checada</button></form>
<?php endif; if ($user): ?>
<h2>Mis últimas checadas</h2>
<?php foreach($history??[] as $h): ?><p><?=mvHtml(substr($h['punch_time'],0,16).' · '.(MOVES[$h['movimiento']]??'Reloj').' '.($h['modo']??''))?></p><?php endforeach ?>
<?php mvForm('logout') ?><button>Cerrar sesión</button></form>
<?php endif; endif ?>
<script src="assets/movil.js"></script></main></html>

