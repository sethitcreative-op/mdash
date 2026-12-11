<?php

namespace Mdash\Services;

use Mdash\Database\Connection;
use mysqli;

/**
 * Bidirectional Sync Engine across OneUp ERP (Invoices & Sales Orders),
 * Main Tracker, Process Tracker, and Transactions.
 */
class InvoiceSyncService
{
    public const COLLECTED_STATUSES = [
        'PAID',
        'COMPLETED',
        'WEBSITE PAID',
        'PAYLINK PAID',
        'PAID IN ONE UP',
        'SENT',
        'WEBSITE',
        'PAYLINK',
    ];

    public const PAID_TRIGGER_STATUSES = [
        'PAID',
        'PAID IN ONE UP',
        'WEBSITE PAID',
        'PAYLINK PAID',
    ];

    private static bool $schemaEnsured = false;

    /**
     * Ensures accounting & sync schema columns/tables exist without failing if DDL privileges are restricted.
     */
    public static function ensureAccountingSchema(mysqli $conn): void
    {
        if (self::$schemaEnsured) {
            return;
        }
        self::$schemaEnsured = true;

        if (!Connection::tableExists($conn, 'erp_invoices')) {
            return;
        }

        $ddlStatements = [
            "ALTER TABLE `erp_invoices`
                ADD COLUMN IF NOT EXISTS `main_tracker_id` INT NULL AFTER `source_so_code`,
                ADD COLUMN IF NOT EXISTS `amount_paid` DECIMAL(14,2) NOT NULL DEFAULT 0.00 AFTER `total_amount`,
                ADD COLUMN IF NOT EXISTS `credit_applied` DECIMAL(14,2) NOT NULL DEFAULT 0.00 AFTER `amount_paid`,
                ADD COLUMN IF NOT EXISTS `balance_due` DECIMAL(14,2) NOT NULL DEFAULT 0.00 AFTER `credit_applied`,
                ADD COLUMN IF NOT EXISTS `payment_method` VARCHAR(60) NULL AFTER `status`,
                ADD COLUMN IF NOT EXISTS `paid_at` DATETIME NULL AFTER `payment_method`,
                ADD COLUMN IF NOT EXISTS `cancelled_by` INT NULL AFTER `updated_at`,
                ADD COLUMN IF NOT EXISTS `cancelled_by_name` VARCHAR(150) NULL AFTER `cancelled_by`,
                ADD COLUMN IF NOT EXISTS `cancelled_at` DATETIME NULL AFTER `cancelled_by_name`,
                ADD COLUMN IF NOT EXISTS `cancellation_reason` TEXT NULL AFTER `cancelled_at`",
            "ALTER TABLE `erp_sales_orders`
                ADD COLUMN IF NOT EXISTS `cancel_request_status` VARCHAR(30) NULL AFTER `verification_notes`,
                ADD COLUMN IF NOT EXISTS `cancel_requested_by` INT NULL AFTER `cancel_request_status`,
                ADD COLUMN IF NOT EXISTS `cancel_requested_by_name` VARCHAR(150) NULL AFTER `cancel_requested_by`,
                ADD COLUMN IF NOT EXISTS `cancel_requested_at` DATETIME NULL AFTER `cancel_requested_by_name`,
                ADD COLUMN IF NOT EXISTS `cancel_request_reason` TEXT NULL AFTER `cancel_requested_at`,
                ADD COLUMN IF NOT EXISTS `cancelled_by` INT NULL AFTER `cancel_request_reason`,
                ADD COLUMN IF NOT EXISTS `cancelled_by_name` VARCHAR(150) NULL AFTER `cancelled_by`,
                ADD COLUMN IF NOT EXISTS `cancelled_at` DATETIME NULL AFTER `cancelled_by_name`,
                ADD COLUMN IF NOT EXISTS `cancellation_reason` TEXT NULL AFTER `cancelled_at`",
            "ALTER TABLE `mgp_maintracker`
                ADD COLUMN IF NOT EXISTS `erp_invoice_id` INT NULL AFTER `customerID`,
                ADD COLUMN IF NOT EXISTS `amount_paid` DECIMAL(20,2) NOT NULL DEFAULT 0.00 AFTER `total_amount`,
                ADD COLUMN IF NOT EXISTS `credit_applied` DECIMAL(20,2) NOT NULL DEFAULT 0.00 AFTER `amount_paid`,
                ADD COLUMN IF NOT EXISTS `balance_due` DECIMAL(20,2) NULL AFTER `credit_applied`",
            "ALTER TABLE `process_tracker`
                ADD COLUMN IF NOT EXISTS `erp_invoice_id` INT NULL AFTER `customer_id`,
                ADD COLUMN IF NOT EXISTS `payment_method` VARCHAR(60) NULL AFTER `authorization_form`,
                ADD COLUMN IF NOT EXISTS `revert_reason` VARCHAR(255) NULL AFTER `notes`,
                ADD COLUMN IF NOT EXISTS `reverted_by` VARCHAR(150) NULL AFTER `revert_reason`,
                ADD COLUMN IF NOT EXISTS `reverted_at` DATETIME NULL AFTER `reverted_by`",
            "ALTER TABLE `transaction`
                ADD COLUMN IF NOT EXISTS `proc_trackerid` INT NULL AFTER `customer_id`,
                ADD COLUMN IF NOT EXISTS `erp_invoice_id` INT NULL AFTER `proc_trackerid`,
                ADD COLUMN IF NOT EXISTS `void_reason` VARCHAR(255) NULL AFTER `ar_comment`,
                ADD COLUMN IF NOT EXISTS `voided_by` VARCHAR(150) NULL AFTER `void_reason`,
                ADD COLUMN IF NOT EXISTS `voided_at` DATETIME NULL AFTER `voided_by`",
            "ALTER TABLE `credit_memo`
                ADD COLUMN IF NOT EXISTS `source_invoice_id` INT NULL AFTER `customer_id`,
                ADD COLUMN IF NOT EXISTS `source_invoice_no` VARCHAR(60) NULL AFTER `source_invoice_id`,
                ADD COLUMN IF NOT EXISTS `source_main_tracker_id` INT NULL AFTER `source_invoice_no`,
                ADD COLUMN IF NOT EXISTS `applied_amount` DECIMAL(12,2) NOT NULL DEFAULT 0.00 AFTER `balance_credit`,
                ADD COLUMN IF NOT EXISTS `remaining_credit` DECIMAL(12,2) NOT NULL DEFAULT 0.00 AFTER `applied_amount`,
                ADD COLUMN IF NOT EXISTS `status` VARCHAR(30) NOT NULL DEFAULT 'Legacy' AFTER `remaining_credit`,
                ADD COLUMN IF NOT EXISTS `reason` VARCHAR(120) NOT NULL DEFAULT 'Damaged Items' AFTER `status`,
                ADD COLUMN IF NOT EXISTS `notes` TEXT NULL AFTER `reason`",
            "CREATE TABLE IF NOT EXISTS `erp_credit_memo_applications` (
                `app_id` INT AUTO_INCREMENT PRIMARY KEY,
                `creditmemo_id` INT NOT NULL,
                `customer_id` INT NOT NULL DEFAULT 0,
                `target_type` VARCHAR(30) NOT NULL DEFAULT 'ERP_INVOICE',
                `erp_invoice_id` INT NULL,
                `mgptracker_id` INT NULL,
                `invoice_no` VARCHAR(60) NOT NULL,
                `applied_amount` DECIMAL(12,2) NOT NULL DEFAULT 0.00,
                `application_type` VARCHAR(40) NOT NULL DEFAULT 'Direct Invoice Credit',
                `notes` TEXT NULL,
                `applied_by` INT NULL,
                `applied_by_name` VARCHAR(150) NULL,
                `applied_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
                `is_reversed` TINYINT(1) NOT NULL DEFAULT 0,
                `reversed_by` VARCHAR(150) NULL,
                `reversed_at` DATETIME NULL,
                `reverse_reason` VARCHAR(255) NULL,
                INDEX `idx_cm_app_cm` (`creditmemo_id`),
                INDEX `idx_cm_app_cust` (`customer_id`),
                INDEX `idx_cm_app_inv` (`erp_invoice_id`),
                INDEX `idx_cm_app_mt` (`mgptracker_id`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",
            "ALTER TABLE `erp_receiving_notes`
                ADD COLUMN IF NOT EXISTS `payment_terms` VARCHAR(100) NULL AFTER `receive_date`,
                ADD COLUMN IF NOT EXISTS `due_date` DATE NULL AFTER `payment_terms`,
                ADD COLUMN IF NOT EXISTS `payment_status` VARCHAR(30) NOT NULL DEFAULT 'Unpaid' AFTER `status`,
                ADD COLUMN IF NOT EXISTS `amount_paid` DECIMAL(14,2) NOT NULL DEFAULT 0.00 AFTER `total_amount`,
                ADD COLUMN IF NOT EXISTS `paid_date` DATE NULL AFTER `payment_status`,
                ADD COLUMN IF NOT EXISTS `payment_method` VARCHAR(60) NULL AFTER `paid_date`,
                ADD COLUMN IF NOT EXISTS `payment_ref` VARCHAR(120) NULL AFTER `payment_method`,
                ADD COLUMN IF NOT EXISTS `paid_by` INT NULL AFTER `payment_ref`,
                ADD COLUMN IF NOT EXISTS `paid_by_name` VARCHAR(150) NULL AFTER `paid_by`",
            "ALTER TABLE `products`
                ADD COLUMN IF NOT EXISTS `unit_cost` DECIMAL(12,2) NOT NULL DEFAULT 0.00 AFTER `final_price`,
                ADD COLUMN IF NOT EXISTS `stock_qty` INT NOT NULL DEFAULT 0,
                ADD COLUMN IF NOT EXISTS `default_location` VARCHAR(120) NULL DEFAULT 'MAIN WAREHOUSE'",
            "CREATE TABLE IF NOT EXISTS `erp_expenses` (
                `expense_id` INT AUTO_INCREMENT PRIMARY KEY,
                `expense_date` DATE NOT NULL,
                `category` VARCHAR(80) NOT NULL,
                `vendor_id` INT NULL,
                `vendor_name` VARCHAR(255) NULL,
                `description` VARCHAR(255) NOT NULL,
                `amount` DECIMAL(14,2) NOT NULL DEFAULT 0.00,
                `status` VARCHAR(30) NOT NULL DEFAULT 'Paid',
                `due_date` DATE NULL,
                `paid_date` DATE NULL,
                `payment_method` VARCHAR(60) NULL,
                `reference_no` VARCHAR(100) NULL,
                `created_by` INT NULL,
                `created_by_name` VARCHAR(150) NULL,
                `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
                `is_deleted` TINYINT(1) NOT NULL DEFAULT 0,
                INDEX `idx_exp_date` (`expense_date`),
                INDEX `idx_exp_cat` (`category`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",
            "CREATE TABLE IF NOT EXISTS `erp_cash_adjustments` (
                `adj_id` INT AUTO_INCREMENT PRIMARY KEY,
                `adj_date` DATE NOT NULL,
                `entry_type` VARCHAR(40) NOT NULL,
                `account_bucket` VARCHAR(60) NOT NULL,
                `label` VARCHAR(255) NOT NULL,
                `amount` DECIMAL(14,2) NOT NULL DEFAULT 0.00,
                `cash_impact` DECIMAL(14,2) NOT NULL DEFAULT 0.00,
                `notes` TEXT NULL,
                `created_by` INT NULL,
                `created_by_name` VARCHAR(150) NULL,
                `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
                `is_deleted` TINYINT(1) NOT NULL DEFAULT 0,
                INDEX `idx_cash_adj_date` (`adj_date`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",
        ];

        $needsMigration = !Connection::columnExists($conn, 'erp_invoices', 'balance_due')
            || !Connection::tableExists($conn, 'erp_credit_memo_applications')
            || !Connection::tableExists($conn, 'erp_expenses')
            || !Connection::tableExists($conn, 'erp_cash_adjustments')
            || !Connection::columnExists($conn, 'erp_receiving_notes', 'payment_status')
            || !Connection::columnExists($conn, 'products', 'unit_cost');

        if ($needsMigration) {
            foreach ($ddlStatements as $sql) {
                try {
                    @$conn->query($sql);
                } catch (\Throwable $e) {
                    // Skip gracefully if DB role lacks DDL privilege
                }
            }
        }
    }

    /**
     * Parses payment terms into day count and due date using consistent ERP/Aging rules.
     *
     * @return array{label:string,days:int,due_date:string}
     */
    public static function resolveTermsAndDueDate(string $baseDate, ?string $termsLabel = null, ?int $fallbackDays = null): array
    {
        $cleanDate = preg_match('/^\d{4}-\d{2}-\d{2}$/', trim($baseDate)) ? trim($baseDate) : date('Y-m-d');
        $raw = strtoupper(trim((string)$termsLabel));

        if ($raw === '' && $fallbackDays !== null && $fallbackDays >= 0) {
            $days = $fallbackDays;
            $label = "NET {$days}";
        } elseif (strpos($raw, 'RECEIPT') !== false || strpos($raw, 'COD') !== false) {
            $days = 0;
            $label = 'Due on receipt';
        } elseif (strpos($raw, 'AUTOPAY') !== false) {
            $days = 8;
            $label = 'AUTOPAY';
        } elseif (preg_match('/\b(\d{1,3})\b/', $raw, $m)) {
            $days = min(365, max(0, (int)$m[1]));
            $label = "NET {$days}";
        } elseif ($fallbackDays !== null && $fallbackDays >= 0) {
            $days = $fallbackDays;
            $label = "NET {$days}";
        } else {
            $days = 30;
            $label = 'NET 30';
        }

        $dueDate = date('Y-m-d', strtotime($cleanDate . " +{$days} days"));
        return [
            'label'    => $label,
            'days'     => $days,
            'due_date' => $dueDate,
        ];
    }

    /**
     * Mirrors a non-Draft OneUp ERP Invoice into Main Tracker & Process Tracker (Pending queue).
     */
    public static function syncErpInvoiceToTrackers(mysqli $conn, int $erpInvoiceId): array
    {
        self::ensureAccountingSchema($conn);
        if ($erpInvoiceId <= 0 || !Connection::tableExists($conn, 'erp_invoices')) {
            return [];
        }

        $inv = Connection::fetchOne(
            $conn,
            "SELECT i.*,
                    COALESCE(c.customer_name, 'UNKNOWN') AS customer_name,
                    COALESCE(c.customer_email, '') AS customer_email,
                    c.payment_terms_days AS cust_terms_days,
                    c.payment_terms_label AS cust_terms_label
             FROM erp_invoices i
             LEFT JOIN customer c ON c.customer_id = i.customer_id
             WHERE i.erp_invoice_id = ? LIMIT 1",
            'i',
            [$erpInvoiceId]
        );
        if (!$inv) {
            return [];
        }

        $status = (string)($inv['status'] ?? 'Unpaid');
        $totalAmount = round((float)($inv['total_amount'] ?? 0), 2);
        $amountPaid = Connection::columnExists($conn, 'erp_invoices', 'amount_paid') ? round((float)($inv['amount_paid'] ?? 0), 2) : ($status === 'Paid' ? $totalAmount : 0.0);
        $creditApplied = Connection::columnExists($conn, 'erp_invoices', 'credit_applied') ? round((float)($inv['credit_applied'] ?? 0), 2) : 0.0;
        $balanceDue = ($status === 'Cancelled')
            ? 0.0
            : max(0.0, round($totalAmount - $amountPaid - $creditApplied, 2));

        if (Connection::columnExists($conn, 'erp_invoices', 'balance_due')) {
            Connection::execute(
                $conn,
                'UPDATE erp_invoices SET balance_due = ? WHERE erp_invoice_id = ?',
                'di',
                [$balanceDue, $erpInvoiceId]
            );
        }

        if (strcasecmp($status, 'Draft') === 0) {
            return ['erp_invoice_id' => $erpInvoiceId, 'main_tracker_id' => null, 'status' => $status];
        }

        $invNo = trim((string)($inv['invoice_no'] ?? ''));
        $custId = (int)($inv['customer_id'] ?? 0);
        $custName = strtoupper(trim((string)($inv['customer_name'] ?? 'UNKNOWN')));
        $invDate = preg_match('/^\d{4}-\d{2}-\d{2}$/', (string)($inv['invoice_date'] ?? ''))
            ? (string)$inv['invoice_date']
            : date('Y-m-d');

        $termsRaw = trim((string)($inv['payment_terms'] ?? ($inv['cust_terms_label'] ?? '')));
        $custDays = isset($inv['cust_terms_days']) && is_numeric($inv['cust_terms_days']) ? (int)$inv['cust_terms_days'] : null;
        $termMeta = self::resolveTermsAndDueDate($invDate, $termsRaw, $custDays);
        $dueDate = preg_match('/^\d{4}-\d{2}-\d{2}$/', (string)($inv['due_date'] ?? ''))
            ? (string)$inv['due_date']
            : $termMeta['due_date'];

        $mtStatus = 'PENDING';
        if (strcasecmp($status, 'Cancelled') === 0) {
            $mtStatus = 'CANCELLED';
        } elseif ($balanceDue <= 0.004 && $totalAmount > 0 && strcasecmp($status, 'Paid') === 0) {
            $mtStatus = 'PAID IN ONE UP';
        } elseif ($amountPaid > 0.004 || $creditApplied > 0.004) {
            $mtStatus = 'PARTIAL';
        }

        $actor = (string)($_SESSION['username'] ?? $_SESSION['full_name'] ?? 'OneUp ERP');
        $mainTrackerId = Connection::columnExists($conn, 'erp_invoices', 'main_tracker_id')
            ? (int)($inv['main_tracker_id'] ?? 0)
            : 0;

        $hasMtErpId = Connection::columnExists($conn, 'mgp_maintracker', 'erp_invoice_id');
        if ($mainTrackerId <= 0 && $hasMtErpId) {
            $existing = Connection::fetchOne(
                $conn,
                'SELECT mgptracker_id, payment_status FROM mgp_maintracker WHERE erp_invoice_id = ? AND (is_deleted = 0 OR is_deleted IS NULL) LIMIT 1',
                'i',
                [$erpInvoiceId]
            );
            if ($existing) {
                $mainTrackerId = (int)$existing['mgptracker_id'];
            }
        }
        if ($mainTrackerId <= 0 && $invNo !== '') {
            $existing = Connection::fetchOne(
                $conn,
                "SELECT mgptracker_id, payment_status FROM mgp_maintracker
                 WHERE (customerID = ? OR UPPER(TRIM(account_name)) = ?)
                   AND UPPER(TRIM(inv_no)) = ?
                   AND (is_deleted = 0 OR is_deleted IS NULL)
                 ORDER BY mgptracker_id DESC LIMIT 1",
                'iss',
                [$custId, $custName, strtoupper($invNo)]
            );
            if ($existing) {
                $mainTrackerId = (int)$existing['mgptracker_id'];
            }
        }

        $hasMtBalCols = Connection::columnExists($conn, 'mgp_maintracker', 'balance_due');
        $hasMtTermsCols = Connection::columnExists($conn, 'mgp_maintracker', 'terms_days_applied');

        if ($mainTrackerId > 0) {
            $currMt = Connection::fetchOne($conn, 'SELECT payment_status FROM mgp_maintracker WHERE mgptracker_id = ? LIMIT 1', 'i', [$mainTrackerId]);
            $currPayStat = strtoupper(trim((string)($currMt['payment_status'] ?? '')));
            if ($mtStatus === 'PAID IN ONE UP' && in_array($currPayStat, self::COLLECTED_STATUSES, true)) {
                $mtStatus = $currPayStat;
            }

            if ($hasMtErpId && $hasMtBalCols && $hasMtTermsCols) {
                Connection::execute(
                    $conn,
                    'UPDATE mgp_maintracker
                     SET erp_invoice_id = ?, customerID = ?, date = ?, account_name = ?, inv_no = ?,
                         total_amount = ?, amount_paid = ?, credit_applied = ?, balance_due = ?,
                         payment_status = ?, terms_days_applied = ?, terms_label_applied = ?, due_date = ?
                     WHERE mgptracker_id = ?',
                    'iisssddddsissi',
                    [
                        $erpInvoiceId,
                        $custId,
                        $invDate,
                        $custName,
                        $invNo,
                        $totalAmount,
                        $amountPaid,
                        $creditApplied,
                        $balanceDue,
                        $mtStatus,
                        $termMeta['days'],
                        $termMeta['label'],
                        $dueDate,
                        $mainTrackerId,
                    ]
                );
            } else {
                Connection::execute(
                    $conn,
                    'UPDATE mgp_maintracker
                     SET customerID = ?, date = ?, account_name = ?, inv_no = ?, total_amount = ?, payment_status = ?
                     WHERE mgptracker_id = ?',
                    'isssdsi',
                    [$custId, $invDate, $custName, $invNo, $totalAmount, $mtStatus, $mainTrackerId]
                );
            }
        } else {
            if ($hasMtErpId && $hasMtBalCols && $hasMtTermsCols) {
                $mainTrackerId = Connection::insert(
                    $conn,
                    "INSERT INTO mgp_maintracker
                        (customerID, erp_invoice_id, date, account_name, inv_no, total_amount, amount_paid, credit_applied, balance_due, payment_status, delivery_status, notes, uploaded_by, is_deleted, terms_days_applied, terms_label_applied, due_date)
                     VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, '', ?, ?, 0, ?, ?, ?)",
                    'iisssddddsssiss',
                    [
                        $custId,
                        $erpInvoiceId,
                        $invDate,
                        $custName,
                        $invNo,
                        $totalAmount,
                        $amountPaid,
                        $creditApplied,
                        $balanceDue,
                        $mtStatus,
                        (string)($inv['document_note'] ?? ''),
                        $actor,
                        $termMeta['days'],
                        $termMeta['label'],
                        $dueDate,
                    ]
                );
            } else {
                $mainTrackerId = Connection::insert(
                    $conn,
                    "INSERT INTO mgp_maintracker
                        (customerID, date, account_name, inv_no, total_amount, payment_status, delivery_status, notes, uploaded_by, is_deleted)
                     VALUES (?, ?, ?, ?, ?, ?, '', ?, ?, 0)",
                    'isssdsss',
                    [$custId, $invDate, $custName, $invNo, $totalAmount, $mtStatus, (string)($inv['document_note'] ?? ''), $actor]
                );
            }
        }

        if ($mainTrackerId > 0 && Connection::columnExists($conn, 'erp_invoices', 'main_tracker_id')) {
            Connection::execute(
                $conn,
                'UPDATE erp_invoices SET main_tracker_id = ? WHERE erp_invoice_id = ?',
                'ii',
                [$mainTrackerId, $erpInvoiceId]
            );
        }

        // Queue in Process Tracker if Unpaid and no active queue row exists
        if (strcasecmp($status, 'Unpaid') === 0 && $balanceDue > 0.004 && Connection::tableExists($conn, 'process_tracker')) {
            $hasPtErpId = Connection::columnExists($conn, 'process_tracker', 'erp_invoice_id');
            $ptExists = null;
            if ($hasPtErpId) {
                $ptExists = Connection::fetchOne(
                    $conn,
                    'SELECT proc_trackerid, status FROM process_tracker WHERE erp_invoice_id = ? LIMIT 1',
                    'i',
                    [$erpInvoiceId]
                );
            }
            if (!$ptExists && $invNo !== '') {
                $ptExists = Connection::fetchOne(
                    $conn,
                    'SELECT proc_trackerid, status FROM process_tracker WHERE (customer_id = ? OR UPPER(TRIM(pharmacy_name)) = ?) AND UPPER(TRIM(inv_number)) = ? LIMIT 1',
                    'iss',
                    [$custId, $custName, strtoupper($invNo)]
                );
            }

            if (!$ptExists) {
                $email = strtolower(trim((string)($inv['customer_email'] ?? '')));
                $amtStr = number_format($balanceDue, 2, '.', '');
                if ($hasPtErpId) {
                    $ptId = Connection::insert(
                        $conn,
                        "INSERT INTO process_tracker
                            (date, ccdigit, pharmacy_name, customer_id, erp_invoice_id, inv_number, processed_amount, authorization_form, trans_number, status, email, notes)
                         VALUES (?, '', ?, ?, ?, ?, ?, '', 0, 'Pending', ?, 'Queued from OneUp ERP Invoice')",
                        'ssiisss',
                        [$invDate, $custName, $custId, $erpInvoiceId, strtoupper($invNo), $amtStr, $email]
                    );
                } else {
                    $ptId = Connection::insert(
                        $conn,
                        "INSERT INTO process_tracker
                            (date, ccdigit, pharmacy_name, customer_id, inv_number, processed_amount, authorization_form, trans_number, status, email, notes)
                         VALUES (?, '', ?, ?, ?, ?, '', 0, 'Pending', ?, 'Queued from OneUp ERP Invoice')",
                        'ssisss',
                        [$invDate, $custName, $custId, strtoupper($invNo), $amtStr, $email]
                    );
                }
                if ($ptId > 0 && Connection::tableExists($conn, 'process_tracker_logs')) {
                    Connection::execute(
                        $conn,
                        'INSERT INTO process_tracker_logs (proc_trackerid, description) VALUES (?, ?)',
                        'is',
                        [$ptId, strtoupper($actor) . " queued {$invNo} for {$custName} from OneUp ERP ($" . number_format($balanceDue, 2) . ').']
                    );
                }
            }
        }

        return [
            'erp_invoice_id'  => $erpInvoiceId,
            'main_tracker_id' => $mainTrackerId,
            'balance_due'     => $balanceDue,
            'status'          => $status,
        ];
    }

    /**
     * Recalculates total paid (Process Tracker), total credit memos applied, and remaining balance due
     * across both OneUp ERP Invoices and Main Tracker (supporting partial payments & reversals).
     */
    public static function recalculateInvoiceSettlement(
        mysqli $conn,
        ?int $erpInvoiceId = null,
        ?int $trackerId = null,
        ?string $invNo = null,
        ?int $customerId = null,
        string $latestPayMethod = '',
        ?string $latestPayDate = null
    ): array {
        self::ensureAccountingSchema($conn);

        $normInv = strtoupper(trim((string)$invNo));
        $custId = (int)($customerId ?? 0);
        $erpInv = null;
        $mtRow = null;

        if ($erpInvoiceId !== null && $erpInvoiceId > 0 && Connection::tableExists($conn, 'erp_invoices')) {
            $erpInv = Connection::fetchOne($conn, 'SELECT * FROM erp_invoices WHERE erp_invoice_id = ? LIMIT 1', 'i', [$erpInvoiceId]);
        }
        if (!$erpInv && $trackerId !== null && $trackerId > 0 && Connection::tableExists($conn, 'mgp_maintracker')) {
            $mtRow = Connection::fetchOne($conn, 'SELECT * FROM mgp_maintracker WHERE mgptracker_id = ? LIMIT 1', 'i', [$trackerId]);
            if ($mtRow && !empty($mtRow['erp_invoice_id']) && Connection::tableExists($conn, 'erp_invoices')) {
                $erpInv = Connection::fetchOne($conn, 'SELECT * FROM erp_invoices WHERE erp_invoice_id = ? LIMIT 1', 'i', [(int)$mtRow['erp_invoice_id']]);
            }
        }
        if (!$erpInv && $normInv !== '' && Connection::tableExists($conn, 'erp_invoices')) {
            if ($custId > 0) {
                $erpInv = Connection::fetchOne(
                    $conn,
                    'SELECT * FROM erp_invoices WHERE customer_id = ? AND UPPER(TRIM(invoice_no)) = ? LIMIT 1',
                    'is',
                    [$custId, $normInv]
                );
            } else {
                $erpInv = Connection::fetchOne(
                    $conn,
                    'SELECT * FROM erp_invoices WHERE UPPER(TRIM(invoice_no)) = ? LIMIT 1',
                    's',
                    [$normInv]
                );
            }
        }

        if ($erpInv) {
            $erpInvoiceId = (int)$erpInv['erp_invoice_id'];
            if ($custId <= 0) {
                $custId = (int)$erpInv['customer_id'];
            }
            if ($normInv === '') {
                $normInv = strtoupper(trim((string)$erpInv['invoice_no']));
            }
            if (!$mtRow && !empty($erpInv['main_tracker_id'])) {
                $mtRow = Connection::fetchOne($conn, 'SELECT * FROM mgp_maintracker WHERE mgptracker_id = ? LIMIT 1', 'i', [(int)$erpInv['main_tracker_id']]);
            }
        }

        if (!$mtRow && Connection::tableExists($conn, 'mgp_maintracker')) {
            if ($trackerId !== null && $trackerId > 0) {
                $mtRow = Connection::fetchOne($conn, 'SELECT * FROM mgp_maintracker WHERE mgptracker_id = ? LIMIT 1', 'i', [$trackerId]);
            } elseif ($erpInvoiceId !== null && $erpInvoiceId > 0 && Connection::columnExists($conn, 'mgp_maintracker', 'erp_invoice_id')) {
                $mtRow = Connection::fetchOne(
                    $conn,
                    'SELECT * FROM mgp_maintracker WHERE erp_invoice_id = ? AND (is_deleted = 0 OR is_deleted IS NULL) LIMIT 1',
                    'i',
                    [$erpInvoiceId]
                );
            } elseif ($normInv !== '') {
                if ($custId > 0) {
                    $mtRow = Connection::fetchOne(
                        $conn,
                        'SELECT * FROM mgp_maintracker WHERE customerID = ? AND UPPER(TRIM(inv_no)) = ? AND (is_deleted = 0 OR is_deleted IS NULL) ORDER BY mgptracker_id DESC LIMIT 1',
                        'is',
                        [$custId, $normInv]
                    );
                } else {
                    $mtRow = Connection::fetchOne(
                        $conn,
                        'SELECT * FROM mgp_maintracker WHERE UPPER(TRIM(inv_no)) = ? AND (is_deleted = 0 OR is_deleted IS NULL) ORDER BY mgptracker_id DESC LIMIT 1',
                        's',
                        [$normInv]
                    );
                }
            }
        }

        if ($mtRow) {
            $trackerId = (int)$mtRow['mgptracker_id'];
            if ($custId <= 0) {
                $custId = (int)$mtRow['customerID'];
            }
            if ($normInv === '') {
                $normInv = strtoupper(trim((string)$mtRow['inv_no']));
            }
        }

        $custName = '';
        if ($custId > 0) {
            $cRow = Connection::fetchOne($conn, 'SELECT customer_name FROM customer WHERE customer_id = ? LIMIT 1', 'i', [$custId]);
            $custName = strtoupper(trim((string)($cRow['customer_name'] ?? '')));
        } elseif ($mtRow) {
            $custName = strtoupper(trim((string)($mtRow['account_name'] ?? '')));
        }

        // Sum active collected payments from process_tracker
        $paidTotal = 0.0;
        $latestCollectedStatus = '';
        $latestCollectedMethod = trim($latestPayMethod);
        $latestCollectedDate = $latestPayDate;

        if (Connection::tableExists($conn, 'process_tracker')) {
            $hasPtErpId = Connection::columnExists($conn, 'process_tracker', 'erp_invoice_id');
            $hasPtMethod = Connection::columnExists($conn, 'process_tracker', 'payment_method');
            $ptWhere = [];
            $ptTypes = '';
            $ptParams = [];

            if ($erpInvoiceId !== null && $erpInvoiceId > 0 && $hasPtErpId) {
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

            if (!empty($ptWhere)) {
                $ptSql = 'SELECT proc_trackerid, processed_amount, status, date'
                    . ($hasPtMethod ? ', payment_method' : ", '' AS payment_method")
                    . ' FROM process_tracker WHERE (' . implode(' OR ', $ptWhere) . ') ORDER BY date DESC, proc_trackerid DESC';
                foreach (Connection::fetchAll($conn, $ptSql, $ptTypes, $ptParams) as $pt) {
                    $stUpper = strtoupper(trim((string)($pt['status'] ?? '')));
                    if (in_array($stUpper, self::COLLECTED_STATUSES, true)) {
                        $amt = round((float)($pt['processed_amount'] ?? 0), 2);
                        if ($amt > 0) {
                            $paidTotal = round($paidTotal + $amt, 2);
                            if ($latestCollectedStatus === '') {
                                $latestCollectedStatus = $stUpper;
                            }
                            if ($latestCollectedMethod === '' && !empty($pt['payment_method'])) {
                                $latestCollectedMethod = trim((string)$pt['payment_method']);
                            }
                            if ($latestCollectedDate === null && !empty($pt['date'])) {
                                $latestCollectedDate = (string)$pt['date'];
                            }
                        }
                    }
                }
            }
        }

        // Sum non-reversed Credit Memo applications
        $creditApplied = 0.0;
        if (Connection::tableExists($conn, 'erp_credit_memo_applications')) {
            $cmWhere = [];
            $cmTypes = '';
            $cmParams = [];
            if ($erpInvoiceId !== null && $erpInvoiceId > 0) {
                $cmWhere[] = 'erp_invoice_id = ?';
                $cmTypes .= 'i';
                $cmParams[] = $erpInvoiceId;
            }
            if ($trackerId !== null && $trackerId > 0) {
                $cmWhere[] = 'mgptracker_id = ?';
                $cmTypes .= 'i';
                $cmParams[] = $trackerId;
            }
            if (!empty($cmWhere)) {
                $cmSum = Connection::fetchOne(
                    $conn,
                    'SELECT COALESCE(SUM(applied_amount), 0) AS tot FROM erp_credit_memo_applications WHERE is_reversed = 0 AND (' . implode(' OR ', $cmWhere) . ')',
                    $cmTypes,
                    $cmParams
                );
                $creditApplied = round((float)($cmSum['tot'] ?? 0), 2);
            }
        }

        $invTotal = $erpInv
            ? round((float)($erpInv['total_amount'] ?? 0), 2)
            : ($mtRow ? round((float)($mtRow['total_amount'] ?? 0), 2) : 0.0);

        $balanceDue = max(0.0, round($invTotal - $paidTotal - $creditApplied, 2));
        $isFullySettled = ($invTotal > 0.004 && $balanceDue <= 0.004);

        if ($erpInv) {
            $currStatus = (string)($erpInv['status'] ?? 'Unpaid');
            $nextStatus = $currStatus;
            $paidAtSql = 'NULL';
            $paidMethodVal = null;

            if (strcasecmp($currStatus, 'Cancelled') !== 0 && strcasecmp($currStatus, 'Draft') !== 0) {
                if ($isFullySettled) {
                    $nextStatus = 'Paid';
                    $paidAtVal = ($latestCollectedDate && preg_match('/^\d{4}-\d{2}-\d{2}$/', $latestCollectedDate))
                        ? ($latestCollectedDate . ' ' . date('H:i:s'))
                        : date('Y-m-d H:i:s');
                    $paidMethodVal = $latestCollectedMethod !== '' ? $latestCollectedMethod : ($creditApplied > 0 && $paidTotal <= 0 ? 'Credit Memo' : ($erpInv['payment_method'] ?? null));
                    if (Connection::columnExists($conn, 'erp_invoices', 'amount_paid')) {
                        Connection::execute(
                            $conn,
                            'UPDATE erp_invoices SET amount_paid = ?, credit_applied = ?, balance_due = ?, status = ?, payment_method = ?, paid_at = COALESCE(paid_at, ?) WHERE erp_invoice_id = ?',
                            'dddsssi',
                            [$paidTotal, $creditApplied, $balanceDue, $nextStatus, $paidMethodVal, $paidAtVal, $erpInvoiceId]
                        );
                    } else {
                        Connection::execute($conn, 'UPDATE erp_invoices SET status = ? WHERE erp_invoice_id = ?', 'si', [$nextStatus, $erpInvoiceId]);
                    }
                } else {
                    $nextStatus = 'Unpaid';
                    if (Connection::columnExists($conn, 'erp_invoices', 'amount_paid')) {
                        Connection::execute(
                            $conn,
                            'UPDATE erp_invoices SET amount_paid = ?, credit_applied = ?, balance_due = ?, status = ?, payment_method = NULL, paid_at = NULL WHERE erp_invoice_id = ?',
                            'dddsi',
                            [$paidTotal, $creditApplied, $balanceDue, $nextStatus, $erpInvoiceId]
                        );
                    } else {
                        Connection::execute($conn, 'UPDATE erp_invoices SET status = ? WHERE erp_invoice_id = ?', 'si', [$nextStatus, $erpInvoiceId]);
                    }
                }
            }
        }

        if ($mtRow) {
            $currMtStatus = strtoupper(trim((string)($mtRow['payment_status'] ?? '')));
            if ($currMtStatus !== 'CANCELLED') {
                if ($isFullySettled) {
                    $nextMtStatus = $latestCollectedStatus !== '' ? $latestCollectedStatus : 'PAID IN ONE UP';
                } elseif ($paidTotal > 0.004 || $creditApplied > 0.004) {
                    $nextMtStatus = 'PARTIAL';
                } else {
                    $nextMtStatus = 'PENDING';
                }
                if (Connection::columnExists($conn, 'mgp_maintracker', 'balance_due')) {
                    Connection::execute(
                        $conn,
                        'UPDATE mgp_maintracker SET amount_paid = ?, credit_applied = ?, balance_due = ?, payment_status = ? WHERE mgptracker_id = ?',
                        'dddsi',
                        [$paidTotal, $creditApplied, $balanceDue, $nextMtStatus, $trackerId]
                    );
                } else {
                    Connection::execute(
                        $conn,
                        'UPDATE mgp_maintracker SET payment_status = ? WHERE mgptracker_id = ?',
                        'si',
                        [$nextMtStatus, $trackerId]
                    );
                }
            }
        }

        // Update legacy invoice status safely scoped to customer when available
        if ($normInv !== '' && Connection::tableExists($conn, 'invoice')) {
            $legacyStatus = ($isFullySettled)
                ? ($latestCollectedStatus !== '' ? $latestCollectedStatus : 'PAID IN ONE UP')
                : 'UNPAID';
            if ($custId > 0) {
                Connection::execute(
                    $conn,
                    "UPDATE invoice SET status = ? WHERE (customerID = ? OR customerID = 0) AND UPPER(TRIM(invoice_no)) = ? AND UPPER(COALESCE(status,'')) != 'CANCELLED'",
                    'sis',
                    [$legacyStatus, $custId, $normInv]
                );
            } else {
                Connection::execute(
                    $conn,
                    "UPDATE invoice SET status = ? WHERE UPPER(TRIM(invoice_no)) = ? AND UPPER(COALESCE(status,'')) != 'CANCELLED'",
                    'ss',
                    [$legacyStatus, $normInv]
                );
            }
        }

        // Keep open pending Process Tracker queue row amount in sync with remaining balance
        if ($erpInvoiceId !== null && $erpInvoiceId > 0 && Connection::tableExists($conn, 'process_tracker') && Connection::columnExists($conn, 'process_tracker', 'erp_invoice_id')) {
            $balStr = number_format($balanceDue, 2, '.', '');
            Connection::execute(
                $conn,
                "UPDATE process_tracker
                 SET processed_amount = ?
                 WHERE erp_invoice_id = ?
                   AND LOWER(TRIM(COALESCE(status, ''))) IN ('', 'pending', 'unpaid')",
                'si',
                [$balStr, $erpInvoiceId]
            );
        }

        return [
            'erp_invoice_id'  => $erpInvoiceId,
            'main_tracker_id' => $trackerId,
            'total_amount'    => $invTotal,
            'amount_paid'     => $paidTotal,
            'credit_applied'  => $creditApplied,
            'balance_due'     => $balanceDue,
            'status'          => $isFullySettled ? 'Paid' : 'Unpaid',
        ];
    }

    /**
     * Cancels an ERP Invoice and cascades Cancelled to source Sales Order, Main Tracker & pending Process Tracker rows.
     */
    public static function syncInvoiceCancellation(mysqli $conn, int $erpInvoiceId, string $reason, array $actor): array
    {
        self::ensureAccountingSchema($conn);
        $cleanReason = trim($reason);
        if ($erpInvoiceId <= 0) {
            throw new \InvalidArgumentException('Invalid Invoice ID.');
        }
        if ($cleanReason === '') {
            throw new \InvalidArgumentException('Cancellation reason is required.');
        }

        $inv = Connection::fetchOne(
            $conn,
            "SELECT i.*, COALESCE(c.customer_name, 'Unknown') AS customer_name
             FROM erp_invoices i
             LEFT JOIN customer c ON c.customer_id = i.customer_id
             WHERE i.erp_invoice_id = ? LIMIT 1",
            'i',
            [$erpInvoiceId]
        );
        if (!$inv) {
            throw new \RuntimeException('Invoice not found.', 404);
        }
        if (strcasecmp((string)$inv['status'], 'Cancelled') === 0) {
            throw new \RuntimeException('Invoice is already cancelled.', 409);
        }

        $paid = round((float)($inv['amount_paid'] ?? 0), 2);
        $cred = round((float)($inv['credit_applied'] ?? 0), 2);
        if ($paid > 0.004 || strcasecmp((string)$inv['status'], 'Paid') === 0) {
            throw new \RuntimeException('Cannot cancel a Paid invoice. Revert the payment to Unpaid in Process Tracker first.', 409);
        }
        if ($cred > 0.004) {
            throw new \RuntimeException('Please reverse applied Credit Memos on this invoice before cancelling.', 409);
        }

        $userId = (int)($actor['id'] ?? $_SESSION['user_id'] ?? 0);
        $actorName = (string)($actor['name'] ?? $_SESSION['full_name'] ?? $_SESSION['username'] ?? 'User');
        $invNo = (string)$inv['invoice_no'];
        $custId = (int)$inv['customer_id'];
        $custName = strtoupper(trim((string)$inv['customer_name']));
        $soId = (int)($inv['source_so_id'] ?? 0);

        $conn->begin_transaction();
        try {
            Connection::execute(
                $conn,
                "UPDATE erp_invoices
                 SET status = 'Cancelled', balance_due = 0.00, cancelled_by = ?, cancelled_by_name = ?, cancelled_at = NOW(), cancellation_reason = ?
                 WHERE erp_invoice_id = ?",
                'issi',
                [$userId, $actorName, $cleanReason, $erpInvoiceId]
            );

            if ($soId > 0) {
                Connection::execute(
                    $conn,
                    "UPDATE erp_sales_orders
                     SET status = 'Cancelled',
                         cancel_request_status = CASE WHEN cancel_request_status = 'Pending' THEN 'Approved' ELSE cancel_request_status END,
                         cancelled_by = ?, cancelled_by_name = ?, cancelled_at = NOW(), cancellation_reason = ?
                     WHERE so_header_id = ?",
                    'issi',
                    [$userId, $actorName, $cleanReason, $soId]
                );
            }

            // Update Main Tracker
            $mtWhere = Connection::columnExists($conn, 'mgp_maintracker', 'erp_invoice_id')
                ? "(erp_invoice_id = ? OR (customerID = ? AND UPPER(TRIM(inv_no)) = ?))"
                : "(customerID = ? AND UPPER(TRIM(inv_no)) = ?)";
            $mtTypes = Connection::columnExists($conn, 'mgp_maintracker', 'erp_invoice_id') ? 'iis' : 'is';
            $mtParams = Connection::columnExists($conn, 'mgp_maintracker', 'erp_invoice_id')
                ? [$erpInvoiceId, $custId, strtoupper($invNo)]
                : [$custId, strtoupper($invNo)];
            $mtRows = Connection::fetchAll($conn, "SELECT mgptracker_id, payment_status FROM mgp_maintracker WHERE {$mtWhere} AND (is_deleted = 0 OR is_deleted IS NULL)", $mtTypes, $mtParams);
            foreach ($mtRows as $mr) {
                if (Connection::columnExists($conn, 'mgp_maintracker', 'balance_due')) {
                    Connection::execute(
                        $conn,
                        "UPDATE mgp_maintracker SET payment_status = 'CANCELLED', balance_due = 0.00 WHERE mgptracker_id = ?",
                        'i',
                        [(int)$mr['mgptracker_id']]
                    );
                } else {
                    Connection::execute(
                        $conn,
                        "UPDATE mgp_maintracker SET payment_status = 'CANCELLED' WHERE mgptracker_id = ?",
                        'i',
                        [(int)$mr['mgptracker_id']]
                    );
                }
                if (Connection::tableExists($conn, 'mgptracker_logs')) {
                    Connection::execute(
                        $conn,
                        'INSERT INTO mgptracker_logs (mgptracker_id, description) VALUES (?, ?)',
                        'is',
                        [(int)$mr['mgptracker_id'], strtoupper($actorName) . " CANCELLED INVOICE {$invNo}: {$cleanReason}"]
                    );
                }
            }

            // Update pending Process Tracker items
            if (Connection::tableExists($conn, 'process_tracker')) {
                $ptWhere = Connection::columnExists($conn, 'process_tracker', 'erp_invoice_id')
                    ? "(erp_invoice_id = ? OR ((customer_id = ? OR UPPER(TRIM(pharmacy_name)) = ?) AND UPPER(TRIM(inv_number)) = ?))"
                    : "((customer_id = ? OR UPPER(TRIM(pharmacy_name)) = ?) AND UPPER(TRIM(inv_number)) = ?)";
                $ptTypes = Connection::columnExists($conn, 'process_tracker', 'erp_invoice_id') ? 'iiss' : 'iss';
                $ptParams = Connection::columnExists($conn, 'process_tracker', 'erp_invoice_id')
                    ? [$erpInvoiceId, $custId, $custName, strtoupper($invNo)]
                    : [$custId, $custName, strtoupper($invNo)];
                $ptRows = Connection::fetchAll(
                    $conn,
                    "SELECT proc_trackerid, status FROM process_tracker WHERE {$ptWhere} AND UPPER(TRIM(COALESCE(status, ''))) IN ('', 'PENDING', 'UNPAID', 'PAST DUE', 'TO PROCESS')",
                    $ptTypes,
                    $ptParams
                );
                foreach ($ptRows as $pr) {
                    Connection::execute(
                        $conn,
                        "UPDATE process_tracker SET status = 'Cancelled', revert_reason = ? WHERE proc_trackerid = ?",
                        'si',
                        [mb_substr($cleanReason, 0, 255), (int)$pr['proc_trackerid']]
                    );
                    if (Connection::tableExists($conn, 'process_tracker_logs')) {
                        Connection::execute(
                            $conn,
                            'INSERT INTO process_tracker_logs (proc_trackerid, description) VALUES (?, ?)',
                            'is',
                            [(int)$pr['proc_trackerid'], strtoupper($actorName) . " cancelled {$invNo}: {$cleanReason}"]
                        );
                    }
                }
            }

            $conn->commit();
        } catch (\Throwable $e) {
            $conn->rollback();
            throw $e;
        }

        AuditLogService::writeActivity(
            $conn,
            "{$actorName} cancelled Invoice {$invNo}" . ($soId > 0 ? " and linked Sales Order {$inv['source_so_code']}" : '') . ". Reason: {$cleanReason}",
            'Invoice'
        );

        AuditLogService::notifyRoles(
            $conn,
            ['ADMIN', 'ACCOUNTING', 'ADMIN_SALES'],
            'invoice_cancelled',
            "Invoice {$invNo} Cancelled",
            "{$actorName} cancelled {$invNo} ({$inv['customer_name']}). Reason: {$cleanReason}",
            '/erp?view=invoices',
            $actorName
        );

        if ($soId > 0) {
            $soOwner = Connection::fetchOne($conn, 'SELECT submitted_by, created_by FROM erp_sales_orders WHERE so_header_id = ? LIMIT 1', 'i', [$soId]);
            $targetUid = (int)($soOwner['submitted_by'] ?? $soOwner['created_by'] ?? 0);
            if ($targetUid > 0) {
                AuditLogService::createNotification(
                    $conn,
                    $targetUid,
                    'so_cancelled',
                    "Sales Order {$inv['source_so_code']} Cancelled",
                    "{$actorName} cancelled Invoice {$invNo} and linked Sales Order {$inv['source_so_code']}. Reason: {$cleanReason}",
                    '/erp?view=sales_orders',
                    $actorName
                );
            }
        }

        return ['erp_invoice_id' => $erpInvoiceId, 'status' => 'Cancelled'];
    }
}
