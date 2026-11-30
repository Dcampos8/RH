<?php
declare(strict_types=1);
require_once __DIR__ . '/auth.php';
require_once __DIR__ . '/branding.php';
require_once __DIR__ . '/module_tabs.php';
require_once __DIR__ . '/recruiting_helpers.php';

require_permission('interviews_view');

$canManage = has_permission('interviews_manage');
$tab = ($_GET['tab'] ?? '') === 'vacantes' ? 'vacantes' : 'entrevistas';
$selectedId = (int)($_GET['id'] ?? 0);
$periodFilter = (string)(int)($_GET['periodo'] ?? 0);
$search = trim((string)($_GET['q'] ?? ''));
$page = max(1, (int)($_GET['pagina'] ?? 1));
$pageSize = 10;
$pageCount = 1;
$totalPeople = 0;
$stage = (string)($_GET['etapa'] ?? '');
$upcoming = ($_GET['vista'] ?? '') === 'proximas';
$today = date('Y-m-d');
$limit = (new DateTimeImmutable('today +7 days'))->format('Y-m-d');
$interviewListParams = array_filter(['q' => $search, 'etapa' => $stage, 'vista' => $upcoming ? 'proximas' : '', 'periodo' => $periodFilter !== '0' ? $periodFilter : ''],
    static fn(string $value): bool => $value !== '');
$error = '';
$rows = $periods = $notes = $history = $options = [];
$vacancyComputed = [];
$vacancyDeadlineFields = array_fill_keys(['dias_para_cubrir', 'fecha_vencimiento'], true);
$selected = null;
$pdo = null;
$writeStep = '';
$branding = branding_settings();

try {
    $pdo = db_admp24();
    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        require_permission('interviews_manage');
        if (!hash_equals(csrf_token(), (string)($_POST['csrf'] ?? ''))) {
            throw new InvalidArgumentException('La solicitud venció. Recarga la página.');
        }
        $action = $_POST['action'] ?? '';
        $writeStep = match ($action) {
            'save' => $tab === 'vacantes' ? 'Guardar vacante' : 'Guardar entrevista',
            'status' => 'Actualizar estatus',
            'note' => 'Guardar comentario',
            'close', 'reopen', 'register_period' => 'Guardar periodo de vacante',
            default => '',
        };
        $actor = (string)$_SESSION['app_username'];
        $at = date('Y-m-d H:i:s');
        $pdo->beginTransaction();
        if ($tab === 'vacantes' && $action === 'save') {
            $vacancyFields = array_diff_key(VACANCY_FIELDS, recruiting_computed_columns($pdo, 'rh_vacantes'), $vacancyDeadlineFields);
            $data = recruiting_input($vacancyFields);
            if (!$selectedId) {
                $start = date('Y-m-d');
                $deadline = recruiting_period_deadline($start, $_POST['rh_plazo_dias'] ?? null);
                $selectedId = (int)recruiting_insert($pdo, 'rh_vacantes', $data + [
                    'estatus' => 'Abierta', 'fecha_creacion' => date('Y-m-d'),
                ]);
                recruiting_insert($pdo, 'rh_vacante_periodos', [
                    'id_vacante' => $selectedId, 'fecha_inicio' => $start,
                ] + $deadline);
            } else {
                recruiting_row($pdo, 'rh_vacantes', (string)$selectedId, true);
                $set = implode(', ', array_map(static fn(string $column): string => "[$column] = ?", array_keys($data)));
                $pdo->prepare("UPDATE dbo.rh_vacantes SET $set WHERE id = ?")->execute([...array_values($data), $selectedId]);
            }
        } elseif ($tab === 'vacantes' && $selectedId && $action === 'register_period') {
            $vacancy = recruiting_row($pdo, 'rh_vacantes', (string)$selectedId, true);
            if ($vacancy['fecha_cierre'] !== null || strcasecmp(trim($vacancy['estatus']), 'cerrada') === 0) {
                throw new InvalidArgumentException('Reabre la vacante para iniciar un nuevo periodo.');
            }
            $stmt = $pdo->prepare('SELECT COUNT(*) FROM dbo.rh_vacante_periodos WITH (UPDLOCK, HOLDLOCK)
                WHERE id_vacante = ? AND fecha_cierre IS NULL');
            $stmt->execute([$selectedId]);
            $openCount = (int)$stmt->fetchColumn();
            $stmt->closeCursor();
            if ($openCount === 0) {
                recruiting_insert($pdo, 'rh_vacante_periodos', [
                    'id_vacante' => $selectedId, 'fecha_inicio' => date('Y-m-d H:i:s'),
                ]);
            }
        } elseif ($tab === 'vacantes' && $selectedId && in_array($action, ['close', 'reopen'], true)) {
            $vacancy = recruiting_row($pdo, 'rh_vacantes', (string)$selectedId, true);
            $dates = $action === 'reopen' ? recruiting_reopen_dates(date('Y-m-d'), recruiting_computed_columns($pdo, 'rh_vacantes')) : [];
            recruiting_open_period($pdo, (string)$selectedId, $vacancy, $action === 'reopen', $dates);
        } elseif ($tab === 'entrevistas' && $action === 'save') {
            $data = recruiting_input(INTERVIEW_FIELDS);
            $previous = $selectedId ? recruiting_row($pdo, 'rh_entrevistas', (string)$selectedId, true) : [];
            $data['estatus'] ??= $selectedId ? ($previous['estatus'] ?? null) : 'Programada';
            recruiting_validate_status($data['estatus'], $previous['estatus'] ?? null);
            $period = (int)($_POST['rh_periodo_id'] ?? 0);
            if ($period !== (int)($previous['rh_periodo_id'] ?? 0)) {
                if (!empty($previous['rh_periodo_id'])) {
                    throw new InvalidArgumentException('La entrevista ya está vinculada a un periodo.');
                }
                if ($period) {
                    recruiting_row($pdo, 'rh_vacante_periodos', (string)$period, true);
                }
            }
            $data['rh_periodo_id'] = $period ?: null;
            if (!$selectedId) {
                $selectedId = (int)recruiting_insert($pdo, 'rh_entrevistas', $data + ['creado_en' => date('Y-m-d H:i:s')]);
            } else {
                $data = array_filter($data, static fn($value, string $column): bool =>
                    (string)$value !== (string)($previous[$column] ?? null), ARRAY_FILTER_USE_BOTH);
                if ($data) {
                    $set = implode(', ', array_map(static fn(string $column): string => "[$column] = ?", array_keys($data)));
                    $pdo->prepare("UPDATE dbo.rh_entrevistas SET $set WHERE id = ?")->execute([...array_values($data), $selectedId]);
                }
                $writeStep = 'Guardar cambio en rh_entrevistas_log';
                recruiting_record_changes($pdo, $selectedId, $previous, $data, $actor, $at);
            }
        } elseif ($tab === 'entrevistas' && $selectedId && $action === 'status') {
            $data = recruiting_input(['estatus' => ['Estatus', 150, true]]);
            $comment = recruiting_comment_input(false);
            $previous = recruiting_row($pdo, 'rh_entrevistas', (string)$selectedId, true);
            recruiting_validate_status($data['estatus'], $previous['estatus'] ?? null);
            if ($data['estatus'] !== (string)($previous['estatus'] ?? '')) {
                $pdo->prepare('UPDATE dbo.rh_entrevistas SET estatus = ? WHERE id = ?')
                    ->execute([$data['estatus'], $selectedId]);
                $writeStep = 'Guardar cambio en rh_entrevistas_log';
                recruiting_record_changes($pdo, $selectedId, $previous, $data, $actor, $at);
            }
            if ($comment !== null) {
                $writeStep = 'Guardar comentario en rh_entrevistas_comentarios';
                recruiting_record_comment($pdo, $selectedId, $comment, $actor, $at);
            }
        } elseif ($tab === 'entrevistas' && $action === 'note' && $selectedId) {
            recruiting_row($pdo, 'rh_entrevistas', (string)$selectedId, true);
            $writeStep = 'Guardar comentario en rh_entrevistas_comentarios';
            recruiting_record_comment($pdo, $selectedId, recruiting_comment_input(true), $actor, $at);
        } else {
            throw new InvalidArgumentException('La acción seleccionada no está disponible.');
        }
        $pdo->commit();
        $query = ['tab' => $tab, 'id' => $selectedId, 'guardado' => 1];
        if ($tab === 'entrevistas') {
            $query += $interviewListParams + ['pagina' => $page];
        }
        if ($tab === 'vacantes' && $search !== '') {
            $query['q'] = $search;
        }
        header('Location: entrevistas.php?' . http_build_query($query), true, 303);
        exit;
    }
} catch (Throwable $exception) {
    if ($pdo?->inTransaction()) {
        $pdo->rollBack();
    }
    error_log('[Entrevistas] ' . $exception->getMessage());
    $sqlCode = $exception instanceof PDOException ? (int)($exception->errorInfo[1] ?? 0) : 0;
    $error = $exception instanceof InvalidArgumentException ? $exception->getMessage() : match ($sqlCode) {
        271 => 'ADMP24 rechazó la escritura en una columna calculada o no editable.',
        207, 208 => 'Falta una tabla o columna del módulo en ADMP24. Verifica sql/interviews.sql.',
        229, 230 => 'La cuenta SQL del portal no tiene permiso para guardar o consultar el historial en ADMP24.',
        2601, 2627 => 'SQL Server detectó un folio duplicado. Recarga y vuelve a intentar.',
        2628, 8152 => 'Uno de los valores supera la longitud que permite ADMP24.',
        547 => 'El cambio entra en conflicto con una relación o restricción de ADMP24.',
        1205 => 'Otro cambio se guardó al mismo tiempo. Vuelve a intentar.',
        default => 'No se pudo guardar el cambio en ADMP24. El detalle quedó en el registro de errores de PHP.',
    };
    if ($sqlCode !== 0 && is_admin_user()) {
        $error .= ' Código SQL Server: ' . $sqlCode . '.';
        if ($sqlCode === 271) {
            if ($writeStep !== '') {
                $error .= ' Operación: ' . $writeStep . '.';
            }
            $detail = (string)($exception->errorInfo[2] ?? $exception->getMessage());
            if (preg_match("~(?:column|columna)\s+['\"\[]([a-zA-Z_][a-zA-Z_0-9. ]{0,127})['\"\]]~iu", $detail, $column)) {
                $error .= ' Columna: ' . $column[1] . '.';
            }
        }
    }
}

if ($pdo !== null) {
    try {
        if ($tab === 'vacantes') {
            if ($canManage) {
                $vacancyComputed = recruiting_computed_columns($pdo, 'rh_vacantes');
            }
            $params = ['%' . $search . '%', '%' . $search . '%'];
            $sql = 'SELECT v.id, v.nombre_puesto, v.departamento, v.estatus, v.fecha_creacion FROM dbo.rh_vacantes v';
            $where = ' WHERE (v.nombre_puesto LIKE ? OR v.departamento LIKE ?)';
            if ($upcoming) {
                $sql .= ' OUTER APPLY (SELECT TOP (1) p.rh_vencimiento FROM dbo.rh_vacante_periodos p
                    WHERE p.id_vacante = v.id AND p.fecha_cierre IS NULL ORDER BY p.fecha_inicio DESC, p.id DESC) AS actual';
                $where .= " AND v.estatus = N'Abierta' AND v.fecha_cierre IS NULL
                    AND COALESCE(actual.rh_vencimiento, v.fecha_vencimiento) >= ? AND COALESCE(actual.rh_vencimiento, v.fecha_vencimiento) < ?";
                $params = [...$params, $today, $limit];
            }
            $stmt = $pdo->prepare($sql . $where . ' ORDER BY v.fecha_creacion DESC, v.id DESC');
            $stmt->execute($params);
            $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
            if ($selectedId) {
                $selected = recruiting_row($pdo, 'rh_vacantes', (string)$selectedId);
                $stmt = $pdo->prepare('SELECT p.*, (SELECT COUNT(*) FROM dbo.rh_entrevistas e WHERE e.rh_periodo_id = p.id) AS entrevistas,
                    (SELECT COUNT(*) FROM dbo.rh_entrevistas e WHERE e.rh_periodo_id = p.id AND e.estatus = N\'Contratada\') AS cubiertas
                    FROM dbo.rh_vacante_periodos p WHERE p.id_vacante = ? ORDER BY p.fecha_inicio DESC, p.id DESC');
                $stmt->execute([$selectedId]);
                $periods = $stmt->fetchAll(PDO::FETCH_ASSOC);
            }
        } else {
            $where = 'WHERE (nombre LIKE ? OR puesto LIKE ?) AND (? = 0 OR rh_periodo_id = ?)';
            $params = ['%' . $search . '%', '%' . $search . '%', $periodFilter, $periodFilter];
            if ($upcoming) {
                $where .= " AND estatus = N'Programada' AND fecha_entrevista >= ? AND fecha_entrevista < ?";
                $params = [...$params, $today, $limit];
            } elseif (in_array($stage, INTERVIEW_STATUSES, true)) {
                $where .= ' AND estatus = ?';
                $params[] = $stage;
            }
            $stmt = $pdo->prepare("SELECT COUNT(*) FROM dbo.rh_entrevistas $where");
            $stmt->execute($params);
            $totalPeople = (int)$stmt->fetchColumn();
            $stmt->closeCursor();
            $pageCount = max(1, (int)ceil($totalPeople / $pageSize));
            $page = min($page, $pageCount);
            $offset = ($page - 1) * $pageSize;
            $last = $offset + $pageSize;
            $stmt = $pdo->prepare("WITH results AS (
                SELECT id, nombre, puesto, fecha_entrevista, estatus,
                    ROW_NUMBER() OVER (ORDER BY fecha_entrevista DESC, id DESC) AS row_num
                FROM dbo.rh_entrevistas $where
            )
            SELECT id, nombre, puesto, fecha_entrevista, estatus FROM results
            WHERE row_num > $offset AND row_num <= $last ORDER BY row_num");
            $stmt->execute($params);
            $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
            if ($selectedId) {
                $selected = recruiting_row($pdo, 'rh_entrevistas', (string)$selectedId);
                $stmt = $pdo->prepare('SELECT * FROM dbo.rh_entrevistas_comentarios WHERE id_aspirante = ? ORDER BY fecha_registro DESC, id DESC');
                $stmt->execute([$selectedId]);
                $notes = $stmt->fetchAll(PDO::FETCH_ASSOC);
                $stmt = $pdo->prepare('SELECT * FROM dbo.rh_entrevistas_log WHERE id_aspirante = ? ORDER BY fecha_movimiento DESC, id DESC');
                $stmt->execute([$selectedId]);
                $history = $stmt->fetchAll(PDO::FETCH_ASSOC);
            }
            $options = $pdo->query('SELECT p.id, p.fecha_inicio, p.fecha_cierre, v.nombre_puesto
                FROM dbo.rh_vacante_periodos p JOIN dbo.rh_vacantes v ON v.id = p.id_vacante
                ORDER BY p.fecha_inicio DESC, p.id DESC')->fetchAll(PDO::FETCH_ASSOC);
        }
    } catch (Throwable $exception) {
        error_log('[Entrevistas] ' . $exception->getMessage());
        $error = $error ?: 'No se pudo consultar el módulo. Verifica sql/interviews.sql y el acceso a ADMP24.';
    }
}

$schema = $tab === 'vacantes' ? array_diff_key(VACANCY_FIELDS, $vacancyDeadlineFields) : INTERVIEW_FIELDS;
$latestPeriod = $periods[0] ?? [];
$showRecord = $selected || ($canManage && !$selectedId && isset($_GET['nuevo']));
$closeQuery = ['tab' => $tab] + ($tab === 'entrevistas'
    ? $interviewListParams + ['pagina' => $page]
    : array_filter(['q' => $search, 'vista' => $upcoming ? 'proximas' : '']));
$closeUrl = 'entrevistas.php?' . http_build_query($closeQuery);
$recordTitle = $selected['nombre_puesto'] ?? $selected['nombre'] ?? ($tab === 'vacantes' ? 'Nueva vacante' : 'Nueva entrevista');

$closed = $selected && ($selected['fecha_cierre'] ?? null) !== null;
if ($selected && $tab === 'vacantes') {
    $closed = $closed || strcasecmp(trim($selected['estatus']), 'cerrada') === 0;
}
?>
<!doctype html>
<html lang="es"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">
<title>Entrevistas y vacantes</title><link rel="stylesheet" href="assets/app.css"><link rel="icon" href="favicon.php" sizes="any">
<style>
.recruiting-dialog{width:min(960px,calc(100% - 24px));max-height:calc(100dvh - 24px);padding:0;border:1px solid var(--line);border-radius:18px;color:var(--ink);background:var(--canvas);box-shadow:0 18px 52px #13243b55}
.recruiting-dialog::backdrop{background:#0e182a99}
.recruiting-dialog[open]:not(:modal){position:relative;margin:16px auto}
.recruiting-dialog-header{position:sticky;top:0;z-index:2;display:flex;align-items:center;justify-content:space-between;gap:12px;padding:14px 20px;background:#fff;border-bottom:1px solid var(--line)}
.recruiting-dialog-header h2{margin:0;overflow-wrap:anywhere}
.recruiting-dialog-header .button{flex-shrink:0}
.recruiting-dialog-content{padding:0 clamp(12px,3vw,22px) 12px}
.recruiting-fields label{flex:1 1 220px;min-width:0}.recruiting-fields :is(input,textarea,select){width:100%;min-width:0}.recruiting-notes{white-space:pre-wrap;overflow-wrap:anywhere}</style>
</head><body class="portal-page" style="--brand:<?=h($branding['accent_color'])?>;--brand-dark:<?=h($branding['dark_color'])?>"><main>
<div class="brandbar"><img src="logo.php" alt="<?=h($branding['brand_name'])?>"><div class="brand-caption"><strong><?=h($branding['brand_name'])?></strong><?=h($_SESSION['app_username'] ?? '')?></div></div>
<?php render_module_tabs('interviews'); ?>
<h1>Entrevistas y vacantes</h1>
<nav class="module-tabs" aria-label="Secciones de reclutamiento">
<?php foreach (['entrevistas' => 'Entrevistas', 'vacantes' => 'Vacantes'] as $key => $label): ?>
<a href="entrevistas.php?tab=<?=h($key)?>" <?=$tab === $key ? 'aria-current="page"' : ''?>><?=h($label)?></a>
<?php endforeach; ?>
</nav>
<?php if (!$showRecord && $error): ?><p class="error" role="alert"><?=h($error)?></p><?php endif; ?>
<?php if (!$showRecord && isset($_GET['guardado'])): ?><p class="ok" role="status">Cambios guardados.</p><?php endif; ?>

<section class="card">
<form method="get" class="filters">
<input type="hidden" name="tab" value="<?=h($tab)?>">
<?php if ($periodFilter !== '0'): ?><input type="hidden" name="periodo" value="<?=h($periodFilter)?>"><?php endif; ?>
<label>Buscar<input type="search" name="q" value="<?=h($search)?>"></label>
<?php if ($tab === 'entrevistas'): ?><label>Etapa<select name="etapa"><option value="">Todas</option><?php foreach (INTERVIEW_STATUSES as $item): ?><option value="<?=h($item)?>" <?=$stage === $item ? 'selected' : ''?>><?=h($item)?></option><?php endforeach; ?></select></label><?php endif; ?>
<label>Vista<select name="vista"><option value="">Todos los registros</option><option value="proximas" <?=$upcoming ? 'selected' : ''?>><?=$tab === 'vacantes' ? 'Vencen en 7 días' : 'Entrevistas en 7 días'?></option></select></label>
<button type="submit">Buscar</button>
<?php if ($periodFilter !== '0'): ?><a href="entrevistas.php">Ver todas las entrevistas</a><?php endif; ?>
<?php if ($canManage): ?><a class="button" href="entrevistas.php?<?=h(http_build_query(['nuevo' => 1] + $closeQuery))?>">Nueva <?=$tab === 'vacantes' ? 'vacante' : 'entrevista'?></a><?php endif; ?>
</form>
<?php if ($periodFilter !== '0'): ?><p>Entrevistas del periodo <?=h($periodFilter)?></p><?php endif; ?>
<?php if ($rows): ?>
<div class="table-wrap"><table>
<thead><tr><th><?=$tab === 'vacantes' ? 'Puesto' : 'Aspirante'?></th><th><?=$tab === 'vacantes' ? 'Departamento' : 'Puesto'?></th><th>Fecha</th><th>Estatus</th></tr></thead>
<tbody><?php foreach ($rows as $row): ?>
<tr><td><a href="entrevistas.php?<?=h(http_build_query(['id' => $row['id']] + $closeQuery))?>"><?=h($row['nombre_puesto'] ?? $row['nombre'])?></a></td>
<td><?=h($row['departamento'] ?? $row['puesto'] ?? '—')?></td>
<td><?=h($row['fecha_creacion'] ?? $row['fecha_entrevista'] ?? '—')?></td><td><?=h($row['estatus'] ?? '—')?></td></tr>
<?php endforeach; ?></tbody></table></div>
<?php if ($tab === 'entrevistas' && $pageCount > 1): ?>
<nav class="list-pagination" aria-label="Páginas de entrevistas">
    <?php if ($page > 1): ?><a class="button button-secondary" href="entrevistas.php?<?=h(http_build_query($interviewListParams + ['pagina' => $page - 1]))?>" rel="prev">← Anterior</a><?php endif; ?>
    <span>Página <?=h($page)?> de <?=h($pageCount)?> · <?=h($totalPeople)?> registros</span>
    <?php if ($page < $pageCount): ?><a class="button button-secondary" href="entrevistas.php?<?=h(http_build_query($interviewListParams + ['pagina' => $page + 1]))?>" rel="next">Siguiente →</a><?php endif; ?>
</nav>
<?php endif; ?>
<?php else: ?><p>No hay registros para esta consulta.</p><?php endif; ?>
</section>

<?php if ($showRecord): ?>
<dialog class="recruiting-dialog" id="recruiting-record" aria-labelledby="recruiting-record-title" open>
<header class="recruiting-dialog-header">
<h2 id="recruiting-record-title"><?=h($recordTitle)?></h2>
<a class="button button-secondary" href="<?=h($closeUrl)?>" autofocus>Cerrar</a>
</header>
<div class="recruiting-dialog-content">
<?php if ($error): ?><p class="error" role="alert"><?=h($error)?></p><?php endif; ?>
<?php if (isset($_GET['guardado'])): ?><p class="ok" role="status">Cambios guardados.</p><?php endif; ?>
<?php if ($selected && $tab === 'entrevistas'): ?>
<section class="card" id="seguimiento">
<h2>Seguimiento</h2>
<p>Estatus actual <strong><?=h($selected['estatus'] ?? 'Sin estatus')?></strong></p>
<?php if ($canManage): ?>
<form method="post" class="filters recruiting-fields">
<input type="hidden" name="csrf" value="<?=h(csrf_token())?>">
<input type="hidden" name="action" value="status">
<label>Estatus<?php recruiting_status_select($selected['estatus'] ?? null); ?></label>
<label>Comentario opcional<textarea name="comment" maxlength="4000"><?=h(($_POST['action'] ?? '') === 'status' ? ($_POST['comment'] ?? '') : '')?></textarea></label>
<button type="submit">Guardar seguimiento</button>
</form>
<?php endif; ?>
</section>
<?php endif; ?>

<section class="card">
<h2>Datos del registro</h2>
<?php if ($canManage): ?>
<form method="post" class="filters recruiting-fields">
<input type="hidden" name="csrf" value="<?=h(csrf_token())?>"><input type="hidden" name="action" value="save">
<?php recruiting_fields(array_diff_key($schema, $vacancyComputed), $_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'save'
    ? array_replace($_POST, ['estatus' => in_array($_POST['estatus'] ?? null, INTERVIEW_STATUSES, true) ? $_POST['estatus'] : ($selected['estatus'] ?? 'Programada')]) : ($selected ?? ($tab === 'vacantes' ? ['numero_posiciones' => 1] : ['fecha_entrevista' => date('Y-m-d'), 'estatus' => 'Programada']))); ?>
<?php if ($tab === 'entrevistas'): ?>
<?php if (!empty($selected['rh_periodo_id'])): ?>
<input type="hidden" name="rh_periodo_id" value="<?=h($selected['rh_periodo_id'])?>">
<p>Periodo de vacante <?=h($selected['rh_periodo_id'])?></p>
<?php else: ?>
<label>Vacante y periodo<select name="rh_periodo_id"><option value="0">Sin vincular</option>
<?php foreach ($options as $option): ?>
<option value="<?=h($option['id'])?>" <?= (string)$option['id'] === (string)($_POST['rh_periodo_id'] ?? $periodFilter) ? 'selected' : '' ?>><?=h($option['nombre_puesto'])?> · <?=h(substr((string)$option['fecha_inicio'], 0, 10))?> · <?=h($option['fecha_cierre'] ? 'Cerrado' : 'Abierto')?></option>
<?php endforeach; ?></select></label>
<?php endif; ?>
<?php endif; ?>
<?php if ($tab === 'vacantes' && !$selected): ?>
<label>Días para cubrir (sin domingos)<input type="number" name="rh_plazo_dias" min="1" max="3650" value="<?=h($_POST['rh_plazo_dias'] ?? '')?>" required></label>
<?php endif; ?>
<?php foreach (array_intersect_key($schema, $vacancyComputed) as $key => [$label]): ?>
<p><?=h($label)?> <strong><?=h($selected[$key] ?? 'Automático')?></strong></p>
<?php endforeach; ?>
<button type="submit">Guardar</button>
</form>
<?php else: ?>
<dl><?php foreach ($schema as $field => [$label]): ?><dt><?=h($label)?></dt><dd><?=h($selected[$field] ?? '—')?></dd><?php endforeach; ?></dl>
<?php endif; ?>
<?php if ($selected && $tab === 'vacantes'): ?>
<p>Plazo del último periodo <strong><?=h($latestPeriod['rh_plazo_dias'] ?? $selected['dias_para_cubrir'] ?? '—')?></strong>
· Vencimiento previsto <strong><?=h($latestPeriod['rh_vencimiento'] ?? $selected['fecha_vencimiento'] ?? '—')?></strong></p>
<?php endif; ?>
<?php if ($selected && $tab === 'vacantes' && $canManage): ?>
<form method="post" class="filters"><input type="hidden" name="csrf" value="<?=h(csrf_token())?>">
<?php if ($closed): ?>
<label>Fecha de reapertura<input type="date" name="fecha_inicio" value="<?=h($_POST['fecha_inicio'] ?? date('Y-m-d'))?>" max="<?=h(date('Y-m-d'))?>" required></label>
<?php if (!isset($vacancyComputed['fecha_requisicion'])): ?>
<label>Fecha de requisición<input type="date" name="fecha_requisicion" value="<?=h(($_POST['action'] ?? '') === 'reopen' ? ($_POST['fecha_requisicion'] ?? '') : '')?>"></label>
<?php endif; ?>
<label>Días para cubrir (sin domingos)<input type="number" name="rh_plazo_dias" min="1" max="3650" value="<?=h(($_POST['action'] ?? '') === 'reopen' ? ($_POST['rh_plazo_dias'] ?? '') : '')?>" required></label>
<?php elseif (!in_array(null, array_column($periods, 'fecha_cierre'), true)): ?>
<button type="submit" name="action" value="register_period">Registrar periodo abierto</button>
<?php endif; ?>
<button type="submit" name="action" value="<?=$closed ? 'reopen' : 'close'?>"><?=$closed ? 'Reabrir vacante' : 'Cerrar periodo'?></button></form>
<?php endif; ?>
</section>

<?php if ($selected && $tab === 'vacantes'): ?>
<section class="card"><h2>Historial de periodos</h2>
<?php if (!$periods): ?><p>Esta vacante aún no tiene periodos registrados.</p><?php endif; ?>
<?php foreach ($periods as $period): ?>
<details class="card">
<summary>
<?php $opened = new DateTimeImmutable((string)$period['fecha_inicio']); ?>
<?php if ($period['fecha_cierre'] !== null): ?>
Abierta del <?=h($opened->format('d/m/Y'))?> al <?=h((new DateTimeImmutable((string)$period['fecha_cierre']))->format('d/m/Y'))?>
<?php else: ?>
Abierta desde el <?=h($opened->format('d/m/Y'))?>
<?php endif; ?>
· <?=h($period['entrevistas'])?> entrevistas
</summary>
<?php if (isset($period['rh_vencimiento'])): ?>
<p>Plazo de <?=h($period['rh_plazo_dias'])?> días sin domingos · Vencimiento previsto <?=h((new DateTimeImmutable((string)$period['rh_vencimiento']))->format('d/m/Y'))?></p>
<?php endif; ?>
<p><a href="entrevistas.php?periodo=<?=h($period['id'])?>">Consultar entrevistas del periodo</a></p>
<?php $snapshot = json_decode((string)$period['rh_datos_cierre'], true); ?>
<?php if (is_array($snapshot) || $period['fecha_cierre'] === null): ?>
<?php $positions = (int)($snapshot['numero_posiciones'] ?? $selected['numero_posiciones']); ?>
<p><?=h($period['cubiertas'])?> cubiertas de <?=h($positions)?> posiciones · <?=h(max(0, $positions - (int)$period['cubiertas']))?> por cubrir</p>
<?php endif; ?>
<?php if (is_array($snapshot)): ?>
<dl><?php foreach (VACANCY_FIELDS as $field => [$label]): ?><dt><?=h($label)?></dt><dd><?=h($snapshot[$field] ?? '—')?></dd><?php endforeach; ?></dl>
<?php elseif ($period['fecha_cierre'] !== null): ?><p>Este periodo anterior conserva sus fechas y no tiene una copia de los datos al cierre.</p><?php endif; ?>
</details>
<?php endforeach; ?>
</section>
<?php elseif ($selected && $tab === 'entrevistas'): ?>
<section class="card"><h2>Comentarios</h2>
<?php if (!empty($selected['comentarios'])): ?><p class="recruiting-notes"><?=h($selected['comentarios'])?></p><?php endif; ?>
<?php foreach ($notes as $note): ?><p class="recruiting-notes"><strong><?=h($note['fecha_registro'])?></strong><?php if (!empty($note['rh_usuario'])): ?> · <?=h($note['rh_usuario'])?><?php endif; ?><br><?=h($note['comentario'])?></p><?php endforeach; ?>
<?php if ($canManage): ?><form method="post" class="filters"><input type="hidden" name="csrf" value="<?=h(csrf_token())?>">
<label>Nuevo comentario<textarea name="comment" maxlength="4000" required><?=h(($_POST['action'] ?? '') === 'note' ? ($_POST['comment'] ?? '') : '')?></textarea></label><button type="submit" name="action" value="note">Agregar comentario</button></form><?php endif; ?>
</section>
<section class="card"><h2>Historial de cambios</h2>
<?php if (!$history): ?><p>No hay cambios registrados.</p><?php endif; ?>
<?php foreach ($history as $change): ?><p><strong><?=h(INTERVIEW_FIELDS[$change['campo_cambiado']][0] ?? $change['campo_cambiado'])?></strong> · <?=h($change['fecha_movimiento'])?><?php if (!empty($change['rh_usuario'])): ?> · <?=h($change['rh_usuario'])?><?php endif; ?><br><?=h($change['valor_anterior'] ?? '—')?> → <?=h($change['valor_nuevo'] ?? '—')?></p><?php endforeach; ?>
</section>
<?php endif; ?>
</div>
</dialog>
<script>
const recordDialog = document.getElementById('recruiting-record');
if (typeof recordDialog.showModal === 'function') {
    recordDialog.removeAttribute('open');
    recordDialog.showModal();
    recordDialog.addEventListener('cancel', event => {
        event.preventDefault();
        window.location.assign(recordDialog.querySelector('header a').href);
    });
}
</script>
<?php endif; ?>
</main></body></html>
