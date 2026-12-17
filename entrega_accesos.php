<?php
declare(strict_types=1);
require_once __DIR__ . '/auth.php';
require_once __DIR__ . '/branding.php';
require_once __DIR__ . '/module_tabs.php';
require_once __DIR__ . '/overtime_helpers.php';
require_admin();
header('Cache-Control: no-store, private');
header('X-Frame-Options: DENY');

$branding = branding_settings();
$error = '';
$pin = '';
$identity = '';
$access = null;
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!hash_equals(csrf_token(), (string)($_POST['csrf'] ?? ''))) {
        http_response_code(403);
        exit('Sesión inválida. Vuelve a abrir el módulo.');
    }
    $pin = trim((string)($_POST['pin'] ?? ''));
    try {
        if (!preg_match('/^[1-9][0-9]{0,9}$/D', $pin) || (int)$pin > 2147483647) {
            throw new InvalidArgumentException('Escribe un número de nómina válido.');
        }
        $show = isset($_POST['confirm']);
        $codeField = $show ? ', emp_code' : '';
        $clock = db()->prepare("SELECT TOP (2) id, emp_firstname, emp_lastname $codeField
            FROM dbo.hr_employee WHERE emp_active = 1 AND emp_pin = ?");
        $clock->execute([$pin]);
        $employees = $clock->fetchAll(PDO::FETCH_ASSOC);
        if (count($employees) !== 1) {
            throw new InvalidArgumentException('El checador debe tener un único empleado activo con esa nómina.');
        }
        [$id, $name] = overtime_employee_columns(true);
        $nipField = $show ? ', e.[nip] AS access_nip' : '';
        $catalog = db_admp24()->prepare("SELECT TOP (2) $name AS empleado $nipField
            FROM dbo.cat_empleados AS e WHERE e.estatus = 'A' AND $id = ?");
        $catalog->execute([$pin]);
        $records = $catalog->fetchAll(PDO::FETCH_ASSOC);
        if (count($records) !== 1) {
            throw new InvalidArgumentException('ADMP24 debe tener un único empleado activo con ese número.');
        }
        $employee = $employees[0];
        $clockName = trim($employee['emp_firstname'] . ' ' . $employee['emp_lastname']);
        $catalogName = trim((string)$records[0]['empleado']);
        if ($clockName === '' || $catalogName === '') {
            throw new InvalidArgumentException('Falta el nombre en uno de los sistemas. Verifica los registros.');
        }
        $signature = hash_hmac('sha256', serialize([$pin, $employee['id'], $clockName, $catalogName]), csrf_token());
        if ($show) {
            if (!hash_equals($signature, (string)$_POST['confirm'])) {
                throw new InvalidArgumentException('Vuelve a consultar la nómina para verificar la identidad.');
            }
            $code = trim((string)$employee['emp_code']);
            $nip = trim((string)$records[0]['access_nip']);
            if ($code === '' || $nip === '') {
                throw new InvalidArgumentException('Falta el código del checador o el NIP de ADMP24. Revisa ambos registros.');
            }
            audit_event('EMPLOYEE_ACCESS_VIEWED', 'Consulta de accesos del empleado ID ' . (int)$employee['id'], (int)$_SESSION['app_user_id']);
            $access = ['Nómina (emp_pin)' => $pin, 'Código del checador (emp_code)' => $code, 'NIP de ADMP24' => $nip];
        } else {
            $identity = $signature;
        }
    } catch (InvalidArgumentException $e) {
        $error = $e->getMessage();
    } catch (Throwable $e) {
        $error = 'No se pudieron consultar los accesos. Revisa las conexiones y la columna nip de ADMP24.';
    }
}
?>
<!doctype html>
<html lang="es"><head>
<meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">
<title>Entrega de accesos</title>
<link rel="stylesheet" href="assets/app.css">
<style>
.delivery {max-width:680px;margin:24px auto}
.delivery form {display:flex;gap:12px;align-items:end;flex-wrap:wrap}
.delivery dd {margin:4px 0 18px;font-size:1.45rem;font-weight:700;letter-spacing:.08em}
.delivery dt {font-weight:500}
@media print {
    body.portal-page > main {display:block!important;margin:0!important;padding:0!important}
    main > :not(.delivery), .delivery > :not(#slip) {display:none!important}
    #slip {box-shadow:none;color:black;break-inside:avoid}
}
</style></head>
<body class="portal-page" style="--brand:<?=h($branding['accent_color'])?>;--brand-dark:<?=h($branding['dark_color'])?>">
<main>
<div class="brandbar"><img src="logo.php" alt="<?=h($branding['brand_name'])?>"><div class="brand-caption"><strong><?=h($branding['brand_name'])?></strong><?=h($_SESSION['app_username'])?></div></div>
<?php render_module_tabs('access'); ?>
<div class="delivery">
<h1>Entrega de accesos</h1>
<?php if ($access): ?>
<section class="card" id="slip">
    <strong><?=h($branding['brand_name'])?> · Accesos personales</strong>
    <h2><?=h($catalogName)?></h2>
    <dl><?php foreach ($access as $label => $value): ?>
        <dt><?=h($label)?></dt><dd><?=h($value)?></dd>
    <?php endforeach; ?></dl>
    <p>Estos datos son confidenciales. Guárdalos en un lugar seguro.</p>
</section>
<form method="get" action="entrega_accesos.php">
    <button type="button" onclick="window.print()">Imprimir ficha</button>
    <button>Ocultar y consultar otra nómina</button>
</form>
<?php else: ?>
<section class="card">
<form method="post">
    <input type="hidden" name="csrf" value="<?=h(csrf_token())?>">
    <label>Número de nómina<input name="pin" inputmode="numeric" maxlength="10" required value="<?=h($pin)?>"></label>
    <button>Buscar empleado</button>
</form>
<?php if ($error): ?><p role="alert"><?=h($error)?></p><?php endif; ?>
</section>
<?php if ($identity): ?>
<section class="card">
    <h2>Verifica la nómina <?=h($pin)?></h2>
    <p>Checador · <strong><?=h($clockName)?></strong></p>
    <p>ADMP24 · <strong><?=h($catalogName)?></strong></p>
    <form method="post">
        <input type="hidden" name="csrf" value="<?=h(csrf_token())?>">
        <input type="hidden" name="pin" value="<?=h($pin)?>">
        <label><input type="checkbox" required> Confirmo que ambos registros son de la misma persona.</label>
        <button name="confirm" value="<?=h($identity)?>">Mostrar accesos</button>
    </form>
</section>
<?php endif; endif; ?>
</div></main></body></html>
