<?php
declare(strict_types=1);

const INTERVIEW_STATUSES = [
    'Programada', 'Entrevistada', 'En evaluación', 'En seguimiento',
    'Contratada', 'No seleccionada', 'No se presentó', 'Cancelada',
];

function recruiting_validate_status(?string $status, ?string $previous): void
{
    if ($status !== $previous && !in_array($status, INTERVIEW_STATUSES, true)) {
        throw new InvalidArgumentException('Selecciona un estatus de la lista.');
    }
}

function recruiting_status_select(?string $current): void
{
    ?>
    <select name="estatus" required>
        <?php if ($current === null || $current === ''): ?>
            <option value="">Selecciona un estatus</option>
        <?php elseif (!in_array($current, INTERVIEW_STATUSES, true)): ?>
            <option value="<?=h($current)?>" selected><?=h($current)?> (anterior)</option>
        <?php endif; ?>
        <?php foreach (INTERVIEW_STATUSES as $status): ?>
            <option value="<?=h($status)?>" <?=$status === $current ? 'selected' : ''?>><?=h($status)?></option>
        <?php endforeach; ?>
    </select>
    <?php
}

const INTERVIEW_FIELDS = [
    'nombre' => ['Nombre del aspirante', 100, true],
    'puesto' => ['Puesto', 100, true],
    'fecha_entrevista' => ['Fecha de entrevista', 'date', true],
    'estatus' => ['Estatus', 150, false],
    'telefono' => ['Teléfono', 20, false],
    'recomendado_por' => ['Recomendado por', 150, false],
    'fecha_contratacion' => ['Fecha de contratación', 'date', false],
    'motivo_rechazo' => ['Motivo de rechazo', 150, false],
    'medio_postulacion' => ['Medio de postulación', 100, false],
];

const VACANCY_FIELDS = [
    'nombre_puesto' => ['Puesto', 100, true],
    'departamento' => ['Departamento', 200, false],
    'numero_posiciones' => ['Número de posiciones', 'integer', true],
    'dias_para_cubrir' => ['Días para cubrir', 'integer', false],
    'fecha_requisicion' => ['Fecha de requisición', 'date', false],
    'reclutador' => ['Reclutador', 300, false],
    'salario' => ['Salario', 'decimal', false],
    'comentarios' => ['Comentarios', 1000, false],
    'fecha_vencimiento' => ['Fecha de vencimiento', 'date', false],
];

function recruiting_input(array $fields): array
{
    $result = [];
    foreach ($fields as $key => [$label, $type, $required]) {
        $value = trim(is_string($_POST[$key] ?? null) ? $_POST[$key] : '');
        if ($value === '' && !$required) {
            $result[$key] = null;
            continue;
        }
        $valid = match ($type) {
            'date' => ($date = DateTimeImmutable::createFromFormat('!Y-m-d', $value)) && $date->format('Y-m-d') === $value,
            'integer' => filter_var($value, FILTER_VALIDATE_INT, ['options' => ['min_range' => $key === 'numero_posiciones' ? 1 : 0, 'max_range' => 2147483647]]) !== false,
            'decimal' => (bool)preg_match('/^\d{1,7}(?:\.\d{1,2})?$/D', $value),
            default => $value !== '' && preg_match_all('/./us', $value) <= $type,
        };
        if (!$valid) {
            throw new InvalidArgumentException('Revisa el campo «' . $label . '».');
        }
        $result[$key] = $value;
    }
    return $result;
}

function recruiting_computed_columns(PDO $pdo, string $table): array
{
    $stmt = $pdo->prepare('SELECT name FROM sys.computed_columns WHERE object_id = OBJECT_ID(?)');
    $stmt->execute(['dbo.' . $table]);
    $columns = $stmt->fetchAll(PDO::FETCH_COLUMN);
    $stmt->closeCursor();
    return array_fill_keys($columns, true);
}

function recruiting_insert(PDO $pdo, string $table, array $data, bool $returnId = true): string
{
    // All table and column identifiers come from the module, never from requests.
    $identity = (int)$pdo->query("SELECT COLUMNPROPERTY(OBJECT_ID(N'dbo.$table'), 'id', 'IsIdentity')")->fetchColumn();
    $computed = recruiting_computed_columns($pdo, $table);
    $data = array_diff_key($data, $computed);
    if (!$identity && !isset($computed['id'])) {
        $data['id'] = $pdo->query("SELECT COALESCE(MAX(id), 0) + 1 FROM dbo.$table WITH (UPDLOCK, HOLDLOCK)")->fetchColumn();
    }
    $columns = implode(', ', array_map(static fn(string $column): string => '[' . $column . ']', array_keys($data)));
    $values = implode(', ', array_fill(0, count($data), '?'));
    if (!$returnId) {
        $stmt = $pdo->prepare("INSERT INTO dbo.$table ($columns) VALUES ($values)");
        $stmt->execute(array_values($data));
        $stmt->closeCursor();
        return '';
    }
    $stmt = $pdo->prepare("DECLARE @inserted TABLE (id bigint);
        INSERT INTO dbo.$table ($columns) OUTPUT INSERTED.id INTO @inserted VALUES ($values);
        SELECT id FROM @inserted;");
    $stmt->execute(array_values($data));
    while ($stmt->columnCount() === 0 && $stmt->nextRowset()) {
    }
    $id = $stmt->fetchColumn();
    $stmt->closeCursor();
    if ($id === false) {
        throw new RuntimeException('No se pudo recuperar el folio generado.');
    }
    return (string)$id;
}

function recruiting_row(PDO $pdo, string $table, string $id, bool $lock = false): array
{
    $hint = $lock ? ' WITH (UPDLOCK, HOLDLOCK)' : '';
    $stmt = $pdo->prepare("SELECT * FROM dbo.$table$hint WHERE id = ?");
    $stmt->execute([$id]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    $stmt->closeCursor();
    if (!$row) {
        throw new InvalidArgumentException('El registro seleccionado ya no está disponible.');
    }
    return $row;
}

function recruiting_period_deadline(string $start, mixed $input): array
{
    $days = filter_var($input, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 3650]]);
    if ($days === false) {
        throw new InvalidArgumentException('Ingresa un plazo de 1 a 3650 días para cubrir la vacante.');
    }
    $deadline = new DateTimeImmutable($start);
    $remaining = $days;
    while ($remaining > 0) {
        $deadline = $deadline->modify('+1 day');
        if ($deadline->format('N') !== '7') {
            --$remaining;
        }
    }
    return ['rh_plazo_dias' => $days, 'rh_vencimiento' => $deadline->format('Y-m-d')];
}

function recruiting_reopen_dates(string $today, array $computed): array
{
    $dates = recruiting_input(array_diff_key([
        'fecha_inicio' => ['Fecha de reapertura', 'date', true],
        'fecha_requisicion' => VACANCY_FIELDS['fecha_requisicion'],
    ], $computed));
    $start = $dates['fecha_inicio'];
    if ($start > $today) {
        throw new InvalidArgumentException('La fecha de reapertura debe ser hoy o anterior.');
    }
    if (isset($dates['fecha_requisicion']) && $dates['fecha_requisicion'] > $start) {
        throw new InvalidArgumentException('La fecha de requisición debe ser anterior o igual a la reapertura.');
    }
    return $dates + recruiting_period_deadline($start, $_POST['rh_plazo_dias'] ?? null);
}

function recruiting_open_period(PDO $pdo, string $id, array $vacancy, bool $reopen, array $dates = []): void
{
    $stmt = $pdo->prepare('SELECT TOP (1) id FROM dbo.rh_vacante_periodos WITH (UPDLOCK, HOLDLOCK)
        WHERE id_vacante = ? AND fecha_cierre IS NULL ORDER BY id DESC');
    $stmt->execute([$id]);
    $open = $stmt->fetchColumn();
    $stmt->closeCursor();
    $closed = $vacancy['fecha_cierre'] !== null || strcasecmp(trim($vacancy['estatus']), 'cerrada') === 0;
    if ($closed !== $reopen) {
        throw new InvalidArgumentException('El estado de la vacante cambió. Recarga antes de continuar.');
    }
    if ($reopen) {
        if ($open !== false) {
            throw new InvalidArgumentException('La vacante tiene un periodo abierto y un estatus de cierre. Revisa su historial.');
        }
        $history = $pdo->prepare('SELECT COUNT(*) AS total, CONVERT(char(10), MAX(fecha_cierre), 23) AS ultimo_cierre
            FROM dbo.rh_vacante_periodos WHERE id_vacante = ?');
        $history->execute([$id]);
        $past = $history->fetch(PDO::FETCH_ASSOC);
        $history->closeCursor();
        $lastClose = max((string)($past['ultimo_cierre'] ?? ''), substr((string)$vacancy['fecha_cierre'], 0, 10));
        if ($dates['fecha_inicio'] < $lastClose) {
            throw new InvalidArgumentException('La reapertura debe ser el día del último cierre o posterior.');
        }
        if ((int)$past['total'] === 0 && $vacancy['fecha_cierre'] !== null) {
            recruiting_insert($pdo, 'rh_vacante_periodos', [
                'id_vacante' => $id, 'fecha_inicio' => $vacancy['fecha_creacion'] ?? $vacancy['fecha_cierre'],
                'fecha_cierre' => $vacancy['fecha_cierre'],
                'rh_datos_cierre' => json_encode($vacancy, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR),
            ]);
        }
        recruiting_insert($pdo, 'rh_vacante_periodos', [
            'id_vacante' => $id, 'fecha_inicio' => $dates['fecha_inicio'],
            'rh_plazo_dias' => $dates['rh_plazo_dias'], 'rh_vencimiento' => $dates['rh_vencimiento'],
        ]);
        $set = ["estatus = 'Abierta'", 'fecha_cierre = NULL'];
        $params = [];
        if (array_key_exists('fecha_requisicion', $dates)) {
            $set[] = '[fecha_requisicion] = ?';
            $params[] = $dates['fecha_requisicion'];
        }
        $pdo->prepare('UPDATE dbo.rh_vacantes SET ' . implode(', ', $set) . ' WHERE id = ?')
            ->execute([...$params, $id]);
        return;
    }
    $now = date('Y-m-d H:i:s');
    if ($open === false) {
        $open = recruiting_insert($pdo, 'rh_vacante_periodos', ['id_vacante' => $id, 'fecha_inicio' => $vacancy['fecha_creacion'] ?? $now]);
    }
    $pdo->prepare("UPDATE dbo.rh_vacantes SET estatus = 'Cerrada', fecha_cierre = ? WHERE id = ?")->execute([substr($now, 0, 10), $id]);
    $updated = recruiting_row($pdo, 'rh_vacantes', $id);
    $period = recruiting_row($pdo, 'rh_vacante_periodos', (string)$open);
    $updated['dias_para_cubrir'] = $period['rh_plazo_dias'] ?? $updated['dias_para_cubrir'];
    $updated['fecha_vencimiento'] = $period['rh_vencimiento'] ?? $updated['fecha_vencimiento'];
    $snapshot = json_encode($updated, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
    $pdo->prepare('UPDATE dbo.rh_vacante_periodos SET fecha_cierre = ?, rh_datos_cierre = ? WHERE id = ?')
        ->execute([$now, $snapshot, $open]);
}

function recruiting_comment_input(bool $required): ?string
{
    $text = trim(is_string($_POST['comment'] ?? null) ? $_POST['comment'] : '');
    if ($text === '' && !$required) {
        return null;
    }
    $length = preg_match_all('/./su', $text);
    if (!$length || $length > 4000) {
        throw new InvalidArgumentException('Escribe un comentario de hasta 4000 caracteres.');
    }
    return $text;
}

function recruiting_history_author(PDO $pdo, string $table, string $actor): array
{
    $stmt = $pdo->query("SELECT COL_LENGTH(N'dbo.$table', N'rh_usuario')");
    $available = (bool)$stmt->fetchColumn();
    $stmt->closeCursor();
    return $available ? ['rh_usuario' => $actor] : [];
}

function recruiting_record_changes(PDO $pdo, int $id, array $old, array $new, string $actor, string $at): void
{
    $author = null;
    foreach ($new as $key => $value) {
        if ((string)$value === (string)($old[$key] ?? null)) {
            continue;
        }
        $author ??= recruiting_history_author($pdo, 'rh_entrevistas_log', $actor);
        recruiting_insert($pdo, 'rh_entrevistas_log', [
            'id_aspirante' => $id,
            'campo_cambiado' => $key,
            'valor_anterior' => $old[$key] ?? null,
            'valor_nuevo' => $value,
            'fecha_movimiento' => $at,
        ] + $author, false);
    }
}

function recruiting_record_comment(PDO $pdo, int $id, string $comment, string $actor, string $at): void
{
    $author = recruiting_history_author($pdo, 'rh_entrevistas_comentarios', $actor);
    recruiting_insert($pdo, 'rh_entrevistas_comentarios', [
        'id_aspirante' => $id, 'comentario' => $comment,
        'fecha_registro' => $at,
    ] + $author, false);
}

function recruiting_fields(array $schema, array $values): void
{
    foreach ($schema as $key => [$label, $type, $required]) {
        $value = $values[$key] ?? '';
        $inputType = match ($type) { 'date' => 'date', 'integer', 'decimal' => 'number', default => 'text' };
        ?>
        <label><?=h($label)?>
            <?php if ($key === 'estatus'): ?>
                <?php recruiting_status_select(is_string($value) ? $value : null); ?>
            <?php elseif ($key === 'comentarios'): ?>
                <textarea name="<?=h($key)?>" maxlength="<?=h($type)?>"><?=h($value)?></textarea>
            <?php else: ?>
                <input name="<?=h($key)?>" type="<?=$inputType?>" value="<?=h($value)?>"
                    <?=is_int($type) ? 'maxlength="' . $type . '"' : ''?>
                    <?=$type === 'decimal' ? 'step="0.01" min="0"' : ''?>
                    <?=$type === 'integer' ? 'step="1" min="' . ($key === 'numero_posiciones' ? 1 : 0) . '"' : ''?>
                    <?=$required ? 'required' : ''?>>
            <?php endif; ?>
        </label>
        <?php
    }
}
