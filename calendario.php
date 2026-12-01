<?php
declare(strict_types=1);
require_once __DIR__ . '/auth.php';
require_once __DIR__ . '/branding.php';
require_once __DIR__ . '/module_tabs.php';
require_once __DIR__ . '/calendar_dates.php';
require_once __DIR__ . '/vacation_admp.php';

require_permission('calendar_view');
$manage = has_permission('calendar_manage');
$year = filter_input(INPUT_GET, 'anio', FILTER_VALIDATE_INT, ['options' => ['min_range' => 1900, 'max_range' => 9998]]) ?: (int)date('Y');
$error = '';
$rows = calendar_mexico_dates($year);
$selected = null;
$vacationRules = null;
$types = [0 => 'Festivo sin descanso obligatorio', 1 => 'No laborable'];
$branding = branding_settings();
try {
    $pdo = db();
    if ($manage) $vacationRules = vacation_calendar_settings($pdo);
    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        require_permission('calendar_manage');
        if (!hash_equals(csrf_token(), (string)($_POST['csrf'] ?? ''))) {
            throw new InvalidArgumentException('La solicitud venció. Recarga la página.');
        }
        if (($_POST['action'] ?? '') === 'vacation_rules') {
            if ($vacationRules === null) throw new InvalidArgumentException('Ejecuta sql/vacations_calendar_settings.sql.');
            $mask = 0;
            foreach ((array)($_POST['omit'] ?? []) as $day) {
                $mask |= 1 << (vacation_integer($day, 1, 7) - 1);
            }
            if ($mask === 127) throw new InvalidArgumentException('Deja al menos un día de la semana habilitado.');
            $pdo->beginTransaction();
            $pdo->prepare('UPDATE dbo.rh_vacation_calendar_settings SET omit_weekdays=?,use_lft=?,use_internal=? WHERE id=1')
                ->execute([$mask,isset($_POST['use_lft']) ? 1 : 0,isset($_POST['use_internal']) ? 1 : 0]);
            audit_event('VACATION_CALENDAR_CHANGED', 'Actualizó los días excluidos del goce.', (int)$_SESSION['app_user_id']);
            $pdo->commit();
            header('Location: calendario.php?anio=' . $year . '&vacaciones_guardado=1', true, 303);
            exit;
        }
        $input = (string)($_POST['fecha'] ?? '');
        $date = DateTimeImmutable::createFromFormat('!Y-m-d', $input);
        $name = trim((string)($_POST['nombre'] ?? ''));
        $type = (string)($_POST['tipo'] ?? '');
        $action = (string)($_POST['action'] ?? '');
        if (!$date || $date->format('Y-m-d') !== $input || !in_array($action, ['save','delete'], true)) {
            throw new InvalidArgumentException('Selecciona una fecha válida.');
        }
        $base = calendar_mexico_dates((int)$date->format('Y'));
        if ($action === 'save' && !empty($base[$input]['no_laborable'])) {
            throw new InvalidArgumentException('La fecha ya está registrada como descanso obligatorio de la LFT.');
        }
        $pdo->beginTransaction();
        if ($action === 'delete') {
            $pdo->prepare('DELETE FROM dbo.rh_calendar WHERE fecha = ?')->execute([$input]);
        } else {
            if (!preg_match('/^.{1,150}$/uD', $name) || !in_array($type, ['0','1'], true)) {
                throw new InvalidArgumentException('Indica el nombre y tipo de día.');
            }
            $stmt = $pdo->prepare('UPDATE dbo.rh_calendar WITH (UPDLOCK, HOLDLOCK) SET nombre = ?, no_laborable = ? WHERE fecha = ?');
            $stmt->execute([$name, $type, $input]);
            if ($stmt->rowCount() === 0) {
                $pdo->prepare('INSERT INTO dbo.rh_calendar (nombre, no_laborable, fecha) VALUES (?, ?, ?)')->execute([$name, $type, $input]);
            }
        }
        audit_event('CALENDAR_CHANGED', ($action === 'delete' ? 'Eliminó ' : 'Guardó ') . $input, (int)$_SESSION['app_user_id']);
        $pdo->commit();
        header('Location: calendario.php?anio=' . $date->format('Y'), true, 303);
        exit;
    }
    $stmt = $pdo->prepare('SELECT CONVERT(char(10), fecha, 23) AS fecha, nombre, no_laborable FROM dbo.rh_calendar WHERE fecha >= ? AND fecha < ? ORDER BY fecha');
    $stmt->execute([$year . '-01-01', ($year + 1) . '-01-01']);
    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
        $key = $row['fecha'];
        if (!empty($rows[$key]['no_laborable'])) {
            continue;
        }
        $rows[$key] = $row;
        if ($key === ($_GET['editar'] ?? null)) {
            $selected = $row;
        }
    }
    ksort($rows);
} catch (Throwable $exception) {
    if (isset($pdo) && $pdo->inTransaction()) $pdo->rollBack();
    error_log('[Calendario] ' . $exception->getMessage());
    $error = $exception instanceof InvalidArgumentException ? $exception->getMessage() : 'No se pudo acceder al calendario. Verifica sql/portal_improvements.sql.';
}
?>
<!doctype html><html lang="es"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"><title>Calendario laboral</title><link rel="stylesheet" href="assets/app.css"></head>
<body class="portal-page" style="--brand:<?=h($branding['accent_color'])?>;--brand-dark:<?=h($branding['dark_color'])?>"><main>
<div class="brandbar"><img src="logo.php" alt="<?=h($branding['brand_name'])?>"><div class="brand-caption"><strong><?=h($branding['brand_name'])?></strong><?=h($_SESSION['app_username'])?></div></div>
<?php render_module_tabs('calendar'); ?>
<h1>Calendario laboral</h1>
<p class="hint">Los descansos federales se muestran automáticamente según el <a href="https://www.diputados.gob.mx/LeyesBiblio/pdf/LFT.pdf#page=23" target="_blank" rel="noopener noreferrer">artículo 74 de la Ley Federal del Trabajo</a>. Registra las jornadas electorales ordinarias que correspondan a tu ubicación y los días internos de la empresa.</p>
<?php if ($error): ?><p class="error" role="alert"><?=h($error)?></p><?php endif; ?>
<?php if ($manage): ?>
<section class="card"><h2>Días que omite Vacaciones</h2>
<?php if (isset($_GET['vacaciones_guardado'])): ?><p class="ok">Reglas guardadas.</p><?php endif; ?>
<?php if ($vacationRules === null): ?><p>Ejecuta sql/vacations_calendar_settings.sql para editar las reglas.</p>
<?php else: ?>
<form method="post" class="vacation-rules-form">
<input type="hidden" name="csrf" value="<?=h(csrf_token())?>">
<fieldset class="vacation-weekdays"><legend>Omitir días de la semana</legend><div class="vacation-rule-options">
<?php foreach ([1=>'Lunes','Martes','Miércoles','Jueves','Viernes','Sábado','Domingo'] as $key=>$day): ?>
<label class="vacation-rule-option"><input type="checkbox" name="omit[]" value="<?=h($key)?>" <?=((int)$vacationRules['omit_weekdays'] & (1 << ($key - 1))) ? 'checked' : ''?>> <?=h($day)?></label>
<?php endforeach; ?>
</div></fieldset>
<div class="vacation-rule-options"><label class="vacation-rule-option"><input type="checkbox" name="use_lft" <?=$vacationRules['use_lft'] ? 'checked' : ''?>> Omitir descansos obligatorios de la LFT</label>
<label class="vacation-rule-option"><input type="checkbox" name="use_internal" <?=$vacationRules['use_internal'] ? 'checked' : ''?>> Omitir fechas marcadas como no laborables en este calendario</label></div>
<button name="action" value="vacation_rules">Guardar reglas de vacaciones</button>
</form>
<?php endif; ?></section>
<?php endif; ?>
<form method="get" class="filters"><label>Año<input type="number" name="anio" min="1900" max="9998" value="<?=h($year)?>"></label><button>Consultar</button></form>
<?php if ($manage): ?>
<?php if ($selected): ?>
<dialog class="card edit-dialog" open data-edit-dialog data-open-edit aria-labelledby="edit-date-title">
<header class="edit-dialog-header"><h2 id="edit-date-title">Editar fecha</h2><a class="button button-secondary" data-close-edit href="calendario.php?anio=<?=h($year)?>">Cerrar</a></header>
<?php if ($error): ?><p class="error" role="alert"><?=h($error)?></p><?php endif; ?>
<?php else: ?><section class="card"><h2>Agregar fecha</h2><?php endif; ?>
<form method="post" class="filters"><input type="hidden" name="csrf" value="<?=h(csrf_token())?>">
<label>Fecha<input type="date" name="fecha" value="<?=h($selected['fecha'] ?? '')?>" <?=$selected ? 'readonly' : ''?> required></label>
<label>Nombre<input name="nombre" maxlength="150" value="<?=h($selected['nombre'] ?? '')?>" required></label>
<label>Tipo<select name="tipo"><?php foreach ($types as $key=>$label): ?><option value="<?=h($key)?>" <?=(int)($selected['no_laborable'] ?? 0) === $key ? 'selected' : ''?>><?=h($label)?></option><?php endforeach; ?></select></label>
<button name="action" value="save">Guardar</button>
<?php if ($selected): ?><button name="action" value="delete" formnovalidate onclick="return confirm('¿Eliminar esta fecha del calendario?')">Eliminar</button><?php endif; ?>
</form><?php if ($selected): ?></dialog><?php else: ?></section><?php endif; ?>
<?php endif; ?>
<section class="card table-wrap"><table><thead><tr><th>Fecha</th><th>Nombre</th><th>Tipo</th><?php if ($manage): ?><th>Acción</th><?php endif; ?></tr></thead><tbody>
<?php foreach ($rows as $row): ?><tr><td><?=h($row['fecha'])?></td><td><?=h($row['nombre'])?></td><td><?=h(!empty($row['predefinido']) && $row['no_laborable'] ? 'Descanso obligatorio (LFT)' : $types[(int)$row['no_laborable']])?></td>
<?php if ($manage): ?><td><?php if (empty($row['predefinido'])): ?><a href="calendario.php?anio=<?=h($year)?>&amp;editar=<?=h($row['fecha'])?>">Editar</a><?php endif; ?></td><?php endif; ?></tr><?php endforeach; ?>
</tbody></table><?php if (!$rows && !$error): ?><p>No hay fechas registradas para este año.</p><?php endif; ?></section>
</main><script src="assets/edit-dialog.js" defer></script></body></html>
