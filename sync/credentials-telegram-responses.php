<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}
require_once dirname(__DIR__) . '/credentials_telegram.php';

try {
    $settings = credentials_telegram_settings(true);
    $token = $settings['bot_token'];
    $chatIds = credentials_telegram_chat_ids($settings['chat_id'] . "\n" . $settings['additional_chat_ids']);
    if ($token === '' || $chatIds === []) {
        exit;
    }
    $offset = (int)$settings['update_offset'];
    $saveOffset = db()->prepare(
        'UPDATE dbo.rh_credentials_telegram SET update_offset = ? WHERE id = 1 AND bot_token = ?'
    );
    $deadline = time() + 50;
    do {
        $updates = credentials_telegram_request($token, 'getUpdates', [
            'offset' => $offset,
            'allowed_updates' => ['callback_query'],
            'timeout' => max(0, min(40, $deadline - time())),
        ]);
        if ($updates === [] && $offset !== 0) {
            // Telegram already confirmed the previous update on this request.
            $offset = 0;
            $saveOffset->execute([$offset, $token]);
        }
        foreach ($updates as $update) {
            if (isset($update['callback_query'])) {
                credentials_telegram_handle_selection($token, $chatIds, $update['callback_query']);
            }
            $offset = $update['update_id'] + 1;
            $saveOffset->execute([$offset, $token]);
            if ($saveOffset->rowCount() === 0) {
                exit;
            }
        }
    } while (time() < $deadline);
} catch (Throwable $exception) {
    fwrite(STDERR, '[RH Telegram] ' . $exception->getMessage() . PHP_EOL);
    exit(1);
}
