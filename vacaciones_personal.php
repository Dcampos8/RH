<?php
declare(strict_types=1);
require_once __DIR__ . '/auth.php';
require_once __DIR__ . '/branding.php';
require_once __DIR__ . '/module_tabs.php';

require_permission('vacations_view');

$branding = branding_settings();
$selected = filter_input(INPUT_GET, 'empleado', FILTER_VALIDATE_INT, ['options'=>['min_range'=>1]]) ?: 0;
$search = is_string($_GET['q'] ?? null) ? trim($_GET['q']) : '';
$employees = $balances = $requests = $payments = [];
$employee = null;
$error = '';
try {
    $pdo = db_admp24();
    $stmt = $pdo->prepare("SELECT e.id_empleado, LTRIM(RTRIM(e.nombre)) AS nombre, d.departamento,
        CONVERT(char(10), e.fecha_ingreso_t, 23) AS ingreso
        FROM dbo.cat_empleados e LEFT JOIN dbo.cat_departamentos d ON d.id_departamento = e.id_departamento
        WHERE e.estatus = 'A' AND (? = '' OR e.nombre LIKE ? OR d.departamento LIKE ? OR CONVERT(varchar(20), e.id_empleado) = ?)
        ORDER BY nombre, e.id_empleado");
    $stmt->execute([$search, '%' . $search . '%', '%' . $search . '%', $search]);
    $employees = $stmt->fetchAll(PDO::FETCH_UNIQUE | PDO::FETCH_ASSOC);
    $stmt->closeCursor();
    $employee = $employees[$selected] ?? null;
    if ($employee !== null) {
        $queries = [
            'balances' => 'SELECT anio_vigente, saldo_pendiente_pen FROM dbo.vacaciones_saldos WHERE id_empleado = ? ORDER BY anio_vigente DESC',
            'requests' => 'SELECT anio, CONVERT(char(10), fecha_solicitud, 23) AS solicitud,
                CONVERT(char(10), inicio_solicitado, 23) AS inicio, CONVERT(char(10), fin_solicitado, 23) AS fin,
                dias_solicitados, CONVERT(char(10), inicio_autorizado, 23) AS autorizado_desde,
                CONVERT(char(10), fin_autorizado, 23) AS autorizado_hasta, dias_autorizados, dias_gozar, dias_pagar, estatus
                FROM dbo.vacaciones_periodos WHERE id_empleado = ? ORDER BY inicio_solicitado DESC, fecha_solicitud DESC',
            'payments' => 'SELECT anio, CONVERT(char(10), fecha_pago, 23) AS fecha, monto_pago, observaciones
                FROM dbo.vacaciones_pagos WHERE id_empleado = ? ORDER BY fecha_pago DESC',
        ];
        foreach ($queries as $key => $sql) {
            $stmt = $pdo->prepare($sql);
            $stmt->execute([$selected]);
            ${$key} = $stmt->fetchAll(PDO::FETCH_NUM);
            $stmt->closeCursor();
        }
    }
} catch (Throwable $exception) {
    error_log('[Personal Vacaciones] ' . $exception->getMessage());
    $error = 'No se pudo consultar la ficha de vacaciones en ADMP24.';
}
?>
<!doctype html><html lang="es"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">
<title>Personal · Vacaciones</title><link rel="stylesheet" href="assets/app.css">
<style>
#vacation-print{display:none}
@media print {
  body.portal-page > main{padding:0}
  main > :not(#vacation-print){display:none!important}
  #vacation-print{display:block}
}
</style></head>
<body class="portal-page" style="--brand:<?=h($branding['accent_color'])?>;--brand-dark:<?=h($branding['dark_color'])?>"><main>
<?php render_module_tabs('vacations'); ?>
<h1>Personal · Vacaciones</h1>
<nav class="module-tabs" aria-label="Vacaciones"><a href="vacaciones_personal.php" aria-current="page">Personal activo</a><a href="vacaciones.php">Programación y Excel</a><a href="vacaciones_saldos.php">Saldos y movimientos del portal</a></nav>
<form method="get" class="filters"><label>Colaborador, departamento o ID<input name="q" type="search" value="<?=h($search)?>"></label><button>Buscar</button></form>
<?php if ($error): ?><p class="error" role="alert"><?=h($error)?></p><?php endif; ?>
<?php if ($employee === null): ?>
<section class="card table-wrap"><table><thead><tr><th>ID</th><th>Colaborador</th><th>Departamento</th><th>Ingreso</th></tr></thead><tbody>
<?php foreach ($employees as $id => $row): ?>
<tr><td><?=h($id)?></td><td><a href="?<?=h(http_build_query(['q'=>$search,'empleado'=>$id]))?>"><?=h($row['nombre'])?></a></td>
<td><?=h($row['departamento'] ?? '—')?></td><td><?=h($row['ingreso'] ?? '—')?></td></tr>
<?php endforeach; ?>
</tbody></table></section>
<?php else: ?>
<h2><?=h($employee['nombre'])?></h2>
<p><?=h($employee['departamento'] ?? '—')?> · ID <?=h($selected)?> · Ingreso <?=h($employee['ingreso'] ?? '—')?></p>
<p><a href="?<?=h(http_build_query(['q'=>$search]))?>">Volver al personal activo</a></p>
<?php foreach ([
    ['Saldos en ADMP24', ['Año vigente','Días pendientes'], $balances],
    ['Solicitudes en ADMP24', ['Periodo','Fecha de solicitud','Inicio solicitado','Fin solicitado','Días solicitados','Inicio autorizado','Fin autorizado','Días autorizados','Días a gozar','Días a pagar','Estatus'], $requests],
    ['Pagos en ADMP24', ['Periodo','Fecha de pago','Monto','Observaciones'], $payments],
] as [$title,$headers,$rows]): ?>
<section class="card table-wrap"><h2><?=h($title)?></h2>
<?php if (!$rows): ?><p>Sin registros.</p><?php else: ?>
<table><thead><tr><?php foreach ($headers as $label): ?><th><?=h($label)?></th><?php endforeach; ?><?php if ($title === 'Solicitudes en ADMP24'): ?><th>Formato</th><?php endif; ?></tr></thead><tbody>
<?php foreach ($rows as $row): ?><tr><?php foreach ($row as $value): ?><td><?=h($value ?? '—')?></td><?php endforeach; ?>
<?php if ($title === 'Solicitudes en ADMP24'): ?><td><button type="button" data-vacation-format="<?=h(json_encode([$row[0],$row[2],$row[3],$row[4]], JSON_INVALID_UTF8_SUBSTITUTE))?>">Imprimir solicitud</button></td><?php endif; ?></tr><?php endforeach; ?>
</tbody></table><?php endif; ?></section>
<?php endforeach; ?>
<section id="vacation-print"><h1>Solicitud de vacaciones</h1><p><?=h($branding['brand_name'])?></p><p><?=h($employee['nombre'])?> · ID <?=h($selected)?> · <?=h($employee['departamento'] ?? '')?></p><p id="vacation-print-dates"></p><p>Firma del colaborador ____________________</p><p>Autorización ____________________</p></section>
<script>
document.querySelectorAll('[data-vacation-format]').forEach(button => button.addEventListener('click', () => {
    const [period, start, end, days] = JSON.parse(button.dataset.vacationFormat);
    document.getElementById('vacation-print-dates').textContent = 'Periodo ' + period + ' · Del ' + start + ' al ' + end + ' · ' + days + ' días solicitados';
    window.print();
}));
</script>
<?php endif; ?>
</main></body></html>
