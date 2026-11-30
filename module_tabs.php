<?php
declare(strict_types=1);

function render_module_tabs(string $activeModule): void
{
    $checadorRoute = 'sin_acceso.php';
    foreach ([
        'report_view' => 'index.php',
        'employee_view' => 'empleados.php',
        'schedule_view' => 'horarios.php',
        'sync_run' => 'sin_acceso.php',
    ] as $permission => $route) {
        if (has_permission($permission)) {
            $checadorRoute = $route;
            break;
        }
    }
    ?>
    <nav class="module-tabs" aria-label="Módulos principales" role="tablist">
        <?php if (has_permission('checador_module_view')): ?>
            <a role="tab" class="<?=$activeModule === 'checador' ? 'is-active' : ''?>" href="<?=h($checadorRoute)?>" <?=$activeModule === 'checador' ? 'aria-current="page" aria-selected="true"' : 'aria-selected="false"'?>>Checador</a>
        <?php endif; ?>
        <?php if (has_permission('legal_notifications_view')): ?>
            <a role="tab" class="<?=$activeModule === 'legal' ? 'is-active' : ''?>" href="notificaciones_legales.php" <?=$activeModule === 'legal' ? 'aria-current="page" aria-selected="true"' : 'aria-selected="false"'?>>Notificaciones legales</a>
        <?php endif; ?>
        <?php if (has_permission('overtime_capture') || has_permission('overtime_review') || has_permission('overtime_periods')): ?>
            <a role="tab" class="<?=$activeModule === 'overtime' ? 'is-active' : ''?>" href="horas_extras.php" <?=$activeModule === 'overtime' ? 'aria-current="page" aria-selected="true"' : 'aria-selected="false"'?>>Horas extras</a>
        <?php endif; ?>
        <?php if (has_permission('platform_users_manage')): ?>
            <a role="tab" class="<?=$activeModule === 'users' ? 'is-active' : ''?>" href="users.php" <?=$activeModule === 'users' ? 'aria-current="page" aria-selected="true"' : 'aria-selected="false"'?>>Usuarios de plataforma</a>
        <?php endif; ?>
        <?php if (has_permission('settings_manage')): ?>
            <a role="tab" class="<?=$activeModule === 'settings' ? 'is-active' : ''?>" href="settings.php" <?=$activeModule === 'settings' ? 'aria-current="page" aria-selected="true"' : 'aria-selected="false"'?>>Configuración</a>
        <?php endif; ?>
        <?php if (has_permission('anniversaries_view')): ?>
            <a role="tab" class="<?=$activeModule === 'anniversaries' ? 'is-active' : ''?>" href="aniversarios.php" <?=$activeModule === 'anniversaries' ? 'aria-current="page" aria-selected="true"' : 'aria-selected="false"'?>>Cumpleaños y aniversarios</a>
        <?php endif; ?>
        <?php if (has_permission('seniority_view')): ?>
            <a role="tab" class="<?=$activeModule === 'seniority' ? 'is-active' : ''?>" href="antiguedad.php" <?=$activeModule === 'seniority' ? 'aria-current="page" aria-selected="true"' : 'aria-selected="false"'?>>Antigüedad del personal</a>
        <?php endif; ?>
        <form class="module-logout" method="post" action="logout.php">
            <input type="hidden" name="csrf" value="<?=h(csrf_token())?>">
            <button type="submit">Cerrar sesión</button>
        </form>
    </nav>
    <?php
}

function render_settings_tabs(string $activeTab): void
{
    $tabs = ['marca' => 'Marca del portal', 'sincronizacion' => 'Sincronización'];
    if (is_admin_user()) {
        $tabs['permisos'] = 'Permisos';
    }
    ?>
    <nav class="module-tabs" aria-label="Secciones de configuración">
        <?php foreach ($tabs as $tab => $label): ?>
            <a href="settings.php?tab=<?=h($tab)?>" <?=$activeTab === $tab ? 'aria-current="page"' : ''?>><?=h($label)?></a>
        <?php endforeach; ?>
    </nav>
    <?php
}
