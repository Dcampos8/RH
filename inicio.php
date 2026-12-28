<?php
declare(strict_types=1);
require_once __DIR__ . '/auth.php';
require_once __DIR__ . '/branding.php';
require_once __DIR__ . '/module_tabs.php';
require_login();
$branding = branding_settings();
$modules = array_filter(portal_modules(), static fn(array $item): bool => $item[0] !== 'inicio' && $item[3]);
$descriptions = [
    'vacations' => 'Solicitudes, saldos y programación por fecha.',
    'credentials' => 'Vigencias de licencias y aptos médicos.',
    'calendar' => 'Descansos obligatorios y fechas de la empresa.',
    'checador' => 'Asistencia, checadas y horarios.',
    'movil' => 'Sucursales, accesos y checadas desde el celular.',
    'access' => 'Consulta e impresión individual de accesos del checador y ADMP24.',
    'overtime' => 'Capturas y consulta de horas extras.',
    'payroll' => 'Incidencias, importes estimados y cierre de periodos.',
    'anniversaries' => 'Cumpleaños y aniversarios laborales.',
    'interviews' => 'Seguimiento de aspirantes y vacantes.',
    'seniority' => 'Antigüedad del personal a la fecha de corte.',
    'legal' => 'Consulta y seguimiento de notificaciones.',
    'users' => 'Cuentas de acceso a la plataforma.',
    'settings' => 'Marca y ajustes del portal.',
];
$accountCount = null;
if (is_admin_user()) {
    try {
        $accountCount = (int)db()->query("SELECT COUNT(*) FROM dbo.sys_user WHERE id <> " . superadmin_id())->fetchColumn();
    } catch (Throwable $exception) {
        error_log('[Inicio: cuentas] ' . $exception->getMessage());
    }
}
$cards = [];
$today = date('Y-m-d');
$limit = (new DateTimeImmutable('today +7 days'))->format('Y-m-d');
$add = static function (string $title, string $url, callable $count) use (&$cards): void {
    try {
        $value = $count();
    } catch (Throwable $exception) {
        error_log('[Inicio] ' . $exception->getMessage());
        $value = null;
    }
    $cards[] = [$title, $url, $value];
};
if (has_permission('overtime_approve')) {
    $monday = new DateTimeImmutable('monday this week');
    $from = $monday->modify('-1 week')->format('Y-m-d');
    $to = $monday->modify('+6 days')->format('Y-m-d');
    $add('Horas extras pendientes del periodo', 'horas_extras.php?' . http_build_query(['estado'=>'pending','desde'=>$from,'hasta'=>$to]),
        static function () use ($from, $to) {
            $pdo = db();
            $hasDeletion = (bool)$pdo->query("SELECT COL_LENGTH(N'H_EXTRAS.dbo.horas_extras', N'rh_deleted_at')")->fetchColumn();
            $stmt = $pdo->prepare('SELECT COUNT(*) FROM H_EXTRAS.dbo.horas_extras WHERE rh_review_status IS NULL AND fecha BETWEEN ? AND ?'
                . ($hasDeletion ? ' AND rh_deleted_at IS NULL' : ''));
            $stmt->execute([$from, $to]);
            return $stmt->fetchColumn();
        });
}
if (has_permission('interviews_view')) {
    $add('Entrevistas programadas en los próximos 7 días', 'entrevistas.php?vista=proximas', static function () use ($today, $limit) {
        $stmt = db_admp24()->prepare("SELECT COUNT(*) FROM dbo.rh_entrevistas WHERE estatus = N'Programada' AND fecha_entrevista >= ? AND fecha_entrevista < ?");
        $stmt->execute([$today, $limit]);
        return $stmt->fetchColumn();
    });
    $add('Vacantes por vencer en los próximos 7 días', 'entrevistas.php?tab=vacantes&vista=proximas', static function () use ($today, $limit) {
        $stmt = db_admp24()->prepare("SELECT COUNT(*) FROM dbo.rh_vacantes v OUTER APPLY (
            SELECT TOP (1) p.rh_vencimiento FROM dbo.rh_vacante_periodos p
            WHERE p.id_vacante = v.id AND p.fecha_cierre IS NULL ORDER BY p.fecha_inicio DESC, p.id DESC
            ) AS actual WHERE v.estatus = N'Abierta' AND v.fecha_cierre IS NULL
            AND COALESCE(actual.rh_vencimiento, v.fecha_vencimiento) >= ? AND COALESCE(actual.rh_vencimiento, v.fecha_vencimiento) < ?");
        $stmt->execute([$today, $limit]);
        return $stmt->fetchColumn();
    });
}
?>
<!doctype html><html lang="es"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"><title>Inicio</title><link rel="stylesheet" href="assets/app.css"><link rel="stylesheet" href="assets/home.css"></head>
<body class="portal-page" style="--brand:<?=h($branding['accent_color'])?>;--brand-dark:<?=h($branding['dark_color'])?>"><main>
<div class="brandbar"><img src="logo.php" alt="<?=h($branding['brand_name'])?>"><div class="brand-caption"><strong><?=h($branding['brand_name'])?></strong><?=h($_SESSION['app_username'])?></div></div>
<?php render_module_tabs('inicio'); ?><h1>Inicio</h1>
<?php if (is_admin_user()): ?>
<section class="card home-admin" aria-labelledby="home-admin-title">
<div><h2 id="home-admin-title">Administración</h2>
<p><?=h(count($modules))?> módulos disponibles<?php if ($accountCount !== null): ?> · <?=h($accountCount)?> cuentas administrables<?php endif; ?></p></div>
<div class="home-actions"><a class="button" href="settings.php?tab=permisos">Administrar permisos</a><a class="button button-secondary" href="users.php">Gestionar usuarios</a></div>
</section>
<?php endif; ?>
<?php if ($cards): ?>
<section aria-labelledby="home-pending"><h2 id="home-pending">Pendientes</h2><div class="home-grid">
<?php foreach ($cards as [$label,$url,$count]): ?>
<a class="home-card" href="<?=h($url)?>"><strong class="home-count"><?=h($count ?? '—')?></strong><span><?=h($label)?></span>
<?php if ($count === null): ?><small>Consulta temporalmente no disponible</small><?php endif; ?></a>
<?php endforeach; ?>
</div></section>
<?php endif; ?>
<section class="home-modules" aria-labelledby="home-modules-title">
<h2 id="home-modules-title">Mis módulos</h2>
<?php if (!$modules): ?><p>Tu cuenta todavía no tiene módulos habilitados.</p><?php else: ?>
<div class="home-grid">
<?php foreach ($modules as [$icon,$label,$url]): ?>
<?php if ($icon === 'checador' && has_permission('report_view')) $url = 'dashboard_checador.php'; ?>
<a class="home-card home-module" href="<?=h($url)?>">
<span class="home-icon"><?=portal_icon($icon)?></span><span><strong><?=h($label)?></strong><small><?=h($descriptions[$icon])?></small></span>
<span aria-hidden="true">↗</span></a>
<?php endforeach; ?>
</div>
<?php endif; ?>
</section>
</main></body></html>
