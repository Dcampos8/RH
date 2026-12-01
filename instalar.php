<?php
declare(strict_types=1);
require_once __DIR__ . '/auth.php';

header('Cache-Control: no-store');
$installed = is_file(__DIR__ . '/config.php');
if ($installed) {
    unset($_SESSION['rh_install']);
    header('Location: login.php', true, 303);
    exit;
}
$setupKey = getenv('RH_SETUP_KEY') ?: '';
$localRequest = in_array($_SERVER['REMOTE_ADDR'] ?? '', ['127.0.0.1', '::1'], true);
if (strlen($setupKey) < 24 || (!$localRequest && (empty($_SERVER['HTTPS']) || $_SERVER['HTTPS'] === 'off'))) {
    http_response_code(403);
    exit('El instalador requiere RH_SETUP_KEY y acceso por HTTPS o desde la PC del servidor.');
}

$modules = [
    'checador' => ['Checador', ['install/checador.sql','schedule_assignments.sql','attendance_settings.sql','sync_config.sql'], ['checador_module_view','report_view','employee_view','employee_create','schedule_view','schedule_manage','sync_run']],
    'overtime' => ['Horas extras', ['install/personal.sql','install/overtime.sql','overtime.sql','overtime_department_windows.sql','overtime_delete.sql','overtime_employee_exceptions.sql'], ['overtime_capture','overtime_review','overtime_periods','overtime_approve','overtime_delete']],
    'calendar' => ['Calendario laboral', [], ['calendar_view','calendar_manage']],
    'credentials' => ['Licencias y aptos médicos', ['install/personal.sql','install/credentials.sql'], ['credentials_view']],
    'anniversaries' => ['Cumpleaños y aniversarios', ['install/personal.sql'], ['anniversaries_view']],
    'seniority' => ['Antigüedad del personal', ['install/personal.sql'], ['seniority_view']],
    'interviews' => ['Entrevistas y vacantes', ['install/interviews.sql','interviews.sql'], ['interviews_view','interviews_manage']],
    'vacations' => ['Vacaciones', ['install/personal.sql','install/vacations.sql','vacations_permissions.sql','vacations_admp24.sql','vacations_calendar_settings.sql'], ['vacations_view','vacations_manage']],
    'legal' => ['Notificaciones legales', ['install/legal.sql','admp24_notificaciones_historial.sql'], ['legal_notifications_view','legal_notifications_manage']],
];

$step = 1;
$error = '';
$state = $_SESSION['rh_install'] ?? [];
$server = $state['server'] ?? '';
$selected = $state['modules'] ?? [];
$databases = ['CHECADOR'];
if (array_intersect($selected, ['overtime','credentials','anniversaries','seniority','interviews','vacations','legal'])) $databases[] = 'ADMP24';
if (in_array('overtime',$selected,true)) $databases[] = 'H_EXTRAS';
try {
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
        $step = !$server ? 1 : (isset($state['modules']) ? 3 : 2);
    } elseif (!hash_equals(csrf_token(), (string)($_POST['csrf'] ?? ''))) {
        throw new InvalidArgumentException('El formulario venció. Vuelve a intentarlo.');
    } else {
        $action = $_POST['action'] ?? '';
        if ($action === 'restart') {
            unset($_SESSION['rh_install']);
            header('Location: instalar.php', true, 303);
            exit;
        }
        if ($action === 'instance') {
            if (!hash_equals($setupKey, (string)($_POST['setup_key'] ?? ''))) throw new InvalidArgumentException('Clave de instalación incorrecta.');
            $server = trim((string)($_POST['server'] ?? ''));
            if (!preg_match('/^[a-zA-Z0-9_.\\\\,\-]+$/D', $server)) throw new InvalidArgumentException('Indica una instancia válida. Ejemplo: SERVIDOR\\SQLEXPRESS.');
            session_regenerate_id(true);
            $_SESSION['rh_install'] = ['server'=>$server, 'key'=>hash('sha256',$setupKey)];
            $step = 2;
        } else {
            if (!$server || !hash_equals(hash('sha256',$setupKey), $state['key'] ?? '')) throw new InvalidArgumentException('Confirma la instancia y la clave de instalación.');
            $step = 2;
            if ($action === 'back') {
                unset($_SESSION['rh_install']['modules']);
                $step = 2;
            } elseif ($action === 'modules') {
                $input = $_POST['modules'] ?? [];
                if (!is_array($input) || $input !== array_filter($input, 'is_string') || array_diff($input,array_keys($modules))) {
                    throw new InvalidArgumentException('Selecciona módulos válidos.');
                }
                $_SESSION['rh_install']['modules'] = array_values(array_unique($input));
                header('Location: instalar.php', true, 303);
                exit;
            } else {
                if ($action !== 'install' || !isset($state['modules'])) throw new InvalidArgumentException('Selecciona los módulos primero.');
                $step = 3;
                $user = trim((string)($_POST['sql_user'] ?? ''));
                $password = (string)($_POST['sql_password'] ?? '');
                $adminPassword = (string)($_POST['admin_password'] ?? '');
                if ($user === '' || $password === '' || strlen($adminPassword) < 12 || strlen($adminPassword) > 72
                    || !hash_equals($adminPassword,(string)($_POST['admin_confirm'] ?? ''))
                    || ($_POST['confirm'] ?? '') !== '1') {
                    throw new InvalidArgumentException('Completa las credenciales, confirma la contraseña de admin y acepta la creación de bases nuevas.');
                }
                if (!is_writable(__DIR__)) throw new RuntimeException('La carpeta del portal debe permitir guardar config.php.');
                if (!extension_loaded('pdo_sqlsrv')) throw new RuntimeException('Habilita pdo_sqlsrv en el PHP del servidor web.');
                install_portal($modules,$selected,$server,$user,$password,$adminPassword);
                unset($_SESSION['rh_install']);
                header('Location: login.php?instalado=1', true, 303);
                exit;
            }
        }
    }
} catch (Throwable $exception) {
    error_log('[Instalación RH] ' . $exception->getMessage());
    $error = $exception instanceof PDOException ? 'No se pudo conectar o preparar SQL Server. Revisa el registro de PHP.' : $exception->getMessage();
}

function install_portal(array $modules, array $selected, string $server, string $user, string $password, string $adminPassword): void
{
    $scripts = ['install/main.sql','user_permissions.sql','branding.sql','table_links.sql'];
    $permissions = ['settings_manage','platform_users_manage'];
    foreach ($selected as $key) {
        $scripts = [...$scripts, ...$modules[$key][1]];
        $permissions = [...$permissions, ...$modules[$key][2]];
    }
    $batches = [];
    $databases = ['CHECADOR'];
    foreach (array_unique([...$scripts, 'portal_improvements.sql']) as $file) {
        $sql = file_get_contents(__DIR__ . '/sql/' . $file);
        if ($sql === false) throw new RuntimeException("Falta el script $file.");
        $database = null;
        foreach (preg_split('/^\h*GO\h*\r?$/mi', $sql) as $raw) {
            $batch = trim($raw);
            if (preg_match('/^USE \[(CHECADOR|ADMP24|H_EXTRAS)\];$/D', $batch, $match)) {
                $database = $match[1];
            } elseif ($batch !== '') {
                if ($file === 'portal_improvements.sql' && !(
                    str_contains($batch,'rh_calendar') ? in_array('calendar',$selected,true) :
                    in_array('overtime',$selected,true)
                )) continue;
                if ($database === null) throw new RuntimeException("Falta la base destino en $file.");
                $databases[] = $database;
                $batches[] = [$database,$batch,$file];
            }
        }
    }

    $dsn = static fn(string $database): string => 'sqlsrv:Server=' . $server . ';Database=' . $database . ';Encrypt=1;TrustServerCertificate=0';
    $pdo = new PDO($dsn('master'),$user,$password,[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);
    $lock = $pdo->query("SET NOCOUNT ON; DECLARE @lock int;
        EXEC @lock = sys.sp_getapplock @Resource='RH_PORTAL_INSTALL', @LockMode='Exclusive', @LockOwner='Session', @LockTimeout=0;
        SELECT @lock");
    if ((int)$lock->fetchColumn() < 0 || is_file(__DIR__ . '/config.php')) throw new RuntimeException('Ya hay una instalación en curso o terminada.');
    $lock->closeCursor();
    $databases = array_unique($databases);
    foreach ($databases as $database) {
        $stmt = $pdo->prepare('SELECT DB_ID(?)');
        $stmt->execute([$database]);
        if ($stmt->fetchColumn() !== null) throw new RuntimeException("La base $database ya existe. La instalación requiere nombres libres.");
        $stmt->closeCursor();
    }
    foreach ($databases as $database) $pdo->exec("CREATE DATABASE [$database]");
    $pdo->beginTransaction();
    foreach ($batches as [$database,$batch,$file]) {
        $pdo->exec("USE [$database]");
        try { $pdo->exec($batch); } catch (PDOException $exception) {
            $pdo->rollBack();
            error_log('[Instalación RH SQL] ' . $exception->getMessage());
            throw new RuntimeException("Falló $file en $database. Revisa el registro de PHP. Las bases vacías pueden haber quedado creadas.", 0, $exception);
        }
    }
    $pdo->exec('USE [CHECADOR]');
    // The permission editor also supports columns for modules added in future migrations.
    foreach (array_keys(permission_catalog()) as $key) {
        $pdo->exec("IF COL_LENGTH('dbo.rh_user_permissions', '$key') IS NULL ALTER TABLE dbo.rh_user_permissions ADD [$key] bit NOT NULL DEFAULT(0)");
    }
    if (in_array('checador',$selected,true)) {
        $pdo->exec("UPDATE dbo.rh_sync_config SET auto_enabled=0,next_run_at=NULL,device_ip=N'127.0.0.1' WHERE id=1");
    }
    $pdo->prepare("INSERT INTO dbo.sys_user(username,user_pwd) VALUES (N'admin',?)")
        ->execute([password_hash($adminPassword,PASSWORD_BCRYPT)]);
    $pdo->commit();
    $config = ['dsn'=>$dsn('CHECADOR'),'dsn_admp24'=>$dsn('ADMP24'),'user'=>$user,'password'=>$password,
        'installed_permissions'=>$permissions];
    $handle = @fopen(__DIR__ . '/config.php', 'xb');
    if (!$handle) throw new RuntimeException('Las bases se crearon, pero no fue posible escribir config.php.');
    $content = "<?php\nreturn " . var_export($config,true) . ";\n";
    $written = fwrite($handle,$content);
    fclose($handle);
    if ($written !== strlen($content)) throw new RuntimeException('No se terminó de escribir config.php.');
}

?>
<!doctype html>
<html lang="es"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">
<title>Instalación · Transportes Valadez</title><link rel="stylesheet" href="assets/app.css"></head>
<body><main style="max-width:790px;margin:auto">
<h1>Instalar Transportes Valadez</h1>
<p class="hint">Paso <?=h($step)?> de 3</p>
<?php if ($error): ?><p class="error" role="alert"><?=h($error)?></p><?php endif; ?>
<section class="card">
<form method="post">
<input type="hidden" name="csrf" value="<?=h(csrf_token())?>">
<?php if ($step === 1): ?>
<h2>Instancia SQL Server</h2>
<p><label>Instancia <input name="server" value="<?=h($server)?>" placeholder="SERVIDOR\SQLEXPRESS" required></label></p>
<p><label>Clave de instalación <input name="setup_key" type="password" required></label></p>
<button name="action" value="instance">Continuar</button>
<?php elseif ($step === 2): ?>
<h2>Módulos</h2><p>Instancia <?=h($server)?></p>
<fieldset><legend>Elige qué módulos instalar</legend>
<?php foreach ($modules as $key => [$title]): ?>
<p><label><input style="min-height:0" type="checkbox" name="modules[]" value="<?=h($key)?>" <?=in_array($key,$selected,true) ? 'checked' : ''?>> <?=h($title)?></label></p>
<?php endforeach; ?>
</fieldset><p><button name="action" value="restart" formnovalidate>Cambiar instancia</button> <button name="action" value="modules">Revisar instalación</button></p>
<?php else: ?>
<h2>Confirmar instalación</h2>
<p>Instancia <strong><?=h($server)?></strong></p>
<p>Bases nuevas <strong><?=h(implode(', ',$databases))?></strong></p>
<p>Módulos <?=h(implode(', ',array_map(static fn($key) => $modules[$key][0],$selected)) ?: 'Solo plataforma')?></p>
<p><label>Usuario de SQL Server <input name="sql_user" autocomplete="off" required></label></p>
<p><label>Contraseña de SQL Server <input name="sql_password" type="password" required></label></p>
<p><label>Contraseña inicial de admin <input name="admin_password" type="password" minlength="12" maxlength="72" autocomplete="new-password" required></label></p>
<p><label>Repite la contraseña de admin <input name="admin_confirm" type="password" minlength="12" maxlength="72" autocomplete="new-password" required></label></p>
<p><label><input style="min-height:0" type="checkbox" name="confirm" value="1" required> Crear bases nuevas con tablas vacías en esta instancia.</label></p>
<button name="action" value="back" formnovalidate>Volver a módulos</button> <button name="action" value="install">Instalar portal</button>
<?php endif; ?>
</form></section></main></body></html>
