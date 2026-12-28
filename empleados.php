<?php
declare(strict_types=1);
require_once __DIR__ . '/auth.php';
require_once __DIR__ . '/module_tabs.php';
require_once __DIR__ . '/branding.php';
require_permission('employee_view');

$canManageEmployees = has_permission('employee_create');
$canShareEmployeeCodes = is_admin_user();
$pdo = db();
$branding = branding_settings($pdo);
$error = '';
$notice = '';
$whatsappDraft = null;
$whatsappTemplate = <<<'MESSAGE'
TE MANDO TU USUARIO DEL CHECADOR
EMPLEADO: {nombre}
NÚMERO DE NÓMINA: {emp_pin}
CÓDIGO: {emp_code}

TE EXPLICO EL PROCESO:

1. INTRODUCES TU NUMERO DE NOMINA (4 DIGITOS) PRESIONAS OK.
2. SEGUIDO A ESTO INTRODUCES TU CODIGO (4 DIGITOS) Y PRESIONAS OK.

ESTO APLICARA A PARTIR DE EL DIA DE HOY DE FAVOR CUALQUIER DUDA TE DIRIJES CONMIGO
MESSAGE;
$whatsappSettingsReady = false;
if ($canShareEmployeeCodes) {
    try {
        $settings = $pdo->query('SELECT message_template FROM dbo.rh_employee_whatsapp WHERE id = 1')->fetch(PDO::FETCH_ASSOC);
        if ($settings) {
            $whatsappSettingsReady = true;
            $whatsappTemplate = $settings['message_template'] ?? $whatsappTemplate;
        }
    } catch (PDOException $exception) {
        // The default message stays available before the settings migration.
    }
}
$created = $_SESSION['employee_created'] ?? null;
unset($_SESSION['employee_created']);

function employee_department_options(array $departments): void
{
    foreach ($departments as $id => $name) {
        echo '<option value="' . h($id) . '">' . h($name) . '</option>';
    }
}

$departments = [];
$departmentsReady = false;
if ($canManageEmployees) {
    try {
        $departments = $pdo->query('SELECT id, dept_name FROM dbo.hr_department ORDER BY dept_name, id')->fetchAll(PDO::FETCH_KEY_PAIR);
        $departmentsReady = true;
    } catch (PDOException $exception) {
        $error = 'No se pudo consultar el catálogo de departamentos.';
    }
}

/**
 * Genera y descarga un archivo Excel XML (.xls) compatible con Excel/Calc/Sheets
 * sin requerir la extensión ZipArchive ni librerías externas.
 */
function export_employees_excel_xml(array $rows, string $filename): void
{
    $escapeXml = static fn(string $val): string => htmlspecialchars($val, ENT_XML1 | ENT_QUOTES, 'UTF-8');

    $headers = ['ID', 'Nómina / emp_pin', 'Código / emp_code', 'Nombre', 'Apellido', 'Nombre completo', 'Estado'];
    $colWidths = [60, 120, 120, 150, 150, 220, 95];

    $xml = '<?xml version="1.0" encoding="UTF-8"?>' . "\n";
    $xml .= '<?mso-application progid="Excel.Sheet"?>' . "\n";
    $xml .= '<Workbook xmlns="urn:schemas-microsoft-com:office:spreadsheet"'
        . ' xmlns:o="urn:schemas-microsoft-com:office:office"'
        . ' xmlns:x="urn:schemas-microsoft-com:office:excel"'
        . ' xmlns:ss="urn:schemas-microsoft-com:office:spreadsheet"'
        . ' xmlns:html="http://www.w3.org/TR/REC-html40">' . "\n";

    $xml .= '<Styles>' . "\n";
    $xml .= '<Style ss:ID="Default" ss:Name="Normal"><Alignment ss:Vertical="Center"/><Font ss:FontName="Calibri" ss:Size="11"/></Style>' . "\n";
    $xml .= '<Style ss:ID="Header"><Alignment ss:Vertical="Center"/><Font ss:FontName="Calibri" ss:Size="11" ss:Bold="1" ss:Color="#FFFFFF"/><Interior ss:Color="#173B67" ss:Pattern="Solid"/></Style>' . "\n";
    $xml .= '</Styles>' . "\n";

    $xml .= '<Worksheet ss:Name="Empleados CHECADOR">' . "\n";
    $xml .= '<Table>' . "\n";

    foreach ($colWidths as $width) {
        $xml .= '<Column ss:AutoFitWidth="0" ss:Width="' . (int)$width . '"/>' . "\n";
    }

    // Fila de encabezados
    $xml .= '<Row ss:StyleID="Header">' . "\n";
    foreach ($headers as $headerText) {
        $xml .= '<Cell><Data ss:Type="String">' . $escapeXml($headerText) . '</Data></Cell>';
    }
    $xml .= "\n" . '</Row>' . "\n";

    // Filas de datos
    foreach ($rows as $emp) {
        $isActive = (int)$emp['emp_active'] === 1;
        $fullName = trim($emp['emp_firstname'] . ' ' . $emp['emp_lastname']);

        $cells = [
            ['type' => 'Number', 'val' => (string)(int)$emp['id']],
            ['type' => 'Number', 'val' => (string)(int)$emp['emp_pin']],
            ['type' => 'String', 'val' => (string)$emp['emp_code']],
            ['type' => 'String', 'val' => (string)$emp['emp_firstname']],
            ['type' => 'String', 'val' => (string)$emp['emp_lastname']],
            ['type' => 'String', 'val' => $fullName],
            ['type' => 'String', 'val' => $isActive ? 'Activo' : 'Inactivo'],
        ];

        $xml .= '<Row>' . "\n";
        foreach ($cells as $cell) {
            $xml .= '<Cell><Data ss:Type="' . $cell['type'] . '">' . $escapeXml($cell['val']) . '</Data></Cell>';
        }
        $xml .= "\n" . '</Row>' . "\n";
    }

    $xml .= '</Table>' . "\n";
    $xml .= '</Worksheet>' . "\n";
    $xml .= '</Workbook>' . "\n";

    if (ob_get_level() > 0) {
        ob_end_clean();
    }

    header('Content-Type: application/vnd.ms-excel; charset=UTF-8');
    header('Content-Disposition: attachment; filename="' . $filename . '"');
    header('Content-Length: ' . strlen($xml));
    header('Cache-Control: max-age=0');

    echo $xml;
    exit;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!$canManageEmployees) {
        http_response_code(403);
        exit('No tienes permiso para administrar empleados.');
    }
    if (!hash_equals(csrf_token(), (string)($_POST['csrf'] ?? ''))) {
        $error = 'La solicitud venció. Recarga la página.';
    } else {
        $action = (string)($_POST['action'] ?? '');
        try {
            if ($action === 'delete_employee') {
                require_admin();
                $id = filter_var($_POST['employee_id'] ?? null, FILTER_VALIDATE_INT);
                $pin = trim((string)($_POST['confirm_pin'] ?? ''));
                if (!$id || $id < 1 || $pin === '') throw new InvalidArgumentException('Confirma el número de empleado.');
                if (!$pdo->query("SELECT OBJECT_ID('dbo.rh_deleted_pin','U')")->fetchColumn()) {
                    throw new InvalidArgumentException('Antes de eliminar, aplica sql/employee_delete.sql en CHECADOR.');
                }
                $pdo->beginTransaction();
                $lookup = $pdo->prepare('SELECT emp_pin FROM dbo.hr_employee WITH (UPDLOCK,HOLDLOCK) WHERE id=?');
                $lookup->execute([$id]);
                if (trim((string)$lookup->fetchColumn()) !== $pin) {
                    throw new InvalidArgumentException('El número no coincide o el registro ya no existe.');
                }
                foreach (['att_punches'=>'emp_id','att_day_details'=>'employee_id','rh_employee_schedule'=>'employee_id'] as $table=>$column) {
                    if ($table==='rh_employee_schedule' && !$pdo->query("SELECT OBJECT_ID('dbo.rh_employee_schedule','U')")->fetchColumn()) continue;
                    $check=$pdo->prepare("SELECT TOP 1 1 FROM dbo.$table WITH (UPDLOCK,HOLDLOCK) WHERE $column=?");
                    $check->execute([$id]);
                    if ($check->fetchColumn()) {
                        throw new InvalidArgumentException('Este empleado tiene checadas u horarios vinculados. Puedes marcarlo como inactivo para conservar el historial.');
                    }
                }
                if ($pdo->query("SELECT OBJECT_ID('dbo.rh_mobile','U')")->fetchColumn()) {
                    $pdo->prepare('DELETE FROM dbo.rh_mobile WHERE emp=?')->execute([$id]);
                }
                $reserved=ctype_digit($pin) ? (ltrim($pin,'0') ?: '0') : $pin;
                $pdo->prepare('INSERT dbo.rh_deleted_pin(pin) VALUES(?)')->execute([$reserved]);
                $pdo->prepare('DELETE FROM dbo.hr_employee WHERE id=? AND emp_pin=?')->execute([$id,$pin]);
                $lookup->execute([$id]);
                if ($lookup->fetchColumn()!==false) throw new InvalidArgumentException('El registro sigue vinculado. Se canceló la eliminación.');
                audit_event('EMPLOYEE_DELETED', "Eliminado del checador ID $id, nómina $pin. Reimportación bloqueada.", (int)$_SESSION['app_user_id']);
                $pdo->commit();
                $_SESSION['deleted_employee_pin']=$pin;
                header('Location: empleados.php',true,303);
                exit;
            }
            if ($action === 'save_whatsapp_template') {
                require_admin();
                $template = $whatsappDraft = trim(str_replace(["\r\n", "\r"], "\n", (string)($_POST['message_template'] ?? '')));
                if (!$whatsappSettingsReady) {
                    throw new InvalidArgumentException('La configuración de WhatsApp requiere aplicar sql/employee_whatsapp.sql.');
                }
                if (!preg_match('/\A.{1,1000}\z/us', $template)) {
                    throw new InvalidArgumentException('El mensaje debe tener entre 1 y 1000 caracteres.');
                }
                foreach (['{nombre}', '{emp_pin}', '{emp_code}'] as $field) {
                    if (!str_contains($template, $field)) {
                        throw new InvalidArgumentException('Incluye {nombre}, {emp_pin} y {emp_code} en el mensaje.');
                    }
                }
                $update = $pdo->prepare('UPDATE dbo.rh_employee_whatsapp SET message_template = ? WHERE id = 1');
                $update->execute([$template]);
                header('Location: empleados.php?mensaje_whatsapp=1#whatsapp-template-editor', true, 303);
                exit;
            }

            $departmentId = null;
            if ($action === 'row_department' || (in_array($action, ['create', 'edit'], true) && ($_POST['emp_dept'] ?? '') !== '')) {
                $departmentId = filter_var($_POST['emp_dept'] ?? null, FILTER_VALIDATE_INT);
                if ($departmentId === false || !array_key_exists($departmentId, $departments)) {
                    throw new InvalidArgumentException('Selecciona un departamento del catálogo.');
                }
            }

            if ($action === 'row_department') {
                $employeeId = filter_var($_POST['employee_id'] ?? null, FILTER_VALIDATE_INT);
                if ($employeeId === false || $employeeId < 1) {
                    throw new InvalidArgumentException('Selecciona un empleado válido.');
                }
                $update = $pdo->prepare('UPDATE e SET emp_dept = ? FROM dbo.hr_employee e WHERE e.id = ? AND NOT EXISTS (SELECT 1 FROM dbo.hr_department d WHERE d.id = e.emp_dept)');
                $update->execute([$departmentId, $employeeId]);
                if ($update->rowCount() === 0) {
                    throw new InvalidArgumentException('El empleado ya tiene departamento o no se encontró.');
                }
                audit_event('EMPLOYEE_DEPARTMENT_ASSIGNED', 'Se asignó ' . $departments[$departmentId] . ' al empleado ID ' . $employeeId . '.', (int)$_SESSION['app_user_id']);
                header('Location: empleados.php?departamento=asignado', true, 303);
                exit;
            }

            if ($action === 'edit') {
                $id = filter_var($_POST['employee_id'] ?? null, FILTER_VALIDATE_INT);
                $first = trim((string)($_POST['emp_firstname'] ?? ''));
                $last = trim((string)($_POST['emp_lastname'] ?? ''));
                $code = trim((string)($_POST['emp_code'] ?? ''));
                $status = filter_var($_POST['emp_active'] ?? null, FILTER_VALIDATE_INT);
                if ($id === false || $id < 1 || !in_array($status, [0, 1], true)) {
                    throw new InvalidArgumentException('Selecciona un empleado y un estatus válido.');
                }
                if (!preg_match('/\A.{1,128}\z/us', $first) || !preg_match('/\A.{0,128}\z/us', $last)) {
                    throw new InvalidArgumentException('Escribe un nombre y un apellido de hasta 128 caracteres cada uno. El apellido es opcional.');
                }

                $pdo->beginTransaction();
                $lookup = $pdo->prepare('SELECT emp_pin, emp_code, emp_dept FROM dbo.hr_employee WITH (UPDLOCK, HOLDLOCK) WHERE id = ?');
                $lookup->execute([$id]);
                $employee = $lookup->fetch(PDO::FETCH_ASSOC);
                if (!$employee) throw new InvalidArgumentException('No se encontró el empleado.');

                $existingCode = $employee['emp_code'];
                if ($code === trim((string)$existingCode)) {
                    $code = $existingCode;
                } elseif (!preg_match('/\A[1-9][0-9]{3}\z/', $code)) {
                    throw new InvalidArgumentException('El nuevo NIP debe tener cuatro dígitos y empezar del 1 al 9.');
                } elseif ((int)$code === (int)$employee['emp_pin']) {
                    throw new InvalidArgumentException('El NIP debe ser distinto del número de nómina.');
                }
                $department = array_key_exists('emp_dept', $_POST) ? $departmentId : $employee['emp_dept'];
                $update = $pdo->prepare('UPDATE dbo.hr_employee SET emp_firstname = ?, emp_lastname = ?, emp_code = ?, emp_dept = ?, emp_active = ? WHERE id = ?');
                $update->execute([$first, $last, $code, $department, $status, $id]);
                audit_event('EMPLOYEE_UPDATED', 'Se modificaron los datos del empleado con número de nómina ' . $employee['emp_pin'] . '.', (int)$_SESSION['app_user_id']);
                $pdo->commit();
                header('Location: empleados.php?empleado_editado=1', true, 303);
                exit;
            }

            if ($action === 'row_status') {
                $employeeId = (int)($_POST['employee_id'] ?? 0);
                $status = filter_var($_POST['emp_active'] ?? null, FILTER_VALIDATE_INT);
                if ($employeeId < 1 || !in_array($status, [0, 1], true)) throw new InvalidArgumentException('Selecciona un empleado y un estatus válido.');
                $lookup = $pdo->prepare('SELECT emp_pin, emp_active FROM dbo.hr_employee WHERE id = ?');
                $lookup->execute([$employeeId]);
                $employee = $lookup->fetch(PDO::FETCH_ASSOC);
                if (!$employee) throw new InvalidArgumentException('No se encontró el empleado.');
                $update = $pdo->prepare('UPDATE dbo.hr_employee SET emp_active = ? WHERE id = ?');
                $update->execute([$status, $employeeId]);
                audit_event('EMPLOYEE_STATUS_CHANGED', 'Se cambió el estatus del empleado nómina ' . $employee['emp_pin'] . ' a ' . ($status === 1 ? 'activo' : 'inactivo') . '.', (int)$_SESSION['app_user_id']);
                header('Location: empleados.php?estado=actualizado', true, 303);
                exit;
            }

            if ($action === 'bulk_status') {
                $ids = $_POST['employee_ids'] ?? [];
                $ids = is_array($ids) ? array_values(array_unique(array_filter(array_map('intval', $ids), static fn(int $id): bool => $id > 0))) : [];
                $status = filter_var($_POST['bulk_status'] ?? null, FILTER_VALIDATE_INT);
                if (!$ids || count($ids) > 500 || !in_array($status, [0, 1], true)) throw new InvalidArgumentException('Selecciona de 1 a 500 empleados y el estatus que quieres asignar.');
                $marks = implode(',', array_fill(0, count($ids), '?'));
                $count = $pdo->prepare("SELECT COUNT(*) FROM dbo.hr_employee WHERE id IN ($marks)");
                $count->execute($ids);
                $updatedCount = (int)$count->fetchColumn();
                if ($updatedCount < 1) throw new InvalidArgumentException('No se encontraron empleados en la selección.');
                $stmt = $pdo->prepare("UPDATE dbo.hr_employee SET emp_active = ? WHERE id IN ($marks)");
                $stmt->execute([$status, ...$ids]);
                audit_event('EMPLOYEE_BULK_STATUS_CHANGED', 'Se cambió el estatus a ' . ($status === 1 ? 'activo' : 'inactivo') . ' en ' . $updatedCount . ' empleados.', (int)$_SESSION['app_user_id']);
                header('Location: empleados.php?actualizados=' . $updatedCount, true, 303);
                exit;
            }

            if ($action === 'create') {
                $pinText = trim((string)($_POST['emp_pin'] ?? ''));
                $first = trim((string)($_POST['emp_firstname'] ?? ''));
                $last = trim((string)($_POST['emp_lastname'] ?? ''));
                $firstLength = function_exists('mb_strlen') ? mb_strlen($first, 'UTF-8') : strlen($first);
                $lastLength = function_exists('mb_strlen') ? mb_strlen($last, 'UTF-8') : strlen($last);
                if (!ctype_digit($pinText) || (int)$pinText < 1 || (int)$pinText > 2147483647 || $first === '' || $last === '' || $firstLength > 128 || $lastLength > 128) {
                    throw new InvalidArgumentException('Escribe un número de nómina válido y nombre y apellido de hasta 128 caracteres.');
                }

                $pdo->beginTransaction();
                $exists = $pdo->prepare('SELECT COUNT(*) FROM dbo.hr_employee WITH (UPDLOCK, HOLDLOCK) WHERE emp_pin = ?');
                $exists->execute([(int)$pinText]);
                if ((int)$exists->fetchColumn() > 0) throw new InvalidArgumentException('Ese número de nómina ya está registrado en CHECADOR.');
                if ($pdo->query("SELECT OBJECT_ID('dbo.rh_deleted_pin','U')")->fetchColumn()) {
                    $blocked=$pdo->prepare('SELECT 1 FROM dbo.rh_deleted_pin WHERE pin=?');
                    $blocked->execute([(string)(int)$pinText]);
                    if ($blocked->fetchColumn()) throw new InvalidArgumentException('Número eliminado y reservado para evitar asociar checadas antiguas del reloj. Usa otro número.');
                }
                $identity = (int)$pdo->query("SELECT COLUMNPROPERTY(OBJECT_ID('dbo.hr_employee'), 'id', 'IsIdentity')")->fetchColumn() === 1;
                $employeeCode = (string)random_int(1000, 9999);
                $fields = ['emp_pin', 'emp_code', 'emp_firstname', 'emp_lastname', 'emp_active'];
                $values = [(int)$pinText, $employeeCode, $first, $last, 1];
                if ($departmentId !== null) {
                    $fields[] = 'emp_dept';
                    $values[] = $departmentId;
                }
                if (!$identity) {
                    $nextId = (int)$pdo->query('SELECT COALESCE(MAX(id), 0) + 1 FROM dbo.hr_employee WITH (UPDLOCK, HOLDLOCK)')->fetchColumn();
                    array_unshift($fields, 'id');
                    array_unshift($values, $nextId);
                }
                $columns = implode(', ', array_map(static fn($field) => '[' . $field . ']', $fields));
                $placeholders = implode(', ', array_fill(0, count($fields), '?'));
                $insert = $pdo->prepare("INSERT INTO dbo.hr_employee ($columns) VALUES ($placeholders)");
                $insert->execute($values);
                audit_event('EMPLOYEE_CREATED', 'Se dio de alta empleado con número de nómina ' . $pinText . ' (' . $first . ' ' . $last . ').', (int)$_SESSION['app_user_id']);
                $pdo->commit();
                $_SESSION['employee_created'] = ['pin' => $pinText, 'code' => $employeeCode, 'name' => $first . ' ' . $last];
                header('Location: empleados.php', true, 303);
                exit;
            }

            throw new InvalidArgumentException('Acción no válida.');
        } catch (Throwable $exception) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            if ($action==='delete_employee' && !($exception instanceof InvalidArgumentException)) {
                error_log('[Eliminar empleado] SQLSTATE '.$exception->getCode());
                $exception=new InvalidArgumentException('No se pudo eliminar el empleado. Revisa las dependencias y permisos de CHECADOR.');
            }
            $error = $exception instanceof InvalidArgumentException
                ? $exception->getMessage()
                : 'No se pudo guardar el cambio. Detalle SQL: ' . $exception->getMessage();
        }
    }
}

if (isset($_GET['estado'])) $notice = 'Estatus del empleado actualizado.';
if (isset($_SESSION['deleted_employee_pin'])) {
    $notice='Empleado '.$_SESSION['deleted_employee_pin'].' eliminado del checador. Su número quedó excluido de la importación del F19.';
    unset($_SESSION['deleted_employee_pin']);
}
if (isset($_GET['departamento'])) $notice = 'Departamento asignado.';
if ($canManageEmployees && isset($_GET['empleado_editado'])) $notice = 'Empleado actualizado en el portal.';
if (isset($_GET['actualizados'])) $notice = (int)$_GET['actualizados'] . ' empleados actualizados.';
if ($canShareEmployeeCodes && isset($_GET['mensaje_whatsapp'])) $notice = 'Mensaje de WhatsApp guardado.';

try {
    $employees = $pdo->query('SELECT e.id, e.emp_pin, e.emp_code, e.emp_firstname, e.emp_lastname, e.emp_active, d.id AS department_id, d.dept_name FROM dbo.hr_employee e LEFT JOIN dbo.hr_department d ON d.id = e.emp_dept ORDER BY e.emp_firstname, e.emp_lastname')->fetchAll(PDO::FETCH_ASSOC);
} catch (Throwable $exception) {
    $employees = [];
    $error = $error ?: 'No se pudo consultar hr_employee.';
}

// Exportación a Excel XML (.xls) sin ZipArchive (respeta filtros activos)
if (in_array((string)($_GET['export'] ?? ''), ['xls', 'xlsx'], true)) {
    try {
        $statusParam = (string)($_GET['status'] ?? 'all');
        $searchParam = trim((string)($_GET['q'] ?? ''));

        $normalize = static function (string $text): string {
            $text = function_exists('mb_strtolower') ? mb_strtolower($text, 'UTF-8') : strtolower($text);
            if (class_exists('Normalizer')) {
                $text = Normalizer::normalize($text, Normalizer::FORM_D);
                $text = preg_replace('/\p{Mn}/u', '', $text) ?? $text;
            }
            return $text;
        };

        $normQuery = $normalize($searchParam);

        $filteredEmployees = array_values(array_filter($employees, static function (array $emp) use ($statusParam, $normQuery, $normalize): bool {
            $activeStr = ((int)$emp['emp_active'] === 1) ? '1' : '0';
            if ($statusParam !== 'all' && $activeStr !== $statusParam) {
                return false;
            }
            if ($normQuery !== '') {
                $haystack = $normalize($emp['emp_pin'] . ' ' . $emp['emp_code'] . ' ' . trim($emp['emp_firstname'] . ' ' . $emp['emp_lastname']));
                if (!str_contains($haystack, $normQuery)) {
                    return false;
                }
            }
            return true;
        }));

        audit_event('EMPLOYEE_EXPORTED', 'Se exportaron ' . count($filteredEmployees) . ' empleados de CHECADOR a XLS.', (int)$_SESSION['app_user_id']);
        export_employees_excel_xml($filteredEmployees, 'empleados_checador_' . date('Y-m-d') . '.xls');
    } catch (Throwable $exception) {
        $error = 'No se pudo exportar: ' . $exception->getMessage();
    }
}

$totalEmployees = count($employees);
$activeEmployees = count(array_filter($employees, static fn(array $employee): bool => (int)$employee['emp_active'] === 1));
$inactiveEmployees = $totalEmployees - $activeEmployees;
?>
<!doctype html>
<html lang="es"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>Empleados · Checador</title>
<style>body{font:15px system-ui;background:#f3f5f8;color:#17202a;margin:0}main{width:auto;max-width:none;box-sizing:border-box;margin:24px 0;padding:0 24px}.card{background:#fff;border:1px solid #dce2e9;border-radius:12px;padding:20px;margin:18px 0}form{display:flex;gap:12px;align-items:end;flex-wrap:wrap}label{display:grid;gap:6px}input,select,button,a{font:inherit;padding:9px 12px;border:1px solid #bcc7d3;border-radius:7px}button,a{background:#173b67;color:#fff;text-decoration:none;border:0;cursor:pointer}.btn-export{background:#1e6b3b}.error{color:#a32323}.ok{color:#277341}.hint{font-size:13px;color:#637083}.credential{font-size:20px;font-weight:700;letter-spacing:2px}.scroll{overflow:auto}table{width:100%;border-collapse:collapse}th,td{text-align:left;padding:9px;border-bottom:1px solid #e5e9ee;vertical-align:middle}th{white-space:nowrap;background:#edf2f7}.toolbar{display:flex;gap:12px;align-items:end;flex-wrap:wrap}.toolbar label{flex:1;min-width:220px}.toolbar input{width:100%;box-sizing:border-box}.toolbar select{min-width:170px}.stats{display:flex;gap:22px;flex-wrap:wrap}.stats b{font-size:19px}.row-status{display:flex;gap:7px;align-items:center}.row-status select{min-width:120px}.employee-row.inactive{background:#fafafa;color:#697586}.select-cell{width:36px}.select-cell input{min-height:auto}.bulk-form{display:flex;gap:10px;align-items:end;flex-wrap:wrap}.bulk-form label{min-width:200px}.badge{display:inline-block;padding:4px 9px;border-radius:20px;font-size:12px;font-weight:700}.badge-active{background:#e5f5ec;color:#197444}.badge-inactive{background:#f0f1f3;color:#616b78}.empty-state{padding:18px;text-align:center;color:#637083}</style>
<link rel="stylesheet" href="assets/app.css"><link rel="icon" href="favicon.php?v=<?=time()?>" sizes="any">
<style>
.portal-page .employee-table th:has(.employee-sort) { padding: 0; }
.portal-page .employee-table th button.employee-sort {
    display: block;
    width: 100%;
    min-height: 0;
    padding: 9px;
    border-radius: 0;
    background: transparent;
    box-shadow: none;
    color: inherit;
    font: inherit;
    text-align: left;
    transform: none;
}
.portal-page .employee-table th button.employee-sort:hover { background: #dce6f3; }
.employee-sort span { margin-inline-start: 4px; }
.portal-page .employee-whatsapp-dialog { width: min(480px, calc(100% - 24px)); box-sizing: border-box; }
#whatsapp-template-editor form { display: grid; }
#whatsapp-template-editor textarea { width: 100%; box-sizing: border-box; }
#whatsapp-template-editor button { justify-self: start; }
</style></head>
<body class="portal-page" style="--brand:<?=h($branding['accent_color'])?>;--brand-dark:<?=h($branding['dark_color'])?>"><main>
<div class="brandbar"><img src="logo.php" alt="<?=h($branding['brand_name'])?>"><div class="brand-caption"><strong><?=h($branding['brand_name'])?></strong><?=h($_SESSION['app_username'] ?? '')?></div></div><?php render_module_tabs('checador'); ?>
<h1>Empleados del checador</h1><p><a href="index.php">Volver al reporte</a><?php if (has_permission('schedule_view')): ?> · <a href="horarios.php">Asignar horarios</a><?php endif; ?></p>
<?php if ($error): ?><p class="error"><?=h($error)?></p><?php endif; ?><?php if ($notice): ?><p class="ok"><?=h($notice)?></p><?php endif; ?>
<?php if ($created): ?><section class="card"><p class="ok">Empleado creado en CHECADOR. Para mandarlo al F19, pulsa “Sincronizar ahora” en el reporte.</p><p><?=h($created['name'])?> · Número de nómina / emp_pin: <?=h($created['pin'])?></p><p>Código aleatorio / emp_code: <span class="credential"><?=h($created['code'])?></span></p><p class="hint">emp_pin identifica al usuario en el F19; emp_code es el código interno aleatorio de 4 dígitos.</p></section><?php endif; ?>
<?php if ($canManageEmployees): ?><section class="card"><h2>Agregar empleado</h2><form method="post"><input type="hidden" name="csrf" value="<?=h(csrf_token())?>"><input type="hidden" name="action" value="create"><label>Número de nómina (emp_pin)<input type="number" name="emp_pin" min="1" max="2147483647" required></label><label>Nombre<input name="emp_firstname" maxlength="128" required></label><label>Apellido<input name="emp_lastname" maxlength="128" required></label><label>Departamento<select name="emp_dept"><option value="">Sin departamento</option><?php employee_department_options($departments); ?></select></label><button>Crear empleado</button></form><p class="hint">emp_pin se usa como PIN/ID del F19; emp_code se genera aleatoriamente con 4 dígitos. emp_pwd no se usa en esta alta.</p></section><?php endif; ?>
<section class="card stats"><div><b id="total-count"><?=$totalEmployees?></b><br>personal</div><div><b id="active-count"><?=$activeEmployees?></b><br>activos</div><div><b id="inactive-count"><?=$inactiveEmployees?></b><br>inactivos</div><div><b id="shown-count"><?=$totalEmployees?></b><br>mostrados</div></section>
<section class="card"><div class="toolbar"><label>Buscar por nómina, código o nombre<input id="employee-search" type="search" placeholder="Escribe para filtrar…" autocomplete="off"></label><label>Mostrar<select id="status-filter"><option value="all">Todos los estatus</option><option value="1" selected>Solo activos</option><option value="0">Solo inactivos</option></select></label><button type="button" id="clear-filters">Limpiar filtros</button><button type="button" id="export-xls" class="btn-export">Exportar a Excel (.xls)</button></div></section>
<?php if ($canManageEmployees): ?><section class="card"><form id="bulk-form" class="bulk-form" method="post" onsubmit="return confirmBulkStatus(this)"><input type="hidden" name="csrf" value="<?=h(csrf_token())?>"><input type="hidden" name="action" value="bulk_status"><label>Cambiar estatus de seleccionados<select name="bulk_status" required><option value="">Elige estatus</option><option value="1">Activo</option><option value="0">Inactivo</option></select></label><button>Aplicar a seleccionados</button><button type="button" id="select-visible">Seleccionar visibles</button><button type="button" id="clear-selection">Quitar selección</button><span class="hint" id="selection-count">0 seleccionados</span></form></section><?php endif; ?>
<?php if ($canShareEmployeeCodes): ?>
<details class="card" id="whatsapp-template-editor"<?= $whatsappDraft !== null || isset($_GET['mensaje_whatsapp']) ? ' open' : '' ?>>
    <summary>Editar mensaje general de WhatsApp</summary>
    <?php if (!$whatsappSettingsReady): ?>
    <p class="hint">Aplica <code>sql/employee_whatsapp.sql</code> para habilitar el guardado.</p>
    <?php endif; ?>
    <form method="post" action="empleados.php#whatsapp-template-editor">
        <input type="hidden" name="csrf" value="<?=h(csrf_token())?>">
        <input type="hidden" name="action" value="save_whatsapp_template">
        <label>Mensaje para todos los empleados
            <textarea name="message_template" rows="11" maxlength="1000" required aria-describedby="whatsapp-template-hint"><?=h($whatsappDraft ?? $whatsappTemplate)?></textarea>
        </label>
        <p class="hint" id="whatsapp-template-hint">Incluye <code>{nombre}</code>, <code>{emp_pin}</code> y <code>{emp_code}</code> donde quieras insertar los datos del empleado.</p>
        <button type="submit"<?= $whatsappSettingsReady ? '' : ' disabled' ?>>Guardar mensaje</button>
    </form>
</details>
<?php endif; ?>
<section class="card scroll"><h2>Personal de CHECADOR</h2>
<table class="employee-table"><thead><tr>
<?php if ($canManageEmployees): ?><th scope="col" class="select-cell"><button type="button" class="employee-sort" aria-label="Ordenar por selección">Sel.<span aria-hidden="true">↕</span></button></th><?php endif; ?>
<?php foreach (['Nómina / emp_pin', 'Código / emp_code', 'Nombre', 'Departamento', 'Estado'] as $heading): ?>
<th scope="col"><button type="button" class="employee-sort"><?=h($heading)?><span aria-hidden="true">↕</span></button></th>
<?php endforeach; ?>
<?php if ($canManageEmployees): ?><th scope="col">Acción</th><?php endif; ?>
</tr></thead><tbody id="employee-list">
<?php foreach ($employees as $employee): $active = (int)$employee['emp_active'] === 1; $employeeName = trim($employee['emp_firstname'] . ' ' . $employee['emp_lastname']); ?>
<tr class="employee-row<?=$active ? '' : ' inactive'?>" data-status="<?=$active ? '1' : '0'?>" data-search="<?=h($employee['emp_pin'] . ' ' . $employee['emp_code'] . ' ' . $employeeName)?>">
<?php if ($canManageEmployees): ?><td class="select-cell"><input class="employee-select" type="checkbox" name="employee_ids[]" value="<?=h($employee['id'])?>" form="bulk-form" aria-label="Seleccionar <?=h($employeeName)?>"></td><?php endif; ?>
<td><?=h($employee['emp_pin'])?></td><td><?=h($employee['emp_code'])?></td><td><?=h($employeeName)?></td><td data-sort-value="<?=h($employee['department_id'] !== null ? $employee['dept_name'] : 'Sin departamento')?>">
<?php if ($employee['department_id'] !== null): ?>
    <?=h($employee['dept_name'])?>
<?php elseif ($canManageEmployees && $departments): ?>
    <form class="row-status" method="post">
        <input type="hidden" name="csrf" value="<?=h(csrf_token())?>">
        <input type="hidden" name="action" value="row_department">
        <input type="hidden" name="employee_id" value="<?=h($employee['id'])?>">
        <select name="emp_dept" required aria-label="Departamento de <?=h($employeeName)?>">
            <option value="">Sin departamento</option>
            <?php employee_department_options($departments); ?>
        </select>
        <button>Asignar</button>
    </form>
<?php else: ?>
    Sin departamento
<?php endif; ?>
</td><td><span class="badge <?=$active ? 'badge-active' : 'badge-inactive'?>"><?=$active ? 'Activo' : 'Inactivo'?></span></td>
<?php if ($canManageEmployees): ?><td><form class="row-status" method="post" onsubmit="return confirm('¿Guardar el nuevo estatus de este empleado?')"><input type="hidden" name="csrf" value="<?=h(csrf_token())?>"><input type="hidden" name="action" value="row_status"><input type="hidden" name="employee_id" value="<?=h($employee['id'])?>"><select name="emp_active" aria-label="Estatus de <?=h($employeeName)?>"><option value="1" <?=$active ? 'selected' : ''?>>Activo</option><option value="0" <?=!$active ? 'selected' : ''?>>Inactivo</option></select><button>Guardar</button>
<button type="button" class="employee-edit" aria-label="Editar a <?=h($employeeName)?>"
        data-id="<?=h($employee['id'])?>" data-pin="<?=h($employee['emp_pin'])?>" data-code="<?=h($employee['emp_code'] ?? '')?>"
        data-first="<?=h($employee['emp_firstname'])?>" data-last="<?=h($employee['emp_lastname'] ?? '')?>"
        data-department="<?=h($employee['department_id'] ?? '')?>" data-status="<?=$active ? '1' : '0'?>">Editar</button>
<?php if (is_admin_user()): ?>
<button type="button" class="employee-delete" style="background:#a32323" data-id="<?=h($employee['id'])?>" data-pin="<?=h($employee['emp_pin'])?>" data-name="<?=h($employeeName)?>">Eliminar</button>
<?php endif ?>
<?php if ($canShareEmployeeCodes): ?>
<button type="button" class="employee-whatsapp" aria-label="Compartir por WhatsApp con <?=h($employeeName)?>" data-employee-name="<?=h($employeeName)?>" data-pin="<?=h($employee['emp_pin'])?>" data-code="<?=h($employee['emp_code'])?>">WhatsApp</button>
<?php endif; ?>
</form></td><?php endif; ?></tr>
<?php endforeach; ?>
<tr id="no-results" hidden><td colspan="<?= $canManageEmployees ? 7 : 5 ?>" class="empty-state">No hay empleados que coincidan con la búsqueda.</td></tr>
</tbody></table></section>
<?php if ($canManageEmployees): ?>
<dialog class="card edit-dialog" id="employee-edit-dialog" aria-labelledby="employee-edit-title">
    <div class="edit-dialog-header">
        <h2 id="employee-edit-title">Editar empleado</h2>
        <form method="dialog"><button type="submit">Cerrar</button></form>
    </div>
    <form method="post" id="employee-edit-form">
        <input type="hidden" name="csrf" value="<?=h(csrf_token())?>">
        <input type="hidden" name="action" value="edit">
        <input type="hidden" name="employee_id">
        <label>Número de nómina<input name="current_pin" readonly></label>
        <label>Nombre<input name="emp_firstname" maxlength="128" required autofocus></label>
        <label>Apellido<input name="emp_lastname" maxlength="128"></label>
        <label>NIP<input name="emp_code" inputmode="numeric" aria-describedby="employee-edit-code-hint"></label>
        <label>Departamento<select name="emp_dept"<?= $departmentsReady ? '' : ' disabled' ?>>
            <option value="">Sin departamento</option>
            <?php employee_department_options($departments); ?>
        </select></label>
        <label>Estado<select name="emp_active"><option value="1">Activo</option><option value="0">Inactivo</option></select></label>
        <button type="submit">Guardar cambios</button>
    </form>
    <p class="hint" id="employee-edit-code-hint">Si cambias el NIP, escribe cuatro dígitos y empieza del 1 al 9.</p>
</dialog>
<?php endif; ?>
<?php if ($canShareEmployeeCodes): ?>
<dialog class="card edit-dialog employee-whatsapp-dialog" id="employee-whatsapp-dialog" aria-labelledby="employee-whatsapp-title" data-message="<?=h($whatsappTemplate)?>">
    <div class="edit-dialog-header">
        <h2 id="employee-whatsapp-title">Compartir por WhatsApp</h2>
        <form method="dialog"><button type="submit">Cerrar</button></form>
    </div>
    <p id="employee-whatsapp-name"></p>
    <form id="employee-whatsapp-form" method="dialog">
        <label>Número de WhatsApp
            <input id="employee-whatsapp-phone" type="tel" required autofocus aria-describedby="employee-whatsapp-hint">
        </label>
        <button type="submit">Abrir WhatsApp</button>
    </form>
    <p id="employee-whatsapp-hint" class="hint">Para México, captura 10 dígitos. Para otros países, incluye el signo + y el código de país.</p>
</dialog>
<?php endif; ?>
<?php if (is_admin_user()): ?>
<dialog class="card edit-dialog" id="delete-employee" aria-labelledby="delete-title">
    <h2 id="delete-title">Eliminar del checador</h2>
    <strong id="delete-employee-name"></strong>
    <p>Esta acción es permanente. Se revocará el acceso móvil y el número quedará reservado. No se borrará el usuario del reloj físico, ADMP24 ni Nóminas.</p>
    <p>Sincroniza las checadas pendientes antes de eliminar. Si hay checadas u horarios vinculados, se cancelará la eliminación.</p>
    <form method="post" id="delete-employee-form">
        <input type="hidden" name="csrf" value="<?=h(csrf_token())?>">
        <input type="hidden" name="action" value="delete_employee">
        <input type="hidden" name="employee_id">
        <label>Escribe el número de empleado para confirmar<input name="confirm_pin" required autocomplete="off" inputmode="numeric"></label>
        <button type="button" id="cancel-delete" autofocus>Cancelar</button>
        <button type="submit" style="background:#a32323">Eliminar definitivamente</button>
    </form>
</dialog>
<?php endif ?>
</main><script>
const deleteDialog=document.getElementById('delete-employee');
if (deleteDialog) {
    const deletion=document.getElementById('delete-employee-form');
    document.getElementById('cancel-delete').onclick=()=>deleteDialog.close();
    document.querySelectorAll('.employee-delete').forEach(button=>button.onclick=()=>{
        deletion.reset();
        deletion.elements.employee_id.value=button.dataset.id;
        document.getElementById('delete-employee-name').textContent=button.dataset.pin+' · '+button.dataset.name;
        deleteDialog.showModal();
    });
}
const employeeEditDialog = document.getElementById('employee-edit-dialog');
if (employeeEditDialog) {
    const fields = document.getElementById('employee-edit-form').elements;
    document.querySelectorAll('.employee-edit').forEach(button => button.addEventListener('click', () => {
        const employee = button.dataset;
        fields.employee_id.value = employee.id;
        fields.current_pin.value = employee.pin;
        fields.emp_firstname.value = employee.first;
        fields.emp_lastname.value = employee.last;
        fields.emp_code.value = employee.code;
        fields.emp_dept.value = employee.department;
        fields.emp_active.value = employee.status;
        employeeEditDialog.showModal();
    }));
}

const whatsappDialog = document.getElementById('employee-whatsapp-dialog');
if (whatsappDialog) {
    const whatsappForm = document.getElementById('employee-whatsapp-form');
    const phoneInput = document.getElementById('employee-whatsapp-phone');
    const employeeLabel = document.getElementById('employee-whatsapp-name');
    let employee;

    document.querySelectorAll('.employee-whatsapp').forEach(button => button.addEventListener('click', () => {
        employee = button.dataset;
        employeeLabel.textContent = employee.employeeName;
        whatsappForm.reset();
        phoneInput.setCustomValidity('');
        whatsappDialog.showModal();
        phoneInput.focus();
    }));
    phoneInput.addEventListener('input', () => phoneInput.setCustomValidity(''));
    whatsappForm.addEventListener('submit', event => {
        event.preventDefault();
        const input = phoneInput.value.trim().replace(/[\s().-]/g, '');
        const phone = /^\d{10}$/.test(input) ? '52' + input : input.slice(1);
        const international = /^\+[1-9]\d{6,14}$/.test(input) && (!phone.startsWith('52') || phone.length === 12);
        if (!/^\d{10}$/.test(input) && !international) {
            phoneInput.setCustomValidity('Captura 10 dígitos para México o el número completo con + y código de país.');
            phoneInput.reportValidity();
            return;
        }

        const fields = { nombre: employee.employeeName, emp_pin: employee.pin, emp_code: employee.code };
        const message = whatsappDialog.dataset.message.replace(/\{(nombre|emp_pin|emp_code)\}/g, (_, field) => fields[field]);
        window.open('https://wa.me/' + phone + '?text=' + encodeURIComponent(message), '_blank', 'noopener,noreferrer');
        whatsappDialog.close();
    });
}

const rows=[...document.querySelectorAll('.employee-row')], searchBox=document.getElementById('employee-search'), statusFilter=document.getElementById('status-filter');
const sortButtons = document.querySelectorAll('.employee-sort');
const employeeCollator = new Intl.Collator('es-MX', { numeric: true, sensitivity: 'base' });
const noResults = document.getElementById('no-results');
sortButtons.forEach(button => button.addEventListener('click', () => {
    const header = button.closest('th');
    const direction = header.getAttribute('aria-sort') === 'ascending' ? 'descending' : 'ascending';
    const values = rows.map(row => {
        const cell = row.cells[header.cellIndex];
        const checkbox = cell.querySelector('.employee-select');
        const value = checkbox ? String(Number(checkbox.checked)) : (cell.dataset.sortValue ?? cell.textContent.trim());
        return { row, value };
    });
    values.sort((a, b) => employeeCollator.compare(a.value, b.value) * (direction === 'ascending' ? 1 : -1));
    noResults.before(...values.map(entry => entry.row));
    sortButtons.forEach(sortButton => {
        sortButton.closest('th').removeAttribute('aria-sort');
        sortButton.querySelector('span').textContent = '↕';
    });
    header.setAttribute('aria-sort', direction);
    button.querySelector('span').textContent = direction === 'ascending' ? '↑' : '↓';
}));
const normalizeText=value=>value.toLocaleLowerCase('es-MX').normalize('NFD').replace(/[\u0300-\u036f]/g,'');
function applyEmployeeFilters(){const query=normalizeText(searchBox.value.trim()),status=statusFilter.value;let shown=0;for(const row of rows){const visible=normalizeText(row.dataset.search).includes(query)&&(status==='all'||row.dataset.status===status);row.hidden=!visible;if(!visible){const checkbox=row.querySelector('.employee-select');if(checkbox)checkbox.checked=false;}if(visible)shown++;}document.getElementById('shown-count').textContent=shown;document.getElementById('no-results').hidden=shown!==0;updateSelectionCount();}
function updateSelectionCount(){const checks=[...document.querySelectorAll('.employee-select')];const selected=checks.filter(check=>check.checked).length;const counter=document.getElementById('selection-count');if(counter)counter.textContent=selected+' seleccionados';}
function confirmBulkStatus(form){const selected=document.querySelectorAll('input.employee-select[form="bulk-form"]:checked').length;if(!selected){alert('Selecciona al menos un empleado.');return false;}const status=form.querySelector('[name="bulk_status"]').value;if(status!=='0'&&status!=='1'){alert('Elige el estatus que quieres aplicar.');return false;}return confirm('¿Cambiar a '+(status==='1'?'ACTIVO':'INACTIVO')+' '+selected+' empleado(s)?');}
searchBox.addEventListener('input',applyEmployeeFilters);statusFilter.addEventListener('change',applyEmployeeFilters);document.getElementById('clear-filters').addEventListener('click',()=>{searchBox.value='';statusFilter.value='1';applyEmployeeFilters();searchBox.focus();});
document.getElementById('export-xls').addEventListener('click',()=>{const params=new URLSearchParams({export:'xls',status:statusFilter.value,q:searchBox.value.trim()});window.location.href='empleados.php?'+params.toString();});
document.querySelectorAll('.employee-select').forEach(check=>check.addEventListener('change',updateSelectionCount));
const selectVisible=document.getElementById('select-visible');if(selectVisible)selectVisible.addEventListener('click',()=>{rows.filter(row=>!row.hidden).forEach(row=>{const check=row.querySelector('.employee-select');if(check)check.checked=true;});updateSelectionCount();});
const clearSelection=document.getElementById('clear-selection');if(clearSelection)clearSelection.addEventListener('click',()=>{document.querySelectorAll('.employee-select').forEach(check=>check.checked=false);updateSelectionCount();});
applyEmployeeFilters();
</script></body></html>
