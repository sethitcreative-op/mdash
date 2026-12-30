<?php

namespace Mdash\Services;

use Mdash\Access\RoleGuard;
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
        $limit = max(1, min(2500, $limit));
        $offset = ($page - 1) * $limit;

        $hasDba = Connection::columnExists($conn, 'customer', 'dba');
        $hasTermsLabel = Connection::columnExists($conn, 'customer', 'payment_terms_label');
        $hasStage = Connection::columnExists($conn, 'customer', 'customer_stage');

        $statusNorm = strtoupper(trim($status));
        $isArchivedFilter = ($statusNorm === 'ARCHIVED');
        $where = [$isArchivedFilter ? 'c.is_deleted = 1' : '(c.is_deleted = 0 OR c.is_deleted IS NULL)'];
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

        if ($statusNorm !== '' && $statusNorm !== 'ALL' && !$isArchivedFilter) {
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
                c.acct_payable, c.customer_contact, c.pharmacy_status,
                COALESCE(c.is_deleted, 0) AS is_deleted, {$termsSelect}, {$stageSelect}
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

        // Get reps from the currently filtered results (not all customers)
        $repRows = Connection::fetchAll(
            $conn,
            "SELECT DISTINCT TRIM(sales_rep) AS rep_name
             FROM customer c
             {$whereSql}
               AND sales_rep IS NOT NULL AND TRIM(sales_rep) != ''
             ORDER BY rep_name ASC",
            $types,
            $params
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
            'SELECT * FROM customer WHERE customer_id = ? LIMIT 1',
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

        $payments = [];
        if (RoleGuard::hasRole(RoleGuard::ACCOUNTING_MANAGERS)) {
            $expExpr = PaymentService::paymentExpSelectExpr($conn);
            $valExpr = PaymentVaultGateService::paymentValidatorSelectExpr($conn);
            $payments = Connection::fetchAll(
                $conn,
                "SELECT pay_id, customer_id, customer_mop, payment_terms, customer_cc_last4,
                        card_name, {$expExpr}, bank_name, routing_number, name_on_bank,
                        cc_billing_address, bank_billing_address, customer_status, payment_date, {$valExpr}
                 FROM payment
                 WHERE customer_id = ?
                 ORDER BY pay_id DESC",
                'i',
                [$customerId]
            );
            foreach ($payments as &$p) {
                PaymentVaultGateService::normalizeValidatorRowFields($p);
            }
            unset($p);
        }

        $salesOrders = [];
        if (Connection::tableExists($conn, 'sales_order')) {
            $soRows = Connection::fetchAll(
                $conn,
                'SELECT sales_order, order_no, sales_date, total_amount, payment_status, delivery_status, assigned_to, order_file
                 FROM sales_order
                 WHERE customerID = ? AND (is_deleted = 0 OR is_deleted IS NULL)
                 ORDER BY sales_date DESC LIMIT 100',
                'i',
                [$customerId]
            );
            foreach ($soRows as $sr) {
                $hasSoFile = trim((string)($sr['order_file'] ?? '')) !== '';
                $soId = (int)$sr['sales_order'];
                $sr['view_url'] = $hasSoFile ? '/table_settings/download_sales_order.php?id=' . $soId . '&inline=1' : '';
                $sr['download_url'] = $hasSoFile ? '/table_settings/download_sales_order.php?id=' . $soId : '';
                $salesOrders[] = $sr;
            }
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
                $cleanInvFile = basename(str_replace('\\', '/', trim((string)($ir['invoice_file'] ?? ''))));
                $invId = (int)($ir['invoice_id'] ?? 0);
                if ($cleanInvFile !== '') {
                    $baseInvUrl = '/table_settings/download_invoice.php?invoice_id=' . $invId . '&file=' . rawurlencode($cleanInvFile);
                    $ir['view_url'] = $baseInvUrl . '&inline=1';
                    $ir['download_url'] = $baseInvUrl;
                } else {
                    $ir['view_url'] = '';
                    $ir['download_url'] = '';
                }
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

        $erpInvoices = [];
        if (Connection::tableExists($conn, 'erp_invoices')) {
            $erpInvoices = Connection::fetchAll(
                $conn,
                'SELECT erp_invoice_id, invoice_no, invoice_date, due_date, total_amount, amount_paid, credit_applied, balance_due, status, source_so_code
                 FROM erp_invoices
                 WHERE customer_id = ?
                 ORDER BY invoice_date DESC, erp_invoice_id DESC LIMIT 100',
                'i',
                [$customerId]
            );
        }

        $availableCredits = CreditMemoService::listCustomerAvailableCredits($conn, $customerId);

        return [
            'customer'          => $customer,
            'contacts'          => $contacts,
            'notes'             => $notes,
            'payments'          => $payments,
            'sales_orders'      => $salesOrders,
            'invoices'          => $invoices,
            'erp_invoices'      => $erpInvoices,
            'available_credits' => $availableCredits,
            'transactions'      => $transactions,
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
        if (mb_strlen($clean, 'UTF-8') > 2000) {
            throw new \InvalidArgumentException('Note text is too long (maximum 2000 characters).');
        }
        $custExists = Connection::fetchOne(
            $conn,
            'SELECT customer_id FROM customer WHERE customer_id = ? AND (is_deleted = 0 OR is_deleted IS NULL) LIMIT 1',
            'i',
            [$customerId]
        );
        if (!$custExists) {
            throw new \RuntimeException('Customer not found or archived.', 404);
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
            'SELECT customer_id, customer_name, customer_email, customer_number FROM customer WHERE customer_id = ? AND (is_deleted = 0 OR is_deleted IS NULL) LIMIT 1',
            'i',
            [$customerId]
        );
        if (!$cust) {
            throw new \RuntimeException('Customer not found or already archived.');
        }

        Connection::execute($conn, 'UPDATE customer SET is_deleted = 1 WHERE customer_id = ?', 'i', [$customerId]);
        RecycleBinService::recordDeletion(
            $conn,
            'customer',
            $customerId,
            (string)$cust['customer_name'],
            [
                'Customer ID' => $customerId,
                'Name'        => $cust['customer_name'] ?? '',
                'Email'       => $cust['customer_email'] ?? '',
                'Phone'       => $cust['customer_number'] ?? '',
            ],
            null,
            $reason
        );
        $actor = (string)($_SESSION['full_name'] ?? $_SESSION['username'] ?? 'User');
        $why = trim($reason) !== '' ? (' Reason: ' . trim($reason)) : '';
        AuditLogService::writeActivity($conn, "{$actor} archived customer {$cust['customer_name']} (ID {$customerId}).{$why}", 'Customer');
        return true;
    }

    public static function restoreCustomer(mysqli $conn, int $customerId): bool
    {
        if ($customerId <= 0) {
            throw new \InvalidArgumentException('Invalid customer ID.');
        }
        $cust = Connection::fetchOne(
            $conn,
            'SELECT customer_id, customer_name FROM customer WHERE customer_id = ? AND is_deleted = 1 LIMIT 1',
            'i',
            [$customerId]
        );
        if (!$cust) {
            throw new \RuntimeException('Archived customer not found.');
        }

        Connection::execute($conn, 'UPDATE customer SET is_deleted = 0 WHERE customer_id = ?', 'i', [$customerId]);
        RecycleBinService::removeEntryForEntity($conn, 'customer', $customerId);
        $actor = (string)($_SESSION['full_name'] ?? $_SESSION['username'] ?? 'User');
        AuditLogService::writeActivity($conn, "{$actor} restored archived customer {$cust['customer_name']} (ID {$customerId}).", 'Customer');
        return true;
    }

    private static function ensureStructuredCustomerSchema(mysqli $conn): void
    {
        Connection::runSchemaOnce($conn, 'schema_v_customer_struct', '1', static function (mysqli $db): void {
            $colDefs = [
                'customer_type'         => "VARCHAR(30) NOT NULL DEFAULT 'COMPANY'",
                'billing_street'        => 'VARCHAR(255) NULL',
                'billing_line2'         => 'VARCHAR(150) NULL',
                'billing_city'          => 'VARCHAR(120) NULL',
                'billing_state'         => 'VARCHAR(80) NULL',
                'billing_zip'           => 'VARCHAR(30) NULL',
                'billing_country'       => "VARCHAR(100) NULL DEFAULT 'United States'",
                'same_delivery_address' => 'TINYINT(1) NOT NULL DEFAULT 1',
                'shipping_street'       => 'VARCHAR(255) NULL',
                'shipping_line2'        => 'VARCHAR(150) NULL',
                'shipping_city'         => 'VARCHAR(120) NULL',
                'shipping_state'        => 'VARCHAR(80) NULL',
                'shipping_zip'          => 'VARCHAR(30) NULL',
                'shipping_country'      => "VARCHAR(100) NULL DEFAULT 'United States'",
            ];

            foreach ($colDefs as $col => $def) {
                if (!Connection::columnExists($db, 'customer', $col)) {
                    try {
                        @$db->query("ALTER TABLE `customer` ADD COLUMN `{$col}` {$def}");
                    } catch (\Throwable $e) {
                        // Gracefully skip if DB user lacks ALTER privilege
                    }
                }
            }

            if (!Connection::tableExists($db, 'erp_customer_contacts')) {
                try {
                    @$db->query(
                        "CREATE TABLE IF NOT EXISTS erp_customer_contacts (
                            contact_id INT AUTO_INCREMENT PRIMARY KEY,
                            customer_id INT NOT NULL,
                            contact_name VARCHAR(150) NOT NULL,
                            role_title VARCHAR(100) NULL,
                            email VARCHAR(150) NULL,
                            phone VARCHAR(50) NULL,
                            is_primary TINYINT(1) NOT NULL DEFAULT 0,
                            created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
                            INDEX idx_erp_cc_cust (customer_id)
                        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4"
                    );
                } catch (\Throwable $e) {
                    // Gracefully skip if CREATE privilege is unavailable
                }
            }
        });
    }

    private static function formatFullAddress(
        string $street,
        string $line2,
        string $city,
        string $state,
        string $zip,
        string $country
    ): string {
        $segments = [];
        $linePart = trim($street);
        if ($line2 !== '') {
            $linePart = $linePart !== '' ? "{$linePart}, {$line2}" : $line2;
        }
        if ($linePart !== '') {
            $segments[] = $linePart;
        }
        if ($city !== '') {
            $segments[] = $city;
        }
        $stateZip = trim($state . ($zip !== '' ? " {$zip}" : ''));
        if ($stateZip !== '') {
            $segments[] = $stateZip;
        }
        if ($country !== '') {
            $segments[] = normalize_upper($country);
        }
        $full = implode(', ', $segments);
        return function_exists('mb_substr') ? mb_substr($full, 0, 255, 'UTF-8') : substr($full, 0, 255);
    }

    private static function resolveAddressBlock(array $input, string $prefix, string $legacyKey, bool $requireStructured): array
    {
        $hasStreetKey = array_key_exists("{$prefix}_street", $input);
        $street = normalize_upper($input["{$prefix}_street"] ?? $input[$legacyKey] ?? '');
        $line2 = normalize_upper($input["{$prefix}_line2"] ?? '');
        $city = normalize_upper($input["{$prefix}_city"] ?? '');
        $state = normalize_upper($input["{$prefix}_state"] ?? '');
        $zip = trim((string)($input["{$prefix}_zip"] ?? ''));
        $country = trim((string)($input["{$prefix}_country"] ?? 'United States')) ?: 'United States';

        $label = $prefix === 'billing' ? 'Billing' : 'Delivery';
        if ($street === '') {
            throw new \InvalidArgumentException("{$label} address is required.");
        }
        if ($requireStructured && $hasStreetKey) {
            if ($city === '') {
                throw new \InvalidArgumentException("{$label} city is required.");
            }
            if ($state === '') {
                throw new \InvalidArgumentException("{$label} state is required.");
            }
        }

        $hasParts = $city !== '' || $state !== '' || $zip !== '' || $line2 !== '';
        $full = $hasParts
            ? self::formatFullAddress($street, $line2, $city, $state, $zip, $country)
            : (function_exists('mb_substr') ? mb_substr($street, 0, 255, 'UTF-8') : substr($street, 0, 255));

        return [
            'full'    => $full,
            'street'  => $street,
            'line2'   => $line2,
            'city'    => $city,
            'state'   => $state,
            'zip'     => $zip,
            'country' => $country,
        ];
    }

    private static function validateAndNormalizeContacts(array $input): array
    {
        $hasContactsKey = array_key_exists('contacts', $input);
        $rawContacts = is_array($input['contacts'] ?? null) ? $input['contacts'] : [];
        $valid = [];

        foreach ($rawContacts as $c) {
            if (!is_array($c)) {
                continue;
            }
            $cName = normalize_upper($c['contact_name'] ?? '');
            $cRole = normalize_upper($c['role_title'] ?? '');
            $cEmail = normalize_email($c['email'] ?? '');
            $cPhone = trim((string)($c['phone'] ?? ''));
            $isPrim = (int)($c['is_primary'] ?? 0) === 1 ? 1 : 0;

            if ($cName === '') {
                if ($cRole !== '' || $cEmail !== '' || $cPhone !== '') {
                    throw new \InvalidArgumentException('Contact name is required for each contact entry.');
                }
                continue;
            }
            if ($cEmail !== '' && !filter_var($cEmail, FILTER_VALIDATE_EMAIL)) {
                throw new \InvalidArgumentException("Invalid email address for contact {$cName}.");
            }

            $valid[] = [
                'contact_name' => $cName,
                'role_title'   => $cRole,
                'email'        => $cEmail,
                'phone'        => $cPhone,
                'is_primary'   => $isPrim,
            ];
        }

        if (empty($valid) && !$hasContactsKey) {
            $fallback = normalize_upper($input['customer_contact'] ?? '');
            if ($fallback !== '') {
                $valid[] = [
                    'contact_name' => $fallback,
                    'role_title'   => '',
                    'email'        => '',
                    'phone'        => '',
                    'is_primary'   => 1,
                ];
            }
        }

        if (empty($valid)) {
            throw new \InvalidArgumentException('At least one contact is required.');
        }

        $primaryIdx = -1;
        foreach ($valid as $idx => $item) {
            if ($item['is_primary'] === 1) {
                $primaryIdx = $idx;
                break;
            }
        }
        if ($primaryIdx < 0) {
            $primaryIdx = 0;
        }
        foreach ($valid as $idx => &$item) {
            $item['is_primary'] = ($idx === $primaryIdx) ? 1 : 0;
        }
        unset($item);

        return [$valid, $valid[$primaryIdx]['contact_name']];
    }

    public static function saveCustomer(mysqli $conn, array $input): array
    {
        self::ensureStructuredCustomerSchema($conn);

        $customerId = (int)($input['customer_id'] ?? 0);
        $name = normalize_upper($input['customer_name'] ?? '');
        if ($name === '') {
            throw new \InvalidArgumentException('Company Name is required.');
        }

        $email = normalize_email($input['email'] ?? $input['customer_email'] ?? '');
        if ($email === '') {
            throw new \InvalidArgumentException('Email is required.');
        }
        if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
            throw new \InvalidArgumentException('Please enter a valid email address.');
        }

        $phone = trim((string)($input['phone'] ?? $input['customer_phone'] ?? ''));
        $billing = self::resolveAddressBlock($input, 'billing', 'billing_address', true);
        $sameDeliv = !isset($input['same_delivery_address']) || (int)$input['same_delivery_address'] === 1;
        $shipping = $sameDeliv
            ? $billing
            : self::resolveAddressBlock($input, 'shipping', 'shipping_address', true);

        $termsLabel = normalize_upper($input['payment_terms_label'] ?? 'NET 30');
        $resolvedTerms = InvoiceSyncService::resolveTermsAndDueDate(date('Y-m-d'), $termsLabel);
        $termsDays = (int)$resolvedTerms['days'];
        [$contacts, $primaryContact] = self::validateAndNormalizeContacts($input);

        if ($customerId <= 0) {
            $dupCust = Connection::fetchOne(
                $conn,
                'SELECT customer_id FROM customer WHERE UPPER(TRIM(customer_name)) = ? AND (is_deleted = 0 OR is_deleted IS NULL) LIMIT 1',
                's',
                [$name]
            );
            if ($dupCust) {
                throw new \InvalidArgumentException('An active customer with this Company Name already exists.');
            }
            $cusNo = normalize_upper($input['customer_no'] ?? '');
            $autoNo = ($cusNo === '');
            $insertNo = $autoNo ? ('TMP-' . bin2hex(random_bytes(4))) : $cusNo;
            if (!$autoNo) {
                $dupNo = Connection::fetchOne($conn, 'SELECT customer_id FROM customer WHERE UPPER(TRIM(customer_no)) = ? LIMIT 1', 's', [$insertNo]);
                if ($dupNo) {
                    throw new \InvalidArgumentException('Customer number is already in use.');
                }
            }

            $customerId = Connection::insert(
                $conn,
                "INSERT INTO customer (customer_no, customer_name, customer_phone, customer_email, shipping_address, billing_address, customer_contact, pharmacy_status, acct_payable, direct_number)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)",
                'ssssssssss',
                [$insertNo, $name, $phone, $email, $shipping['full'], $billing['full'], $primaryContact, 'ACTIVE', '', '']
            );
            if ($autoNo) {
                Connection::execute($conn, 'UPDATE customer SET customer_no = ? WHERE customer_id = ?', 'si', ['CUS-' . (1000 + $customerId), $customerId]);
            }
        } else {
            $existingCust = Connection::fetchOne($conn, 'SELECT customer_id, is_deleted FROM customer WHERE customer_id = ? LIMIT 1', 'i', [$customerId]);
            if (!$existingCust || (int)($existingCust['is_deleted'] ?? 0) === 1) {
                throw new \RuntimeException('Customer not found or archived.', 404);
            }
            $dupCust = Connection::fetchOne(
                $conn,
                'SELECT customer_id FROM customer WHERE UPPER(TRIM(customer_name)) = ? AND customer_id <> ? AND (is_deleted = 0 OR is_deleted IS NULL) LIMIT 1',
                'si',
                [$name, $customerId]
            );
            if ($dupCust) {
                throw new \InvalidArgumentException('Another active customer with this Company Name already exists.');
            }
            Connection::execute(
                $conn,
                'UPDATE customer SET customer_name = ?, customer_phone = ?, customer_email = ?, shipping_address = ?, billing_address = ?, customer_contact = ? WHERE customer_id = ?',
                'ssssssi',
                [$name, $phone, $email, $shipping['full'], $billing['full'], $primaryContact, $customerId]
            );
        }

        $stageRaw = strtoupper(trim((string)($input['customer_stage'] ?? 'CUSTOMER')));
        $customerStage = ($stageRaw === 'LEAD') ? 'LEAD' : 'CUSTOMER';
        $salesRep = normalize_upper($input['sales_rep'] ?? '');

        // Customers are always pharmacy companies
        $optionalCols = [
            'customer_stage'        => $customerStage,
            'customer_type'         => 'COMPANY',
            'payment_terms_label'   => $termsLabel,
            'payment_terms_days'    => $termsDays,
            'billing_street'        => $billing['street'],
            'billing_line2'         => $billing['line2'],
            'billing_city'          => $billing['city'],
            'billing_state'         => $billing['state'],
            'billing_zip'           => $billing['zip'],
            'billing_country'       => $billing['country'],
            'same_delivery_address' => $sameDeliv ? 1 : 0,
            'shipping_street'       => $shipping['street'],
            'shipping_line2'        => $shipping['line2'],
            'shipping_city'         => $shipping['city'],
            'shipping_state'        => $shipping['state'],
            'shipping_zip'          => $shipping['zip'],
            'shipping_country'      => $shipping['country'],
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
        if (Connection::tableExists($conn, 'erp_customer_contacts')) {
            Connection::execute($conn, 'DELETE FROM erp_customer_contacts WHERE customer_id = ?', 'i', [$customerId]);
            foreach ($contacts as $c) {
                Connection::execute(
                    $conn,
                    'INSERT INTO erp_customer_contacts (customer_id, contact_name, role_title, email, phone, is_primary) VALUES (?, ?, ?, ?, ?, ?)',
                    'issssi',
                    [
                        $customerId,
                        $c['contact_name'],
                        $c['role_title'],
                        $c['email'],
                        $c['phone'],
                        $c['is_primary'],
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
            fputcsv($output, mdash_sanitize_csv_row(array_keys($rows[0])));
            foreach ($rows as $row) {
                fputcsv($output, mdash_sanitize_csv_row($row));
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
