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
        if ($logoPath !== null && $logoPath !== '' && is_file($logoPath)) {
            $imgInfo = @getimagesize($logoPath);
            if (is_array($imgInfo) && !empty($imgInfo[0]) && !empty($imgInfo[1])) {
                $iw = (float)$imgInfo[0];
                $ih = (float)$imgInfo[1];
                $scale = min($boxW / $iw, $boxH / $ih);
                $drawW = max(4.0, round($iw * $scale, 2));
                $drawH = max(4.0, round($ih * $scale, 2));
                $ext = strtolower(pathinfo($logoPath, PATHINFO_EXTENSION));
                $typeMap = ['jpg' => 'JPEG', 'jpeg' => 'JPEG', 'png' => 'PNG', 'gif' => 'GIF'];
                $fpdfType = $typeMap[$ext] ?? '';
                try {
                    $pdf->Image($logoPath, $x, $y, $drawW, $drawH, $fpdfType);
                    return ['w' => $drawW, 'h' => $drawH];
                } catch (\Throwable $e) {
                    error_log('PdfGeneratorService::drawCompanyLogo failed for ' . $logoPath . ': ' . $e->getMessage());
                }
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
        $totW = 82.0;
        $totX = $M + $W - $totW;
        $discAmt = (float)($doc['discAmt'] ?? 0);
        $discRate = (float)($doc['discRate'] ?? 0);
        $creditApplied = round((float)($doc['creditApplied'] ?? 0), 2);
        $plannedCredit = round((float)($doc['plannedCredit'] ?? 0), 2);
        $amountPaid = round((float)($doc['amountPaid'] ?? 0), 2);
        $orderTotal = round((float)($doc['total'] ?? 0), 2);
        $docTypeLower = strtolower((string)($doc['docType'] ?? ''));
        $hasSettlementRows = ($creditApplied > 0.004 || $amountPaid > 0.004);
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
                if ($amountPaid > 0.004) {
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
            $pdf->SetFont($baseFont, $grand ? 'B' : '', $grand ? $fs(10.0) : $fs(9.0));
            $pdf->Cell($totW * 0.62, 4.5, $safe($lbl), 0, 0, 'L');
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
        $pdf->SetTitle($safe('CC Charge Receipt - ' . ($data['inv_number'] ?? 'Manual Auth')));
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
        $pdf->Cell($W, 7.0, 'CREDIT CARD CHARGE RECEIPT', 0, 0, 'R');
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
        $masked = $last4 !== '' ? ('**** **** **** ' . $last4) : 'N/A';
        $yRight = self::drawKvSection($pdf, $M + $halfW + $gap, $y, $halfW, 'PAYMENT METHOD DETAILS', [
            ['Mode of Payment', (string)($data['payment_method'] ?? 'CREDIT CARD')],
            ['Cardholder / Account', (string)($data['card_name'] ?? '—')],
            ['Card / Account #', $masked],
            ['Expiration', (string)($data['expiration'] ?? '—')],
        ]);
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
     * Structured CC / ACH Authorization Form Export PDF (ready for customer sign-off or record keeping).
     */
    public static function buildPaymentAuthorizationFormPdf(array $data): string
    {
        $pdf = self::createMgpLetterPdf();
        $safe = static fn($v) => self::sanitizeFpdfText((string)$v);

        $M = 14.0;
        $W = 215.9 - (2 * $M);
        $pdf->SetMargins($M, 14.0, $M);
        $pdf->SetAutoPageBreak(false);
        $pdf->SetTitle($safe('CC / ACH Authorization Form - ' . ($data['customer_name'] ?? 'Customer')));
        $pdf->AddPage();

        $company = is_array($data['company'] ?? null) ? $data['company'] : [];
        $companyName = trim((string)($company['company_name'] ?? '')) ?: 'Medical General Products, LLC';
        $companySingleAddr = !empty($company)
            ? CompanySettingsService::formatSingleLineAddress($company)
            : '7211 Austin Street, Forest Hills, NY 11375';
        $companyContact = !empty($company)
            ? CompanySettingsService::formatContactLine($company, true)
            : 'Phone: (888) 803-6975  |  Fax: (917) 512-6124  |  www.mgpwholesale.com';
        $companyHeaderLine = implode('  |  ', array_filter([$companyName, $companySingleAddr], static fn($v) => $v !== ''));
        $logoPath = !empty($company['logo_path']) && is_file((string)$company['logo_path'])
            ? (string)$company['logo_path']
            : null;

        // Header
        $logoDims = self::drawCompanyLogo($pdf, $logoPath, $M, 12.0, 34.0, 25.0, 'Helvetica', $companyName);
        $pdf->SetXY($M, 13.0);
        $pdf->SetFont('Helvetica', 'B', 14.5);
        $pdf->SetTextColor(17, 24, 39);
        $pdf->Cell($W, 6.5, 'CREDIT CARD / ACH AUTHORIZATION FORM', 0, 0, 'R');
        $pdf->SetXY($M, 20.0);
        $pdf->SetFont('Helvetica', '', 9.0);
        $pdf->SetTextColor(75, 85, 99);
        $pdf->Cell($W, 4.5, $safe($companyHeaderLine), 0, 0, 'R');
        $pdf->SetXY($M, 25.0);
        $pdf->Cell($W, 4.5, $safe($companyContact), 0, 0, 'R');
        $pdf->SetXY($M, 30.0);
        $pdf->SetFont('Helvetica', 'B', 9.0);
        $pdf->Cell($W, 4.5, 'Generated: ' . $safe(date('Y-m-d')), 0, 0, 'R');

        $y = $logoDims['h'] > 0 ? max(42.0, 12.0 + $logoDims['h'] + 5.0) : 42.0;

        // Pharmacy details
        $y = self::drawKvSection($pdf, $M, $y, $W, 'PHARMACY / CUSTOMER INFORMATION', [
            ['Pharmacy Name', (string)($data['customer_name'] ?? '—')],
            ['Customer No.', (string)($data['customer_no'] ?? '—')],
            ['Shipping Address', (string)($data['shipping_address'] ?? '—')],
            ['Phone / Fax', trim(((string)($data['customer_phone'] ?? '')) . (!empty($data['customer_fax']) ? ('  |  Fax: ' . $data['customer_fax']) : '')) ?: '—'],
            ['Email', (string)($data['customer_email'] ?? '—')],
            ['Payment Mode / Terms', trim(((string)($data['modeofpayment'] ?? 'CREDIT CARD')) . '  |  Terms: ' . ((string)($data['payment_terms'] ?? 'NET 30')) . '  |  Status: ' . ((string)($data['status'] ?? 'AVAILABLE')))],
        ]) + 5.0;

        $mop = strtoupper(trim((string)($data['modeofpayment'] ?? 'CREDIT CARD')));
        if ($mop === 'CREDIT CARD' || !empty($data['cc_num']) || !empty($data['card_name'])) {
            $ccDisp = trim((string)($data['cc_num'] ?? ''));
            if ($ccDisp === '' && !empty($data['last4'])) {
                $ccDisp = '**** **** **** ' . $data['last4'];
            }
            $y = self::drawKvSection($pdf, $M, $y, $W, 'CREDIT CARD AUTHORIZATION DETAILS', [
                ['Name on Card', (string)($data['card_name'] ?? '—')],
                ['Card Number', $ccDisp !== '' ? $ccDisp : '—'],
                ['Expiration Date', (string)($data['expiration'] ?? '—')],
                ['CVV / Security Code', (string)($data['cvv'] ?? '—')],
                ['Billing Address', (string)($data['cc_billing_address'] ?? '—')],
            ]) + 5.0;
        }

        if ($mop !== 'CREDIT CARD' || !empty($data['acc_num']) || !empty($data['bank_name']) || !empty($data['routing_number'])) {
            $accDisp = trim((string)($data['acc_num'] ?? ''));
            if ($accDisp === '' && !empty($data['last4']) && $mop !== 'CREDIT CARD') {
                $accDisp = '****' . $data['last4'];
            }
            $y = self::drawKvSection($pdf, $M, $y, $W, 'ACH / BANK ACCOUNT AUTHORIZATION DETAILS', [
                ['Name on Account', (string)($data['name_on_bank'] ?? '—')],
                ['Bank Name', (string)($data['bank_name'] ?? '—')],
                ['Account Number', $accDisp !== '' ? $accDisp : '—'],
                ['Routing Number', (string)($data['routing_number'] ?? '—')],
                ['Bank Address', (string)($data['bank_billing_address'] ?? '—')],
            ]) + 5.0;
        }

        // Authorization Statement + Signature Block
        $y = max($y + 2.0, 205.0);
        if ($y > 225.0) {
            $y = 225.0;
        }
        $pdf->SetDrawColor(203, 213, 225);
        $pdf->SetFillColor(248, 250, 252);
        $pdf->Rect($M, $y, $W, 38.0, 'DF');
        $pdf->SetXY($M + 3.0, $y + 3.0);
        $pdf->SetFont('Helvetica', 'B', 8.5);
        $pdf->SetTextColor(30, 41, 59);
        $pdf->Cell($W - 6.0, 4.0, 'AUTHORIZATION AGREEMENT', 0, 1, 'L');
        $pdf->SetX($M + 3.0);
        $pdf->SetFont('Helvetica', '', 8.0);
        $pdf->SetTextColor(71, 85, 105);
        $pdf->MultiCell(
            $W - 6.0,
            3.6,
            $safe("I hereby authorize {$companyName} to charge the credit card or debit the bank account listed above for purchases and open invoices in accordance with the agreed payment terms."),
            0,
            'L'
        );

        $sigY = $y + 29.0;
        $pdf->SetDrawColor(100, 116, 139);
        $pdf->Line($M + 4.0, $sigY, $M + 82.0, $sigY);
        $pdf->Line($M + 92.0, $sigY, $M + 148.0, $sigY);
        $pdf->Line($M + 156.0, $sigY, $M + $W - 4.0, $sigY);
        $pdf->SetFont('Helvetica', '', 7.8);
        $pdf->SetXY($M + 4.0, $sigY + 1.5);
        $pdf->Cell(78.0, 3.5, 'Authorized Signature', 0, 0, 'L');
        $pdf->SetXY($M + 92.0, $sigY + 1.5);
        $pdf->Cell(56.0, 3.5, 'Printed Name & Title', 0, 0, 'L');
        $pdf->SetXY($M + 156.0, $sigY + 1.5);
        $pdf->Cell($W - 160.0, 3.5, 'Date', 0, 0, 'L');

        return (string)$pdf->Output('S');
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
