<?php
declare(strict_types=1);
require_once __DIR__ . '/auth.php';
require_once __DIR__ . '/module_tabs.php';
require_once __DIR__ . '/branding.php';
require_permission('videos_view');

function videos_path(string $root, string $relative): ?string
{
    if ($relative === '') return $root;

    foreach (explode('/', $relative) as $part) {
        if ($part === '' || strpbrk($part, "\\:") !== false || preg_match('/[\x00-\x1f]|[. ]$/D', $part)) {
            return null;
        }
    }

    $path = @realpath($root . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $relative));
    if ($path === false) return null;

    $prefix = $root . DIRECTORY_SEPARATOR;
    $inside = DIRECTORY_SEPARATOR === '\\'
        ? strncasecmp($path, $prefix, strlen($prefix)) === 0
        : str_starts_with($path, $prefix);
    return $inside ? $path : null;
}

function videos_stream(string $path): void
{
    $file = @fopen($path, 'rb');
    $size = $file === false ? false : (fstat($file)['size'] ?? false);
    if ($size === false || $size <= 0) {
        if (is_resource($file)) fclose($file);
        http_response_code(404);
        exit;
    }

    ini_set('zlib.output_compression', '0');
    set_time_limit(0);
    header('Accept-Ranges: bytes');
    header('Content-Type: video/mp4');
    header('X-Content-Type-Options: nosniff');
    $start = 0;
    $end = $size - 1;
    $range = $_SERVER['HTTP_RANGE'] ?? '';
    if (preg_match('/^bytes=(\d*)-(\d*)$/D', $range, $parts) && ($parts[1] !== '' || $parts[2] !== '')) {
        if ($parts[1] === '') {
            $suffix = (int)$parts[2];
            $start = max(0, $size - $suffix);
        } else {
            $start = (int)$parts[1];
            if ($parts[2] !== '') $end = min($end, (int)$parts[2]);
        }
        if ($start > $end) {
            fclose($file);
            http_response_code(416);
            header('Content-Range: bytes */' . $size);
            exit;
        }
        if (fseek($file, $start) !== 0) {
            fclose($file);
            http_response_code(500);
            exit;
        }
        http_response_code(206);
        header("Content-Range: bytes $start-$end/$size");
    }

    $remaining = $end - $start + 1;
    header('Content-Length: ' . $remaining);
    if ($_SERVER['REQUEST_METHOD'] !== 'HEAD') {
        while ($remaining > 0 && !connection_aborted()) {
            $chunk = fread($file, min($remaining, 1024 * 1024));
            if ($chunk === false || $chunk === '') break;
            echo $chunk;
            $remaining -= strlen($chunk);
        }
    }
    fclose($file);
    exit;
}

header('Cache-Control: private, no-store');
$defaultRoot = '\\\\WS-TEC-01\\Users\\Public\\iVMS-4200 Site\\UserData\\Video';
$configuredRoot = (string)(portal_database_config()['videos_root'] ?? $defaultRoot);
$root = @realpath($configuredRoot);
$root = $root !== false && is_dir($root) ? rtrim($root, '/\\') : null;
$relative = $_GET['ruta'] ?? '';
$path = $root !== null && is_string($relative) ? videos_path($root, $relative) : null;
$isVideo = $path !== null && is_file($path) && strcasecmp(pathinfo($path, PATHINFO_EXTENSION), 'mp4') === 0;

if (isset($_GET['reproducir'])) {
    session_write_close();
    if (!$isVideo) {
        http_response_code($root === null ? 503 : 404);
        exit;
    }
    videos_stream($path);
}

$error = '';
$folders = $videos = [];
$directory = $relative;
if ($root === null) {
    $error = 'El servidor del portal no puede acceder a la carpeta de videos.';
    http_response_code(503);
} elseif ($path === null || (!$isVideo && !is_dir($path))) {
    $error = 'No se encontró la carpeta o el video.';
    http_response_code(404);
} else {
    if ($isVideo) {
        $slash = strrpos($relative, '/');
        $directory = $slash === false ? '' : substr($relative, 0, $slash);
    }
    $folderPath = videos_path($root, $directory);
    $entries = $folderPath === null ? false : @scandir($folderPath);
    if ($entries === false) {
        $error = 'El servidor del portal no puede leer esta carpeta.';
    } else {
        foreach ($entries as $name) {
            if ($name === '.' || $name === '..') continue;
            $entry = $folderPath . DIRECTORY_SEPARATOR . $name;
            if (is_dir($entry)) {
                $folders[] = $name;
            } elseif (strcasecmp(pathinfo($name, PATHINFO_EXTENSION), 'mp4') === 0 && is_file($entry)) {
                $videos[] = $name;
            }
        }
        natcasesort($folders);
        natcasesort($videos);
    }
}

function videos_url(string $relative): string
{
    return 'videos.php?ruta=' . rawurlencode($relative);
}

$branding = branding_settings();
$breadcrumbs = !$error && $directory !== '' ? explode('/', $directory) : [];
$entryPrefix = !$error && $directory !== '' ? $directory . '/' : '';
?>
<!doctype html>
<html lang="es">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Videos</title>
    <link rel="stylesheet" href="assets/app.css">
    <link rel="icon" href="favicon.php">
    <style>
    .video-breadcrumbs { display: flex; flex-wrap: wrap; gap: .5rem; }
    .video-entries { list-style: none; padding: 0; }
    .video-entries a { display: block; padding: .7rem 0; overflow-wrap: anywhere; }
    .video-entries li + li { border-top: 1px solid #dce2e9; }
    .video-player { display: block; width: 100%; aspect-ratio: 16 / 9; max-height: 70vh; background: #111; }
    .video-title { overflow-wrap: anywhere; }
    </style>
</head>
<body class="portal-page" style="--brand:<?=h($branding['accent_color'])?>;--brand-dark:<?=h($branding['dark_color'])?>">
<main>
    <div class="brandbar"><img src="logo.php" alt="<?=h($branding['brand_name'])?>"><div class="brand-caption"><strong><?=h($branding['brand_name'])?></strong><?=h($_SESSION['app_username'] ?? '')?></div></div>
    <?php render_module_tabs('videos'); ?>
    <h1>Videos</h1>
    <nav class="video-breadcrumbs" aria-label="Ruta de carpetas">
        <a href="videos.php">Carpetas de videos</a>
        <?php $breadcrumbPath = ''; foreach ($breadcrumbs as $part): ?>
            <?php $breadcrumbPath .= ($breadcrumbPath === '' ? '' : '/') . $part; ?>
            <span aria-hidden="true">/</span><a href="<?=h(videos_url($breadcrumbPath))?>"><?=h($part)?></a>
        <?php endforeach; ?>
    </nav>
    <?php if ($error): ?><p class="error"><?=h($error)?></p><?php endif; ?>
    <?php if ($isVideo): ?>
        <section class="card">
            <h2 class="video-title"><?=h(basename($relative))?></h2>
            <?php $vlcPath = rtrim(strtr(base64_encode($relative), '+/', '-_'), '='); ?>
            <p><a class="button" href="rh-vlc:<?=h($vlcPath)?>">Abrir en VLC</a></p>
            <video id="video-player" class="video-player" controls playsinline preload="metadata"></video>
            <p id="video-error" class="error" role="status" hidden></p>
            <script>
            const player = document.getElementById('video-player');
            const playbackError = document.getElementById('video-error');
            player.addEventListener('error', async () => {
                let message = 'No se pudo leer el video desde el servidor. Vuelve a intentarlo.';
                try {
                    const response = await fetch(player.src, { method: 'HEAD', cache: 'no-store' });
                    if (response.ok && response.headers.get('Content-Type')?.startsWith('video/mp4')) {
                        if (player.error?.code === 2) {
                            message = 'Se interrumpió la carga del video. Vuelve a abrir el archivo.';
                        } else {
                            message = 'El navegador no pudo leer el contenido del MP4. Si tu exportación permite elegir el códec, usa H.264.';
                        }
                    } else if (response.status === 403 || response.redirected) {
                        message = 'La sesión o los permisos ya no permiten abrir este video. Vuelve a iniciar sesión.';
                    } else if (response.status === 404) {
                        message = 'El archivo está vacío o el servidor no pudo abrirlo.';
                    }
                } catch {
                    // Keep the connection error when the server cannot be reached.
                }
                playbackError.textContent = message;
                playbackError.hidden = false;
            });
            player.src = <?=json_encode(videos_url($relative) . '&reproducir=1', JSON_HEX_TAG | JSON_THROW_ON_ERROR)?>;
            </script>
        </section>
    <?php endif; ?>
    <?php if (!$error): ?>
        <section class="card">
            <?php if (!$folders && !$videos): ?><p>Esta carpeta no contiene subcarpetas ni archivos MP4.</p><?php endif; ?>
            <?php foreach (['Carpetas' => $folders, 'Archivos MP4' => $videos] as $label => $items): ?>
                <?php if (!$items) continue; ?>
                <h2><?=h($label)?></h2>
                <ul class="video-entries">
                    <?php foreach ($items as $name): ?>
                        <li><a href="<?=h(videos_url($entryPrefix . $name))?>"><?=h($name)?></a></li>
                    <?php endforeach; ?>
                </ul>
            <?php endforeach; ?>
        </section>
    <?php endif; ?>
</main>
</body>
</html>
