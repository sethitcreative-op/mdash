<?php

namespace Mdash\Services;

use Mdash\Access\RoleGuard;
use Mdash\Database\Connection;
use mysqli;

require_once MDASH_BACKEND_ROOT . '/access/TextNormalizer.php';
require_once MDASH_BACKEND_ROOT . '/access/UploadGuard.php';

/**
 * ERP Invoices, Payment Verification, Cancellation & Main Tracker Sync Service
 */
class ErpInvoiceService
{
    public static function listInvoices(mysqli $conn, string $bucket = 'all', string $q = '', bool $verifiedOnly = false): array
    {
        InvoiceSyncService::ensureAccountingSchema($conn);
        try {
            InvoiceSyncService::syncMissingTrackerInvoicesToErp($conn, $q);
        } catch (\Throwable $e) {
            error_log('ErpService::listInvoices tracker sync skipped: ' . $e->getMessage());
        }
        $buckets = [
            'all'       => ['count' => 0, 'total' => 0.0],
            'draft'     => ['count' => 0, 'total' => 0.0],
            'unpaid'    => ['count' => 0, 'total' => 0.0],
            'paid'      => ['count' => 0, 'total' => 0.0],
            'cancelled' => ['count' => 0, 'total' => 0.0],
        ];
        if (!Connection::tableExists($conn, 'erp_invoices')) {
            return ['buckets' => $buckets, 'rows' => []];
        }

        $hasIsVerified = Connection::columnExists($conn, 'erp_invoices', 'is_verified');
        $hasTerms = Connection::columnExists($conn, 'erp_invoices', 'payment_terms');
        $hasDocNote = Connection::columnExists($conn, 'erp_invoices', 'document_note');
        $hasDiscRate = Connection::columnExists($conn, 'erp_invoices', 'discount_rate');
        $hasBalCols = Connection::columnExists($conn, 'erp_invoices', 'balance_due');
        $hasPayVerified = Connection::columnExists($conn, 'erp_invoices', 'payment_verified_by');
        $hasCancelCols = Connection::columnExists($conn, 'erp_invoices', 'cancellation_reason');
        $hasMainTrackerJoin = Connection::columnExists($conn, 'erp_invoices', 'main_tracker_id')
            && Connection::tableExists($conn, 'mgp_maintracker');
        $hasMtTrackCol = $hasMainTrackerJoin
            && Connection::columnExists($conn, 'mgp_maintracker', 'tracking_number');

        $baseWhere = ['1=1'];
        if ($verifiedOnly) {
            if ($hasIsVerified) {
                $baseWhere[] = "i.is_verified = 1 AND LOWER(COALESCE(i.status, '')) != 'draft'";
            } else {
                $baseWhere[] = "LOWER(COALESCE(i.status, '')) != 'draft'";
            }
        }
        $baseWhereSql = implode(' AND ', $baseWhere);

        foreach (Connection::fetchAll(
            $conn,
            "SELECT LOWER(i.status) AS st, COUNT(*) AS cnt, COALESCE(SUM(i.total_amount), 0) AS tot
             FROM erp_invoices i
             WHERE {$baseWhereSql}
             GROUP BY LOWER(i.status)"
        ) as $b) {
            $st = (string)$b['st'];
            $buckets['all']['count'] += (int)$b['cnt'];
            $buckets['all']['total'] += (float)$b['tot'];
            if (isset($buckets[$st])) {
                $buckets[$st]['count'] = (int)$b['cnt'];
                $buckets[$st]['total'] = (float)$b['tot'];
            }
        }

        $where = $baseWhere;
        $types = '';
        $params = [];
        $bNorm = strtolower(trim($bucket));
        if ($bNorm !== '' && $bNorm !== 'all') {
            $where[] = 'LOWER(i.status) = ?';
            $params[] = $bNorm;
            $types .= 's';
        }
        if (trim($q) !== '') {
            $like = '%' . trim($q) . '%';
            if ($hasMtTrackCol) {
                $where[] = '(i.invoice_no LIKE ? OR c.customer_name LIKE ? OR mt.account_name LIKE ? OR i.source_so_code LIKE ? OR mt.tracking_number LIKE ? OR mt.delivery_status LIKE ?)';
                array_push($params, $like, $like, $like, $like, $like, $like);
                $types .= 'ssssss';
            } elseif ($hasMainTrackerJoin) {
                $where[] = '(i.invoice_no LIKE ? OR c.customer_name LIKE ? OR mt.account_name LIKE ? OR i.source_so_code LIKE ? OR mt.delivery_status LIKE ?)';
                array_push($params, $like, $like, $like, $like, $like);
                $types .= 'sssss';
            } else {
                $where[] = '(i.invoice_no LIKE ? OR c.customer_name LIKE ? OR i.source_so_code LIKE ?)';
                array_push($params, $like, $like, $like);
                $types .= 'sss';
            }
        }

        $extraCols = [];
        $extraCols[] = $hasIsVerified ? 'i.is_verified' : '1 AS is_verified';
        $extraCols[] = $hasTerms ? 'i.payment_terms' : "'Due on receipt' AS payment_terms";
        $extraCols[] = $hasDocNote ? 'i.document_note' : "'' AS document_note";
        $extraCols[] = $hasDiscRate ? 'i.discount_rate' : '0 AS discount_rate';
        $extraCols[] = $hasBalCols ? 'i.amount_paid, i.credit_applied, i.balance_due, i.payment_method, i.paid_at, i.main_tracker_id' : "0.00 AS amount_paid, 0.00 AS credit_applied, CASE WHEN LOWER(i.status)='unpaid' THEN i.total_amount ELSE 0.00 END AS balance_due, NULL AS payment_method, NULL AS paid_at, NULL AS main_tracker_id";
        $extraCols[] = $hasPayVerified ? 'i.payment_verified_by, i.payment_verified_by_name, i.payment_verified_at' : 'NULL AS payment_verified_by, NULL AS payment_verified_by_name, NULL AS payment_verified_at';
        $extraCols[] = $hasCancelCols ? 'i.cancelled_by_name, i.cancelled_at, i.cancellation_reason' : "NULL AS cancelled_by_name, NULL AS cancelled_at, NULL AS cancellation_reason";
        $extraSelect = implode(', ', $extraCols);
        $custNameExpr = $hasMainTrackerJoin
            ? "COALESCE(NULLIF(TRIM(c.customer_name), ''), NULLIF(TRIM(mt.account_name), ''), 'Unknown')"
            : "COALESCE(NULLIF(TRIM(c.customer_name), ''), 'Unknown')";
        $mtJoinSql = $hasMainTrackerJoin ? 'LEFT JOIN mgp_maintracker mt ON mt.mgptracker_id = i.main_tracker_id' : '';
        $mtPayStatExpr = $hasMainTrackerJoin ? "COALESCE(mt.payment_status, '') AS tracker_payment_status" : "'' AS tracker_payment_status";
        $mtDelivExpr = $hasMainTrackerJoin ? "COALESCE(mt.delivery_status, '') AS delivery_status" : "'' AS delivery_status";
        $mtTrackExpr = $hasMtTrackCol ? "COALESCE(mt.tracking_number, '') AS tracking_number" : "'' AS tracking_number";

        $whereSql = 'WHERE ' . implode(' AND ', $where);
        $rows = Connection::fetchAll(
            $conn,
            "SELECT i.erp_invoice_id AS invoice_id, i.invoice_no, i.customer_id,
                    {$custNameExpr} AS customer_name,
                    COALESCE(c.customer_email, '') AS customer_email,
                    i.source_so_id, i.source_so_code, i.invoice_date, i.due_date,
                    i.subtotal, i.discount_amount, i.total_amount, i.status, {$extraSelect},
                    {$mtPayStatExpr}, {$mtDelivExpr}, {$mtTrackExpr},
                    so.verified_by_name, so.verified_at,
                    COALESCE(so.cancel_request_status, '') AS cancel_request_status
             FROM erp_invoices i
             LEFT JOIN customer c ON i.customer_id = c.customer_id
             {$mtJoinSql}
             LEFT JOIN erp_sales_orders so ON i.source_so_id = so.so_header_id
             {$whereSql}
             ORDER BY i.invoice_date DESC, i.erp_invoice_id DESC",
            $types,
            $params
        );

        // Batch detect ERP item rows & uploaded legacy invoice PDFs so Tracker uploads keep their original PDF
        $invIds = [];
        $candNos = [];
        foreach ($rows as $rowItem) {
            $eid = (int)$rowItem['invoice_id'];
            $invIds[] = $eid;
            $rawNo = trim((string)($rowItem['invoice_no'] ?? ''));
            $normNo = self::normalizeInvoiceNoKey($rawNo);
            if ($rawNo !== '') {
                $candNos[$rawNo] = true;
            }
            if ($normNo !== '') {
                $candNos[$normNo] = true;
                $candNos['#' . $normNo] = true;
            }
        }

        $erpItemsSet = [];
        if (!empty($invIds) && Connection::tableExists($conn, 'erp_invoice_items')) {
            foreach (array_chunk($invIds, 500) as $idChunk) {
                $idPh = implode(', ', array_fill(0, count($idChunk), '?'));
                foreach (Connection::fetchAll(
                    $conn,
                    "SELECT DISTINCT erp_invoice_id FROM erp_invoice_items WHERE erp_invoice_id IN ({$idPh})",
                    str_repeat('i', count($idChunk)),
                    $idChunk
                ) as $itemRow) {
                    $erpItemsSet[(int)$itemRow['erp_invoice_id']] = true;
                }
            }
        }

        $legacyByCustAndNo = [];
        $legacyByNo = [];
        if (!empty($candNos) && Connection::tableExists($conn, 'invoice')) {
            foreach (array_chunk(array_keys($candNos), 500) as $noChunk) {
                $noPh = implode(', ', array_fill(0, count($noChunk), '?'));
                foreach (Connection::fetchAll(
                    $conn,
                    "SELECT invoice_id, customerID, invoice_no
                     FROM invoice
                     WHERE (is_deleted = 0 OR is_deleted IS NULL)
                       AND invoice_file IS NOT NULL AND TRIM(invoice_file) != ''
                       AND invoice_no IN ({$noPh})
                     ORDER BY invoice_id DESC",
                    str_repeat('s', count($noChunk)),
                    $noChunk
                ) as $leg) {
                    $k = self::normalizeInvoiceNoKey((string)($leg['invoice_no'] ?? ''));
                    if ($k === '') {
                        continue;
                    }
                    $ck = (int)($leg['customerID'] ?? 0) . '|' . $k;
                    $legId = (int)$leg['invoice_id'];
                    if (!isset($legacyByCustAndNo[$ck]) || $legId > $legacyByCustAndNo[$ck]) {
                        $legacyByCustAndNo[$ck] = $legId;
                    }
                    if (!isset($legacyByNo[$k]) || $legId > $legacyByNo[$k]) {
                        $legacyByNo[$k] = $legId;
                    }
                }
            }
        }

        $erpCustomSet = [];
        if (!empty($invIds) && Connection::tableExists($conn, 'erp_document_settings')) {
            foreach (array_chunk($invIds, 500) as $idChunk) {
                $idPh = implode(', ', array_fill(0, count($idChunk), '?'));
                foreach (Connection::fetchAll(
                    $conn,
                    "SELECT doc_id FROM erp_document_settings WHERE scope_type = 'document' AND doc_type = 'inv' AND doc_id IN ({$idPh})",
                    str_repeat('i', count($idChunk)),
                    $idChunk
                ) as $cRow) {
                    $erpCustomSet[(int)$cRow['doc_id']] = true;
                }
            }
        }

        foreach ($rows as &$r) {
            $invId = (int)$r['invoice_id'];
            $trackerId = (int)($r['main_tracker_id'] ?? 0);
            $hasOwnItems = !empty($erpItemsSet[$invId]) || !empty($r['source_so_id']);
            $hasCustomSettings = !empty($erpCustomSet[$invId]);
            $k = self::normalizeInvoiceNoKey((string)($r['invoice_no'] ?? ''));
            $ck = (int)($r['customer_id'] ?? 0) . '|' . $k;
            $legacyId = $legacyByCustAndNo[$ck] ?? ($legacyByNo[$k] ?? 0);

            $r['tracker_id'] = $trackerId;
            $r['tracker_url'] = $trackerId > 0
                ? ('/trackers?tab=all&q=' . urlencode((string)$r['invoice_no']))
                : '';
            $r['is_tracker_origin'] = ($trackerId > 0 && !$hasOwnItems) ? 1 : 0;
            $r['has_own_items'] = $hasOwnItems ? 1 : 0;
            $r['has_custom_settings'] = $hasCustomSettings ? 1 : 0;
            $r['legacy_invoice_id'] = $legacyId;
            $r['legacy_pdf_url'] = $legacyId > 0
                ? ('/table_settings/download_invoice.php?invoice_id=' . $legacyId . '&inline=1')
                : '';
            $r['tracker_payment_status'] = InvoiceSyncService::canonicalizePaidAlias((string)($r['tracker_payment_status'] ?? ''));
            $r['tracker_status'] = $r['tracker_payment_status'];

            if (!$hasOwnItems && !$hasCustomSettings && $legacyId > 0) {
                $base = '/table_settings/download_invoice.php?invoice_id=' . $legacyId;
                $r['view_url'] = $base . '&inline=1';
                $r['download_url'] = $base;
            } else {
                $r['view_url'] = '/table_settings/erp_so_pdf.php?type=inv&id=' . $invId;
                $r['download_url'] = '/table_settings/erp_so_pdf.php?type=inv&id=' . $invId . '&download=1';
            }
        }
        unset($r);

        return ['buckets' => $buckets, 'rows' => $rows];
    }

    public static function getInvoiceDetail(mysqli $conn, int $id, bool $verifiedOnly = false): ?array
    {
        InvoiceSyncService::ensureAccountingSchema($conn);
        if (!Connection::tableExists($conn, 'erp_invoices')) {
            return null;
        }
        $hasIsVerified = Connection::columnExists($conn, 'erp_invoices', 'is_verified');
        $hasTerms = Connection::columnExists($conn, 'erp_invoices', 'payment_terms');
        $hasDocNote = Connection::columnExists($conn, 'erp_invoices', 'document_note');
        $hasDiscRate = Connection::columnExists($conn, 'erp_invoices', 'discount_rate');
        $hasBalCols = Connection::columnExists($conn, 'erp_invoices', 'balance_due');
        $hasPayVerified = Connection::columnExists($conn, 'erp_invoices', 'payment_verified_by');
        $hasCancelCols = Connection::columnExists($conn, 'erp_invoices', 'cancellation_reason');
        $hasCustAddr = Connection::columnExists($conn, 'customer', 'address');
        $hasCustBilling = Connection::columnExists($conn, 'customer', 'billing_address');
        $hasCustShipping = Connection::columnExists($conn, 'customer', 'shipping_address');
        $hasMainTrackerJoin = Connection::columnExists($conn, 'erp_invoices', 'main_tracker_id')
            && Connection::tableExists($conn, 'mgp_maintracker');
        $hasMtTrackCol = $hasMainTrackerJoin
            && Connection::columnExists($conn, 'mgp_maintracker', 'tracking_number');

        $custFallbackAddr = $hasCustAddr ? 'COALESCE(c.address, "")' : "''";
        $billingCol = $hasCustBilling ? 'c.billing_address' : "{$custFallbackAddr} AS billing_address";
        $shippingCol = $hasCustShipping ? 'c.shipping_address' : "{$custFallbackAddr} AS shipping_address";
        $custNameExpr = $hasMainTrackerJoin
            ? "COALESCE(NULLIF(TRIM(c.customer_name), ''), NULLIF(TRIM(mt.account_name), ''), 'Unknown')"
            : "COALESCE(NULLIF(TRIM(c.customer_name), ''), 'Unknown')";
        $mtJoinSql = $hasMainTrackerJoin ? 'LEFT JOIN mgp_maintracker mt ON mt.mgptracker_id = i.main_tracker_id' : '';
        $mtPayStatExpr = $hasMainTrackerJoin ? "COALESCE(mt.payment_status, '') AS tracker_payment_status" : "'' AS tracker_payment_status";
        $mtDelivExpr = $hasMainTrackerJoin ? "COALESCE(mt.delivery_status, '') AS delivery_status" : "'' AS delivery_status";
        $mtTrackExpr = $hasMtTrackCol ? "COALESCE(mt.tracking_number, '') AS tracking_number" : "'' AS tracking_number";

        $extraSelect = implode(', ', [
            $hasIsVerified ? 'i.is_verified' : '1 AS is_verified',
            $hasTerms ? 'i.payment_terms' : "'Due on receipt' AS payment_terms",
            $hasDocNote ? 'i.document_note' : "'' AS document_note",
            $hasDiscRate ? 'i.discount_rate' : '0 AS discount_rate',
            $hasBalCols ? 'i.amount_paid, i.credit_applied, i.balance_due, i.payment_method, i.paid_at, i.main_tracker_id' : "0.00 AS amount_paid, 0.00 AS credit_applied, CASE WHEN LOWER(i.status)='unpaid' THEN i.total_amount ELSE 0.00 END AS balance_due, NULL AS payment_method, NULL AS paid_at, NULL AS main_tracker_id",
            $hasPayVerified ? 'i.payment_verified_by, i.payment_verified_by_name, i.payment_verified_at' : 'NULL AS payment_verified_by, NULL AS payment_verified_by_name, NULL AS payment_verified_at',
            $hasCancelCols ? 'i.cancelled_by_name, i.cancelled_at, i.cancellation_reason' : "NULL AS cancelled_by_name, NULL AS cancelled_at, NULL AS cancellation_reason",
        ]);

        $inv = Connection::fetchOne(
            $conn,
            "SELECT i.erp_invoice_id AS invoice_id, i.erp_invoice_id, i.invoice_no, i.customer_id,
                    {$custNameExpr} AS customer_name,
                    COALESCE(c.customer_email, '') AS customer_email,
                    {$billingCol}, {$shippingCol},
                    i.source_so_id, i.source_so_code, i.invoice_date, i.due_date,
                    i.subtotal, i.discount_amount, i.total_amount, i.status, {$extraSelect},
                    {$mtPayStatExpr}, {$mtDelivExpr}, {$mtTrackExpr},
                    so.verified_by_name, so.verified_at,
                    COALESCE(so.cancel_request_status, '') AS cancel_request_status,
                    COALESCE(so.cancel_request_reason, '') AS cancel_request_reason
             FROM erp_invoices i
             LEFT JOIN customer c ON i.customer_id = c.customer_id
             {$mtJoinSql}
             LEFT JOIN erp_sales_orders so ON i.source_so_id = so.so_header_id
             WHERE i.erp_invoice_id = ? LIMIT 1",
            'i',
            [$id]
        );
        if (!$inv) {
            return null;
        }
        if ($verifiedOnly && ((int)($inv['is_verified'] ?? 1) !== 1 || strtolower((string)$inv['status']) === 'draft')) {
            throw new \RuntimeException('This invoice has not been verified yet.', 403);
        }

        $items = [];
        if (Connection::tableExists($conn, 'erp_invoice_items')) {
            $items = Connection::fetchAll($conn, 'SELECT * FROM erp_invoice_items WHERE erp_invoice_id = ? ORDER BY inv_item_id ASC', 'i', [$id]);
        }
        if (empty($items) && !empty($inv['source_so_id']) && Connection::tableExists($conn, 'erp_sales_order_items')) {
            $items = Connection::fetchAll($conn, 'SELECT * FROM erp_sales_order_items WHERE so_header_id = ? ORDER BY so_item_id ASC', 'i', [(int)$inv['source_so_id']]);
        }

        $hasOwnItems = !empty($items);
        $legacyRec = LegacyInvoicePdfParserService::resolveLegacyInvoiceRecord(
            $conn,
            (string)($inv['invoice_no'] ?? ''),
            (int)($inv['customer_id'] ?? 0)
        );
        $legacyId = $legacyRec ? (int)$legacyRec['invoice_id'] : 0;
        $hasCustomSettings = false;
        if (Connection::tableExists($conn, 'erp_document_settings')) {
            $customRow = Connection::fetchOne(
                $conn,
                "SELECT setting_id FROM erp_document_settings WHERE scope_type = 'document' AND doc_type = 'inv' AND doc_id = ? LIMIT 1",
                'i',
                [$id]
            );
            $hasCustomSettings = (bool)$customRow;
        }

        if (empty($items) && (float)($inv['total_amount'] ?? 0) > 0) {
            $fallbackAmt = round((float)$inv['total_amount'], 2);
            $items = [[
                'inv_item_id'  => 0,
                'product_id'   => null,
                'sku'          => '',
                'description'  => 'Tracker Invoice ' . (string)$inv['invoice_no'],
                'pack_qty'     => 1,
                'qty'          => 1,
                'unit_price'   => $fallbackAmt,
                'discount_pct' => 0,
                'line_total'   => $fallbackAmt,
                'location'     => 'MAIN WAREHOUSE',
            ]];
        }
        $inv['items'] = $items;

        $inv['credit_applications'] = [];
        if (Connection::tableExists($conn, 'erp_credit_memo_applications')) {
            $inv['credit_applications'] = Connection::fetchAll(
                $conn,
                "SELECT a.*, cm.credit_no, cm.reason, cm.date AS credit_date
                 FROM erp_credit_memo_applications a
                 LEFT JOIN credit_memo cm ON cm.creditmemo_id = a.creditmemo_id
                 WHERE a.erp_invoice_id = ?
                 ORDER BY a.app_id DESC",
                'i',
                [$id]
            );
        }
        $inv['available_store_credits'] = CreditMemoService::listCustomerAvailableCredits($conn, (int)$inv['customer_id']);
        $trackerId = (int)($inv['main_tracker_id'] ?? 0);
        if ($trackerId <= 0 && Connection::tableExists($conn, 'mgp_maintracker') && Connection::columnExists($conn, 'mgp_maintracker', 'erp_invoice_id')) {
            $mtCols = $hasMtTrackCol ? 'mgptracker_id, delivery_status, tracking_number' : 'mgptracker_id, delivery_status';
            $mtMatch = Connection::fetchOne(
                $conn,
                "SELECT {$mtCols} FROM mgp_maintracker WHERE (is_deleted = 0 OR is_deleted IS NULL) AND erp_invoice_id = ? ORDER BY mgptracker_id DESC LIMIT 1",
                'i',
                [$id]
            );
            if ($mtMatch) {
                $trackerId = (int)$mtMatch['mgptracker_id'];
                if (trim((string)($inv['delivery_status'] ?? '')) === '') {
                    $inv['delivery_status'] = (string)($mtMatch['delivery_status'] ?? '');
                }
                if ($hasMtTrackCol && trim((string)($inv['tracking_number'] ?? '')) === '') {
                    $inv['tracking_number'] = (string)($mtMatch['tracking_number'] ?? '');
                }
            }
        }
        $inv['delivery_status'] = (string)($inv['delivery_status'] ?? '');
        $inv['tracking_number'] = (string)($inv['tracking_number'] ?? '');
        $inv['tracker_payment_status'] = InvoiceSyncService::canonicalizePaidAlias((string)($inv['tracker_payment_status'] ?? ''));
        $inv['tracker_id'] = $trackerId;
        $inv['tracker_url'] = $trackerId > 0
            ? ('/trackers?tab=all&q=' . urlencode((string)$inv['invoice_no']))
            : '';
        $inv['legacy_invoice_id'] = $legacyId;
        $inv['has_own_items'] = $hasOwnItems ? 1 : 0;
        $inv['has_custom_settings'] = $hasCustomSettings ? 1 : 0;
        $inv['legacy_pdf_url'] = $legacyId > 0
            ? ('/table_settings/download_invoice.php?invoice_id=' . $legacyId . '&inline=1')
            : '';
        $inv['is_legacy_invoice'] = $legacyId > 0 ? 1 : 0;
        $inv['is_tracker_origin'] = ($trackerId > 0 && !$hasOwnItems) ? 1 : 0;
        if (!$hasOwnItems && !$hasCustomSettings && $legacyId > 0) {
            $base = '/table_settings/download_invoice.php?invoice_id=' . $legacyId;
            $inv['view_url'] = $base . '&inline=1';
            $inv['download_url'] = $base;
        } else {
            $inv['view_url'] = '/table_settings/erp_so_pdf.php?type=inv&id=' . $id;
            $inv['download_url'] = '/table_settings/erp_so_pdf.php?type=inv&id=' . $id . '&download=1';
        }

        return $inv;
    }

    /**
     * Parses the attached legacy PDF for an ERP invoice into editable draft fields
     * for review before committing into `erp_invoice_items`.
     */
    public static function parseLegacyInvoicePdf(mysqli $conn, int $erpInvoiceId): array
    {
        $inv = self::getInvoiceDetail($conn, $erpInvoiceId, false);
        if (!$inv) {
            throw new \RuntimeException('Invoice not found.', 404);
        }

        $legacyRec = LegacyInvoicePdfParserService::resolveLegacyInvoiceRecord(
            $conn,
            (string)($inv['invoice_no'] ?? ''),
            (int)($inv['customer_id'] ?? 0)
        );
        if (!$legacyRec) {
            throw new \RuntimeException('No legacy PDF file is attached to this invoice.', 404);
        }

        $warnings = [];
        $parsed = [
            'invoice_no'     => (string)$inv['invoice_no'],
            'invoice_date'   => (string)($inv['invoice_date'] ?? ''),
            'due_date'       => (string)($inv['due_date'] ?? ''),
            'payment_terms'  => (string)($inv['payment_terms'] ?? 'Due on receipt'),
            'sent_date'      => '',
            'source_so_code' => (string)($inv['source_so_code'] ?? ''),
            'amount_due'     => (float)($inv['balance_due'] ?? $inv['total_amount'] ?? 0),
            'subtotal'       => (float)($inv['subtotal'] ?? $inv['total_amount'] ?? 0),
            'total'          => (float)($inv['total_amount'] ?? 0),
            'items_sum'      => 0.0,
            'items'          => [],
            'warnings'       => [],
            'has_text'       => false,
        ];

        if (!empty($legacyRec['file_path']) && is_file((string)$legacyRec['file_path'])) {
            try {
                $parsed = LegacyInvoicePdfParserService::parsePdfFile((string)$legacyRec['file_path']);
                $warnings = is_array($parsed['warnings'] ?? null) ? $parsed['warnings'] : [];
            } catch (\Throwable $e) {
                $warnings[] = 'Could not automatically parse PDF text: ' . $e->getMessage() . ' You can still enter line items manually below.';
            }
        } else {
            $warnings[] = 'The legacy PDF file could not be located on disk. You can still enter line items manually below.';
        }

        if (empty($parsed['items']) && !empty($inv['has_own_items']) && !empty($inv['items'])) {
            $parsed['items'] = $inv['items'];
        }

        $erpTotal = round((float)($inv['total_amount'] ?? 0), 2);
        $parsedTotal = isset($parsed['total']) && $parsed['total'] !== null ? round((float)$parsed['total'], 2) : null;
        $itemsSum = round((float)($parsed['items_sum'] ?? 0), 2);
        $variance = $parsedTotal !== null ? round($itemsSum - $erpTotal, 2) : null;
        if (!empty($parsed['items']) && $erpTotal > 0 && abs($itemsSum - $erpTotal) > 0.05) {
            $warnings[] = sprintf(
                'Parsed items total ($%s) differs from current invoice record ($%s). Review before saving.',
                number_format($itemsSum, 2),
                number_format($erpTotal, 2)
            );
        }

        $invStatusUpper = strtoupper(trim((string)($inv['status'] ?? '')));
        $mtStatusUpper = strtoupper(trim((string)($inv['tracker_payment_status'] ?? '')));
        $effectivePaid = InvoiceSyncService::isPaidOrCollectedStatus($invStatusUpper)
            || InvoiceSyncService::isPaidOrCollectedStatus($mtStatusUpper);

        return [
            'erp_invoice_id'         => $erpInvoiceId,
            'invoice_no'             => (string)$inv['invoice_no'],
            'legacy_invoice_id'      => (int)$legacyRec['invoice_id'],
            'legacy_pdf_url'         => '/table_settings/download_invoice.php?invoice_id=' . (int)$legacyRec['invoice_id'] . '&inline=1',
            'erp_total'              => $erpTotal,
            'erp_status'             => (string)($inv['status'] ?? 'Unpaid'),
            'tracker_payment_status' => (string)($inv['tracker_payment_status'] ?? ''),
            'effective_status'       => $effectivePaid ? 'Paid' : ((strcasecmp((string)($inv['status'] ?? ''), 'Cancelled') === 0) ? 'Cancelled' : 'Unpaid'),
            'can_verify_paid'        => RoleGuard::canVerifyInvoicePayment(),
            'invoice_date'           => (string)($parsed['invoice_date'] ?: ($inv['invoice_date'] ?? date('Y-m-d'))),
            'payment_terms'          => (string)($parsed['payment_terms'] ?: ($inv['payment_terms'] ?? 'Due on receipt')),
            'source_so_code'         => (string)($parsed['source_so_code'] ?: ($inv['source_so_code'] ?? '')),
            'document_note'          => (string)($inv['document_note'] ?? ''),
            'parsed'                 => $parsed,
            'variance'               => $variance,
            'warnings'               => array_values(array_unique($warnings)),
            'has_own_items'          => !empty($inv['has_own_items']),
        ];
    }

    /**
     * Commits reviewed legacy PDF line items & metadata into `erp_invoices` / `erp_invoice_items`
     * while preserving the original uploaded PDF and keeping Paid/Pending status synced across
     * Main Tracker, Process Tracker, and the legacy `invoice` table.
     */
    public static function importLegacyInvoiceData(mysqli $conn, int $erpInvoiceId, array $input): array
    {
        InvoiceSyncService::ensureAccountingSchema($conn);
        if ($erpInvoiceId <= 0) {
            throw new \InvalidArgumentException('Invalid invoice ID.');
        }

        $existing = Connection::fetchOne($conn, 'SELECT * FROM erp_invoices WHERE erp_invoice_id = ? LIMIT 1', 'i', [$erpInvoiceId]);
        if (!$existing) {
            throw new \RuntimeException('Invoice not found.', 404);
        }

        $rawItems = is_array($input['items'] ?? null) ? $input['items'] : [];
        $items = array_values(array_filter($rawItems, static fn($it): bool => is_array($it) && trim((string)($it['description'] ?? '')) !== ''));
        if (empty($items)) {
            throw new \InvalidArgumentException('Please include at least one line item before saving.');
        }

        $canVerifyPaid = RoleGuard::canVerifyInvoicePayment();
        $existingStatus = (string)($existing['status'] ?? 'Unpaid');
        $requestedStatusRaw = trim((string)($input['status'] ?? ''));
        if ($requestedStatusRaw !== '') {
            if (strcasecmp($requestedStatusRaw, 'Pending') === 0 || strcasecmp($requestedStatusRaw, 'Unpaid') === 0) {
                $targetStatus = 'Unpaid';
            } elseif (strcasecmp($requestedStatusRaw, 'Paid') === 0) {
                $targetStatus = 'Paid';
            } else {
                $targetStatus = $existingStatus;
            }
        } else {
            $targetStatus = $existingStatus;
        }

        $wasPaid = strcasecmp($existingStatus, 'Paid') === 0;
        if (($wasPaid || strcasecmp($targetStatus, 'Paid') === 0) && strcasecmp($existingStatus, $targetStatus) !== 0 && !$canVerifyPaid) {
            throw new \RuntimeException('Only Accounting and Admin can change an invoice status between Paid and Pending/Unpaid.', 403);
        }
        if ($wasPaid && !$canVerifyPaid) {
            throw new \RuntimeException('Paid invoices can only be modified by Accounting or Admin.', 403);
        }

        $sourceSoCode = array_key_exists('source_so_code', $input)
            ? mb_substr(trim((string)$input['source_so_code']), 0, 80)
            : (string)($existing['source_so_code'] ?? '');

        $savePayload = [
            'erp_invoice_id' => $erpInvoiceId,
            'customer_id'    => (int)$existing['customer_id'],
            'invoice_date'   => (string)($input['invoice_date'] ?? $existing['invoice_date'] ?? date('Y-m-d')),
            'payment_terms'  => (string)($input['payment_terms'] ?? $existing['payment_terms'] ?? 'Due on receipt'),
            'due_date'       => (string)($input['due_date'] ?? ''),
            'discount_rate'  => (float)($input['discount_rate'] ?? $existing['discount_rate'] ?? 0),
            'document_note'  => array_key_exists('document_note', $input)
                ? (string)$input['document_note']
                : (string)($existing['document_note'] ?? ''),
            'status'         => $targetStatus,
            'is_verified'    => (int)($existing['is_verified'] ?? 1),
            'items'          => $items,
        ];

        $updated = self::saveInvoice($conn, $savePayload);

        if ($sourceSoCode !== '' && Connection::columnExists($conn, 'erp_invoices', 'source_so_code')) {
            Connection::execute(
                $conn,
                'UPDATE erp_invoices SET source_so_code = ? WHERE erp_invoice_id = ?',
                'si',
                [$sourceSoCode, $erpInvoiceId]
            );
        }

        $actorName = trim((string)($_SESSION['full_name'] ?? $_SESSION['username'] ?? 'User')) ?: 'User';
        $invNo = (string)($existing['invoice_no'] ?? ('#' . $erpInvoiceId));
        AuditLogService::writeActivity(
            $conn,
            "{$actorName} imported legacy invoice {$invNo} into editable ERP format (" . count($items) . " items, status: {$targetStatus}).",
            'Invoice'
        );

        return self::getInvoiceDetail($conn, $erpInvoiceId, false) ?: $updated;
    }

    public static function saveInvoice(mysqli $conn, array $input): array
    {
        InvoiceSyncService::ensureAccountingSchema($conn);
        if (!Connection::tableExists($conn, 'erp_invoices')) {
            throw new \RuntimeException('ERP tables are not initialized.');
        }

        $id = (int)($input['erp_invoice_id'] ?? $input['invoice_id'] ?? 0);
        $customerId = (int)($input['customer_id'] ?? 0);
        if ($customerId <= 0) {
            throw new \InvalidArgumentException('Please select a Customer.');
        }

        $custCheck = Connection::fetchOne(
            $conn,
            'SELECT customer_id FROM customer WHERE customer_id = ? AND (is_deleted = 0 OR is_deleted IS NULL) LIMIT 1',
            'i',
            [$customerId]
        );
        if (!$custCheck) {
            throw new \InvalidArgumentException('Selected customer does not exist or is archived.');
        }

        $rawItems = is_array($input['items'] ?? null) ? $input['items'] : [];
        $items = array_values(array_filter($rawItems, static fn($it): bool => is_array($it) && trim((string)($it['description'] ?? '')) !== ''));
        $discRate = min(100.0, max(0.0, (float)($input['discount_rate'] ?? 0)));
        if ($id <= 0 && empty($items)) {
            throw new \InvalidArgumentException('At least one invoice line item is required.');
        }
        if (!empty($items)) {
            $calc = ErpDirectoryService::computeTotals($items, $discRate);
        } else {
            $persistedItems = Connection::tableExists($conn, 'erp_invoice_items')
                ? Connection::fetchAll($conn, 'SELECT qty, unit_price, discount_pct, description FROM erp_invoice_items WHERE erp_invoice_id = ?', 'i', [$id])
                : [];
            if (empty($persistedItems)) {
                throw new \InvalidArgumentException('At least one invoice line item is required.');
            }
            $calc = ErpDirectoryService::computeTotals($persistedItems, $discRate);
        }

        $invoiceDate = preg_match('/^\d{4}-\d{2}-\d{2}$/', (string)($input['invoice_date'] ?? '')) ? (string)$input['invoice_date'] : date('Y-m-d');
        $terms = trim((string)($input['payment_terms'] ?? 'Due on receipt')) ?: 'Due on receipt';
        $dueMeta = InvoiceSyncService::resolveTermsAndDueDate($invoiceDate, $terms);
        $dueDate = preg_match('/^\d{4}-\d{2}-\d{2}$/', (string)($input['due_date'] ?? '')) ? (string)$input['due_date'] : $dueMeta['due_date'];
        $allowedStatuses = ['Draft', 'Unpaid', 'Paid', 'Cancelled'];
        $status = in_array((string)($input['status'] ?? 'Unpaid'), $allowedStatuses, true) ? (string)$input['status'] : 'Unpaid';
        $docNote = trim((string)($input['document_note'] ?? ''));
        $isVerified = ($status === 'Draft') ? 0 : (isset($input['is_verified']) ? ((int)$input['is_verified'] ? 1 : 0) : 1);
        $userId = (int)($_SESSION['user_id'] ?? 0);
        $actorName = trim((string)($_SESSION['full_name'] ?? $_SESSION['username'] ?? 'User')) ?: 'User';
        $canVerifyPaid = RoleGuard::canVerifyInvoicePayment();

        if ($id <= 0 && $status === 'Paid' && !$canVerifyPaid) {
            throw new \RuntimeException('Only Accounting and Admin can mark or verify an invoice as Paid.', 403);
        }

        if ($id > 0 && $status === 'Cancelled') {
            $cancelCheck = Connection::fetchOne($conn, 'SELECT status FROM erp_invoices WHERE erp_invoice_id = ? LIMIT 1', 'i', [$id]);
            if ($cancelCheck && strcasecmp((string)($cancelCheck['status'] ?? ''), 'Paid') === 0 && !$canVerifyPaid) {
                throw new \RuntimeException('Only Accounting and Admin can modify or revert a Paid invoice.', 403);
            }
            $reason = trim((string)($input['cancellation_reason'] ?? 'Cancelled from Invoice editor'));
            InvoiceSyncService::syncInvoiceCancellation($conn, $id, $reason, ['id' => $userId, 'name' => $actorName]);
            return self::getInvoiceDetail($conn, $id, false) ?: [];
        }

        $hasInvExt = Connection::columnExists($conn, 'erp_invoices', 'is_verified');
        $hasInvItems = Connection::tableExists($conn, 'erp_invoice_items');
        $hasBalCol = Connection::columnExists($conn, 'erp_invoices', 'balance_due');
        $hasPayVerifiedCols = Connection::columnExists($conn, 'erp_invoices', 'payment_verified_by');
        $invNo = '';

        $conn->begin_transaction();
        try {
            if ($id <= 0) {
                $invNo = 'TMP-' . bin2hex(random_bytes(4));
                $initPaid = ($status === 'Paid') ? $calc['total'] : 0.0;
                $initBal = ($status === 'Unpaid') ? $calc['total'] : 0.0;
                if ($hasInvExt) {
                    $verifiedAt = $isVerified ? date('Y-m-d H:i:s') : null;
                    $verifiedBy = $isVerified ? $userId : null;
                    if ($hasBalCol) {
                        $id = Connection::insert(
                            $conn,
                            'INSERT INTO erp_invoices
                                (invoice_no, customer_id, invoice_date, due_date, payment_terms, subtotal, discount_rate, discount_amount, total_amount, amount_paid, credit_applied, balance_due, status, document_note, is_verified, verified_by, verified_at, created_by)
                             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 0.00, ?, ?, ?, ?, ?, ?, ?)',
                            'sisssddddddssiisi',
                            [
                                $invNo,
                                $customerId,
                                $invoiceDate,
                                $dueDate,
                                $terms,
                                $calc['subtotal'],
                                $discRate,
                                $calc['discAmt'],
                                $calc['total'],
                                $initPaid,
                                $initBal,
                                $status,
                                $docNote,
                                $isVerified,
                                $verifiedBy,
                                $verifiedAt,
                                $userId,
                            ]
                        );
                        $invNo = 'CINV-' . (1000 + $id);
                        Connection::execute($conn, 'UPDATE erp_invoices SET invoice_no = ? WHERE erp_invoice_id = ?', 'si', [$invNo, $id]);
                        if ($status === 'Paid' && $canVerifyPaid) {
                            $payMethod = trim((string)($input['payment_method'] ?? '')) ?: 'Verified Paid';
                            if ($hasPayVerifiedCols) {
                                Connection::execute(
                                    $conn,
                                    'UPDATE erp_invoices SET payment_method = ?, paid_at = NOW(), payment_verified_by = ?, payment_verified_by_name = ?, payment_verified_at = NOW() WHERE erp_invoice_id = ?',
                                    'sisi',
                                    [$payMethod, $userId > 0 ? $userId : null, $actorName, $id]
                                );
                            } else {
                                Connection::execute(
                                    $conn,
                                    'UPDATE erp_invoices SET payment_method = ?, paid_at = NOW() WHERE erp_invoice_id = ?',
                                    'si',
                                    [$payMethod, $id]
                                );
                            }
                        }
                    } else {
                        $id = Connection::insert(
                            $conn,
                            'INSERT INTO erp_invoices
                                (invoice_no, customer_id, invoice_date, due_date, payment_terms, subtotal, discount_rate, discount_amount, total_amount, status, document_note, is_verified, verified_by, verified_at, created_by)
                             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)',
                            'sisssddddssiisi',
                            [
                                $invNo,
                                $customerId,
                                $invoiceDate,
                                $dueDate,
                                $terms,
                                $calc['subtotal'],
                                $discRate,
                                $calc['discAmt'],
                                $calc['total'],
                                $status,
                                $docNote,
                                $isVerified,
                                $verifiedBy,
                                $verifiedAt,
                                $userId,
                            ]
                        );
                        $invNo = 'CINV-' . (1000 + $id);
                        Connection::execute($conn, 'UPDATE erp_invoices SET invoice_no = ? WHERE erp_invoice_id = ?', 'si', [$invNo, $id]);
                    }
                } else {
                    $id = Connection::insert(
                        $conn,
                        'INSERT INTO erp_invoices (invoice_no, customer_id, invoice_date, due_date, subtotal, discount_amount, total_amount, status, created_by)
                         VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)',
                        'sissdddsi',
                        [$invNo, $customerId, $invoiceDate, $dueDate, $calc['subtotal'], $calc['discAmt'], $calc['total'], $status, $userId]
                    );
                    $invNo = 'CINV-' . (1000 + $id);
                    Connection::execute($conn, 'UPDATE erp_invoices SET invoice_no = ? WHERE erp_invoice_id = ?', 'si', [$invNo, $id]);
                }
            } else {
                $existing = Connection::fetchOne($conn, 'SELECT * FROM erp_invoices WHERE erp_invoice_id = ? LIMIT 1 FOR UPDATE', 'i', [$id]);
                if (!$existing) {
                    throw new \RuntimeException('Invoice not found.', 404);
                }
                $existingStatus = (string)($existing['status'] ?? 'Unpaid');
                $wasPaid = strcasecmp($existingStatus, 'Paid') === 0;
                $becomingPaid = ($status === 'Paid' && !$wasPaid);
                $leavingPaid = ($wasPaid && $status !== 'Paid');

                if (($becomingPaid || $leavingPaid) && !$canVerifyPaid) {
                    throw new \RuntimeException('Only Accounting and Admin can mark, verify, or revert a Paid invoice status.', 403);
                }
                if ($wasPaid && !$canVerifyPaid) {
                    throw new \RuntimeException('Paid invoices can only be modified by Accounting or Admin.', 403);
                }

                $invNo = (string)$existing['invoice_no'];
                $prevPaid = round((float)($existing['amount_paid'] ?? 0), 2);
                $prevCred = round((float)($existing['credit_applied'] ?? 0), 2);
                if (!$leavingPaid && ($prevPaid + $prevCred) > ($calc['total'] + 0.005)) {
                    throw new \InvalidArgumentException(
                        'Invoice total ($' . number_format($calc['total'], 2) . ') cannot be reduced below already paid and credited amount ($' . number_format($prevPaid + $prevCred, 2) . ').'
                    );
                }
                $nextPaid = $prevPaid;

                if ($leavingPaid && Connection::tableExists($conn, 'process_tracker')) {
                    $hasPtErpId = Connection::columnExists($conn, 'process_tracker', 'erp_invoice_id');
                    $ptWhere = $hasPtErpId
                        ? '(erp_invoice_id = ? OR UPPER(TRIM(inv_number)) = ?)'
                        : 'UPPER(TRIM(inv_number)) = ?';
                    $ptTypes = $hasPtErpId ? 'is' : 's';
                    $ptParams = $hasPtErpId ? [$id, strtoupper(trim($invNo))] : [strtoupper(trim($invNo))];
                    $ptRows = Connection::fetchAll($conn, "SELECT status, processed_amount FROM process_tracker WHERE {$ptWhere}", $ptTypes, $ptParams);
                    foreach ($ptRows as $ptRow) {
                        if (InvoiceSyncService::isPaidOrCollectedStatus((string)($ptRow['status'] ?? '')) && (float)($ptRow['processed_amount'] ?? 0) > 0) {
                            throw new \RuntimeException('This invoice has collected payment entries in Process Tracker. Revert the payment in Process Tracker first.', 409);
                        }
                    }
                    $nextPaid = 0.0;
                } elseif ($status === 'Paid') {
                    if ($calc['total'] > 0.004 && ($prevPaid + $prevCred) < ($calc['total'] - 0.004)) {
                        $nextPaid = max(0.0, round($calc['total'] - $prevCred, 2));
                    }
                }

                $nextBal = ($status === 'Cancelled' || $status === 'Paid')
                    ? 0.0
                    : max(0.0, round($calc['total'] - $nextPaid - $prevCred, 2));

                if ($hasInvExt) {
                    if ($hasBalCol) {
                        Connection::execute(
                            $conn,
                            'UPDATE erp_invoices
                             SET customer_id = ?, invoice_date = ?, due_date = ?, payment_terms = ?, subtotal = ?, discount_rate = ?, discount_amount = ?, total_amount = ?, amount_paid = ?, balance_due = ?, status = ?, document_note = ?, is_verified = ?, updated_by = ?
                             WHERE erp_invoice_id = ?',
                            'isssddddddssiii',
                            [
                                $customerId,
                                $invoiceDate,
                                $dueDate,
                                $terms,
                                $calc['subtotal'],
                                $discRate,
                                $calc['discAmt'],
                                $calc['total'],
                                $nextPaid,
                                $nextBal,
                                $status,
                                $docNote,
                                $isVerified,
                                $userId,
                                $id,
                            ]
                        );
                        if ($status === 'Paid') {
                            $payMethod = trim((string)($input['payment_method'] ?? '')) ?: (trim((string)($existing['payment_method'] ?? '')) ?: 'Verified Paid');
                            if ($hasPayVerifiedCols) {
                                Connection::execute(
                                    $conn,
                                    'UPDATE erp_invoices
                                     SET payment_method = ?, paid_at = COALESCE(paid_at, NOW()),
                                         payment_verified_by = COALESCE(payment_verified_by, ?),
                                         payment_verified_by_name = COALESCE(payment_verified_by_name, ?),
                                         payment_verified_at = COALESCE(payment_verified_at, NOW())
                                     WHERE erp_invoice_id = ?',
                                    'sisi',
                                    [$payMethod, $userId > 0 ? $userId : null, $actorName, $id]
                                );
                            } else {
                                Connection::execute(
                                    $conn,
                                    'UPDATE erp_invoices SET payment_method = ?, paid_at = COALESCE(paid_at, NOW()) WHERE erp_invoice_id = ?',
                                    'si',
                                    [$payMethod, $id]
                                );
                            }
                        } elseif ($leavingPaid) {
                            if ($hasPayVerifiedCols) {
                                Connection::execute(
                                    $conn,
                                    'UPDATE erp_invoices SET payment_method = NULL, paid_at = NULL, payment_verified_by = NULL, payment_verified_by_name = NULL, payment_verified_at = NULL WHERE erp_invoice_id = ?',
                                    'i',
                                    [$id]
                                );
                            } else {
                                Connection::execute(
                                    $conn,
                                    'UPDATE erp_invoices SET payment_method = NULL, paid_at = NULL WHERE erp_invoice_id = ?',
                                    'i',
                                    [$id]
                                );
                            }
                        }
                    } else {
                        Connection::execute(
                            $conn,
                            'UPDATE erp_invoices
                             SET customer_id = ?, invoice_date = ?, due_date = ?, payment_terms = ?, subtotal = ?, discount_rate = ?, discount_amount = ?, total_amount = ?, status = ?, document_note = ?, is_verified = ?, updated_by = ?
                             WHERE erp_invoice_id = ?',
                            'isssddddssiii',
                            [
                                $customerId,
                                $invoiceDate,
                                $dueDate,
                                $terms,
                                $calc['subtotal'],
                                $discRate,
                                $calc['discAmt'],
                                $calc['total'],
                                $status,
                                $docNote,
                                $isVerified,
                                $userId,
                                $id,
                            ]
                        );
                    }
                } else {
                    Connection::execute(
                        $conn,
                        'UPDATE erp_invoices SET customer_id = ?, invoice_date = ?, due_date = ?, subtotal = ?, discount_amount = ?, total_amount = ?, status = ? WHERE erp_invoice_id = ?',
                        'issdddsi',
                        [$customerId, $invoiceDate, $dueDate, $calc['subtotal'], $calc['discAmt'], $calc['total'], $status, $id]
                    );
                }
                if ($hasInvItems && !empty($items)) {
                    Connection::execute($conn, 'DELETE FROM erp_invoice_items WHERE erp_invoice_id = ?', 'i', [$id]);
                }
            }

            if ($hasInvItems && !empty($items)) {
                ErpDirectoryService::insertDocumentItems($conn, 'erp_invoice_items', 'erp_invoice_id', $id, $items);
            }

            $conn->commit();
        } catch (\Throwable $e) {
            $conn->rollback();
            throw $e;
        }

        InvoiceSyncService::syncErpInvoiceToTrackers($conn, $id);
        if (strcasecmp($status, 'Draft') !== 0
            && (array_key_exists('delivery_status', $input) || array_key_exists('tracking_number', $input))) {
            self::updateInvoiceTracking(
                $conn,
                $id,
                array_key_exists('delivery_status', $input) ? (string)$input['delivery_status'] : null,
                array_key_exists('tracking_number', $input) ? (string)$input['tracking_number'] : null
            );
        }
        AuditLogService::writeActivity($conn, "{$actorName} saved Invoice {$invNo} ({$status}, Total: $" . number_format($calc['total'], 2) . ').', 'Invoice');
        return self::getInvoiceDetail($conn, $id, false) ?: [];
    }

    /**
     * Strictly reserved for ACCOUNTING and ADMIN to verify and mark an invoice as Paid.
     */
    public static function verifyInvoicePaid(
        mysqli $conn,
        int $invoiceId,
        string $paymentMethod = '',
        string $notes = '',
        string $paymentRef = '',
        array $emailOptions = [],
        string $paidDate = ''
    ): array {
        if (!RoleGuard::canVerifyInvoicePayment()) {
            throw new \RuntimeException('Only Accounting and Admin can verify an invoice as Paid.', 403);
        }
        InvoiceSyncService::ensureAccountingSchema($conn);
        PaymentVaultGateService::ensurePaymentModuleSchema($conn);
        if ($invoiceId <= 0 || !Connection::tableExists($conn, 'erp_invoices')) {
            throw new \InvalidArgumentException('Invalid Invoice ID.');
        }

        $hasInvExt = Connection::columnExists($conn, 'erp_invoices', 'is_verified');
        $hasDocNote = Connection::columnExists($conn, 'erp_invoices', 'document_note');
        $hasAmountPaidCol = Connection::columnExists($conn, 'erp_invoices', 'amount_paid');
        $hasCredCol = Connection::columnExists($conn, 'erp_invoices', 'credit_applied');
        $hasBalCol = Connection::columnExists($conn, 'erp_invoices', 'balance_due');
        $hasPayVerifiedCols = Connection::columnExists($conn, 'erp_invoices', 'payment_verified_by');
        $hasPtErpId = Connection::tableExists($conn, 'process_tracker')
            && Connection::columnExists($conn, 'process_tracker', 'erp_invoice_id');

        $custId = 0;
        $custName = '';
        $custEmail = '';
        $invNo = '';
        $total = 0.0;
        $nextPaid = 0.0;
        $methodClean = '';
        $noteClean = '';
        $cleanRef = '';
        $actorName = '';
        $payDate = date('Y-m-d');
        $linkedPtId = null;

        $conn->begin_transaction();
        try {
            $existing = Connection::fetchOne($conn, 'SELECT * FROM erp_invoices WHERE erp_invoice_id = ? LIMIT 1 FOR UPDATE', 'i', [$invoiceId]);
            if (!$existing) {
                throw new \RuntimeException('Invoice not found.', 404);
            }

            $currStatus = (string)($existing['status'] ?? 'Unpaid');
            if (strcasecmp($currStatus, 'Cancelled') === 0) {
                throw new \RuntimeException('Cannot verify a Cancelled invoice as Paid.', 409);
            }
            if (strcasecmp($currStatus, 'Draft') === 0) {
                throw new \RuntimeException('Please finalize the Draft invoice to Unpaid before verifying payment as Paid.', 409);
            }
            if (strcasecmp($currStatus, 'Paid') === 0) {
                throw new \RuntimeException('This invoice has already been verified as Paid.', 409);
            }

            $custId = (int)($existing['customer_id'] ?? 0);
            $invNo = trim((string)($existing['invoice_no'] ?? ('INV-' . $invoiceId)));
            $invNoUpper = strtoupper($invNo);
            $total = round((float)($existing['total_amount'] ?? 0), 2);
            $currPaid = $hasAmountPaidCol ? round((float)($existing['amount_paid'] ?? 0), 2) : 0.0;
            $currCred = $hasCredCol ? round((float)($existing['credit_applied'] ?? 0), 2) : 0.0;
            $nextPaid = ($total > 0.004 && ($currPaid + $currCred) < ($total - 0.004))
                ? max(0.0, round($total - $currCred, 2))
                : $currPaid;
            if ($total <= 0.004 && $currPaid <= 0.004) {
                $nextPaid = 0.0;
            }

            $methodClean = trim($paymentMethod) ?: (trim((string)($existing['payment_method'] ?? '')) ?: 'Verified Paid');
            $noteClean = trim($notes);
            $cleanRef = normalize_upper($paymentRef);
            $userId = (int)($_SESSION['user_id'] ?? 0);
            $actorName = trim((string)($_SESSION['full_name'] ?? $_SESSION['username'] ?? 'User')) ?: 'User';
            $actorRole = (string)($_SESSION['user_type'] ?? '');
            $cleanPaidDate = trim($paidDate);
            $hasCustomPaidDate = (bool)preg_match('/^\d{4}-\d{2}-\d{2}$/', $cleanPaidDate);
            $payDate = $hasCustomPaidDate ? $cleanPaidDate : date('Y-m-d');
            $paidAtValue = $hasCustomPaidDate ? ($payDate . ' ' . date('H:i:s')) : null;

            $custRow = $custId > 0
                ? Connection::fetchOne($conn, 'SELECT customer_name, customer_email FROM customer WHERE customer_id = ? LIMIT 1', 'i', [$custId])
                : null;
            $custName = !empty($custRow['customer_name']) ? normalize_upper((string)$custRow['customer_name']) : 'UNKNOWN CUSTOMER';
            $custEmail = !empty($custRow['customer_email']) ? normalize_email((string)$custRow['customer_email']) : '';

            if ($hasBalCol) {
                if ($paidAtValue !== null) {
                    Connection::execute(
                        $conn,
                        "UPDATE erp_invoices
                         SET status = 'Paid', amount_paid = ?, balance_due = 0.00, payment_method = ?, paid_at = ?, updated_by = ?
                         WHERE erp_invoice_id = ?",
                        'dssii',
                        [$nextPaid, $methodClean, $paidAtValue, $userId, $invoiceId]
                    );
                } else {
                    Connection::execute(
                        $conn,
                        "UPDATE erp_invoices
                         SET status = 'Paid', amount_paid = ?, balance_due = 0.00, payment_method = ?, paid_at = COALESCE(paid_at, NOW()), updated_by = ?
                         WHERE erp_invoice_id = ?",
                        'dsii',
                        [$nextPaid, $methodClean, $userId, $invoiceId]
                    );
                }
            } else {
                Connection::execute(
                    $conn,
                    "UPDATE erp_invoices SET status = 'Paid' WHERE erp_invoice_id = ?",
                    'i',
                    [$invoiceId]
                );
            }

            if ($hasInvExt) {
                Connection::execute(
                    $conn,
                    'UPDATE erp_invoices SET is_verified = 1 WHERE erp_invoice_id = ? AND (is_verified IS NULL OR is_verified = 0)',
                    'i',
                    [$invoiceId]
                );
            }

            if ($hasPayVerifiedCols) {
                Connection::execute(
                    $conn,
                    'UPDATE erp_invoices
                     SET payment_verified_by = ?, payment_verified_by_name = ?, payment_verified_at = NOW()
                     WHERE erp_invoice_id = ?',
                    'isi',
                    [$userId > 0 ? $userId : null, $actorName, $invoiceId]
                );
            }

            if ($noteClean !== '' && $hasDocNote) {
                $existingNote = trim((string)($existing['document_note'] ?? ''));
                $stampNote = '[Payment Verified by ' . $actorName . ' on ' . $payDate . ': ' . $noteClean . ($cleanRef !== '' ? " (Ref: {$cleanRef})" : '') . ']';
                $combinedNote = $existingNote !== '' ? ($existingNote . "\n" . $stampNote) : $stampNote;
                Connection::execute($conn, 'UPDATE erp_invoices SET document_note = ? WHERE erp_invoice_id = ?', 'si', [$combinedNote, $invoiceId]);
            }

            // Record any uncovered cash payment in Process Tracker (plus Transaction when ref given) so Aging & Trackers stay in sync without double-counting
            $paidViaPt = 0.0;
            $linkedPtId = null;
            $linkedTxId = null;
            if (Connection::tableExists($conn, 'process_tracker')) {
                $ptWhere = [];
                $ptTypes = '';
                $ptParams = [];
                if ($hasPtErpId) {
                    $ptWhere[] = 'erp_invoice_id = ?';
                    $ptTypes .= 'i';
                    $ptParams[] = $invoiceId;
                }
                if ($invNoUpper !== '') {
                    $ptWhere[] = '(customer_id = ? AND UPPER(TRIM(inv_number)) = ?)';
                    $ptTypes .= 'is';
                    array_push($ptParams, $custId, $invNoUpper);
                }
                if (!empty($ptWhere)) {
                    foreach (Connection::fetchAll($conn, 'SELECT proc_trackerid, processed_amount, status FROM process_tracker WHERE ' . implode(' OR ', $ptWhere), $ptTypes, $ptParams) as $ptRow) {
                        if (InvoiceSyncService::isPaidOrCollectedStatus((string)($ptRow['status'] ?? ''))) {
                            $paidViaPt = round($paidViaPt + max(0.0, (float)($ptRow['processed_amount'] ?? 0)), 2);
                        }
                    }
                }
            }

            $cashDelta = max(0.0, round($nextPaid - $paidViaPt, 2));
            if ($cashDelta > 0.004 && Connection::tableExists($conn, 'process_tracker')) {
                $ptTransDigits = PaymentChargeService::extractTrackerNumericId($cleanRef, false);
                $ptNote = $noteClean !== ''
                    ? $noteClean
                    : ("Verified Paid in OneUp ERP ({$methodClean})" . ($cleanRef !== '' ? " | Ref: {$cleanRef}" : ''));
                $authUpper = normalize_upper($actorName);

                $linkedPtId = PaymentChargeService::recordProcessTrackerPaymentRow($conn, [
                    'customer_id'        => $custId,
                    'erp_invoice_id'     => $invoiceId,
                    'date'               => $payDate,
                    'ccdigit'            => '',
                    'pharmacy_name'      => $custName,
                    'inv_number'         => $invNoUpper,
                    'processed_amount'   => $cashDelta,
                    'authorization_form' => $authUpper,
                    'payment_method'     => $methodClean,
                    'trans_number'       => $ptTransDigits,
                    'charged_by'         => $userId,
                    'charged_by_name'    => $actorName,
                    'status'             => 'PAID',
                    'email'              => $custEmail,
                    'notes'              => $ptNote,
                    'attach_queue_mode'  => 'any_open',
                    'log_description'    => $authUpper . " verified Invoice {$invNoUpper} Paid ({$methodClean}): $" . number_format($cashDelta, 2) . ($cleanRef !== '' ? " | Ref: {$cleanRef}" : ''),
                ]);

                if ($cleanRef !== '') {
                    $dupTx = Connection::fetchOne(
                        $conn,
                        'SELECT trans_id FROM `transaction` WHERE customer_id = ? AND UPPER(TRIM(trans_no)) = ? LIMIT 1',
                        'is',
                        [$custId, $cleanRef]
                    );
                    if (!$dupTx) {
                        $linkedTxId = PaymentChargeService::insertLedgerTransactionRow($conn, [
                            'customer_id'    => $custId,
                            'proc_trackerid' => $linkedPtId,
                            'erp_invoice_id' => $invoiceId,
                            'trans_date'     => $payDate,
                            'trans_invoice'  => $invNoUpper,
                            'trans_sales'    => number_format($cashDelta, 2, '.', ''),
                            'trans_no'       => $cleanRef,
                            'trans_status'   => 'SUCCESS',
                            'trans_cc'       => '',
                            'trans_user'     => $authUpper,
                            'card_used'      => strtoupper($methodClean),
                            'customer_name'  => $custName,
                            'ar_comment'     => $noteClean,
                        ]);
                    }
                }
            }

            PaymentVaultGateService::logChargeActivity($conn, [
                'pay_id'         => null,
                'customer_id'    => $custId,
                'proc_trackerid' => $linkedPtId,
                'trans_id'       => $linkedTxId,
                'erp_invoice_id' => $invoiceId,
                'invoice_no'     => $invNoUpper,
                'card_last4'     => null,
                'action_type'    => 'MANUAL_VERIFY_PAID',
                'amount'         => $cashDelta > 0.004 ? $cashDelta : $nextPaid,
                'trans_number'   => $cleanRef !== '' ? $cleanRef : null,
                'status'         => 'PAID',
                'actor_id'       => $userId,
                'actor_name'     => $actorName,
                'actor_role'     => $actorRole,
                'details'        => "{$actorName} verified Invoice {$invNoUpper} Paid ({$methodClean})" . ($cleanRef !== '' ? " | Ref: {$cleanRef}" : ''),
            ]);

            $conn->commit();
        } catch (\Throwable $e) {
            $conn->rollback();
            throw $e;
        }

        $syncRes = InvoiceSyncService::syncErpInvoiceToTrackers($conn, $invoiceId);
        $trackerId = (int)($syncRes['main_tracker_id'] ?? 0);
        AuditLogService::writeActivity(
            $conn,
            "{$actorName} verified Invoice {$invNo} payment as Paid" . ($methodClean !== '' ? " ({$methodClean})" : '') . ', Total: $' . number_format($total, 2) . '.',
            'Invoice'
        );

        $sendEmail = filter_var($emailOptions['send_email'] ?? false, FILTER_VALIDATE_BOOLEAN);
        $emailResult = [
            'requested'   => $sendEmail,
            'sent'        => false,
            'sent_to'     => '',
            'cc'          => '',
            'attachments' => [],
            'error'       => '',
        ];

        if ($sendEmail) {
            try {
                // If no new process_tracker row was inserted (e.g., partial/credit already covered), locate latest linked one for receipt PDF
                $receiptPtId = ($linkedPtId !== null && $linkedPtId > 0) ? $linkedPtId : 0;
                if ($receiptPtId <= 0 && Connection::tableExists($conn, 'process_tracker')) {
                    $ptLookup = null;
                    if ($hasPtErpId) {
                        $ptLookup = Connection::fetchOne(
                            $conn,
                            'SELECT proc_trackerid FROM process_tracker WHERE erp_invoice_id = ? ORDER BY proc_trackerid DESC LIMIT 1',
                            'i',
                            [$invoiceId]
                        );
                    }
                    if (!$ptLookup && $invNo !== '') {
                        $ptLookup = Connection::fetchOne(
                            $conn,
                            'SELECT proc_trackerid FROM process_tracker WHERE customer_id = ? AND UPPER(TRIM(inv_number)) = ? ORDER BY proc_trackerid DESC LIMIT 1',
                            'is',
                            [$custId, strtoupper($invNo)]
                        );
                    }
                    if ($ptLookup) {
                        $receiptPtId = (int)$ptLookup['proc_trackerid'];
                    }
                }

                $mailRes = self::sendVerifyPaidConfirmationEmail($conn, [
                    'invoice_id'      => $invoiceId,
                    'invoice_no'      => $invNo,
                    'customer_id'     => $custId,
                    'customer_name'   => $custName,
                    'customer_email'  => $custEmail,
                    'total_amount'    => $total,
                    'amount_paid'     => $nextPaid,
                    'payment_method'  => $methodClean,
                    'payment_ref'     => $cleanRef,
                    'payment_date'    => $payDate,
                    'notes'           => $noteClean,
                    'actor_name'      => $actorName,
                    'proc_trackerid'  => $receiptPtId > 0 ? $receiptPtId : null,
                    'main_tracker_id' => $trackerId > 0 ? $trackerId : null,
                    'to_email'        => (string)($emailOptions['to_email'] ?? ''),
                    'cc_emails'       => (string)($emailOptions['cc_emails'] ?? ''),
                    'subject'         => (string)($emailOptions['subject'] ?? ''),
                    'message'         => (string)($emailOptions['message'] ?? ''),
                ]);

                $emailResult['sent'] = true;
                $emailResult['sent_to'] = $mailRes['sent_to'];
                $emailResult['cc'] = $mailRes['cc'];
                $emailResult['attachments'] = $mailRes['attachments'];
            } catch (\Throwable $mailEx) {
                $emailResult['error'] = $mailEx->getMessage();
                error_log('ErpInvoiceService::verifyInvoicePaid confirmation email failed: ' . $emailResult['error']);
            }
        }

        $detail = self::getInvoiceDetail($conn, $invoiceId, false) ?: [];
        $detail['tracker_synced'] = $trackerId > 0;
        $detail['email_result'] = $emailResult;
        return $detail;
    }

    /**
     * Sends a Paid Invoice confirmation email (with Paid Invoice PDF and optional Receipt PDF)
     * after payment verification has committed & synced to Main Tracker.
     */
    private static function sendVerifyPaidConfirmationEmail(mysqli $conn, array $ctx): array
    {
        $invoiceId = (int)$ctx['invoice_id'];
        $invNo = trim((string)$ctx['invoice_no']);
        $custId = (int)$ctx['customer_id'];
        $custName = trim((string)$ctx['customer_name']) ?: 'Customer';
        $custEmail = normalize_email((string)($ctx['customer_email'] ?? ''));
        $rawTo = trim((string)($ctx['to_email'] ?? ''));
        $toSource = $rawTo !== '' ? $rawTo : $custEmail;

        $toList = self::parseEmailList($toSource, 'recipient email');
        if (empty($toList)) {
            throw new \InvalidArgumentException('Please enter a valid customer email address.');
        }
        $ccList = self::parseEmailList((string)($ctx['cc_emails'] ?? ''), 'CC email');
        if ((count($toList) + count($ccList)) > 25) {
            throw new \InvalidArgumentException('Too many email recipients (maximum 25 total).');
        }

        $emailCfg = function_exists('mdash_email_config')
            ? mdash_email_config()
            : ['host' => '', 'port' => 587, 'username' => '', 'password' => ''];
        if (empty($emailCfg['username']) || empty($emailCfg['password'])) {
            throw new \RuntimeException('SMTP email credentials are not configured on the server.');
        }
        if (!class_exists(\PHPMailer\PHPMailer\PHPMailer::class)) {
            throw new \RuntimeException('PHPMailer library is not available.');
        }

        $company = CompanySettingsService::getSettings($conn);
        $companyName = trim((string)($company['company_name'] ?? '')) ?: 'Medical General Products, LLC';
        $totalStr = '$' . number_format((float)$ctx['total_amount'], 2);
        $payMethod = trim((string)$ctx['payment_method']) ?: 'Verified Paid';
        $payRef = trim((string)$ctx['payment_ref']);
        $payDate = trim((string)$ctx['payment_date']) ?: date('Y-m-d');
        $noteClean = trim((string)$ctx['notes']);
        $actorName = trim((string)$ctx['actor_name']) ?: 'Accounting';
        $procTrackerId = !empty($ctx['proc_trackerid']) ? (int)$ctx['proc_trackerid'] : null;
        $trackerId = !empty($ctx['main_tracker_id']) ? (int)$ctx['main_tracker_id'] : null;

        $attachments = [];
        try {
            $invPdf = ErpDocumentService::generateDocumentPdf($conn, 'inv', $invoiceId, false);
            if (!empty($invPdf['binary'])) {
                $attachments[] = [
                    'filename' => (string)$invPdf['filename'],
                    'binary'   => (string)$invPdf['binary'],
                ];
            }
        } catch (\Throwable $e) {
            error_log('verifyInvoicePaid attach invoice PDF skipped: ' . $e->getMessage());
        }

        if ($procTrackerId !== null && $procTrackerId > 0) {
            try {
                $receiptPdf = PaymentChargeService::buildReceiptPdfForProcessTracker($conn, $procTrackerId);
                if (!empty($receiptPdf['binary'])) {
                    $attachments[] = [
                        'filename' => (string)$receiptPdf['filename'],
                        'binary'   => (string)$receiptPdf['binary'],
                    ];
                }
            } catch (\Throwable $e) {
                error_log('verifyInvoicePaid attach receipt PDF skipped: ' . $e->getMessage());
            }
        }

        $defaultSubject = "Payment Confirmation: Invoice {$invNo} Paid — {$companyName}";
        $rawSubject = trim((string)($ctx['subject'] ?? ''));
        $cleanSubject = str_replace(["\r", "\n"], ' ', mb_substr($rawSubject !== '' ? $rawSubject : $defaultSubject, 0, 200));

        $defaultBody = "Hello {$custName},\n\n"
            . "Thank you! We have verified and recorded your payment for Invoice {$invNo}.\n\n"
            . "Payment Details:\n"
            . "• Invoice #: {$invNo}\n"
            . "• Amount Paid: {$totalStr}\n"
            . "• Payment Method: {$payMethod}\n"
            . "• Payment Date: {$payDate}\n"
            . ($payRef !== '' ? "• Reference #: {$payRef}\n" : '')
            . ($noteClean !== '' ? "• Notes: {$noteClean}\n" : '')
            . "• Status: PAID (Balance Due: $0.00)\n\n"
            . (!empty($attachments) ? "Please find your paid invoice confirmation document(s) attached.\n\n" : '')
            . "If you have any questions regarding this payment, please reply to this email.\n\n"
            . "Best regards,\n{$companyName}";
        $rawMessage = trim((string)($ctx['message'] ?? ''));
        $bodyText = $rawMessage !== '' ? $rawMessage : $defaultBody;

        $toSummary = implode(', ', $toList);
        $ccSummary = implode(', ', $ccList);
        $attachedNames = array_map(static fn(array $a): string => $a['filename'], $attachments);

        $mail = new \PHPMailer\PHPMailer\PHPMailer(true);
        try {
            $mail->isSMTP();
            $mail->Host       = (string)$emailCfg['host'];
            $mail->SMTPAuth   = true;
            $mail->Username   = (string)$emailCfg['username'];
            $mail->Password   = (string)$emailCfg['password'];
            $mail->SMTPSecure = ((int)($emailCfg['port'] ?? 587) === 465)
                ? \PHPMailer\PHPMailer\PHPMailer::ENCRYPTION_SMTPS
                : \PHPMailer\PHPMailer\PHPMailer::ENCRYPTION_STARTTLS;
            $mail->Port       = (int)($emailCfg['port'] ?? 587);
            $mail->Timeout    = 25;
            $mail->CharSet    = 'UTF-8';
            $mail->setFrom((string)$emailCfg['username'], $companyName);

            foreach ($toList as $addr) {
                $mail->addAddress($addr);
            }
            foreach ($ccList as $addr) {
                $mail->addCC($addr);
            }

            $mail->isHTML(true);
            $mail->Subject = $cleanSubject;
            $mail->Body    = nl2br(htmlspecialchars($bodyText, ENT_QUOTES, 'UTF-8'));
            $mail->AltBody = $bodyText;
            foreach ($attachments as $att) {
                $mail->addStringAttachment($att['binary'], $att['filename'], 'base64', 'application/pdf');
            }
            $mail->send();
        } catch (\Throwable $e) {
            PaymentVaultGateService::logChargeActivity($conn, [
                'pay_id'          => null,
                'customer_id'     => $custId,
                'proc_trackerid'  => $procTrackerId,
                'erp_invoice_id'  => $invoiceId,
                'invoice_no'      => strtoupper($invNo),
                'card_last4'      => null,
                'action_type'     => 'EMAIL_FAILED',
                'amount'          => (float)$ctx['amount_paid'],
                'trans_number'    => $payRef !== '' ? $payRef : null,
                'status'          => 'FAILED',
                'recipient_email' => $toSummary,
                'details'         => 'Failed sending payment confirmation email: ' . $e->getMessage(),
            ]);
            throw new \RuntimeException('Failed to send confirmation email: ' . $e->getMessage());
        }

        if ($procTrackerId !== null && $procTrackerId > 0 && Connection::columnExists($conn, 'process_tracker', 'receipt_emailed_to')) {
            Connection::execute(
                $conn,
                'UPDATE process_tracker SET receipt_emailed_to = ?, receipt_emailed_at = NOW() WHERE proc_trackerid = ?',
                'si',
                [mb_substr($toSummary, 0, 255), $procTrackerId]
            );
        }

        $attachLog = !empty($attachedNames) ? (' [Attachments: ' . implode(', ', $attachedNames) . ']') : '';
        $logDesc = "{$actorName} sent payment confirmation email for Invoice {$invNo} to {$toSummary}" . ($ccSummary !== '' ? " (CC: {$ccSummary})" : '') . $attachLog . '.';

        if ($procTrackerId !== null && $procTrackerId > 0 && Connection::tableExists($conn, 'process_tracker_logs')) {
            Connection::execute(
                $conn,
                'INSERT INTO process_tracker_logs (proc_trackerid, description) VALUES (?, ?)',
                'is',
                [$procTrackerId, $logDesc]
            );
        }
        if ($trackerId !== null && $trackerId > 0 && Connection::tableExists($conn, 'mgptracker_logs')) {
            Connection::execute(
                $conn,
                'INSERT INTO mgptracker_logs (mgptracker_id, description) VALUES (?, ?)',
                'is',
                [$trackerId, strtoupper($logDesc)]
            );
        }
        PaymentVaultGateService::logChargeActivity($conn, [
            'pay_id'          => null,
            'customer_id'     => $custId,
            'proc_trackerid'  => $procTrackerId,
            'erp_invoice_id'  => $invoiceId,
            'invoice_no'      => strtoupper($invNo),
            'card_last4'      => null,
            'action_type'     => 'RECEIPT_EMAILED',
            'amount'          => (float)$ctx['amount_paid'],
            'trans_number'    => $payRef !== '' ? $payRef : null,
            'status'          => 'SENT',
            'recipient_email' => $toSummary,
            'details'         => $logDesc,
        ]);
        AuditLogService::writeActivity($conn, $logDesc, 'Invoice');

        return [
            'sent_to'     => $toSummary,
            'cc'          => $ccSummary,
            'attachments' => $attachedNames,
        ];
    }

    /**
     * @return string[]
     */
    private static function parseEmailList(string $raw, string $fieldLabel): array
    {
        $clean = trim($raw);
        if ($clean === '') {
            return [];
        }
        $parts = preg_split('/[,;\s]+/', $clean) ?: [];
        $valid = [];
        $seen = [];
        foreach ($parts as $part) {
            $addr = normalize_email($part);
            if ($addr === '') {
                continue;
            }
            if (!filter_var($addr, FILTER_VALIDATE_EMAIL)) {
                throw new \InvalidArgumentException("Invalid {$fieldLabel} address: {$part}");
            }
            if (!isset($seen[$addr])) {
                $seen[$addr] = true;
                $valid[] = $addr;
            }
        }
        return $valid;
    }

    public static function cancelInvoice(mysqli $conn, int $invoiceId, string $reason): array
    {
        return InvoiceSyncService::syncInvoiceCancellation($conn, $invoiceId, $reason, [
            'id'   => (int)($_SESSION['user_id'] ?? 0),
            'name' => (string)($_SESSION['full_name'] ?? $_SESSION['username'] ?? 'User'),
        ]);
    }

    /**
     * Resolve and classify invoice IDs or pasted invoice numbers for Bulk Status Update preview.
     * Strictly update-only: never creates new invoices or alters database state except backfilling
     * missing Main Tracker links into erp_invoices when matching by invoice number.
     */
    public static function previewBulkInvoiceStatus(mysqli $conn, array $input): array
    {
        if (!RoleGuard::canVerifyInvoicePayment()) {
            throw new \RuntimeException('Only Accounting and Admin can bulk-update invoice statuses.', 403);
        }
        InvoiceSyncService::ensureAccountingSchema($conn);
        if (!Connection::tableExists($conn, 'erp_invoices')) {
            throw new \RuntimeException('ERP tables are not initialized.');
        }

        $targetRaw = strtolower(trim((string)($input['target_status'] ?? 'paid')));
        $targetStatus = match ($targetRaw) {
            'cancelled', 'canceled' => 'Cancelled',
            'paid'                  => 'Paid',
            default                 => throw new \InvalidArgumentException('Target status must be Paid or Cancelled.'),
        };

        $rawIds = is_array($input['invoice_ids'] ?? null) ? $input['invoice_ids'] : [];
        $invoiceIds = [];
        foreach ($rawIds as $rid) {
            $nid = (int)$rid;
            if ($nid > 0 && !in_array($nid, $invoiceIds, true)) {
                $invoiceIds[] = $nid;
            }
        }

        $tokens = [];
        $rawNos = is_array($input['invoice_nos'] ?? null) ? $input['invoice_nos'] : [];
        foreach ($rawNos as $rn) {
            $clean = trim((string)$rn);
            if ($clean !== '') {
                $tokens[] = $clean;
            }
        }
        $nosText = trim((string)($input['invoice_nos_text'] ?? ''));
        if ($nosText !== '') {
            $split = preg_split('/[\r\n,;]+/', $nosText) ?: [];
            foreach ($split as $part) {
                $clean = trim($part);
                if ($clean !== '') {
                    $tokens[] = $clean;
                }
            }
        }

        $dedupTokens = [];
        $seenKeys = [];
        foreach ($tokens as $tok) {
            $k = self::normalizeInvoiceNoKey($tok);
            if ($k === '' || isset($seenKeys[$k])) {
                continue;
            }
            $seenKeys[$k] = true;
            $dedupTokens[] = ['raw' => $tok, 'key' => $k];
        }

        if (empty($invoiceIds) && empty($dedupTokens)) {
            throw new \InvalidArgumentException('Select invoices or enter at least one invoice number to preview.');
        }
        if ((count($invoiceIds) + count($dedupTokens)) > 200) {
            throw new \InvalidArgumentException('Maximum 200 invoices per bulk preview batch.');
        }

        $hasBalCol = Connection::columnExists($conn, 'erp_invoices', 'balance_due');
        $hasMtCol = Connection::columnExists($conn, 'erp_invoices', 'main_tracker_id');
        $balSelect = $hasBalCol
            ? 'i.balance_due, i.amount_paid, i.credit_applied'
            : "CASE WHEN LOWER(i.status)='unpaid' THEN i.total_amount ELSE 0.00 END AS balance_due, 0.00 AS amount_paid, 0.00 AS credit_applied";
        $mtSelect = $hasMtCol ? 'i.main_tracker_id' : 'NULL AS main_tracker_id';
        $custExpr = ($hasMtCol && Connection::tableExists($conn, 'mgp_maintracker'))
            ? "COALESCE(NULLIF(TRIM(c.customer_name), ''), NULLIF(TRIM(mt.account_name), ''), 'Unknown')"
            : "COALESCE(NULLIF(TRIM(c.customer_name), ''), 'Unknown')";
        $mtJoin = ($hasMtCol && Connection::tableExists($conn, 'mgp_maintracker'))
            ? 'LEFT JOIN mgp_maintracker mt ON mt.mgptracker_id = i.main_tracker_id'
            : '';

        $baseSelect = "SELECT i.erp_invoice_id AS invoice_id, i.invoice_no, i.customer_id,
                              {$custExpr} AS customer_name, i.source_so_code, i.invoice_date,
                              i.total_amount, {$balSelect}, i.status, {$mtSelect}
                       FROM erp_invoices i
                       LEFT JOIN customer c ON c.customer_id = i.customer_id
                       {$mtJoin}";

        $classify = static function (array $row, string $inputLabel) use ($targetStatus): array {
            $currStatus = trim((string)($row['status'] ?? 'Unpaid'));
            $currLower = strtolower($currStatus);
            $invId = (int)$row['invoice_id'];
            $total = round((float)($row['total_amount'] ?? 0), 2);
            $bal = isset($row['balance_due'])
                ? round((float)$row['balance_due'], 2)
                : (in_array($currLower, ['paid', 'cancelled'], true) ? 0.0 : $total);

            if ($targetStatus === 'Paid') {
                if ($currLower === 'paid') {
                    $class = 'skip';
                    $reason = 'Already Paid';
                } elseif ($currLower === 'cancelled') {
                    $class = 'blocked';
                    $reason = 'Cancelled invoice cannot be marked Paid';
                } elseif ($currLower === 'draft') {
                    $class = 'blocked';
                    $reason = 'Draft invoice — finalize to Unpaid first';
                } else {
                    $class = 'ready';
                    $reason = 'Unpaid → Paid';
                }
            } else {
                if ($currLower === 'cancelled') {
                    $class = 'skip';
                    $reason = 'Already Cancelled';
                } elseif ($currLower === 'paid') {
                    $class = 'blocked';
                    $reason = 'Paid invoice — revert/refund manually first';
                } else {
                    $class = 'ready';
                    $reason = ($currStatus ?: 'Unpaid') . ' → Cancelled';
                }
            }

            return [
                'input'          => $inputLabel,
                'classification' => $class,
                'reason'         => $reason,
                'invoice_id'     => $invId,
                'invoice_no'     => (string)($row['invoice_no'] ?? ''),
                'customer_id'    => (int)($row['customer_id'] ?? 0),
                'customer_name'  => (string)($row['customer_name'] ?? 'Unknown'),
                'source_so_code' => (string)($row['source_so_code'] ?? ''),
                'invoice_date'   => (string)($row['invoice_date'] ?? ''),
                'total_amount'   => $total,
                'balance_due'    => $bal,
                'current_status' => $currStatus,
                'tracker_id'     => (int)($row['main_tracker_id'] ?? 0),
                'candidates'     => [],
            ];
        };

        $previewRows = [];
        $seenInvIds = [];

        if (!empty($invoiceIds)) {
            $ph = implode(', ', array_fill(0, count($invoiceIds), '?'));
            $foundById = [];
            foreach (Connection::fetchAll($conn, "{$baseSelect} WHERE i.erp_invoice_id IN ({$ph})", str_repeat('i', count($invoiceIds)), $invoiceIds) as $r) {
                $foundById[(int)$r['invoice_id']] = $r;
            }
            foreach ($invoiceIds as $reqId) {
                if (!isset($foundById[$reqId])) {
                    $previewRows[] = [
                        'input'          => '#' . $reqId,
                        'classification' => 'not_found',
                        'reason'         => 'Invoice record not found',
                        'invoice_id'     => 0,
                        'invoice_no'     => '#' . $reqId,
                        'customer_id'    => 0,
                        'customer_name'  => '',
                        'source_so_code' => '',
                        'invoice_date'   => '',
                        'total_amount'   => 0.0,
                        'balance_due'    => 0.0,
                        'current_status' => '',
                        'tracker_id'     => 0,
                        'candidates'     => [],
                    ];
                    continue;
                }
                $seenInvIds[$reqId] = true;
                $previewRows[] = $classify($foundById[$reqId], (string)$foundById[$reqId]['invoice_no']);
            }
        }

        $lookupByNo = static function (string $raw, string $normKey) use ($conn, $baseSelect): array {
            return Connection::fetchAll(
                $conn,
                "{$baseSelect}
                 WHERE UPPER(TRIM(i.invoice_no)) = ?
                    OR REPLACE(UPPER(TRIM(LEADING '#' FROM TRIM(i.invoice_no))), ' ', '') = ?
                 ORDER BY i.erp_invoice_id DESC
                 LIMIT 20",
                'ss',
                [strtoupper(trim($raw)), $normKey]
            );
        };

        $trackerSyncBudget = 50;
        foreach ($dedupTokens as $tok) {
            $matches = $lookupByNo($tok['raw'], $tok['key']);
            if (empty($matches) && $trackerSyncBudget > 0) {
                $trackerSyncBudget--;
                try {
                    $synced = InvoiceSyncService::syncMissingTrackerInvoicesToErp($conn, $tok['key'], 10);
                    if ($synced > 0) {
                        $matches = $lookupByNo($tok['raw'], $tok['key']);
                    }
                } catch (\Throwable $e) {
                    error_log('previewBulkInvoiceStatus tracker sync skipped: ' . $e->getMessage());
                }
            }

            if (empty($matches)) {
                $previewRows[] = [
                    'input'          => $tok['raw'],
                    'classification' => 'not_found',
                    'reason'         => 'No matching invoice found in ERP or Main Tracker',
                    'invoice_id'     => 0,
                    'invoice_no'     => $tok['raw'],
                    'customer_id'    => 0,
                    'customer_name'  => '',
                    'source_so_code' => '',
                    'invoice_date'   => '',
                    'total_amount'   => 0.0,
                    'balance_due'    => 0.0,
                    'current_status' => '',
                    'tracker_id'     => 0,
                    'candidates'     => [],
                ];
                continue;
            }

            if (count($matches) === 1) {
                $m = $matches[0];
                $mid = (int)$m['invoice_id'];
                if (isset($seenInvIds[$mid])) {
                    continue;
                }
                $seenInvIds[$mid] = true;
                $previewRows[] = $classify($m, $tok['raw']);
                continue;
            }

            // Multiple matches for same normalized invoice number — require user selection
            $candidates = [];
            foreach ($matches as $m) {
                $candidates[] = $classify($m, $tok['raw']);
            }
            $previewRows[] = [
                'input'          => $tok['raw'],
                'classification' => 'duplicate',
                'reason'         => 'Matches ' . count($matches) . ' invoices — select the exact customer',
                'invoice_id'     => 0,
                'invoice_no'     => $tok['raw'],
                'customer_id'    => 0,
                'customer_name'  => '',
                'source_so_code' => '',
                'invoice_date'   => '',
                'total_amount'   => 0.0,
                'balance_due'    => 0.0,
                'current_status' => '',
                'tracker_id'     => 0,
                'candidates'     => $candidates,
            ];
        }

        $counts = ['ready' => 0, 'skip' => 0, 'blocked' => 0, 'not_found' => 0, 'duplicate' => 0];
        foreach ($previewRows as $pr) {
            $c = $pr['classification'];
            if (isset($counts[$c])) {
                $counts[$c]++;
            }
        }

        return [
            'target_status' => $targetStatus,
            'rows'          => $previewRows,
            'counts'        => $counts,
        ];
    }

    /**
     * Bulk update existing Unpaid invoices to canonical Paid or Cancelled.
     * Reuses verifyInvoicePaid() and cancelInvoice() per row so one blocked invoice
     * never rolls back the rest of the batch, keeping all trackers & audit logs in sync.
     */
    public static function bulkUpdateInvoiceStatus(mysqli $conn, array $input): array
    {
        if (!RoleGuard::canVerifyInvoicePayment()) {
            throw new \RuntimeException('Only Accounting and Admin can bulk-update invoice statuses.', 403);
        }
        InvoiceSyncService::ensureAccountingSchema($conn);
        if (!Connection::tableExists($conn, 'erp_invoices')) {
            throw new \RuntimeException('ERP tables are not initialized.');
        }

        $targetRaw = strtolower(trim((string)($input['target_status'] ?? '')));
        $targetStatus = match ($targetRaw) {
            'cancelled', 'canceled' => 'Cancelled',
            'paid'                  => 'Paid',
            default                 => throw new \InvalidArgumentException('Target status must be Paid or Cancelled.'),
        };

        $rawIds = is_array($input['invoice_ids'] ?? null) ? $input['invoice_ids'] : [];
        $invoiceIds = [];
        foreach ($rawIds as $rid) {
            $nid = (int)$rid;
            if ($nid > 0 && !in_array($nid, $invoiceIds, true)) {
                $invoiceIds[] = $nid;
            }
        }
        if (empty($invoiceIds)) {
            throw new \InvalidArgumentException('Please select at least one invoice to update.');
        }
        if (count($invoiceIds) > 200) {
            throw new \InvalidArgumentException('Maximum 200 invoices per bulk update batch.');
        }

        $batchId = 'BULK-' . date('Ymd-His') . '-' . strtoupper(substr(bin2hex(random_bytes(2)), 0, 4));
        $actorName = trim((string)($_SESSION['full_name'] ?? $_SESSION['username'] ?? 'User')) ?: 'User';
        $paymentMethod = trim((string)($input['payment_method'] ?? '')) ?: 'Verified Paid';
        $paymentRef = trim((string)($input['payment_ref'] ?? ''));
        $paidDateRaw = trim((string)($input['paid_date'] ?? ''));
        $paidDate = preg_match('/^\d{4}-\d{2}-\d{2}$/', $paidDateRaw) ? $paidDateRaw : '';
        $notes = trim((string)($input['notes'] ?? ''));
        $cancelReasonRaw = trim((string)($input['reason'] ?? ''));
        $sendEmail = filter_var($input['send_email'] ?? false, FILTER_VALIDATE_BOOLEAN);

        if ($targetStatus === 'Cancelled' && $cancelReasonRaw === '') {
            throw new \InvalidArgumentException('A cancellation reason is required when marking invoices Cancelled.');
        }

        $updated = [];
        $skipped = [];
        $failed = [];

        foreach ($invoiceIds as $invId) {
            $row = Connection::fetchOne(
                $conn,
                'SELECT erp_invoice_id, invoice_no, status, total_amount FROM erp_invoices WHERE erp_invoice_id = ? LIMIT 1',
                'i',
                [$invId]
            );
            if (!$row) {
                $failed[] = ['invoice_id' => $invId, 'invoice_no' => '#' . $invId, 'reason' => 'Invoice not found'];
                continue;
            }
            $invNo = trim((string)($row['invoice_no'] ?? ('#' . $invId)));
            $currStatus = trim((string)($row['status'] ?? 'Unpaid'));
            $currLower = strtolower($currStatus);

            if ($currLower === strtolower($targetStatus)) {
                $skipped[] = ['invoice_id' => $invId, 'invoice_no' => $invNo, 'reason' => "Already {$targetStatus}"];
                continue;
            }
            if ($targetStatus === 'Paid' && $currLower === 'draft') {
                $failed[] = ['invoice_id' => $invId, 'invoice_no' => $invNo, 'reason' => 'Draft invoice must be finalized first'];
                continue;
            }
            if (($targetStatus === 'Paid' && $currLower === 'cancelled') || ($targetStatus === 'Cancelled' && $currLower === 'paid')) {
                $failed[] = ['invoice_id' => $invId, 'invoice_no' => $invNo, 'reason' => "Cannot change {$currStatus} invoice to {$targetStatus} in bulk"];
                continue;
            }

            try {
                if ($targetStatus === 'Paid') {
                    $paidNote = $notes !== ''
                        ? "{$notes} [Batch: {$batchId}]"
                        : "Bulk physical invoice update [Batch: {$batchId}]";
                    self::verifyInvoicePaid(
                        $conn,
                        $invId,
                        $paymentMethod,
                        $paidNote,
                        $paymentRef,
                        ['send_email' => $sendEmail],
                        $paidDate
                    );
                } else {
                    $cReason = "{$cancelReasonRaw} [Batch: {$batchId}]";
                    self::cancelInvoice($conn, $invId, $cReason);
                }
                $updated[] = [
                    'invoice_id'      => $invId,
                    'invoice_no'      => $invNo,
                    'previous_status' => $currStatus,
                    'new_status'      => $targetStatus,
                    'total_amount'    => round((float)($row['total_amount'] ?? 0), 2),
                ];
            } catch (\Throwable $e) {
                $failed[] = ['invoice_id' => $invId, 'invoice_no' => $invNo, 'reason' => $e->getMessage()];
            }
        }

        $uCount = count($updated);
        $sCount = count($skipped);
        $fCount = count($failed);
        AuditLogService::writeActivity(
            $conn,
            "{$actorName} ran Bulk Invoice Status Update ({$targetStatus}, {$batchId}): {$uCount} updated, {$sCount} skipped, {$fCount} failed.",
            'Invoice'
        );

        return [
            'batch_id'      => $batchId,
            'target_status' => $targetStatus,
            'updated'       => $updated,
            'skipped'       => $skipped,
            'failed'        => $failed,
            'counts'        => [
                'updated' => $uCount,
                'skipped' => $sCount,
                'failed'  => $fCount,
            ],
        ];
    }

    /**
     * Update delivery_status and tracking_number on the Main Tracker row linked to an ERP Invoice.
     * Accessible inline inside Invoice Detail without unlocking payment/line-item billing fields.
     */
    public static function updateInvoiceTracking(
        mysqli $conn,
        int $invoiceId,
        ?string $deliveryStatus = null,
        ?string $trackingNumber = null
    ): array {
        InvoiceSyncService::ensureAccountingSchema($conn);
        if ($invoiceId <= 0 || !Connection::tableExists($conn, 'erp_invoices')) {
            throw new \InvalidArgumentException('Invalid invoice ID.');
        }

        $inv = Connection::fetchOne(
            $conn,
            'SELECT erp_invoice_id, invoice_no, status, is_verified, main_tracker_id FROM erp_invoices WHERE erp_invoice_id = ? LIMIT 1',
            'i',
            [$invoiceId]
        );
        if (!$inv) {
            throw new \RuntimeException('Invoice not found.', 404);
        }

        $role = RoleGuard::currentRole();
        $isDraft = strcasecmp((string)($inv['status'] ?? ''), 'Draft') === 0;
        if ($role === 'EMPLOYEE' && ((int)($inv['is_verified'] ?? 1) !== 1 || $isDraft)) {
            throw new \RuntimeException('You do not have permission to update this invoice.', 403);
        }
        if ($isDraft) {
            throw new \RuntimeException('Draft invoices do not have a delivery tracker record yet. Confirm the invoice first.', 409);
        }
        if (!Connection::tableExists($conn, 'mgp_maintracker')) {
            throw new \RuntimeException('Main Tracker table is unavailable.', 500);
        }

        $trackerId = (int)($inv['main_tracker_id'] ?? 0);
        if ($trackerId <= 0 && Connection::columnExists($conn, 'mgp_maintracker', 'erp_invoice_id')) {
            $mtMatch = Connection::fetchOne(
                $conn,
                'SELECT mgptracker_id FROM mgp_maintracker WHERE (is_deleted = 0 OR is_deleted IS NULL) AND erp_invoice_id = ? ORDER BY mgptracker_id DESC LIMIT 1',
                'i',
                [$invoiceId]
            );
            if ($mtMatch) {
                $trackerId = (int)$mtMatch['mgptracker_id'];
            }
        }
        if ($trackerId <= 0) {
            $syncRes = InvoiceSyncService::syncErpInvoiceToTrackers($conn, $invoiceId);
            $trackerId = (int)($syncRes['main_tracker_id'] ?? 0);
        }
        if ($trackerId <= 0) {
            throw new \RuntimeException('Unable to resolve Main Tracker record for this invoice.', 500);
        }

        $hasTrackCol = Connection::columnExists($conn, 'mgp_maintracker', 'tracking_number');

        $oldCols = $hasTrackCol
            ? 'account_name, inv_no, delivery_status, tracking_number'
            : 'account_name, inv_no, delivery_status';
        $old = Connection::fetchOne($conn, "SELECT {$oldCols} FROM mgp_maintracker WHERE mgptracker_id = ? LIMIT 1", 'i', [$trackerId]);
        if (!$old) {
            throw new \RuntimeException('Linked Main Tracker record not found.', 404);
        }

        $oldDel = trim((string)($old['delivery_status'] ?? ''));
        $oldTrk = $hasTrackCol ? trim((string)($old['tracking_number'] ?? '')) : '';
        $cleanDelivery = $deliveryStatus !== null ? mb_substr(trim($deliveryStatus), 0, 100) : $oldDel;
        $cleanTracking = $trackingNumber !== null ? mb_substr(trim($trackingNumber), 0, 255) : $oldTrk;

        $diffs = [];
        if ($oldDel !== $cleanDelivery) {
            $diffs[] = 'Delivery Status from ' . ($oldDel === '' ? 'N/A' : $oldDel) . ' to ' . ($cleanDelivery === '' ? 'N/A' : $cleanDelivery);
        }
        if ($hasTrackCol) {
            if ($oldTrk !== $cleanTracking) {
                $diffs[] = 'Tracking Number from ' . ($oldTrk === '' ? 'N/A' : $oldTrk) . ' to ' . ($cleanTracking === '' ? 'N/A' : $cleanTracking);
            }
            Connection::execute(
                $conn,
                'UPDATE mgp_maintracker SET delivery_status = ?, tracking_number = ? WHERE mgptracker_id = ?',
                'ssi',
                [$cleanDelivery, $cleanTracking, $trackerId]
            );
        } else {
            Connection::execute(
                $conn,
                'UPDATE mgp_maintracker SET delivery_status = ? WHERE mgptracker_id = ?',
                'si',
                [$cleanDelivery, $trackerId]
            );
        }

        if (!empty($diffs)) {
            $actorUpper = strtoupper((string)($_SESSION['full_name'] ?? $_SESSION['username'] ?? 'User'));
            $actorUser = (string)($_SESSION['username'] ?? '');
            $acctUpper = strtoupper((string)($old['account_name'] ?? ''));
            $invNoUpper = strtoupper((string)($inv['invoice_no'] ?? $old['inv_no'] ?? ''));
            $logDesc = "{$actorUpper} UPDATED {$acctUpper} (INV# {$invNoUpper}): " . implode(', ', $diffs);

            if (Connection::tableExists($conn, 'mgptracker_logs')) {
                Connection::execute($conn, 'INSERT INTO mgptracker_logs (mgptracker_id, description) VALUES (?, ?)', 'is', [$trackerId, $logDesc]);
            }
            if (Connection::tableExists($conn, 'log_entries')) {
                Connection::execute($conn, "INSERT INTO log_entries (date, description, log_type, username) VALUES (NOW(), ?, 'Main_tracker', ?)", 'ss', [$logDesc, $actorUser]);
            }
            AuditLogService::writeActivity($conn, $logDesc, 'Invoice');
        }

        return [
            'erp_invoice_id'  => $invoiceId,
            'tracker_id'      => $trackerId,
            'delivery_status' => $cleanDelivery,
            'tracking_number' => $hasTrackCol ? $cleanTracking : '',
        ];
    }

    /**
     * Normalize an invoice number key for consistent cross-tracker matching.
     */
    public static function normalizeInvoiceNoKey(string $invNo): string
    {
        $clean = strtoupper(trim(ltrim($invNo, "# \t")));
        return preg_replace('/\s+/', '', $clean) ?? '';
    }

    /**
     * Ensure cross-tracker schema links exist.
     */
    public static function ensureTrackerLinkSchema(mysqli $conn): void
    {
        InvoiceSyncService::ensureAccountingSchema($conn);
    }

    /**
     * Backfill any non-Draft OneUp ERP invoices missing from Main Tracker.
     */
    public static function syncMissingInvoicesToTracker(mysqli $conn): void
    {
        InvoiceSyncService::ensureAccountingSchema($conn);
        if (!Connection::tableExists($conn, 'erp_invoices') || !Connection::tableExists($conn, 'mgp_maintracker')) {
            return;
        }
        $hasMtCol = Connection::columnExists($conn, 'erp_invoices', 'main_tracker_id');
        if (!$hasMtCol) {
            return;
        }
        $missing = Connection::fetchAll(
            $conn,
            "SELECT erp_invoice_id
             FROM erp_invoices
             WHERE LOWER(COALESCE(status, 'draft')) <> 'draft'
               AND (main_tracker_id IS NULL OR main_tracker_id = 0)
             ORDER BY erp_invoice_id DESC
             LIMIT 40"
        );
        foreach ($missing as $m) {
            InvoiceSyncService::syncErpInvoiceToTrackers($conn, (int)$m['erp_invoice_id']);
        }
    }

    /**
     * Backfill any Main Tracker invoices missing from OneUp ERP erp_invoices.
     */
    public static function syncMissingTrackerInvoicesToErp(mysqli $conn): int
    {
        return InvoiceSyncService::syncMissingTrackerInvoicesToErp($conn);
    }

    /**
     * Bridge legacy Tracker status updates into InvoiceSyncService settlement / cancellation.
     */
    public static function syncInvoiceStatusFromTracker(
        mysqli $conn,
        string $invoiceNo,
        string $newStatus,
        int $customerId = 0,
        ?int $erpInvoiceId = 0,
        int $trackerId = 0
    ): array {
        $erpInvoiceId = (int)($erpInvoiceId ?? 0);
        InvoiceSyncService::ensureAccountingSchema($conn);
        $cleanStatus = trim($newStatus);
        $upper = strtoupper($cleanStatus);

        if ($erpInvoiceId <= 0 && trim($invoiceNo) !== '' && Connection::tableExists($conn, 'erp_invoices')) {
            $normKey = self::normalizeInvoiceNoKey($invoiceNo);
            $inv = $customerId > 0
                ? Connection::fetchOne(
                    $conn,
                    "SELECT erp_invoice_id FROM erp_invoices WHERE customer_id = ? AND (UPPER(TRIM(invoice_no)) = ? OR REPLACE(UPPER(TRIM(LEADING '#' FROM TRIM(invoice_no))), ' ', '') = ?) LIMIT 1",
                    'iss',
                    [$customerId, strtoupper(trim($invoiceNo)), $normKey]
                )
                : Connection::fetchOne(
                    $conn,
                    "SELECT erp_invoice_id FROM erp_invoices WHERE (UPPER(TRIM(invoice_no)) = ? OR REPLACE(UPPER(TRIM(LEADING '#' FROM TRIM(invoice_no))), ' ', '') = ?) LIMIT 1",
                    'ss',
                    [strtoupper(trim($invoiceNo)), $normKey]
                );
            if ($inv) {
                $erpInvoiceId = (int)$inv['erp_invoice_id'];
            }
        }

        if ($trackerId > 0 && $erpInvoiceId > 0 && Connection::tableExists($conn, 'mgp_maintracker') && Connection::columnExists($conn, 'mgp_maintracker', 'erp_invoice_id')) {
            Connection::execute(
                $conn,
                'UPDATE mgp_maintracker SET erp_invoice_id = ? WHERE mgptracker_id = ? AND (erp_invoice_id IS NULL OR erp_invoice_id = 0)',
                'ii',
                [$erpInvoiceId, $trackerId]
            );
        }

        if (in_array($upper, ['CANCELLED', 'CANCELED'], true)) {
            if ($erpInvoiceId > 0) {
                try {
                    InvoiceSyncService::syncInvoiceCancellation($conn, $erpInvoiceId, 'Cancelled via Tracker update', [
                        'id'   => (int)($_SESSION['user_id'] ?? 0),
                        'name' => (string)($_SESSION['full_name'] ?? $_SESSION['username'] ?? 'User'),
                    ]);
                    return ['changed' => true];
                } catch (\Throwable $e) {
                    error_log('syncInvoiceStatusFromTracker cancel skipped: ' . $e->getMessage());
                    return ['changed' => false];
                }
            }
            if ($trackerId > 0 && Connection::tableExists($conn, 'mgp_maintracker')) {
                Connection::execute($conn, "UPDATE mgp_maintracker SET payment_status = 'CANCELLED' WHERE mgptracker_id = ?", 'i', [$trackerId]);
            }
            if (trim($invoiceNo) !== '' && Connection::tableExists($conn, 'invoice')) {
                $bare = strtoupper(trim(ltrim($invoiceNo, "# \t")));
                if ($customerId > 0) {
                    Connection::execute(
                        $conn,
                        "UPDATE invoice SET status = 'CANCELLED' WHERE (customerID = ? OR customerID = 0) AND UPPER(TRIM(LEADING '#' FROM TRIM(invoice_no))) = ?",
                        'is',
                        [$customerId, $bare]
                    );
                } else {
                    Connection::execute(
                        $conn,
                        "UPDATE invoice SET status = 'CANCELLED' WHERE UPPER(TRIM(LEADING '#' FROM TRIM(invoice_no))) = ?",
                        's',
                        [$bare]
                    );
                }
            }
            return ['changed' => true];
        }

        InvoiceSyncService::recalculateInvoiceSettlement(
            $conn,
            $erpInvoiceId > 0 ? $erpInvoiceId : null,
            $trackerId > 0 ? $trackerId : null,
            trim($invoiceNo) !== '' ? trim($invoiceNo) : null,
            $customerId > 0 ? $customerId : null
        );
        return ['changed' => true];
    }
}
