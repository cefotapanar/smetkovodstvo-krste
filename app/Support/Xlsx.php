<?php

namespace App\Support;

use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Пишување .xlsx БЕЗ надворешна библиотека (vendor е закачен во git).
 *
 * .xlsx е ZIP со неколку XML датотеки внатре. Тука се пишува само она што
 * му треба на еден извештај: наслов, заглавие на колони, редови и подвлечени
 * збирови. Броевите се запишуваат како БРОЕВИ (не текст), за да може Excel
 * да собира и сортира.
 *
 * Спротивното (читање) е во {@see Spreadsheet}.
 */
final class Xlsx
{
    /** Стилови по индекс во cellXfs (види styles()). */
    private const S_NORMAL = 0;
    private const S_BOLD   = 1;
    private const S_MONEY  = 2;
    private const S_MONEY_BOLD = 3;
    private const S_TITLE  = 4;
    private const S_DATE   = 5;

    /**
     * Download-одговор со .xlsx.
     *
     * @param  array{title?:string, meta?:array<string,string>, head?:array<int,string>, rows?:array<int,array<int,mixed>>, foot?:array<int,array<int,mixed>>}  $spec
     */
    public static function download(string $filename, array $spec): StreamedResponse
    {
        $xml = self::build($spec);

        return response()->streamDownload(function () use ($xml) {
            echo $xml;
        }, self::safeName($filename) . '.xlsx', [
            'Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
        ]);
    }

    /** Готовите бајти на .xlsx (за прилог во е-пошта и сл.). */
    public static function build(array $spec): string
    {
        $sheet = self::sheetXml($spec);

        $tmp = tempnam(sys_get_temp_dir(), 'xls');
        $zip = new \ZipArchive();
        $zip->open($tmp, \ZipArchive::CREATE | \ZipArchive::OVERWRITE);

        $zip->addFromString('[Content_Types].xml', self::contentTypes());
        $zip->addFromString('_rels/.rels', self::rootRels());
        $zip->addFromString('xl/workbook.xml', self::workbook($spec['sheet'] ?? $spec['title'] ?? 'Извештај'));
        $zip->addFromString('xl/_rels/workbook.xml.rels', self::workbookRels());
        $zip->addFromString('xl/styles.xml', self::styles());
        $zip->addFromString('xl/worksheets/sheet1.xml', $sheet);
        $zip->close();

        $bytes = (string) file_get_contents($tmp);
        @unlink($tmp);

        return $bytes;
    }

    /** Редовите на листот. */
    private static function sheetXml(array $spec): string
    {
        $head = $spec['head'] ?? [];
        $cols = max(count($head), 1);
        // `celi_broevi` — цел број се пишува без „#,##0.00“ (5, не 5,00): количини
        // во калеми. Само кога е побарано — постојните извештаи остануваат исти.
        $celi = ! empty($spec['celi_broevi']);

        $rows = [];
        $r = 0;

        if (! empty($spec['title'])) {
            $rows[] = self::row(++$r, [$spec['title']], self::S_TITLE);
            $r++;   // празен ред под насловот
        }
        foreach ($spec['meta'] ?? [] as $label => $value) {
            $rows[] = self::row(++$r, [$label . ':', $value], self::S_NORMAL);
        }
        if (! empty($spec['meta'])) {
            $r++;
        }

        $headRow = 0;
        if ($head) {
            $headRow = ++$r;
            $rows[] = self::row($headRow, $head, self::S_BOLD);
        }
        // `bold` — наслови на групи и подзбирови среде табелата (извештај по денови).
        $bold = array_flip(array_map('intval', (array) ($spec['bold'] ?? [])));
        foreach (array_values($spec['rows'] ?? []) as $i => $line) {
            $rows[] = self::row(++$r, $line, isset($bold[$i]) ? self::S_BOLD : self::S_NORMAL, $celi);
        }
        foreach ($spec['foot'] ?? [] as $line) {
            $rows[] = self::row(++$r, $line, self::S_BOLD, $celi);
        }

        $freeze = $headRow ? '<sheetViews><sheetView workbookViewId="0"><pane ySplit="' . $headRow
            . '" topLeftCell="A' . ($headRow + 1) . '" activePane="bottomLeft" state="frozen"/></sheetView></sheetViews>' : '';

        return '<?xml version="1.0" encoding="UTF-8"?>'
            . '<worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main">'
            . $freeze
            . self::colsXml($spec, $cols)
            . '<sheetData>' . implode('', $rows) . '</sheetData>'
            . '</worksheet>';
    }

    /** Ширина на колоните — според најдолгата вредност во неа. */
    private static function colsXml(array $spec, int $cols): string
    {
        $width = [];
        foreach (array_merge([$spec['head'] ?? []], $spec['rows'] ?? [], $spec['foot'] ?? []) as $line) {
            foreach (array_values((array) $line) as $i => $v) {
                if ($v instanceof XlsxDate) {
                    $len = 10;
                } else {
                    $len = mb_strlen(is_float($v) || is_int($v) ? number_format((float) $v, 2, '.', '') : (string) $v);
                }
                $width[$i] = max($width[$i] ?? 8, min(60, $len + 2));
            }
        }

        $out = '';
        foreach ($width as $i => $w) {
            $out .= '<col min="' . ($i + 1) . '" max="' . ($i + 1) . '" width="' . $w . '" customWidth="1"/>';
        }

        return $out ? '<cols>' . $out . '</cols>' : '';
    }

    /** @param array<int,mixed> $values */
    private static function row(int $n, array $values, int $style, bool $celi = false): string
    {
        $cells = '';
        foreach (array_values($values) as $i => $v) {
            if ($v === null || $v === '') {
                continue;
            }
            $ref = self::colLetter($i) . $n;

            if ($v instanceof XlsxDate) {
                $cells .= '<c r="' . $ref . '" s="' . self::S_DATE . '"><v>' . $v->serial() . '</v></c>';
                continue;
            }

            if ($celi && is_int($v)) {
                $cells .= '<c r="' . $ref . '" s="' . $style . '"><v>' . $v . '</v></c>';
                continue;
            }

            if (is_int($v) || is_float($v)) {
                $s = $style === self::S_BOLD ? self::S_MONEY_BOLD : self::S_MONEY;
                $cells .= '<c r="' . $ref . '" s="' . $s . '"><v>' . rtrim(rtrim(number_format((float) $v, 4, '.', ''), '0'), '.') . '</v></c>';
                continue;
            }

            $cells .= '<c r="' . $ref . '" s="' . $style . '" t="inlineStr"><is><t xml:space="preserve">'
                . htmlspecialchars((string) $v, ENT_XML1 | ENT_QUOTES, 'UTF-8') . '</t></is></c>';
        }

        return '<row r="' . $n . '">' . $cells . '</row>';
    }

    private static function colLetter(int $i): string
    {
        $s = '';
        $i++;
        while ($i > 0) {
            $mod = ($i - 1) % 26;
            $s = chr(65 + $mod) . $s;
            $i = (int) (($i - $mod) / 26);
        }

        return $s;
    }

    private static function styles(): string
    {
        return '<?xml version="1.0" encoding="UTF-8"?>'
            . '<styleSheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main">'
            . '<numFmts count="2"><numFmt numFmtId="164" formatCode="#,##0.00"/><numFmt numFmtId="165" formatCode="yyyy\-mm\-dd"/></numFmts>'
            . '<fonts count="3">'
            . '<font><sz val="11"/><name val="Calibri"/></font>'
            . '<font><b/><sz val="11"/><name val="Calibri"/></font>'
            . '<font><b/><sz val="14"/><name val="Calibri"/></font>'
            . '</fonts>'
            . '<fills count="2"><fill><patternFill patternType="none"/></fill><fill><patternFill patternType="gray125"/></fill></fills>'
            . '<borders count="1"><border><left/><right/><top/><bottom/><diagonal/></border></borders>'
            . '<cellStyleXfs count="1"><xf numFmtId="0" fontId="0" fillId="0" borderId="0"/></cellStyleXfs>'
            . '<cellXfs count="6">'
            . '<xf numFmtId="0" fontId="0" fillId="0" borderId="0" xfId="0"/>'                                  // 0 нормален
            . '<xf numFmtId="0" fontId="1" fillId="0" borderId="0" xfId="0" applyFont="1"/>'                    // 1 задебелен
            . '<xf numFmtId="164" fontId="0" fillId="0" borderId="0" xfId="0" applyNumberFormat="1"/>'          // 2 број
            . '<xf numFmtId="164" fontId="1" fillId="0" borderId="0" xfId="0" applyNumberFormat="1" applyFont="1"/>' // 3 број задебелен
            . '<xf numFmtId="0" fontId="2" fillId="0" borderId="0" xfId="0" applyFont="1"/>'                    // 4 наслов
            . '<xf numFmtId="165" fontId="0" fillId="0" borderId="0" xfId="0" applyNumberFormat="1"/>'          // 5 датум
            . '</cellXfs>'
            . '<cellStyles count="1"><cellStyle name="Normal" xfId="0" builtinId="0"/></cellStyles>'
            . '</styleSheet>';
    }

    private static function workbook(string $title): string
    {
        // Називот на листот: Excel не дозволува : \ / ? * [ ] ниту повеќе од 31 знак.
        $name = mb_substr(preg_replace('#[:\\\\/?*\[\]]#u', ' ', $title) ?: 'Извештај', 0, 31);

        return '<?xml version="1.0" encoding="UTF-8"?>'
            . '<workbook xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main"'
            . ' xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships">'
            . '<sheets><sheet name="' . htmlspecialchars($name, ENT_XML1 | ENT_QUOTES, 'UTF-8') . '" sheetId="1" r:id="rId1"/></sheets>'
            . '</workbook>';
    }

    private static function workbookRels(): string
    {
        return '<?xml version="1.0" encoding="UTF-8"?>'
            . '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'
            . '<Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/worksheet" Target="worksheets/sheet1.xml"/>'
            . '<Relationship Id="rId2" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/styles" Target="styles.xml"/>'
            . '</Relationships>';
    }

    private static function rootRels(): string
    {
        return '<?xml version="1.0" encoding="UTF-8"?>'
            . '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'
            . '<Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument" Target="xl/workbook.xml"/>'
            . '</Relationships>';
    }

    private static function contentTypes(): string
    {
        return '<?xml version="1.0" encoding="UTF-8"?>'
            . '<Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types">'
            . '<Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/>'
            . '<Default Extension="xml" ContentType="application/xml"/>'
            . '<Override PartName="/xl/workbook.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.sheet.main+xml"/>'
            . '<Override PartName="/xl/worksheets/sheet1.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.worksheet+xml"/>'
            . '<Override PartName="/xl/styles.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.styles+xml"/>'
            . '</Types>';
    }

    /** Име на датотека без кирилица/празни места — истото пресликување како кај PDF. */
    private static function safeName(string $name): string
    {
        return DocPdf::safe($name);
    }
}
