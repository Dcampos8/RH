<?php
declare(strict_types=1);
require_once __DIR__ . '/db.php';
require_once __DIR__ . '/credential_documents.php';

function credentials_telegram_settings(bool $includeToken = false): array
{
    $tokenColumn = $includeToken ? ', bot_token' : '';
    $settings = db()->query(
        "SELECT enabled, chat_id, additional_chat_ids, portal_url, CAST(CASE WHEN bot_token = '' THEN 0 ELSE 1 END AS bit) AS has_token"
        . $tokenColumn . ' FROM dbo.rh_credentials_telegram WHERE id = 1'
    )->fetch(PDO::FETCH_ASSOC);
    if (!$settings) {
        throw new RuntimeException('Falta inicializar la configuración de Telegram.');
    }
    return $settings;
}

function credentials_telegram_daily_message(string $portalUrl): array
{
    $day = new DateTimeImmutable('today', new DateTimeZone('America/Mexico_City'));
    return credentials_telegram_message(credential_documents(0, '', $day), $portalUrl);
}

function credentials_telegram_message(iterable $documents, string $portalUrl): array
{
    $counts = [
        'licencia' => ['vencido' => 0, 'proximo' => 0],
        'apto' => ['vencido' => 0, 'proximo' => 0],
    ];
    foreach ($documents as $document) {
        if (isset($counts[$document['tipo']][$document['estado']])) {
            ++$counts[$document['tipo']][$document['estado']];
        }
    }
    $buttons = [];
    $labels = [3 => 'Operadores', 2 => 'Taller', 1 => 'Administrativo'];
    foreach (credential_employee_types() as $type => $label) {
        $buttons[] = ['text' => $labels[$type], 'url' => $portalUrl . '/licencias_aptos.php?empleado_tipo=' . $type];
    }

    return [
        'text' => sprintf(
            "Licencias y aptos médicos\n\nTienes %d licencias vencidas y %d por vencer.\n"
            . "Tienes %d aptos vencidos y %d por vencer.\n\n"
            . "Por vencer en los próximos 90 días.\nSelecciona tipo de empleado.",
            $counts['licencia']['vencido'],
            $counts['licencia']['proximo'],
            $counts['apto']['vencido'],
            $counts['apto']['proximo']
        ),
        'reply_markup' => ['inline_keyboard' => [$buttons]],
    ];
}

function credentials_telegram_chat_ids(string $input): array
{
    $ids = preg_split('/[\s,;]+/', $input, -1, PREG_SPLIT_NO_EMPTY);
    foreach ($ids as $id) {
        if (!preg_match('/\A-?[1-9][0-9]{0,19}\z/', $id)) {
            throw new InvalidArgumentException('Los IDs de chat deben ser números. Separa cada ID con una coma o un salto de línea.');
        }
    }
    return array_values(array_unique($ids));
}

function credentials_telegram_send_to_chats(string $token, array $chatIds, array $message): array
{
    $results = [];
    foreach ($chatIds as $id) {
        try {
            credentials_telegram_send($token, ['chat_id' => $id] + $message);
            $error = null;
        } catch (RuntimeException $exception) {
            $error = $exception->getMessage();
        }
        $results[] = ['id' => $id, 'error' => $error];
    }
    return $results;
}

function credentials_telegram_send(string $token, array $message): void
{
    if (!extension_loaded('curl')) {
        throw new RuntimeException('Falta habilitar cURL en PHP.');
    }
    $request = curl_init('https://api.telegram.org/bot' . $token . '/sendMessage');
    curl_setopt_array($request, [
        CURLOPT_POST => true,
        CURLOPT_HTTPHEADER => ['Content-Type: application/json'],
        CURLOPT_POSTFIELDS => json_encode($message, JSON_THROW_ON_ERROR),
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_CONNECTTIMEOUT => 5,
        CURLOPT_TIMEOUT => 20,
    ]);
    $body = curl_exec($request);
    $status = (int)curl_getinfo($request, CURLINFO_RESPONSE_CODE);
    $response = is_string($body) ? json_decode($body, true) : null;
    if ($status !== 200 || empty($response['ok'])) {
        throw new RuntimeException(match ($status) {
            0 => 'El servidor de RH no pudo conectarse con Telegram.',
            400 => 'Telegram rechazó el mensaje. Verifica el ID del chat y que el bot esté agregado.',
            401, 404 => 'Telegram rechazó el acceso. Verifica el token del bot.',
            403 => 'Telegram impidió el envío. Verifica que el bot pueda escribir en el chat.',
            default => 'Telegram no confirmó el envío (HTTP ' . $status . ').',
        });
    }
}
