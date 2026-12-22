<?php

namespace Mdash\Services;

use Mdash\Access\RoleGuard;
use Mdash\Database\Connection;
use mysqli;

require_once MDASH_BACKEND_ROOT . '/access/TextNormalizer.php';
require_once MDASH_BACKEND_ROOT . '/access/UploadGuard.php';


/**
 * ERP Quotes, Sales Orders, Verification Workflow & SO -> Invoice Conversion Service
 */
class ErpQuoteSalesService
{
    public static function listQuotes(mysqli $conn, string $q = '', string $status = 'All'): array
    {
        if (!Connection::tableExists($conn, 'erp_quotes')) {
            return [];
        }
        $hasUserJoin = Connection::tableExists($conn, 'user') && Connection::columnExists($conn, 'erp_quotes', 'created_by');
        $where = ['1=1'];
        $types = '';
        $params = [];

        if (trim($q) !== '') {
            $like = '%' . trim($q) . '%';
            if ($hasUserJoin) {
                $where[] = '(qt.quote_code LIKE ? OR c.customer_name LIKE ? OR qt.recipient_contact LIKE ? OR u.emp_name LIKE ? OR u.emp_user LIKE ?)';
                array_push($params, $like, $like, $like, $like, $like);
                $types .= 'sssss';
            } else {
                $where[] = '(qt.quote_code LIKE ? OR c.customer_name LIKE ? OR qt.recipient_contact LIKE ?)';
                array_push($params, $like, $like, $like);
                $types .= 'sss';
            }
        }
        if ($status !== '' && strcasecmp($status, 'All') !== 0) {
            $where[] = 'qt.status = ?';
            $params[] = $status;
            $types .= 's';
        }
        $whereSql = 'WHERE ' . implode(' AND ', $where);
        $userSelect = $hasUserJoin
            ? "COALESCE(NULLIF(TRIM(u.emp_name), ''), NULLIF(TRIM(u.emp_user), ''), '') AS created_by_name,"
            : "'' AS created_by_name,";
        $userJoin = $hasUserJoin ? 'LEFT JOIN `user` u ON qt.created_by = u.emp_id' : '';

        return Connection::fetchAll(
            $conn,
            "SELECT qt.*, COALESCE(c.customer_name, 'Unknown') AS customer_name,
                    {$userSelect}
                    (SELECT COUNT(*) FROM erp_quote_items it WHERE it.quote_id = qt.quote_id) AS item_count
             FROM erp_quotes qt
             LEFT JOIN customer c ON qt.customer_id = c.customer_id
             {$userJoin}
             {$whereSql}
             ORDER BY qt.quote_id DESC LIMIT 200",
            $types,
            $params
        );
    }

    public static function getQuoteDetail(mysqli $conn, int $id): ?array
    {
        if (!Connection::tableExists($conn, 'erp_quotes')) {
            return null;
        }
        $hasUserJoin = Connection::tableExists($conn, 'user') && Connection::columnExists($conn, 'erp_quotes', 'created_by');
        $userSelect = $hasUserJoin
            ? ", COALESCE(NULLIF(TRIM(u.emp_name), ''), NULLIF(TRIM(u.emp_user), ''), '') AS created_by_name"
            : ", '' AS created_by_name";
        $userJoin = $hasUserJoin ? 'LEFT JOIN `user` u ON qt.created_by = u.emp_id' : '';
        $hdr = Connection::fetchOne(
            $conn,
            "SELECT qt.*, COALESCE(c.customer_name, '') AS customer_name{$userSelect}
             FROM erp_quotes qt
             LEFT JOIN customer c ON qt.customer_id = c.customer_id
             {$userJoin}
             WHERE qt.quote_id = ? LIMIT 1",
            'i',
            [$id]
        );
        if (!$hdr) {
            return null;
        }
        $hdr['items'] = Connection::tableExists($conn, 'erp_quote_items')
            ? Connection::fetchAll($conn, 'SELECT * FROM erp_quote_items WHERE quote_id = ? ORDER BY quote_item_id ASC', 'i', [$id])
            : [];
        return $hdr;
    }

    public static function saveQuote(mysqli $conn, array $input): array
    {
        if (!Connection::tableExists($conn, 'erp_quotes') || !Connection::tableExists($conn, 'erp_quote_items')) {
            throw new \RuntimeException('Quotes schema has not been migrated yet. Run 003_admin_sales_quotes_verification.sql.');
        }

        $id = (int)($input['quote_id'] ?? 0);
        $customerId = (int)($input['customer_id'] ?? 0);
        if ($customerId <= 0) {
            throw new \InvalidArgumentException('Please select a Customer / Lead.');
        }
        $items = is_array($input['items'] ?? null) ? $input['items'] : [];
        if (empty($items)) {
            throw new \InvalidArgumentException('At least one line item is required.');
        }

        $discRate = min(100.0, max(0.0, (float)($input['discount_rate'] ?? 0)));
        $calc = ErpDirectoryService::computeTotals($items, $discRate);
        $recipient = trim((string)($input['recipient_contact'] ?? ''));
        $address = trim((string)($input['address'] ?? $input['shipping_address'] ?? ''));
        $billingAddr = trim((string)($input['billing_address'] ?? $address));
        $quoteDate = preg_match('/^\d{4}-\d{2}-\d{2}$/', (string)($input['quote_date'] ?? '')) ? (string)$input['quote_date'] : date('Y-m-d');
        $expiryDate = preg_match('/^\d{4}-\d{2}-\d{2}$/', (string)($input['expiry_date'] ?? '')) ? (string)$input['expiry_date'] : null;
        $terms = trim((string)($input['payment_terms'] ?? 'Due on receipt')) ?: 'Due on receipt';
        $allowedStatuses = ['Draft', 'Sent', 'Accepted', 'Declined'];
        $rawStatus = trim((string)($input['status'] ?? 'Draft'));
        if (strcasecmp($rawStatus, 'Rejected') === 0) {
            $rawStatus = 'Declined';
        }
        $status = in_array($rawStatus, $allowedStatuses, true) ? $rawStatus : 'Draft';
        $docNote = trim((string)($input['document_note'] ?? ''));
        $attachFile = basename(trim((string)($input['attachment_file'] ?? '')));
        $userId = (int)($_SESSION['user_id'] ?? 0);
        $actor = (string)($_SESSION['full_name'] ?? $_SESSION['username'] ?? 'User');

        $conn->begin_transaction();
        try {
            $quoteCode = '';
            if ($id <= 0) {
                $tmpCode = 'TMP-' . bin2hex(random_bytes(4));
                $id = Connection::insert(
                    $conn,
                    'INSERT INTO erp_quotes
                        (quote_code, customer_id, recipient_contact, shipping_address, billing_address, quote_date, expiry_date, payment_terms, status, discount_rate, subtotal, discount_amount, total_amount, document_note, attachment_file, created_by)
                     VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)',
                    'sisssssssddddssi',
                    [
                        $tmpCode,
                        $customerId,
                        $recipient,
                        $address,
                        $billingAddr,
                        $quoteDate,
                        $expiryDate,
                        $terms,
                        $status,
                        $discRate,
                        $calc['subtotal'],
                        $calc['discAmt'],
                        $calc['total'],
                        $docNote,
                        $attachFile,
                        $userId,
                    ]
                );
                $quoteCode = 'QUO-' . (1000 + $id);
                Connection::execute($conn, 'UPDATE erp_quotes SET quote_code = ? WHERE quote_id = ?', 'si', [$quoteCode, $id]);
            } else {
                $existing = Connection::fetchOne($conn, 'SELECT quote_code, status FROM erp_quotes WHERE quote_id = ? LIMIT 1 FOR UPDATE', 'i', [$id]);
                if (!$existing) {
                    throw new \RuntimeException('Quote not found.', 404);
                }
                if ($existing['status'] === 'Converted') {
                    throw new \RuntimeException('Converted quotes are locked and cannot be edited.', 409);
                }
                $quoteCode = (string)$existing['quote_code'];
                Connection::execute(
                    $conn,
                    'UPDATE erp_quotes
                     SET customer_id = ?, recipient_contact = ?, shipping_address = ?, billing_address = ?, quote_date = ?, expiry_date = ?, payment_terms = ?, status = ?, discount_rate = ?, subtotal = ?, discount_amount = ?, total_amount = ?, document_note = ?, attachment_file = ?
                     WHERE quote_id = ?',
                    'isssssssddddssi',
                    [
                        $customerId,
                        $recipient,
                        $address,
                        $billingAddr,
                        $quoteDate,
                        $expiryDate,
                        $terms,
                        $status,
                        $discRate,
                        $calc['subtotal'],
                        $calc['discAmt'],
                        $calc['total'],
                        $docNote,
                        $attachFile,
                        $id,
                    ]
                );
                Connection::execute($conn, 'DELETE FROM erp_quote_items WHERE quote_id = ?', 'i', [$id]);
            }

            ErpDirectoryService::insertDocumentItems($conn, 'erp_quote_items', 'quote_id', $id, $items);
            $conn->commit();
        } catch (\Throwable $e) {
            $conn->rollback();
            throw $e;
        }

        AuditLogService::writeActivity($conn, "{$actor} saved Quote {$quoteCode} ({$status}, Total: $" . number_format($calc['total'], 2) . ').', 'ERP Quote');
        return self::getQuoteDetail($conn, $id) ?: [];
    }

    public static function convertQuoteToSalesOrder(mysqli $conn, int $quoteId): array
    {
        if (!Connection::tableExists($conn, 'erp_quotes') || !Connection::tableExists($conn, 'erp_sales_orders')) {
            throw new \RuntimeException('ERP Quotes schema is not initialized.');
        }
        $quote = self::getQuoteDetail($conn, $quoteId);
        if (!$quote) {
            throw new \RuntimeException('Quote not found.', 404);
        }
        if ($quote['status'] === 'Converted') {
            throw new \RuntimeException('Quote has already been converted to a Sales Order.', 409);
        }
        if (in_array($quote['status'], ['Rejected', 'Declined'], true)) {
            throw new \RuntimeException($quote['status'] . ' quotes cannot be converted to a Sales Order.', 400);
        }

        $userId = (int)($_SESSION['user_id'] ?? 0);
        $actor = (string)($_SESSION['full_name'] ?? $_SESSION['username'] ?? 'User');
        $today = date('Y-m-d');

        $conn->begin_transaction();
        try {
            $quoteLocked = Connection::fetchOne($conn, 'SELECT status FROM erp_quotes WHERE quote_id = ? LIMIT 1 FOR UPDATE', 'i', [$quoteId]);
            if (!$quoteLocked) {
                throw new \RuntimeException('Quote not found.', 404);
            }
            if ($quoteLocked['status'] === 'Converted') {
                throw new \RuntimeException('Quote has already been converted to a Sales Order.', 409);
            }
            if (in_array($quoteLocked['status'], ['Rejected', 'Declined'], true)) {
                throw new \RuntimeException($quoteLocked['status'] . ' quotes cannot be converted to a Sales Order.', 400);
            }

            $tmpSoCode = 'TMP-' . bin2hex(random_bytes(4));
            $soId = Connection::insert(
                $conn,
                "INSERT INTO erp_sales_orders
                    (so_code, customer_id, recipient_contact, shipping_address, billing_address, po_number, order_date, delivery_date, payment_terms, status, discount_rate, subtotal, discount_amount, total_amount, document_note, attachment_file, created_by)
                 VALUES (?, ?, ?, ?, ?, ?, ?, NULL, ?, 'Open', ?, ?, ?, ?, ?, ?, ?)",
                'sissssssddddssi',
                [
                    $tmpSoCode,
                    (int)$quote['customer_id'],
                    (string)($quote['recipient_contact'] ?? ''),
                    (string)($quote['shipping_address'] ?? ''),
                    (string)($quote['billing_address'] ?? ''),
                    (string)$quote['quote_code'],
                    $today,
                    (string)($quote['payment_terms'] ?? 'Due on receipt'),
                    (float)($quote['discount_rate'] ?? 0),
                    (float)($quote['subtotal'] ?? 0),
                    (float)($quote['discount_amount'] ?? 0),
                    (float)($quote['total_amount'] ?? 0),
                    (string)($quote['document_note'] ?? ''),
                    (string)($quote['attachment_file'] ?? ''),
                    $userId,
                ]
            );
            $soCode = 'CORD-' . (1000 + $soId);
            Connection::execute($conn, 'UPDATE erp_sales_orders SET so_code = ? WHERE so_header_id = ?', 'si', [$soCode, $soId]);

            ErpDirectoryService::insertDocumentItems($conn, 'erp_sales_order_items', 'so_header_id', $soId, $quote['items'] ?? []);

            Connection::execute(
                $conn,
                "UPDATE erp_quotes SET status = 'Converted', converted_so_id = ?, converted_so_code = ? WHERE quote_id = ?",
                'isi',
                [$soId, $soCode, $quoteId]
            );
            $conn->commit();
        } catch (\Throwable $e) {
            $conn->rollback();
            throw $e;
        }

        AuditLogService::writeActivity($conn, "{$actor} converted Quote {$quote['quote_code']} to Sales Order {$soCode}.", 'ERP Quote');
        return self::getSalesOrderDetail($conn, $soId) ?: [];
    }

    public static function ensureSalesOrderCreditColumns(mysqli $conn): void
    {
        if (!Connection::tableExists($conn, 'erp_sales_orders')) {
            return;
        }
        if (Connection::columnExists($conn, 'erp_sales_orders', 'credit_choice')) {
            return;
        }
        try {
            @$conn->query(
                "ALTER TABLE `erp_sales_orders`
                 ADD COLUMN `credit_choice` VARCHAR(20) NOT NULL DEFAULT 'decide_later' AFTER `document_note`,
                 ADD COLUMN `planned_credit_amount` DECIMAL(14,2) NOT NULL DEFAULT 0.00 AFTER `credit_choice`,
                 ADD COLUMN `credit_plan_json` LONGTEXT NULL AFTER `planned_credit_amount`"
            );
        } catch (\Throwable $e) {
            // Ignore cleanly if DDL is restricted
        }
    }

    public static function sanitizeSoCreditPlan(array $raw, float $orderTotal): array
    {
        $cap = max(0.0, round($orderTotal, 2));
        $mode = strtolower(trim((string)($raw['mode'] ?? $raw['credit_choice'] ?? 'decide_later')));
        if (!in_array($mode, ['use', 'none', 'decide_later'], true)) {
            $mode = 'decide_later';
        }
        if ($mode !== 'use') {
            return [
                'mode'             => $mode,
                'allocation'       => 'auto',
                'requested_amount' => 0.0,
                'items'            => [],
            ];
        }

        $allocation = strtolower(trim((string)($raw['allocation'] ?? 'auto'))) === 'manual' ? 'manual' : 'auto';
        $cleanItems = [];
        $seen = [];
        $manualSum = 0.0;

        if ($allocation === 'manual' && is_array($raw['items'] ?? null)) {
            foreach ($raw['items'] as $item) {
                if (!is_array($item)) {
                    continue;
                }
                $cmId = (int)($item['creditmemo_id'] ?? 0);
                $amt = round((float)($item['amount'] ?? 0), 2);
                if ($cmId <= 0 || $amt <= 0.004 || isset($seen[$cmId])) {
                    continue;
                }
                $seen[$cmId] = true;
                $cleanItems[] = ['creditmemo_id' => $cmId, 'amount' => $amt];
                $manualSum = round($manualSum + $amt, 2);
            }
        }

        if ($allocation === 'manual' && !empty($cleanItems)) {
            $requestedAmount = round(min($cap > 0 ? $cap : $manualSum, $manualSum), 2);
        } else {
            $allocation = 'auto';
            $cleanItems = [];
            $req = round((float)($raw['requested_amount'] ?? $raw['planned_credit_amount'] ?? $raw['amount'] ?? 0), 2);
            $requestedAmount = round(max(0.0, $cap > 0 ? min($cap, $req) : $req), 2);
        }

        if ($requestedAmount <= 0.004 && empty($cleanItems)) {
            return [
                'mode'             => 'decide_later',
                'allocation'       => 'auto',
                'requested_amount' => 0.0,
                'items'            => [],
            ];
        }

        return [
            'mode'             => 'use',
            'allocation'       => $allocation,
            'requested_amount' => $requestedAmount,
            'items'            => $cleanItems,
        ];
    }

    public static function decodeSoCreditPlanRow(array $row): array
    {
        $rawJson = trim((string)($row['credit_plan_json'] ?? ''));
        $decoded = $rawJson !== '' ? json_decode($rawJson, true) : null;
        if (!is_array($decoded)) {
            $decoded = [];
        }
        $mode = strtolower(trim((string)($row['credit_choice'] ?? ($decoded['mode'] ?? 'decide_later'))));
        if (!in_array($mode, ['use', 'none', 'decide_later'], true)) {
            $mode = 'decide_later';
        }
        $plannedAmt = round((float)($row['planned_credit_amount'] ?? ($decoded['requested_amount'] ?? 0)), 2);
        $alloc = strtolower(trim((string)($decoded['allocation'] ?? 'auto'))) === 'manual' ? 'manual' : 'auto';
        $items = is_array($decoded['items'] ?? null) ? $decoded['items'] : [];
        return [
            'mode'             => $mode,
            'allocation'       => $alloc,
            'requested_amount' => $mode === 'use' ? $plannedAmt : 0.0,
            'items'            => $mode === 'use' && $alloc === 'manual' ? $items : [],
        ];
    }

    public static function listSalesOrders(mysqli $conn, string $q = '', string $status = 'All'): array
    {
        if (!Connection::tableExists($conn, 'erp_sales_orders')) {
            return [];
        }
        self::ensureSalesOrderCreditColumns($conn);
        $where = ['1=1'];
        $types = '';
        $params = [];

        if (trim($q) !== '') {
            $like = '%' . trim($q) . '%';
            $where[] = '(so.so_code LIKE ? OR c.customer_name LIKE ? OR so.po_number LIKE ?)';
            array_push($params, $like, $like, $like);
            $types .= 'sss';
        }
        if ($status !== '' && strcasecmp($status, 'All') !== 0) {
            $where[] = 'so.status = ?';
            $params[] = $status;
            $types .= 's';
        }
        $whereSql = 'WHERE ' . implode(' AND ', $where);

        return Connection::fetchAll(
            $conn,
            "SELECT so.*, COALESCE(c.customer_name, 'Unknown') AS customer_name,
                    (SELECT COUNT(*) FROM erp_sales_order_items it WHERE it.so_header_id = so.so_header_id) AS item_count,
                    (SELECT COUNT(*) FROM erp_sales_order_items it WHERE it.so_header_id = so.so_header_id AND COALESCE(it.unit_price, 0) <= 0) AS zero_price_count
             FROM erp_sales_orders so
             LEFT JOIN customer c ON so.customer_id = c.customer_id
             {$whereSql}
             ORDER BY so.so_header_id DESC LIMIT 200",
            $types,
            $params
        );
    }

    public static function getSalesOrderDetail(mysqli $conn, int $id): ?array
    {
        if (!Connection::tableExists($conn, 'erp_sales_orders')) {
            return null;
        }
        self::ensureSalesOrderCreditColumns($conn);
        $hdr = Connection::fetchOne(
            $conn,
            'SELECT so.*, COALESCE(c.customer_name, "") AS customer_name
             FROM erp_sales_orders so
             LEFT JOIN customer c ON so.customer_id = c.customer_id
             WHERE so.so_header_id = ? LIMIT 1',
            'i',
            [$id]
        );
        if (!$hdr) {
            return null;
        }
        $hdr['items'] = Connection::fetchAll($conn, 'SELECT * FROM erp_sales_order_items WHERE so_header_id = ? ORDER BY so_item_id ASC', 'i', [$id]);
        $hdr['credit_plan'] = self::decodeSoCreditPlanRow($hdr);
        $hdr['credit_choice'] = $hdr['credit_plan']['mode'];
        $hdr['planned_credit_amount'] = $hdr['credit_plan']['requested_amount'];
        $custId = (int)($hdr['customer_id'] ?? 0);
        $hdr['available_store_credits'] = CreditMemoService::listCustomerAvailableCredits($conn, $custId);
        $hdr['other_so_credit_reservations'] = CreditMemoService::listCustomerSoCreditReservations($conn, $custId, $id);
        return $hdr;
    }

    public static function saveSalesOrder(mysqli $conn, array $input, string $actorRole = 'ADMIN'): array
    {
        if (!Connection::tableExists($conn, 'erp_sales_orders')) {
            throw new \RuntimeException('ERP schema is not initialized.');
        }
        self::ensureSalesOrderCreditColumns($conn);

        $role = strtoupper(trim($actorRole));
        $isAgent = ($role === 'EMPLOYEE');
        $canVerify = in_array($role, RoleGuard::SALES_VERIFIERS, true);

        $id = (int)($input['so_header_id'] ?? 0);
        $customerId = (int)($input['customer_id'] ?? 0);
        if ($customerId <= 0) {
            throw new \InvalidArgumentException('Please select a Customer / Pharmacy.');
        }
        $items = is_array($input['items'] ?? null) ? $input['items'] : [];
        if (empty($items)) {
            throw new \InvalidArgumentException('At least one line item is required.');
        }

        $discRate = min(100.0, max(0.0, (float)($input['discount_rate'] ?? 0)));
        $calc = ErpDirectoryService::computeTotals($items, $discRate);
        $recipient = trim((string)($input['recipient_contact'] ?? ''));
        $address = trim((string)($input['address'] ?? ''));
        $poNum = trim((string)($input['po_number'] ?? ''));
        $orderDate = preg_match('/^\d{4}-\d{2}-\d{2}$/', (string)($input['order_date'] ?? '')) ? (string)$input['order_date'] : date('Y-m-d');
        $delivDate = preg_match('/^\d{4}-\d{2}-\d{2}$/', (string)($input['delivery_date'] ?? '')) ? (string)$input['delivery_date'] : null;
        $terms = trim((string)($input['payment_terms'] ?? 'Due on receipt')) ?: 'Due on receipt';
        $requestedStatus = trim((string)($input['status'] ?? 'Open'));
        $docNote = trim((string)($input['document_note'] ?? ''));
        $attachFile = basename(trim((string)($input['attachment_file'] ?? '')));
        $userId = (int)($_SESSION['user_id'] ?? 0);
        $actorName = (string)($_SESSION['full_name'] ?? $_SESSION['username'] ?? 'User');

        $existing = null;
        if ($id > 0) {
            $existing = Connection::fetchOne($conn, 'SELECT * FROM erp_sales_orders WHERE so_header_id = ? LIMIT 1', 'i', [$id]);
            if (!$existing) {
                throw new \RuntimeException('Sales order not found.', 404);
            }
            if ($existing['status'] === 'Converted') {
                throw new \RuntimeException('Converted sales orders are locked and cannot be edited.', 409);
            }
            if ($isAgent && !in_array($existing['status'], ['Open', 'Changes Requested'], true)) {
                throw new \RuntimeException('Submitted or verified sales orders can only be edited by Admin Sales or Admin.', 403);
            }
        }

        if ($isAgent) {
            if (in_array($requestedStatus, ['Verified', 'Confirmed', 'Changes Requested', 'Converted'], true)) {
                throw new \RuntimeException('Only Admin Sales or Admin can verify sales orders.', 403);
            }
            $status = in_array($requestedStatus, ['Open', 'Pending Verification', 'Cancelled'], true) ? $requestedStatus : 'Open';
        } else {
            $allowedStatuses = ['Open', 'Pending Verification', 'Changes Requested', 'Verified', 'Confirmed', 'Cancelled'];
            $status = in_array($requestedStatus, $allowedStatuses, true) ? $requestedStatus : 'Open';
            if (!$canVerify && in_array($status, ['Verified', 'Changes Requested'], true)) {
                if ($existing !== null && ($existing['status'] === 'Verified' || $existing['status'] === 'Changes Requested')) {
                    // Non-verifiers editing a verified order reset its verification status for re-review
                    $status = 'Pending Verification';
                } else {
                    throw new \RuntimeException('Only Admin Sales or Admin can verify or return sales orders.', 403);
                }
            }
        }

        $hasAuditCols = Connection::columnExists($conn, 'erp_sales_orders', 'submitted_by');
        $hasCreditPlanCols = Connection::columnExists($conn, 'erp_sales_orders', 'credit_choice');
        $creditPlanRaw = is_array($input['credit_plan'] ?? null)
            ? $input['credit_plan']
            : [
                'mode'             => $input['credit_choice'] ?? 'decide_later',
                'requested_amount' => $input['planned_credit_amount'] ?? 0,
            ];
        $creditPlan = self::sanitizeSoCreditPlan($creditPlanRaw, (float)$calc['total']);
        $becameSubmitted = ($status === 'Pending Verification') && ($existing === null || $existing['status'] !== 'Pending Verification');
        $becameVerified = ($status === 'Verified') && ($existing === null || $existing['status'] !== 'Verified');
        $resetVerified = ($existing !== null && $status !== 'Verified' && !empty($existing['verified_by']));
        $soCode = $existing ? (string)$existing['so_code'] : '';

        $conn->begin_transaction();
        try {
            if ($id <= 0) {
                $tmpSoCode = 'TMP-' . bin2hex(random_bytes(4));
                $id = Connection::insert(
                    $conn,
                    'INSERT INTO erp_sales_orders
                        (so_code, customer_id, recipient_contact, shipping_address, po_number, order_date, delivery_date, payment_terms, status, discount_rate, subtotal, discount_amount, total_amount, document_note, attachment_file, created_by)
                     VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)',
                    'sisssssssddddssi',
                    [
                        $tmpSoCode,
                        $customerId,
                        $recipient,
                        $address,
                        $poNum,
                        $orderDate,
                        $delivDate,
                        $terms,
                        $status,
                        $discRate,
                        $calc['subtotal'],
                        $calc['discAmt'],
                        $calc['total'],
                        $docNote,
                        $attachFile,
                        $userId,
                    ]
                );
                $soCode = 'CORD-' . (1000 + $id);
                Connection::execute($conn, 'UPDATE erp_sales_orders SET so_code = ? WHERE so_header_id = ?', 'si', [$soCode, $id]);
            } else {
                $lockedExisting = Connection::fetchOne($conn, 'SELECT status FROM erp_sales_orders WHERE so_header_id = ? LIMIT 1 FOR UPDATE', 'i', [$id]);
                if (!$lockedExisting) {
                    throw new \RuntimeException('Sales order not found.', 404);
                }
                if ($lockedExisting['status'] === 'Converted') {
                    throw new \RuntimeException('Converted sales orders are locked and cannot be edited.', 409);
                }
                if ($isAgent && !in_array($lockedExisting['status'], ['Open', 'Changes Requested'], true)) {
                    throw new \RuntimeException('Submitted or verified sales orders can only be edited by Admin Sales or Admin.', 403);
                }
                Connection::execute(
                    $conn,
                    'UPDATE erp_sales_orders
                     SET customer_id = ?, recipient_contact = ?, shipping_address = ?, po_number = ?, order_date = ?, delivery_date = ?, payment_terms = ?, status = ?, discount_rate = ?, subtotal = ?, discount_amount = ?, total_amount = ?, document_note = ?, attachment_file = ?
                     WHERE so_header_id = ?',
                    'isssssssddddssi',
                    [
                        $customerId,
                        $recipient,
                        $address,
                        $poNum,
                        $orderDate,
                        $delivDate,
                        $terms,
                        $status,
                        $discRate,
                        $calc['subtotal'],
                        $calc['discAmt'],
                        $calc['total'],
                        $docNote,
                        $attachFile,
                        $id,
                    ]
                );
                Connection::execute($conn, 'DELETE FROM erp_sales_order_items WHERE so_header_id = ?', 'i', [$id]);
            }

            if ($hasAuditCols) {
                if ($becameSubmitted) {
                    Connection::execute(
                        $conn,
                        'UPDATE erp_sales_orders SET submitted_by = ?, submitted_by_name = ?, submitted_at = NOW() WHERE so_header_id = ?',
                        'isi',
                        [$userId, $actorName, $id]
                    );
                }
                if ($becameVerified) {
                    Connection::execute(
                        $conn,
                        'UPDATE erp_sales_orders SET verified_by = ?, verified_by_name = ?, verified_at = NOW() WHERE so_header_id = ?',
                        'isi',
                        [$userId, $actorName, $id]
                    );
                } elseif ($resetVerified) {
                    Connection::execute(
                        $conn,
                        'UPDATE erp_sales_orders SET verified_by = NULL, verified_by_name = NULL, verified_at = NULL WHERE so_header_id = ?',
                        'i',
                        [$id]
                    );
                }
            }

            ErpDirectoryService::insertDocumentItems($conn, 'erp_sales_order_items', 'so_header_id', $id, $items);
            if ($hasCreditPlanCols) {
                $planJson = json_encode($creditPlan, JSON_UNESCAPED_SLASHES);
                Connection::execute(
                    $conn,
                    'UPDATE erp_sales_orders SET credit_choice = ?, planned_credit_amount = ?, credit_plan_json = ? WHERE so_header_id = ?',
                    'sdsi',
                    [$creditPlan['mode'], $creditPlan['requested_amount'], $planJson !== false ? $planJson : null, $id]
                );
            }
            $conn->commit();
        } catch (\Throwable $e) {
            $conn->rollback();
            throw $e;
        }

        AuditLogService::writeActivity($conn, "{$actorName} saved Sales Order {$soCode} ({$status}).", 'Sales Order');

        if ($becameSubmitted) {
            $soLink = NotificationService::buildSafeLink('/erp', [
                'view'         => 'sales_orders',
                'highlight_so' => $id,
                'so_code'      => $soCode,
            ]);
            AuditLogService::notifyRoles(
                $conn,
                RoleGuard::SALES_VERIFIERS,
                'sales_order_submit',
                'Sales Order Submitted for Verification',
                "{$actorName} submitted Sales Order {$soCode} ($" . number_format($calc['total'], 2) . ') for verification.',
                $soLink,
                $actorName
            );
        } elseif ($becameVerified && $existing) {
            $soLink = NotificationService::buildSafeLink('/erp', [
                'view'         => 'sales_orders',
                'highlight_so' => $id,
                'so_code'      => $soCode,
            ]);
            $targetUid = (int)($existing['submitted_by'] ?? $existing['created_by'] ?? 0);
            ErpDirectoryService::notifyUser($conn, $targetUid, 'sales_order_verified', 'Sales Order Verified', "{$actorName} verified Sales Order {$soCode}.", $soLink, $actorName);
            AuditLogService::notifyRoles(
                $conn,
                ['ACCOUNTING'],
                'sales_order_verified',
                'Verified Sales Order Ready for Invoice',
                "Sales Order {$soCode} was verified by {$actorName}.",
                $soLink,
                $actorName
            );
        }

        return self::getSalesOrderDetail($conn, $id) ?: [];
    }

    public static function submitSalesOrder(mysqli $conn, int $soId): array
    {
        if ($soId <= 0 || !Connection::tableExists($conn, 'erp_sales_orders')) {
            throw new \InvalidArgumentException('Invalid Sales Order ID.');
        }
        $so = self::getSalesOrderDetail($conn, $soId);
        if (!$so) {
            throw new \RuntimeException('Sales Order not found.', 404);
        }
        if (empty($so['items'])) {
            throw new \InvalidArgumentException('Sales Order must have at least one line item before submission.');
        }
        if (!in_array($so['status'], ['Open', 'Changes Requested'], true)) {
            throw new \RuntimeException("Sales Order {$so['so_code']} cannot be submitted from status '{$so['status']}'.", 409);
        }

        $userId = (int)($_SESSION['user_id'] ?? 0);
        $actorName = (string)($_SESSION['full_name'] ?? $_SESSION['username'] ?? 'User');

        if (Connection::columnExists($conn, 'erp_sales_orders', 'submitted_by')) {
            Connection::execute(
                $conn,
                "UPDATE erp_sales_orders SET status = 'Pending Verification', submitted_by = ?, submitted_by_name = ?, submitted_at = NOW() WHERE so_header_id = ?",
                'isi',
                [$userId, $actorName, $soId]
            );
        } else {
            Connection::execute(
                $conn,
                "UPDATE erp_sales_orders SET status = 'Pending Verification' WHERE so_header_id = ?",
                'i',
                [$soId]
            );
        }

        AuditLogService::writeActivity($conn, "{$actorName} submitted Sales Order {$so['so_code']} for verification.", 'Sales Order');
        $soLink = NotificationService::buildSafeLink('/erp', [
            'view'         => 'sales_orders',
            'highlight_so' => $soId,
            'so_code'      => (string)$so['so_code'],
        ]);
        AuditLogService::notifyRoles(
            $conn,
            RoleGuard::SALES_VERIFIERS,
            'sales_order_submit',
            'Sales Order Pending Verification',
            "{$actorName} submitted Sales Order {$so['so_code']} for {$so['customer_name']} ($" . number_format((float)$so['total_amount'], 2) . ').',
            $soLink,
            $actorName
        );

        return self::getSalesOrderDetail($conn, $soId) ?: [];
    }

    public static function verifySalesOrder(mysqli $conn, int $soId, string $decision = 'verify', string $notes = ''): array
    {
        if ($soId <= 0 || !Connection::tableExists($conn, 'erp_sales_orders')) {
            throw new \InvalidArgumentException('Invalid Sales Order ID.');
        }
        $so = Connection::fetchOne($conn, 'SELECT * FROM erp_sales_orders WHERE so_header_id = ? LIMIT 1', 'i', [$soId]);
        if (!$so) {
            throw new \RuntimeException('Sales Order not found.', 404);
        }
        if (in_array($so['status'], ['Converted', 'Cancelled'], true)) {
            throw new \RuntimeException("Cannot verify a {$so['status']} sales order.", 409);
        }

        $decisionNorm = strtolower(trim($decision));
        if (!in_array($decisionNorm, ['verify', 'request_changes'], true)) {
            throw new \InvalidArgumentException('Unsupported verification decision.');
        }

        $userId = (int)($_SESSION['user_id'] ?? 0);
        $actorName = (string)($_SESSION['full_name'] ?? $_SESSION['username'] ?? 'Admin Sales');
        $cleanNotes = trim($notes);
        $hasVerifyCols = Connection::columnExists($conn, 'erp_sales_orders', 'verified_by');

        if ($decisionNorm === 'verify') {
            if ($hasVerifyCols) {
                Connection::execute(
                    $conn,
                    "UPDATE erp_sales_orders
                     SET status = 'Verified', verified_by = ?, verified_by_name = ?, verified_at = NOW(), verification_notes = ?
                     WHERE so_header_id = ?",
                    'issi',
                    [$userId, $actorName, $cleanNotes, $soId]
                );
            } else {
                Connection::execute($conn, "UPDATE erp_sales_orders SET status = 'Verified' WHERE so_header_id = ?", 'i', [$soId]);
            }

            AuditLogService::writeActivity($conn, "{$actorName} verified Sales Order {$so['so_code']}.", 'Sales Order');
            $targetUid = (int)($so['submitted_by'] ?? $so['created_by'] ?? 0);
            $soLink = NotificationService::buildSafeLink('/erp', [
                'view'         => 'sales_orders',
                'highlight_so' => $soId,
                'so_code'      => (string)$so['so_code'],
            ]);
            ErpDirectoryService::notifyUser(
                $conn,
                $targetUid,
                'sales_order_verified',
                'Sales Order Verified',
                "{$actorName} verified Sales Order {$so['so_code']}. Ready to proceed to Invoice.",
                $soLink,
                $actorName
            );
            AuditLogService::notifyRoles(
                $conn,
                ['ACCOUNTING'],
                'sales_order_verified',
                'Sales Order Verified for Invoicing',
                "Sales Order {$so['so_code']} was verified by {$actorName}.",
                $soLink,
                $actorName
            );
        } else {
            if ($hasVerifyCols) {
                Connection::execute(
                    $conn,
                    "UPDATE erp_sales_orders
                     SET status = 'Changes Requested', verification_notes = ?
                     WHERE so_header_id = ?",
                    'si',
                    [$cleanNotes, $soId]
                );
            } else {
                Connection::execute($conn, "UPDATE erp_sales_orders SET status = 'Changes Requested' WHERE so_header_id = ?", 'i', [$soId]);
            }

            AuditLogService::writeActivity($conn, "{$actorName} requested changes on Sales Order {$so['so_code']}.", 'Sales Order');
            $targetUid = (int)($so['submitted_by'] ?? $so['created_by'] ?? 0);
            $soLink = NotificationService::buildSafeLink('/erp', [
                'view'         => 'sales_orders',
                'highlight_so' => $soId,
                'so_code'      => (string)$so['so_code'],
            ]);
            ErpDirectoryService::notifyUser(
                $conn,
                $targetUid,
                'sales_order_changes',
                'Sales Order Changes Requested',
                "{$actorName} requested changes on Sales Order {$so['so_code']}" . ($cleanNotes !== '' ? ": {$cleanNotes}" : '.'),
                $soLink,
                $actorName
            );
        }

        return self::getSalesOrderDetail($conn, $soId) ?: [];
    }

    /**
     * Allows Sales/Agents (or Admin Sales) to request cancellation on a Converted Sales Order,
     * notifying Accounting & Admin Sales for approval/execution.
     */
    public static function requestSalesOrderCancellation(mysqli $conn, int $soId, string $reason): array
    {
        InvoiceSyncService::ensureAccountingSchema($conn);
        $cleanReason = trim($reason);
        if ($soId <= 0 || $cleanReason === '') {
            throw new \InvalidArgumentException('Sales Order ID and cancellation reason are required.');
        }

        $so = Connection::fetchOne(
            $conn,
            "SELECT so.*, COALESCE(c.customer_name, 'Unknown') AS customer_name
             FROM erp_sales_orders so
             LEFT JOIN customer c ON c.customer_id = so.customer_id
             WHERE so.so_header_id = ? LIMIT 1",
            'i',
            [$soId]
        );
        if (!$so) {
            throw new \RuntimeException('Sales Order not found.', 404);
        }
        if (strcasecmp((string)$so['status'], 'Cancelled') === 0) {
            throw new \RuntimeException('Sales Order is already cancelled.', 409);
        }

        $userId = (int)($_SESSION['user_id'] ?? 0);
        $actorName = (string)($_SESSION['full_name'] ?? $_SESSION['username'] ?? 'User');
        $isManager = RoleGuard::hasRole(RoleGuard::INVOICE_MANAGERS);

        if ((string)$so['status'] === 'Open' || ($isManager && (string)$so['status'] !== 'Converted')) {
            Connection::execute(
                $conn,
                "UPDATE erp_sales_orders SET status = 'Cancelled', cancelled_by = ?, cancelled_by_name = ?, cancelled_at = NOW(), cancellation_reason = ? WHERE so_header_id = ?",
                'issi',
                [$userId, $actorName, $cleanReason, $soId]
            );
            AuditLogService::writeActivity($conn, "{$actorName} cancelled Sales Order {$so['so_code']}. Reason: {$cleanReason}", 'Sales Order');
            return self::getSalesOrderDetail($conn, $soId) ?: [];
        }

        Connection::execute(
            $conn,
            "UPDATE erp_sales_orders
             SET cancel_request_status = 'Pending',
                 cancel_requested_by = ?,
                 cancel_requested_by_name = ?,
                 cancel_requested_at = NOW(),
                 cancel_request_reason = ?
             WHERE so_header_id = ?",
            'issi',
            [$userId, $actorName, $cleanReason, $soId]
        );

        AuditLogService::writeActivity(
            $conn,
            "{$actorName} requested cancellation for converted Sales Order {$so['so_code']} (Invoice {$so['converted_invoice_no']}). Reason: {$cleanReason}",
            'Sales Order'
        );
        AuditLogService::notifyRoles(
            $conn,
            RoleGuard::INVOICE_MANAGERS,
            'so_cancel_request',
            "Cancellation Requested: {$so['so_code']}",
            "{$actorName} requested to cancel {$so['so_code']} / Invoice {$so['converted_invoice_no']} ({$so['customer_name']}). Reason: {$cleanReason}",
            NotificationService::buildSafeLink('/erp', [
                'view'         => 'sales_orders',
                'highlight_so' => $soId,
                'so_code'      => (string)$so['so_code'],
            ]),
            $actorName
        );

        return self::getSalesOrderDetail($conn, $soId) ?: [];
    }

    /**
     * Allows Accounting / Admin Sales / Admin to approve (cancelling Invoice + SO + Tracker)
     * or reject a pending Sales Order cancellation request.
     */
    public static function respondCancelRequest(mysqli $conn, int $soId, string $decision, string $notes = ''): array
    {
        InvoiceSyncService::ensureAccountingSchema($conn);
        if ($soId <= 0) {
            throw new \InvalidArgumentException('Invalid Sales Order ID.');
        }

        $so = Connection::fetchOne($conn, 'SELECT * FROM erp_sales_orders WHERE so_header_id = ? LIMIT 1', 'i', [$soId]);
        if (!$so) {
            throw new \RuntimeException('Sales Order not found.', 404);
        }

        $actorName = (string)($_SESSION['full_name'] ?? $_SESSION['username'] ?? 'User');
        $actorId = (int)($_SESSION['user_id'] ?? 0);
        $cleanDecision = strtolower(trim($decision));
        $reasonText = trim($notes) !== '' ? trim($notes) : trim((string)($so['cancel_request_reason'] ?? 'Approved cancellation request'));

        if ($cleanDecision === 'approve') {
            $invId = (int)($so['converted_invoice_id'] ?? 0);
            if ($invId > 0) {
                InvoiceSyncService::syncInvoiceCancellation($conn, $invId, $reasonText, ['id' => $actorId, 'name' => $actorName]);
            } else {
                Connection::execute(
                    $conn,
                    "UPDATE erp_sales_orders
                     SET status = 'Cancelled', cancel_request_status = 'Approved',
                         cancelled_by = ?, cancelled_by_name = ?, cancelled_at = NOW(), cancellation_reason = ?
                     WHERE so_header_id = ?",
                    'issi',
                    [$actorId, $actorName, $reasonText, $soId]
                );
            }
            return self::getSalesOrderDetail($conn, $soId) ?: [];
        }

        Connection::execute(
            $conn,
            "UPDATE erp_sales_orders SET cancel_request_status = 'Rejected', verification_notes = ? WHERE so_header_id = ?",
            'si',
            [$reasonText, $soId]
        );
        AuditLogService::writeActivity($conn, "{$actorName} rejected cancellation request for {$so['so_code']}. Note: {$reasonText}", 'Sales Order');
        $reqUid = (int)($so['cancel_requested_by'] ?? $so['submitted_by'] ?? $so['created_by'] ?? 0);
        if ($reqUid > 0) {
            ErpDirectoryService::notifyUser(
                $conn,
                $reqUid,
                'so_cancel_rejected',
                "Cancel Request Declined: {$so['so_code']}",
                "{$actorName} declined the cancellation request for {$so['so_code']}: {$reasonText}",
                NotificationService::buildSafeLink('/erp', [
                    'view'         => 'sales_orders',
                    'highlight_so' => $soId,
                    'so_code'      => (string)$so['so_code'],
                ]),
                $actorName
            );
        }

        return self::getSalesOrderDetail($conn, $soId) ?: [];
    }

    public static function listConvertibleSalesOrders(mysqli $conn, string $after = '', string $before = '', int $customerId = 0): array
    {
        if (!Connection::tableExists($conn, 'erp_sales_orders')) {
            return [];
        }
        self::ensureSalesOrderCreditColumns($conn);
        $hasCreditPlan = Connection::columnExists($conn, 'erp_sales_orders', 'credit_choice');
        $creditSelect = $hasCreditPlan
            ? ', so.credit_choice, so.planned_credit_amount, so.credit_plan_json'
            : ", 'decide_later' AS credit_choice, 0.00 AS planned_credit_amount, NULL AS credit_plan_json";

        $where = ["so.status = 'Verified'"];
        $types = '';
        $params = [];

        if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $after)) {
            $where[] = 'so.order_date >= ?';
            $params[] = $after;
            $types .= 's';
        }
        if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $before)) {
            $where[] = 'so.order_date <= ?';
            $params[] = $before;
            $types .= 's';
        }
        if ($customerId > 0) {
            $where[] = 'so.customer_id = ?';
            $params[] = $customerId;
            $types .= 'i';
        }

        $whereSql = 'WHERE ' . implode(' AND ', $where);
        $rows = Connection::fetchAll(
            $conn,
            "SELECT so.so_header_id, so.so_code, so.customer_id, so.order_date, so.total_amount, so.verified_by_name, so.verified_at, COALESCE(c.customer_name, 'Unknown') AS customer_name{$creditSelect}
             FROM erp_sales_orders so
             LEFT JOIN customer c ON so.customer_id = c.customer_id
             {$whereSql}
             ORDER BY so.order_date DESC, so.so_header_id DESC",
            $types,
            $params
        );

        $creditsCache = [];
        $resvCache = [];
        foreach ($rows as &$r) {
            $cid = (int)($r['customer_id'] ?? 0);
            if (!isset($creditsCache[$cid])) {
                $creditsCache[$cid] = CreditMemoService::listCustomerAvailableCredits($conn, $cid);
                $resvCache[$cid] = CreditMemoService::listCustomerSoCreditReservations($conn, $cid, 0);
            }
            $avail = $creditsCache[$cid];
            $totalAvail = 0.0;
            foreach ($avail as $cm) {
                $totalAvail = round($totalAvail + (float)($cm['remaining_credit'] ?? 0), 2);
            }
            $plan = self::decodeSoCreditPlanRow($r);
            $r['credit_choice'] = $plan['mode'];
            $r['planned_credit_amount'] = $plan['requested_amount'];
            $r['credit_plan'] = $plan;
            $r['available_store_credits'] = $avail;
            $r['total_available_credit'] = $totalAvail;
            $r['other_so_reservations'] = array_values(array_filter(
                $resvCache[$cid],
                static fn($resv) => (int)$resv['so_header_id'] !== (int)$r['so_header_id']
            ));
        }
        unset($r);

        return $rows;
    }

    public static function convertSalesOrders(mysqli $conn, array $soIds, string $convDate = '', array $creditPlans = []): array
    {
        if (!Connection::tableExists($conn, 'erp_invoices')) {
            throw new \RuntimeException('ERP tables are not initialized.');
        }
        self::ensureSalesOrderCreditColumns($conn);
        InvoiceSyncService::ensureAccountingSchema($conn);
        $ids = array_values(array_filter(array_map('intval', $soIds), static fn($v) => $v > 0));
        if (empty($ids)) {
            throw new \InvalidArgumentException('Select at least one verified Sales Order to convert.');
        }
        $date = preg_match('/^\d{4}-\d{2}-\d{2}$/', $convDate) ? $convDate : date('Y-m-d');
        $userId = (int)($_SESSION['user_id'] ?? 0);
        $actorName = (string)($_SESSION['full_name'] ?? $_SESSION['username'] ?? 'User');
        $hasInvExt = Connection::columnExists($conn, 'erp_invoices', 'is_verified');
        $hasInvItems = Connection::tableExists($conn, 'erp_invoice_items');
        $createdInvoices = [];
        $appliedCredits = [];
        $creditWarnings = [];
        $cmAuditItems = [];
        $notifyQueue = [];

        $conn->begin_transaction();
        try {
            foreach ($ids as $soId) {
                $so = Connection::fetchOne($conn, 'SELECT * FROM erp_sales_orders WHERE so_header_id = ? LIMIT 1 FOR UPDATE', 'i', [$soId]);
                if (!$so || $so['status'] === 'Converted') {
                    continue;
                }
                if ($so['status'] !== 'Verified') {
                    throw new \RuntimeException("Sales Order {$so['so_code']} must be verified by Admin Sales before converting to an Invoice.", 400);
                }

                $tmpInvNo = 'TMP-' . bin2hex(random_bytes(4));
                $termsMeta = InvoiceSyncService::resolveTermsAndDueDate($date, (string)($so['payment_terms'] ?? 'NET 30'));
                $dueDate = $termsMeta['due_date'];
                $totalAmt = round((float)$so['total_amount'], 2);

                if ($hasInvExt) {
                    $verifiedBy = !empty($so['verified_by']) ? (int)$so['verified_by'] : $userId;
                    $verifiedAt = !empty($so['verified_at']) ? (string)$so['verified_at'] : date('Y-m-d H:i:s');
                    $hasBalanceCol = Connection::columnExists($conn, 'erp_invoices', 'balance_due');
                    if ($hasBalanceCol) {
                        $invId = Connection::insert(
                            $conn,
                            "INSERT INTO erp_invoices
                                (invoice_no, customer_id, source_so_id, source_so_code, invoice_date, due_date, payment_terms, subtotal, discount_rate, discount_amount, total_amount, amount_paid, credit_applied, balance_due, status, document_note, is_verified, verified_by, verified_at, created_by)
                             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 0.00, 0.00, ?, 'Unpaid', ?, 1, ?, ?, ?)",
                            'siissssdddddsisi',
                            [
                                $tmpInvNo,
                                (int)$so['customer_id'],
                                $soId,
                                (string)$so['so_code'],
                                $date,
                                $dueDate,
                                (string)($so['payment_terms'] ?? 'Due on receipt'),
                                (float)$so['subtotal'],
                                (float)($so['discount_rate'] ?? 0),
                                (float)$so['discount_amount'],
                                $totalAmt,
                                $totalAmt,
                                (string)($so['document_note'] ?? ''),
                                $verifiedBy,
                                $verifiedAt,
                                $userId,
                            ]
                        );
                    } else {
                        $invId = Connection::insert(
                            $conn,
                            "INSERT INTO erp_invoices
                                (invoice_no, customer_id, source_so_id, source_so_code, invoice_date, due_date, payment_terms, subtotal, discount_rate, discount_amount, total_amount, status, document_note, is_verified, verified_by, verified_at, created_by)
                             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 'Unpaid', ?, 1, ?, ?, ?)",
                            'siissssddddsisi',
                            [
                                $tmpInvNo,
                                (int)$so['customer_id'],
                                $soId,
                                (string)$so['so_code'],
                                $date,
                                $dueDate,
                                (string)($so['payment_terms'] ?? 'Due on receipt'),
                                (float)$so['subtotal'],
                                (float)($so['discount_rate'] ?? 0),
                                (float)$so['discount_amount'],
                                $totalAmt,
                                (string)($so['document_note'] ?? ''),
                                $verifiedBy,
                                $verifiedAt,
                                $userId,
                            ]
                        );
                    }
                } else {
                    $invId = Connection::insert(
                        $conn,
                        "INSERT INTO erp_invoices (invoice_no, customer_id, source_so_id, source_so_code, invoice_date, due_date, subtotal, discount_amount, total_amount, status, created_by)
                         VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, 'Unpaid', ?)",
                        'siisssdddi',
                        [
                            $tmpInvNo,
                            (int)$so['customer_id'],
                            $soId,
                            (string)$so['so_code'],
                            $date,
                            $dueDate,
                            (float)$so['subtotal'],
                            (float)$so['discount_amount'],
                            $totalAmt,
                            $userId,
                        ]
                    );
                }
                $invNo = 'CINV-' . (1000 + $invId);
                Connection::execute($conn, 'UPDATE erp_invoices SET invoice_no = ? WHERE erp_invoice_id = ?', 'si', [$invNo, $invId]);

                if ($hasInvItems) {
                    $soItems = Connection::fetchAll($conn, 'SELECT * FROM erp_sales_order_items WHERE so_header_id = ? ORDER BY so_item_id ASC', 'i', [$soId]);
                    if (!empty($soItems)) {
                        ErpDirectoryService::insertDocumentItems($conn, 'erp_invoice_items', 'erp_invoice_id', $invId, $soItems);
                    }
                }

                Connection::execute(
                    $conn,
                    "UPDATE erp_sales_orders SET status = 'Converted', converted_invoice_id = ?, converted_invoice_no = ? WHERE so_header_id = ?",
                    'isi',
                    [$invId, $invNo, $soId]
                );
                $createdInvoices[] = $invNo;

                InvoiceSyncService::syncErpInvoiceToTrackers($conn, $invId);

                $soSavedPlan = self::decodeSoCreditPlanRow($so);
                $overrideRaw = null;
                if (isset($creditPlans[$soId]) && is_array($creditPlans[$soId])) {
                    $overrideRaw = $creditPlans[$soId];
                } elseif (isset($creditPlans[(string)$soId]) && is_array($creditPlans[(string)$soId])) {
                    $overrideRaw = $creditPlans[(string)$soId];
                }
                $effectivePlan = $overrideRaw !== null
                    ? self::sanitizeSoCreditPlan($overrideRaw, $totalAmt)
                    : $soSavedPlan;

                if (($effectivePlan['mode'] ?? '') === 'use' && ((float)($effectivePlan['requested_amount'] ?? 0) > 0.004 || !empty($effectivePlan['items']))) {
                    $cmRes = CreditMemoService::applyMultipleCreditMemosLocked(
                        $conn,
                        'ERP_INVOICE',
                        $invId,
                        $effectivePlan,
                        "Applied at SO conversion ({$so['so_code']})",
                        'Store Credit Applied'
                    );
                    $appliedCredits[] = [
                        'invoice_id'            => $invId,
                        'invoice_no'            => $invNo,
                        'so_code'               => (string)$so['so_code'],
                        'applied_total'         => (float)$cmRes['applied_total'],
                        'applications'          => $cmRes['applications'],
                        'remaining_balance_due' => (float)$cmRes['remaining_balance_due'],
                    ];
                    foreach ($cmRes['audit_items'] as $desc) {
                        $cmAuditItems[] = $desc;
                    }
                }

                $targetUid = (int)($so['submitted_by'] ?? $so['created_by'] ?? 0);
                $notifyQueue[] = [
                    'inv_id'  => $invId,
                    'user_id' => $targetUid,
                    'inv_no'  => $invNo,
                    'so_id'   => $soId,
                    'so_code' => (string)$so['so_code'],
                ];
            }
            $conn->commit();
        } catch (\Throwable $e) {
            $conn->rollback();
            throw $e;
        }

        if (!empty($createdInvoices)) {
            AuditLogService::writeActivity($conn, "{$actorName} converted verified Sales Order(s) to Invoice(s): " . implode(', ', $createdInvoices) . '.', 'Invoice');
            foreach ($cmAuditItems as $desc) {
                AuditLogService::writeActivity($conn, $desc, 'Credit Memo');
            }
            foreach ($notifyQueue as $nq) {
                if ((int)$nq['user_id'] > 0) {
                    ErpDirectoryService::notifyUser(
                        $conn,
                        (int)$nq['user_id'],
                        'invoice_ready',
                        'Invoice Ready to View',
                        "Invoice {$nq['inv_no']} from verified Sales Order {$nq['so_code']} is now available.",
                        NotificationService::buildSafeLink('/erp', [
                            'view'              => 'invoices',
                            'highlight_invoice' => (int)$nq['inv_id'],
                            'invoice_no'        => (string)$nq['inv_no'],
                        ]),
                        $actorName
                    );
                }
            }
        }

        return [
            'invoices'        => $createdInvoices,
            'applied_credits' => $appliedCredits,
            'warnings'        => $creditWarnings,
        ];
    }
}
