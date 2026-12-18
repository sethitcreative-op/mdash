<?php

namespace Mdash\Services;

use Mdash\Access\RoleGuard;
use Mdash\Database\Connection;
use mysqli;

require_once MDASH_BACKEND_ROOT . '/access/TextNormalizer.php';
require_once MDASH_BACKEND_ROOT . '/access/UploadGuard.php';


/**
 * ERP Directory, Hub Summary, Products/Inventory, Maps Settings & Shared Document Helpers
 */
class ErpDirectoryService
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
            ['id' => 'act_view_rn', 'label' => 'Receiving & Vendor Payables', 'category' => 'Purchasing', 'type' => 'view', 'target' => 'payable_report', 'hideForAgent' => true],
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

    public static function notifyUser(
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
}
