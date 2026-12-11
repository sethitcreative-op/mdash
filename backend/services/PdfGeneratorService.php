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
        $pdf->SetTitle($safe(($doc['title'] ?? 'DOCUMENT') . ' ' . ($doc['docNumber'] ?? '')));
        $pdf->AddPage();

        // ---------- Header: logo block (left) + document meta (right) ----------
        $pdf->SetXY($M, 13.0);
        $pdf->SetFont('Helvetica', 'B', 24.0);
        $pdf->SetTextColor(227, 27, 35);
        $pdf->Cell(70.0, 10.0, 'MGP', 0, 0, 'L');
        $pdf->SetFont('Helvetica', '', 7.0);
        $pdf->SetTextColor(51, 51, 51);
        $pdf->SetXY($M, 23.0);
        $pdf->Cell(70.0, 4.0, 'MEDICAL GENERAL PRODUCTS', 0, 0, 'L');

        $pdf->SetTextColor(17, 17, 17);
        $pdf->SetXY($M, 13.0);
        $pdf->SetFont('Helvetica', 'B', 19.0);
        $pdf->Cell($W, 8.0, $safe($doc['title'] ?? ''), 0, 0, 'R');
        $pdf->SetFont('Helvetica', '', 10.0);
        $pdf->SetXY($M, 22.0);
        $pdf->Cell($W, 5.0, '# ' . $safe(ltrim((string)($doc['docNumber'] ?? ''), '# ')), 0, 0, 'R');
        $pdf->SetXY($M, 27.0);
        $pdf->Cell($W, 5.0, $safe($doc['date'] ?? ''), 0, 0, 'R');
        if (!empty($doc['terms'])) {
            $pdf->SetFont('Helvetica', 'B', 10.0);
            $pdf->SetXY($M, 33.0);
            $pdf->Cell($W, 5.0, $safe($doc['terms']), 0, 0, 'R');
        }
        $pdf->SetFont('Helvetica', '', 10.0);
        $pdf->SetXY($M, 40.0);
        $pdf->Cell($W * 0.55, 5.0, '', 0, 0, 'R');
        $pdf->SetFont('Helvetica', 'B', 10.0);
        $pdf->Cell($W * 0.45, 5.0, 'Amount due: ' . $money($doc['totalDue'] ?? $doc['total'] ?? 0), 0, 0, 'R');

        $stampText = !empty($doc['isPaid'])
            ? trim((string)($doc['stampText'] ?? 'PAID'))
            : trim((string)($doc['stampText'] ?? ''));
        if ($stampText !== '') {
            $stampW = 30.0;
            $stampH = 13.5;
            $cx = 116.0;
            $cy = 24.5;
            $bx = $cx - ($stampW / 2.0);
            $by = $cy - ($stampH / 2.0);

            $pdf->startRotation(23.0, $cx, $cy);
            $pdf->SetDrawColor(190, 30, 45);
            $pdf->SetLineWidth(0.85);
            $pdf->drawRoundedRect($bx, $by, $stampW, $stampH, 2.3);
            $pdf->SetLineWidth(0.35);
            $pdf->drawRoundedRect($bx + 1.15, $by + 1.15, $stampW - 2.3, $stampH - 2.3, 1.4);
            $pdf->SetFont('Helvetica', 'B', 18.0);
            $pdf->SetTextColor(190, 30, 45);
            $pdf->SetXY($bx, $cy - 3.6);
            $pdf->Cell($stampW, 7.2, $safe(strtoupper($stampText)), 0, 0, 'C');
            $pdf->endRotation();

            $pdf->SetLineWidth(0.2);
            $pdf->SetDrawColor(85, 85, 85);
            $pdf->SetTextColor(17, 17, 17);
        }

        // ---------- Company block ----------
        $y = 46.0;
        $pdf->SetXY($M, $y);
        $pdf->SetFont('Helvetica', 'B', 11.5);
        $pdf->SetTextColor(17, 17, 17);
        $pdf->Cell($W, 6.0, 'Medical General Products, LLC', 0, 0, 'L');
        $y += 6.0;
        $pdf->SetFont('Helvetica', '', 9.0);
        foreach ([
            '7211 Austin Street',
            'Forest Hills NY 11375',
            'Phone : (888) 803-6975',
            'Fax : (917) 512-6124',
            'Website : www.mgpwholesale.com',
        ] as $line) {
            $pdf->SetXY($M, $y);
            $pdf->Cell($W, 4.2, $line, 0, 0, 'L');
            $y += 4.2;
        }

        // ---------- Party blocks (Billing / Shipping or Vendor) ----------
        $blocks = is_array($doc['blocks'] ?? null) ? $doc['blocks'] : [];
        $y += 4.0;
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
                $pdf->SetFont('Helvetica', '', 9.0);
                $pdf->SetXY($bx, $by);
                $pdf->Cell($bw, 4.5, $label, 'B', 0, 'L');
                $by += 5.5;
                $pdf->SetFont('Helvetica', 'B', 10.0);
                $by = self::drawWrappedLines($pdf, $bx, $by, $bw, (string)($b['name'] ?? ''), 10.0, 4.4, true);
                $by += 1.0;
                if (!empty($b['recipient'])) {
                    $pdf->SetFont('Helvetica', '', 9.0);
                    $by = self::drawWrappedLines($pdf, $bx, $by, $bw, (string)$b['recipient'], 9.0, 4.2);
                }
                $pdf->SetFont('Helvetica', '', 9.0);
                $by = self::drawWrappedLines($pdf, $bx, $by, $bw, (string)($b['address'] ?? ''), 9.0, 4.2);
                $blockBottom = max($blockBottom, $by);
            }
            $y = $blockBottom + 4.0;
        }

        // ---------- Reference line ----------
        if (!empty($doc['refValue'])) {
            $pdf->SetXY($M, $y);
            $pdf->SetFont('Helvetica', 'B', 8.5);
            $pdf->Cell($W, 4.5, $safe(($doc['refLabel'] ?? 'Ref') . ': ' . $doc['refValue']), 0, 0, 'R');
            $y += 6.0;
        } else {
            $y += 2.0;
        }

        // ---------- Items table ----------
        $descW = 96.0;
        $qtyW = 22.0;
        $priceW = 33.0;
        $amtW = $W - $descW - $qtyW - $priceW;
        $headerH = 7.0;

        $drawTableHeader = static function () use ($pdf, $M, $W, $descW, $qtyW, $priceW, $amtW, $headerH): void {
            $pdf->SetFillColor(238, 238, 238);
            $pdf->SetTextColor(17, 17, 17);
            $pdf->SetFont('Helvetica', 'B', 9.0);
            $top = $pdf->GetY();
            $pdf->Rect($M, $top, $W, $headerH, 'DF');
            $pdf->SetXY($M + 2.0, $top + 1.6);
            $pdf->Cell($descW - 4.0, 4.0, 'Item name & description', 0, 0, 'L');
            $pdf->SetXY($M + $descW, $top + 1.6);
            $pdf->Cell($qtyW, 4.0, 'Qty.', 0, 0, 'R');
            $pdf->SetXY($M + $descW + $qtyW, $top + 1.6);
            $pdf->Cell($priceW, 4.0, 'Unit price', 0, 0, 'R');
            $pdf->SetXY($M + $descW + $qtyW + $priceW, $top + 1.6);
            $pdf->Cell($amtW, 4.0, 'Amount', 0, 0, 'R');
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
            $pdf->SetFont('Helvetica', '', 9.0);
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
            $sku = trim((string)($it['sku'] ?? ''));

            $pdf->SetFont('Helvetica', 'B', 9.0);
            $descLines = self::wrapText($pdf, $descText, $descW - 6.0);
            $pdf->SetFont('Helvetica', '', 8.0);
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
            $pdf->SetTextColor(17, 17, 17);
            $pdf->SetFont('Helvetica', 'B', 9.0);
            $ty = $top + 2.0;
            foreach ($descLines as $dl) {
                $pdf->SetXY($M + 2.0, $ty);
                $pdf->Cell($descW - 6.0, 4.2, $safe($dl), 0, 0, 'L');
                $ty += 4.2;
            }
            if (!empty($skuLines)) {
                $pdf->SetFont('Helvetica', '', 8.0);
                $pdf->SetTextColor(90, 90, 90);
                foreach ($skuLines as $sl) {
                    $pdf->SetXY($M + 2.0, $ty);
                    $pdf->Cell($descW - 6.0, 3.8, $safe($sl), 0, 0, 'L');
                    $ty += 3.8;
                }
                $pdf->SetTextColor(17, 17, 17);
            }

            // Align Qty / Unit price / Amount on the first line of the item row so values never touch the bottom divider
            $numY = $top + 2.0;
            $pdf->SetFont('Helvetica', '', 9.0);
            $qty = (float)($it['qty'] ?? 0);
            $qtyStr = rtrim(rtrim(number_format($qty, 2), '0'), '.');
            $pdf->SetXY($M + $descW, $numY);
            $pdf->Cell($qtyW, 4.2, $safe($qtyStr), 0, 0, 'R');
            $pdf->SetXY($M + $descW + $qtyW, $numY);
            $pdf->Cell($priceW, 4.2, $money($it['unit_price'] ?? 0), 0, 0, 'R');
            $pdf->SetXY($M + $descW + $qtyW + $priceW, $numY);
            $pdf->Cell($amtW, 4.2, $money($it['amount'] ?? $it['line_total'] ?? 0), 0, 0, 'R');

            $pdf->SetY($top + $rowH);
            $pdf->SetDrawColor(221, 221, 221);
            $pdf->SetLineWidth(0.2);
            $pdf->Line($M, $pdf->GetY(), $M + $W, $pdf->GetY());
        }

        // ---------- Note ----------
        $note = trim((string)($doc['note'] ?? ''));
        if ($note !== '') {
            $pdf->Ln(4.0);
            $pdf->SetFont('Helvetica', 'B', 9.0);
            $pdf->SetTextColor(17, 17, 17);
            $pdf->SetX($M);
            $pdf->Cell($W, 4.5, 'Note:', 0, 1, 'L');
            $pdf->SetFont('Helvetica', '', 9.0);
            foreach (self::wrapText($pdf, $note, $W) as $nl) {
                $pdf->SetX($M);
                $pdf->Cell($W, 4.2, $safe($nl), 0, 1, 'L');
            }
        }

        // ---------- Totals box ----------
        $totY = $pdf->GetY() + 5.0;
        if ($totY + 24.0 > 272.0) {
            $pdf->AddPage();
            $pdf->SetXY($M, 16.0);
            $totY = 20.0;
        }
        $totW = 74.0;
        $totX = $M + $W - $totW;
        $discAmt = (float)($doc['discAmt'] ?? 0);
        $discRate = (float)($doc['discRate'] ?? 0);
        $totalsRows = [
            ['Subtotal', $money($doc['subtotal'] ?? 0), false],
        ];
        if ($discAmt > 0) {
            $totalsRows[] = ['Discount (' . rtrim(rtrim(number_format($discRate, 2), '0'), '.') . '%)', '-' . $money($discAmt), false];
        }
        $totalsRows[] = ['Total', $money($doc['total'] ?? 0), true];

        $pdf->SetDrawColor(200, 200, 200);
        $pdf->SetLineWidth(0.2);
        $ty = $totY;
        foreach ($totalsRows as [$lbl, $val, $grand]) {
            $h = $grand ? 7.0 : 5.5;
            if ($grand) {
                $pdf->SetFillColor(238, 238, 238);
                $pdf->Rect($totX, $ty, $totW, $h, 'DF');
            }
            $pdf->SetXY($totX + 3.0, $ty + 1.2);
            $pdf->SetFont('Helvetica', $grand ? 'B' : '', $grand ? 10.0 : 9.0);
            $pdf->Cell($totW * 0.55, 4.5, $safe($lbl), 0, 0, 'L');
            $pdf->SetXY($totX + 3.0, $ty + 1.2);
            $pdf->Cell($totW - 6.0, 4.5, $safe($val), 0, 0, 'R');
            $ty += $h;
        }
        $pdf->Rect($totX, $totY, $totW, $ty - $totY, 'D');
        $pdf->SetY($ty + 4.0);

        // ---------- Footer ----------
        $footY = max($pdf->GetY() + 6.0, 252.0);
        if ($footY > 258.0) {
            $footY = 258.0;
        }
        $pdf->SetDrawColor(210, 210, 210);
        $pdf->SetLineWidth(0.2);
        $pdf->Line($M, $footY, $M + $W, $footY);
        $pdf->SetXY($M, $footY + 3.0);
        $pdf->SetFont('Helvetica', '', 8.0);
        $pdf->SetTextColor(90, 90, 90);
        $pdf->MultiCell($W, 3.8, $safe("PLEASE SEND ALL PAYMENTS TO:\nMedical General Products, LLC\n72-11 Austin Street - #140\nForest Hills, NY 11375\n\nWe also accept Master Card, Visa, Discover and American Express."), 0, 'C');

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
    private static function drawWrappedLines(\FPDF $pdf, float $x, float $y, float $w, string $text, float $size, float $lineH, bool $bold = false): float
    {
        if (trim($text) === '') {
            return $y;
        }
        $pdf->SetFont('Helvetica', $bold ? 'B' : '', $size);
        foreach (self::wrapText($pdf, $text, $w) as $line) {
            $pdf->SetXY($x, $y);
            $pdf->Cell($w, $lineH, self::sanitizeFpdfText($line), 0, 0, 'L');
            $y += $lineH;
        }
        return $y;
    }

    private static function sanitizeFpdfText(string $text): string
    {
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
