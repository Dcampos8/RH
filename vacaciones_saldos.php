<?php
declare(strict_types=1);
require_once __DIR__ . '/auth.php';
require_once __DIR__ . '/branding.php';
require_once __DIR__ . '/module_tabs.php';
require_once __DIR__ . '/vacation_balances.php';
require_permission('vacations_view');

$manage = has_permission('vacations_manage');
$period = filter_input(INPUT_GET, 'periodo', FILTER_VALIDATE_INT, ['options'=>['min_range'=>1900,'max_range'=>9998]]) ?: (int)date('Y');
$employees = $balances = $moves = [];
$error = '';
$branding = branding_settings();
try {
    $pdo = db();
    $employees = vacation_employees();
    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        require_permission('vacations_manage');
        if (!hash_equals(csrf_token(), (string)($_POST['csrf'] ?? ''))) throw new InvalidArgumentException('La sesión del formulario venció.');
        $action = (string)($_POST['action'] ?? '');
        $actor = (int)$_SESSION['app_user_id'];
        $pdo->beginTransaction();
        if ($action === 'importar') {
            vacation_import($pdo,$employees,$_FILES['csv'] ?? [],$actor);
        } else {
            vacation_move($pdo,$action,$actor,$employees);
        }
        $pdo->commit();
        header('Location: vacaciones_saldos.php?periodo=' . $period . '&guardado=1',true,303);
        exit;
    }
    $stmt = $pdo->prepare("SELECT o.*, COALESCE(SUM(CASE WHEN m.status='programada' THEN m.days END),0) AS scheduled,
        COALESCE(SUM(CASE WHEN m.status='gozada' THEN m.days END),0) AS enjoyed_new,
        COALESCE(SUM(CASE WHEN m.status='pagada' THEN m.days END),0) AS paid_new
        FROM dbo.rh_vacation_opening o LEFT JOIN dbo.rh_vacation_movements m ON m.employee_id=o.employee_id AND m.period=o.period
        WHERE o.period=? GROUP BY o.employee_id,o.period,o.cutoff,o.entitled,o.enjoyed,o.paid,o.remaining,o.created_by,o.created_at
        ORDER BY o.employee_id");
    $stmt->execute([$period]);
    $balances = $stmt->fetchAll(PDO::FETCH_ASSOC);
    $stmt->closeCursor();
    $stmt = $pdo->prepare('SELECT * FROM dbo.rh_vacation_movements WHERE period=? ORDER BY starts_on DESC,id DESC');
    $stmt->execute([$period]);
    $moves = $stmt->fetchAll(PDO::FETCH_ASSOC);
} catch (Throwable $exception) {
    if (isset($pdo) && $pdo->inTransaction()) $pdo->rollBack();
    error_log('[Saldos Vacaciones] ' . $exception->getMessage());
    $error = $exception instanceof InvalidArgumentException ? $exception->getMessage() : 'No se pudieron consultar o guardar los saldos. Verifica sql/vacations_permissions.sql y el acceso a ADMP24.';
}
?>
<!doctype html><html lang="es"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>Saldos de vacaciones</title><link rel="stylesheet" href="assets/app.css"></head>
<body class="portal-page" style="--brand:<?=h($branding['accent_color'])?>;--brand-dark:<?=h($branding['dark_color'])?>"><main>
<?php render_module_tabs('vacations'); ?>
<h1>Saldos de vacaciones</h1>
<nav class="module-tabs" aria-label="Vacaciones"><a href="vacaciones_personal.php">Personal activo</a><a href="vacaciones.php">Programación y Excel</a><a href="vacaciones_saldos.php" aria-current="page">Saldos y movimientos</a></nav>
<?php if ($error): ?><p class="error" role="alert"><?=h($error)?></p><?php elseif (isset($_GET['guardado'])): ?><p class="ok">Cambios guardados.</p><?php endif; ?>
<form method="get" class="filters"><label>Año del saldo<input type="number" name="periodo" min="1900" max="9998" value="<?=h($period)?>" required></label><button>Consultar</button></form>
<?php if ($manage): ?>
<section class="card"><h2>Cargar saldos iniciales</h2>
<p>Guarda el Excel como CSV UTF-8. Usa la fecha de corte en formato AAAA-MM-DD y el saldo pendiente que ya trae el archivo.</p>
<p><a download="saldos_vacaciones.csv" href="data:text/csv;charset=utf-8,id_empleado%2Cperiodo%2Cfecha_corte%2Ccorrespondientes%2Cgozados%2Cpagados%2Cpendientes%0A">Descargar plantilla CSV</a></p>
<form method="post" enctype="multipart/form-data" class="filters">
<input type="hidden" name="csrf" value="<?=h(csrf_token())?>"><input type="hidden" name="action" value="importar">
<label>Archivo CSV<input type="file" name="csv" accept=".csv,text/csv" required></label><button>Importar saldos</button></form>
</section>
<?php if ($balances): ?><section class="card"><h2>Registrar movimiento</h2>
<form method="post" class="filters">
<input type="hidden" name="csrf" value="<?=h(csrf_token())?>"><input type="hidden" name="period" value="<?=h($period)?>">
<label>Colaborador<select name="employee_id" required><option value="">Selecciona</option>
<?php foreach ($balances as $balance): $id = $balance['employee_id']; ?>
<option value="<?=h($id)?>"><?=h(($employees[$id]['nombre'] ?? '') . ' · ' . $id)?></option>
<?php endforeach; ?></select></label>
<label>Tipo<select name="action"><option value="programada">Programar vacaciones</option><option value="gozada">Registrar días gozados</option><option value="pagada">Registrar días pagados</option></select></label>
<label>Desde<input type="date" name="desde" required></label><label>Hasta<input type="date" name="hasta" required></label>
<label>Días a descontar<input type="number" name="days" min="1" max="366" required></label><button>Guardar movimiento</button></form>
</section><?php endif; ?>
<?php endif; ?>
<section class="card table-wrap"><h2>Saldos</h2><table><thead><tr><th>Colaborador</th><th>Corte</th><th>Correspondientes</th><th>Pendientes al corte</th><th>Programados</th><th>Gozados</th><th>Pagados</th><th>Disponibles</th></tr></thead><tbody>
<?php foreach ($balances as $balance): ?><tr>
<td><?=h($employees[$balance['employee_id']]['nombre'] ?? $balance['employee_id'])?></td><td><?=h($balance['cutoff'])?></td><td><?=h($balance['entitled'])?></td><td><?=h($balance['remaining'])?></td><td><?=h($balance['scheduled'])?></td>
<td><?=h((int)$balance['enjoyed'] + (int)$balance['enjoyed_new'])?></td><td><?=h((int)$balance['paid'] + (int)$balance['paid_new'])?></td>
<td><?=h((int)$balance['remaining'] - (int)$balance['scheduled'] - (int)$balance['enjoyed_new'] - (int)$balance['paid_new'])?></td>
</tr><?php endforeach; ?></tbody></table></section>
<section class="card table-wrap"><h2>Historial de movimientos</h2><table><thead><tr><th>Colaborador</th><th>Desde</th><th>Hasta</th><th>Días</th><th>Estado</th><?php if ($manage): ?><th>Acciones</th><?php endif; ?></tr></thead><tbody>
<?php foreach ($moves as $move): ?><tr><td><?=h($employees[$move['employee_id']]['nombre'] ?? $move['employee_id'])?></td><td><?=h($move['starts_on'])?></td><td><?=h($move['ends_on'])?></td><td><?=h($move['days'])?></td><td><?=h(ucfirst($move['status']))?></td>
<?php if ($manage): ?><td><?php if ($move['status'] === 'programada'): ?><form method="post"><input type="hidden" name="csrf" value="<?=h(csrf_token())?>"><input type="hidden" name="id" value="<?=h($move['id'])?>"><button name="action" value="gozar">Marcar como gozada</button> <button name="action" value="cancelar">Cancelar</button></form><?php endif; ?></td><?php endif; ?>
</tr><?php endforeach; ?></tbody></table></section>
</main></body></html>
