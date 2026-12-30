<?php

namespace Mdash\Services;

use Mdash\Database\Connection;
use mysqli;
use Smalot\PdfParser\Parser;

require_once MDASH_BACKEND_ROOT . '/access/UploadGuard.php';

/**
 * Parses legacy OneUp-style invoice PDFs into structured header & line-item data
 * so staff can review/confirm before importing them into editable ERP invoices.
 */
class LegacyInvoicePdfParserService
{
    /**
     * Resolves the matching legacy `invoice` row (with an attached PDF file) for an ERP invoice.
     *
     * @return array{invoice_id:int,invoice_no:string,invoice_file:string,status:string,file_path:?string}|null
     */
    public static function resolveLegacyInvoiceRecord(
        mysqli $conn,
        string $invoiceNo,
        int $customerId = 0
    ): ?array {
        if (!Connection::tableExists($conn, 'invoice')) {
            return null;
        }
        $normKey = ErpDirectoryService::normalizeInvoiceNoKey($invoiceNo);
        if ($normKey === '') {
            return null;
        }
        $upperNo = strtoupper(trim($invoiceNo));
        $row = null;
        if ($customerId > 0) {
            $row = Connection::fetchOne(
                $conn,
                "SELECT invoice_id, invoice_no, invoice_file, COALESCE(status, '') AS status
                 FROM invoice
                 WHERE (is_deleted = 0 OR is_deleted IS NULL)
                   AND invoice_file IS NOT NULL AND TRIM(invoice_file) != ''
                   AND customerID = ?
                   AND (UPPER(TRIM(invoice_no)) = ? OR REPLACE(UPPER(TRIM(LEADING '#' FROM TRIM(invoice_no))), ' ', '') = ?)
                 ORDER BY invoice_id DESC LIMIT 1",
                'iss',
                [$customerId, $upperNo, $normKey]
            );
        }
        if (!$row) {
            $row = Connection::fetchOne(
                $conn,
                "SELECT invoice_id, invoice_no, invoice_file, COALESCE(status, '') AS status
                 FROM invoice
                 WHERE (is_deleted = 0 OR is_deleted IS NULL)
                   AND invoice_file IS NOT NULL AND TRIM(invoice_file) != ''
                   AND (UPPER(TRIM(invoice_no)) = ? OR REPLACE(UPPER(TRIM(LEADING '#' FROM TRIM(invoice_no))), ' ', '') = ?)
                 ORDER BY invoice_id DESC LIMIT 1",
                'ss',
                [$upperNo, $normKey]
            );
        }
        if (!$row || empty($row['invoice_file'])) {
            return null;
        }

        $fileName = basename(str_replace('\\', '/', (string)$row['invoice_file']));
        $filePath = mdash_resolve_storage_file('invoices', $fileName, ['uploads/invoices', 'uploads', 'invoices']);

        return [
            'invoice_id'   => (int)$row['invoice_id'],
            'invoice_no'   => (string)$row['invoice_no'],
            'invoice_file' => $fileName,
            'status'       => (string)$row['status'],
            'file_path'    => $filePath,
        ];
    }

    /**
     * Parses a PDF file on disk into structured invoice fields.
     *
     * @return array<string,mixed>
     */
    public static function parsePdfFile(string $filePath): array
    {
        if (!class_exists(Parser::class)) {
            throw new \RuntimeException('PDF parser dependency is not installed. Please run composer install in backend/.', 500);
        }
        if (!is_file($filePath) || !is_readable($filePath)) {
            throw new \RuntimeException('Legacy invoice PDF file could not be read on the server.', 404);
        }

        $parser = new Parser();
        $pdf = $parser->parseFile($filePath);
        $rawText = (string)$pdf->getText();
        return self::parseExtractedText($rawText);
    }

    /**
     * Parses extracted text from a OneUp-format invoice PDF (like `# CINV-11946`).
     *
     * Separated from file I/O so parsing rules can be unit-tested deterministically.
     *
     * @return array<string,mixed>
     */
    public static function parseExtractedText(string $rawText): array
    {
        $warnings = [];
        $text = str_replace(["\r\n", "\r"], "\n", $rawText);
        $text = str_replace(["\xC2\xA0", "\t"], ' ', $text);
        $lines = array_values(array_map(
            static fn(string $l): string => trim((string)preg_replace('/\s+/', ' ', $l)),
            explode("\n", $text)
        ));
        $nonEmpty = array_values(array_filter($lines, static fn(string $l): bool => $l !== ''));

        if (empty($nonEmpty)) {
            return [
                'invoice_no'       => '',
                'invoice_date'     => '',
                'due_date'         => '',
                'payment_terms'    => '',
                'sent_date'        => '',
                'source_so_code'   => '',
                'billing_address'  => '',
                'shipping_address' => '',
                'amount_due'       => null,
                'subtotal'         => null,
                'total'            => null,
                'items'            => [],
                'warnings'         => ['No selectable text was found in this PDF. It may be scanned or image-only; please enter line items manually.'],
                'has_text'         => false,
            ];
        }

        $invoiceNo = '';
        if (preg_match('/#\s*(CINV[-_\s]*\d+|\w[\w-]*\d+)/i', $text, $m)) {
            $invoiceNo = strtoupper(trim((string)preg_replace('/\s+/', '', $m[1])));
        }

        $invoiceDate = '';
        if (preg_match('/#\s*[A-Z0-9-]+\s+(\d{1,2}\/\d{1,2}\/\d{4})/i', $text, $m)) {
            $invoiceDate = self::normalizeDate($m[1]);
        } elseif (preg_match('/\bINVOICE\b[\s\S]{0,120}?(\d{1,2}\/\d{1,2}\/\d{4})/i', $text, $m)) {
            $invoiceDate = self::normalizeDate($m[1]);
        }

        $sentDate = '';
        if (preg_match('/Sent\s+on\s+(\d{1,2}\/\d{1,2}\/\d{4})/i', $text, $m)) {
            $sentDate = self::normalizeDate($m[1]);
        }

        $paymentTerms = '';
        if (preg_match('/\b(Due\s+on\s+receipt|NET\s*\d{1,3}|COD|AUTOPAY)\b/i', $text, $m)) {
            $rawTerm = trim($m[1]);
            $paymentTerms = stripos($rawTerm, 'receipt') !== false ? 'Due on receipt' : strtoupper((string)preg_replace('/\s+/', ' ', $rawTerm));
        }

        $sourceSoCode = '';
        if (preg_match('/Sales\s+order\s*:\s*([A-Za-z0-9_-]+)/i', $text, $m)) {
            $sourceSoCode = strtoupper(trim($m[1]));
        }

        $amountDue = null;
        if (preg_match('/Amount\s+due\s*:\s*\$?\s*([\d,]+\.\d{2})/i', $text, $m)) {
            $amountDue = self::parseMoney($m[1]);
        }

        $subtotal = null;
        if (preg_match('/\bSubtotal\s+\$?\s*([\d,]+\.\d{2})/i', $text, $m)) {
            $subtotal = self::parseMoney($m[1]);
        }

        $total = null;
        if (preg_match('/(?:^|\n)\s*Total\s+\$?\s*([\d,]+\.\d{2})/im', $text, $m)) {
            $total = self::parseMoney($m[1]);
        }

        $dueMeta = InvoiceSyncService::resolveTermsAndDueDate(
            $invoiceDate !== '' ? $invoiceDate : date('Y-m-d'),
            $paymentTerms !== '' ? $paymentTerms : 'Due on receipt'
        );
        $dueDate = $dueMeta['due_date'];

        $tableStart = -1;
        $tableEnd = count($nonEmpty);
        foreach ($nonEmpty as $idx => $line) {
            if ($tableStart === -1 && preg_match('/Item\s+name\s*&?\s*description/i', $line)) {
                $tableStart = $idx + 1;
                continue;
            }
            if ($tableStart !== -1 && preg_match('/^(Subtotal|Sub-?total|Total|Tax|Shipping|Discount|Balance\s+due|Note\s*:|PLEASE\s+SEND)\b/i', $line)) {
                $tableEnd = $idx;
                break;
            }
        }

        $items = [];
        if ($tableStart !== -1 && $tableStart < $tableEnd) {
            while ($tableStart < $tableEnd && preg_match('/^(Qty\.?|Unit\s*price|Amount|Price|Description|Unit)$/i', $nonEmpty[$tableStart])) {
                $tableStart++;
            }
            $tableLines = array_slice($nonEmpty, $tableStart, $tableEnd - $tableStart);
            $items = self::parseTableLines($tableLines);
        } else {
            $warnings[] = 'Could not locate the line-item table header ("Item name & description"). Please verify or enter items manually.';
        }

        if (empty($items) && $tableStart !== -1) {
            $warnings[] = 'Line-item rows could not be parsed automatically. Please verify or enter items manually.';
        }

        $itemsSum = 0.0;
        foreach ($items as $it) {
            $itemsSum += round((float)$it['line_total'], 2);
        }
        $itemsSum = round($itemsSum, 2);

        if ($subtotal === null && $itemsSum > 0) {
            $subtotal = $itemsSum;
        }
        if ($total === null && $amountDue !== null) {
            $total = $amountDue;
        } elseif ($total === null && $subtotal !== null) {
            $total = $subtotal;
        }

        if (!empty($items) && $total !== null && abs($itemsSum - $total) > 0.05) {
            $warnings[] = sprintf(
                'Parsed line items sum ($%s) differs from PDF total ($%s). Please double-check prices, quantities, or discounts before saving.',
                number_format($itemsSum, 2),
                number_format($total, 2)
            );
        }

        return [
            'invoice_no'       => $invoiceNo,
            'invoice_date'     => $invoiceDate,
            'due_date'         => $dueDate,
            'payment_terms'    => $paymentTerms,
            'sent_date'        => $sentDate,
            'source_so_code'   => $sourceSoCode,
            'billing_address'  => '',
            'shipping_address' => '',
            'amount_due'       => $amountDue,
            'subtotal'         => $subtotal,
            'total'            => $total,
            'items_sum'        => $itemsSum,
            'items'            => $items,
            'warnings'         => $warnings,
            'has_text'         => true,
        ];
    }

    /**
     * Parses rows from the OneUp table section.
     * Supports both single-line rows ("DESC 4 $39.735 $158.94") and multi-line rows where
     * "(Reg. price $44.15)" and SKU ("A30008") sit on adjacent lines.
     *
     * @param string[] $tableLines
     * @return array<int,array<string,mixed>>
     */
    private static function parseTableLines(array $tableLines): array
    {
        $items = [];
        $current = null;

        $flush = static function () use (&$current, &$items): void {
            if ($current === null) {
                return;
            }
            $desc = trim((string)preg_replace('/\s+/', ' ', (string)$current['description']));
            $discPct = (float)$current['discount_pct'];

            if (preg_match('/\(\s*([\d.]+)\s*%\s*off\s*\)/i', $desc, $dm)) {
                if ($discPct <= 0.0) {
                    $discPct = min(100.0, max(0.0, (float)$dm[1]));
                }
                $desc = trim((string)preg_replace('/\s*\(\s*[\d.]+\s*%\s*off\s*\)\s*/i', ' ', $desc));
                $desc = trim((string)preg_replace('/\s+/', ' ', $desc));
            }

            $qty = (float)$current['qty'];
            $unitPrice = (float)$current['unit_price'];
            $regPrice = $current['reg_price'] !== null ? (float)$current['reg_price'] : null;
            $lineTotal = (float)$current['line_total'];

            if ($regPrice !== null && $regPrice > 0 && $discPct > 0) {
                $unitPrice = round($regPrice, 4);
            } elseif ($discPct > 0 && $regPrice === null && $unitPrice > 0 && $qty > 0) {
                $calcWithDisc = round($qty * $unitPrice * (1 - $discPct / 100), 2);
                $calcWithoutDisc = round($qty * $unitPrice, 2);
                if (abs($calcWithoutDisc - $lineTotal) <= 0.05 && abs($calcWithDisc - $lineTotal) > 0.05) {
                    $discPct = 0.0;
                }
            }

            if ($lineTotal <= 0 && $qty > 0 && $unitPrice > 0) {
                $lineTotal = round($qty * $unitPrice * (1 - $discPct / 100), 2);
            }

            if ($desc !== '' || $lineTotal > 0) {
                $items[] = [
                    'product_id'   => null,
                    'sku'          => trim((string)$current['sku']),
                    'description'  => $desc !== '' ? $desc : 'Imported Item',
                    'pack_qty'     => 1,
                    'qty'          => $qty > 0 ? $qty : 1,
                    'unit_price'   => round($unitPrice, 4),
                    'discount_pct' => round($discPct, 2),
                    'line_total'   => round($lineTotal, 2),
                    'amount'       => round($lineTotal, 2),
                    'location'     => 'MAIN WAREHOUSE',
                ];
            }
            $current = null;
        };

        $lineCount = count($tableLines);
        for ($i = 0; $i < $lineCount; $i++) {
            $line = $tableLines[$i];

            if (preg_match('/\(\s*Reg\.?\s*price\s*\$?\s*([\d,]+\.\d{2,4})\s*\)/i', $line, $rm)) {
                $regVal = self::parseMoney($rm[1]);
                if ($current !== null) {
                    $current['reg_price'] = $regVal;
                } elseif (!empty($items)) {
                    $lastIdx = count($items) - 1;
                    $items[$lastIdx]['reg_price'] = $regVal;
                    if ((float)$items[$lastIdx]['discount_pct'] > 0 && $regVal > 0) {
                        $items[$lastIdx]['unit_price'] = round($regVal, 4);
                    }
                }
                $remainder = trim((string)preg_replace('/\(\s*Reg\.?\s*price\s*\$?\s*[\d,]+\.\d{2,4}\s*\)/i', '', $line));
                if ($remainder === '') {
                    continue;
                }
                if ($current !== null && $current['qty'] !== null && !preg_match('/^\d+(?:\.\d{1,3})?\s+\$?[\d,]+\.\d{2,4}\s+\$?[\d,]+\.\d{2}/', $remainder)) {
                    $current['description'] = trim($current['description'] . ' ' . $remainder);
                    continue;
                }
                $line = $remainder;
            }

            if (preg_match('/^(.*?)\s*\b(\d+(?:\.\d{1,3})?)\s+\$?\s*([\d,]+\.\d{2,4})\s+\$?\s*([\d,]+\.\d{2})\s*$/', $line, $m)) {
                $prefix = trim($m[1]);
                $qty = (float)$m[2];
                $unitPrice = self::parseMoney($m[3]);
                $lineTotal = self::parseMoney($m[4]);

                $approx = $qty * $unitPrice;
                $looksLikeItemRow = ($qty > 0 && $lineTotal >= 0 && ($approx <= 0 || abs($approx - $lineTotal) <= max(0.25, $lineTotal * 0.05)));

                if ($looksLikeItemRow) {
                    if ($current !== null) {
                        if ($current['qty'] === null) {
                            $current['description'] = trim($current['description'] . ' ' . $prefix);
                            $current['qty'] = $qty;
                            $current['unit_price'] = $unitPrice;
                            $current['line_total'] = $lineTotal;
                        } else {
                            $flush();
                            $current = [
                                'description'  => $prefix,
                                'sku'          => '',
                                'qty'          => $qty,
                                'unit_price'   => $unitPrice,
                                'reg_price'    => null,
                                'discount_pct' => 0.0,
                                'line_total'   => $lineTotal,
                            ];
                        }
                    } else {
                        $current = [
                            'description'  => $prefix,
                            'sku'          => '',
                            'qty'          => $qty,
                            'unit_price'   => $unitPrice,
                            'reg_price'    => null,
                            'discount_pct' => 0.0,
                            'line_total'   => $lineTotal,
                        ];
                    }
                    continue;
                }
            }

            if ($current !== null && $current['qty'] !== null && preg_match('/^[A-Z0-9][A-Z0-9_-]{3,24}$/', $line)) {
                $current['sku'] = $line;
                $flush();
                continue;
            }

            if ($current === null && !empty($items) && preg_match('/^[A-Z0-9][A-Z0-9_-]{3,24}$/', $line) && empty($items[count($items) - 1]['sku'])) {
                $items[count($items) - 1]['sku'] = $line;
                continue;
            }
            if ($current === null && !empty($items) && preg_match('/^\(\s*([\d.]+)\s*%\s*off\s*\)$/i', $line, $dm)) {
                $items[count($items) - 1]['discount_pct'] = min(100.0, max(0.0, (float)$dm[1]));
                continue;
            }

            if ($current !== null && $current['qty'] !== null) {
                $flush();
            }
            if ($current === null) {
                $current = [
                    'description'  => $line,
                    'sku'          => '',
                    'qty'          => null,
                    'unit_price'   => null,
                    'reg_price'    => null,
                    'discount_pct' => 0.0,
                    'line_total'   => null,
                ];
            } else {
                $current['description'] = trim($current['description'] . ' ' . $line);
            }
        }

        if ($current !== null) {
            $flush();
        }

        return array_values(array_filter(
            $items,
            static fn(array $it): bool => ((float)$it['line_total'] > 0 || (float)$it['unit_price'] > 0)
        ));
    }

    private static function parseMoney(string $raw): float
    {
        return round((float)str_replace([',', '$', ' '], '', $raw), 4);
    }

    private static function normalizeDate(string $raw): string
    {
        $clean = trim($raw);
        if (preg_match('/^(\d{1,2})\/(\d{1,2})\/(\d{4})$/', $clean, $m)) {
            return sprintf('%04d-%02d-%02d', (int)$m[3], (int)$m[1], (int)$m[2]);
        }
        return preg_match('/^\d{4}-\d{2}-\d{2}$/', $clean) ? $clean : '';
    }
}
