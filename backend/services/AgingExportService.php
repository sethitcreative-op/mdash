<?php

namespace Mdash\Services;

require_once MDASH_BACKEND_ROOT . '/access/TextNormalizer.php';
require_once MDASH_BACKEND_ROOT . '/services/AgingReportService.php';

/**
 * Pure-PHP Styled Aging Report Export Service
 *
 * Generates clean, accounting-ready spreadsheets for the monthly Aging Report:
 * - `.xlsx`: Native multi-sheet Office Open XML workbook (`Aging Schedule` +
 *   `Summary Report` linked by live Excel formulas, dark title banner, soft
 *   indigo metadata bar, frozen table header, AutoFilter, zebra rows, numeric
 *   currency formatting with clean `-` zero buckets, live `SUBTOTAL(9,...)`
 *   grand totals, and fit-to-page landscape/portrait print setup).
 * - `.xls`: Styled Excel 2003 SpreadsheetML XML workbook with matching 2-sheet
 *   structure, formulas, column widths, row heights, FreezePanes, and AutoFilter.
 * - `.csv`: Clean UTF-8 BOM CSV (single header row, normalized plain decimal
 *   amounts, inline text, and formula-injection sanitization).
 */
class AgingExportService
{
    private const SCHEDULE_SHEET_TITLE = 'Aging Schedule';
    private const SUMMARY_SHEET_TITLE = 'Summary Report';

    /**
     * Streams a styled Aging Report export directly to the HTTP response.
     */
    public static function streamExport(
        array $report,
        array $filteredRows,
        array $totals,
        array $summary,
        array $params,
        array $actor,
        string $companyName,
        string $format = 'xlsx'
    ): void {
        $payload = self::buildExportPayloadFromReport(
            $report,
            $filteredRows,
            $totals,
            $summary,
            $params,
            $actor,
            $companyName,
            $format
        );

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
     * Builds export bytes and metadata from a computed Aging Report payload (testable in CLI).
     *
     * @return array{format:string,mime:string,filename:string,bytes:string,row_count:int}
     */
    public static function buildExportPayloadFromReport(
        array $report,
        array $filteredRows,
        array $totals,
        array $summary,
        array $params,
        array $actor,
        string $companyName,
        string $format = 'xlsx'
    ): array {
        $fmt = self::normalizeFormat($format);
        $cleanCompany = trim($companyName) !== '' ? trim($companyName) : 'Medical General Products, LLC';
        $normalizedRows = self::normalizeRows($filteredRows);
        $cleanTotals = self::normalizeTotals($totals, $normalizedRows);
        $filterNotes = agingDescribeActiveFilters($params);
        $totalRowCount = count((array)($report['rows'] ?? []));
        $filteredRowCount = count($normalizedRows);
        $isFiltered = !empty($filterNotes) || ($totalRowCount > 0 && $filteredRowCount < $totalRowCount);

        $sortCol = trim((string)($params['sort_col'] ?? 'pharmacy_name'));
        $sortDir = strtolower(trim((string)($params['sort_dir'] ?? 'asc'))) === 'desc' ? 'desc' : 'asc';
        if (($sortCol !== '' && $sortCol !== 'pharmacy_name') || $sortDir !== 'asc') {
            $sortLabels = [
                'pharmacy_name' => 'Pharmacy',
                'current'       => 'Current',
                '1_10'          => '1-10',
                '11_30'         => '11-30',
                '31_60'         => '31-60',
                '61_90'         => '61-90',
                '90_plus'       => '90+',
                'total_due'     => 'Total Due',
                'collected'     => 'Collected',
                'balance'       => 'Balance',
            ];
            if (isset($sortLabels[$sortCol])) {
                $filterNotes[] = 'Sorted by ' . $sortLabels[$sortCol] . ' (' . strtoupper($sortDir) . ')';
            }
        }

        $periodStatusRaw = strtolower(trim((string)($report['period']['status'] ?? 'open')));
        $periodStatusLabel = match ($periodStatusRaw) {
            'closed'        => 'CLOSED & FROZEN',
            'date_range'    => 'DATE RANGE',
            'point_in_time' => 'POINT-IN-TIME',
            default         => 'OPEN',
        };
        if ($periodStatusRaw === 'closed' && !empty($report['period']['closed_by'])) {
            $closedDate = !empty($report['period']['closed_at'])
                ? substr((string)$report['period']['closed_at'], 0, 10)
                : '';
            $periodStatusLabel .= ' (' . trim((string)$report['period']['closed_by'])
                . ($closedDate !== '' ? ', ' . $closedDate : '') . ')';
        }

        $dateFrom = trim((string)($report['date_from'] ?? ''));
        $dateTo = trim((string)($report['date_to'] ?? ''));
        $customDate = trim((string)($report['custom_date'] ?? ''));
        $monthCode = trim((string)($report['month'] ?? ''));
        $monthLabel = trim((string)($report['month_label'] ?? $monthCode));

        $periodDisplay = ($dateFrom !== '' && $dateTo !== '')
            ? ($dateFrom . ' to ' . $dateTo)
            : $monthLabel;

        $scopeLabel = $isFiltered
            ? sprintf('Filtered (%s of %s pharmacies)', number_format($filteredRowCount), number_format(max($totalRowCount, $filteredRowCount)))
            : sprintf('All Pharmacies (%s)', number_format($filteredRowCount));

        $needsReviewSummary = self::buildNeedsReviewNote((array)($report['needs_review'] ?? []));

        $meta = [
            'company_name'      => $cleanCompany,
            'company_upper'     => mb_strtoupper($cleanCompany, 'UTF-8'),
            'month'             => $monthCode,
            'month_label'       => $monthLabel,
            'period_display'    => $periodDisplay,
            'as_of_date'        => (string)($report['as_of_date'] ?? '--'),
            'timezone'          => (string)($report['timezone'] ?? 'America/New_York'),
            'status_label'      => $periodStatusLabel,
            'scope_label'       => $scopeLabel,
            'is_filtered'       => $isFiltered,
            'filter_notes'      => $filterNotes,
            'filter_line'       => implode('; ', $filterNotes),
            'needs_review_note' => $needsReviewSummary,
            'exported_at'       => SpreadsheetExportHelper::formatExportTimestamp(),
            'exported_by'       => trim((string)($actor['name'] ?? '')),
            'total_rows'        => $totalRowCount,
            'filtered_rows'     => $filteredRowCount,
            'summary'           => $summary,
        ];

        $filename = self::buildFilename($cleanCompany, $monthCode, $dateFrom, $dateTo, $customDate, $isFiltered, $fmt);

        if ($fmt === 'csv') {
            $bytes = self::buildCsv($normalizedRows, $cleanTotals);
            $mime = 'text/csv; charset=UTF-8';
        } elseif ($fmt === 'xls') {
            $bytes = self::buildSpreadsheetMlXls($normalizedRows, $cleanTotals, $meta);
            $mime = 'application/vnd.ms-excel; charset=UTF-8';
        } else {
            $bytes = self::buildXlsx($normalizedRows, $cleanTotals, $meta);
            $mime = 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet';
        }

        return [
            'format'    => $fmt,
            'mime'      => $mime,
            'filename'  => $filename,
            'bytes'     => $bytes,
            'row_count' => $filteredRowCount,
        ];
    }

    public static function normalizeFormat(string $format): string
    {
        $fmt = strtolower(trim($format));
        if ($fmt === 'excel') {
            return 'xlsx';
        }
        return in_array($fmt, ['xlsx', 'xls', 'csv'], true) ? $fmt : 'xlsx';
    }

    private static function buildFilename(
        string $companyName,
        string $monthCode,
        string $dateFrom,
        string $dateTo,
        string $customDate,
        bool $isFiltered,
        string $fmt
    ): string {
        if (stripos($companyName, 'medical general') !== false) {
            $prefix = 'MGP';
        } else {
            $slug = preg_replace('/[^A-Za-z0-9]+/', '_', $companyName) ?? '';
            $slug = trim($slug, '_');
            $prefix = $slug !== '' ? substr($slug, 0, 20) : 'MDash';
        }

        $parts = [$prefix . '_Aging_Report'];
        if ($dateFrom !== '' && $dateTo !== '') {
            $parts[] = $dateFrom . '_to_' . $dateTo;
        } elseif ($customDate !== '') {
            $parts[] = 'as_of_' . $customDate;
        } elseif ($monthCode !== '') {
            $parts[] = $monthCode;
        } else {
            $parts[] = date('Y-m-d');
        }
        if ($isFiltered) {
            $parts[] = 'filtered';
        }

        return implode('_', $parts) . '.' . $fmt;
    }

    private static function buildNeedsReviewNote(array $nr): string
    {
        $parts = [];
        $flagged = (int)($nr['count'] ?? count((array)($nr['items'] ?? [])));
        $flaggedAmt = round((float)($nr['total_amount'] ?? 0), 2);
        if ($flagged > 0) {
            $parts[] = number_format($flagged) . ' flagged/unreadable ' . ($flagged === 1 ? 'invoice' : 'invoices')
                . ($flaggedAmt > 0.004 ? ' ($' . number_format($flaggedAmt, 2) . ')' : '')
                . ' excluded from aging';
        }
        $unapplied = (int)($nr['unapplied_count'] ?? count((array)($nr['unapplied_payments'] ?? [])));
        $unappliedAmt = round((float)($nr['unapplied_total'] ?? 0), 2);
        if ($unapplied > 0) {
            $parts[] = number_format($unapplied) . ' unapplied ' . ($unapplied === 1 ? 'payment' : 'payments')
                . ($unappliedAmt > 0.004 ? ' ($' . number_format($unappliedAmt, 2) . ')' : '');
        }
        $unsetTerms = (int)($nr['terms_not_set_count'] ?? count((array)($nr['terms_not_set'] ?? [])));
        if ($unsetTerms > 0) {
            $parts[] = number_format($unsetTerms) . ' active ' . ($unsetTerms === 1 ? 'customer' : 'customers')
                . ' using default NET30 terms';
        }
        return implode('; ', $parts);
    }

    public static function resolveRowStatus(array $row): string
    {
        $bal = (float)($row['balance'] ?? 0);
        $due = (float)($row['total_due'] ?? 0);
        $overdue = (float)($row['1_10'] ?? 0)
            + (float)($row['11_30'] ?? 0)
            + (float)($row['31_60'] ?? 0)
            + (float)($row['61_90'] ?? 0)
            + (float)($row['90_plus'] ?? 0);

        if ($bal < -0.004) {
            return 'CREDIT';
        }
        if ($due > 0.004 && $bal <= 0.004) {
            return 'PAID';
        }
        if ($bal > 0.004 && $overdue > 0.004) {
            return 'PAST DUE';
        }
        if ($bal > 0.004) {
            return 'OPEN';
        }
        return 'N/A';
    }

    private static function formatTermsDisplay(array $row): string
    {
        $isSet = !array_key_exists('terms_is_set', $row) || (bool)$row['terms_is_set'];
        $raw = SpreadsheetExportHelper::cleanInlineText((string)($row['terms_display'] ?? $row['terms_label'] ?? 'NET30'));
        if (!$isSet || stripos($raw, 'not set') !== false) {
            return 'NET30 (Default)';
        }
        return $raw !== '' ? $raw : 'NET30';
    }

    private static function normalizeRows(array $rawRows): array
    {
        $out = [];
        foreach ($rawRows as $r) {
            $cur = round((float)($r['current'] ?? 0), 2);
            $d1_10 = round((float)($r['1_10'] ?? 0), 2);
            $d11_30 = round((float)($r['11_30'] ?? 0), 2);
            $d31_60 = round((float)($r['31_60'] ?? 0), 2);
            $d61_90 = round((float)($r['61_90'] ?? 0), 2);
            $d90p = round((float)($r['90_plus'] ?? 0), 2);
            $balance = round($cur + $d1_10 + $d11_30 + $d31_60 + $d61_90 + $d90p, 2);
            $collected = round((float)($r['collected'] ?? 0), 2);
            $totalDue = round($balance + $collected, 2);
            $availCm = round(max(0.0, (float)($r['available_store_credit_total'] ?? 0)), 2);
            $netAfterCm = round($balance - $availCm, 2);

            $rowNotes = SpreadsheetExportHelper::cleanInlineText((string)($r['row_notes_text'] ?? ''));
            $normRow = [
                'pharmacy_name'    => SpreadsheetExportHelper::cleanInlineText((string)($r['pharmacy_name'] ?? '')),
                'terms'            => self::formatTermsDisplay($r),
                'current'          => $cur,
                '1_10'             => $d1_10,
                '11_30'            => $d11_30,
                '31_60'            => $d31_60,
                '61_90'            => $d61_90,
                '90_plus'          => $d90p,
                'total_due'        => $totalDue,
                'collected'        => $collected,
                'balance'          => $balance,
                'available_cm'     => $availCm,
                'net_after_cm'     => $netAfterCm,
                'status'           => '',
                'notes'            => $rowNotes,
            ];
            $normRow['status'] = self::resolveRowStatus($normRow);
            $out[] = $normRow;
        }
        return $out;
    }

    private static function normalizeTotals(array $totals, array $rows): array
    {
        $acc = [
            'current'      => 0.0,
            '1_10'         => 0.0,
            '11_30'        => 0.0,
            '31_60'        => 0.0,
            '61_90'        => 0.0,
            '90_plus'      => 0.0,
            'total_due'    => 0.0,
            'collected'    => 0.0,
            'balance'      => 0.0,
            'available_cm' => 0.0,
            'net_after_cm' => 0.0,
        ];

        foreach ($rows as $r) {
            $acc['current'] += $r['current'];
            $acc['1_10'] += $r['1_10'];
            $acc['11_30'] += $r['11_30'];
            $acc['31_60'] += $r['31_60'];
            $acc['61_90'] += $r['61_90'];
            $acc['90_plus'] += $r['90_plus'];
            $acc['total_due'] += $r['total_due'];
            $acc['collected'] += $r['collected'];
            $acc['available_cm'] += $r['available_cm'];
        }

        foreach ($acc as $k => $v) {
            $acc[$k] = round($v, 2);
        }
        $acc['balance'] = round(
            $acc['current'] + $acc['1_10'] + $acc['11_30'] + $acc['31_60'] + $acc['61_90'] + $acc['90_plus'],
            2
        );
        $acc['total_due'] = round($acc['balance'] + $acc['collected'], 2);
        $acc['net_after_cm'] = round($acc['balance'] - $acc['available_cm'], 2);

        if (empty($rows) && !empty($totals)) {
            foreach (['current', '1_10', '11_30', '31_60', '61_90', '90_plus', 'total_due', 'collected', 'balance'] as $k) {
                $acc[$k] = round((float)($totals[$k] ?? 0), 2);
            }
            $acc['net_after_cm'] = $acc['balance'];
        }

        return $acc;
    }

    private static function computeLayout(array $rows, array $totals): array
    {
        $hasAvailableCm = false;
        $hasNotes = false;
        foreach ($rows as $r) {
            if ($r['available_cm'] > 0.004) {
                $hasAvailableCm = true;
            }
            if ($r['notes'] !== '') {
                $hasNotes = true;
            }
        }

        $cols = [
            ['key' => 'pharmacy_name', 'label' => 'Pharmacy',   'type' => 'bold',            'align' => 'left',   'min' => 28, 'max' => 44],
            ['key' => 'terms',         'label' => 'Terms',      'type' => 'accent',          'align' => 'left',   'min' => 15, 'max' => 22],
            ['key' => 'current',       'label' => 'Current',    'type' => 'bucket',          'align' => 'right',  'min' => 14, 'max' => 19],
            ['key' => '1_10',          'label' => '1-10',       'type' => 'bucket',          'align' => 'right',  'min' => 13, 'max' => 19],
            ['key' => '11_30',         'label' => '11-30',      'type' => 'bucket',          'align' => 'right',  'min' => 13, 'max' => 19],
            ['key' => '31_60',         'label' => '31-60',      'type' => 'bucket',          'align' => 'right',  'min' => 13, 'max' => 19],
            ['key' => '61_90',         'label' => '61-90',      'type' => 'bucket',          'align' => 'right',  'min' => 13, 'max' => 19],
            ['key' => '90_plus',       'label' => '90+',        'type' => 'bucket_overdue',  'align' => 'right',  'min' => 13, 'max' => 19],
            ['key' => 'total_due',     'label' => 'Total Due',  'type' => 'formula_due',     'align' => 'right',  'min' => 15, 'max' => 20],
            ['key' => 'collected',     'label' => 'Collected',  'type' => 'collected',       'align' => 'right',  'min' => 15, 'max' => 20],
            ['key' => 'balance',       'label' => 'Balance',    'type' => 'formula_balance', 'align' => 'right',  'min' => 15, 'max' => 20],
        ];

        if ($hasAvailableCm) {
            $cols[] = ['key' => 'available_cm', 'label' => 'Avail. CM Credit', 'type' => 'bucket',         'align' => 'right', 'min' => 19, 'max' => 22];
            $cols[] = ['key' => 'net_after_cm', 'label' => 'Net After CM',     'type' => 'formula_net_cm', 'align' => 'right', 'min' => 17, 'max' => 21];
        }

        $cols[] = ['key' => 'status', 'label' => 'Status', 'type' => 'status', 'align' => 'center', 'min' => 13, 'max' => 15];

        if ($hasNotes) {
            $cols[] = ['key' => 'notes', 'label' => 'Notes', 'type' => 'soft', 'align' => 'left', 'min' => 24, 'max' => 46];
        }

        $moneyTypes = ['bucket', 'bucket_overdue', 'formula_due', 'collected', 'formula_balance', 'formula_net_cm'];
        $maxObserved = [];
        foreach ($cols as $idx => $col) {
            $lblLen = function_exists('mb_strlen') ? mb_strlen($col['label'], 'UTF-8') : strlen($col['label']);
            $maxObserved[$idx] = $lblLen + 5;
        }

        $fmtMeasure = static function (float $val): int {
            $txt = ($val < -0.004 ? '-$' : '$') . number_format(abs($val), 2);
            return strlen($txt) + 3;
        };

        foreach ($rows as $r) {
            foreach ($cols as $idx => $col) {
                $k = $col['key'];
                if (in_array($col['type'], $moneyTypes, true)) {
                    $len = $fmtMeasure((float)($r[$k] ?? 0));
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

        // Also measure GRAND TOTAL row widths so totals never truncate to ###
        foreach ($cols as $idx => $col) {
            $k = $col['key'];
            if (in_array($col['type'], $moneyTypes, true)) {
                $len = $fmtMeasure((float)($totals[$k] ?? 0));
                if ($len > $maxObserved[$idx]) {
                    $maxObserved[$idx] = $len;
                }
            } elseif ($k === 'terms') {
                $totLbl = number_format(count($rows)) . (count($rows) === 1 ? ' Pharmacy' : ' Pharmacies');
                $maxObserved[$idx] = max($maxObserved[$idx], strlen($totLbl) + 3);
            }
        }

        $colIndexByKey = [];
        $colLetterByKey = [];
        $widthByKey = [];
        foreach ($cols as $idx => &$col) {
            $col['width'] = (float)max($col['min'], min($col['max'], $maxObserved[$idx]));
            $colIndexByKey[$col['key']] = $idx + 1;
            $colLetterByKey[$col['key']] = SpreadsheetExportHelper::colIndexToLetters($idx);
            $widthByKey[$col['key']] = $col['width'];
        }
        unset($col);

        return [
            'columns'         => $cols,
            'col_index_map'   => $colIndexByKey,
            'col_letter_map'  => $colLetterByKey,
            'width_map'       => $widthByKey,
            'has_available_cm'=> $hasAvailableCm,
            'has_notes'       => $hasNotes,
            'money_types'     => $moneyTypes,
        ];
    }

    private static function buildScheduleSubtitleLine(array $meta, array $totals): string
    {
        $bal = (float)($totals['balance'] ?? 0);
        $balStr = ($bal < -0.004 ? '-$' : '$') . number_format(abs($bal), 2);
        $parts = [
            $meta['period_display'],
            'As of: ' . $meta['as_of_date'],
            'Status: ' . $meta['status_label'],
            $meta['scope_label'],
            'AR Balance: ' . $balStr,
            'Exported ' . $meta['exported_at'],
        ];
        if (!empty($meta['filter_line'])) {
            $parts[] = $meta['filter_line'];
        }
        return implode('  |  ', $parts);
    }

    public static function buildXlsx(array $rows, array $totals, array $meta): string
    {
        $layout = self::computeLayout($rows, $totals);
        $cols = $layout['columns'];
        $colCount = count($cols);
        $lastColLetter = SpreadsheetExportHelper::colIndexToLetters($colCount - 1);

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

        $titleText = $meta['company_upper'] . ' — ACCOUNTS RECEIVABLE AGING REPORT';
        $subtitleText = self::buildScheduleSubtitleLine($meta, $totals);

        $totalTableChars = 0.0;
        foreach ($cols as $col) {
            $totalTableChars += $col['width'];
        }
        $subLines = SpreadsheetExportHelper::estimateWrappedLines($subtitleText, max(50, (int)floor($totalTableChars * 0.85) - 6));
        $subHeight = $subLines <= 1 ? 21.0 : round(min(72.0, max(26.0, $subLines * 14.5 + 8.0)), 1);

        $sheet1RowsXml = [];

        // Row 1: Title Banner
        $titleSs = $internStr($titleText);
        $r1Cells = '';
        for ($c = 0; $c < $colCount; $c++) {
            $ref = SpreadsheetExportHelper::colIndexToLetters($c) . '1';
            $r1Cells .= ($c === 0)
                ? "<c r=\"{$ref}\" t=\"s\" s=\"1\"><v>{$titleSs}</v></c>"
                : "<c r=\"{$ref}\" s=\"1\"/>";
        }
        $sheet1RowsXml[] = "<row r=\"1\" ht=\"32\" customHeight=\"1\">{$r1Cells}</row>";

        // Row 2: Metadata Bar
        $subSs = $internStr($subtitleText);
        $r2Cells = '';
        for ($c = 0; $c < $colCount; $c++) {
            $ref = SpreadsheetExportHelper::colIndexToLetters($c) . '2';
            $r2Cells .= ($c === 0)
                ? "<c r=\"{$ref}\" t=\"s\" s=\"2\"><v>{$subSs}</v></c>"
                : "<c r=\"{$ref}\" s=\"2\"/>";
        }
        $sheet1RowsXml[] = "<row r=\"2\" ht=\"{$subHeight}\" customHeight=\"1\">{$r2Cells}</row>";

        // Row 3: Breathing spacer
        $sheet1RowsXml[] = '<row r="3" ht="8" customHeight="1"/>';

        // Row 4: Table Headers
        $r4Cells = '';
        foreach ($cols as $c => $col) {
            $ref = SpreadsheetExportHelper::colIndexToLetters($c) . '4';
            $hdrStyle = $col['align'] === 'right' ? 4 : ($col['align'] === 'center' ? 5 : 3);
            $lblSs = $internStr($col['label']);
            $r4Cells .= "<c r=\"{$ref}\" t=\"s\" s=\"{$hdrStyle}\"><v>{$lblSs}</v></c>";
        }
        $sheet1RowsXml[] = "<row r=\"4\" ht=\"26\" customHeight=\"1\">{$r4Cells}</row>";

        $widthMap = $layout['width_map'];
        $letterMap = $layout['col_letter_map'];
        $rowCount = count($rows);
        $dataStartRow = 5;
        $lastDataRow = $rowCount > 0 ? ($dataStartRow + $rowCount - 1) : $dataStartRow;
        $totalRowNum = null;

        if ($rowCount === 0) {
            $emptySs = $internStr('No pharmacies matched the selected period or filter criteria.');
            $emptyCells = '';
            for ($c = 0; $c < $colCount; $c++) {
                $ref = SpreadsheetExportHelper::colIndexToLetters($c) . '5';
                $emptyCells .= ($c === 0)
                    ? "<c r=\"{$ref}\" t=\"s\" s=\"38\"><v>{$emptySs}</v></c>"
                    : "<c r=\"{$ref}\" s=\"38\"/>";
            }
            $sheet1RowsXml[] = "<row r=\"5\" ht=\"28\" customHeight=\"1\">{$emptyCells}</row>";
            $lastRowNum = 5;
        } else {
            $curLet = $letterMap['current'];
            $n90Let = $letterMap['90_plus'];
            $dueLet = $letterMap['total_due'];
            $colLetMoney = $letterMap['collected'];
            $balLet = $letterMap['balance'];
            $cmLet = $letterMap['available_cm'] ?? '';

            foreach ($rows as $idx => $item) {
                $excelRow = $dataStartRow + $idx;
                $isOdd = ($idx % 2) === 1;

                $pharmLines = SpreadsheetExportHelper::estimateWrappedLines($item['pharmacy_name'], (int)floor(($widthMap['pharmacy_name'] ?? 30) - 3));
                $termsLines = SpreadsheetExportHelper::estimateWrappedLines($item['terms'], (int)floor(($widthMap['terms'] ?? 15) - 2));
                $notesLines = $layout['has_notes']
                    ? SpreadsheetExportHelper::estimateWrappedLines($item['notes'], (int)floor(($widthMap['notes'] ?? 26) - 3))
                    : 1;
                $maxLines = max(1, $pharmLines, $termsLines, $notesLines);
                $rowHt = $maxLines <= 1 ? 22.0 : round(min(220.0, max(25.0, $maxLines * 14.5 + 8.0)), 1);

                $cellsXml = '';
                foreach ($cols as $c => $col) {
                    $colLet = SpreadsheetExportHelper::colIndexToLetters($c);
                    $ref = "{$colLet}{$excelRow}";
                    $key = $col['key'];
                    $type = $col['type'];

                    if ($type === 'bold') {
                        $style = $isOdd ? 7 : 6;
                        $sId = $internStr((string)$item[$key]);
                        $cellsXml .= "<c r=\"{$ref}\" t=\"s\" s=\"{$style}\"><v>{$sId}</v></c>";
                    } elseif ($type === 'accent') {
                        $style = $isOdd ? 9 : 8;
                        $sId = $internStr((string)$item[$key]);
                        $cellsXml .= "<c r=\"{$ref}\" t=\"s\" s=\"{$style}\"><v>{$sId}</v></c>";
                    } elseif ($type === 'soft') {
                        $style = $isOdd ? 35 : 34;
                        $sId = $internStr((string)$item[$key]);
                        $cellsXml .= "<c r=\"{$ref}\" t=\"s\" s=\"{$style}\"><v>{$sId}</v></c>";
                    } elseif ($type === 'status') {
                        $st = (string)$item[$key];
                        $style = match ($st) {
                            'PAID'     => ($isOdd ? 25 : 24),
                            'PAST DUE' => ($isOdd ? 27 : 26),
                            'OPEN'     => ($isOdd ? 29 : 28),
                            'CREDIT'   => ($isOdd ? 31 : 30),
                            default    => ($isOdd ? 33 : 32),
                        };
                        $sId = $internStr($st);
                        $cellsXml .= "<c r=\"{$ref}\" t=\"s\" s=\"{$style}\"><v>{$sId}</v></c>";
                    } elseif ($type === 'bucket') {
                        $val = (float)$item[$key];
                        $style = $isOdd ? 11 : 10;
                        $numStr = number_format($val, 2, '.', '');
                        $cellsXml .= "<c r=\"{$ref}\" s=\"{$style}\"><v>{$numStr}</v></c>";
                    } elseif ($type === 'bucket_overdue') {
                        $val = (float)$item[$key];
                        $style = $val >= 0.005 ? ($isOdd ? 13 : 12) : ($isOdd ? 11 : 10);
                        $numStr = number_format($val, 2, '.', '');
                        $cellsXml .= "<c r=\"{$ref}\" s=\"{$style}\"><v>{$numStr}</v></c>";
                    } elseif ($type === 'collected') {
                        $val = (float)$item[$key];
                        $style = $val >= 0.005 ? ($isOdd ? 17 : 16) : ($isOdd ? 15 : 14);
                        $numStr = number_format($val, 2, '.', '');
                        $cellsXml .= "<c r=\"{$ref}\" s=\"{$style}\"><v>{$numStr}</v></c>";
                    } elseif ($type === 'formula_due') {
                        $val = (float)$item[$key];
                        $style = $isOdd ? 15 : 14;
                        $numStr = number_format($val, 2, '.', '');
                        $cellsXml .= "<c r=\"{$ref}\" s=\"{$style}\"><f>{$balLet}{$excelRow}+{$colLetMoney}{$excelRow}</f><v>{$numStr}</v></c>";
                    } elseif ($type === 'formula_balance') {
                        $val = (float)$item[$key];
                        $style = self::balanceStyleIndex($val, $isOdd);
                        $numStr = number_format($val, 2, '.', '');
                        $cellsXml .= "<c r=\"{$ref}\" s=\"{$style}\"><f>SUM({$curLet}{$excelRow}:{$n90Let}{$excelRow})</f><v>{$numStr}</v></c>";
                    } elseif ($type === 'formula_net_cm') {
                        $val = (float)$item[$key];
                        $style = self::balanceStyleIndex($val, $isOdd);
                        $numStr = number_format($val, 2, '.', '');
                        $cellsXml .= "<c r=\"{$ref}\" s=\"{$style}\"><f>{$balLet}{$excelRow}-{$cmLet}{$excelRow}</f><v>{$numStr}</v></c>";
                    }
                }
                $sheet1RowsXml[] = "<row r=\"{$excelRow}\" ht=\"{$rowHt}\" customHeight=\"1\">{$cellsXml}</row>";
            }

            // Grand Total Row
            $totalRowNum = $lastDataRow + 1;
            $totTagSs = $internStr('GRAND TOTAL');
            $totCountSs = $internStr(number_format($rowCount) . ($rowCount === 1 ? ' Pharmacy' : ' Pharmacies'));
            $totCellsXml = '';

            foreach ($cols as $c => $col) {
                $colLet = SpreadsheetExportHelper::colIndexToLetters($c);
                $ref = "{$colLet}{$totalRowNum}";
                $key = $col['key'];
                if ($key === 'pharmacy_name') {
                    $totCellsXml .= "<c r=\"{$ref}\" t=\"s\" s=\"36\"><v>{$totTagSs}</v></c>";
                } elseif ($key === 'terms') {
                    $totCellsXml .= "<c r=\"{$ref}\" t=\"s\" s=\"36\"><v>{$totCountSs}</v></c>";
                } elseif (in_array($col['type'], $layout['money_types'], true)) {
                    $v = number_format((float)($totals[$key] ?? 0), 2, '.', '');
                    $totCellsXml .= "<c r=\"{$ref}\" s=\"37\"><f>SUBTOTAL(9,{$colLet}{$dataStartRow}:{$colLet}{$lastDataRow})</f><v>{$v}</v></c>";
                } else {
                    $totCellsXml .= "<c r=\"{$ref}\" s=\"36\"/>";
                }
            }
            $sheet1RowsXml[] = "<row r=\"{$totalRowNum}\" ht=\"25\" customHeight=\"1\">{$totCellsXml}</row>";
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

        $merges1 = ["A1:{$lastColLetter}1", "A2:{$lastColLetter}2"];
        if ($rowCount === 0) {
            $merges1[] = "A5:{$lastColLetter}5";
        }
        $merge1Xml = '<mergeCells count="' . count($merges1) . '">';
        foreach ($merges1 as $mRef) {
            $merge1Xml .= "<mergeCell ref=\"{$mRef}\"/>";
        }
        $merge1Xml .= '</mergeCells>';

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
            . '<sheetData>' . implode('', $sheet1RowsXml) . '</sheetData>'
            . $autoFilterXml
            . $merge1Xml
            . '<printOptions headings="0" gridLines="1"/>'
            . '<pageMargins left="0.35" right="0.35" top="0.45" bottom="0.45" header="0.25" footer="0.25"/>'
            . '<pageSetup orientation="landscape" fitToWidth="1" fitToHeight="0" paperSize="1"/>'
            . '</worksheet>';

        // Sheet 2: Executive Summary Report
        $sheet2Xml = self::buildSummaryXlsxSheet($meta, $totals, $layout, $totalRowNum, $internStr);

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

        $docTitle = 'Aging Report - ' . $meta['period_display'];
        return SpreadsheetExportHelper::packageMultiSheetXlsxWorkbook(
            [
                [
                    'title'        => self::SCHEDULE_SHEET_TITLE,
                    'xml'          => $sheet1Xml,
                    'print_titles' => '$4:$4',
                ],
                [
                    'title' => self::SUMMARY_SHEET_TITLE,
                    'xml'   => $sheet2Xml,
                ],
            ],
            $sharedStringsXml,
            self::buildXlsxStylesXml(),
            $docTitle,
            $meta['company_name']
        );
    }

    /**
     * Resolve display labels for summary rows across XLSX and SpreadsheetML exports.
     *
     * @return array{collections: string, total_due: string}
     */
    private static function resolveSummaryLabels(array $summary): array
    {
        $monthShort = trim((string)($summary['month_short'] ?? ''));
        $collectionsLabel = trim((string)($summary['collections_label'] ?? ''));
        if ($collectionsLabel === '') {
            $collectionsLabel = $monthShort !== '' ? "Collections ({$monthShort})" : 'Collections';
        }
        $totalArLabel = trim((string)($summary['total_ar_label'] ?? ''));
        if ($totalArLabel === '') {
            $totalArLabel = 'Total Due';
        }
        return [
            'collections' => $collectionsLabel,
            'total_due'   => $totalArLabel,
        ];
    }

    private static function buildSummaryXlsxSheet(
        array $meta,
        array $totals,
        array $layout,
        ?int $totalRowNum,
        callable $internStr
    ): string {
        $summary = (array)($meta['summary'] ?? []);
        $curVal = round((float)($summary['current'] ?? $totals['current'] ?? 0), 2);
        $d1_30Val = round((float)($summary['days_1_30'] ?? (($totals['1_10'] ?? 0) + ($totals['11_30'] ?? 0))), 2);
        $d30pVal = round((float)($summary['days_30_plus'] ?? (($totals['31_60'] ?? 0) + ($totals['61_90'] ?? 0) + ($totals['90_plus'] ?? 0))), 2);
        $arBalVal = round($curVal + $d1_30Val + $d30pVal, 2);
        $collVal = round((float)($summary['collections'] ?? $totals['collected'] ?? 0), 2);
        $totalArVal = round($arBalVal + $collVal, 2);
        $labels = self::resolveSummaryLabels($summary);
        $collectionsLabel = $labels['collections'];
        $totalArLabel = $labels['total_due'];

        $pctOfAr = static fn(float $num): string => abs($arBalVal) > 0.004
            ? number_format($num / $arBalVal, 6, '.', '')
            : '0';
        $pctOfDue = static fn(float $num): string => $totalArVal > 0.004
            ? number_format($num / $totalArVal, 6, '.', '')
            : '0';

        $rowsXml = [];

        // Row 1: Banner
        $sTitleSs = $internStr($meta['company_upper'] . ' — SUMMARY REPORT');
        $rowsXml[] = "<row r=\"1\" ht=\"32\" customHeight=\"1\">"
            . "<c r=\"A1\" t=\"s\" s=\"1\"><v>{$sTitleSs}</v></c><c r=\"B1\" s=\"1\"/><c r=\"C1\" s=\"1\"/>"
            . '</row>';

        // Row 2: Subtitle
        $sumSubRaw = $meta['period_display'] . '  |  As of: ' . $meta['as_of_date'] . '  |  ' . $meta['status_label'];
        $sumSubLines = SpreadsheetExportHelper::estimateWrappedLines($sumSubRaw, 58);
        $sumSubHt = $sumSubLines <= 1 ? 22.0 : round(min(60.0, max(26.0, $sumSubLines * 14.5 + 8.0)), 1);
        $sSubSs = $internStr($sumSubRaw);
        $rowsXml[] = "<row r=\"2\" ht=\"{$sumSubHt}\" customHeight=\"1\">"
            . "<c r=\"A2\" t=\"s\" s=\"2\"><v>{$sSubSs}</v></c><c r=\"B2\" s=\"2\"/><c r=\"C2\" s=\"2\"/>"
            . '</row>';

        // Row 3: Spacer
        $rowsXml[] = '<row r="3" ht="8" customHeight="1"/>';

        // Row 4: Headers
        $h1 = $internStr('Aging Category');
        $h2 = $internStr('Amount');
        $h3 = $internStr('% Share / Rate');
        $rowsXml[] = "<row r=\"4\" ht=\"26\" customHeight=\"1\">"
            . "<c r=\"A4\" t=\"s\" s=\"3\"><v>{$h1}</v></c>"
            . "<c r=\"B4\" t=\"s\" s=\"4\"><v>{$h2}</v></c>"
            . "<c r=\"C4\" t=\"s\" s=\"4\"><v>{$h3}</v></c>"
            . '</row>';

        $schedRef = "'" . self::SCHEDULE_SHEET_TITLE . "'!";
        $lm = $layout['col_letter_map'];
        $hasTotRow = $totalRowNum !== null;

        $fCur = $hasTotRow ? "<f>{$schedRef}{$lm['current']}{$totalRowNum}</f>" : '';
        $f1_30 = $hasTotRow ? "<f>{$schedRef}{$lm['1_10']}{$totalRowNum}+{$schedRef}{$lm['11_30']}{$totalRowNum}</f>" : '';
        $f30p = $hasTotRow ? "<f>{$schedRef}{$lm['31_60']}{$totalRowNum}+{$schedRef}{$lm['61_90']}{$totalRowNum}+{$schedRef}{$lm['90_plus']}{$totalRowNum}</f>" : '';
        $fColl = $hasTotRow ? "<f>{$schedRef}{$lm['collected']}{$totalRowNum}</f>" : '';

        $summaryLines = [
            ['r' => 5,  'lbl' => 'Current',      'ls' => 6,  'vs' => 14, 'ps' => 48, 'f' => $fCur,            'v' => $curVal,     'pf' => '<f>IF(ABS($B$8)&gt;0,B5/$B$8,0)</f>',  'pv' => $pctOfAr($curVal)],
            ['r' => 6,  'lbl' => '1-30',         'ls' => 7,  'vs' => 15, 'ps' => 49, 'f' => $f1_30,           'v' => $d1_30Val,   'pf' => '<f>IF(ABS($B$8)&gt;0,B6/$B$8,0)</f>',  'pv' => $pctOfAr($d1_30Val)],
            ['r' => 7,  'lbl' => '30 +',         'ls' => 6,  'vs' => 14, 'ps' => 48, 'f' => $f30p,            'v' => $d30pVal,    'pf' => '<f>IF(ABS($B$8)&gt;0,B7/$B$8,0)</f>',  'pv' => $pctOfAr($d30pVal)],
            ['r' => 8,  'lbl' => 'AR Balance',   'ls' => 45, 'vs' => 46, 'ps' => 47, 'f' => '<f>SUM(B5:B7)</f>', 'v' => $arBalVal,   'pf' => '<f>IF(ABS($B$8)&gt;0,B8/$B$8,0)</f>',  'pv' => $pctOfAr($arBalVal)],
            ['r' => 9,  'lbl' => $collectionsLabel, 'ls' => 42, 'vs' => 43, 'ps' => 44, 'f' => $fColl,           'v' => $collVal,    'pf' => '<f>IF($B$10&gt;0,B9/$B$10,0)</f>',     'pv' => $pctOfDue($collVal)],
            ['r' => 10, 'lbl' => $totalArLabel,     'ls' => 39, 'vs' => 40, 'ps' => 41, 'f' => '<f>B8+B9</f>',     'v' => $totalArVal, 'pf' => '<f>IF($B$10&gt;0,B10/$B$10,0)</f>',    'pv' => $pctOfDue($totalArVal)],
        ];

        foreach ($summaryLines as $ln) {
            $rn = $ln['r'];
            $ht = $rn === 10 ? 26 : ($rn >= 8 ? 24 : 22);
            $lSs = $internStr($ln['lbl']);
            $vStr = number_format($ln['v'], 2, '.', '');
            $rowsXml[] = "<row r=\"{$rn}\" ht=\"{$ht}\" customHeight=\"1\">"
                . "<c r=\"A{$rn}\" t=\"s\" s=\"{$ln['ls']}\"><v>{$lSs}</v></c>"
                . "<c r=\"B{$rn}\" s=\"{$ln['vs']}\">{$ln['f']}<v>{$vStr}</v></c>"
                . "<c r=\"C{$rn}\" s=\"{$ln['ps']}\">{$ln['pf']}<v>{$ln['pv']}</v></c>"
                . '</row>';
        }

        // Row 11: Spacer
        $rowsXml[] = '<row r="11" ht="10" customHeight="1"/>';

        // Row 12: Section Header
        $secSs = $internStr('Report Details');
        $rowsXml[] = "<row r=\"12\" ht=\"24\" customHeight=\"1\">"
            . "<c r=\"A12\" t=\"s\" s=\"50\"><v>{$secSs}</v></c><c r=\"B12\" s=\"50\"/><c r=\"C12\" s=\"50\"/>"
            . '</row>';

        $detailPairs = [
            ['Report Period', $meta['period_display']],
            ['As of Date', $meta['as_of_date']],
            ['Period Status', $meta['status_label']],
            ['Scope', $meta['scope_label']],
        ];
        if (!empty($meta['filter_line'])) {
            $detailPairs[] = ['Active Filters', $meta['filter_line']];
        }
        if (!empty($meta['needs_review_note'])) {
            $detailPairs[] = ['Needs Review Note', $meta['needs_review_note']];
        }
        $detailPairs[] = ['Exported At', $meta['exported_at']];
        if (!empty($meta['exported_by'])) {
            $detailPairs[] = ['Exported By', $meta['exported_by']];
        }

        $merges = ['A1:C1', 'A2:C2', 'A12:C12'];
        $rowIdx = 13;
        foreach ($detailPairs as $idx => [$kLbl, $kVal]) {
            $isOdd = ($idx % 2) === 1;
            $lStyle = $isOdd ? 7 : 6;
            $vStyle = $isOdd ? 35 : 34;
            $lSs = $internStr($kLbl);
            $vSs = $internStr((string)$kVal);
            $lines = SpreadsheetExportHelper::estimateWrappedLines((string)$kVal, 38);
            $ht = $lines <= 1 ? 21.0 : round(min(120.0, max(24.0, $lines * 14.0 + 7.0)), 1);

            $rowsXml[] = "<row r=\"{$rowIdx}\" ht=\"{$ht}\" customHeight=\"1\">"
                . "<c r=\"A{$rowIdx}\" t=\"s\" s=\"{$lStyle}\"><v>{$lSs}</v></c>"
                . "<c r=\"B{$rowIdx}\" t=\"s\" s=\"{$vStyle}\"><v>{$vSs}</v></c>"
                . "<c r=\"C{$rowIdx}\" s=\"{$vStyle}\"/>"
                . '</row>';
            $merges[] = "B{$rowIdx}:C{$rowIdx}";
            $rowIdx++;
        }

        $lastRow = $rowIdx - 1;
        $mergeXml = '<mergeCells count="' . count($merges) . '">';
        foreach ($merges as $mRef) {
            $mergeXml .= "<mergeCell ref=\"{$mRef}\"/>";
        }
        $mergeXml .= '</mergeCells>';

        return '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            . '<worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main"'
            . ' xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships">'
            . '<sheetPr><pageSetUpPr fitToPage="1"/></sheetPr>'
            . "<dimension ref=\"A1:C{$lastRow}\"/>"
            . '<sheetViews><sheetView workbookViewId="0"/></sheetViews>'
            . '<sheetFormatPr defaultRowHeight="22" customHeight="0"/>'
            . '<cols>'
            . '<col min="1" max="1" width="30.00" customWidth="1"/>'
            . '<col min="2" max="2" width="22.00" customWidth="1"/>'
            . '<col min="3" max="3" width="18.00" customWidth="1"/>'
            . '</cols>'
            . '<sheetData>' . implode('', $rowsXml) . '</sheetData>'
            . $mergeXml
            . '<printOptions headings="0" gridLines="1"/>'
            . '<pageMargins left="0.5" right="0.5" top="0.5" bottom="0.5" header="0.25" footer="0.25"/>'
            . '<pageSetup orientation="portrait" fitToWidth="1" fitToHeight="1" paperSize="1"/>'
            . '</worksheet>';
    }

    private static function balanceStyleIndex(float $val, bool $isOdd): int
    {
        if ($val > 0.004) {
            return $isOdd ? 19 : 18;
        }
        if ($val < -0.004) {
            return $isOdd ? 21 : 20;
        }
        return $isOdd ? 23 : 22;
    }

    public static function buildSpreadsheetMlXls(array $rows, array $totals, array $meta): string
    {
        $layout = self::computeLayout($rows, $totals);
        $cols = $layout['columns'];
        $colCount = count($cols);
        $rowCount = count($rows);
        $colIndexMap = $layout['col_index_map'];
        $widthMap = $layout['width_map'];

        $titleText = SpreadsheetExportHelper::escapeXml(
            SpreadsheetExportHelper::sanitizeXmlString($meta['company_upper'] . ' — ACCOUNTS RECEIVABLE AGING REPORT')
        );
        $subtitleRaw = self::buildScheduleSubtitleLine($meta, $totals);
        $subtitleText = SpreadsheetExportHelper::escapeXml(SpreadsheetExportHelper::sanitizeXmlString($subtitleRaw));

        $totalTableChars = 0.0;
        $colsXml = '';
        foreach ($cols as $col) {
            $totalTableChars += $col['width'];
            $ptWidth = number_format(round($col['width'] * 6.1, 2), 2, '.', '');
            $colsXml .= "<Column ss:Width=\"{$ptWidth}\" ss:AutoFitWidth=\"0\"/>";
        }
        $subLines = SpreadsheetExportHelper::estimateWrappedLines($subtitleRaw, max(50, (int)floor($totalTableChars * 0.85) - 6));
        $subHeight = $subLines <= 1 ? '21' : number_format(min(72.0, max(26.0, $subLines * 14.5 + 8.0)), 1, '.', '');

        $mergeAcrossAll = $colCount - 1;
        $rowsXml = "<Row ss:Height=\"32\">"
            . "<Cell ss:MergeAcross=\"{$mergeAcrossAll}\" ss:StyleID=\"sBanner\">"
            . "<Data ss:Type=\"String\">{$titleText}</Data>"
            . "</Cell></Row>\n"
            . "<Row ss:Height=\"{$subHeight}\">"
            . "<Cell ss:MergeAcross=\"{$mergeAcrossAll}\" ss:StyleID=\"sSubtitle\">"
            . "<Data ss:Type=\"String\">{$subtitleText}</Data>"
            . "</Cell></Row>\n"
            . "<Row ss:Height=\"8\"/>\n"
            . "<Row ss:Height=\"26\">\n";

        foreach ($cols as $col) {
            $style = $col['align'] === 'right' ? 'sHdrRight' : ($col['align'] === 'center' ? 'sHdrCenter' : 'sHdrLeft');
            $lbl = SpreadsheetExportHelper::escapeXml(SpreadsheetExportHelper::sanitizeXmlString($col['label']));
            $rowsXml .= "  <Cell ss:StyleID=\"{$style}\"><Data ss:Type=\"String\">{$lbl}</Data></Cell>\n";
        }
        $rowsXml .= "</Row>\n";

        $dataStartRow = 5;
        $lastDataRow = $rowCount > 0 ? ($dataStartRow + $rowCount - 1) : $dataStartRow;
        $totalRowNum = null;

        if ($rowCount === 0) {
            $rowsXml .= "<Row ss:Height=\"28\">"
                . "<Cell ss:MergeAcross=\"{$mergeAcrossAll}\" ss:StyleID=\"sEmpty\">"
                . "<Data ss:Type=\"String\">No pharmacies matched the selected period or filter criteria.</Data>"
                . "</Cell></Row>\n";
        } else {
            $cCur = $colIndexMap['current'];
            $c90p = $colIndexMap['90_plus'];
            $cDue = $colIndexMap['total_due'];
            $cCol = $colIndexMap['collected'];
            $cBal = $colIndexMap['balance'];
            $cCm = $colIndexMap['available_cm'] ?? 0;

            foreach ($rows as $idx => $item) {
                $excelRow = $dataStartRow + $idx;
                $sfx = ($idx % 2) === 1 ? 'Odd' : 'Even';

                $pharmLines = SpreadsheetExportHelper::estimateWrappedLines($item['pharmacy_name'], (int)floor(($widthMap['pharmacy_name'] ?? 30) - 3));
                $termsLines = SpreadsheetExportHelper::estimateWrappedLines($item['terms'], (int)floor(($widthMap['terms'] ?? 15) - 2));
                $notesLines = $layout['has_notes']
                    ? SpreadsheetExportHelper::estimateWrappedLines($item['notes'], (int)floor(($widthMap['notes'] ?? 26) - 3))
                    : 1;
                $maxLines = max(1, $pharmLines, $termsLines, $notesLines);
                $rowHt = $maxLines <= 1 ? '22' : number_format(min(220.0, max(25.0, $maxLines * 14.5 + 8.0)), 1, '.', '');

                $rowsXml .= "<Row ss:Height=\"{$rowHt}\">\n";
                foreach ($cols as $col) {
                    $k = $col['key'];
                    $type = $col['type'];

                    if ($type === 'bold') {
                        $val = SpreadsheetExportHelper::escapeXml(SpreadsheetExportHelper::sanitizeXmlString((string)$item[$k]));
                        $rowsXml .= "  <Cell ss:StyleID=\"sBold{$sfx}\"><Data ss:Type=\"String\">{$val}</Data></Cell>\n";
                    } elseif ($type === 'accent') {
                        $val = SpreadsheetExportHelper::escapeXml(SpreadsheetExportHelper::sanitizeXmlString((string)$item[$k]));
                        $rowsXml .= "  <Cell ss:StyleID=\"sAccent{$sfx}\"><Data ss:Type=\"String\">{$val}</Data></Cell>\n";
                    } elseif ($type === 'soft') {
                        $val = SpreadsheetExportHelper::escapeXml(SpreadsheetExportHelper::sanitizeXmlString((string)$item[$k]));
                        $rowsXml .= "  <Cell ss:StyleID=\"sSoft{$sfx}\"><Data ss:Type=\"String\">{$val}</Data></Cell>\n";
                    } elseif ($type === 'status') {
                        $st = (string)$item[$k];
                        $stStyle = match ($st) {
                            'PAID'     => "sStPaid{$sfx}",
                            'PAST DUE' => "sStPast{$sfx}",
                            'OPEN'     => "sStOpen{$sfx}",
                            'CREDIT'   => "sStCredit{$sfx}",
                            default    => "sStNa{$sfx}",
                        };
                        $val = SpreadsheetExportHelper::escapeXml($st);
                        $rowsXml .= "  <Cell ss:StyleID=\"{$stStyle}\"><Data ss:Type=\"String\">{$val}</Data></Cell>\n";
                    } elseif ($type === 'bucket') {
                        $num = number_format((float)$item[$k], 2, '.', '');
                        $rowsXml .= "  <Cell ss:StyleID=\"sBucket{$sfx}\"><Data ss:Type=\"Number\">{$num}</Data></Cell>\n";
                    } elseif ($type === 'bucket_overdue') {
                        $val = (float)$item[$k];
                        $num = number_format($val, 2, '.', '');
                        $stName = $val >= 0.005 ? "sBucketOver{$sfx}" : "sBucket{$sfx}";
                        $rowsXml .= "  <Cell ss:StyleID=\"{$stName}\"><Data ss:Type=\"Number\">{$num}</Data></Cell>\n";
                    } elseif ($type === 'collected') {
                        $val = (float)$item[$k];
                        $num = number_format($val, 2, '.', '');
                        $stName = $val >= 0.005 ? "sMoneyGreen{$sfx}" : "sMoney{$sfx}";
                        $rowsXml .= "  <Cell ss:StyleID=\"{$stName}\"><Data ss:Type=\"Number\">{$num}</Data></Cell>\n";
                    } elseif ($type === 'formula_due') {
                        $num = number_format((float)$item[$k], 2, '.', '');
                        $f = "=R{$excelRow}C{$cBal}+R{$excelRow}C{$cCol}";
                        $rowsXml .= "  <Cell ss:StyleID=\"sMoney{$sfx}\" ss:Formula=\"{$f}\"><Data ss:Type=\"Number\">{$num}</Data></Cell>\n";
                    } elseif ($type === 'formula_balance') {
                        $val = (float)$item[$k];
                        $num = number_format($val, 2, '.', '');
                        $stName = self::balanceSmlStyleName($val, $sfx);
                        $f = "=SUM(R{$excelRow}C{$cCur}:R{$excelRow}C{$c90p})";
                        $rowsXml .= "  <Cell ss:StyleID=\"{$stName}\" ss:Formula=\"{$f}\"><Data ss:Type=\"Number\">{$num}</Data></Cell>\n";
                    } elseif ($type === 'formula_net_cm') {
                        $val = (float)$item[$k];
                        $num = number_format($val, 2, '.', '');
                        $stName = self::balanceSmlStyleName($val, $sfx);
                        $f = "=R{$excelRow}C{$cBal}-R{$excelRow}C{$cCm}";
                        $rowsXml .= "  <Cell ss:StyleID=\"{$stName}\" ss:Formula=\"{$f}\"><Data ss:Type=\"Number\">{$num}</Data></Cell>\n";
                    }
                }
                $rowsXml .= "</Row>\n";
            }

            $totalRowNum = $lastDataRow + 1;
            $totCountLabel = SpreadsheetExportHelper::escapeXml(
                number_format($rowCount) . ($rowCount === 1 ? ' Pharmacy' : ' Pharmacies')
            );
            $rowsXml .= "<Row ss:Height=\"25\">\n";
            foreach ($cols as $colIdx => $col) {
                $colNum = $colIdx + 1;
                $k = $col['key'];
                if ($k === 'pharmacy_name') {
                    $rowsXml .= "  <Cell ss:StyleID=\"sTotLeft\"><Data ss:Type=\"String\">GRAND TOTAL</Data></Cell>\n";
                } elseif ($k === 'terms') {
                    $rowsXml .= "  <Cell ss:StyleID=\"sTotLeft\"><Data ss:Type=\"String\">{$totCountLabel}</Data></Cell>\n";
                } elseif (in_array($col['type'], $layout['money_types'], true)) {
                    $v = number_format((float)($totals[$k] ?? 0), 2, '.', '');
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

        $schedName = SpreadsheetExportHelper::escapeXml(self::SCHEDULE_SHEET_TITLE);
        $summarySheetXml = self::buildSummarySpreadsheetMlSheet($meta, $totals, $layout, $totalRowNum);
        $docTitle = SpreadsheetExportHelper::escapeXml(
            SpreadsheetExportHelper::sanitizeXmlString('Aging Report - ' . $meta['period_display'])
        );
        $creator = SpreadsheetExportHelper::escapeXml(SpreadsheetExportHelper::sanitizeXmlString($meta['company_name']));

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
            . self::buildSpreadsheetMlStylesXml()
            . " <Worksheet ss:Name=\"{$schedName}\">\n"
            . "  <Names><NamedRange ss:Name=\"Print_Titles\" ss:RefersTo=\"='{$schedName}'!R4\"/></Names>\n"
            . "  <Table ss:DefaultRowHeight=\"22\">\n"
            . "   {$colsXml}\n"
            . $rowsXml
            . "  </Table>\n"
            . "  <WorksheetOptions xmlns=\"urn:schemas-microsoft-com:office:excel\">\n"
            . "   <PageSetup>\n"
            . "    <Layout x:Orientation=\"Landscape\"/>\n"
            . "    <PageMargins x:Bottom=\"0.45\" x:Left=\"0.35\" x:Right=\"0.35\" x:Top=\"0.45\"/>\n"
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
            . $summarySheetXml
            . "</Workbook>\n";
    }

    private static function buildSummarySpreadsheetMlSheet(
        array $meta,
        array $totals,
        array $layout,
        ?int $totalRowNum
    ): string {
        $summary = (array)($meta['summary'] ?? []);
        $curVal = round((float)($summary['current'] ?? $totals['current'] ?? 0), 2);
        $d1_30Val = round((float)($summary['days_1_30'] ?? (($totals['1_10'] ?? 0) + ($totals['11_30'] ?? 0))), 2);
        $d30pVal = round((float)($summary['days_30_plus'] ?? (($totals['31_60'] ?? 0) + ($totals['61_90'] ?? 0) + ($totals['90_plus'] ?? 0))), 2);
        $arBalVal = round($curVal + $d1_30Val + $d30pVal, 2);
        $collVal = round((float)($summary['collections'] ?? $totals['collected'] ?? 0), 2);
        $totalArVal = round($arBalVal + $collVal, 2);
        $labels = self::resolveSummaryLabels($summary);
        $collectionsLabel = $labels['collections'];
        $totalArLabel = $labels['total_due'];

        $pctOfAr = static fn(float $num): string => abs($arBalVal) > 0.004
            ? number_format($num / $arBalVal, 6, '.', '')
            : '0';
        $pctOfDue = static fn(float $num): string => $totalArVal > 0.004
            ? number_format($num / $totalArVal, 6, '.', '')
            : '0';

        $schedRef = "'" . self::SCHEDULE_SHEET_TITLE . "'!";
        $ci = $layout['col_index_map'];
        $hasTot = $totalRowNum !== null;

        $fCur = $hasTot ? "={$schedRef}R{$totalRowNum}C{$ci['current']}" : '';
        $f1_30 = $hasTot ? "={$schedRef}R{$totalRowNum}C{$ci['1_10']}+{$schedRef}R{$totalRowNum}C{$ci['11_30']}" : '';
        $f30p = $hasTot ? "={$schedRef}R{$totalRowNum}C{$ci['31_60']}+{$schedRef}R{$totalRowNum}C{$ci['61_90']}+{$schedRef}R{$totalRowNum}C{$ci['90_plus']}" : '';
        $fColl = $hasTot ? "={$schedRef}R{$totalRowNum}C{$ci['collected']}" : '';

        $sumSubRaw = $meta['period_display'] . '  |  As of: ' . $meta['as_of_date'] . '  |  ' . $meta['status_label'];
        $sumSubLines = SpreadsheetExportHelper::estimateWrappedLines($sumSubRaw, 58);
        $sumSubHt = $sumSubLines <= 1 ? '22' : number_format(min(60.0, max(26.0, $sumSubLines * 14.5 + 8.0)), 1, '.', '');
        $bannerText = SpreadsheetExportHelper::escapeXml(SpreadsheetExportHelper::sanitizeXmlString($meta['company_upper'] . ' — SUMMARY REPORT'));
        $subText = SpreadsheetExportHelper::escapeXml(SpreadsheetExportHelper::sanitizeXmlString($sumSubRaw));

        $rowsXml = "<Row ss:Height=\"32\"><Cell ss:MergeAcross=\"2\" ss:StyleID=\"sBanner\"><Data ss:Type=\"String\">{$bannerText}</Data></Cell></Row>\n"
            . "<Row ss:Height=\"{$sumSubHt}\"><Cell ss:MergeAcross=\"2\" ss:StyleID=\"sSubtitle\"><Data ss:Type=\"String\">{$subText}</Data></Cell></Row>\n"
            . "<Row ss:Height=\"8\"/>\n"
            . "<Row ss:Height=\"26\">\n"
            . "  <Cell ss:StyleID=\"sHdrLeft\"><Data ss:Type=\"String\">Aging Category</Data></Cell>\n"
            . "  <Cell ss:StyleID=\"sHdrRight\"><Data ss:Type=\"String\">Amount</Data></Cell>\n"
            . "  <Cell ss:StyleID=\"sHdrRight\"><Data ss:Type=\"String\">% Share / Rate</Data></Cell>\n"
            . "</Row>\n";

        $lines = [
            ['ht' => 22, 'lbl' => 'Current',     'ls' => 'sBoldEven',   'vs' => 'sMoneyEven',     'ps' => 'sPctEven',     'f' => $fCur,           'v' => $curVal,     'pf' => '=IF(ABS(R8C2)>0,RC[-1]/R8C2,0)',  'pv' => $pctOfAr($curVal)],
            ['ht' => 22, 'lbl' => '1-30',        'ls' => 'sBoldOdd',    'vs' => 'sMoneyOdd',      'ps' => 'sPctOdd',      'f' => $f1_30,          'v' => $d1_30Val,   'pf' => '=IF(ABS(R8C2)>0,RC[-1]/R8C2,0)',  'pv' => $pctOfAr($d1_30Val)],
            ['ht' => 22, 'lbl' => '30 +',        'ls' => 'sBoldEven',   'vs' => 'sMoneyEven',     'ps' => 'sPctEven',     'f' => $f30p,           'v' => $d30pVal,    'pf' => '=IF(ABS(R8C2)>0,RC[-1]/R8C2,0)',  'pv' => $pctOfAr($d30pVal)],
            ['ht' => 26, 'lbl' => 'AR Balance',  'ls' => 'sArBalLeft',  'vs' => 'sArBalMoney',    'ps' => 'sArBalPct',    'f' => '=SUM(R5C2:R7C2)', 'v' => $arBalVal, 'pf' => '=IF(ABS(R8C2)>0,RC[-1]/R8C2,0)',  'pv' => $pctOfAr($arBalVal)],
            ['ht' => 24, 'lbl' => $collectionsLabel, 'ls' => 'sCollLeft',   'vs' => 'sCollMoney',     'ps' => 'sCollPct',     'f' => $fColl,          'v' => $collVal,    'pf' => '=IF(R10C2>0,RC[-1]/R10C2,0)',     'pv' => $pctOfDue($collVal)],
            ['ht' => 24, 'lbl' => $totalArLabel,     'ls' => 'sSubTotLeft', 'vs' => 'sSubTotMoney',   'ps' => 'sSubTotPct',   'f' => '=R8C2+R9C2',    'v' => $totalArVal, 'pf' => '=IF(R10C2>0,RC[-1]/R10C2,0)',     'pv' => $pctOfDue($totalArVal)],
        ];

        foreach ($lines as $ln) {
            $lbl = SpreadsheetExportHelper::escapeXml(SpreadsheetExportHelper::sanitizeXmlString($ln['lbl']));
            $vStr = number_format($ln['v'], 2, '.', '');
            $fAttr = $ln['f'] !== '' ? ' ss:Formula="' . SpreadsheetExportHelper::escapeXml($ln['f']) . '"' : '';
            $pfAttr = ' ss:Formula="' . SpreadsheetExportHelper::escapeXml($ln['pf']) . '"';
            $rowsXml .= "<Row ss:Height=\"{$ln['ht']}\">\n"
                . "  <Cell ss:StyleID=\"{$ln['ls']}\"><Data ss:Type=\"String\">{$lbl}</Data></Cell>\n"
                . "  <Cell ss:StyleID=\"{$ln['vs']}\"{$fAttr}><Data ss:Type=\"Number\">{$vStr}</Data></Cell>\n"
                . "  <Cell ss:StyleID=\"{$ln['ps']}\"{$pfAttr}><Data ss:Type=\"Number\">{$ln['pv']}</Data></Cell>\n"
                . "</Row>\n";
        }

        $rowsXml .= "<Row ss:Height=\"10\"/>\n"
            . "<Row ss:Height=\"24\"><Cell ss:MergeAcross=\"2\" ss:StyleID=\"sSecHdr\"><Data ss:Type=\"String\">Report Details</Data></Cell></Row>\n";

        $detailPairs = [
            ['Report Period', $meta['period_display']],
            ['As of Date', $meta['as_of_date']],
            ['Period Status', $meta['status_label']],
            ['Scope', $meta['scope_label']],
        ];
        if (!empty($meta['filter_line'])) {
            $detailPairs[] = ['Active Filters', $meta['filter_line']];
        }
        if (!empty($meta['needs_review_note'])) {
            $detailPairs[] = ['Needs Review Note', $meta['needs_review_note']];
        }
        $detailPairs[] = ['Exported At', $meta['exported_at']];
        if (!empty($meta['exported_by'])) {
            $detailPairs[] = ['Exported By', $meta['exported_by']];
        }

        foreach ($detailPairs as $idx => [$kLbl, $kVal]) {
            $sfx = ($idx % 2) === 1 ? 'Odd' : 'Even';
            $lXml = SpreadsheetExportHelper::escapeXml(SpreadsheetExportHelper::sanitizeXmlString($kLbl));
            $vXml = SpreadsheetExportHelper::escapeXml(SpreadsheetExportHelper::sanitizeXmlString((string)$kVal));
            $wrapLines = SpreadsheetExportHelper::estimateWrappedLines((string)$kVal, 38);
            $ht = $wrapLines <= 1 ? '21' : number_format(min(120.0, max(24.0, $wrapLines * 14.0 + 7.0)), 1, '.', '');
            $rowsXml .= "<Row ss:Height=\"{$ht}\">\n"
                . "  <Cell ss:StyleID=\"sBold{$sfx}\"><Data ss:Type=\"String\">{$lXml}</Data></Cell>\n"
                . "  <Cell ss:MergeAcross=\"1\" ss:StyleID=\"sSoft{$sfx}\"><Data ss:Type=\"String\">{$vXml}</Data></Cell>\n"
                . "</Row>\n";
        }

        $sumName = SpreadsheetExportHelper::escapeXml(self::SUMMARY_SHEET_TITLE);
        return " <Worksheet ss:Name=\"{$sumName}\">\n"
            . "  <Table ss:DefaultRowHeight=\"22\">\n"
            . "   <Column ss:Width=\"183.00\" ss:AutoFitWidth=\"0\"/><Column ss:Width=\"134.20\" ss:AutoFitWidth=\"0\"/><Column ss:Width=\"109.80\" ss:AutoFitWidth=\"0\"/>\n"
            . $rowsXml
            . "  </Table>\n"
            . "  <WorksheetOptions xmlns=\"urn:schemas-microsoft-com:office:excel\">\n"
            . "   <PageSetup>\n"
            . "    <Layout x:Orientation=\"Portrait\"/>\n"
            . "    <PageMargins x:Bottom=\"0.5\" x:Left=\"0.5\" x:Right=\"0.5\" x:Top=\"0.5\"/>\n"
            . "   </PageSetup>\n"
            . "   <FitToPage/>\n"
            . "   <Print><FitWidth>1</FitWidth><FitHeight>1</FitHeight><ValidPrinterInfo/></Print>\n"
            . "  </WorksheetOptions>\n"
            . " </Worksheet>\n";
    }

    private static function balanceSmlStyleName(float $val, string $sfx): string
    {
        if ($val > 0.004) {
            return "sBalRed{$sfx}";
        }
        if ($val < -0.004) {
            return "sBalGreen{$sfx}";
        }
        return "sBalZero{$sfx}";
    }

    /**
     * Generates a clean, rectangular UTF-8 BOM CSV with plain decimal numbers
     * and formula-injection sanitization.
     */
    public static function buildCsv(array $rows, array $totals): string
    {
        $layout = self::computeLayout($rows, $totals);
        $cols = $layout['columns'];

        $fp = fopen('php://temp', 'r+');
        fwrite($fp, "\xEF\xBB\xBF");

        $headers = array_map(static fn(array $c): string => $c['label'], $cols);
        fputcsv($fp, mdash_sanitize_csv_row($headers));

        foreach ($rows as $r) {
            $line = [];
            foreach ($cols as $c) {
                $k = $c['key'];
                if (in_array($c['type'], $layout['money_types'], true)) {
                    $line[] = number_format((float)($r[$k] ?? 0), 2, '.', '');
                } else {
                    $line[] = (string)($r[$k] ?? '');
                }
            }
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
            . '<numFmts count="3">'
            . '<numFmt numFmtId="164" formatCode="&quot;$&quot;#,##0.00;-&quot;$&quot;#,##0.00;&quot;$&quot;0.00"/>'
            . '<numFmt numFmtId="165" formatCode="#,##0"/>'
            . '<numFmt numFmtId="166" formatCode="&quot;$&quot;#,##0.00;-&quot;$&quot;#,##0.00;&quot;-&quot;"/>'
            . '</numFmts>'
            . '<fonts count="14">'
            // 0: regular slate
            . '<font><sz val="10.5"/><color rgb="FF0F172A"/><name val="Calibri"/></font>'
            // 1: banner bold white
            . '<font><b/><sz val="14"/><color rgb="FFFFFFFF"/><name val="Calibri"/></font>'
            // 2: subtitle slate
            . '<font><sz val="9.5"/><color rgb="FF334155"/><name val="Calibri"/></font>'
            // 3: table header bold white
            . '<font><b/><sz val="10.5"/><color rgb="FFFFFFFF"/><name val="Calibri"/></font>'
            // 4: bold dark
            . '<font><b/><sz val="10"/><color rgb="FF0F172A"/><name val="Calibri"/></font>'
            // 5: bold indigo accent
            . '<font><b/><sz val="9.5"/><color rgb="FF3730A3"/><name val="Calibri"/></font>'
            // 6: soft slate
            . '<font><sz val="10"/><color rgb="FF475569"/><name val="Calibri"/></font>'
            // 7: bold emerald
            . '<font><b/><sz val="10"/><color rgb="FF047857"/><name val="Calibri"/></font>'
            // 8: bold crimson
            . '<font><b/><sz val="10"/><color rgb="FFBE123C"/><name val="Calibri"/></font>'
            // 9: regular emerald
            . '<font><sz val="10.5"/><color rgb="FF047857"/><name val="Calibri"/></font>'
            // 10: regular crimson
            . '<font><sz val="10.5"/><color rgb="FFBE123C"/><name val="Calibri"/></font>'
            // 11: muted slate
            . '<font><sz val="10"/><color rgb="FF64748B"/><name val="Calibri"/></font>'
            // 12: summary subtotal bold
            . '<font><b/><sz val="10.5"/><color rgb="FF1E293B"/><name val="Calibri"/></font>'
            // 13: section header indigo
            . '<font><b/><sz val="10.5"/><color rgb="FF3730A3"/><name val="Calibri"/></font>'
            . '</fonts>'
            . '<fills count="10">'
            . '<fill><patternFill patternType="none"/></fill>'
            . '<fill><patternFill patternType="gray125"/></fill>'
            . '<fill><patternFill patternType="solid"><fgColor rgb="FF0F172A"/></patternFill></fill>'
            . '<fill><patternFill patternType="solid"><fgColor rgb="FFEEF2FF"/></patternFill></fill>'
            . '<fill><patternFill patternType="solid"><fgColor rgb="FF1E293B"/></patternFill></fill>'
            . '<fill><patternFill patternType="solid"><fgColor rgb="FFFFFFFF"/></patternFill></fill>'
            . '<fill><patternFill patternType="solid"><fgColor rgb="FFF8FAFC"/></patternFill></fill>'
            . '<fill><patternFill patternType="solid"><fgColor rgb="FFF1F5F9"/></patternFill></fill>'
            . '<fill><patternFill patternType="solid"><fgColor rgb="FFECFDF5"/></patternFill></fill>'
            . '<fill><patternFill patternType="solid"><fgColor rgb="FFFFF1F2"/></patternFill></fill>'
            . '</fills>'
            . '<borders count="6">'
            . '<border><left/><right/><top/><bottom/><diagonal/></border>'
            . '<border><left/><right/><top/><bottom style="medium"><color rgb="FF4F46E5"/></bottom><diagonal/></border>'
            . '<border><left style="thin"><color rgb="FF334155"/></left><right style="thin"><color rgb="FF334155"/></right><top style="thin"><color rgb="FF334155"/></top><bottom style="medium"><color rgb="FF4F46E5"/></bottom><diagonal/></border>'
            . '<border><left style="thin"><color rgb="FFCBD5E1"/></left><right style="thin"><color rgb="FFCBD5E1"/></right><top style="thin"><color rgb="FFCBD5E1"/></top><bottom style="thin"><color rgb="FFCBD5E1"/></bottom><diagonal/></border>'
            . '<border><left style="thin"><color rgb="FFCBD5E1"/></left><right style="thin"><color rgb="FFCBD5E1"/></right><top style="medium"><color rgb="FF1E293B"/></top><bottom style="double"><color rgb="FF1E293B"/></bottom><diagonal/></border>'
            . '<border><left style="thin"><color rgb="FFCBD5E1"/></left><right style="thin"><color rgb="FFCBD5E1"/></right><top style="thin"><color rgb="FF94A3B8"/></top><bottom style="thin"><color rgb="FF94A3B8"/></bottom><diagonal/></border>'
            . '</borders>'
            . '<cellStyleXfs count="1"><xf numFmtId="0" fontId="0" fillId="0" borderId="0"/></cellStyleXfs>'
            . '<cellXfs count="51">'
            // 0: default
            . '<xf numFmtId="0" fontId="0" fillId="0" borderId="0" xfId="0"/>'
            // 1: title banner
            . '<xf numFmtId="0" fontId="1" fillId="2" borderId="0" xfId="0" applyFont="1" applyFill="1" applyAlignment="1"><alignment horizontal="left" vertical="center" indent="1"/></xf>'
            // 2: subtitle bar
            . '<xf numFmtId="0" fontId="2" fillId="3" borderId="1" xfId="0" applyFont="1" applyFill="1" applyBorder="1" applyAlignment="1"><alignment horizontal="left" vertical="center" indent="1" wrapText="1"/></xf>'
            // 3: table header left
            . '<xf numFmtId="0" fontId="3" fillId="4" borderId="2" xfId="0" applyFont="1" applyFill="1" applyBorder="1" applyAlignment="1"><alignment horizontal="left" vertical="center" wrapText="1"/></xf>'
            // 4: table header right
            . '<xf numFmtId="0" fontId="3" fillId="4" borderId="2" xfId="0" applyFont="1" applyFill="1" applyBorder="1" applyAlignment="1"><alignment horizontal="right" vertical="center" wrapText="1"/></xf>'
            // 5: table header center
            . '<xf numFmtId="0" fontId="3" fillId="4" borderId="2" xfId="0" applyFont="1" applyFill="1" applyBorder="1" applyAlignment="1"><alignment horizontal="center" vertical="center" wrapText="1"/></xf>'
            // 6,7: bold left even/odd (Pharmacy / Labels)
            . '<xf numFmtId="0" fontId="4" fillId="5" borderId="3" xfId="0" applyFont="1" applyFill="1" applyBorder="1" applyAlignment="1"><alignment horizontal="left" vertical="center" wrapText="1"/></xf>'
            . '<xf numFmtId="0" fontId="4" fillId="6" borderId="3" xfId="0" applyFont="1" applyFill="1" applyBorder="1" applyAlignment="1"><alignment horizontal="left" vertical="center" wrapText="1"/></xf>'
            // 8,9: accent indigo left even/odd (Terms)
            . '<xf numFmtId="0" fontId="5" fillId="5" borderId="3" xfId="0" applyFont="1" applyFill="1" applyBorder="1" applyAlignment="1"><alignment horizontal="left" vertical="center" wrapText="1"/></xf>'
            . '<xf numFmtId="0" fontId="5" fillId="6" borderId="3" xfId="0" applyFont="1" applyFill="1" applyBorder="1" applyAlignment="1"><alignment horizontal="left" vertical="center" wrapText="1"/></xf>'
            // 10,11: bucket currency (dash for 0) even/odd
            . '<xf numFmtId="166" fontId="0" fillId="5" borderId="3" xfId="0" applyNumberFormat="1" applyFont="1" applyFill="1" applyBorder="1" applyAlignment="1"><alignment horizontal="right" vertical="center"/></xf>'
            . '<xf numFmtId="166" fontId="0" fillId="6" borderId="3" xfId="0" applyNumberFormat="1" applyFont="1" applyFill="1" applyBorder="1" applyAlignment="1"><alignment horizontal="right" vertical="center"/></xf>'
            // 12,13: 90+ overdue crimson currency even/odd
            . '<xf numFmtId="166" fontId="10" fillId="5" borderId="3" xfId="0" applyNumberFormat="1" applyFont="1" applyFill="1" applyBorder="1" applyAlignment="1"><alignment horizontal="right" vertical="center"/></xf>'
            . '<xf numFmtId="166" fontId="10" fillId="6" borderId="3" xfId="0" applyNumberFormat="1" applyFont="1" applyFill="1" applyBorder="1" applyAlignment="1"><alignment horizontal="right" vertical="center"/></xf>'
            // 14,15: standard money ($0.00 for 0) even/odd
            . '<xf numFmtId="164" fontId="0" fillId="5" borderId="3" xfId="0" applyNumberFormat="1" applyFont="1" applyFill="1" applyBorder="1" applyAlignment="1"><alignment horizontal="right" vertical="center"/></xf>'
            . '<xf numFmtId="164" fontId="0" fillId="6" borderId="3" xfId="0" applyNumberFormat="1" applyFont="1" applyFill="1" applyBorder="1" applyAlignment="1"><alignment horizontal="right" vertical="center"/></xf>'
            // 16,17: collected green money even/odd
            . '<xf numFmtId="164" fontId="9" fillId="5" borderId="3" xfId="0" applyNumberFormat="1" applyFont="1" applyFill="1" applyBorder="1" applyAlignment="1"><alignment horizontal="right" vertical="center"/></xf>'
            . '<xf numFmtId="164" fontId="9" fillId="6" borderId="3" xfId="0" applyNumberFormat="1" applyFont="1" applyFill="1" applyBorder="1" applyAlignment="1"><alignment horizontal="right" vertical="center"/></xf>'
            // 18,19: balance > 0 bold crimson even/odd
            . '<xf numFmtId="164" fontId="8" fillId="5" borderId="3" xfId="0" applyNumberFormat="1" applyFont="1" applyFill="1" applyBorder="1" applyAlignment="1"><alignment horizontal="right" vertical="center"/></xf>'
            . '<xf numFmtId="164" fontId="8" fillId="6" borderId="3" xfId="0" applyNumberFormat="1" applyFont="1" applyFill="1" applyBorder="1" applyAlignment="1"><alignment horizontal="right" vertical="center"/></xf>'
            // 20,21: balance < 0 bold emerald even/odd
            . '<xf numFmtId="164" fontId="7" fillId="5" borderId="3" xfId="0" applyNumberFormat="1" applyFont="1" applyFill="1" applyBorder="1" applyAlignment="1"><alignment horizontal="right" vertical="center"/></xf>'
            . '<xf numFmtId="164" fontId="7" fillId="6" borderId="3" xfId="0" applyNumberFormat="1" applyFont="1" applyFill="1" applyBorder="1" applyAlignment="1"><alignment horizontal="right" vertical="center"/></xf>'
            // 22,23: balance == 0 bold dark even/odd
            . '<xf numFmtId="164" fontId="4" fillId="5" borderId="3" xfId="0" applyNumberFormat="1" applyFont="1" applyFill="1" applyBorder="1" applyAlignment="1"><alignment horizontal="right" vertical="center"/></xf>'
            . '<xf numFmtId="164" fontId="4" fillId="6" borderId="3" xfId="0" applyNumberFormat="1" applyFont="1" applyFill="1" applyBorder="1" applyAlignment="1"><alignment horizontal="right" vertical="center"/></xf>'
            // 24,25: status PAID even/odd
            . '<xf numFmtId="0" fontId="7" fillId="5" borderId="3" xfId="0" applyFont="1" applyFill="1" applyBorder="1" applyAlignment="1"><alignment horizontal="center" vertical="center"/></xf>'
            . '<xf numFmtId="0" fontId="7" fillId="6" borderId="3" xfId="0" applyFont="1" applyFill="1" applyBorder="1" applyAlignment="1"><alignment horizontal="center" vertical="center"/></xf>'
            // 26,27: status PAST DUE even/odd
            . '<xf numFmtId="0" fontId="8" fillId="5" borderId="3" xfId="0" applyFont="1" applyFill="1" applyBorder="1" applyAlignment="1"><alignment horizontal="center" vertical="center"/></xf>'
            . '<xf numFmtId="0" fontId="8" fillId="6" borderId="3" xfId="0" applyFont="1" applyFill="1" applyBorder="1" applyAlignment="1"><alignment horizontal="center" vertical="center"/></xf>'
            // 28,29: status OPEN even/odd
            . '<xf numFmtId="0" fontId="5" fillId="5" borderId="3" xfId="0" applyFont="1" applyFill="1" applyBorder="1" applyAlignment="1"><alignment horizontal="center" vertical="center"/></xf>'
            . '<xf numFmtId="0" fontId="5" fillId="6" borderId="3" xfId="0" applyFont="1" applyFill="1" applyBorder="1" applyAlignment="1"><alignment horizontal="center" vertical="center"/></xf>'
            // 30,31: status CREDIT even/odd
            . '<xf numFmtId="0" fontId="7" fillId="5" borderId="3" xfId="0" applyFont="1" applyFill="1" applyBorder="1" applyAlignment="1"><alignment horizontal="center" vertical="center"/></xf>'
            . '<xf numFmtId="0" fontId="7" fillId="6" borderId="3" xfId="0" applyFont="1" applyFill="1" applyBorder="1" applyAlignment="1"><alignment horizontal="center" vertical="center"/></xf>'
            // 32,33: status N/A even/odd
            . '<xf numFmtId="0" fontId="11" fillId="5" borderId="3" xfId="0" applyFont="1" applyFill="1" applyBorder="1" applyAlignment="1"><alignment horizontal="center" vertical="center"/></xf>'
            . '<xf numFmtId="0" fontId="11" fillId="6" borderId="3" xfId="0" applyFont="1" applyFill="1" applyBorder="1" applyAlignment="1"><alignment horizontal="center" vertical="center"/></xf>'
            // 34,35: soft left wrapped even/odd
            . '<xf numFmtId="0" fontId="6" fillId="5" borderId="3" xfId="0" applyFont="1" applyFill="1" applyBorder="1" applyAlignment="1"><alignment horizontal="left" vertical="center" wrapText="1"/></xf>'
            . '<xf numFmtId="0" fontId="6" fillId="6" borderId="3" xfId="0" applyFont="1" applyFill="1" applyBorder="1" applyAlignment="1"><alignment horizontal="left" vertical="center" wrapText="1"/></xf>'
            // 36,37: totals left text & totals money
            . '<xf numFmtId="0" fontId="4" fillId="7" borderId="4" xfId="0" applyFont="1" applyFill="1" applyBorder="1" applyAlignment="1"><alignment horizontal="left" vertical="center"/></xf>'
            . '<xf numFmtId="164" fontId="4" fillId="7" borderId="4" xfId="0" applyNumberFormat="1" applyFont="1" applyFill="1" applyBorder="1" applyAlignment="1"><alignment horizontal="right" vertical="center"/></xf>'
            // 38: empty notice row
            . '<xf numFmtId="0" fontId="6" fillId="6" borderId="3" xfId="0" applyFont="1" applyFill="1" applyBorder="1" applyAlignment="1"><alignment horizontal="center" vertical="center"/></xf>'
            // 39,40,41: Summary Subtotal row (Total AR)
            . '<xf numFmtId="0" fontId="12" fillId="3" borderId="5" xfId="0" applyFont="1" applyFill="1" applyBorder="1" applyAlignment="1"><alignment horizontal="left" vertical="center"/></xf>'
            . '<xf numFmtId="164" fontId="12" fillId="3" borderId="5" xfId="0" applyNumberFormat="1" applyFont="1" applyFill="1" applyBorder="1" applyAlignment="1"><alignment horizontal="right" vertical="center"/></xf>'
            . '<xf numFmtId="10" fontId="12" fillId="3" borderId="5" xfId="0" applyNumberFormat="1" applyFont="1" applyFill="1" applyBorder="1" applyAlignment="1"><alignment horizontal="right" vertical="center"/></xf>'
            // 42,43,44: Summary Collections row
            . '<xf numFmtId="0" fontId="7" fillId="8" borderId="3" xfId="0" applyFont="1" applyFill="1" applyBorder="1" applyAlignment="1"><alignment horizontal="left" vertical="center"/></xf>'
            . '<xf numFmtId="164" fontId="7" fillId="8" borderId="3" xfId="0" applyNumberFormat="1" applyFont="1" applyFill="1" applyBorder="1" applyAlignment="1"><alignment horizontal="right" vertical="center"/></xf>'
            . '<xf numFmtId="10" fontId="7" fillId="8" borderId="3" xfId="0" applyNumberFormat="1" applyFont="1" applyFill="1" applyBorder="1" applyAlignment="1"><alignment horizontal="right" vertical="center"/></xf>'
            // 45,46,47: Summary AR Balance row
            . '<xf numFmtId="0" fontId="8" fillId="9" borderId="4" xfId="0" applyFont="1" applyFill="1" applyBorder="1" applyAlignment="1"><alignment horizontal="left" vertical="center"/></xf>'
            . '<xf numFmtId="164" fontId="8" fillId="9" borderId="4" xfId="0" applyNumberFormat="1" applyFont="1" applyFill="1" applyBorder="1" applyAlignment="1"><alignment horizontal="right" vertical="center"/></xf>'
            . '<xf numFmtId="10" fontId="8" fillId="9" borderId="4" xfId="0" applyNumberFormat="1" applyFont="1" applyFill="1" applyBorder="1" applyAlignment="1"><alignment horizontal="right" vertical="center"/></xf>'
            // 48,49: Summary Pct even/odd
            . '<xf numFmtId="10" fontId="6" fillId="5" borderId="3" xfId="0" applyNumberFormat="1" applyFont="1" applyFill="1" applyBorder="1" applyAlignment="1"><alignment horizontal="right" vertical="center"/></xf>'
            . '<xf numFmtId="10" fontId="6" fillId="6" borderId="3" xfId="0" applyNumberFormat="1" applyFont="1" applyFill="1" applyBorder="1" applyAlignment="1"><alignment horizontal="right" vertical="center"/></xf>'
            // 50: Summary Section Header (Report Details)
            . '<xf numFmtId="0" fontId="13" fillId="3" borderId="1" xfId="0" applyFont="1" applyFill="1" applyBorder="1" applyAlignment="1"><alignment horizontal="left" vertical="center" indent="1"/></xf>'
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
        $subTotBorders = '<Borders>'
            . '<Border ss:Position="Top" ss:LineStyle="Continuous" ss:Weight="1" ss:Color="#94A3B8"/>'
            . '<Border ss:Position="Bottom" ss:LineStyle="Continuous" ss:Weight="1" ss:Color="#94A3B8"/>'
            . '<Border ss:Position="Left" ss:LineStyle="Continuous" ss:Weight="1" ss:Color="#CBD5E1"/>'
            . '<Border ss:Position="Right" ss:LineStyle="Continuous" ss:Weight="1" ss:Color="#CBD5E1"/>'
            . '</Borders>';
        $hdrBorders = '<Borders>'
            . '<Border ss:Position="Bottom" ss:LineStyle="Continuous" ss:Weight="2" ss:Color="#4F46E5"/>'
            . '<Border ss:Position="Left" ss:LineStyle="Continuous" ss:Weight="1" ss:Color="#334155"/>'
            . '<Border ss:Position="Right" ss:LineStyle="Continuous" ss:Weight="1" ss:Color="#334155"/>'
            . '<Border ss:Position="Top" ss:LineStyle="Continuous" ss:Weight="1" ss:Color="#334155"/>'
            . '</Borders>';

        $moneyFmt = '&quot;$&quot;#,##0.00;-&quot;$&quot;#,##0.00;&quot;$&quot;0.00';
        $bucketFmt = '&quot;$&quot;#,##0.00;-&quot;$&quot;#,##0.00;&quot;-&quot;';

        return " <Styles>\n"
            . "  <Style ss:ID=\"Default\" ss:Name=\"Normal\"><Alignment ss:Vertical=\"Center\"/><Font ss:FontName=\"Calibri\" ss:Size=\"10.5\" ss:Color=\"#0F172A\"/></Style>\n"
            . "  <Style ss:ID=\"sBanner\"><Alignment ss:Horizontal=\"Left\" ss:Vertical=\"Center\" ss:Indent=\"1\"/><Font ss:FontName=\"Calibri\" ss:Size=\"14\" ss:Bold=\"1\" ss:Color=\"#FFFFFF\"/><Interior ss:Color=\"#0F172A\" ss:Pattern=\"Solid\"/></Style>\n"
            . "  <Style ss:ID=\"sSubtitle\"><Alignment ss:Horizontal=\"Left\" ss:Vertical=\"Center\" ss:Indent=\"1\" ss:WrapText=\"1\"/><Borders><Border ss:Position=\"Bottom\" ss:LineStyle=\"Continuous\" ss:Weight=\"2\" ss:Color=\"#4F46E5\"/></Borders><Font ss:FontName=\"Calibri\" ss:Size=\"9.5\" ss:Color=\"#334155\"/><Interior ss:Color=\"#EEF2FF\" ss:Pattern=\"Solid\"/></Style>\n"
            . "  <Style ss:ID=\"sSecHdr\"><Alignment ss:Horizontal=\"Left\" ss:Vertical=\"Center\" ss:Indent=\"1\"/><Borders><Border ss:Position=\"Bottom\" ss:LineStyle=\"Continuous\" ss:Weight=\"2\" ss:Color=\"#4F46E5\"/></Borders><Font ss:FontName=\"Calibri\" ss:Size=\"10.5\" ss:Bold=\"1\" ss:Color=\"#3730A3\"/><Interior ss:Color=\"#EEF2FF\" ss:Pattern=\"Solid\"/></Style>\n"
            . "  <Style ss:ID=\"sHdrLeft\"><Alignment ss:Horizontal=\"Left\" ss:Vertical=\"Center\" ss:WrapText=\"1\"/>{$hdrBorders}<Font ss:FontName=\"Calibri\" ss:Size=\"10.5\" ss:Bold=\"1\" ss:Color=\"#FFFFFF\"/><Interior ss:Color=\"#1E293B\" ss:Pattern=\"Solid\"/></Style>\n"
            . "  <Style ss:ID=\"sHdrRight\"><Alignment ss:Horizontal=\"Right\" ss:Vertical=\"Center\" ss:WrapText=\"1\"/>{$hdrBorders}<Font ss:FontName=\"Calibri\" ss:Size=\"10.5\" ss:Bold=\"1\" ss:Color=\"#FFFFFF\"/><Interior ss:Color=\"#1E293B\" ss:Pattern=\"Solid\"/></Style>\n"
            . "  <Style ss:ID=\"sHdrCenter\"><Alignment ss:Horizontal=\"Center\" ss:Vertical=\"Center\" ss:WrapText=\"1\"/>{$hdrBorders}<Font ss:FontName=\"Calibri\" ss:Size=\"10.5\" ss:Bold=\"1\" ss:Color=\"#FFFFFF\"/><Interior ss:Color=\"#1E293B\" ss:Pattern=\"Solid\"/></Style>\n"
            . "  <Style ss:ID=\"sBoldEven\"><Alignment ss:Horizontal=\"Left\" ss:Vertical=\"Center\" ss:WrapText=\"1\"/>{$grid}<Font ss:FontName=\"Calibri\" ss:Size=\"10\" ss:Bold=\"1\" ss:Color=\"#0F172A\"/><Interior ss:Color=\"#FFFFFF\" ss:Pattern=\"Solid\"/></Style>\n"
            . "  <Style ss:ID=\"sBoldOdd\"><Alignment ss:Horizontal=\"Left\" ss:Vertical=\"Center\" ss:WrapText=\"1\"/>{$grid}<Font ss:FontName=\"Calibri\" ss:Size=\"10\" ss:Bold=\"1\" ss:Color=\"#0F172A\"/><Interior ss:Color=\"#F8FAFC\" ss:Pattern=\"Solid\"/></Style>\n"
            . "  <Style ss:ID=\"sAccentEven\"><Alignment ss:Horizontal=\"Left\" ss:Vertical=\"Center\" ss:WrapText=\"1\"/>{$grid}<Font ss:FontName=\"Calibri\" ss:Size=\"9.5\" ss:Bold=\"1\" ss:Color=\"#3730A3\"/><Interior ss:Color=\"#FFFFFF\" ss:Pattern=\"Solid\"/></Style>\n"
            . "  <Style ss:ID=\"sAccentOdd\"><Alignment ss:Horizontal=\"Left\" ss:Vertical=\"Center\" ss:WrapText=\"1\"/>{$grid}<Font ss:FontName=\"Calibri\" ss:Size=\"9.5\" ss:Bold=\"1\" ss:Color=\"#3730A3\"/><Interior ss:Color=\"#F8FAFC\" ss:Pattern=\"Solid\"/></Style>\n"
            . "  <Style ss:ID=\"sSoftEven\"><Alignment ss:Horizontal=\"Left\" ss:Vertical=\"Center\" ss:WrapText=\"1\"/>{$grid}<Font ss:FontName=\"Calibri\" ss:Size=\"10\" ss:Color=\"#475569\"/><Interior ss:Color=\"#FFFFFF\" ss:Pattern=\"Solid\"/></Style>\n"
            . "  <Style ss:ID=\"sSoftOdd\"><Alignment ss:Horizontal=\"Left\" ss:Vertical=\"Center\" ss:WrapText=\"1\"/>{$grid}<Font ss:FontName=\"Calibri\" ss:Size=\"10\" ss:Color=\"#475569\"/><Interior ss:Color=\"#F8FAFC\" ss:Pattern=\"Solid\"/></Style>\n"
            . "  <Style ss:ID=\"sBucketEven\"><Alignment ss:Horizontal=\"Right\" ss:Vertical=\"Center\"/>{$grid}<Font ss:FontName=\"Calibri\" ss:Size=\"10.5\" ss:Color=\"#0F172A\"/><Interior ss:Color=\"#FFFFFF\" ss:Pattern=\"Solid\"/><NumberFormat ss:Format=\"{$bucketFmt}\"/></Style>\n"
            . "  <Style ss:ID=\"sBucketOdd\"><Alignment ss:Horizontal=\"Right\" ss:Vertical=\"Center\"/>{$grid}<Font ss:FontName=\"Calibri\" ss:Size=\"10.5\" ss:Color=\"#0F172A\"/><Interior ss:Color=\"#F8FAFC\" ss:Pattern=\"Solid\"/><NumberFormat ss:Format=\"{$bucketFmt}\"/></Style>\n"
            . "  <Style ss:ID=\"sBucketOverEven\"><Alignment ss:Horizontal=\"Right\" ss:Vertical=\"Center\"/>{$grid}<Font ss:FontName=\"Calibri\" ss:Size=\"10.5\" ss:Color=\"#BE123C\"/><Interior ss:Color=\"#FFFFFF\" ss:Pattern=\"Solid\"/><NumberFormat ss:Format=\"{$bucketFmt}\"/></Style>\n"
            . "  <Style ss:ID=\"sBucketOverOdd\"><Alignment ss:Horizontal=\"Right\" ss:Vertical=\"Center\"/>{$grid}<Font ss:FontName=\"Calibri\" ss:Size=\"10.5\" ss:Color=\"#BE123C\"/><Interior ss:Color=\"#F8FAFC\" ss:Pattern=\"Solid\"/><NumberFormat ss:Format=\"{$bucketFmt}\"/></Style>\n"
            . "  <Style ss:ID=\"sMoneyEven\"><Alignment ss:Horizontal=\"Right\" ss:Vertical=\"Center\"/>{$grid}<Font ss:FontName=\"Calibri\" ss:Size=\"10.5\" ss:Color=\"#0F172A\"/><Interior ss:Color=\"#FFFFFF\" ss:Pattern=\"Solid\"/><NumberFormat ss:Format=\"{$moneyFmt}\"/></Style>\n"
            . "  <Style ss:ID=\"sMoneyOdd\"><Alignment ss:Horizontal=\"Right\" ss:Vertical=\"Center\"/>{$grid}<Font ss:FontName=\"Calibri\" ss:Size=\"10.5\" ss:Color=\"#0F172A\"/><Interior ss:Color=\"#F8FAFC\" ss:Pattern=\"Solid\"/><NumberFormat ss:Format=\"{$moneyFmt}\"/></Style>\n"
            . "  <Style ss:ID=\"sMoneyGreenEven\"><Alignment ss:Horizontal=\"Right\" ss:Vertical=\"Center\"/>{$grid}<Font ss:FontName=\"Calibri\" ss:Size=\"10.5\" ss:Color=\"#047857\"/><Interior ss:Color=\"#FFFFFF\" ss:Pattern=\"Solid\"/><NumberFormat ss:Format=\"{$moneyFmt}\"/></Style>\n"
            . "  <Style ss:ID=\"sMoneyGreenOdd\"><Alignment ss:Horizontal=\"Right\" ss:Vertical=\"Center\"/>{$grid}<Font ss:FontName=\"Calibri\" ss:Size=\"10.5\" ss:Color=\"#047857\"/><Interior ss:Color=\"#F8FAFC\" ss:Pattern=\"Solid\"/><NumberFormat ss:Format=\"{$moneyFmt}\"/></Style>\n"
            . "  <Style ss:ID=\"sBalRedEven\"><Alignment ss:Horizontal=\"Right\" ss:Vertical=\"Center\"/>{$grid}<Font ss:FontName=\"Calibri\" ss:Size=\"10\" ss:Bold=\"1\" ss:Color=\"#BE123C\"/><Interior ss:Color=\"#FFFFFF\" ss:Pattern=\"Solid\"/><NumberFormat ss:Format=\"{$moneyFmt}\"/></Style>\n"
            . "  <Style ss:ID=\"sBalRedOdd\"><Alignment ss:Horizontal=\"Right\" ss:Vertical=\"Center\"/>{$grid}<Font ss:FontName=\"Calibri\" ss:Size=\"10\" ss:Bold=\"1\" ss:Color=\"#BE123C\"/><Interior ss:Color=\"#F8FAFC\" ss:Pattern=\"Solid\"/><NumberFormat ss:Format=\"{$moneyFmt}\"/></Style>\n"
            . "  <Style ss:ID=\"sBalGreenEven\"><Alignment ss:Horizontal=\"Right\" ss:Vertical=\"Center\"/>{$grid}<Font ss:FontName=\"Calibri\" ss:Size=\"10\" ss:Bold=\"1\" ss:Color=\"#047857\"/><Interior ss:Color=\"#FFFFFF\" ss:Pattern=\"Solid\"/><NumberFormat ss:Format=\"{$moneyFmt}\"/></Style>\n"
            . "  <Style ss:ID=\"sBalGreenOdd\"><Alignment ss:Horizontal=\"Right\" ss:Vertical=\"Center\"/>{$grid}<Font ss:FontName=\"Calibri\" ss:Size=\"10\" ss:Bold=\"1\" ss:Color=\"#047857\"/><Interior ss:Color=\"#F8FAFC\" ss:Pattern=\"Solid\"/><NumberFormat ss:Format=\"{$moneyFmt}\"/></Style>\n"
            . "  <Style ss:ID=\"sBalZeroEven\"><Alignment ss:Horizontal=\"Right\" ss:Vertical=\"Center\"/>{$grid}<Font ss:FontName=\"Calibri\" ss:Size=\"10\" ss:Bold=\"1\" ss:Color=\"#0F172A\"/><Interior ss:Color=\"#FFFFFF\" ss:Pattern=\"Solid\"/><NumberFormat ss:Format=\"{$moneyFmt}\"/></Style>\n"
            . "  <Style ss:ID=\"sBalZeroOdd\"><Alignment ss:Horizontal=\"Right\" ss:Vertical=\"Center\"/>{$grid}<Font ss:FontName=\"Calibri\" ss:Size=\"10\" ss:Bold=\"1\" ss:Color=\"#0F172A\"/><Interior ss:Color=\"#F8FAFC\" ss:Pattern=\"Solid\"/><NumberFormat ss:Format=\"{$moneyFmt}\"/></Style>\n"
            . "  <Style ss:ID=\"sStPaidEven\"><Alignment ss:Horizontal=\"Center\" ss:Vertical=\"Center\"/>{$grid}<Font ss:FontName=\"Calibri\" ss:Size=\"10\" ss:Bold=\"1\" ss:Color=\"#047857\"/><Interior ss:Color=\"#FFFFFF\" ss:Pattern=\"Solid\"/></Style>\n"
            . "  <Style ss:ID=\"sStPaidOdd\"><Alignment ss:Horizontal=\"Center\" ss:Vertical=\"Center\"/>{$grid}<Font ss:FontName=\"Calibri\" ss:Size=\"10\" ss:Bold=\"1\" ss:Color=\"#047857\"/><Interior ss:Color=\"#F8FAFC\" ss:Pattern=\"Solid\"/></Style>\n"
            . "  <Style ss:ID=\"sStPastEven\"><Alignment ss:Horizontal=\"Center\" ss:Vertical=\"Center\"/>{$grid}<Font ss:FontName=\"Calibri\" ss:Size=\"10\" ss:Bold=\"1\" ss:Color=\"#BE123C\"/><Interior ss:Color=\"#FFFFFF\" ss:Pattern=\"Solid\"/></Style>\n"
            . "  <Style ss:ID=\"sStPastOdd\"><Alignment ss:Horizontal=\"Center\" ss:Vertical=\"Center\"/>{$grid}<Font ss:FontName=\"Calibri\" ss:Size=\"10\" ss:Bold=\"1\" ss:Color=\"#BE123C\"/><Interior ss:Color=\"#F8FAFC\" ss:Pattern=\"Solid\"/></Style>\n"
            . "  <Style ss:ID=\"sStOpenEven\"><Alignment ss:Horizontal=\"Center\" ss:Vertical=\"Center\"/>{$grid}<Font ss:FontName=\"Calibri\" ss:Size=\"9.5\" ss:Bold=\"1\" ss:Color=\"#3730A3\"/><Interior ss:Color=\"#FFFFFF\" ss:Pattern=\"Solid\"/></Style>\n"
            . "  <Style ss:ID=\"sStOpenOdd\"><Alignment ss:Horizontal=\"Center\" ss:Vertical=\"Center\"/>{$grid}<Font ss:FontName=\"Calibri\" ss:Size=\"9.5\" ss:Bold=\"1\" ss:Color=\"#3730A3\"/><Interior ss:Color=\"#F8FAFC\" ss:Pattern=\"Solid\"/></Style>\n"
            . "  <Style ss:ID=\"sStCreditEven\"><Alignment ss:Horizontal=\"Center\" ss:Vertical=\"Center\"/>{$grid}<Font ss:FontName=\"Calibri\" ss:Size=\"10\" ss:Bold=\"1\" ss:Color=\"#047857\"/><Interior ss:Color=\"#FFFFFF\" ss:Pattern=\"Solid\"/></Style>\n"
            . "  <Style ss:ID=\"sStCreditOdd\"><Alignment ss:Horizontal=\"Center\" ss:Vertical=\"Center\"/>{$grid}<Font ss:FontName=\"Calibri\" ss:Size=\"10\" ss:Bold=\"1\" ss:Color=\"#047857\"/><Interior ss:Color=\"#F8FAFC\" ss:Pattern=\"Solid\"/></Style>\n"
            . "  <Style ss:ID=\"sStNaEven\"><Alignment ss:Horizontal=\"Center\" ss:Vertical=\"Center\"/>{$grid}<Font ss:FontName=\"Calibri\" ss:Size=\"10\" ss:Color=\"#64748B\"/><Interior ss:Color=\"#FFFFFF\" ss:Pattern=\"Solid\"/></Style>\n"
            . "  <Style ss:ID=\"sStNaOdd\"><Alignment ss:Horizontal=\"Center\" ss:Vertical=\"Center\"/>{$grid}<Font ss:FontName=\"Calibri\" ss:Size=\"10\" ss:Color=\"#64748B\"/><Interior ss:Color=\"#F8FAFC\" ss:Pattern=\"Solid\"/></Style>\n"
            . "  <Style ss:ID=\"sTotLeft\"><Alignment ss:Horizontal=\"Left\" ss:Vertical=\"Center\"/>{$totBorders}<Font ss:FontName=\"Calibri\" ss:Size=\"10\" ss:Bold=\"1\" ss:Color=\"#0F172A\"/><Interior ss:Color=\"#F1F5F9\" ss:Pattern=\"Solid\"/></Style>\n"
            . "  <Style ss:ID=\"sTotMoney\"><Alignment ss:Horizontal=\"Right\" ss:Vertical=\"Center\"/>{$totBorders}<Font ss:FontName=\"Calibri\" ss:Size=\"10\" ss:Bold=\"1\" ss:Color=\"#0F172A\"/><Interior ss:Color=\"#F1F5F9\" ss:Pattern=\"Solid\"/><NumberFormat ss:Format=\"{$moneyFmt}\"/></Style>\n"
            . "  <Style ss:ID=\"sSubTotLeft\"><Alignment ss:Horizontal=\"Left\" ss:Vertical=\"Center\"/>{$subTotBorders}<Font ss:FontName=\"Calibri\" ss:Size=\"10.5\" ss:Bold=\"1\" ss:Color=\"#1E293B\"/><Interior ss:Color=\"#EEF2FF\" ss:Pattern=\"Solid\"/></Style>\n"
            . "  <Style ss:ID=\"sSubTotMoney\"><Alignment ss:Horizontal=\"Right\" ss:Vertical=\"Center\"/>{$subTotBorders}<Font ss:FontName=\"Calibri\" ss:Size=\"10.5\" ss:Bold=\"1\" ss:Color=\"#1E293B\"/><Interior ss:Color=\"#EEF2FF\" ss:Pattern=\"Solid\"/><NumberFormat ss:Format=\"{$moneyFmt}\"/></Style>\n"
            . "  <Style ss:ID=\"sSubTotPct\"><Alignment ss:Horizontal=\"Right\" ss:Vertical=\"Center\"/>{$subTotBorders}<Font ss:FontName=\"Calibri\" ss:Size=\"10.5\" ss:Bold=\"1\" ss:Color=\"#1E293B\"/><Interior ss:Color=\"#EEF2FF\" ss:Pattern=\"Solid\"/><NumberFormat ss:Format=\"0.00%\"/></Style>\n"
            . "  <Style ss:ID=\"sCollLeft\"><Alignment ss:Horizontal=\"Left\" ss:Vertical=\"Center\"/>{$grid}<Font ss:FontName=\"Calibri\" ss:Size=\"10\" ss:Bold=\"1\" ss:Color=\"#047857\"/><Interior ss:Color=\"#ECFDF5\" ss:Pattern=\"Solid\"/></Style>\n"
            . "  <Style ss:ID=\"sCollMoney\"><Alignment ss:Horizontal=\"Right\" ss:Vertical=\"Center\"/>{$grid}<Font ss:FontName=\"Calibri\" ss:Size=\"10\" ss:Bold=\"1\" ss:Color=\"#047857\"/><Interior ss:Color=\"#ECFDF5\" ss:Pattern=\"Solid\"/><NumberFormat ss:Format=\"{$moneyFmt}\"/></Style>\n"
            . "  <Style ss:ID=\"sCollPct\"><Alignment ss:Horizontal=\"Right\" ss:Vertical=\"Center\"/>{$grid}<Font ss:FontName=\"Calibri\" ss:Size=\"10\" ss:Bold=\"1\" ss:Color=\"#047857\"/><Interior ss:Color=\"#ECFDF5\" ss:Pattern=\"Solid\"/><NumberFormat ss:Format=\"0.00%\"/></Style>\n"
            . "  <Style ss:ID=\"sArBalLeft\"><Alignment ss:Horizontal=\"Left\" ss:Vertical=\"Center\"/>{$totBorders}<Font ss:FontName=\"Calibri\" ss:Size=\"10\" ss:Bold=\"1\" ss:Color=\"#BE123C\"/><Interior ss:Color=\"#FFF1F2\" ss:Pattern=\"Solid\"/></Style>\n"
            . "  <Style ss:ID=\"sArBalMoney\"><Alignment ss:Horizontal=\"Right\" ss:Vertical=\"Center\"/>{$totBorders}<Font ss:FontName=\"Calibri\" ss:Size=\"10\" ss:Bold=\"1\" ss:Color=\"#BE123C\"/><Interior ss:Color=\"#FFF1F2\" ss:Pattern=\"Solid\"/><NumberFormat ss:Format=\"{$moneyFmt}\"/></Style>\n"
            . "  <Style ss:ID=\"sArBalPct\"><Alignment ss:Horizontal=\"Right\" ss:Vertical=\"Center\"/>{$totBorders}<Font ss:FontName=\"Calibri\" ss:Size=\"10\" ss:Bold=\"1\" ss:Color=\"#BE123C\"/><Interior ss:Color=\"#FFF1F2\" ss:Pattern=\"Solid\"/><NumberFormat ss:Format=\"0.00%\"/></Style>\n"
            . "  <Style ss:ID=\"sPctEven\"><Alignment ss:Horizontal=\"Right\" ss:Vertical=\"Center\"/>{$grid}<Font ss:FontName=\"Calibri\" ss:Size=\"10\" ss:Color=\"#475569\"/><Interior ss:Color=\"#FFFFFF\" ss:Pattern=\"Solid\"/><NumberFormat ss:Format=\"0.00%\"/></Style>\n"
            . "  <Style ss:ID=\"sPctOdd\"><Alignment ss:Horizontal=\"Right\" ss:Vertical=\"Center\"/>{$grid}<Font ss:FontName=\"Calibri\" ss:Size=\"10\" ss:Color=\"#475569\"/><Interior ss:Color=\"#F8FAFC\" ss:Pattern=\"Solid\"/><NumberFormat ss:Format=\"0.00%\"/></Style>\n"
            . "  <Style ss:ID=\"sEmpty\"><Alignment ss:Horizontal=\"Center\" ss:Vertical=\"Center\"/>{$grid}<Font ss:FontName=\"Calibri\" ss:Size=\"10\" ss:Color=\"#475569\"/><Interior ss:Color=\"#F8FAFC\" ss:Pattern=\"Solid\"/></Style>\n"
            . " </Styles>\n";
    }
}
