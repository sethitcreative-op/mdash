<?php

namespace Mdash\Services;

/**
 * Shared Pure-PHP Styled Spreadsheet (.xlsx / .xls) & Clean CSV Export Utilities
 *
 * Provides reusable Office Open XML (.xlsx) ZIP packaging, SpreadsheetML (.xls)
 * styles, column-width/row-height calibration, and XML/text sanitization.
 */
class SpreadsheetExportHelper
{
    public static function formatExportTimestamp(): string
    {
        try {
            $tzName = defined('APP_TIMEZONE') ? APP_TIMEZONE : 'America/New_York';
            $dt = new \DateTimeImmutable('now', new \DateTimeZone($tzName));
            return $dt->format('M j, Y g:i A T');
        } catch (\Throwable $e) {
            return date('M j, Y g:i A');
        }
    }

    public static function cleanInlineText(string $s): string
    {
        $s = str_replace(["\r\n", "\r", "\n", "\t"], ' ', $s);
        $s = preg_replace('/\s+/u', ' ', $s) ?? $s;
        return trim($s);
    }

    public static function sanitizeXmlString(string $s): string
    {
        return preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/u', '', $s) ?? $s;
    }

    public static function escapeXml(string $s): string
    {
        return htmlspecialchars($s, ENT_XML1 | ENT_QUOTES, 'UTF-8');
    }

    public static function colIndexToLetters(int $idx): string
    {
        $letters = '';
        $n = $idx + 1;
        while ($n > 0) {
            $rem = ($n - 1) % 26;
            $letters = chr(65 + $rem) . $letters;
            $n = intdiv($n - 1, 26);
        }
        return $letters;
    }

    public static function estimateWrappedLines(string $text, int $charsPerLine): int
    {
        $clean = trim($text);
        if ($clean === '' || $charsPerLine <= 1) {
            return 1;
        }

        $len = function_exists('mb_strlen') ? mb_strlen($clean, 'UTF-8') : strlen($clean);
        $upperCount = preg_match_all('/[A-Z]/', $clean);
        $effectiveWidth = ($upperCount > ($len * 0.45))
            ? max(8, (int)floor($charsPerLine * 0.86))
            : $charsPerLine;

        if ($len <= $effectiveWidth) {
            return 1;
        }

        $words = preg_split('/\s+/u', $clean) ?: [$clean];
        $lines = 1;
        $lineLen = 0;

        foreach ($words as $w) {
            $wLen = function_exists('mb_strlen') ? mb_strlen($w, 'UTF-8') : strlen($w);
            if ($wLen > $effectiveWidth) {
                if ($lineLen > 0) {
                    $lines++;
                    $lineLen = 0;
                }
                $chunks = (int)ceil($wLen / $effectiveWidth);
                $lines += ($chunks - 1);
                $rem = $wLen % $effectiveWidth;
                $lineLen = $rem === 0 ? $effectiveWidth : $rem;
                continue;
            }
            $need = ($lineLen === 0) ? $wLen : ($lineLen + 1 + $wLen);
            if ($need > $effectiveWidth) {
                $lines++;
                $lineLen = $wLen;
            } else {
                $lineLen = $need;
            }
        }

        return $lines;
    }

    public static function sanitizeSheetTitle(string $title, int $fallbackIndex = 1, array &$usedLower = []): string
    {
        $clean = self::sanitizeXmlString($title);
        $clean = preg_replace('/[:\\\\\/?*\[\]]+/u', ' ', $clean) ?? $clean;
        $clean = self::cleanInlineText($clean);
        $clean = trim($clean, " '\t\r\n");
        if ($clean === '') {
            $clean = 'Sheet' . $fallbackIndex;
        }

        if (function_exists('mb_substr')) {
            $clean = mb_substr($clean, 0, 31, 'UTF-8');
        } else {
            $clean = substr($clean, 0, 31);
        }
        $clean = trim($clean, " '");
        if ($clean === '') {
            $clean = 'Sheet' . $fallbackIndex;
        }

        $base = $clean;
        $suffix = 2;
        while (isset($usedLower[strtolower($clean)])) {
            $tag = ' (' . $suffix . ')';
            $maxBase = max(1, 31 - strlen($tag));
            $head = function_exists('mb_substr')
                ? mb_substr($base, 0, $maxBase, 'UTF-8')
                : substr($base, 0, $maxBase);
            $clean = rtrim($head) . $tag;
            $suffix++;
        }
        $usedLower[strtolower($clean)] = true;
        return $clean;
    }

    /**
     * Packages an already-constructed worksheet + shared strings + styles into a compliant .xlsx binary.
     */
    public static function packageXlsxWorkbook(
        string $sheet1Xml,
        string $sharedStringsXml,
        string $stylesXml,
        string $sheetTitle,
        string $docTitle,
        string $companyName
    ): string {
        return self::packageMultiSheetXlsxWorkbook(
            [
                [
                    'title'        => $sheetTitle,
                    'xml'          => $sheet1Xml,
                    'print_titles' => '$4:$4',
                ],
            ],
            $sharedStringsXml,
            $stylesXml,
            $docTitle,
            $companyName
        );
    }

    /**
     * Packages one or more worksheets + shared strings + styles into a compliant .xlsx binary.
     *
     * @param array<int,array{title:string,xml:string,print_titles?:string}> $sheets
     */
    public static function packageMultiSheetXlsxWorkbook(
        array $sheets,
        string $sharedStringsXml,
        string $stylesXml,
        string $docTitle,
        string $companyName
    ): string {
        if (empty($sheets)) {
            throw new \InvalidArgumentException('At least one worksheet is required to build an .xlsx workbook.');
        }

        $docTitleXml = self::escapeXml(self::sanitizeXmlString($docTitle));
        $createdIso = gmdate('Y-m-d\TH:i:s\Z');
        $creatorXml = self::escapeXml(self::sanitizeXmlString($companyName ?: 'MDash ERP'));

        $usedTitles = [];
        $sheetsXml = '';
        $definedNamesXml = '';
        $sheetRelsXml = '';
        $sheetOverridesXml = '';
        $zipEntries = [
            '[Content_Types].xml'        => '',
            '_rels/.rels'                => '',
            'docProps/core.xml'          => '',
            'docProps/app.xml'           => '',
            'xl/workbook.xml'            => '',
            'xl/_rels/workbook.xml.rels' => '',
            'xl/styles.xml'              => $stylesXml,
            'xl/sharedStrings.xml'       => $sharedStringsXml,
        ];

        $sheetCount = count($sheets);
        foreach (array_values($sheets) as $idx => $sheet) {
            $sheetNum = $idx + 1;
            $title = self::sanitizeSheetTitle((string)($sheet['title'] ?? ''), $sheetNum, $usedTitles);
            $sheetEscapedTitle = self::escapeXml($title);
            $formulaTitle = self::escapeXml(str_replace("'", "''", $title));

            $sheetsXml .= "<sheet name=\"{$sheetEscapedTitle}\" sheetId=\"{$sheetNum}\" r:id=\"rId{$sheetNum}\"/>";
            $sheetRelsXml .= "<Relationship Id=\"rId{$sheetNum}\" Type=\"http://schemas.openxmlformats.org/officeDocument/2006/relationships/worksheet\" Target=\"worksheets/sheet{$sheetNum}.xml\"/>";
            $sheetOverridesXml .= "<Override PartName=\"/xl/worksheets/sheet{$sheetNum}.xml\" ContentType=\"application/vnd.openxmlformats-officedocument.spreadsheetml.worksheet+xml\"/>";
            $zipEntries["xl/worksheets/sheet{$sheetNum}.xml"] = (string)($sheet['xml'] ?? '');

            $printTitles = trim((string)($sheet['print_titles'] ?? ''));
            if ($printTitles !== '') {
                $definedNamesXml .= "<definedName name=\"_xlnm.Print_Titles\" localSheetId=\"{$idx}\">'{$formulaTitle}'!{$printTitles}</definedName>";
            }
        }

        $stylesRelId = 'rId' . ($sheetCount + 1);
        $ssRelId = 'rId' . ($sheetCount + 2);

        $workbookXml = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            . '<workbook xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main"'
            . ' xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships">'
            . '<bookViews><workbookView xWindow="0" yWindow="0" windowWidth="24000" windowHeight="14000"/></bookViews>'
            . "<sheets>{$sheetsXml}</sheets>"
            . ($definedNamesXml !== '' ? "<definedNames>{$definedNamesXml}</definedNames>" : '')
            . '</workbook>';

        $workbookRelsXml = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            . '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'
            . $sheetRelsXml
            . "<Relationship Id=\"{$stylesRelId}\" Type=\"http://schemas.openxmlformats.org/officeDocument/2006/relationships/styles\" Target=\"styles.xml\"/>"
            . "<Relationship Id=\"{$ssRelId}\" Type=\"http://schemas.openxmlformats.org/officeDocument/2006/relationships/sharedStrings\" Target=\"sharedStrings.xml\"/>"
            . '</Relationships>';

        $rootRelsXml = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            . '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'
            . '<Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument" Target="xl/workbook.xml"/>'
            . '<Relationship Id="rId2" Type="http://schemas.openxmlformats.org/package/2006/relationships/metadata/core-properties" Target="docProps/core.xml"/>'
            . '<Relationship Id="rId3" Type="http://schemas.openxmlformats.org/package/2006/relationships/extended-properties" Target="docProps/app.xml"/>'
            . '</Relationships>';

        $coreXml = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            . '<cp:coreProperties xmlns:cp="http://schemas.openxmlformats.org/package/2006/metadata/core-properties"'
            . ' xmlns:dc="http://purl.org/dc/elements/1.1/"'
            . ' xmlns:dcterms="http://purl.org/dc/terms/"'
            . ' xmlns:xsi="http://www.w3.org/2001/XMLSchema-instance">'
            . "<dc:title>{$docTitleXml}</dc:title>"
            . "<dc:creator>{$creatorXml}</dc:creator>"
            . "<cp:lastModifiedBy>{$creatorXml}</cp:lastModifiedBy>"
            . "<dcterms:created xsi:type=\"dcterms:W3CDTF\">{$createdIso}</dcterms:created>"
            . "<dcterms:modified xsi:type=\"dcterms:W3CDTF\">{$createdIso}</dcterms:modified>"
            . '</cp:coreProperties>';

        $appXml = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            . '<Properties xmlns="http://schemas.openxmlformats.org/officeDocument/2006/extended-properties">'
            . '<Application>MDash OneUp ERP</Application>'
            . '<Company>' . $creatorXml . '</Company>'
            . '</Properties>';

        $contentTypesXml = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            . '<Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types">'
            . '<Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/>'
            . '<Default Extension="xml" ContentType="application/xml"/>'
            . '<Override PartName="/xl/workbook.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.sheet.main+xml"/>'
            . $sheetOverridesXml
            . '<Override PartName="/xl/styles.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.styles+xml"/>'
            . '<Override PartName="/xl/sharedStrings.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.sharedStrings+xml"/>'
            . '<Override PartName="/docProps/core.xml" ContentType="application/vnd.openxmlformats-package.core-properties+xml"/>'
            . '<Override PartName="/docProps/app.xml" ContentType="application/vnd.openxmlformats-officedocument.extended-properties+xml"/>'
            . '</Types>';

        $zipEntries['[Content_Types].xml'] = $contentTypesXml;
        $zipEntries['_rels/.rels'] = $rootRelsXml;
        $zipEntries['docProps/core.xml'] = $coreXml;
        $zipEntries['docProps/app.xml'] = $appXml;
        $zipEntries['xl/workbook.xml'] = $workbookXml;
        $zipEntries['xl/_rels/workbook.xml.rels'] = $workbookRelsXml;

        return self::buildZipArchiveInMemory($zipEntries);
    }







    /**
     * Packages files into a compliant PKZIP archive purely in memory (zero temp files).
     *
     * @param array<string,string> $entries [zipPath => rawContent]
     */
    public static function buildZipArchiveInMemory(array $entries): string
    {
        $localData = '';
        $centralDir = '';
        $offset = 0;
        $count = 0;
        $canDeflate = function_exists('gzdeflate');

        $dt = getdate();
        $dosTime = (($dt['hours'] & 0x1F) << 11) | (($dt['minutes'] & 0x3F) << 5) | (($dt['seconds'] >> 1) & 0x1F);
        $dosDate = ((max(1980, $dt['year']) - 1980) << 9) | (($dt['mon'] & 0x0F) << 5) | ($dt['mday'] & 0x1F);

        foreach ($entries as $name => $content) {
            $uncompSize = strlen($content);
            $crc = crc32($content) & 0xFFFFFFFF;
            $compressed = $canDeflate ? gzdeflate($content, 6) : false;
            if ($compressed !== false && strlen($compressed) < $uncompSize) {
                $method = 8;
                $payload = $compressed;
            } else {
                $method = 0;
                $payload = $content;
            }
            $compSize = strlen($payload);
            $nameLen = strlen($name);

            $localHeader = pack(
                'VvvvvvVVVvv',
                0x04034b50,
                20,
                0x0800,
                $method,
                $dosTime,
                $dosDate,
                $crc,
                $compSize,
                $uncompSize,
                $nameLen,
                0
            ) . $name;

            $localData .= $localHeader . $payload;

            $centralDir .= pack(
                'VvvvvvvVVVvvvvvVV',
                0x02014b50,
                20,
                20,
                0x0800,
                $method,
                $dosTime,
                $dosDate,
                $crc,
                $compSize,
                $uncompSize,
                $nameLen,
                0,
                0,
                0,
                0,
                0,
                $offset
            ) . $name;

            $offset += strlen($localHeader) + $compSize;
            $count++;
        }

        $cdSize = strlen($centralDir);
        $eocd = pack(
            'VvvvvVVv',
            0x06054b50,
            0,
            0,
            $count,
            $count,
            $cdSize,
            $offset,
            0
        );

        return $localData . $centralDir . $eocd;
    }

    public static function buildStandardXlsxStylesXml(): string
    {
        return '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            . '<styleSheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main">'
            . '<numFmts count="2">'
            . '<numFmt numFmtId="164" formatCode="&quot;$&quot;#,##0.00"/>'
            . '<numFmt numFmtId="165" formatCode="#,##0"/>'
            . '</numFmts>'
            . '<fonts count="7">'
            . '<font><sz val="10.5"/><color rgb="FF0F172A"/><name val="Calibri"/></font>'
            . '<font><b/><sz val="14"/><color rgb="FFFFFFFF"/><name val="Calibri"/></font>'
            . '<font><sz val="9.5"/><color rgb="FF334155"/><name val="Calibri"/></font>'
            . '<font><b/><sz val="10.5"/><color rgb="FFFFFFFF"/><name val="Calibri"/></font>'
            . '<font><b/><sz val="10"/><color rgb="FF0F172A"/><name val="Calibri"/></font>'
            . '<font><b/><sz val="9.5"/><color rgb="FF3730A3"/><name val="Calibri"/></font>'
            . '<font><sz val="10"/><color rgb="FF475569"/><name val="Calibri"/></font>'
            . '</fonts>'
            . '<fills count="8">'
            . '<fill><patternFill patternType="none"/></fill>'
            . '<fill><patternFill patternType="gray125"/></fill>'
            . '<fill><patternFill patternType="solid"><fgColor rgb="FF0F172A"/></patternFill></fill>'
            . '<fill><patternFill patternType="solid"><fgColor rgb="FFEEF2FF"/></patternFill></fill>'
            . '<fill><patternFill patternType="solid"><fgColor rgb="FF1E293B"/></patternFill></fill>'
            . '<fill><patternFill patternType="solid"><fgColor rgb="FFFFFFFF"/></patternFill></fill>'
            . '<fill><patternFill patternType="solid"><fgColor rgb="FFF8FAFC"/></patternFill></fill>'
            . '<fill><patternFill patternType="solid"><fgColor rgb="FFF1F5F9"/></patternFill></fill>'
            . '</fills>'
            . '<borders count="5">'
            . '<border><left/><right/><top/><bottom/><diagonal/></border>'
            . '<border><left/><right/><top/><bottom style="medium"><color rgb="FF4F46E5"/></bottom><diagonal/></border>'
            . '<border>'
            . '<left style="thin"><color rgb="FF334155"/></left>'
            . '<right style="thin"><color rgb="FF334155"/></right>'
            . '<top style="thin"><color rgb="FF334155"/></top>'
            . '<bottom style="medium"><color rgb="FF4F46E5"/></bottom>'
            . '<diagonal/></border>'
            . '<border>'
            . '<left style="thin"><color rgb="FFCBD5E1"/></left>'
            . '<right style="thin"><color rgb="FFCBD5E1"/></right>'
            . '<top style="thin"><color rgb="FFCBD5E1"/></top>'
            . '<bottom style="thin"><color rgb="FFCBD5E1"/></bottom>'
            . '<diagonal/></border>'
            . '<border>'
            . '<left style="thin"><color rgb="FFCBD5E1"/></left>'
            . '<right style="thin"><color rgb="FFCBD5E1"/></right>'
            . '<top style="medium"><color rgb="FF1E293B"/></top>'
            . '<bottom style="double"><color rgb="FF1E293B"/></bottom>'
            . '<diagonal/></border>'
            . '</borders>'
            . '<cellStyleXfs count="1"><xf numFmtId="0" fontId="0" fillId="0" borderId="0"/></cellStyleXfs>'
            . '<cellXfs count="23">'
            // 0: default
            . '<xf numFmtId="0" fontId="0" fillId="0" borderId="0" xfId="0"/>'
            // 1: title banner
            . '<xf numFmtId="0" fontId="1" fillId="2" borderId="0" xfId="0" applyFont="1" applyFill="1" applyAlignment="1"><alignment horizontal="left" vertical="center" indent="1"/></xf>'
            // 2: subtitle bar
            . '<xf numFmtId="0" fontId="2" fillId="3" borderId="1" xfId="0" applyFont="1" applyFill="1" applyBorder="1" applyAlignment="1"><alignment horizontal="left" vertical="center" indent="1"/></xf>'
            // 3: table header left
            . '<xf numFmtId="0" fontId="3" fillId="4" borderId="2" xfId="0" applyFont="1" applyFill="1" applyBorder="1" applyAlignment="1"><alignment horizontal="left" vertical="center" wrapText="1"/></xf>'
            // 4: table header right
            . '<xf numFmtId="0" fontId="3" fillId="4" borderId="2" xfId="0" applyFont="1" applyFill="1" applyBorder="1" applyAlignment="1"><alignment horizontal="right" vertical="center" wrapText="1"/></xf>'
            // 5: Text ID / code even (Text format 49)
            . '<xf numFmtId="49" fontId="4" fillId="5" borderId="3" xfId="0" applyNumberFormat="1" applyFont="1" applyFill="1" applyBorder="1" applyAlignment="1"><alignment horizontal="left" vertical="center"/></xf>'
            // 6: Text ID / code odd
            . '<xf numFmtId="49" fontId="4" fillId="6" borderId="3" xfId="0" applyNumberFormat="1" applyFont="1" applyFill="1" applyBorder="1" applyAlignment="1"><alignment horizontal="left" vertical="center"/></xf>'
            // 7: Bold text even (wrap)
            . '<xf numFmtId="0" fontId="4" fillId="5" borderId="3" xfId="0" applyFont="1" applyFill="1" applyBorder="1" applyAlignment="1"><alignment horizontal="left" vertical="center" wrapText="1"/></xf>'
            // 8: Bold text odd (wrap)
            . '<xf numFmtId="0" fontId="4" fillId="6" borderId="3" xfId="0" applyFont="1" applyFill="1" applyBorder="1" applyAlignment="1"><alignment horizontal="left" vertical="center" wrapText="1"/></xf>'
            // 9: Soft text / notes even (wrap)
            . '<xf numFmtId="0" fontId="6" fillId="5" borderId="3" xfId="0" applyFont="1" applyFill="1" applyBorder="1" applyAlignment="1"><alignment horizontal="left" vertical="center" wrapText="1"/></xf>'
            // 10: Soft text / notes odd (wrap)
            . '<xf numFmtId="0" fontId="6" fillId="6" borderId="3" xfId="0" applyFont="1" applyFill="1" applyBorder="1" applyAlignment="1"><alignment horizontal="left" vertical="center" wrapText="1"/></xf>'
            // 11: Accent indigo bold even (wrap)
            . '<xf numFmtId="0" fontId="5" fillId="5" borderId="3" xfId="0" applyFont="1" applyFill="1" applyBorder="1" applyAlignment="1"><alignment horizontal="left" vertical="center" wrapText="1"/></xf>'
            // 12: Accent indigo bold odd (wrap)
            . '<xf numFmtId="0" fontId="5" fillId="6" borderId="3" xfId="0" applyFont="1" applyFill="1" applyBorder="1" applyAlignment="1"><alignment horizontal="left" vertical="center" wrapText="1"/></xf>'
            // 13: Money even ($#,##0.00)
            . '<xf numFmtId="164" fontId="0" fillId="5" borderId="3" xfId="0" applyNumberFormat="1" applyFont="1" applyFill="1" applyBorder="1" applyAlignment="1"><alignment horizontal="right" vertical="center"/></xf>'
            // 14: Money odd ($#,##0.00)
            . '<xf numFmtId="164" fontId="0" fillId="6" borderId="3" xfId="0" applyNumberFormat="1" applyFont="1" applyFill="1" applyBorder="1" applyAlignment="1"><alignment horizontal="right" vertical="center"/></xf>'
            // 15: Int even (#,##0)
            . '<xf numFmtId="165" fontId="0" fillId="5" borderId="3" xfId="0" applyNumberFormat="1" applyFont="1" applyFill="1" applyBorder="1" applyAlignment="1"><alignment horizontal="right" vertical="center"/></xf>'
            // 16: Int odd (#,##0)
            . '<xf numFmtId="165" fontId="0" fillId="6" borderId="3" xfId="0" applyNumberFormat="1" applyFont="1" applyFill="1" applyBorder="1" applyAlignment="1"><alignment horizontal="right" vertical="center"/></xf>'
            // 17: Regular left text even (wrap)
            . '<xf numFmtId="0" fontId="6" fillId="5" borderId="3" xfId="0" applyFont="1" applyFill="1" applyBorder="1" applyAlignment="1"><alignment horizontal="left" vertical="center" wrapText="1"/></xf>'
            // 18: Regular left text odd (wrap)
            . '<xf numFmtId="0" fontId="6" fillId="6" borderId="3" xfId="0" applyFont="1" applyFill="1" applyBorder="1" applyAlignment="1"><alignment horizontal="left" vertical="center" wrapText="1"/></xf>'
            // 19: Totals left text
            . '<xf numFmtId="0" fontId="4" fillId="7" borderId="4" xfId="0" applyFont="1" applyFill="1" applyBorder="1" applyAlignment="1"><alignment horizontal="left" vertical="center"/></xf>'
            // 20: Totals money
            . '<xf numFmtId="164" fontId="4" fillId="7" borderId="4" xfId="0" applyNumberFormat="1" applyFont="1" applyFill="1" applyBorder="1" applyAlignment="1"><alignment horizontal="right" vertical="center"/></xf>'
            // 21: Totals int
            . '<xf numFmtId="165" fontId="4" fillId="7" borderId="4" xfId="0" applyNumberFormat="1" applyFont="1" applyFill="1" applyBorder="1" applyAlignment="1"><alignment horizontal="right" vertical="center"/></xf>'
            // 22: Empty notice row
            . '<xf numFmtId="0" fontId="6" fillId="6" borderId="3" xfId="0" applyFont="1" applyFill="1" applyBorder="1" applyAlignment="1"><alignment horizontal="center" vertical="center"/></xf>'
            . '</cellXfs>'
            . '<cellStyles count="1"><cellStyle name="Normal" xfId="0" builtinId="0"/></cellStyles>'
            . '</styleSheet>';
    }

    public static function buildStandardSpreadsheetMlStylesXml(): string
    {
        $grid = '<Borders>'
            . '<Border ss:Position="Bottom" ss:LineStyle="Continuous" ss:Weight="1" ss:Color="#CBD5E1"/>'
            . '<Border ss:Position="Left" ss:LineStyle="Continuous" ss:Weight="1" ss:Color="#CBD5E1"/>'
            . '<Border ss:Position="Right" ss:LineStyle="Continuous" ss:Weight="1" ss:Color="#CBD5E1"/>'
            . '<Border ss:Position="Top" ss:LineStyle="Continuous" ss:Weight="1" ss:Color="#CBD5E1"/>'
            . '</Borders>';
        $totBorders = '<Borders>'
            . '<Border ss:Position="Top" ss:LineStyle="Continuous" ss:Weight="2" ss:Color="#1E293B"/>'
            . '<Border ss:Position="Bottom" ss:LineStyle="Double" ss:Weight="3" ss:Color="#1E293B"/>'
            . '<Border ss:Position="Left" ss:LineStyle="Continuous" ss:Weight="1" ss:Color="#CBD5E1"/>'
            . '<Border ss:Position="Right" ss:LineStyle="Continuous" ss:Weight="1" ss:Color="#CBD5E1"/>'
            . '</Borders>';
        $hdrBorders = '<Borders>'
            . '<Border ss:Position="Bottom" ss:LineStyle="Continuous" ss:Weight="2" ss:Color="#4F46E5"/>'
            . '<Border ss:Position="Left" ss:LineStyle="Continuous" ss:Weight="1" ss:Color="#334155"/>'
            . '<Border ss:Position="Right" ss:LineStyle="Continuous" ss:Weight="1" ss:Color="#334155"/>'
            . '<Border ss:Position="Top" ss:LineStyle="Continuous" ss:Weight="1" ss:Color="#334155"/>'
            . '</Borders>';

        return " <Styles>\n"
            . "  <Style ss:ID=\"Default\" ss:Name=\"Normal\"><Alignment ss:Vertical=\"Center\"/><Font ss:FontName=\"Calibri\" ss:Size=\"10.5\" ss:Color=\"#0F172A\"/></Style>\n"
            . "  <Style ss:ID=\"sBanner\"><Alignment ss:Horizontal=\"Left\" ss:Vertical=\"Center\" ss:Indent=\"1\"/><Font ss:FontName=\"Calibri\" ss:Size=\"14\" ss:Bold=\"1\" ss:Color=\"#FFFFFF\"/><Interior ss:Color=\"#0F172A\" ss:Pattern=\"Solid\"/></Style>\n"
            . "  <Style ss:ID=\"sSubtitle\"><Alignment ss:Horizontal=\"Left\" ss:Vertical=\"Center\" ss:Indent=\"1\"/><Borders><Border ss:Position=\"Bottom\" ss:LineStyle=\"Continuous\" ss:Weight=\"2\" ss:Color=\"#4F46E5\"/></Borders><Font ss:FontName=\"Calibri\" ss:Size=\"9.5\" ss:Color=\"#334155\"/><Interior ss:Color=\"#EEF2FF\" ss:Pattern=\"Solid\"/></Style>\n"
            . "  <Style ss:ID=\"sHdrLeft\"><Alignment ss:Horizontal=\"Left\" ss:Vertical=\"Center\" ss:WrapText=\"1\"/>{$hdrBorders}<Font ss:FontName=\"Calibri\" ss:Size=\"10.5\" ss:Bold=\"1\" ss:Color=\"#FFFFFF\"/><Interior ss:Color=\"#1E293B\" ss:Pattern=\"Solid\"/></Style>\n"
            . "  <Style ss:ID=\"sHdrRight\"><Alignment ss:Horizontal=\"Right\" ss:Vertical=\"Center\" ss:WrapText=\"1\"/>{$hdrBorders}<Font ss:FontName=\"Calibri\" ss:Size=\"10.5\" ss:Bold=\"1\" ss:Color=\"#FFFFFF\"/><Interior ss:Color=\"#1E293B\" ss:Pattern=\"Solid\"/></Style>\n"
            . "  <Style ss:ID=\"sCodeEven\"><Alignment ss:Horizontal=\"Left\" ss:Vertical=\"Center\"/>{$grid}<Font ss:FontName=\"Calibri\" ss:Size=\"10\" ss:Bold=\"1\" ss:Color=\"#0F172A\"/><Interior ss:Color=\"#FFFFFF\" ss:Pattern=\"Solid\"/><NumberFormat ss:Format=\"@\"/></Style>\n"
            . "  <Style ss:ID=\"sCodeOdd\"><Alignment ss:Horizontal=\"Left\" ss:Vertical=\"Center\"/>{$grid}<Font ss:FontName=\"Calibri\" ss:Size=\"10\" ss:Bold=\"1\" ss:Color=\"#0F172A\"/><Interior ss:Color=\"#F8FAFC\" ss:Pattern=\"Solid\"/><NumberFormat ss:Format=\"@\"/></Style>\n"
            . "  <Style ss:ID=\"sBoldEven\"><Alignment ss:Horizontal=\"Left\" ss:Vertical=\"Center\" ss:WrapText=\"1\"/>{$grid}<Font ss:FontName=\"Calibri\" ss:Size=\"10\" ss:Bold=\"1\" ss:Color=\"#0F172A\"/><Interior ss:Color=\"#FFFFFF\" ss:Pattern=\"Solid\"/></Style>\n"
            . "  <Style ss:ID=\"sBoldOdd\"><Alignment ss:Horizontal=\"Left\" ss:Vertical=\"Center\" ss:WrapText=\"1\"/>{$grid}<Font ss:FontName=\"Calibri\" ss:Size=\"10\" ss:Bold=\"1\" ss:Color=\"#0F172A\"/><Interior ss:Color=\"#F8FAFC\" ss:Pattern=\"Solid\"/></Style>\n"
            . "  <Style ss:ID=\"sSoftEven\"><Alignment ss:Horizontal=\"Left\" ss:Vertical=\"Center\" ss:WrapText=\"1\"/>{$grid}<Font ss:FontName=\"Calibri\" ss:Size=\"10\" ss:Color=\"#475569\"/><Interior ss:Color=\"#FFFFFF\" ss:Pattern=\"Solid\"/></Style>\n"
            . "  <Style ss:ID=\"sSoftOdd\"><Alignment ss:Horizontal=\"Left\" ss:Vertical=\"Center\" ss:WrapText=\"1\"/>{$grid}<Font ss:FontName=\"Calibri\" ss:Size=\"10\" ss:Color=\"#475569\"/><Interior ss:Color=\"#F8FAFC\" ss:Pattern=\"Solid\"/></Style>\n"
            . "  <Style ss:ID=\"sAccentEven\"><Alignment ss:Horizontal=\"Left\" ss:Vertical=\"Center\" ss:WrapText=\"1\"/>{$grid}<Font ss:FontName=\"Calibri\" ss:Size=\"9.5\" ss:Bold=\"1\" ss:Color=\"#3730A3\"/><Interior ss:Color=\"#FFFFFF\" ss:Pattern=\"Solid\"/></Style>\n"
            . "  <Style ss:ID=\"sAccentOdd\"><Alignment ss:Horizontal=\"Left\" ss:Vertical=\"Center\" ss:WrapText=\"1\"/>{$grid}<Font ss:FontName=\"Calibri\" ss:Size=\"9.5\" ss:Bold=\"1\" ss:Color=\"#3730A3\"/><Interior ss:Color=\"#F8FAFC\" ss:Pattern=\"Solid\"/></Style>\n"
            . "  <Style ss:ID=\"sMoneyEven\"><Alignment ss:Horizontal=\"Right\" ss:Vertical=\"Center\"/>{$grid}<Font ss:FontName=\"Calibri\" ss:Size=\"10.5\" ss:Color=\"#0F172A\"/><Interior ss:Color=\"#FFFFFF\" ss:Pattern=\"Solid\"/><NumberFormat ss:Format=\"&quot;$&quot;#,##0.00\"/></Style>\n"
            . "  <Style ss:ID=\"sMoneyOdd\"><Alignment ss:Horizontal=\"Right\" ss:Vertical=\"Center\"/>{$grid}<Font ss:FontName=\"Calibri\" ss:Size=\"10.5\" ss:Color=\"#0F172A\"/><Interior ss:Color=\"#F8FAFC\" ss:Pattern=\"Solid\"/><NumberFormat ss:Format=\"&quot;$&quot;#,##0.00\"/></Style>\n"
            . "  <Style ss:ID=\"sIntEven\"><Alignment ss:Horizontal=\"Right\" ss:Vertical=\"Center\"/>{$grid}<Font ss:FontName=\"Calibri\" ss:Size=\"10.5\" ss:Color=\"#0F172A\"/><Interior ss:Color=\"#FFFFFF\" ss:Pattern=\"Solid\"/><NumberFormat ss:Format=\"#,##0\"/></Style>\n"
            . "  <Style ss:ID=\"sIntOdd\"><Alignment ss:Horizontal=\"Right\" ss:Vertical=\"Center\"/>{$grid}<Font ss:FontName=\"Calibri\" ss:Size=\"10.5\" ss:Color=\"#0F172A\"/><Interior ss:Color=\"#F8FAFC\" ss:Pattern=\"Solid\"/><NumberFormat ss:Format=\"#,##0\"/></Style>\n"
            . "  <Style ss:ID=\"sTotLeft\"><Alignment ss:Horizontal=\"Left\" ss:Vertical=\"Center\"/>{$totBorders}<Font ss:FontName=\"Calibri\" ss:Size=\"10\" ss:Bold=\"1\" ss:Color=\"#0F172A\"/><Interior ss:Color=\"#F1F5F9\" ss:Pattern=\"Solid\"/></Style>\n"
            . "  <Style ss:ID=\"sTotMoney\"><Alignment ss:Horizontal=\"Right\" ss:Vertical=\"Center\"/>{$totBorders}<Font ss:FontName=\"Calibri\" ss:Size=\"10\" ss:Bold=\"1\" ss:Color=\"#0F172A\"/><Interior ss:Color=\"#F1F5F9\" ss:Pattern=\"Solid\"/><NumberFormat ss:Format=\"&quot;$&quot;#,##0.00\"/></Style>\n"
            . "  <Style ss:ID=\"sTotInt\"><Alignment ss:Horizontal=\"Right\" ss:Vertical=\"Center\"/>{$totBorders}<Font ss:FontName=\"Calibri\" ss:Size=\"10\" ss:Bold=\"1\" ss:Color=\"#0F172A\"/><Interior ss:Color=\"#F1F5F9\" ss:Pattern=\"Solid\"/><NumberFormat ss:Format=\"#,##0\"/></Style>\n"
            . "  <Style ss:ID=\"sEmpty\"><Alignment ss:Horizontal=\"Center\" ss:Vertical=\"Center\"/>{$grid}<Font ss:FontName=\"Calibri\" ss:Size=\"10\" ss:Color=\"#475569\"/><Interior ss:Color=\"#F8FAFC\" ss:Pattern=\"Solid\"/></Style>\n"
            . " </Styles>\n";
    }
}
