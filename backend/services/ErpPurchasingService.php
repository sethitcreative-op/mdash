<?php

namespace Mdash\Services;

use Mdash\Access\RoleGuard;
use Mdash\Database\Connection;
use mysqli;

require_once MDASH_BACKEND_ROOT . '/access/TextNormalizer.php';
require_once MDASH_BACKEND_ROOT . '/access/UploadGuard.php';


/**
 * ERP Purchase Orders, Inventory Receiving Notes & Supplier Payable Payment Service
 */
class ErpPurchasingService
{
    public static function listPurchaseOrders(mysqli $conn, string $q = '', string $status = 'All'): array
    {
        if (!Connection::tableExists($conn, 'erp_purchase_orders')) {
            return [];
        }
        $where = ['1=1'];
        $types = '';
        $params = [];
        if (trim($q) !== '') {
            $like = '%' . trim($q) . '%';
            $where[] = '(po.po_code LIKE ? OR v.vendor_name LIKE ? OR po.ref_number LIKE ?)';
            array_push($params, $like, $like, $like);
            $types .= 'sss';
        }
        if ($status !== '' && strcasecmp($status, 'All') !== 0) {
            $where[] = 'po.status = ?';
            $params[] = $status;
            $types .= 's';
        }
        $whereSql = 'WHERE ' . implode(' AND ', $where);

        return Connection::fetchAll(
            $conn,
            "SELECT po.*, COALESCE(v.vendor_name, 'Unknown') AS vendor_name
             FROM erp_purchase_orders po
             LEFT JOIN erp_vendors v ON po.vendor_id = v.vendor_id
             {$whereSql}
             ORDER BY po.po_id DESC LIMIT 200",
            $types,
            $params
        );
    }

    public static function getPurchaseOrderDetail(mysqli $conn, int $id): ?array
    {
        if (!Connection::tableExists($conn, 'erp_purchase_orders')) {
            return null;
        }
        $hdr = Connection::fetchOne(
            $conn,
            'SELECT po.*, COALESCE(v.vendor_name, "") AS vendor_name
             FROM erp_purchase_orders po
             LEFT JOIN erp_vendors v ON po.vendor_id = v.vendor_id
             WHERE po.po_id = ? LIMIT 1',
            'i',
            [$id]
        );
        if (!$hdr) {
            return null;
        }
        $hdr['items'] = Connection::fetchAll($conn, 'SELECT * FROM erp_purchase_order_items WHERE po_id = ? ORDER BY po_item_id ASC', 'i', [$id]);
        return $hdr;
    }

    public static function savePurchaseOrder(mysqli $conn, array $input): array
    {
        if (!Connection::tableExists($conn, 'erp_purchase_orders')) {
            throw new \RuntimeException('ERP schema is not initialized.');
        }
        $id = (int)($input['po_id'] ?? 0);
        $vendorId = (int)($input['vendor_id'] ?? 0);
        if ($vendorId <= 0) {
            throw new \InvalidArgumentException('Please select a Vendor.');
        }
        $items = is_array($input['items'] ?? null) ? $input['items'] : [];
        if (empty($items)) {
            throw new \InvalidArgumentException('At least one product line item is required.');
        }

        $vendor = Connection::fetchOne($conn, 'SELECT billing_address FROM erp_vendors WHERE vendor_id = ? LIMIT 1', 'i', [$vendorId]);
        $vendorAddr = (string)($vendor['billing_address'] ?? '');

        $calc = ErpDirectoryService::computeTotals($items, (float)($input['discount_rate'] ?? 0));
        $recipient = trim((string)($input['recipient_contact'] ?? ''));
        $refNum = trim((string)($input['ref_number'] ?? ''));
        $poDate = preg_match('/^\d{4}-\d{2}-\d{2}$/', (string)($input['po_date'] ?? '')) ? (string)$input['po_date'] : date('Y-m-d');
        $terms = trim((string)($input['payment_terms'] ?? 'Due on receipt')) ?: 'Due on receipt';
        $discRate = min(100.0, max(0.0, (float)($input['discount_rate'] ?? 0)));
        $docNote = trim((string)($input['document_note'] ?? ''));
        $attachFile = basename(trim((string)($input['attachment_file'] ?? '')));
        $userId = (int)($_SESSION['user_id'] ?? 0);

        $conn->begin_transaction();
        try {
            if ($id <= 0) {
                $tmpCode = 'TMP-' . bin2hex(random_bytes(4));
                $id = Connection::insert(
                    $conn,
                    "INSERT INTO erp_purchase_orders
                        (po_code, vendor_id, vendor_address, recipient_contact, ref_number, po_date, payment_terms, status, discount_rate, subtotal, discount_amount, total_amount, document_note, attachment_file, created_by)
                     VALUES (?, ?, ?, ?, ?, ?, ?, 'Not Received', ?, ?, ?, ?, ?, ?, ?)",
                    'sisssssddddssi',
                    [
                        $tmpCode,
                        $vendorId,
                        $vendorAddr,
                        $recipient,
                        $refNum,
                        $poDate,
                        $terms,
                        $discRate,
                        $calc['subtotal'],
                        $calc['discAmt'],
                        $calc['total'],
                        $docNote,
                        $attachFile,
                        $userId,
                    ]
                );
                $poCode = 'CPO-' . (1000 + $id);
                Connection::execute($conn, 'UPDATE erp_purchase_orders SET po_code = ? WHERE po_id = ?', 'si', [$poCode, $id]);
            } else {
                $existing = Connection::fetchOne($conn, 'SELECT status FROM erp_purchase_orders WHERE po_id = ? LIMIT 1 FOR UPDATE', 'i', [$id]);
                if (!$existing) {
                    throw new \RuntimeException('Purchase order not found.', 404);
                }
                if (in_array((string)($existing['status'] ?? ''), ['Received', 'Billed'], true)) {
                    throw new \RuntimeException('Received or Billed purchase orders are locked and cannot be edited.', 409);
                }
                Connection::execute(
                    $conn,
                    'UPDATE erp_purchase_orders
                     SET vendor_id = ?, vendor_address = ?, recipient_contact = ?, ref_number = ?, po_date = ?, payment_terms = ?, discount_rate = ?, subtotal = ?, discount_amount = ?, total_amount = ?, document_note = ?, attachment_file = ?
                     WHERE po_id = ?',
                    'isssssddddssi',
                    [$vendorId, $vendorAddr, $recipient, $refNum, $poDate, $terms, $discRate, $calc['subtotal'], $calc['discAmt'], $calc['total'], $docNote, $attachFile, $id]
                );
                Connection::execute($conn, 'DELETE FROM erp_purchase_order_items WHERE po_id = ?', 'i', [$id]);
            }

            foreach ($items as $it) {
                $desc = trim((string)($it['description'] ?? ''));
                if ($desc === '') {
                    continue;
                }
                $prodId = !empty($it['product_id']) ? (int)$it['product_id'] : null;
                $sku = trim((string)($it['sku'] ?? ''));
                $packQty = max(0.01, (float)($it['pack_qty'] ?? 1));
                $qty = max(0.0, (float)($it['qty'] ?? 0));
                $outQty = isset($it['outstanding_qty']) ? max(0.0, (float)$it['outstanding_qty']) : $qty;
                $unitPrice = max(0.0, (float)($it['unit_price'] ?? 0));
                $discPct = min(100.0, max(0.0, (float)($it['discount_pct'] ?? 0)));
                $lineTotal = round($qty * $unitPrice * (1 - $discPct / 100), 2);

                Connection::execute(
                    $conn,
                    'INSERT INTO erp_purchase_order_items (po_id, product_id, sku, description, pack_qty, qty, outstanding_qty, unit_price, discount_pct, line_total)
                     VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)',
                    'iissdddddd',
                    [$id, $prodId, $sku, $desc, $packQty, $qty, $outQty, $unitPrice, $discPct, $lineTotal]
                );
            }

            $conn->commit();
        } catch (\Throwable $e) {
            $conn->rollback();
            throw $e;
        }

        return self::getPurchaseOrderDetail($conn, $id) ?: [];
    }

    public static function receivePurchaseOrder(mysqli $conn, int $poId, string $supInv, string $receiveDate, string $notes = ''): array
    {
        InvoiceSyncService::ensureAccountingSchema($conn);
        if (!Connection::tableExists($conn, 'erp_receiving_notes')) {
            throw new \RuntimeException('ERP schema is not initialized.');
        }
        if (trim($supInv) === '') {
            throw new \InvalidArgumentException('Supplier Invoice / Ref # is required.');
        }

        $rDate = preg_match('/^\d{4}-\d{2}-\d{2}$/', $receiveDate) ? $receiveDate : date('Y-m-d');
        $userId = (int)($_SESSION['user_id'] ?? 0);

        $conn->begin_transaction();
        try {
            $po = Connection::fetchOne(
                $conn,
                "SELECT po.*, COALESCE(v.payment_terms_label, po.payment_terms, 'Due on receipt') AS resolved_terms
                 FROM erp_purchase_orders po
                 LEFT JOIN erp_vendors v ON v.vendor_id = po.vendor_id
                 WHERE po.po_id = ? LIMIT 1 FOR UPDATE",
                'i',
                [$poId]
            );
            if (!$po) {
                throw new \RuntimeException('Purchase order not found.', 404);
            }
            if (in_array((string)($po['status'] ?? ''), ['Received', 'Billed'], true)) {
                throw new \RuntimeException('Purchase order has already been received or billed.', 409);
            }

            $poItems = [];
            if (Connection::tableExists($conn, 'erp_purchase_order_items')) {
                $poItems = Connection::fetchAll($conn, 'SELECT product_id, qty, outstanding_qty FROM erp_purchase_order_items WHERE po_id = ? FOR UPDATE', 'i', [$poId]);
                $remQty = 0.0;
                foreach ($poItems as $pi) {
                    $remQty += max(0.0, (float)($pi['outstanding_qty'] ?? $pi['qty'] ?? 0));
                }
                if (!empty($poItems) && $remQty <= 0.004) {
                    throw new \RuntimeException('All line items on this purchase order have already been received.', 409);
                }
            }

            $terms = trim((string)($po['payment_terms'] ?: $po['resolved_terms'] ?: 'Due on receipt'));
            $dueMeta = InvoiceSyncService::resolveTermsAndDueDate($rDate, $terms);
            $tmpRnCode = 'TMP-' . bin2hex(random_bytes(4));

            $hasApCols = Connection::columnExists($conn, 'erp_receiving_notes', 'due_date');
            if ($hasApCols) {
                $rnId = Connection::insert(
                    $conn,
                    "INSERT INTO erp_receiving_notes (rn_code, po_id, vendor_id, supplier_invoice_no, receive_date, payment_terms, due_date, total_amount, amount_paid, status, payment_status, notes, created_by)
                     VALUES (?, ?, ?, ?, ?, ?, ?, ?, 0.00, 'To Bill', 'Unpaid', ?, ?)",
                    'siissssdsi',
                    [$tmpRnCode, $poId, $po['vendor_id'], $supInv, $rDate, $dueMeta['label'], $dueMeta['due_date'], $po['total_amount'], $notes, $userId]
                );
            } else {
                $rnId = Connection::insert(
                    $conn,
                    "INSERT INTO erp_receiving_notes (rn_code, po_id, vendor_id, supplier_invoice_no, receive_date, total_amount, status, notes, created_by)
                     VALUES (?, ?, ?, ?, ?, ?, 'To Bill', ?, ?)",
                    'siissdsi',
                    [$tmpRnCode, $poId, $po['vendor_id'], $supInv, $rDate, $po['total_amount'], $notes, $userId]
                );
            }
            $rnCode = 'RN-' . (1000 + $rnId);
            Connection::execute($conn, 'UPDATE erp_receiving_notes SET rn_code = ? WHERE rn_id = ?', 'si', [$rnCode, $rnId]);

            // Increment product inventory stock for catalog items received
            if (!empty($poItems) && Connection::columnExists($conn, 'products', 'stock_qty')) {
                foreach ($poItems as $pi) {
                    $pid = (int)($pi['product_id'] ?? 0);
                    $addQty = (int)round((float)($pi['outstanding_qty'] ?? $pi['qty'] ?? 0));
                    if ($pid > 0 && $addQty > 0) {
                        Connection::execute($conn, 'UPDATE products SET stock_qty = GREATEST(0, COALESCE(stock_qty, 0)) + ? WHERE id = ?', 'ii', [$addQty, $pid]);
                    }
                }
            }

            Connection::execute(
                $conn,
                "UPDATE erp_purchase_orders SET status = 'Received', supplier_invoice_no = ? WHERE po_id = ?",
                'si',
                [$supInv, $poId]
            );
            Connection::execute($conn, 'UPDATE erp_purchase_order_items SET outstanding_qty = 0 WHERE po_id = ?', 'i', [$poId]);
            $conn->commit();
            return ['rn_id' => $rnId, 'rn_code' => $rnCode, 'due_date' => $dueMeta['due_date']];
        } catch (\Throwable $e) {
            $conn->rollback();
            throw $e;
        }
    }

    public static function listReceivingNotes(mysqli $conn, string $q = '', string $status = 'All'): array
    {
        InvoiceSyncService::ensureAccountingSchema($conn);
        if (!Connection::tableExists($conn, 'erp_receiving_notes')) {
            return [];
        }
        $where = ['1=1'];
        $types = '';
        $params = [];
        if (trim($q) !== '') {
            $like = '%' . trim($q) . '%';
            $where[] = '(rn.rn_code LIKE ? OR po.po_code LIKE ? OR rn.supplier_invoice_no LIKE ? OR v.vendor_name LIKE ?)';
            array_push($params, $like, $like, $like, $like);
            $types .= 'ssss';
        }
        if ($status !== '' && strcasecmp($status, 'All') !== 0) {
            $where[] = 'rn.status = ?';
            $params[] = $status;
            $types .= 's';
        }
        $whereSql = 'WHERE ' . implode(' AND ', $where);

        return Connection::fetchAll(
            $conn,
            "SELECT rn.*, COALESCE(po.po_code, '') AS po_code, COALESCE(v.vendor_name, 'Unknown') AS vendor_name
             FROM erp_receiving_notes rn
             LEFT JOIN erp_purchase_orders po ON rn.po_id = po.po_id
             LEFT JOIN erp_vendors v ON rn.vendor_id = v.vendor_id
             {$whereSql}
             ORDER BY rn.rn_id DESC LIMIT 200",
            $types,
            $params
        );
    }

    public static function markReceivingNoteBilled(mysqli $conn, int $rnId): bool
    {
        $rn = Connection::fetchOne($conn, 'SELECT po_id FROM erp_receiving_notes WHERE rn_id = ? LIMIT 1', 'i', [$rnId]);
        if (!$rn) {
            throw new \RuntimeException('Receiving note not found.');
        }
        Connection::execute($conn, "UPDATE erp_receiving_notes SET status = 'Billed' WHERE rn_id = ?", 'i', [$rnId]);
        Connection::execute($conn, "UPDATE erp_purchase_orders SET status = 'Billed' WHERE po_id = ?", 'i', [(int)$rn['po_id']]);
        return true;
    }

    /**
     * Records vendor bill payment status (Paid / Partial / Unpaid) for Purchasing Payables tracking.
     */
    public static function markReceivingNotePayment(mysqli $conn, array $input): array
    {
        InvoiceSyncService::ensureAccountingSchema($conn);
        $rnId = (int)($input['rn_id'] ?? 0);
        if ($rnId <= 0) {
            throw new \InvalidArgumentException('Receiving Note ID is required.');
        }
        $rn = Connection::fetchOne(
            $conn,
            "SELECT rn.*, COALESCE(v.vendor_name, 'Vendor') AS vendor_name
             FROM erp_receiving_notes rn
             LEFT JOIN erp_vendors v ON v.vendor_id = rn.vendor_id
             WHERE rn.rn_id = ? LIMIT 1",
            'i',
            [$rnId]
        );
        if (!$rn) {
            throw new \RuntimeException('Receiving note not found.', 404);
        }

        $total = round((float)$rn['total_amount'], 2);
        $payStatus = ucfirst(strtolower(trim((string)($input['payment_status'] ?? 'Paid'))));
        if (!in_array($payStatus, ['Paid', 'Partial', 'Unpaid'], true)) {
            $payStatus = 'Paid';
        }

        $amtPaid = isset($input['amount_paid']) && is_numeric($input['amount_paid'])
            ? round(max(0.0, min($total, (float)$input['amount_paid'])), 2)
            : ($payStatus === 'Paid' ? $total : 0.0);

        if ($payStatus === 'Paid' && $amtPaid <= 0) {
            $amtPaid = $total;
        }
        if ($amtPaid >= $total - 0.004 && $total > 0) {
            $payStatus = 'Paid';
            $amtPaid = $total;
        } elseif ($amtPaid > 0.004) {
            $payStatus = 'Partial';
        } else {
            $payStatus = 'Unpaid';
            $amtPaid = 0.0;
        }

        $paidDate = ($payStatus === 'Unpaid')
            ? null
            : (preg_match('/^\d{4}-\d{2}-\d{2}$/', trim((string)($input['paid_date'] ?? ''))) ? trim((string)$input['paid_date']) : date('Y-m-d'));
        $payMethod = ($payStatus === 'Unpaid') ? null : trim((string)($input['payment_method'] ?? 'ACH'));
        $payRef = ($payStatus === 'Unpaid') ? null : trim((string)($input['payment_ref'] ?? ''));
        $userId = (int)($_SESSION['user_id'] ?? 0);
        $actorName = (string)($_SESSION['full_name'] ?? $_SESSION['username'] ?? 'User');

        Connection::execute(
            $conn,
            "UPDATE erp_receiving_notes
             SET status = CASE WHEN ? IN ('Paid', 'Partial') THEN 'Billed' ELSE status END,
                 payment_status = ?, amount_paid = ?, paid_date = ?, payment_method = ?, payment_ref = ?, paid_by = ?, paid_by_name = ?
             WHERE rn_id = ?",
            'ssdsssisi',
            [$payStatus, $payStatus, $amtPaid, $paidDate, $payMethod, $payRef, $userId, $actorName, $rnId]
        );
        if ($payStatus !== 'Unpaid' && !empty($rn['po_id'])) {
            Connection::execute($conn, "UPDATE erp_purchase_orders SET status = 'Billed' WHERE po_id = ?", 'i', [(int)$rn['po_id']]);
        }

        AuditLogService::writeActivity(
            $conn,
            "{$actorName} updated Vendor Bill {$rn['rn_code']} ({$rn['vendor_name']}, Sup Inv #{$rn['supplier_invoice_no']}) to {$payStatus} ($" . number_format($amtPaid, 2) . ').',
            'Payable'
        );

        return Connection::fetchOne($conn, 'SELECT * FROM erp_receiving_notes WHERE rn_id = ? LIMIT 1', 'i', [$rnId]) ?: [];
    }
}
