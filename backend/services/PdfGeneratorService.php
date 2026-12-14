<?php

namespace Mdash\Services;

/**
 * Pure-PHP Minimal PDF 1.4 Generator (Zero-dependency fallback for SO/PO/Invoice PDFs)
 */
class PdfGeneratorService
{
    public static function buildSimpleDocumentPdf(string $title, array $metaLines, array $columns, array $rows, array $totals): string
    {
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

        $pdf = new class('P', 'mm', 'Letter') extends \FPDF {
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
                // Curve 1
                $this->_out($pt(52, 8) . ' m '
                    . $pt(70, 2) . ' ' . $pt(88, 10) . ' ' . $pt(86, 24) . ' c '
                    . $pt(80, 20) . ' ' . $pt(70, 22) . ' ' . $pt(64, 32) . ' c '
                    . $pt(48, 76) . ' l ' . $pt(36, 76) . ' l ' . $pt(50, 38) . ' l '
                    . $pt(40, 52) . ' ' . $pt(30, 66) . ' ' . $pt(22, 80) . ' c '
                    . $pt(8, 80) . ' l '
                    . $pt(22, 58) . ' ' . $pt(34, 34) . ' ' . $pt(52, 8) . ' c f');
                // Curve 2
                $this->_out($pt(78, 24) . ' m '
                    . $pt(96, 30) . ' ' . $pt(98, 52) . ' ' . $pt(86, 70) . ' c '
                    . $pt(74, 100) . ' l ' . $pt(62, 100) . ' l ' . $pt(76, 64) . ' l '
                    . $pt(82, 52) . ' ' . $pt(80, 40) . ' ' . $pt(70, 34) . ' c f');
                // Curve 3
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
        $M = 14.0;
        $W = 215.9 - (2 * $M); // ~187.9mm usable
        $pdf->SetMargins($M, 14.0, $M);
        $pdf->SetAutoPageBreak(false);
        $pdf->SetTitle($safe($displayTitle . ' ' . ($doc['docNumber'] ?? '')));
        $pdf->AddPage();

        // ---------- Header: logo block (left) + document meta (right) ----------
        $logoTop = 12.0;
        $pdf->drawMgpVectorLogo($M, $logoTop, $logoW, $logoH, $baseFont);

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
            $compX = $M + $logoW + 5.0;
            $compW = max(55.0, $W - $logoW - 58.0);
            $cyBlock = 13.0;
        } else {
            $compX = $M;
            $compW = $W;
            $cyBlock = max(44.0, $logoTop + $logoH + 3.0);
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
        $y = max($rightY + 2.0, $logoTop + $logoH + 4.0, $cyBlock + 2.0);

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
