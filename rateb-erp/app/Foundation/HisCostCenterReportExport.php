<?php
declare(strict_types=1);

namespace Rateb\App\Foundation;

use Rateb\App\Lib\HrLetterPdf\TtfCmap;

/** Labels and file output for the HIS cost center report. */
final class HisCostCenterReportExport
{
    public static function money(int $cents): string
    {
        return number_format($cents / 100, 2);
    }

    public static function localized(array $row, string $en, string $ar): string
    {
        $arabic = trim((string) ($row[$ar] ?? ''));

        return self::rtl() && $arabic !== '' ? $arabic : (string) ($row[$en] ?? '');
    }

    public static function rtl(): bool
    {
        return str_starts_with(strtolower(function_exists('rateb_locale') ? (string) rateb_locale() : 'ar'), 'ar');
    }

    public static function facilityLabel(array $row): string
    {
        return (string) ($row['facility_name'] ?? '') !== '' ? (string) $row['facility_name'] : __('his_ccr_company_wide');
    }

    public static function departmentLabel(array $row): string
    {
        if ((string) ($row['department_name'] ?? '') !== '') {
            return (string) $row['department_name'];
        }

        return (int) ($row['shared_units'] ?? 0) > 1 ? __('his_ccr_shared') : __('his_ccr_unmapped');
    }

    public static function unitLabel(array $row): string
    {
        if ((int) ($row['shared_units'] ?? 0) > 1) {
            return __('his_ccr_shared') . ' (' . (int) $row['shared_units'] . ')';
        }
        if ((int) ($row['unit_id'] ?? 0) < 1) {
            return __('his_ccr_unmapped');
        }

        return self::localized($row, 'unit_name', 'unit_name_ar') . ' - ' . __('his_facility_type_' . (string) $row['unit_type']);
    }

    public static function centerLabel(array $row): string
    {
        return self::localized($row, 'cost_center_name', 'cost_center_name_ar') . ' (' . (string) $row['cost_center_code'] . ')';
    }

    public static function groupLabel(array $group, string $kind, bool $multi): string
    {
        $name = (string) $group['name'];
        if ($name === '') {
            $name = $kind === 'facility' ? __('his_ccr_company_wide') : __('his_ccr_unmapped_or_shared');
        }

        return $multi && $kind !== 'company' ? $name . ' - ' . (string) $group['company_name'] : $name;
    }

    public static function rangeLabel(array $range): string
    {
        if ($range['from'] === null && $range['to'] === null) {
            return __('his_ccr_all_dates');
        }

        return ($range['from'] ?? '...') . ' - ' . ($range['to'] ?? '...');
    }

    /**
     * @return list<array{title:string, headers:list<string>, rows:list<list<string|int|float>>, money:list<int>}>
     */
    public static function sections(array $report, bool $multi): array
    {
        $amounts = [__('his_ccr_revenue'), __('his_ccr_expense'), __('his_ccr_net')];
        $values = static fn (array $r): array => [$r['revenue'] / 100, $r['expense'] / 100, $r['net'] / 100];
        if ($report['detail'] !== null) {
            $row = $report['detail']['row'];
            $lines = [];
            foreach ($report['detail']['lines'] as $line) {
                $lines[] = [
                    (string) $line['entry_date'],
                    (string) $line['entry_no'],
                    self::localized($line, 'account_name', 'account_name_ar') . ' (' . $line['account_code'] . ')',
                    trim((string) ($line['memo'] ?? '')) !== '' ? (string) $line['memo'] : self::localized($line, 'description', 'description_ar'),
                    $line['revenue'] / 100,
                    $line['expense'] / 100,
                ];
            }
            $lines[] = [__('his_ccr_total'), '', '', '', $row['revenue'] / 100, $row['expense'] / 100];

            return [[
                'title' => self::centerLabel($row) . ' / ' . self::facilityLabel($row),
                'headers' => [__('date'), __('his_ccr_entry'), __('account'), __('description'), __('his_ccr_revenue'), __('his_ccr_expense')],
                'rows' => $lines,
                'money' => [4, 5],
            ]];
        }

        $main = [];
        foreach ($report['rows'] as $row) {
            $main[] = array_merge([
                $row['company_name'],
                self::facilityLabel($row),
                $row['branch_code'],
                self::departmentLabel($row),
                self::unitLabel($row),
                self::centerLabel($row),
            ], $values($row));
        }
        $main[] = array_merge([__('his_ccr_total'), '', '', '', '', ''], $values($report['totals']));
        $sections = [[
            'title' => __('his_ccr_results'),
            'headers' => array_merge([
                __('his_cc_map_company'), __('his_cc_map_facility'), __('his_ccr_branch'),
                __('his_ccr_department'), __('his_cc_map_unit'), __('cost_center'),
            ], $amounts),
            'rows' => $main,
            'money' => [6, 7, 8],
        ]];
        $comparisons = ['facility' => 'by_facility', 'department' => 'by_department'];
        if ($multi) {
            $comparisons = ['company' => 'by_company'] + $comparisons;
        }
        foreach ($comparisons as $kind => $key) {
            $rows = [];
            foreach ($report[$key] as $group) {
                $rows[] = array_merge([self::groupLabel($group, $kind, $multi)], $values($group), [
                    $group['revenue_share'] . '%',
                    $group['expense_share'] . '%',
                    $group['margin'] === null ? '-' : $group['margin'] . '%',
                ]);
            }
            $sections[] = [
                'title' => __('his_ccr_compare_' . $kind),
                'headers' => array_merge([__('name')], $amounts, [__('his_ccr_revenue_share'), __('his_ccr_expense_share'), __('his_ccr_margin')]),
                'rows' => $rows,
                'money' => [1, 2, 3],
            ];
        }

        return $sections;
    }

    public static function xlsx(string $title, string $subtitle, array $sections): string
    {
        $xml = '';
        $index = 0;
        $add = static function (array $cells, int $style = 0) use (&$xml, &$index): void {
            $index++;
            $xml .= '<row r="' . $index . '">';
            foreach (array_values($cells) as $i => $cell) {
                $ref = chr(65 + $i) . $index;
                if (is_int($cell) || is_float($cell)) {
                    $xml .= '<c r="' . $ref . '" s="2"><v>' . number_format((float) $cell, 2, '.', '') . '</v></c>';
                } else {
                    $text = preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F]/', '', (string) $cell) ?? '';
                    $xml .= '<c r="' . $ref . '" t="inlineStr"' . ($style ? ' s="' . $style . '"' : '') . '><is><t xml:space="preserve">'
                        . htmlspecialchars($text, ENT_XML1 | ENT_SUBSTITUTE, 'UTF-8') . '</t></is></c>';
                }
            }
            $xml .= '</row>';
        };
        $add([$title], 1);
        $add([$subtitle]);
        foreach ($sections as $section) {
            $add([]);
            $add([$section['title']], 1);
            $add($section['headers'], 1);
            foreach ($section['rows'] as $row) {
                $add($row);
            }
        }
        $head = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>';
        $ns = 'http://schemas.openxmlformats.org/spreadsheetml/2006/main';
        $rel = 'http://schemas.openxmlformats.org/officeDocument/2006/relationships';
        $pkg = 'http://schemas.openxmlformats.org/package/2006/relationships';
        $sheet = $head . '<worksheet xmlns="' . $ns . '"><sheetViews><sheetView workbookViewId="0"' . (self::rtl() ? ' rightToLeft="1"' : '') . '/></sheetViews>'
            . '<cols><col min="1" max="9" width="22" customWidth="1"/></cols><sheetData>' . $xml . '</sheetData></worksheet>';

        return self::zip([
            '[Content_Types].xml' => $head . '<Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types">'
                . '<Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/>'
                . '<Default Extension="xml" ContentType="application/xml"/>'
                . '<Override PartName="/xl/workbook.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.sheet.main+xml"/>'
                . '<Override PartName="/xl/worksheets/sheet1.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.worksheet+xml"/>'
                . '<Override PartName="/xl/styles.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.styles+xml"/></Types>',
            '_rels/.rels' => $head . '<Relationships xmlns="' . $pkg . '"><Relationship Id="rId1" Type="' . $rel . '/officeDocument" Target="xl/workbook.xml"/></Relationships>',
            'xl/workbook.xml' => $head . '<workbook xmlns="' . $ns . '" xmlns:r="' . $rel . '"><sheets><sheet name="Report" sheetId="1" r:id="rId1"/></sheets></workbook>',
            'xl/_rels/workbook.xml.rels' => $head . '<Relationships xmlns="' . $pkg . '"><Relationship Id="rId1" Type="' . $rel . '/worksheet" Target="worksheets/sheet1.xml"/>'
                . '<Relationship Id="rId2" Type="' . $rel . '/styles" Target="styles.xml"/></Relationships>',
            'xl/styles.xml' => $head . '<styleSheet xmlns="' . $ns . '">'
                . '<fonts count="2"><font><sz val="11"/><name val="Calibri"/></font><font><b/><sz val="11"/><name val="Calibri"/></font></fonts>'
                . '<fills count="2"><fill><patternFill patternType="none"/></fill><fill><patternFill patternType="gray125"/></fill></fills>'
                . '<borders count="1"><border><left/><right/><top/><bottom/><diagonal/></border></borders>'
                . '<cellStyleXfs count="1"><xf numFmtId="0" fontId="0" fillId="0" borderId="0"/></cellStyleXfs>'
                . '<cellXfs count="3"><xf numFmtId="0" fontId="0" fillId="0" borderId="0" xfId="0"/>'
                . '<xf numFmtId="0" fontId="1" fillId="0" borderId="0" xfId="0" applyFont="1"/>'
                . '<xf numFmtId="4" fontId="0" fillId="0" borderId="0" xfId="0" applyNumberFormat="1"/></cellXfs></styleSheet>',
            'xl/worksheets/sheet1.xml' => $sheet,
        ]);
    }

    /** @param array<string, string> $files */
    private static function zip(array $files): string
    {
        $body = '';
        $directory = '';
        foreach ($files as $name => $data) {
            $crc = crc32($data);
            $deflated = gzdeflate($data);
            $common = pack('vvvvvVVVvv', 20, 0, 8, 0, 0x21, $crc, strlen($deflated), strlen($data), strlen($name), 0);
            $directory .= "PK\x01\x02" . pack('v', 20) . $common . pack('vvvVV', 0, 0, 0, 0, strlen($body)) . $name;
            $body .= "PK\x03\x04" . $common . $name . $deflated;
        }

        return $body . $directory . "PK\x05\x06" . pack('vvvvVVv', 0, 0, count($files), count($files), strlen($directory), strlen($body), 0);
    }

    public static function pdf(string $title, string $subtitle, array $sections): string
    {
        $font = (string) file_get_contents(dirname(__DIR__) . '/Lib/HrLetterPdf/fonts/NotoNaskhArabic-Regular.ttf');
        $writer = new self(new TtfCmap($font), $font);
        $rtl = self::rtl();
        $width = 842.0;
        $height = 595.0;
        $margin = 30.0;
        $usable = $width - 2 * $margin;
        $pages = [];
        $page = '';
        $y = $height - $margin;
        $newPage = static function () use (&$pages, &$page, &$y, $height, $margin, $writer, $title, $subtitle, $width, $rtl, $usable): void {
            if ($page !== '') {
                $pages[] = $page;
            }
            $y = $height - $margin - 14;
            $page = $writer->text($title, $margin, $y, $usable, 14, $rtl);
            $y -= 16;
            $page .= $writer->text($subtitle, $margin, $y, $usable, 9, $rtl);
            $y -= 18;
        };
        $newPage();
        foreach ($sections as $section) {
            $count = count($section['headers']);
            $weights = [];
            for ($i = 0; $i < $count; $i++) {
                $weights[] = $count === 7 && $i === 0 ? 2.4 : (in_array($i, $section['money'], true) ? 0.8 : 1.0);
            }
            $scale = $usable / array_sum($weights);
            $drawRow = static function (array $cells, bool $header) use (&$page, &$y, $writer, $weights, $scale, $margin, $width, $rtl, $section): void {
                if ($header) {
                    $page .= sprintf("0.9 0.93 0.98 rg %.2F %.2F %.2F 16 re f 0 g\n", $margin, $y - 4, $width - 2 * $margin);
                }
                $offset = 0.0;
                foreach (array_values($cells) as $i => $cell) {
                    $colWidth = $weights[$i] * $scale;
                    $x = $rtl ? $width - $margin - $offset - $colWidth : $margin + $offset;
                    $offset += $colWidth;
                    $isMoney = in_array($i, $section['money'], true);
                    $text = is_string($cell) ? $cell : number_format((float) $cell, 2);
                    $page .= $writer->text($text, $x + 2, $y, $colWidth - 4, 8, $isMoney ? true : $rtl);
                }
                $page .= sprintf("0.8 G 0.4 w %.2F %.2F m %.2F %.2F l S\n", $margin, $y - 4, $width - $margin, $y - 4);
                $y -= 16;
            };
            if ($y < 90) {
                $newPage();
            }
            $page .= $writer->text($section['title'], $margin, $y, $usable, 11, $rtl);
            $y -= 18;
            $drawRow($section['headers'], true);
            foreach ($section['rows'] as $row) {
                if ($y < $margin + 10) {
                    $newPage();
                    $drawRow($section['headers'], true);
                }
                $drawRow($row, false);
            }
            $y -= 12;
        }
        $pages[] = $page;

        return $writer->document($pages, $width, $height);
    }

    /** @var array<string, int> */
    private array $tables = [];

    /** @var array<int, int> */
    private array $used = [];

    private function __construct(private TtfCmap $cmap, private string $font)
    {
        $count = unpack('n', substr($font, 4, 2))[1];
        for ($i = 0; $i < $count; $i++) {
            $this->tables[substr($font, 12 + $i * 16, 4)] = unpack('N', substr($font, 20 + $i * 16, 4))[1];
        }
    }

    private function glyphWidth(int $gid): int
    {
        $units = unpack('n', substr($this->font, $this->tables['head'] + 18, 2))[1];
        $metrics = unpack('n', substr($this->font, $this->tables['hhea'] + 34, 2))[1];
        $advance = unpack('n', substr($this->font, $this->tables['hmtx'] + min($gid, $metrics - 1) * 4, 2))[1];

        return (int) round($advance * 1000 / $units);
    }

    private static function latinWidth(string $ch): int
    {
        if (ctype_digit($ch)) {
            return 556;
        }

        return match (true) {
            $ch === ' ', $ch === ',', $ch === '.', $ch === '/', $ch === ':' => 278,
            $ch === '-' => 333,
            str_contains('iljI|\'', $ch) => 240,
            str_contains('mwMW%', $ch) => 850,
            ctype_upper($ch) => 680,
            default => 540,
        };
    }

    /** @return list<array{0:bool, 1:string, 2:int}> */
    private function runs(string $text): array
    {
        $visual = self::visual($text);
        $runs = [];
        foreach (preg_split('//u', $visual, -1, PREG_SPLIT_NO_EMPTY) ?: [] as $ch) {
            $cp = mb_ord($ch, 'UTF-8');
            $gid = $cp > 127 ? $this->cmap->glyphId($cp) : 0;
            if ($gid > 0) {
                $this->used[$gid] = $cp;
                $runs[] = [true, sprintf('%04X', $gid), $this->glyphWidth($gid)];
                continue;
            }
            $latin = $cp >= 32 && $cp < 127 ? $ch : (['–' => '-', '—' => '-', '’' => "'", '…' => '.'][$ch] ?? '?');
            $runs[] = [false, $latin, self::latinWidth($latin)];
        }

        return $runs;
    }

    private function text(string $text, float $x, float $y, float $max, float $size, bool $alignRight): string
    {
        $text = trim(preg_replace('/\s+/u', ' ', $text) ?? '');
        if ($text === '') {
            return '';
        }
        $glyphs = $this->runs($text);
        $measure = static fn (array $g): float => array_sum(array_column($g, 2)) * $size / 1000;
        if ($measure($glyphs) > $max) {
            $length = mb_strlen($text);
            do {
                $length = max(1, (int) floor($length * 0.9));
                $glyphs = $this->runs(mb_substr($text, 0, $length) . '..');
            } while ($length > 1 && $measure($glyphs) > $max);
        }
        if ($alignRight) {
            $x += $max - $measure($glyphs);
        }
        $out = sprintf("BT %.2F %.2F Td\n", $x, $y);
        $current = null;
        $buffer = '';
        $flush = static function () use (&$out, &$buffer, &$current, $size): void {
            if ($buffer === '') {
                return;
            }
            $out .= $current
                ? sprintf("/F2 %.2F Tf <%s> Tj\n", $size, $buffer)
                : sprintf("/F1 %.2F Tf (%s) Tj\n", $size, strtr($buffer, ['\\' => '\\\\', '(' => '\\(', ')' => '\\)']));
            $buffer = '';
        };
        foreach ($glyphs as [$arabic, $glyph]) {
            if ($arabic !== $current) {
                $flush();
                $current = $arabic;
            }
            $buffer .= $glyph;
        }
        $flush();

        return $out . "ET\n";
    }

    /** Shape Arabic letters and return characters in left-to-right drawing order. */
    public static function visual(string $text): string
    {
        if (!preg_match('/\p{Arabic}/u', $text)) {
            return $text;
        }
        $text = preg_replace('/[\x{064B}-\x{065F}\x{0670}]/u', '', $text) ?? $text;
        $chars = preg_split('//u', $text, -1, PREG_SPLIT_NO_EMPTY) ?: [];
        $forms = self::forms();
        $shaped = [];
        $n = count($chars);
        for ($i = 0; $i < $n; $i++) {
            $ch = $chars[$i];
            if (!isset($forms[$ch])) {
                $shaped[] = $ch;
                continue;
            }
            $prev = $chars[$i - 1] ?? '';
            $next = $chars[$i + 1] ?? '';
            $joinsPrev = isset($forms[$prev]) && $forms[$prev][1] === 4;
            $lamAlef = ['آ' => 0xFEF5, 'أ' => 0xFEF7, 'إ' => 0xFEF9, 'ا' => 0xFEFB];
            if ($ch === 'ل' && isset($lamAlef[$next])) {
                $shaped[] = mb_chr($lamAlef[$next] + ($joinsPrev ? 1 : 0), 'UTF-8');
                $i++;
                continue;
            }
            [$base, $count] = $forms[$ch];
            $joinsNext = $count === 4 && isset($forms[$next]) && $forms[$next][1] > 1;
            $offset = match (true) {
                $count === 1 => 0,
                $joinsPrev && $joinsNext => 3,
                $joinsNext => 2,
                $joinsPrev => 1,
                default => 0,
            };
            $shaped[] = mb_chr($base + $offset, 'UTF-8');
        }
        preg_match_all('/-?[A-Za-z0-9](?:[A-Za-z0-9.,:%\/_\- ]*[A-Za-z0-9%])?|./us', implode('', $shaped), $m);
        $tokens = array_reverse(array_map(static fn (string $t): string => ['(' => ')', ')' => '(', '[' => ']', ']' => '['][$t] ?? $t, $m[0]));

        return implode('', $tokens);
    }

    /** @return array<string, array{0:int, 1:int}> */
    private static function forms(): array
    {
        static $forms = null;
        if ($forms !== null) {
            return $forms;
        }
        $forms = [];
        $cp = 0xFE80;
        foreach ([['ء', 1], ['آ', 2], ['أ', 2], ['ؤ', 2], ['إ', 2], ['ئ', 4], ['ا', 2], ['ب', 4], ['ة', 2], ['ت', 4], ['ث', 4],
            ['ج', 4], ['ح', 4], ['خ', 4], ['د', 2], ['ذ', 2], ['ر', 2], ['ز', 2], ['س', 4], ['ش', 4], ['ص', 4], ['ض', 4],
            ['ط', 4], ['ظ', 4], ['ع', 4], ['غ', 4], ['ف', 4], ['ق', 4], ['ك', 4], ['ل', 4], ['م', 4], ['ن', 4], ['ه', 4],
            ['و', 2], ['ى', 2], ['ي', 4]] as [$letter, $count]) {
            $forms[$letter] = [$cp, $count];
            $cp += $count;
        }

        return $forms;
    }

    /** @param list<string> $pages */
    private function document(array $pages, float $width, float $height): string
    {
        $stream = static fn (string $data, string $extra = ''): string => '<< /Length ' . strlen($data) . $extra . " >>\nstream\n" . $data . "\nendstream";
        ksort($this->used);
        $widths = '';
        $map = [];
        foreach ($this->used as $gid => $cp) {
            $widths .= $gid . ' [' . $this->glyphWidth($gid) . '] ';
            $map[] = sprintf('<%04X> <%04X>', $gid, $cp);
        }
        $cmap = "/CIDInit /ProcSet findresource begin\n12 dict begin\nbegincmap\n/CIDSystemInfo << /Registry (Adobe) /Ordering (UCS) /Supplement 0 >> def\n"
            . "/CMapName /Adobe-Identity-UCS def\n/CMapType 2 def\n1 begincodespacerange\n<0000> <FFFF>\nendcodespacerange\n";
        foreach (array_chunk($map, 100) as $chunk) {
            $cmap .= count($chunk) . " beginbfchar\n" . implode("\n", $chunk) . "\nendbfchar\n";
        }
        $cmap .= "endcmap\nCMapName currentdict /CMap defineresource pop\nend\nend";

        $objects = [
            1 => '<< /Type /Catalog /Pages 2 0 R >>',
            3 => '<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica /Encoding /WinAnsiEncoding >>',
            4 => '<< /Type /Font /Subtype /Type0 /BaseFont /NotoNaskhArabic /Encoding /Identity-H /DescendantFonts [5 0 R] /ToUnicode 8 0 R >>',
            5 => '<< /Type /Font /Subtype /CIDFontType2 /BaseFont /NotoNaskhArabic /CIDSystemInfo << /Registry (Adobe) /Ordering (Identity) /Supplement 0 >> '
                . '/FontDescriptor 6 0 R /DW 600 /W [' . $widths . '] /CIDToGIDMap /Identity >>',
            6 => '<< /Type /FontDescriptor /FontName /NotoNaskhArabic /Flags 32 /FontBBox [-1000 -600 2000 1400] /ItalicAngle 0 /Ascent 1000 /Descent -400 /CapHeight 700 /StemV 80 /FontFile2 7 0 R >>',
            7 => $stream(gzcompress($this->font), ' /Filter /FlateDecode /Length1 ' . strlen($this->font)),
            8 => $stream($cmap),
        ];
        $kids = [];
        $next = 9;
        foreach ($pages as $content) {
            $kids[] = $next . ' 0 R';
            $objects[$next] = sprintf('<< /Type /Page /Parent 2 0 R /MediaBox [0 0 %.2F %.2F] /Resources << /Font << /F1 3 0 R /F2 4 0 R >> >> /Contents %d 0 R >>', $width, $height, $next + 1);
            $objects[$next + 1] = $stream(gzcompress($content), ' /Filter /FlateDecode');
            $next += 2;
        }
        $objects[2] = '<< /Type /Pages /Kids [' . implode(' ', $kids) . '] /Count ' . count($kids) . ' >>';
        ksort($objects);
        $pdf = "%PDF-1.4\n";
        $offsets = '';
        foreach ($objects as $id => $object) {
            $offsets .= sprintf("%010d 00000 n \n", strlen($pdf));
            $pdf .= "{$id} 0 obj\n{$object}\nendobj\n";
        }
        $xref = strlen($pdf);

        return $pdf . "xref\n0 {$next}\n0000000000 65535 f \n{$offsets}trailer\n<< /Size {$next} /Root 1 0 R >>\nstartxref\n{$xref}\n%%EOF";
    }
}
