<?php
/**
 * Aging Report — Executive Summary PDF Generator
 *
 * Uses the existing server-side FPDF library (vendor/setasign/fpdf) to render
 * a formatted Summary Report PDF matching the on-screen Summary Report card.
 */

$agingPdfAutoload = MDASH_VENDOR_AUTOLOAD;
if (is_file($agingPdfAutoload)) {
    require_once $agingPdfAutoload;
}

/**
 * Convert UTF-8 text safely for core FPDF fonts (Windows-1252 / ISO-8859-1).
 */
function agingPdfSafeText(?string $text): string
{
    $str = (string)$text;
    if ($str === '') {
        return '';
    }
    if (function_exists('iconv')) {
        $converted = @iconv('UTF-8', 'Windows-1252//TRANSLIT//IGNORE', $str);
        if ($converted !== false) {
            return $converted;
        }
    }
    if (function_exists('mb_convert_encoding')) {
        return mb_convert_encoding($str, 'Windows-1252', 'UTF-8');
    }
    return $str;
}

/**
 * Format currency identically to the Aging Report UI & CSV exports.
 */
function agingPdfFmtCurrency($amount): string
{
    $num = (float)$amount;
    return ($num < -0.004 ? '-$' : '$') . number_format(abs($num), 2);
}

/**
 * Format a YYYY-MM-DD date string as MM/DD/YYYY for PDF display.
 */
function agingPdfFormatDateMdy(?string $dateStr): string
{
    $raw = trim((string)$dateStr);
    if ($raw === '' || $raw === '--') {
        return '--';
    }
    if (preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $raw, $m)) {
        return $m[2] . '/' . $m[3] . '/' . $m[1];
    }
    return $raw;
}

/**
 * Build active filter description strings from Aging Report filter query parameters.
 */
function agingDescribeActiveFilters(array $params): array
{
    $notes = [];

    $search = trim((string)($params['search'] ?? ''));
    if ($search !== '') {
        $notes[] = 'Search: "' . $search . '"';
    }

    $quick = trim((string)($params['quick_filter'] ?? 'all'));
    $quickLabels = [
        'nonzero_due'     => 'With Invoices (> $0)',
        'nonzero_balance' => 'With Balance',
        'multi_bucket'    => 'Multiple Buckets',
    ];
    if (isset($quickLabels[$quick])) {
        $notes[] = 'Quick Filter: ' . $quickLabels[$quick];
    }

    $fPharm = trim((string)($params['f_pharmacy'] ?? ''));
    if ($fPharm !== '') {
        $notes[] = 'Pharmacy contains: "' . $fPharm . '"';
    }

    $colLabels = [
        'current'   => 'Current',
        '1_10'      => '1-10',
        '11_30'     => '11-30',
        '31_60'     => '31-60',
        '61_90'     => '61-90',
        '90_plus'   => '90+',
        'total_due' => 'Total Due',
        'collected' => 'Collected',
        'balance'   => 'Balance',
    ];
    $modeLabels = [
        'nonzero'  => 'Non-Zero',
        'zero'     => 'Zero / Blank',
        'negative' => 'Negative (< $0)',
    ];

    foreach ($colLabels as $col => $label) {
        $mode = trim((string)($params["f_{$col}_mode"] ?? 'all'));
        $minRaw = trim((string)($params["f_{$col}_min"] ?? ''));
        $maxRaw = trim((string)($params["f_{$col}_max"] ?? ''));

        $parts = [];
        if (isset($modeLabels[$mode])) {
            $parts[] = $modeLabels[$mode];
        }
        if ($minRaw !== '' && is_numeric($minRaw)) {
            $parts[] = 'Min ' . agingPdfFmtCurrency((float)$minRaw);
        }
        if ($maxRaw !== '' && is_numeric($maxRaw)) {
            $parts[] = 'Max ' . agingPdfFmtCurrency((float)$maxRaw);
        }
        if (!empty($parts)) {
            $notes[] = $label . ': ' . implode(', ', $parts);
        }
    }

    return $notes;
}

/**
 * Render the Aging Summary Report as a PDF and return the raw binary bytes.
 *
 * @param array $report  Monthly report array (month, month_label, as_of_date, period, rows)
 * @param array $summary Output of agingComputeSummaryReport()
 * @param array $meta    Optional metadata: total_rows, filtered_rows, is_filtered, filter_notes, exported_by, generated_at
 * @return string Raw PDF binary content
 */
function agingBuildSummaryReportPdf(array $report, array $summary, array $meta = []): string
{
    if (!class_exists('FPDF')) {
        throw new RuntimeException('FPDF library is not available. Please ensure vendor/autoload.php is installed.');
    }

    $monthCode    = (string)($report['month'] ?? ($summary['month'] ?? ''));
    $monthLabel   = (string)($report['month_label'] ?? $monthCode);
    $dateFrom     = trim((string)($meta['date_from'] ?? ($report['date_from'] ?? '')));
    $dateTo       = trim((string)($meta['date_to'] ?? ($report['date_to'] ?? '')));
    $isDateRange  = ($dateFrom !== '' && $dateTo !== '');
    $customDate   = $isDateRange ? $dateTo : trim((string)($meta['custom_date'] ?? ($report['custom_date'] ?? '')));
    $isCustomDate = ($customDate !== '');
    $asOfDateRaw  = $isCustomDate ? $customDate : (string)($report['as_of_date'] ?? '--');
    $asOfDateMdy  = agingPdfFormatDateMdy($asOfDateRaw);
    $dateFromMdy  = $isDateRange ? agingPdfFormatDateMdy($dateFrom) : '';
    $dateToMdy    = $isDateRange ? agingPdfFormatDateMdy($dateTo) : '';

    $totalRows    = isset($meta['total_rows']) ? (int)$meta['total_rows'] : count($report['rows'] ?? []);
    $filteredRows = isset($meta['filtered_rows']) ? (int)$meta['filtered_rows'] : $totalRows;
    $filterNotes  = is_array($meta['filter_notes'] ?? null) ? $meta['filter_notes'] : [];
    $isFiltered   = !empty($meta['is_filtered']) || !empty($filterNotes) || ($filteredRows < $totalRows);

    $scopeText = $isFiltered
        ? sprintf('Filtered (%s of %s pharmacies)', number_format($filteredRows), number_format($totalRows))
        : sprintf('All Pharmacies (%s)', number_format($totalRows));

    $exportedBy = trim((string)($meta['exported_by'] ?? ''));
    $generatedAt = trim((string)($meta['generated_at'] ?? ''));
    if ($generatedAt === '') {
        $tz = new DateTimeZone(defined('AGING_TIMEZONE') ? AGING_TIMEZONE : 'America/New_York');
        $generatedAt = (new DateTimeImmutable('now', $tz))->format('Y-m-d g:i A');
    } else {
        $generatedAt = trim((string)preg_replace('/\s*\(America\/New_York\)\s*$/i', '', $generatedAt));
    }

    $companyTitle   = trim((string)($summary['company_title'] ?? 'MEDICAL GENERAL PRODUCTS')) ?: 'MEDICAL GENERAL PRODUCTS';
    $companyName    = trim((string)($meta['company_name'] ?? '')) ?: $companyTitle;
    $websiteName    = trim((string)($meta['website_name'] ?? '')) ?: 'MDash Portal';
    $logoPath       = !empty($meta['logo_path']) && is_file((string)$meta['logo_path'])
        ? (string)$meta['logo_path']
        : null;
    $totalArLabel   = (string)($summary['total_ar_label'] ?? 'Total AR');
    $currentStr     = agingPdfFmtCurrency($summary['current'] ?? 0.0);
    $days1To30Str   = agingPdfFmtCurrency($summary['days_1_30'] ?? 0.0);
    $days30PlusStr  = agingPdfFmtCurrency($summary['days_30_plus'] ?? 0.0);
    $totalArStr     = agingPdfFmtCurrency($summary['total_ar'] ?? 0.0);
    $collectionsStr = agingPdfFmtCurrency($summary['collections'] ?? 0.0);
    $rateStr        = number_format((float)($summary['collection_rate_pct'] ?? 0.0), 2) . '%';
    $arBalanceStr   = agingPdfFmtCurrency($summary['ar_balance'] ?? 0.0);

    // Letter Portrait (215.9mm x 279.4mm), 18mm left/right margins => 179.9mm usable width
    $pdf = new FPDF('P', 'mm', 'Letter');
    $marginX = 18.0;
    $usableW = 215.9 - (2 * $marginX); // 179.9mm
    $pdf->SetMargins($marginX, 16.0, $marginX);
    $pdf->SetAutoPageBreak(true, 18.0);
    $pdf->SetTitle(agingPdfSafeText('Aging Summary Report - ' . $monthLabel));
    $pdf->SetAuthor(agingPdfSafeText($exportedBy !== '' ? $exportedBy : $websiteName));
    $pdf->SetSubject(agingPdfSafeText($companyTitle . ' Accounts Receivable Summary'));
    $pdf->AddPage();

    // Top maroon accent bar
    $pdf->SetFillColor(128, 0, 0);
    $pdf->Rect($marginX, 14.0, $usableW, 1.4, 'F');

    // Optional uploaded company logo (top-right inside header)
    $headerLogoW = 0.0;
    $headerLogoH = 0.0;
    if ($logoPath !== null) {
        $imgInfo = @getimagesize($logoPath);
        if (is_array($imgInfo) && !empty($imgInfo[0]) && !empty($imgInfo[1])) {
            $boxW = 36.0;
            $boxH = 15.0;
            $scale = min($boxW / (float)$imgInfo[0], $boxH / (float)$imgInfo[1]);
            $drawW = max(4.0, round((float)$imgInfo[0] * $scale, 2));
            $drawH = max(4.0, round((float)$imgInfo[1] * $scale, 2));
            $ext = strtolower(pathinfo($logoPath, PATHINFO_EXTENSION));
            $typeMap = ['jpg' => 'JPEG', 'jpeg' => 'JPEG', 'png' => 'PNG', 'gif' => 'GIF'];
            try {
                $pdf->Image($logoPath, $marginX + $usableW - $drawW, 18.0, $drawW, $drawH, $typeMap[$ext] ?? '');
                $headerLogoW = $drawW + 4.0;
                $headerLogoH = $drawH;
            } catch (\Throwable $e) {
                error_log('AgingPdfService logo draw failed: ' . $e->getMessage());
            }
        }
    }

    // Document Header
    $headerTitleW = max(80.0, $usableW - $headerLogoW);
    $pdf->SetY(19.0);
    $pdf->SetFont('Helvetica', 'B', 8.5);
    $pdf->SetTextColor(128, 0, 0);
    $pdf->Cell($headerTitleW, 4.5, agingPdfSafeText('AGING REPORT  |  SUMMARY REPORT'), 0, 1, 'L');

    $headingPrefix = (stripos($companyName, 'medical general') !== false)
        ? 'MGP'
        : mb_strtoupper($companyName, 'UTF-8');
    $pdf->SetFont('Helvetica', 'B', 15.5);
    $pdf->SetTextColor(15, 23, 42);
    $pdf->MultiCell($headerTitleW, 7.2, agingPdfSafeText($headingPrefix . ' - ACCOUNTS RECEIVABLE / COLLECTION'), 0, 'L');

    if ($headerLogoH > 0 && $pdf->GetY() < (18.0 + $headerLogoH + 2.0)) {
        $pdf->SetY(18.0 + $headerLogoH + 2.0);
    } else {
        $pdf->Ln(3.5);
    }

    // Period Metadata Card
    $metaY = $pdf->GetY();
    $metaH = 16.5;
    $pdf->SetFillColor(248, 250, 252);
    $pdf->SetDrawColor(213, 221, 233);
    $pdf->SetLineWidth(0.3);
    $pdf->Rect($marginX, $metaY, $usableW, $metaH, 'DF');

    $padX = 4.0;

    // Metadata Row 1: Report Period
    $pdf->SetXY($marginX + $padX, $metaY + 2.6);
    $pdf->SetFont('Helvetica', 'B', 8.5);
    $pdf->SetTextColor(100, 116, 139);
    $pdf->Cell(24.0, 5.2, agingPdfSafeText('Report Period:'), 0, 0, 'L');
    $pdf->SetFont('Helvetica', 'B', 8.5);
    $pdf->SetTextColor(15, 23, 42);
    $periodText = $isDateRange
        ? ($dateFromMdy . ' - ' . $dateToMdy)
        : $monthLabel;
    $pdf->Cell($usableW - 32.0, 5.2, agingPdfSafeText($periodText), 0, 0, 'L');

    // Metadata Row 2: As of Date (MM/DD/YYYY)
    $pdf->SetXY($marginX + $padX, $metaY + 8.8);
    $pdf->SetFont('Helvetica', 'B', 8.5);
    $pdf->SetTextColor(100, 116, 139);
    $pdf->Cell(24.0, 5.2, agingPdfSafeText('As of Date:'), 0, 0, 'L');
    $pdf->SetFont('Helvetica', $isCustomDate ? 'B' : '', 8.5);
    if ($isCustomDate) {
        $pdf->SetTextColor(29, 78, 216);
    } else {
        $pdf->SetTextColor(15, 23, 42);
    }
    $pdf->Cell($usableW - 32.0, 5.2, agingPdfSafeText($asOfDateMdy), 0, 0, 'L');

    $pdf->SetY($metaY + $metaH + 8.0);

    // Executive Summary Table (matches #agingSummaryTable palette & structure)
    $colLabelW  = 77.9;
    $colAmtW    = 67.0;
    $colPctW    = 35.0;
    $colSpanAmt = $colAmtW + $colPctW; // 102.0mm (Total = 179.9mm)

    $pdf->SetDrawColor(212, 176, 176); // #D4B0B0
    $pdf->SetLineWidth(0.35);
    $pdf->SetTextColor(17, 24, 39);    // #111827

    // Row 1: Company Header
    $pdf->SetFillColor(227, 154, 154); // #E39A9A
    $pdf->SetFont('Helvetica', 'B', 12.0);
    $pdf->Cell($usableW, 11.5, agingPdfSafeText($companyTitle), 1, 1, 'C', true);

    // Row 2: Subheader
    $pdf->SetFillColor(227, 154, 154); // #E39A9A
    $pdf->SetFont('Helvetica', 'B', 10.5);
    $pdf->Cell($colLabelW, 9.5, '', 1, 0, 'C', true);
    $pdf->Cell($colSpanAmt, 9.5, agingPdfSafeText('Amount'), 1, 1, 'C', true);

    // Rows 3-5: Aging Buckets (Current, 1-30, 30 +)
    $bucketRows = [
        ['Current', $currentStr],
        ['1-30',    $days1To30Str],
        ['30 +',    $days30PlusStr],
    ];
    foreach ($bucketRows as [$bLabel, $bVal]) {
        $pdf->SetFillColor(255, 255, 255);
        $pdf->SetFont('Helvetica', 'I', 10.5);
        $pdf->Cell($colLabelW, 10.0, agingPdfSafeText('   ' . $bLabel), 1, 0, 'L', true);
        $pdf->SetFont('Helvetica', '', 10.5);
        $pdf->Cell($colSpanAmt, 10.0, agingPdfSafeText($bVal), 1, 1, 'C', true);
    }

    // Row 6: Total AR (MMM)
    $pdf->SetFillColor(246, 216, 216); // #F6D8D8
    $pdf->SetFont('Helvetica', 'B', 10.5);
    $pdf->Cell($colLabelW, 10.5, agingPdfSafeText('   ' . $totalArLabel), 1, 0, 'L', true);
    $pdf->Cell($colSpanAmt, 10.5, agingPdfSafeText($totalArStr), 1, 1, 'C', true);

    // Row 7: Collections + Collection Rate %
    $pdf->SetFillColor(255, 255, 255);
    $pdf->SetFont('Helvetica', 'B', 10.5);
    $pdf->Cell($colLabelW, 10.5, agingPdfSafeText('   Collections'), 1, 0, 'L', true);
    $pdf->Cell($colAmtW, 10.5, agingPdfSafeText($collectionsStr), 1, 0, 'C', true);
    $pdf->Cell($colPctW, 10.5, agingPdfSafeText($rateStr), 1, 1, 'C', true);

    // Row 8: AR Balance
    $pdf->SetFillColor(227, 154, 154); // #E39A9A
    $pdf->SetFont('Helvetica', 'B', 11.0);
    $pdf->Cell($colLabelW, 11.0, agingPdfSafeText('   AR Balance'), 1, 0, 'L', true);
    $pdf->Cell($colSpanAmt, 11.0, agingPdfSafeText($arBalanceStr), 1, 1, 'C', true);

    $pdf->Ln(5.0);

    // Optional Active Filter / Custom Date Note Box
    if ($isFiltered || $isCustomDate) {
        $noteParts = [];
        if ($isDateRange) {
            $noteParts[] = 'Date Range: ' . $dateFromMdy . ' - ' . $dateToMdy . ' (As of ' . $dateToMdy . ')';
        } elseif ($isCustomDate) {
            $noteParts[] = 'Date Filter: As of ' . $asOfDateMdy;
        }
        if ($isFiltered) {
            $filterLine = !empty($filterNotes)
                ? implode('  |  ', $filterNotes)
                : 'Custom view filters applied.';
            $noteParts[] = 'Filtered Summary (' . $scopeText . '): ' . $filterLine;
        }

        $pdf->SetFillColor(239, 246, 255); // #EFF6FF
        $pdf->SetDrawColor(191, 219, 254); // #BFDBFE
        $pdf->SetLineWidth(0.3);
        $pdf->SetTextColor(29, 78, 216);   // #1D4ED8
        $pdf->SetFont('Helvetica', 'B', 8.5);
        $pdf->MultiCell(
            $usableW,
            5.2,
            agingPdfSafeText(implode('  |  ', $noteParts)),
            1,
            'L',
            true
        );
        $pdf->Ln(3.5);
    }

    // Document Footer
    $footerY = max($pdf->GetY() + 10.0, 252.0);
    if ($footerY > 256.0) {
        $footerY = 256.0;
    }
    $pdf->SetDrawColor(226, 232, 240);
    $pdf->SetLineWidth(0.25);
    $pdf->Line($marginX, $footerY, $marginX + $usableW, $footerY);

    $pdf->SetXY($marginX, $footerY + 2.0);
    $pdf->SetFont('Helvetica', '', 8.0);
    $pdf->SetTextColor(100, 116, 139);
    $pdf->Cell($usableW * 0.6, 4.5, agingPdfSafeText('Generated: ' . $generatedAt), 0, 0, 'L');
    $pdf->Cell(
        $usableW * 0.4,
        4.5,
        agingPdfSafeText($exportedBy !== '' ? ('Exported by: ' . $exportedBy) : $websiteName),
        0,
        1,
        'R'
    );

    return (string)$pdf->Output('S');
}
