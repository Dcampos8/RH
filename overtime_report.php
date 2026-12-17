<?php
declare(strict_types=1);

function overtime_report_xml(ZipArchive $zip, string $path): DOMDocument
{
    $xml = new DOMDocument();
    if (!$xml->loadXML((string)$zip->getFromName($path), LIBXML_NONET)) {
        throw new RuntimeException('No se pudo leer la plantilla de Excel.');
    }
    return $xml;
}

function overtime_report_cell(DOMElement $cell, string|float $value): void
{
    $xml = $cell->ownerDocument;
    $ns = $cell->namespaceURI;
    if (is_float($value)) {
        $cached = $cell->getElementsByTagNameNS($ns, 'v')->item(0);
        if ($cached === null) {
            $cached = $cell->appendChild($xml->createElementNS($ns, 'v'));
        }
        $cached->textContent = number_format($value, 2, '.', '');
        return;
    }
    $cell->textContent = '';
    $cell->setAttribute('t', 'inlineStr');
    $text = $cell->appendChild($xml->createElementNS($ns, 'is'))->appendChild($xml->createElementNS($ns, 't'));
    $text->setAttributeNS('http://www.w3.org/XML/1998/namespace', 'xml:space', 'preserve');
    $text->textContent = preg_replace('/[^\x{9}\x{A}\x{D}\x{20}-\x{D7FF}\x{E000}-\x{FFFD}\x{10000}-\x{10FFFF}]/u', '', $value) ?? '';
}

function overtime_report_download(array $rows, DateTimeImmutable $from, DateTimeImmutable $to, array $rules, array $departments, array $signatures): void
{
    if (!$rows) {
        throw new RuntimeException('No hay registros para exportar en las fechas seleccionadas.');
    }
    if (!extension_loaded('zip') || !extension_loaded('dom')) {
        throw new RuntimeException('Para descargar Excel, habilita las extensiones zip y dom en el PHP del servidor web.');
    }
    $templatePath = __DIR__ . '/assets/overtime-report.xlsx';
    $templateBytes = @file_get_contents($templatePath);
    if ($templateBytes === false) {
        throw new RuntimeException('No se encuentra la plantilla assets/overtime-report.xlsx o PHP no tiene permiso para leerla.');
    }
    // Historical records identify the department by name.
    $normalize = static fn(string $area): string => strtr(strtoupper(trim($area)),
        ['Á' => 'A', 'É' => 'E', 'Í' => 'I', 'Ó' => 'O', 'Ú' => 'U',
         'á' => 'A', 'é' => 'E', 'í' => 'I', 'ó' => 'O', 'ú' => 'U']);
    $departmentIds = [];
    foreach ($departments as $id => $name) {
        $departmentIds[$normalize($name)] = (int)$id;
    }
    $weekdays = overtime_weekdays();
    $groups = [];
    foreach (array_reverse($rows) as $row) {
        $date = overtime_date($row['fecha']);
        $area = (string)$row['area'];
        $departmentId = (int)($row['rh_department_id'] ?? $departmentIds[$normalize($area)] ?? 0);
        $area = $departments[$departmentId] ?? $area;
        $signatureKeys[$area] = match ($normalize($area)) {
            'NEUMATICOS', 'EQUIPO DE ARRASTRE', 'EQUIPO ARRASTRE' => 'neumaticos',
            'MANTENIMIENTO' => 'mantenimiento',
            default => $departmentId === 5 ? 'mantenimiento' : null,
        };
        [$weekday] = overtime_department_rule($rules, $departmentId, $date);
        $start = overtime_week_start($date, $weekday);
        $week = $start->format('Y-m-d');
        $day = ((int)$date->format('N') - $weekday + 7) % 7 + 1;
        $employee = ($row['report_employee_id'] ?? $row['rh_admp_employee_id'] ?? $row['id_empleado'] ?? '') . '|' . $row['nombre_empleado'];
        $people = &$groups[$week][$area];
        $people[$employee]['name'] = (string)$row['nombre_empleado'];
        $people[$employee]['id'] = $row['report_employee_id'] ?? null;
        $people[$employee]['days'][$day][] = $row;
        unset($people);
    }
    ksort($groups);

    $temp = @tempnam(sys_get_temp_dir(), 'rh-overtime-');
    if ($temp === false) {
        throw new RuntimeException('PHP no pudo crear el archivo temporal de Excel. Revisa los permisos del directorio temporal.');
    }
    try {
        $zip = new ZipArchive();
        if (@file_put_contents($temp, $templateBytes) !== strlen($templateBytes)
            || $zip->open($temp) !== true) {
            throw new RuntimeException('No se pudo abrir la plantilla del reporte.');
        }
        $workbook = overtime_report_xml($zip, 'xl/workbook.xml');
        $relations = overtime_report_xml($zip, 'xl/_rels/workbook.xml.rels');
        $types = overtime_report_xml($zip, '[Content_Types].xml');
        $ns = $workbook->documentElement->namespaceURI;
        $relNs = 'http://schemas.openxmlformats.org/officeDocument/2006/relationships';
        $sheets = $workbook->getElementsByTagNameNS($ns, 'sheets')->item(0);
        $names = $workbook->getElementsByTagNameNS($ns, 'definedNames')->item(0);
        $sheets->textContent = '';
        $names->textContent = '';
        $sheetPath = 'xl/worksheets/sheet1.xml';
        $sheetRels = $zip->getFromName('xl/worksheets/_rels/sheet1.xml.rels');
        $template = overtime_report_xml($zip, $sheetPath);
        $zip->deleteName('xl/calcChain.xml');
        foreach ([$types, $relations] as $part) {
            foreach (iterator_to_array($part->documentElement->childNodes) as $node) {
                if ($node instanceof DOMElement && ($node->getAttribute('Target') === 'calcChain.xml'
                    || $node->getAttribute('PartName') === '/xl/calcChain.xml'
                    || $node->getAttribute('Id') === 'rId1')) {
                    $node->parentNode->removeChild($node);
                }
            }
        }
        $index = 0;
        foreach ($groups as $week => $areas) {
            $start = overtime_date($week);
            $firstDay = max($start, $from);
            $lastDay = min($start->modify('+6 days'), $to);
            foreach ($areas as $area => $people) {
                foreach (array_chunk($people, 12) as $page) {
                    ++$index;
                    $sheetName = $start->format('d-m-Y') . ' (' . $index . ')';
                    $xml = clone $template;
                    $cells = [];
                    foreach ($xml->getElementsByTagNameNS($ns, 'c') as $cell) {
                        $cells[$cell->getAttribute('r')] = $cell;
                    }
                    overtime_report_cell($cells['A3'], (string)$area);
                    overtime_report_cell($cells['A46'], $signatures['rh'][0]);
                    $key = $signatureKeys[$area];
                    if ($key !== null) {
                        overtime_report_cell($cells['C46'], $signatures[$key][0]);
                        overtime_report_cell($cells['F46'], $signatures[$key][1]);
                        if ($key === 'neumaticos') {
                            foreach (['F45', 'G45', 'F46', 'G46'] as $ref) {
                                $cells[$ref]->setAttribute('s', $cells['F44']->getAttribute('s'));
                            }
                        }
                    }
                    for ($day = 1; $day <= 7; ++$day) {
                        $date = $start->modify('+' . ($day - 1) . ' days');
                        $column = chr(67 + $day);
                        if ((int)$start->format('N') !== 1) {
                            overtime_report_cell($cells[$column . '4'], $weekdays[(int)$date->format('N')]);
                        }
                        if ($date >= $firstDay && $date <= $lastDay) {
                            overtime_report_cell($cells[$column . '5'], $date->format('d/m/Y'));
                        }
                    }
                    $pageTotal = 0.0;
                    foreach ($page as $position => $person) {
                        $line = 6 + 3 * $position;
                        $name = $person['id'] === null ? $person['name'] : '[' . $person['id'] . '] ' . $person['name'];
                        overtime_report_cell($cells['A' . $line], $name);
                        $total = 0.0;
                        foreach ($person['days'] as $day => $entries) {
                            $column = chr(67 + $day);
                            $amount = (float)array_sum(array_column($entries, 'monto'));
                            $total += $amount;
                            overtime_report_cell($cells[$column . $line], (float)array_sum(array_column($entries, 'horas')));
                            overtime_report_cell($cells[$column . ($line + 1)], $amount);
                            overtime_report_cell($cells[$column . ($line + 2)], implode("\n", array_unique(array_column($entries, 'motivo'))));
                        }
                        overtime_report_cell($cells['K' . $line], $total);
                        $pageTotal += $total;
                    }
                    overtime_report_cell($cells['K42'], $pageTotal);

                    $file = 'worksheets/sheet' . $index . '.xml';
                    $rid = 'rIdReport' . $index;
                    $sheet = $sheets->appendChild($workbook->createElementNS($ns, 'sheet'));
                    $sheet->setAttribute('name', $sheetName);
                    $sheet->setAttribute('sheetId', (string)$index);
                    $sheet->setAttributeNS($relNs, 'r:id', $rid);
                    $name = $names->appendChild($workbook->createElementNS($ns, 'definedName'));
                    $name->setAttribute('name', '_xlnm.Print_Area');
                    $name->setAttribute('localSheetId', (string)($index - 1));
                    $name->textContent = "'" . $sheetName . "'!" . '$A$1:$L$47';

                    $relation = $relations->documentElement->appendChild($relations->createElementNS($relations->documentElement->namespaceURI, 'Relationship'));
                    $relation->setAttribute('Id', $rid);
                    $relation->setAttribute('Type', $relNs . '/worksheet');
                    $relation->setAttribute('Target', $file);
                    if ($index > 1) {
                        $type = $types->documentElement->appendChild($types->createElementNS($types->documentElement->namespaceURI, 'Override'));
                        $type->setAttribute('PartName', '/xl/' . $file);
                        $type->setAttribute('ContentType', 'application/vnd.openxmlformats-officedocument.spreadsheetml.worksheet+xml');
                    }
                    $zip->addFromString('xl/' . $file, $xml->saveXML());
                    $zip->addFromString('xl/worksheets/_rels/sheet' . $index . '.xml.rels', $sheetRels);
                }
            }
        }
        $zip->addFromString('xl/workbook.xml', $workbook->saveXML());
        $zip->addFromString('xl/_rels/workbook.xml.rels', $relations->saveXML());
        $zip->addFromString('[Content_Types].xml', $types->saveXML());
        if (!@$zip->close()) {
            error_log('Exportación de horas extras: ' . $zip->getStatusString());
            throw new RuntimeException('PHP no pudo guardar el archivo Excel. Revisa los permisos de escritura y reemplazo en el directorio temporal.');
        }
        $filename = 'TV-PG-7.1.2-R04_' . $from->format('Y-m-d') . '_al_' . $to->format('Y-m-d') . '.xlsx';
        header('Content-Type: application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
        header('Content-Disposition: attachment; filename="' . $filename . '"');
        header('Cache-Control: private, no-store');
        readfile($temp);
    } finally {
        unlink($temp);
    }
}
