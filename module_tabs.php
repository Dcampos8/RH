<?php
declare(strict_types=1);

function portal_modules(): array
{
    $checadorRoute = 'sin_acceso.php';
    foreach ([
        'report_view' => 'dashboard_checador.php',
        'employee_view' => 'empleados.php',
        'schedule_view' => 'horarios.php',
        'sync_run' => 'sin_acceso.php',
    ] as $permission => $route) {
        if (has_permission($permission)) {
            $checadorRoute = $route;
            break;
        }
    }
    return [
        ['inicio', 'Inicio', 'inicio.php', true],
        ['vacations', 'Vacaciones', 'vacaciones_personal.php', has_permission('vacations_view')],
        ['credentials', 'Licencias y aptos médicos', 'licencias_aptos.php', has_permission('credentials_view')],
        ['calendar', 'Calendario laboral', 'calendario.php', has_permission('calendar_view')],
        ['checador', 'Checador', $checadorRoute, has_permission('checador_module_view')],
        ['movil', 'Checador móvil', 'movil_admin.php', is_admin_user()],
        ['access', 'Entrega de accesos', 'entrega_accesos.php', is_admin_user()],
        ['overtime', 'Horas extras', 'horas_extras.php', has_permission('overtime_capture') || has_permission('overtime_review') || has_permission('overtime_periods')],
        ['payroll', 'Reporte para Nóminas', 'prenomina.php', has_permission('payroll_manage')],
        ['anniversaries', 'Cumpleaños y aniversarios', 'aniversarios.php', has_permission('anniversaries_view')],
        ['interviews', 'Entrevistas y vacantes', 'entrevistas.php', has_permission('interviews_view')],
        ['seniority', 'Antigüedad del personal', 'antiguedad.php', has_permission('seniority_view')],
        ['legal', 'Notificaciones legales', 'notificaciones_legales.php', has_permission('legal_notifications_view')],
        ['users', 'Usuarios de plataforma', 'users.php', has_permission('platform_users_manage')],
        ['settings', 'Configuración', 'settings.php', has_permission('settings_manage')],
    ];
}

function render_module_tabs(string $activeModule): void
{
    ?>
    <link rel="stylesheet" href="assets/menu.css?v=<?=filemtime(__DIR__.'/assets/menu.css')?>">
    <nav class="portal-nav" aria-label="Módulos principales">
        <div class="portal-nav-title"><span>Módulos</span>
            <button type="button" class="nav-toggle" hidden aria-expanded="true" aria-label="Retraer menú">
                <?=portal_icon('collapse')?>
            </button>
        </div>
        <?php foreach (portal_modules() as [$key, $label, $url, $allowed]): ?>
            <?php if ($allowed): ?>
                <a href="<?=h($url)?>" title="<?=h($label)?>" aria-label="<?=h($label)?>" <?=$activeModule === $key ? 'aria-current="page"' : ''?>>
                    <?=portal_icon($key)?><span><?=h($label)?></span>
                </a>
            <?php endif; ?>
        <?php endforeach; ?>
        <form class="module-logout" method="post" action="logout.php">
            <input type="hidden" name="csrf" value="<?=h(csrf_token())?>">
            <button type="submit" title="Cerrar sesión" aria-label="Cerrar sesión"><?=portal_icon('logout')?> <span>Cerrar sesión</span></button>
        </form>
    </nav>
    <script src="assets/menu.js?v=<?=filemtime(__DIR__.'/assets/menu.js')?>"></script>
    <?php
}

function portal_icon(string $name): string
{
    if ($name === 'contpaqi') $name = 'overtime';
    $paths = [
        'collapse' => '<path d="M11 6l-6 6 6 6m8-12-6 6 6 6"/>',
        'payroll' => '<rect x="4" y="3" width="16" height="18" rx="2"/><path d="M8 7h8M8 12h3m4 0h1M8 16h3m4 0h1"/>',
        'access' => '<circle cx="7" cy="12" r="5"/><path d="M12 12h10m-2 0v4m-4-4v3"/>',
        'inicio' => '<path d="m3 11 9-8 9 8M6 10v10h12V10m-8 10v-6h4v6"/>',
        'checador' => '<circle cx="12" cy="12" r="9"/><path d="M12 7v5l3 2"/>',
        'movil' => '<rect x="5" y="2" width="14" height="20" rx="3"/><path d="m9 11 2 2 4-4M11 18h2"/>',
        'overtime' => '<circle cx="12" cy="12" r="9"/><path d="M12 8v8m-4-4h8"/>',
        'vacations' => '<rect x="3" y="5" width="18" height="16" rx="2"/><path d="M7 3v4m10-4v4M3 10h18m-13 5 2 2 5-5"/>',
        'credentials' => '<rect x="3" y="5" width="18" height="14" rx="2"/><circle cx="8" cy="10" r="2"/><path d="M5 15a3 3 0 0 1 6 0m3-5h4m-4 4h4"/>',
        'calendar' => '<rect x="3" y="6" width="18" height="15" rx="2"/><path d="M7 3v6m10-6v6M3 11h18"/>',
        'anniversaries' => '<rect x="3" y="6" width="18" height="15" rx="2"/><path d="M7 3v6m10-6v6M3 11h18m-13 5h2m4 0h2"/>',
        'interviews' => '<rect x="4" y="5" width="16" height="16" rx="2"/><path d="M9 5V3h6v2M8 11h8m-8 5h5"/>',
        'seniority' => '<path d="M4 20h16M7 16v-4m5 4V8m5 8V4"/>',
        'legal' => '<path d="M6 3h8l4 4v14H6zM14 3v5h4M9 12h6m-6 4h6"/>',
        'users' => '<circle cx="9" cy="8" r="3"/><path d="M3 20v-2a6 6 0 0 1 12 0v2M16 5a3 3 0 0 1 0 6m2 3a5 5 0 0 1 3 4v2"/>',
        'settings' => '<path d="M4 7h16M4 12h16M4 17h16"/><circle cx="8" cy="7" r="2" class="icon-knob"/><circle cx="16" cy="12" r="2" class="icon-knob"/><circle cx="10" cy="17" r="2" class="icon-knob"/>',
        'logout' => '<path d="M11 4H5v16h6m3-12 4 4-4 4m-5-4h9"/>',
        'marca' => '<rect x="3" y="4" width="18" height="16" rx="2"/><path d="m4 16 5-5 4 4 3-3 4 4"/><circle cx="15" cy="8" r="1"/>',
        'sincronizacion' => '<path d="M20 10a8 8 0 0 0-14-4L3 9m0-5v5h5m-4 5a8 8 0 0 0 14 4l3-3m0 5v-5h-5"/>',
        'retardos' => '<circle cx="12" cy="12" r="9"/><path d="M12 7v5l3 2"/>',
        'tablas' => '<rect x="3" y="5" width="18" height="14" rx="2"/><path d="M3 10h18m-18 4h18m-11-4v9"/>',
        'permisos' => '<path d="M12 3 5 6v5c0 5 3 8 7 10 4-2 7-5 7-10V6z"/><path d="m9 12 2 2 4-4"/>',
    ];
    return '<svg class="portal-icon" aria-hidden="true" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.65" stroke-linecap="round" stroke-linejoin="round">' . $paths[$name] . '</svg>';
}

function render_settings_tabs(string $activeTab): void
{
    $tabs = ['marca' => 'Marca del portal', 'sincronizacion' => 'Sincronización', 'retardos' => 'Retardos'];
    $installed = portal_database_config()['installed_permissions'] ?? null;
    if ($installed !== null && !in_array('checador_module_view', $installed, true)) {
        unset($tabs['sincronizacion'], $tabs['retardos']);
    }
    if (is_admin_user()) {
        $tabs['permisos'] = 'Permisos';
        $tabs['tablas'] = 'Tablas';
        $tabs['contpaqi'] = 'CONTPAQi Nóminas';
    }
    ?>
    <nav class="module-tabs" aria-label="Secciones de configuración">
        <?php foreach ($tabs as $tab => $label): ?>
            <a href="settings.php?tab=<?=h($tab)?>" <?=$activeTab === $tab ? 'aria-current="page"' : ''?>><?=portal_icon($tab)?><?=h($label)?></a>
        <?php endforeach; ?>
    </nav>
    <?php
}
