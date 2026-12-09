<?php
declare(strict_types=1);
require_once __DIR__ . '/db.php';
require_once __DIR__ . '/credential_documents.php';

function credentials_telegram_settings(bool $includeToken = false): array
{
    $tokenColumn = $includeToken ? ', bot_token' : '';
    $settings = db()->query(
        "SELECT enabled, chat_id, portal_url, CAST(CASE WHEN bot_token = '' THEN 0 ELSE 1 END AS bit) AS has_token"
        . $tokenColumn . ' FROM dbo.rh_credentials_telegram WHERE id = 1'
    )->fetch(PDO::FETCH_ASSOC);
    if (!$settings) {
        throw new RuntimeException('Falta inicializar la configuración de Telegram.');
    }
    return $settings;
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

function credentials_telegram_send(string $token, array $message): void
{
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
        throw new RuntimeException('Telegram no confirmó el envío (HTTP ' . $status . ').');
    }
}
