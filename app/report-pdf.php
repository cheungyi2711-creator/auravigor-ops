<?php
declare(strict_types=1);

function report_pdf(array $report): string
{
    return (new ReportPdf($report))->render();
}

final class ReportPdf
{
    private const WIDTH = 842;
    private const HEIGHT = 595;
    private const LEFT = 36;
    private const TABLE_WIDTH = 770;
    private const TOP = 51;
    private const BOTTOM = 43;
    private const INK = '0.09 0.15 0.24';
    private const BLUE = '0.07 0.26 0.54';
    private const MUTED = '0.27 0.34 0.44';
    private const LINE = '0.84 0.88 0.93';

    private const HELVETICA = [
        278, 278, 355, 556, 556, 889, 667, 191, 333, 333, 389, 584, 278, 333, 278, 278,
        556, 556, 556, 556, 556, 556, 556, 556, 556, 556, 278, 278, 584, 584, 584, 556,
        1015, 667, 667, 722, 722, 667, 611, 778, 722, 278, 500, 667, 556, 833, 722, 778,
        667, 778, 722, 667, 611, 722, 667, 944, 667, 667, 611, 278, 278, 278, 469, 556,
        333, 556, 556, 500, 556, 556, 278, 556, 556, 222, 222, 500, 222, 833, 556, 556,
        556, 556, 333, 500, 278, 556, 500, 722, 500, 500, 500, 334, 260, 334, 584,
    ];

    private const HELVETICA_BOLD = [
        278, 333, 474, 556, 556, 889, 722, 238, 333, 333, 389, 584, 278, 333, 278, 278,
        556, 556, 556, 556, 556, 556, 556, 556, 556, 556, 333, 333, 584, 584, 584, 611,
        975, 722, 722, 722, 722, 667, 611, 778, 722, 278, 556, 722, 611, 833, 722, 778,
        667, 778, 722, 667, 611, 722, 667, 944, 667, 667, 611, 333, 278, 333, 584, 556,
        333, 556, 611, 556, 611, 556, 333, 611, 611, 278, 278, 556, 278, 889, 611, 611,
        611, 611, 389, 556, 333, 611, 556, 778, 556, 556, 500, 389, 280, 389, 584,
    ];

    private array $pages = [];
    private array $unicodeCodes = [];
    private string $content = '';
    private float $y = 0;

    public function __construct(private readonly array $report)
    {
    }

    public function render(): string
    {
        $this->newPage();
        foreach ($this->report['sections'] as $section) {
            $this->section($section);
        }
        $this->pages[] = $this->content;
        return $this->document();
    }

    private function newPage(): void
    {
        if ($this->content !== '') {
            $this->pages[] = $this->content;
        }
        $this->content = '';
        $this->y = self::HEIGHT - self::TOP;
        if ($this->pages) return;

        $this->fill(self::LEFT, self::HEIGHT - 37, self::TABLE_WIDTH, 3, self::BLUE);
        $this->paragraph($this->report['title'], 19, 25, self::BLUE, true);
        $this->paragraph($this->report['scope'], 12, 17, self::INK, true);
        $period = sprintf(tx('报告期间 %s 至 %s', 'Reporting period %s to %s'), $this->report['from'], $this->report['through']);
        $this->paragraph($period, 9, 13, self::MUTED);
        $this->y -= 12;
    }

    private function paragraph(string $value, float $size, float $leading, string $color, bool $bold = false): void
    {
        foreach ($this->wrap($value, self::TABLE_WIDTH, $size, $bold) as $line) {
            $this->text($line, self::LEFT, $this->y - $size, $size, $color, $bold);
            $this->y -= $leading;
        }
    }

    private function section(array $section): void
    {
        $headers = array_values($section['headers']);
        if (!$headers) return;

        $rows = $section['rows'];
        $formats = $section['formats'] ?? [];
        $title = $section['title'];
        $summary = $title === tx('汇总', 'Summary');
        $center = $summary ? [1 => true] : [];
        foreach ($formats as $column => $format) {
            if (in_array($format, ['int', 'decimal', 'usd', 'rmb', 'ratio'], true)) $center[$column] = true;
        }
        $size = count($headers) > 10 ? 8 : 9;
        $leading = $size + 4;
        $widths = $this->columnWidths($headers, $rows, $formats, $size);
        $headerCells = $this->cells($headers, $widths, $size, true);
        $headerCount = max(array_map('count', $headerCells));
        $bodyCells = function (array $row) use ($headers, $formats, $summary, $widths, $size): array {
            $values = [];
            foreach ($headers as $column => $_) {
                $format = $formats[$column] ?? '';
                if ($summary && $column === 1 && in_array($row[2] ?? '', ['USD','RMB'], true)) {
                    $format = 'decimal';
                }
                $values[] = $this->format($row[$column] ?? null, $format);
            }
            return $this->cells($values, $widths, $size);
        };
        $note = (string)($section['note'] ?? '');
        $notes = $note === '' ? [] : $this->wrap($note, self::TABLE_WIDTH, 9);
        $reserved = min(27 + count($notes) * 13 + ($headerCount + 1) * $leading + 15, 180);
        if (($section['keepTogether'] ?? false) && $rows) {
            $titleLines = count($this->wrap($title, self::TABLE_WIDTH, 13, true));
            $height = $titleLines * 18 + 4 + count($notes) * 13 + ($notes ? 4 : 0) + $headerCount * $leading + 10;
            $pageRoom = self::HEIGHT - self::TOP - self::BOTTOM;
            foreach ($rows as $row) {
                $height += max(array_map('count', $bodyCells($row))) * $leading + 10;
                if ($height > $pageRoom) break;
            }
            if ($height <= $pageRoom) $reserved = max($reserved, $height);
        }
        if ($this->y - $reserved < self::BOTTOM) {
            $this->newPage();
        }
        $this->sectionHeading($title);
        foreach ($notes as $line) {
            if ($this->y - 13 < self::BOTTOM) {
                $this->newPage();
                $this->sectionHeading($title);
            }
            $this->text($line, self::LEFT, $this->y - 9, 9, self::MUTED);
            $this->y -= 13;
        }
        if ($notes) $this->y -= 4;
        if ($this->y - ($headerCount + 1) * $leading - 14 < self::BOTTOM) {
            $this->newPage();
            $this->sectionHeading($title);
        }
        $this->row($headerCells, $widths, $size, $leading, 0, $headerCount, '0.91 0.94 0.98', true, $center);

        if (!$rows) {
            $empty = [[$this->clean(tx('本期无记录', 'No records in this period'))]];
            $this->row($empty, [self::TABLE_WIDTH], $size, $leading, 0, 1, '0.98 0.99 1');
        }
        foreach ($rows as $index => $row) {
            $cells = $bodyCells($row);
            $lineCount = max(array_map('count', $cells));
            $background = $index % 2 ? '0.97 0.98 0.99' : '1 1 1';
            $offset = 0;
            while ($offset < $lineCount) {
                $available = (int)floor(($this->y - self::BOTTOM - 10) / $leading);
                if ($available < 1 || ($offset === 0 && $lineCount > $available && $lineCount <= 5)) {
                    $this->newPage();
                    $this->sectionHeading($title);
                    $this->row($headerCells, $widths, $size, $leading, 0, $headerCount, '0.91 0.94 0.98', true, $center);
                    $available = max(1, (int)floor(($this->y - self::BOTTOM - 10) / $leading));
                }
                $shown = min($available, $lineCount - $offset);
                $this->row($cells, $widths, $size, $leading, $offset, $shown, $background, false, $center);
                $offset += $shown;
            }
        }
        $this->y -= 19;
    }

    private function sectionHeading(string $title): void
    {
        $this->paragraph($title, 13, 18, self::BLUE, true);
        $this->y -= 4;
    }

    private function format(string|int|float|null $value, string $format): string
    {
        if ($value === null || $value === '') return '-';
        return match ($format) {
            'usd', 'rmb' => is_numeric($value)
                ? strtoupper($format) . ' ' . number_format((float)$value, 2, '.', ',') : (string)$value,
            'decimal' => is_numeric($value) ? number_format((float)$value, 2, '.', ',') : (string)$value,
            'int' => is_numeric($value) ? number_format((float)$value, 0, '.', ',') : (string)$value,
            default => (string)$value,
        };
    }

    private function columnWidths(array $headers, array $rows, array $formats, int $size): array
    {
        $weights = [];
        $sampleRows = array_slice($rows, 0, 35);
        foreach ($headers as $column => $header) {
            $weight = $this->width($this->clean($header), $size, true) + 12;
            foreach ($sampleRows as $row) {
                $sample = $this->clean($this->format($row[$column] ?? null, $formats[$column] ?? ''));
                $line = explode("\n", $sample, 2)[0];
                $weight = max($weight, $this->width($line, $size) + 12);
                if ($weight >= 220) break;
            }
            $weights[] = min(220, max(51, $weight));
        }
        $total = array_sum($weights);
        return array_map(static fn(float $weight): float => self::TABLE_WIDTH * $weight / $total, $weights);
    }

    private function cells(array $values, array $widths, float $size, bool $bold = false): array
    {
        $cells = [];
        foreach ($widths as $column => $width) {
            $cells[] = $this->wrap((string)($values[$column] ?? ''), max($size, $width - 13), $size, $bold);
        }
        return $cells;
    }

    private function row(
        array $cells, array $widths, float $size, float $leading, int $offset,
        int $lines, string $background, bool $header = false, array $center = []
    ): void {
        $height = $lines * $leading + 10;
        $bottom = $this->y - $height;
        $this->fill(self::LEFT, $bottom, self::TABLE_WIDTH, $height, $background);
        $this->rule(self::LEFT, $bottom, self::LEFT + self::TABLE_WIDTH, $bottom);
        $x = self::LEFT;
        foreach ($cells as $column => $cell) {
            $width = $widths[$column];
            foreach (array_slice($cell, $offset, $lines) as $lineNumber => $line) {
                $textX = isset($center[$column])
                    ? $x + ($width - $this->width($line, $size, $header)) / 2
                    : $x + 6;
                $this->text($line, $textX, $this->y - 5 - $size - $lineNumber * $leading, $size, $header ? self::BLUE : self::INK, $header);
            }
            $x += $width;
        }
        $this->y = $bottom;
    }

    private function wrap(string $value, float $limit, float $size, bool $bold = false): array
    {
        $lines = [];
        foreach (explode("\n", $this->clean($value)) as $paragraph) {
            preg_match_all('/ +|[!-~]+|./u', $paragraph, $words);
            $line = '';
            $width = 0.0;
            foreach ($words[0] as $word) {
                $wordWidth = $this->width($word, $size, $bold);
                if ($line !== '' && $width + $wordWidth > $limit) {
                    $lines[] = rtrim($line);
                    $line = '';
                    $width = 0.0;
                }
                if ($line === '' && $word[0] === ' ') continue;
                if ($wordWidth > $limit) {
                    foreach (str_split($word) as $character) {
                        $measure = $this->width($character, $size, $bold);
                        if ($line !== '' && $width + $measure > $limit) {
                            $lines[] = $line;
                            $line = '';
                            $width = 0.0;
                        }
                        $line .= $character;
                        $width += $measure;
                    }
                } else {
                    $line .= $word;
                    $width += $wordWidth;
                }
            }
            $lines[] = rtrim($line);
        }
        return $lines;
    }

    private function clean(string $value): string
    {
        if (!preg_match('//u', $value)) {
            $value = json_decode(json_encode($value, JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR), true, 512, JSON_THROW_ON_ERROR);
        }
        $value = str_replace(["\r\n", "\r", "\t", "\xc2\xa0"], ["\n", "\n", '    ', ' '], $value);
        $value = preg_replace('/[\x00-\x08\x0b-\x1f\x7f]/', '', $value);
        return preg_replace_callback('/[\x{10000}-\x{10ffff}]/u', static function(array $match): string {
            $character = $match[0];
            $code = ((ord($character[0]) & 7) << 18) | ((ord($character[1]) & 63) << 12)
                | ((ord($character[2]) & 63) << 6) | (ord($character[3]) & 63);
            return '[U+' . strtoupper(dechex($code)) . ']';
        }, $value);
    }

    private function width(string $value, float $size, bool $bold = false): float
    {
        $widths = $bold ? self::HELVETICA_BOLD : self::HELVETICA;
        $units = 0;
        $length = strlen($value);
        for ($i = 0; $i < $length; ++$i) {
            $byte = ord($value[$i]);
            if ($byte >= 32 && $byte <= 126) {
                $units += $widths[$byte - 32];
            } elseif ($byte >= 192) {
                $units += 1000;
            }
        }
        return $units * $size / 1000;
    }

    private function text(string $text, float $x, float $y, float $size, string $color, bool $bold = false): void
    {
        preg_match_all('/[ -~]+|[^ -~]+/u', $text, $runs);
        foreach ($runs[0] as $run) {
            $isAscii = ord($run[0]) < 128;
            $font = $isAscii ? ($bold ? 'F2' : 'F1') : 'F3';
            $hex = $isAscii ? bin2hex($run) : $this->unicodeHex($run);
            $this->content .= sprintf("BT /%s %.2F Tf %s rg 1 0 0 1 %.2F %.2F Tm <%s> Tj ET\n", $font, $size, $color, $x, $y, $hex);
            $x += $this->width($run, $size, $bold);
        }
    }

    private function unicodeHex(string $value): string
    {
        $length = strlen($value);
        $hex = '';
        for ($i = 0; $i < $length;) {
            $first = ord($value[$i++]);
            if ($first < 224) {
                $point = (($first & 31) << 6) | (ord($value[$i++]) & 63);
            } else {
                $point = (($first & 15) << 12) | ((ord($value[$i++]) & 63) << 6) | (ord($value[$i++]) & 63);
            }
            $code = sprintf('%04X', $point);
            $this->unicodeCodes[$code] = $code;
            $hex .= $code;
        }
        return $hex;
    }

    private function fill(float $x, float $y, float $width, float $height, string $color): void
    {
        $this->content .= sprintf("q %s rg %.2F %.2F %.2F %.2F re f Q\n", $color, $x, $y, $width, $height);
    }

    private function rule(float $x, float $y, float $right, float $bottom): void
    {
        $this->content .= sprintf("q %s RG 0.45 w %.2F %.2F m %.2F %.2F l S Q\n", self::LINE, $x, $y, $right, $bottom);
    }

    private function stream(string $bytes): string
    {
        $compressed = function_exists('gzcompress') ? gzcompress($bytes, 5) : false;
        $attributes = $compressed === false ? '' : ' /Filter /FlateDecode';
        if ($compressed !== false) $bytes = $compressed;
        return '<< /Length ' . strlen($bytes) . $attributes . ">>\nstream\n" . $bytes . "\nendstream";
    }

    private function cmap(): string
    {
        $mapping = "/CIDInit /ProcSet findresource begin\n12 dict begin\nbegincmap\n"
            . "/CIDSystemInfo << /Registry (Adobe) /Ordering (UCS) /Supplement 0 >> def\n"
            . "/CMapName /AuraReportUCS def\n/CMapType 2 def\n1 begincodespacerange\n<0000> <FFFF>\nendcodespacerange\n";
        foreach (array_chunk($this->unicodeCodes, 100) as $codes) {
            $mapping .= count($codes) . " beginbfchar\n";
            foreach ($codes as $code) $mapping .= "<$code> <$code>\n";
            $mapping .= "endbfchar\n";
        }
        return $mapping . "endcmap\nCMapName currentdict /CMap defineresource pop\nend\nend\n";
    }

    private function document(): string
    {
        $lang = tx('zh-CN', 'en');
        $objects = [
            1 => "<< /Type /Catalog /Pages 2 0 R /Lang ($lang) >>",
            2 => '',
            3 => '<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica /Encoding /WinAnsiEncoding >>',
            4 => '<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica-Bold /Encoding /WinAnsiEncoding >>',
            5 => '<< /Type /Font /Subtype /Type0 /BaseFont /STSong-Light /Encoding /UniGB-UCS2-H /DescendantFonts [6 0 R] /ToUnicode 7 0 R >>',
            6 => '<< /Type /Font /Subtype /CIDFontType0 /BaseFont /STSong-Light /CIDSystemInfo << /Registry (Adobe) /Ordering (GB1) /Supplement 2 >> '
                . '/DW 1000 /FontDescriptor << /Type /FontDescriptor /FontName /STSong-Light /Flags 6 /FontBBox [-25 -254 1000 880] '
                . '/Ascent 752 /Descent -271 /CapHeight 737 /ItalicAngle 0 /StemV 58 >> >>',
            7 => '',
        ];
        $kids = [];
        $count = count($this->pages);
        foreach ($this->pages as $index => $body) {
            $this->content = $body;
            $this->rule(self::LEFT, 32, self::LEFT + self::TABLE_WIDTH, 32);
            $footer = sprintf(tx('第 %d / %d 页', 'Page %d / %d'), $index + 1, $count);
            $this->text($footer, self::LEFT + self::TABLE_WIDTH - $this->width($footer, 9), 18, 9, self::MUTED);
            $page = count($objects) + 1;
            $contents = $page + 1;
            $kids[] = "$page 0 R";
            $objects[$page] = '<< /Type /Page /Parent 2 0 R /MediaBox [0 0 ' . self::WIDTH . ' ' . self::HEIGHT . ']'
                . " /Resources << /Font << /F1 3 0 R /F2 4 0 R /F3 5 0 R >> >> /Contents $contents 0 R >>";
            $objects[$contents] = $this->stream($this->content);
        }
        $objects[2] = '<< /Type /Pages /Count ' . $count . ' /Kids [' . implode(' ', $kids) . '] >>';
        $objects[7] = $this->stream($this->cmap());

        $pdf = "%PDF-1.4\n%\xe2\xe3\xcf\xd3\n";
        $offsets = ["0000000000 65535 f \n"];
        foreach ($objects as $id => $object) {
            $offsets[] = sprintf("%010d 00000 n \n", strlen($pdf));
            $pdf .= "$id 0 obj\n$object\nendobj\n";
        }
        $xref = strlen($pdf);
        $length = count($offsets);
        return $pdf . "xref\n0 $length\n" . implode('', $offsets)
            . "trailer\n<< /Size $length /Root 1 0 R >>\nstartxref\n$xref\n%%EOF\n";
    }
}
