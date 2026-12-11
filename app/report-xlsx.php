<?php
declare(strict_types=1);

function report_xlsx(array $report): string
{
    $file = '';
    $directory = '';
    $entries = 0;
    foreach (report_xlsx_parts($report) as $name => $xml) {
        $deflated = function_exists('gzdeflate') ? gzdeflate($xml, 4) : false;
        $method = $deflated !== false && strlen($deflated) < strlen($xml) ? 8 : 0;
        $body = $method === 8 ? $deflated : $xml;
        $size = strlen($xml);
        $packedSize = strlen($body);
        $nameSize = strlen($name);
        $crc = crc32($xml);
        $offset = strlen($file);
        // ZIP32 headers. All Open XML part names are ASCII.
        $file .= pack('VvvvvvVVVvv', 0x04034b50, 20, 0, $method, 0, 33, $crc, $packedSize, $size, $nameSize, 0);
        $file .= $name . $body;
        $directory .= pack('VvvvvvvVVVvvvvvVV', 0x02014b50, 20, 20, 0, $method, 0, 33,
            $crc, $packedSize, $size, $nameSize, 0, 0, 0, 0, 0, $offset) . $name;
        ++$entries;
    }
    $end = pack('VvvvvVVv', 0x06054b50, 0, 0, $entries, $entries, strlen($directory), strlen($file), 0);
    return $file . $directory . $end;
}

function report_xlsx_parts(array $report): Generator
{
    $xml = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>';
    $main = 'http://schemas.openxmlformats.org/spreadsheetml/2006/main';
    $office = 'http://schemas.openxmlformats.org/officeDocument/2006/relationships';
    $rel = 'http://schemas.openxmlformats.org/package/2006/relationships';
    $contentType = 'application/vnd.openxmlformats-officedocument.spreadsheetml';
    $content = '<Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/>'
        . '<Default Extension="xml" ContentType="application/xml"/>'
        . '<Override PartName="/xl/workbook.xml" ContentType="' . $contentType . '.sheet.main+xml"/>'
        . '<Override PartName="/xl/styles.xml" ContentType="' . $contentType . '.styles+xml"/>';
    $relationships = '<Relationship Id="styles" Type="' . $office . '/styles" Target="styles.xml"/>';
    $sheets = '';
    $names = [];
    foreach ($report['sections'] as $index => $section) {
        $id = $index + 1;
        $base = trim(strtr($section['title'], [':' => ' ', '/' => ' ', '\\' => ' ', '?' => ' ', '*' => ' ', '[' => ' ', ']' => ' ']), " \t\n\r'");
        if ($base === '' || strcasecmp($base, 'History') === 0) $base = tx('明细', 'Details') . ' ' . $id;
        $name = rtrim(report_xlsx_limit($base, 31), " '");
        for ($duplicate = 2; isset($names[strtolower($name)]); ++$duplicate) {
            $suffix = ' ' . $duplicate;
            $name = rtrim(report_xlsx_limit($base, 31 - strlen($suffix)), " '") . $suffix;
        }
        $names[strtolower($name)] = $name;
        $part = 'worksheets/sheet' . $id . '.xml';
        $content .= '<Override PartName="/xl/' . $part . '" ContentType="' . $contentType . '.worksheet+xml"/>';
        $relationships .= '<Relationship Id="sheet' . $id . '" Type="' . $office . '/worksheet" Target="' . $part . '"/>';
        $sheets .= '<sheet name="' . report_xlsx_xml($name) . '" sheetId="' . $id . '" r:id="sheet' . $id . '"/>';
        yield 'xl/' . $part => $xml . report_xlsx_sheet($report, $section, $name, $main, $id === 1);
    }
    yield '[Content_Types].xml' => $xml . '<Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types">' . $content . '</Types>';
    yield '_rels/.rels' => $xml . '<Relationships xmlns="' . $rel . '"><Relationship Id="workbook" Type="' . $office
        . '/officeDocument" Target="xl/workbook.xml"/></Relationships>';
    yield 'xl/workbook.xml' => $xml . '<workbook xmlns="' . $main . '" xmlns:r="' . $office
        . '"><bookViews><workbookView activeTab="0"/></bookViews><sheets>' . $sheets . '</sheets></workbook>';
    yield 'xl/_rels/workbook.xml.rels' => $xml . '<Relationships xmlns="' . $rel . '">' . $relationships . '</Relationships>';
    yield 'xl/styles.xml' => $xml . report_xlsx_styles();
}

function report_xlsx_xml(string $text): string
{
    return htmlspecialchars($text, ENT_QUOTES | ENT_XML1 | ENT_SUBSTITUTE | ENT_DISALLOWED, 'UTF-8');
}

function report_xlsx_limit(string $text, int $limit): string
{
    if (strlen($text) <= $limit) return $text;
    // Excel limits worksheet names and cell strings in UTF-16 code units.
    preg_match_all('/./us', $text, $parts);
    $bytes = 0;
    $units = 0;
    foreach ($parts[0] as $character) {
        $length = strlen($character);
        $units += $length === 4 ? 2 : 1;
        if ($units > $limit) break;
        $bytes += $length;
    }
    return substr($text, 0, $bytes);
}

function report_xlsx_col(int $index): string
{
    $col = '';
    for ($i = $index + 1; $i > 0; $i = intdiv($i - 1, 26)) {
        $col = chr(65 + (($i - 1) % 26)) . $col;
    }
    return $col;
}

function report_xlsx_label_width(string $label): int
{
    $longest = 0;
    foreach (explode("\n", $label) as $line) {
        $approximation = preg_replace('/[^\x00-\x7F]/u', 'ww', $line) ?? $line;
        $longest = max($longest, strlen($approximation));
    }
    return $longest;
}

function report_xlsx_cell(string $address, mixed $value, int $style, string $format = ''): string
{
    if ($value === null) return '<c r="' . $address . '" s="' . $style . '"/>';
    if ($format === 'date' && is_string($value) && preg_match('/^\d{4}-\d{2}-\d{2}$/D', $value)) {
        $date = DateTimeImmutable::createFromFormat('!Y-m-d', $value, new DateTimeZone('UTC'));
        if ($date && $date->format('Y-m-d') === $value && $value >= '1900-01-01') {
            $value = intdiv($date->getTimestamp(), 86400) + ($value < '1900-03-01' ? 25568 : 25569);
            $style = 10;
        }
    }
    if (is_int($value) || is_float($value)) {
        $number = json_encode($value, JSON_THROW_ON_ERROR);
        return '<c r="' . $address . '" s="' . $style . '" t="n"><v>' . $number . '</v></c>';
    }
    // Inline text remains text even when sourced content begins with an equals sign.
    return '<c r="' . $address . '" s="' . $style . '" t="inlineStr"><is><t xml:space="preserve">'
        . report_xlsx_xml(report_xlsx_limit((string)$value, 32767)) . '</t></is></c>';
}

function report_xlsx_sheet(array $report, array $section, string $name, string $namespace, bool $first): string
{
    $headers = $section['headers'];
    $rows = $section['rows'];
    $formats = $section['formats'] ?? [];
    $note = $section['note'] ?? '';
    $actualColumns = count($headers);
    $last = report_xlsx_col($actualColumns);
    $layoutLast = report_xlsx_col(max(2, $actualColumns));
    $widths = [];
    $cols = '<col min="1" max="1" width="2.83" customWidth="1"/>';
    foreach ($headers as $index => $header) {
        $money = in_array($formats[$index] ?? '', ['usd', 'rmb'], true);
        $width = max($money ? 19 : 13, report_xlsx_label_width($header) + 4);
        foreach ($rows as $row) {
            $width = max($width, report_xlsx_label_width((string)($row[$index] ?? '')) + ($money ? 8 : 3));
            if ($width >= 54) break;
        }
        $widths[$index] = min(54, $width);
        $col = $index + 2;
        $cols .= '<col min="' . $col . '" max="' . $col . '" width="' . $widths[$index] . '" customWidth="1"/>';
    }
    $title = $first ? $report['title'] : $section['title'];
    $titleCells = report_xlsx_cell('B2', $title, 1);
    for ($i = 2; $i <= max(2, $actualColumns); ++$i) $titleCells .= report_xlsx_cell(report_xlsx_col($i) . '2', null, 1);
    $metadata = $report['from'] . ' - ' . $report['through'];
    $data = '<row r="2" ht="25" customHeight="1">' . $titleCells . '</row>'
        . '<row r="3">' . report_xlsx_cell('B3', $name, 2) . '</row>'
        . '<row r="5">' . report_xlsx_cell('B5', $report['scope'], 3) . '</row>'
        . '<row r="6">' . report_xlsx_cell('B6', $metadata, 3) . '</row>';
    $mergeRows = [2, 3, 5, 6];
    if ($note !== '') {
        $data .= '<row r="7" ht="30" customHeight="1">' . report_xlsx_cell('B7', $note, 3) . '</row>';
        $mergeRows[] = 7;
    }
    $data .= '<row r="8" ht="29" customHeight="1">';
    foreach ($headers as $index => $header) $data .= report_xlsx_cell(report_xlsx_col($index + 1) . '8', $header, 4);
    $data .= '</row>';
    $formatsToStyle = ['usd' => 7, 'rmb' => 8, 'int' => 9];
    foreach ($rows as $index => $row) {
        $rowNumber = $index + 9;
        $cells = '';
        $lines = 1;
        foreach ($headers as $column => $unused) {
            $format = $formats[$column] ?? '';
            $value = $row[$column] ?? null;
            $style = is_int($value) || is_float($value) ? ($formatsToStyle[$format] ?? 6) : 5;
            if ($first && $style === 6 && $column === 1 && in_array($row[2] ?? '', ['USD', 'RMB'], true)) $style = 11;
            if (is_string($value)) {
                $width = max($widths[$column] - 3, 1);
                $count = 0;
                foreach (explode("\n", $value) as $line) {
                    $count += max(1, (int)ceil(report_xlsx_label_width($line) / $width));
                }
                $lines = max($lines, $count);
            }
            $cells .= report_xlsx_cell(report_xlsx_col($column + 1) . $rowNumber, $value, $style, $format);
        }
        $height = min(409, 14 * $lines + 5);
        $data .= '<row r="' . $rowNumber . '" ht="' . $height . '" customHeight="1">' . $cells . '</row>';
    }
    $endRow = 8 + max(1, count($rows));
    if (!$rows) {
        $data .= '<row r="9" ht="23" customHeight="1">' . report_xlsx_cell('B9', tx('暂无记录', 'No records'), 3) . '</row>';
        $mergeRows[] = 9;
    }
    $merges = '';
    foreach ($mergeRows as $row) $merges .= '<mergeCell ref="B' . $row . ':' . $layoutLast . $row . '"/>';
    $filter = $rows ? '<autoFilter ref="B8:' . $last . $endRow . '"/>' : '';
    return '<worksheet xmlns="' . $namespace . '"><dimension ref="A1:' . $layoutLast . $endRow . '"/>'
        . '<sheetViews><sheetView showGridLines="0" workbookViewId="0"><pane ySplit="8" topLeftCell="A9" activePane="bottomLeft" state="frozen"/>'
        . '<selection pane="bottomLeft" activeCell="B9" sqref="B9"/></sheetView></sheetViews><sheetFormatPr defaultRowHeight="15"/>'
        . '<cols>' . $cols . '</cols><sheetData>' . $data . '</sheetData>' . $filter
        . '<mergeCells count="' . count($mergeRows) . '">' . $merges . '</mergeCells></worksheet>';
}

function report_xlsx_styles(): string
{
    return <<<'XML'
<styleSheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main">
  <numFmts count="3">
    <numFmt numFmtId="164" formatCode="&quot;USD&quot; #,##0.00"/>
    <numFmt numFmtId="165" formatCode="&quot;RMB&quot; #,##0.00"/>
    <numFmt numFmtId="166" formatCode="yyyy-mm-dd"/>
  </numFmts>
  <fonts count="4">
    <font><sz val="10"/><color rgb="FF17293B"/><name val="Aptos"/></font>
    <font><b/><sz val="14"/><color rgb="FF233B50"/><name val="Aptos"/></font>
    <font><sz val="10"/><color rgb="FF546879"/><name val="Aptos"/></font>
    <font><b/><sz val="10"/><color rgb="FFFFFFFF"/><name val="Aptos"/></font>
  </fonts>
  <fills count="3">
    <fill><patternFill patternType="none"/></fill>
    <fill><patternFill patternType="gray125"/></fill>
    <fill><patternFill patternType="solid"><fgColor rgb="FF233B50"/><bgColor indexed="64"/></patternFill></fill>
  </fills>
  <borders count="3">
    <border><left/><right/><top/><bottom/><diagonal/></border>
    <border><left/><right/><top/><bottom style="thin"><color rgb="FFADC7D5"/></bottom><diagonal/></border>
    <border><left/><right/><top/><bottom style="hair"><color rgb="FFDCE5EA"/></bottom><diagonal/></border>
  </borders>
  <cellStyleXfs count="1"><xf numFmtId="0" fontId="0" fillId="0" borderId="0"/></cellStyleXfs>
  <cellXfs count="12">
    <xf numFmtId="0" fontId="0" fillId="0" borderId="0" xfId="0"/>
    <xf numFmtId="0" fontId="1" fillId="0" borderId="1" xfId="0" applyFont="1" applyBorder="1" applyAlignment="1"><alignment vertical="center"/></xf>
    <xf numFmtId="0" fontId="2" fillId="0" borderId="0" xfId="0" applyFont="1"/>
    <xf numFmtId="0" fontId="2" fillId="0" borderId="0" xfId="0" applyFont="1" applyAlignment="1"><alignment wrapText="1" vertical="center"/></xf>
    <xf numFmtId="0" fontId="3" fillId="2" borderId="0" xfId="0" applyFont="1" applyFill="1" applyAlignment="1"><alignment wrapText="1" vertical="center"/></xf>
    <xf numFmtId="0" fontId="0" fillId="0" borderId="2" xfId="0" applyBorder="1" applyAlignment="1"><alignment wrapText="1" vertical="top"/></xf>
    <xf numFmtId="0" fontId="0" fillId="0" borderId="2" xfId="0" applyBorder="1" applyAlignment="1"><alignment horizontal="right" vertical="top"/></xf>
    <xf numFmtId="164" fontId="0" fillId="0" borderId="2" xfId="0" applyNumberFormat="1" applyBorder="1" applyAlignment="1"><alignment horizontal="right" vertical="top"/></xf>
    <xf numFmtId="165" fontId="0" fillId="0" borderId="2" xfId="0" applyNumberFormat="1" applyBorder="1" applyAlignment="1"><alignment horizontal="right" vertical="top"/></xf>
    <xf numFmtId="3" fontId="0" fillId="0" borderId="2" xfId="0" applyNumberFormat="1" applyBorder="1" applyAlignment="1"><alignment horizontal="right" vertical="top"/></xf>
    <xf numFmtId="166" fontId="0" fillId="0" borderId="2" xfId="0" applyNumberFormat="1" applyBorder="1" applyAlignment="1"><alignment horizontal="left" vertical="top"/></xf>
    <xf numFmtId="4" fontId="0" fillId="0" borderId="2" xfId="0" applyNumberFormat="1" applyBorder="1" applyAlignment="1"><alignment horizontal="right" vertical="top"/></xf>
  </cellXfs>
  <cellStyles count="1"><cellStyle name="Normal" xfId="0" builtinId="0"/></cellStyles>
</styleSheet>
XML;
}
