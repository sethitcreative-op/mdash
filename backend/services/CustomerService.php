<?php

namespace Mdash\Services;

use Mdash\Database\Connection;
use mysqli;

require_once MDASH_BACKEND_ROOT . '/access/TextNormalizer.php';

/**
 * Pure-PHP Customer Directory, 360 Profile, Notes & Archive Service
 */
class CustomerService
{
    public static function listCustomers(mysqli $conn, string $q = '', string $status = 'All', string $rep = 'All', int $page = 1, int $limit = 25, string $stage = 'All'): array
    {
        $page = max(1, $page);
        $limit = max(1, min(200, $limit));
        $offset = ($page - 1) * $limit;

        $hasDba = Connection::columnExists($conn, 'customer', 'dba');
        $hasTermsLabel = Connection::columnExists($conn, 'customer', 'payment_terms_label');
        $hasStage = Connection::columnExists($conn, 'customer', 'customer_stage');

        $where = ['(c.is_deleted = 0 OR c.is_deleted IS NULL)'];
        $types = '';
        $params = [];

        $search = trim($q);
        if ($search !== '') {
            $like = '%' . $search . '%';
            $dbaCond = $hasDba ? ' OR c.dba LIKE ?' : '';
            $where[] = "(c.customer_name LIKE ? OR c.customer_no LIKE ? OR c.customer_phone LIKE ? OR c.customer_email LIKE ? OR c.customer_contact LIKE ?{$dbaCond})";
            array_push($params, $like, $like, $like, $like, $like);
            $types .= 'sssss';
            if ($hasDba) {
                $params[] = $like;
                $types .= 's';
            }
        }

        $statusNorm = strtoupper(trim($status));
        if ($statusNorm !== '' && $statusNorm !== 'ALL') {
            $where[] = 'UPPER(COALESCE(c.pharmacy_status, "")) = ?';
            $params[] = $statusNorm;
            $types .= 's';
        }

        $repTrim = trim($rep);
        if ($repTrim !== '' && strcasecmp($repTrim, 'All') !== 0) {
            $where[] = 'TRIM(COALESCE(c.sales_rep, "")) = ?';
            $params[] = $repTrim;
            $types .= 's';
        }

        $stageNorm = strtoupper(trim($stage));
        if ($hasStage && $stageNorm !== '' && $stageNorm !== 'ALL') {
            $where[] = "UPPER(COALESCE(NULLIF(TRIM(c.customer_stage), ''), 'CUSTOMER')) = ?";
            $params[] = $stageNorm;
            $types .= 's';
        }

        $whereSql = 'WHERE ' . implode(' AND ', $where);
        $countRow = Connection::fetchOne($conn, "SELECT COUNT(*) AS total FROM customer c {$whereSql}", $types, $params);
        $total = (int)($countRow['total'] ?? 0);

        $dbaSelect = $hasDba ? 'c.dba' : "'' AS dba";
        $termsSelect = $hasTermsLabel ? 'c.payment_terms_label' : "'NET 30' AS payment_terms_label";
        $stageSelect = $hasStage ? "UPPER(COALESCE(NULLIF(TRIM(c.customer_stage), ''), 'CUSTOMER')) AS customer_stage" : "'CUSTOMER' AS customer_stage";

        $rows = Connection::fetchAll(
            $conn,
            "SELECT
                c.customer_id, c.customer_no, c.customer_name, {$dbaSelect},
                c.sales_rep, c.direct_number, c.customer_phone, c.customer_email,
                c.customer_fax, c.shipping_address, c.billing_address,
                c.acct_payable, c.customer_contact, c.pharmacy_status, {$termsSelect}, {$stageSelect}
             FROM customer c
             {$whereSql}
             ORDER BY c.customer_name ASC
             LIMIT ?, ?",
            $types . 'ii',
            array_merge($params, [$offset, $limit])
        );

        foreach ($rows as &$r) {
            $no = trim((string)($r['customer_no'] ?? ''));
            $r['display_label'] = $no !== '' ? "{$r['customer_name']} ({$no})" : (string)$r['customer_name'];
        }
        unset($r);

        $repRows = Connection::fetchAll(
            $conn,
            "SELECT DISTINCT TRIM(sales_rep) AS rep_name
             FROM customer
             WHERE (is_deleted = 0 OR is_deleted IS NULL)
               AND sales_rep IS NOT NULL AND TRIM(sales_rep) != ''
             ORDER BY rep_name ASC"
        );
        $reps = array_values(array_map(static fn($r) => (string)$r['rep_name'], $repRows));

        return [
            'rows'  => $rows,
            'total' => $total,
            'reps'  => $reps,
        ];
    }

    public static function getCustomerDetail(mysqli $conn, int $customerId): ?array
    {
        if ($customerId <= 0) {
            return null;
        }

        $customer = Connection::fetchOne(
            $conn,
            'SELECT * FROM customer WHERE customer_id = ? AND (is_deleted = 0 OR is_deleted IS NULL) LIMIT 1',
            'i',
            [$customerId]
        );
        if (!$customer) {
            return null;
        }

        $contacts = [];
        if (Connection::tableExists($conn, 'erp_customer_contacts')) {
            $contacts = Connection::fetchAll(
                $conn,
                'SELECT * FROM erp_customer_contacts WHERE customer_id = ? ORDER BY is_primary DESC, contact_id ASC',
                'i',
                [$customerId]
            );
        }

        $notes = [];
        if (Connection::tableExists($conn, 'customer_notes')) {
            $notes = Connection::fetchAll(
                $conn,
                "SELECT cn.notes_id, cn.customer_id, cn.user_id, cn.notes, cn.date,
                        COALESCE(u.emp_name, 'Staff') AS user_name
                 FROM customer_notes cn
                 LEFT JOIN user u ON cn.user_id = u.emp_id
                 WHERE cn.customer_id = ?
                 ORDER BY cn.date DESC",
                'i',
                [$customerId]
            );
        }

        $expExpr = PaymentService::paymentExpSelectExpr($conn);
        $payments = Connection::fetchAll(
            $conn,
            "SELECT pay_id, customer_id, customer_mop, payment_terms, customer_cc_last4,
                    card_name, {$expExpr}, bank_name, routing_number, name_on_bank,
                    cc_billing_address, bank_billing_address, customer_status, payment_date
             FROM payment
             WHERE customer_id = ?
             ORDER BY pay_id DESC",
            'i',
            [$customerId]
        );

        $salesOrders = [];
        if (Connection::tableExists($conn, 'sales_order')) {
            $salesOrders = Connection::fetchAll(
                $conn,
                'SELECT sales_order, order_no, sales_date, total_amount, payment_status, delivery_status, assigned_to, order_file
                 FROM sales_order
                 WHERE customerID = ? AND (is_deleted = 0 OR is_deleted IS NULL)
                 ORDER BY sales_date DESC LIMIT 100',
                'i',
                [$customerId]
            );
        }

        $invoices = [];
        if (Connection::tableExists($conn, 'invoice')) {
            $invRows = Connection::fetchAll(
                $conn,
                'SELECT invoice_id, invoice_no, status, assigned_to, Notes, invoice_file, date_uploaded
                 FROM invoice
                 WHERE customerID = ? AND (is_deleted = 0 OR is_deleted IS NULL)
                 ORDER BY date_uploaded DESC LIMIT 100',
                'i',
                [$customerId]
            );
            foreach ($invRows as $ir) {
                $ir['download_url'] = '/table_settings/download_invoice.php?file=' . rawurlencode(basename((string)$ir['invoice_file'])) . '&inline=1';
                $invoices[] = $ir;
            }
        }

        $transactions = [];
        if (Connection::tableExists($conn, 'transaction')) {
            $transactions = Connection::fetchAll(
                $conn,
                'SELECT trans_id, trans_date, trans_no, trans_invoice, trans_sales, trans_status, card_used, trans_cc
                 FROM `transaction`
                 WHERE customer_id = ?
                 ORDER BY trans_date DESC LIMIT 100',
                'i',
                [$customerId]
            );
        }

        return [
            'customer'     => $customer,
            'contacts'     => $contacts,
            'notes'        => $notes,
            'payments'     => $payments,
            'sales_orders' => $salesOrders,
            'invoices'     => $invoices,
            'transactions' => $transactions,
        ];
    }

    public static function addNote(mysqli $conn, int $customerId, string $noteText): int
    {
        if ($customerId <= 0) {
            throw new \InvalidArgumentException('Invalid customer ID.');
        }
        $clean = normalize_note($noteText);
        if ($clean === '') {
            throw new \InvalidArgumentException('Note text cannot be empty.');
        }

        $userId = (int)($_SESSION['user_id'] ?? 0);
        $stmt = $conn->prepare('INSERT INTO customer_notes (customer_id, user_id, notes, date) VALUES (?, ?, ?, NOW())');
        if (!$stmt) {
            throw new \RuntimeException('Failed to prepare customer note insert.');
        }
        $stmt->bind_param('iis', $customerId, $userId, $clean);
        $stmt->execute();
        $newId = (int)$conn->insert_id;
        $stmt->close();

        $actor = (string)($_SESSION['full_name'] ?? $_SESSION['username'] ?? 'User');
        AuditLogService::writeActivity($conn, "{$actor} added a customer note for customer ID {$customerId}.", 'Customer');
        return $newId;
    }

    public static function archiveCustomer(mysqli $conn, int $customerId, string $reason = ''): bool
    {
        if ($customerId <= 0) {
            throw new \InvalidArgumentException('Invalid customer ID.');
        }
        $cust = Connection::fetchOne(
            $conn,
            'SELECT customer_id, customer_name FROM customer WHERE customer_id = ? AND (is_deleted = 0 OR is_deleted IS NULL) LIMIT 1',
            'i',
            [$customerId]
        );
        if (!$cust) {
            throw new \RuntimeException('Customer not found or already archived.');
        }

        Connection::execute($conn, 'UPDATE customer SET is_deleted = 1 WHERE customer_id = ?', 'i', [$customerId]);
        $actor = (string)($_SESSION['full_name'] ?? $_SESSION['username'] ?? 'User');
        $why = trim($reason) !== '' ? (' Reason: ' . trim($reason)) : '';
        AuditLogService::writeActivity($conn, "{$actor} archived customer {$cust['customer_name']} (ID {$customerId}).{$why}", 'Customer');
        return true;
    }

    public static function saveCustomer(mysqli $conn, array $input): array
    {
        $customerId = (int)($input['customer_id'] ?? 0);
        $name = normalize_upper($input['customer_name'] ?? '');
        if ($name === '') {
            throw new \InvalidArgumentException('Customer / Company Name is required.');
        }

        $email = normalize_email($input['email'] ?? $input['customer_email'] ?? '');
        $phone = trim((string)($input['phone'] ?? $input['customer_phone'] ?? ''));
        $billAddr = normalize_upper($input['billing_address'] ?? '');
        $sameDeliv = !isset($input['same_delivery_address']) || (int)$input['same_delivery_address'] === 1;
        $shipAddr = $sameDeliv ? $billAddr : normalize_upper($input['shipping_address'] ?? '');
        $termsLabel = normalize_upper($input['payment_terms_label'] ?? 'NET 30');

        $contacts = is_array($input['contacts'] ?? null) ? $input['contacts'] : [];
        $primaryContact = '';
        foreach ($contacts as $c) {
            if (!empty($c['contact_name'])) {
                if ((int)($c['is_primary'] ?? 0) === 1 || $primaryContact === '') {
                    $primaryContact = normalize_upper((string)$c['contact_name']);
                }
            }
        }
        if ($primaryContact === '' && !empty($input['customer_contact'])) {
            $primaryContact = normalize_upper((string)$input['customer_contact']);
        }

        if ($customerId <= 0) {
            // Auto-generate CUS-xxxx customer number if empty
            $cusNo = normalize_upper($input['customer_no'] ?? '');
            if ($cusNo === '') {
                $maxRow = Connection::fetchOne($conn, 'SELECT COALESCE(MAX(customer_id), 0) + 1001 AS next_num FROM customer');
                $cusNo = 'CUS-' . (int)($maxRow['next_num'] ?? random_int(1000, 9999));
            }

            $customerId = Connection::insert(
                $conn,
                "INSERT INTO customer (customer_no, customer_name, customer_phone, customer_email, shipping_address, billing_address, customer_contact, pharmacy_status)
                 VALUES (?, ?, ?, ?, ?, ?, ?, 'ACTIVE')",
                'sssssss',
                [$cusNo, $name, $phone, $email, $shipAddr, $billAddr, $primaryContact]
            );
        } else {
            Connection::execute(
                $conn,
                'UPDATE customer SET customer_name = ?, customer_phone = ?, customer_email = ?, shipping_address = ?, billing_address = ?, customer_contact = ? WHERE customer_id = ?',
                'ssssssi',
                [$name, $phone, $email, $shipAddr, $billAddr, $primaryContact, $customerId]
            );
        }

        $stageRaw = strtoupper(trim((string)($input['customer_stage'] ?? 'CUSTOMER')));
        $customerStage = ($stageRaw === 'LEAD') ? 'LEAD' : 'CUSTOMER';
        $salesRep = normalize_upper($input['sales_rep'] ?? '');
        if ($salesRep === '' && $customerId <= 0) {
            $salesRep = normalize_upper((string)($_SESSION['full_name'] ?? $_SESSION['username'] ?? ''));
        }

        // Persist optional ERP columns if present in DB schema
        $optionalCols = [
            'customer_stage'        => $customerStage,
            'customer_type'         => normalize_upper($input['customer_type'] ?? 'COMPANY'),
            'website'               => trim((string)($input['website'] ?? '')),
            'taxpayer_id'           => trim((string)($input['taxpayer_id'] ?? '')),
            'payment_terms_label'   => $termsLabel,
            'billing_line2'         => normalize_upper($input['billing_line2'] ?? ''),
            'billing_city'          => normalize_upper($input['billing_city'] ?? ''),
            'billing_state'         => normalize_upper($input['billing_state'] ?? ''),
            'billing_zip'           => trim((string)($input['billing_zip'] ?? '')),
            'billing_country'       => trim((string)($input['billing_country'] ?? 'United States')),
            'same_delivery_address' => $sameDeliv ? 1 : 0,
            'shipping_line2'        => $sameDeliv ? normalize_upper($input['billing_line2'] ?? '') : normalize_upper($input['shipping_line2'] ?? ''),
            'shipping_city'         => $sameDeliv ? normalize_upper($input['billing_city'] ?? '') : normalize_upper($input['shipping_city'] ?? ''),
            'shipping_state'        => $sameDeliv ? normalize_upper($input['billing_state'] ?? '') : normalize_upper($input['shipping_state'] ?? ''),
            'shipping_zip'          => $sameDeliv ? trim((string)($input['billing_zip'] ?? '')) : trim((string)($input['shipping_zip'] ?? '')),
            'shipping_country'      => trim((string)($input['shipping_country'] ?? 'United States')),
        ];
        if ($salesRep !== '') {
            $optionalCols['sales_rep'] = $salesRep;
        }
        foreach ($optionalCols as $col => $val) {
            if (Connection::columnExists($conn, 'customer', $col)) {
                $t = is_int($val) ? 'ii' : 'si';
                Connection::execute($conn, "UPDATE customer SET `{$col}` = ? WHERE customer_id = ?", $t, [$val, $customerId]);
            }
        }

        // Persist structured contacts if table exists
        if (Connection::tableExists($conn, 'erp_customer_contacts') && !empty($contacts)) {
            Connection::execute($conn, 'DELETE FROM erp_customer_contacts WHERE customer_id = ?', 'i', [$customerId]);
            foreach ($contacts as $c) {
                $cName = normalize_upper($c['contact_name'] ?? '');
                if ($cName === '') {
                    continue;
                }
                Connection::execute(
                    $conn,
                    'INSERT INTO erp_customer_contacts (customer_id, contact_name, role_title, email, phone, is_primary) VALUES (?, ?, ?, ?, ?, ?)',
                    'issssi',
                    [
                        $customerId,
                        $cName,
                        normalize_upper($c['role_title'] ?? ''),
                        normalize_email($c['email'] ?? ''),
                        trim((string)($c['phone'] ?? '')),
                        (int)($c['is_primary'] ?? 0) === 1 ? 1 : 0,
                    ]
                );
            }
        }

        $saved = Connection::fetchOne($conn, 'SELECT * FROM customer WHERE customer_id = ? LIMIT 1', 'i', [$customerId]);
        if ($saved) {
            $saved['display_label'] = !empty($saved['customer_no']) ? "{$saved['customer_name']} ({$saved['customer_no']})" : $saved['customer_name'];
        }
        return $saved ?: [];
    }

    public static function exportCsv(mysqli $conn, string $filenamePrefix = 'Customers_Export_'): void
    {
        $rows = Connection::fetchAll(
            $conn,
            "SELECT
                c.customer_no AS `Customer No.`,
                c.customer_name AS `Pharmacy Name`,
                c.direct_number AS `Direct Number`,
                c.customer_phone AS `Pharmacy Phone`,
                c.customer_email AS `Email`,
                c.customer_fax AS `Fax`,
                c.shipping_address AS `Shipping Address`,
                c.billing_address AS `Billing Address`,
                c.acct_payable AS `Account Payable`,
                c.customer_contact AS `Contact Person`,
                c.pharmacy_status AS `Status`
             FROM customer c
             WHERE (c.is_deleted = 0 OR c.is_deleted IS NULL)
             ORDER BY c.customer_name ASC"
        );

        $filename = $filenamePrefix . date('Y-m-d_His') . '.csv';
        header('Content-Type: text/csv; charset=utf-8');
        header('Content-Disposition: attachment; filename="' . $filename . '"');
        header('Pragma: no-cache');
        header('Expires: 0');

        $output = fopen('php://output', 'w');
        fprintf($output, chr(0xEF) . chr(0xBB) . chr(0xBF));
        if (!empty($rows)) {
            fputcsv($output, array_keys($rows[0]));
            foreach ($rows as $row) {
                fputcsv($output, $row);
            }
        } else {
            fputcsv($output, [
                'Customer No.', 'Pharmacy Name', 'Direct Number', 'Pharmacy Phone',
                'Email', 'Fax', 'Shipping Address', 'Billing Address',
                'Account Payable', 'Contact Person', 'Status',
            ]);
        }
        fclose($output);
        exit;
    }
}
