<?php
declare(strict_types=1);

require_once __DIR__ . '/auth.php';
require_once __DIR__ . '/branding.php';
require_once __DIR__ . '/module_tabs.php';
require_once __DIR__ . '/overtime_helpers.php';

require_login();
$canCapture = !is_admin_user() && has_permission('overtime_capture');
$canReview = has_permission('overtime_review');
$canApprove = has_permission('overtime_approve');
$departmentFilter = trim((string)($_GET['departamento'] ?? ''));
$statusFilter = $canReview ? (string)($_GET['estado'] ?? 'todos') : 'todos';
$canSchedule = has_permission('overtime_periods');
if (!$canCapture && !$canReview && !$canSchedule) {
    require_permission('overtime_capture');
}

$pdo = db();
$reasonReady = $deleteReady = false;
try {
    $deleteReady = (bool)$pdo->query("SELECT COL_LENGTH(N'H_EXTRAS.dbo.horas_extras', N'rh_deleted_at')")->fetchColumn();
    $reasonReady = (bool)$pdo->query("SELECT COL_LENGTH(N'H_EXTRAS.dbo.horas_extras', N'rh_review_reason')")->fetchColumn();
} catch (Throwable $exception) {
    error_log('[Horas extras] ' . $exception->getMessage());
}
$branding = branding_settings($pdo);
$today = new DateTimeImmutable('today');
$monday = overtime_week_start($today, 1);
$userId = (int)$_SESSION['app_user_id'];
$username = (string)$_SESSION['app_username'];
$departmentId = null;
$department = null;
$employees = [];
$rows = [];
$historyLoaded = false;
$schedules = [];
$departments = [];
$weekdays = overtime_weekdays();
$errors = [];
[$signatures, $signaturesReady] = overtime_signatures($pdo);
$signatureAreas = ['rh' => 'Recursos Humanos', 'mantenimiento' => 'Mantenimiento', 'neumaticos' => 'Neumáticos'];
$reviewFrom = (string)($_GET['desde'] ?? $monday->modify('-1 week')->format('Y-m-d'));
$reviewTo = (string)($_GET['hasta'] ?? $monday->modify('+6 days')->format('Y-m-d'));
$statuses = ['approved' => 'Aprobada', 'rejected' => 'Rechazada', '' => 'Pendiente'];

if ($canCapture || $canSchedule) {
    try {
        $departments = overtime_departments();
    } catch (Throwable $exception) {
        error_log($exception->getMessage());
        $errors[] = 'No se pudo cargar el catálogo de departamentos de ADMP24.';
    }
}

if ($canCapture) {
    try {
        $stmt = $pdo->prepare('SELECT overtime_department_id FROM dbo.rh_user_permissions WHERE user_id = ?');
        $stmt->execute([$userId]);
        $departmentId = (int)$stmt->fetchColumn();
        $department = $departmentId ? ($departments[$departmentId] ?? null) : null;
        if ($department !== null) {
            $exceptions = overtime_exceptions_ready($pdo) ? overtime_exception_ids($pdo, $userId) : [];
            $employees = overtime_employees($departmentId, $exceptions);
        }
    } catch (Throwable $exception) {
        error_log($exception->getMessage());
        $errors[] = 'No se pudo cargar el catálogo de empleados de ADMP24.';
    }
}

$activeSql = $deleteReady ? ' AND rh_deleted_at IS NULL' : '';
$canDelete = $deleteReady && has_permission('overtime_delete') && ($canReview || ($canCapture && $department !== null));
$canEdit = has_permission('overtime_edit') && ($canReview || ($canCapture && $department !== null));
$scopeSql = '';
$scopeArgs = [];
if (!$canReview && $department !== null) {
    $scopeSql = ' AND (
                (rh_department_id = ? AND rh_recorded_by = ?)
                OR (rh_department_id IS NULL AND rh_recorded_by IS NULL
                    AND LTRIM(RTRIM(area)) COLLATE Latin1_General_100_CI_AI = ?
                    AND LTRIM(RTRIM(usuario_registro)) COLLATE Latin1_General_100_CI_AS = ?)
            )';
    $scopeArgs = [$departmentId, $userId, trim($department), trim($username)];
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    try {
        if (!hash_equals(csrf_token(), (string)($_POST['csrf'] ?? ''))) {
            throw new InvalidArgumentException('La solicitud venció. Recarga la página.');
        }
        $action = $_POST['action'] ?? '';
        if (($action === 'capture' && $canCapture) || ($action === 'edit' && $canEdit)) {
            $date = overtime_date((string)($_POST['date'] ?? ''))->format('Y-m-d');
            $duration = (string)($_POST['duration'] ?? '');
            $unit = (string)($_POST['duration_unit'] ?? '');
            if (!preg_match('/^\d{1,5}(?:\.\d{1,2})?$/D', $duration)
                || !in_array($unit, ['hours', 'minutes'], true)) {
                throw new InvalidArgumentException('Ingresa una cantidad válida y selecciona horas o minutos.');
            }
            $hours = round((float)$duration / ($unit === 'minutes' ? 60 : 1), 2);
            if ($hours <= 0 || $hours > 999.99) {
                throw new InvalidArgumentException('La duración debe equivaler a entre 0.01 y 999.99 horas.');
            }
            $amount = (string)($_POST['amount'] ?? '');
            $reason = trim((string)($_POST['reason'] ?? ''));
            if (!preg_match('/^\d{1,8}(?:\.\d{1,2})?$/D', $amount) || $reason === ''
                || preg_match_all('/./us', $reason) > 255) {
                throw new InvalidArgumentException('Ingresa un monto válido y un motivo de hasta 255 caracteres.');
            }
            $hours = number_format($hours, 2, '.', '');
            if ($action === 'edit') {
                $id = filter_var($_POST['id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
                if ($id === false) throw new InvalidArgumentException('Selecciona una captura válida.');
                $pdo->beginTransaction();
                $stmt = $pdo->prepare('UPDATE H_EXTRAS.dbo.horas_extras
                    SET fecha = ?, horas = ?, motivo = ?, monto = ?,
                        rh_review_status = NULL, rh_reviewed_by = NULL, rh_reviewed_at = NULL'
                    . ($reasonReady ? ', rh_review_reason = NULL' : '')
                    . ' WHERE id = ?' . $activeSql . $scopeSql);
                $stmt->execute([$date, $hours, $reason, $amount, $id, ...$scopeArgs]);
                if ($stmt->rowCount() !== 1) throw new InvalidArgumentException('La captura ya no está disponible.');
                audit_event('OVERTIME_EDITED', 'Se corrigió la captura de horas extras #' . $id . '.', $userId);
                $pdo->commit();
            } else {
                $employeeId = (int)($_POST['employee_id'] ?? 0);
                $name = trim((string)($employees[$employeeId] ?? ''));
                if ($department === null || $name === '') {
                    throw new InvalidArgumentException('Selecciona un empleado habilitado para esta cuenta.');
                }
                $stmt = $pdo->prepare('INSERT INTO H_EXTRAS.dbo.horas_extras
                    (fecha, horas, motivo, area, usuario_registro, fecha_registro,
                     nombre_empleado, monto, rh_department_id, rh_admp_employee_id, rh_recorded_by)
                     VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)');
                $stmt->execute([$date, $hours, $reason, $department, $username,
                    (new DateTimeImmutable())->format('Y-m-d H:i:s'), $name, $amount, $departmentId, $employeeId, $userId]);
            }
        } elseif ($action === 'delete' && $canDelete) {
            $id = filter_var($_POST['id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
            if ($id === false) throw new InvalidArgumentException('Selecciona una captura válida.');
            $stmt = $pdo->prepare('UPDATE H_EXTRAS.dbo.horas_extras SET rh_deleted_at = SYSUTCDATETIME(), rh_deleted_by = ?
                WHERE id = ?' . $activeSql . $scopeSql);
            $stmt->execute([$userId, $id, ...$scopeArgs]);
            if ($stmt->rowCount() !== 1) throw new InvalidArgumentException('La captura ya no está disponible.');
        } elseif ($action === 'review' && $canApprove && $canReview && $reasonReady) {
            $status = $_POST['status'] ?? '';
            if (!in_array($status, ['approved', 'rejected'], true)) {
                throw new InvalidArgumentException('Selecciona un resultado de revisión.');
            }
            $reason = trim((string)($_POST['review_reason'] ?? ''));
            $ids = array_unique(array_filter(array_map('intval', (array)($_POST['ids'] ?? [])), static fn(int $id): bool => $id > 0));
            if (!$ids || count($ids) > 200 || ($status === 'rejected' && $reason === '') || preg_match_all('/./su', $reason) > 255) {
                throw new InvalidArgumentException('Selecciona de 1 a 200 registros y escribe un motivo para rechazar.');
            }
            $placeholders = implode(',', array_fill(0, count($ids), '?'));
            $pdo->beginTransaction();
            $stmt = $pdo->prepare("UPDATE H_EXTRAS.dbo.horas_extras
                SET rh_review_status = ?, rh_reviewed_by = ?, rh_reviewed_at = SYSUTCDATETIME(), rh_review_reason = ?
                WHERE rh_review_status IS NULL AND id IN ($placeholders)" . $activeSql);
            $stmt->execute([$status, $userId, $status === 'rejected' ? $reason : null, ...$ids]);
            if ($stmt->rowCount() !== count($ids)) {
                throw new InvalidArgumentException('Algún registro cambió. Recarga la lista antes de volver a revisar.');
            }
            $pdo->commit();
        } elseif ($action === 'signatures' && $canSchedule && $signaturesReady) {
            $area = (string)($_POST['area'] ?? '');
            if (!isset($signatureAreas[$area])) {
                throw new InvalidArgumentException('Departamento inválido.');
            }
            $values = ['', ''];
            foreach ($area === 'mantenimiento' ? [0, 1] : [0] as $i) {
                $value = trim(str_replace("\r", '', (string)($_POST['signature'][$i] ?? '')));
                if ($value === '' || substr_count($value, "\n") > 1 || mb_strlen($value) > 80) {
                    throw new InvalidArgumentException('Cada firma requiere un nombre y admite hasta dos líneas y 80 caracteres.');
                }
                $values[$i] = $value;
            }
            $stmt = $pdo->prepare('MERGE H_EXTRAS.dbo.rh_overtime_signatures WITH (HOLDLOCK) AS t
                USING (VALUES (?, ?, ?)) AS s(area, first_signature, second_signature) ON t.area = s.area
                WHEN MATCHED THEN UPDATE SET first_signature = s.first_signature, second_signature = s.second_signature
                WHEN NOT MATCHED THEN INSERT (area, first_signature, second_signature)
                    VALUES (s.area, s.first_signature, s.second_signature);');
            $stmt->execute([$area, ...$values]);
            audit_event('OVERTIME_SIGNATURES_CHANGED', 'Firmas del reporte de ' . $area, $userId);
        } elseif ($action === 'delete_schedule' && $canSchedule) {
            $targetDepartment = (int)($_POST['department_id'] ?? 0);
            $original = overtime_date((string)($_POST['original_date'] ?? ''))->format('Y-m-d');
            $stmt = $pdo->prepare('DELETE FROM H_EXTRAS.dbo.rh_overtime_department_windows WHERE department_id = ? AND starts_on = ?');
            $stmt->execute([$targetDepartment, $original]);
            if ($stmt->rowCount() === 0) throw new InvalidArgumentException('La regla ya no existe.');
            audit_event('OVERTIME_SCHEDULE_DELETED', "Departamento #$targetDepartment, vigencia $original.", $userId);
        } elseif ($action === 'schedule' && $canSchedule) {
            $start = overtime_date((string)($_POST['starts_on'] ?? ''));
            $weeks = (string)($_POST['weeks_enabled'] ?? '');
            $targetDepartment = (int)($_POST['department_id'] ?? 0);
            $weekday = (int)($_POST['start_weekday'] ?? 0);
            if (!isset($departments[$targetDepartment], $weekdays[$weekday]) || !in_array($weeks, ['1', '2'], true)) {
                throw new InvalidArgumentException('Elige departamento, día de inicio y una o dos semanas.');
            }
            $original = isset($_POST['original_date']) ? overtime_date((string)$_POST['original_date'])->format('Y-m-d') : null;
            if (($original === null && $start < $today) || ($start > $today && (int)$start->format('N') !== $weekday)) {
                throw new InvalidArgumentException('Elige hoy para aplicar el cambio de inmediato o una fecha futura que coincida con el nuevo día de inicio.');
            }
            $pdo->beginTransaction();
            $date = $start->format('Y-m-d');
            $dates = array_column(overtime_department_rules($pdo, $targetDepartment, true), 'starts_on');
            if ($date !== $original && in_array($date, $dates, true)) {
                throw new InvalidArgumentException('Ya existe una regla para esa fecha. Edita la regla existente o elige otra fecha.');
            }
            if ($original !== null) {
                if (!in_array($original, $dates, true)) throw new InvalidArgumentException('La regla ya no existe.');
                $stmt = $pdo->prepare('UPDATE H_EXTRAS.dbo.rh_overtime_department_windows
                    SET starts_on = ?, start_weekday = ?, weeks_enabled = ?, updated_by = ?, updated_at = SYSUTCDATETIME()
                    WHERE department_id = ? AND starts_on = ?');
                $stmt->execute([$date, $weekday, $weeks, $userId, $targetDepartment, $original]);
            } else {
                $stmt = $pdo->prepare('INSERT INTO H_EXTRAS.dbo.rh_overtime_department_windows
                    (start_weekday, weeks_enabled, updated_by, department_id, starts_on) VALUES (?, ?, ?, ?, ?)');
                $stmt->execute([$weekday, $weeks, $userId, $targetDepartment, $date]);
            }
            audit_event('OVERTIME_SCHEDULE_CHANGED', sprintf('Departamento #%d, inicio %s, día %d, semanas %s.', $targetDepartment, $start->format('Y-m-d'), $weekday, $weeks), $userId);
            $pdo->commit();
        } else {
            http_response_code(403);
            exit('No tienes permiso para esta acción.');
        }
        $query = ['guardado' => 1];
        if (in_array($action, ['review', 'delete', 'edit'], true)) {
            $query += ['desde' => $reviewFrom, 'hasta' => $reviewTo, 'departamento' => $departmentFilter, 'estado' => $statusFilter];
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
    if (!$canReview && $canCapture && $department !== null) {
        try {
            [$historyStart, $historyEnd] = overtime_window($pdo, $today, $departmentId);
            $reviewFrom = (string)($_GET['desde'] ?? $historyStart);
            $reviewTo = (string)($_GET['hasta'] ?? $historyEnd);
        } catch (PDOException $exception) {
            error_log('[Horas extras] ' . $exception->getMessage());
        }
    }
    if ($canSchedule) {
        $schedules = overtime_department_rules($pdo);
        $actors = $pdo->query('SELECT id, username FROM dbo.sys_user')->fetchAll(PDO::FETCH_KEY_PAIR);
        foreach ($schedules as &$schedule) {
            $schedule['actor'] = $actors[$schedule['updated_by']] ?? null;
        }
        unset($schedule);
    }
    if ($canReview || ($canCapture && $department !== null)) {
        $from = overtime_date($reviewFrom);
        $to = overtime_date($reviewTo);
        if ($from > $to || $from->diff($to)->days > 366) {
            throw new InvalidArgumentException('Selecciona un rango de hasta 367 días.');
        }
        $sql = 'SELECT id, id_empleado, rh_admp_employee_id, rh_department_id, CONVERT(char(10), fecha, 23) AS fecha, nombre_empleado, area, horas, motivo, monto, usuario_registro, rh_review_status, ' . ($reasonReady ? 'rh_review_reason' : 'NULL AS rh_review_reason') . '
            FROM H_EXTRAS.dbo.horas_extras WHERE fecha BETWEEN ? AND ?';
        $args = [$from->format('Y-m-d'), $to->format('Y-m-d')];
        $sql .= $activeSql . $scopeSql;
        $args = [...$args, ...$scopeArgs];
        if ($canReview && $departmentFilter !== '') {
            $sql .= ' AND area LIKE ?';
            $args[] = '%' . $departmentFilter . '%';
        }
        if ($statusFilter === 'pending') {
            $sql .= ' AND rh_review_status IS NULL';
        } elseif (in_array($statusFilter, ['approved', 'rejected'], true)) {
            $sql .= ' AND rh_review_status = ?';
            $args[] = $statusFilter;
        }
        $stmt = $pdo->prepare($sql . ' ORDER BY fecha DESC, id DESC');
        $stmt->execute($args);
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
        $historyLoaded = true;
        if ($rows) {
            try {
                $rows = overtime_report_employee_ids(db_admp24(), $rows);
            } catch (Throwable $exception) {
                error_log('[Horas extras] IDs de ADMP24: ' . $exception->getMessage());
                $errors[] = 'No se pudieron obtener los IDs de empleado desde ADMP24.';
            }
        }
    }
} catch (InvalidArgumentException $exception) {
    $errors[] = $exception->getMessage();
} catch (Throwable $exception) {
    error_log($exception->getMessage());
    $errors[] = 'No se pudo consultar H_EXTRAS. Verifica la migración y la conexión con SQL Server.';
}
if ($historyLoaded && ($_GET['exportar'] ?? '') === 'excel') {
    try {
        require_once __DIR__ . '/overtime_report.php';
        overtime_report_download($rows, $from, $to, $departments ?: overtime_departments(), $signatures);
        exit;
    } catch (RuntimeException $exception) {
        $errors[] = $exception->getMessage();
    } catch (Throwable $exception) {
        error_log('Exportación de horas extras: ' . $exception->getMessage());
        $errors[] = 'No se pudo generar el archivo Excel. Consulta el registro de errores de PHP.';
    }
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
<body class="portal-page" style="--brand:<?=h($branding['accent_color'])?>;--brand-dark:<?=h($branding['dark_color'])?>">
<main>
<div class="brandbar"><img src="logo.php" alt="<?=h($branding['brand_name'])?>"><div class="brand-caption"><strong><?=h($branding['brand_name'])?></strong><?=h($_SESSION['app_username'] ?? '')?></div></div>
<?php render_module_tabs('overtime'); ?>
<h1>Horas extras</h1>
<?php foreach ($errors as $error): ?><p class="error" role="alert"><?=h($error)?></p><?php endforeach; ?>
<?php if (isset($_GET['guardado'])): ?><p class="ok" role="status">Cambio guardado.</p><?php endif; ?>

<?php if ($canCapture): ?>
<section class="card">
<h2>Capturar horas extras</h2>
<?php if ($department === null): ?>
<p>Pide a un administrador que asigne un departamento de ADMP24 a esta cuenta desde Configuración → Permisos.</p>
<?php elseif (!$employees): ?>
<p>No hay empleados disponibles en <?=h($department)?>.</p>
<?php else: ?>
<form method="post" class="filters">
<input type="hidden" name="csrf" value="<?=h(csrf_token())?>">
<input type="hidden" name="action" value="capture">
<label>Empleado<select name="employee_id" required><option value="">Selecciona un empleado</option>
<?php foreach ($employees as $id => $name): ?>
<option value="<?=h($id)?>"><?=h($name)?> · <?=h($id)?></option>
<?php endforeach; ?>
</select></label>
<label>Fecha<input type="date" name="date" required></label>
<label>Cantidad<input type="number" name="duration" min="0.01" step="0.01" required></label>
<label>Unidad<select name="duration_unit" required><option value="hours">Horas</option><option value="minutes">Minutos</option></select></label>
<label>Monto<input type="number" name="amount" min="0" max="99999999.99" step="0.01" required></label>
<label>Motivo<input name="reason" maxlength="255" required></label>
<button type="submit">Registrar</button>
</form>
<?php endif; ?>
</section>
<?php endif; ?>

<?php if ($canSchedule): ?>
<details class="card">
<summary>Firmas del reporte de Excel</summary>
<p>Escribe el cargo opcional en la primera línea y el nombre en la segunda. Los cambios aplican a las próximas descargas, incluso de periodos anteriores.</p>
<?php if (!$signaturesReady): ?><p>Para guardar cambios, ejecuta sql/overtime_signatures.sql en SQL Server.</p><?php endif; ?>
<?php foreach ($signatureAreas as $key => $label): ?>
<h3><?=h($label)?></h3>
<?php if ($key === 'rh'): ?><p>Esta firma aparece en todos los departamentos.</p><?php endif; ?>
<form method="post" class="filters">
<input type="hidden" name="csrf" value="<?=h(csrf_token())?>">
<input type="hidden" name="action" value="signatures">
<input type="hidden" name="area" value="<?=h($key)?>">
<?php foreach ($key === 'mantenimiento' ? [0, 1] : [0] as $i): ?>
<label>Responsable <?=$i + 1?><textarea rows="2" cols="28" maxlength="80" required name="signature[<?=$i?>]" <?=$signaturesReady ? '' : 'readonly'?>><?=h($signatures[$key][$i])?></textarea></label>
<?php endforeach; ?>
<button <?=$signaturesReady ? '' : 'disabled'?>>Guardar firmas de <?=h($label)?></button>
</form>
<?php endforeach; ?>
</details>
<section class="card">
<h2>Configurar semanas por departamento</h2>
<form method="post" class="filters">
<input type="hidden" name="csrf" value="<?=h(csrf_token())?>">
<input type="hidden" name="action" value="schedule">
<label>Departamento<select name="department_id" required><option value="">Selecciona un departamento</option>
<?php foreach ($departments as $id => $name): ?><option value="<?=h($id)?>"><?=h($name)?></option><?php endforeach; ?>
</select></label>
<label>Día de inicio de semana<select name="start_weekday">
<?php foreach ($weekdays as $number => $day): ?><option value="<?=h($number)?>"><?=h($day)?></option><?php endforeach; ?>
</select></label>
<label>Fecha de vigencia<input type="date" name="starts_on" min="<?=h($today->format('Y-m-d'))?>" value="<?=h($today->format('Y-m-d'))?>" required></label>
<label>Semanas del historial inicial<select name="weeks_enabled">
<option value="1">Solo esta semana</option><option value="2">Esta semana y la pasada</option>
</select></label>
<p id="overtime-preview" aria-live="polite"></p>
<button type="submit">Guardar programación</button>
</form>
<script>
(() => {
    const output = document.getElementById('overtime-preview');
    const form = output.closest('form');
    const refresh = () => {
        const value = form.elements.starts_on.value;
        if (!value) { output.textContent = ''; return; }
        const start = new Date(value + 'T00:00:00Z');
        const weekday = Number(form.elements.start_weekday.value) % 7;
        const offset = (start.getUTCDay() - weekday + 7) % 7;
        start.setUTCDate(start.getUTCDate() - offset);
        const end = new Date(start);
        end.setUTCDate(end.getUTCDate() + 6);
        if (form.elements.weeks_enabled.value === '2') start.setUTCDate(start.getUTCDate() - 7);
        output.textContent = 'Rango inicial del historial para la semana de vigencia: del ' + start.toISOString().slice(0, 10) + ' al ' + end.toISOString().slice(0, 10) + '. La captura admite cualquier fecha válida.';
    };
    form.addEventListener('change', refresh);
    refresh();
})();
</script>
<p class="muted">El Excel muestra todo el rango seleccionado en una hoja por departamento. Estas reglas solo ajustan el historial inicial. Al eliminar una regla se vuelve a usar la anterior o el valor predeterminado. Cada regla aplica al departamento indicado hasta su siguiente cambio programado. Los cambios futuros entran en vigor el día de inicio elegido. Por defecto, Mantenimiento inicia el jueves y Neumáticos y los demás departamentos el lunes.</p>
<?php if ($schedules): ?>
<div class="table-wrap"><table><thead><tr><th>Departamento</th><th>Inicio de semana</th><th>Vigente desde</th><th>Semanas del historial inicial</th><th>Último cambio</th><th>Acciones</th></tr></thead><tbody>
<?php foreach ($schedules as $schedule): ?>
<tr><td><?=h($departments[(int)$schedule['department_id']] ?? $schedule['department_id'])?></td><td><?=h($weekdays[(int)$schedule['start_weekday']])?></td><td><?=h($schedule['starts_on'])?></td><td><?=(int)$schedule['weeks_enabled'] === 1 ? 'Solo esta semana' : 'Esta semana y la pasada'?></td><td><?=h($schedule['actor'] ?? ('Cuenta #' . $schedule['updated_by']))?> · <?=h(format_utc_local($schedule['updated_at']))?></td>

<td>
<details>
<summary>Editar</summary>
<form method="post">
<input type="hidden" name="csrf" value="<?=h(csrf_token())?>">
<input type="hidden" name="action" value="schedule">
<input type="hidden" name="department_id" value="<?=h($schedule['department_id'])?>">
<input type="hidden" name="original_date" value="<?=h($schedule['starts_on'])?>">
<label>Inicio de semana<select name="start_weekday">
<?php foreach ($weekdays as $number => $day): ?>
<option value="<?=h($number)?>" <?=(int)$schedule['start_weekday'] === $number ? 'selected' : ''?>><?=h($day)?></option>
<?php endforeach; ?>
</select></label>
<label>Vigente desde<input type="date" name="starts_on" required value="<?=h($schedule['starts_on'])?>"></label>
<label>Historial inicial<select name="weeks_enabled">
<option value="1">Solo esta semana</option>
<option value="2" <?=(int)$schedule['weeks_enabled'] === 2 ? 'selected' : ''?>>Esta semana y la pasada</option>
</select></label>
<button>Guardar cambios</button>
</form>
</details>
<form method="post" onsubmit="return confirm('¿Eliminar esta regla de semana? Las horas capturadas se conservarán.')">
<input type="hidden" name="csrf" value="<?=h(csrf_token())?>">
<input type="hidden" name="action" value="delete_schedule">
<input type="hidden" name="department_id" value="<?=h($schedule['department_id'])?>">
<input type="hidden" name="original_date" value="<?=h($schedule['starts_on'])?>">
<button>Eliminar</button>
</form>
</td></tr>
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
<?php if ($canReview): ?><label>Departamento<input name="departamento" value="<?=h($departmentFilter)?>"></label><?php endif; ?>
<?php if ($canReview): ?>
<label>Estado<select name="estado">
<?php foreach (['todos'=>'Todos','pending'=>'Pendiente','approved'=>'Aprobada','rejected'=>'Rechazada'] as $value=>$label): ?>
<option value="<?=h($value)?>" <?=$statusFilter === $value ? 'selected' : ''?>><?=h($label)?></option>
<?php endforeach; ?></select></label>
<?php endif; ?>
<button type="submit">Consultar</button>
<button type="submit" name="exportar" value="excel">Descargar Excel</button>
</form>
<?php if ($rows): ?>
<?php if ($canApprove && $canReview && $reasonReady): ?>
<form id="overtime-review" method="post" class="filters">
<input type="hidden" name="csrf" value="<?=h(csrf_token())?>">
<input type="hidden" name="action" value="review">
<label>Motivo de rechazo<input name="review_reason" maxlength="255"></label>
<button name="status" value="approved">Aprobar selección</button>
<button name="status" value="rejected">Rechazar selección</button>
</form>
<?php endif; ?>
<div class="table-wrap"><table>
<thead><tr><th>Fecha</th><th>ID empleado</th><th>Empleado</th><th>Departamento</th><th>Horas</th><th>Motivo</th><th>Monto</th><th>Capturó</th><?php if ($canReview): ?><th>Estado</th><?php endif; ?><?php if ($canDelete || $canEdit): ?><th>Acciones</th><?php endif; ?><?php if ($canApprove && $canReview && $reasonReady): ?><th>Seleccionar</th><?php endif; ?></tr></thead>
<tbody>
<?php foreach ($rows as $row): ?>
<tr>
<?php foreach (['fecha', 'report_employee_id', 'nombre_empleado', 'area', 'horas', 'motivo', 'monto', 'usuario_registro'] as $key): ?>
<td><?=h($row[$key] ?? '—')?></td>
<?php endforeach; ?>
<?php if ($canReview): ?><td><?=h($statuses[$row['rh_review_status'] ?? ''] ?? '—')?><?php if (!empty($row['rh_review_reason'])): ?><br><?=h($row['rh_review_reason'])?><?php endif; ?></td><?php endif; ?>
<?php if ($canDelete || $canEdit): ?><td>
<?php if ($canEdit): ?>
<button type="button" data-overtime-edit data-id="<?=h($row['id'])?>" data-date="<?=h($row['fecha'])?>"
    data-duration="<?=h($row['horas'])?>" data-amount="<?=h($row['monto'])?>" data-reason="<?=h($row['motivo'])?>"
    data-employee="<?=h($row['nombre_empleado'])?>">Editar</button>
<?php endif; ?>
<?php if ($canDelete): ?>
<form method="post" onsubmit="return confirm('¿Eliminar esta captura de horas extras?')">
<input type="hidden" name="csrf" value="<?=h(csrf_token())?>">
<input type="hidden" name="id" value="<?=h($row['id'])?>">
<button name="action" value="delete">Eliminar</button>
</form>
<?php endif; ?>
</td><?php endif; ?>
<?php if ($canApprove && $canReview && $reasonReady): ?><td>
<?php if ($row['rh_review_status'] === null): ?>
<input type="checkbox" form="overtime-review" name="ids[]" value="<?=h($row['id'])?>" aria-label="Seleccionar registro <?=h($row['id'])?>">
<?php endif; ?>
</td><?php endif; ?>
</tr>
<?php endforeach; ?>
</tbody></table></div>
<?php if ($canEdit): ?>
<dialog class="card edit-dialog" id="overtime-edit-dialog" aria-labelledby="overtime-edit-title">
<div class="edit-dialog-header">
<h2 id="overtime-edit-title">Editar horas extras</h2>
<form method="dialog"><button type="submit">Cerrar</button></form>
</div>
<p id="overtime-edit-employee"></p>
<form method="post" class="filters">
<input type="hidden" name="csrf" value="<?=h(csrf_token())?>">
<input type="hidden" name="action" value="edit">
<input type="hidden" name="id">
<label>Fecha<input type="date" name="date" required></label>
<label>Cantidad<input type="number" name="duration" min="0.01" step="0.01" required></label>
<label>Unidad<select name="duration_unit"><option value="hours">Horas</option><option value="minutes">Minutos</option></select></label>
<label>Monto<input type="number" name="amount" min="0" max="99999999.99" step="0.01" required></label>
<label>Motivo<input name="reason" maxlength="255" required></label>
<p class="muted">Si el registro ya se revisó, al editarlo volverá a quedar pendiente.</p>
<button type="submit">Guardar cambios</button>
</form>
</dialog>
<script>
(() => {
    const dialog = document.getElementById('overtime-edit-dialog');
    const form = dialog.querySelector('form[method="post"]');
    document.querySelectorAll('[data-overtime-edit]').forEach(button => {
        button.addEventListener('click', () => {
            form.reset();
            for (const field of ['id', 'date', 'duration', 'amount', 'reason']) {
                form.elements.namedItem(field).value = button.dataset[field];
            }
            document.getElementById('overtime-edit-employee').textContent = button.dataset.employee;
            dialog.showModal();
        });
    });
})();
</script>
<?php endif; ?>
<?php else: ?><p>No hay registros para las fechas consultadas.</p><?php endif; ?>
</section>
<?php endif; ?>
</main>
</body>
</html>
