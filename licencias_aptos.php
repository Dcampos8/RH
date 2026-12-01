<?php
declare(strict_types=1);
require_once __DIR__ . '/auth.php';
require_once __DIR__ . '/branding.php';
require_once __DIR__ . '/module_tabs.php';

require_permission('credentials_view');

$branding = branding_settings();
$today = new DateTimeImmutable('today');
$soon = $today->modify('+90 days')->format('Y-m-d');
$today = $today->format('Y-m-d');
$search = trim((string)($_GET['q'] ?? ''));
$type = (string)($_GET['tipo'] ?? '');
$status = (string)($_GET['estado'] ?? '');
if (($_GET['por_vencer'] ?? '') === '1' && in_array($type, ['licencia', 'apto'], true)) {
    $status = 'proximo';
}
$employeeTypes = ['3' => 'Operador', '2' => 'Taller', '1' => 'Oficina'];
$employeeType = (string)($_GET['empleado_tipo'] ?? '3');
if (!in_array($employeeType, ['', '3', '2', '1'], true)) $employeeType = '3';
$expiring = ['licencia' => 0, 'apto' => 0];
$types = ['licencia' => 'Licencia', 'apto' => 'Apto médico'];
$statuses = ['vencido' => 'Vencido', 'proximo' => 'Por vencer en 90 días', 'vigente' => 'Vigente', 'sin_fecha' => 'Sin vigencia registrada'];
$rows = [];
$error = '';

try {
    $stmt = db_admp24()->prepare(<<<'SQL'
WITH documentos AS (
    SELECT doc.id_empleado, doc.id_tipo_documento, doc.vigencia,
        CASE
            WHEN etiqueta.nombre COLLATE Latin1_General_100_CI_AI LIKE N'%apto%'
              OR etiqueta.nombre COLLATE Latin1_General_100_CI_AI LIKE N'%aptitud%' THEN 'apto'
            WHEN etiqueta.nombre COLLATE Latin1_General_100_CI_AI LIKE N'%licencia%' THEN 'licencia'
        END AS tipo
    FROM dbo.documentos_por_empleado doc
    LEFT JOIN dbo.documentos_por_tipo_empleado t ON t.id_tipo_documento = doc.id_tipo_documento
    CROSS APPLY (SELECT CONCAT(t.nombre, N' ', t.nombre_corto, N' ', doc.nombre) AS nombre) etiqueta
), ordenados AS (
    SELECT *, ROW_NUMBER() OVER (PARTITION BY id_empleado, tipo ORDER BY vigencia DESC, id_tipo_documento) AS orden
    FROM documentos WHERE tipo IS NOT NULL
)
SELECT e.id_empleado, LTRIM(RTRIM(e.nombre)) AS empleado, dep.departamento, tipos.tipo,
    NULLIF(LTRIM(RTRIM(CASE tipos.tipo WHEN 'licencia' THEN e.licencia ELSE e.apto END)), '') AS folio,
    CASE WHEN tipos.tipo = 'licencia' THEN e.licencia_tipo END AS licencia_tipo,
    CONVERT(char(10), d.vigencia, 23) AS vigencia
FROM dbo.cat_empleados e
LEFT JOIN dbo.cat_departamentos dep ON dep.id_departamento = e.id_departamento
CROSS JOIN (VALUES ('licencia'), ('apto')) tipos(tipo)
LEFT JOIN ordenados d ON d.id_empleado = e.id_empleado AND d.tipo = tipos.tipo AND d.orden = 1
WHERE e.estatus = 'A'
  AND (d.id_empleado IS NOT NULL OR NULLIF(LTRIM(RTRIM(CASE tipos.tipo WHEN 'licencia' THEN e.licencia ELSE e.apto END)), '') IS NOT NULL)
  AND (? = 0 OR e.tipo_empleado = ?)
  AND (e.nombre LIKE ? OR dep.departamento LIKE ? OR CONVERT(varchar(20), e.id_empleado) = ?)
ORDER BY CASE WHEN d.vigencia IS NULL THEN 1 ELSE 0 END, vigencia, empleado, e.id_empleado, tipos.tipo
SQL);
    $stmt->execute([(int)$employeeType, (int)$employeeType, '%' . $search . '%', '%' . $search . '%', $search]);
    while ($row = $stmt->fetch(PDO::FETCH_ASSOC)) {
        $expiration = $row['vigencia'];
        $state = match (true) {
            $expiration === null => 'sin_fecha',
            $expiration < $today => 'vencido',
            $expiration <= $soon => 'proximo',
            default => 'vigente',
        };
        if ($state === 'proximo') {
            ++$expiring[$row['tipo']];
        }
        if (($type !== '' && $type !== $row['tipo']) || ($status !== '' && $status !== $state)) continue;
        $rows[] = $row + ['estado' => $state];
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
