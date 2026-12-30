<?php

namespace Mdash\Services;

/**
 * Pure-PHP Minimal PDF 1.4 Generator (Zero-dependency fallback for SO/PO/Invoice PDFs)
 */
class PdfGeneratorService
{
    public static function buildSimpleDocumentPdf(string $title, array $metaLines, array $columns, array $rows, array $totals, ?array $company = null): string
    {
        if ($company !== null) {
            try {
                $pdf = self::createMgpLetterPdf();
                $safe = static fn($v) => self::sanitizeFpdfText((string)$v);
                $M = 14.0;
                $W = 215.9 - (2 * $M);
                $pdf->SetMargins($M, 14.0, $M);
                $pdf->SetAutoPageBreak(false);
                $pdf->SetTitle($safe($title));
                $pdf->AddPage();

                $companyName = trim((string)($company['company_name'] ?? '')) ?: 'Medical General Products, LLC';
                $logoPath = !empty($company['logo_path']) && is_file((string)$company['logo_path'])
                    ? (string)$company['logo_path']
                    : null;
                $logoDims = self::drawCompanyLogo($pdf, $logoPath, $M, 12.0, 34.0, 22.0, 'Helvetica', $companyName);

                $textX = $logoDims['w'] > 0 ? ($M + $logoDims['w'] + 5.0) : $M;
                $textW = $logoDims['w'] > 0 ? max(60.0, $W - $logoDims['w'] - 5.0) : $W;
                $cy = 12.5;
                $pdf->SetTextColor(15, 23, 42);
                $cy = self::drawWrappedLines($pdf, $textX, $cy, $textW, $companyName, 11.5, 5.0, true, 'Helvetica');
                $addrLine = CompanySettingsService::formatSingleLineAddress($company);
                if ($addrLine !== '') {
                    $pdf->SetTextColor(71, 85, 105);
                    $cy = self::drawWrappedLines($pdf, $textX, $cy, $textW, $addrLine, 8.5, 4.0, false, 'Helvetica');
                }
                $contactLine = CompanySettingsService::formatContactLine($company, true);
                if ($contactLine !== '') {
                    $pdf->SetTextColor(71, 85, 105);
                    $cy = self::drawWrappedLines($pdf, $textX, $cy, $textW, $contactLine, 8.5, 4.0, false, 'Helvetica');
                }

                $y = max(12.0 + $logoDims['h'] + 4.0, $cy + 3.0);
                $pdf->SetDrawColor(203, 213, 225);
                $pdf->Line($M, $y, $M + $W, $y);
                $y += 4.0;

                $pdf->SetTextColor(15, 23, 42);
                $y = self::drawWrappedLines($pdf, $M, $y, $W, $title, 13.0, 5.8, true, 'Helvetica') + 2.0;

                $pdf->SetTextColor(51, 65, 85);
                foreach ($metaLines as $m) {
                    $y = self::drawWrappedLines($pdf, $M, $y, $W, (string)$m, 9.0, 4.3, false, 'Helvetica');
                }
                $y += 4.0;

                if (!empty($columns)) {
                    $colCount = count($columns);
                    $colW = $W / max(1, $colCount);
                    $drawHeader = static function () use ($pdf, $M, $W, $columns, $colCount, $colW, $safe): void {
                        $top = $pdf->GetY();
                        $pdf->SetFillColor(241, 245, 249);
                        $pdf->SetDrawColor(148, 163, 184);
                        $pdf->SetTextColor(15, 23, 42);
                        $pdf->SetFont('Helvetica', 'B', 8.5);
                        $pdf->Rect($M, $top, $W, 7.0, 'DF');
                        foreach ($columns as $idx => $colLabel) {
                            $pdf->SetXY($M + ($idx * $colW) + 2.0, $top + 1.5);
                            $align = ($idx >= max(2, $colCount - 3) && $colCount >= 3) ? 'R' : 'L';
                            $pdf->Cell($colW - 4.0, 4.0, $safe((string)$colLabel), 0, 0, $align);
                        }
                        $pdf->SetY($top + 7.0);
                    };

                    $pdf->SetY($y);
                    $drawHeader();

                    foreach ($rows as $rIdx => $row) {
                        if ($pdf->GetY() + 6.5 > 266.0) {
                            $pdf->AddPage();
                            $pdf->SetY(16.0);
                            $drawHeader();
                        }
                        $top = $pdf->GetY();
                        if ($rIdx % 2 === 1) {
                            $pdf->SetFillColor(248, 250, 252);
                            $pdf->Rect($M, $top, $W, 6.2, 'F');
                        }
                        $pdf->SetDrawColor(226, 232, 240);
                        $pdf->Line($M, $top + 6.2, $M + $W, $top + 6.2);
                        $pdf->SetFont('Helvetica', '', 8.3);
                        $pdf->SetTextColor(30, 41, 59);
                        $cells = array_values($row);
                        foreach ($columns as $idx => $_col) {
                            $val = (string)($cells[$idx] ?? '');
                            $pdf->SetXY($M + ($idx * $colW) + 2.0, $top + 1.2);
                            $align = ($idx >= max(2, $colCount - 3) && $colCount >= 3) ? 'R' : 'L';
                            $pdf->Cell($colW - 4.0, 3.8, $safe($val), 0, 0, $align);
                        }
                        $pdf->SetY($top + 6.2);
                    }
                    $y = $pdf->GetY() + 5.0;
                }

                if ($y + (count($totals) * 5.0) > 268.0) {
                    $pdf->AddPage();
                    $y = 16.0;
                }
                $pdf->SetTextColor(15, 23, 42);
                foreach ($totals as $t) {
                    $y = self::drawWrappedLines($pdf, $M, $y, $W, (string)$t, 9.5, 4.8, true, 'Helvetica');
                }

                return (string)$pdf->Output('S');
            } catch (\Throwable $e) {
                error_log('Branded simple PDF fallback triggered: ' . $e->getMessage());
            }
        }

        $lines = [];
        $lines[] = ['text' => $title, 'size' => 16, 'bold' => true];
        $lines[] = ['text' => str_repeat('-', 86), 'size' => 9, 'bold' => false];
        foreach ($metaLines as $m) {
            $lines[] = ['text' => (string)$m, 'size' => 10, 'bold' => false];
        }
        $lines[] = ['text' => '', 'size' => 8, 'bold' => false];

        if (!empty($columns)) {
            $headerText = implode('  |  ', $columns);
            $lines[] = ['text' => $headerText, 'size' => 9, 'bold' => true];
            $lines[] = ['text' => str_repeat('-', 86), 'size' => 9, 'bold' => false];
            foreach ($rows as $row) {
                $cells = array_map(static fn($v) => (string)$v, $row);
                $lines[] = ['text' => implode('  |  ', $cells), 'size' => 9, 'bold' => false];
            }
            $lines[] = ['text' => str_repeat('-', 86), 'size' => 9, 'bold' => false];
        }

        foreach ($totals as $t) {
            $lines[] = ['text' => (string)$t, 'size' => 10, 'bold' => true];
        }

        // Paginate into standard US Letter (612 x 792 pt)
        $pages = [];
        $current = [];
        $y = 748;
        foreach ($lines as $line) {
            $step = $line['size'] + 6;
            if ($y - $step < 48) {
                $pages[] = $current;
                $current = [];
                $y = 748;
            }
            $current[] = ['y' => $y, 'text' => $line['text'], 'size' => $line['size'], 'bold' => $line['bold']];
            $y -= $step;
        }
        if (!empty($current) || empty($pages)) {
            $pages[] = $current;
        }

        $objects = [];
        // 1: Catalog, 2: Pages, 3: F1 Helvetica, 4: F2 Helvetica-Bold
        $pageObjectIds = [];
        $nextId = 5;
        $pageSpecs = [];

        foreach ($pages as $pageLines) {
            $stream = "BT\n";
            foreach ($pageLines as $item) {
                $font = $item['bold'] ? '/F2' : '/F1';
                $escaped = self::escapePdfText($item['text']);
                $stream .= sprintf("%s %d Tf 42 %d Td (%s) Tj T*\n", $font, $item['size'], $item['y'], $escaped);
                // Reset text matrix per line so absolute Y works cleanly
                $stream = preg_replace('/T\*$/', '', $stream);
                $stream = substr($stream, 0, strrpos($stream, "\n") + 1)
                    . sprintf("1 0 0 1 42 %d Tm %s %d Tf (%s) Tj\n", $item['y'], $font, $item['size'], $escaped);
            }
            $stream .= "ET\n";

            $contentId = $nextId++;
            $pageId = $nextId++;
            $pageObjectIds[] = $pageId;
            $pageSpecs[] = ['pageId' => $pageId, 'contentId' => $contentId, 'stream' => $stream];
        }

        $objects[1] = "<< /Type /Catalog /Pages 2 0 R >>";
        $kids = implode(' ', array_map(static fn($id) => "{$id} 0 R", $pageObjectIds));
        $objects[2] = "<< /Type /Pages /Kids [ {$kids} ] /Count " . count($pageObjectIds) . " >>";
        $objects[3] = "<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica >>";
        $objects[4] = "<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica-Bold >>";

        foreach ($pageSpecs as $spec) {
            $len = strlen($spec['stream']);
            $objects[$spec['contentId']] = "<< /Length {$len} >>\nstream\n{$spec['stream']}endstream";
            $objects[$spec['pageId']] = "<< /Type /Page /Parent 2 0 R /MediaBox [0 0 612 792] /Resources << /Font << /F1 3 0 R /F2 4 0 R >> >> /Contents {$spec['contentId']} 0 R >>";
        }

        ksort($objects);
        $pdf = "%PDF-1.4\n";
        $offsets = [0 => 0];
        foreach ($objects as $id => $body) {
            $offsets[$id] = strlen($pdf);
            $pdf .= "{$id} 0 obj\n{$body}\nendobj\n";
        }

        $xrefPos = strlen($pdf);
        $count = count($objects) + 1;
        $pdf .= "xref\n0 {$count}\n0000000000 65535 f \n";
        for ($i = 1; $i < $count; $i++) {
            $pdf .= sprintf("%010d 00000 n \n", $offsets[$i]);
        }
        $pdf .= "trailer\n<< /Size {$count} /Root 1 0 R >>\nstartxref\n{$xrefPos}\n%%EOF\n";

        return $pdf;
    }

    private static function createMgpLetterPdf(): \FPDF
    {
        if (!class_exists('FPDF')) {
            if (function_exists('mdash_load_vendor_autoload')) {
                mdash_load_vendor_autoload();
            }
            if (!class_exists('FPDF') && defined('MDASH_VENDOR_AUTOLOAD') && is_file(MDASH_VENDOR_AUTOLOAD)) {
                require_once MDASH_VENDOR_AUTOLOAD;
            }
        }
        if (!class_exists('FPDF')) {
            throw new \RuntimeException('FPDF library is not available.');
        }

        return new class('P', 'mm', 'Letter') extends \FPDF {
            public function startRotation(float $angleDeg, float $cx, float $cy): void
            {
                $rad = $angleDeg * M_PI / 180.0;
                $c = cos($rad);
                $s = sin($rad);
                $cxPt = $cx * $this->k;
                $cyPt = ($this->h - $cy) * $this->k;
                $this->_out(sprintf(
                    'q %.5F %.5F %.5F %.5F %.2F %.2F cm 1 0 0 1 %.2F %.2F cm',
                    $c,
                    $s,
                    -$s,
                    $c,
                    $cxPt,
                    $cyPt,
                    -$cxPt,
                    -$cyPt
                ));
            }

            public function endRotation(): void
            {
                $this->_out('Q');
            }

            public function drawMgpVectorLogo(float $x, float $y, float $w, float $h, string $fontName): void
            {
                $k = $this->k;
                $hp = $this->h;
                $sx = $w / 170.0;
                $sy = $h / 130.0;
                $pt = static fn(float $vx, float $vy): string => sprintf('%.2F %.2F', ($x + $vx * $sx) * $k, ($hp - ($y + $vy * $sy)) * $k);

                $this->SetFillColor(227, 27, 35);
                $this->_out('q 0.890 0.106 0.137 rg');
                $this->_out($pt(52, 8) . ' m '
                    . $pt(70, 2) . ' ' . $pt(88, 10) . ' ' . $pt(86, 24) . ' c '
                    . $pt(80, 20) . ' ' . $pt(70, 22) . ' ' . $pt(64, 32) . ' c '
                    . $pt(48, 76) . ' l ' . $pt(36, 76) . ' l ' . $pt(50, 38) . ' l '
                    . $pt(40, 52) . ' ' . $pt(30, 66) . ' ' . $pt(22, 80) . ' c '
                    . $pt(8, 80) . ' l '
                    . $pt(22, 58) . ' ' . $pt(34, 34) . ' ' . $pt(52, 8) . ' c f');
                $this->_out($pt(78, 24) . ' m '
                    . $pt(96, 30) . ' ' . $pt(98, 52) . ' ' . $pt(86, 70) . ' c '
                    . $pt(74, 100) . ' l ' . $pt(62, 100) . ' l ' . $pt(76, 64) . ' l '
                    . $pt(82, 52) . ' ' . $pt(80, 40) . ' ' . $pt(70, 34) . ' c f');
                $this->_out($pt(96, 20) . ' m '
                    . $pt(108, 24) . ' ' . $pt(118, 18) . ' ' . $pt(124, 6) . ' c '
                    . $pt(122, 24) . ' ' . $pt(108, 34) . ' ' . $pt(94, 30) . ' c f Q');

                $mgpFontSize = max(10.0, min(28.0, 22.0 * min($sx, $sy)));
                $subFontSize = max(4.5, min(8.0, 6.2 * min($sx, $sy)));
                $this->SetXY($x + 6.0 * $sx, $y + 84.0 * $sy);
                $this->SetFont($fontName, 'B', $mgpFontSize);
                $this->SetTextColor(227, 27, 35);
                $this->Cell($w, max(4.0, 24.0 * $sy), 'MGP', 0, 0, 'L');

                $this->SetXY($x + 6.0 * $sx, $y + 112.0 * $sy);
                $this->SetFont($fontName, '', $subFontSize);
                $this->SetTextColor(51, 51, 51);
                $this->Cell($w + 12.0, max(2.8, 12.0 * $sy), 'MEDICAL GENERAL PRODUCTS', 0, 0, 'L');
            }

            public function drawRoundedRect(float $x, float $y, float $w, float $h, float $r): void
            {
                $k = $this->k;
                $hp = $this->h;
                $arc = 0.55228475 * $r;
                $pt = static fn(float $ux, float $uy): string => sprintf('%.2F %.2F', $ux * $k, ($hp - $uy) * $k);

                $this->_out($pt($x + $r, $y) . ' m');
                $this->_out($pt($x + $w - $r, $y) . ' l');
                $this->_out($pt($x + $w - $r + $arc, $y) . ' ' . $pt($x + $w, $y + $r - $arc) . ' ' . $pt($x + $w, $y + $r) . ' c');
                $this->_out($pt($x + $w, $y + $h - $r) . ' l');
                $this->_out($pt($x + $w, $y + $h - $r + $arc) . ' ' . $pt($x + $w - $r + $arc, $y + $h) . ' ' . $pt($x + $w - $r, $y + $h) . ' c');
                $this->_out($pt($x + $r, $y + $h) . ' l');
                $this->_out($pt($x + $r - $arc, $y + $h) . ' ' . $pt($x, $y + $h - $r + $arc) . ' ' . $pt($x, $y + $h - $r) . ' c');
                $this->_out($pt($x, $y + $r) . ' l');
                $this->_out($pt($x, $y + $r - $arc) . ' ' . $pt($x + $r - $arc, $y) . ' ' . $pt($x + $r, $y) . ' c S');
            }
        };
    }

    /**
     * Draw an uploaded company logo proportionally inside ($boxW x $boxH), falling back to the
     * vector MGP mark when no custom logo is uploaded and the company name is default MGP.
     *
     * @return array{w: float, h: float}
     */
    public static function drawUploadedLogo(
        \FPDF $pdf,
        string $logoPath,
        float $x,
        float $y,
        float $boxW,
        float $boxH,
        string $align = 'left'
    ): array {
        if ($logoPath === '' || !is_file($logoPath)) {
            return ['w' => 0.0, 'h' => 0.0];
        }
        $imgInfo = @getimagesize($logoPath);
        if (!is_array($imgInfo) || empty($imgInfo[0]) || empty($imgInfo[1])) {
            return ['w' => 0.0, 'h' => 0.0];
        }

        $iw = (float)$imgInfo[0];
        $ih = (float)$imgInfo[1];
        $scale = min($boxW / $iw, $boxH / $ih);
        $drawW = max(4.0, round($iw * $scale, 2));
        $drawH = max(4.0, round($ih * $scale, 2));
        $ext = strtolower(pathinfo($logoPath, PATHINFO_EXTENSION));
        $typeMap = ['jpg' => 'JPEG', 'jpeg' => 'JPEG', 'png' => 'PNG', 'gif' => 'GIF'];
        $fpdfType = $typeMap[$ext] ?? '';
        $drawX = $align === 'right' ? ($x - $drawW) : $x;

        try {
            $pdf->Image($logoPath, $drawX, $y, $drawW, $drawH, $fpdfType);
            return ['w' => $drawW, 'h' => $drawH];
        } catch (\Throwable $e) {
            error_log('PdfGeneratorService::drawUploadedLogo failed for ' . $logoPath . ': ' . $e->getMessage());
            return ['w' => 0.0, 'h' => 0.0];
        }
    }

    public static function drawCompanyLogo(
        \FPDF $pdf,
        ?string $logoPath,
        float $x,
        float $y,
        float $boxW,
        float $boxH,
        string $fontName = 'Helvetica',
        string $companyName = ''
    ): array {
        if ($logoPath !== null && $logoPath !== '') {
            $dims = self::drawUploadedLogo($pdf, $logoPath, $x, $y, $boxW, $boxH, 'left');
            if ($dims['w'] > 0.0) {
                return $dims;
            }
        }

        $cleanName = trim($companyName);
        if (
            $cleanName === '' ||
            stripos($cleanName, 'medical general') !== false ||
            preg_match('/\bmgp\b/i', $cleanName) === 1
        ) {
            if (method_exists($pdf, 'drawMgpVectorLogo')) {
                $pdf->drawMgpVectorLogo($x, $y, $boxW, $boxH, $fontName);
                return ['w' => $boxW, 'h' => $boxH];
            }
        }

        return ['w' => 0.0, 'h' => 0.0];
    }

    /**
     * Branded letter-format document PDF matching the on-screen ErpDocPreview layout.
     * Used for all papered ERP transactions (Quote, Sales Order, Purchase Order, Invoice).
     *
     * Expected $doc keys:
     *   title, docNumber, date, terms, totalDue
     *   blocks: array of ['label','name','recipient','address'] party blocks
     *   refLabel, refValue
     *   items: array of ['description','sku','qty','unit_price','discount_pct','amount']
     *   note, subtotal, discRate, discAmt, total
     */
    public static function buildDocumentPdf(array $doc): string
    {
        $pdf = self::createMgpLetterPdf();

        $safe = static fn($v) => self::sanitizeFpdfText((string)$v);
        $money = static fn($v) => '$' . number_format((float)$v, 2);

        $custom = is_array($doc['custom'] ?? null) ? $doc['custom'] : [];
        $hexToRgb = static function (string $hex, array $fallback): array {
            if (preg_match('/^#?([0-9a-fA-F]{6})$/', trim($hex), $m)) {
                return [
                    hexdec(substr($m[1], 0, 2)),
                    hexdec(substr($m[1], 2, 2)),
                    hexdec(substr($m[1], 4, 2)),
                ];
            }
            return $fallback;
        };

        $schemeRgb = $hexToRgb((string)($custom['colorScheme'] ?? '#EEEEEE'), [238, 238, 238]);
        $schemeLum = 0.299 * $schemeRgb[0] + 0.587 * $schemeRgb[1] + 0.114 * $schemeRgb[2];
        $schemeTextRgb = ($schemeLum < 140) ? [255, 255, 255] : [17, 17, 17];
        $fontRgb = $hexToRgb((string)($custom['fontColor'] ?? '#111111'), [17, 17, 17]);

        $fontMap = ['Arial' => 'Helvetica', 'Times' => 'Times', 'Courier' => 'Courier'];
        $baseFont = $fontMap[(string)($custom['font'] ?? 'Arial')] ?? 'Helvetica';
        $sizeScaleMap = ['Small' => 0.90, 'Medium' => 1.00, 'Large' => 1.12];
        $fScale = $sizeScaleMap[(string)($custom['fontSize'] ?? 'Medium')] ?? 1.00;
        $fs = static fn(float $pt): float => round($pt * $fScale, 1);

        $logoPlacement = ((string)($custom['logoPlacement'] ?? 'Above') === 'Left') ? 'Left' : 'Above';
        $logoWidthPx = max(40, min(220, (int)($custom['logoWidth'] ?? 160)));
        $logoHeightPx = max(30, min(160, (int)($custom['logoHeight'] ?? 110)));
        $logoW = round($logoWidthPx * 0.25, 2);
        $logoH = round($logoHeightPx * 0.25, 2);

        $showCompanyName = $custom['showCompanyName'] ?? true;
        $showCompanyAddress = $custom['showCompanyAddress'] ?? true;
        $companyName = trim((string)($custom['companyName'] ?? 'Medical General Products, LLC')) ?: 'Medical General Products, LLC';
        $companyAddress = trim((string)($custom['companyAddress'] ?? "7211 Austin Street\nForest Hills NY 11375\nPhone : (888) 803-6975\nFax : (917) 512-6124\nWebsite : www.mgpwholesale.com"));
        $showFooter = $custom['showFooter'] ?? true;
        $footerText = trim((string)($custom['footerText'] ?? "PLEASE SEND ALL PAYMENTS TO:\nMedical General Products, LLC\n72-11 Austin Street - #140\nForest Hills, NY 11375\n\nWe also accept Master Card, Visa, Discover and American Express."));

        $displayTitle = trim((string)($custom['docTitle'] ?? $doc['title'] ?? 'DOCUMENT')) ?: (string)($doc['title'] ?? 'DOCUMENT');
        $showTerms = ($custom['showTerms'] ?? true) && !empty($doc['terms']);
        $showAmountDue = $custom['showAmountDue'] ?? true;
        $showPaidStamp = $custom['showPaidStamp'] ?? true;

        $colDescLabel = trim((string)($custom['colDescLabel'] ?? 'Item name & description')) ?: 'Item name & description';
        $colQtyLabel = trim((string)($custom['colQtyLabel'] ?? 'Qty.')) ?: 'Qty.';
        $showQty = $custom['showQty'] ?? true;
        $colPriceLabel = trim((string)($custom['colPriceLabel'] ?? 'Unit price')) ?: 'Unit price';
        $showUnitPrice = $custom['showUnitPrice'] ?? true;
        $colUnitLabel = trim((string)($custom['colUnitLabel'] ?? 'Unit')) ?: 'Unit';
        $showMeasureUnit = (bool)($custom['showMeasurementUnit'] ?? false);
        $showProductNumber = $custom['showProductNumber'] ?? true;
        $colAmountLabel = trim((string)($custom['colAmountLabel'] ?? 'Amount')) ?: 'Amount';
        $globalDocNotes = trim((string)($custom['globalDocNotes'] ?? ''));

        $M = 14.0;
        $W = 215.9 - (2 * $M); // ~187.9mm usable
        $pdf->SetMargins($M, 14.0, $M);
        $pdf->SetAutoPageBreak(false);
        $pdf->SetTitle($safe($displayTitle . ' ' . ($doc['docNumber'] ?? '')));
        $pdf->AddPage();

        // ---------- Header: logo block (left) + document meta (right) ----------
        $logoPath = !empty($custom['logoPath']) && is_file((string)$custom['logoPath'])
            ? (string)$custom['logoPath']
            : null;
        $logoTop = 12.0;
        $logoDims = self::drawCompanyLogo($pdf, $logoPath, $M, $logoTop, $logoW, $logoH, $baseFont, $companyName);
        $drawnLogoW = $logoDims['w'];
        $drawnLogoH = $logoDims['h'];

        $pdf->SetTextColor($fontRgb[0], $fontRgb[1], $fontRgb[2]);
        $pdf->SetXY($M, 13.0);
        $pdf->SetFont($baseFont, 'B', $fs(19.0));
        $pdf->Cell($W, 8.0, $safe($displayTitle), 0, 0, 'R');
        $pdf->SetFont($baseFont, '', $fs(10.0));
        $pdf->SetXY($M, 22.0);
        $pdf->Cell($W, 5.0, '# ' . $safe(ltrim((string)($doc['docNumber'] ?? ''), '# ')), 0, 0, 'R');
        $pdf->SetXY($M, 27.0);
        $pdf->Cell($W, 5.0, $safe($doc['date'] ?? ''), 0, 0, 'R');
        $rightY = 33.0;
        if ($showTerms) {
            $pdf->SetFont($baseFont, 'B', $fs(10.0));
            $pdf->SetXY($M, $rightY);
            $pdf->Cell($W, 5.0, $safe($doc['terms']), 0, 0, 'R');
            $rightY += 6.5;
        }
        if ($showAmountDue) {
            $amtLabel = trim((string)($doc['amountDueLabel'] ?? ''))
                ?: ((strtolower((string)($doc['docType'] ?? '')) === 'cm') ? 'Credit Remaining:' : 'Amount due:');
            $pdf->SetFont($baseFont, '', $fs(10.0));
            $pdf->SetXY($M, $rightY);
            $pdf->Cell($W * 0.55, 5.0, '', 0, 0, 'R');
            $pdf->SetFont($baseFont, 'B', $fs(10.0));
            $pdf->Cell($W * 0.45, 5.0, $safe($amtLabel . ' ' . $money($doc['totalDue'] ?? $doc['total'] ?? 0)), 0, 0, 'R');
            $rightY += 6.0;
        }

        // ---------- Company block (Above = below logo, Left = beside logo) ----------
        if ($logoPlacement === 'Left') {
            $compX = $drawnLogoW > 0 ? ($M + $drawnLogoW + 5.0) : $M;
            $compW = max(55.0, $W - ($drawnLogoW > 0 ? $drawnLogoW : 0.0) - 58.0);
            $cyBlock = 13.0;
        } else {
            $compX = $M;
            $compW = $W;
            $cyBlock = $drawnLogoH > 0 ? max(28.0, $logoTop + $drawnLogoH + 3.0) : 13.0;
        }

        $pdf->SetTextColor($fontRgb[0], $fontRgb[1], $fontRgb[2]);
        if ($showCompanyName) {
            $pdf->SetXY($compX, $cyBlock);
            $pdf->SetFont($baseFont, 'B', $fs(11.5));
            $cyBlock = self::drawWrappedLines($pdf, $compX, $cyBlock, $compW, $companyName, $fs(11.5), 5.2, true, $baseFont);
            $cyBlock += 0.8;
        }
        if ($showCompanyAddress && $companyAddress !== '') {
            $pdf->SetFont($baseFont, '', $fs(9.0));
            foreach (explode("\n", str_replace(["\r\n", "\r"], "\n", $companyAddress)) as $line) {
                $cleanLine = trim($line);
                if ($cleanLine === '') {
                    continue;
                }
                $cyBlock = self::drawWrappedLines($pdf, $compX, $cyBlock, $compW, $cleanLine, $fs(9.0), 4.2, false, $baseFont);
            }
        }
        $y = max($rightY + 2.0, $drawnLogoH > 0 ? ($logoTop + $drawnLogoH + 4.0) : 16.0, $cyBlock + 2.0);

        $stampText = ($showPaidStamp && !empty($doc['isPaid']))
            ? trim((string)($doc['stampText'] ?? 'PAID'))
            : '';
        if ($stampText !== '') {
            $stampW = max(30.0, strlen($stampText) * 4.5 + 9.0);
            $stampH = 13.5;
            $cx = ($logoPlacement === 'Left') ? 172.0 : 116.0;
            $cy = ($logoPlacement === 'Left') ? max(58.0, $rightY + 14.0) : 24.5;
            if ($logoPlacement === 'Left') {
                $y = max($y, $cy + 13.5);
            }
            $bx = $cx - ($stampW / 2.0);
            $by = $cy - ($stampH / 2.0);

            $pdf->startRotation(23.0, $cx, $cy);
            $pdf->SetDrawColor(190, 30, 45);
            $pdf->SetLineWidth(0.85);
            $pdf->drawRoundedRect($bx, $by, $stampW, $stampH, 2.3);
            $pdf->SetLineWidth(0.35);
            $pdf->drawRoundedRect($bx + 1.15, $by + 1.15, $stampW - 2.3, $stampH - 2.3, 1.4);
            $pdf->SetFont($baseFont, 'B', 18.0);
            $pdf->SetTextColor(190, 30, 45);
            $pdf->SetXY($bx, $cy - 3.6);
            $pdf->Cell($stampW, 7.2, $safe(strtoupper($stampText)), 0, 0, 'C');
            $pdf->endRotation();

            $pdf->SetLineWidth(0.2);
            $pdf->SetDrawColor(85, 85, 85);
            $pdf->SetTextColor($fontRgb[0], $fontRgb[1], $fontRgb[2]);
        }

        // ---------- Party blocks (Billing / Shipping or Vendor) ----------
        $blocks = is_array($doc['blocks'] ?? null) ? $doc['blocks'] : [];
        $y += 3.0;
        if (!empty($blocks)) {
            $gap = 8.0;
            $bw = count($blocks) > 1 ? (($W - $gap) / 2.0) : $W;
            $blockBottom = $y;
            foreach ($blocks as $i => $b) {
                $bx = $M + $i * ($bw + $gap);
                $by = $y;
                $pdf->SetDrawColor(85, 85, 85);
                $pdf->SetLineWidth(0.2);
                $label = $safe($b['label'] ?? 'Address');
                $pdf->SetTextColor($fontRgb[0], $fontRgb[1], $fontRgb[2]);
                $pdf->SetFont($baseFont, '', $fs(9.0));
                $pdf->SetXY($bx, $by);
                $pdf->Cell($bw, 4.5, $label, 'B', 0, 'L');
                $by += 5.5;
                $pdf->SetFont($baseFont, 'B', $fs(10.0));
                $by = self::drawWrappedLines($pdf, $bx, $by, $bw, (string)($b['name'] ?? ''), $fs(10.0), 4.4, true, $baseFont);
                $by += 1.0;
                if (!empty($b['recipient'])) {
                    $pdf->SetFont($baseFont, '', $fs(9.0));
                    $by = self::drawWrappedLines($pdf, $bx, $by, $bw, (string)$b['recipient'], $fs(9.0), 4.2, false, $baseFont);
                }
                $pdf->SetFont($baseFont, '', $fs(9.0));
                $by = self::drawWrappedLines($pdf, $bx, $by, $bw, (string)($b['address'] ?? ''), $fs(9.0), 4.2, false, $baseFont);
                $blockBottom = max($blockBottom, $by);
            }
            $y = $blockBottom + 4.0;
        }

        // ---------- Reference line ----------
        if (!empty($doc['refValue'])) {
            $pdf->SetXY($M, $y);
            $pdf->SetTextColor($fontRgb[0], $fontRgb[1], $fontRgb[2]);
            $pdf->SetFont($baseFont, 'B', $fs(8.5));
            $pdf->Cell($W, 4.5, $safe(($doc['refLabel'] ?? 'Ref') . ': ' . $doc['refValue']), 0, 0, 'R');
            $y += 6.0;
        } else {
            $y += 2.0;
        }

        // ---------- Items table (dynamic widths from customization toggles) ----------
        $amtW = 30.0;
        $priceW = $showUnitPrice ? 30.0 : 0.0;
        $qtyW = $showQty ? 18.0 : 0.0;
        $unitW = $showMeasureUnit ? 20.0 : 0.0;
        $descW = $W - $amtW - $priceW - $qtyW - $unitW;
        $headerH = 7.5;

        $drawTableHeader = static function () use (
            $pdf, $M, $W, $descW, $unitW, $qtyW, $priceW, $amtW, $headerH,
            $schemeRgb, $schemeTextRgb, $baseFont, $fs, $safe,
            $colDescLabel, $colUnitLabel, $colQtyLabel, $colPriceLabel, $colAmountLabel,
            $showMeasureUnit, $showQty, $showUnitPrice
        ): void {
            $pdf->SetFillColor($schemeRgb[0], $schemeRgb[1], $schemeRgb[2]);
            $pdf->SetDrawColor(17, 17, 17);
            $pdf->SetTextColor($schemeTextRgb[0], $schemeTextRgb[1], $schemeTextRgb[2]);
            $pdf->SetFont($baseFont, 'B', $fs(9.0));
            $top = $pdf->GetY();
            $pdf->Rect($M, $top, $W, $headerH, 'DF');
            $cx = $M;
            $pdf->SetXY($cx + 2.0, $top + 1.8);
            $pdf->Cell($descW - 4.0, 4.0, $safe($colDescLabel), 0, 0, 'L');
            $cx += $descW;
            if ($showMeasureUnit) {
                $pdf->SetXY($cx, $top + 1.8);
                $pdf->Cell($unitW, 4.0, $safe($colUnitLabel), 0, 0, 'R');
                $cx += $unitW;
            }
            if ($showQty) {
                $pdf->SetXY($cx, $top + 1.8);
                $pdf->Cell($qtyW, 4.0, $safe($colQtyLabel), 0, 0, 'R');
                $cx += $qtyW;
            }
            if ($showUnitPrice) {
                $pdf->SetXY($cx, $top + 1.8);
                $pdf->Cell($priceW, 4.0, $safe($colPriceLabel), 0, 0, 'R');
                $cx += $priceW;
            }
            $pdf->SetXY($cx, $top + 1.8);
            $pdf->Cell($amtW - 2.0, 4.0, $safe($colAmountLabel), 0, 0, 'R');
            $pdf->SetY($top + $headerH);
        };

        if ($y + $headerH + 8 > 272.0) {
            $pdf->AddPage();
            $y = 16.0;
        }
        $pdf->SetXY($M, $y);
        $drawTableHeader();
        $pdf->SetDrawColor(17, 17, 17);
        $pdf->SetLineWidth(0.2);
        $pdf->Line($M, $pdf->GetY(), $M + $W, $pdf->GetY());

        $items = is_array($doc['items'] ?? null) ? $doc['items'] : [];
        if (empty($items)) {
            $pdf->SetFont($baseFont, '', $fs(9.0));
            $pdf->SetTextColor(120, 120, 120);
            $pdf->SetX($M + 2.0);
            $pdf->Cell($W - 4.0, 8.0, 'No line items.', 0, 1, 'C');
            $pdf->Line($M, $pdf->GetY(), $M + $W, $pdf->GetY());
        }

        foreach ($items as $it) {
            $desc = trim((string)($it['description'] ?? ''));
            if ($desc === '') {
                continue;
            }
            $discPct = max(0.0, min(100.0, (float)($it['discount_pct'] ?? 0)));
            $descText = $desc . ($discPct > 0 ? ' (' . rtrim(rtrim(number_format($discPct, 2), '0'), '.') . '% off)' : '');
            $sku = $showProductNumber ? trim((string)($it['sku'] ?? '')) : '';

            $pdf->SetFont($baseFont, 'B', $fs(9.0));
            $descLines = self::wrapText($pdf, $descText, $descW - 6.0);
            $pdf->SetFont($baseFont, '', $fs(8.0));
            $skuLines = $sku !== '' ? self::wrapText($pdf, $sku, $descW - 6.0) : [];
            $rowH = count($descLines) * 4.2 + count($skuLines) * 3.8 + 4.0;
            $rowH = max($rowH, 9.0);

            if ($pdf->GetY() + $rowH > 272.0) {
                $pdf->AddPage();
                $pdf->SetXY($M, 16.0);
                $drawTableHeader();
                $pdf->SetDrawColor(17, 17, 17);
                $pdf->Line($M, $pdf->GetY(), $M + $W, $pdf->GetY());
            }

            $top = $pdf->GetY();
            $pdf->SetTextColor($fontRgb[0], $fontRgb[1], $fontRgb[2]);
            $pdf->SetFont($baseFont, 'B', $fs(9.0));
            $ty = $top + 2.0;
            foreach ($descLines as $dl) {
                $pdf->SetXY($M + 2.0, $ty);
                $pdf->Cell($descW - 6.0, 4.2, $safe($dl), 0, 0, 'L');
                $ty += 4.2;
            }
            if (!empty($skuLines)) {
                $pdf->SetFont($baseFont, '', $fs(8.0));
                $pdf->SetTextColor(90, 90, 90);
                foreach ($skuLines as $sl) {
                    $pdf->SetXY($M + 2.0, $ty);
                    $pdf->Cell($descW - 6.0, 3.8, $safe($sl), 0, 0, 'L');
                    $ty += 3.8;
                }
                $pdf->SetTextColor($fontRgb[0], $fontRgb[1], $fontRgb[2]);
            }

            $numY = $top + 2.0;
            $pdf->SetFont($baseFont, '', $fs(9.0));
            $cx = $M + $descW;
            if ($showMeasureUnit) {
                $pk = (float)($it['pack_qty'] ?? 1);
                $pkStr = rtrim(rtrim(number_format($pk, 2), '0'), '.') . ' pk';
                $pdf->SetXY($cx, $numY);
                $pdf->Cell($unitW, 4.2, $safe($pkStr), 0, 0, 'R');
                $cx += $unitW;
            }
            if ($showQty) {
                $qty = (float)($it['qty'] ?? 0);
                $qtyStr = rtrim(rtrim(number_format($qty, 2), '0'), '.');
                $pdf->SetXY($cx, $numY);
                $pdf->Cell($qtyW, 4.2, $safe($qtyStr), 0, 0, 'R');
                $cx += $qtyW;
            }
            if ($showUnitPrice) {
                $pdf->SetXY($cx, $numY);
                $pdf->Cell($priceW, 4.2, $money($it['unit_price'] ?? 0), 0, 0, 'R');
                $cx += $priceW;
            }
            $pdf->SetXY($cx, $numY);
            $pdf->Cell($amtW - 2.0, 4.2, $money($it['amount'] ?? $it['line_total'] ?? 0), 0, 0, 'R');

            $pdf->SetY($top + $rowH);
            $pdf->SetDrawColor(221, 221, 221);
            $pdf->SetLineWidth(0.2);
            $pdf->Line($M, $pdf->GetY(), $M + $W, $pdf->GetY());
        }

        // ---------- Note & Global Document Notes ----------
        $note = trim((string)($doc['note'] ?? ''));
        if ($note !== '') {
            $pdf->Ln(4.0);
            $pdf->SetFont($baseFont, 'B', $fs(9.0));
            $pdf->SetTextColor($fontRgb[0], $fontRgb[1], $fontRgb[2]);
            $pdf->SetX($M);
            $pdf->Cell($W, 4.5, 'Note:', 0, 1, 'L');
            $pdf->SetFont($baseFont, '', $fs(9.0));
            foreach (self::wrapText($pdf, $note, $W) as $nl) {
                $pdf->SetX($M);
                $pdf->Cell($W, 4.2, $safe($nl), 0, 1, 'L');
            }
        }
        if ($globalDocNotes !== '') {
            $pdf->Ln(3.0);
            $pdf->SetFont($baseFont, '', $fs(8.8));
            $pdf->SetTextColor($fontRgb[0], $fontRgb[1], $fontRgb[2]);
            foreach (self::wrapText($pdf, $globalDocNotes, $W) as $gnl) {
                $pdf->SetX($M);
                $pdf->Cell($W, 4.0, $safe($gnl), 0, 1, 'L');
            }
        }

        // ---------- Totals box ----------
        $totY = $pdf->GetY() + 5.0;
        $discAmt = (float)($doc['discAmt'] ?? 0);
        $discRate = (float)($doc['discRate'] ?? 0);
        $creditApplied = round((float)($doc['creditApplied'] ?? 0), 2);
        $plannedCredit = round((float)($doc['plannedCredit'] ?? 0), 2);
        $amountPaid = round((float)($doc['amountPaid'] ?? 0), 2);
        $paymentTxs = [];
        foreach ((array)($doc['paymentTransactions'] ?? []) as $tx) {
            $txAmt = round((float)($tx['amount'] ?? 0), 2);
            if ($txAmt > 0.004) {
                $paymentTxs[] = [
                    'date'         => trim((string)($tx['date'] ?? '')),
                    'amount'       => $txAmt,
                    'method'       => trim((string)($tx['method'] ?? '')),
                    'trans_number' => trim((string)($tx['trans_number'] ?? '')),
                ];
            }
        }
        $totW = !empty($paymentTxs) ? 104.0 : 82.0;
        $totX = $M + $W - $totW;
        $orderTotal = round((float)($doc['total'] ?? 0), 2);
        $docTypeLower = strtolower((string)($doc['docType'] ?? ''));
        $hasSettlementRows = ($creditApplied > 0.004 || $amountPaid > 0.004 || !empty($paymentTxs));
        $hasPlannedCredit = ($plannedCredit > 0.004 && !$hasSettlementRows);

        if ($docTypeLower === 'cm') {
            $cmSubtotal = round((float)($doc['subtotal'] ?? $orderTotal), 2);
            $creditIssued = round((float)($doc['creditIssued'] ?? $orderTotal), 2);
            $creditUsed = round((float)($doc['creditUsed'] ?? 0), 2);
            $creditRemaining = isset($doc['creditRemaining'])
                ? max(0.0, round((float)$doc['creditRemaining'], 2))
                : max(0.0, round($creditIssued - $creditUsed, 2));
            $totalsRows = [];
            if ($discAmt > 0 || abs($cmSubtotal - $creditIssued) > 0.004) {
                $totalsRows[] = ['Subtotal', $money($cmSubtotal), false];
                if ($discAmt > 0) {
                    $totalsRows[] = ['Discount (' . rtrim(rtrim(number_format($discRate, 2), '0'), '.') . '%)', '-' . $money($discAmt), false];
                }
            }
            $totalsRows[] = ['Total Credit Issued', $money($creditIssued), false];
            if ($creditUsed > 0.004) {
                $totalsRows[] = ['Less: Applied to Invoices', '-' . $money($creditUsed), false];
            }
            $totalsRows[] = ['Credit Remaining', $money($creditRemaining), true];
        } else {
            $totalsRows = [
                ['Subtotal', $money($doc['subtotal'] ?? 0), false],
            ];
            if ($discAmt > 0) {
                $totalsRows[] = ['Discount (' . rtrim(rtrim(number_format($discRate, 2), '0'), '.') . '%)', '-' . $money($discAmt), false];
            }
            if ($hasSettlementRows) {
                $totalsRows[] = ['Invoice Total', $money($orderTotal), false];
                if ($creditApplied > 0.004) {
                    $totalsRows[] = ['Less: Store Credit Applied', '-' . $money($creditApplied), false];
                }
                if (!empty($paymentTxs)) {
                    $txSum = 0.0;
                    foreach ($paymentTxs as $tx) {
                        $txSum = round($txSum + $tx['amount'], 2);
                        $detailParts = [];
                        if ($tx['date'] !== '' && $tx['date'] !== '--') {
                            $detailParts[] = $tx['date'];
                        }
                        $refParts = [];
                        if ($tx['method'] !== '') {
                            $refParts[] = $tx['method'];
                        }
                        if ($tx['trans_number'] !== '') {
                            $refParts[] = '#' . $tx['trans_number'];
                        }
                        if (!empty($refParts)) {
                            $detailParts[] = implode(' ', $refParts);
                        }
                        $txLabel = 'Payment' . (!empty($detailParts) ? ' (' . implode(' - ', $detailParts) . ')' : '');
                        $totalsRows[] = [$txLabel, '-' . $money($tx['amount']), false];
                    }
                    $unitemized = round($amountPaid - $txSum, 2);
                    if ($unitemized > 0.004) {
                        $totalsRows[] = ['Other Payment Applied', '-' . $money($unitemized), false];
                    }
                } elseif ($amountPaid > 0.004) {
                    $totalsRows[] = ['Payments Applied', '-' . $money($amountPaid), false];
                }
                $balDue = isset($doc['balanceDue'])
                    ? max(0.0, round((float)$doc['balanceDue'], 2))
                    : max(0.0, round($orderTotal - $creditApplied - $amountPaid, 2));
                $totalsRows[] = ['Balance Due', $money($balDue), true];
            } elseif ($hasPlannedCredit) {
                $totalsRows[] = ['Order Total', $money($orderTotal), false];
                $totalsRows[] = ['Less: Planned Store Credit', '-' . $money($plannedCredit), false];
                $estBal = max(0.0, round($orderTotal - $plannedCredit, 2));
                $totalsRows[] = ['Est. Balance Due', $money($estBal), true];
            } else {
                $totalsRows[] = ['Total', $money($orderTotal), true];
            }
        }

        $estTotH = (count($totalsRows) * 6.0) + 8.0;
        if ($totY + $estTotH > 266.0) {
            $pdf->AddPage();
            $pdf->SetXY($M, 16.0);
            $totY = 20.0;
        }

        $pdf->SetDrawColor(200, 200, 200);
        $pdf->SetLineWidth(0.2);
        $ty = $totY;
        foreach ($totalsRows as [$lbl, $val, $grand]) {
            $h = $grand ? 7.0 : 5.5;
            if ($grand) {
                $pdf->SetFillColor($schemeRgb[0], $schemeRgb[1], $schemeRgb[2]);
                $pdf->Rect($totX, $ty, $totW, $h, 'DF');
                $pdf->SetTextColor($schemeTextRgb[0], $schemeTextRgb[1], $schemeTextRgb[2]);
            } else {
                $pdf->SetTextColor($fontRgb[0], $fontRgb[1], $fontRgb[2]);
            }
            $pdf->SetXY($totX + 3.0, $ty + 1.2);
            $pdf->SetFont($baseFont, $grand ? 'B' : '', $grand ? $fs(10.0) : $fs(8.6));
            $pdf->Cell($totW - 28.0, 4.5, $safe($lbl), 0, 0, 'L');
            $pdf->SetXY($totX + 3.0, $ty + 1.2);
            $pdf->Cell($totW - 6.0, 4.5, $safe($val), 0, 0, 'R');
            $ty += $h;
        }
        $pdf->Rect($totX, $totY, $totW, $ty - $totY, 'D');
        $pdf->SetY($ty + 4.0);

        // ---------- Footer ----------
        if ($showFooter && $footerText !== '') {
            $footY = max($pdf->GetY() + 6.0, 250.0);
            if ($footY > 256.0) {
                $footY = 256.0;
            }
            $pdf->SetDrawColor(210, 210, 210);
            $pdf->SetLineWidth(0.2);
            $pdf->Line($M, $footY, $M + $W, $footY);
            $pdf->SetXY($M, $footY + 3.0);
            $pdf->SetFont($baseFont, '', $fs(8.0));
            $pdf->SetTextColor(90, 90, 90);
            $pdf->MultiCell($W, 3.8, $safe($footerText), 0, 'C');
        }

        return (string)$pdf->Output('S');
    }

    /**
     * Wrap text into lines that fit within $w using the current font.
     */
    private static function wrapText(\FPDF $pdf, string $text, float $w): array
    {
        $text = str_replace(["\r\n", "\r"], "\n", (string)$text);
        $lines = [];
        foreach (explode("\n", $text) as $para) {
            $para = trim($para);
            if ($para === '') {
                $lines[] = '';
                continue;
            }
            $cur = '';
            foreach (preg_split('/\s+/', $para) ?: [] as $word) {
                $test = $cur === '' ? $word : $cur . ' ' . $word;
                if ($pdf->GetStringWidth($test) <= $w || $cur === '') {
                    $cur = $test;
                } else {
                    $lines[] = $cur;
                    $cur = $word;
                }
            }
            if ($cur !== '') {
                $lines[] = $cur;
            }
        }
        return $lines === [] ? [''] : $lines;
    }

    /**
     * Draw wrapped text lines starting at ($x, $y); returns the Y after the last line.
     */
    private static function drawWrappedLines(\FPDF $pdf, float $x, float $y, float $w, string $text, float $size, float $lineH, bool $bold = false, string $font = 'Helvetica'): float
    {
        if (trim($text) === '') {
            return $y;
        }
        $pdf->SetFont($font, $bold ? 'B' : '', $size);
        foreach (self::wrapText($pdf, $text, $w) as $line) {
            $pdf->SetXY($x, $y);
            $pdf->Cell($w, $lineH, self::sanitizeFpdfText($line), 0, 0, 'L');
            $y += $lineH;
        }
        return $y;
    }

    /**
     * Branded CC Charge Receipt / Manual Authorization PDF for pharmacy emailing & audit.
     */
    public static function buildManualAuthReceiptPdf(array $data): string
    {
        $pdf = self::createMgpLetterPdf();
        $safe = static fn($v) => self::sanitizeFpdfText((string)$v);
        $money = static fn($v) => '$' . number_format((float)$v, 2);

        $M = 14.0;
        $W = 215.9 - (2 * $M);
        $pdf->SetMargins($M, 14.0, $M);
        $pdf->SetAutoPageBreak(false);
        $payMethodUpper = strtoupper(trim((string)($data['payment_method'] ?? 'CREDIT CARD')));
        $isCcReceipt = ($payMethodUpper === 'CREDIT CARD');
        $receiptPrefix = $isCcReceipt ? 'CC' : 'ACH';
        $receiptHeading = $isCcReceipt ? 'CREDIT CARD CHARGE RECEIPT' : 'ACH / BANK CHARGE RECEIPT';
        $pdf->SetTitle($safe("{$receiptPrefix} Charge Receipt - " . ($data['inv_number'] ?? 'Manual Auth')));
        $pdf->AddPage();

        $company = is_array($data['company'] ?? null) ? $data['company'] : [];
        $companyName = trim((string)($company['company_name'] ?? '')) ?: 'Medical General Products, LLC';
        $companySingleAddr = !empty($company)
            ? CompanySettingsService::formatSingleLineAddress($company)
            : '7211 Austin Street, Forest Hills, NY 11375';
        $companyContact = !empty($company)
            ? CompanySettingsService::formatContactLine($company, false)
            : 'Phone: (888) 803-6975  |  www.mgpwholesale.com';
        $companySubline = implode('  |  ', array_filter([$companySingleAddr, $companyContact], static fn($v) => $v !== ''));
        $companyPhone = trim((string)($company['phone'] ?? '')) ?: '(888) 803-6975';
        $logoPath = !empty($company['logo_path']) && is_file((string)$company['logo_path'])
            ? (string)$company['logo_path']
            : null;

        // Header
        $logoDims = self::drawCompanyLogo($pdf, $logoPath, $M, 12.0, 36.0, 27.0, 'Helvetica', $companyName);
        $pdf->SetXY($M, 13.0);
        $pdf->SetFont('Helvetica', 'B', 15.0);
        $pdf->SetTextColor(17, 24, 39);
        $pdf->Cell($W, 7.0, $receiptHeading, 0, 0, 'R');
        $pdf->SetXY($M, 20.5);
        $pdf->SetFont('Helvetica', 'B', 10.0);
        $pdf->SetTextColor(79, 70, 229);
        $pdf->Cell($W, 5.0, 'MANUAL AUTHORIZATION CONFIRMATION', 0, 0, 'R');
        $pdf->SetXY($M, 26.5);
        $pdf->SetFont('Helvetica', '', 9.5);
        $pdf->SetTextColor(55, 65, 81);
        $pdf->Cell($W, 4.5, 'Date: ' . $safe($data['date'] ?? date('Y-m-d')), 0, 0, 'R');
        $pdf->SetXY($M, 31.5);
        $pdf->Cell($W, 4.5, 'Status: ' . $safe(strtoupper((string)($data['status'] ?? 'PAID'))), 0, 0, 'R');

        $y = $logoDims['h'] > 0 ? max(40.0, 12.0 + $logoDims['h'] + 4.0) : 40.0;
        $pdf->SetFont('Helvetica', 'B', 10.5);
        $pdf->SetTextColor(17, 24, 39);
        $pdf->SetXY($M, $y);
        $pdf->Cell($W, 5.0, $safe($companyName), 0, 1, 'L');
        if ($companySubline !== '') {
            $pdf->SetFont('Helvetica', '', 8.8);
            $pdf->SetTextColor(75, 85, 99);
            $pdf->SetX($M);
            $pdf->Cell($W, 4.2, $safe($companySubline), 0, 1, 'L');
        }

        $y = $pdf->GetY() + 5.0;

        // Status stamp when PAID
        $statusUpper = strtoupper(trim((string)($data['status'] ?? '')));
        if (in_array($statusUpper, ['PAID', 'PAID IN ONE UP', 'WEBSITE PAID', 'PAYLINK PAID', 'APPROVED'], true)) {
            $cx = 172.0;
            $cy = 51.0;
            $pdf->startRotation(16.0, $cx, $cy);
            $pdf->SetDrawColor(16, 185, 129);
            $pdf->SetLineWidth(0.75);
            $pdf->drawRoundedRect($cx - 18.0, $cy - 6.0, 36.0, 12.0, 2.0);
            $pdf->SetFont('Helvetica', 'B', 13.0);
            $pdf->SetTextColor(5, 150, 105);
            $pdf->SetXY($cx - 18.0, $cy - 3.2);
            $pdf->Cell(36.0, 6.4, 'APPROVED', 0, 0, 'C');
            $pdf->endRotation();
            $pdf->SetLineWidth(0.2);
        }

        // Section 1: Pharmacy / Customer & Payment Card side-by-side
        $gap = 6.0;
        $halfW = ($W - $gap) / 2.0;
        $yLeft = self::drawKvSection($pdf, $M, $y, $halfW, 'PHARMACY / CUSTOMER DETAILS', [
            ['Pharmacy Name', (string)($data['customer_name'] ?? '—')],
            ['Customer No.', (string)($data['customer_no'] ?? '—')],
            ['Registered Email', (string)($data['customer_email'] ?? '—')],
            ['Billing Address', (string)($data['billing_address'] ?? '—')],
        ]);
        $last4 = trim((string)($data['card_last4'] ?? ''));
        $masked = $last4 !== '' ? ($isCcReceipt ? ('**** **** **** ' . $last4) : ('****' . $last4)) : 'N/A';
        $methodDetails = [
            ['Mode of Payment', (string)($data['payment_method'] ?? 'CREDIT CARD')],
            [$isCcReceipt ? 'Cardholder' : 'Account / Bank', (string)($data['card_name'] ?? '—')],
            [$isCcReceipt ? 'Card #' : 'Account #', $masked],
        ];
        if ($isCcReceipt) {
            $methodDetails[] = ['Expiration', (string)($data['expiration'] ?? '—')];
        }
        $yRight = self::drawKvSection($pdf, $M + $halfW + $gap, $y, $halfW, 'PAYMENT METHOD DETAILS', $methodDetails);
        $y = max($yLeft, $yRight) + 6.0;

        // Section 2: Charge Summary Table
        $pdf->SetFillColor(238, 242, 255);
        $pdf->SetDrawColor(199, 210, 254);
        $pdf->SetTextColor(49, 46, 129);
        $pdf->SetFont('Helvetica', 'B', 9.0);
        $pdf->Rect($M, $y, $W, 7.5, 'DF');
        $pdf->SetXY($M + 3.0, $y + 1.8);
        $pdf->Cell(38.0, 4.0, 'Invoice #', 0, 0, 'L');
        $pdf->Cell(42.0, 4.0, 'Authorization Code', 0, 0, 'L');
        $pdf->Cell(42.0, 4.0, 'Transaction #', 0, 0, 'L');
        $pdf->Cell(34.0, 4.0, 'Authorized By', 0, 0, 'L');
        $pdf->Cell($W - 162.0, 4.0, 'Amount Charged', 0, 0, 'R');
        $y += 7.5;

        $pdf->SetDrawColor(203, 213, 225);
        $pdf->SetTextColor(17, 24, 39);
        $pdf->SetFont('Helvetica', 'B', 9.5);
        $pdf->Rect($M, $y, $W, 10.5, 'D');
        $pdf->SetXY($M + 3.0, $y + 3.0);
        $pdf->Cell(38.0, 4.5, $safe((string)($data['inv_number'] ?? '—')), 0, 0, 'L');
        $pdf->SetFont('Helvetica', '', 9.2);
        $pdf->Cell(42.0, 4.5, $safe((string)($data['auth_code'] ?? '—')), 0, 0, 'L');
        $pdf->Cell(42.0, 4.5, $safe((string)($data['trans_number'] ?? '—')), 0, 0, 'L');
        $pdf->Cell(34.0, 4.5, $safe((string)($data['authorized_by'] ?? '—')), 0, 0, 'L');
        $pdf->SetFont('Helvetica', 'B', 10.5);
        $pdf->Cell($W - 162.0, 4.5, $money($data['amount'] ?? 0), 0, 0, 'R');
        $y += 16.0;

        // Notes & Audit metadata
        $metaY = self::drawKvSection($pdf, $M, $y, $W, 'AUTHORIZATION & PROCESSING NOTES', [
            ['Processed By', (string)($data['processed_by'] ?? 'Accounting')],
            ['Record ID', !empty($data['proc_trackerid']) ? ('#' . (int)$data['proc_trackerid']) : '—'],
            ['Notes', trim((string)($data['notes'] ?? '')) !== '' ? (string)$data['notes'] : 'No additional notes.'],
        ]);
        $y = $metaY + 8.0;

        // Footer
        $footY = max($y, 246.0);
        $pdf->SetDrawColor(210, 210, 210);
        $pdf->Line($M, $footY, $M + $W, $footY);
        $pdf->SetXY($M, $footY + 3.5);
        $pdf->SetFont('Helvetica', '', 8.2);
        $pdf->SetTextColor(100, 116, 139);
        $inquirySuffix = $companyPhone !== '' ? " at {$companyPhone}" : '';
        $pdf->MultiCell($W, 4.0, $safe("Thank you for your business!\nFor billing inquiries, contact {$companyName}{$inquirySuffix}."), 0, 'C');

        return (string)$pdf->Output('S');
    }

    /**
     * Structured Payment Authorization Form + Payment Mode Register PDF (2 pages).
     */
    public static function buildPaymentAuthorizationFormPdf(array $data): string
    {
        $pdf = self::createMgpLetterPdf();
        $safe = static fn($v) => self::sanitizeFpdfText((string)$v);

        $M = 12.0;
        $W = 215.9 - (2 * $M); // 191.9 mm
        $pdf->SetMargins($M, 10.0, $M);
        $pdf->SetAutoPageBreak(false);
        $pdf->SetTitle($safe('Payment Authorization Form - ' . ($data['customer_name'] ?? 'Customer')));

        $company = is_array($data['company'] ?? null) ? $data['company'] : [];
        $companyName = trim((string)($company['company_name'] ?? '')) ?: 'Medical General Products, LLC';
        $companySingleAddr = !empty($company)
            ? CompanySettingsService::formatSingleLineAddress($company)
            : '7211 Austin Street, Forest Hills, NY 11375';
        $companyEmail = trim((string)($company['email'] ?? '')) ?: 'mgp.accg@gmail.com';
        $companyPhone = trim((string)($company['phone'] ?? '')) ?: '888-803-6975';
        $companyFax = trim((string)($company['fax'] ?? '')) ?: '917-512-6124';
        $companyWebsite = trim((string)($company['website'] ?? '')) ?: 'www.mgpwholesale.com';
        $logoPath = !empty($company['logo_path']) && is_file((string)$company['logo_path'])
            ? (string)$company['logo_path']
            : null;
        if ($logoPath === null) {
            foreach ([
                dirname(__DIR__, 2) . '/public/pics/mgp-clear.png',
                dirname(__DIR__, 2) . '/frontend/public/pics/mgp-clearbg1.png',
            ] as $fallbackLogo) {
                if (is_file($fallbackLogo)) {
                    $logoPath = $fallbackLogo;
                    break;
                }
            }
        }

        // Helper: draw underlined labeled field
        $drawField = static function (float $x, float $y, float $totalW, string $label, string $value, float $labelW = 0.0) use ($pdf, $safe): void {
            $pdf->SetFont('Helvetica', 'B', 8.2);
            $pdf->SetTextColor(15, 23, 42);
            $lw = $labelW > 0 ? $labelW : ($pdf->GetStringWidth($safe($label)) + 1.5);
            $pdf->SetXY($x, $y);
            $pdf->Cell($lw, 4.2, $safe($label), 0, 0, 'L');
            $lineX = $x + $lw;
            $lineW = max(10.0, $totalW - $lw);
            $pdf->SetDrawColor(51, 65, 85);
            $pdf->SetLineWidth(0.25);
            $pdf->Line($lineX, $y + 4.1, $lineX + $lineW, $y + 4.1);
            if (trim($value) !== '') {
                $pdf->SetFont('Helvetica', '', 8.2);
                $pdf->SetTextColor(30, 41, 59);
                $pdf->SetXY($lineX + 1.0, $y - 0.2);
                $pdf->Cell($lineW - 2.0, 4.2, $safe(self::truncateToWidth($pdf, $value, $lineW - 2.0)), 0, 0, 'L');
            }
        };

        // Helper: draw checkbox
        $drawCheckbox = static function (float $x, float $y, bool $checked, float $size = 3.5) use ($pdf): void {
            $pdf->SetDrawColor(30, 41, 59);
            $pdf->SetLineWidth(0.3);
            $pdf->Rect($x, $y, $size, $size, 'D');
            if ($checked) {
                $pdf->SetLineWidth(0.45);
                $pdf->Line($x + 0.6, $y + ($size * 0.55), $x + ($size * 0.42), $y + $size - 0.6);
                $pdf->Line($x + ($size * 0.42), $y + $size - 0.6, $x + $size - 0.5, $y + 0.6);
                $pdf->SetLineWidth(0.25);
            }
        };

        $shipParts = self::parseUsAddressParts(
            (string)($data['shipping_address'] ?? ''),
            (string)($data['shipping_city'] ?? ''),
            (string)($data['shipping_state'] ?? ''),
            (string)($data['shipping_zip'] ?? '')
        );
        $ccBillParts = self::parseUsAddressParts((string)($data['cc_billing_address'] ?? ''));
        $achBillParts = self::parseUsAddressParts((string)($data['bank_billing_address'] ?? ''));

        $mop = strtoupper(trim((string)($data['modeofpayment'] ?? 'CREDIT CARD')));
        $isCc = $mop === 'CREDIT CARD';
        $isAch = $mop === 'ACH' || !$isCc;
        $dateStr = trim((string)($data['payment_date'] ?? ''));
        if ($dateStr === '') {
            $dateStr = date('m/d/Y');
        }

        // ==================================================================
        // PAGE 1: PAYMENT AUTHORIZATION FORM
        // ==================================================================
        $pdf->AddPage();

        self::drawCompanyLogo($pdf, $logoPath, $M, 10.0, 34.0, 22.0, 'Helvetica', $companyName);
        $pdf->SetXY($M + 40.0, 10.5);
        $pdf->SetFont('Helvetica', 'B', 13.0);
        $pdf->SetTextColor(220, 38, 38);
        $pdf->Cell($W - 40.0, 5.2, $safe($companyName), 0, 0, 'R');

        $pdf->SetFont('Helvetica', 'B', 8.0);
        $pdf->SetTextColor(30, 41, 59);
        $pdf->SetXY($M + 40.0, 16.0);
        $pdf->Cell($W - 40.0, 3.8, $safe($companySingleAddr), 0, 0, 'R');
        $pdf->SetXY($M + 40.0, 19.8);
        $pdf->Cell($W - 40.0, 3.8, $safe($companyEmail), 0, 0, 'R');
        $pdf->SetXY($M + 40.0, 23.6);
        $pdf->Cell($W - 40.0, 3.8, $safe("TO: {$companyPhone}  |  Fax: {$companyFax}"), 0, 0, 'R');
        $pdf->SetXY($M + 40.0, 27.4);
        $pdf->Cell($W - 40.0, 3.8, $safe("Website: {$companyWebsite}"), 0, 0, 'R');

        $pdf->SetXY($M, 35.0);
        $pdf->SetFont('Helvetica', 'B', 14.5);
        $pdf->SetTextColor(15, 23, 42);
        $pdf->Cell($W, 6.5, 'PAYMENT AUTHORIZATION FORM', 0, 0, 'C');

        // Box 1: Pharmacy / Customer Information
        $b1Y = 43.5;
        $b1H = 36.0;
        $pdf->SetDrawColor(30, 41, 59);
        $pdf->SetLineWidth(0.35);
        $pdf->Rect($M, $b1Y, $W, $b1H, 'D');

        $drawField($M + 3.0, $b1Y + 2.5, 90.0, 'Pharmacy Name:', (string)($data['customer_name'] ?? ''));
        $drawField($M + 95.0, $b1Y + 2.5, 48.0, 'Customer No.', (string)($data['customer_no'] ?? ''));
        $drawField($M + 145.0, $b1Y + 2.5, $W - 148.0, 'Date:', $dateStr);

        $drawField($M + 3.0, $b1Y + 9.2, $W - 6.0, 'Shipping Address:', $shipParts['street']);
        $drawField($M + 3.0, $b1Y + 15.9, 86.0, 'City:', $shipParts['city']);
        $drawField($M + 91.0, $b1Y + 15.9, 52.0, 'State:', $shipParts['state']);
        $drawField($M + 145.0, $b1Y + 15.9, $W - 148.0, 'Zip:', $shipParts['zip']);

        $drawField($M + 3.0, $b1Y + 22.6, 86.0, 'Phone:', (string)($data['customer_phone'] ?? ''));
        $drawField($M + 91.0, $b1Y + 22.6, $W - 94.0, 'Fax:', (string)($data['customer_fax'] ?? ''));

        $drawField($M + 3.0, $b1Y + 29.3, 86.0, 'Contact Person:', (string)($data['customer_contact'] ?? ''));
        $drawField($M + 91.0, $b1Y + 29.3, $W - 94.0, 'Email:', (string)($data['customer_email'] ?? ''));

        $ccRaw = $isCc ? trim((string)($data['cc_num'] ?? '')) : '';
        if ($isCc && $ccRaw === '' && !empty($data['last4'])) {
            $ccRaw = '**** **** **** ' . $data['last4'];
        }
        $achRaw = $isAch ? trim((string)($data['acc_num'] ?? '')) : '';
        if ($isAch && $achRaw === '' && !empty($data['last4'])) {
            $achRaw = '****' . $data['last4'];
        }

        if ($isCc) {
            // Box 2: Credit Card Information
            $b2Y = 82.5;
            $b2H = 46.5;
            $pdf->SetLineWidth(0.35);
            $pdf->Rect($M, $b2Y, $W, $b2H, 'D');
            $pdf->SetXY($M + 3.0, $b2Y + 2.0);
            $pdf->SetFont('Helvetica', 'B', 9.0);
            $pdf->SetTextColor(15, 23, 42);
            $pdf->Cell($W - 6.0, 4.5, 'Credit Card Information', 0, 0, 'L');

            $brand = self::detectCardBrand($ccRaw);
            $brands = [
                ['MASTER CARD', $M + 8.0],
                ['VISA', $M + 64.0],
                ['AMEX', $M + 108.0],
                ['DISCOVER', $M + 152.0],
            ];
            $pdf->SetFont('Helvetica', 'B', 8.0);
            foreach ($brands as [$bLabel, $bx]) {
                $drawCheckbox($bx, $b2Y + 7.8, $brand === $bLabel, 3.6);
                $pdf->SetXY($bx + 5.0, $b2Y + 7.6);
                $pdf->Cell(34.0, 4.0, $bLabel, 0, 0, 'L');
            }

            $drawField($M + 3.0, $b2Y + 14.0, 86.0, 'Number:', $ccRaw);
            $drawField($M + 91.0, $b2Y + 14.0, 52.0, 'Exp. Date:', (string)($data['expiration'] ?? ''));
            $drawField($M + 145.0, $b2Y + 14.0, $W - 148.0, 'CVV:', '');

            $drawField($M + 3.0, $b2Y + 20.8, $W - 6.0, 'Name as it appears on the Card:', (string)($data['card_name'] ?? ''));
            $drawField($M + 3.0, $b2Y + 27.6, $W - 6.0, 'Billing Address:', $ccBillParts['street']);
            $drawField($M + 3.0, $b2Y + 34.4, 86.0, 'City:', $ccBillParts['city']);
            $drawField($M + 91.0, $b2Y + 34.4, 52.0, 'State:', $ccBillParts['state']);
            $drawField($M + 145.0, $b2Y + 34.4, $W - 148.0, 'Zip:', $ccBillParts['zip']);

            $nextSectionY = $b2Y + $b2H + 3.0;
        } else {
            // Box 3: ACH Information
            $b3Y = 82.5;
            $b3H = 35.5;
            $pdf->SetLineWidth(0.35);
            $pdf->Rect($M, $b3Y, $W, $b3H, 'D');
            $pdf->SetXY($M + 3.0, $b3Y + 2.0);
            $pdf->SetFont('Helvetica', 'B', 9.0);
            $pdf->SetTextColor(15, 23, 42);
            $pdf->Cell($W - 6.0, 4.5, 'ACH Information', 0, 0, 'L');

            $drawField($M + 3.0, $b3Y + 8.0, $W - 6.0, 'Name on the Account:', (string)($data['name_on_bank'] ?? ''));
            $drawField($M + 3.0, $b3Y + 14.7, 74.0, 'Bank Name:', (string)($data['bank_name'] ?? ''));
            $drawField($M + 79.0, $b3Y + 14.7, 56.0, 'Account No.', $achRaw);
            $drawField($M + 137.0, $b3Y + 14.7, $W - 140.0, 'Routing No.', (string)($data['routing_number'] ?? ''));
            $drawField($M + 3.0, $b3Y + 21.4, $W - 6.0, 'Bank Address:', $achBillParts['street']);
            $drawField($M + 3.0, $b3Y + 28.1, 86.0, 'City:', $achBillParts['city']);
            $drawField($M + 91.0, $b3Y + 28.1, 52.0, 'State:', $achBillParts['state']);
            $drawField($M + 145.0, $b3Y + 28.1, $W - 148.0, 'Zip:', $achBillParts['zip']);

            $nextSectionY = $b3Y + $b3H + 3.0;
        }

        // Box 4: Payment Terms
        $b4X = $M + 18.0;
        $b4W = $W - 36.0;
        $b4Y = $nextSectionY;
        $b4H = 22.0;
        $pdf->SetLineWidth(0.35);
        $pdf->Rect($b4X, $b4Y, $b4W, $b4H, 'D');
        $pdf->SetXY($b4X, $b4Y + 1.5);
        $pdf->SetFont('Helvetica', 'B', 9.5);
        $pdf->Cell($b4W, 4.5, 'Payment Terms', 0, 0, 'C');

        $termsNorm = strtoupper(trim((string)($data['payment_terms'] ?? '')));
        $isCod = $termsNorm === 'COD';
        $isNet15 = $termsNorm === 'NET 15' || $termsNorm === 'NET15';
        $isOther = $termsNorm !== '' && !$isCod && !$isNet15;

        $drawCheckbox($b4X + 6.0, $b4Y + 7.2, $isCod, 3.6);
        $pdf->SetFont('Helvetica', 'B', 8.2);
        $pdf->SetXY($b4X + 10.8, $b4Y + 7.0);
        $pdf->Cell(25.0, 4.0, 'COD', 0, 0, 'L');
        $pdf->SetFont('Helvetica', 'BI', 6.4);
        $pdf->SetXY($b4X + 6.0, $b4Y + 11.8);
        $pdf->MultiCell(38.0, 2.8, "payment is made at\nthe time the goods\nare delivered", 0, 'L');

        $drawCheckbox($b4X + 56.0, $b4Y + 7.2, $isNet15, 3.6);
        $pdf->SetFont('Helvetica', 'B', 8.2);
        $pdf->SetXY($b4X + 60.8, $b4Y + 7.0);
        $pdf->Cell(25.0, 4.0, 'Net 15', 0, 0, 'L');
        $pdf->SetFont('Helvetica', 'BI', 6.4);
        $pdf->SetXY($b4X + 56.0, $b4Y + 11.8);
        $pdf->MultiCell(40.0, 2.8, "payment is due 15\ndays after the invoice\ndate", 0, 'L');

        $drawCheckbox($b4X + 108.0, $b4Y + 7.2, $isOther, 3.6);
        $drawField($b4X + 112.5, $b4Y + 7.0, 34.0, 'Other:', $isOther ? $termsNorm : '');
        $pdf->SetFont('Helvetica', 'BI', 6.4);
        $pdf->SetXY($b4X + 108.0, $b4Y + 11.8);
        $pdf->Cell(38.0, 3.0, 'upon confirmation', 0, 0, 'L');

        // Box 5: Authorization & Signature
        $b5Y = $b4Y + $b4H + 3.0;
        $b5H = 38.0;
        $pdf->SetLineWidth(0.35);
        $pdf->Rect($M, $b5Y, $W, $b5H, 'D');
        $pdf->SetXY($M + 3.0, $b5Y + 2.5);
        $pdf->SetFont('Helvetica', 'B', 8.4);
        $pdf->SetTextColor(15, 23, 42);
        $authTarget = $isCc ? 'Credit Card' : 'ACH/Bank Account';
        $pdf->MultiCell(
            $W - 6.0,
            4.0,
            $safe("I HEREBY AUTHORIZE, {$companyName} to charge my {$authTarget} for the payment of invoices or orders/purchases made. By signing this authorization, I acknowledge that I have read and agreed to all the above information."),
            0,
            'L'
        );

        $drawField($M + 3.0, $b5Y + 21.0, 102.0, 'Signature:', '');
        $drawField($M + 108.0, $b5Y + 21.0, $W - 111.0, 'Date:', $dateStr);
        $drawField($M + 3.0, $b5Y + 29.0, 102.0, 'Print Name:', (string)($data['customer_contact'] ?? ''));

        // Footer
        $fY = $b5Y + $b5H + 4.0;
        $pdf->SetXY($M, $fY);
        $pdf->SetFont('Helvetica', 'B', 8.5);
        $pdf->SetTextColor(15, 23, 42);
        $pdf->Cell($W, 4.2, 'Please complete and return by Fax or mail to:', 0, 1, 'L');
        $pdf->SetX($M);
        $pdf->SetFont('Helvetica', 'B', 8.0);
        $pdf->Cell($W, 3.8, $safe($companyName), 0, 1, 'L');
        $pdf->SetFont('Helvetica', '', 7.8);
        $pdf->SetX($M);
        $pdf->Cell($W, 3.6, $safe($companySingleAddr), 0, 1, 'L');
        $pdf->SetX($M);
        $pdf->Cell($W, 3.6, $safe("Phone: {$companyPhone}  |  Fax: {$companyFax}"), 0, 1, 'L');
        $pdf->SetX($M);
        $pdf->Cell($W, 3.6, $safe("Email: {$companyEmail}"), 0, 1, 'L');

        // ==================================================================
        // PAGE 2: PAYMENT MODE REGISTER
        // ==================================================================
        $pdf->AddPage();

        self::drawCompanyLogo($pdf, $logoPath, $M, 10.0, 30.0, 20.0, 'Helvetica', $companyName);
        $pdf->SetXY($M + 36.0, 12.0);
        $pdf->SetFont('Helvetica', 'B', 17.0);
        $pdf->SetTextColor(15, 23, 42);
        $pdf->Cell($W - 36.0, 8.0, 'PAYMENT MODE REGISTER', 0, 0, 'C');

        $pdf->SetFillColor(15, 23, 42);
        $pdf->Rect($M + 36.0, 23.8, 1.6, 1.6, 'F');
        $pdf->SetDrawColor(15, 23, 42);
        $pdf->SetLineWidth(0.35);
        $pdf->Line($M + 37.6, 24.6, $M + $W, 24.6);

        // Customer info lines
        $drawField($M, 32.0, $W, 'Customer Name:', (string)($data['customer_name'] ?? ''));
        $drawField($M, 38.0, 92.0, 'Shipping Address:', $shipParts['street']);
        $drawField($M + 94.0, 38.0, 50.0, 'City:', $shipParts['city']);
        $drawField($M + 146.0, 38.0, $W - 146.0, 'State / Zip:', trim($shipParts['state'] . ($shipParts['zip'] !== '' ? ' ' . $shipParts['zip'] : '')));
        $drawField($M, 44.0, 62.0, 'Phone Number:', (string)($data['customer_phone'] ?? ''));
        $drawField($M + 64.0, 44.0, 54.0, 'Fax Number:', (string)($data['customer_fax'] ?? ''));
        $drawField($M + 120.0, 44.0, $W - 120.0, 'Email:', (string)($data['customer_email'] ?? ''));

        $ccRows = is_array($data['register_cc_rows'] ?? null) ? $data['register_cc_rows'] : [];
        if (empty($ccRows) && $isCc && ($ccRaw !== '' || !empty($data['card_name']))) {
            $ccRows[] = [
                'date'            => $dateStr,
                'cc_num'          => $ccRaw,
                'expiration'      => (string)($data['expiration'] ?? ''),
                'cvv'             => '',
                'card_name'       => (string)($data['card_name'] ?? ''),
                'billing_address' => (string)($data['cc_billing_address'] ?? ''),
            ];
        }

        $achRows = is_array($data['register_ach_rows'] ?? null) ? $data['register_ach_rows'] : [];
        if (empty($achRows) && $isAch && ($achRaw !== '' || !empty($data['routing_number']) || !empty($data['bank_name']))) {
            $achRows[] = [
                'date'            => $dateStr,
                'routing_number'  => (string)($data['routing_number'] ?? ''),
                'acc_num'         => $achRaw,
                'bank_name'       => (string)($data['bank_name'] ?? ''),
                'name_on_bank'    => (string)($data['name_on_bank'] ?? ''),
                'billing_address' => (string)($data['bank_billing_address'] ?? ''),
            ];
        }

        $shipNorm = strtoupper(preg_replace('/\s+/', ' ', trim((string)($data['shipping_address'] ?? ''))));

        // Table 1: Credit Cards (9 rows)
        $drawRegisterTable = static function (
            float $startY,
            array $cols,
            array $rowsData,
            callable $mapRow
        ) use ($pdf, $M, $safe, $drawCheckbox, $shipNorm): float {
            $hdrH = 11.0;
            $rowH = 8.6;
            $curX = $M;
            $pdf->SetDrawColor(15, 23, 42);
            $pdf->SetLineWidth(0.3);
            foreach ($cols as $col) {
                $pdf->Rect($curX, $startY, $col['w'], $hdrH, 'D');
                $pdf->SetFont('Helvetica', 'B', 8.0);
                $pdf->SetTextColor(15, 23, 42);
                if (!empty($col['sub'])) {
                    $pdf->SetXY($curX + 1.0, $startY + 1.6);
                    $pdf->Cell($col['w'] - 2.0, 4.0, $safe($col['label']), 0, 0, 'C');
                    $pdf->SetFont('Helvetica', 'B', 6.2);
                    $pdf->SetXY($curX + 1.0, $startY + 5.8);
                    $pdf->Cell($col['w'] - 2.0, 3.6, $safe($col['sub']), 0, 0, 'C');
                } else {
                    $lines = explode("\n", $col['label']);
                    if (count($lines) > 1) {
                        $pdf->SetXY($curX + 1.0, $startY + 1.8);
                        $pdf->MultiCell($col['w'] - 2.0, 3.8, $safe($col['label']), 0, 'C');
                    } else {
                        $pdf->SetXY($curX + 1.0, $startY + 3.5);
                        $pdf->Cell($col['w'] - 2.0, 4.0, $safe($col['label']), 0, 0, 'C');
                    }
                }
                $curX += $col['w'];
            }

            $y = $startY + $hdrH;
            for ($i = 0; $i < 9; $i++) {
                $row = $rowsData[$i] ?? null;
                $vals = $row ? $mapRow($row) : [];
                $curX = $M;
                foreach ($cols as $cIdx => $col) {
                    $pdf->SetDrawColor(15, 23, 42);
                    $pdf->SetLineWidth(0.28);
                    $pdf->Rect($curX, $y, $col['w'], $rowH, 'D');
                    if (!empty($col['hasCheckbox'])) {
                        $billVal = (string)($vals[$cIdx] ?? '');
                        $billNorm = strtoupper(preg_replace('/\s+/', ' ', trim($billVal)));
                        $sameAsShip = $row !== null && $shipNorm !== '' && $billNorm !== '' && $billNorm === $shipNorm;
                        $drawCheckbox($curX + 2.0, $y + 2.5, $sameAsShip, 3.4);
                        if ($billVal !== '') {
                            $pdf->SetFont('Helvetica', '', 7.6);
                            $pdf->SetTextColor(30, 41, 59);
                            $pdf->SetXY($curX + 6.8, $y + 2.3);
                            $pdf->Cell($col['w'] - 8.0, 4.0, $safe(self::truncateToWidth($pdf, $billVal, $col['w'] - 8.0)), 0, 0, 'L');
                        }
                    } elseif ($row !== null) {
                        $cellVal = (string)($vals[$cIdx] ?? '');
                        if ($cellVal !== '') {
                            $pdf->SetFont('Helvetica', '', 7.8);
                            $pdf->SetTextColor(30, 41, 59);
                            $pdf->SetXY($curX + 1.0, $y + 2.3);
                            $pdf->Cell($col['w'] - 2.0, 4.0, $safe(self::truncateToWidth($pdf, $cellVal, $col['w'] - 2.0)), 0, 0, 'C');
                        }
                    }
                    $curX += $col['w'];
                }
                $y += $rowH;
            }
            return $y;
        };

        if ($isCc) {
            $ccCols = [
                ['label' => 'Date', 'w' => 22.0],
                ['label' => 'CC Number', 'w' => 38.0],
                ['label' => "Exp.\nDate", 'w' => 18.0],
                ['label' => 'CVV', 'w' => 14.0],
                ['label' => 'Name on the Card', 'w' => 36.0],
                ['label' => 'Billing Address', 'sub' => 'Tick the Box if same as Shipping Address', 'w' => $W - 128.0, 'hasCheckbox' => true],
            ];
            $drawRegisterTable(52.0, $ccCols, $ccRows, static fn(array $r) => [
                (string)($r['date'] ?? ''),
                (string)($r['cc_num'] ?? ''),
                (string)($r['expiration'] ?? ''),
                '',
                (string)($r['card_name'] ?? ''),
                (string)($r['billing_address'] ?? ''),
            ]);
        } else {
            $achCols = [
                ['label' => 'Date', 'w' => 22.0],
                ['label' => 'ROUTING #', 'w' => 26.0],
                ['label' => 'ACCOUNT #', 'w' => 28.0],
                ['label' => 'BANK NAME', 'w' => 24.0],
                ['label' => "NAME ON THE\nBANK", 'w' => 28.0],
                ['label' => 'Billing Address', 'sub' => 'Tick the Box if same as Shipping Address', 'w' => $W - 128.0, 'hasCheckbox' => true],
            ];
            $drawRegisterTable(52.0, $achCols, $achRows, static fn(array $r) => [
                (string)($r['date'] ?? ''),
                (string)($r['routing_number'] ?? ''),
                (string)($r['acc_num'] ?? ''),
                (string)($r['bank_name'] ?? ''),
                (string)($r['name_on_bank'] ?? ''),
                (string)($r['billing_address'] ?? ''),
            ]);
        }

        return (string)$pdf->Output('S');
    }

    private static function detectCardBrand(string $ccNum): string
    {
        $digits = preg_replace('/\D+/', '', $ccNum) ?? '';
        if ($digits === '') {
            return '';
        }
        if (str_starts_with($digits, '4')) {
            return 'VISA';
        }
        if (preg_match('/^(?:5[1-5]|222[1-9]|22[3-9]\d|2[3-6]\d{2}|27[01]\d|2720)/', $digits)) {
            return 'MASTER CARD';
        }
        if (preg_match('/^3[47]/', $digits)) {
            return 'AMEX';
        }
        if (preg_match('/^(?:6011|65|64[4-9])/', $digits)) {
            return 'DISCOVER';
        }
        return '';
    }

    private static function parseUsAddressParts(string $full, string $city = '', string $state = '', string $zip = ''): array
    {
        $street = trim($full);
        $c = trim($city);
        $s = trim($state);
        $z = trim($zip);

        if ($street !== '' && $c === '' && $s === '' && $z === '') {
            $clean = preg_replace('/,\s*(?:United States|USA|US)\s*$/i', '', $street) ?? $street;
            if (preg_match('/^(.*?),\s*([^,]+),\s*([A-Z]{2})\s+(\d{5}(?:-\d{4})?)$/i', $clean, $m)) {
                return [
                    'street' => trim($m[1]),
                    'city'   => trim($m[2]),
                    'state'  => strtoupper(trim($m[3])),
                    'zip'    => trim($m[4]),
                ];
            }
            if (preg_match('/^(.*?),\s*([A-Z]{2})\s+(\d{5}(?:-\d{4})?)$/i', $clean, $m)) {
                return [
                    'street' => trim($m[1]),
                    'city'   => '',
                    'state'  => strtoupper(trim($m[2])),
                    'zip'    => trim($m[3]),
                ];
            }
        }

        if ($c !== '' && $street !== '') {
            // Strip trailing ", City, ST ZIP" if full address already includes it
            $street = preg_replace('/,\s*' . preg_quote($c, '/') . '(?:,\s*[A-Z]{2}(?:\s+\d{5}(?:-\d{4})?)?)?(?:,\s*(?:United States|USA|US))?\s*$/i', '', $street) ?? $street;
        }

        return [
            'street' => trim($street),
            'city'   => $c,
            'state'  => $s,
            'zip'    => $z,
        ];
    }

    private static function truncateToWidth(\FPDF $pdf, string $text, float $maxW): string
    {
        $text = trim($text);
        if ($text === '' || $pdf->GetStringWidth(self::sanitizeFpdfText($text)) <= $maxW) {
            return $text;
        }
        $len = strlen($text);
        while ($len > 1) {
            $len--;
            $candidate = substr($text, 0, $len) . '...';
            if ($pdf->GetStringWidth(self::sanitizeFpdfText($candidate)) <= $maxW) {
                return $candidate;
            }
        }
        return substr($text, 0, 1);
    }

    /**
     * Draw a bordered key-value section box and return the bottom Y coordinate.
     *
     * @param array<int, array{0:string, 1:string}> $rows
     */
    private static function drawKvSection(\FPDF $pdf, float $x, float $y, float $w, string $title, array $rows): float
    {
        $safe = static fn($v) => self::sanitizeFpdfText((string)$v);
        $pdf->SetFillColor(241, 245, 249);
        $pdf->SetDrawColor(203, 213, 225);
        $pdf->Rect($x, $y, $w, 6.5, 'DF');
        $pdf->SetXY($x + 2.5, $y + 1.4);
        $pdf->SetFont('Helvetica', 'B', 8.5);
        $pdf->SetTextColor(30, 41, 59);
        $pdf->Cell($w - 5.0, 3.8, $safe($title), 0, 0, 'L');

        $curY = $y + 6.5;
        $labelW = min(44.0, $w * 0.36);
        $valW = $w - $labelW - 4.0;
        foreach ($rows as [$lbl, $val]) {
            $pdf->SetFont('Helvetica', '', 8.4);
            $valLines = self::wrapText($pdf, trim($val) !== '' ? $val : '—', $valW);
            $rowH = max(5.6, count($valLines) * 3.8 + 2.0);
            $pdf->SetDrawColor(226, 232, 240);
            $pdf->Rect($x, $curY, $w, $rowH, 'D');

            $pdf->SetXY($x + 2.5, $curY + 1.2);
            $pdf->SetFont('Helvetica', 'B', 8.2);
            $pdf->SetTextColor(71, 85, 105);
            $pdf->Cell($labelW - 2.0, 3.6, $safe($lbl . ':'), 0, 0, 'L');

            $pdf->SetFont('Helvetica', '', 8.4);
            $pdf->SetTextColor(15, 23, 42);
            $vy = $curY + 1.2;
            foreach ($valLines as $vl) {
                $pdf->SetXY($x + $labelW + 1.5, $vy);
                $pdf->Cell($valW, 3.8, $safe($vl), 0, 0, 'L');
                $vy += 3.8;
            }
            $curY += $rowH;
        }
        return $curY;
    }

    public static function toWindows1252(string $text): string
    {
        if ($text === '') {
            return '';
        }
        if (function_exists('iconv')) {
            $converted = @iconv('UTF-8', 'Windows-1252//TRANSLIT//IGNORE', $text);
            if ($converted !== false) {
                return $converted;
            }
        }
        if (function_exists('mb_convert_encoding')) {
            return mb_convert_encoding($text, 'Windows-1252', 'UTF-8');
        }
        return $text;
    }

    private static function sanitizeFpdfText(string $text): string
    {
        $text = str_replace(
            ["\xE2\x80\x94", "\xE2\x80\x93", "\xE2\x80\x98", "\xE2\x80\x99", "\xE2\x80\x9C", "\xE2\x80\x9D", "\xE2\x80\xA6"],
            ['-', '-', "'", "'", '"', '"', '...'],
            $text
        );
        if (function_exists('iconv')) {
            $converted = @iconv('UTF-8', 'Windows-1252//TRANSLIT//IGNORE', $text);
            if ($converted !== false) {
                $text = $converted;
            }
        }
        return preg_replace('/[^\x20-\x7E]/', ' ', $text) ?? '';
    }

    private static function escapePdfText(string $text): string
    {
        $text = self::sanitizeFpdfText($text);
        return str_replace(['\\', '(', ')'], ['\\\\', '\\(', '\\)'], $text);
    }
}
