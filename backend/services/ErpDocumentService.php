<?php

namespace Mdash\Services;

use Mdash\Access\RoleGuard;
use Mdash\Database\Connection;
use mysqli;

require_once MDASH_BACKEND_ROOT . '/access/TextNormalizer.php';
require_once MDASH_BACKEND_ROOT . '/access/UploadGuard.php';
require_once __DIR__ . '/FileStreamService.php';


/**
 * ERP Structured PDF Payloads, Document Customization & Email Delivery Service
 */
class ErpDocumentService
{
    private static function pdfSafeDate($ymd): string
    {
        $raw = trim((string)$ymd);
        if ($raw === '' || $raw === '--') {
            return '--';
        }
        if (preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $raw, $m)) {
            return $m[2] . '/' . $m[3] . '/' . $m[1];
        }
        return $raw;
    }

    private static function docItemsForPdf(array $items): array
    {
        $out = [];
        foreach ($items ?? [] as $it) {
            $desc = trim((string)($it['description'] ?? ''));
            if ($desc === '') {
                continue;
            }
            $qty = (float)($it['qty'] ?? 0);
            $price = (float)($it['unit_price'] ?? 0);
            $disc = min(100.0, max(0.0, (float)($it['discount_pct'] ?? 0)));
            $line = isset($it['line_total']) && $it['line_total'] !== '' && $it['line_total'] !== null
                ? (float)$it['line_total']
                : round($qty * $price * (1 - $disc / 100), 2);
            $out[] = [
                'description'   => $desc,
                'sku'           => (string)($it['sku'] ?? ''),
                'pack_qty'      => max(0.01, (float)($it['pack_qty'] ?? 1)),
                'qty'           => $qty,
                'unit_price'    => $price,
                'discount_pct'  => $disc,
                'amount'        => $line,
            ];
        }
        return $out;
    }

    private static function docMoneyBlock(float $subtotal, float $discRate, float $discAmt, float $total): array
    {
        return [
            'subtotal' => $subtotal,
            'discRate' => $discRate,
            'discAmt'  => $discAmt,
            'total'    => $total,
        ];
    }

    /**
     * Builds the normalized payload shared between live document previews and FPDF rendering.
     */
    private static function buildStructuredDocumentPayload(mysqli $conn, string $cleanType, int $id, bool $verifiedOnly = false, ?array $preloadedInv = null): array
    {
        if ($cleanType === 'quote') {
            $doc = ErpQuoteSalesService::getQuoteDetail($conn, $id);
            if (!$doc) {
                throw new \RuntimeException('Quote not found.', 404);
            }
            $cust = Connection::fetchOne($conn, 'SELECT customer_email FROM customer WHERE customer_id = ? LIMIT 1', 'i', [(int)($doc['customer_id'] ?? 0)]);
            $billing = trim((string)($doc['billing_address'] ?? ''));
            $shipping = trim((string)($doc['shipping_address'] ?? ''));
            return array_merge([
                'docType'        => 'quote',
                'docId'          => $id,
                'customerId'     => (int)($doc['customer_id'] ?? 0),
                'filename'       => $doc['quote_code'] . '.pdf',
                'title'          => 'QUOTE',
                'docNumber'      => (string)$doc['quote_code'],
                'date'           => self::pdfSafeDate($doc['quote_date'] ?? ''),
                'terms'          => (string)($doc['payment_terms'] ?? ''),
                'totalDue'       => (float)$doc['total_amount'],
                'isPaid'         => false,
                'stampText'      => '',
                'recipientEmail' => trim((string)($cust['customer_email'] ?? '')),
                'blocks'         => [
                    ['label' => 'Billing address', 'name' => (string)($doc['customer_name'] ?? ''), 'recipient' => (string)($doc['recipient_contact'] ?? ''), 'address' => $billing !== '' ? $billing : $shipping],
                    ['label' => 'Shipping address', 'name' => (string)($doc['customer_name'] ?? ''), 'address' => $shipping],
                ],
                'refLabel'       => 'Expiry Date',
                'refValue'       => self::pdfSafeDate($doc['expiry_date'] ?? ''),
                'items'          => self::docItemsForPdf($doc['items'] ?? []),
                'note'           => (string)($doc['document_note'] ?? ''),
            ], self::docMoneyBlock((float)$doc['subtotal'], (float)($doc['discount_rate'] ?? 0), (float)$doc['discount_amount'], (float)$doc['total_amount']));
        }

        if ($cleanType === 'so') {
            $doc = ErpQuoteSalesService::getSalesOrderDetail($conn, $id);
            if (!$doc) {
                throw new \RuntimeException('Sales Order not found.', 404);
            }
            $cust = Connection::fetchOne($conn, 'SELECT customer_email FROM customer WHERE customer_id = ? LIMIT 1', 'i', [(int)($doc['customer_id'] ?? 0)]);
            $billing = trim((string)($doc['billing_address'] ?? ''));
            $shipping = trim((string)($doc['shipping_address'] ?? ''));
            $plannedCredit = (($doc['credit_choice'] ?? '') === 'use')
                ? max(0.0, round((float)($doc['planned_credit_amount'] ?? 0), 2))
                : 0.0;
            $estBalDue = max(0.0, round((float)$doc['total_amount'] - $plannedCredit, 2));
            return array_merge([
                'docType'        => 'so',
                'docId'          => $id,
                'customerId'     => (int)($doc['customer_id'] ?? 0),
                'filename'       => $doc['so_code'] . '.pdf',
                'title'          => 'SALES ORDER',
                'docNumber'      => (string)$doc['so_code'],
                'date'           => self::pdfSafeDate($doc['order_date'] ?? ''),
                'terms'          => (string)($doc['payment_terms'] ?? ''),
                'totalDue'       => $estBalDue,
                'plannedCredit'  => $plannedCredit,
                'creditApplied'  => 0.0,
                'amountPaid'     => 0.0,
                'balanceDue'     => $estBalDue,
                'isPaid'         => false,
                'stampText'      => '',
                'recipientEmail' => trim((string)($cust['customer_email'] ?? '')),
                'blocks'         => [
                    ['label' => 'Billing address', 'name' => (string)($doc['customer_name'] ?? ''), 'recipient' => (string)($doc['recipient_contact'] ?? ''), 'address' => $billing !== '' ? $billing : $shipping],
                    ['label' => 'Shipping address', 'name' => (string)($doc['customer_name'] ?? ''), 'address' => $shipping],
                ],
                'refLabel'       => 'PO Number',
                'refValue'       => (string)($doc['po_number'] ?? ''),
                'items'          => self::docItemsForPdf($doc['items'] ?? []),
                'note'           => (string)($doc['document_note'] ?? ''),
            ], self::docMoneyBlock((float)$doc['subtotal'], (float)($doc['discount_rate'] ?? 0), (float)$doc['discount_amount'], (float)$doc['total_amount']));
        }

        if ($cleanType === 'po') {
            $doc = ErpPurchasingService::getPurchaseOrderDetail($conn, $id);
            if (!$doc) {
                throw new \RuntimeException('Purchase Order not found.', 404);
            }
            $vnd = Connection::fetchOne($conn, 'SELECT email FROM erp_vendors WHERE vendor_id = ? LIMIT 1', 'i', [(int)($doc['vendor_id'] ?? 0)]);
            return array_merge([
                'docType'        => 'po',
                'docId'          => $id,
                'filename'       => $doc['po_code'] . '.pdf',
                'title'          => 'PURCHASE ORDER',
                'docNumber'      => (string)$doc['po_code'],
                'date'           => self::pdfSafeDate($doc['po_date'] ?? ''),
                'terms'          => (string)($doc['payment_terms'] ?? ''),
                'totalDue'       => (float)$doc['total_amount'],
                'isPaid'         => false,
                'stampText'      => '',
                'recipientEmail' => trim((string)($vnd['email'] ?? '')),
                'blocks'         => [
                    ['label' => 'Vendor', 'name' => (string)($doc['vendor_name'] ?? ''), 'recipient' => (string)($doc['recipient_contact'] ?? ''), 'address' => (string)($doc['vendor_address'] ?? '')],
                ],
                'refLabel'       => 'Ref #',
                'refValue'       => (string)($doc['ref_number'] ?? ''),
                'items'          => self::docItemsForPdf($doc['items'] ?? []),
                'note'           => (string)($doc['document_note'] ?? ''),
            ], self::docMoneyBlock((float)$doc['subtotal'], (float)($doc['discount_rate'] ?? 0), (float)$doc['discount_amount'], (float)$doc['total_amount']));
        }

        if ($cleanType === 'inv') {
            $inv = $preloadedInv ?? ErpInvoiceService::getInvoiceDetail($conn, $id, $verifiedOnly);
            if (!$inv) {
                throw new \RuntimeException('Invoice not found.', 404);
            }
            $cust = Connection::fetchOne($conn, 'SELECT customer_email FROM customer WHERE customer_id = ? LIMIT 1', 'i', [(int)($inv['customer_id'] ?? 0)]);
            $billing = trim((string)($inv['billing_address'] ?? ''));
            $shipping = trim((string)($inv['shipping_address'] ?? ''));
            $dueDate = self::pdfSafeDate($inv['due_date'] ?? '');
            $srcSo = trim((string)($inv['source_so_code'] ?? ''));
            $paidAmt = (float)($inv['amount_paid'] ?? 0);
            $creditAmt = (float)($inv['credit_applied'] ?? 0);
            $balDue = isset($inv['balance_due']) ? (float)$inv['balance_due'] : (float)$inv['total_amount'];
            $totalAmt = round((float)($inv['total_amount'] ?? 0), 2);
            $invStatusUpper = strtoupper(trim((string)($inv['status'] ?? '')));
            $mtStatusUpper = strtoupper(trim((string)($inv['tracker_payment_status'] ?? '')));
            $paidTriggerSet = ['PAID', 'PAID IN ONE UP', 'WEBSITE PAID', 'PAYLINK PAID', 'COMPLETED', 'COLLECTED'];
            $isPaid = in_array($invStatusUpper, $paidTriggerSet, true)
                || in_array($mtStatusUpper, $paidTriggerSet, true)
                || ($totalAmt > 0.004 && $balDue <= 0.004 && ($paidAmt + $creditAmt) > 0.004 && $invStatusUpper !== 'CANCELLED');
            if ($isPaid) {
                $balDue = 0.0;
                if ($paidAmt <= 0.004 && $creditAmt <= 0.004 && $totalAmt > 0.004) {
                    $paidAmt = $totalAmt;
                }
            }
            $isCancelled = ($invStatusUpper === 'CANCELLED');
            $isPartiallyPaid = (!$isPaid && !$isCancelled && $balDue > 0.004 && ($paidAmt > 0.004 || $creditAmt > 0.004));
            if ($isPaid) {
                $displayStatus = 'Paid';
            } elseif ($isPartiallyPaid) {
                $displayStatus = 'Partially Paid';
            } else {
                $displayStatus = (string)$inv['status'];
            }
            $baseNote = trim((string)($inv['document_note'] ?? ''));
            $settledAmt = round($paidAmt + $creditAmt, 2);
            if ($isPaid) {
                $paidNoteAmt = $settledAmt > 0.004 ? $settledAmt : $totalAmt;
                $statusText = 'Status: Paid, $' . number_format($paidNoteAmt, 2);
            } elseif ($isPartiallyPaid) {
                $statusText = 'Status: Partially Paid, $' . number_format($settledAmt, 2);
            } else {
                $statusText = 'Status: ' . $displayStatus;
            }
            $settlementNote = $statusText . ' | Balance Due: $' . number_format($balDue, 2);
            $combinedNote = trim($baseNote !== '' ? ($baseNote . ' | ' . $settlementNote) : $settlementNote);

            $paymentTransactions = self::fetchInvoicePaymentTransactions(
                $conn,
                $id,
                (int)($inv['customer_id'] ?? 0),
                (string)($inv['customer_name'] ?? ''),
                (string)($inv['invoice_no'] ?? '')
            );

            $appliedCredits = [];
            foreach ((array)($inv['credit_applications'] ?? []) as $app) {
                if ((int)($app['is_reversed'] ?? 0) === 1) {
                    continue;
                }
                $appliedCredits[] = [
                    'credit_no' => (string)($app['credit_no'] ?? ('CM-' . (int)($app['creditmemo_id'] ?? 0))),
                    'amount'    => round((float)($app['applied_amount'] ?? 0), 2),
                ];
            }

            $uploadedInfo = self::resolveUploadedInvoiceInfo($conn, $inv);
            $legacyInvoiceId = (int)($inv['legacy_invoice_id'] ?? 0);
            $hasOwnItems = !empty($inv['has_own_items']);
            $hasCustomSettings = !empty($inv['has_custom_settings']);
            $legacyPdfUrl = (string)($inv['legacy_pdf_url'] ?? '');
            if ($uploadedInfo) {
                $uploadedExtras = [
                    'isUploadedPdf'       => true,
                    'uploadedFileUrl'     => $uploadedInfo['view_url'],
                    'uploadedDownloadUrl' => $uploadedInfo['download_url'],
                    'uploadedIsPdfExt'    => $uploadedInfo['is_pdf'],
                    'uploadedFileMissing' => false,
                ];
            } elseif ($legacyInvoiceId > 0) {
                $legacyDiskPath = FileStreamService::resolveInvoiceFilePath($conn, $legacyInvoiceId);
                if ($legacyDiskPath !== null && is_file($legacyDiskPath) && is_readable($legacyDiskPath) && $legacyPdfUrl !== '') {
                    $legacyExt = strtolower(pathinfo($legacyDiskPath, PATHINFO_EXTENSION));
                    $uploadedExtras = [
                        'uploadedFileUrl'     => $legacyPdfUrl,
                        'uploadedDownloadUrl' => '/table_settings/download_invoice.php?invoice_id=' . $legacyInvoiceId,
                        'uploadedIsPdfExt'    => ($legacyExt === 'pdf'),
                        'uploadedFileMissing' => false,
                    ];
                } else {
                    $uploadedExtras = [
                        'uploadedFileMissing' => true,
                    ];
                }
            } else {
                $uploadedExtras = [];
            }

            return array_merge([
                'docType'              => 'inv',
                'docId'                => $id,
                'customerId'           => (int)($inv['customer_id'] ?? 0),
                'filename'             => $inv['invoice_no'] . '.pdf',
                'title'                => 'INVOICE',
                'docNumber'            => (string)$inv['invoice_no'],
                'date'                 => self::pdfSafeDate($inv['invoice_date'] ?? ''),
                'terms'                => (string)($inv['payment_terms'] ?? ''),
                'totalDue'             => $balDue,
                'creditApplied'        => round($creditAmt, 2),
                'amountPaid'           => round($paidAmt, 2),
                'balanceDue'           => round($balDue, 2),
                'plannedCredit'        => 0.0,
                'appliedCredits'       => $appliedCredits,
                'paymentTransactions'  => $paymentTransactions,
                'isPaid'               => $isPaid,
                'stampText'            => $isPaid ? 'PAID' : '',
                'status'               => $displayStatus,
                'trackerPaymentStatus' => (string)($inv['tracker_payment_status'] ?? ''),
                'canVerifyPaid'        => RoleGuard::canVerifyInvoicePayment(),
                'legacyInvoiceId'      => $legacyInvoiceId,
                'isLegacyInvoice'      => $legacyInvoiceId > 0,
                'hasOwnItems'          => $hasOwnItems,
                'hasCustomSettings'    => $hasCustomSettings,
                'recipientEmail'       => trim((string)($cust['customer_email'] ?? '')),
                'blocks'               => [
                    ['label' => 'Billing address', 'name' => (string)$inv['customer_name'], 'address' => $billing !== '' ? $billing : $shipping],
                    ['label' => 'Shipping address', 'name' => (string)$inv['customer_name'], 'address' => $shipping],
                ],
                'refLabel'             => 'Due Date',
                'refValue'             => $dueDate . ($srcSo !== '' ? '  |  Source SO: ' . $srcSo : ''),
                'items'                => self::docItemsForPdf($inv['items'] ?? []),
                'note'                 => $combinedNote,
            ], self::docMoneyBlock((float)$inv['subtotal'], (float)($inv['discount_rate'] ?? 0), (float)$inv['discount_amount'], (float)$inv['total_amount']), $uploadedExtras);
        }

        if ($cleanType === 'cm') {
            $cm = CreditMemoService::getCreditMemoDetail($conn, $id);
            if (!$cm) {
                throw new \RuntimeException('Credit Memo not found.', 404);
            }
            $creditNo = trim((string)($cm['credit_no'] ?? '')) ?: ('CM-' . $id);
            $safeCode = preg_replace('/[^A-Za-z0-9_-]/', '_', $creditNo) ?: ('CM-' . $id);
            $pharmRaw = trim((string)($cm['customer_name'] ?? $cm['pharmacy_name'] ?? ''));
            $safePharm = trim((string)preg_replace('/[^A-Za-z0-9_-]+/', '_', $pharmRaw), '_');
            if ($safePharm !== '') {
                $safePharm = substr($safePharm, 0, 60);
                $cmPart = preg_match('/^CM[-_]?/i', $safeCode) ? $safeCode : ('CM_' . $safeCode);
                $cmFilename = $safePharm . '_' . $cmPart . '.pdf';
            } else {
                $cmFilename = (preg_match('/^CM[-_]?/i', $safeCode) ? $safeCode : ('CM_' . $safeCode)) . '.pdf';
            }
            $reason = trim((string)($cm['reason'] ?? 'Store Credit')) ?: 'Store Credit';
            $baseNote = trim((string)($cm['notes'] ?? ''));
            $sourceInvNo = trim((string)($cm['source_invoice_no'] ?? ''));
            $status = trim((string)($cm['status'] ?? 'Available')) ?: 'Available';
            $totalIssued = round((float)($cm['balance_credit'] ?? 0), 2);
            $appliedAmt = round((float)($cm['applied_amount'] ?? 0), 2);
            $remainingAmt = round((float)($cm['remaining_credit'] ?? max(0.0, $totalIssued - $appliedAmt)), 2);

            $billing = trim((string)($cm['billing_address'] ?? ''));
            $shipping = trim((string)($cm['shipping_address'] ?? ''));
            $customAddr = trim((string)($cm['address'] ?? ''));
            $addr = $customAddr !== '' ? $customAddr : ($billing !== '' ? $billing : $shipping);
            $recipient = trim((string)($cm['recipient_contact'] ?? ''));
            $termsVal = trim((string)($cm['payment_terms'] ?? ''));

            $appSummaries = [];
            foreach ((array)($cm['applications'] ?? []) as $app) {
                if ((int)($app['is_reversed'] ?? 0) === 1) {
                    continue;
                }
                $invRef = trim((string)($app['invoice_no'] ?? ''));
                $amtRef = number_format((float)($app['applied_amount'] ?? 0), 2);
                $dtRef = !empty($app['applied_at']) ? self::pdfSafeDate((string)$app['applied_at']) : '';
                $appSummaries[] = trim("{$invRef} (-\${$amtRef}" . ($dtRef !== '' ? " on {$dtRef}" : '') . ')');
            }

            $noteParts = [];
            if ($baseNote !== '') {
                $noteParts[] = $baseNote;
            }
            $noteParts[] = 'Status: ' . $status . ' | Total Credit: $' . number_format($totalIssued, 2) . ' | Remaining: $' . number_format($remainingAmt, 2);
            if (!empty($appSummaries)) {
                $noteParts[] = 'Applied To: ' . implode(', ', $appSummaries);
            }
            $combinedNote = implode("\n", $noteParts);

            $isFullyApplied = (strcasecmp($status, 'Fully Applied') === 0 || ($totalIssued > 0.004 && $remainingAmt <= 0.004 && $appliedAmt > 0.004));
            $itemDesc = "Credit Memo - {$reason}" . ($sourceInvNo !== '' ? " (Ref Invoice: {$sourceInvNo})" : '');
            $refLabel = $sourceInvNo !== '' ? 'Source Invoice' : 'Reason';
            $refValue = $sourceInvNo !== '' ? "{$sourceInvNo}  |  Reason: {$reason}" : $reason;

            $rawItems = is_array($cm['items'] ?? null) ? $cm['items'] : [];
            $pdfItems = !empty($rawItems)
                ? self::docItemsForPdf($rawItems)
                : [[
                    'sku'          => $sourceInvNo !== '' ? $sourceInvNo : $creditNo,
                    'description'  => $itemDesc,
                    'pack_qty'     => 1,
                    'qty'          => 1,
                    'unit_price'   => $totalIssued,
                    'amount'       => $totalIssued,
                    'discount_pct' => 0,
                ]];

            $cmDiscRate = round((float)($cm['discount_rate'] ?? 0), 2);
            $cmDiscAmt = round((float)($cm['discount_amount'] ?? 0), 2);
            $cmSubtotal = (float)($cm['subtotal'] ?? 0) > 0.004 ? round((float)$cm['subtotal'], 2) : $totalIssued;

            return array_merge([
                'docType'         => 'cm',
                'docId'           => $id,
                'filename'        => $cmFilename,
                'title'           => 'CREDIT MEMO',
                'docNumber'       => $creditNo,
                'date'            => self::pdfSafeDate((string)($cm['date'] ?? '')),
                'terms'           => $termsVal !== '' ? ($termsVal . ' | ' . $status) : $status,
                'amountDueLabel'  => 'Credit Remaining:',
                'totalDue'        => $remainingAmt,
                'creditIssued'    => $totalIssued,
                'creditUsed'      => $appliedAmt,
                'creditRemaining' => $remainingAmt,
                'creditApplied'   => 0.0,
                'plannedCredit'   => 0.0,
                'amountPaid'      => 0.0,
                'balanceDue'      => $remainingAmt,
                'uploadedFileUrl' => !empty($cm['cm_download_url']) ? (string)$cm['cm_download_url'] : '',
                'isPaid'          => $isFullyApplied,
                'stampText'       => $isFullyApplied ? 'APPLIED' : '',
                'recipientEmail'  => trim((string)($cm['customer_email'] ?? '')),
                'blocks'          => [
                    [
                        'label'     => 'Issued To',
                        'name'      => (string)($cm['customer_name'] ?? $cm['pharmacy_name'] ?? 'Customer'),
                        'recipient' => $recipient,
                        'address'   => $addr,
                    ],
                ],
                'refLabel'        => $refLabel,
                'refValue'        => $refValue,
                'items'           => $pdfItems,
                'note'            => $combinedNote,
            ], self::docMoneyBlock($cmSubtotal, $cmDiscRate, $cmDiscAmt, $totalIssued));
        }

        throw new \InvalidArgumentException('Unsupported document type.');
    }

    /**
     * Fetch individual collected payment transactions linked to an invoice from `process_tracker`
     * using the same matching and collected-status rules as InvoiceSyncService.
     *
     * @return array<int, array{id:int,date:string,amount:float,method:string,trans_number:string,status:string}>
     */
    private static function fetchInvoicePaymentTransactions(
        mysqli $conn,
        int $erpInvoiceId,
        int $custId,
        string $rawCustName,
        string $rawInvNo
    ): array {
        if (!Connection::tableExists($conn, 'process_tracker')) {
            return [];
        }

        $hasPtErpId = Connection::columnExists($conn, 'process_tracker', 'erp_invoice_id');
        $hasPtMethod = Connection::columnExists($conn, 'process_tracker', 'payment_method');
        $hasPtTransNo = Connection::columnExists($conn, 'process_tracker', 'trans_number');
        $custName = strtoupper(trim($rawCustName));
        $normInv = strtoupper(trim($rawInvNo));

        $ptWhere = [];
        $ptTypes = '';
        $ptParams = [];
        if ($erpInvoiceId > 0 && $hasPtErpId) {
            $ptWhere[] = 'erp_invoice_id = ?';
            $ptTypes .= 'i';
            $ptParams[] = $erpInvoiceId;
        }
        if ($normInv !== '') {
            if ($custId > 0 && $custName !== '') {
                $ptWhere[] = '((customer_id = ? OR UPPER(TRIM(pharmacy_name)) = ?) AND UPPER(TRIM(inv_number)) = ?)';
                $ptTypes .= 'iss';
                array_push($ptParams, $custId, $custName, $normInv);
            } elseif ($custId > 0) {
                $ptWhere[] = '(customer_id = ? AND UPPER(TRIM(inv_number)) = ?)';
                $ptTypes .= 'is';
                array_push($ptParams, $custId, $normInv);
            } else {
                $ptWhere[] = 'UPPER(TRIM(inv_number)) = ?';
                $ptTypes .= 's';
                $ptParams[] = $normInv;
            }
        }
        if (empty($ptWhere)) {
            return [];
        }

        $ptSql = 'SELECT proc_trackerid, processed_amount, status, date'
            . ($hasPtMethod ? ', payment_method' : ", '' AS payment_method")
            . ($hasPtTransNo ? ', trans_number' : ", '' AS trans_number")
            . ' FROM process_tracker WHERE (' . implode(' OR ', $ptWhere) . ') ORDER BY date ASC, proc_trackerid ASC';

        $rows = [];
        foreach (Connection::fetchAll($conn, $ptSql, $ptTypes, $ptParams) as $pt) {
            $stUpper = strtoupper(trim((string)($pt['status'] ?? '')));
            if (!in_array($stUpper, InvoiceSyncService::COLLECTED_STATUSES, true)) {
                continue;
            }
            $amt = round((float)($pt['processed_amount'] ?? 0), 2);
            if ($amt <= 0.004) {
                continue;
            }
            $transNo = trim((string)($pt['trans_number'] ?? ''));
            if ($transNo === '0') {
                $transNo = '';
            }
            $rows[] = [
                'id'           => (int)($pt['proc_trackerid'] ?? 0),
                'date'         => self::pdfSafeDate($pt['date'] ?? ''),
                'amount'       => $amt,
                'method'       => trim((string)($pt['payment_method'] ?? '')),
                'trans_number' => $transNo,
                'status'       => $stUpper,
            ];
        }

        return $rows;
    }

    /**
     * Resolve validated disk file metadata when an invoice uses a pre-uploaded legacy file.
     *
     * @param mysqli $conn Database connection.
     * @param array<string, mixed> $inv Result from ErpInvoiceService::getInvoiceDetail().
     * @return array{path: string, is_pdf: bool, filename: string, view_url: string, download_url: string}|null
     */
    private static function resolveUploadedInvoiceInfo(mysqli $conn, array $inv): ?array
    {
        $legacyId = (int)($inv['legacy_invoice_id'] ?? 0);
        if (!empty($inv['has_own_items']) || !empty($inv['has_custom_settings']) || $legacyId <= 0) {
            return null;
        }

        $path = FileStreamService::resolveInvoiceFilePath($conn, $legacyId);
        if ($path === null || !is_file($path) || !is_readable($path)) {
            return null;
        }

        $ext = strtolower(pathinfo($path, PATHINFO_EXTENSION));
        $isPdf = ($ext === 'pdf');
        $rawInvNo = preg_replace('/[^A-Za-z0-9._-]+/', '_', trim((string)($inv['invoice_no'] ?? '')));
        $baseName = ($rawInvNo !== '' && $rawInvNo !== null)
            ? $rawInvNo
            : ('invoice_' . (int)($inv['invoice_id'] ?? $legacyId));

        return [
            'path'         => $path,
            'is_pdf'       => $isPdf,
            'filename'     => $baseName . ($isPdf ? '.pdf' : ($ext !== '' ? '.' . $ext : '')),
            'view_url'     => (string)($inv['view_url'] ?? ('/table_settings/download_invoice.php?invoice_id=' . $legacyId . '&inline=1')),
            'download_url' => (string)($inv['download_url'] ?? ('/table_settings/download_invoice.php?invoice_id=' . $legacyId)),
        ];
    }

    public static function generateDocumentPdf(mysqli $conn, string $type, int $id, bool $verifiedOnly = false, array $params = []): array
    {
        $cleanType = strtolower(trim($type));
        if (in_array($cleanType, ['quote', 'so', 'po', 'inv', 'cm'], true)) {
            $preloadedInv = null;
            if ($cleanType === 'inv') {
                $preloadedInv = ErpInvoiceService::getInvoiceDetail($conn, $id, $verifiedOnly);
                if (!$preloadedInv) {
                    throw new \RuntimeException('Invoice not found.', 404);
                }
                $uploadedInfo = self::resolveUploadedInvoiceInfo($conn, $preloadedInv);
                if ($uploadedInfo !== null && $uploadedInfo['is_pdf']) {
                    $binary = @file_get_contents($uploadedInfo['path']);
                    if ($binary !== false && $binary !== '') {
                        return [
                            'filename' => $uploadedInfo['filename'],
                            'binary'   => $binary,
                        ];
                    }
                }
            }
            $pdfDoc = self::buildStructuredDocumentPayload($conn, $cleanType, $id, $verifiedOnly, $preloadedInv);
            $custRes = self::getDocumentCustomization($conn, $cleanType, $id, false);
            $pdfDoc['custom'] = $custRes['settings'];
            $pdfDoc['custom']['logoPath'] = CompanySettingsService::getLogoFilePath($conn);
            $pdf = PdfGeneratorService::buildDocumentPdf($pdfDoc);
            return ['filename' => $pdfDoc['filename'], 'binary' => $pdf];
        }

        if ($cleanType === 'statement') {
            $stmt = AccountingReportsService::getCustomerStatement(
                $conn,
                $id,
                (string)($params['from'] ?? ''),
                (string)($params['to'] ?? '')
            );
            $c = $stmt['customer'];
            $meta = [
                'Customer: ' . ($c['customer_name'] ?? 'Unknown') . (!empty($c['customer_no']) ? ' (' . $c['customer_no'] . ')' : ''),
                'Period: ' . $stmt['from_date'] . ' to ' . $stmt['to_date'],
                'Payment Terms: ' . ($c['payment_terms_label'] ?: 'NET 30'),
                'Billing Address: ' . ($c['billing_address'] ?: '--'),
                'Opening Balance: $' . number_format((float)$stmt['opening_balance'], 2),
            ];
            $rows = [];
            foreach ($stmt['rows'] as $r) {
                $rows[] = [
                    (string)$r['date'],
                    mb_substr((string)$r['type'] . ' ' . (string)$r['ref_no'], 0, 26),
                    '$' . number_format((float)$r['debit'], 2),
                    '$' . number_format((float)$r['credit'], 2),
                    '$' . number_format((float)$r['running_balance'], 2),
                ];
            }
            $totals = [
                'Period Invoiced: $' . number_format((float)$stmt['period_invoiced'], 2),
                'Period Paid: -$' . number_format((float)$stmt['period_paid'], 2),
                'Credits Applied: -$' . number_format((float)$stmt['period_credits_applied'], 2),
                'Ending Balance Due: $' . number_format((float)$stmt['ending_balance'], 2),
                'Available Store Credit: $' . number_format((float)$stmt['available_store_credit'], 2),
            ];
            $safeCode = preg_replace('/[^A-Za-z0-9_-]/', '_', (string)($c['customer_no'] ?: ('CUST-' . $id)));
            $company = CompanySettingsService::getSettings($conn);
            $company['logo_path'] = CompanySettingsService::getLogoFilePath($conn);
            $pdf = PdfGeneratorService::buildSimpleDocumentPdf('CUSTOMER STATEMENT - ' . ($c['customer_name'] ?? ''), $meta, ['Date', 'Activity / Ref #', 'Charges', 'Payments/CM', 'Balance'], $rows, $totals, $company);
            return ['filename' => "Statement_{$safeCode}_{$stmt['to_date']}.pdf", 'binary' => $pdf];
        }

        throw new \InvalidArgumentException('Unsupported document type.');
    }

    private static function ensureDocumentSettingsTable(mysqli $conn): void
    {
        if (Connection::tableExists($conn, 'erp_document_settings')) {
            return;
        }
        try {
            @$conn->query("
                CREATE TABLE IF NOT EXISTS `erp_document_settings` (
                    `setting_id` INT AUTO_INCREMENT PRIMARY KEY,
                    `scope_type` VARCHAR(20) NOT NULL DEFAULT 'document',
                    `doc_type` VARCHAR(20) NOT NULL,
                    `doc_id` INT NOT NULL DEFAULT 0,
                    `settings_json` LONGTEXT NOT NULL,
                    `updated_by` INT NULL,
                    `updated_by_name` VARCHAR(150) NULL,
                    `updated_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
                    UNIQUE KEY `uq_doc_custom_scope` (`scope_type`, `doc_type`, `doc_id`)
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
            ");
        } catch (\Throwable $e) {
            // Ignore cleanly if DDL is restricted
        }
    }

    public static function defaultDocumentCustomization(string $docType, ?array $company = null): array
    {
        $cleanType = strtolower(trim($docType));
        $titleMap = [
            'inv'   => 'INVOICE',
            'quote' => 'QUOTE',
            'so'    => 'SALES ORDER',
            'po'    => 'PURCHASE ORDER',
            'cm'    => 'CREDIT MEMO',
        ];
        $companyData = is_array($company) ? $company : CompanySettingsService::defaults();
        $companyName = trim((string)($companyData['company_name'] ?? '')) ?: 'Medical General Products, LLC';
        $companyAddress = CompanySettingsService::formatDocumentAddressBlock($companyData);
        $defaultFooter = CompanySettingsService::formatDefaultDocumentFooter($companyData, $cleanType);
        return [
            'colorScheme'         => '#EEEEEE',
            'font'                => 'Arial',
            'fontSize'            => 'Medium',
            'fontColor'           => '#111111',
            'logoPlacement'       => 'Above',
            'logoWidth'           => 160,
            'logoHeight'          => 110,
            'showCompanyName'     => true,
            'showCompanyAddress'  => true,
            'companyName'         => $companyName,
            'companyAddress'      => $companyAddress,
            'showFooter'          => true,
            'footerText'          => $defaultFooter,
            'docTitle'            => $titleMap[$cleanType] ?? 'DOCUMENT',
            'showTerms'           => true,
            'showAmountDue'       => true,
            'showPaidStamp'       => true,
            'colDescLabel'        => 'Item name & description',
            'colQtyLabel'         => 'Qty.',
            'showQty'             => true,
            'colPriceLabel'       => 'Unit price',
            'showUnitPrice'       => true,
            'colUnitLabel'        => 'Unit',
            'showMeasurementUnit' => false,
            'showProductNumber'   => true,
            'colAmountLabel'      => 'Amount',
            'globalDocNotes'      => '',
        ];
    }

    private static function sanitizeDocumentCustomization(array $raw, array $base): array
    {
        $hex = static function ($val, string $fallback): string {
            $clean = trim((string)$val);
            return preg_match('/^#[0-9A-Fa-f]{6}$/', $clean) ? strtoupper($clean) : $fallback;
        };
        $bool = static fn($key, bool $fallback): bool => array_key_exists($key, $raw)
            ? filter_var($raw[$key], FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE) ?? $fallback
            : $fallback;
        $str = static fn($key, string $fallback, int $max = 200): string => array_key_exists($key, $raw)
            ? mb_substr(trim((string)$raw[$key]), 0, $max)
            : $fallback;

        $font = $str('font', (string)$base['font'], 20);
        if (!in_array($font, ['Arial', 'Times', 'Courier'], true)) {
            $font = (string)$base['font'];
        }
        $fontSize = $str('fontSize', (string)$base['fontSize'], 20);
        if (!in_array($fontSize, ['Small', 'Medium', 'Large'], true)) {
            $fontSize = (string)$base['fontSize'];
        }
        $logoPlacement = $str('logoPlacement', (string)$base['logoPlacement'], 20);
        if (!in_array($logoPlacement, ['Above', 'Left'], true)) {
            $logoPlacement = (string)$base['logoPlacement'];
        }

        $logoW = array_key_exists('logoWidth', $raw) ? (int)$raw['logoWidth'] : (int)$base['logoWidth'];
        $logoH = array_key_exists('logoHeight', $raw) ? (int)$raw['logoHeight'] : (int)$base['logoHeight'];

        return [
            'colorScheme'         => $hex($raw['colorScheme'] ?? '', (string)$base['colorScheme']),
            'font'                => $font,
            'fontSize'            => $fontSize,
            'fontColor'           => $hex($raw['fontColor'] ?? '', (string)$base['fontColor']),
            'logoPlacement'       => $logoPlacement,
            'logoWidth'           => max(40, min(220, $logoW)),
            'logoHeight'          => max(30, min(160, $logoH)),
            'showCompanyName'     => $bool('showCompanyName', (bool)$base['showCompanyName']),
            'showCompanyAddress'  => $bool('showCompanyAddress', (bool)$base['showCompanyAddress']),
            'companyName'         => $str('companyName', (string)$base['companyName'], 150) ?: (string)$base['companyName'],
            'companyAddress'      => $str('companyAddress', (string)$base['companyAddress'], 800),
            'showFooter'          => $bool('showFooter', (bool)$base['showFooter']),
            'footerText'          => $str('footerText', (string)$base['footerText'], 1000),
            'docTitle'            => $str('docTitle', (string)$base['docTitle'], 60) ?: (string)$base['docTitle'],
            'showTerms'           => $bool('showTerms', (bool)$base['showTerms']),
            'showAmountDue'       => $bool('showAmountDue', (bool)$base['showAmountDue']),
            'showPaidStamp'       => $bool('showPaidStamp', (bool)$base['showPaidStamp']),
            'colDescLabel'        => $str('colDescLabel', (string)$base['colDescLabel'], 80) ?: (string)$base['colDescLabel'],
            'colQtyLabel'         => $str('colQtyLabel', (string)$base['colQtyLabel'], 40) ?: (string)$base['colQtyLabel'],
            'showQty'             => $bool('showQty', (bool)$base['showQty']),
            'colPriceLabel'       => $str('colPriceLabel', (string)$base['colPriceLabel'], 40) ?: (string)$base['colPriceLabel'],
            'showUnitPrice'       => $bool('showUnitPrice', (bool)$base['showUnitPrice']),
            'colUnitLabel'        => $str('colUnitLabel', (string)$base['colUnitLabel'], 40) ?: (string)$base['colUnitLabel'],
            'showMeasurementUnit' => $bool('showMeasurementUnit', (bool)$base['showMeasurementUnit']),
            'showProductNumber'   => $bool('showProductNumber', (bool)$base['showProductNumber']),
            'colAmountLabel'      => $str('colAmountLabel', (string)$base['colAmountLabel'], 40) ?: (string)$base['colAmountLabel'],
            'globalDocNotes'      => $str('globalDocNotes', (string)$base['globalDocNotes'], 1500),
        ];
    }

    public static function getDocumentCustomization(mysqli $conn, string $docType, int $docId, bool $includeDocument = true, bool $verifiedOnly = false): array
    {
        $cleanType = strtolower(trim($docType));
        if (!in_array($cleanType, ['inv', 'quote', 'so', 'po', 'cm'], true)) {
            throw new \InvalidArgumentException('Unsupported document type.');
        }

        self::ensureDocumentSettingsTable($conn);
        $company = CompanySettingsService::getSettings($conn);
        $defaults = self::defaultDocumentCustomization($cleanType, $company);
        $merged = $defaults;

        if (Connection::tableExists($conn, 'erp_document_settings')) {
            $layers = [
                ['global', 'all', 0],
                ['doc_type', $cleanType, 0],
            ];
            if ($docId > 0) {
                $layers[] = ['document', $cleanType, $docId];
            }
            foreach ($layers as [$scope, $dt, $did]) {
                $row = Connection::fetchOne(
                    $conn,
                    'SELECT settings_json FROM erp_document_settings WHERE scope_type = ? AND doc_type = ? AND doc_id = ? LIMIT 1',
                    'ssi',
                    [$scope, $dt, $did]
                );
                if ($row && !empty($row['settings_json'])) {
                    $decoded = json_decode((string)$row['settings_json'], true);
                    if (is_array($decoded)) {
                        $merged = self::sanitizeDocumentCustomization($decoded, $merged);
                    }
                }
            }
        }

        $result = [
            'settings' => $merged,
            'defaults' => $defaults,
        ];
        if ($includeDocument && $docId > 0) {
            $result['document'] = self::buildStructuredDocumentPayload($conn, $cleanType, $docId, $verifiedOnly);
        }
        return $result;
    }

    public static function saveDocumentCustomization(mysqli $conn, string $docType, int $docId, array $settings, string $scope = 'document'): array
    {
        $cleanType = strtolower(trim($docType));
        if (!in_array($cleanType, ['inv', 'quote', 'so', 'po', 'cm'], true)) {
            throw new \InvalidArgumentException('Unsupported document type.');
        }
        self::ensureDocumentSettingsTable($conn);
        if (!Connection::tableExists($conn, 'erp_document_settings')) {
            throw new \RuntimeException('Document settings table could not be initialized.');
        }

        $company = CompanySettingsService::getSettings($conn);
        $base = self::defaultDocumentCustomization($cleanType, $company);
        $cleanSettings = self::sanitizeDocumentCustomization($settings, $base);
        $json = json_encode($cleanSettings, JSON_UNESCAPED_SLASHES);
        $uid = (int)($_SESSION['user_id'] ?? 0);
        $actor = (string)($_SESSION['full_name'] ?? $_SESSION['username'] ?? 'User');

        $cleanScope = in_array($scope, ['global', 'doc_type', 'document'], true) ? $scope : 'document';
        $saveDocType = ($cleanScope === 'global') ? 'all' : $cleanType;
        $saveDocId = ($cleanScope === 'document') ? max(0, $docId) : 0;

        Connection::execute(
            $conn,
            'INSERT INTO erp_document_settings (scope_type, doc_type, doc_id, settings_json, updated_by, updated_by_name)
             VALUES (?, ?, ?, ?, ?, ?)
             ON DUPLICATE KEY UPDATE settings_json = VALUES(settings_json), updated_by = VALUES(updated_by), updated_by_name = VALUES(updated_by_name)',
            'ssisis',
            [$cleanScope, $saveDocType, $saveDocId, (string)$json, $uid, $actor]
        );

        AuditLogService::writeActivity($conn, "{$actor} customized PDF layout for {$cleanType} #{$saveDocId}.", 'Document');
        return self::getDocumentCustomization($conn, $cleanType, $docId, false);
    }

    public static function resetDocumentCustomization(mysqli $conn, string $docType, int $docId, string $section = 'all'): array
    {
        $cleanType = strtolower(trim($docType));
        if (!in_array($cleanType, ['inv', 'quote', 'so', 'po', 'cm'], true)) {
            throw new \InvalidArgumentException('Unsupported document type.');
        }
        self::ensureDocumentSettingsTable($conn);
        $company = CompanySettingsService::getSettings($conn);
        $defaults = self::defaultDocumentCustomization($cleanType, $company);

        if (Connection::tableExists($conn, 'erp_document_settings')) {
            if ($section === 'all') {
                Connection::execute(
                    $conn,
                    'DELETE FROM erp_document_settings WHERE scope_type = ? AND doc_type = ? AND doc_id = ?',
                    'ssi',
                    ['document', $cleanType, max(0, $docId)]
                );
            } else {
                $cur = self::getDocumentCustomization($conn, $cleanType, $docId, false)['settings'];
                $globalKeys = [
                    'colorScheme', 'font', 'fontSize', 'fontColor', 'logoPlacement',
                    'logoWidth', 'logoHeight', 'showCompanyName', 'showCompanyAddress',
                    'companyName', 'companyAddress', 'showFooter', 'footerText',
                ];
                $docKeys = [
                    'docTitle', 'showTerms', 'showAmountDue', 'showPaidStamp',
                    'colDescLabel', 'colQtyLabel', 'showQty', 'colPriceLabel', 'showUnitPrice',
                    'colUnitLabel', 'showMeasurementUnit', 'showProductNumber', 'colAmountLabel', 'globalDocNotes',
                ];
                $keysToReset = ($section === 'global') ? $globalKeys : $docKeys;
                foreach ($keysToReset as $k) {
                    $cur[$k] = $defaults[$k];
                }
                self::saveDocumentCustomization($conn, $cleanType, $docId, $cur, 'document');
            }
        }

        return self::getDocumentCustomization($conn, $cleanType, $docId, false);
    }

    public static function emailDocument(mysqli $conn, string $docType, int $docId, string $toEmail, string $subject, string $message, bool $verifiedOnly = false): array
    {
        $cleanTo = trim($toEmail);
        if ($cleanTo === '' || !filter_var($cleanTo, FILTER_VALIDATE_EMAIL)) {
            throw new \InvalidArgumentException('Please enter a valid recipient email address.');
        }
        $pdfRes = self::generateDocumentPdf($conn, $docType, $docId, $verifiedOnly);
        if (!RoleGuard::hasRole(RoleGuard::INVOICE_MANAGERS)) {
            $meta = (in_array(strtolower(trim($docType)), ['quote', 'so'], true))
                ? self::buildStructuredDocumentPayload($conn, strtolower(trim($docType)), $docId, $verifiedOnly)
                : [];
            $allowedEmails = [];
            $primary = strtolower(trim((string)($meta['recipientEmail'] ?? '')));
            if ($primary !== '') {
                $allowedEmails[$primary] = true;
            }
            $custId = (int)($meta['customerId'] ?? 0);
            if ($custId > 0 && Connection::tableExists($conn, 'erp_customer_contacts')) {
                foreach (Connection::fetchAll($conn, 'SELECT email FROM erp_customer_contacts WHERE customer_id = ?', 'i', [$custId]) as $cRow) {
                    $ce = strtolower(trim((string)($cRow['email'] ?? '')));
                    if ($ce !== '') {
                        $allowedEmails[$ce] = true;
                    }
                }
            }
            if (!isset($allowedEmails[strtolower($cleanTo)])) {
                throw new \RuntimeException('Employees can only email documents to a registered email address on the customer record.', 403);
            }
        }
        $emailCfg = function_exists('mdash_email_config')
            ? mdash_email_config()
            : ['host' => '', 'port' => 587, 'username' => '', 'password' => ''];
        if (empty($emailCfg['username']) || empty($emailCfg['password'])) {
            throw new \RuntimeException('Email service credentials are not configured on the server.');
        }
        if (!class_exists(\PHPMailer\PHPMailer\PHPMailer::class)) {
            throw new \RuntimeException('PHPMailer library is not available.');
        }

        $company = CompanySettingsService::getSettings($conn);
        $companyName = trim((string)($company['company_name'] ?? '')) ?: 'Medical General Products, LLC';
        $cleanSubject = str_replace(["\r", "\n"], ' ', mb_substr(trim($subject) ?: ($companyName . ' - ' . $pdfRes['filename']), 0, 200));
        $bodyText = trim($message) ?: "Please find the attached document PDF from {$companyName}.";

        $mail = new \PHPMailer\PHPMailer\PHPMailer(true);
        $mail->isSMTP();
        $mail->Host = (string)$emailCfg['host'];
        $mail->SMTPAuth = true;
        $mail->Username = (string)$emailCfg['username'];
        $mail->Password = (string)$emailCfg['password'];
        $mail->SMTPSecure = ((int)($emailCfg['port'] ?? 587) === 465)
            ? \PHPMailer\PHPMailer\PHPMailer::ENCRYPTION_SMTPS
            : \PHPMailer\PHPMailer\PHPMailer::ENCRYPTION_STARTTLS;
        $mail->Port = (int)($emailCfg['port'] ?? 587);
        $mail->Timeout = 20;
        $mail->setFrom((string)$emailCfg['username'], $companyName);
        $mail->addAddress($cleanTo);
        $mail->isHTML(true);
        $mail->Subject = $cleanSubject;
        $mail->Body = nl2br(htmlspecialchars($bodyText, ENT_QUOTES, 'UTF-8'));
        $mail->addStringAttachment((string)$pdfRes['binary'], (string)$pdfRes['filename'], 'base64', 'application/pdf');
        $mail->send();

        $actor = (string)($_SESSION['full_name'] ?? $_SESSION['username'] ?? 'User');
        AuditLogService::writeActivity($conn, "{$actor} emailed {$pdfRes['filename']} to {$cleanTo}.", 'Document');
        return ['sent_to' => $cleanTo, 'filename' => $pdfRes['filename']];
    }
}
