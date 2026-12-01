<?php
declare(strict_types=1);
require_once __DIR__ . '/auth.php';
require_once __DIR__ . '/branding.php';
require_once __DIR__ . '/module_tabs.php';
require_once __DIR__ . '/vacation_balances.php';
require_permission('vacations_view');
if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    header('Location: vacaciones_personal.php', true, 303);
    exit;
}

$period = filter_input(INPUT_GET, 'periodo', FILTER_VALIDATE_INT, ['options'=>['min_range'=>1900,'max_range'=>9998]]) ?: (int)date('Y');
$employees = $balances = $moves = [];
$error = '';
$branding = branding_settings();
try {
    $pdo = db();
    $employees = vacation_employees();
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
<section class="card table-wrap"><h2>Saldos</h2><table><thead><tr><th>Colaborador</th><th>Corte</th><th>Correspondientes</th><th>Pendientes al corte</th><th>Programados</th><th>Gozados</th><th>Pagados</th><th>Disponibles</th></tr></thead><tbody>
<?php foreach ($balances as $balance): ?><tr>
<td><?=h($employees[$balance['employee_id']]['nombre'] ?? $balance['employee_id'])?></td><td><?=h($balance['cutoff'])?></td><td><?=h($balance['entitled'])?></td><td><?=h($balance['remaining'])?></td><td><?=h($balance['scheduled'])?></td>
<td><?=h((int)$balance['enjoyed'] + (int)$balance['enjoyed_new'])?></td><td><?=h((int)$balance['paid'] + (int)$balance['paid_new'])?></td>
<td><?=h((int)$balance['remaining'] - (int)$balance['scheduled'] - (int)$balance['enjoyed_new'] - (int)$balance['paid_new'])?></td>
</tr><?php endforeach; ?></tbody></table></section>
<section class="card table-wrap"><h2>Historial de movimientos</h2><table><thead><tr><th>Colaborador</th><th>Desde</th><th>Hasta</th><th>Días</th><th>Estado</th></tr></thead><tbody>
<?php foreach ($moves as $move): ?><tr><td><?=h($employees[$move['employee_id']]['nombre'] ?? $move['employee_id'])?></td><td><?=h($move['starts_on'])?></td><td><?=h($move['ends_on'])?></td><td><?=h($move['days'])?></td><td><?=h(ucfirst($move['status']))?></td>
</tr><?php endforeach; ?></tbody></table></section>
</main></body></html>
