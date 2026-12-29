<?php
if (!$kiosk && $user) {
    require __DIR__.'/movil_panel.php';
    return;
}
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
endif; ?>
<script src="assets/movil.js?v=5"></script></main></html>

