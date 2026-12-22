<?php

namespace Mdash\Services;

use Mdash\Access\RoleGuard;
use Mdash\Database\Connection;
use mysqli;

require_once MDASH_BACKEND_ROOT . '/access/TextNormalizer.php';

/**
 * Pure-PHP Styled Product Catalog Export Service
 *
 * Generates clean, presentation-ready spreadsheets from the `products` catalog:
 * - `.xlsx`: Native Office Open XML workbook (styled banner, dark table header,
 *   frozen header pane, AutoFilter, zebra rows, wrapped descriptions with
 *   calibrated row heights, currency/integer formats, live SUBTOTAL totals,
 *   landscape fit-to-page print layout). Built in-memory with zero temp files.
 * - `.xls`: Excel 2003 SpreadsheetML XML workbook with matching table layout,
 *   column widths, row heights, colors, borders, FreezePanes, and AutoFilter.
 * - `.csv`: UTF-8 BOM CSV sanitized against spreadsheet formula injection.
 */
class ProductExportService
{
    private const MAX_EXPORT_ROWS = 50000;
    private const SHEET_TITLE = 'Products Catalog';

    /**
     * Queries matching products (uncapped up to MAX_EXPORT_ROWS) and streams the requested file.
     */
    public static function streamExport(
        mysqli $conn,
        string $q = '',
        bool $includeCost = true,
        string $category = '',
        string $format = 'xlsx'
    ): void {
        $fmt = strtolower(trim($format));
        if (!in_array($fmt, ['xlsx', 'xls', 'csv'], true)) {
            $fmt = 'xlsx';
        }

        $payload = self::buildExportPayload($conn, $q, $includeCost, $category, $fmt);

        while (ob_get_level() > 0) {
            @ob_end_clean();
        }

        header('X-Content-Type-Options: nosniff');
        header('Cache-Control: private, no-cache, no-store, must-revalidate');
        header('Pragma: no-cache');
        header('Expires: 0');
        header('Content-Type: ' . $payload['mime']);
        header('Content-Disposition: attachment; filename="' . $payload['filename'] . '"');
        header('Content-Length: ' . strlen($payload['bytes']));

        echo $payload['bytes'];
        exit;
    }

    /**
     * Builds export bytes and download metadata without exiting (testable in CLI).
     *
     * @return array{format:string,mime:string,filename:string,bytes:string,row_count:int}
     */
    public static function buildExportPayload(
        mysqli $conn,
        string $q = '',
        bool $includeCost = true,
        string $category = '',
        string $format = 'xlsx'
    ): array {
        $fmt = strtolower(trim($format));
        if (!in_array($fmt, ['xlsx', 'xls', 'csv'], true)) {
            $fmt = 'xlsx';
        }

        $rows = self::fetchExportProducts($conn, $q, $includeCost, $category);
        $company = CompanySettingsService::getSettings($conn);
        $companyName = trim((string)($company['company_name'] ?? '')) ?: 'Medical General Products, LLC';

        $meta = [
            'company_name' => $companyName,
            'search'       => trim($q),
            'category'     => trim($category),
            'include_cost' => $includeCost,
            'exported_at'  => self::formatExportTimestamp(),
        ];

        $dateSlug = date('Y-m-d');
        $filterTag = '';
        if ($meta['category'] !== '' && strcasecmp($meta['category'], 'All') !== 0) {
            $slugCat = strtolower(preg_replace('/[^a-z0-9]+/i', '_', $meta['category']) ?? '');
            $slugCat = trim($slugCat, '_');
            if ($slugCat !== '') {
                $filterTag = '_' . substr($slugCat, 0, 24);
            }
        } elseif ($meta['search'] !== '') {
            $filterTag = '_filtered';
        }

        $baseName = 'MGP_Products_Catalog' . $filterTag . '_' . $dateSlug;

        if ($fmt === 'csv') {
            $bytes = self::buildCsv($rows, $includeCost);
            $mime = 'text/csv; charset=UTF-8';
        } elseif ($fmt === 'xls') {
            $bytes = self::buildSpreadsheetMlXls($rows, $meta);
            $mime = 'application/vnd.ms-excel; charset=UTF-8';
        } else {
            $bytes = self::buildXlsx($rows, $meta);
            $mime = 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet';
        }

        return [
            'format'    => $fmt,
            'mime'      => $mime,
            'filename'  => $baseName . '.' . $fmt,
            'bytes'     => $bytes,
            'row_count' => count($rows),
        ];
    }

    /**
     * Fetches normalized product rows directly from `products` respecting cost permissions.
     */
    private static function fetchExportProducts(
        mysqli $conn,
        string $q,
        bool $includeCost,
        string $category
    ): array {
        InvoiceSyncService::ensureAccountingSchema($conn);
        if (!Connection::tableExists($conn, 'products')) {
            return [];
        }

        $hasStock = Connection::columnExists($conn, 'products', 'stock_qty');
        $hasLoc = Connection::columnExists($conn, 'products', 'default_location');
        $hasCost = Connection::columnExists($conn, 'products', 'unit_cost');
        $hasCollection = Connection::columnExists($conn, 'products', 'collection');

        $stockSel = $hasStock ? 'stock_qty' : '0 AS stock_qty';
        $locSel = $hasLoc ? 'default_location' : "'MAIN WAREHOUSE' AS default_location";
        $costSel = ($includeCost && $hasCost) ? 'unit_cost' : '0.00 AS unit_cost';
        $collSel = $hasCollection ? 'collection' : "'GENERAL' AS collection";

        $where = ['1=1'];
        $types = '';
        $params = [];

        if (trim($q) !== '') {
            $like = '%' . trim($q) . '%';
            if ($hasCollection) {
                $where[] = '(name LIKE ? OR sku LIKE ? OR description LIKE ? OR collection LIKE ?)';
                array_push($params, $like, $like, $like, $like);
                $types .= 'ssss';
            } else {
                $where[] = '(name LIKE ? OR sku LIKE ? OR description LIKE ?)';
                array_push($params, $like, $like, $like);
                $types .= 'sss';
            }
        }

        $cleanCat = trim($category);
        if ($cleanCat !== '' && strcasecmp($cleanCat, 'All') !== 0 && $hasCollection) {
            if (strcasecmp($cleanCat, 'GENERAL') === 0) {
                $where[] = "(UPPER(TRIM(COALESCE(collection, ''))) = 'GENERAL' OR TRIM(COALESCE(collection, '')) = '')";
            } else {
                $where[] = "UPPER(TRIM(COALESCE(collection, ''))) = UPPER(?)";
                $params[] = $cleanCat;
                $types .= 's';
            }
        }

        $whereSql = 'WHERE ' . implode(' AND ', $where);
        $raw = Connection::fetchAll(
            $conn,
            "SELECT sku, name, description, {$collSel}, final_price, {$costSel}, {$stockSel}, {$locSel}
             FROM products
             {$whereSql}
             ORDER BY name ASC, sku ASC
             LIMIT " . self::MAX_EXPORT_ROWS,
            $types,
            $params
        );

        $out = [];
        foreach ($raw as $r) {
            $price = round((float)($r['final_price'] ?? 0), 2);
            $stock = (int)round((float)($r['stock_qty'] ?? 0));
            $item = [
                'sku'              => trim((string)($r['sku'] ?? '')),
                'name'             => self::cleanInlineText((string)($r['name'] ?? '')),
                'description'      => self::cleanInlineText((string)($r['description'] ?? '')),
                'collection'       => trim((string)($r['collection'] ?? '')) ?: 'GENERAL',
                'final_price'      => $price,
                'stock_qty'        => $stock,
                'default_location' => trim((string)($r['default_location'] ?? '')) ?: 'MAIN WAREHOUSE',
            ];
            if ($includeCost) {
                $cost = round((float)($r['unit_cost'] ?? 0), 2);
                $item['unit_cost'] = $cost;
                $item['stock_value'] = round($cost * $stock, 2);
            }
            $out[] = $item;
        }

        return $out;
    }

    /**
     * Defines ordered column specs and computes calibrated Excel column widths from actual data.
     */
    private static function computeColumnsAndStats(array $rows, bool $includeCost): array
    {
        if ($includeCost) {
            $cols = [
                ['key' => 'sku',              'label' => 'SKU',             'type' => 'text',     'min' => 14, 'max' => 26],
                ['key' => 'name',             'label' => 'Product Name',    'type' => 'name',     'min' => 30, 'max' => 42],
                ['key' => 'description',      'label' => 'Description',     'type' => 'desc',     'min' => 34, 'max' => 54],
                ['key' => 'collection',       'label' => 'Collection',      'type' => 'coll',     'min' => 18, 'max' => 28],
                ['key' => 'final_price',      'label' => 'Price',           'type' => 'money',    'min' => 14, 'max' => 16],
                ['key' => 'unit_cost',        'label' => 'Unit Cost',       'type' => 'money',    'min' => 14, 'max' => 16],
                ['key' => 'stock_qty',        'label' => 'Stock',           'type' => 'int',      'min' => 11, 'max' => 14],
                ['key' => 'stock_value',      'label' => 'Stock Value',     'type' => 'formula_money', 'min' => 16, 'max' => 18],
                ['key' => 'default_location', 'label' => 'Location',        'type' => 'loc',      'min' => 18, 'max' => 24],
            ];
        } else {
            $cols = [
                ['key' => 'sku',              'label' => 'SKU',             'type' => 'text',  'min' => 14, 'max' => 26],
                ['key' => 'name',             'label' => 'Product Name',    'type' => 'name',  'min' => 32, 'max' => 46],
                ['key' => 'description',      'label' => 'Description',     'type' => 'desc',  'min' => 36, 'max' => 56],
                ['key' => 'collection',       'label' => 'Collection',      'type' => 'coll',  'min' => 18, 'max' => 28],
                ['key' => 'final_price',      'label' => 'Price',           'type' => 'money', 'min' => 14, 'max' => 16],
                ['key' => 'stock_qty',        'label' => 'Stock',           'type' => 'int',   'min' => 11, 'max' => 14],
                ['key' => 'default_location', 'label' => 'Location',        'type' => 'loc',   'min' => 18, 'max' => 24],
            ];
        }

        $maxObserved = [];
        foreach ($cols as $idx => $col) {
            $maxObserved[$idx] = mb_strlen($col['label'], 'UTF-8') + 4;
        }

        $totalStock = 0;
        $totalStockValue = 0.0;
        $distinctCollections = [];

        foreach ($rows as $r) {
            $totalStock += (int)$r['stock_qty'];
            if ($includeCost) {
                $totalStockValue += (float)($r['stock_value'] ?? 0.0);
            }
            $distinctCollections[strtoupper((string)$r['collection'])] = true;

            foreach ($cols as $idx => $col) {
                $k = $col['key'];
                if ($col['type'] === 'money' || $col['type'] === 'formula_money') {
                    $txt = '$' . number_format((float)($r[$k] ?? 0), 2);
                    $len = strlen($txt) + 3;
                } elseif ($col['type'] === 'int') {
                    $len = strlen(number_format((int)($r[$k] ?? 0))) + 3;
                } else {
                    $val = (string)($r[$k] ?? '');
                    $charLen = function_exists('mb_strlen') ? mb_strlen($val, 'UTF-8') : strlen($val);
                    $len = $charLen + 3;
                }
                if ($len > $maxObserved[$idx]) {
                    $maxObserved[$idx] = $len;
                }
            }
        }

        foreach ($cols as $idx => &$col) {
            $col['width'] = (float)max($col['min'], min($col['max'], $maxObserved[$idx]));
        }
        unset($col);

        return [
            'columns'              => $cols,
            'total_stock'          => $totalStock,
            'total_stock_value'    => round($totalStockValue, 2),
            'collections_count'    => count($distinctCollections),
        ];
    }

    /**
     * Generates a styled Office Open XML (.xlsx) workbook directly from matrices and styles.
     */
    public static function buildXlsx(array $rows, array $meta): string
    {
        $includeCost = !empty($meta['include_cost']);
        $layout = self::computeColumnsAndStats($rows, $includeCost);
        $cols = $layout['columns'];
        $colCount = count($cols);
        $lastColLetter = self::colIndexToLetters($colCount - 1);

        $titleText = strtoupper(trim((string)($meta['company_name'] ?? 'Medical General Products, LLC'))) . ' — PRODUCT CATALOG';
        $subtitleText = self::buildSubtitleLine($meta, count($rows), $layout);

        // Shared string table builder
        $sharedStrings = [];
        $ssIndexMap = [];
        $internStr = static function (string $s) use (&$sharedStrings, &$ssIndexMap): int {
            $clean = self::sanitizeXmlString($s);
            if (!array_key_exists($clean, $ssIndexMap)) {
                $ssIndexMap[$clean] = count($sharedStrings);
                $sharedStrings[] = $clean;
            }
            return $ssIndexMap[$clean];
        };

        // Precompute style indices matching styles.xml xf definitions:
        //  0 = default
        //  1 = title banner (filled across merged range A1:LastCol1)
        //  2 = subtitle metadata bar (filled across merged range A2:LastCol2)
        //  3 = table header left
        //  4 = table header right
        //  5 = data SKU even
        //  6 = data SKU odd
        //  7 = data name even (wrapped)
        //  8 = data name odd (wrapped)
        //  9 = data desc even (wrapped)
        // 10 = data desc odd (wrapped)
        // 11 = data collection even (bold indigo/slate, wrapped)
        // 12 = data collection odd
        // 13 = data money even ($#,##0.00)
        // 14 = data money odd
        // 15 = data int even (#,##0)
        // 16 = data int odd
        // 17 = data location even (wrapped)
        // 18 = data location odd
        // 19 = totals text left
        // 20 = totals money right
        // 21 = totals int right
        // 22 = empty notice merged row

        $sheetRowsXml = [];

        // Row 1: Title Banner
        $titleSs = $internStr($titleText);
        $r1Cells = '';
        for ($c = 0; $c < $colCount; $c++) {
            $ref = self::colIndexToLetters($c) . '1';
            if ($c === 0) {
                $r1Cells .= "<c r=\"{$ref}\" t=\"s\" s=\"1\"><v>{$titleSs}</v></c>";
            } else {
                $r1Cells .= "<c r=\"{$ref}\" s=\"1\"/>";
            }
        }
        $sheetRowsXml[] = "<row r=\"1\" ht=\"32\" customHeight=\"1\">{$r1Cells}</row>";

        // Row 2: Subtitle Metadata Bar
        $subSs = $internStr($subtitleText);
        $r2Cells = '';
        for ($c = 0; $c < $colCount; $c++) {
            $ref = self::colIndexToLetters($c) . '2';
            if ($c === 0) {
                $r2Cells .= "<c r=\"{$ref}\" t=\"s\" s=\"2\"><v>{$subSs}</v></c>";
            } else {
                $r2Cells .= "<c r=\"{$ref}\" s=\"2\"/>";
            }
        }
        $sheetRowsXml[] = "<row r=\"2\" ht=\"21\" customHeight=\"1\">{$r2Cells}</row>";

        // Row 3: Breathing spacer
        $sheetRowsXml[] = '<row r="3" ht="8" customHeight="1"/>';

        // Row 4: Table Header Row
        $r4Cells = '';
        foreach ($cols as $c => $col) {
            $ref = self::colIndexToLetters($c) . '4';
            $isRight = in_array($col['type'], ['money', 'formula_money', 'int'], true);
            $hdrStyle = $isRight ? 4 : 3;
            $lblSs = $internStr($col['label']);
            $r4Cells .= "<c r=\"{$ref}\" t=\"s\" s=\"{$hdrStyle}\"><v>{$lblSs}</v></c>";
        }
        $sheetRowsXml[] = "<row r=\"4\" ht=\"26\" customHeight=\"1\">{$r4Cells}</row>";

        // Map column widths by key for wrapped line calculation
        $widthByKey = [];
        $colLetterByKey = [];
        foreach ($cols as $c => $col) {
            $widthByKey[$col['key']] = $col['width'];
            $colLetterByKey[$col['key']] = self::colIndexToLetters($c);
        }

        $rowCount = count($rows);
        $dataStartRow = 5;
        $lastDataRow = $rowCount > 0 ? ($dataStartRow + $rowCount - 1) : $dataStartRow;

        if ($rowCount === 0) {
            $emptySs = $internStr('No products matched the selected filter criteria.');
            $emptyCells = '';
            for ($c = 0; $c < $colCount; $c++) {
                $ref = self::colIndexToLetters($c) . '5';
                if ($c === 0) {
                    $emptyCells .= "<c r=\"{$ref}\" t=\"s\" s=\"22\"><v>{$emptySs}</v></c>";
                } else {
                    $emptyCells .= "<c r=\"{$ref}\" s=\"22\"/>";
                }
            }
            $sheetRowsXml[] = "<row r=\"5\" ht=\"28\" customHeight=\"1\">{$emptyCells}</row>";
            $lastRowNum = 5;
        } else {
            foreach ($rows as $idx => $item) {
                $excelRow = $dataStartRow + $idx;
                $isOdd = ($idx % 2) === 1;

                // Estimate wrapped line count cleanly across text columns
                $nameLines = self::estimateWrappedLines((string)$item['name'], (int)floor(($widthByKey['name'] ?? 32) - 3));
                $descLines = self::estimateWrappedLines((string)$item['description'], (int)floor(($widthByKey['description'] ?? 36) - 3));
                $collLines = self::estimateWrappedLines((string)$item['collection'], (int)floor(($widthByKey['collection'] ?? 20) - 2));
                $locLines = self::estimateWrappedLines((string)$item['default_location'], (int)floor(($widthByKey['default_location'] ?? 18) - 2));
                $maxLines = max(1, $nameLines, $descLines, $collLines, $locLines);
                $rowHt = $maxLines <= 1 ? 22.0 : round(min(260.0, max(25.0, $maxLines * 14.5 + 8.0)), 1);

                $cellsXml = '';
                foreach ($cols as $c => $col) {
                    $colLet = self::colIndexToLetters($c);
                    $ref = "{$colLet}{$excelRow}";
                    $key = $col['key'];
                    $type = $col['type'];

                    if ($type === 'text') {
                        $style = $isOdd ? 6 : 5;
                        $sId = $internStr((string)($item[$key] ?? ''));
                        $cellsXml .= "<c r=\"{$ref}\" t=\"s\" s=\"{$style}\"><v>{$sId}</v></c>";
                    } elseif ($type === 'name') {
                        $style = $isOdd ? 8 : 7;
                        $sId = $internStr((string)($item[$key] ?? ''));
                        $cellsXml .= "<c r=\"{$ref}\" t=\"s\" s=\"{$style}\"><v>{$sId}</v></c>";
                    } elseif ($type === 'desc') {
                        $style = $isOdd ? 10 : 9;
                        $sId = $internStr((string)($item[$key] ?? ''));
                        $cellsXml .= "<c r=\"{$ref}\" t=\"s\" s=\"{$style}\"><v>{$sId}</v></c>";
                    } elseif ($type === 'coll') {
                        $style = $isOdd ? 12 : 11;
                        $sId = $internStr((string)($item[$key] ?? 'GENERAL'));
                        $cellsXml .= "<c r=\"{$ref}\" t=\"s\" s=\"{$style}\"><v>{$sId}</v></c>";
                    } elseif ($type === 'loc') {
                        $style = $isOdd ? 18 : 17;
                        $sId = $internStr((string)($item[$key] ?? 'MAIN WAREHOUSE'));
                        $cellsXml .= "<c r=\"{$ref}\" t=\"s\" s=\"{$style}\"><v>{$sId}</v></c>";
                    } elseif ($type === 'money') {
                        $style = $isOdd ? 14 : 13;
                        $numStr = number_format((float)($item[$key] ?? 0), 2, '.', '');
                        $cellsXml .= "<c r=\"{$ref}\" s=\"{$style}\"><v>{$numStr}</v></c>";
                    } elseif ($type === 'int') {
                        $style = $isOdd ? 16 : 15;
                        $intStr = (string)(int)($item[$key] ?? 0);
                        $cellsXml .= "<c r=\"{$ref}\" s=\"{$style}\"><v>{$intStr}</v></c>";
                    } elseif ($type === 'formula_money') {
                        $style = $isOdd ? 14 : 13;
                        $costLet = $colLetterByKey['unit_cost'] ?? 'F';
                        $stkLet = $colLetterByKey['stock_qty'] ?? 'G';
                        $valStr = number_format((float)($item[$key] ?? 0), 2, '.', '');
                        $cellsXml .= "<c r=\"{$ref}\" s=\"{$style}\"><f>{$costLet}{$excelRow}*{$stkLet}{$excelRow}</f><v>{$valStr}</v></c>";
                    }
                }
                $sheetRowsXml[] = "<row r=\"{$excelRow}\" ht=\"{$rowHt}\" customHeight=\"1\">{$cellsXml}</row>";
            }

            // Summary Totals Row immediately below last data row
            $totalRowNum = $lastDataRow + 1;
            $totCellsXml = '';
            $totLabelSs = $internStr(number_format($rowCount) . ($rowCount === 1 ? ' Product' : ' Products'));
            $totTagSs = $internStr('TOTAL');

            foreach ($cols as $c => $col) {
                $colLet = self::colIndexToLetters($c);
                $ref = "{$colLet}{$totalRowNum}";
                $type = $col['type'];

                if ($col['key'] === 'sku') {
                    $totCellsXml .= "<c r=\"{$ref}\" t=\"s\" s=\"19\"><v>{$totTagSs}</v></c>";
                } elseif ($col['key'] === 'name') {
                    $totCellsXml .= "<c r=\"{$ref}\" t=\"s\" s=\"19\"><v>{$totLabelSs}</v></c>";
                } elseif ($type === 'int') {
                    $v = (string)(int)$layout['total_stock'];
                    $totCellsXml .= "<c r=\"{$ref}\" s=\"21\"><f>SUBTOTAL(9,{$colLet}{$dataStartRow}:{$colLet}{$lastDataRow})</f><v>{$v}</v></c>";
                } elseif ($col['key'] === 'stock_value') {
                    $v = number_format((float)$layout['total_stock_value'], 2, '.', '');
                    $totCellsXml .= "<c r=\"{$ref}\" s=\"20\"><f>SUBTOTAL(9,{$colLet}{$dataStartRow}:{$colLet}{$lastDataRow})</f><v>{$v}</v></c>";
                } elseif ($type === 'money') {
                    $totCellsXml .= "<c r=\"{$ref}\" s=\"20\"/>";
                } else {
                    $totCellsXml .= "<c r=\"{$ref}\" s=\"19\"/>";
                }
            }
            $sheetRowsXml[] = "<row r=\"{$totalRowNum}\" ht=\"25\" customHeight=\"1\">{$totCellsXml}</row>";
            $lastRowNum = $totalRowNum;
        }

        // Build <cols> XML
        $colsXml = '';
        foreach ($cols as $c => $col) {
            $colNum = $c + 1;
            $w = number_format((float)$col['width'], 2, '.', '');
            $colsXml .= "<col min=\"{$colNum}\" max=\"{$colNum}\" width=\"{$w}\" customWidth=\"1\"/>";
        }

        // Build <autoFilter> and <mergeCells> in strict ECMA-376 order
        $autoFilterXml = $rowCount > 0
            ? "<autoFilter ref=\"A4:{$lastColLetter}{$lastDataRow}\"/>"
            : '';

        $merges = [
            "A1:{$lastColLetter}1",
            "A2:{$lastColLetter}2",
        ];
        if ($rowCount === 0) {
            $merges[] = "A5:{$lastColLetter}5";
        }
        $mergeXml = '<mergeCells count="' . count($merges) . '">';
        foreach ($merges as $mRef) {
            $mergeXml .= "<mergeCell ref=\"{$mRef}\"/>";
        }
        $mergeXml .= '</mergeCells>';

        $sheet1Xml = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            . '<worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main"'
            . ' xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships">'
            . '<sheetPr><pageSetUpPr fitToPage="1"/></sheetPr>'
            . "<dimension ref=\"A1:{$lastColLetter}{$lastRowNum}\"/>"
            . '<sheetViews><sheetView tabSelected="1" workbookViewId="0">'
            . '<pane ySplit="4" topLeftCell="A5" activePane="bottomLeft" state="frozen"/>'
            . '<selection pane="bottomLeft" activeCell="A5" sqref="A5"/>'
            . '</sheetView></sheetViews>'
            . '<sheetFormatPr defaultRowHeight="22" customHeight="0"/>'
            . "<cols>{$colsXml}</cols>"
            . '<sheetData>' . implode('', $sheetRowsXml) . '</sheetData>'
            . $autoFilterXml
            . $mergeXml
            . '<printOptions headings="0" gridLines="1"/>'
            . '<pageMargins left="0.4" right="0.4" top="0.5" bottom="0.5" header="0.25" footer="0.25"/>'
            . '<pageSetup orientation="landscape" fitToWidth="1" fitToHeight="0" paperSize="1"/>'
            . '</worksheet>';

        // SharedStrings XML
        $siXml = '';
        foreach ($sharedStrings as $str) {
            $escaped = self::escapeXml($str);
            $preserve = (preg_match('/^\s|\s$/u', $str) === 1) ? ' xml:space="preserve"' : '';
            $siXml .= "<si><t{$preserve}>{$escaped}</t></si>";
        }
        $ssTotal = count($sharedStrings);
        $sharedStringsXml = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            . '<sst xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main"'
            . " count=\"{$ssTotal}\" uniqueCount=\"{$ssTotal}\">{$siXml}</sst>";

        $stylesXml = self::buildXlsxStylesXml();
        $sheetEscapedTitle = self::escapeXml(self::SHEET_TITLE);
        $createdIso = gmdate('Y-m-d\TH:i:s\Z');
        $creatorXml = self::escapeXml((string)($meta['company_name'] ?? 'MDash ERP'));

        $workbookXml = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            . '<workbook xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main"'
            . ' xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships">'
            . '<bookViews><workbookView xWindow="0" yWindow="0" windowWidth="24000" windowHeight="14000"/></bookViews>'
            . '<sheets>'
            . "<sheet name=\"{$sheetEscapedTitle}\" sheetId=\"1\" r:id=\"rId1\"/>"
            . '</sheets>'
            . '<definedNames>'
            . "<definedName name=\"_xlnm.Print_Titles\" localSheetId=\"0\">'{$sheetEscapedTitle}'!\$4:\$4</definedName>"
            . '</definedNames>'
            . '</workbook>';

        $workbookRelsXml = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            . '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'
            . '<Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/worksheet" Target="worksheets/sheet1.xml"/>'
            . '<Relationship Id="rId2" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/styles" Target="styles.xml"/>'
            . '<Relationship Id="rId3" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/sharedStrings" Target="sharedStrings.xml"/>'
            . '</Relationships>';

        $rootRelsXml = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            . '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'
            . '<Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument" Target="xl/workbook.xml"/>'
            . '<Relationship Id="rId2" Type="http://schemas.openxmlformats.org/package/2006/relationships/metadata/core-properties" Target="docProps/core.xml"/>'
            . '<Relationship Id="rId3" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/extended-properties" Target="docProps/app.xml"/>'
            . '</Relationships>';

        $coreXml = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            . '<cp:coreProperties xmlns:cp="http://schemas.openxmlformats.org/package/2006/metadata/core-properties"'
            . ' xmlns:dc="http://purl.org/dc/elements/1.1/"'
            . ' xmlns:dcterms="http://purl.org/dc/terms/"'
            . ' xmlns:xsi="http://www.w3.org/2001/XMLSchema-instance">'
            . '<dc:title>Product Catalog Export</dc:title>'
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
            . '<Override PartName="/xl/worksheets/sheet1.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.worksheet+xml"/>'
            . '<Override PartName="/xl/styles.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.styles+xml"/>'
            . '<Override PartName="/xl/sharedStrings.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.sharedStrings+xml"/>'
            . '<Override PartName="/docProps/core.xml" ContentType="application/vnd.openxmlformats-package.core-properties+xml"/>'
            . '<Override PartName="/docProps/app.xml" ContentType="application/vnd.openxmlformats-officedocument.extended-properties+xml"/>'
            . '</Types>';

        return self::buildZipArchiveInMemory([
            '[Content_Types].xml'        => $contentTypesXml,
            '_rels/.rels'                => $rootRelsXml,
            'docProps/core.xml'          => $coreXml,
            'docProps/app.xml'           => $appXml,
            'xl/workbook.xml'            => $workbookXml,
            'xl/_rels/workbook.xml.rels' => $workbookRelsXml,
            'xl/styles.xml'              => $stylesXml,
            'xl/sharedStrings.xml'       => $sharedStringsXml,
            'xl/worksheets/sheet1.xml'   => $sheet1Xml,
        ]);
    }

    /**
     * Generates a styled Excel 2003 SpreadsheetML (.xls) workbook.
     */
    public static function buildSpreadsheetMlXls(array $rows, array $meta): string
    {
        $includeCost = !empty($meta['include_cost']);
        $layout = self::computeColumnsAndStats($rows, $includeCost);
        $cols = $layout['columns'];
        $colCount = count($cols);
        $rowCount = count($rows);

        $titleText = self::escapeXml(
            self::sanitizeXmlString(
                strtoupper(trim((string)($meta['company_name'] ?? 'Medical General Products, LLC'))) . ' — PRODUCT CATALOG'
            )
        );
        $subtitleText = self::escapeXml(
            self::sanitizeXmlString(self::buildSubtitleLine($meta, $rowCount, $layout))
        );

        $colWidthMap = [];
        $colIndexByKey = [];
        $colsXml = '';
        foreach ($cols as $idx => $col) {
            $colWidthMap[$col['key']] = $col['width'];
            $colIndexByKey[$col['key']] = $idx + 1;
            $ptWidth = number_format(round($col['width'] * 6.1, 2), 2, '.', '');
            $colsXml .= "<Column ss:Width=\"{$ptWidth}\" ss:AutoFitWidth=\"0\"/>";
        }

        $mergeAcrossAll = $colCount - 1;
        $rowsXml = '';

        // Row 1: Title Banner
        $rowsXml .= "<Row ss:Height=\"32\">"
            . "<Cell ss:MergeAcross=\"{$mergeAcrossAll}\" ss:StyleID=\"sBanner\">"
            . "<Data ss:Type=\"String\">{$titleText}</Data>"
            . "</Cell></Row>\n";

        // Row 2: Subtitle Bar
        $rowsXml .= "<Row ss:Height=\"21\">"
            . "<Cell ss:MergeAcross=\"{$mergeAcrossAll}\" ss:StyleID=\"sSubtitle\">"
            . "<Data ss:Type=\"String\">{$subtitleText}</Data>"
            . "</Cell></Row>\n";

        // Row 3: Spacer
        $rowsXml .= "<Row ss:Height=\"8\"/>\n";

        // Row 4: Table Headers
        $rowsXml .= "<Row ss:Height=\"26\">\n";
        foreach ($cols as $col) {
            $isRight = in_array($col['type'], ['money', 'formula_money', 'int'], true);
            $style = $isRight ? 'sHdrRight' : 'sHdrLeft';
            $lbl = self::escapeXml(self::sanitizeXmlString($col['label']));
            $rowsXml .= "  <Cell ss:StyleID=\"{$style}\"><Data ss:Type=\"String\">{$lbl}</Data></Cell>\n";
        }
        $rowsXml .= "</Row>\n";

        $dataStartRow = 5;
        $lastDataRow = $rowCount > 0 ? ($dataStartRow + $rowCount - 1) : $dataStartRow;

        if ($rowCount === 0) {
            $rowsXml .= "<Row ss:Height=\"28\">"
                . "<Cell ss:MergeAcross=\"{$mergeAcrossAll}\" ss:StyleID=\"sEmpty\">"
                . "<Data ss:Type=\"String\">No products matched the selected filter criteria.</Data>"
                . "</Cell></Row>\n";
        } else {
            $costColNum = $colIndexByKey['unit_cost'] ?? 6;
            $stkColNum = $colIndexByKey['stock_qty'] ?? 7;

            foreach ($rows as $idx => $item) {
                $excelRow = $dataStartRow + $idx;
                $sfx = ($idx % 2) === 1 ? 'Odd' : 'Even';

                $nameLines = self::estimateWrappedLines((string)$item['name'], (int)floor(($colWidthMap['name'] ?? 32) - 3));
                $descLines = self::estimateWrappedLines((string)$item['description'], (int)floor(($colWidthMap['description'] ?? 36) - 3));
                $collLines = self::estimateWrappedLines((string)$item['collection'], (int)floor(($colWidthMap['collection'] ?? 20) - 2));
                $locLines = self::estimateWrappedLines((string)$item['default_location'], (int)floor(($colWidthMap['default_location'] ?? 18) - 2));
                $maxLines = max(1, $nameLines, $descLines, $collLines, $locLines);
                $rowHt = $maxLines <= 1 ? '22' : number_format(min(260.0, max(25.0, $maxLines * 14.5 + 8.0)), 1, '.', '');

                $rowsXml .= "<Row ss:Height=\"{$rowHt}\">\n";
                foreach ($cols as $col) {
                    $k = $col['key'];
                    $type = $col['type'];

                    if ($type === 'text') {
                        $val = self::escapeXml(self::sanitizeXmlString((string)($item[$k] ?? '')));
                        $rowsXml .= "  <Cell ss:StyleID=\"sSku{$sfx}\"><Data ss:Type=\"String\">{$val}</Data></Cell>\n";
                    } elseif ($type === 'name') {
                        $val = self::escapeXml(self::sanitizeXmlString((string)($item[$k] ?? '')));
                        $rowsXml .= "  <Cell ss:StyleID=\"sName{$sfx}\"><Data ss:Type=\"String\">{$val}</Data></Cell>\n";
                    } elseif ($type === 'desc') {
                        $val = self::escapeXml(self::sanitizeXmlString((string)($item[$k] ?? '')));
                        $rowsXml .= "  <Cell ss:StyleID=\"sDesc{$sfx}\"><Data ss:Type=\"String\">{$val}</Data></Cell>\n";
                    } elseif ($type === 'coll') {
                        $val = self::escapeXml(self::sanitizeXmlString((string)($item[$k] ?? 'GENERAL')));
                        $rowsXml .= "  <Cell ss:StyleID=\"sColl{$sfx}\"><Data ss:Type=\"String\">{$val}</Data></Cell>\n";
                    } elseif ($type === 'loc') {
                        $val = self::escapeXml(self::sanitizeXmlString((string)($item[$k] ?? 'MAIN WAREHOUSE')));
                        $rowsXml .= "  <Cell ss:StyleID=\"sLoc{$sfx}\"><Data ss:Type=\"String\">{$val}</Data></Cell>\n";
                    } elseif ($type === 'money') {
                        $num = number_format((float)($item[$k] ?? 0), 2, '.', '');
                        $rowsXml .= "  <Cell ss:StyleID=\"sMoney{$sfx}\"><Data ss:Type=\"Number\">{$num}</Data></Cell>\n";
                    } elseif ($type === 'int') {
                        $num = (int)($item[$k] ?? 0);
                        $rowsXml .= "  <Cell ss:StyleID=\"sInt{$sfx}\"><Data ss:Type=\"Number\">{$num}</Data></Cell>\n";
                    } elseif ($type === 'formula_money') {
                        $num = number_format((float)($item[$k] ?? 0), 2, '.', '');
                        $formula = "=R{$excelRow}C{$costColNum}*R{$excelRow}C{$stkColNum}";
                        $rowsXml .= "  <Cell ss:StyleID=\"sMoney{$sfx}\" ss:Formula=\"{$formula}\"><Data ss:Type=\"Number\">{$num}</Data></Cell>\n";
                    }
                }
                $rowsXml .= "</Row>\n";
            }

            // Summary Totals Row
            $totLabel = self::escapeXml(
                number_format($rowCount) . ($rowCount === 1 ? ' Product' : ' Products')
            );
            $rowsXml .= "<Row ss:Height=\"25\">\n";
            foreach ($cols as $colIdx => $col) {
                $colNum = $colIdx + 1;
                $type = $col['type'];
                if ($col['key'] === 'sku') {
                    $rowsXml .= "  <Cell ss:StyleID=\"sTotLeft\"><Data ss:Type=\"String\">TOTAL</Data></Cell>\n";
                } elseif ($col['key'] === 'name') {
                    $rowsXml .= "  <Cell ss:StyleID=\"sTotLeft\"><Data ss:Type=\"String\">{$totLabel}</Data></Cell>\n";
                } elseif ($type === 'int') {
                    $v = (int)$layout['total_stock'];
                    $f = "=SUBTOTAL(9,R{$dataStartRow}C{$colNum}:R{$lastDataRow}C{$colNum})";
                    $rowsXml .= "  <Cell ss:StyleID=\"sTotInt\" ss:Formula=\"{$f}\"><Data ss:Type=\"Number\">{$v}</Data></Cell>\n";
                } elseif ($col['key'] === 'stock_value') {
                    $v = number_format((float)$layout['total_stock_value'], 2, '.', '');
                    $f = "=SUBTOTAL(9,R{$dataStartRow}C{$colNum}:R{$lastDataRow}C{$colNum})";
                    $rowsXml .= "  <Cell ss:StyleID=\"sTotMoney\" ss:Formula=\"{$f}\"><Data ss:Type=\"Number\">{$v}</Data></Cell>\n";
                } elseif ($type === 'money') {
                    $rowsXml .= "  <Cell ss:StyleID=\"sTotMoney\"/>\n";
                } else {
                    $rowsXml .= "  <Cell ss:StyleID=\"sTotLeft\"/>\n";
                }
            }
            $rowsXml .= "</Row>\n";
        }

        $autoFilterXml = $rowCount > 0
            ? "<AutoFilter x:Range=\"R4C1:R{$lastDataRow}C{$colCount}\" xmlns=\"urn:schemas-microsoft-com:office:excel\"/>"
            : '';

        $sheetName = self::escapeXml(self::SHEET_TITLE);
        $creator = self::escapeXml(self::sanitizeXmlString((string)($meta['company_name'] ?? 'MDash ERP')));

        return "<?xml version=\"1.0\" encoding=\"UTF-8\"?>\n"
            . "<?mso-application progid=\"Excel.Sheet\"?>\n"
            . "<Workbook xmlns=\"urn:schemas-microsoft-com:office:spreadsheet\"\n"
            . " xmlns:o=\"urn:schemas-microsoft-com:office:office\"\n"
            . " xmlns:x=\"urn:schemas-microsoft-com:office:excel\"\n"
            . " xmlns:ss=\"urn:schemas-microsoft-com:office:spreadsheet\">\n"
            . " <DocumentProperties xmlns=\"urn:schemas-microsoft-com:office:office\">\n"
            . "  <Title>Product Catalog Export</Title>\n"
            . "  <Author>{$creator}</Author>\n"
            . " </DocumentProperties>\n"
            . self::buildSpreadsheetMlStylesXml()
            . " <Worksheet ss:Name=\"{$sheetName}\">\n"
            . "  <Names><NamedRange ss:Name=\"Print_Titles\" ss:RefersTo=\"='{$sheetName}'!R4\"/></Names>\n"
            . "  <Table ss:DefaultRowHeight=\"22\">\n"
            . "   {$colsXml}\n"
            . $rowsXml
            . "  </Table>\n"
            . "  <WorksheetOptions xmlns=\"urn:schemas-microsoft-com:office:excel\">\n"
            . "   <PageSetup>\n"
            . "    <Layout x:Orientation=\"Landscape\"/>\n"
            . "    <PageMargins x:Bottom=\"0.5\" x:Left=\"0.4\" x:Right=\"0.4\" x:Top=\"0.5\"/>\n"
            . "   </PageSetup>\n"
            . "   <FitToPage/>\n"
            . "   <Print><FitWidth>1</FitWidth><FitHeight>0</FitHeight><ValidPrinterInfo/></Print>\n"
            . "   <FreezePanes/>\n"
            . "   <FrozenNoSplit/>\n"
            . "   <SplitHorizontal>4</SplitHorizontal>\n"
            . "   <TopRowBottomPane>4</TopRowBottomPane>\n"
            . "   <ActivePane>2</ActivePane>\n"
            . "  </WorksheetOptions>\n"
            . "  {$autoFilterXml}\n"
            . " </Worksheet>\n"
            . "</Workbook>\n";
    }

    /**
     * Generates clean UTF-8 BOM CSV with CSV formula injection neutralization.
     */
    public static function buildCsv(array $rows, bool $includeCost): string
    {
        $fp = fopen('php://temp', 'r+');
        fwrite($fp, "\xEF\xBB\xBF");

        $headers = $includeCost
            ? ['SKU', 'Product Name', 'Description', 'Collection', 'Price', 'Unit Cost', 'Stock', 'Stock Value', 'Location']
            : ['SKU', 'Product Name', 'Description', 'Collection', 'Price', 'Stock', 'Location'];
        fputcsv($fp, mdash_sanitize_csv_row($headers));

        foreach ($rows as $r) {
            $line = [
                $r['sku'],
                $r['name'],
                $r['description'],
                $r['collection'],
                number_format((float)$r['final_price'], 2, '.', ''),
            ];
            if ($includeCost) {
                $line[] = number_format((float)($r['unit_cost'] ?? 0), 2, '.', '');
            }
            $line[] = (string)(int)$r['stock_qty'];
            if ($includeCost) {
                $line[] = number_format((float)($r['stock_value'] ?? 0), 2, '.', '');
            }
            $line[] = $r['default_location'];
            fputcsv($fp, mdash_sanitize_csv_row($line));
        }

        rewind($fp);
        $csv = (string)stream_get_contents($fp);
        fclose($fp);
        return $csv;
    }

    private static function buildXlsxStylesXml(): string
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
            // 5: SKU even (Text format 49)
            . '<xf numFmtId="49" fontId="4" fillId="5" borderId="3" xfId="0" applyNumberFormat="1" applyFont="1" applyFill="1" applyBorder="1" applyAlignment="1"><alignment horizontal="left" vertical="center"/></xf>'
            // 6: SKU odd
            . '<xf numFmtId="49" fontId="4" fillId="6" borderId="3" xfId="0" applyNumberFormat="1" applyFont="1" applyFill="1" applyBorder="1" applyAlignment="1"><alignment horizontal="left" vertical="center"/></xf>'
            // 7: Name even (wrap)
            . '<xf numFmtId="0" fontId="4" fillId="5" borderId="3" xfId="0" applyFont="1" applyFill="1" applyBorder="1" applyAlignment="1"><alignment horizontal="left" vertical="center" wrapText="1"/></xf>'
            // 8: Name odd (wrap)
            . '<xf numFmtId="0" fontId="4" fillId="6" borderId="3" xfId="0" applyFont="1" applyFill="1" applyBorder="1" applyAlignment="1"><alignment horizontal="left" vertical="center" wrapText="1"/></xf>'
            // 9: Desc even (wrap)
            . '<xf numFmtId="0" fontId="6" fillId="5" borderId="3" xfId="0" applyFont="1" applyFill="1" applyBorder="1" applyAlignment="1"><alignment horizontal="left" vertical="center" wrapText="1"/></xf>'
            // 10: Desc odd (wrap)
            . '<xf numFmtId="0" fontId="6" fillId="6" borderId="3" xfId="0" applyFont="1" applyFill="1" applyBorder="1" applyAlignment="1"><alignment horizontal="left" vertical="center" wrapText="1"/></xf>'
            // 11: Collection even (wrap)
            . '<xf numFmtId="0" fontId="5" fillId="5" borderId="3" xfId="0" applyFont="1" applyFill="1" applyBorder="1" applyAlignment="1"><alignment horizontal="left" vertical="center" wrapText="1"/></xf>'
            // 12: Collection odd (wrap)
            . '<xf numFmtId="0" fontId="5" fillId="6" borderId="3" xfId="0" applyFont="1" applyFill="1" applyBorder="1" applyAlignment="1"><alignment horizontal="left" vertical="center" wrapText="1"/></xf>'
            // 13: Money even ($#,##0.00)
            . '<xf numFmtId="164" fontId="0" fillId="5" borderId="3" xfId="0" applyNumberFormat="1" applyFont="1" applyFill="1" applyBorder="1" applyAlignment="1"><alignment horizontal="right" vertical="center"/></xf>'
            // 14: Money odd ($#,##0.00)
            . '<xf numFmtId="164" fontId="0" fillId="6" borderId="3" xfId="0" applyNumberFormat="1" applyFont="1" applyFill="1" applyBorder="1" applyAlignment="1"><alignment horizontal="right" vertical="center"/></xf>'
            // 15: Int even (#,##0)
            . '<xf numFmtId="165" fontId="0" fillId="5" borderId="3" xfId="0" applyNumberFormat="1" applyFont="1" applyFill="1" applyBorder="1" applyAlignment="1"><alignment horizontal="right" vertical="center"/></xf>'
            // 16: Int odd (#,##0)
            . '<xf numFmtId="165" fontId="0" fillId="6" borderId="3" xfId="0" applyNumberFormat="1" applyFont="1" applyFill="1" applyBorder="1" applyAlignment="1"><alignment horizontal="right" vertical="center"/></xf>'
            // 17: Location even (wrap)
            . '<xf numFmtId="0" fontId="6" fillId="5" borderId="3" xfId="0" applyFont="1" applyFill="1" applyBorder="1" applyAlignment="1"><alignment horizontal="left" vertical="center" wrapText="1"/></xf>'
            // 18: Location odd (wrap)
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

    private static function buildSpreadsheetMlStylesXml(): string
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
            . "  <Style ss:ID=\"sSkuEven\"><Alignment ss:Horizontal=\"Left\" ss:Vertical=\"Center\"/>{$grid}<Font ss:FontName=\"Calibri\" ss:Size=\"10\" ss:Bold=\"1\" ss:Color=\"#0F172A\"/><Interior ss:Color=\"#FFFFFF\" ss:Pattern=\"Solid\"/><NumberFormat ss:Format=\"@\"/></Style>\n"
            . "  <Style ss:ID=\"sSkuOdd\"><Alignment ss:Horizontal=\"Left\" ss:Vertical=\"Center\"/>{$grid}<Font ss:FontName=\"Calibri\" ss:Size=\"10\" ss:Bold=\"1\" ss:Color=\"#0F172A\"/><Interior ss:Color=\"#F8FAFC\" ss:Pattern=\"Solid\"/><NumberFormat ss:Format=\"@\"/></Style>\n"
            . "  <Style ss:ID=\"sNameEven\"><Alignment ss:Horizontal=\"Left\" ss:Vertical=\"Center\" ss:WrapText=\"1\"/>{$grid}<Font ss:FontName=\"Calibri\" ss:Size=\"10\" ss:Bold=\"1\" ss:Color=\"#0F172A\"/><Interior ss:Color=\"#FFFFFF\" ss:Pattern=\"Solid\"/></Style>\n"
            . "  <Style ss:ID=\"sNameOdd\"><Alignment ss:Horizontal=\"Left\" ss:Vertical=\"Center\" ss:WrapText=\"1\"/>{$grid}<Font ss:FontName=\"Calibri\" ss:Size=\"10\" ss:Bold=\"1\" ss:Color=\"#0F172A\"/><Interior ss:Color=\"#F8FAFC\" ss:Pattern=\"Solid\"/></Style>\n"
            . "  <Style ss:ID=\"sDescEven\"><Alignment ss:Horizontal=\"Left\" ss:Vertical=\"Center\" ss:WrapText=\"1\"/>{$grid}<Font ss:FontName=\"Calibri\" ss:Size=\"10\" ss:Color=\"#475569\"/><Interior ss:Color=\"#FFFFFF\" ss:Pattern=\"Solid\"/></Style>\n"
            . "  <Style ss:ID=\"sDescOdd\"><Alignment ss:Horizontal=\"Left\" ss:Vertical=\"Center\" ss:WrapText=\"1\"/>{$grid}<Font ss:FontName=\"Calibri\" ss:Size=\"10\" ss:Color=\"#475569\"/><Interior ss:Color=\"#F8FAFC\" ss:Pattern=\"Solid\"/></Style>\n"
            . "  <Style ss:ID=\"sCollEven\"><Alignment ss:Horizontal=\"Left\" ss:Vertical=\"Center\" ss:WrapText=\"1\"/>{$grid}<Font ss:FontName=\"Calibri\" ss:Size=\"9.5\" ss:Bold=\"1\" ss:Color=\"#3730A3\"/><Interior ss:Color=\"#FFFFFF\" ss:Pattern=\"Solid\"/></Style>\n"
            . "  <Style ss:ID=\"sCollOdd\"><Alignment ss:Horizontal=\"Left\" ss:Vertical=\"Center\" ss:WrapText=\"1\"/>{$grid}<Font ss:FontName=\"Calibri\" ss:Size=\"9.5\" ss:Bold=\"1\" ss:Color=\"#3730A3\"/><Interior ss:Color=\"#F8FAFC\" ss:Pattern=\"Solid\"/></Style>\n"
            . "  <Style ss:ID=\"sMoneyEven\"><Alignment ss:Horizontal=\"Right\" ss:Vertical=\"Center\"/>{$grid}<Font ss:FontName=\"Calibri\" ss:Size=\"10.5\" ss:Color=\"#0F172A\"/><Interior ss:Color=\"#FFFFFF\" ss:Pattern=\"Solid\"/><NumberFormat ss:Format=\"&quot;$&quot;#,##0.00\"/></Style>\n"
            . "  <Style ss:ID=\"sMoneyOdd\"><Alignment ss:Horizontal=\"Right\" ss:Vertical=\"Center\"/>{$grid}<Font ss:FontName=\"Calibri\" ss:Size=\"10.5\" ss:Color=\"#0F172A\"/><Interior ss:Color=\"#F8FAFC\" ss:Pattern=\"Solid\"/><NumberFormat ss:Format=\"&quot;$&quot;#,##0.00\"/></Style>\n"
            . "  <Style ss:ID=\"sIntEven\"><Alignment ss:Horizontal=\"Right\" ss:Vertical=\"Center\"/>{$grid}<Font ss:FontName=\"Calibri\" ss:Size=\"10.5\" ss:Color=\"#0F172A\"/><Interior ss:Color=\"#FFFFFF\" ss:Pattern=\"Solid\"/><NumberFormat ss:Format=\"#,##0\"/></Style>\n"
            . "  <Style ss:ID=\"sIntOdd\"><Alignment ss:Horizontal=\"Right\" ss:Vertical=\"Center\"/>{$grid}<Font ss:FontName=\"Calibri\" ss:Size=\"10.5\" ss:Color=\"#0F172A\"/><Interior ss:Color=\"#F8FAFC\" ss:Pattern=\"Solid\"/><NumberFormat ss:Format=\"#,##0\"/></Style>\n"
            . "  <Style ss:ID=\"sLocEven\"><Alignment ss:Horizontal=\"Left\" ss:Vertical=\"Center\" ss:WrapText=\"1\"/>{$grid}<Font ss:FontName=\"Calibri\" ss:Size=\"10\" ss:Color=\"#475569\"/><Interior ss:Color=\"#FFFFFF\" ss:Pattern=\"Solid\"/></Style>\n"
            . "  <Style ss:ID=\"sLocOdd\"><Alignment ss:Horizontal=\"Left\" ss:Vertical=\"Center\" ss:WrapText=\"1\"/>{$grid}<Font ss:FontName=\"Calibri\" ss:Size=\"10\" ss:Color=\"#475569\"/><Interior ss:Color=\"#F8FAFC\" ss:Pattern=\"Solid\"/></Style>\n"
            . "  <Style ss:ID=\"sTotLeft\"><Alignment ss:Horizontal=\"Left\" ss:Vertical=\"Center\"/>{$totBorders}<Font ss:FontName=\"Calibri\" ss:Size=\"10\" ss:Bold=\"1\" ss:Color=\"#0F172A\"/><Interior ss:Color=\"#F1F5F9\" ss:Pattern=\"Solid\"/></Style>\n"
            . "  <Style ss:ID=\"sTotMoney\"><Alignment ss:Horizontal=\"Right\" ss:Vertical=\"Center\"/>{$totBorders}<Font ss:FontName=\"Calibri\" ss:Size=\"10\" ss:Bold=\"1\" ss:Color=\"#0F172A\"/><Interior ss:Color=\"#F1F5F9\" ss:Pattern=\"Solid\"/><NumberFormat ss:Format=\"&quot;$&quot;#,##0.00\"/></Style>\n"
            . "  <Style ss:ID=\"sTotInt\"><Alignment ss:Horizontal=\"Right\" ss:Vertical=\"Center\"/>{$totBorders}<Font ss:FontName=\"Calibri\" ss:Size=\"10\" ss:Bold=\"1\" ss:Color=\"#0F172A\"/><Interior ss:Color=\"#F1F5F9\" ss:Pattern=\"Solid\"/><NumberFormat ss:Format=\"#,##0\"/></Style>\n"
            . "  <Style ss:ID=\"sEmpty\"><Alignment ss:Horizontal=\"Center\" ss:Vertical=\"Center\"/>{$grid}<Font ss:FontName=\"Calibri\" ss:Size=\"10\" ss:Color=\"#475569\"/><Interior ss:Color=\"#F8FAFC\" ss:Pattern=\"Solid\"/></Style>\n"
            . " </Styles>\n";
    }

    /**
     * Packages files into a compliant PKZIP archive purely in memory (zero temp files).
     *
     * @param array<string,string> $entries [zipPath => rawContent]
     */
    private static function buildZipArchiveInMemory(array $entries): string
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
                $method = 8; // deflate
                $payload = $compressed;
            } else {
                $method = 0; // stored
                $payload = $content;
            }
            $compSize = strlen($payload);
            $nameLen = strlen($name);

            // Local file header (30 bytes + filename)
            $localHeader = pack(
                'VvvvvvVVVvv',
                0x04034b50,
                20,         // version needed (2.0)
                0x0800,     // UTF-8 filename flag
                $method,
                $dosTime,
                $dosDate,
                $crc,
                $compSize,
                $uncompSize,
                $nameLen,
                0           // extra length
            ) . $name;

            $localData .= $localHeader . $payload;

            // Central directory header (46 bytes + filename)
            $centralDir .= pack(
                'VvvvvvvVVVvvvvvVV',
                0x02014b50,
                20,         // version made by
                20,         // version needed
                0x0800,     // UTF-8 flag
                $method,
                $dosTime,
                $dosDate,
                $crc,
                $compSize,
                $uncompSize,
                $nameLen,
                0,          // extra length
                0,          // comment length
                0,          // disk start
                0,          // internal attrs
                0,          // external attrs
                $offset
            ) . $name;

            $offset += strlen($localHeader) + $compSize;
            $count++;
        }

        $cdSize = strlen($centralDir);
        $eocd = pack(
            'VvvvvVVv',
            0x06054b50,
            0,          // disk number
            0,          // cd disk
            $count,
            $count,
            $cdSize,
            $offset,
            0           // comment length
        );

        return $localData . $centralDir . $eocd;
    }

    private static function buildSubtitleLine(array $meta, int $count, array $layout): string
    {
        $parts = [
            'Exported ' . (string)($meta['exported_at'] ?? date('M j, Y')),
            number_format($count) . ($count === 1 ? ' Product' : ' Products'),
            number_format((int)($layout['collections_count'] ?? 0)) . ' Collections',
        ];

        $cat = trim((string)($meta['category'] ?? ''));
        $search = trim((string)($meta['search'] ?? ''));
        if ($cat !== '' && strcasecmp($cat, 'All') !== 0) {
            $parts[] = 'Collection: ' . $cat;
        }
        if ($search !== '') {
            $parts[] = 'Search: "' . $search . '"';
        }
        if ($cat === '' && $search === '') {
            $parts[] = 'Full Catalog';
        }
        if (!empty($meta['include_cost'])) {
            $parts[] = 'Stock Units: ' . number_format((int)($layout['total_stock'] ?? 0));
            $parts[] = 'Inventory Value: $' . number_format((float)($layout['total_stock_value'] ?? 0), 2);
        }

        return implode('   |   ', $parts);
    }

    private static function formatExportTimestamp(): string
    {
        try {
            $tzName = defined('APP_TIMEZONE') ? APP_TIMEZONE : 'America/New_York';
            $dt = new \DateTimeImmutable('now', new \DateTimeZone($tzName));
            return $dt->format('M j, Y g:i A T');
        } catch (\Throwable $e) {
            return date('M j, Y g:i A');
        }
    }

    private static function estimateWrappedLines(string $text, int $charsPerLine): int
    {
        $clean = trim($text);
        if ($clean === '' || $charsPerLine <= 1) {
            return 1;
        }

        // Uppercase strings render noticeably wider in Calibri/Arial than mixed case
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

    private static function colIndexToLetters(int $idx): string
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

    private static function cleanInlineText(string $s): string
    {
        $s = str_replace(["\r\n", "\r", "\n", "\t"], ' ', $s);
        $s = preg_replace('/\s+/u', ' ', $s) ?? $s;
        return trim($s);
    }

    private static function sanitizeXmlString(string $s): string
    {
        return preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/u', '', $s) ?? $s;
    }

    private static function escapeXml(string $s): string
    {
        return htmlspecialchars($s, ENT_XML1 | ENT_QUOTES, 'UTF-8');
    }
}
