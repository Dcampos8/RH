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

function overtime_column(int $number): string
{
    $label = '';
    while ($number > 0) {
        --$number;
        $label = chr(65 + $number % 26) . $label;
        $number = intdiv($number, 26);
    }
    return $label;
}

// Insert additional days before the final day (J), preserving its right border.
function overtime_expand_days(DOMDocument $sheet, int $extra): void
{
    if (!$extra) return;
    $ns = $sheet->documentElement->namespaceURI;
    foreach ($sheet->getElementsByTagNameNS($ns, 'col') as $col) {
        foreach (['min', 'max'] as $attr) {
            $n = (int)$col->getAttribute($attr);
            if ($n >= ($attr === 'min' ? 10 : 9) && $n < 16384) $col->setAttribute($attr, (string)($n + $extra));
        }
    }
    $total = overtime_column(11 + $extra);
    $last = overtime_column(10 + $extra);
    foreach ($sheet->getElementsByTagNameNS($ns, 'row') as $row) {
        $line = (int)$row->getAttribute('r');
        if ($line > 42) continue;
        $row->removeAttribute('spans');
        $sample = null;
        foreach (iterator_to_array($row->getElementsByTagNameNS($ns, 'c')) as $cell) {
            $n = ord($cell->getAttribute('r')) - 64;
            if ($n === 9) $sample = $cell;
            if ($n < 10) continue;
            if ($n === 10 && $sample) {
                for ($i = 0; $i < $extra; ++$i) {
                    $copy = $sample->cloneNode(false);
                    $copy->setAttribute('r', overtime_column(10 + $i) . $line);
                    $copy->removeAttribute('t');
                    $row->insertBefore($copy, $cell);
                }
            }
            $cell->setAttribute('r', overtime_column($n + $extra) . $line);
            $formula = $cell->getElementsByTagNameNS($ns, 'f')->item(0);
            if ($formula) {
                $amount = $line + 1;
                $formula->textContent = $line === 42 ? "SUM({$total}6:{$total}41)" : "SUM(D$amount:$last$amount)";
            }
        }
    }
    foreach (['dimension', 'mergeCell'] as $tag) {
        foreach ($sheet->getElementsByTagNameNS($ns, $tag) as $node) {
            $node->setAttribute('ref', preg_replace_callback('/([J-Z])([0-9]+)/', static function ($m) use ($extra, $tag) {
                if ($tag === 'mergeCell' && (int)$m[2] > 42) return $m[0];
                return overtime_column(ord($m[1]) - 64 + $extra) . $m[2];
            }, $node->getAttribute('ref')));
        }
    }
    $setup = $sheet->getElementsByTagNameNS($ns, 'pageSetup')->item(0);
    $setup->setAttribute('scale', (string)max(10, floor(32 * 370 / (370 + 31 * $extra))));
}

function overtime_expand_people(DOMDocument $sheet, int $extra, string $total): void
{
    if (!$extra) return;
    $ns = $sheet->documentElement->namespaceURI;
    $shift = 3 * $extra;
    $move = static fn(string $ref, int $by): string => preg_replace_callback('/\d+/',
        static fn($m) => (string)((int)$m[0] + $by), $ref);
    $rows = [];
    foreach ($sheet->getElementsByTagNameNS($ns, 'row') as $row) {
        $rows[(int)$row->getAttribute('r')] = $row;
    }
    // Repeat the interior three-row block, retaining the bottom border on the last employee.
    $renumber = static function (DOMElement $row, int $by) use ($move, $ns, $total): void {
        $line = (int)$row->getAttribute('r') + $by;
        $row->setAttribute('r', (string)$line);
        foreach ($row->getElementsByTagNameNS($ns, 'c') as $cell) {
            $cell->setAttribute('r', $move($cell->getAttribute('r'), $by));
            $formula = $cell->getElementsByTagNameNS($ns, 'f')->item(0);
            if ($formula) {
                $formula->textContent = str_starts_with($formula->textContent, "SUM({$total}6:")
                    ? "SUM({$total}6:$total" . ($line - 1) . ')' : $move($formula->textContent, $by);
            }
        }
    };
    foreach ($rows as $line => $row) {
        if ($line >= 39) $renumber($row, $shift);
    }
    for ($i = 1; $i <= $extra; ++$i) {
        foreach ([36, 37, 38] as $line) {
            $copy = $rows[$line]->cloneNode(true);
            $renumber($copy, 3 * $i);
            $rows[39]->parentNode->insertBefore($copy, $rows[39]);
        }
    }
    $merges = $sheet->getElementsByTagNameNS($ns, 'mergeCells')->item(0);
    foreach (iterator_to_array($merges->getElementsByTagNameNS($ns, 'mergeCell')) as $merge) {
        $ref = $merge->getAttribute('ref');
        preg_match('/\d+/', $ref, $match);
        if ((int)$match[0] >= 39) $merge->setAttribute('ref', $move($ref, $shift));
        if ((int)$match[0] === 36) {
            for ($i = 1; $i <= $extra; ++$i) {
                $copy = $merge->cloneNode(false);
                $copy->setAttribute('ref', $move($ref, 3 * $i));
                $merges->appendChild($copy);
            }
        }
    }
    $merges->setAttribute('count', (string)$merges->getElementsByTagNameNS($ns, 'mergeCell')->length);
    $dimension = $sheet->getElementsByTagNameNS($ns, 'dimension')->item(0);
    $dimension->setAttribute('ref', preg_replace('/66$/', (string)(66 + $shift), $dimension->getAttribute('ref')));
}

function overtime_report_download(array $rows, DateTimeImmutable $from, DateTimeImmutable $to, array $departments, array $signatures): void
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
        if ($date < $from || $date > $to) continue;
        $area = (string)$row['area'];
        $departmentId = (int)($row['rh_department_id'] ?? $departmentIds[$normalize($area)] ?? 0);
        $area = $departments[$departmentId] ?? $area;
        $signatureKeys[$area] = match ($normalize($area)) {
            'NEUMATICOS', 'EQUIPO DE ARRASTRE', 'EQUIPO ARRASTRE' => 'neumaticos',
            'MANTENIMIENTO' => 'mantenimiento',
            default => $departmentId === 5 ? 'mantenimiento' : null,
        };
        $day = $from->diff($date)->days + 1;
        $employee = ($row['report_employee_id'] ?? $row['rh_admp_employee_id'] ?? $row['id_empleado'] ?? '') . '|' . $row['nombre_empleado'];
        $people = &$groups[$area];
        $people[$employee]['name'] = (string)$row['nombre_empleado'];
        $people[$employee]['id'] = $row['report_employee_id'] ?? null;
        $people[$employee]['days'][$day][] = $row;
        unset($people);
    }
    $days = max(7, $from->diff($to)->days + 1);
    $totalColumn = overtime_column(4 + $days);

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
        overtime_expand_days($template, $days - 7);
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
        foreach ($groups as $area => $people) {
            $page = array_values($people);
            $extra = max(0, count($page) - 12);
            ++$index;
            $sheetName = $from->format('d-m-Y') . ' (' . $index . ')';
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
            for ($day = 1; $day <= $days; ++$day) {
                $date = $from->modify('+' . ($day - 1) . ' days');
                $column = overtime_column(3 + $day);
                overtime_report_cell($cells[$column . '4'], $date <= $to ? $weekdays[(int)$date->format('N')] : '');
                overtime_report_cell($cells[$column . '5'], $date <= $to ? $date->format('d/m/Y') : '');
            }
            if ($extra) {
                overtime_expand_people($xml, $extra, $totalColumn);
                foreach ($xml->getElementsByTagNameNS($ns, 'c') as $cell) {
                    $cells[$cell->getAttribute('r')] = $cell;
                }
            }
            $pageTotal = 0.0;
            foreach ($page as $position => $person) {
                $line = 6 + 3 * $position;
                $name = $person['id'] === null ? $person['name'] : '[' . $person['id'] . '] ' . $person['name'];
                overtime_report_cell($cells['A' . $line], $name);
                $total = 0.0;
                foreach ($person['days'] as $day => $entries) {
                    $column = overtime_column(3 + $day);
                    $amount = (float)array_sum(array_column($entries, 'monto'));
                    $total += $amount;
                    overtime_report_cell($cells[$column . $line], (float)array_sum(array_column($entries, 'horas')));
                    overtime_report_cell($cells[$column . ($line + 1)], $amount);
                    overtime_report_cell($cells[$column . ($line + 2)], implode("\n", array_unique(array_column($entries, 'motivo'))));
                }
                overtime_report_cell($cells[$totalColumn . $line], $total);
                $pageTotal += $total;
            }
            overtime_report_cell($cells[$totalColumn . (42 + 3 * $extra)], $pageTotal);

            $file = 'worksheets/sheet' . $index . '.xml';
            $rid = 'rIdReport' . $index;
            $sheet = $sheets->appendChild($workbook->createElementNS($ns, 'sheet'));
            $sheet->setAttribute('name', $sheetName);
            $sheet->setAttribute('sheetId', (string)$index);
            $sheet->setAttributeNS($relNs, 'r:id', $rid);
            $name = $names->appendChild($workbook->createElementNS($ns, 'definedName'));
            $name->setAttribute('name', '_xlnm.Print_Area');
            $name->setAttribute('localSheetId', (string)($index - 1));
            $name->textContent = "'" . $sheetName . "'!" . '$A$1:$' . overtime_column(5 + $days) . '$' . (47 + 3 * $extra);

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
