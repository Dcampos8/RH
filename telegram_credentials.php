<?php
declare(strict_types=1);
require_once __DIR__ . '/auth.php';
require_once __DIR__ . '/branding.php';
require_once __DIR__ . '/module_tabs.php';
require_once __DIR__ . '/credentials_telegram.php';

require_admin();
require_permission('credentials_view');
$branding = branding_settings();
$settings = null;
$error = '';

try {
    $settings = credentials_telegram_settings();
    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        if (!hash_equals(csrf_token(), (string)($_POST['csrf'] ?? ''))) {
            http_response_code(400);
            exit('Solicitud no válida.');
        }
        $token = trim((string)($_POST['bot_token'] ?? ''));
        $chatId = trim((string)($_POST['chat_id'] ?? ''));
        $portalUrl = rtrim(trim((string)($_POST['portal_url'] ?? '')), '/');
        $enabled = isset($_POST['enabled']);
        $parts = parse_url($portalUrl);
        if ($token !== '' && (strlen($token) > 255 || !preg_match('/\A[0-9]+:[A-Za-z0-9_-]+\z/', $token))) {
            $error = 'El token del bot no tiene el formato esperado.';
        } elseif (!preg_match('/\A-?[1-9][0-9]{0,19}\z/', $chatId)) {
            $error = 'Escribe el ID numérico del chat de Telegram.';
        } elseif (strlen($portalUrl) > 2048 || !filter_var($portalUrl, FILTER_VALIDATE_URL)
            || !in_array($parts['scheme'] ?? '', ['http', 'https'], true)
            || isset($parts['query']) || isset($parts['fragment']) || isset($parts['user']) || isset($parts['pass'])) {
            $error = 'Escribe la URL base de RH con http o https, sin parámetros.';
        } elseif ($enabled && $token === '' && !$settings['has_token']) {
            $error = 'Guarda el token del bot antes de activar el aviso.';
        }

        if ($error === '') {
            $stmt = db()->prepare(
                "UPDATE dbo.rh_credentials_telegram SET enabled = ?, chat_id = ?, portal_url = ?,
                    bot_token = COALESCE(NULLIF(?, ''), bot_token) WHERE id = 1"
            );
            $stmt->execute([(int)$enabled, $chatId, $portalUrl, $token]);
            header('Location: telegram_credentials.php?guardado=1', true, 303);
            exit;
        }
        $settings = array_replace($settings, ['enabled' => $enabled, 'chat_id' => $chatId, 'portal_url' => $portalUrl]);
    }
} catch (Throwable $exception) {
    $error = 'No se pudo acceder a la configuración de Telegram. Verifica que se haya aplicado la migración en CHECADOR.';
}
?>
<!doctype html>
<html lang="es"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">
<title>Telegram · Licencias y aptos</title><link rel="stylesheet" href="assets/app.css"></head>
<body class="portal-page" style="--brand:<?=h($branding['accent_color'])?>;--brand-dark:<?=h($branding['dark_color'])?>"><main>
<?php render_module_tabs('credentials'); ?>
<p><a href="licencias_aptos.php">Volver a Licencias y aptos</a></p>
<h1>Aviso diario por Telegram</h1>
<p>El aviso está programado para las 9:00 a. m., hora de Ciudad de México, cuando la tarea del servidor está instalada.</p>
<?php if ($error !== ''): ?><p class="error" role="alert"><?=h($error)?></p>
<?php elseif (isset($_GET['guardado'])): ?><p role="status">Configuración guardada.</p><?php endif; ?>
<?php if ($settings !== null): ?>
<form method="post" action="telegram_credentials.php" class="filters">
<input type="hidden" name="csrf" value="<?=h(csrf_token())?>">
<label>Token del bot<input type="password" name="bot_token" maxlength="255" autocomplete="new-password"
    placeholder="<?=$settings['has_token'] ? 'Token guardado' : ''?>"></label>
<label>ID del chat<input name="chat_id" maxlength="21" required value="<?=h($settings['chat_id'])?>"></label>
<label>URL base de RH<input type="url" name="portal_url" maxlength="2048" required
    placeholder="http://192.168.10.38:8080/rh/" value="<?=h($settings['portal_url'])?>"></label>
<label><input type="checkbox" name="enabled" <?=$settings['enabled'] ? 'checked' : ''?>> Activar aviso diario</label>
<button>Guardar</button>
</form>
<?php endif; ?>
</main></body></html>
