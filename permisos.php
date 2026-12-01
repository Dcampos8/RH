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

try {
    $users = $pdo->query("SELECT id, username FROM dbo.sys_user WHERE LOWER(username) <> N'admin' ORDER BY username")->fetchAll(PDO::FETCH_ASSOC);
} catch (Throwable $exception) {
    $error = 'No se pudieron consultar las cuentas de sys_user.';
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && !$error) {
    if (!hash_equals(csrf_token(), (string)($_POST['csrf'] ?? ''))) {
        $error = 'La solicitud venció. Recarga la página.';
    } else {
        try {
            $target = $pdo->prepare("SELECT username FROM dbo.sys_user WHERE id = ? AND LOWER(username) <> N'admin'");
            $target->execute([$selectedId]);
            $targetUsername = $target->fetchColumn();
            if (!$targetUsername) throw new InvalidArgumentException('Selecciona una cuenta distinta de admin.');

            $values = [];
            foreach ($catalog as $permission => $_label) $values[$permission] = isset($_POST['permissions'][$permission]) ? 1 : 0;
            if (!$values['checador_module_view']) {
                foreach (['report_view', 'employee_view', 'employee_create', 'schedule_view', 'schedule_manage', 'sync_run'] as $permission) {
                    $values[$permission] = 0;
                }
            }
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

            $existing = $pdo->prepare('SELECT COUNT(*) FROM dbo.rh_user_permissions WHERE user_id = ?');
            $existing->execute([$selectedId]);
            $fields = array_keys($values);
            if ((int)$existing->fetchColumn() > 0) {
                $setters = array_map(static fn($field) => '[' . $field . '] = ?', $fields);
                $update = $pdo->prepare('UPDATE dbo.rh_user_permissions SET ' . implode(', ', $setters) . ', updated_by = ?, updated_at = SYSUTCDATETIME() WHERE user_id = ?');
                $update->execute([...array_values($values), (int)$_SESSION['app_user_id'], $selectedId]);
            } else {
                $columns = implode(', ', array_map(static fn($field) => '[' . $field . ']', array_merge(['user_id'], $fields, ['updated_by'])));
                $placeholders = implode(', ', array_fill(0, count($fields) + 2, '?'));
                $insert = $pdo->prepare('INSERT INTO dbo.rh_user_permissions (' . $columns . ') VALUES (' . $placeholders . ')');
                $insert->execute([$selectedId, ...array_values($values), (int)$_SESSION['app_user_id']]);
            }
            audit_event('USER_PERMISSIONS_CHANGED', 'Se actualizaron permisos de ' . $targetUsername . '.', (int)$_SESSION['app_user_id']);
            header('Location: settings.php?tab=permisos&usuario=' . $selectedId . '&guardado=1', true, 303);
            exit;
        } catch (Throwable $exception) {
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
?>
<!doctype html><html lang="es"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>Permisos · Configuración</title><link rel="stylesheet" href="assets/app.css"><style>.permission-grid{display:grid;grid-template-columns:repeat(auto-fit,minmax(260px,1fr));gap:12px}.permission-option{display:flex;align-items:flex-start;gap:11px;padding:14px;border:1px solid var(--line);border-radius:12px;background:#fff}.permission-option input{min-height:auto;margin-top:4px;accent-color:var(--brand)}.permission-option strong{display:block;color:var(--ink);font-size:14px}.permission-option small{display:block;margin-top:4px;color:var(--muted);font-weight:400}.permission-groups{display:grid;grid-template-columns:repeat(auto-fit,minmax(320px,1fr));gap:18px}.permission-groups h2{font-size:16px}</style><link rel="icon" href="favicon.php?v=<?=time()?>" sizes="any"></head><body class="portal-page" style="--brand:<?=h($branding['accent_color'])?>;--brand-dark:<?=h($branding['dark_color'])?>"><main><div class="brandbar"><img src="logo.php" alt="<?=h($branding['brand_name'])?>"><div class="brand-caption"><strong><?=h($branding['brand_name'])?></strong><?=h($_SESSION['app_username'] ?? '')?></div></div><?php render_module_tabs('settings'); ?><h1>Configuración</h1><?php render_settings_tabs('permisos'); ?>
<?php if ($error): ?><p class="error"><?=h($error)?></p><?php endif; ?><?php if ($notice): ?><p class="ok"><?=h($notice)?></p><?php endif; ?>
<section class="card"><form method="get" action="settings.php"><input type="hidden" name="tab" value="permisos"><label>Cuenta<select name="usuario" required><option value="">Selecciona un usuario</option><?php foreach ($users as $user): ?><option value="<?=h($user['id'])?>" <?=$selectedId === (int)$user['id'] ? 'selected' : ''?>><?=h($user['username'])?></option><?php endforeach; ?></select></label><button>Editar permisos</button></form></section>
<?php if ($selectedUser): ?>
<?php if (!empty($permissionUpdate['updated_at'])): ?><p class="hint">Último cambio <?=h(format_utc_local($permissionUpdate['updated_at']))?> · Cuenta #<?=h($permissionUpdate['updated_by'] ?? '—')?></p><?php endif; ?>
<label>Plantilla de permisos<select id="permission-preset"><option value="">Selecciona una plantilla</option><option value="rh">Recursos Humanos</option><option value="captura">Capturista de horas extras</option><option value="consulta">Consulta</option></select></label>
<form method="post" id="permission-editor" action="settings.php?tab=permisos"><input type="hidden" name="csrf" value="<?=h(csrf_token())?>"><input type="hidden" name="user_id" value="<?=h($selectedId)?>"><div class="permission-groups"><section class="card"><h2>Módulo Checador</h2><div class="permission-grid"><?php foreach (['checador_module_view', 'report_view', 'employee_view', 'employee_create', 'schedule_view', 'schedule_manage', 'sync_run'] as $key): ?><label class="permission-option"><input type="checkbox" name="permissions[<?=h($key)?>]" value="1" <?=$permissions[$key] ? 'checked' : ''?>><span><strong><?=h($catalog[$key])?></strong><small><?php if ($key === 'employee_create'): ?>También habilita la vista de empleados.<?php elseif ($key === 'schedule_manage'): ?>También habilita la vista de horarios.<?php else: ?>Define si verá el módulo completo o la sección correspondiente.<?php endif; ?></small></span></label><?php endforeach; ?></div></section><section class="card"><h2>Configuración y usuarios de plataforma</h2><div class="permission-grid">
<?php foreach (['settings_manage', 'platform_users_manage'] as $key): ?>
<label class="permission-option"><input type="checkbox" name="permissions[<?=h($key)?>]" value="1" <?=$permissions[$key] ? 'checked' : ''?>><strong><?=h($catalog[$key])?></strong></label>
<?php endforeach; ?>
</div></section><section class="card"><h2>Módulo Notificaciones legales</h2><div class="permission-grid"><?php foreach (['legal_notifications_view', 'legal_notifications_manage'] as $key): ?><label class="permission-option"><input type="checkbox" name="permissions[<?=h($key)?>]" value="1" <?=$permissions[$key] ? 'checked' : ''?>><span><strong><?=h($catalog[$key])?></strong><small>Da acceso a la consulta; la casilla de administración permite capturar, editar y eliminar.</small></span></label><?php endforeach; ?></div></section><section class="card"><h2>Cumpleaños y aniversarios</h2>
<?php if ($anniversariesReady): ?>
<label class="permission-option"><input type="checkbox" name="permissions[anniversaries_view]" value="1" <?=$permissions['anniversaries_view'] ? 'checked' : ''?>><strong><?=h($catalog['anniversaries_view'])?></strong></label>
<?php else: ?><p class="hint">Ejecuta sql/anniversaries_permissions.sql para habilitar este permiso.</p><?php endif; ?>
</section><section class="card"><h2>Antigüedad del personal</h2>
<?php if ($seniorityReady): ?>
<label class="permission-option"><input type="checkbox" name="permissions[seniority_view]" value="1" <?=$permissions['seniority_view'] ? 'checked' : ''?>><strong><?=h($catalog['seniority_view'])?></strong></label>
<?php else: ?><p class="hint">Ejecuta sql/seniority_permissions.sql para habilitar este permiso.</p><?php endif; ?>
</section><section class="card"><h2>Entrevistas y vacantes</h2>
<?php if ($interviewsReady): ?>
<div class="permission-grid">
<?php foreach (['interviews_view', 'interviews_manage'] as $key): ?>
<label class="permission-option"><input type="checkbox" name="permissions[<?=h($key)?>]" value="1" <?=$permissions[$key] ? 'checked' : ''?>><strong><?=h($catalog[$key])?></strong></label>
<?php endforeach; ?>
</div>
<?php else: ?><p class="hint">Ejecuta sql/interviews.sql para habilitar estos permisos.</p><?php endif; ?>
</section><section class="card"><h2>Vacaciones</h2>
<?php if ($vacationsReady): ?>
<label class="permission-option"><input type="checkbox" name="permissions[vacations_view]" value="1" <?=$permissions['vacations_view'] ? 'checked' : ''?>><?=h($catalog['vacations_view'])?></label>
<?php if ($vacationsManageReady): ?>
<label class="permission-option"><input type="checkbox" name="permissions[vacations_manage]" value="1" <?=$permissions['vacations_manage'] ? 'checked' : ''?>><?=h($catalog['vacations_manage'])?></label>
<?php endif; ?>
<?php else: ?><p>Ejecuta sql/vacations_permissions.sql para habilitar el permiso.</p><?php endif; ?>
</section><section class="card"><h2>Licencias y aptos médicos</h2>
<?php if ($credentialsReady): ?>
<label class="permission-option"><input type="checkbox" name="permissions[credentials_view]" value="1" <?=$permissions['credentials_view'] ? 'checked' : ''?>><?=h($catalog['credentials_view'])?></label>
<?php else: ?><p>Ejecuta sql/credentials_permissions.sql para habilitar el permiso.</p><?php endif; ?>
</section><section class="card"><h2>Calendario laboral</h2>
<?php if ($calendarReady): ?>
<?php foreach (['calendar_view','calendar_manage'] as $key): ?>
<label class="permission-option"><input type="checkbox" name="permissions[<?=h($key)?>]" value="1" <?=$permissions[$key] ? 'checked' : ''?>><?=h($catalog[$key])?></label>
<?php endforeach; ?>
<?php else: ?><p>Ejecuta sql/portal_improvements.sql para habilitar el calendario.</p><?php endif; ?>
</section><section class="card"><h2>Módulo Horas extras</h2>
<?php if ($overtimeReady): ?><div class="permission-grid">
<?php foreach (array_merge(['overtime_capture', 'overtime_review', 'overtime_periods'], $approvalReady ? ['overtime_approve'] : []) as $key): ?>
<label class="permission-option"><input type="checkbox" name="permissions[<?=h($key)?>]" value="1" <?=$permissions[$key] ? 'checked' : ''?>><strong><?=h($catalog[$key])?></strong></label>
<?php endforeach; ?>
<?php if ($departmentsLoaded): ?>
<label>Departamento para captura<select name="overtime_department_id"><option value="0">Sin asignar</option>
<?php foreach ($departments as $id => $name): ?><option value="<?=h($id)?>" <?=$id === $departmentId ? 'selected' : ''?>><?=h($name)?></option><?php endforeach; ?>
</select></label>
<?php else: ?><p class="hint">ADMP24 no está disponible. Se conservará el departamento guardado.</p><?php endif; ?>
</div><?php else: ?><p class="hint">Ejecuta sql/overtime.sql para habilitar estos permisos.</p><?php endif; ?>
</section></div><section class="card"><button>Guardar permisos de <?=h($selectedUser['username'])?></button><p class="hint">Habilita primero el acceso al módulo y después selecciona qué secciones puede usar. El acceso para administrar Notificaciones legales también incluye consulta. La aprobación de horas extras se activa por separado en cuentas asignables.</p></section></form><?php endif; ?>
</main><script>
const preset = document.getElementById('permission-preset');
if (preset) {
  const templates = {
    rh: ['checador_module_view','report_view','employee_view','overtime_review','interviews_view','interviews_manage','anniversaries_view','seniority_view','calendar_view'],
    captura: ['overtime_capture'],
    consulta: ['checador_module_view','report_view','employee_view','anniversaries_view','seniority_view','calendar_view']
  };
  preset.addEventListener('change', () => {
    if (!templates[preset.value]) return;
    const fields = document.querySelectorAll('#permission-editor input[type="checkbox"]');
    for (const field of fields) {
      field.checked = templates[preset.value].includes(field.name.slice(12, -1));
    }
    document.querySelector('#permission-editor [name="permissions[checador_module_view]"]').dispatchEvent(new Event('change'));
  });
}
const checadorModule = document.querySelector('[name="permissions[checador_module_view]"]');
if (checadorModule) {
  const checadorKeys = ['report_view','employee_view','employee_create','schedule_view','schedule_manage','sync_run'];
  const checadorControls = checadorKeys.map(key => document.querySelector('[name="permissions[' + key + ']"]')).filter(Boolean);
  const updateChecadorControls = () => { for (const control of checadorControls) { control.disabled = !checadorModule.checked; if (!checadorModule.checked) control.checked = false; } };
  checadorModule.addEventListener('change', updateChecadorControls);
  updateChecadorControls();
}
const legalManage = document.querySelector('[name="permissions[legal_notifications_manage]"]');
const legalView = document.querySelector('[name="permissions[legal_notifications_view]"]');
if (legalManage && legalView) legalManage.addEventListener('change', () => { if (legalManage.checked) legalView.checked = true; });
</script></body></html>
