<?php
declare(strict_types=1);
require_once __DIR__.'/auth.php';
require_permission('report_view');
require_once __DIR__.'/branding.php';
require_once __DIR__.'/module_tabs.php';
require_once __DIR__.'/attendance_report.php';
require_once __DIR__.'/contpaqi.php';
require_once __DIR__.'/jornada_calculo.php';

$branding=branding_settings();
$date=(string)($_GET['fecha'] ?? date('Y-m-d'));
$selected=DateTimeImmutable::createFromFormat('!Y-m-d',$date);
if (!$selected || $selected->format('Y-m-d')!==$date || $date<'2026-01-01' || $date>'9998-12-31') {
    http_response_code(400);
    exit('Selecciona una fecha válida desde 2026.');
}
$start=$selected->modify('monday this week');
$end=$start->modify('+6 days');
$from=$start->format('Y-m-d');
$to=$end->format('Y-m-d');
$limit=jornada_limite((int)$end->format('Y'));
$previousLimit=jornada_limite((int)$start->format('Y'));
$query=trim((string)($_GET['empleado']??''));
$admin=is_admin_user();
$format=$_GET['expediente']??'';
if ($format!=='') {
    require_admin();
    header('Cache-Control: private, no-store');
    if (!in_array($format,['pdf','json'],true)) { http_response_code(400); exit; }
}
$company=$admin ? (string)($_GET['empresa']??'') : '';
$onlyAlerts=isset($_GET['alertas']);
$groups=$companies=[];
$error=$warning='';
try {
    $report=build_attendance_report(db(),$start->modify('-6 days')->format('Y-m-d'),$to,['empleado'=>$query,'include_inactive_marks'=>true]);
    $groups=jornada_resumen($report['rows'],$start);
} catch (Throwable $e) {
    error_log('[Jornada semanal] '.$e->getCode());
    $error='No se pudo consultar CHECADOR.';
}
if ($admin && !$error) {
    try {
        foreach (NOMINAS_EMPRESAS as $id=>[$name]) {
            $catalog=nominas_catalogo($id,portal_database_config());
            if (!$catalog) throw new RuntimeException();
            foreach ($catalog as $item) {
                $key=nominas_numero($item['codigo']);
                if ($key && in_array($item['estado'],['A','R'],true)) $companies[$key][]=[$id,$item['puesto']];
            }
        }
    } catch (Throwable $e) {
        if ($format!=='' && $company!=='') {
            http_response_code(503);
            exit('No se pudo verificar la empresa. Reintenta cuando esté disponible Nóminas.');
        }
        $companies=[];
        $company='';
        $warning='Nóminas no disponible. Se muestra todo el Checador sin asignar empresas.';
    }
}
$exceeded=$review=0;
foreach ($groups as $id=>$g) {
    $matches=$companies[nominas_numero($g['pin'])]??[];
    $code=count($matches)===1 ? $matches[0][0] : 0;
    $over=$g['total']>$limit*3600;
    if (($company!=='' && (string)$code!==$company) || ($onlyAlerts && !$over && !$g['avisos'])) {
        unset($groups[$id]);
        continue;
    }
    $groups[$id]['empresa']=NOMINAS_EMPRESAS[$code][0]??'Sin confirmar';
    $groups[$id]['puesto']=$code ? $matches[0][1] : null;
    $groups[$id]['empresa_id']=$code;
    $exceeded+=(int)$over;
    $review+=(int)(bool)$g['avisos'];
}
if ($format!=='') {
    if ($error || !$groups) { http_response_code($error?503:422); exit($error?:'Sin empleados para exportar.'); }
    require_once __DIR__.'/expediente.php';
    try {
        $data=expediente_semanal(db(),$start,$groups,$report['rows'],[
            'empleado'=>$query,'empresa'=>$company,'solo_alertas'=>$onlyAlerts,
        ],portal_database_config()['patrones']??[]);
        $output=$format==='pdf' ? expediente_pdf($data) :
            json_encode($data,JSON_PRETTY_PRINT|JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR);
    } catch (Throwable $e) {
        error_log('[Expediente] '.get_class($e).' '.$e->getCode());
        http_response_code(503);
        exit('No se pudo generar el expediente. Verifica el historial rh_punch_history y los permisos de lectura.');
    }
    header('Content-Type: application/'.$format);
    header("Content-Disposition: attachment; filename=expediente_{$from}_{$to}.{$format}");
    echo $output;
    exit;
}
?>
<!doctype html><html lang="es"><head><meta charset="utf-8">
<meta name="viewport" content="width=device-width,initial-scale=1">
<title>Jornada semanal</title><link rel="stylesheet" href="assets/app.css"></head>
<body class="portal-page" style="--brand:<?=h($branding['accent_color'])?>"><main>
<?php render_module_tabs('checador'); ?>
<h1>Jornada semanal</h1>
<nav><a href="index.php?desde=<?=$from?>&amp;hasta=<?=$to?>">Reporte diario</a></nav>
<form class="filters" method="get">
<label>Fecha de la semana<input type="date" name="fecha" required min="2026-01-01" value="<?=h($date)?>"></label>
<label>Empleado o PIN<input name="empleado" value="<?=h($query)?>"></label>
<?php if ($admin): ?><label>Empresa actual<select name="empresa"><option value="">Todas</option>
<?php foreach (NOMINAS_EMPRESAS+[0=>['Sin confirmar']] as $id=>[$name]): ?>
<option value="<?=$id?>" <?=$company===(string)$id?'selected':''?>><?=h($name)?></option>
<?php endforeach; ?></select></label><?php endif; ?>
<label><input type="checkbox" name="alertas" <?=$onlyAlerts?'checked':''?>> Solo alertas</label>
<button>Consultar</button><a class="button button-secondary" href="jornada_semanal.php">Esta semana</a>
<?php if ($admin): ?>
<button name="expediente" value="pdf">Expediente PDF</button>
<button name="expediente" value="json">Expediente JSON</button>
<?php endif; ?></form>
<?php if ($admin): ?><p class="hint">El expediente usa los filtros seleccionados y requiere el historial protegido. Verifica identidad, razón social, descansos y horas antes de entregarlo.</p><?php endif; ?>
<?php if ($error): ?><p role="alert"><?=h($error)?></p><?php else: ?>
<section class="card"><h2><?=$start->format('d/m/Y')?> al <?=$end->format('d/m/Y')?> <?=date('Y-m-d')<=$to?'· Periodo sin cerrar':''?></h2>
<p><strong><?=$limit?> h de referencia ordinaria · <?=jornada_limite_extra((int)$start->format('Y'))?> h de referencia extra</strong> · <?=count($groups)?> empleados · <?=$exceeded?> sobre la referencia ordinaria · <?=$review?> con pendientes</p>
<p class="hint">Las extras estimadas incluyen tiempo posterior al fin programado e intervalos extra separados. En semanas de transición se usa la menor referencia de cada tipo. Abre los tiempos para ver las fechas de entrada.</p>
<p class="hint">La racha cuenta días consecutivos con turnos completos según la fecha de entrada, incluyendo hasta seis días previos. Desde el séptimo día revisa el descanso. Una marca faltante puede interrumpir el conteo. Estos avisos no autorizan pagos.</p>
<?php if ($previousLimit!==$limit): ?><p>Semana de transición de <?=$previousLimit?> a <?=$limit?> horas. Se usa la referencia menor como aviso preventivo. Revisa ambos periodos.</p><?php endif; ?>
<p class="hint">Se cuenta desde el inicio del turno o la entrada real, lo que ocurra después. Sin horario se toma la entrada. Se suman los intervalos extra separados. Los turnos se cortan a medianoche del lunes. La comida está incluida en el total y se muestra aparte. Se omiten intervalos sin cerrar. Revisa descansos, turnos y régimen aplicable antes de determinar horas extraordinarias.</p>
<?php if ($admin): ?><p class="hint">Empresa según el código vigente en Nóminas. Para semanas anteriores verifica la adscripción histórica.</p><?php endif; ?>
<?php if ($warning): ?><p role="alert"><?=h($warning)?></p><?php endif; ?></section>
<section class="card table-wrap"><table><thead><tr><th>Empleado</th><?php if ($admin): ?><th>Empresa actual</th><?php endif; ?><th>Tiempo trabajado</th><th>Comida detectada</th><th>Sobre referencia ordinaria</th><th>Extras estimadas</th><th>Racha máxima</th><th>Revisión</th></tr></thead><tbody>
<?php foreach ($groups as $g): $diff=$g['total']-$limit*3600; ?>
<tr><td><a href="index.php?<?=h(http_build_query(['desde'=>$from,'hasta'=>$to,'empleado'=>$g['pin']]))?>"><?=h($g['pin'].' · '.$g['nombre'])?></a><br><?=h($g['depto'])?></td>
<?php if ($admin): ?><td><?=h($g['empresa'])?></td><?php endif; ?>
<td><details><summary><?=jornada_horas($g['total'])?></summary><?=h(implode(' / ',$g['dias']) ?: 'Sin intervalos completos')?></details></td>
<td><?=$g['comida']?jornada_horas($g['comida']):'—'?></td>
<td><?php if ($diff>0): ?><span class="badge badge-late">+<?=jornada_horas($diff)?></span><?php else: ?>—<?php endif; ?></td>
<td><?php if ($g['extra']): ?><details><summary><?=jornada_horas($g['extra'])?></summary><?=h(implode(' / ',$g['turnos_extra']))?></details><?php else: ?>—<?php endif; ?></td>
<td><span class="badge <?=$g['racha']>=7?'badge-late':'badge-muted'?>"><?=$g['racha']?> días</span></td>
<td><?php if ($g['avisos']): ?><details><summary class="badge badge-late"><?=count($g['avisos'])?> pendientes</summary><ul><?php foreach ($g['avisos'] as $notice): ?><li><?=h($notice)?></li><?php endforeach; ?></ul></details><?php else: ?>—<?php endif; ?></td></tr>
<?php endforeach; ?></tbody></table><?php if (!$groups): ?><p>Sin resultados para estos filtros.</p><?php endif; ?></section>
<?php endif; ?></main></body></html>
