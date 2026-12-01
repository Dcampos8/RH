<?php
declare(strict_types=1);
require_once __DIR__ . '/auth.php';
require_once __DIR__ . '/branding.php';
require_once __DIR__ . '/module_tabs.php';
require_login();
$branding = branding_settings();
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
<!doctype html><html lang="es"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"><title>Inicio</title><link rel="stylesheet" href="assets/app.css"></head>
<body class="portal-page" style="--brand:<?=h($branding['accent_color'])?>;--brand-dark:<?=h($branding['dark_color'])?>"><main>
<div class="brandbar"><img src="logo.php" alt="<?=h($branding['brand_name'])?>"><div class="brand-caption"><strong><?=h($branding['brand_name'])?></strong><?=h($_SESSION['app_username'])?></div></div>
<?php render_module_tabs('inicio'); ?><h1>Inicio</h1>
<?php if ($cards): ?><section class="card stats" aria-label="Pendientes"><?php foreach ($cards as [$label,$url,$count]): ?><div><b><?=h($count ?? '—')?></b><br><a href="<?=h($url)?>"><?=h($label)?></a><?php if ($count === null): ?><br>Consulta temporalmente no disponible<?php endif; ?></div><?php endforeach; ?></section>
<?php else: ?><p>Selecciona un módulo para comenzar.</p><?php endif; ?>
</main></body></html>
