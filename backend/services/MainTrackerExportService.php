<?php

namespace Mdash\Services;

use Mdash\Database\Connection;
use mysqli;

require_once MDASH_BACKEND_ROOT . '/access/TextNormalizer.php';

/**
 * Pure-PHP Styled Main Tracker Export Service
 *
 * Generates clean, presentation-ready spreadsheets from `mgp_maintracker`
 * matching the styling, calibration, and format suite of ProductExportService:
 * - `.xlsx`: Native Office Open XML workbook (dark title banner, indigo subtitle
 *   summary bar, dark table header, frozen pane, AutoFilter, zebra rows, wrapped
 *   notes/accounts with calibrated row heights, `@` text format for invoice &
 *   tracking numbers, `$#,##0.00` currency cells, live SUBTOTAL totals row,
 *   landscape fit-to-page print layout).
 * - `.xls`: Styled Excel 2003 SpreadsheetML XML workbook with matching layout.
 * - `.csv`: Clean UTF-8 BOM CSV with normalized dates, plain numeric amounts,
 *   single-line inline text, and formula-injection sanitization.
 */
class MainTrackerExportService
{
    private const MAX_EXPORT_ROWS = 50000;

    public static function streamExport(
        mysqli $conn,
        string $mode = 'all',
        string $q = '',
        string $startDate = '',
        string $endDate = '',
        string $format = 'xlsx'
    ): void {
        $fmt = strtolower(trim($format));
        if (!in_array($fmt, ['xlsx', 'xls', 'csv'], true)) {
            $fmt = 'xlsx';
        }

        $payload = self::buildExportPayload($conn, $mode, $q, $startDate, $endDate, $fmt);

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
     * Builds export bytes and metadata without exiting (testable in CLI).
     *
     * @return array{format:string,mime:string,filename:string,bytes:string,row_count:int}
     */
    public static function buildExportPayload(
        mysqli $conn,
        string $mode = 'all',
        string $q = '',
        string $startDate = '',
        string $endDate = '',
        string $format = 'xlsx'
    ): array {
        $fmt = strtolower(trim($format));
        if (!in_array($fmt, ['xlsx', 'xls', 'csv'], true)) {
            $fmt = 'xlsx';
        }

        $cleanMode = strtolower(trim($mode));
        if (!in_array($cleanMode, ['all', 'open', 'processed'], true)) {
            $cleanMode = 'all';
        }
        $cleanQ = trim($q);
        $cleanStart = preg_match('/^\d{4}-\d{2}-\d{2}$/', trim($startDate)) ? trim($startDate) : '';
        $cleanEnd = preg_match('/^\d{4}-\d{2}-\d{2}$/', trim($endDate)) ? trim($endDate) : '';

        $rows = self::fetchExportRows($conn, $cleanMode, $cleanQ, $cleanStart, $cleanEnd);
        $company = CompanySettingsService::getSettings($conn);
        $companyName = trim((string)($company['company_name'] ?? '')) ?: 'Medical General Products, LLC';

        $meta = [
            'company_name' => $companyName,
            'mode'         => $cleanMode,
            'search'       => $cleanQ,
            'start_date'   => $cleanStart,
            'end_date'     => $cleanEnd,
            'exported_at'  => SpreadsheetExportHelper::formatExportTimestamp(),
        ];

        $prefix = $cleanMode === 'open'
            ? 'MGP_Open_Invoices'
            : ($cleanMode === 'processed' ? 'MGP_Processed_Invoices' : 'MGP_Main_Tracker');
        $parts = [$prefix];
        if ($cleanStart !== '' && $cleanEnd !== '') {
            $parts[] = $cleanStart . '_to_' . $cleanEnd;
        } elseif ($cleanStart !== '') {
            $parts[] = 'from_' . $cleanStart;
        } elseif ($cleanEnd !== '') {
            $parts[] = 'to_' . $cleanEnd;
        }
        if ($cleanQ !== '') {
            $parts[] = 'filtered';
        }
        $parts[] = date('Y-m-d');
        $baseName = implode('_', $parts);

        if ($fmt === 'csv') {
            $bytes = self::buildCsv($rows);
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

    private static function fetchExportRows(
        mysqli $conn,
        string $mode,
        string $q,
        string $startDate,
        string $endDate
    ): array {
        try {
            ErpService::syncMissingInvoicesToTracker($conn);
        } catch (\Throwable $e) {
            error_log('MainTrackerExportService ERP sync skipped: ' . $e->getMessage());
        }

        if (!Connection::tableExists($conn, 'mgp_maintracker')) {
            return [];
        }

        $where = ['(m.is_deleted = 0 OR m.is_deleted IS NULL)'];
        $types = '';
        $params = [];

        if ($mode === 'open') {
            $where[] = "UPPER(TRIM(COALESCE(m.payment_status, ''))) NOT IN ('PAID', 'PAID IN ONE UP', 'WEBSITE PAID', 'PAYLINK PAID', 'DECLINE', 'CANCELLED')";
        } elseif ($mode === 'processed') {
            $where[] = "UPPER(TRIM(COALESCE(m.payment_status, ''))) IN ('PAID', 'PAID IN ONE UP', 'WEBSITE PAID', 'PAYLINK PAID')";
        }

        $hasTracking = Connection::columnExists($conn, 'mgp_maintracker', 'tracking_number');
        if ($q !== '') {
            $like = '%' . $q . '%';
            if ($hasTracking) {
                $where[] = '(m.account_name LIKE ? OR m.inv_no LIKE ? OR m.payment_status LIKE ? OR m.delivery_status LIKE ? OR m.tracking_number LIKE ? OR m.notes LIKE ?)';
                array_push($params, $like, $like, $like, $like, $like, $like);
                $types .= 'ssssss';
            } else {
                $where[] = '(m.account_name LIKE ? OR m.inv_no LIKE ? OR m.payment_status LIKE ? OR m.delivery_status LIKE ? OR m.notes LIKE ?)';
                array_push($params, $like, $like, $like, $like, $like);
                $types .= 'sssss';
            }
        }
        if ($startDate !== '') {
            $where[] = 'DATE(m.date) >= ?';
            $params[] = $startDate;
            $types .= 's';
        }
        if ($endDate !== '') {
            $where[] = 'DATE(m.date) <= ?';
            $params[] = $endDate;
            $types .= 's';
        }

        $whereSql = 'WHERE ' . implode(' AND ', $where);
        $trackSel = $hasTracking ? 'm.tracking_number' : "'' AS tracking_number";

        $raw = Connection::fetchAll(
            $conn,
            "SELECT m.mgptracker_id AS id, m.date, m.account_name, m.inv_no, m.total_amount,
                    m.payment_status, m.delivery_status, {$trackSel}, m.notes,
                    COALESCE(NULLIF(TRIM(u.emp_name), ''), NULLIF(TRIM(m.uploaded_by), ''), '') AS uploaded_by
             FROM mgp_maintracker m
             LEFT JOIN user u ON m.uploaded_by COLLATE utf8mb4_unicode_ci = u.emp_user COLLATE utf8mb4_unicode_ci
             {$whereSql}
             ORDER BY m.date DESC, m.mgptracker_id DESC
             LIMIT " . self::MAX_EXPORT_ROWS,
            $types,
            $params
        );

        $out = [];
        foreach ($raw as $r) {
            $rawDate = trim((string)($r['date'] ?? ''));
            $cleanDate = ($rawDate === '' || str_starts_with($rawDate, '0000-00-00'))
                ? ''
                : substr($rawDate, 0, 10);

            $amtClean = str_replace([',', '$', ' '], '', (string)($r['total_amount'] ?? '0'));
            $amtVal = is_numeric($amtClean) ? round((float)$amtClean, 2) : 0.0;

            $out[] = [
                'id'              => (int)($r['id'] ?? 0),
                'date'            => $cleanDate,
                'account_name'    => SpreadsheetExportHelper::cleanInlineText((string)($r['account_name'] ?? '')),
                'inv_no'          => SpreadsheetExportHelper::cleanInlineText((string)($r['inv_no'] ?? '')),
                'total_amount'    => $amtVal,
                'payment_status'  => SpreadsheetExportHelper::cleanInlineText(InvoiceSyncService::canonicalizePaidAlias((string)($r['payment_status'] ?? ''))),
                'delivery_status' => SpreadsheetExportHelper::cleanInlineText((string)($r['delivery_status'] ?? '')),
                'tracking_number' => SpreadsheetExportHelper::cleanInlineText((string)($r['tracking_number'] ?? '')),
                'notes'           => SpreadsheetExportHelper::cleanInlineText((string)($r['notes'] ?? '')),
                'uploaded_by'     => SpreadsheetExportHelper::cleanInlineText((string)($r['uploaded_by'] ?? '')),
            ];
        }

        return $out;
    }

    private static function computeColumnsAndStats(array $rows): array
    {
        $cols = [
            ['key' => 'id',              'label' => 'ID',              'type' => 'int',    'min' => 9,  'max' => 12],
            ['key' => 'date',            'label' => 'Date',            'type' => 'date',   'min' => 13, 'max' => 15],
            ['key' => 'account_name',    'label' => 'Account Name',    'type' => 'bold',   'min' => 26, 'max' => 40],
            ['key' => 'inv_no',          'label' => 'Invoice #',       'type' => 'code',   'min' => 14, 'max' => 22],
            ['key' => 'total_amount',    'label' => 'Total Amount',    'type' => 'money',  'min' => 15, 'max' => 18],
            ['key' => 'payment_status',  'label' => 'Payment Status',  'type' => 'accent', 'min' => 17, 'max' => 24],
            ['key' => 'delivery_status', 'label' => 'Delivery Status', 'type' => 'soft',   'min' => 18, 'max' => 30],
            ['key' => 'tracking_number', 'label' => 'Tracking #',      'type' => 'code',   'min' => 18, 'max' => 30],
            ['key' => 'notes',           'label' => 'Notes',           'type' => 'soft',   'min' => 24, 'max' => 46],
            ['key' => 'uploaded_by',     'label' => 'Uploaded By',     'type' => 'soft',   'min' => 16, 'max' => 24],
        ];

        $maxObserved = [];
        foreach ($cols as $idx => $col) {
            $maxObserved[$idx] = mb_strlen($col['label'], 'UTF-8') + 4;
        }

        $totalAmount = 0.0;
        $paidCount = 0;
        $openCount = 0;
        $accounts = [];
        $paidSet = ['PAID', 'PAID IN ONE UP', 'WEBSITE PAID', 'PAYLINK PAID'];

        foreach ($rows as $r) {
            $totalAmount += (float)$r['total_amount'];
            $pStatUpper = strtoupper(trim((string)$r['payment_status']));
            if (in_array($pStatUpper, $paidSet, true)) {
                $paidCount++;
            } elseif (!in_array($pStatUpper, ['DECLINE', 'CANCELLED', 'CANCELED'], true)) {
                $openCount++;
            }
            if ($r['account_name'] !== '') {
                $accounts[strtoupper($r['account_name'])] = true;
            }

            foreach ($cols as $idx => $col) {
                $k = $col['key'];
                if ($col['type'] === 'money') {
                    $txt = '$' . number_format((float)($r[$k] ?? 0), 2);
                    $len = strlen($txt) + 3;
                } elseif ($col['type'] === 'int') {
                    $len = strlen((string)(int)($r[$k] ?? 0)) + 3;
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
            'columns'        => $cols,
            'total_amount'   => round($totalAmount, 2),
            'paid_count'     => $paidCount,
            'open_count'     => $openCount,
            'accounts_count' => count($accounts),
        ];
    }

    private static function getSheetAndBannerMeta(array $meta): array
    {
        $mode = (string)($meta['mode'] ?? 'all');
        $companyUpper = strtoupper(trim((string)($meta['company_name'] ?? 'Medical General Products, LLC')));
        if ($mode === 'open') {
            return [
                'sheet_title' => 'Open Invoices',
                'banner'      => "{$companyUpper} — MAIN TRACKER (OPEN INVOICES)",
                'doc_title'   => 'Main Tracker Open Invoices Export',
            ];
        }
        if ($mode === 'processed') {
            return [
                'sheet_title' => 'Processed Invoices',
                'banner'      => "{$companyUpper} — MAIN TRACKER (PROCESSED INVOICES)",
                'doc_title'   => 'Main Tracker Processed Invoices Export',
            ];
        }
        return [
            'sheet_title' => 'Main Tracker',
            'banner'      => "{$companyUpper} — MAIN TRACKER (ALL ORDERS)",
            'doc_title'   => 'Main Tracker Orders & Delivery Export',
        ];
    }

    private static function buildSubtitleLine(array $meta, int $count, array $layout): string
    {
        $parts = [
            'Exported ' . (string)($meta['exported_at'] ?? date('M j, Y')),
            number_format($count) . ($count === 1 ? ' Record' : ' Records'),
            number_format((int)($layout['accounts_count'] ?? 0)) . ' Accounts',
            'Paid: ' . number_format((int)($layout['paid_count'] ?? 0)),
            'Open: ' . number_format((int)($layout['open_count'] ?? 0)),
            'Total Volume: $' . number_format((float)($layout['total_amount'] ?? 0), 2),
        ];

        $sd = trim((string)($meta['start_date'] ?? ''));
        $ed = trim((string)($meta['end_date'] ?? ''));
        $search = trim((string)($meta['search'] ?? ''));

        if ($sd !== '' && $ed !== '') {
            $parts[] = "Dates: {$sd} to {$ed}";
        } elseif ($sd !== '') {
            $parts[] = "From: {$sd}";
        } elseif ($ed !== '') {
            $parts[] = "Through: {$ed}";
        }
        if ($search !== '') {
            $parts[] = 'Search: "' . $search . '"';
        }

        return implode('   |   ', $parts);
    }

    public static function buildXlsx(array $rows, array $meta): string
    {
        $layout = self::computeColumnsAndStats($rows);
        $cols = $layout['columns'];
        $colCount = count($cols);
        $lastColLetter = SpreadsheetExportHelper::colIndexToLetters($colCount - 1);

        $titles = self::getSheetAndBannerMeta($meta);
        $titleText = $titles['banner'];
        $subtitleText = self::buildSubtitleLine($meta, count($rows), $layout);

        $sharedStrings = [];
        $ssIndexMap = [];
        $internStr = static function (string $s) use (&$sharedStrings, &$ssIndexMap): int {
            $clean = SpreadsheetExportHelper::sanitizeXmlString($s);
            if (!array_key_exists($clean, $ssIndexMap)) {
                $ssIndexMap[$clean] = count($sharedStrings);
                $sharedStrings[] = $clean;
            }
            return $ssIndexMap[$clean];
        };

        $sheetRowsXml = [];

        // Row 1: Title Banner
        $titleSs = $internStr($titleText);
        $r1Cells = '';
        for ($c = 0; $c < $colCount; $c++) {
            $ref = SpreadsheetExportHelper::colIndexToLetters($c) . '1';
            $r1Cells .= ($c === 0)
                ? "<c r=\"{$ref}\" t=\"s\" s=\"1\"><v>{$titleSs}</v></c>"
                : "<c r=\"{$ref}\" s=\"1\"/>";
        }
        $sheetRowsXml[] = "<row r=\"1\" ht=\"32\" customHeight=\"1\">{$r1Cells}</row>";

        // Row 2: Subtitle Metadata Bar
        $subSs = $internStr($subtitleText);
        $r2Cells = '';
        for ($c = 0; $c < $colCount; $c++) {
            $ref = SpreadsheetExportHelper::colIndexToLetters($c) . '2';
            $r2Cells .= ($c === 0)
                ? "<c r=\"{$ref}\" t=\"s\" s=\"2\"><v>{$subSs}</v></c>"
                : "<c r=\"{$ref}\" s=\"2\"/>";
        }
        $sheetRowsXml[] = "<row r=\"2\" ht=\"21\" customHeight=\"1\">{$r2Cells}</row>";

        // Row 3: Spacer
        $sheetRowsXml[] = '<row r="3" ht="8" customHeight="1"/>';

        // Row 4: Table Header Row
        $r4Cells = '';
        foreach ($cols as $c => $col) {
            $ref = SpreadsheetExportHelper::colIndexToLetters($c) . '4';
            $isRight = in_array($col['type'], ['money', 'int'], true);
            $hdrStyle = $isRight ? 4 : 3;
            $lblSs = $internStr($col['label']);
            $r4Cells .= "<c r=\"{$ref}\" t=\"s\" s=\"{$hdrStyle}\"><v>{$lblSs}</v></c>";
        }
        $sheetRowsXml[] = "<row r=\"4\" ht=\"26\" customHeight=\"1\">{$r4Cells}</row>";

        $widthByKey = [];
        foreach ($cols as $col) {
            $widthByKey[$col['key']] = $col['width'];
        }

        $rowCount = count($rows);
        $dataStartRow = 5;
        $lastDataRow = $rowCount > 0 ? ($dataStartRow + $rowCount - 1) : $dataStartRow;

        if ($rowCount === 0) {
            $emptySs = $internStr('No Main Tracker records matched the selected filter criteria.');
            $emptyCells = '';
            for ($c = 0; $c < $colCount; $c++) {
                $ref = SpreadsheetExportHelper::colIndexToLetters($c) . '5';
                $emptyCells .= ($c === 0)
                    ? "<c r=\"{$ref}\" t=\"s\" s=\"22\"><v>{$emptySs}</v></c>"
                    : "<c r=\"{$ref}\" s=\"22\"/>";
            }
            $sheetRowsXml[] = "<row r=\"5\" ht=\"28\" customHeight=\"1\">{$emptyCells}</row>";
            $lastRowNum = 5;
        } else {
            foreach ($rows as $idx => $item) {
                $excelRow = $dataStartRow + $idx;
                $isOdd = ($idx % 2) === 1;

                $acctLines = SpreadsheetExportHelper::estimateWrappedLines((string)$item['account_name'], (int)floor(($widthByKey['account_name'] ?? 28) - 3));
                $delivLines = SpreadsheetExportHelper::estimateWrappedLines((string)$item['delivery_status'], (int)floor(($widthByKey['delivery_status'] ?? 20) - 2));
                $notesLines = SpreadsheetExportHelper::estimateWrappedLines((string)$item['notes'], (int)floor(($widthByKey['notes'] ?? 30) - 3));
                $maxLines = max(1, $acctLines, $delivLines, $notesLines);
                $rowHt = $maxLines <= 1 ? 22.0 : round(min(260.0, max(25.0, $maxLines * 14.5 + 8.0)), 1);

                $cellsXml = '';
                foreach ($cols as $c => $col) {
                    $colLet = SpreadsheetExportHelper::colIndexToLetters($c);
                    $ref = "{$colLet}{$excelRow}";
                    $key = $col['key'];
                    $type = $col['type'];

                    if ($type === 'code' || $type === 'date') {
                        $style = $isOdd ? 6 : 5;
                        $sId = $internStr((string)($item[$key] ?? ''));
                        $cellsXml .= "<c r=\"{$ref}\" t=\"s\" s=\"{$style}\"><v>{$sId}</v></c>";
                    } elseif ($type === 'bold') {
                        $style = $isOdd ? 8 : 7;
                        $sId = $internStr((string)($item[$key] ?? ''));
                        $cellsXml .= "<c r=\"{$ref}\" t=\"s\" s=\"{$style}\"><v>{$sId}</v></c>";
                    } elseif ($type === 'soft') {
                        $style = $isOdd ? 10 : 9;
                        $sId = $internStr((string)($item[$key] ?? ''));
                        $cellsXml .= "<c r=\"{$ref}\" t=\"s\" s=\"{$style}\"><v>{$sId}</v></c>";
                    } elseif ($type === 'accent') {
                        $style = $isOdd ? 12 : 11;
                        $sId = $internStr((string)($item[$key] ?? ''));
                        $cellsXml .= "<c r=\"{$ref}\" t=\"s\" s=\"{$style}\"><v>{$sId}</v></c>";
                    } elseif ($type === 'money') {
                        $style = $isOdd ? 14 : 13;
                        $numStr = number_format((float)($item[$key] ?? 0), 2, '.', '');
                        $cellsXml .= "<c r=\"{$ref}\" s=\"{$style}\"><v>{$numStr}</v></c>";
                    } elseif ($type === 'int') {
                        $style = $isOdd ? 16 : 15;
                        $intStr = (string)(int)($item[$key] ?? 0);
                        $cellsXml .= "<c r=\"{$ref}\" s=\"{$style}\"><v>{$intStr}</v></c>";
                    }
                }
                $sheetRowsXml[] = "<row r=\"{$excelRow}\" ht=\"{$rowHt}\" customHeight=\"1\">{$cellsXml}</row>";
            }

            // Summary Totals Row
            $totalRowNum = $lastDataRow + 1;
            $totCellsXml = '';
            $totTagSs = $internStr('TOTAL');
            $totLabelSs = $internStr(number_format($rowCount) . ($rowCount === 1 ? ' Record' : ' Records'));

            foreach ($cols as $c => $col) {
                $colLet = SpreadsheetExportHelper::colIndexToLetters($c);
                $ref = "{$colLet}{$totalRowNum}";

                if ($col['key'] === 'id') {
                    $totCellsXml .= "<c r=\"{$ref}\" t=\"s\" s=\"19\"><v>{$totTagSs}</v></c>";
                } elseif ($col['key'] === 'account_name') {
                    $totCellsXml .= "<c r=\"{$ref}\" t=\"s\" s=\"19\"><v>{$totLabelSs}</v></c>";
                } elseif ($col['key'] === 'total_amount') {
                    $v = number_format((float)$layout['total_amount'], 2, '.', '');
                    $totCellsXml .= "<c r=\"{$ref}\" s=\"20\"><f>SUBTOTAL(9,{$colLet}{$dataStartRow}:{$colLet}{$lastDataRow})</f><v>{$v}</v></c>";
                } else {
                    $totCellsXml .= "<c r=\"{$ref}\" s=\"19\"/>";
                }
            }
            $sheetRowsXml[] = "<row r=\"{$totalRowNum}\" ht=\"25\" customHeight=\"1\">{$totCellsXml}</row>";
            $lastRowNum = $totalRowNum;
        }

        $colsXml = '';
        foreach ($cols as $c => $col) {
            $colNum = $c + 1;
            $w = number_format((float)$col['width'], 2, '.', '');
            $colsXml .= "<col min=\"{$colNum}\" max=\"{$colNum}\" width=\"{$w}\" customWidth=\"1\"/>";
        }

        $autoFilterXml = $rowCount > 0
            ? "<autoFilter ref=\"A4:{$lastColLetter}{$lastDataRow}\"/>"
            : '';

        $merges = ["A1:{$lastColLetter}1", "A2:{$lastColLetter}2"];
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

        $siXml = '';
        foreach ($sharedStrings as $str) {
            $escaped = SpreadsheetExportHelper::escapeXml($str);
            $preserve = (preg_match('/^\s|\s$/u', $str) === 1) ? ' xml:space="preserve"' : '';
            $siXml .= "<si><t{$preserve}>{$escaped}</t></si>";
        }
        $ssTotal = count($sharedStrings);
        $sharedStringsXml = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            . '<sst xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main"'
            . " count=\"{$ssTotal}\" uniqueCount=\"{$ssTotal}\">{$siXml}</sst>";

        return SpreadsheetExportHelper::packageXlsxWorkbook(
            $sheet1Xml,
            $sharedStringsXml,
            SpreadsheetExportHelper::buildStandardXlsxStylesXml(),
            $titles['sheet_title'],
            $titles['doc_title'],
            (string)($meta['company_name'] ?? 'MDash ERP')
        );
    }

    public static function buildSpreadsheetMlXls(array $rows, array $meta): string
    {
        $layout = self::computeColumnsAndStats($rows);
        $cols = $layout['columns'];
        $colCount = count($cols);
        $rowCount = count($rows);

        $titles = self::getSheetAndBannerMeta($meta);
        $titleText = SpreadsheetExportHelper::escapeXml(SpreadsheetExportHelper::sanitizeXmlString($titles['banner']));
        $subtitleText = SpreadsheetExportHelper::escapeXml(
            SpreadsheetExportHelper::sanitizeXmlString(self::buildSubtitleLine($meta, $rowCount, $layout))
        );

        $colWidthMap = [];
        $colsXml = '';
        foreach ($cols as $col) {
            $colWidthMap[$col['key']] = $col['width'];
            $ptWidth = number_format(round($col['width'] * 6.1, 2), 2, '.', '');
            $colsXml .= "<Column ss:Width=\"{$ptWidth}\" ss:AutoFitWidth=\"0\"/>";
        }

        $mergeAcrossAll = $colCount - 1;
        $rowsXml = '';

        $rowsXml .= "<Row ss:Height=\"32\">"
            . "<Cell ss:MergeAcross=\"{$mergeAcrossAll}\" ss:StyleID=\"sBanner\">"
            . "<Data ss:Type=\"String\">{$titleText}</Data>"
            . "</Cell></Row>\n";

        $rowsXml .= "<Row ss:Height=\"21\">"
            . "<Cell ss:MergeAcross=\"{$mergeAcrossAll}\" ss:StyleID=\"sSubtitle\">"
            . "<Data ss:Type=\"String\">{$subtitleText}</Data>"
            . "</Cell></Row>\n";

        $rowsXml .= "<Row ss:Height=\"8\"/>\n";

        $rowsXml .= "<Row ss:Height=\"26\">\n";
        foreach ($cols as $col) {
            $isRight = in_array($col['type'], ['money', 'int'], true);
            $style = $isRight ? 'sHdrRight' : 'sHdrLeft';
            $lbl = SpreadsheetExportHelper::escapeXml(SpreadsheetExportHelper::sanitizeXmlString($col['label']));
            $rowsXml .= "  <Cell ss:StyleID=\"{$style}\"><Data ss:Type=\"String\">{$lbl}</Data></Cell>\n";
        }
        $rowsXml .= "</Row>\n";

        $dataStartRow = 5;
        $lastDataRow = $rowCount > 0 ? ($dataStartRow + $rowCount - 1) : $dataStartRow;

        if ($rowCount === 0) {
            $rowsXml .= "<Row ss:Height=\"28\">"
                . "<Cell ss:MergeAcross=\"{$mergeAcrossAll}\" ss:StyleID=\"sEmpty\">"
                . "<Data ss:Type=\"String\">No Main Tracker records matched the selected filter criteria.</Data>"
                . "</Cell></Row>\n";
        } else {
            foreach ($rows as $idx => $item) {
                $sfx = ($idx % 2) === 1 ? 'Odd' : 'Even';

                $acctLines = SpreadsheetExportHelper::estimateWrappedLines((string)$item['account_name'], (int)floor(($colWidthMap['account_name'] ?? 28) - 3));
                $delivLines = SpreadsheetExportHelper::estimateWrappedLines((string)$item['delivery_status'], (int)floor(($colWidthMap['delivery_status'] ?? 20) - 2));
                $notesLines = SpreadsheetExportHelper::estimateWrappedLines((string)$item['notes'], (int)floor(($colWidthMap['notes'] ?? 30) - 3));
                $maxLines = max(1, $acctLines, $delivLines, $notesLines);
                $rowHt = $maxLines <= 1 ? '22' : number_format(min(260.0, max(25.0, $maxLines * 14.5 + 8.0)), 1, '.', '');

                $rowsXml .= "<Row ss:Height=\"{$rowHt}\">\n";
                foreach ($cols as $col) {
                    $k = $col['key'];
                    $type = $col['type'];

                    if ($type === 'code' || $type === 'date') {
                        $val = SpreadsheetExportHelper::escapeXml(SpreadsheetExportHelper::sanitizeXmlString((string)($item[$k] ?? '')));
                        $rowsXml .= "  <Cell ss:StyleID=\"sCode{$sfx}\"><Data ss:Type=\"String\">{$val}</Data></Cell>\n";
                    } elseif ($type === 'bold') {
                        $val = SpreadsheetExportHelper::escapeXml(SpreadsheetExportHelper::sanitizeXmlString((string)($item[$k] ?? '')));
                        $rowsXml .= "  <Cell ss:StyleID=\"sBold{$sfx}\"><Data ss:Type=\"String\">{$val}</Data></Cell>\n";
                    } elseif ($type === 'soft') {
                        $val = SpreadsheetExportHelper::escapeXml(SpreadsheetExportHelper::sanitizeXmlString((string)($item[$k] ?? '')));
                        $rowsXml .= "  <Cell ss:StyleID=\"sSoft{$sfx}\"><Data ss:Type=\"String\">{$val}</Data></Cell>\n";
                    } elseif ($type === 'accent') {
                        $val = SpreadsheetExportHelper::escapeXml(SpreadsheetExportHelper::sanitizeXmlString((string)($item[$k] ?? '')));
                        $rowsXml .= "  <Cell ss:StyleID=\"sAccent{$sfx}\"><Data ss:Type=\"String\">{$val}</Data></Cell>\n";
                    } elseif ($type === 'money') {
                        $num = number_format((float)($item[$k] ?? 0), 2, '.', '');
                        $rowsXml .= "  <Cell ss:StyleID=\"sMoney{$sfx}\"><Data ss:Type=\"Number\">{$num}</Data></Cell>\n";
                    } elseif ($type === 'int') {
                        $num = (int)($item[$k] ?? 0);
                        $rowsXml .= "  <Cell ss:StyleID=\"sInt{$sfx}\"><Data ss:Type=\"Number\">{$num}</Data></Cell>\n";
                    }
                }
                $rowsXml .= "</Row>\n";
            }

            $totLabel = SpreadsheetExportHelper::escapeXml(
                number_format($rowCount) . ($rowCount === 1 ? ' Record' : ' Records')
            );
            $rowsXml .= "<Row ss:Height=\"25\">\n";
            foreach ($cols as $colIdx => $col) {
                $colNum = $colIdx + 1;
                if ($col['key'] === 'id') {
                    $rowsXml .= "  <Cell ss:StyleID=\"sTotLeft\"><Data ss:Type=\"String\">TOTAL</Data></Cell>\n";
                } elseif ($col['key'] === 'account_name') {
                    $rowsXml .= "  <Cell ss:StyleID=\"sTotLeft\"><Data ss:Type=\"String\">{$totLabel}</Data></Cell>\n";
                } elseif ($col['key'] === 'total_amount') {
                    $v = number_format((float)$layout['total_amount'], 2, '.', '');
                    $f = "=SUBTOTAL(9,R{$dataStartRow}C{$colNum}:R{$lastDataRow}C{$colNum})";
                    $rowsXml .= "  <Cell ss:StyleID=\"sTotMoney\" ss:Formula=\"{$f}\"><Data ss:Type=\"Number\">{$v}</Data></Cell>\n";
                } else {
                    $rowsXml .= "  <Cell ss:StyleID=\"sTotLeft\"/>\n";
                }
            }
            $rowsXml .= "</Row>\n";
        }

        $autoFilterXml = $rowCount > 0
            ? "<AutoFilter x:Range=\"R4C1:R{$lastDataRow}C{$colCount}\" xmlns=\"urn:schemas-microsoft-com:office:excel\"/>"
            : '';

        $sheetName = SpreadsheetExportHelper::escapeXml($titles['sheet_title']);
        $docTitle = SpreadsheetExportHelper::escapeXml(SpreadsheetExportHelper::sanitizeXmlString($titles['doc_title']));
        $creator = SpreadsheetExportHelper::escapeXml(SpreadsheetExportHelper::sanitizeXmlString((string)($meta['company_name'] ?? 'MDash ERP')));

        return "<?xml version=\"1.0\" encoding=\"UTF-8\"?>\n"
            . "<?mso-application progid=\"Excel.Sheet\"?>\n"
            . "<Workbook xmlns=\"urn:schemas-microsoft-com:office:spreadsheet\"\n"
            . " xmlns:o=\"urn:schemas-microsoft-com:office:office\"\n"
            . " xmlns:x=\"urn:schemas-microsoft-com:office:excel\"\n"
            . " xmlns:ss=\"urn:schemas-microsoft-com:office:spreadsheet\">\n"
            . " <DocumentProperties xmlns=\"urn:schemas-microsoft-com:office:office\">\n"
            . "  <Title>{$docTitle}</Title>\n"
            . "  <Author>{$creator}</Author>\n"
            . " </DocumentProperties>\n"
            . SpreadsheetExportHelper::buildStandardSpreadsheetMlStylesXml()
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
     * Generates clean UTF-8 BOM CSV with normalized dates, decimal amounts,
     * collapsed inline text, and spreadsheet formula-injection protection.
     */
    public static function buildCsv(array $rows): string
    {
        $fp = fopen('php://temp', 'r+');
        fwrite($fp, "\xEF\xBB\xBF");

        fputcsv($fp, mdash_sanitize_csv_row([
            'ID',
            'Date',
            'Account Name',
            'Invoice #',
            'Total Amount',
            'Payment Status',
            'Delivery Status',
            'Tracking #',
            'Notes',
            'Uploaded By',
        ]));

        foreach ($rows as $r) {
            fputcsv($fp, mdash_sanitize_csv_row([
                (string)$r['id'],
                $r['date'],
                $r['account_name'],
                $r['inv_no'],
                number_format((float)$r['total_amount'], 2, '.', ''),
                $r['payment_status'],
                $r['delivery_status'],
                $r['tracking_number'],
                $r['notes'],
                $r['uploaded_by'],
            ]));
        }

        rewind($fp);
        $csv = (string)stream_get_contents($fp);
        fclose($fp);
        return $csv;
    }
}
