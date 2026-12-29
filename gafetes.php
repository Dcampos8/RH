<?php
declare(strict_types=1);
require_once __DIR__.'/auth.php';
require_admin();
require_once __DIR__.'/branding.php';
require_once __DIR__.'/module_tabs.php';
require_once __DIR__.'/overtime_helpers.php';
header('Cache-Control: private, no-store');
$branding=branding_settings();
$staff=[];
$person=null;
$error='';
try {
    $db=db_admp24();
    [$id,$name]=overtime_employee_columns(true);
    $staff=$db->query("SELECT $id AS numero,$name AS empleado FROM dbo.cat_empleados e WHERE e.estatus='A' ORDER BY empleado")->fetchAll(PDO::FETCH_ASSOC);
    if ($_SERVER['REQUEST_METHOD']==='POST') {
        if (!hash_equals(csrf_token(),(string)($_POST['csrf']??''))) { http_response_code(403); exit('Recarga la página.'); }
        $columns=array_change_key_case(portal_table_schema($db,'admp','cat_empleados'));
        $fields=[];
        foreach ([
            'rfc'=>['rfc'],'nss'=>['imss','nss','numero_imss','no_imss','num_imss','numero_seguro_social'],
            'sangre'=>['grupo_sanguineo','tipo_sangre','tipo_de_sangre','sangre'],
            'contacto'=>['contacto_emergencia','nombre_emergencia','avisar_a','contacto_en_caso_de_emergencia'],
            'telefono'=>['telefono_emergencia','tel_emergencia','telefono_contacto_emergencia']
        ] as $key=>$options) {
            $col=array_values(array_intersect($options,array_keys($columns)))[0]??null;
            $fields[]=($col?"CONVERT(nvarchar(200),e.[$col])":"NULL")." AS $key";
        }
        $q=$db->prepare("SELECT TOP (2) $id AS numero,$name AS empleado,d.departamento,".implode(',',$fields)."
            FROM dbo.cat_empleados e LEFT JOIN dbo.cat_departamentos d ON e.id_departamento=d.id_departamento
            WHERE e.estatus='A' AND $id=?");
        $q->execute([(string)($_POST['numero']??'')]);
        $found=$q->fetchAll(PDO::FETCH_ASSOC);
        if (count($found)!==1) throw new DomainException('Selecciona un empleado activo con número único.');
        $person=$found[0];
    }
} catch (Throwable $e) {
    error_log('[Gafetes] '.$e->getCode());
    $error=$e instanceof DomainException?$e->getMessage():'No se pudo consultar el catálogo activo de ADMP24.';
}
?>
<!doctype html><html lang="es"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">
<title>Gafete de personal</title><link rel="stylesheet" href="assets/app.css"><link rel="stylesheet" href="assets/gafete.css"></head>
<body class="portal-page" style="--brand:<?=h($branding['accent_color'])?>"><main>
<?php render_module_tabs('credentials'); ?>
<h1>Gafetes de personal</h1>
<form method="post" class="filters" autocomplete="off">
<input type="hidden" name="csrf" value="<?=h(csrf_token())?>">
<label>Empleado activo de ADMP24<input name="numero" list="personal" placeholder="Busca por nombre o número" required value="<?=h($person['numero']??'')?>"></label>
<datalist id="personal"><?php foreach ($staff as $s): ?><option value="<?=h($s['numero'])?>"><?=h($s['empleado'])?></option><?php endforeach; ?></datalist>
<button>Cargar empleado</button><a class="button button-secondary" href="licencias_aptos.php">Volver</a></form>
<?php if ($error): ?><p role="alert"><?=h($error)?></p><?php endif; ?>
<?php if ($person): ?>
<div class="badge-layout">
<section class="card"><h2>Datos para impresión</h2>
<p class="hint">Verifica los campos antes de imprimir. Los cambios y las imágenes solo se usan en esta página.</p>
<form id="badge-editor" autocomplete="off">
<?php foreach (['empleado'=>'Nombre completo','numero'=>'N.º de nómina','departamento'=>'Departamento','area'=>'Texto vertical','rfc'=>'RFC','nss'=>'NSS','sangre'=>'Grupo sanguíneo','contacto'=>'Contacto de emergencia','telefono'=>'Teléfono de emergencia'] as $key=>$label): ?>
<label><?=$label?><input data-field="<?=$key?>" maxlength="<?=$key==='area'?18:100?>" value="<?=h(trim((string)($person[$key]??($key==='area'?'OPERACIONES':''))))?>" <?=$key==='numero'?'readonly':''?> required></label>
<?php endforeach; ?>
<label>Fotografía<input type="file" id="photo" accept="image/jpeg,image/png,image/webp" required></label>
<label>Ajustar altura del retrato<input type="range" id="crop" min="0" max="100" value="50"></label>
<label>Logo vertical original (opcional)<input type="file" id="logo" accept="image/png,image/jpeg,image/webp"></label>
<label>Ancho en mm<input type="number" id="width" min="40" max="70" step=".01" value="53.98" required></label>
<label>Alto en mm<input type="number" id="height" min="60" max="110" step=".01" value="85.60" required></label>
<label>Impresión<select id="print-mode"><option value="pair">Ambas caras juntas</option><option value="duplex">Doble cara · 2 páginas</option><option value="front">Solo frente</option><option value="back">Solo reverso</option></select></label>
<button>Imprimir o guardar PDF</button>
</form></section>
<section class="card badge-preview"><h2>Vista previa</h2>
<p>Usa papel carta, orientación vertical y escala 100 %. Desactiva encabezados y pies de página. Para doble cara, elige giro por el borde largo.</p>
<?php require __DIR__.'/gafete_diseno.php'; ?>
<p class="hint">Recorta por el contorno negro. Confirma las medidas con una impresión de prueba y verifica la vigencia de los textos institucionales.</p>
<p id="badge-info" role="status"></p>
</section></div><script src="assets/gafete.js"></script>
<?php endif; ?></main></body></html>
