<?php

namespace Mdash\Services;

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

    public static function getSummary(mysqli $conn): array
    {
        $schemaReady = self::isSchemaReady($conn);
        $custRow = Connection::fetchOne($conn, 'SELECT COUNT(*) AS cnt FROM customer WHERE (is_deleted = 0 OR is_deleted IS NULL)');

        if (!$schemaReady) {
            return [
                'schema_ready'     => false,
                'customers_count'  => (int)($custRow['cnt'] ?? 0),
                'open_so_count'    => 0,
                'open_po_count'    => 0,
                'pending_rn_count' => 0,
                'unpaid_inv_count' => 0,
            ];
        }

        $openSo = Connection::fetchOne($conn, "SELECT COUNT(*) AS cnt FROM erp_sales_orders WHERE status IN ('Open', 'Confirmed')");
        $openPo = Connection::fetchOne($conn, "SELECT COUNT(*) AS cnt FROM erp_purchase_orders WHERE status IN ('Not Received', 'Partially Received')");
        $pendRn = Connection::fetchOne($conn, "SELECT COUNT(*) AS cnt FROM erp_receiving_notes WHERE status = 'To Bill'");
        $unpaidInv = Connection::fetchOne($conn, "SELECT COUNT(*) AS cnt FROM erp_invoices WHERE status IN ('Unpaid', 'Draft')");

        return [
            'schema_ready'     => true,
            'customers_count'  => (int)($custRow['cnt'] ?? 0),
            'open_so_count'    => (int)($openSo['cnt'] ?? 0),
            'open_po_count'    => (int)($openPo['cnt'] ?? 0),
            'pending_rn_count' => (int)($pendRn['cnt'] ?? 0),
            'unpaid_inv_count' => (int)($unpaidInv['cnt'] ?? 0),
        ];
    }

    public static function listCustomers(mysqli $conn, string $q = ''): array
    {
        $res = CustomerService::listCustomers($conn, $q, 'All', 'All', 1, 200);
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
            $stmt = $conn->prepare(
                'INSERT INTO erp_vendors (vendor_code, vendor_name, contact_person, email, phone, billing_address, payment_terms_label)
                 VALUES (?, ?, ?, ?, ?, ?, ?)'
            );
            $stmt->bind_param('sssssss', $code, $name, $contact, $email, $phone, $address, $terms);
            $stmt->execute();
            $id = (int)$conn->insert_id;
            $stmt->close();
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
        $stmt = $conn->prepare("INSERT INTO products ({$colSql}) VALUES ({$placeholders})");
        $stmt->bind_param($types, ...$vals);
        $stmt->execute();
        $newId = (int)$conn->insert_id;
        $stmt->close();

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

    public static function saveSalesOrder(mysqli $conn, array $input): array
    {
        if (!Connection::tableExists($conn, 'erp_sales_orders')) {
            throw new \RuntimeException('ERP schema is not initialized.');
        }

        $id = (int)($input['so_header_id'] ?? 0);
        $customerId = (int)($input['customer_id'] ?? 0);
        if ($customerId <= 0) {
            throw new \InvalidArgumentException('Please select a Customer / Pharmacy.');
        }
        $items = is_array($input['items'] ?? null) ? $input['items'] : [];
        if (empty($items)) {
            throw new \InvalidArgumentException('At least one line item is required.');
        }

        $calc = self::computeTotals($items, (float)($input['discount_rate'] ?? 0));
        $recipient = trim((string)($input['recipient_contact'] ?? ''));
        $address = trim((string)($input['address'] ?? ''));
        $poNum = trim((string)($input['po_number'] ?? ''));
        $orderDate = preg_match('/^\d{4}-\d{2}-\d{2}$/', (string)($input['order_date'] ?? '')) ? (string)$input['order_date'] : date('Y-m-d');
        $delivDate = preg_match('/^\d{4}-\d{2}-\d{2}$/', (string)($input['delivery_date'] ?? '')) ? (string)$input['delivery_date'] : null;
        $terms = trim((string)($input['payment_terms'] ?? 'Due on receipt')) ?: 'Due on receipt';
        $status = in_array((string)($input['status'] ?? 'Open'), ['Open', 'Confirmed', 'Cancelled'], true) ? (string)$input['status'] : 'Open';
        $discRate = min(100.0, max(0.0, (float)($input['discount_rate'] ?? 0)));
        $docNote = trim((string)($input['document_note'] ?? ''));
        $attachFile = basename(trim((string)($input['attachment_file'] ?? '')));
        $userId = (int)($_SESSION['user_id'] ?? 0);

        $conn->begin_transaction();
        try {
            if ($id <= 0) {
                $nextRow = Connection::fetchOne($conn, 'SELECT COALESCE(MAX(so_header_id), 0) + 1001 AS n FROM erp_sales_orders');
                $soCode = 'CORD-' . (int)($nextRow['n'] ?? random_int(1000, 9999));
                $stmt = $conn->prepare(
                    'INSERT INTO erp_sales_orders
                        (so_code, customer_id, recipient_contact, shipping_address, po_number, order_date, delivery_date, payment_terms, status, discount_rate, subtotal, discount_amount, total_amount, document_note, attachment_file, created_by)
                     VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
                );
                $stmt->bind_param(
                    'sisssssssddddssi',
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
                    $userId
                );
                $stmt->execute();
                $id = (int)$conn->insert_id;
                $stmt->close();
            } else {
                $existing = Connection::fetchOne($conn, 'SELECT status FROM erp_sales_orders WHERE so_header_id = ? LIMIT 1', 'i', [$id]);
                if ($existing && $existing['status'] === 'Converted') {
                    throw new \RuntimeException('Converted sales orders are locked and cannot be edited.');
                }
                Connection::execute(
                    $conn,
                    'UPDATE erp_sales_orders
                     SET customer_id = ?, recipient_contact = ?, shipping_address = ?, po_number = ?, order_date = ?, delivery_date = ?, payment_terms = ?, status = ?, discount_rate = ?, subtotal = ?, discount_amount = ?, total_amount = ?, document_note = ?, attachment_file = ?
                     WHERE so_header_id = ?',
                    'issssssssddddsi',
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

                $stmtItem = $conn->prepare(
                    'INSERT INTO erp_sales_order_items (so_header_id, product_id, sku, description, pack_qty, qty, unit_price, discount_pct, line_total, location)
                     VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
                );
                $stmtItem->bind_param('iissddddds', $id, $prodId, $sku, $desc, $packQty, $qty, $unitPrice, $discPct, $lineTotal, $loc);
                $stmtItem->execute();
                $stmtItem->close();
            }

            $conn->commit();
        } catch (\Throwable $e) {
            $conn->rollback();
            throw $e;
        }

        return self::getSalesOrderDetail($conn, $id) ?: [];
    }

    public static function listConvertibleSalesOrders(mysqli $conn, string $after = '', string $before = '', int $customerId = 0): array
    {
        if (!Connection::tableExists($conn, 'erp_sales_orders')) {
            return [];
        }
        $where = ["so.status IN ('Open', 'Confirmed')"];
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
            "SELECT so.so_header_id, so.so_code, so.order_date, so.total_amount, COALESCE(c.customer_name, 'Unknown') AS customer_name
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
            throw new \InvalidArgumentException('Select at least one Sales Order to convert.');
        }
        $date = preg_match('/^\d{4}-\d{2}-\d{2}$/', $convDate) ? $convDate : date('Y-m-d');
        $userId = (int)($_SESSION['user_id'] ?? 0);
        $createdInvoices = [];

        $conn->begin_transaction();
        try {
            foreach ($ids as $soId) {
                $so = Connection::fetchOne($conn, 'SELECT * FROM erp_sales_orders WHERE so_header_id = ? LIMIT 1', 'i', [$soId]);
                if (!$so || $so['status'] === 'Converted') {
                    continue;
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

                $stmtInv = $conn->prepare(
                    "INSERT INTO erp_invoices (invoice_no, customer_id, source_so_id, source_so_code, invoice_date, due_date, subtotal, discount_amount, total_amount, status, created_by)
                     VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, 'Unpaid', ?)"
                );
                $stmtInv->bind_param(
                    'siisssdddi',
                    $invNo,
                    $so['customer_id'],
                    $soId,
                    $so['so_code'],
                    $date,
                    $dueDate,
                    $so['subtotal'],
                    $so['discount_amount'],
                    $so['total_amount'],
                    $userId
                );
                $stmtInv->execute();
                $invId = (int)$conn->insert_id;
                $stmtInv->close();

                Connection::execute(
                    $conn,
                    "UPDATE erp_sales_orders SET status = 'Converted', converted_invoice_id = ?, converted_invoice_no = ? WHERE so_header_id = ?",
                    'isi',
                    [$invId, $invNo, $soId]
                );
                $createdInvoices[] = $invNo;
            }
            $conn->commit();
        } catch (\Throwable $e) {
            $conn->rollback();
            throw $e;
        }

        return $createdInvoices;
    }

    public static function listInvoices(mysqli $conn, string $bucket = 'all', string $q = ''): array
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

        foreach (Connection::fetchAll($conn, 'SELECT LOWER(status) AS st, COUNT(*) AS cnt, COALESCE(SUM(total_amount), 0) AS tot FROM erp_invoices GROUP BY LOWER(status)') as $b) {
            $st = (string)$b['st'];
            $buckets['all']['count'] += (int)$b['cnt'];
            $buckets['all']['total'] += (float)$b['tot'];
            if (isset($buckets[$st])) {
                $buckets[$st]['count'] = (int)$b['cnt'];
                $buckets[$st]['total'] = (float)$b['tot'];
            }
        }

        $where = ['1=1'];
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

        $whereSql = 'WHERE ' . implode(' AND ', $where);
        $rows = Connection::fetchAll(
            $conn,
            "SELECT i.erp_invoice_id AS invoice_id, i.invoice_no, i.customer_id,
                    COALESCE(c.customer_name, 'Unknown') AS customer_name,
                    i.source_so_id, i.source_so_code, i.invoice_date, i.due_date, i.total_amount, i.status
             FROM erp_invoices i
             LEFT JOIN customer c ON i.customer_id = c.customer_id
             {$whereSql}
             ORDER BY i.erp_invoice_id DESC LIMIT 250",
            $types,
            $params
        );
        foreach ($rows as &$r) {
            $r['download_url'] = '/table_settings/erp_so_pdf.php?type=inv&id=' . (int)$r['invoice_id'];
        }
        unset($r);

        return ['buckets' => $buckets, 'rows' => $rows];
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
                $stmt = $conn->prepare(
                    "INSERT INTO erp_purchase_orders
                        (po_code, vendor_id, vendor_address, recipient_contact, ref_number, po_date, payment_terms, status, discount_rate, subtotal, discount_amount, total_amount, document_note, attachment_file, created_by)
                     VALUES (?, ?, ?, ?, ?, ?, ?, 'Not Received', ?, ?, ?, ?, ?, ?, ?)"
                );
                $stmt->bind_param(
                    'sisssssddddssi',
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
                    $userId
                );
                $stmt->execute();
                $id = (int)$conn->insert_id;
                $stmt->close();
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

                $stmtItem = $conn->prepare(
                    'INSERT INTO erp_purchase_order_items (po_id, product_id, sku, description, pack_qty, qty, outstanding_qty, unit_price, discount_pct, line_total)
                     VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
                );
                $stmtItem->bind_param('iissdddddd', $id, $prodId, $sku, $desc, $packQty, $qty, $outQty, $unitPrice, $discPct, $lineTotal);
                $stmtItem->execute();
                $stmtItem->close();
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

            $stmt = $conn->prepare(
                "INSERT INTO erp_receiving_notes (rn_code, po_id, vendor_id, supplier_invoice_no, receive_date, total_amount, status, notes, created_by)
                 VALUES (?, ?, ?, ?, ?, ?, 'To Bill', ?, ?)"
            );
            $stmt->bind_param('siissdsi', $rnCode, $poId, $po['vendor_id'], $supInv, $rDate, $po['total_amount'], $notes, $userId);
            $stmt->execute();
            $rnId = (int)$conn->insert_id;
            $stmt->close();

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

    public static function commandSearch(mysqli $conn, string $q = ''): array
    {
        $allActions = [
            ['id' => 'act_new_so', 'label' => 'New Sales Order', 'category' => 'Sales', 'type' => 'view', 'target' => 'new_sales_order'],
            ['id' => 'act_new_po', 'label' => 'New Purchase Order', 'category' => 'Purchasing', 'type' => 'view', 'target' => 'new_purchase_order'],
            ['id' => 'act_new_cust', 'label' => 'New Customer', 'category' => 'Customers', 'type' => 'modal', 'target' => 'new_customer_modal'],
            ['id' => 'act_new_vnd', 'label' => 'New Vendor', 'category' => 'Purchasing', 'type' => 'modal', 'target' => 'new_vendor_modal'],
            ['id' => 'act_new_prod', 'label' => 'New Product', 'category' => 'Inventory', 'type' => 'modal', 'target' => 'new_product_modal'],
            ['id' => 'act_convert_so', 'label' => 'Convert Sales Orders to Invoices', 'category' => 'Accounting', 'type' => 'modal', 'target' => 'convert_so_modal'],
            ['id' => 'act_view_inv', 'label' => 'View Invoices Hub', 'category' => 'Accounting', 'type' => 'view', 'target' => 'invoices'],
            ['id' => 'act_view_rn', 'label' => 'View Receiving Notes', 'category' => 'Inventory', 'type' => 'view', 'target' => 'receiving_notes'],
            ['id' => 'act_trackers', 'label' => 'Open Trackers & Order Logs', 'category' => 'Reports', 'type' => 'link', 'target' => 'trackers'],
            ['id' => 'act_aging', 'label' => 'Open Aging Report', 'category' => 'Reports', 'type' => 'link', 'target' => 'aging'],
            ['id' => 'act_credit', 'label' => 'Open Credit Memos', 'category' => 'Reports', 'type' => 'link', 'target' => 'credit'],
            ['id' => 'act_users', 'label' => 'Manage Staff Users', 'category' => 'Admin', 'type' => 'link', 'target' => 'users'],
        ];

        $qTrim = trim($q);
        $actions = array_values(array_filter($allActions, static function (array $a) use ($qTrim): bool {
            if ($qTrim === '') {
                return true;
            }
            return stripos($a['label'], $qTrim) !== false || stripos($a['category'], $qTrim) !== false;
        }));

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

            if (Connection::tableExists($conn, 'erp_purchase_orders')) {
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

    public static function generateDocumentPdf(mysqli $conn, string $type, int $id): array
    {
        $cleanType = strtolower(trim($type));
        if ($cleanType === 'so') {
            $doc = self::getSalesOrderDetail($conn, $id);
            if (!$doc) {
                throw new \RuntimeException('Sales Order not found.');
            }
            $meta = [
                'Customer: ' . ($doc['customer_name'] ?? ''),
                'Order Date: ' . ($doc['order_date'] ?? ''),
                'Status: ' . ($doc['status'] ?? ''),
                'PO #: ' . ($doc['po_number'] ?: '--'),
                'Payment Terms: ' . ($doc['payment_terms'] ?? ''),
                'Address: ' . ($doc['shipping_address'] ?? ''),
            ];
            $rows = [];
            foreach ($doc['items'] ?? [] as $it) {
                $rows[] = [
                    mb_substr((string)$it['description'], 0, 36),
                    (string)$it['qty'],
                    '$' . number_format((float)$it['unit_price'], 2),
                    '$' . number_format((float)$it['line_total'], 2),
                ];
            }
            $totals = [
                'Subtotal: $' . number_format((float)$doc['subtotal'], 2),
                'Discount: -$' . number_format((float)$doc['discount_amount'], 2),
                'Total: $' . number_format((float)$doc['total_amount'], 2),
            ];
            $pdf = PdfGeneratorService::buildSimpleDocumentPdf('SALES ORDER - ' . $doc['so_code'], $meta, ['Description', 'Qty', 'Price', 'Total'], $rows, $totals);
            return ['filename' => $doc['so_code'] . '.pdf', 'binary' => $pdf];
        }

        if ($cleanType === 'po') {
            $doc = self::getPurchaseOrderDetail($conn, $id);
            if (!$doc) {
                throw new \RuntimeException('Purchase Order not found.');
            }
            $meta = [
                'Vendor: ' . ($doc['vendor_name'] ?? ''),
                'PO Date: ' . ($doc['po_date'] ?? ''),
                'Status: ' . ($doc['status'] ?? ''),
                'Ref #: ' . ($doc['ref_number'] ?: '--'),
                'Payment Terms: ' . ($doc['payment_terms'] ?? ''),
                'Address: ' . ($doc['vendor_address'] ?? ''),
            ];
            $rows = [];
            foreach ($doc['items'] ?? [] as $it) {
                $rows[] = [
                    mb_substr((string)$it['description'], 0, 36),
                    (string)$it['qty'],
                    '$' . number_format((float)$it['unit_price'], 2),
                    '$' . number_format((float)$it['line_total'], 2),
                ];
            }
            $totals = [
                'Subtotal: $' . number_format((float)$doc['subtotal'], 2),
                'Discount: -$' . number_format((float)$doc['discount_amount'], 2),
                'Total: $' . number_format((float)$doc['total_amount'], 2),
            ];
            $pdf = PdfGeneratorService::buildSimpleDocumentPdf('PURCHASE ORDER - ' . $doc['po_code'], $meta, ['Description', 'Qty', 'Price', 'Total'], $rows, $totals);
            return ['filename' => $doc['po_code'] . '.pdf', 'binary' => $pdf];
        }

        if ($cleanType === 'inv') {
            $inv = Connection::fetchOne(
                $conn,
                "SELECT i.*, COALESCE(c.customer_name, 'Unknown') AS customer_name, c.billing_address
                 FROM erp_invoices i
                 LEFT JOIN customer c ON i.customer_id = c.customer_id
                 WHERE i.erp_invoice_id = ? LIMIT 1",
                'i',
                [$id]
            );
            if (!$inv) {
                throw new \RuntimeException('Invoice not found.');
            }
            $meta = [
                'Customer: ' . $inv['customer_name'],
                'Invoice Date: ' . $inv['invoice_date'],
                'Due Date: ' . ($inv['due_date'] ?: '--'),
                'Source SO: ' . ($inv['source_so_code'] ?: 'Direct'),
                'Status: ' . $inv['status'],
                'Billing Address: ' . ($inv['billing_address'] ?: '--'),
            ];
            $rows = [];
            if (!empty($inv['source_so_id'])) {
                foreach (Connection::fetchAll($conn, 'SELECT * FROM erp_sales_order_items WHERE so_header_id = ?', 'i', [(int)$inv['source_so_id']]) as $it) {
                    $rows[] = [
                        mb_substr((string)$it['description'], 0, 36),
                        (string)$it['qty'],
                        '$' . number_format((float)$it['unit_price'], 2),
                        '$' . number_format((float)$it['line_total'], 2),
                    ];
                }
            }
            $totals = [
                'Subtotal: $' . number_format((float)$inv['subtotal'], 2),
                'Discount: -$' . number_format((float)$inv['discount_amount'], 2),
                'Total Due: $' . number_format((float)$inv['total_amount'], 2),
            ];
            $pdf = PdfGeneratorService::buildSimpleDocumentPdf('INVOICE - ' . $inv['invoice_no'], $meta, ['Description', 'Qty', 'Price', 'Total'], $rows, $totals);
            return ['filename' => $inv['invoice_no'] . '.pdf', 'binary' => $pdf];
        }

        throw new \InvalidArgumentException('Unsupported document type.');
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
}
