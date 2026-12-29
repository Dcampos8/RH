<?php
if (!$kiosk && $user) {
    require __DIR__.'/movil_panel.php';
    return;
}
if ($kiosk && $station && $station['qr']):
    $now=time();
?>
<!doctype html><html lang="es"><head><meta charset="utf-8">
<meta name="viewport" content="width=device-width,initial-scale=1">
<meta name="theme-color" content="#063e44"><title>Reloj checador</title>
<link rel="stylesheet" href="assets/estacion.css?v=1"></head>
<body><main data-now="<?=$now?>">
<div class="clock"><time id="time"><?=date('H:i:s',$now)?></time><div id="date"><?=date('d/m/Y',$now)?></div></div>
<div id="qr" data-value="<?=mvQr($station['station'],intdiv($now,30))?>"></div>
<div id="notice" role="status" aria-live="polite" hidden><b>✓ Acceso correcto</b><div id="names"></div></div>
</main><script src="assets/qrcode.js?v=2"></script><script src="assets/estacion.js?v=1"></script></body></html>
<?php return; endif;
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
<?php elseif ($station): ?>
<h2><?=mvHtml($station['nombre'])?></h2>
<p>Estación vinculada. Solicita a RH que active el QR de esta sucursal y recarga la pantalla.</p>
<?php endif; ?>
<script src="assets/movil.js?v=5"></script></main></html>

