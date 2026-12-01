<?php
declare(strict_types=1);
require_once __DIR__ . '/auth.php';
require_once __DIR__ . '/branding.php';
require_once __DIR__ . '/module_tabs.php';

require_admin();
$pdo = db();
$branding = branding_settings($pdo);
$catalog = portal_table_catalog();
$editable = portal_editable_tables();
$labels = ['main'=>'Base principal','admp'=>'ADMP24','extras'=>'H_EXTRAS'];
$ready = false;
$error = '';
$links = [];
$schemaCache = [];
$schema = static function (string $database, string $table) use (&$schemaCache, $pdo): array {
    return $schemaCache[$database][$table] ??= portal_table_schema($database === 'admp' ? db_admp24() : $pdo, $database, $table);
};
try {
    $ready = (bool)$pdo->query("SELECT OBJECT_ID(N'dbo.rh_table_links', N'U')")->fetchColumn();
    $links = portal_table_links($pdo);
    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        if (!$ready || !hash_equals(csrf_token(), (string)($_POST['csrf'] ?? ''))) {
            throw new InvalidArgumentException('La configuración no está habilitada o la sesión del formulario venció.');
        }
        $key = (string)($_POST['source'] ?? '');
        [$database, $original] = array_pad(explode(':', $key, 2), 2, '');
        if (!in_array($original, $editable[$database] ?? [], true)) {
            throw new InvalidArgumentException('La tabla seleccionada no admite sustitución.');
        }
        $target = trim((string)($_POST['table'] ?? ''));
        if (!preg_match('/^[a-zA-Z_][a-zA-Z0-9_]{0,127}$/D', $target)) {
            throw new InvalidArgumentException('Indica el nombre de una tabla del esquema dbo.');
        }
        $pdo->beginTransaction();
        if ($target === $original) {
            $pdo->prepare('DELETE FROM dbo.rh_table_links WHERE source_key=?')->execute([$key]);
        } else {
            $reference = $schema($database, $original);
            $candidate = $schema($database, $target);
            if (!$reference || !$candidate) {
                throw new InvalidArgumentException('La tabla original y la alternativa deben estar disponibles para comprobar su estructura.');
            }
            $differences = [];
            foreach ($reference as $column => $definition) {
                if (($candidate[$column] ?? null) !== $definition) $differences[] = $column;
            }
            if ($differences) {
                throw new InvalidArgumentException('Columnas faltantes o incompatibles: ' . implode(', ', $differences) . '.');
            }
            $stmt = $pdo->prepare('UPDATE dbo.rh_table_links WITH (UPDLOCK,HOLDLOCK) SET table_name=? WHERE source_key=?');
            $stmt->execute([$target,$key]);
            if ($stmt->rowCount() === 0) {
                $pdo->prepare('INSERT INTO dbo.rh_table_links(source_key,table_name) VALUES (?,?)')->execute([$key,$target]);
            }
        }
        audit_event('TABLE_LINK_CHANGED', $key . ' → dbo.' . $target, (int)$_SESSION['app_user_id']);
        $pdo->commit();
        header('Location: settings.php?tab=tablas&guardado=1', true, 303);
        exit;
    }
} catch (Throwable $exception) {
    if ($pdo->inTransaction()) $pdo->rollBack();
    error_log('[Configuración de tablas] ' . $exception->getMessage());
    $error = $exception instanceof InvalidArgumentException ? $exception->getMessage() : 'No se pudo guardar o comprobar la configuración de tablas.';
}
$availability = [];
$unavailable = [];
foreach ($catalog as [$database, $tables]) {
    if (isset($unavailable[$database])) continue;
    try {
        foreach ($tables as $original) {
            $target = $links[$database . ':' . $original] ?? $original;
            $availability[$database][$original] = (bool)$schema($database,$target);
        }
    } catch (Throwable $exception) {
        $unavailable[$database] = true;
        error_log('[Verificación de tablas] ' . $exception->getMessage());
    }
}
?>
<!doctype html><html lang="es"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>Tablas · Configuración</title><link rel="stylesheet" href="assets/app.css"></head>
<body class="portal-page" style="--brand:<?=h($branding['accent_color'])?>;--brand-dark:<?=h($branding['dark_color'])?>"><main>
<?php render_module_tabs('settings'); ?><h1>Configuración</h1><?php render_settings_tabs('tablas'); ?>
<h2>Tablas por módulo</h2>
<p class="hint">Las alternativas se buscan en el esquema dbo de la conexión indicada. Los cambios aplican a las consultas y capturas del portal que usan esa tabla.</p>
<?php if ($error): ?><p class="error" role="alert"><?=h($error)?></p><?php elseif (isset($_GET['guardado'])): ?><p class="ok" role="status">Enlace guardado.</p><?php endif; ?>
<?php if (!$ready): ?><p>Ejecuta sql/table_links.sql para habilitar los cambios.</p><?php endif; ?>
<?php foreach ($catalog as $module => [$database,$tables]): ?>
<details class="card" <?=in_array(false, array_intersect_key($availability[$database] ?? [], array_flip($tables)), true) ? 'open' : ''?>>
<summary><strong><?=h($module)?></strong> · <?=h($labels[$database])?></summary>
<div class="table-wrap"><table><thead><tr><th>Tabla original</th><th>Tabla en uso</th><th>Verificación</th><th>Cambiar enlace</th></tr></thead><tbody>
<?php foreach ($tables as $original): $key = $database . ':' . $original; $target = $links[$key] ?? $original; ?>
<tr><td>dbo.<?=h($original)?></td><td>dbo.<?=h($target)?></td>
<td><?php if (!isset($availability[$database][$original])): ?>Sin verificar<?php elseif ($availability[$database][$original]): ?><span class="badge badge-ok">Disponible</span><?php else: ?><span class="badge badge-late">Falta o no hay acceso</span><?php endif; ?></td>
<td><?php if ($ready && in_array($original,$editable[$database] ?? [],true)): ?>
<form method="post" action="settings.php?tab=tablas" class="filters">
<input type="hidden" name="csrf" value="<?=h(csrf_token())?>"><input type="hidden" name="source" value="<?=h($key)?>">
<input name="table" value="<?=h($target)?>" maxlength="128" required aria-label="Tabla para <?=h($original)?>">
<button>Guardar</button>
</form><?php else: ?>—<?php endif; ?></td></tr>
<?php endforeach; ?></tbody></table></div></details>
<?php endforeach; ?>
</main></body></html>
