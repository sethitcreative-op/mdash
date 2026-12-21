<?php

namespace Mdash\Services;

use DateTime;
use DateTimeZone;
use Mdash\Access\AuthGuard;
use Mdash\Access\RoleGuard;
use Mdash\Database\Connection;
use mysqli;

require_once MDASH_BACKEND_ROOT . '/access/SecurityCrypto.php';
require_once MDASH_BACKEND_ROOT . '/access/TextNormalizer.php';
require_once MDASH_BACKEND_ROOT . '/access/SessionBootstrap.php';
require_once MDASH_BACKEND_ROOT . '/access/UploadGuard.php';


/**
 * Payment CC/ACH Bulk Import (PDF/CSV/XLSX) & Authorization Form Export Service
 */
class PaymentImportExportService
{
    public static function parseImportFile(mysqli $conn, array $file, int $customerId = 0): array
    {
        PaymentVaultGateService::ensurePaymentModuleSchema($conn);
        if (!isset($file['error']) || $file['error'] !== UPLOAD_ERR_OK || empty($file['tmp_name']) || !is_uploaded_file($file['tmp_name'])) {
            throw new \InvalidArgumentException('Please upload a valid PDF, CSV, or Excel (.xlsx) file.');
        }

        $origName = (string)($file['name'] ?? '');
        $ext = strtolower(pathinfo($origName, PATHINFO_EXTENSION));
        if (!in_array($ext, ['pdf', 'csv', 'txt', 'xlsx'], true)) {
            throw new \InvalidArgumentException('Unsupported file format. Upload PDF, CSV, or XLSX.');
        }

        if ($ext === 'pdf') {
            $pdfCheck = mdash_validate_pdf_upload($file, 20 * 1024 * 1024);
            if (!$pdfCheck['ok']) {
                throw new \InvalidArgumentException($pdfCheck['error']);
            }
            $rawRows = self::parsePdfImport($conn, (string)$file['tmp_name'], $customerId);
        } else {
            $tabCheck = mdash_validate_tabular_upload($file, 10 * 1024 * 1024, 20 * 1024 * 1024);
            if (!$tabCheck['ok']) {
                throw new \InvalidArgumentException($tabCheck['error']);
            }
            $rawRows = ($ext === 'xlsx')
                ? self::parseXlsxImport((string)$file['tmp_name'])
                : self::parseCsvImport((string)$file['tmp_name']);
        }

        $normalized = self::normalizeImportedRows($conn, $rawRows, $customerId);
        $last4List = array_values(array_filter(array_map(static fn($r) => (string)($r['last4'] ?? ''), $normalized)));
        $previewCount = count($normalized);
        $actor = (string)($_SESSION['full_name'] ?? $_SESSION['username'] ?? 'User');
        AuditLogService::logSensitiveAccess(
            $conn,
            'IMPORT_PARSE_PREVIEW',
            'payment_import',
            null,
            $customerId > 0 ? $customerId : null,
            'SUCCESS',
            "Parsed {$ext} import preview ({$previewCount} row(s), last4s: " . (!empty($last4List) ? implode(',', $last4List) : 'none') . ')'
        );
        PaymentVaultGateService::logChargeActivity($conn, [
            'customer_id' => $customerId,
            'card_last4'  => $last4List[0] ?? '',
            'action_type' => 'IMPORT_PARSE_PREVIEW',
            'status'      => 'SUCCESS',
            'details'     => "{$actor} parsed {$ext} import preview ({$previewCount} row(s)).",
        ]);
        return $normalized;
    }

    private static function parsePdfImport(mysqli $conn, string $tmpPath, int $customerId): array
    {
        if (function_exists('mdash_load_vendor_autoload')) {
            mdash_load_vendor_autoload();
        }
        if (!class_exists(\Smalot\PdfParser\Parser::class)) {
            throw new \RuntimeException('PDF parser dependency is not installed in backend/vendor.');
        }

        $parser = new \Smalot\PdfParser\Parser();
        $pdf = $parser->parseFile($tmpPath);
        $text = str_replace('_', '', (string)$pdf->getText());

        $parsedCustName = '';
        if (preg_match('/(?:Pharmacy Name|Customer Name)\s*:\s*([^\n\r]+?)(?:\s+Customer No|\s*$)/i', $text, $m)) {
            $parsedCustName = normalize_upper($m[1]);
        }

        $rows = [];

        // 1. Labeled single CC form fields
        $ccNum = '';
        $expRaw = '';
        $cardName = '';
        $ccBillAddr = '';
        if (preg_match('/(?:Card Number|CC Number|Number)\s*[:\.\-\s]*([0-9\s\-]{12,23})/i', $text, $m)) {
            $ccNum = preg_replace('/\D+/', '', $m[1]);
        }
        if (preg_match('/(?:Exp(?:\.|iration)?\s*Date)\s*[:\.\-\s]*([0-9]{2}\/[0-9]{2,4})/i', $text, $m)) {
            $expRaw = trim($m[1]);
        }
        if (preg_match('/(?:Name as it appears on the Card|Name on Card|Cardholder Name)\s*[:\.\-\s]*([^\n\r]+)/i', $text, $m)) {
            $cardName = normalize_upper($m[1]);
        }
        if (preg_match('/Billing Address\s*[:\.\-\s]*([^\n\r]+)/i', $text, $m)) {
            $ccBillAddr = normalize_upper($m[1]);
        }

        if ($ccNum !== '' && strlen($ccNum) >= 12) {
            $rows[] = [
                'customer_id'        => $customerId,
                'customer_name'      => $parsedCustName,
                'modeofpayment'      => 'CREDIT CARD',
                'payment_terms'      => 'NET 30',
                'status'             => 'AVAILABLE',
                'ccnum'              => $ccNum,
                'expiration'         => $expRaw,
                'security_code'      => '',
                'card_name'          => $cardName,
                'cc_billing_address' => $ccBillAddr,
            ];
        }

        // 2. Labeled ACH form fields
        $nameOnBank = '';
        $bankName   = '';
        $accNum     = '';
        $routing    = '';
        $bankAddr   = '';
        if (preg_match('/(?:Name on (?:the )?Account|Name on Bank)\s*[:\.\-\s]*([^\n\r]+)/i', $text, $m)) {
            $nameOnBank = normalize_upper($m[1]);
        }
        if (preg_match('/Bank Name\s*[:\.\-\s]*([^\n\r]+?)(?:\s+Account No|$)/i', $text, $m)) {
            $bankName = normalize_upper($m[1]);
        }
        if (preg_match('/(?:Account No\.?|ACCOUNT #|Account Number)\s*[:\.\-\s]*([0-9\s\-]{5,20})/i', $text, $m)) {
            $accNum = preg_replace('/\D+/', '', $m[1]);
        }
        if (preg_match('/(?:Routing No\.?|ROUTING #|Routing Number)\s*[:\.\-\s]*([0-9]{9})/i', $text, $m)) {
            $routing = trim($m[1]);
        }
        if (preg_match('/Bank Address\s*[:\.\-\s]*([^\n\r]+)/i', $text, $m)) {
            $bankAddr = normalize_upper($m[1]);
        }

        if ($accNum !== '' || $routing !== '') {
            $rows[] = [
                'customer_id'          => $customerId,
                'customer_name'        => $parsedCustName,
                'modeofpayment'        => 'ACH',
                'payment_terms'        => 'NET 30',
                'status'               => 'AVAILABLE',
                'acc_num'              => $accNum,
                'routing_number'       => $routing,
                'bank_name'            => $bankName,
                'name_on_bank'         => $nameOnBank,
                'bank_billing_address' => $bankAddr,
            ];
        }

        // 3. Fallback tabular extraction when labeled regex didn't catch multi-row PDFs
        if (empty($rows)) {
            if (preg_match_all('/(?:^|\s)((?:0[1-9]|1[0-2])[\/\-](?:20[2-9]\d))/', $text, $expMatches, PREG_OFFSET_CAPTURE)) {
                preg_match_all('/\b(\d{12,19})\b/', $text, $ccMatches);
                $ccCount = count($expMatches[1]);
                for ($i = 0; $i < $ccCount; $i++) {
                    $num = $ccMatches[1][$i] ?? '';
                    if ($num === '') {
                        continue;
                    }
                    $area = substr($text, $expMatches[1][$i][1] + strlen($expMatches[1][$i][0]), 90);
                    $parts = array_values(array_filter(array_map('trim', preg_split('/[\t\r\n]+|\s{2,}/', trim((string)$area)) ?: [])));
                    $rows[] = [
                        'customer_id'        => $customerId,
                        'customer_name'      => $parsedCustName,
                        'modeofpayment'      => 'CREDIT CARD',
                        'payment_terms'      => 'NET 30',
                        'status'             => 'AVAILABLE',
                        'ccnum'              => $num,
                        'expiration'         => $expMatches[1][$i][0],
                        'security_code'      => '',
                        'card_name'          => normalize_upper($parts[0] ?? ''),
                        'cc_billing_address' => normalize_upper($parts[1] ?? ''),
                    ];
                }
            }
            if (preg_match_all('/\b(\d{1,2}[\/\-]\d{1,2}[\/\-]\d{2,4})\s+(\d{9})\s+(\d{5,17})\b/', $text, $achMatches, PREG_OFFSET_CAPTURE)) {
                $achCount = count($achMatches[0]);
                for ($i = 0; $i < $achCount; $i++) {
                    $rows[] = [
                        'customer_id'    => $customerId,
                        'customer_name'  => $parsedCustName,
                        'modeofpayment'  => 'ACH',
                        'payment_terms'  => 'NET 30',
                        'status'         => 'AVAILABLE',
                        'routing_number' => trim($achMatches[2][$i][0]),
                        'acc_num'        => trim($achMatches[3][$i][0]),
                    ];
                }
            }
        }

        if (empty($rows)) {
            throw new \InvalidArgumentException('Could not detect Credit Card or ACH account fields inside the uploaded PDF.');
        }

        return $rows;
    }

    private static function parseCsvImport(string $tmpPath): array
    {
        $fh = @fopen($tmpPath, 'rb');
        if (!$fh) {
            throw new \RuntimeException('Unable to read uploaded CSV file.');
        }
        $rows = [];
        $headers = null;
        while (($line = fgetcsv($fh)) !== false) {
            if ($headers === null) {
                if (isset($line[0])) {
                    $line[0] = preg_replace('/^\xEF\xBB\xBF/', '', (string)$line[0]) ?? (string)$line[0];
                }
                $headers = array_map(static fn($h) => self::canonicalImportHeader((string)$h), $line);
                continue;
            }
            $nonEmpty = array_filter($line, static fn($v) => trim((string)$v) !== '');
            if (empty($nonEmpty)) {
                continue;
            }
            $assoc = [];
            foreach ($headers as $idx => $key) {
                if ($key !== '') {
                    $assoc[$key] = trim((string)($line[$idx] ?? ''));
                }
            }
            if (!empty($assoc)) {
                $rows[] = $assoc;
            }
        }
        fclose($fh);

        if (empty($rows)) {
            throw new \InvalidArgumentException('CSV file contains no data rows.');
        }
        return $rows;
    }

    private static function parseXlsxImport(string $tmpPath): array
    {
        if (!class_exists(\ZipArchive::class)) {
            throw new \RuntimeException('PHP ZipArchive extension is required to read .xlsx files. Please upload CSV or PDF.');
        }
        $zip = new \ZipArchive();
        if ($zip->open($tmpPath) !== true) {
            throw new \InvalidArgumentException('Unable to open uploaded .xlsx workbook.');
        }

        $sharedStrings = [];
        $ssXml = $zip->getFromName('xl/sharedStrings.xml');
        if ($ssXml !== false) {
            $sx = mdash_safe_load_xml((string)$ssXml);
            if ($sx !== null) {
                foreach ($sx->si as $si) {
                    if (isset($si->t)) {
                        $sharedStrings[] = (string)$si->t;
                    } else {
                        $buf = '';
                        foreach ($si->r as $r) {
                            $buf .= (string)$r->t;
                        }
                        $sharedStrings[] = $buf;
                    }
                }
            }
        }

        $sheetXml = $zip->getFromName('xl/worksheets/sheet1.xml');
        $zip->close();
        if ($sheetXml === false) {
            throw new \InvalidArgumentException('Worksheet sheet1.xml not found in .xlsx file.');
        }

        $xml = mdash_safe_load_xml((string)$sheetXml);
        if ($xml === null || !isset($xml->sheetData)) {
            throw new \InvalidArgumentException('Unable to parse .xlsx worksheet XML safely.');
        }

        $colLettersToIndex = static function (string $cellRef): int {
            $letters = preg_replace('/[^A-Z]/', '', strtoupper($cellRef));
            $idx = 0;
            for ($i = 0; $i < strlen($letters); $i++) {
                $idx = $idx * 26 + (ord($letters[$i]) - ord('A') + 1);
            }
            return max(0, $idx - 1);
        };

        $matrix = [];
        foreach ($xml->sheetData->row as $rowNode) {
            $rowArr = [];
            foreach ($rowNode->c as $cell) {
                $colIdx = $colLettersToIndex((string)$cell['r']);
                $type = (string)$cell['t'];
                $val = '';
                if ($type === 's') {
                    $sIdx = (int)$cell->v;
                    $val = $sharedStrings[$sIdx] ?? '';
                } elseif ($type === 'inlineStr') {
                    $val = (string)$cell->is->t;
                } else {
                    $val = (string)$cell->v;
                }
                $rowArr[$colIdx] = trim($val);
            }
            if (!empty(array_filter($rowArr, static fn($v) => $v !== ''))) {
                $matrix[] = $rowArr;
            }
        }

        if (count($matrix) < 2) {
            throw new \InvalidArgumentException('Excel workbook contains no data rows.');
        }

        $headerRow = $matrix[0];
        $maxCol = max(array_keys($headerRow));
        $headers = [];
        for ($i = 0; $i <= $maxCol; $i++) {
            $headers[$i] = self::canonicalImportHeader((string)($headerRow[$i] ?? ''));
        }

        $out = [];
        for ($r = 1; $r < count($matrix); $r++) {
            $assoc = [];
            foreach ($headers as $colIdx => $key) {
                if ($key !== '') {
                    $assoc[$key] = trim((string)($matrix[$r][$colIdx] ?? ''));
                }
            }
            if (!empty(array_filter($assoc, static fn($v) => $v !== ''))) {
                $out[] = $assoc;
            }
        }
        return $out;
    }

    private static function canonicalImportHeader(string $raw): string
    {
        $norm = strtolower(preg_replace('/[^a-z0-9]+/', '_', trim($raw)) ?? '');
        $norm = trim($norm, '_');
        $map = [
            'customer_id'          => 'customer_id',
            'cust_id'              => 'customer_id',
            'customer_no'          => 'customer_no',
            'cus_no'               => 'customer_no',
            'cus_id'               => 'customer_no',
            'customer_name'        => 'customer_name',
            'pharmacy_name'        => 'customer_name',
            'pharmacy'             => 'customer_name',
            'modeofpayment'        => 'modeofpayment',
            'mode_of_payment'      => 'modeofpayment',
            'mop'                  => 'modeofpayment',
            'payment_terms'        => 'payment_terms',
            'terms'                => 'payment_terms',
            'status'               => 'status',
            'ccnum'                => 'ccnum',
            'card_number'          => 'ccnum',
            'cc_number'            => 'ccnum',
            'expiration'           => 'expiration',
            'exp'                  => 'expiration',
            'exp_date'             => 'expiration',
            'security_code'        => 'security_code',
            'cvv'                  => 'security_code',
            'card_name'            => 'card_name',
            'cardholder_name'      => 'card_name',
            'cc_billing_address'   => 'cc_billing_address',
            'billing_address'      => 'cc_billing_address',
            'acc_num'              => 'acc_num',
            'account_number'       => 'acc_num',
            'account_no'           => 'acc_num',
            'routing_number'       => 'routing_number',
            'routing_no'           => 'routing_number',
            'routing'              => 'routing_number',
            'bank_name'            => 'bank_name',
            'name_on_bank'         => 'name_on_bank',
            'name_on_account'      => 'name_on_bank',
            'bank_billing_address' => 'bank_billing_address',
            'bank_address'         => 'bank_billing_address',
        ];
        return $map[$norm] ?? $norm;
    }

    private static function normalizeImportedRows(mysqli $conn, array $rawRows, int $fallbackCustomerId): array
    {
        $customers = Connection::fetchAll(
            $conn,
            'SELECT customer_id, customer_no, customer_name FROM customer WHERE (is_deleted = 0 OR is_deleted IS NULL)'
        );
        $byId = [];
        $byNo = [];
        $byName = [];
        foreach ($customers as $c) {
            $cid = (int)$c['customer_id'];
            $byId[$cid] = $c;
            $noKey = strtoupper(trim((string)($c['customer_no'] ?? '')));
            if ($noKey !== '') {
                $byNo[$noKey] = $c;
            }
            $nameKey = strtoupper(trim((string)($c['customer_name'] ?? '')));
            if ($nameKey !== '') {
                $byName[$nameKey] = $c;
            }
        }

        $validatorCfg = CardValidatorService::getConfig($conn);
        $out = [];
        foreach ($rawRows as $idx => $r) {
            $cid = (int)($r['customer_id'] ?? 0);
            $matched = ($cid > 0 && isset($byId[$cid])) ? $byId[$cid] : null;
            if (!$matched && !empty($r['customer_no'])) {
                $matched = $byNo[strtoupper(trim((string)$r['customer_no']))] ?? null;
            }
            if (!$matched && !empty($r['customer_name'])) {
                $matched = $byName[strtoupper(trim((string)$r['customer_name']))] ?? null;
            }
            if (!$matched && $fallbackCustomerId > 0 && isset($byId[$fallbackCustomerId])) {
                $matched = $byId[$fallbackCustomerId];
            }

            $mop = normalize_upper((string)($r['modeofpayment'] ?? ''));
            $ccDigits = preg_replace('/\D+/', '', (string)($r['ccnum'] ?? ''));
            $accDigits = preg_replace('/\D+/', '', (string)($r['acc_num'] ?? ''));
            $routing = preg_replace('/\D+/', '', (string)($r['routing_number'] ?? ''));
            if ($mop === '') {
                $mop = ($accDigits !== '' || $routing !== '' || !empty($r['bank_name'])) ? 'ACH' : 'CREDIT CARD';
            }

            $expNorm = self::normalizeExpYm((string)($r['expiration'] ?? ''));
            $rawCvvIgnored = preg_replace('/\D+/', '', (string)($r['security_code'] ?? ''));
            $terms = normalize_upper((string)($r['payment_terms'] ?? 'NET 30')) ?: 'NET 30';
            $status = normalize_upper((string)($r['status'] ?? 'AVAILABLE')) ?: 'AVAILABLE';

            $warnings = [];
            $cardMeta = [
                'card_brand'            => null,
                'card_type'             => null,
                'card_level'            => null,
                'card_issuer'           => null,
                'card_country'          => null,
                'card_is_valid'         => null,
                'card_is_test'          => false,
                'card_risk_level'       => null,
                'card_risk_score'       => null,
                'card_validation_error' => null,
            ];
            if ($rawCvvIgnored !== '') {
                $warnings[] = 'CVV/CVC is ignored (not stored per PCI compliance)';
            }
            if (!$matched) {
                $warnings[] = 'Customer not auto-matched — select manually';
            }
            if ($mop === 'CREDIT CARD') {
                if (strlen($ccDigits) < 12 || strlen($ccDigits) > 19) {
                    $warnings[] = 'Card number must be 12–19 digits';
                    $cardMeta['card_is_valid'] = false;
                    $cardMeta['card_validation_error'] = 'Card number must be 12–19 digits';
                } else {
                    try {
                        $val = CardValidatorService::validateCard($conn, $ccDigits, $expNorm, ['require_valid' => false]);
                        $cardMeta['card_brand'] = $val['brand'] ?: null;
                        $cardMeta['card_type'] = $val['card_type'] ?: null;
                        $cardMeta['card_level'] = $val['level'] ?: null;
                        $cardMeta['card_issuer'] = $val['issuer_name'] ?: null;
                        $cardMeta['card_country'] = $val['issuer_country_code'] ?: ($val['issuer_country'] ?: null);
                        $cardMeta['card_is_valid'] = !empty($val['is_valid']);
                        $cardMeta['card_is_test'] = !empty($val['is_test_card']);
                        $cardMeta['card_risk_level'] = $val['risk_level'] ?: null;
                        $cardMeta['card_risk_score'] = $val['risk_score'];
                        if (empty($val['is_valid'])) {
                            $errTxt = $val['error'] ?: 'Invalid credit card number (Card Validator failed)';
                            $warnings[] = $errTxt;
                            $cardMeta['card_validation_error'] = $errTxt;
                        } elseif ($val['expired'] === true || $val['expiry_valid'] === false) {
                            $warnings[] = 'Card expiration date is expired or invalid';
                            $cardMeta['card_validation_error'] = 'Card expiration date is expired or invalid';
                        }
                        if (!empty($val['is_test_card'])) {
                            $warnings[] = 'Test card number detected';
                            if (!empty($validatorCfg['block_test_cards'])) {
                                $cardMeta['card_validation_error'] = 'Test card numbers are blocked by payment policy';
                            }
                        }
                    } catch (\Throwable $valEx) {
                        $cardMeta['card_is_valid'] = null;
                        $cardMeta['card_validation_error'] = $valEx->getMessage();
                        $warnings[] = 'Validator check failed: ' . $valEx->getMessage();
                    }
                }
            } else {
                if (trim((string)($r['bank_name'] ?? '')) === '') {
                    $warnings[] = 'Bank name recommended/required';
                }
                if ($routing === '') {
                    $warnings[] = 'Routing number missing';
                }
            }

            $acctForLast4 = ($mop === 'CREDIT CARD') ? $ccDigits : $accDigits;
            $last4 = $acctForLast4 !== '' ? substr($acctForLast4, -4) : '';

            $out[] = array_merge([
                'row_index'            => $idx + 1,
                'customer_id'          => $matched ? (int)$matched['customer_id'] : 0,
                'customer_name'        => $matched ? (string)$matched['customer_name'] : (string)($r['customer_name'] ?? ''),
                'customer_no'          => $matched ? (string)$matched['customer_no'] : (string)($r['customer_no'] ?? ''),
                'modeofpayment'        => $mop,
                'payment_terms'        => $terms,
                'status'               => $status,
                'ccnum'                => $ccDigits,
                'expiration'           => $expNorm,
                'security_code'        => '',
                'card_name'            => normalize_upper((string)($r['card_name'] ?? '')),
                'cc_billing_address'   => normalize_upper((string)($r['cc_billing_address'] ?? '')),
                'acc_num'              => $accDigits,
                'routing_number'       => $routing,
                'bank_name'            => normalize_upper((string)($r['bank_name'] ?? '')),
                'name_on_bank'         => normalize_upper((string)($r['name_on_bank'] ?? '')),
                'bank_billing_address' => normalize_upper((string)($r['bank_billing_address'] ?? '')),
                'last4'                => $last4,
                'valid'                => empty($warnings) || ($mop === 'CREDIT CARD' && $cardMeta['card_is_valid'] === true && $cardMeta['card_validation_error'] === null && $matched),
                'warnings'             => $warnings,
            ], $cardMeta);
        }
        return $out;
    }

    private static function normalizeExpYm(string $raw): string
    {
        $s = trim($raw);
        if ($s === '') {
            return '';
        }
        if (preg_match('/^(\d{4})[\/\-](0[1-9]|1[0-2])/', $s, $m)) {
            return $m[1] . '-' . $m[2];
        }
        if (preg_match('/^(0?[1-9]|1[0-2])[\/\-](\d{2,4})$/', $s, $m)) {
            $year = strlen($m[2]) === 2 ? ('20' . $m[2]) : $m[2];
            $month = str_pad($m[1], 2, '0', STR_PAD_LEFT);
            return $year . '-' . $month;
        }
        return '';
    }

    public static function commitImportedPayments(mysqli $conn, array $records): array
    {
        PaymentVaultGateService::ensurePaymentModuleSchema($conn);
        if (empty($records)) {
            throw new \InvalidArgumentException('No payment rows selected to import.');
        }

        $existingPwd = PaymentVaultGateService::resolveNewMethodVaultPasswordHash($conn);

        $allowedModes = ['ACH', 'CHEQUE', 'CREDIT CARD', 'ACH CHEQUE', 'COD'];
        $allowedTerms = ['NET 30', 'NET 15', 'NET 10', 'NET 7', 'NET 60', 'AUTOPAY ON DUE', 'AUTOPAY COD', 'CC', 'ACH', 'COD', 'PREPAID'];
        $allowedStatuses = ['AVAILABLE', 'ON-HOLD', 'CANCELLED', 'TEMPORARY', 'ONE-TIME PAYMENT', 'EXPIRED', 'DECLINED', 'INACTIVE'];

        $imported = 0;
        $skipped = 0;
        $errors = [];

        // Pre-validate all rows (including Card Validator HTTP checks) before opening DB transaction
        $staged = [];
        foreach ($records as $idx => $rec) {
            $rowNo = $idx + 1;
            $custId = (int)($rec['customer_id'] ?? 0);
            if ($custId <= 0) {
                $skipped++;
                $errors[] = "Row #{$rowNo}: Customer is required.";
                continue;
            }
            $custActive = Connection::fetchOne(
                $conn,
                'SELECT customer_id FROM customer WHERE customer_id = ? AND (is_deleted = 0 OR is_deleted IS NULL) LIMIT 1',
                'i',
                [$custId]
            );
            if (!$custActive) {
                $skipped++;
                $errors[] = "Row #{$rowNo}: Customer not found or archived.";
                continue;
            }
            $mop = normalize_upper((string)($rec['modeofpayment'] ?? 'CREDIT CARD'));
            if (!in_array($mop, $allowedModes, true)) {
                $mop = 'CREDIT CARD';
            }
            $terms = normalize_upper((string)($rec['payment_terms'] ?? 'NET 30'));
            if (!in_array($terms, $allowedTerms, true)) {
                $terms = 'NET 30';
            }
            $status = normalize_upper((string)($rec['status'] ?? 'AVAILABLE'));
            if (!in_array($status, $allowedStatuses, true)) {
                $status = 'AVAILABLE';
            }

            $isCc = ($mop === 'CREDIT CARD');
            $isCod = ($mop === 'COD');
            $acctPlain = preg_replace('/\D+/', '', (string)($isCc ? ($rec['ccnum'] ?? '') : ($rec['acc_num'] ?? '')));
            $routing = preg_replace('/\D+/', '', (string)($rec['routing_number'] ?? ''));
            $bankName = normalize_upper((string)($rec['bank_name'] ?? ''));

            if ($isCc && (strlen($acctPlain) < 12 || strlen($acctPlain) > 19)) {
                $skipped++;
                $errors[] = "Row #{$rowNo}: Invalid credit card number.";
                continue;
            }
            if (!$isCc && !$isCod) {
                if (strlen($acctPlain) < 4) {
                    $skipped++;
                    $errors[] = "Row #{$rowNo}: Account number is required for ACH/Cheque.";
                    continue;
                }
                if ($bankName === '' || !PaymentMethodMutationService::isValidAbaRouting($routing)) {
                    $skipped++;
                    $errors[] = "Row #{$rowNo}: Bank name and valid 9-digit ABA routing number are required for ACH/Cheque.";
                    continue;
                }
            }

            if ($acctPlain !== '' && PaymentMethodMutationService::isDuplicateCustomerAccount($conn, $custId, $acctPlain)) {
                $skipped++;
                $errors[] = "Row #{$rowNo}: Duplicate card/account number for this customer.";
                continue;
            }

            $expYm = self::normalizeExpYm((string)($rec['expiration'] ?? ''));
            $cardValidation = null;
            if ($isCc) {
                $isActiveStatus = in_array($status, ['AVAILABLE', 'TEMPORARY', 'ONE-TIME PAYMENT'], true);
                try {
                    $cardValidation = CardValidatorService::validateCard($conn, $acctPlain, $expYm, [
                        'require_valid' => true,
                        'allow_expired' => !$isActiveStatus,
                    ]);
                } catch (\Throwable $valEx) {
                    $skipped++;
                    $errors[] = "Row #{$rowNo}: " . $valEx->getMessage();
                    continue;
                }
            }

            $staged[] = [
                'rowNo'          => $rowNo,
                'custId'         => $custId,
                'mop'            => $mop,
                'terms'          => $terms,
                'status'         => $status,
                'isCc'           => $isCc,
                'acctPlain'      => $acctPlain,
                'routing'        => $routing,
                'bankName'       => $bankName,
                'expYm'          => $expYm,
                'cardValidation' => $cardValidation,
                'rec'            => $rec,
            ];
        }

        if (empty($staged)) {
            return [
                'imported_count' => 0,
                'skipped_count'  => $skipped,
                'errors'         => $errors,
            ];
        }

        $conn->begin_transaction();
        try {
            foreach ($staged as $item) {
                $rowNo = $item['rowNo'];
                $custId = $item['custId'];
                $mop = $item['mop'];
                $terms = $item['terms'];
                $status = $item['status'];
                $acctPlain = $item['acctPlain'];
                $routing = $item['routing'];
                $bankName = $item['bankName'];
                $expYm = $item['expYm'];
                $cardValidation = $item['cardValidation'];
                $rec = $item['rec'];

                // Duplicate account check for customer
                if ($acctPlain !== '' && PaymentMethodMutationService::isDuplicateCustomerAccount($conn, $custId, $acctPlain)) {
                    $skipped++;
                    $errors[] = "Row #{$rowNo}: Duplicate card/account number for this customer.";
                    continue;
                }

                $expDate = $expYm !== '' ? ($expYm . '-01') : null;

                $ccEnc = $acctPlain !== '' ? encrypt_sensitive_value($acctPlain) : null;
                $last4 = $acctPlain !== '' ? substr($acctPlain, -4) : null;
                $ccFlag = $acctPlain !== '' ? 1 : 0;

                // PCI-DSS: Never store CVV / security codes at rest
                $cvvEnc = null;
                $cvvFlag = 0;

                $cardName = normalize_upper((string)($rec['card_name'] ?? ''));
                $ccBillAddr = normalize_upper((string)($rec['cc_billing_address'] ?? ''));
                $nameOnBank = normalize_upper((string)($rec['name_on_bank'] ?? ''));
                $bankBillAddr = normalize_upper((string)($rec['bank_billing_address'] ?? ''));
                $today = date('Y-m-d');

                $payId = Connection::insert(
                    $conn,
                    "INSERT INTO payment
                        (customer_id, bank_name, routing_number, customer_mop, customer_cc, customer_cc_last4, customer_cc_encrypted,
                         customer_exp, customer_status, card_name, payment_terms, security_code, security_code_encrypted, cc_password,
                         cc_billing_address, name_on_bank, bank_billing_address, payment_date)
                     VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)",
                    'isssssisssssisssss',
                    [
                        $custId,
                        $bankName,
                        $routing,
                        $mop,
                        $ccEnc,
                        $last4,
                        $ccFlag,
                        $expDate,
                        $status,
                        $cardName,
                        $terms,
                        $cvvEnc,
                        $cvvFlag,
                        $existingPwd,
                        $ccBillAddr,
                        $nameOnBank,
                        $bankBillAddr,
                        $today,
                    ]
                );

                if (is_array($cardValidation)) {
                    CardValidatorService::persistValidationResult($conn, $payId, $cardValidation);
                }

                $valNote = is_array($cardValidation)
                    ? (' [' . ($cardValidation['brand'] ?: 'Card') . ' | Risk: ' . ($cardValidation['risk_level'] ?: 'n/a') . ']')
                    : '';

                PaymentVaultGateService::logChargeActivity($conn, [
                    'pay_id'      => $payId,
                    'customer_id' => $custId,
                    'card_last4'  => $last4 ?: '',
                    'action_type' => 'IMPORT_CC_ACH',
                    'status'      => 'IMPORTED',
                    'details'     => "Imported {$mop} method (•••• " . ($last4 ?: 'N/A') . ") into vault.{$valNote}",
                ]);
                $imported++;
            }

            $conn->commit();
        } catch (\Throwable $e) {
            $conn->rollback();
            throw $e;
        }

        $actor = (string)($_SESSION['full_name'] ?? $_SESSION['username'] ?? 'User');
        AuditLogService::writeActivity($conn, "{$actor} imported {$imported} CC/ACH payment method(s) (skipped: {$skipped}).", 'Payment');

        return [
            'imported_count' => $imported,
            'skipped_count'  => $skipped,
            'errors'         => $errors,
        ];
    }

    public static function buildImportTemplateCsv(): string
    {
        $fp = fopen('php://temp', 'r+');
        fputcsv($fp, [
            'customer_no', 'customer_name', 'modeofpayment', 'payment_terms', 'status',
            'card_name', 'ccnum', 'expiration', 'cc_billing_address',
            'bank_name', 'name_on_bank', 'acc_num', 'routing_number', 'bank_billing_address',
        ]);
        fputcsv($fp, [
            'CUS-0001', 'SAMPLE PHARMACY', 'CREDIT CARD', 'NET 30', 'AVAILABLE',
            'JOHN DOE', '4111111111111111', '2028-12', '123 MAIN ST, NEW YORK, NY 10001',
            '', '', '', '', '',
        ]);
        fputcsv($fp, [
            'CUS-0001', 'SAMPLE PHARMACY', 'ACH', 'NET 30', 'AVAILABLE',
            '', '', '', '',
            'CHASE BANK', 'SAMPLE PHARMACY LLC', '9876543210', '021000021', '456 BANK AVE, NEW YORK, NY 10001',
        ]);
        rewind($fp);
        $csv = (string)stream_get_contents($fp);
        fclose($fp);
        return $csv;
    }

    // ------------------------------------------------------------------
    // CC / ACH Authorization Form PDF Export
    // ------------------------------------------------------------------

    public static function buildPaymentAuthFormPdfFromPayId(mysqli $conn, int $payId, bool $includeFull = false, string $ccPassword = ''): array
    {
        PaymentVaultGateService::ensurePaymentModuleSchema($conn);
        $expExpr = PaymentVaultGateService::paymentExpSelectExpr($conn, 'p');
        $row = Connection::fetchOne(
            $conn,
            "SELECT p.*, {$expExpr},
                    c.*
             FROM payment p
             INNER JOIN customer c ON c.customer_id = p.customer_id
             WHERE p.pay_id = ?
               AND (c.is_deleted = 0 OR c.is_deleted IS NULL)
             LIMIT 1",
            'i',
            [$payId]
        );
        if (!$row) {
            throw new \RuntimeException('Payment method not found.', 404);
        }

        $customerId = (int)($row['customer_id'] ?? 0);
        if ($includeFull) {
            $userId = (int)($_SESSION['user_id'] ?? 0);
            $rl = mdash_rate_limit_check($conn, 'vault_reveal', (string)$userId);
            if ($rl['blocked']) {
                $mins = max(1, (int)ceil($rl['retry_after'] / 60));
                throw new \RuntimeException("Too many failed vault password attempts. Try again in {$mins} minute(s).", 429);
            }
            if (trim($ccPassword) === '') {
                throw new \InvalidArgumentException('Vault password is required to export unmasked card/account numbers.');
            }
            $storedHash = trim((string)($row['cc_password'] ?? ''));
            if ($storedHash === '' && Connection::tableExists($conn, 'system_settings')) {
                $defSetting = Connection::fetchOne($conn, "SELECT setting_value FROM system_settings WHERE setting_key = 'payment_default_cc_password_hash' LIMIT 1");
                $storedHash = trim((string)($defSetting['setting_value'] ?? ''));
            }
            if ($storedHash === '') {
                AuditLogService::logSensitiveAccess($conn, 'EXPORT_CC_ACH_FORM_FAILED', 'payment', $payId, $customerId, 'FAILED', 'Vault password not configured for full export');
                throw new \RuntimeException('No vault password is configured for this payment method.', 400);
            }
            if (!password_verify($ccPassword, $storedHash)) {
                $attempts = mdash_rate_limit_hit($conn, 'vault_reveal', (string)$userId, 0, 900);
                if ($attempts >= 5) {
                    mdash_rate_limit_set_lock($conn, 'vault_reveal', (string)$userId, 900);
                }
                AuditLogService::logSensitiveAccess($conn, 'EXPORT_CC_ACH_FORM_FAILED', 'payment', $payId, $customerId, 'FAILED', 'Incorrect vault password on full export');
                PaymentVaultGateService::logChargeActivity($conn, [
                    'pay_id'      => $payId,
                    'customer_id' => $customerId,
                    'card_last4'  => (string)($row['customer_cc_last4'] ?? ''),
                    'action_type' => 'FORM_EXPORT_FAILED',
                    'status'      => 'FAILED',
                    'details'     => "Incorrect vault password during unmasked CC/ACH Authorization Form export (attempt #{$attempts}).",
                ]);
                $msg = $attempts >= 5
                    ? 'Too many failed attempts (5 of 5). Vault reveal locked for 15 minutes.'
                    : "Incorrect vault password (attempt {$attempts} of 5 before 15-minute lockout).";
                throw new \RuntimeException($msg, 403);
            }
            mdash_rate_limit_reset($conn, 'vault_reveal', (string)$userId);
        }

        $formatExp = static function (?string $raw): string {
            $v = trim((string)$raw);
            if (preg_match('/^(\d{4})-(\d{2})/', $v, $m)) {
                return $m[2] . '/' . $m[1];
            }
            return $v;
        };

        $formatPayDate = static function (?string $raw): string {
            $v = trim((string)$raw);
            if ($v === '' || str_starts_with($v, '0000-00-00')) {
                return date('m/d/Y');
            }
            $ts = strtotime($v);
            return $ts ? date('m/d/Y', $ts) : $v;
        };

        $expDisp = $formatExp((string)($row['expiration'] ?? ''));

        $ccNum = '';
        $accNum = '';
        $mop = strtoupper((string)($row['customer_mop'] ?? 'CREDIT CARD'));
        $decryptedPayIds = [];
        if ($includeFull) {
            $decrypted = PaymentVaultGateService::decryptPaymentAccount($row);
            if ($decrypted !== '') {
                $decryptedPayIds[] = $payId;
            }
            if ($mop === 'CREDIT CARD') {
                $ccNum = $decrypted;
            } else {
                $accNum = $decrypted;
            }
        }

        [$ccRows, $achRows, $regDecryptedIds] = self::fetchCustomerRegisterRows(
            $conn,
            $customerId,
            $includeFull,
            $formatExp,
            $formatPayDate,
            $payId,
            $ccPassword
        );
        if ($includeFull && !empty($regDecryptedIds)) {
            $decryptedPayIds = array_values(array_unique(array_merge($decryptedPayIds, $regDecryptedIds)));
        }

        $company = CompanySettingsService::getSettings($conn);
        $company['logo_path'] = CompanySettingsService::getLogoFilePath($conn);
        $payload = [
            'customer_name'        => (string)($row['customer_name'] ?? ''),
            'customer_no'          => (string)($row['customer_no'] ?? ''),
            'customer_contact'     => (string)($row['customer_contact'] ?? ''),
            'payment_date'         => $formatPayDate((string)($row['payment_date'] ?? '')),
            'shipping_address'     => (string)($row['shipping_address'] ?: $row['billing_address'] ?: ''),
            'shipping_city'        => (string)($row['shipping_city'] ?? ''),
            'shipping_state'       => (string)($row['shipping_state'] ?? ''),
            'shipping_zip'         => (string)($row['shipping_zip'] ?? ''),
            'customer_phone'       => (string)($row['customer_phone'] ?? ''),
            'customer_fax'         => (string)($row['customer_fax'] ?? ''),
            'customer_email'       => (string)($row['customer_email'] ?? ''),
            'modeofpayment'        => $mop,
            'payment_terms'        => (string)($row['payment_terms'] ?? 'NET 30'),
            'status'               => (string)($row['customer_status'] ?? 'AVAILABLE'),
            'card_name'            => (string)($row['card_name'] ?? ''),
            'cc_num'               => $ccNum,
            'last4'                => (string)($row['customer_cc_last4'] ?? ''),
            'expiration'           => $expDisp,
            'cvv'                  => '',
            'cc_billing_address'   => (string)($row['cc_billing_address'] ?? ''),
            'name_on_bank'         => (string)($row['name_on_bank'] ?? ''),
            'bank_name'            => (string)($row['bank_name'] ?? ''),
            'acc_num'              => $accNum,
            'routing_number'       => (string)($row['routing_number'] ?? ''),
            'bank_billing_address' => (string)($row['bank_billing_address'] ?? ''),
            'register_cc_rows'     => $ccRows,
            'register_ach_rows'    => $achRows,
            'company'              => $company,
        ];

        $binary = PdfGeneratorService::buildPaymentAuthorizationFormPdf($payload);
        $actor = (string)($_SESSION['full_name'] ?? $_SESSION['username'] ?? 'User');
        $scopeNote = $includeFull
            ? ('include_full=1; decrypted_pay_ids=[' . implode(',', $decryptedPayIds) . ']')
            : 'include_full=0 (masked)';
        AuditLogService::logSensitiveAccess(
            $conn,
            'EXPORT_CC_ACH_FORM',
            'payment',
            $payId,
            $customerId,
            'SUCCESS',
            "Exported CC/ACH form for {$row['customer_name']} ({$scopeNote})"
        );
        PaymentVaultGateService::logChargeActivity($conn, [
            'pay_id'      => $payId,
            'customer_id' => $customerId,
            'card_last4'  => (string)($row['customer_cc_last4'] ?? ''),
            'action_type' => 'FORM_EXPORTED',
            'status'      => 'SUCCESS',
            'details'     => "{$actor} exported CC/ACH Authorization Form PDF ({$scopeNote}).",
        ]);

        $safeCust = preg_replace('/[^A-Za-z0-9_-]/', '_', (string)($row['customer_name'] ?: 'Customer'));
        $mopPrefix = $mop === 'CREDIT CARD' ? 'CC' : (preg_replace('/[^A-Za-z0-9]+/', '_', $mop) ?: 'ACH');
        return [
            'binary'   => $binary,
            'filename' => "{$mopPrefix}_Authorization_{$safeCust}.pdf",
        ];
    }

    public static function buildPaymentAuthFormPdfFromInput(mysqli $conn, array $input): array
    {
        PaymentVaultGateService::ensurePaymentModuleSchema($conn);
        $customerId = (int)($input['customer_id'] ?? $input['customer_pay_id'] ?? 0);
        $cust = $customerId > 0
            ? Connection::fetchOne(
                $conn,
                'SELECT * FROM customer WHERE customer_id = ? LIMIT 1',
                'i',
                [$customerId]
            )
            : null;

        $formatExp = static function (?string $raw): string {
            $v = trim((string)$raw);
            if (preg_match('/^(\d{4})-(\d{2})/', $v, $m)) {
                return $m[2] . '/' . $m[1];
            }
            return $v;
        };

        $formatPayDate = static function (?string $raw): string {
            $v = trim((string)$raw);
            if ($v === '' || str_starts_with($v, '0000-00-00')) {
                return date('m/d/Y');
            }
            $ts = strtotime($v);
            return $ts ? date('m/d/Y', $ts) : $v;
        };

        $expRaw = $formatExp((string)($input['expiration'] ?? $input['exp_ym'] ?? ''));

        $ccNum = trim((string)($input['ccnum'] ?? $input['customer_cc_num'] ?? ''));
        $accNum = trim((string)($input['acc_num'] ?? ''));
        $mop = normalize_upper((string)($input['modeofpayment'] ?? $input['customer_mop'] ?? 'CREDIT CARD'));
        if ($mop !== 'CREDIT CARD' && $accNum === '' && $ccNum !== '') {
            $accNum = $ccNum;
            $ccNum = '';
        }
        $last4 = $mop === 'CREDIT CARD'
            ? substr(preg_replace('/\D+/', '', $ccNum), -4)
            : substr(preg_replace('/\D+/', '', $accNum), -4);
        $payId = (int)($input['pay_id'] ?? 0);
        if ($last4 === '' && $payId > 0) {
            $existingPay = Connection::fetchOne(
                $conn,
                'SELECT customer_cc_last4 FROM payment WHERE pay_id = ? LIMIT 1',
                'i',
                [$payId]
            );
            $last4 = trim((string)($existingPay['customer_cc_last4'] ?? ''));
        }

        $payDate = $formatPayDate((string)($input['payment_date'] ?? ''));
        $ccBill = normalize_upper((string)($input['cc_billing_address'] ?? $input['billing_address'] ?? ''));
        $bankBill = normalize_upper((string)($input['bank_billing_address'] ?? $input['billing_address'] ?? ''));

        [$ccRows, $achRows] = $customerId > 0
            ? self::fetchCustomerRegisterRows($conn, $customerId, false, $formatExp, $formatPayDate)
            : [[], [], []];

        if ($mop === 'CREDIT CARD' && ($ccNum !== '' || !empty($input['card_name']))) {
            $ccRows[] = [
                'date'            => $payDate,
                'cc_num'          => $ccNum,
                'expiration'      => $expRaw,
                'cvv'             => '',
                'card_name'       => normalize_upper((string)($input['card_name'] ?? '')),
                'billing_address' => $ccBill,
            ];
        } elseif ($mop !== 'CREDIT CARD' && ($accNum !== '' || !empty($input['routing_number']) || !empty($input['bank_name']))) {
            $achRows[] = [
                'date'            => $payDate,
                'routing_number'  => trim((string)($input['routing_number'] ?? '')),
                'acc_num'         => $accNum,
                'bank_name'       => normalize_upper((string)($input['bank_name'] ?? '')),
                'name_on_bank'    => normalize_upper((string)($input['name_on_bank'] ?? '')),
                'billing_address' => $bankBill,
            ];
        }

        $company = CompanySettingsService::getSettings($conn);
        $company['logo_path'] = CompanySettingsService::getLogoFilePath($conn);
        $payload = [
            'customer_name'        => (string)($cust['customer_name'] ?? $input['customer_name'] ?? ''),
            'customer_no'          => (string)($cust['customer_no'] ?? $input['customer_no'] ?? ''),
            'customer_contact'     => (string)($cust['customer_contact'] ?? ''),
            'payment_date'         => $payDate,
            'shipping_address'     => (string)($cust['shipping_address'] ?? $cust['billing_address'] ?? ''),
            'shipping_city'        => (string)($cust['shipping_city'] ?? ''),
            'shipping_state'       => (string)($cust['shipping_state'] ?? ''),
            'shipping_zip'         => (string)($cust['shipping_zip'] ?? ''),
            'customer_phone'       => (string)($cust['customer_phone'] ?? $input['customer_phone'] ?? ''),
            'customer_fax'         => (string)($cust['customer_fax'] ?? ''),
            'customer_email'       => (string)($cust['customer_email'] ?? $input['customer_email'] ?? ''),
            'modeofpayment'        => $mop,
            'payment_terms'        => normalize_upper((string)($input['payment_terms'] ?? 'NET 30')),
            'status'               => normalize_upper((string)($input['status'] ?? 'AVAILABLE')),
            'card_name'            => normalize_upper((string)($input['card_name'] ?? '')),
            'cc_num'               => $ccNum,
            'last4'                => $last4,
            'expiration'           => $expRaw,
            'cvv'                  => '',
            'cc_billing_address'   => $ccBill,
            'name_on_bank'         => normalize_upper((string)($input['name_on_bank'] ?? '')),
            'bank_name'            => normalize_upper((string)($input['bank_name'] ?? '')),
            'acc_num'              => $accNum,
            'routing_number'       => trim((string)($input['routing_number'] ?? '')),
            'bank_billing_address' => $bankBill,
            'register_cc_rows'     => $ccRows,
            'register_ach_rows'    => $achRows,
            'company'              => $company,
        ];

        $binary = PdfGeneratorService::buildPaymentAuthorizationFormPdf($payload);
        $actor = (string)($_SESSION['full_name'] ?? $_SESSION['username'] ?? 'User');
        PaymentVaultGateService::logChargeActivity($conn, [
            'customer_id' => $customerId,
            'card_last4'  => $last4,
            'action_type' => 'FORM_EXPORTED',
            'status'      => 'SUCCESS',
            'details'     => "{$actor} exported CC/ACH Authorization Form from form input.",
        ]);

        $safeCust = preg_replace('/[^A-Za-z0-9_-]/', '_', $payload['customer_name'] ?: 'Customer');
        $mopPrefix = $mop === 'CREDIT CARD' ? 'CC' : (preg_replace('/[^A-Za-z0-9]+/', '_', $mop) ?: 'ACH');
        return [
            'binary'   => $binary,
            'filename' => "{$mopPrefix}_Authorization_{$safeCust}.pdf",
        ];
    }

    /**
     * Fetch all registered CC & ACH payment methods for a customer to populate the Payment Mode Register page.
     *
     * @return array{0: array<int, array<string, string>>, 1: array<int, array<string, string>>}
     */
    private static function fetchCustomerRegisterRows(
        mysqli $conn,
        int $customerId,
        bool $includeFull,
        callable $formatExp,
        callable $formatPayDate,
        int $authorizedPayId = 0,
        string $verifiedPassword = ''
    ): array {
        if ($customerId <= 0) {
            return [[], [], []];
        }
        $expExpr = PaymentVaultGateService::paymentExpSelectExpr($conn, 'p');
        $rows = Connection::fetchAll(
            $conn,
            "SELECT p.*, {$expExpr} FROM payment p WHERE p.customer_id = ? ORDER BY p.pay_id ASC",
            'i',
            [$customerId]
        );
        $ccRows = [];
        $achRows = [];
        $decryptedPayIds = [];
        $defHash = '';
        if ($includeFull && Connection::tableExists($conn, 'system_settings')) {
            $defRow = Connection::fetchOne($conn, "SELECT setting_value FROM system_settings WHERE setting_key = 'payment_default_cc_password_hash' LIMIT 1");
            $defHash = trim((string)($defRow['setting_value'] ?? ''));
        }

        foreach ($rows as $r) {
            $rPayId = (int)($r['pay_id'] ?? 0);
            $mop = strtoupper(trim((string)($r['customer_mop'] ?? 'CREDIT CARD')));
            $last4 = trim((string)($r['customer_cc_last4'] ?? ''));
            $numDisp = '';
            if ($includeFull) {
                $rowHash = trim((string)($r['cc_password'] ?? ''));
                if ($rowHash === '') {
                    $rowHash = $defHash;
                }
                $isAuthorizedRow = ($rPayId > 0 && $rPayId === $authorizedPayId)
                    || ($verifiedPassword !== '' && $rowHash !== '' && password_verify($verifiedPassword, $rowHash));
                if ($isAuthorizedRow) {
                    $numDisp = PaymentVaultGateService::decryptPaymentAccount($r);
                    if ($numDisp !== '' && $rPayId > 0) {
                        $decryptedPayIds[] = $rPayId;
                    }
                }
            }
            if ($numDisp === '' && $last4 !== '') {
                $numDisp = $mop === 'CREDIT CARD' ? ('**** **** **** ' . $last4) : ('****' . $last4);
            }
            $dateDisp = $formatPayDate((string)($r['payment_date'] ?? ''));
            if ($mop === 'CREDIT CARD') {
                $ccRows[] = [
                    'date'            => $dateDisp,
                    'cc_num'          => $numDisp,
                    'expiration'      => $formatExp((string)($r['expiration'] ?? '')),
                    'cvv'             => '',
                    'card_name'       => (string)($r['card_name'] ?? ''),
                    'billing_address' => (string)($r['cc_billing_address'] ?? ''),
                ];
            } else {
                $achRows[] = [
                    'date'            => $dateDisp,
                    'routing_number'  => (string)($r['routing_number'] ?? ''),
                    'acc_num'         => $numDisp,
                    'bank_name'       => (string)($r['bank_name'] ?? ''),
                    'name_on_bank'    => (string)($r['name_on_bank'] ?? ''),
                    'billing_address' => (string)($r['bank_billing_address'] ?? ''),
                ];
            }
        }
        return [$ccRows, $achRows, $decryptedPayIds];
    }
}
