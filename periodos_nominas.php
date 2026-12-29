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
    $stmt=$pdo->prepare("SELECT p.idperiodo AS clave, CONVERT(char(10),p.fechainicio,23) AS inicio,
        CONVERT(char(10),p.fechafin,23) AS fin, NULLIF(CONVERT(char(10),p.fechaPago,23),'1899-12-30') AS pago,
        p.calculado, p.afectado,
        (SELECT DATEDIFF(day,MAX(a.fechafin),p.fechainicio)-1 FROM dbo.nom10002 a
         WHERE a.ejercicio=p.ejercicio AND a.idtipoperiodo=p.idtipoperiodo AND a.numeroperiodo=p.numeroperiodo-1) AS hueco,
        (SELECT COUNT_BIG(m.idperiodo) FROM dbo.nom10010 m WHERE m.idperiodo=p.idperiodo) AS dyh,
        (SELECT COUNT_BIG(s.idperiodo) FROM dbo.nom10025 s WHERE s.idperiodo=p.idperiodo) AS septimo
        FROM dbo.nom10002 p WHERE p.ejercicio=? AND p.idtipoperiodo=2 AND p.numeroperiodo=?");
    $stmt->execute([$year,$week]);
    $data=$stmt->fetchAll(PDO::FETCH_ASSOC);
    if (count($data)!==1) throw new RuntimeException($data?'Hay varios periodos coincidentes.':'No se encontró el periodo.');
    return $data[0];
}
function incidencias_periodo(PDO $pdo,int $periodo): array
{
    $stmt=$pdo->prepare("SELECT m.idempleado,e.codigoempleado,e.nombre,e.apellidopaterno,e.apellidomaterno,
        m.idtipoincidencia,t.descripcion,t.mnemonico,m.idtarjetaincapacidad,m.idtcontrolvacaciones,
        CONVERT(char(10),m.fecha,103) AS dia,m.valor,m.idmovtodyh
        FROM dbo.nom10010 m
        LEFT JOIN dbo.nom10001 e ON e.idempleado=m.idempleado
        LEFT JOIN dbo.nom10022 t ON t.idtipoincidencia=m.idtipoincidencia
        WHERE m.idperiodo=?
        ORDER BY e.codigoempleado,m.fecha,m.idmovtodyh");
    $stmt->execute([$periodo]);
    $groups=[];
    while ($m=$stmt->fetch(PDO::FETCH_ASSOC)) {
        $key=implode('|',[$m['idempleado'],$m['idtipoincidencia'],$m['idtarjetaincapacidad'],$m['idtcontrolvacaciones']]);
        if (!isset($groups[$key])) {
            $groups[$key]=[
                'codigo'=>$m['codigoempleado']??('ID '.$m['idempleado']),
                'nombre'=>trim(implode(' ',[$m['apellidopaterno'],$m['apellidomaterno'],$m['nombre']])),
                'tipo'=>($m['mnemonico']??('ID '.$m['idtipoincidencia'])).' · '.($m['descripcion']??'Sin descripción'),
                'incapacidad'=>$m['idtarjetaincapacidad'],'vacaciones'=>$m['idtcontrolvacaciones'],'items'=>[]
            ];
        }
        $groups[$key]['items'][]=$m;
    }
    return $groups;
}
?>
<!doctype html><html lang="es"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">
<title>Periodos semanales · RH</title><link rel="stylesheet" href="assets/app.css">
<style>.period-fields{display:flex;align-items:end;flex-wrap:wrap;gap:1rem}.period-fields label{display:grid;gap:.4rem}.period-list{overflow:auto;max-height:28rem}.period-list summary{cursor:pointer;color:var(--brand);font-weight:600}.period-list th{position:sticky;top:0;background:#eef3fa}.period-list td{vertical-align:top}</style></head>
<body class="portal-page" style="--brand:<?=h($branding['accent_color'])?>;--brand-dark:<?=h($branding['dark_color'])?>"><main>
<?php render_module_tabs('settings'); render_settings_tabs('contpaqi'); ?>
<h1>Periodos semanales</h1>
<section class="card"><a href="settings.php?tab=contpaqi">Volver al comparativo</a>
<p>Solo consulta · Periodos e incidencias de NOMIPAQ.</p>
<form class="period-fields"><label>Ejercicio<input type="number" name="ejercicio" min="2000" max="2100" value="<?=$year?>" required></label>
<label>Semana<input type="number" name="semana" min="1" max="54" value="<?=$week?>" required></label><button>Consultar ambas empresas</button></form></section>
<?php foreach(NOMINAS_EMPRESAS as $id=>[$empresa,$base]): ?>
<section class="card"><h2><?=h($empresa)?> · Semana <?=$week?> de <?=$year?></h2>
<?php try {
    $pdo=nominas_conexion($id,portal_database_config());
    $row=periodo_semanal($pdo,$year,$week);
} catch (RuntimeException|InvalidArgumentException $e) {
    echo '<p role="alert">'.h($e instanceof PDOException?nominas_diagnostico($e):$e->getMessage()).'</p>';
    if ($e instanceof PDOException && (int)($e->errorInfo[1]??0)===229) {
        echo '<p>En SSMS revisa los permisos de la cuenta de Nóminas con sql/periodos_lectura.sql para readonly.</p>';
    }
    echo '</section>';
    continue;
} ?>
<p>ID interno <?=h($row['clave'])?> · Inicio <?=h($row['inicio'])?> · Fin <?=h($row['fin'])?> · Pago <?=h($row['pago']?:'Sin fecha')?></p>
<p>Calculado · <?=h(['No','Sí'][$row['calculado']]??'Sin dato')?> · Afectado · <?=h(['No','Sí'][$row['afectado']]??'Sin dato')?></p>
<p>Días y horas vigentes (NOM10010) · <?=h($row['dyh'])?> registros<br>
Séptimo día (NOM10025) · <?=h($row['septimo'])?> registros</p>
<?php if ($row['afectado']): ?><p class="error">Periodo marcado como afectado en Nóminas.</p><?php endif ?>
<?php if ($row['hueco'] > 0): ?><p class="error">Hay <?=h($row['hueco'])?> días sin cubrir desde el periodo anterior.</p>
<?php elseif ($row['hueco'] < 0): ?><p class="error">Las fechas se superponen con el periodo anterior.</p><?php endif ?>
<?php if (!$row['dyh']): ?>
<p class="hint">Sin movimientos vigentes de días y horas en este periodo.</p>
<?php else: ?>
<h3>Incidencias por empleado</h3>
<?php try { $groups=incidencias_periodo($pdo,(int)$row['clave']); ?>
<div class="period-list"><table>
<thead><tr><th>Empleado</th><th>Incidencia</th><th>Tarjeta</th><th>Movimientos por fecha</th></tr></thead>
<tbody>
<?php foreach ($groups as $g): $items=$g['items']; ?>
<tr><td><strong><?=h($g['codigo'])?></strong><br><?=h($g['nombre'])?></td>
<td><?=h($g['tipo'])?></td>
<td><?php if ($g['incapacidad']): ?>Incapacidad #<?=h($g['incapacidad'])?><br><?php endif ?>
<?php if ($g['vacaciones']): ?>Vacaciones #<?=h($g['vacaciones'])?><?php endif ?>
<?=(!$g['incapacidad'] && !$g['vacaciones'])?'Sin tarjeta':''?></td>
<td><details><summary><?=count($items)?> · <?=h($items[0]['dia'])?><?=count($items)>1?' al '.h($items[count($items)-1]['dia']):''?></summary>
<?php foreach ($items as $item): ?><p><?=h($item['dia'])?> · Valor <?=h($item['valor'])?> · ID <?=h($item['idmovtodyh'])?></p><?php endforeach ?>
</details></td></tr>
<?php endforeach ?>
</tbody></table></div>
<?php } catch (PDOException $e) { ?>
<p role="alert"><?=h(nominas_diagnostico($e))?></p>
<?php if ((int)($e->errorInfo[1]??0)===229): ?><p>Para consultar incidencias revisa los permisos de readonly en sql/incidencias_periodos_lectura.sql.</p><?php endif ?>
<?php } endif ?>
</section>
<?php endforeach ?>
</main></body></html>
