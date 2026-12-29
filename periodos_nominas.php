<?php
declare(strict_types=1);
require_once __DIR__.'/auth.php';
require_admin();
require_once __DIR__.'/module_tabs.php';
require_once __DIR__.'/contpaqi.php';
require_once __DIR__.'/branding.php';
$branding=branding_settings();
$year=max(2000,min(2100,(int)($_GET['ejercicio']??2027)));
$week=max(1,min(54,(int)($_GET['semana']??3)));
function periodo_semanal(PDO $pdo,int $year,int $week): array
{
    $columns=$pdo->query("SELECT LOWER(COLUMN_NAME) FROM INFORMATION_SCHEMA.COLUMNS
        WHERE TABLE_SCHEMA='dbo' AND TABLE_NAME='nom10002'")->fetchAll(PDO::FETCH_COLUMN);
    $select=[];
    foreach (['id'=>['idperiodo'],'numero'=>['numeroperiodo','numperiodo','periodo'],
        'inicio'=>['fechainicio','fechainicial'],'fin'=>['fechafin','fechafinal'],'pago'=>['fechapago','fechadepago']] as $key=>$choices) {
        $found=array_intersect($choices,$columns);
        if (!$found) throw new RuntimeException("Falta verificar el campo de $key o el acceso de lectura a NOM10002.");
        $select[$key]='['.reset($found).']';
    }
    $stmt=$pdo->prepare("SELECT {$select['id']} AS clave, CONVERT(char(10),{$select['inicio']},23) AS inicio,
        CONVERT(char(10),{$select['fin']},23) AS fin, CONVERT(char(10),{$select['pago']},23) AS pago
        FROM dbo.nom10002 WHERE ejercicio=? AND idtipoperiodo=2 AND {$select['numero']}=?");
    $stmt->execute([$year,$week]);
    $data=$stmt->fetchAll(PDO::FETCH_ASSOC);
    if (count($data)!==1) throw new RuntimeException($data?'Hay varios periodos coincidentes.':'No se encontró el periodo.');
    return $data[0];
}
?>
<!doctype html><html lang="es"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">
<title>Periodos semanales · RH</title><link rel="stylesheet" href="assets/app.css">
<style>.period-fields{display:flex;align-items:end;flex-wrap:wrap;gap:1rem}.period-fields label{display:grid;gap:.4rem}.period-preview{margin-top:1rem;padding:1rem;background:#edf5fc;border-radius:10px}</style></head>
<body class="portal-page" style="--brand:<?=h($branding['accent_color'])?>;--brand-dark:<?=h($branding['dark_color'])?>"><main>
<?php render_module_tabs('settings'); render_settings_tabs('contpaqi'); ?>
<h1>Periodos semanales</h1>
<section class="card"><a href="settings.php?tab=contpaqi">Volver al comparativo</a>
<p>Solo vista previa. La escritura en NOMIPAQ está deshabilitada mientras se revisan los movimientos asociados.</p>
<form class="period-fields"><label>Ejercicio<input type="number" name="ejercicio" min="2000" max="2100" value="<?=$year?>" required></label>
<label>Semana<input type="number" name="semana" min="1" max="54" value="<?=$week?>" required></label><button>Consultar ambas empresas</button></form></section>
<?php foreach(NOMINAS_EMPRESAS as $id=>[$empresa,$base]): ?>
<section class="card"><h2><?=h($empresa)?> · Semana <?=$week?> de <?=$year?></h2>
<?php try {
    $row=periodo_semanal(nominas_conexion($id,portal_database_config()),$year,$week);
} catch (RuntimeException|InvalidArgumentException $e) {
    echo '<p role="alert">'.h($e instanceof PDOException?nominas_diagnostico($e):$e->getMessage()).'</p>';
    echo '<p>Revisa el diagnóstico en SSMS con sql/diagnostico_periodos.sql para la semana 3 de 2027.</p></section>';
    continue;
} ?>
<p>ID interno <?=h($row['clave'])?> · Inicio <?=h($row['inicio'])?> · Fin <?=h($row['fin'])?> · Pago <?=h($row['pago']?:'Sin fecha')?></p>
<form class="period-fields proposal">
<label>Propuesta<select name="accion"><option value="edit">Editar fechas</option><option value="delete">Eliminar periodo</option></select></label>
<?php foreach(['inicio'=>'Inicio','fin'=>'Fin','pago'=>'Pago'] as $key=>$label): ?>
<label><?=$label?><input type="date" name="<?=$key?>" value="<?=h($row[$key])?>" <?=$key==='pago'?'':'required'?>></label>
<?php endforeach ?>
<button>Vista previa</button></form><p class="period-preview" aria-live="polite" hidden></p></section>
<?php endforeach ?>
</main><script>
for(const form of document.querySelectorAll('.proposal')){
 const preview=form.nextElementSibling, fields=form.querySelectorAll('input');
 form.oninput=()=>{preview.hidden=true; for(const field of fields)field.disabled=form.elements.accion.value==='delete'};
 form.onsubmit=event=>{
  event.preventDefault();
  const {accion,inicio,fin,pago}=form.elements;
  preview.hidden=false;
  preview.textContent=accion.value==='delete'?'Se eliminaría el periodo completo. Falta verificar sus movimientos.':
   inicio.value>fin.value?'El inicio debe ser anterior o igual al fin.':
   'Propuesta del '+inicio.value+' al '+fin.value+' con pago '+(pago.value||'sin fecha')+'.';
  preview.textContent+=' No se guardó ningún cambio.';
 };
}
</script></body></html>
