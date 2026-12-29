<?php
declare(strict_types=1);
require_once __DIR__ . '/auth.php';
require_once __DIR__ . '/branding.php';
require_once __DIR__ . '/module_tabs.php';

require_once __DIR__ . '/credential_documents.php';

$requestedEmployeeType = (string)($_GET['empleado_tipo'] ?? '');
if (empty($_SESSION['app_user_id']) && isset(credential_employee_types()[$requestedEmployeeType])) {
    header('Location: login.php?credenciales_tipo=' . $requestedEmployeeType, true, 303);
    exit;
}
require_permission('credentials_view');

$branding = branding_settings();
$search = trim((string)($_GET['q'] ?? ''));
$type = (string)($_GET['tipo'] ?? '');
$status = (string)($_GET['estado'] ?? '');
if (($_GET['por_vencer'] ?? '') === '1' && in_array($type, ['licencia', 'apto'], true)) {
    $status = 'proximo';
}
$employeeTypes = credential_employee_types();
$employeeType = (string)($_GET['empleado_tipo'] ?? '3');
if (!in_array($employeeType, array_merge([''], array_map('strval', array_keys($employeeTypes))), true)) $employeeType = '3';
$expiring = ['licencia' => 0, 'apto' => 0];
$types = ['licencia' => 'Licencia', 'apto' => 'Apto médico'];
$statuses = ['vencido' => 'Vencido', 'proximo' => 'Por vencer en 90 días', 'vigente' => 'Vigente', 'sin_fecha' => 'Sin vigencia registrada'];
$rows = [];
$error = '';

try {
    foreach (credential_documents((int)$employeeType, $search, new DateTimeImmutable('today')) as $row) {
        $state = $row['estado'];
        if ($state === 'proximo') {
            ++$expiring[$row['tipo']];
        }
        if (($type !== '' && $type !== $row['tipo']) || ($status !== '' && $status !== $state)) continue;
        $rows[] = $row;
    }
} catch (Throwable $exception) {
    error_log('[Licencias y aptos] ' . $exception->getMessage());
    $error = 'No se pudieron consultar las licencias y los aptos médicos en ADMP24.';
}
?>
<!doctype html>
<html lang="es"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">
<title>Licencias y aptos médicos</title><link rel="stylesheet" href="assets/app.css"><link rel="icon" href="favicon.php" sizes="any"></head>
<body class="portal-page" style="--brand:<?=h($branding['accent_color'])?>;--brand-dark:<?=h($branding['dark_color'])?>"><main>
<div class="brandbar"><img src="logo.php" alt="<?=h($branding['brand_name'])?>"><div class="brand-caption"><strong><?=h($branding['brand_name'])?></strong><?=h($_SESSION['app_username'] ?? '')?></div></div>
<?php render_module_tabs('credentials'); ?>
<h1>Licencias y aptos médicos</h1>
<?php if (is_admin_user()): ?><p><a class="button" href="gafetes.php">Generar gafete</a> <a class="button button-secondary" href="telegram_credentials.php">Configurar Telegram</a></p><?php endif; ?>
<form method="get" class="filters" id="credential-filters">
<label>Empleado o departamento<input type="search" name="q" value="<?=h($search)?>" placeholder="Nombre, departamento o ID"></label>
<label>Tipo de empleado<select name="empleado_tipo">
<option value="" <?=$employeeType === '' ? 'selected' : ''?>>Todos</option>
<?php foreach ($employeeTypes as $key => $label): ?><option value="<?=h($key)?>" <?=$employeeType === (string)$key ? 'selected' : ''?>><?=h($label)?></option><?php endforeach; ?>
</select></label>
<label>Documento<select name="tipo"><option value="">Todos</option>
<?php foreach ($types as $key => $label): ?><option value="<?=h($key)?>" <?=$type === $key ? 'selected' : ''?>><?=h($label)?></option><?php endforeach; ?>
</select></label>
<label>Vigencia<select name="estado"><option value="">Todas</option>
<?php foreach ($statuses as $key => $label): ?><option value="<?=h($key)?>" <?=$status === $key ? 'selected' : ''?>><?=h($label)?></option><?php endforeach; ?>
</select></label>
<button>Consultar</button><a class="button button-secondary" href="licencias_aptos.php">Limpiar</a>
</form>
<?php if ($error): ?><p class="error" role="alert"><?=h($error)?></p>
<?php else: ?>
<div role="status">
<?php foreach (['licencia' => 'Licencias', 'apto' => 'Aptos médicos'] as $key => $label): ?>
<span data-expiration-type="<?=h($key)?>" <?=$type !== $key ? 'hidden' : ''?>>
<button type="submit" form="credential-filters" name="por_vencer" value="1"><?=h($label)?> por vencer en 90 días (<?=h($expiring[$key])?>)</button>
</span>
<?php endforeach; ?>
</div>
<script>
const credentialType = document.querySelector('#credential-filters select[name="tipo"]');
const updateExpirationButtons = () => {
    document.querySelectorAll('[data-expiration-type]').forEach(action => {
        action.hidden = action.dataset.expirationType !== credentialType.value;
    });
};
credentialType.addEventListener('change', updateExpirationButtons);
updateExpirationButtons();
</script>
<?php if (!$rows): ?><p>No hay empleados activos con documentos que coincidan con la consulta.</p>
<?php else: ?>
<section class="card table-wrap">
<table><thead><tr><th>ID empleado</th><th>Empleado</th><th>Departamento</th><th>Documento</th><th>Folio</th><th>Tipo de licencia</th><th>Vigencia</th><th>Estado</th></tr></thead><tbody>
<?php foreach ($rows as $row): ?>
<tr>
<?php foreach (['id_empleado', 'empleado', 'departamento'] as $key): ?><td><?=h($row[$key] ?? '—')?></td><?php endforeach; ?>
<td><?=h($types[$row['tipo']])?></td><td><?=h($row['folio'] ?? '—')?></td><td><?=h($row['licencia_tipo'] ?? '—')?></td>
<td><?=h($row['vigencia'] === null ? '—' : (new DateTimeImmutable($row['vigencia']))->format('d/m/Y'))?></td>
<td><span class="badge <?=match ($row['estado']) { 'vencido' => 'badge-late', 'vigente' => 'badge-ok', default => 'badge-muted' }?>"><?=h($statuses[$row['estado']])?></span></td>
</tr>
<?php endforeach; ?>
</tbody></table></section>
<?php endif; ?>
<?php endif; ?>
</main></body></html>
