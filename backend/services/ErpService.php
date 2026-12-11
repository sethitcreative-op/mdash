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
                'schema_ready'            => false,
                'v2_schema_ready'         => false,
                'customers_count'         => (int)($custRow['cnt'] ?? 0),
                'leads_count'             => $leadsCount,
                'open_quotes_count'       => 0,
                'open_so_count'           => 0,
                'pending_verify_so_count' => 0,
                'open_po_count'           => 0,
                'pending_rn_count'        => 0,
                'unpaid_inv_count'        => 0,
            ];
        }

        $openQuotesCount = 0;
        if (Connection::tableExists($conn, 'erp_quotes')) {
            $qtRow = Connection::fetchOne($conn, "SELECT COUNT(*) AS cnt FROM erp_quotes WHERE status IN ('Draft', 'Sent', 'Accepted')");
            $openQuotesCount = (int)($qtRow['cnt'] ?? 0);
        }

        $openSo = Connection::fetchOne($conn, "SELECT COUNT(*) AS cnt FROM erp_sales_orders WHERE status IN ('Open', 'Pending Verification', 'Changes Requested', 'Verified', 'Confirmed')");
        $pendVerifySo = Connection::fetchOne($conn, "SELECT COUNT(*) AS cnt FROM erp_sales_orders WHERE status = 'Pending Verification'");

        $openPoCount = 0;
        $pendRnCount = 0;
        if (!$isAgent) {
            $openPo = Connection::fetchOne($conn, "SELECT COUNT(*) AS cnt FROM erp_purchase_orders WHERE status IN ('Not Received', 'Partially Received')");
            $pendRn = Connection::fetchOne($conn, "SELECT COUNT(*) AS cnt FROM erp_receiving_notes WHERE status = 'To Bill'");
            $openPoCount = (int)($openPo['cnt'] ?? 0);
            $pendRnCount = (int)($pendRn['cnt'] ?? 0);
        }

        $hasInvVerified = Connection::columnExists($conn, 'erp_invoices', 'is_verified');
        if ($isAgent) {
            $invWhere = $hasInvVerified
                ? "is_verified = 1 AND LOWER(status) = 'unpaid'"
                : "LOWER(status) = 'unpaid'";
        } else {
            $invWhere = "status IN ('Unpaid', 'Draft')";
        }
        $unpaidInv = Connection::fetchOne($conn, "SELECT COUNT(*) AS cnt FROM erp_invoices WHERE {$invWhere}");

        return [
            'schema_ready'            => true,
            'v2_schema_ready'         => $v2Ready,
            'customers_count'         => (int)($custRow['cnt'] ?? 0),
            'leads_count'             => $leadsCount,
            'open_quotes_count'       => $openQuotesCount,
            'open_so_count'           => (int)($openSo['cnt'] ?? 0),
            'pending_verify_so_count' => (int)($pendVerifySo['cnt'] ?? 0),
            'open_po_count'           => $openPoCount,
            'pending_rn_count'        => $pendRnCount,
            'unpaid_inv_count'        => (int)($unpaidInv['cnt'] ?? 0),
        ];
    }

    public static function listCustomers(mysqli $conn, string $q = '', string $stage = 'All'): array
    {
        $res = CustomerService::listCustomers($conn, $q, 'All', 'All', 1, 200, $stage);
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
        if (!Connection::tableExists($conn, 'products')) {
            return [];
        }
        $hasId = Connection::columnExists($conn, 'products', 'id');
        $hasStock = Connection::columnExists($conn, 'products', 'stock_qty');
        $hasLoc = Connection::columnExists($conn, 'products', 'default_location');

        $idSel = $hasId ? 'id' : '0 AS id';
        $stockSel = $hasStock ? 'stock_qty' : '0 AS stock_qty';
        $locSel = $hasLoc ? 'default_location' : "'MAIN WAREHOUSE' AS default_location";

        if (trim($q) === '') {
            return Connection::fetchAll($conn, "SELECT {$idSel}, sku, name, description, collection, final_price, {$stockSel}, {$locSel} FROM products ORDER BY name ASC LIMIT 250");
        }
        $like = '%' . trim($q) . '%';
        return Connection::fetchAll(
            $conn,
            "SELECT {$idSel}, sku, name, description, collection, final_price, {$stockSel}, {$locSel}
             FROM products
             WHERE name LIKE ? OR sku LIKE ? OR description LIKE ? OR collection LIKE ?
             ORDER BY name ASC LIMIT 250",
            'ssss',
            [$like, $like, $like, $like]
        );
    }

    public static function saveProduct(mysqli $conn, array $input): array
    {
        if (!Connection::tableExists($conn, 'products')) {
            throw new \RuntimeException('Products table not found.');
        }
        $name = normalize_upper($input['name'] ?? '');
        if ($name === '') {
            throw new \InvalidArgumentException('Product name is required.');
        }
        $sku = normalize_upper($input['sku'] ?? '');
        if ($sku === '') {
            $sku = 'SKU-' . strtoupper(bin2hex(random_bytes(3)));
        }
        $price = max(0.0, (float)($input['final_price'] ?? 0));
        $stock = max(0, (int)($input['stock_qty'] ?? 0));
        $loc = normalize_upper($input['default_location'] ?? 'MAIN WAREHOUSE') ?: 'MAIN WAREHOUSE';
        $desc = trim((string)($input['description'] ?? ''));

        $cols = ['name', 'sku', 'description', 'collection', 'final_price'];
        $vals = [$name, $sku, $desc, 'GENERAL', $price];
        $types = 'ssssd';
        if (Connection::columnExists($conn, 'products', 'stock_qty')) {
            $cols[] = 'stock_qty';
            $vals[] = $stock;
            $types .= 'i';
        }
        if (Connection::columnExists($conn, 'products', 'default_location')) {
            $cols[] = 'default_location';
            $vals[] = $loc;
            $types .= 's';
        }

        $placeholders = implode(', ', array_fill(0, count($cols), '?'));
        $colSql = implode(', ', $cols);
        $newId = Connection::insert($conn, "INSERT INTO products ({$colSql}) VALUES ({$placeholders})", $types, $vals);

        return [
            'id'               => $newId,
            'sku'              => $sku,
            'name'             => $name,
            'description'      => $desc,
            'collection'       => 'GENERAL',
            'final_price'      => $price,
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
        $allowedStatuses = ['Draft', 'Sent', 'Accepted', 'Rejected', 'Declined'];
        $status = in_array((string)($input['status'] ?? 'Draft'), $allowedStatuses, true) ? (string)$input['status'] : 'Draft';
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

    public static function listSalesOrders(mysqli $conn, string $q = '', string $status = 'All'): array
    {
        if (!Connection::tableExists($conn, 'erp_sales_orders')) {
            return [];
        }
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
        return $hdr;
    }

    public static function saveSalesOrder(mysqli $conn, array $input, string $actorRole = 'ADMIN'): array
    {
        if (!Connection::tableExists($conn, 'erp_sales_orders')) {
            throw new \RuntimeException('ERP schema is not initialized.');
        }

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

    public static function listConvertibleSalesOrders(mysqli $conn, string $after = '', string $before = '', int $customerId = 0): array
    {
        if (!Connection::tableExists($conn, 'erp_sales_orders')) {
            return [];
        }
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
        return Connection::fetchAll(
            $conn,
            "SELECT so.so_header_id, so.so_code, so.order_date, so.total_amount, so.verified_by_name, so.verified_at, COALESCE(c.customer_name, 'Unknown') AS customer_name
             FROM erp_sales_orders so
             LEFT JOIN customer c ON so.customer_id = c.customer_id
             {$whereSql}
             ORDER BY so.order_date DESC, so.so_header_id DESC",
            $types,
            $params
        );
    }

    public static function convertSalesOrders(mysqli $conn, array $soIds, string $convDate = ''): array
    {
        if (!Connection::tableExists($conn, 'erp_invoices')) {
            throw new \RuntimeException('ERP tables are not initialized.');
        }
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

                $terms = strtoupper((string)($so['payment_terms'] ?? 'NET 30'));
                $days = 30;
                if (strpos($terms, '15') !== false) {
                    $days = 15;
                } elseif (strpos($terms, '10') !== false) {
                    $days = 10;
                } elseif (strpos($terms, 'RECEIPT') !== false || strpos($terms, 'COD') !== false) {
                    $days = 0;
                }
                $dueDate = date('Y-m-d', strtotime($date . " +{$days} days"));

                if ($hasInvExt) {
                    $verifiedBy = !empty($so['verified_by']) ? (int)$so['verified_by'] : $userId;
                    $verifiedAt = !empty($so['verified_at']) ? (string)$so['verified_at'] : date('Y-m-d H:i:s');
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
                            (float)$so['total_amount'],
                            (string)($so['document_note'] ?? ''),
                            $verifiedBy,
                            $verifiedAt,
                            $userId,
                        ]
                    );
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
                            (float)$so['total_amount'],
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
                if ($targetUid > 0) {
                    $notifyQueue[] = ['user_id' => $targetUid, 'inv_no' => $invNo, 'so_code' => (string)$so['so_code']];
                }
            }
            $conn->commit();
        } catch (\Throwable $e) {
            $conn->rollback();
            throw $e;
        }

        if (!empty($createdInvoices)) {
            AuditLogService::writeActivity($conn, "{$actorName} converted verified Sales Order(s) to Invoice(s): " . implode(', ', $createdInvoices) . '.', 'Invoice');
            foreach ($notifyQueue as $nq) {
                self::notifyUser(
                    $conn,
                    $nq['user_id'],
                    'invoice_ready',
                    'Invoice Ready to View',
                    "Invoice {$nq['inv_no']} from verified Sales Order {$nq['so_code']} is now available.",
                    '/erp?view=invoices',
                    $actorName
                );
            }
        }

        return $createdInvoices;
    }

    public static function listInvoices(mysqli $conn, string $bucket = 'all', string $q = '', bool $verifiedOnly = false): array
    {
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
            $where[] = '(i.invoice_no LIKE ? OR c.customer_name LIKE ? OR i.source_so_code LIKE ?)';
            array_push($params, $like, $like, $like);
            $types .= 'sss';
        }

        $extraCols = [];
        $extraCols[] = $hasIsVerified ? 'i.is_verified' : '1 AS is_verified';
        $extraCols[] = $hasTerms ? 'i.payment_terms' : "'Due on receipt' AS payment_terms";
        $extraCols[] = $hasDocNote ? 'i.document_note' : "'' AS document_note";
        $extraCols[] = $hasDiscRate ? 'i.discount_rate' : '0 AS discount_rate';
        $extraSelect = implode(', ', $extraCols);

        $whereSql = 'WHERE ' . implode(' AND ', $where);
        $rows = Connection::fetchAll(
            $conn,
            "SELECT i.erp_invoice_id AS invoice_id, i.invoice_no, i.customer_id,
                    COALESCE(c.customer_name, 'Unknown') AS customer_name,
                    i.source_so_id, i.source_so_code, i.invoice_date, i.due_date,
                    i.subtotal, i.discount_amount, i.total_amount, i.status, {$extraSelect},
                    so.verified_by_name, so.verified_at
             FROM erp_invoices i
             LEFT JOIN customer c ON i.customer_id = c.customer_id
             LEFT JOIN erp_sales_orders so ON i.source_so_id = so.so_header_id
             {$whereSql}
             ORDER BY i.erp_invoice_id DESC LIMIT 250",
            $types,
            $params
        );
        foreach ($rows as &$r) {
            $invId = (int)$r['invoice_id'];
            $r['view_url'] = '/table_settings/erp_so_pdf.php?type=inv&id=' . $invId;
            $r['download_url'] = '/table_settings/erp_so_pdf.php?type=inv&id=' . $invId . '&download=1';
        }
        unset($r);

        return ['buckets' => $buckets, 'rows' => $rows];
    }

    public static function getInvoiceDetail(mysqli $conn, int $id, bool $verifiedOnly = false): ?array
    {
        if (!Connection::tableExists($conn, 'erp_invoices')) {
            return null;
        }
        $hasIsVerified = Connection::columnExists($conn, 'erp_invoices', 'is_verified');
        $hasTerms = Connection::columnExists($conn, 'erp_invoices', 'payment_terms');
        $hasDocNote = Connection::columnExists($conn, 'erp_invoices', 'document_note');
        $hasDiscRate = Connection::columnExists($conn, 'erp_invoices', 'discount_rate');
        $hasCustBilling = Connection::columnExists($conn, 'customer', 'billing_address');
        $hasCustShipping = Connection::columnExists($conn, 'customer', 'shipping_address');
        $hasCustAddr = Connection::columnExists($conn, 'customer', 'address');

        $custFallbackAddr = $hasCustAddr ? 'COALESCE(c.address, "")' : "''";
        $billingCol = $hasCustBilling ? 'c.billing_address' : "{$custFallbackAddr} AS billing_address";
        $shippingCol = $hasCustShipping ? 'c.shipping_address' : "{$custFallbackAddr} AS shipping_address";

        $extraSelect = implode(', ', [
            $hasIsVerified ? 'i.is_verified' : '1 AS is_verified',
            $hasTerms ? 'i.payment_terms' : "'Due on receipt' AS payment_terms",
            $hasDocNote ? 'i.document_note' : "'' AS document_note",
            $hasDiscRate ? 'i.discount_rate' : '0 AS discount_rate',
        ]);

        $inv = Connection::fetchOne(
            $conn,
            "SELECT i.erp_invoice_id AS invoice_id, i.erp_invoice_id, i.invoice_no, i.customer_id,
                    COALESCE(c.customer_name, 'Unknown') AS customer_name, {$billingCol}, {$shippingCol},
                    i.source_so_id, i.source_so_code, i.invoice_date, i.due_date,
                    i.subtotal, i.discount_amount, i.total_amount, i.status, {$extraSelect},
                    so.verified_by_name, so.verified_at
             FROM erp_invoices i
             LEFT JOIN customer c ON i.customer_id = c.customer_id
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
        $inv['items'] = $items;
        return $inv;
    }

    public static function saveInvoice(mysqli $conn, array $input): array
    {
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
        $dueDate = preg_match('/^\d{4}-\d{2}-\d{2}$/', (string)($input['due_date'] ?? '')) ? (string)$input['due_date'] : null;
        $terms = trim((string)($input['payment_terms'] ?? 'Due on receipt')) ?: 'Due on receipt';
        $allowedStatuses = ['Draft', 'Unpaid', 'Paid', 'Cancelled'];
        $status = in_array((string)($input['status'] ?? 'Unpaid'), $allowedStatuses, true) ? (string)$input['status'] : 'Unpaid';
        $docNote = trim((string)($input['document_note'] ?? ''));
        $isVerified = ($status === 'Draft') ? 0 : (isset($input['is_verified']) ? ((int)$input['is_verified'] ? 1 : 0) : 1);
        $userId = (int)($_SESSION['user_id'] ?? 0);
        $actorName = (string)($_SESSION['full_name'] ?? $_SESSION['username'] ?? 'User');

        $hasInvExt = Connection::columnExists($conn, 'erp_invoices', 'is_verified');
        $hasInvItems = Connection::tableExists($conn, 'erp_invoice_items');
        $invNo = '';

        $conn->begin_transaction();
        try {
            if ($id <= 0) {
                $nextRow = Connection::fetchOne($conn, 'SELECT COALESCE(MAX(erp_invoice_id), 0) + 1001 AS n FROM erp_invoices');
                $invNo = 'CINV-' . (int)($nextRow['n'] ?? random_int(1000, 9999));
                if ($hasInvExt) {
                    $verifiedAt = $isVerified ? date('Y-m-d H:i:s') : null;
                    $verifiedBy = $isVerified ? $userId : null;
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
                $existing = Connection::fetchOne($conn, 'SELECT invoice_no, is_verified FROM erp_invoices WHERE erp_invoice_id = ? LIMIT 1', 'i', [$id]);
                if (!$existing) {
                    throw new \RuntimeException('Invoice not found.', 404);
                }
                $invNo = (string)$existing['invoice_no'];
                if ($hasInvExt) {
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

        AuditLogService::writeActivity($conn, "{$actorName} saved Invoice {$invNo} ({$status}, Total: $" . number_format($calc['total'], 2) . ').', 'Invoice');
        return self::getInvoiceDetail($conn, $id, false) ?: [];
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
        if (!Connection::tableExists($conn, 'erp_receiving_notes')) {
            throw new \RuntimeException('ERP schema is not initialized.');
        }
        $po = Connection::fetchOne($conn, 'SELECT * FROM erp_purchase_orders WHERE po_id = ? LIMIT 1', 'i', [$poId]);
        if (!$po) {
            throw new \RuntimeException('Purchase order not found.');
        }
        if (trim($supInv) === '') {
            throw new \InvalidArgumentException('Supplier Invoice / Ref # is required.');
        }

        $rDate = preg_match('/^\d{4}-\d{2}-\d{2}$/', $receiveDate) ? $receiveDate : date('Y-m-d');
        $userId = (int)($_SESSION['user_id'] ?? 0);

        $conn->begin_transaction();
        try {
            $nextRow = Connection::fetchOne($conn, 'SELECT COALESCE(MAX(rn_id), 0) + 1001 AS n FROM erp_receiving_notes');
            $rnCode = 'RN-' . (int)($nextRow['n'] ?? random_int(1000, 9999));

            $rnId = Connection::insert(
                $conn,
                "INSERT INTO erp_receiving_notes (rn_code, po_id, vendor_id, supplier_invoice_no, receive_date, total_amount, status, notes, created_by)
                 VALUES (?, ?, ?, ?, ?, ?, 'To Bill', ?, ?)",
                'siissdsi',
                [$rnCode, $poId, $po['vendor_id'], $supInv, $rDate, $po['total_amount'], $notes, $userId]
            );

            Connection::execute(
                $conn,
                "UPDATE erp_purchase_orders SET status = 'Received', supplier_invoice_no = ? WHERE po_id = ?",
                'si',
                [$supInv, $poId]
            );
            Connection::execute($conn, 'UPDATE erp_purchase_order_items SET outstanding_qty = 0 WHERE po_id = ?', 'i', [$poId]);
            $conn->commit();
            return ['rn_id' => $rnId, 'rn_code' => $rnCode];
        } catch (\Throwable $e) {
            $conn->rollback();
            throw $e;
        }
    }

    public static function listReceivingNotes(mysqli $conn, string $q = '', string $status = 'All'): array
    {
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

    public static function generateDocumentPdf(mysqli $conn, string $type, int $id, bool $verifiedOnly = false): array
    {
        $cleanType = strtolower(trim($type));

        if ($cleanType === 'quote') {
            $doc = self::getQuoteDetail($conn, $id);
            if (!$doc) {
                throw new \RuntimeException('Quote not found.', 404);
            }
            $billing = trim((string)($doc['billing_address'] ?? ''));
            $shipping = trim((string)($doc['shipping_address'] ?? ''));
            $pdfDoc = array_merge([
                'title'      => 'QUOTE',
                'docNumber'  => (string)$doc['quote_code'],
                'date'       => self::pdfSafeDate($doc['quote_date'] ?? ''),
                'terms'      => (string)($doc['payment_terms'] ?? ''),
                'totalDue'   => (float)$doc['total_amount'],
                'blocks'     => [
                    ['label' => 'Billing address', 'name' => (string)($doc['customer_name'] ?? ''), 'recipient' => (string)($doc['recipient_contact'] ?? ''), 'address' => $billing !== '' ? $billing : $shipping],
                    ['label' => 'Shipping address', 'name' => (string)($doc['customer_name'] ?? ''), 'address' => $shipping],
                ],
                'refLabel'   => 'Expiry Date',
                'refValue'   => self::pdfSafeDate($doc['expiry_date'] ?? ''),
                'items'      => self::docItemsForPdf($doc['items'] ?? []),
                'note'       => (string)($doc['document_note'] ?? ''),
            ], self::docMoneyBlock((float)$doc['subtotal'], (float)($doc['discount_rate'] ?? 0), (float)$doc['discount_amount'], (float)$doc['total_amount']));
            $pdf = PdfGeneratorService::buildDocumentPdf($pdfDoc);
            return ['filename' => $doc['quote_code'] . '.pdf', 'binary' => $pdf];
        }

        if ($cleanType === 'so') {
            $doc = self::getSalesOrderDetail($conn, $id);
            if (!$doc) {
                throw new \RuntimeException('Sales Order not found.', 404);
            }
            $billing = trim((string)($doc['billing_address'] ?? ''));
            $shipping = trim((string)($doc['shipping_address'] ?? ''));
            $pdfDoc = array_merge([
                'title'      => 'SALES ORDER',
                'docNumber'  => (string)$doc['so_code'],
                'date'       => self::pdfSafeDate($doc['order_date'] ?? ''),
                'terms'      => (string)($doc['payment_terms'] ?? ''),
                'totalDue'   => (float)$doc['total_amount'],
                'blocks'     => [
                    ['label' => 'Billing address', 'name' => (string)($doc['customer_name'] ?? ''), 'recipient' => (string)($doc['recipient_contact'] ?? ''), 'address' => $billing !== '' ? $billing : $shipping],
                    ['label' => 'Shipping address', 'name' => (string)($doc['customer_name'] ?? ''), 'address' => $shipping],
                ],
                'refLabel'   => 'PO Number',
                'refValue'   => (string)($doc['po_number'] ?? ''),
                'items'      => self::docItemsForPdf($doc['items'] ?? []),
                'note'       => (string)($doc['document_note'] ?? ''),
            ], self::docMoneyBlock((float)$doc['subtotal'], (float)($doc['discount_rate'] ?? 0), (float)$doc['discount_amount'], (float)$doc['total_amount']));
            $pdf = PdfGeneratorService::buildDocumentPdf($pdfDoc);
            return ['filename' => $doc['so_code'] . '.pdf', 'binary' => $pdf];
        }

        if ($cleanType === 'po') {
            $doc = self::getPurchaseOrderDetail($conn, $id);
            if (!$doc) {
                throw new \RuntimeException('Purchase Order not found.', 404);
            }
            $pdfDoc = array_merge([
                'title'      => 'PURCHASE ORDER',
                'docNumber'  => (string)$doc['po_code'],
                'date'       => self::pdfSafeDate($doc['po_date'] ?? ''),
                'terms'      => (string)($doc['payment_terms'] ?? ''),
                'totalDue'   => (float)$doc['total_amount'],
                'blocks'     => [
                    ['label' => 'Vendor', 'name' => (string)($doc['vendor_name'] ?? ''), 'recipient' => (string)($doc['recipient_contact'] ?? ''), 'address' => (string)($doc['vendor_address'] ?? '')],
                ],
                'refLabel'   => 'Ref #',
                'refValue'   => (string)($doc['ref_number'] ?? ''),
                'items'      => self::docItemsForPdf($doc['items'] ?? []),
                'note'       => (string)($doc['document_note'] ?? ''),
            ], self::docMoneyBlock((float)$doc['subtotal'], (float)($doc['discount_rate'] ?? 0), (float)$doc['discount_amount'], (float)$doc['total_amount']));
            $pdf = PdfGeneratorService::buildDocumentPdf($pdfDoc);
            return ['filename' => $doc['po_code'] . '.pdf', 'binary' => $pdf];
        }

        if ($cleanType === 'inv') {
            $inv = self::getInvoiceDetail($conn, $id, $verifiedOnly);
            if (!$inv) {
                throw new \RuntimeException('Invoice not found.', 404);
            }
            $billing = trim((string)($inv['billing_address'] ?? ''));
            $shipping = trim((string)($inv['shipping_address'] ?? ''));
            $dueDate = self::pdfSafeDate($inv['due_date'] ?? '');
            $srcSo = trim((string)($inv['source_so_code'] ?? ''));
            $pdfDoc = array_merge([
                'title'      => 'INVOICE',
                'docNumber'  => (string)$inv['invoice_no'],
                'date'       => self::pdfSafeDate($inv['invoice_date'] ?? ''),
                'terms'      => (string)($inv['payment_terms'] ?? ''),
                'totalDue'   => (float)$inv['total_amount'],
                'blocks'     => [
                    ['label' => 'Billing address', 'name' => (string)$inv['customer_name'], 'address' => $billing !== '' ? $billing : $shipping],
                    ['label' => 'Shipping address', 'name' => (string)$inv['customer_name'], 'address' => $shipping],
                ],
                'refLabel'   => 'Due Date',
                'refValue'   => $dueDate . ($srcSo !== '' ? '  |  Source SO: ' . $srcSo : ''),
                'items'      => self::docItemsForPdf($inv['items'] ?? []),
                'note'       => (string)($inv['document_note'] ?? ''),
            ], self::docMoneyBlock((float)$inv['subtotal'], (float)($inv['discount_rate'] ?? 0), (float)$inv['discount_amount'], (float)$inv['total_amount']));
            $pdf = PdfGeneratorService::buildDocumentPdf($pdfDoc);
            return ['filename' => $inv['invoice_no'] . '.pdf', 'binary' => $pdf];
        }

        throw new \InvalidArgumentException('Unsupported document type.');
    }

    private static function insertDocumentItems(mysqli $conn, string $table, string $fkCol, int $parentId, array $items): void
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

    private static function computeTotals(array $items, float $discRate): array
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
}
