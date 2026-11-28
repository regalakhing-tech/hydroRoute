<?php
declare(strict_types=1);
namespace App\Services;

/**
 * Small styled .xlsx writer for report exports (no zip extension needed: entries are stored uncompressed).
 * A sheet is ['name', 'title', 'subtitle', 'head' => [...], 'rows' => [[...]], 'total' => [...]|null,
 * 'money' => [col...], 'percent' => [col...], 'bars' => col|null, 'note' => string]. Money cells hold centavos.
 */
final class Xlsx
{
    private const HEAD_ROW = 4;

    public static function build(array $sheets): string
    {
        $files = [
            '[Content_Types].xml' => self::xml('<Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types"><Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/><Default Extension="xml" ContentType="application/xml"/><Override PartName="/xl/workbook.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.sheet.main+xml"/><Override PartName="/xl/styles.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.styles+xml"/>'
                . implode('', array_map(static fn (int $i): string => '<Override PartName="/xl/worksheets/sheet' . $i . '.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.worksheet+xml"/>', range(1, count($sheets)))) . '</Types>'),
            '_rels/.rels' => self::xml('<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships"><Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument" Target="xl/workbook.xml"/></Relationships>'),
            'xl/workbook.xml' => self::xml('<workbook xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main" xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships"><sheets>'
                . implode('', array_map(static fn (array $s, int $i): string => '<sheet name="' . self::e(self::sheetName($s['name'])) . '" sheetId="' . ($i + 1) . '" r:id="rId' . ($i + 1) . '"/>', $sheets, array_keys(array_values($sheets)))) . '</sheets></workbook>'),
            'xl/_rels/workbook.xml.rels' => self::xml('<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'
                . implode('', array_map(static fn (int $i): string => '<Relationship Id="rId' . $i . '" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/worksheet" Target="worksheets/sheet' . $i . '.xml"/>', range(1, count($sheets))))
                . '<Relationship Id="rId' . (count($sheets) + 1) . '" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/styles" Target="styles.xml"/></Relationships>'),
            'xl/styles.xml' => self::styles(),
        ];
        foreach (array_values($sheets) as $i => $sheet) $files['xl/worksheets/sheet' . ($i + 1) . '.xml'] = self::sheet($sheet);
        return self::zip($files);
    }

    // Style ids: 1 title, 2 subtitle, 3 header, 4-7 body (text, number, money, percent), 8-11 striped body, 12-15 total row, 16 note.
    private static function styles(): string
    {
        $border = ' borderId="1" applyBorder="1"';
        $body = static fn (int $fill, int $font): string => implode('', array_map(static fn (int $fmt): string => '<xf numFmtId="' . $fmt . '" fontId="' . $font . '" fillId="' . $fill . '"' . ' borderId="1" applyBorder="1" applyFont="1" applyFill="1" applyNumberFormat="1"' . ($fmt === 0 ? '' : ' applyAlignment="1"') . '>' . ($fmt === 0 ? '' : '<alignment horizontal="right"/>') . '</xf>', [0, 3, 164, 9]));
        return self::xml('<styleSheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main">'
            . '<numFmts count="1"><numFmt numFmtId="164" formatCode="&quot;PHP &quot;#,##0.00"/></numFmts>'
            . '<fonts count="6"><font><sz val="11"/><color rgb="FF083C53"/><name val="Calibri"/></font><font><b/><sz val="16"/><color rgb="FF00779A"/><name val="Calibri"/></font>'
            . '<font><sz val="10"/><color rgb="FF557185"/><name val="Calibri"/></font><font><b/><sz val="11"/><color rgb="FFFFFFFF"/><name val="Calibri"/></font>'
            . '<font><b/><sz val="11"/><color rgb="FF083C53"/><name val="Calibri"/></font><font><i/><sz val="10"/><color rgb="FF557185"/><name val="Calibri"/></font></fonts>'
            . '<fills count="5"><fill><patternFill patternType="none"/></fill><fill><patternFill patternType="gray125"/></fill>'
            . '<fill><patternFill patternType="solid"><fgColor rgb="FF00779A"/></patternFill></fill><fill><patternFill patternType="solid"><fgColor rgb="FFF3FAFD"/></patternFill></fill>'
            . '<fill><patternFill patternType="solid"><fgColor rgb="FFE3F4FA"/></patternFill></fill></fills>'
            . '<borders count="2"><border/><border><left style="thin"><color rgb="FFD8E9F1"/></left><right style="thin"><color rgb="FFD8E9F1"/></right><top style="thin"><color rgb="FFD8E9F1"/></top><bottom style="thin"><color rgb="FFD8E9F1"/></bottom></border></borders>'
            . '<cellStyleXfs count="1"><xf/></cellStyleXfs><cellXfs count="17"><xf/>'
            . '<xf fontId="1" applyFont="1"/><xf fontId="2" applyFont="1"/>'
            . '<xf fontId="3" fillId="2"' . $border . ' applyFont="1" applyFill="1" applyAlignment="1"><alignment vertical="center"/></xf>'
            . $body(0, 0) . $body(3, 0) . $body(4, 4)
            . '<xf fontId="5" applyFont="1"/></cellXfs><cellStyles count="1"><cellStyle name="Normal" xfId="0" builtinId="0"/></cellStyles></styleSheet>');
    }

    private static function sheet(array $s): string
    {
        $head = $s['head'];
        $cols = count($head);
        $money = array_flip($s['money'] ?? []);
        $percent = array_flip($s['percent'] ?? []);
        $all = array_merge([$head], $s['rows'], isset($s['total']) ? [$s['total']] : []);
        $widths = [];
        foreach ($all as $row) foreach (array_values($row) as $c => $v) {
            $text = isset($money[$c]) && is_numeric($v) ? number_format($v / 100, 2) . '    ' : (string) $v;
            $widths[$c] = min(48, max($widths[$c] ?? 10, mb_strlen($text) + 3));
        }
        $xml = '<worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main"><sheetViews><sheetView workbookViewId="0" showGridLines="0">'
            . '<pane ySplit="' . self::HEAD_ROW . '" topLeftCell="A' . (self::HEAD_ROW + 1) . '" activePane="bottomLeft" state="frozen"/></sheetView></sheetViews>'
            . '<cols>' . implode('', array_map(static fn (int $c): string => '<col min="' . ($c + 1) . '" max="' . ($c + 1) . '" width="' . $widths[$c] . '" customWidth="1"/>', array_keys($widths))) . '</cols><sheetData>';
        $xml .= '<row r="1" ht="24" customHeight="1">' . self::cell(0, 1, $s['title'], 1) . '</row><row r="2">' . self::cell(0, 2, $s['subtitle'], 2) . '</row>';
        $xml .= '<row r="' . self::HEAD_ROW . '" ht="20" customHeight="1">' . implode('', array_map(static fn (int $c, mixed $v): string => self::cell($c, self::HEAD_ROW, $v, 3), array_keys($head), $head)) . '</row>';
        $r = self::HEAD_ROW;
        foreach ($s['rows'] as $i => $row) $xml .= self::row(++$r, $row, $i % 2 ? 8 : 4, $money, $percent);
        $firstData = self::HEAD_ROW + 1;
        $lastData = $r;
        if (isset($s['total'])) $xml .= self::row(++$r, $s['total'], 12, $money, $percent);
        if (($s['note'] ?? '') !== '') $xml .= '<row r="' . ($r += 2) . '">' . self::cell(0, $r, $s['note'], 16) . '</row>';
        $xml .= '</sheetData><mergeCells count="2"><mergeCell ref="A1:' . self::col(max(1, $cols) - 1) . '1"/><mergeCell ref="A2:' . self::col(max(1, $cols) - 1) . '2"/></mergeCells>';
        if (isset($s['bars']) && $lastData >= $firstData) {
            $ref = self::col($s['bars']) . $firstData . ':' . self::col($s['bars']) . $lastData;
            $xml .= '<conditionalFormatting sqref="' . $ref . '"><cfRule type="dataBar" priority="1"><dataBar><cfvo type="num" val="0"/><cfvo type="max"/><color rgb="FF00779A"/></dataBar></cfRule></conditionalFormatting>';
        }
        return self::xml($xml . '<pageMargins left="0.5" right="0.5" top="0.6" bottom="0.6" header="0.3" footer="0.3"/><pageSetup orientation="landscape" fitToWidth="1" fitToHeight="0"/></worksheet>');
    }

    private static function row(int $r, array $row, int $base, array $money, array $percent): string
    {
        $out = '<row r="' . $r . '">';
        foreach (array_values($row) as $c => $v) {
            $kind = !is_int($v) && !is_float($v) ? 0 : (isset($money[$c]) ? 2 : (isset($percent[$c]) ? 3 : 1));
            $out .= self::cell($c, $r, $kind === 2 ? $v / 100 : $v, $base + $kind);
        }
        return $out . '</row>';
    }

    // Text is written as an inline string, so a value such as "=HYPERLINK(...)" is never a formula.
    private static function cell(int $c, int $r, mixed $v, int $style): string
    {
        $ref = self::col($c) . $r;
        if ($v === null || $v === '') return '<c r="' . $ref . '" s="' . $style . '"/>';
        if (is_int($v) || is_float($v)) return '<c r="' . $ref . '" s="' . $style . '"><v>' . $v . '</v></c>';
        return '<c r="' . $ref . '" s="' . $style . '" t="inlineStr"><is><t xml:space="preserve">' . self::e((string) $v) . '</t></is></c>';
    }

    private static function col(int $c): string
    {
        $name = '';
        for ($c++; $c > 0; $c = intdiv($c - 1, 26)) $name = chr(65 + ($c - 1) % 26) . $name;
        return $name;
    }

    private static function sheetName(string $name): string
    {
        return mb_substr(trim((string) preg_replace('#[\[\]:*?/\\\\]#', ' ', $name)) ?: 'Sheet', 0, 31);
    }

    private static function e(string $text): string
    {
        // XML 1.0 forbids most control characters; drop them instead of producing a file Excel refuses.
        return htmlspecialchars((string) preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F]/', '', $text), ENT_XML1 | ENT_QUOTES, 'UTF-8');
    }

    private static function xml(string $body): string
    {
        return '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>' . "\n" . $body;
    }

    /** A zip archive with stored (uncompressed) entries: enough for a valid .xlsx without ext-zip. */
    private static function zip(array $files): string
    {
        $data = '';
        $directory = '';
        [$time, $date] = [0, (1 << 5) | 1 | ((2026 - 1980) << 9)];
        foreach ($files as $name => $content) {
            $crc = crc32($content);
            $size = strlen($content);
            $offset = strlen($data);
            $data .= pack('VvvvvvVVVvv', 0x04034b50, 20, 0x0800, 0, $time, $date, $crc, $size, $size, strlen($name), 0) . $name . $content;
            $directory .= pack('VvvvvvvVVVvvvvvVV', 0x02014b50, 20, 20, 0x0800, 0, $time, $date, $crc, $size, $size, strlen($name), 0, 0, 0, 0, 0, $offset) . $name;
        }
        return $data . $directory . pack('VvvvvVVv', 0x06054b50, 0, 0, count($files), count($files), strlen($directory), strlen($data), 0);
    }
}
