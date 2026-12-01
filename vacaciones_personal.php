<?php
declare(strict_types=1);
require_once __DIR__ . '/auth.php';
require_once __DIR__ . '/branding.php';
require_once __DIR__ . '/module_tabs.php';

require_permission('vacations_view');
require_once __DIR__ . '/vacation_admp.php';
$manage = has_permission('vacations_manage');

$branding = branding_settings();
$selected = filter_input(INPUT_GET, 'empleado', FILTER_VALIDATE_INT, ['options'=>['min_range'=>1]]) ?: 0;
$search = is_string($_GET['q'] ?? null) ? trim($_GET['q']) : '';
$employees = $balances = $requests = $payments = [];
$employee = null;
$enjoyedDates = [];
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
    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        require_permission('vacations_manage');
        if (!$employee || !hash_equals(csrf_token(), (string)($_POST['csrf'] ?? ''))) {
            throw new InvalidArgumentException('Selecciona un empleado activo y recarga el formulario.');
        }
        $pdo->beginTransaction();
        vacation_write_admp($pdo,$selected,(string)($_POST['action'] ?? ''),(int)$_SESSION['app_user_id'],(string)$_SESSION['app_username']);
        $pdo->commit();
        header('Location: vacaciones_personal.php?' . http_build_query(['empleado'=>$selected,'q'=>$search,'guardado'=>1]),true,303);
        exit;
    }
    if ($employee !== null) {
        $queries = [
            'balances' => 'SELECT anio_vigente, saldo_pendiente_pen, rh_correspondientes, rh_gozados_iniciales, rh_pagados_iniciales, rh_fecha_corte FROM dbo.vacaciones_saldos WHERE id_empleado = ? ORDER BY anio_vigente DESC',
            'requests' => 'SELECT anio, CONVERT(char(10), fecha_solicitud, 23) AS solicitud,
                CONVERT(char(10), inicio_solicitado, 23) AS inicio, CONVERT(char(10), fin_solicitado, 23) AS fin,
                dias_solicitados, CONVERT(char(10), inicio_autorizado, 23) AS autorizado_desde,
                CONVERT(char(10), fin_autorizado, 23) AS autorizado_hasta, dias_autorizados, dias_gozar, dias_pagar, CASE WHEN fecha_regreso IS NOT NULL AND rh_solicitud_id IS NOT NULL THEN \'Gozada\' ELSE estatus END, tipo_vacaciones, rh_solicitud_id
                FROM dbo.vacaciones_periodos WHERE id_empleado = ? ORDER BY inicio_solicitado DESC, fecha_solicitud DESC',
            'payments' => 'SELECT anio, CONVERT(char(10), fecha_pago, 23) AS fecha, monto_pago, observaciones, rh_dias_pagados
                FROM dbo.vacaciones_pagos WHERE id_empleado = ? ORDER BY fecha_pago DESC',
        ];
        foreach ($queries as $key => $sql) {
            $stmt = $pdo->prepare($sql);
            $stmt->execute([$selected]);
            ${$key} = $stmt->fetchAll(PDO::FETCH_NUM);
            $stmt->closeCursor();
        }
        $stmt = $pdo->prepare('SELECT p.rh_solicitud_id, CONVERT(char(10), g.fecha, 23) AS fecha
            FROM dbo.rh_vacaciones_dias_gozados g JOIN dbo.vacaciones_periodos p ON p.rh_solicitud_id=g.solicitud_id
            WHERE p.id_empleado=? ORDER BY g.fecha');
        $stmt->execute([$selected]);
        while ($day = $stmt->fetch(PDO::FETCH_ASSOC)) {
            $enjoyedDates[$day['rh_solicitud_id']][] = (new DateTimeImmutable($day['fecha']))->format('d/m/Y');
        }

    }
} catch (Throwable $exception) {
    if (isset($pdo) && $pdo->inTransaction()) $pdo->rollBack();
    error_log('[Personal Vacaciones] ' . $exception->getMessage());
    $error = $exception instanceof InvalidArgumentException ? $exception->getMessage() : 'No se pudo consultar o guardar en ADMP24. Verifica sql/vacations_admp24.sql.';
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
<nav class="module-tabs" aria-label="Vacaciones"><a href="vacaciones_personal.php" aria-current="page">Personal activo</a><a href="vacaciones.php">Programación y Excel</a></nav>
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
<?php if (isset($_GET['guardado']) && !$error): ?><p class="ok">Cambios guardados en ADMP24.</p><?php endif; ?>
<?php if ($manage): ?>
<section class="card"><h2>Capturar saldo inicial</h2><form method="post" class="filters">
<input type="hidden" name="csrf" value="<?=h(csrf_token())?>">
<label>Periodo<input name="anio" type="number" min="1900" max="9998" value="<?=h(date('Y'))?>" required></label>
<label>Fecha de corte<input name="corte" type="date" required></label>
<?php foreach (['correspondientes'=>'Correspondientes','gozados'=>'Gozados al corte','pagados'=>'Pagados al corte','pendientes'=>'Pendientes al corte'] as $key=>$label): ?>
<label><?=h($label)?><input name="<?=h($key)?>" type="number" min="0" max="100000" <?=$key === 'pendientes' ? 'required' : ''?>></label>
<?php endforeach; ?><button name="action" value="saldo">Guardar saldo</button></form></section>
<section class="card"><h2>Nueva solicitud</h2><form method="post" class="filters">
<input type="hidden" name="csrf" value="<?=h(csrf_token())?>">
<label>Periodo de saldo<input name="anio" type="number" min="1900" max="9998" value="<?=h(date('Y'))?>" required></label>
<label>Desde<input name="desde" type="date" required></label><label>Hasta<input name="hasta" type="date" required></label>
<label>Tipo de solicitud<select name="tipo" id="vacation-type" required>
<option value="GOCE">Goce</option><option value="PAGO">Pago</option><option value="MIXTO">Mixta</option>
</select></label>
<label>Días a gozar<input name="gozar" type="number" min="0" max="366" value="0" required></label>
<label>Días a pagar<input name="pagar" type="number" min="0" max="366" value="0" required></label>
<label>Observaciones<textarea name="observaciones" maxlength="250"></textarea></label>
<button name="action" value="solicitar">Guardar solicitud</button></form>
<p class="hint">Los días de goce se validan con las reglas de Vacaciones del Calendario laboral. En una solicitud mixta, indica por separado los días a gozar y los días a pagar.</p></section>
<?php endif; ?>
<?php foreach ([
    ['Saldos en ADMP24', ['Año vigente','Días pendientes','Correspondientes','Gozados al corte','Pagados al corte','Fecha de corte'], $balances],
    ['Solicitudes en ADMP24', ['Periodo','Fecha de solicitud','Inicio solicitado','Fin solicitado','Días solicitados','Inicio autorizado','Fin autorizado','Días autorizados','Días a gozar','Días a pagar','Estatus','Tipo'], $requests],
    ['Pagos en ADMP24', ['Periodo','Fecha de pago','Monto','Observaciones','Días pagados'], $payments],
] as [$title,$headers,$rows]): ?>
<section class="card table-wrap"><h2><?=h($title)?></h2>
<?php if (!$rows): ?><p>Sin registros.</p><?php else: ?>
<table><thead><tr><?php foreach ($headers as $label): ?><th><?=h($label)?></th><?php endforeach; ?><?php if ($title === 'Solicitudes en ADMP24'): ?><th>Fechas gozadas</th><th>Acciones</th><?php endif; ?></tr></thead><tbody>
<?php foreach ($rows as $row): ?><tr><?php foreach ($title === 'Solicitudes en ADMP24' ? array_slice($row,0,-1) : $row as $value): ?><td><?=h($value ?? '—')?></td><?php endforeach; ?>
<?php if ($title === 'Solicitudes en ADMP24'): ?>
<td><?=h(implode(', ', $enjoyedDates[$row[12] ?? ''] ?? []) ?: '—')?></td><td><button type="button" data-vacation-format="<?=h(json_encode([$row[0],$row[2],$row[3],$row[4],$row[8],$row[9]], JSON_INVALID_UTF8_SUBSTITUTE))?>">Imprimir solicitud</button>
<?php if (!empty($row[12])): ?><a class="button button-secondary" href="vacaciones_formato.php?id=<?=h($row[12])?>">Descargar formato Excel</a><?php endif; ?>
<?php if ($manage && !empty($row[12]) && in_array($row[10], ['P','A'],true)): ?>
<?php if ($row[10] === 'P' || (int)$row[8] > 0): ?>
<form method="post" class="filters"><input type="hidden" name="csrf" value="<?=h(csrf_token())?>"><input type="hidden" name="solicitud" value="<?=h($row[12])?>">
<?php if ($row[10] === 'P'): ?>
<?php if ((int)$row[9] > 0): ?><label>Monto pagado<input name="monto" type="number" min="0.01" step="0.01" required></label><label>Fecha de pago<input name="fecha_pago" type="date" required></label><?php endif; ?>
<button name="action" value="autorizar">Autorizar</button>
<?php else: ?>
<details><summary>Registrar fechas gozadas</summary>
<?php for ($day = 1; $day <= (int)$row[8]; ++$day): ?>
<label>Día <?=h($day)?><input type="date" name="dias_gozados[]" min="<?=h($row[5])?>" max="<?=h(min($row[6], date('Y-m-d')))?>" required></label>
<?php endfor; ?>
<button name="action" value="gozada">Guardar fechas gozadas</button>
</details>
<?php endif; ?>
</form>
<?php endif; ?>
<?php if ($row[10] === 'P'): ?>
<form method="post" class="filters"><input type="hidden" name="csrf" value="<?=h(csrf_token())?>"><input type="hidden" name="solicitud" value="<?=h($row[12])?>">
<label>Motivo<input name="motivo" maxlength="200" required></label><button name="action" value="cancelar">Cancelar solicitud</button></form>
<?php endif; ?>
<?php endif; ?></td><?php endif; ?></tr><?php endforeach; ?>
</tbody></table><?php endif; ?></section>
<?php endforeach; ?>
<section id="vacation-print"><h1>Solicitud de vacaciones</h1><p><?=h($branding['brand_name'])?></p><p><?=h($employee['nombre'])?> · ID <?=h($selected)?> · <?=h($employee['departamento'] ?? '')?></p><p id="vacation-print-dates"></p><p>Firma del colaborador ____________________</p><p>Autorización ____________________</p></section>
<script>
const vacationType = document.getElementById('vacation-type');
if (vacationType) {
    const updateDays = () => {
        for (const [name, inactiveType] of [['gozar', 'PAGO'], ['pagar', 'GOCE']]) {
            const field = vacationType.form.elements[name];
            const inactive = vacationType.value === inactiveType;
            field.readOnly = inactive;
            field.min = inactive ? '0' : '1';
            if (inactive) field.value = '0';
        }
    };
    vacationType.addEventListener('change', updateDays);
    updateDays();
}
document.querySelectorAll('[data-vacation-format]').forEach(button => button.addEventListener('click', () => {
    const [period, start, end, days, enjoy, pay] = JSON.parse(button.dataset.vacationFormat);
    document.getElementById('vacation-print-dates').textContent = 'Periodo ' + period + ' · Del ' + start + ' al ' + end + ' · ' + days + ' días solicitados · Goce: ' + (enjoy ?? '—') + ' · Pago: ' + (pay ?? '—');
    window.print();
}));
</script>
<?php endif; ?>
</main></body></html>
