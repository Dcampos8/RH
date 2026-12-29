<?php
declare(strict_types=1);
require_once __DIR__ . '/auth.php';
require_once __DIR__ . '/module_tabs.php';
require_once __DIR__ . '/branding.php';
require_once __DIR__ . '/overtime_helpers.php';
require_admin();

if (basename((string)($_SERVER['SCRIPT_NAME'] ?? '')) === 'permisos.php' && $_SERVER['REQUEST_METHOD'] === 'GET') {
    $query = ['tab' => 'permisos'];
    if (isset($_GET['usuario'])) {
        $query['usuario'] = (int)$_GET['usuario'];
    }
    if (isset($_GET['guardado'])) {
        $query['guardado'] = '1';
    }
    header('Location: settings.php?' . http_build_query($query), true, 303);
    exit;
}

$pdo = db();
$catalog = permission_catalog();
$incidentReady=(bool)$pdo->query("SELECT COL_LENGTH('dbo.rh_user_permissions','incident_manage')")->fetchColumn();
if (!$incidentReady) unset($catalog['incident_manage']);
$payrollReady = (bool)$pdo->query("SELECT COL_LENGTH('dbo.rh_user_permissions','payroll_close')")->fetchColumn();
$error = '';
$notice = isset($_GET['guardado']) ? 'Permisos guardados.' : '';
$users = [];
$interviewsReady = (bool)$pdo->query("SELECT CASE WHEN COL_LENGTH(N'dbo.rh_user_permissions', N'interviews_view') IS NOT NULL
    AND COL_LENGTH(N'dbo.rh_user_permissions', N'interviews_manage') IS NOT NULL THEN 1 ELSE 0 END")->fetchColumn();
$seniorityReady = (bool)$pdo->query("SELECT COL_LENGTH(N'dbo.rh_user_permissions', N'seniority_view')")->fetchColumn();
$anniversariesReady = (bool)$pdo->query("SELECT COL_LENGTH(N'dbo.rh_user_permissions', N'anniversaries_view')")->fetchColumn();
$vacationsManageReady = (bool)$pdo->query("SELECT COL_LENGTH(N'dbo.rh_user_permissions', N'vacations_manage')")->fetchColumn();
$vacationsReady = (bool)$pdo->query("SELECT COL_LENGTH(N'dbo.rh_user_permissions', N'vacations_view')")->fetchColumn();
$credentialsReady = (bool)$pdo->query("SELECT COL_LENGTH(N'dbo.rh_user_permissions', N'credentials_view')")->fetchColumn();
$calendarReady = (bool)$pdo->query("SELECT CASE WHEN COL_LENGTH(N'dbo.rh_user_permissions', N'calendar_view') IS NOT NULL
    AND COL_LENGTH(N'dbo.rh_user_permissions', N'calendar_manage') IS NOT NULL THEN 1 ELSE 0 END")->fetchColumn();
$deleteReady = (bool)$pdo->query("SELECT COL_LENGTH(N'dbo.rh_user_permissions', N'overtime_delete')")->fetchColumn();
$editReady = (bool)$pdo->query("SELECT COL_LENGTH(N'dbo.rh_user_permissions', N'overtime_edit')")->fetchColumn();
$approvalReady = (bool)$pdo->query("SELECT COL_LENGTH(N'dbo.rh_user_permissions', N'overtime_approve')")->fetchColumn();
$overtimeReady = (int)$pdo->query("SELECT CASE WHEN COL_LENGTH(N'dbo.rh_user_permissions', N'overtime_capture') IS NOT NULL
    AND COL_LENGTH(N'dbo.rh_user_permissions', N'overtime_review') IS NOT NULL
    AND COL_LENGTH(N'dbo.rh_user_permissions', N'overtime_periods') IS NOT NULL
    AND COL_LENGTH(N'dbo.rh_user_permissions', N'overtime_department_id') IS NOT NULL THEN 1 ELSE 0 END")->fetchColumn() === 1;
$departments = [];
$departmentsLoaded = false;
$departmentId = 0;
try {
    if ($overtimeReady) {
        $departments = overtime_departments();
        $departmentsLoaded = true;
    }
} catch (RuntimeException $exception) {
    error_log($exception->getMessage());
}
$selectedId = (int)($_GET['usuario'] ?? $_POST['user_id'] ?? 0);

$exceptionsReady = $overtimeReady && overtime_exceptions_ready($pdo);
$exceptionOptions = null;
$exceptionIds = [];
if ($exceptionsReady && $selectedId > 0) {
    $exceptionIds = overtime_exception_ids($pdo, $selectedId);
    try {
        [$employeeId, $employeeName] = overtime_employee_columns();
        $exceptionOptions = db_admp24()->query("SELECT $employeeId AS id, $employeeName AS nombre, id_departamento
            FROM dbo.cat_empleados WHERE estatus = 'A' ORDER BY nombre, id")->fetchAll(PDO::FETCH_UNIQUE | PDO::FETCH_ASSOC);
    } catch (Throwable $exception) {
        error_log('[Excepciones de horas extras] ' . $exception->getMessage());
    }
}

try {
    $users = $pdo->query("SELECT id, username FROM dbo.sys_user WHERE id <> " . superadmin_id() . " ORDER BY username")->fetchAll(PDO::FETCH_ASSOC);
} catch (Throwable $exception) {
    $error = 'No se pudieron consultar las cuentas de sys_user.';
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && !$error) {
    if (!hash_equals(csrf_token(), (string)($_POST['csrf'] ?? ''))) {
        $error = 'La solicitud venció. Recarga la página.';
    } else {
        try {
            $target = $pdo->prepare("SELECT username FROM dbo.sys_user WHERE id = ? AND id <> " . superadmin_id());
            $target->execute([$selectedId]);
            $targetUsername = $target->fetchColumn();
            if (!$targetUsername) throw new InvalidArgumentException('Selecciona una cuenta distinta del superadmin.');

            $values = [];
            foreach ($catalog as $permission => $_label) $values[$permission] = isset($_POST['permissions'][$permission]) ? 1 : 0;
            if (!$values['checador_module_view']) {
                if ($incidentReady) $values['incident_manage']=0;
                foreach (['report_view', 'employee_view', 'employee_create', 'schedule_view', 'schedule_manage', 'sync_run'] as $permission) {
                    $values[$permission] = 0;
                }
            }
            if (!empty($values['incident_manage'])) $values['report_view']=1;
            if ($values['employee_create']) $values['employee_view'] = 1;
            if ($values['schedule_manage']) $values['schedule_view'] = 1;
            if ($values['legal_notifications_manage']) $values['legal_notifications_view'] = 1;

            if ($departmentsLoaded) {
                $departmentId = (int)($_POST['overtime_department_id'] ?? 0);
                if (($departmentId !== 0 && !isset($departments[$departmentId])) || ($values['overtime_capture'] && !$departmentId)) {
                    throw new InvalidArgumentException('Selecciona un departamento válido de ADMP24 para la captura.');
                }
                $values['overtime_department_id'] = $departmentId ?: null;
            } elseif ($overtimeReady && $values['overtime_capture']) {
                $previous = $pdo->prepare('SELECT overtime_department_id FROM dbo.rh_user_permissions WHERE user_id = ?');
                $previous->execute([$selectedId]);
                if (!(int)$previous->fetchColumn()) {
                    throw new InvalidArgumentException('ADMP24 no está disponible para asignar un departamento.');
                }
            }

            if (!$payrollReady) unset($values['payroll_manage'], $values['payroll_close']);
            elseif ($values['payroll_close']) $values['payroll_manage'] = 1;
            if (!$overtimeReady) {
                unset($values['overtime_capture'], $values['overtime_review'], $values['overtime_periods']);
            }

            if (!$anniversariesReady) {
                unset($values['anniversaries_view']);
            }

            if (!$seniorityReady) {
                unset($values['seniority_view']);
            }

            if (!$interviewsReady) {
                unset($values['interviews_view'], $values['interviews_manage']);
            } elseif ($values['interviews_manage']) {
                $values['interviews_view'] = 1;
            }

            if (!$approvalReady) {
                unset($values['overtime_approve']);
            } elseif ($values['overtime_approve'] && $overtimeReady) {
                $values['overtime_review'] = 1;
            }

            if (!$calendarReady) {
                unset($values['calendar_view'], $values['calendar_manage']);
            } elseif ($values['calendar_manage']) {
                $values['calendar_view'] = 1;
            }

            if (!$credentialsReady) {
                unset($values['credentials_view']);
            }
            if (!$vacationsManageReady) {
                unset($values['vacations_manage']);
            } elseif ($values['vacations_manage']) {
                $values['vacations_view'] = 1;
            }
            if (!$vacationsReady) {
                unset($values['vacations_view']);
            }

            if (!$deleteReady) {
                unset($values['overtime_delete']);
            }
            if (!$editReady) {
                unset($values['overtime_edit']);
            }

            $saveExceptions = $exceptionOptions !== null && ($_POST['exceptions_present'] ?? '') === '1';
            $requested = [];
            if ($saveExceptions) {
                $inputs = $_POST['overtime_exceptions'] ?? [];
                if (!is_array($inputs) || count($inputs) > 100) {
                    throw new InvalidArgumentException('Selecciona hasta 100 empleados de excepción.');
                }
                foreach ($inputs as $input) {
                    $id = filter_var($input, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
                    if ($id === false || (!isset($exceptionOptions[$id]) && !in_array($id, $exceptionIds, true))) {
                        throw new InvalidArgumentException('Una excepción ya no está disponible. Recarga la cuenta.');
                    }
                    $requested[$id] = $id;
                }
            }
            $pdo->beginTransaction();
            $existing = $pdo->prepare('SELECT COUNT(*) FROM dbo.rh_user_permissions WITH (UPDLOCK, HOLDLOCK) WHERE user_id = ?');
            $existing->execute([$selectedId]);
            $fields = array_keys($values);
            $hasPermissions = (int)$existing->fetchColumn() > 0;
            $existing->closeCursor();
            if ($hasPermissions) {
                $setters = array_map(static fn($field) => '[' . $field . '] = ?', $fields);
                $update = $pdo->prepare('UPDATE dbo.rh_user_permissions SET ' . implode(', ', $setters) . ', updated_by = ?, updated_at = SYSUTCDATETIME() WHERE user_id = ?');
                $update->execute([...array_values($values), (int)$_SESSION['app_user_id'], $selectedId]);
            } else {
                $columns = implode(', ', array_map(static fn($field) => '[' . $field . ']', array_merge(['user_id'], $fields, ['updated_by'])));
                $placeholders = implode(', ', array_fill(0, count($fields) + 2, '?'));
                $insert = $pdo->prepare('INSERT INTO dbo.rh_user_permissions (' . $columns . ') VALUES (' . $placeholders . ')');
                $insert->execute([$selectedId, ...array_values($values), (int)$_SESSION['app_user_id']]);
            }
            if ($saveExceptions) {
                $pdo->prepare('DELETE FROM dbo.rh_overtime_employee_exceptions WHERE user_id = ?')->execute([$selectedId]);
                $insertException = $pdo->prepare('INSERT INTO dbo.rh_overtime_employee_exceptions (user_id, employee_id) VALUES (?, ?)');
                foreach ($requested as $id) {
                    $insertException->execute([$selectedId, $id]);
                }
            }
            audit_event('USER_PERMISSIONS_CHANGED', 'Se actualizaron permisos de ' . $targetUsername . '.', (int)$_SESSION['app_user_id']);
            $pdo->commit();
            header('Location: settings.php?tab=permisos&usuario=' . $selectedId . '&guardado=1', true, 303);
            exit;
        } catch (Throwable $exception) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            $error = $exception instanceof InvalidArgumentException
                ? $exception->getMessage()
                : 'No se pudieron guardar los permisos. Ejecuta sql/user_permissions.sql y revisa permisos SQL. Detalle: ' . $exception->getMessage();
        }
    }
}

$selectedUser = null;
$permissionUpdate = null;
$permissions = array_fill_keys(array_keys($catalog), false);
if ($selectedId > 0) {
    foreach ($users as $user) if ((int)$user['id'] === $selectedId) $selectedUser = $user;
    if ($selectedUser) {
        try {
            $stmt = $pdo->prepare('SELECT * FROM dbo.rh_user_permissions WHERE user_id = ?');
            $stmt->execute([$selectedId]);
            $row = $stmt->fetch(PDO::FETCH_ASSOC);
            if ($row) {
                $permissionUpdate = $row;
                foreach ($catalog as $permission => $_label) $permissions[$permission] = (bool)($row[$permission] ?? false);
                $departmentId = (int)($row['overtime_department_id'] ?? 0);
            }
        } catch (Throwable $exception) {
            $error = $error ?: 'Ejecuta sql/user_permissions.sql para habilitar el panel de permisos.';
        }
    }
}
$branding = branding_settings($pdo);
$groups = [
    ['payroll','Reporte para Nóminas', $payrollReady ? ['payroll_manage','payroll_close'] : [], 'prenomina.sql'],
    ['checador', 'Checador', ['checador_module_view','report_view','employee_view','employee_create','schedule_view','schedule_manage','sync_run',...($incidentReady?['incident_manage']:[])], null],
    ['overtime', 'Horas extras', $overtimeReady ? array_merge(['overtime_capture','overtime_review','overtime_periods'], $approvalReady ? ['overtime_approve'] : [], $deleteReady ? ['overtime_delete'] : [], $editReady ? ['overtime_edit'] : []) : [], 'overtime.sql'],
    ['vacations', 'Vacaciones', $vacationsReady ? array_merge(['vacations_view'], $vacationsManageReady ? ['vacations_manage'] : []) : [], 'vacations_permissions.sql'],
    ['interviews', 'Entrevistas y vacantes', $interviewsReady ? ['interviews_view','interviews_manage'] : [], 'interviews.sql'],
    ['credentials', 'Licencias y aptos médicos', $credentialsReady ? ['credentials_view'] : [], 'credentials_permissions.sql'],
    ['seniority', 'Antigüedad del personal', $seniorityReady ? ['seniority_view'] : [], 'seniority_permissions.sql'],
    ['anniversaries', 'Cumpleaños y aniversarios', $anniversariesReady ? ['anniversaries_view'] : [], 'anniversaries_permissions.sql'],
    ['calendar', 'Calendario laboral', $calendarReady ? ['calendar_view','calendar_manage'] : [], 'portal_improvements.sql'],
    ['legal', 'Notificaciones legales', ['legal_notifications_view','legal_notifications_manage'], null],
    ['settings', 'Configuración y cuentas', ['settings_manage','platform_users_manage'], null],
];
$dependencies = [
    'incident_manage'=>'report_view', 'employee_create'=>'employee_view', 'schedule_manage'=>'schedule_view',
    'legal_notifications_manage'=>'legal_notifications_view', 'interviews_manage'=>'interviews_view',
    'calendar_manage'=>'calendar_view', 'vacations_manage'=>'vacations_view', 'overtime_approve'=>'overtime_review',
    'payroll_close'=>'payroll_manage',
];
?>
<!doctype html>
<html lang="es"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">
<title>Permisos · Configuración</title><link rel="stylesheet" href="assets/app.css"><link rel="stylesheet" href="assets/permissions.css?v=2">
<link rel="icon" href="favicon.php" sizes="any"></head>
<body class="portal-page" style="--brand:<?=h($branding['accent_color'])?>;--brand-dark:<?=h($branding['dark_color'])?>"><main>
<div class="brandbar"><img src="logo.php" alt="<?=h($branding['brand_name'])?>"><div class="brand-caption"><strong><?=h($branding['brand_name'])?></strong><?=h($_SESSION['app_username'] ?? '')?></div></div>
<?php render_module_tabs('settings'); ?><h1>Configuración</h1><?php render_settings_tabs('permisos'); ?>
<?php if ($error): ?><p class="error" role="alert"><?=h($error)?></p><?php endif; ?>
<?php if ($notice): ?><p class="ok" role="status"><?=h($notice)?></p><?php endif; ?>
<div class="permission-layout">
<aside class="permission-account card" aria-label="Cuentas">
<h2>Cuentas</h2>
<label>Buscar cuenta<input id="permission-account-search" type="search" placeholder="Nombre de usuario" autocomplete="off"></label>
<ul id="permission-account-list">
<?php foreach ($users as $user): ?>
<li><a href="settings.php?tab=permisos&amp;usuario=<?=h($user['id'])?>" <?=$selectedId === (int)$user['id'] ? 'aria-current="page"' : ''?>><?=h($user['username'])?></a></li>
<?php endforeach; ?>
</ul>
<p id="permission-account-empty" class="hint" <?=$users ? 'hidden' : ''?>>No hay cuentas que coincidan.</p>
</aside>
<?php if ($selectedUser): ?>
<form method="post" id="permission-editor" action="settings.php?tab=permisos">
<input type="hidden" name="csrf" value="<?=h(csrf_token())?>">
<input type="hidden" name="user_id" value="<?=h($selectedId)?>">
<header class="permission-heading card">
<div><h2>Permisos de <?=h($selectedUser['username'])?></h2>
<?php if (!empty($permissionUpdate['updated_at'])): ?><p class="hint">Último cambio <?=h(format_utc_local($permissionUpdate['updated_at']))?> · Cuenta #<?=h($permissionUpdate['updated_by'] ?? '—')?></p><?php endif; ?>
</div>
<div class="permission-tools">
<label>Plantilla<select id="permission-preset"><option value="">Selecciona una plantilla</option><option value="rh">Recursos Humanos</option><option value="captura">Capturista de horas extras</option><option value="consulta">Consulta</option></select></label>
<button type="button" id="permission-apply" class="button-secondary" disabled>Aplicar plantilla</button>
</div>
</header>
<div class="permission-module-list">
<?php foreach ($groups as [$icon,$title,$keys,$migration]): ?>
<?php $enabled = count(array_filter($keys, static fn(string $key): bool => $permissions[$key])); ?>
<details class="permission-module" <?=($enabled > 0 || $icon === 'checador') ? 'open' : ''?>>
<summary><?=portal_icon($icon)?><span><?=h($title)?></span><small data-permission-count><?=h($keys ? $enabled . ' / ' . count($keys) : 'Requiere migración')?></small></summary>
<div class="permission-options">
<?php if (!$keys): ?><p class="hint">Ejecuta <?=h('sql/' . $migration)?> para habilitar estos permisos.</p><?php endif; ?>
<?php foreach ($keys as $key): ?>
<label class="permission-option"><input type="checkbox" name="permissions[<?=h($key)?>]" value="1" <?=$permissions[$key] ? 'checked' : ''?>>
<span><?=h($catalog[$key])?><?php if (isset($dependencies[$key])): ?><small>Incluye el permiso de consulta correspondiente.</small><?php endif; ?></span>
</label>
<?php endforeach; ?>
<?php if ($icon === 'overtime' && $overtimeReady): ?>
<?php if ($departmentsLoaded): ?>
<label class="permission-department">Departamento para captura<select name="overtime_department_id"><option value="0">Sin asignar</option>
<?php foreach ($departments as $id => $name): ?><option value="<?=h($id)?>" <?=(int)$id === $departmentId ? 'selected' : ''?>><?=h($name)?></option><?php endforeach; ?>
</select></label>
<?php else: ?><p class="hint">ADMP24 no está disponible. Se conservará el departamento guardado.</p><?php endif; ?>
<?php if (!$exceptionsReady): ?>
<p class="hint">Ejecuta sql/overtime_employee_exceptions.sql para configurar empleados de excepción.</p>
<?php elseif ($exceptionOptions === null): ?>
<p class="hint">No se pudo cargar el catálogo de empleados. Se conservarán las excepciones guardadas.</p>
<?php else: ?>
<section class="permission-exceptions" aria-labelledby="exceptions-title">
<h3 id="exceptions-title">Empleados de otros departamentos</h3>
<input type="hidden" name="exceptions_present" value="1">
<div class="permission-exception-tools">
<label>Buscar empleado<input id="exception-search" type="search" placeholder="Nombre, departamento o ID"></label>
<label class="permission-option" id="exception-selected-toggle" hidden><input id="exception-selected-only" type="checkbox"> Solo seleccionados</label>
<span id="exception-count" aria-live="polite"></span>
</div>
<div class="permission-exception-list">
<?php foreach ($exceptionOptions as $id => $option): ?>
<label class="permission-option" data-exception <?=in_array((int)$id, $exceptionIds, true) ? '' : 'hidden'?>><input type="checkbox" name="overtime_exceptions[]" value="<?=h($id)?>" <?=in_array((int)$id, $exceptionIds, true) ? 'checked' : ''?>>
<span><?=h($option['nombre'])?><small><?=h($departments[$option['id_departamento']] ?? 'Sin departamento')?> · ID <?=h($id)?></small></span></label>
<?php endforeach; ?>
<?php foreach (array_diff($exceptionIds, array_keys($exceptionOptions)) as $id): ?>
<label class="permission-option" data-exception><input type="checkbox" name="overtime_exceptions[]" value="<?=h($id)?>" checked><span>ID <?=h($id)?><small>Inactivo o fuera del catálogo</small></span></label>
<?php endforeach; ?>
</div>
<p class="hint" id="exception-empty" hidden>No hay empleados que coincidan.</p>
<p class="hint">Marca a quienes quieras habilitar y pulsa Guardar permisos.</p>
</section>
<?php endif; ?>
<?php endif; ?>
</div>
</details>
<?php endforeach; ?>
</div>
<footer class="permission-save"><span id="permission-status" aria-live="polite">Revisa los permisos antes de guardar.</span><button type="submit">Guardar permisos</button></footer>
</form>
<?php else: ?>
<section class="permission-empty card"><h2>Selecciona una cuenta</h2><p>Elige una cuenta para consultar o editar sus permisos.</p></section>
<?php endif; ?>
</div>
</main><script>
const accountSearch = document.getElementById('permission-account-search');
const accounts = [...document.querySelectorAll('#permission-account-list li')];
accountSearch.addEventListener('input', () => {
    const term = accountSearch.value.trim().toLocaleLowerCase('es');
    accounts.forEach(item => { item.hidden = !item.textContent.trim().toLocaleLowerCase('es').includes(term); });
    document.getElementById('permission-account-empty').hidden = accounts.some(item => !item.hidden);
});
const exceptionSearch = document.getElementById('exception-search');
if (exceptionSearch) {
    const items = [...document.querySelectorAll('[data-exception]')];
    const onlySelected = document.getElementById('exception-selected-only');
    document.getElementById('exception-selected-toggle').hidden = false;
    const normalize = value => value.toLocaleLowerCase('es').normalize('NFD').replace(/[\u0300-\u036f]/g, '');
    const updateExceptions = () => {
        const query = normalize(exceptionSearch.value.trim());
        const terms = query.split(/\s+/);
        let selected = 0;
        let matches = 0;
        let visible = 0;
        for (const item of items) {
            const checked = item.querySelector('input').checked;
            selected += Number(checked);
            const match = query !== '' && !onlySelected.checked
                ? terms.every(term => normalize(item.textContent).includes(term))
                : checked && terms.every(term => normalize(item.textContent).includes(term));
            if (match) ++matches;
            item.hidden = !match || (query !== '' && !onlySelected.checked && visible >= 8);
            if (!item.hidden) ++visible;
        }
        document.getElementById('exception-count').textContent = selected + ' seleccionados';
        const message = document.getElementById('exception-empty');
        message.hidden = visible > 0 && matches === visible;
        message.textContent = matches > visible ? 'Mostrando 8 coincidencias. Escribe más para acotar la búsqueda.'
            : query ? 'No hay empleados que coincidan.' : 'Busca un empleado para agregarlo.';

    };
    exceptionSearch.addEventListener('input', updateExceptions);
    onlySelected.addEventListener('change', updateExceptions);
    document.querySelector('.permission-exception-list').addEventListener('change', updateExceptions);
    updateExceptions();
}
const editor = document.getElementById('permission-editor');
if (editor) {
    const preset = document.getElementById('permission-preset');
    const apply = document.getElementById('permission-apply');
    const status = document.getElementById('permission-status');
    const controls = new Map([...editor.querySelectorAll('input[name^="permissions["]')]
        .map(field => [field.name.slice(12, -1), field]));
    const dependencies = <?=json_encode($dependencies, JSON_THROW_ON_ERROR)?>;
    const checador = ['report_view','employee_view','employee_create','schedule_view','schedule_manage','sync_run'<?=$incidentReady?",'incident_manage'":''?>];
    const templates = {
        rh: ['checador_module_view','report_view','employee_view','overtime_review','interviews_view','interviews_manage','anniversaries_view','seniority_view','calendar_view'],
        captura: ['overtime_capture'],
        consulta: ['checador_module_view','report_view','employee_view','anniversaries_view','seniority_view','calendar_view']
    };
    const sync = () => {
        for (const key of checador) controls.get(key).disabled = !controls.get('checador_module_view').checked;
        for (const [manage, view] of Object.entries(dependencies)) {
            if (controls.get(manage)?.checked && !controls.get(manage).disabled && controls.has(view)) {
                controls.get(view).checked = true;
            }
        }
        for (const section of editor.querySelectorAll('.permission-module')) {
            const fields = [...section.querySelectorAll('input[name^="permissions["]')];
            if (fields.length) section.querySelector('[data-permission-count]').textContent =
                fields.filter(field => field.checked && !field.disabled).length + ' / ' + fields.length;
        }
    };
    sync();
    const initial = new URLSearchParams(new FormData(editor)).toString();
    const changed = () => initial !== new URLSearchParams(new FormData(editor)).toString();
    const refresh = () => {
        sync();
        status.textContent = !changed()
            ? 'Sin cambios pendientes' : 'Cambios sin guardar';
    };
    refresh();
    editor.addEventListener('change', refresh);
    document.getElementById('permission-account-list').addEventListener('click', event => {
        if (event.target.closest('a') && changed() && !window.confirm('Hay cambios sin guardar. ¿Cambiar de cuenta?')) {
            event.preventDefault();
        }
    });
    preset.addEventListener('change', () => { apply.disabled = !Object.hasOwn(templates, preset.value); });
    apply.addEventListener('click', () => {
        const template = templates[preset.value];
        if (!template) return;
        for (const [key, field] of controls) field.checked = template.includes(key);
        refresh();
        for (const section of editor.querySelectorAll('.permission-module')) {
            if (section.querySelector('input:checked:not(:disabled)')) section.open = true;
        }
    });
}
</script></body></html>
