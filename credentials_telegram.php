<?php
declare(strict_types=1);
require_once __DIR__ . '/db.php';
require_once __DIR__ . '/credential_documents.php';

function credentials_telegram_settings(bool $includeToken = false): array
{
    $tokenColumn = $includeToken ? ', bot_token, update_offset' : '';
    $settings = db()->query(
        "SELECT enabled, chat_id, additional_chat_ids, CAST(CASE WHEN bot_token = '' THEN 0 ELSE 1 END AS bit) AS has_token"
        . $tokenColumn . ' FROM dbo.rh_credentials_telegram WHERE id = 1'
    )->fetch(PDO::FETCH_ASSOC);
    if (!$settings) {
        throw new RuntimeException('Falta inicializar la configuración de Telegram.');
    }
    return $settings;
}

function credentials_telegram_day(): DateTimeImmutable
{
    return new DateTimeImmutable('today', new DateTimeZone('America/Mexico_City'));
}

function credentials_telegram_daily_message(): array
{
    return credentials_telegram_message(credential_documents(0, '', credentials_telegram_day()));
}

function credentials_telegram_categories(): array
{
    return [
        'licencia' => ['vencido' => 'Licencias vencidas', 'proximo' => 'Licencias por vencer'],
        'apto' => ['vencido' => 'Aptos vencidos', 'proximo' => 'Aptos por vencer'],
    ];
}

function credentials_telegram_message(iterable $documents): array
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
    foreach (credentials_telegram_categories() as $document => $statuses) {
        foreach ($statuses as $status => $label) {
            $buttons[] = [['text' => $label, 'callback_data' => "rh:$document:$status"]];
        }
    }
    return [
        'text' => sprintf(
            "Licencias y aptos médicos\n\nTienes %d licencias vencidas y %d por vencer.\n"
            . "Tienes %d aptos vencidos y %d por vencer.\n\n"
            . "Por vencer en los próximos 90 días.\nSelecciona qué documentos quieres consultar.",
            $counts['licencia']['vencido'],
            $counts['licencia']['proximo'],
            $counts['apto']['vencido'],
            $counts['apto']['proximo']
        ),
        'reply_markup' => ['inline_keyboard' => $buttons],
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

function credentials_telegram_selection(string $data): ?array
{
    if ($data === 'rh:resumen' || preg_match('/\Arh:(apto|licencia)(?::[123]:[1-9][0-9]{0,5})?\z/', $data)) {
        return credentials_telegram_daily_message();
    }
    if (!preg_match('/\Arh:(apto|licencia):(vencido|proximo)(?::([123]):([1-9][0-9]{0,5}))?\z/', $data, $selection)) {
        return null;
    }

    $document = $selection[1];
    $status = $selection[2];
    $employeeType = (int)($selection[3] ?? 0);
    $page = (int)($selection[4] ?? 1);
    $documents = credential_documents($employeeType, '', credentials_telegram_day());
    return credentials_telegram_list($documents, $document, $status, $employeeType, $page);
}

function credentials_telegram_list(iterable $documents, string $document, string $status, int $employeeType, int $page): array
{
    $title = credentials_telegram_categories()[$document][$status];
    $category = "rh:$document:$status";
    $labels = array_intersect_key([3 => 'Operadores', 2 => 'Taller', 1 => 'Administrativo'], credential_employee_types());
    $available = [];
    $rows = [];
    foreach ($documents as $row) {
        $type = (int)$row['tipo_empleado'];
        if ($row['tipo'] !== $document || $row['estado'] !== $status || !isset($labels[$type])) {
            continue;
        }
        $available[$type] = true;
        if ($type === $employeeType) {
            $rows[] = $row;
        }
    }

    $buttons = [];
    $back = ['text' => 'Volver al resumen', 'callback_data' => 'rh:resumen'];
    if ($employeeType === 0) {
        $types = [];
        foreach (array_intersect_key($labels, $available) as $type => $label) {
            $types[] = ['text' => $label, 'callback_data' => "$category:$type:1"];
        }
        if ($types !== []) {
            $buttons[] = $types;
        }
        $text = $title . "\n\n" . ($types === [] ? 'No hay vencimientos por mostrar.' : 'Selecciona tipo de empleado.');
    } else {
        $pageSize = 12;
        $total = count($rows);
        $lastPage = max(1, (int)ceil($total / $pageSize));
        $page = min($page, $lastPage);
        $text = $title . ' · ' . $labels[$employeeType] . "\n\n";
        if ($total === 0) {
            $text .= 'No hay vencimientos por mostrar.';
        } else {
            $lines = [];
            foreach (array_slice($rows, ($page - 1) * $pageSize, $pageSize) as $row) {
                $name = preg_replace('/\s+/u', ' ', (string)$row['empleado']) ?? '';
                $name = preg_replace('/\A(.{100}).+\z/u', '$1…', $name) ?? '';
                $date = implode('/', array_reverse(explode('-', $row['vigencia'])));
                $lines[] = '• ' . $name . ' · ' . $date;
            }
            $text .= implode("\n", $lines);
            if ($lastPage > 1) {
                $text .= "\n\nPágina $page de $lastPage";
                $navigation = [];
                if ($page > 1) {
                    $navigation[] = ['text' => 'Anterior', 'callback_data' => "$category:$employeeType:" . ($page - 1)];
                }
                if ($page < $lastPage) {
                    $navigation[] = ['text' => 'Siguiente', 'callback_data' => "$category:$employeeType:" . ($page + 1)];
                }
                $buttons[] = $navigation;
            }
        }
        $buttons[] = [['text' => 'Cambiar tipo de empleado', 'callback_data' => $category]];
    }
    $buttons[] = [$back];
    return ['text' => $text, 'reply_markup' => ['inline_keyboard' => $buttons]];
}

function credentials_telegram_handle_selection(string $token, array $chatIds, array $callback): void
{
    $id = $callback['id'];
    $chatId = (string)($callback['message']['chat']['id'] ?? '');
    $messageId = $callback['message']['message_id'] ?? null;
    try {
        if (!in_array($chatId, $chatIds, true) || $messageId === null) {
            credentials_telegram_request($token, 'answerCallbackQuery', [
                'callback_query_id' => $id,
                'text' => 'Este chat no está configurado para consultar RH.',
            ]);
            return;
        }
        // Telegram can expire an acknowledgment before the bot receives the update.
        try {
            credentials_telegram_request($token, 'answerCallbackQuery', ['callback_query_id' => $id]);
        } catch (RuntimeException $exception) {
            error_log('[RH Telegram] ' . $exception->getMessage());
        }
        $message = credentials_telegram_selection((string)($callback['data'] ?? ''));
        if ($message !== null) {
            credentials_telegram_request($token, 'editMessageText', [
                'chat_id' => $chatId, 'message_id' => $messageId,
            ] + $message);
        }
    } catch (Throwable $exception) {
        error_log('[RH Telegram] ' . $exception->getMessage());
    }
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
    credentials_telegram_request($token, 'sendMessage', ['protect_content' => true] + $message);
}

function credentials_telegram_request(string $token, string $method, array $payload): mixed
{
    if (!extension_loaded('curl')) {
        throw new RuntimeException('Falta habilitar cURL en PHP.');
    }
    $request = curl_init('https://api.telegram.org/bot' . $token . '/' . $method);
    curl_setopt_array($request, [
        CURLOPT_POST => true,
        CURLOPT_HTTPHEADER => ['Content-Type: application/json'],
        CURLOPT_POSTFIELDS => json_encode($payload, JSON_THROW_ON_ERROR),
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_CONNECTTIMEOUT => 5,
        CURLOPT_TIMEOUT => 20 + (int)($payload['timeout'] ?? 0),
    ]);
    $body = curl_exec($request);
    $status = (int)curl_getinfo($request, CURLINFO_RESPONSE_CODE);
    $response = is_string($body) ? json_decode($body, true) : null;
    if ($status !== 200 || empty($response['ok'])) {
        if ($method === 'editMessageText' && $status === 400
            && str_contains((string)($response['description'] ?? ''), 'message is not modified')) {
            return null;
        }
        throw new RuntimeException(match ($status) {
            0 => 'El servidor de RH no pudo conectarse con Telegram.',
            400 => 'Telegram rechazó el mensaje. Verifica el ID del chat y que el bot esté agregado.',
            401, 404 => 'Telegram rechazó el acceso. Verifica el token del bot.',
            403 => 'Telegram impidió el envío. Verifica que el bot pueda escribir en el chat.',
            default => 'Telegram no confirmó el envío (HTTP ' . $status . ').',
        });
    }
    return $response['result'];
}
