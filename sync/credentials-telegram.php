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
    $chatIds = credentials_telegram_chat_ids($settings['chat_id'] . "\n" . $settings['additional_chat_ids']);
    if ($chatIds === []) {
        throw new RuntimeException('No hay chats configurados.');
    }
    $failed = false;
    foreach (credentials_telegram_send_to_chats($settings['bot_token'], $chatIds, $message) as $result) {
        if ($result['error'] !== null) {
            fwrite(STDERR, '[RH Telegram] Chat ' . $result['id'] . ': ' . $result['error'] . PHP_EOL);
            $failed = true;
        }
    }
    exit($failed ? 1 : 0);
} catch (Throwable $exception) {
    fwrite(STDERR, '[RH Telegram] ' . $exception->getMessage() . PHP_EOL);
    exit(1);
}
