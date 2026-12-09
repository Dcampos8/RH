<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}
require_once dirname(__DIR__) . '/credentials_telegram.php';

try {
    $settings = credentials_telegram_settings(true);
    if (!$settings['enabled']) {
        exit;
    }
    $day = new DateTimeImmutable('today', new DateTimeZone('America/Mexico_City'));
    $message = credentials_telegram_message(credential_documents(0, '', $day), $settings['portal_url']);
    $message['chat_id'] = $settings['chat_id'];
    credentials_telegram_send($settings['bot_token'], $message);
} catch (Throwable $exception) {
    fwrite(STDERR, '[RH Telegram] ' . $exception->getMessage() . PHP_EOL);
    exit(1);
}
