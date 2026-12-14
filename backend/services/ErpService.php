<?php

namespace Mdash\Services;

use Mdash\Access\RoleGuard;
use Mdash\Database\Connection;
use mysqli;

require_once MDASH_BACKEND_ROOT . '/access/TextNormalizer.php';
require_once MDASH_BACKEND_ROOT . '/access/UploadGuard.php';

/**
 * Pure-PHP OneUp ERP Service
 * Handles ERP Hub summary, Customers/Vendors/Products, Sales Orders, Purchase Orders,
 * Receiving Notes, Invoices conversion, Command Search, Attachments & PDF generation.
 */
class ErpService
{
    public static function isSchemaReady(mysqli $conn): bool
    {
        $required = [
            'erp_vendors',
            'erp_sales_orders',
            'erp_sales_order_items',
            'erp_purchase_orders',
            'erp_purchase_order_items',
            'erp_receiving_notes',
            'erp_invoices',
        ];
        foreach ($required as $tbl) {
            if (!Connection::tableExists($conn, $tbl)) {
                return false;
            }
        }
        return true;
    }

    public static function isV2SchemaReady(mysqli $conn): bool
    {
        $requiredTables = ['erp_quotes', 'erp_quote_items', 'erp_invoice_items'];
        foreach ($requiredTables as $tbl) {
            if (!Connection::tableExists($conn, $tbl)) {
                return false;
            }
        }
        return Connection::columnExists($conn, 'customer', 'customer_stage')
            && Connection::columnExists($conn, 'erp_sales_orders', 'verified_at')
            && Connection::columnExists($conn, 'erp_invoices', 'is_verified');
    }

    public static function getSummary(mysqli $conn, string $role = ''): array
    {
        InvoiceSyncService::ensureAccountingSchema($conn);
        try {
            InvoiceSyncService::syncMissingTrackerInvoicesToErp($conn);
        } catch (\Throwable $e) {
            error_log('ErpService::getSummary tracker sync skipped: ' . $e->getMessage());
        }
        $schemaReady = self::isSchemaReady($conn);
        $v2Ready = self::isV2SchemaReady($conn);
        $normRole = strtoupper(trim($role));
        $isAgent = ($normRole === 'EMPLOYEE');

        $custRow = Connection::fetchOne($conn, 'SELECT COUNT(*) AS cnt FROM customer WHERE (is_deleted = 0 OR is_deleted IS NULL)');
        $leadsCount = 0;
        if (Connection::columnExists($conn, 'customer', 'customer_stage')) {
            $leadRow = Connection::fetchOne(
                $conn,
                "SELECT COUNT(*) AS cnt FROM customer WHERE (is_deleted = 0 OR is_deleted IS NULL) AND UPPER(COALESCE(customer_stage, 'CUSTOMER')) = 'LEAD'"
            );
            $leadsCount = (int)($leadRow['cnt'] ?? 0);
        }

        if (!$schemaReady) {
            return [
                'schema_ready'                 => false,
                'v2_schema_ready'              => false,
                'customers_count'              => (int)($custRow['cnt'] ?? 0),
                'leads_count'                  => $leadsCount,
                'open_quotes_count'            => 0,
                'open_so_count'                => 0,
                'pending_verify_so_count'      => 0,
                'pending_cancel_requests_count'=> 0,
                'open_po_count'                => 0,
                'pending_rn_count'             => 0,
                'unpaid_inv_count'             => 0,
                'unpaid_inv_total'             => 0.0,
                'open_credit_memos_count'      => 0,
                'available_store_credit'       => 0.0,
                'unpaid_payables_count'        => 0,
                'unpaid_payables_total'        => 0.0,
            ];
        }

        $openQuotesCount = 0;
        if (Connection::tableExists($conn, 'erp_quotes')) {
            $qtRow = Connection::fetchOne($conn, "SELECT COUNT(*) AS cnt FROM erp_quotes WHERE status IN ('Draft', 'Sent', 'Accepted')");
            $openQuotesCount = (int)($qtRow['cnt'] ?? 0);
        }

        $openSo = Connection::fetchOne($conn, "SELECT COUNT(*) AS cnt FROM erp_sales_orders WHERE status IN ('Open', 'Pending Verification', 'Changes Requested', 'Verified', 'Confirmed')");
        $pendVerifySo = Connection::fetchOne($conn, "SELECT COUNT(*) AS cnt FROM erp_sales_orders WHERE status = 'Pending Verification'");
        $pendCancelCount = 0;
        if (Connection::columnExists($conn, 'erp_sales_orders', 'cancel_request_status')) {
            $crRow = Connection::fetchOne($conn, "SELECT COUNT(*) AS cnt FROM erp_sales_orders WHERE cancel_request_status = 'Pending'");
            $pendCancelCount = (int)($crRow['cnt'] ?? 0);
        }

        $openPoCount = 0;
        $pendRnCount = 0;
        $unpaidPayablesCount = 0;
        $unpaidPayablesTotal = 0.0;
        if (!$isAgent) {
            $openPo = Connection::fetchOne($conn, "SELECT COUNT(*) AS cnt FROM erp_purchase_orders WHERE status IN ('Not Received', 'Partially Received')");
            $pendRn = Connection::fetchOne($conn, "SELECT COUNT(*) AS cnt FROM erp_receiving_notes WHERE status = 'To Bill'");
            $openPoCount = (int)($openPo['cnt'] ?? 0);
            $pendRnCount = (int)($pendRn['cnt'] ?? 0);
            if (Connection::columnExists($conn, 'erp_receiving_notes', 'payment_status')) {
                $apRow = Connection::fetchOne(
                    $conn,
                    "SELECT COUNT(*) AS cnt, COALESCE(SUM(GREATEST(0, total_amount - amount_paid)), 0) AS tot
                     FROM erp_receiving_notes
                     WHERE payment_status IN ('Unpaid', 'Partial')"
                );
                $unpaidPayablesCount = (int)($apRow['cnt'] ?? 0);
                $unpaidPayablesTotal = round((float)($apRow['tot'] ?? 0), 2);
            }
        }

        $hasInvVerified = Connection::columnExists($conn, 'erp_invoices', 'is_verified');
        $hasInvBal = Connection::columnExists($conn, 'erp_invoices', 'balance_due');
        $balExpr = $hasInvBal ? 'COALESCE(SUM(balance_due), 0)' : 'COALESCE(SUM(total_amount), 0)';
        if ($isAgent) {
            $invWhere = $hasInvVerified
                ? "is_verified = 1 AND LOWER(status) = 'unpaid'"
                : "LOWER(status) = 'unpaid'";
        } else {
            $invWhere = "status IN ('Unpaid', 'Draft')";
        }
        $unpaidInv = Connection::fetchOne($conn, "SELECT COUNT(*) AS cnt, {$balExpr} AS tot FROM erp_invoices WHERE {$invWhere}");

        $openCmCount = 0;
        $availStoreCredit = 0.0;
        if (!$isAgent && Connection::tableExists($conn, 'credit_memo') && Connection::columnExists($conn, 'credit_memo', 'remaining_credit')) {
            $cmRow = Connection::fetchOne(
                $conn,
                "SELECT COUNT(*) AS cnt, COALESCE(SUM(remaining_credit), 0) AS tot
                 FROM credit_memo
                 WHERE status IN ('Available', 'Partially Applied') AND remaining_credit > 0.004"
            );
            $openCmCount = (int)($cmRow['cnt'] ?? 0);
            $availStoreCredit = round((float)($cmRow['tot'] ?? 0), 2);
        }

        return [
            'schema_ready'                  => true,
            'v2_schema_ready'               => $v2Ready,
            'customers_count'               => (int)($custRow['cnt'] ?? 0),
            'leads_count'                   => $leadsCount,
            'open_quotes_count'             => $openQuotesCount,
            'open_so_count'                 => (int)($openSo['cnt'] ?? 0),
            'pending_verify_so_count'       => (int)($pendVerifySo['cnt'] ?? 0),
            'pending_cancel_requests_count' => $pendCancelCount,
            'open_po_count'                 => $openPoCount,
            'pending_rn_count'              => $pendRnCount,
            'unpaid_inv_count'              => (int)($unpaidInv['cnt'] ?? 0),
            'unpaid_inv_total'              => round((float)($unpaidInv['tot'] ?? 0), 2),
            'open_credit_memos_count'       => $openCmCount,
            'available_store_credit'        => $availStoreCredit,
            'unpaid_payables_count'         => $unpaidPayablesCount,
            'unpaid_payables_total'         => $unpaidPayablesTotal,
        ];
    }

    public static function listCustomers(mysqli $conn, string $q = '', string $stage = 'All'): array
    {
        $res = CustomerService::listCustomers($conn, $q, 'All', 'All', 1, 2500, $stage);
        return $res['rows'];
    }

    public static function getCustomerDetail(mysqli $conn, int $id): ?array
    {
        $detail = CustomerService::getCustomerDetail($conn, $id);
        if (!$detail) {
            return null;
        }
        $row = $detail['customer'];
        $row['contacts'] = $detail['contacts'];
        return $row;
    }

    public static function listVendors(mysqli $conn, string $q = ''): array
    {
        if (!Connection::tableExists($conn, 'erp_vendors')) {
            return [];
        }
        if (trim($q) === '') {
            return Connection::fetchAll($conn, 'SELECT * FROM erp_vendors WHERE is_deleted = 0 ORDER BY vendor_name ASC');
        }
        $like = '%' . trim($q) . '%';
        return Connection::fetchAll(
            $conn,
            'SELECT * FROM erp_vendors WHERE is_deleted = 0 AND (vendor_name LIKE ? OR vendor_code LIKE ? OR contact_person LIKE ? OR email LIKE ?) ORDER BY vendor_name ASC',
            'ssss',
            [$like, $like, $like, $like]
        );
    }

    public static function saveVendor(mysqli $conn, array $input): array
    {
        if (!Connection::tableExists($conn, 'erp_vendors')) {
            throw new \RuntimeException('ERP tables have not been migrated yet.');
        }
        $id = (int)($input['vendor_id'] ?? 0);
        $name = normalize_upper($input['vendor_name'] ?? '');
        if ($name === '') {
            throw new \InvalidArgumentException('Vendor name is required.');
        }
        $contact = normalize_upper($input['contact_person'] ?? '');
        $email = normalize_email($input['email'] ?? '');
        $phone = trim((string)($input['phone'] ?? ''));
        $address = normalize_upper($input['billing_address'] ?? '');
        $terms = trim((string)($input['payment_terms_label'] ?? 'Due on receipt')) ?: 'Due on receipt';

        if ($id <= 0) {
            $nextRow = Connection::fetchOne($conn, 'SELECT COALESCE(MAX(vendor_id), 0) + 1001 AS n FROM erp_vendors');
            $code = 'VND-' . (int)($nextRow['n'] ?? random_int(1000, 9999));
            $id = Connection::insert(
                $conn,
                'INSERT INTO erp_vendors (vendor_code, vendor_name, contact_person, email, phone, billing_address, payment_terms_label)
                 VALUES (?, ?, ?, ?, ?, ?, ?)',
                'sssssss',
                [$code, $name, $contact, $email, $phone, $address, $terms]
            );
        } else {
            Connection::execute(
                $conn,
                'UPDATE erp_vendors SET vendor_name = ?, contact_person = ?, email = ?, phone = ?, billing_address = ?, payment_terms_label = ? WHERE vendor_id = ?',
                'ssssssi',
                [$name, $contact, $email, $phone, $address, $terms, $id]
            );
        }

        return Connection::fetchOne($conn, 'SELECT * FROM erp_vendors WHERE vendor_id = ? LIMIT 1', 'i', [$id]) ?: [];
    }

    public static function listProducts(mysqli $conn, string $q = ''): array
    {
        InvoiceSyncService::ensureAccountingSchema($conn);
        if (!Connection::tableExists($conn, 'products')) {
            return [];
        }
        $hasId = Connection::columnExists($conn, 'products', 'id');
        $hasStock = Connection::columnExists($conn, 'products', 'stock_qty');
        $hasLoc = Connection::columnExists($conn, 'products', 'default_location');
        $hasCost = Connection::columnExists($conn, 'products', 'unit_cost');

        $idSel = $hasId ? 'id' : '0 AS id';
        $stockSel = $hasStock ? 'stock_qty' : '0 AS stock_qty';
        $locSel = $hasLoc ? 'default_location' : "'MAIN WAREHOUSE' AS default_location";
        $costSel = $hasCost ? 'unit_cost' : '0.00 AS unit_cost';

        if (trim($q) === '') {
            return Connection::fetchAll($conn, "SELECT {$idSel}, sku, name, description, collection, final_price, {$costSel}, {$stockSel}, {$locSel} FROM products ORDER BY name ASC LIMIT 250");
        }
        $like = '%' . trim($q) . '%';
        return Connection::fetchAll(
            $conn,
            "SELECT {$idSel}, sku, name, description, collection, final_price, {$costSel}, {$stockSel}, {$locSel}
             FROM products
             WHERE name LIKE ? OR sku LIKE ? OR description LIKE ? OR collection LIKE ?
             ORDER BY name ASC LIMIT 250",
            'ssss',
            [$like, $like, $like, $like]
        );
    }

    public static function saveProduct(mysqli $conn, array $input): array
    {
        InvoiceSyncService::ensureAccountingSchema($conn);
        if (!Connection::tableExists($conn, 'products')) {
            throw new \RuntimeException('Products table not found.');
        }
        $id = (int)($input['id'] ?? $input['product_id'] ?? 0);
        $name = normalize_upper($input['name'] ?? '');
        if ($name === '') {
            throw new \InvalidArgumentException('Product name is required.');
        }
        $sku = normalize_upper($input['sku'] ?? '');
        if ($sku === '') {
            $sku = 'SKU-' . strtoupper(bin2hex(random_bytes(3)));
        }
        $price = max(0.0, (float)($input['final_price'] ?? 0));
        $unitCost = max(0.0, (float)($input['unit_cost'] ?? 0));
        $stock = max(0, (int)($input['stock_qty'] ?? 0));
        $loc = normalize_upper($input['default_location'] ?? 'MAIN WAREHOUSE') ?: 'MAIN WAREHOUSE';
        $desc = trim((string)($input['description'] ?? ''));

        $hasStock = Connection::columnExists($conn, 'products', 'stock_qty');
        $hasLoc = Connection::columnExists($conn, 'products', 'default_location');
        $hasCost = Connection::columnExists($conn, 'products', 'unit_cost');

        if ($id > 0 && Connection::columnExists($conn, 'products', 'id')) {
            $sets = ['name = ?', 'sku = ?', 'description = ?', 'final_price = ?'];
            $vals = [$name, $sku, $desc, $price];
            $types = 'sssd';
            if ($hasCost) {
                $sets[] = 'unit_cost = ?';
                $vals[] = $unitCost;
                $types .= 'd';
            }
            if ($hasStock) {
                $sets[] = 'stock_qty = ?';
                $vals[] = $stock;
                $types .= 'i';
            }
            if ($hasLoc) {
                $sets[] = 'default_location = ?';
                $vals[] = $loc;
                $types .= 's';
            }
            $vals[] = $id;
            $types .= 'i';
            Connection::execute($conn, 'UPDATE products SET ' . implode(', ', $sets) . ' WHERE id = ?', $types, $vals);
            $newId = $id;
        } else {
            $cols = ['name', 'sku', 'description', 'collection', 'final_price'];
            $vals = [$name, $sku, $desc, 'GENERAL', $price];
            $types = 'ssssd';
            if ($hasCost) {
                $cols[] = 'unit_cost';
                $vals[] = $unitCost;
                $types .= 'd';
            }
            if ($hasStock) {
                $cols[] = 'stock_qty';
                $vals[] = $stock;
                $types .= 'i';
            }
            if ($hasLoc) {
                $cols[] = 'default_location';
                $vals[] = $loc;
                $types .= 's';
            }

            $placeholders = implode(', ', array_fill(0, count($cols), '?'));
            $colSql = implode(', ', $cols);
            $newId = Connection::insert($conn, "INSERT INTO products ({$colSql}) VALUES ({$placeholders})", $types, $vals);
        }

        return [
            'id'               => $newId,
            'sku'              => $sku,
            'name'             => $name,
            'description'      => $desc,
            'collection'       => 'GENERAL',
            'final_price'      => $price,
            'unit_cost'        => $unitCost,
            'stock_qty'        => $stock,
            'default_location' => $loc,
        ];
    }

    public static function saveInventoryItem(mysqli $conn, array $input): array
    {
        if (!Connection::tableExists($conn, 'products')) {
            throw new \RuntimeException('Products table not found.');
        }
        $hasId = Connection::columnExists($conn, 'products', 'id');
        $hasStock = Connection::columnExists($conn, 'products', 'stock_qty');
        $hasLoc = Connection::columnExists($conn, 'products', 'default_location');
        $hasCollection = Connection::columnExists($conn, 'products', 'collection');

        $id = $hasId ? (int)($input['id'] ?? $input['product_id'] ?? 0) : 0;
        $name = normalize_upper($input['name'] ?? '');
        if ($name === '') {
            throw new \InvalidArgumentException('Item name is required.');
        }
        $sku = normalize_upper($input['sku'] ?? '');
        $price = max(0.0, (float)($input['final_price'] ?? 0));
        $stock = max(0, (int)($input['stock_qty'] ?? 0));
        $loc = normalize_upper($input['default_location'] ?? 'MAIN WAREHOUSE') ?: 'MAIN WAREHOUSE';
        $desc = trim((string)($input['description'] ?? ''));
        $collection = normalize_upper($input['collection'] ?? '') ?: 'GENERAL';

        if ($sku !== '') {
            $dupWhere = 'sku = ?';
            $dupTypes = 's';
            $dupParams = [$sku];
            if ($id > 0 && $hasId) {
                $dupWhere .= ' AND id <> ?';
                $dupTypes .= 'i';
                $dupParams[] = $id;
            }
            $dup = Connection::fetchOne($conn, "SELECT id FROM products WHERE {$dupWhere} LIMIT 1", $dupTypes, $dupParams);
            if ($dup) {
                throw new \InvalidArgumentException('SKU is already used by another item.');
            }
        }

        if ($id <= 0 || !$hasId) {
            if ($sku === '') {
                $sku = 'SKU-' . strtoupper(bin2hex(random_bytes(3)));
            }
            $cols = ['name', 'sku', 'description', 'final_price'];
            $vals = [$name, $sku, $desc, (string)$price];
            $types = 'ssss';
            if ($hasCollection) {
                $cols[] = 'collection';
                $vals[] = $collection;
                $types .= 's';
            }
            if ($hasStock) {
                $cols[] = 'stock_qty';
                $vals[] = $stock;
                $types .= 'i';
            }
            if ($hasLoc) {
                $cols[] = 'default_location';
                $vals[] = $loc;
                $types .= 's';
            }
            $placeholders = implode(', ', array_fill(0, count($cols), '?'));
            $id = (int)Connection::insert($conn, 'INSERT INTO products (' . implode(', ', $cols) . ") VALUES ({$placeholders})", $types, $vals);
        } else {
            $sets = ['name = ?', 'description = ?', 'final_price = ?'];
            $types = 'sss';
            $params = [$name, $desc, (string)$price];
            if ($sku !== '') {
                $sets[] = 'sku = ?';
                $types .= 's';
                $params[] = $sku;
            }
            if ($hasCollection) {
                $sets[] = 'collection = ?';
                $types .= 's';
                $params[] = $collection;
            }
            if ($hasStock) {
                $sets[] = 'stock_qty = ?';
                $types .= 'i';
                $params[] = $stock;
            }
            if ($hasLoc) {
                $sets[] = 'default_location = ?';
                $types .= 's';
                $params[] = $loc;
            }
            $params[] = $id;
            $types .= 'i';
            Connection::execute($conn, 'UPDATE products SET ' . implode(', ', $sets) . ' WHERE id = ?', $types, $params);
        }

        if ($hasId) {
            $stockSel = $hasStock ? 'stock_qty' : '0 AS stock_qty';
            $locSel = $hasLoc ? 'default_location' : "'MAIN WAREHOUSE' AS default_location";
            $collSel = $hasCollection ? 'collection' : "'GENERAL' AS collection";
            $row = Connection::fetchOne(
                $conn,
                "SELECT id, sku, name, description, {$collSel}, final_price, {$stockSel}, {$locSel} FROM products WHERE id = ? LIMIT 1",
                'i',
                [$id]
            );
            if ($row) {
                return $row;
            }
        }
        return ['id' => $id, 'name' => $name, 'sku' => $sku];
    }

    public static function listQuotes(mysqli $conn, string $q = '', string $status = 'All'): array
    {
        if (!Connection::tableExists($conn, 'erp_quotes')) {
            return [];
        }
        $where = ['1=1'];
        $types = '';
        $params = [];

        if (trim($q) !== '') {
            $like = '%' . trim($q) . '%';
            $where[] = '(qt.quote_code LIKE ? OR c.customer_name LIKE ? OR qt.recipient_contact LIKE ?)';
            array_push($params, $like, $like, $like);
            $types .= 'sss';
        }
        if ($status !== '' && strcasecmp($status, 'All') !== 0) {
            $where[] = 'qt.status = ?';
            $params[] = $status;
            $types .= 's';
        }
        $whereSql = 'WHERE ' . implode(' AND ', $where);

        return Connection::fetchAll(
            $conn,
            "SELECT qt.*, COALESCE(c.customer_name, 'Unknown') AS customer_name,
                    (SELECT COUNT(*) FROM erp_quote_items it WHERE it.quote_id = qt.quote_id) AS item_count
             FROM erp_quotes qt
             LEFT JOIN customer c ON qt.customer_id = c.customer_id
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
        $hdr = Connection::fetchOne(
            $conn,
            'SELECT qt.*, COALESCE(c.customer_name, "") AS customer_name
             FROM erp_quotes qt
             LEFT JOIN customer c ON qt.customer_id = c.customer_id
             WHERE qt.quote_id = ? LIMIT 1',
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
        $calc = self::computeTotals($items, $discRate);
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
                $nextRow = Connection::fetchOne($conn, 'SELECT COALESCE(MAX(quote_id), 0) + 1001 AS n FROM erp_quotes');
                $quoteCode = 'QUO-' . (int)($nextRow['n'] ?? random_int(1000, 9999));
                $id = Connection::insert(
                    $conn,
                    'INSERT INTO erp_quotes
                        (quote_code, customer_id, recipient_contact, shipping_address, billing_address, quote_date, expiry_date, payment_terms, status, discount_rate, subtotal, discount_amount, total_amount, document_note, attachment_file, created_by)
                     VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)',
                    'sisssssssddddssi',
                    [
                        $quoteCode,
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
            } else {
                $existing = Connection::fetchOne($conn, 'SELECT quote_code, status FROM erp_quotes WHERE quote_id = ? LIMIT 1', 'i', [$id]);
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

            self::insertDocumentItems($conn, 'erp_quote_items', 'quote_id', $id, $items);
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
            $nextRow = Connection::fetchOne($conn, 'SELECT COALESCE(MAX(so_header_id), 0) + 1001 AS n FROM erp_sales_orders');
            $soCode = 'CORD-' . (int)($nextRow['n'] ?? random_int(1000, 9999));

            $soId = Connection::insert(
                $conn,
                "INSERT INTO erp_sales_orders
                    (so_code, customer_id, recipient_contact, shipping_address, billing_address, po_number, order_date, delivery_date, payment_terms, status, discount_rate, subtotal, discount_amount, total_amount, document_note, attachment_file, created_by)
                 VALUES (?, ?, ?, ?, ?, ?, ?, NULL, ?, 'Open', ?, ?, ?, ?, ?, ?, ?)",
                'sissssssddddssi',
                [
                    $soCode,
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

            self::insertDocumentItems($conn, 'erp_sales_order_items', 'so_header_id', $soId, $quote['items'] ?? []);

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

    private static function ensureSalesOrderCreditColumns(mysqli $conn): void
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

    private static function decodeSoCreditPlanRow(array $row): array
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
                    (SELECT COUNT(*) FROM erp_sales_order_items it WHERE it.so_header_id = so.so_header_id) AS item_count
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
        $calc = self::computeTotals($items, $discRate);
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
            if (!$canVerify && in_array($status, ['Verified', 'Changes Requested'], true) && ($existing === null || $existing['status'] !== $status)) {
                throw new \RuntimeException('Only Admin Sales or Admin can verify or return sales orders.', 403);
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
        $soCode = $existing ? (string)$existing['so_code'] : '';

        $conn->begin_transaction();
        try {
            if ($id <= 0) {
                $nextRow = Connection::fetchOne($conn, 'SELECT COALESCE(MAX(so_header_id), 0) + 1001 AS n FROM erp_sales_orders');
                $soCode = 'CORD-' . (int)($nextRow['n'] ?? random_int(1000, 9999));
                $id = Connection::insert(
                    $conn,
                    'INSERT INTO erp_sales_orders
                        (so_code, customer_id, recipient_contact, shipping_address, po_number, order_date, delivery_date, payment_terms, status, discount_rate, subtotal, discount_amount, total_amount, document_note, attachment_file, created_by)
                     VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)',
                    'sisssssssddddssi',
                    [
                        $soCode,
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
            } else {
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
                }
            }

            self::insertDocumentItems($conn, 'erp_sales_order_items', 'so_header_id', $id, $items);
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
            AuditLogService::notifyRoles(
                $conn,
                RoleGuard::SALES_VERIFIERS,
                'sales_order_submit',
                'Sales Order Submitted for Verification',
                "{$actorName} submitted Sales Order {$soCode} ($" . number_format($calc['total'], 2) . ') for verification.',
                '/erp?view=sales_orders',
                $actorName
            );
        } elseif ($becameVerified && $existing) {
            $targetUid = (int)($existing['submitted_by'] ?? $existing['created_by'] ?? 0);
            self::notifyUser($conn, $targetUid, 'sales_order_verified', 'Sales Order Verified', "{$actorName} verified Sales Order {$soCode}.", '/erp?view=sales_orders', $actorName);
            AuditLogService::notifyRoles(
                $conn,
                ['ACCOUNTING'],
                'sales_order_verified',
                'Verified Sales Order Ready for Invoice',
                "Sales Order {$soCode} was verified by {$actorName}.",
                '/erp?view=sales_orders',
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
        AuditLogService::notifyRoles(
            $conn,
            RoleGuard::SALES_VERIFIERS,
            'sales_order_submit',
            'Sales Order Pending Verification',
            "{$actorName} submitted Sales Order {$so['so_code']} for {$so['customer_name']} ($" . number_format((float)$so['total_amount'], 2) . ').',
            '/erp?view=sales_orders',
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
            self::notifyUser(
                $conn,
                $targetUid,
                'sales_order_verified',
                'Sales Order Verified',
                "{$actorName} verified Sales Order {$so['so_code']}. Ready to proceed to Invoice.",
                '/erp?view=sales_orders',
                $actorName
            );
            AuditLogService::notifyRoles(
                $conn,
                ['ACCOUNTING'],
                'sales_order_verified',
                'Sales Order Verified for Invoicing',
                "Sales Order {$so['so_code']} was verified by {$actorName}.",
                '/erp?view=sales_orders',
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
            self::notifyUser(
                $conn,
                $targetUid,
                'sales_order_changes',
                'Sales Order Changes Requested',
                "{$actorName} requested changes on Sales Order {$so['so_code']}" . ($cleanNotes !== '' ? ": {$cleanNotes}" : '.'),
                '/erp?view=sales_orders',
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

        if ((string)$so['status'] !== 'Converted') {
            // Non-converted orders can be cancelled immediately if Admin/Admin Sales, or marked Cancelled cleanly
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
            '/erp?view=sales_orders',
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
            self::notifyUser(
                $conn,
                $reqUid,
                'so_cancel_rejected',
                "Cancel Request Declined: {$so['so_code']}",
                "{$actorName} declined the cancellation request for {$so['so_code']}: {$reasonText}",
                '/erp?view=sales_orders',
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
        $notifyQueue = [];

        $conn->begin_transaction();
        try {
            foreach ($ids as $soId) {
                $so = Connection::fetchOne($conn, 'SELECT * FROM erp_sales_orders WHERE so_header_id = ? LIMIT 1', 'i', [$soId]);
                if (!$so || $so['status'] === 'Converted') {
                    continue;
                }
                if ($so['status'] !== 'Verified') {
                    throw new \RuntimeException("Sales Order {$so['so_code']} must be verified by Admin Sales before converting to an Invoice.", 400);
                }

                $nextRow = Connection::fetchOne($conn, 'SELECT COALESCE(MAX(erp_invoice_id), 0) + 1001 AS n FROM erp_invoices');
                $invNo = 'CINV-' . (int)($nextRow['n'] ?? random_int(1000, 9999));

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
                                $invNo,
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
                                $invNo,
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
                            $invNo,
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

                if ($hasInvItems) {
                    $soItems = Connection::fetchAll($conn, 'SELECT * FROM erp_sales_order_items WHERE so_header_id = ? ORDER BY so_item_id ASC', 'i', [$soId]);
                    if (!empty($soItems)) {
                        self::insertDocumentItems($conn, 'erp_invoice_items', 'erp_invoice_id', $invId, $soItems);
                    }
                }

                Connection::execute(
                    $conn,
                    "UPDATE erp_sales_orders SET status = 'Converted', converted_invoice_id = ?, converted_invoice_no = ? WHERE so_header_id = ?",
                    'isi',
                    [$invId, $invNo, $soId]
                );
                $createdInvoices[] = $invNo;

                $targetUid = (int)($so['submitted_by'] ?? $so['created_by'] ?? 0);
                $soSavedPlan = self::decodeSoCreditPlanRow($so);
                $notifyQueue[] = [
                    'inv_id'         => $invId,
                    'user_id'        => $targetUid,
                    'inv_no'         => $invNo,
                    'so_id'          => $soId,
                    'so_code'        => (string)$so['so_code'],
                    'total_amount'   => $totalAmt,
                    'so_credit_plan' => $soSavedPlan,
                ];
            }
            $conn->commit();
        } catch (\Throwable $e) {
            $conn->rollback();
            throw $e;
        }

        if (!empty($createdInvoices)) {
            AuditLogService::writeActivity($conn, "{$actorName} converted verified Sales Order(s) to Invoice(s): " . implode(', ', $createdInvoices) . '.', 'Invoice');
            foreach ($notifyQueue as $nq) {
                $invId = (int)$nq['inv_id'];
                $soIdRef = (int)$nq['so_id'];
                InvoiceSyncService::syncErpInvoiceToTrackers($conn, $invId);

                $overrideRaw = null;
                if (isset($creditPlans[$soIdRef]) && is_array($creditPlans[$soIdRef])) {
                    $overrideRaw = $creditPlans[$soIdRef];
                } elseif (isset($creditPlans[(string)$soIdRef]) && is_array($creditPlans[(string)$soIdRef])) {
                    $overrideRaw = $creditPlans[(string)$soIdRef];
                }

                $effectivePlan = $overrideRaw !== null
                    ? self::sanitizeSoCreditPlan($overrideRaw, (float)$nq['total_amount'])
                    : $nq['so_credit_plan'];

                if (($effectivePlan['mode'] ?? '') === 'use' && ((float)($effectivePlan['requested_amount'] ?? 0) > 0.004 || !empty($effectivePlan['items']))) {
                    try {
                        $cmRes = CreditMemoService::applyMultipleCreditMemos(
                            $conn,
                            'ERP_INVOICE',
                            $invId,
                            $effectivePlan,
                            "Applied at SO conversion ({$nq['so_code']})",
                            'Store Credit Applied'
                        );
                        $appliedCredits[] = [
                            'invoice_id'            => $invId,
                            'invoice_no'            => (string)$nq['inv_no'],
                            'so_code'               => (string)$nq['so_code'],
                            'applied_total'         => (float)$cmRes['applied_total'],
                            'applications'          => $cmRes['applications'],
                            'remaining_balance_due' => (float)$cmRes['remaining_balance_due'],
                        ];
                    } catch (\Throwable $e) {
                        $creditWarnings[] = "Invoice {$nq['inv_no']} created, but Store Credit was not applied: " . $e->getMessage();
                    }
                }

                if ((int)$nq['user_id'] > 0) {
                    self::notifyUser(
                        $conn,
                        (int)$nq['user_id'],
                        'invoice_ready',
                        'Invoice Ready to View',
                        "Invoice {$nq['inv_no']} from verified Sales Order {$nq['so_code']} is now available.",
                        '/erp?view=invoices',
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
            if ($hasMainTrackerJoin) {
                $where[] = '(i.invoice_no LIKE ? OR c.customer_name LIKE ? OR mt.account_name LIKE ? OR i.source_so_code LIKE ?)';
                array_push($params, $like, $like, $like, $like);
                $types .= 'ssss';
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

        $whereSql = 'WHERE ' . implode(' AND ', $where);
        $rows = Connection::fetchAll(
            $conn,
            "SELECT i.erp_invoice_id AS invoice_id, i.invoice_no, i.customer_id,
                    {$custNameExpr} AS customer_name,
                    i.source_so_id, i.source_so_code, i.invoice_date, i.due_date,
                    i.subtotal, i.discount_amount, i.total_amount, i.status, {$extraSelect},
                    {$mtPayStatExpr},
                    so.verified_by_name, so.verified_at,
                    COALESCE(so.cancel_request_status, '') AS cancel_request_status
             FROM erp_invoices i
             LEFT JOIN customer c ON i.customer_id = c.customer_id
             {$mtJoinSql}
             LEFT JOIN erp_sales_orders so ON i.source_so_id = so.so_header_id
             {$whereSql}
             ORDER BY i.invoice_date DESC, i.erp_invoice_id DESC LIMIT 500",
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
            $idPh = implode(', ', array_fill(0, count($invIds), '?'));
            foreach (Connection::fetchAll(
                $conn,
                "SELECT DISTINCT erp_invoice_id FROM erp_invoice_items WHERE erp_invoice_id IN ({$idPh})",
                str_repeat('i', count($invIds)),
                $invIds
            ) as $itemRow) {
                $erpItemsSet[(int)$itemRow['erp_invoice_id']] = true;
            }
        }

        $legacyByCustAndNo = [];
        $legacyByNo = [];
        if (!empty($candNos) && Connection::tableExists($conn, 'invoice')) {
            $noList = array_keys($candNos);
            $noPh = implode(', ', array_fill(0, count($noList), '?'));
            foreach (Connection::fetchAll(
                $conn,
                "SELECT invoice_id, customerID, invoice_no
                 FROM invoice
                 WHERE (is_deleted = 0 OR is_deleted IS NULL)
                   AND invoice_file IS NOT NULL AND TRIM(invoice_file) != ''
                   AND invoice_no IN ({$noPh})
                 ORDER BY invoice_id DESC",
                str_repeat('s', count($noList)),
                $noList
            ) as $leg) {
                $k = self::normalizeInvoiceNoKey((string)($leg['invoice_no'] ?? ''));
                if ($k === '') {
                    continue;
                }
                $ck = (int)($leg['customerID'] ?? 0) . '|' . $k;
                if (!isset($legacyByCustAndNo[$ck])) {
                    $legacyByCustAndNo[$ck] = (int)$leg['invoice_id'];
                }
                if (!isset($legacyByNo[$k])) {
                    $legacyByNo[$k] = (int)$leg['invoice_id'];
                }
            }
        }

        foreach ($rows as &$r) {
            $invId = (int)$r['invoice_id'];
            $trackerId = (int)($r['main_tracker_id'] ?? 0);
            $hasOwnItems = !empty($erpItemsSet[$invId]) || !empty($r['source_so_id']);
            $k = self::normalizeInvoiceNoKey((string)($r['invoice_no'] ?? ''));
            $ck = (int)($r['customer_id'] ?? 0) . '|' . $k;
            $legacyId = $legacyByCustAndNo[$ck] ?? ($legacyByNo[$k] ?? 0);

            $r['tracker_id'] = $trackerId;
            $r['tracker_url'] = $trackerId > 0
                ? ('/trackers?tab=all&q=' . urlencode((string)$r['invoice_no']))
                : '';
            $r['is_tracker_origin'] = ($trackerId > 0 && !$hasOwnItems) ? 1 : 0;
            $r['tracker_status'] = (string)($r['tracker_payment_status'] ?? '');

            if (!$hasOwnItems && $legacyId > 0) {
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
        $hasCustBilling = Connection::columnExists($conn, 'customer', 'billing_address');
        $hasCustShipping = Connection::columnExists($conn, 'customer', 'shipping_address');
        $hasCustAddr = Connection::columnExists($conn, 'customer', 'address');
        $hasMainTrackerJoin = Connection::columnExists($conn, 'erp_invoices', 'main_tracker_id')
            && Connection::tableExists($conn, 'mgp_maintracker');

        $custFallbackAddr = $hasCustAddr ? 'COALESCE(c.address, "")' : "''";
        $billingCol = $hasCustBilling ? 'c.billing_address' : "{$custFallbackAddr} AS billing_address";
        $shippingCol = $hasCustShipping ? 'c.shipping_address' : "{$custFallbackAddr} AS shipping_address";
        $custNameExpr = $hasMainTrackerJoin
            ? "COALESCE(NULLIF(TRIM(c.customer_name), ''), NULLIF(TRIM(mt.account_name), ''), 'Unknown')"
            : "COALESCE(NULLIF(TRIM(c.customer_name), ''), 'Unknown')";
        $mtJoinSql = $hasMainTrackerJoin ? 'LEFT JOIN mgp_maintracker mt ON mt.mgptracker_id = i.main_tracker_id' : '';
        $mtPayStatExpr = $hasMainTrackerJoin ? "COALESCE(mt.payment_status, '') AS tracker_payment_status" : "'' AS tracker_payment_status";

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
                    {$custNameExpr} AS customer_name, {$billingCol}, {$shippingCol},
                    i.source_so_id, i.source_so_code, i.invoice_date, i.due_date,
                    i.subtotal, i.discount_amount, i.total_amount, i.status, {$extraSelect},
                    {$mtPayStatExpr},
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
        $legacyId = 0;
        if (!$hasOwnItems && Connection::tableExists($conn, 'invoice')) {
            $normKey = self::normalizeInvoiceNoKey((string)($inv['invoice_no'] ?? ''));
            if ($normKey !== '') {
                $custId = (int)($inv['customer_id'] ?? 0);
                $legMatch = $custId > 0
                    ? Connection::fetchOne(
                        $conn,
                        "SELECT invoice_id FROM invoice WHERE (is_deleted = 0 OR is_deleted IS NULL) AND invoice_file IS NOT NULL AND TRIM(invoice_file) != '' AND customerID = ? AND (UPPER(TRIM(invoice_no)) = ? OR REPLACE(UPPER(TRIM(LEADING '#' FROM TRIM(invoice_no))), ' ', '') = ?) ORDER BY invoice_id DESC LIMIT 1",
                        'iss',
                        [$custId, strtoupper(trim((string)$inv['invoice_no'])), $normKey]
                    )
                    : null;
                if (!$legMatch) {
                    $legMatch = Connection::fetchOne(
                        $conn,
                        "SELECT invoice_id FROM invoice WHERE (is_deleted = 0 OR is_deleted IS NULL) AND invoice_file IS NOT NULL AND TRIM(invoice_file) != '' AND (UPPER(TRIM(invoice_no)) = ? OR REPLACE(UPPER(TRIM(LEADING '#' FROM TRIM(invoice_no))), ' ', '') = ?) ORDER BY invoice_id DESC LIMIT 1",
                        'ss',
                        [strtoupper(trim((string)$inv['invoice_no'])), $normKey]
                    );
                }
                if ($legMatch) {
                    $legacyId = (int)$legMatch['invoice_id'];
                }
            }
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
            $mtMatch = Connection::fetchOne(
                $conn,
                'SELECT mgptracker_id FROM mgp_maintracker WHERE (is_deleted = 0 OR is_deleted IS NULL) AND erp_invoice_id = ? ORDER BY mgptracker_id DESC LIMIT 1',
                'i',
                [$id]
            );
            if ($mtMatch) {
                $trackerId = (int)$mtMatch['mgptracker_id'];
            }
        }
        $inv['tracker_id'] = $trackerId;
        $inv['tracker_url'] = $trackerId > 0
            ? ('/trackers?tab=all&q=' . urlencode((string)$inv['invoice_no']))
            : '';
        $inv['is_tracker_origin'] = ($trackerId > 0 && !$hasOwnItems) ? 1 : 0;
        if (!$hasOwnItems && $legacyId > 0) {
            $base = '/table_settings/download_invoice.php?invoice_id=' . $legacyId;
            $inv['view_url'] = $base . '&inline=1';
            $inv['download_url'] = $base;
        } else {
            $inv['view_url'] = '/table_settings/erp_so_pdf.php?type=inv&id=' . $id;
            $inv['download_url'] = '/table_settings/erp_so_pdf.php?type=inv&id=' . $id . '&download=1';
        }

        return $inv;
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

        $items = is_array($input['items'] ?? null) ? $input['items'] : [];
        $discRate = min(100.0, max(0.0, (float)($input['discount_rate'] ?? 0)));
        $calc = !empty($items)
            ? self::computeTotals($items, $discRate)
            : [
                'subtotal' => max(0.0, (float)($input['subtotal'] ?? 0)),
                'discAmt'  => max(0.0, (float)($input['discount_amount'] ?? 0)),
                'total'    => max(0.0, (float)($input['total_amount'] ?? 0)),
            ];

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
                $nextRow = Connection::fetchOne($conn, 'SELECT COALESCE(MAX(erp_invoice_id), 0) + 1001 AS n FROM erp_invoices');
                $invNo = 'CINV-' . (int)($nextRow['n'] ?? random_int(1000, 9999));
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
                    }
                } else {
                    $id = Connection::insert(
                        $conn,
                        'INSERT INTO erp_invoices (invoice_no, customer_id, invoice_date, due_date, subtotal, discount_amount, total_amount, status, created_by)
                         VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)',
                        'sissdddsi',
                        [$invNo, $customerId, $invoiceDate, $dueDate, $calc['subtotal'], $calc['discAmt'], $calc['total'], $status, $userId]
                    );
                }
            } else {
                $existing = Connection::fetchOne($conn, 'SELECT * FROM erp_invoices WHERE erp_invoice_id = ? LIMIT 1', 'i', [$id]);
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
                self::insertDocumentItems($conn, 'erp_invoice_items', 'erp_invoice_id', $id, $items);
            }

            $conn->commit();
        } catch (\Throwable $e) {
            $conn->rollback();
            throw $e;
        }

        InvoiceSyncService::syncErpInvoiceToTrackers($conn, $id);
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
        string $notes = ''
    ): array {
        if (!RoleGuard::canVerifyInvoicePayment()) {
            throw new \RuntimeException('Only Accounting and Admin can verify an invoice as Paid.', 403);
        }
        InvoiceSyncService::ensureAccountingSchema($conn);
        if ($invoiceId <= 0 || !Connection::tableExists($conn, 'erp_invoices')) {
            throw new \InvalidArgumentException('Invalid Invoice ID.');
        }

        $existing = Connection::fetchOne($conn, 'SELECT * FROM erp_invoices WHERE erp_invoice_id = ? LIMIT 1', 'i', [$invoiceId]);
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

        $invNo = (string)($existing['invoice_no'] ?? ('INV-' . $invoiceId));
        $total = round((float)($existing['total_amount'] ?? 0), 2);
        $currPaid = Connection::columnExists($conn, 'erp_invoices', 'amount_paid') ? round((float)($existing['amount_paid'] ?? 0), 2) : 0.0;
        $currCred = Connection::columnExists($conn, 'erp_invoices', 'credit_applied') ? round((float)($existing['credit_applied'] ?? 0), 2) : 0.0;
        $nextPaid = ($total > 0.004 && ($currPaid + $currCred) < ($total - 0.004))
            ? max(0.0, round($total - $currCred, 2))
            : $currPaid;
        if ($total <= 0.004 && $currPaid <= 0.004) {
            $nextPaid = 0.0;
        }

        $methodClean = trim($paymentMethod) ?: (trim((string)($existing['payment_method'] ?? '')) ?: 'Verified Paid');
        $noteClean = trim($notes);
        $userId = (int)($_SESSION['user_id'] ?? 0);
        $actorName = trim((string)($_SESSION['full_name'] ?? $_SESSION['username'] ?? 'User')) ?: 'User';

        $hasInvExt = Connection::columnExists($conn, 'erp_invoices', 'is_verified');
        $hasBalCol = Connection::columnExists($conn, 'erp_invoices', 'balance_due');
        $hasPayVerifiedCols = Connection::columnExists($conn, 'erp_invoices', 'payment_verified_by');
        $hasDocNote = Connection::columnExists($conn, 'erp_invoices', 'document_note');

        $conn->begin_transaction();
        try {
            if ($hasBalCol) {
                Connection::execute(
                    $conn,
                    "UPDATE erp_invoices
                     SET status = 'Paid', amount_paid = ?, balance_due = 0.00, payment_method = ?, paid_at = COALESCE(paid_at, NOW()), updated_by = ?
                     WHERE erp_invoice_id = ?",
                    'dsii',
                    [$nextPaid, $methodClean, $userId, $invoiceId]
                );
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
                $stampNote = '[Payment Verified by ' . $actorName . ' on ' . date('Y-m-d') . ': ' . $noteClean . ']';
                $combinedNote = $existingNote !== '' ? ($existingNote . "\n" . $stampNote) : $stampNote;
                Connection::execute($conn, 'UPDATE erp_invoices SET document_note = ? WHERE erp_invoice_id = ?', 'si', [$combinedNote, $invoiceId]);
            }

            $conn->commit();
        } catch (\Throwable $e) {
            $conn->rollback();
            throw $e;
        }

        InvoiceSyncService::syncErpInvoiceToTrackers($conn, $invoiceId);
        AuditLogService::writeActivity(
            $conn,
            "{$actorName} verified Invoice {$invNo} payment as Paid" . ($methodClean !== '' ? " ({$methodClean})" : '') . ', Total: $' . number_format($total, 2) . '.',
            'Invoice'
        );

        return self::getInvoiceDetail($conn, $invoiceId, false) ?: [];
    }

    public static function cancelInvoice(mysqli $conn, int $invoiceId, string $reason): array
    {
        return InvoiceSyncService::syncInvoiceCancellation($conn, $invoiceId, $reason, [
            'id'   => (int)($_SESSION['user_id'] ?? 0),
            'name' => (string)($_SESSION['full_name'] ?? $_SESSION['username'] ?? 'User'),
        ]);
    }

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

        $calc = self::computeTotals($items, (float)($input['discount_rate'] ?? 0));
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
                $nextRow = Connection::fetchOne($conn, 'SELECT COALESCE(MAX(po_id), 0) + 1001 AS n FROM erp_purchase_orders');
                $poCode = 'CPO-' . (int)($nextRow['n'] ?? random_int(1000, 9999));
                $id = Connection::insert(
                    $conn,
                    "INSERT INTO erp_purchase_orders
                        (po_code, vendor_id, vendor_address, recipient_contact, ref_number, po_date, payment_terms, status, discount_rate, subtotal, discount_amount, total_amount, document_note, attachment_file, created_by)
                     VALUES (?, ?, ?, ?, ?, ?, ?, 'Not Received', ?, ?, ?, ?, ?, ?, ?)",
                    'sisssssddddssi',
                    [
                        $poCode,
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
            } else {
                $existing = Connection::fetchOne($conn, 'SELECT status FROM erp_purchase_orders WHERE po_id = ? LIMIT 1', 'i', [$id]);
                if ($existing && $existing['status'] === 'Billed') {
                    throw new \RuntimeException('Billed purchase orders are locked and cannot be edited.');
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
        $po = Connection::fetchOne(
            $conn,
            "SELECT po.*, COALESCE(v.payment_terms_label, po.payment_terms, 'Due on receipt') AS resolved_terms
             FROM erp_purchase_orders po
             LEFT JOIN erp_vendors v ON v.vendor_id = po.vendor_id
             WHERE po.po_id = ? LIMIT 1",
            'i',
            [$poId]
        );
        if (!$po) {
            throw new \RuntimeException('Purchase order not found.');
        }
        if (trim($supInv) === '') {
            throw new \InvalidArgumentException('Supplier Invoice / Ref # is required.');
        }

        $rDate = preg_match('/^\d{4}-\d{2}-\d{2}$/', $receiveDate) ? $receiveDate : date('Y-m-d');
        $userId = (int)($_SESSION['user_id'] ?? 0);
        $terms = trim((string)($po['payment_terms'] ?: $po['resolved_terms'] ?: 'Due on receipt'));
        $dueMeta = InvoiceSyncService::resolveTermsAndDueDate($rDate, $terms);

        $conn->begin_transaction();
        try {
            $nextRow = Connection::fetchOne($conn, 'SELECT COALESCE(MAX(rn_id), 0) + 1001 AS n FROM erp_receiving_notes');
            $rnCode = 'RN-' . (int)($nextRow['n'] ?? random_int(1000, 9999));

            $hasApCols = Connection::columnExists($conn, 'erp_receiving_notes', 'due_date');
            if ($hasApCols) {
                $rnId = Connection::insert(
                    $conn,
                    "INSERT INTO erp_receiving_notes (rn_code, po_id, vendor_id, supplier_invoice_no, receive_date, payment_terms, due_date, total_amount, amount_paid, status, payment_status, notes, created_by)
                     VALUES (?, ?, ?, ?, ?, ?, ?, ?, 0.00, 'To Bill', 'Unpaid', ?, ?)",
                    'siissssdsi',
                    [$rnCode, $poId, $po['vendor_id'], $supInv, $rDate, $dueMeta['label'], $dueMeta['due_date'], $po['total_amount'], $notes, $userId]
                );
            } else {
                $rnId = Connection::insert(
                    $conn,
                    "INSERT INTO erp_receiving_notes (rn_code, po_id, vendor_id, supplier_invoice_no, receive_date, total_amount, status, notes, created_by)
                     VALUES (?, ?, ?, ?, ?, ?, 'To Bill', ?, ?)",
                    'siissdsi',
                    [$rnCode, $poId, $po['vendor_id'], $supInv, $rDate, $po['total_amount'], $notes, $userId]
                );
            }

            // Increment product inventory stock for catalog items received
            if (Connection::tableExists($conn, 'erp_purchase_order_items') && Connection::columnExists($conn, 'products', 'stock_qty')) {
                $poItems = Connection::fetchAll($conn, 'SELECT product_id, qty, outstanding_qty FROM erp_purchase_order_items WHERE po_id = ?', 'i', [$poId]);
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

    public static function uploadAttachment(array $file): string
    {
        $check = mdash_validate_attachment_upload($file, 15 * 1024 * 1024);
        if (!$check['ok']) {
            throw new \InvalidArgumentException($check['error']);
        }
        $dir = mdash_storage_path('erp_attachments');
        $fname = 'erp_' . bin2hex(random_bytes(8)) . '.' . $check['ext'];
        if (!move_uploaded_file($file['tmp_name'], $dir . DIRECTORY_SEPARATOR . $fname)) {
            throw new \RuntimeException('Failed to store attachment.');
        }
        return $fname;
    }

    public static function commandSearch(mysqli $conn, string $q = '', string $role = ''): array
    {
        $normRole = strtoupper(trim($role));
        $isAgent = ($normRole === 'EMPLOYEE');

        $allActions = [
            ['id' => 'act_new_so', 'label' => 'New Sales Order', 'category' => 'Sales', 'type' => 'view', 'target' => 'new_sales_order'],
            ['id' => 'act_new_quote', 'label' => 'New Quote', 'category' => 'Sales', 'type' => 'view', 'target' => 'new_quote'],
            ['id' => 'act_view_quotes', 'label' => 'View Quotes', 'category' => 'Sales', 'type' => 'view', 'target' => 'quotes'],
            ['id' => 'act_new_po', 'label' => 'New Purchase Order', 'category' => 'Purchasing', 'type' => 'view', 'target' => 'new_purchase_order', 'hideForAgent' => true],
            ['id' => 'act_new_cust', 'label' => 'New Customer / Lead', 'category' => 'Customers', 'type' => 'modal', 'target' => 'new_customer_modal'],
            ['id' => 'act_new_vnd', 'label' => 'New Vendor', 'category' => 'Purchasing', 'type' => 'modal', 'target' => 'new_vendor_modal', 'hideForAgent' => true],
            ['id' => 'act_new_prod', 'label' => 'New Product', 'category' => 'Inventory', 'type' => 'modal', 'target' => 'new_product_modal', 'hideForAgent' => true],
            ['id' => 'act_convert_so', 'label' => 'Convert Sales Orders to Invoices', 'category' => 'Accounting', 'type' => 'modal', 'target' => 'convert_so_modal', 'hideForAgent' => true],
            ['id' => 'act_view_inv', 'label' => 'View Invoices Hub', 'category' => 'Accounting', 'type' => 'view', 'target' => 'invoices'],
            ['id' => 'act_view_rn', 'label' => 'View Receiving Notes', 'category' => 'Inventory', 'type' => 'view', 'target' => 'receiving_notes', 'hideForAgent' => true],
            ['id' => 'act_trackers', 'label' => 'Open Trackers & Order Logs', 'category' => 'Reports', 'type' => 'link', 'target' => 'trackers'],
            ['id' => 'act_aging', 'label' => 'Open Aging Report', 'category' => 'Reports', 'type' => 'link', 'target' => 'aging'],
            ['id' => 'act_credit', 'label' => 'Open Credit Memos', 'category' => 'Reports', 'type' => 'link', 'target' => 'credit'],
            ['id' => 'act_users', 'label' => 'Manage Staff Users', 'category' => 'Admin', 'type' => 'link', 'target' => 'users', 'adminOnly' => true],
        ];

        $qTrim = trim($q);
        $actions = array_values(array_filter($allActions, static function (array $a) use ($qTrim, $isAgent, $normRole): bool {
            if ($isAgent && !empty($a['hideForAgent'])) {
                return false;
            }
            if (!empty($a['adminOnly']) && $normRole !== 'ADMIN') {
                return false;
            }
            if ($qTrim === '') {
                return true;
            }
            return stripos($a['label'], $qTrim) !== false || stripos($a['category'], $qTrim) !== false;
        }));
        $actions = array_map(static function (array $a): array {
            unset($a['hideForAgent'], $a['adminOnly']);
            return $a;
        }, $actions);

        $records = [];
        if ($qTrim !== '') {
            $like = '%' . $qTrim . '%';
            foreach (Connection::fetchAll(
                $conn,
                'SELECT customer_id, customer_name, customer_no FROM customer WHERE (is_deleted = 0 OR is_deleted IS NULL) AND (customer_name LIKE ? OR customer_no LIKE ?) LIMIT 5',
                'ss',
                [$like, $like]
            ) as $c) {
                $records[] = [
                    'type'  => 'customer',
                    'id'    => (int)$c['customer_id'],
                    'label' => (string)$c['customer_name'],
                    'sub'   => (string)($c['customer_no'] ?: 'Customer'),
                ];
            }

            if (Connection::tableExists($conn, 'erp_quotes')) {
                foreach (Connection::fetchAll(
                    $conn,
                    'SELECT quote_id, quote_code, status FROM erp_quotes WHERE quote_code LIKE ? LIMIT 5',
                    's',
                    [$like]
                ) as $qt) {
                    $records[] = [
                        'type'  => 'quote',
                        'id'    => (int)$qt['quote_id'],
                        'label' => (string)$qt['quote_code'],
                        'sub'   => 'Quote • ' . $qt['status'],
                    ];
                }
            }

            if (Connection::tableExists($conn, 'erp_sales_orders')) {
                foreach (Connection::fetchAll(
                    $conn,
                    'SELECT so_header_id, so_code, status FROM erp_sales_orders WHERE so_code LIKE ? OR po_number LIKE ? LIMIT 5',
                    'ss',
                    [$like, $like]
                ) as $s) {
                    $records[] = [
                        'type'  => 'sales_order',
                        'id'    => (int)$s['so_header_id'],
                        'label' => (string)$s['so_code'],
                        'sub'   => 'SO • ' . $s['status'],
                    ];
                }
            }

            if (!$isAgent && Connection::tableExists($conn, 'erp_purchase_orders')) {
                foreach (Connection::fetchAll(
                    $conn,
                    'SELECT po_id, po_code, status FROM erp_purchase_orders WHERE po_code LIKE ? OR ref_number LIKE ? LIMIT 5',
                    'ss',
                    [$like, $like]
                ) as $p) {
                    $records[] = [
                        'type'  => 'purchase_order',
                        'id'    => (int)$p['po_id'],
                        'label' => (string)$p['po_code'],
                        'sub'   => 'PO • ' . $p['status'],
                    ];
                }
            }
        }

        return ['actions' => array_slice($actions, 0, 8), 'records' => $records];
    }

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
    private static function buildStructuredDocumentPayload(mysqli $conn, string $cleanType, int $id, bool $verifiedOnly = false): array
    {
        if ($cleanType === 'quote') {
            $doc = self::getQuoteDetail($conn, $id);
            if (!$doc) {
                throw new \RuntimeException('Quote not found.', 404);
            }
            $cust = Connection::fetchOne($conn, 'SELECT customer_email FROM customer WHERE customer_id = ? LIMIT 1', 'i', [(int)($doc['customer_id'] ?? 0)]);
            $billing = trim((string)($doc['billing_address'] ?? ''));
            $shipping = trim((string)($doc['shipping_address'] ?? ''));
            return array_merge([
                'docType'        => 'quote',
                'docId'          => $id,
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
            $doc = self::getSalesOrderDetail($conn, $id);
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
            $doc = self::getPurchaseOrderDetail($conn, $id);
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
            $inv = self::getInvoiceDetail($conn, $id, $verifiedOnly);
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
            $displayStatus = $isPaid ? 'Paid' : (string)$inv['status'];
            $baseNote = trim((string)($inv['document_note'] ?? ''));
            $settlementParts = ['Status: ' . $displayStatus];
            if ($paidAmt > 0.004) {
                $settlementParts[] = 'Paid: $' . number_format($paidAmt, 2);
            }
            if ($creditAmt > 0.004) {
                $settlementParts[] = 'Credit Applied: $' . number_format($creditAmt, 2);
            }
            $settlementParts[] = 'Balance Due: $' . number_format($balDue, 2);
            $combinedNote = trim($baseNote !== '' ? ($baseNote . ' | ' . implode(' | ', $settlementParts)) : implode(' | ', $settlementParts));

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

            return array_merge([
                'docType'        => 'inv',
                'docId'          => $id,
                'filename'       => $inv['invoice_no'] . '.pdf',
                'title'          => 'INVOICE',
                'docNumber'      => (string)$inv['invoice_no'],
                'date'           => self::pdfSafeDate($inv['invoice_date'] ?? ''),
                'terms'          => (string)($inv['payment_terms'] ?? ''),
                'totalDue'       => $balDue,
                'creditApplied'  => round($creditAmt, 2),
                'amountPaid'     => round($paidAmt, 2),
                'balanceDue'     => round($balDue, 2),
                'plannedCredit'  => 0.0,
                'appliedCredits' => $appliedCredits,
                'isPaid'         => $isPaid,
                'stampText'      => $isPaid ? 'PAID' : '',
                'recipientEmail' => trim((string)($cust['customer_email'] ?? '')),
                'blocks'         => [
                    ['label' => 'Billing address', 'name' => (string)$inv['customer_name'], 'address' => $billing !== '' ? $billing : $shipping],
                    ['label' => 'Shipping address', 'name' => (string)$inv['customer_name'], 'address' => $shipping],
                ],
                'refLabel'       => 'Due Date',
                'refValue'       => $dueDate . ($srcSo !== '' ? '  |  Source SO: ' . $srcSo : ''),
                'items'          => self::docItemsForPdf($inv['items'] ?? []),
                'note'           => $combinedNote,
            ], self::docMoneyBlock((float)$inv['subtotal'], (float)($inv['discount_rate'] ?? 0), (float)$inv['discount_amount'], (float)$inv['total_amount']));
        }

        if ($cleanType === 'cm') {
            $cm = CreditMemoService::getCreditMemoDetail($conn, $id);
            if (!$cm) {
                throw new \RuntimeException('Credit Memo not found.', 404);
            }
            $creditNo = trim((string)($cm['credit_no'] ?? '')) ?: ('CM-' . $id);
            $safeCode = preg_replace('/[^A-Za-z0-9_-]/', '_', $creditNo) ?: ('CM-' . $id);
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
                'filename'        => $safeCode . '.pdf',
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

    public static function generateDocumentPdf(mysqli $conn, string $type, int $id, bool $verifiedOnly = false, array $params = []): array
    {
        $cleanType = strtolower(trim($type));
        if (in_array($cleanType, ['quote', 'so', 'po', 'inv', 'cm'], true)) {
            $pdfDoc = self::buildStructuredDocumentPayload($conn, $cleanType, $id, $verifiedOnly);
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

    public static function insertDocumentItems(mysqli $conn, string $table, string $fkCol, int $parentId, array $items): void
    {
        foreach ($items as $it) {
            $desc = trim((string)($it['description'] ?? ''));
            if ($desc === '') {
                continue;
            }
            $prodId = !empty($it['product_id']) ? (int)$it['product_id'] : null;
            $sku = trim((string)($it['sku'] ?? ''));
            $packQty = max(0.01, (float)($it['pack_qty'] ?? 1));
            $qty = max(0.0, (float)($it['qty'] ?? 0));
            $unitPrice = max(0.0, (float)($it['unit_price'] ?? 0));
            $discPct = min(100.0, max(0.0, (float)($it['discount_pct'] ?? 0)));
            $lineTotal = round($qty * $unitPrice * (1 - $discPct / 100), 2);
            $loc = trim((string)($it['location'] ?? 'MAIN WAREHOUSE')) ?: 'MAIN WAREHOUSE';

            Connection::execute(
                $conn,
                "INSERT INTO `{$table}` (`{$fkCol}`, product_id, sku, description, pack_qty, qty, unit_price, discount_pct, line_total, location)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)",
                'iissddddds',
                [$parentId, $prodId, $sku, $desc, $packQty, $qty, $unitPrice, $discPct, $lineTotal, $loc]
            );
        }
    }

    private static function notifyUser(
        mysqli $conn,
        int $userId,
        string $type,
        string $title,
        string $message,
        string $link = '',
        string $createdBy = 'System'
    ): void {
        if ($userId <= 0) {
            return;
        }
        try {
            $stmt = @$conn->prepare(
                'INSERT INTO notifications (user_id, type, title, message, date, is_read, created_by, link)
                 VALUES (?, ?, ?, ?, NOW(), 0, ?, ?)'
            );
            if ($stmt) {
                $stmt->bind_param('isssss', $userId, $type, $title, $message, $createdBy, $link);
                $stmt->execute();
                $stmt->close();
            }
        } catch (\Throwable $e) {
            error_log('ErpService::notifyUser skipped: ' . $e->getMessage());
        }
    }

    public static function computeTotals(array $items, float $discRate): array
    {
        $sub = 0.0;
        foreach ($items as $it) {
            $qty = max(0.0, (float)($it['qty'] ?? 0));
            $price = max(0.0, (float)($it['unit_price'] ?? 0));
            $disc = min(100.0, max(0.0, (float)($it['discount_pct'] ?? 0)));
            $sub += round($qty * $price * (1 - $disc / 100), 2);
        }
        $cleanSub = round($sub, 2);
        $rate = min(100.0, max(0.0, $discRate));
        $discAmt = round($cleanSub * ($rate / 100), 2);
        $total = max(0.0, round($cleanSub - $discAmt, 2));
        return ['subtotal' => $cleanSub, 'discAmt' => $discAmt, 'total' => $total];
    }

    public static function getMapsConfig(mysqli $conn): array
    {
        $base = function_exists('mdash_maps_config')
            ? mdash_maps_config()
            : ['provider' => 'geoapify', 'api_key' => '', 'geoapify_api_key' => '', 'google_maps_api_key' => ''];

        $dbSettings = [];
        if (Connection::tableExists($conn, 'system_settings')) {
            $rows = Connection::fetchAll(
                $conn,
                "SELECT setting_key, setting_value FROM system_settings WHERE setting_key IN ('maps_provider', 'geoapify_api_key', 'google_maps_api_key')"
            );
            foreach ($rows as $r) {
                $dbSettings[(string)$r['setting_key']] = trim((string)($r['setting_value'] ?? ''));
            }
        }

        $geoKey = ($dbSettings['geoapify_api_key'] ?? '') !== ''
            ? $dbSettings['geoapify_api_key']
            : (string)($base['geoapify_api_key'] ?? '');
        $googleKey = ($dbSettings['google_maps_api_key'] ?? '') !== ''
            ? $dbSettings['google_maps_api_key']
            : (string)($base['google_maps_api_key'] ?? '');

        $provider = strtolower((string)($dbSettings['maps_provider'] ?? ''));
        if (!in_array($provider, ['geoapify', 'google'], true)) {
            if ($geoKey !== '') {
                $provider = 'geoapify';
            } elseif ($googleKey !== '') {
                $provider = 'google';
            } else {
                $provider = in_array($base['provider'] ?? '', ['geoapify', 'google'], true)
                    ? (string)$base['provider']
                    : 'geoapify';
            }
        }

        $activeKey = $provider === 'google' ? $googleKey : $geoKey;

        return [
            'provider'            => $provider,
            'api_key'             => $activeKey,
            'geoapify_api_key'    => $geoKey,
            'google_maps_api_key' => $googleKey,
            'configured'          => $activeKey !== '',
        ];
    }

    public static function saveMapsConfig(mysqli $conn, string $apiKey, string $provider = ''): array
    {
        $cleanKey = trim($apiKey);
        $cleanProvider = strtolower(trim($provider));
        if (!in_array($cleanProvider, ['geoapify', 'google'], true)) {
            $cleanProvider = ($cleanKey !== '' && stripos($cleanKey, 'AIza') === 0) ? 'google' : 'geoapify';
        }

        if (!Connection::tableExists($conn, 'system_settings')) {
            Connection::execute(
                $conn,
                "CREATE TABLE IF NOT EXISTS system_settings (
                    setting_key VARCHAR(100) NOT NULL PRIMARY KEY,
                    setting_value TEXT NULL,
                    updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4"
            );
        }

        $keySettingName = $cleanProvider === 'google' ? 'google_maps_api_key' : 'geoapify_api_key';
        $upsertSql = 'INSERT INTO system_settings (setting_key, setting_value) VALUES (?, ?) ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value)';
        Connection::execute($conn, $upsertSql, 'ss', ['maps_provider', $cleanProvider]);
        Connection::execute($conn, $upsertSql, 'ss', [$keySettingName, $cleanKey]);

        $actor = (string)($_SESSION['full_name'] ?? $_SESSION['username'] ?? 'Admin');
        $label = $cleanProvider === 'google' ? 'Google Maps Places' : 'Geoapify Address Autocomplete';
        $actionNote = $cleanKey !== '' ? "updated {$label} API key." : "cleared {$label} API key.";
        AuditLogService::writeActivity($conn, "{$actor} {$actionNote}", 'ERP Settings');

        return self::getMapsConfig($conn);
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
        int $erpInvoiceId = 0,
        int $trackerId = 0
    ): array {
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
