<?php

namespace Mdash\Services;

use Mdash\Access\RoleGuard;
use Mdash\Database\Connection;
use mysqli;

require_once MDASH_BACKEND_ROOT . '/access/TextNormalizer.php';
require_once MDASH_BACKEND_ROOT . '/access/UploadGuard.php';

/**
 * Bulk Product Import Service (XLS, XLSX, CSV, TSV, PDF)
 * Parses spreadsheets and text-based PDFs into normalized product preview rows
 * and safely commits new or updated SKUs into the `products` catalog.
 */
class ProductImportService
{
    public const MAX_PREVIEW_ROWS = 5000;
    public const MAX_COMMIT_ROWS = 5000;

    private const CANONICAL_FIELDS = [
        'sku',
        'name',
        'description',
        'collection',
        'final_price',
        'unit_cost',
        'stock_qty',
        'default_location',
    ];

    /**
     * Parses an uploaded XLS, XLSX, CSV, or PDF file into preview rows.
     */
    public static function parseImportFile(mysqli $conn, array $file, int $sheetIndex = 0): array
    {
        InvoiceSyncService::ensureAccountingSchema($conn);
        $check = mdash_validate_product_import_upload($file, 15 * 1024 * 1024, 30 * 1024 * 1024);
        if (!$check['ok']) {
            throw new \InvalidArgumentException((string)($check['error'] ?? 'Invalid product import file.'));
        }

        $origName = (string)($file['name'] ?? 'upload');
        $ext = (string)($check['ext'] ?? strtolower(pathinfo($origName, PATHINFO_EXTENSION)));
        $tmpPath = (string)$file['tmp_name'];

        $sheets = [];
        $selectedSheet = 0;
        $detectedHeaders = [];
        $format = $ext;

        if ($ext === 'pdf') {
            $parsed = self::parsePdfProducts($tmpPath);
            $rawRows = $parsed['items'];
            $detectedHeaders = $parsed['detected_headers'];
            $format = 'pdf';
        } else {
            $matrixData = XlsReader::readSpreadsheetMatrix($tmpPath, $ext, $sheetIndex);
            $sheets = $matrixData['sheets'];
            $selectedSheet = (int)$matrixData['selected_sheet'];
            $format = (string)$matrixData['format'];
            $extracted = self::extractProductsFromMatrix($matrixData['rows']);
            $rawRows = $extracted['items'];
            $detectedHeaders = $extracted['detected_headers'];
        }

        if (empty($rawRows)) {
            $hint = $ext === 'pdf'
                ? 'Could not detect product rows inside this PDF. Ensure the PDF has selectable text (not a scanned image) with product names/SKUs and prices, or use XLS/XLSX/CSV.'
                : 'No product rows were found in this spreadsheet. Ensure the sheet has a header row (e.g. SKU, Product Name, Collection, Price) followed by product rows.';
            throw new \InvalidArgumentException($hint);
        }

        $totalParsed = count($rawRows);
        $truncated = false;
        if ($totalParsed > self::MAX_PREVIEW_ROWS) {
            $rawRows = array_slice($rawRows, 0, self::MAX_PREVIEW_ROWS);
            $truncated = true;
        }

        $canManageInventory = RoleGuard::hasRole(RoleGuard::INVENTORY_MANAGERS);
        $normalized = self::normalizeAndMatchExisting($conn, $rawRows, $canManageInventory);

        return [
            'file_name'          => basename($origName),
            'format'             => $format,
            'sheets'             => $sheets,
            'selected_sheet'     => $selectedSheet,
            'detected_headers'   => $detectedHeaders,
            'can_manage_inventory' => $canManageInventory,
            'total_rows'         => $totalParsed,
            'truncated'          => $truncated,
            'rows'               => $normalized,
        ];
    }

    /**
     * Commits reviewed product rows inside a transaction.
     *
     * @param string $duplicateMode 'skip' (only insert new SKUs) or 'update' (insert new + update existing SKUs)
     */
    public static function commitImportedProducts(mysqli $conn, array $records, string $duplicateMode = 'skip'): array
    {
        InvoiceSyncService::ensureAccountingSchema($conn);
        if (!Connection::tableExists($conn, 'products')) {
            throw new \RuntimeException('Products table not found.');
        }
        if (empty($records)) {
            throw new \InvalidArgumentException('No product rows selected to import.');
        }
        if (count($records) > self::MAX_COMMIT_ROWS) {
            throw new \InvalidArgumentException('Too many rows in one batch (maximum ' . self::MAX_COMMIT_ROWS . ' products per import).');
        }

        $mode = strtolower(trim($duplicateMode)) === 'update' ? 'update' : 'skip';
        $canManageInventory = RoleGuard::hasRole(RoleGuard::INVENTORY_MANAGERS);

        $hasId = Connection::columnExists($conn, 'products', 'id');
        $hasStock = Connection::columnExists($conn, 'products', 'stock_qty');
        $hasLoc = Connection::columnExists($conn, 'products', 'default_location');
        $hasCost = Connection::columnExists($conn, 'products', 'unit_cost');
        $hasCollection = Connection::columnExists($conn, 'products', 'collection');

        $existingBySku = [];
        $rowsExisting = Connection::fetchAll(
            $conn,
            $hasId ? 'SELECT id, sku FROM products' : 'SELECT 0 AS id, sku FROM products'
        );
        foreach ($rowsExisting as $er) {
            $k = normalize_upper((string)($er['sku'] ?? ''));
            if ($k !== '') {
                $existingBySku[$k] = (int)($er['id'] ?? 0);
            }
        }

        $created = 0;
        $updated = 0;
        $skipped = 0;
        $errors = [];

        $conn->begin_transaction();
        try {
            foreach ($records as $idx => $rec) {
                if (!is_array($rec)) {
                    $skipped++;
                    continue;
                }
                $rowNo = (int)($rec['row_index'] ?? ($idx + 1));

                $name = self::clampStr(normalize_upper((string)($rec['name'] ?? '')), 255);
                $desc = self::clampStr(self::cleanDesc((string)($rec['description'] ?? '')), 500);
                if ($name === '' && $desc !== '') {
                    $name = self::clampStr(normalize_upper($desc), 255);
                }
                if ($name === '') {
                    $skipped++;
                    $errors[] = "Row #{$rowNo}: Product name is required.";
                    continue;
                }

                $sku = self::clampStr(normalize_upper((string)($rec['sku'] ?? '')), 50);
                $collection = self::clampStr(normalize_upper((string)($rec['collection'] ?? '')), 100) ?: 'GENERAL';
                $price = max(0.0, round(self::parseMoneyNumber($rec['final_price'] ?? 0) ?? 0.0, 2));
                $unitCost = $canManageInventory ? max(0.0, round(self::parseMoneyNumber($rec['unit_cost'] ?? 0) ?? 0.0, 2)) : 0.0;
                $stock = $canManageInventory ? max(0, (int)round(self::parseMoneyNumber($rec['stock_qty'] ?? 0) ?? 0.0)) : 0;
                $loc = $canManageInventory
                    ? (self::clampStr(normalize_upper((string)($rec['default_location'] ?? '')), 120) ?: 'MAIN WAREHOUSE')
                    : 'MAIN WAREHOUSE';

                if ($sku !== '' && isset($existingBySku[$sku])) {
                    $existingId = $existingBySku[$sku];
                    if ($mode !== 'update' || !$hasId || $existingId <= 0) {
                        $skipped++;
                        $errors[] = "Row #{$rowNo}: SKU '{$sku}' already exists (skipped).";
                        continue;
                    }

                    $sets = ['name = ?', 'description = ?', 'final_price = ?'];
                    $vals = [$name, $desc, $price];
                    $types = 'ssd';
                    if ($hasCollection) {
                        $sets[] = 'collection = ?';
                        $vals[] = $collection;
                        $types .= 's';
                    }
                    if ($canManageInventory && $hasCost && array_key_exists('unit_cost', $rec)) {
                        $sets[] = 'unit_cost = ?';
                        $vals[] = $unitCost;
                        $types .= 'd';
                    }
                    if ($canManageInventory && $hasStock && array_key_exists('stock_qty', $rec)) {
                        $sets[] = 'stock_qty = ?';
                        $vals[] = $stock;
                        $types .= 'i';
                    }
                    if ($canManageInventory && $hasLoc && array_key_exists('default_location', $rec)) {
                        $sets[] = 'default_location = ?';
                        $vals[] = $loc;
                        $types .= 's';
                    }
                    $vals[] = $existingId;
                    $types .= 'i';
                    Connection::execute($conn, 'UPDATE products SET ' . implode(', ', $sets) . ' WHERE id = ?', $types, $vals);
                    $updated++;
                    continue;
                }

                if ($sku === '') {
                    do {
                        $sku = 'SKU-' . strtoupper(bin2hex(random_bytes(3)));
                    } while (isset($existingBySku[$sku]));
                }

                $cols = ['name', 'sku', 'description', 'final_price'];
                $vals = [$name, $sku, $desc, $price];
                $types = 'sssd';
                if ($hasCollection) {
                    $cols[] = 'collection';
                    $vals[] = $collection;
                    $types .= 's';
                }
                if ($canManageInventory && $hasCost) {
                    $cols[] = 'unit_cost';
                    $vals[] = $unitCost;
                    $types .= 'd';
                }
                if ($canManageInventory && $hasStock) {
                    $cols[] = 'stock_qty';
                    $vals[] = $stock;
                    $types .= 'i';
                }
                if ($canManageInventory && $hasLoc) {
                    $cols[] = 'default_location';
                    $vals[] = $loc;
                    $types .= 's';
                }

                $placeholders = implode(', ', array_fill(0, count($cols), '?'));
                $colSql = implode(', ', $cols);
                $newId = Connection::insert($conn, "INSERT INTO products ({$colSql}) VALUES ({$placeholders})", $types, $vals);
                $existingBySku[$sku] = $newId > 0 ? $newId : 1;
                $created++;
            }

            $conn->commit();
        } catch (\Throwable $e) {
            $conn->rollback();
            throw $e;
        }

        $actor = (string)($_SESSION['full_name'] ?? $_SESSION['username'] ?? 'User');
        AuditLogService::writeActivity(
            $conn,
            "{$actor} bulk imported products (created: {$created}, updated: {$updated}, skipped: {$skipped}).",
            'Inventory'
        );

        return [
            'created_count' => $created,
            'updated_count' => $updated,
            'skipped_count' => $skipped,
            'errors'        => array_slice($errors, 0, 100),
        ];
    }

    /**
     * Builds a downloadable CSV template respecting the user's inventory permissions.
     */
    public static function buildImportTemplateCsv(): string
    {
        $canManageInventory = RoleGuard::hasRole(RoleGuard::INVENTORY_MANAGERS);
        $fp = fopen('php://temp', 'r+');
        if ($canManageInventory) {
            fputcsv($fp, mdash_sanitize_csv_row([
                'SKU', 'Product Name', 'Description', 'Collection', 'Price', 'Unit Cost', 'Stock', 'Location',
            ]));
            fputcsv($fp, mdash_sanitize_csv_row([
                'WHTP-157-XSM',
                'BLANK V-BOTTOM PHARMACY BAGS - WHITE 5000 BAGS',
                'Extra Small 9.33 x 3.54 x 1.57 in 5,000 bags / case',
                'GENERAL',
                '550.00',
                '450.00',
                '10',
                'MAIN WAREHOUSE',
            ]));
            fputcsv($fp, mdash_sanitize_csv_row([
                '201214',
                'CLOVER IMAGING NON-OEM NEW BLACK DRUM UNIT FOR OKI 44315104',
                'Okidata C610CDN, C610DN, C610DTN, C610N - Drum Unit, Black',
                'COLOR LASER DRUM',
                '249.00',
                '200.00',
                '5',
                'MAIN WAREHOUSE',
            ]));
        } else {
            fputcsv($fp, mdash_sanitize_csv_row([
                'SKU', 'Product Name', 'Description', 'Collection', 'Price',
            ]));
            fputcsv($fp, mdash_sanitize_csv_row([
                'WHTP-157-XSM',
                'BLANK V-BOTTOM PHARMACY BAGS - WHITE 5000 BAGS',
                'Extra Small 9.33 x 3.54 x 1.57 in 5,000 bags / case',
                'GENERAL',
                '550.00',
            ]));
            fputcsv($fp, mdash_sanitize_csv_row([
                '201214',
                'CLOVER IMAGING NON-OEM NEW BLACK DRUM UNIT FOR OKI 44315104',
                'Okidata C610CDN, C610DN, C610DTN, C610N - Drum Unit, Black',
                'COLOR LASER DRUM',
                '249.00',
            ]));
        }
        rewind($fp);
        $csv = (string)stream_get_contents($fp);
        fclose($fp);
        return $csv;
    }

    /**
     * Detects header row inside a spreadsheet 2D matrix and extracts product records.
     */
    private static function extractProductsFromMatrix(array $matrix): array
    {
        if (empty($matrix)) {
            return ['items' => [], 'detected_headers' => []];
        }

        $scanLimit = min(count($matrix), 25);
        $bestRowIdx = -1;
        $bestScore = 0;
        $bestMap = [];

        for ($r = 0; $r < $scanLimit; $r++) {
            $map = self::buildHeaderColumnMap($matrix[$r], $matrix, $r);
            $score = count(array_unique(array_values($map)));
            if ($score > $bestScore) {
                $bestScore = $score;
                $bestRowIdx = $r;
                $bestMap = $map;
            }
        }

        $detectedHeaders = [];
        $items = [];

        if ($bestScore >= 2 && $bestRowIdx >= 0) {
            foreach ($bestMap as $colIdx => $field) {
                $detectedHeaders[$field] = (string)($matrix[$bestRowIdx][$colIdx] ?? $field);
            }
            $hasExplicitName = in_array('name', $bestMap, true);
            $hasExplicitDesc = in_array('description', $bestMap, true);
            $hasExplicitColl = in_array('collection', $bestMap, true);
            $sizeColIdx = (!$hasExplicitName && !$hasExplicitDesc)
                ? self::findContextualColumn($matrix[$bestRowIdx], ['size', 'item_size', 'dimensions', 'capacity', 'volume'])
                : null;
            $caseQtyColIdx = $sizeColIdx !== null
                ? self::findContextualColumn($matrix[$bestRowIdx], ['qty_case', 'qty_per_case', 'qt', 'case_qty', 'pcs_case', 'pcs_per_case'])
                : null;
            $currentSection = self::findPrecedingSectionBanner($matrix, $bestRowIdx);
            if ($sizeColIdx !== null && !isset($detectedHeaders['name'])) {
                $detectedHeaders['name'] = ($currentSection !== '' ? 'Section + ' : '')
                    . (string)($matrix[$bestRowIdx][$sizeColIdx] ?? 'Size');
            }

            for ($r = $bestRowIdx + 1; $r < count($matrix); $r++) {
                $row = $matrix[$r];
                if (self::isMatrixHeaderRepeat($row, $bestMap) || self::isSummaryOrNoiseRow($row)) {
                    continue;
                }
                $bannerText = self::extractSingleCellSectionBanner($row);
                if ($bannerText !== null) {
                    $currentSection = $bannerText;
                    continue;
                }

                $rec = self::mapMatrixProductRow(
                    $row,
                    $bestMap,
                    $sizeColIdx,
                    $caseQtyColIdx,
                    $hasExplicitColl,
                    $currentSection
                );
                if ($rec !== null) {
                    $items[] = $rec;
                }
            }
            return ['items' => $items, 'detected_headers' => $detectedHeaders];
        }

        // Fallback when spreadsheet has no recognized header row
        $colCount = 0;
        foreach (array_slice($matrix, 0, 20) as $row) {
            $colCount = max($colCount, count($row));
        }
        $inferredMap = self::inferColumnsWithoutHeaders($matrix, $colCount);
        foreach ($inferredMap as $colIdx => $field) {
            $detectedHeaders[$field] = 'Column ' . ($colIdx + 1);
        }

        // Skip row 0 only if it looks like column labels (no numbers in price/cost/stock columns)
        $startRow = 0;
        if (count($matrix) > 1 && self::looksLikeGenericHeader($matrix[0])) {
            $startRow = 1;
        }
        for ($r = $startRow; $r < count($matrix); $r++) {
            $row = $matrix[$r];
            if (self::isSummaryOrNoiseRow($row)) {
                continue;
            }
            $rec = self::mapRowByColumns($row, $inferredMap);
            if ($rec !== null) {
                $items[] = $rec;
            }
        }

        return ['items' => $items, 'detected_headers' => $detectedHeaders];
    }

    /**
     * Parses product tables or product price lists from a PDF using coordinate clustering (getDataTm)
     * with a structured text-line fallback.
     */
    private static function parsePdfProducts(string $tmpPath): array
    {
        if (function_exists('mdash_load_vendor_autoload')) {
            mdash_load_vendor_autoload();
        }
        if (!class_exists(\Smalot\PdfParser\Parser::class)) {
            throw new \RuntimeException('PDF parser dependency is not installed in backend/vendor.');
        }

        $parser = new \Smalot\PdfParser\Parser();
        $pdf = $parser->parseFile($tmpPath);
        $pages = $pdf->getPages();
        if (empty($pages)) {
            throw new \InvalidArgumentException('Uploaded PDF contains no readable pages.');
        }

        // Check if any selectable text exists
        $fullText = '';
        foreach ($pages as $pg) {
            $fullText .= "\n" . (string)$pg->getText();
        }
        if (trim($fullText) === '') {
            throw new \InvalidArgumentException('Could not extract text from this PDF (it may be a scanned/image-only PDF). Please upload an XLS, XLSX, CSV, or text-based PDF.');
        }

        // Strategy 1: Coordinate-based table extraction across pages via getDataTm()
        $coordResult = self::extractPdfProductsByCoordinates($pdf, $pages);
        if (!empty($coordResult['items'])) {
            return $coordResult;
        }

        // Strategy 2: Text-line / delimited / catalog-regex fallback
        return self::extractPdfProductsFromText($fullText);
    }

    private static function getSafePageDataTm(\Smalot\PdfParser\Document $pdf, \Smalot\PdfParser\Page $page, int $pageIdx): array
    {
        if ($page->isFpdf()) {
            $xObjects = $page->getXObjects();
            if (!isset($xObjects[$pageIdx])) {
                try {
                    $refProp = new \ReflectionProperty(\Smalot\PdfParser\Document::class, 'details');
                    $refProp->setAccessible(true);
                    $details = $refProp->getValue($pdf);
                    if (is_array($details) && isset($details['Producer'])) {
                        $origProducer = $details['Producer'];
                        $details['Producer'] = 'Standard';
                        $refProp->setValue($pdf, $details);
                        try {
                            return $page->getDataTm();
                        } finally {
                            $details['Producer'] = $origProducer;
                            $refProp->setValue($pdf, $details);
                        }
                    }
                } catch (\Throwable $e) {
                    // Fall through to standard call
                }
            }
        }
        return $page->getDataTm();
    }

    private static function extractPdfProductsByCoordinates(\Smalot\PdfParser\Document $pdf, array $pages): array
    {
        $items = [];
        $detectedHeaders = [];
        $columnAnchors = []; // [['field' => ..., 'x_min' => ..., 'x_max' => ..., 'x_center' => ..., 'label' => ...], ...]
        $activeFieldMap = [];

        foreach ($pages as $pageIdx => $page) {
            $tmItems = [];
            try {
                $tmItems = self::getSafePageDataTm($pdf, $page, (int)$pageIdx);
            } catch (\Throwable $e) {
                continue;
            }
            if (!is_array($tmItems) || empty($tmItems)) {
                continue;
            }

            // Collect positioned tokens
            $tokens = [];
            foreach ($tmItems as $entry) {
                if (!is_array($entry) || count($entry) < 2) {
                    continue;
                }
                $tm = $entry[0];
                $txt = self::cleanCellText((string)$entry[1]);
                if ($txt === '' || !is_array($tm) || count($tm) < 6) {
                    continue;
                }
                $x = (float)$tm[4];
                $y = (float)$tm[5];
                $hScale = max(1.0, abs((float)($tm[0] ?? 1.0)));
                $estWidth = max(4.0, mb_strlen($txt, 'UTF-8') * ($hScale > 3.0 ? $hScale * 0.5 : 4.8));
                $tokens[] = [
                    'x'     => $x,
                    'x_end' => $x + $estWidth,
                    'y'     => $y,
                    'text'  => $txt,
                ];
            }

            if (empty($tokens)) {
                continue;
            }

            // Sort top-to-bottom (descending PDF Y), then left-to-right (ascending X)
            usort($tokens, static function (array $a, array $b): int {
                if (abs($a['y'] - $b['y']) > 3.5) {
                    return $b['y'] <=> $a['y'];
                }
                return $a['x'] <=> $b['x'];
            });

            // Cluster into visual horizontal lines
            $lines = [];
            foreach ($tokens as $tok) {
                $lastIdx = count($lines) - 1;
                if ($lastIdx >= 0 && abs($tok['y'] - $lines[$lastIdx]['y']) <= 3.5) {
                    $lines[$lastIdx]['tokens'][] = $tok;
                } else {
                    $lines[] = ['y' => $tok['y'], 'tokens' => [$tok]];
                }
            }

            $pageItemsStartIdx = count($items);

            foreach ($lines as $line) {
                $lineTokens = $line['tokens'];
                usort($lineTokens, static fn($a, $b) => $a['x'] <=> $b['x']);

                // Merge tightly adjacent tokens into visual cells
                $cells = [];
                foreach ($lineTokens as $tok) {
                    $lastC = count($cells) - 1;
                    if ($lastC >= 0 && ($tok['x'] - $cells[$lastC]['x_end']) < 9.0) {
                        $gap = $tok['x'] - $cells[$lastC]['x_end'];
                        $sep = ($gap > 1.2) ? ' ' : '';
                        $cells[$lastC]['text'] = trim($cells[$lastC]['text'] . $sep . $tok['text']);
                        $cells[$lastC]['x_end'] = max($cells[$lastC]['x_end'], $tok['x_end']);
                    } else {
                        $cells[] = $tok;
                    }
                }

                $cellTexts = array_map(static fn($c) => $c['text'], $cells);
                $headerMap = self::buildHeaderColumnMap($cellTexts);
                $distinctHeaderFields = count(array_unique(array_values($headerMap)));

                if ($distinctHeaderFields >= 2) {
                    // Learn column X-intervals from this header row
                    $mappedCols = [];
                    foreach ($headerMap as $idx => $field) {
                        $c = $cells[$idx];
                        $mappedCols[] = [
                            'field'    => $field,
                            'label'    => $c['text'],
                            'x_start'  => $c['x'],
                            'x_end'    => $c['x_end'],
                            'x_center' => ($c['x'] + $c['x_end']) / 2.0,
                        ];
                        if (!isset($detectedHeaders[$field])) {
                            $detectedHeaders[$field] = $c['text'];
                        }
                    }
                    usort($mappedCols, static fn($a, $b) => $a['x_start'] <=> $b['x_start']);

                    $columnAnchors = [];
                    $activeFieldMap = [];
                    $cnt = count($mappedCols);
                    for ($i = 0; $i < $cnt; $i++) {
                        $isNumericCol = in_array($mappedCols[$i]['field'], ['final_price', 'unit_cost', 'stock_qty'], true);
                        $prevCenter = $i > 0 ? $mappedCols[$i - 1]['x_center'] : -10000.0;
                        $nextCenter = $i < $cnt - 1 ? $mappedCols[$i + 1]['x_center'] : 100000.0;
                        $xMin = ($i === 0)
                            ? -10000.0
                            : ($isNumericCol
                                ? (($prevCenter + $mappedCols[$i]['x_center']) / 2.0)
                                : min($mappedCols[$i]['x_start'] - 14.0, ($prevCenter + $mappedCols[$i]['x_center']) / 2.0));
                        $xMax = ($i === $cnt - 1)
                            ? 100000.0
                            : (in_array($mappedCols[$i + 1]['field'], ['final_price', 'unit_cost', 'stock_qty'], true)
                                ? (($mappedCols[$i]['x_center'] + $nextCenter) / 2.0)
                                : max($mappedCols[$i + 1]['x_start'] - 14.0, ($mappedCols[$i]['x_center'] + $nextCenter) / 2.0));
                        $columnAnchors[] = [
                            'field'    => $mappedCols[$i]['field'],
                            'numeric'  => $isNumericCol,
                            'x_start'  => $mappedCols[$i]['x_start'],
                            'x_min'    => $xMin,
                            'x_max'    => $xMax,
                            'x_center' => $mappedCols[$i]['x_center'],
                        ];
                        $activeFieldMap[$i] = $mappedCols[$i]['field'];
                    }
                    continue;
                }

                if (empty($columnAnchors)) {
                    continue;
                }

                if (self::isSummaryOrNoiseRow($cellTexts)) {
                    continue;
                }

                // Assign tokens (not merged across columns) to header X-bands
                $buckets = array_fill(0, count($columnAnchors), []);
                foreach ($lineTokens as $tok) {
                    $tokCenter = ($tok['x'] + $tok['x_end']) / 2.0;
                    $tokIsNumeric = (bool)preg_match('/^\(?\$?\s*[\d,]+(?:\.\d{1,4})?\)?$/', $tok['text']);
                    $probeX = $tokIsNumeric ? $tokCenter : $tok['x'];

                    $assignedIdx = null;
                    foreach ($columnAnchors as $aIdx => $anc) {
                        if ($probeX >= $anc['x_min'] && $probeX < $anc['x_max']) {
                            $assignedIdx = $aIdx;
                            break;
                        }
                    }
                    if ($assignedIdx === null) {
                        // Fallback nearest anchor
                        $bestDist = INF;
                        foreach ($columnAnchors as $aIdx => $anc) {
                            $d = $tokIsNumeric ? abs($tokCenter - $anc['x_center']) : abs($tok['x'] - $anc['x_start']);
                            if ($d < $bestDist) {
                                $bestDist = $d;
                                $assignedIdx = $aIdx;
                            }
                        }
                    }
                    if ($assignedIdx !== null) {
                        $buckets[$assignedIdx][] = $tok['text'];
                    }
                }

                $rowTexts = array_map(static fn($parts) => trim(implode(' ', $parts)), $buckets);
                $mapped = self::mapRowByColumns($rowTexts, $activeFieldMap, true);

                if ($mapped !== null) {
                    // Check if this is a wrapped continuation line (no SKU, no price/cost/stock, only name/description)
                    $hasIdentityOrNumbers = ($mapped['sku'] !== '')
                        || ($mapped['has_price'])
                        || ($mapped['has_cost'])
                        || ($mapped['has_stock']);

                    if (!$hasIdentityOrNumbers && count($items) > $pageItemsStartIdx) {
                        $contText = trim($mapped['description'] !== '' ? $mapped['description'] : $mapped['name']);
                        if ($contText !== '' && !self::looksLikeCategoryBanner($contText)) {
                            $lastIdx = count($items) - 1;
                            if ($items[$lastIdx]['description'] !== '') {
                                $items[$lastIdx]['description'] = trim($items[$lastIdx]['description'] . ' ' . $contText);
                            } elseif ($mapped['description'] !== '') {
                                $items[$lastIdx]['description'] = $contText;
                            } else {
                                $items[$lastIdx]['description'] = $contText;
                            }
                        }
                        continue;
                    }

                    if ($mapped['name'] !== '' || $mapped['description'] !== '') {
                        if ($mapped['name'] === '' && $mapped['description'] !== '') {
                            $mapped['name'] = $mapped['description'];
                        }
                        $items[] = $mapped;
                    }
                }
            }
        }

        return ['items' => $items, 'detected_headers' => $detectedHeaders];
    }

    /**
     * Fallback PDF parser when coordinate-based table header reconstruction didn't trigger.
     */
    private static function extractPdfProductsFromText(string $text): array
    {
        $lines = preg_split('/\r\n|\r|\n/', $text) ?: [];

        // Sub-strategy A: Pipe / tab / multi-space table lines
        $splitMatrix = [];
        foreach ($lines as $rawLine) {
            $line = trim($rawLine);
            if ($line === '') {
                continue;
            }
            if (strpos($line, '|') !== false) {
                $parts = array_values(array_filter(array_map('trim', explode('|', $line)), static fn($v) => $v !== ''));
            } elseif (strpos($line, "\t") !== false) {
                $parts = array_map('trim', explode("\t", $line));
            } else {
                $parts = array_map('trim', preg_split('/\s{2,}/', $line) ?: []);
            }
            if (count($parts) >= 2) {
                $splitMatrix[] = $parts;
            }
        }

        if (!empty($splitMatrix)) {
            $scanMax = min(count($splitMatrix), 30);
            for ($i = 0; $i < $scanMax; $i++) {
                $hMap = self::buildHeaderColumnMap($splitMatrix[$i]);
                if (count(array_unique(array_values($hMap))) >= 2) {
                    $extracted = self::extractProductsFromMatrix(array_slice($splitMatrix, $i));
                    if (!empty($extracted['items'])) {
                        return $extracted;
                    }
                    break;
                }
            }
        }

        // Sub-strategy B: Labeled blocks (SKU: ..., Product Name: ..., Price: ...)
        $blockItems = self::extractLabeledPdfBlocks($lines);
        if (!empty($blockItems)) {
            return [
                'items'            => $blockItems,
                'detected_headers' => ['sku' => 'Labeled SKU', 'name' => 'Labeled Product Name', 'final_price' => 'Labeled Price'],
            ];
        }

        // Sub-strategy C: Catalog/price-sheet line pattern matching
        $patternItems = [];
        foreach ($lines as $rawLine) {
            $line = self::cleanCellText($rawLine);
            if ($line === '' || mb_strlen($line, 'UTF-8') < 5) {
                continue;
            }
            if (self::isSummaryOrNoiseText($line)) {
                continue;
            }
            if (self::buildHeaderColumnMap(preg_split('/\s{2,}|\t|\|/', $line) ?: []) !== []) {
                $candMap = self::buildHeaderColumnMap(preg_split('/\s{2,}|\t|\|/', $line) ?: []);
                if (count(array_unique(array_values($candMap))) >= 2) {
                    continue;
                }
            }

            // Pattern 1: <SKU>  <Name/Desc>  $Price  [$Cost]  [Stock]
            if (preg_match('/^([A-Z0-9][A-Z0-9._\-\/]{1,28})\s+(.+?)\s+\$\s*([\d,]+(?:\.\d{1,2})?)(?:\s+\$\s*([\d,]+(?:\.\d{1,2})?))?(?:\s+(\d{1,6}))?\s*$/i', $line, $m)) {
                $skuCand = trim($m[1]);
                $nameCand = trim($m[2]);
                if (!self::looksLikeStopWordSku($skuCand) && $nameCand !== '' && preg_match('/[a-zA-Z]/', $nameCand)) {
                    $patternItems[] = [
                        'sku'              => $skuCand,
                        'name'             => $nameCand,
                        'description'      => '',
                        'collection'       => 'GENERAL',
                        'final_price'      => self::parseMoneyNumber($m[3]) ?? 0.0,
                        'unit_cost'        => isset($m[4]) && $m[4] !== '' ? (self::parseMoneyNumber($m[4]) ?? 0.0) : 0.0,
                        'stock_qty'        => isset($m[5]) && $m[5] !== '' ? (int)$m[5] : 0,
                        'default_location' => 'MAIN WAREHOUSE',
                        'has_price'        => true,
                        'has_cost'         => isset($m[4]) && $m[4] !== '',
                        'has_stock'        => isset($m[5]) && $m[5] !== '',
                    ];
                    continue;
                }
            }

            // Pattern 2: <Product Name>   $Price  (without SKU, or SKU - Name - $Price)
            if (preg_match('/^(.{3,200}?)\s+\$\s*([\d,]+\.\d{2})(?:\s+\$\s*([\d,]+\.\d{2}))?\s*$/', $line, $m)) {
                $left = trim($m[1], " \t-|•");
                if ($left === '' || self::isSummaryOrNoiseText($left) || !preg_match('/[a-zA-Z]{2,}/', $left)) {
                    continue;
                }
                $sku = '';
                $name = $left;
                if (preg_match('/^([A-Z0-9][A-Z0-9._\-]{2,24})\s*[-–|:]\s*(.+)$/i', $left, $sm)) {
                    $sku = trim($sm[1]);
                    $name = trim($sm[2]);
                }
                $patternItems[] = [
                    'sku'              => $sku,
                    'name'             => $name,
                    'description'      => '',
                    'collection'       => 'GENERAL',
                    'final_price'      => self::parseMoneyNumber($m[2]) ?? 0.0,
                    'unit_cost'        => isset($m[3]) && $m[3] !== '' ? (self::parseMoneyNumber($m[3]) ?? 0.0) : 0.0,
                    'stock_qty'        => 0,
                    'default_location' => 'MAIN WAREHOUSE',
                    'has_price'        => true,
                    'has_cost'         => isset($m[3]) && $m[3] !== '',
                    'has_stock'        => false,
                ];
            }
        }

        return [
            'items'            => $patternItems,
            'detected_headers' => !empty($patternItems)
                ? ['sku' => 'Detected Code/SKU', 'name' => 'Detected Product Line', 'final_price' => 'Detected Price']
                : [],
        ];
    }

    private static function extractLabeledPdfBlocks(array $lines): array
    {
        $items = [];
        $current = null;
        $flush = static function () use (&$current, &$items): void {
            if ($current !== null && ($current['name'] !== '' || $current['description'] !== '')) {
                if ($current['name'] === '') {
                    $current['name'] = $current['description'];
                }
                $items[] = $current;
            }
            $current = null;
        };
        $blankRec = static fn(): array => [
            'sku'              => '',
            'name'             => '',
            'description'      => '',
            'collection'       => 'GENERAL',
            'final_price'      => 0.0,
            'unit_cost'        => 0.0,
            'stock_qty'        => 0,
            'default_location' => 'MAIN WAREHOUSE',
            'has_price'        => false,
            'has_cost'         => false,
            'has_stock'        => false,
        ];

        foreach ($lines as $raw) {
            $line = self::cleanCellText($raw);
            if ($line === '') {
                continue;
            }
            if (preg_match('/^(?:Product Name|Item Name|Title)\s*[:\-]\s*(.+)$/i', $line, $m)) {
                if ($current !== null && $current['name'] !== '') {
                    $flush();
                }
                $current ??= $blankRec();
                $current['name'] = trim($m[1]);
            } elseif (preg_match('/^(?:SKU|Item #|Item No\.?|Part #|Part No\.?)\s*[:\-]\s*(.+)$/i', $line, $m)) {
                if ($current !== null && $current['sku'] !== '') {
                    $flush();
                }
                $current ??= $blankRec();
                $current['sku'] = trim($m[1]);
            } elseif ($current !== null && preg_match('/^(?:Description|Details|Specs)\s*[:\-]\s*(.+)$/i', $line, $m)) {
                $current['description'] = trim($m[1]);
            } elseif ($current !== null && preg_match('/^(?:Collection|Category|Group)\s*[:\-]\s*(.+)$/i', $line, $m)) {
                $current['collection'] = trim($m[1]);
            } elseif ($current !== null && preg_match('/^(?:Price|Selling Price|Unit Price|MSRP)\s*[:\-]\s*(.+)$/i', $line, $m)) {
                $p = self::parseMoneyNumber($m[1]);
                if ($p !== null) {
                    $current['final_price'] = $p;
                    $current['has_price'] = true;
                }
            } elseif ($current !== null && preg_match('/^(?:Unit Cost|Cost|COGS|Dealer Cost)\s*[:\-]\s*(.+)$/i', $line, $m)) {
                $c = self::parseMoneyNumber($m[1]);
                if ($c !== null) {
                    $current['unit_cost'] = $c;
                    $current['has_cost'] = true;
                }
            } elseif ($current !== null && preg_match('/^(?:Stock|Stock Qty|Qty|Quantity)\s*[:\-]\s*(\d+)/i', $line, $m)) {
                $current['stock_qty'] = (int)$m[1];
                $current['has_stock'] = true;
            } elseif ($current !== null && preg_match('/^(?:Location|Warehouse)\s*[:\-]\s*(.+)$/i', $line, $m)) {
                $current['default_location'] = trim($m[1]);
            }
        }
        $flush();
        return count($items) >= 1 ? $items : [];
    }

    /**
     * Maps a header row into [colIndex => canonicalField].
     */
    private static function buildHeaderColumnMap(array $row, array $matrix = [], int $headerRowIdx = -1): array
    {
        $map = [];
        $usedFields = [];
        $priorities = [];

        foreach ($row as $colIdx => $rawHeader) {
            [$field, $prio] = self::canonicalProductHeader((string)$rawHeader);
            if ($field === '') {
                continue;
            }
            $cIdx = (int)$colIdx;
            $shouldReplace = !isset($usedFields[$field]) || $prio > $priorities[$field];
            if (
                !$shouldReplace &&
                $prio === $priorities[$field] &&
                $headerRowIdx >= 0 &&
                !empty($matrix)
            ) {
                // When identical headers appear twice (e.g. duplicate PO PRICE columns), prefer the fuller column
                $prevFilled = self::countNonEmptyColumnCells($matrix, $headerRowIdx + 1, $usedFields[$field]);
                $nextFilled = self::countNonEmptyColumnCells($matrix, $headerRowIdx + 1, $cIdx);
                if ($nextFilled > $prevFilled) {
                    $shouldReplace = true;
                }
            }
            if ($shouldReplace) {
                if (isset($usedFields[$field])) {
                    unset($map[$usedFields[$field]]);
                }
                $map[$cIdx] = $field;
                $usedFields[$field] = $cIdx;
                $priorities[$field] = $prio;
            }
        }

        // If 'description' was detected without 'name', keep 'description' in map (row mapper promotes it to 'name')
        return $map;
    }

    private static function countNonEmptyColumnCells(array $matrix, int $startRow, int $colIdx): int
    {
        $count = 0;
        $total = count($matrix);
        for ($r = max(0, $startRow); $r < $total; $r++) {
            if (trim((string)($matrix[$r][$colIdx] ?? '')) !== '') {
                $count++;
            }
        }
        return $count;
    }

    private static function normalizeHeaderToken(string $raw): string
    {
        $clean = strtolower(trim($raw));
        if ($clean === '' || mb_strlen($clean, 'UTF-8') > 64) {
            return '';
        }
        $clean = str_replace(['#', '%', '&', '/'], [' no ', ' pct ', ' and ', ' '], $clean);
        return trim((string)preg_replace('/[^a-z0-9]+/', '_', $clean), '_');
    }

    private static function findContextualColumn(array $headerRow, array $tokens): ?int
    {
        foreach ($headerRow as $colIdx => $raw) {
            $norm = self::normalizeHeaderToken((string)$raw);
            if ($norm !== '' && in_array($norm, $tokens, true)) {
                return (int)$colIdx;
            }
        }
        return null;
    }

    private static function extractSingleCellSectionBanner(array $row): ?string
    {
        $nonEmpty = [];
        foreach ($row as $cell) {
            $text = self::cleanCellText((string)$cell);
            if ($text !== '') {
                $nonEmpty[] = $text;
            }
        }
        if (count($nonEmpty) !== 1) {
            return null;
        }
        $only = $nonEmpty[0];
        if (mb_strlen($only, 'UTF-8') > 100 || !preg_match('/[A-Z]/i', $only)) {
            return null;
        }
        // Ignore pure currency / numeric cells
        if (preg_match('/^[\$\(\)\d,.\s%\-]+$/', $only)) {
            return null;
        }
        return $only;
    }

    private static function findPrecedingSectionBanner(array $matrix, int $headerRowIdx): string
    {
        for ($r = $headerRowIdx - 1; $r >= 0; $r--) {
            $banner = self::extractSingleCellSectionBanner($matrix[$r]);
            if ($banner !== null) {
                return $banner;
            }
            $nonEmpty = 0;
            foreach ($matrix[$r] as $cell) {
                if (trim((string)$cell) !== '') {
                    $nonEmpty++;
                }
            }
            if ($nonEmpty >= 2) {
                break;
            }
        }
        return '';
    }

    private static function mapMatrixProductRow(
        array $row,
        array $bestMap,
        ?int $sizeColIdx,
        ?int $caseQtyColIdx,
        bool $hasExplicitColl,
        string $currentSection
    ): ?array {
        if ($sizeColIdx === null) {
            return self::mapRowByColumns($row, $bestMap);
        }

        $augRow = $row;
        $augMap = $bestMap;
        $sizeVal = self::cleanCellText((string)($row[$sizeColIdx] ?? ''));
        if ($sizeVal !== '') {
            $augRow['__ctx_name'] = $currentSection !== '' ? ($currentSection . ' - ' . $sizeVal) : $sizeVal;
            $augMap['__ctx_name'] = 'name';
        }
        if ($caseQtyColIdx !== null) {
            $caseVal = self::cleanCellText((string)($row[$caseQtyColIdx] ?? ''));
            if ($caseVal !== '') {
                $augRow['__ctx_desc'] = $caseVal . ' pcs/case';
                $augMap['__ctx_desc'] = 'description';
            }
        }
        if (!$hasExplicitColl && $currentSection !== '') {
            $augRow['__ctx_coll'] = $currentSection;
            $augMap['__ctx_coll'] = 'collection';
        }
        return self::mapRowByColumns($augRow, $augMap);
    }

    /**
     * Returns [canonicalField, matchConfidence] for a column header string.
     */
    private static function canonicalProductHeader(string $raw): array
    {
        $clean = strtolower(trim($raw));
        if ($clean === '' || mb_strlen($clean, 'UTF-8') > 64) {
            return ['', 0];
        }
        $clean = str_replace(['#', '%', '&', '/'], [' no ', ' pct ', ' and ', ' '], $clean);
        $norm = trim((string)preg_replace('/[^a-z0-9]+/', '_', $clean), '_');
        if ($norm === '') {
            return ['', 0];
        }

        $exactMap = [
            // SKU
            'sku'                 => ['sku', 10],
            'product_sku'         => ['sku', 10],
            'item_sku'            => ['sku', 10],
            'item_no'             => ['sku', 9],
            'item_number'         => ['sku', 9],
            'item_code'           => ['sku', 9],
            'part_no'             => ['sku', 9],
            'part_number'         => ['sku', 9],
            'part_no_'            => ['sku', 9],
            'part'                => ['sku', 7],
            'product_code'        => ['sku', 9],
            'prod_code'           => ['sku', 9],
            'product_no'          => ['sku', 8],
            'catalog_no'          => ['sku', 8],
            'catalog_number'      => ['sku', 8],
            'mpn'                 => ['sku', 8],
            'mfg_part'            => ['sku', 8],
            'mfg_part_no'         => ['sku', 8],
            'oem_part'            => ['sku', 8],
            'oem_no'              => ['sku', 8],
            'model'               => ['sku', 7],
            'model_no'            => ['sku', 8],
            'model_number'        => ['sku', 8],
            'upc'                 => ['sku', 6],
            'barcode'             => ['sku', 6],
            'code'                => ['sku', 6],

            // Name
            'name'                => ['name', 10],
            'product_name'        => ['name', 10],
            'product'             => ['name', 9],
            'item_name'           => ['name', 9],
            'product_title'       => ['name', 9],
            'title'               => ['name', 8],
            'short_name'          => ['name', 8],
            'short_description'   => ['name', 8],
            'item_title'          => ['name', 8],
            'goods'               => ['name', 7],
            'service'             => ['name', 7],
            'service_name'        => ['name', 8],
            'item'                => ['name', 6],

            // Description
            'description'         => ['description', 10],
            'product_description' => ['description', 10],
            'item_description'    => ['description', 9],
            'long_description'    => ['description', 9],
            'desc'                => ['description', 8],
            'details'             => ['description', 8],
            'specs'               => ['description', 8],
            'specifications'      => ['description', 8],
            'compatibility'       => ['description', 8],
            'compatible_models'   => ['description', 8],
            'fits'                => ['description', 7],
            'notes'               => ['description', 6],
            'note'                => ['description', 6],

            // Collection / Category
            'collection'          => ['collection', 10],
            'category'            => ['collection', 10],
            'product_category'    => ['collection', 10],
            'item_category'       => ['collection', 9],
            'item_family'         => ['collection', 10],
            'product_family'      => ['collection', 10],
            'family'              => ['collection', 8],
            'cat'                 => ['collection', 8],
            'group'               => ['collection', 7],
            'item_group'          => ['collection', 9],
            'product_group'       => ['collection', 8],
            'product_type'        => ['collection', 8],
            'department'          => ['collection', 7],
            'class'               => ['collection', 7],
            'brand'               => ['collection', 6],
            'line'                => ['collection', 6],

            // Selling Price
            'final_price'          => ['final_price', 10],
            'selling_price'        => ['final_price', 10],
            'sales_price'          => ['final_price', 10],
            'sell_price'           => ['final_price', 10],
            'sale_price'           => ['final_price', 9],
            'unit_price'           => ['final_price', 9],
            'price'                => ['final_price', 9],
            'original_price'       => ['final_price', 9],
            'retail_price'         => ['final_price', 9],
            'list_price'           => ['final_price', 8],
            'website_price'        => ['final_price', 7],
            'web_price'            => ['final_price', 7],
            'msrp'                 => ['final_price', 8],
            'resale_price'         => ['final_price', 8],
            'customer_price'       => ['final_price', 9],
            'selling_price_usd'    => ['final_price', 10],
            'price_usd'            => ['final_price', 9],
            'with_20_pct_discount' => ['final_price', 6],
            'price_a'              => ['final_price', 6],
            'price_b'              => ['final_price', 6],
            'price_c'              => ['final_price', 6],
            'price_disc_a'         => ['final_price', 6],
            'price_disc_b'         => ['final_price', 6],
            'price_disc_c'         => ['final_price', 6],
            'rate'                 => ['final_price', 7],
            'amount'               => ['final_price', 6],

            // Unit Cost
            'unit_cost'            => ['unit_cost', 10],
            'purchase_price'       => ['unit_cost', 10],
            'purchase_cost'        => ['unit_cost', 9],
            'purchase_cost_zone_a' => ['unit_cost', 9],
            'purchase_cost_zone_b' => ['unit_cost', 8],
            'pallet_cost'          => ['unit_cost', 7],
            'po_price'             => ['unit_cost', 9],
            'cost'                 => ['unit_cost', 9],
            'cogs'                 => ['unit_cost', 10],
            'dealer_cost'          => ['unit_cost', 9],
            'wholesale_cost'       => ['unit_cost', 9],
            'wholesale_price'      => ['unit_cost', 8],
            'buy_price'            => ['unit_cost', 9],
            'vendor_cost'          => ['unit_cost', 9],
            'net_cost'             => ['unit_cost', 9],
            'standard_cost'        => ['unit_cost', 9],
            'our_cost'             => ['unit_cost', 9],
            'dealer_price'         => ['unit_cost', 8],
            'unit_cost_usd'        => ['unit_cost', 10],
            'cost_usd'             => ['unit_cost', 9],

            // Stock Qty
            'stock_qty'           => ['stock_qty', 10],
            'stock'               => ['stock_qty', 10],
            'initial_stock'       => ['stock_qty', 10],
            'initial_stock_qty'   => ['stock_qty', 10],
            'qty_on_hand'         => ['stock_qty', 10],
            'on_hand'             => ['stock_qty', 9],
            'qoh'                 => ['stock_qty', 9],
            'qty'                 => ['stock_qty', 8],
            'quantity'            => ['stock_qty', 8],
            'inventory'           => ['stock_qty', 8],
            'available'           => ['stock_qty', 7],
            'avail_qty'           => ['stock_qty', 8],
            'in_stock'            => ['stock_qty', 8],
            'units'               => ['stock_qty', 6],

            // Default Location
            'default_location'           => ['default_location', 10],
            'location'                   => ['default_location', 10],
            'warehouse'                  => ['default_location', 9],
            'warehouse_location'         => ['default_location', 10],
            'receiving_storage_location' => ['default_location', 10],
            'picking_storage_location'   => ['default_location', 9],
            'whse'                       => ['default_location', 8],
            'bin'                        => ['default_location', 7],
            'storage_location'           => ['default_location', 9],
        ];

        if (isset($exactMap[$norm])) {
            return $exactMap[$norm];
        }

        // Substring fallbacks for multi-word headers (e.g. "Unit Cost (COGS / USD)")
        if (strpos($norm, 'unit_cost') !== false || strpos($norm, 'cogs') !== false || strpos($norm, 'dealer_cost') !== false || strpos($norm, 'purchase_cost') !== false || strpos($norm, 'po_price') !== false) {
            return ['unit_cost', 7];
        }
        if (strpos($norm, 'selling_price') !== false || strpos($norm, 'unit_price') !== false || strpos($norm, 'final_price') !== false) {
            return ['final_price', 7];
        }
        if (strpos($norm, 'product_name') !== false || strpos($norm, 'item_name') !== false) {
            return ['name', 7];
        }
        if (strpos($norm, 'stock_qty') !== false || strpos($norm, 'on_hand') !== false) {
            return ['stock_qty', 7];
        }
        if (strpos($norm, 'location') !== false || strpos($norm, 'warehouse') !== false) {
            return ['default_location', 7];
        }
        if (strpos($norm, 'collection') !== false || strpos($norm, 'category') !== false) {
            return ['collection', 7];
        }

        return ['', 0];
    }

    private static function inferColumnsWithoutHeaders(array $matrix, int $colCount): array
    {
        if ($colCount <= 0) {
            return [];
        }
        $sample = array_slice($matrix, 0, 20);
        $stats = [];
        for ($c = 0; $c < $colCount; $c++) {
            $nonEmpty = 0;
            $moneyLike = 0;
            $intLike = 0;
            $codeLike = 0;
            $textLenSum = 0;
            foreach ($sample as $row) {
                $val = trim((string)($row[$c] ?? ''));
                if ($val === '') {
                    continue;
                }
                $nonEmpty++;
                $textLenSum += mb_strlen($val, 'UTF-8');
                if (preg_match('/^\$?\s*[\d,]+\.\d{2}$/', $val)) {
                    $moneyLike++;
                } elseif (preg_match('/^\d{1,6}$/', $val)) {
                    $intLike++;
                } elseif (preg_match('/^[A-Z0-9._\-\/]{2,24}$/i', $val) && mb_strlen($val, 'UTF-8') <= 24) {
                    $codeLike++;
                }
            }
            $stats[$c] = [
                'nonEmpty' => $nonEmpty,
                'money'    => $moneyLike,
                'int'      => $intLike,
                'code'     => $codeLike,
                'avgLen'   => $nonEmpty > 0 ? ($textLenSum / $nonEmpty) : 0,
            ];
        }

        $map = [];
        $assigned = [];
        // Longest text column -> name
        $bestNameCol = null;
        $bestAvg = 0.0;
        foreach ($stats as $c => $st) {
            if ($st['nonEmpty'] > 0 && $st['money'] === 0 && $st['avgLen'] > $bestAvg) {
                $bestAvg = $st['avgLen'];
                $bestNameCol = $c;
            }
        }
        if ($bestNameCol !== null) {
            $map[$bestNameCol] = 'name';
            $assigned[$bestNameCol] = true;
        }
        // Short code column -> sku
        foreach ($stats as $c => $st) {
            if (!isset($assigned[$c]) && $st['code'] > 0 && $st['avgLen'] <= 24) {
                $map[$c] = 'sku';
                $assigned[$c] = true;
                break;
            }
        }
        // Money columns -> price, then cost
        $moneyCols = [];
        foreach ($stats as $c => $st) {
            if (!isset($assigned[$c]) && $st['money'] > 0) {
                $moneyCols[] = $c;
            }
        }
        if (!empty($moneyCols)) {
            $map[$moneyCols[0]] = 'final_price';
            $assigned[$moneyCols[0]] = true;
            if (isset($moneyCols[1])) {
                $map[$moneyCols[1]] = 'unit_cost';
                $assigned[$moneyCols[1]] = true;
            }
        }
        // Int column -> stock_qty
        foreach ($stats as $c => $st) {
            if (!isset($assigned[$c]) && $st['int'] > 0) {
                $map[$c] = 'stock_qty';
                $assigned[$c] = true;
                break;
            }
        }
        return $map;
    }

    private static function mapRowByColumns(array $row, array $colMap, bool $allowNoNameForPdfContinuation = false): ?array
    {
        $raw = [
            'sku'              => '',
            'name'             => '',
            'description'      => '',
            'collection'       => '',
            'final_price'      => '',
            'unit_cost'        => '',
            'stock_qty'        => '',
            'default_location' => '',
        ];

        foreach ($colMap as $colIdx => $field) {
            if (array_key_exists($colIdx, $row) && in_array($field, self::CANONICAL_FIELDS, true)) {
                $val = self::cleanCellText((string)$row[$colIdx]);
                if ($val !== '') {
                    $raw[$field] = $raw[$field] === '' ? $val : ($raw[$field] . ' ' . $val);
                }
            }
        }

        if ($raw['name'] === '' && $raw['description'] !== '') {
            $raw['name'] = $raw['description'];
            $raw['description'] = '';
        }

        if (!$allowNoNameForPdfContinuation && $raw['name'] === '' && $raw['sku'] === '') {
            return null;
        }
        if ($allowNoNameForPdfContinuation && $raw['name'] === '' && $raw['description'] === '' && $raw['sku'] === '') {
            return null;
        }

        $parsedPrice = self::parseMoneyNumber($raw['final_price']);
        $parsedCost = self::parseMoneyNumber($raw['unit_cost']);
        $parsedStock = self::parseMoneyNumber($raw['stock_qty']);

        return [
            'sku'              => $raw['sku'],
            'name'             => $raw['name'],
            'description'      => $raw['description'],
            'collection'       => $raw['collection'] !== '' ? $raw['collection'] : 'GENERAL',
            'final_price'      => $parsedPrice !== null ? max(0.0, round($parsedPrice, 2)) : 0.0,
            'unit_cost'        => $parsedCost !== null ? max(0.0, round($parsedCost, 2)) : 0.0,
            'stock_qty'        => $parsedStock !== null ? max(0, (int)round($parsedStock)) : 0,
            'default_location' => $raw['default_location'] !== '' ? $raw['default_location'] : 'MAIN WAREHOUSE',
            'has_price'        => $raw['final_price'] !== '' && $parsedPrice !== null,
            'has_cost'         => $raw['unit_cost'] !== '' && $parsedCost !== null,
            'has_stock'        => $raw['stock_qty'] !== '' && $parsedStock !== null,
        ];
    }

    private static function normalizeAndMatchExisting(mysqli $conn, array $rawRows, bool $canManageInventory): array
    {
        $hasId = Connection::columnExists($conn, 'products', 'id');
        $existingRows = Connection::fetchAll(
            $conn,
            ($hasId ? 'SELECT id, sku, name, final_price' : 'SELECT 0 AS id, sku, name, final_price') . ' FROM products'
        );
        $bySku = [];
        $byName = [];
        foreach ($existingRows as $er) {
            $eSku = normalize_upper((string)($er['sku'] ?? ''));
            $eName = normalize_upper((string)($er['name'] ?? ''));
            if ($eSku !== '') {
                $bySku[$eSku] = $er;
            }
            if ($eName !== '' && !isset($byName[$eName])) {
                $byName[$eName] = $er;
            }
        }

        $seenSkusInFile = [];
        $out = [];

        foreach ($rawRows as $idx => $r) {
            $sku = self::clampStr(normalize_upper((string)($r['sku'] ?? '')), 50);
            $name = self::clampStr(normalize_upper((string)($r['name'] ?? '')), 255);
            $desc = self::clampStr(self::cleanDesc((string)($r['description'] ?? '')), 500);
            if ($name === '' && $desc !== '') {
                $name = self::clampStr(normalize_upper($desc), 255);
            }
            $collection = self::clampStr(normalize_upper((string)($r['collection'] ?? '')), 100) ?: 'GENERAL';
            $price = max(0.0, round((float)($r['final_price'] ?? 0), 2));

            $warnings = [];
            if ($name === '') {
                $warnings[] = 'Product name is required';
            }
            if ($sku === '') {
                $warnings[] = 'SKU blank (will auto-generate on import)';
            }

            $dupInFile = false;
            if ($sku !== '') {
                if (isset($seenSkusInFile[$sku])) {
                    $dupInFile = true;
                    $warnings[] = "Duplicate SKU in file (first seen at row #{$seenSkusInFile[$sku]})";
                } else {
                    $seenSkusInFile[$sku] = $idx + 1;
                }
            }

            $matchStatus = 'new';
            $existingId = null;
            $existingName = null;
            $existingPrice = null;

            if ($sku !== '' && isset($bySku[$sku])) {
                $matchStatus = 'existing_sku';
                $existingId = (int)($bySku[$sku]['id'] ?? 0);
                $existingName = (string)($bySku[$sku]['name'] ?? '');
                $existingPrice = round((float)($bySku[$sku]['final_price'] ?? 0), 2);
                $warnings[] = 'SKU already exists in catalog';
            } elseif ($sku === '' && $name !== '' && isset($byName[$name])) {
                $matchStatus = 'existing_name';
                $existingId = (int)($byName[$name]['id'] ?? 0);
                $existingName = (string)($byName[$name]['name'] ?? '');
                $existingPrice = round((float)($byName[$name]['final_price'] ?? 0), 2);
                $warnings[] = 'Product with this exact name already exists';
            }

            $rowOut = [
                'row_index'           => $idx + 1,
                'sku'                 => $sku,
                'name'                => $name,
                'description'         => $desc,
                'collection'          => $collection,
                'final_price'         => $price,
                'match_status'        => $matchStatus,
                'existing_product_id' => $existingId,
                'existing_name'       => $existingName,
                'existing_price'      => $existingPrice,
                'duplicate_in_file'   => $dupInFile,
                'warnings'            => $warnings,
                'valid'               => ($name !== ''),
            ];

            if ($canManageInventory) {
                $rowOut['unit_cost'] = max(0.0, round((float)($r['unit_cost'] ?? 0), 2));
                $rowOut['stock_qty'] = max(0, (int)round((float)($r['stock_qty'] ?? 0)));
                $rowOut['default_location'] = self::clampStr(normalize_upper((string)($r['default_location'] ?? '')), 120) ?: 'MAIN WAREHOUSE';
            }

            $out[] = $rowOut;
        }

        return $out;
    }

    private static function isMatrixHeaderRepeat(array $row, array $colMap): bool
    {
        $matches = 0;
        foreach ($colMap as $colIdx => $field) {
            $cell = (string)($row[$colIdx] ?? '');
            [$detected] = self::canonicalProductHeader($cell);
            if ($detected === $field) {
                $matches++;
            }
        }
        return $matches >= 2;
    }

    private static function isSummaryOrNoiseRow(array $row): bool
    {
        $joined = trim(implode(' ', array_map(static fn($v) => trim((string)$v), $row)));
        if ($joined === '') {
            return true;
        }
        return self::isSummaryOrNoiseText($joined);
    }

    private static function isSummaryOrNoiseText(string $text): bool
    {
        $t = trim($text);
        if (preg_match('/^(?:page\s+\d+(?:\s+of\s+\d+)?|printed\s+on|generated\s+on)\b/i', $t)) {
            return true;
        }
        if (preg_match('/^(?:sub[\s\-]?total|grand\s+total|total\s+due|balance\s+due|sales\s+tax|tax\b|shipping\b|freight\b|discount\b|amount\s+paid)\s*[:\$]/i', $t)) {
            return true;
        }
        if (preg_match('/^(?:subtotal|total|grand total)\s+\$?[\d,]+\.\d{2}$/i', $t)) {
            return true;
        }
        if (preg_match('/^(?:sub[\s\-]?total|grand\s+total|total)(?:\s*\(\d|\s*[:\-]|\s+\d[\d,]*\s*(?:product|item|sku)?s?\b)/i', $t)) {
            return true;
        }
        return false;
    }

    private static function looksLikeGenericHeader(array $row): bool
    {
        $hasMoney = false;
        foreach ($row as $cell) {
            $s = trim((string)$cell);
            if (preg_match('/^\$?\s*[\d,]+\.\d{2}$/', $s)) {
                $hasMoney = true;
                break;
            }
        }
        if ($hasMoney) {
            return false;
        }
        return count(self::buildHeaderColumnMap($row)) >= 1;
    }

    private static function looksLikeCategoryBanner(string $text): bool
    {
        $t = trim($text);
        return strlen($t) <= 36 && strtoupper($t) === $t && !preg_match('/\d/', $t);
    }

    private static function looksLikeStopWordSku(string $token): bool
    {
        $up = strtoupper(trim($token));
        return in_array($up, [
            'PAGE', 'DATE', 'TOTAL', 'SUBTOTAL', 'TAX', 'QTY', 'SKU', 'ITEM',
            'PART', 'PRICE', 'COST', 'NOTE', 'NOTES', 'PHONE', 'FAX', 'EMAIL',
            'BILL', 'SHIP', 'ORDER', 'INVOICE', 'QUOTE', 'PO', 'SO',
        ], true);
    }

    private static function parseMoneyNumber($raw): ?float
    {
        if (is_int($raw) || is_float($raw)) {
            return (float)$raw;
        }
        $s = trim((string)$raw);
        if ($s === '' || $s === '-' || strcasecmp($s, 'N/A') === 0) {
            return null;
        }
        $s = str_ireplace(['USD', '$', ',', ' '], '', $s);
        if (preg_match('/^\(([\d.]+)\)$/', $s, $m)) {
            $s = '-' . $m[1];
        }
        if (!is_numeric($s)) {
            if (preg_match('/-?\d+(?:\.\d+)?/', $s, $m)) {
                return (float)$m[0];
            }
            return null;
        }
        return (float)$s;
    }

    private static function cleanCellText(string $val): string
    {
        $val = str_replace(["\r\n", "\r", "\n", "\t"], ' ', $val);
        $val = preg_replace('/\s+/u', ' ', $val) ?? $val;
        return trim($val);
    }

    private static function cleanDesc(string $val): string
    {
        $val = str_replace(["\r\n", "\r", "\n", "\t"], ' ', $val);
        $val = preg_replace('/\s+/u', ' ', $val) ?? $val;
        return trim($val);
    }

    private static function clampStr(string $val, int $maxChars): string
    {
        if ($val === '' || $maxChars <= 0) {
            return '';
        }
        return function_exists('mb_substr')
            ? mb_substr($val, 0, $maxChars, 'UTF-8')
            : substr($val, 0, $maxChars);
    }
}
