<?php
declare(strict_types=1);

require_once __DIR__ . '/auth.php';
require_once __DIR__ . '/branding.php';
require_once __DIR__ . '/module_tabs.php';
require_once __DIR__ . '/overtime_helpers.php';

require_login();
$canCapture = !is_admin_user() && has_permission('overtime_capture');
$canReview = has_permission('overtime_review');
$canSchedule = has_permission('overtime_periods');
if (!$canCapture && !$canReview && !$canSchedule) {
    require_permission('overtime_capture');
}

$pdo = db();
$branding = branding_settings($pdo);
$monday = new DateTimeImmutable('monday this week');
$userId = (int)$_SESSION['app_user_id'];
$username = (string)$_SESSION['app_username'];
$departmentId = null;
$department = null;
$employees = [];
$rows = [];
$schedules = [];
$errors = [];
$range = null;
$reviewFrom = (string)($_GET['desde'] ?? $monday->modify('-1 week')->format('Y-m-d'));
$reviewTo = (string)($_GET['hasta'] ?? $monday->modify('+6 days')->format('Y-m-d'));
$statuses = ['approved' => 'Aprobada', 'rejected' => 'Rechazada', '' => 'Pendiente'];

if ($canCapture) {
    try {
        $stmt = $pdo->prepare('SELECT overtime_department_id FROM dbo.rh_user_permissions WHERE user_id = ?');
        $stmt->execute([$userId]);
        $departmentId = (int)$stmt->fetchColumn();
        $department = $departmentId ? (overtime_departments()[$departmentId] ?? null) : null;
        if ($department !== null) {
            $employees = overtime_employees($departmentId);
        }
    } catch (Throwable $exception) {
        error_log($exception->getMessage());
        $errors[] = 'No se pudo cargar el catálogo de empleados de ADMP24.';
    }
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    try {
        if (!hash_equals(csrf_token(), (string)($_POST['csrf'] ?? ''))) {
            throw new InvalidArgumentException('La solicitud venció. Recarga la página.');
        }
        $action = $_POST['action'] ?? '';
        if ($action === 'capture' && $canCapture) {
            $employeeId = (int)($_POST['employee_id'] ?? 0);
            $name = trim((string)($employees[$employeeId] ?? ''));
            if ($department === null || $name === '') {
                throw new InvalidArgumentException('Selecciona un empleado del departamento asignado.');
            }
            $date = overtime_date((string)($_POST['date'] ?? ''))->format('Y-m-d');
            $start = (string)($_POST['start'] ?? '');
            $end = (string)($_POST['end'] ?? '');
            if (!preg_match('/^(?:[01][0-9]|2[0-3]):[0-5][0-9]$/D', $start)
                || !preg_match('/^(?:[01][0-9]|2[0-3]):[0-5][0-9]$/D', $end) || $start === $end) {
                throw new InvalidArgumentException('Ingresa horas de inicio y fin distintas y válidas.');
            }
            $amount = (string)($_POST['amount'] ?? '');
            $reason = trim((string)($_POST['reason'] ?? ''));
            if (!preg_match('/^\d{1,8}(?:\.\d{1,2})?$/D', $amount) || $reason === ''
                || preg_match_all('/./us', $reason) > 255) {
                throw new InvalidArgumentException('Ingresa un monto válido y un motivo de hasta 255 caracteres.');
            }
            $minutes = (int)substr($end, 0, 2) * 60 + (int)substr($end, 3)
                - (int)substr($start, 0, 2) * 60 - (int)substr($start, 3);
            $hours = number_format(($minutes + 1440) % 1440 / 60, 2, '.', '');
            $pdo->beginTransaction();
            [$from, $to] = overtime_window($pdo, $monday, true);
            if ($date < $from || $date > $to) {
                throw new InvalidArgumentException('La fecha está fuera de las semanas habilitadas.');
            }
            $stmt = $pdo->prepare('INSERT INTO H_EXTRAS.dbo.horas_extras
                (fecha, hora_inicio, hora_fin, horas, motivo, area, usuario_registro, fecha_registro,
                 nombre_empleado, monto, rh_department_id, rh_admp_employee_id, rh_recorded_by)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)');
            $stmt->execute([$date, $start, $end, $hours, $reason, $department, $username,
                (new DateTimeImmutable())->format('Y-m-d H:i:s'), $name, $amount, $departmentId, $employeeId, $userId]);
            $pdo->commit();
        } elseif ($action === 'review' && $canReview) {
            $status = $_POST['status'] ?? '';
            if (!in_array($status, ['approved', 'rejected'], true)) {
                throw new InvalidArgumentException('Selecciona un resultado de revisión.');
            }
            $stmt = $pdo->prepare('UPDATE H_EXTRAS.dbo.horas_extras
                SET rh_review_status = ?, rh_reviewed_by = ?, rh_reviewed_at = SYSUTCDATETIME()
                WHERE id = ? AND rh_review_status IS NULL');
            $stmt->execute([$status, $userId, (int)($_POST['id'] ?? 0)]);
            if ($stmt->rowCount() !== 1) {
                throw new InvalidArgumentException('El registro ya fue revisado o dejó de estar disponible.');
            }
        } elseif ($action === 'schedule' && $canSchedule) {
            $start = overtime_date((string)($_POST['starts_on'] ?? ''));
            $weeks = (string)($_POST['weeks_enabled'] ?? '');
            if ($start < $monday || $start->format('N') !== '1' || !in_array($weeks, ['1', '2'], true)) {
                throw new InvalidArgumentException('Elige el lunes de esta semana o de una semana futura y selecciona una o dos semanas.');
            }
            $pdo->beginTransaction();
            $stmt = $pdo->prepare('UPDATE H_EXTRAS.dbo.rh_overtime_windows WITH (UPDLOCK, HOLDLOCK)
                SET weeks_enabled = ?, updated_by = ?, updated_at = SYSUTCDATETIME() WHERE starts_on = ?');
            $stmt->execute([$weeks, $userId, $start->format('Y-m-d')]);
            if ($stmt->rowCount() === 0) {
                $stmt = $pdo->prepare('INSERT INTO H_EXTRAS.dbo.rh_overtime_windows
                    (starts_on, weeks_enabled, updated_by) VALUES (?, ?, ?)');
                $stmt->execute([$start->format('Y-m-d'), $weeks, $userId]);
            }
            $pdo->commit();
        } else {
            http_response_code(403);
            exit('No tienes permiso para esta acción.');
        }
        $query = ['guardado' => 1];
        if ($action === 'review') {
            $query += ['desde' => $reviewFrom, 'hasta' => $reviewTo];
        }
        header('Location: horas_extras.php?' . http_build_query($query), true, 303);
        exit;
    } catch (Throwable $exception) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        if ($exception instanceof InvalidArgumentException) {
            $errors[] = $exception->getMessage();
        } else {
            error_log($exception->getMessage());
            $errors[] = 'No se pudo guardar el cambio en H_EXTRAS.';
        }
    }
}

try {
    if ($canCapture || $canSchedule) {
        $range = overtime_window($pdo, $monday);
    }
    if ($canSchedule) {
        $schedules = $pdo->query('SELECT starts_on, weeks_enabled FROM H_EXTRAS.dbo.rh_overtime_windows ORDER BY starts_on DESC')
            ->fetchAll(PDO::FETCH_ASSOC);
    }
    if ($canReview || ($canCapture && $department !== null)) {
        $from = overtime_date($reviewFrom);
        $to = overtime_date($reviewTo);
        if ($from > $to || $from->diff($to)->days > 366) {
            throw new InvalidArgumentException('Selecciona un rango de hasta 367 días.');
        }
        $sql = 'SELECT id, fecha, nombre_empleado, area, CONVERT(char(5), hora_inicio, 108) AS hora_inicio, CONVERT(char(5), hora_fin, 108) AS hora_fin,
            horas, motivo, monto, usuario_registro, rh_review_status
            FROM H_EXTRAS.dbo.horas_extras WHERE fecha BETWEEN ? AND ?';
        $args = [$from->format('Y-m-d'), $to->format('Y-m-d')];
        if (!$canReview) {
            $sql .= ' AND rh_department_id = ? AND rh_recorded_by = ?';
            $args[] = $departmentId;
            $args[] = $userId;
        }
        $stmt = $pdo->prepare($sql . ' ORDER BY fecha DESC, id DESC');
        $stmt->execute($args);
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
    }
} catch (InvalidArgumentException $exception) {
    $errors[] = $exception->getMessage();
} catch (Throwable $exception) {
    error_log($exception->getMessage());
    $errors[] = 'No se pudo consultar H_EXTRAS. Verifica la migración y la conexión con SQL Server.';
}
?>
<!doctype html>
<html lang="es">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>Horas extras</title>
<link rel="stylesheet" href="assets/app.css">
<link rel="icon" href="favicon.php" sizes="any">
</head>
<body style="--brand:<?=h($branding['accent_color'])?>;--brand-dark:<?=h($branding['dark_color'])?>">
<main>
<div class="brandbar"><img src="logo.php" alt="<?=h($branding['brand_name'])?>"><div class="brand-caption"><strong><?=h($branding['brand_name'])?></strong>Recursos Humanos</div></div>
<?php render_module_tabs('overtime'); ?>
<h1>Horas extras</h1>
<?php foreach ($errors as $error): ?><p class="error" role="alert"><?=h($error)?></p><?php endforeach; ?>
<?php if (isset($_GET['guardado'])): ?><p class="ok" role="status">Cambio guardado.</p><?php endif; ?>
<?php if ($range): ?><p>Captura habilitada del <?=h($range[0])?> al <?=h($range[1])?>.</p><?php endif; ?>

<?php if ($canCapture): ?>
<section class="card">
<h2>Capturar horas extras</h2>
<?php if ($department === null): ?>
<p>Asigna un departamento de ADMP24 a esta cuenta desde Administración.</p>
<?php elseif (!$employees): ?>
<p>No hay empleados disponibles en <?=h($department)?>.</p>
<?php elseif ($range): ?>
<form method="post" class="filters">
<input type="hidden" name="csrf" value="<?=h(csrf_token())?>">
<input type="hidden" name="action" value="capture">
<label>Empleado de <?=h($department)?><select name="employee_id" required><option value="">Selecciona un empleado</option>
<?php foreach ($employees as $id => $name): ?>
<option value="<?=h($id)?>"><?=h($name)?> · <?=h($id)?></option>
<?php endforeach; ?>
</select></label>
<label>Fecha<input type="date" name="date" min="<?=h($range[0])?>" max="<?=h($range[1])?>" required></label>
<label>Inicio<input type="time" name="start" required></label>
<label>Fin<input type="time" name="end" required></label>
<label>Monto<input type="number" name="amount" min="0" max="99999999.99" step="0.01" required></label>
<label>Motivo<input name="reason" maxlength="255" required></label>
<button type="submit">Registrar</button>
</form>
<?php endif; ?>
</section>
<?php endif; ?>

<?php if ($canSchedule): ?>
<section class="card">
<h2>Programar semanas de captura</h2>
<form method="post" class="filters">
<input type="hidden" name="csrf" value="<?=h(csrf_token())?>">
<input type="hidden" name="action" value="schedule">
<label>Lunes de inicio<input type="date" name="starts_on" min="<?=h($monday->format('Y-m-d'))?>" step="7" value="<?=h($monday->format('Y-m-d'))?>" required></label>
<label>Semanas habilitadas<select name="weeks_enabled">
<option value="1">Solo esta semana</option><option value="2">Esta semana y la pasada</option>
</select></label>
<button type="submit">Guardar programación</button>
</form>
<p class="muted">Cada regla se aplica a todos los departamentos desde el lunes elegido hasta el siguiente cambio programado.</p>
<?php if ($schedules): ?>
<div class="table-wrap"><table><thead><tr><th>Vigente desde</th><th>Semanas habilitadas</th></tr></thead><tbody>
<?php foreach ($schedules as $schedule): ?>
<tr><td><?=h($schedule['starts_on'])?></td><td><?=(int)$schedule['weeks_enabled'] === 1 ? 'Solo esta semana' : 'Esta semana y la pasada'?></td></tr>
<?php endforeach; ?>
</tbody></table></div>
<?php endif; ?>
</section>
<?php endif; ?>

<?php if ($canReview || ($canCapture && $department !== null)): ?>
<section class="card">
<h2><?=$canReview ? 'Revisión de RH' : 'Mis registros'?></h2>
<form method="get" class="filters">
<label>Desde<input type="date" name="desde" value="<?=h($reviewFrom)?>" required></label>
<label>Hasta<input type="date" name="hasta" value="<?=h($reviewTo)?>" required></label>
<button type="submit">Consultar</button>
</form>
<?php if ($rows): ?>
<div class="table-wrap"><table>
<thead><tr><th>Fecha</th><th>Empleado</th><th>Departamento</th><th>Inicio</th><th>Fin</th><th>Horas</th><th>Motivo</th><th>Monto</th><th>Capturó</th><th>Estado</th><?php if ($canReview): ?><th>Revisión</th><?php endif; ?></tr></thead>
<tbody>
<?php foreach ($rows as $row): ?>
<tr>
<?php foreach (['fecha', 'nombre_empleado', 'area', 'hora_inicio', 'hora_fin', 'horas', 'motivo', 'monto', 'usuario_registro'] as $key): ?>
<td><?=h($row[$key] ?? '—')?></td>
<?php endforeach; ?>
<td><?=h($statuses[$row['rh_review_status'] ?? ''] ?? '—')?></td>
<?php if ($canReview): ?><td>
<?php if ($row['rh_review_status'] === null): ?>
<form method="post">
<input type="hidden" name="csrf" value="<?=h(csrf_token())?>">
<input type="hidden" name="action" value="review">
<input type="hidden" name="id" value="<?=h($row['id'])?>">
<button name="status" value="approved">Aprobar</button>
<button name="status" value="rejected">Rechazar</button>
</form>
<?php endif; ?>
</td><?php endif; ?>
</tr>
<?php endforeach; ?>
</tbody></table></div>
<?php else: ?><p>No hay registros para las fechas consultadas.</p><?php endif; ?>
</section>
<?php endif; ?>
</main>
</body>
</html>
