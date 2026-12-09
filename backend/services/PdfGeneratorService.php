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

    private static function escapePdfText(string $text): string
    {
        if (function_exists('iconv')) {
            $converted = @iconv('UTF-8', 'Windows-1252//TRANSLIT//IGNORE', $text);
            if ($converted !== false) {
                $text = $converted;
            }
        }
        $text = preg_replace('/[^\x20-\x7E]/', ' ', $text) ?? '';
        return str_replace(['\\', '(', ')'], ['\\\\', '\\(', '\\)'], $text);
    }
}
