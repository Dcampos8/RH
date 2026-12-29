<?php
declare(strict_types=1);
require_once __DIR__.'/auth.php';
require_admin();
require_once __DIR__.'/branding.php';
require_once __DIR__.'/module_tabs.php';
require_once __DIR__.'/contpaqi.php';
require_once __DIR__.'/overtime_helpers.php';
$branding=branding_settings();
$rows=$errors=$catalogos=[];
$consultar=isset($_GET['consultar']);
if ($consultar) {
    foreach (NOMINAS_EMPRESAS as $id=>[$empresa,$base]) {
        try {
            $catalogos[$id]=nominas_catalogo($id,portal_database_config());
            if (!$catalogos[$id]) $errors[]="$empresa devolvió un catálogo vacío.";
        } catch (InvalidArgumentException $e) {
            $errors[]=$e->getMessage();
            break;
        } catch (PDOException $e) {
            $errors[]="$empresa ($base) · ".nominas_diagnostico($e);
        }
    }
    if (!$errors) {
        try {
            $locales=db()->query("SELECT e.emp_pin AS codigo, e.emp_firstname AS nombre,
                e.emp_lastname AS apellidopaterno, e.emp_active AS estado, d.dept_name AS departamento
                FROM dbo.hr_employee e LEFT JOIN dbo.hr_department d ON d.id=e.emp_dept")->fetchAll(PDO::FETCH_ASSOC);
            $rows=nominas_comparar($catalogos,$locales);
        } catch (PDOException $e) {
            $errors[]='No se pudo consultar RH. SQLSTATE '.$e->getCode();
        }
    }
}
$sistema=null;
if ($rows) {
    try {
        [$idSistema]=overtime_employee_columns(true);
        $consulta=db_admp24()->query("SELECT $idSistema AS codigo, e.estatus FROM dbo.cat_empleados AS e");
        $sistema=nominas_estados_sistema($consulta);
    } catch (RuntimeException $e) {
        $errors[]='No se pudo consultar ADMP24. El comparativo de Nóminas y Checador sigue disponible.';
    }
}
$counts=array_count_values(array_column($rows,'resultado'));
ksort($counts);
?>
<!doctype html><html lang="es"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">
<title>Comparativo de Nóminas · RH</title><link rel="stylesheet" href="assets/app.css">
<style>
.nom-filters{display:flex;flex-wrap:wrap;gap:1rem;margin:1rem 0}
.nom-filters label{display:grid;gap:.25rem}
.nom-list{overflow:auto;max-height:65vh}.nom-list th{position:sticky;top:0}
.nom-list tr[hidden]{display:none}.nom-list td{vertical-align:top;min-width:8rem}
.nom-list small{display:block;margin-top:.35rem}
</style></head>
<body class="portal-page" style="--brand:<?=h($branding['accent_color'])?>;--brand-dark:<?=h($branding['dark_color'])?>"><main>
<?php render_module_tabs('settings'); ?><h1>Configuración</h1><?php render_settings_tabs('contpaqi'); ?>
<section class="card"><h2>Periodos semanales</h2>
<p>Consulta fechas, movimientos y tarjetas de incidencias por empleado. Solo lectura.</p>
<a class="button" href="periodos_nominas.php">Revisar periodos</a></section>
<section class="card"><h2>Comparar empleados con CONTPAQi Nóminas</h2>
<p>Se compara Nóminas con Checador por número de empleado, sin contar ceros iniciales. Sistema muestra el estatus en ADMP24 y no afecta el resultado.</p>
<?php foreach (NOMINAS_EMPRESAS as $id=>[$empresa,$base]): ?>
<p><strong><?=h($empresa)?></strong> · <?=h($base)?>
<?php if (isset($catalogos[$id])): $states=array_count_values(array_map('trim',array_column($catalogos[$id],'estado'))); ?>
 · <?=count($catalogos[$id])?> registros · A: <?=$states['A']??0?> · R: <?=$states['R']??0?> · B: <?=$states['B']??0?>
<?php endif ?></p>
<?php endforeach ?>
<form method="get" action="settings.php"><input type="hidden" name="tab" value="contpaqi">
<button name="consultar" value="1">Probar conexión y comparar</button></form>
<?php foreach ($errors as $error): ?><p class="error"><?=h($error)?></p><?php endforeach ?>
</section>
<?php if ($rows): ?>
<section class="card">
<div class="nom-filters">
<label>Empresa<select id="empresa"><option value="">Todas</option>
<?php foreach(NOMINAS_EMPRESAS as $id=>[$empresa]): ?><option value="<?=$id?>"><?=h($empresa)?></option><?php endforeach ?>
<option value="0">Sin empresa en Nóminas</option></select></label>
<label>Resultado<select id="resultado"><option value="">Todos</option>
<?php foreach($counts as $label=>$count): ?><option value="<?=h($label)?>"><?=h($label)?> (<?=$count?>)</option><?php endforeach ?></select></label>
<label>Buscar<input id="buscar" type="search" placeholder="Número, nombre o puesto"></label>
</div>
<p class="hint">A y R se consideran vigentes. «Revisar baja» indica que Checador tiene un PIN activo sin registro vigente en estas empresas. Verifica la identidad antes de tomar decisiones.</p>
<p id="total" aria-live="polite"></p>
<div class="nom-list"><table><thead><tr><th>Resultado</th><th>Empresa y código</th><th>Nóminas</th><th>Checador</th><th>Sistema</th><th>Puesto</th><th>Periodo</th></tr></thead>
<tbody><?php foreach($rows as $r): $local=$r['local']; ?>
<tr data-company="<?=$r['empresa']?>" data-status="<?=h($r['resultado'])?>">
<td><strong><?=h($r['resultado'])?></strong><small><?=h($r['motivos'])?></small></td>
<td><?=h(NOMINAS_EMPRESAS[$r['empresa']][0]??'Solo Checador')?><small><?=h($r['codigo'])?></small></td>
<td><?=h($r['empresa'] ? $r['nombre_completo'].' · '.$r['estado'] : '—')?><small><?=h($r['empresa'] ? $r['departamento'] : '')?></small></td>
<td><?=h($local ? $local['codigo'].' · '.$local['nombre_completo'] : '—')?><small><?=h($local['departamento']??'')?></small></td>
<td><?=h($sistema===null ? 'No disponible' : ($sistema[nominas_numero($r['codigo'])]??'Sin registro'))?></td>
<td><?=h($r['puesto']??'—')?></td><td><?=h($r['periodo']??'—')?><?php if(isset($r['dias'])): ?><small><?=h($r['dias'])?> días configurados</small><?php endif ?></td>
</tr><?php endforeach ?></tbody></table></div></section>
<script>
const [company,statusFilter,query]=document.querySelectorAll('.nom-filters select,.nom-filters input')
const entries=Array.from(document.querySelectorAll('.nom-list tbody tr'),tr=>[tr,tr.textContent.toLowerCase()])
function filterEmployees(){
    let n=0
    const term=query.value.trim().toLowerCase()
    for(const [tr,text] of entries){
        tr.hidden=!!((company.value && company.value!==tr.dataset.company) ||
            (statusFilter.value && statusFilter.value!==tr.dataset.status) || !text.includes(term))
        if(!tr.hidden)n++
    }
    document.getElementById('total').textContent=n+' registros visibles'
}
document.querySelector('.nom-filters').addEventListener('input',filterEmployees)
filterEmployees()
</script>
<?php endif ?></main></body></html>
