<?php
declare(strict_types=1);
require_once __DIR__ . '/auth.php';
require_once __DIR__ . '/overtime_report.php';

require_permission('vacations_view');
$id = $_GET['id'] ?? '';
if (!is_string($id) || !preg_match('/^[0-9a-f]{8}(?:-[0-9a-f]{4}){3}-[0-9a-f]{12}$/iD', $id)) {
    http_response_code(400);
    exit('Solicitud inválida.');
}
$temp = null;
try {
    $stmt = db_admp24()->prepare('SELECT p.id_empleado, p.anio, p.dias_solicitados, p.dias_gozar, p.dias_pagar, p.tipo_vacaciones,
        p.rh_observaciones, p.rh_disponibles_formato,
        CONVERT(char(10),p.fecha_solicitud,23) AS solicitud,
        CONVERT(char(10),p.inicio_solicitado,23) AS inicio, CONVERT(char(10),p.fin_solicitado,23) AS fin,
        LTRIM(RTRIM(e.nombre)) AS empleado, d.departamento, j.nombre AS puesto,
        CONVERT(char(10),e.fecha_ingreso_t,23) AS ingreso
        FROM dbo.vacaciones_periodos p JOIN dbo.cat_empleados e ON e.id_empleado=p.id_empleado
        LEFT JOIN dbo.cat_departamentos d ON d.id_departamento=e.id_departamento
        LEFT JOIN dbo.cat_puestos j ON j.id_puesto=e.id_puesto WHERE p.rh_solicitud_id=?');
    $stmt->execute([$id]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!$row) {
        http_response_code(404);
        exit('Solicitud no encontrada.');
    }
    if (!class_exists(ZipArchive::class) || !class_exists(DOMDocument::class)) {
        throw new RuntimeException('El formato requiere zip y dom en PHP.');
    }
    $format = static fn(?string $value): string => $value ? (new DateTimeImmutable($value))->format('d/m/Y') : '';
    $serial = static fn(?string $value): string|float => $value ? (float)(new DateTimeImmutable('1899-12-30'))->diff(new DateTimeImmutable($value))->format('%r%a') : '';
    $available = $row['rh_disponibles_formato'] === null ? '' : (float)$row['rh_disponibles_formato'];
    $note = 'OBSERVACIONES: ' . $row['rh_observaciones'];
    $note .= ' | ' . $row['tipo_vacaciones'] . ' · Del ' . $format($row['inicio']) . ' al ' . $format($row['fin'])
        . ' · Goce: ' . $row['dias_gozar'] . ' · Pago: ' . $row['dias_pagar'];
    $values = [
        'F7'=>$serial($row['solicitud']), 'B9'=>(string)$row['empleado'], 'B10'=>(string)$row['departamento'],
        'E10'=>(string)$row['puesto'], 'B11'=>$serial($row['ingreso']), 'E11'=>(string)$row['anio'],
        'B12'=>$available, 'D12'=>(float)$row['dias_solicitados'],
        'F12'=>$available === '' ? '' : $available - (float)$row['dias_solicitados'], 'A15'=>$note,
    ];
    $template = file_get_contents(__DIR__ . '/assets/vacation-request.xlsx');
    $temp = tempnam(sys_get_temp_dir(), 'rh-vac-');
    $zip = new ZipArchive();
    if (!$temp || $template === false || file_put_contents($temp,$template) !== strlen($template) || $zip->open($temp) !== true) {
        throw new RuntimeException('No se pudo abrir la plantilla oficial.');
    }
    $sheet = overtime_report_xml($zip, 'xl/worksheets/sheet2.xml');
    foreach ($sheet->getElementsByTagNameNS($sheet->documentElement->namespaceURI, 'c') as $cell) {
        $address = $cell->getAttribute('r');
        if (!preg_match('/^([A-F])(\d+)$/D', $address, $parts)) continue;
        $line = (int)$parts[2];
        $key = $parts[1] . ($line >= 30 ? $line - 27 : $line);
        if (array_key_exists($key, $values)) {
            overtime_report_cell($cell, $values[$key]);
        }
    }
    $zip->addFromString('xl/worksheets/sheet2.xml', $sheet->saveXML());
    if (!$zip->close()) throw new RuntimeException('No se pudo guardar el formato.');
    header('Content-Type: application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
    header('Content-Disposition: attachment; filename="solicitud_vacaciones_' . (int)$row['id_empleado'] . '_' . (int)$row['anio'] . '.xlsx"');
    header('Cache-Control: private, no-store');
    readfile($temp);
} catch (Throwable $exception) {
    http_response_code(500);
    error_log('[Formato vacaciones] ' . $exception->getMessage());
    echo 'No se pudo generar el formato. Verifica la migración de vacaciones y las extensiones zip y dom.';
} finally {
    if (is_string($temp)) unlink($temp);
}
