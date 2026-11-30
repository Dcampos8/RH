<?php
declare(strict_types=1);

/** Sends one workbook with a worksheet for each named table. */
function download_staff_xlsx(string $filename, array $tables): never
{
    if (!class_exists(ZipArchive::class) || !class_exists(DOMDocument::class)) {
        throw new RuntimeException('La descarga requiere las extensiones zip y dom en PHP.');
    }
    $temp = @tempnam(sys_get_temp_dir(), 'rh-staff-');
    if ($temp === false) {
        throw new RuntimeException('No se pudo crear el archivo temporal de Excel.');
    }
    try {
        $zip = new ZipArchive();
        if ($zip->open($temp, ZipArchive::OVERWRITE) !== true) {
            throw new RuntimeException('No se pudo preparar el archivo Excel.');
        }
        $ns = 'http://schemas.openxmlformats.org/spreadsheetml/2006/main';
        $rel = 'http://schemas.openxmlformats.org/officeDocument/2006/relationships';
        $package = 'http://schemas.openxmlformats.org/package/2006/relationships';
        $zip->addFromString('_rels/.rels', '<Relationships xmlns="' . $package . '"><Relationship Id="rId1" Type="' . $rel . '/officeDocument" Target="xl/workbook.xml"/></Relationships>');
        $workbook = new DOMDocument('1.0', 'UTF-8');
        $root = $workbook->appendChild($workbook->createElementNS($ns, 'workbook'));
        $sheets = $root->appendChild($workbook->createElementNS($ns, 'sheets'));
        $types = '<Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/>'
            . '<Default Extension="xml" ContentType="application/xml"/>'
            . '<Override PartName="/xl/workbook.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.sheet.main+xml"/>';
        $relationships = '';
        $index = 0;
        foreach ($tables as $title => $rows) {
            ++$index;
            $path = 'worksheets/sheet' . $index . '.xml';
            $id = 'rId' . $index;
            $sheet = $sheets->appendChild($workbook->createElementNS($ns, 'sheet'));
            $sheet->setAttribute('name', $title);
            $sheet->setAttribute('sheetId', (string)$index);
            $sheet->setAttributeNS($rel, 'r:id', $id);
            $relationships .= '<Relationship Id="' . $id . '" Type="' . $rel . '/worksheet" Target="' . $path . '"/>';
            $types .= '<Override PartName="/xl/' . $path . '" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.worksheet+xml"/>';
            $xml = new DOMDocument('1.0', 'UTF-8');
            $worksheet = $xml->appendChild($xml->createElementNS($ns, 'worksheet'));
            $cols = $worksheet->appendChild($xml->createElementNS($ns, 'cols'));
            foreach ($rows[0] as $column => $label) {
                $col = $cols->appendChild($xml->createElementNS($ns, 'col'));
                $col->setAttribute('min', (string)($column + 1));
                $col->setAttribute('max', (string)($column + 1));
                $col->setAttribute('width', in_array($label, ['Empleado', 'Departamento'], true) ? '38' : '19');
                $col->setAttribute('customWidth', '1');
            }
            $data = $worksheet->appendChild($xml->createElementNS($ns, 'sheetData'));
            foreach ($rows as $row) {
                $line = $data->appendChild($xml->createElementNS($ns, 'row'));
                foreach ($row as $value) {
                    $cell = $line->appendChild($xml->createElementNS($ns, 'c'));
                    if (is_int($value)) {
                        $cell->appendChild($xml->createElementNS($ns, 'v'))->textContent = (string)$value;
                    } else {
                        $cell->setAttribute('t', 'inlineStr');
                        $text = $cell->appendChild($xml->createElementNS($ns, 'is'))->appendChild($xml->createElementNS($ns, 't'));
                        $text->textContent = preg_replace('/[^\x{9}\x{A}\x{D}\x{20}-\x{D7FF}\x{E000}-\x{FFFD}\x{10000}-\x{10FFFF}]/u', '', (string)$value) ?? '';
                    }
                }
            }
            $zip->addFromString('xl/' . $path, $xml->saveXML());
        }
        $zip->addFromString('xl/workbook.xml', $workbook->saveXML());
        $zip->addFromString('xl/_rels/workbook.xml.rels', '<Relationships xmlns="' . $package . '">' . $relationships . '</Relationships>');
        $zip->addFromString('[Content_Types].xml', '<Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types">' . $types . '</Types>');
        if (!@$zip->close()) {
            throw new RuntimeException('No se pudo guardar el Excel. Revisa los permisos de la carpeta temporal.');
        }
        header('Content-Type: application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
        header('Content-Disposition: attachment; filename="' . $filename . '"');
        header('Cache-Control: private, no-store');
        readfile($temp);
    } finally {
        unlink($temp);
    }
    exit;
}
