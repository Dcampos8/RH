<?php
declare(strict_types=1);

date_default_timezone_set('America/Mexico_City');

if (session_status() !== PHP_SESSION_ACTIVE) {
    $secure = !empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off';
    session_name('RHSESSID');
    ini_set('session.use_strict_mode', '1');
    session_set_cookie_params(['httponly' => true, 'secure' => $secure, 'samesite' => 'Lax']);
    session_cache_limiter('nocache');
    session_start();
}
require_once __DIR__ . '/db.php';
require_once __DIR__ . '/audit.php';

function portal_is_local_request(): bool
{
    $host = strtolower((string)($_SERVER['HTTP_HOST'] ?? ''));
    return in_array($_SERVER['REMOTE_ADDR'] ?? '', ['127.0.0.1', '::1'], true)
        && (bool)preg_match('/^(?:localhost|127[.]0[.]0[.]1|\[::1\])(?::[0-9]+)?$/D', $host)
        && !isset($_SERVER['HTTP_FORWARDED']) && !isset($_SERVER['HTTP_X_FORWARDED_FOR'])
        && !isset($_SERVER['HTTP_X_REAL_IP']);
}

function csrf_token(): string
{
    if (empty($_SESSION['csrf'])) $_SESSION['csrf'] = bin2hex(random_bytes(32));
    return (string)$_SESSION['csrf'];
}

function require_login(): void
{
    if (empty($_SESSION['app_user_id'])) {
        header('Location: login.php', true, 303);
        exit;
    }
}

function require_admin(): void
{
    require_login();
    if (!is_admin_user()) {
        http_response_code(403);
        exit('No tienes permiso para esta sección.');
    }
}

function permission_catalog(): array
{
    return [
        'payroll_manage' => 'Capturar pagos y descuentos y exportar el reporte',
        'payroll_close' => 'Configurar semana, cerrar y reabrir (requiere gestión)',
        'checador_module_view' => 'Acceder al módulo Checador',
        'incident_manage' => 'Registrar y cancelar incidencias de asistencia',
        'report_view' => 'Ver reportes y exportar a CSV',
        'employee_view' => 'Ver empleados del checador',
        'employee_create' => 'Dar de alta empleados y cambiar su estatus',
        'schedule_view' => 'Ver horarios asignados',
        'schedule_manage' => 'Crear turnos y administrar horarios',
        'platform_users_manage' => 'Consultar y renombrar usuarios (sin crear cuentas ni cambiar contraseñas ajenas)',
        'settings_manage' => 'Cambiar configuración y marca del portal',
        'sync_run' => 'Ejecutar sincronización con el reloj',
        'overtime_capture' => 'Capturar horas extras del departamento asignado',
        'overtime_review' => 'Consultar horas extras de todos los departamentos',
        'vacations_manage' => 'Cargar saldos y gestionar movimientos de vacaciones',
        'vacations_view' => 'Consultar y exportar vacaciones',
        'credentials_view' => 'Consultar licencias y aptos médicos',
        'calendar_view' => 'Consultar calendario laboral',
        'calendar_manage' => 'Administrar calendario laboral',
        'overtime_delete' => 'Eliminar capturas de horas extras',
        'overtime_edit' => 'Editar capturas de horas extras',
        'overtime_approve' => 'Aprobar o rechazar horas extras',
        'overtime_periods' => 'Configurar semanas de horas extras',
        'interviews_view' => 'Consultar entrevistas y vacantes',
        'interviews_manage' => 'Gestionar entrevistas, comentarios y vacantes',
        'seniority_view' => 'Consultar y exportar antigüedad del personal',
        'anniversaries_view' => 'Consultar cumpleaños y aniversarios laborales',
        'legal_notifications_view' => 'Acceder al módulo Notificaciones legales (consulta)',
        'legal_notifications_manage' => 'Capturar, editar y eliminar notificaciones legales',
    ];
}

function superadmin_registered(): bool
{
    return (bool)db()->query("SELECT OBJECT_ID(N'dbo.rh_superadmin', N'U')")->fetchColumn();
}

function superadmin_id(): int
{
    static $id = null;
    if ($id === null) {
        $sql = superadmin_registered()
            ? 'SELECT user_id FROM dbo.rh_superadmin WHERE singleton = 1'
            : "SELECT id FROM dbo.sys_user WHERE LOWER(username) COLLATE Latin1_General_100_BIN2 = N'admin'";
        $id = (int)db()->query($sql)->fetchColumn();
    }
    return $id;
}

function is_admin_user(): bool
{
    $id = (int)($_SESSION['app_user_id'] ?? 0);
    return $id > 0 && $id === superadmin_id();
}

function current_user_permissions(): array
{
    static $cache = [];
    $userId = (int)($_SESSION['app_user_id'] ?? 0);
    if (is_admin_user()) return array_replace(array_fill_keys(array_keys(permission_catalog()), true), ['overtime_approve' => false]);
    if (isset($cache[$userId])) return $cache[$userId];

    $permissions = array_fill_keys(array_keys(permission_catalog()), false);
    if ($userId > 0) {
        try {
            $stmt = db()->prepare("SELECT * FROM dbo.rh_user_permissions WHERE user_id = ?");
            $stmt->execute([$userId]);
            $row = $stmt->fetch(PDO::FETCH_ASSOC);
            if ($row) {
                foreach (permission_catalog() as $key => $_label) $permissions[$key] = (bool)($row[$key] ?? false);
            }
        } catch (Throwable $exception) {
            // A missing permission table never grants elevated access.
        }
    }
    if ($permissions['vacations_manage']) $permissions['vacations_view'] = true;
    if ($permissions['calendar_manage']) $permissions['calendar_view'] = true;
    if ($permissions['overtime_approve']) $permissions['overtime_review'] = true;
    if ($permissions['interviews_manage']) $permissions['interviews_view'] = true;
    if ($permissions['employee_create']) $permissions['employee_view'] = true;
    if ($permissions['schedule_manage']) $permissions['schedule_view'] = true;
    if ($permissions['legal_notifications_manage']) $permissions['legal_notifications_view'] = true;
    if ($permissions['incident_manage']) $permissions['report_view']=true;
    if (!$permissions['checador_module_view']) {
        $permissions['incident_manage']=false;
        foreach (['report_view', 'employee_view', 'employee_create', 'schedule_view', 'schedule_manage', 'sync_run'] as $permission) {
            $permissions[$permission] = false;
        }
    }
    return $cache[$userId] = $permissions;
}

function has_permission(string $permission): bool
{
    if (!array_key_exists($permission, permission_catalog())) return false;
    $installed = portal_database_config()['installed_permissions'] ?? null;
    if ($installed !== null && !in_array($permission, $installed, true)
        && !($permission==='incident_manage' && in_array('report_view',$installed,true))
        && !(in_array($permission, ['payroll_manage','payroll_close'], true) && in_array('overtime_review', $installed, true))
        && !($permission === 'overtime_edit' && in_array('overtime_capture', $installed, true))) return false;
    if ($permission === 'overtime_approve' && is_admin_user()) return false;
    if (is_admin_user()) return true;
    return current_user_permissions()[$permission] ?? false;
}

function require_permission(string $permission): void
{
    require_login();
    if (!has_permission($permission)) {
        http_response_code(403);
        exit('No tienes permiso para esta sección. Solicita acceso al administrador.');
    }
}

function default_user_route(): string
{
    if (is_admin_user() && has_permission('report_view')) return 'dashboard_checador.php';
    foreach ([
        'report_view' => 'dashboard_checador.php',
        'employee_view' => 'empleados.php',
        'schedule_view' => 'horarios.php',
        'platform_users_manage' => 'users.php',
        'settings_manage' => 'settings.php',
        'legal_notifications_view' => 'notificaciones_legales.php',
        'anniversaries_view' => 'aniversarios.php',
        'seniority_view' => 'antiguedad.php',
        'interviews_view' => 'entrevistas.php',
        'overtime_capture' => 'horas_extras.php',
        'payroll_manage' => 'prenomina.php',
        'overtime_review' => 'horas_extras.php',
        'calendar_view' => 'calendario.php',
        'credentials_view' => 'licencias_aptos.php',
        'vacations_view' => 'vacaciones_personal.php',
        'overtime_periods' => 'horas_extras.php',
    ] as $permission => $route) {
        if (has_permission($permission)) return $route;
    }
    return 'sin_acceso.php';
}

function h(mixed $value): string
{
    return htmlspecialchars((string)$value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

function format_utc_local(mixed $value): string
{
    if ($value === null || trim((string)$value) === '') return '—';
    try {
        return (new DateTimeImmutable((string)$value, new DateTimeZone('UTC')))
            ->setTimezone(new DateTimeZone('America/Mexico_City'))
            ->format('Y-m-d H:i:s');
    } catch (Throwable $exception) {
        return (string)$value;
    }
}
