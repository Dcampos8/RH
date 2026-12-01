<?php
declare(strict_types=1);

/** Sends one workbook with a worksheet for each named table. */
function download_staff_xlsx(string $filename, array $tables, bool $lateFormat = false): never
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
        if ($lateFormat) {
            $relationships .= '<Relationship Id="rIdStyles" Type="' . $rel . '/styles" Target="styles.xml"/>';
            $types .= '<Override PartName="/xl/styles.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.styles+xml"/>';
            $zip->addFromString('xl/styles.xml', '<styleSheet xmlns="' . $ns . '">
<fonts count="3"><font><sz val="11"/><name val="Calibri"/></font><font><b/><color rgb="FFFFFFFF"/><sz val="11"/><name val="Calibri"/></font><font><b/><sz val="11"/><name val="Calibri"/></font></fonts>
<fills count="4"><fill><patternFill patternType="none"/></fill><fill><patternFill patternType="gray125"/></fill><fill><patternFill patternType="solid"><fgColor rgb="FF000000"/><bgColor indexed="64"/></patternFill></fill><fill><patternFill patternType="solid"><fgColor rgb="FFD0D0D0"/><bgColor indexed="64"/></patternFill></fill></fills>
<borders count="2"><border><left/><right/><top/><bottom/><diagonal/></border><border><left style="thin"/><right style="thin"/><top style="thin"/><bottom style="thin"/><diagonal/></border></borders>
<cellStyleXfs count="1"><xf numFmtId="0" fontId="0" fillId="0" borderId="0"/></cellStyleXfs>
<cellXfs count="4"><xf numFmtId="0" fontId="0" fillId="0" borderId="0" xfId="0"/>
<xf numFmtId="0" fontId="1" fillId="2" borderId="1" xfId="0" applyFont="1" applyFill="1" applyBorder="1" applyAlignment="1"><alignment horizontal="center" vertical="center"/></xf>
<xf numFmtId="0" fontId="2" fillId="3" borderId="1" xfId="0" applyFont="1" applyFill="1" applyBorder="1" applyAlignment="1"><alignment horizontal="center" vertical="center" wrapText="1"/></xf>
<xf numFmtId="0" fontId="0" fillId="0" borderId="1" xfId="0" applyBorder="1"/></cellXfs>
<cellStyles count="1"><cellStyle name="Normal" xfId="0" builtinId="0"/></cellStyles></styleSheet>');
        }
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
                $col->setAttribute('width', $lateFormat ? (string)[14, 13, 11, 44, 17, 14, 11, 14][$column] : (in_array($label, ['Empleado', 'Departamento'], true) ? '38' : '19'));
                $col->setAttribute('customWidth', '1');
            }
            $data = $worksheet->appendChild($xml->createElementNS($ns, 'sheetData'));
            if ($lateFormat) {
                array_unshift($rows, [strtoupper($title), '', '', '', '', '', '', '']);
            }
            foreach ($rows as $rowIndex => $row) {
                $line = $data->appendChild($xml->createElementNS($ns, 'row'));
                if ($lateFormat && $rowIndex === 1) {
                    $line->setAttribute('ht', '30');
                    $line->setAttribute('customHeight', '1');
                }
                foreach ($row as $value) {
                    $cell = $line->appendChild($xml->createElementNS($ns, 'c'));
                    if ($lateFormat) {
                        $cell->setAttribute('s', (string)min($rowIndex + 1, 3));
                    }
                    if (is_int($value)) {
                        $cell->appendChild($xml->createElementNS($ns, 'v'))->textContent = (string)$value;
                    } else {
                        $cell->setAttribute('t', 'inlineStr');
                        $text = $cell->appendChild($xml->createElementNS($ns, 'is'))->appendChild($xml->createElementNS($ns, 't'));
                        $text->textContent = preg_replace('/[^\x{9}\x{A}\x{D}\x{20}-\x{D7FF}\x{E000}-\x{FFFD}\x{10000}-\x{10FFFF}]/u', '', (string)$value) ?? '';
                    }
                }
            }
            if ($lateFormat) {
                $merges = $worksheet->appendChild($xml->createElementNS($ns, 'mergeCells'));
                foreach (['A1:H1', 'A2:B2'] as $range) {
                    $merges->appendChild($xml->createElementNS($ns, 'mergeCell'))->setAttribute('ref', $range);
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
