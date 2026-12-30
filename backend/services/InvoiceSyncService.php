<?php

namespace Mdash\Services;

use Mdash\Access\RoleGuard;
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
    ];

    public const PAID_TRIGGER_STATUSES = [
        'PAID',
        'PAID IN ONE UP',
        'WEBSITE PAID',
        'PAYLINK PAID',
    ];

    /**
     * Checks whether a payment/tracker status asserts that payment was collected or verified Paid.
     */
    public static function isPaidOrCollectedStatus(string $status): bool
    {
        $upper = strtoupper(trim($status));
        if ($upper === '') {
            return false;
        }
        if (in_array($upper, self::COLLECTED_STATUSES, true)) {
            return true;
        }
        if (in_array($upper, ['COLLECTED', 'SUCCESS'], true)) {
            return true;
        }
        return (bool)preg_match('/\bPAID\b/i', $upper);
    }

    /**
     * Alias used across Main Tracker / Legacy Invoice endpoints to identify Paid / Collected statuses.
     */
    public static function isTrackerPaidStatus(string $status): bool
    {
        return self::isPaidOrCollectedStatus($status);
    }

    /**
     * Normalizes legacy equivalent aliases (such as PAID IN ONE UP) to canonical PAID.
     */
    public static function canonicalizePaidAlias(string $status): string
    {
        $clean = trim($status);
        if (strtoupper($clean) === 'PAID IN ONE UP') {
            return 'PAID';
        }
        return $clean;
    }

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

        Connection::runSchemaOnce($conn, 'schema_v_accounting_sync', '1', static function (mysqli $db): void {
            if (!Connection::tableExists($db, 'erp_invoices')) {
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
                ADD COLUMN IF NOT EXISTS `payment_verified_by` INT NULL AFTER `paid_at`,
                ADD COLUMN IF NOT EXISTS `payment_verified_by_name` VARCHAR(150) NULL AFTER `payment_verified_by`,
                ADD COLUMN IF NOT EXISTS `payment_verified_at` DATETIME NULL AFTER `payment_verified_by_name`,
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

            $needsMigration = !Connection::columnExists($db, 'erp_invoices', 'balance_due')
                || !Connection::columnExists($db, 'erp_invoices', 'main_tracker_id')
                || (Connection::tableExists($db, 'mgp_maintracker') && !Connection::columnExists($db, 'mgp_maintracker', 'erp_invoice_id'))
                || !Connection::tableExists($db, 'erp_credit_memo_applications')
                || !Connection::tableExists($db, 'erp_expenses')
                || !Connection::tableExists($db, 'erp_cash_adjustments')
                || !Connection::columnExists($db, 'erp_receiving_notes', 'payment_status')
                || !Connection::columnExists($db, 'products', 'unit_cost');

            if ($needsMigration) {
                foreach ($ddlStatements as $sql) {
                    try {
                        @$db->query($sql);
                    } catch (\Throwable $e) {
                        // Skip gracefully if DB role lacks DDL privilege
                    }
                }
            }
        });

        Connection::runSchemaOnce($conn, 'data_v_normalize_paid_in_one_up', '1', static function (mysqli $db): void {
            $targets = [
                ['mgp_maintracker', 'payment_status'],
                ['process_tracker', 'status'],
                ['invoice', 'status'],
                ['sales_order', 'payment_status'],
                ['transaction', 'trans_status'],
                ['payment_charge_logs', 'status'],
            ];
            foreach ($targets as [$tbl, $col]) {
                if (!Connection::tableExists($db, $tbl) || !Connection::columnExists($db, $tbl, $col)) {
                    continue;
                }
                try {
                    @$db->query(
                        "UPDATE `{$tbl}` SET `{$col}` = 'PAID' WHERE UPPER(TRIM(COALESCE(`{$col}`, ''))) = 'PAID IN ONE UP'"
                    );
                } catch (\Throwable $e) {
                    // Skip gracefully if DB role lacks UPDATE privilege
                }
            }
        });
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
        $hasAmountPaidCol = Connection::columnExists($conn, 'erp_invoices', 'amount_paid');
        $amountPaid = $hasAmountPaidCol ? round((float)($inv['amount_paid'] ?? 0), 2) : (strcasecmp($status, 'Paid') === 0 ? $totalAmount : 0.0);
        $creditApplied = Connection::columnExists($conn, 'erp_invoices', 'credit_applied') ? round((float)($inv['credit_applied'] ?? 0), 2) : 0.0;
        if (strcasecmp($status, 'Paid') === 0 && $totalAmount > 0.004 && ($amountPaid + $creditApplied) <= 0.004) {
            $amountPaid = $totalAmount;
        }
        $balanceDue = (strcasecmp($status, 'Cancelled') === 0 || strcasecmp($status, 'Paid') === 0)
            ? 0.0
            : max(0.0, round($totalAmount - $amountPaid - $creditApplied, 2));

        if (Connection::columnExists($conn, 'erp_invoices', 'balance_due')) {
            if ($hasAmountPaidCol && strcasecmp($status, 'Paid') === 0) {
                Connection::execute(
                    $conn,
                    'UPDATE erp_invoices SET amount_paid = ?, balance_due = ?, paid_at = COALESCE(paid_at, NOW()) WHERE erp_invoice_id = ?',
                    'ddi',
                    [$amountPaid, $balanceDue, $erpInvoiceId]
                );
            } else {
                Connection::execute(
                    $conn,
                    'UPDATE erp_invoices SET balance_due = ? WHERE erp_invoice_id = ?',
                    'di',
                    [$balanceDue, $erpInvoiceId]
                );
            }
        }

        if (strcasecmp($status, 'Draft') === 0) {
            // If this invoice was previously synced to Main Tracker and moved back to Draft, reflect that status without creating a new row
            $existingDraftMtId = Connection::columnExists($conn, 'erp_invoices', 'main_tracker_id')
                ? (int)($inv['main_tracker_id'] ?? 0)
                : 0;
            if ($existingDraftMtId > 0 && Connection::tableExists($conn, 'mgp_maintracker')) {
                $currMtDraft = Connection::fetchOne(
                    $conn,
                    'SELECT payment_status FROM mgp_maintracker WHERE mgptracker_id = ? AND (is_deleted = 0 OR is_deleted IS NULL) LIMIT 1',
                    'i',
                    [$existingDraftMtId]
                );
                if ($currMtDraft) {
                    $oldMtStat = strtoupper(trim((string)($currMtDraft['payment_status'] ?? '')));
                    if ($oldMtStat !== 'DRAFT') {
                        Connection::execute(
                            $conn,
                            "UPDATE mgp_maintracker SET payment_status = 'DRAFT' WHERE mgptracker_id = ?",
                            'i',
                            [$existingDraftMtId]
                        );
                        if (Connection::tableExists($conn, 'mgptracker_logs')) {
                            $draftActor = strtoupper((string)($_SESSION['full_name'] ?? $_SESSION['username'] ?? 'ONEUP ERP'));
                            $draftInvNo = strtoupper(trim((string)($inv['invoice_no'] ?? '')));
                            Connection::execute(
                                $conn,
                                'INSERT INTO mgptracker_logs (mgptracker_id, description) VALUES (?, ?)',
                                'is',
                                [$existingDraftMtId, "{$draftActor} UPDATED INVOICE {$draftInvNo}: Payment Status from " . ($oldMtStat ?: 'N/A') . ' to DRAFT (synced from OneUp ERP)']
                            );
                        }
                    }
                }
            }
            return ['erp_invoice_id' => $erpInvoiceId, 'main_tracker_id' => $existingDraftMtId > 0 ? $existingDraftMtId : null, 'status' => $status];
        }

        $invNo = trim((string)($inv['invoice_no'] ?? ''));
        $normInvNoKey = ErpInvoiceService::normalizeInvoiceNoKey($invNo);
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
        } elseif (strcasecmp($status, 'Paid') === 0 && $balanceDue <= 0.004) {
            $mtStatus = 'PAID';
        } elseif ($amountPaid > 0.004 || $creditApplied > 0.004) {
            $mtStatus = 'PARTIAL';
        }

        $actor = (string)($_SESSION['username'] ?? $_SESSION['full_name'] ?? 'OneUp ERP');
        $actorUpper = strtoupper((string)($_SESSION['full_name'] ?? $_SESSION['username'] ?? 'ONEUP ERP'));
        $mainTrackerId = Connection::columnExists($conn, 'erp_invoices', 'main_tracker_id')
            ? (int)($inv['main_tracker_id'] ?? 0)
            : 0;

        $hasMtErpId = Connection::columnExists($conn, 'mgp_maintracker', 'erp_invoice_id');
        if ($mainTrackerId <= 0 && $hasMtErpId) {
            $existing = Connection::fetchOne(
                $conn,
                'SELECT mgptracker_id, payment_status FROM mgp_maintracker WHERE erp_invoice_id = ? AND (is_deleted = 0 OR is_deleted IS NULL) ORDER BY mgptracker_id DESC LIMIT 1',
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
                   AND (UPPER(TRIM(inv_no)) = ? OR REPLACE(UPPER(TRIM(LEADING '#' FROM TRIM(inv_no))), ' ', '') = ?)
                   AND (is_deleted = 0 OR is_deleted IS NULL)
                 ORDER BY mgptracker_id DESC LIMIT 1",
                'isss',
                [$custId, $custName, strtoupper($invNo), $normInvNoKey]
            );
            if ($existing) {
                $mainTrackerId = (int)$existing['mgptracker_id'];
            }
        }

        $hasMtBalCols = Connection::columnExists($conn, 'mgp_maintracker', 'balance_due');
        $hasMtTermsCols = Connection::columnExists($conn, 'mgp_maintracker', 'terms_days_applied');
        $hasMtLogs = Connection::tableExists($conn, 'mgptracker_logs');

        if ($mainTrackerId > 0) {
            $currMt = Connection::fetchOne($conn, 'SELECT payment_status FROM mgp_maintracker WHERE mgptracker_id = ? LIMIT 1', 'i', [$mainTrackerId]);
            $currPayStat = strtoupper(trim((string)($currMt['payment_status'] ?? '')));
            if ($mtStatus === 'PAID' && in_array($currPayStat, self::PAID_TRIGGER_STATUSES, true)) {
                $mtStatus = strtoupper(self::canonicalizePaidAlias($currPayStat));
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

            if ($hasMtLogs && $currPayStat !== strtoupper($mtStatus)) {
                Connection::execute(
                    $conn,
                    'INSERT INTO mgptracker_logs (mgptracker_id, description) VALUES (?, ?)',
                    'is',
                    [
                        $mainTrackerId,
                        "{$actorUpper} UPDATED INVOICE " . strtoupper($invNo) . ': Payment Status from ' . ($currPayStat ?: 'N/A') . " to {$mtStatus} (synced from OneUp ERP)",
                    ]
                );
            }

            // Keep any duplicate active tracker rows linked to this same ERP invoice in sync
            if ($hasMtErpId) {
                $dupTrackers = Connection::fetchAll(
                    $conn,
                    'SELECT mgptracker_id, payment_status FROM mgp_maintracker WHERE erp_invoice_id = ? AND mgptracker_id <> ? AND (is_deleted = 0 OR is_deleted IS NULL)',
                    'ii',
                    [$erpInvoiceId, $mainTrackerId]
                );
                foreach ($dupTrackers as $dt) {
                    $dupMtId = (int)$dt['mgptracker_id'];
                    $dupOldStat = strtoupper(trim((string)($dt['payment_status'] ?? '')));
                    $dupNextStat = ($mtStatus === 'PAID' && in_array($dupOldStat, self::PAID_TRIGGER_STATUSES, true))
                        ? strtoupper(self::canonicalizePaidAlias($dupOldStat))
                        : $mtStatus;
                    if ($hasMtBalCols) {
                        Connection::execute(
                            $conn,
                            'UPDATE mgp_maintracker SET amount_paid = ?, credit_applied = ?, balance_due = ?, payment_status = ? WHERE mgptracker_id = ?',
                            'dddsi',
                            [$amountPaid, $creditApplied, $balanceDue, $dupNextStat, $dupMtId]
                        );
                    } else {
                        Connection::execute(
                            $conn,
                            'UPDATE mgp_maintracker SET payment_status = ? WHERE mgptracker_id = ?',
                            'si',
                            [$dupNextStat, $dupMtId]
                        );
                    }
                    if ($hasMtLogs && $dupOldStat !== strtoupper($dupNextStat)) {
                        Connection::execute(
                            $conn,
                            'INSERT INTO mgptracker_logs (mgptracker_id, description) VALUES (?, ?)',
                            'is',
                            [
                                $dupMtId,
                                "{$actorUpper} UPDATED INVOICE " . strtoupper($invNo) . ': Payment Status from ' . ($dupOldStat ?: 'N/A') . " to {$dupNextStat} (synced from OneUp ERP)",
                            ]
                        );
                    }
                }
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
            } else {
                // Keep existing open queue row amount aligned with current balance due
                $ptOpenStatus = strtoupper(trim((string)($ptExists['status'] ?? '')));
                if (in_array($ptOpenStatus, ['', 'PENDING', 'UNPAID', 'TO PROCESS'], true)) {
                    Connection::execute(
                        $conn,
                        'UPDATE process_tracker SET processed_amount = ? WHERE proc_trackerid = ?',
                        'si',
                        [number_format($balanceDue, 2, '.', ''), (int)$ptExists['proc_trackerid']]
                    );
                }
            }
        } elseif (strcasecmp($status, 'Paid') === 0 && Connection::tableExists($conn, 'process_tracker')) {
            self::ensurePaidProcessTrackerCoverage($conn, $erpInvoiceId, [
                'source'         => 'OneUp ERP Invoice',
                'payment_method' => (string)($inv['payment_method'] ?? ''),
                'actor_name'     => (string)($_SESSION['full_name'] ?? $_SESSION['username'] ?? 'OneUp ERP'),
                'actor_id'       => (int)($_SESSION['user_id'] ?? 0),
            ]);
        }

        // Keep legacy `invoice` table status aligned with OneUp ERP
        if ($normInvNoKey !== '' && Connection::tableExists($conn, 'invoice')) {
            $legacyNextStatus = strcasecmp($status, 'Cancelled') === 0
                ? 'CANCELLED'
                : (strcasecmp($status, 'Paid') === 0 ? $mtStatus : 'UNPAID');
            if ($custId > 0) {
                Connection::execute(
                    $conn,
                    "UPDATE invoice SET status = ?
                     WHERE (customerID = ? OR customerID = 0)
                       AND (UPPER(TRIM(invoice_no)) = ? OR REPLACE(UPPER(TRIM(LEADING '#' FROM TRIM(invoice_no))), ' ', '') = ?)
                       AND (is_deleted = 0 OR is_deleted IS NULL)",
                    'siss',
                    [$legacyNextStatus, $custId, strtoupper($invNo), $normInvNoKey]
                );
            } else {
                Connection::execute(
                    $conn,
                    "UPDATE invoice SET status = ?
                     WHERE (UPPER(TRIM(invoice_no)) = ? OR REPLACE(UPPER(TRIM(LEADING '#' FROM TRIM(invoice_no))), ' ', '') = ?)
                       AND (is_deleted = 0 OR is_deleted IS NULL)",
                    'sss',
                    [$legacyNextStatus, strtoupper($invNo), $normInvNoKey]
                );
            }
        }

        return [
            'erp_invoice_id'  => $erpInvoiceId,
            'main_tracker_id' => $mainTrackerId,
            'balance_due'     => $balanceDue,
            'status'          => $status,
            'tracker_status'  => $mtStatus,
        ];
    }

    /**
     * Ensures a Paid ERP invoice has matching collected coverage in `process_tracker`
     * (accounting for already-collected rows and active credit memos) so Aging Report
     * never shows UNPAID/PAST DUE for a Paid invoice and never double-counts partial payments.
     */
    public static function ensurePaidProcessTrackerCoverage(mysqli $conn, int $erpInvoiceId, array $context = []): array
    {
        if ($erpInvoiceId <= 0 || !Connection::tableExists($conn, 'erp_invoices') || !Connection::tableExists($conn, 'process_tracker')) {
            return ['action' => 'skipped_unavailable', 'cash_delta' => 0.0, 'proc_trackerid' => null];
        }

        $inv = Connection::fetchOne(
            $conn,
            "SELECT i.*,
                    COALESCE(c.customer_name, '') AS customer_name,
                    COALESCE(c.customer_email, '') AS customer_email
             FROM erp_invoices i
             LEFT JOIN customer c ON c.customer_id = i.customer_id
             WHERE i.erp_invoice_id = ? LIMIT 1",
            'i',
            [$erpInvoiceId]
        );
        if (!$inv || strcasecmp((string)($inv['status'] ?? ''), 'Paid') !== 0) {
            return ['action' => 'skipped_not_paid', 'cash_delta' => 0.0, 'proc_trackerid' => null];
        }

        $totalAmount = max(0.0, round((float)($inv['total_amount'] ?? 0), 2));
        if ($totalAmount <= 0.004) {
            return ['action' => 'skipped_zero_total', 'cash_delta' => 0.0, 'proc_trackerid' => null];
        }

        $invNo = trim((string)($inv['invoice_no'] ?? ''));
        $invNoUpper = strtoupper($invNo);
        $invNormCompact = str_replace([' ', '-'], '', strtoupper(ltrim($invNo, "# \t")));
        $custId = (int)($inv['customer_id'] ?? 0);
        $custName = strtoupper(trim((string)($inv['customer_name'] ?? '')));
        if ($custName === '' && !empty($inv['main_tracker_id']) && Connection::tableExists($conn, 'mgp_maintracker')) {
            $mtNameRow = Connection::fetchOne(
                $conn,
                'SELECT account_name FROM mgp_maintracker WHERE mgptracker_id = ? LIMIT 1',
                'i',
                [(int)$inv['main_tracker_id']]
            );
            $custName = strtoupper(trim((string)($mtNameRow['account_name'] ?? '')));
        }
        $custEmail = strtolower(trim((string)($inv['customer_email'] ?? '')));

        // Sum non-reversed Credit Memo applications (use the higher of live ledger vs stored column to prevent fake cash rows)
        $colCredit = Connection::columnExists($conn, 'erp_invoices', 'credit_applied')
            ? max(0.0, round((float)($inv['credit_applied'] ?? 0), 2))
            : 0.0;
        $liveCredit = 0.0;
        if (Connection::tableExists($conn, 'erp_credit_memo_applications')) {
            $cmWhere = ['erp_invoice_id = ?'];
            $cmTypes = 'i';
            $cmParams = [$erpInvoiceId];
            $mtId = (int)($inv['main_tracker_id'] ?? 0);
            if ($mtId > 0) {
                $cmWhere[] = 'mgptracker_id = ?';
                $cmTypes .= 'i';
                $cmParams[] = $mtId;
            }
            $cmSum = Connection::fetchOne(
                $conn,
                'SELECT COALESCE(SUM(applied_amount), 0) AS tot FROM erp_credit_memo_applications WHERE is_reversed = 0 AND (' . implode(' OR ', $cmWhere) . ')',
                $cmTypes,
                $cmParams
            );
            $liveCredit = max(0.0, round((float)($cmSum['tot'] ?? 0), 2));
        }
        $creditApplied = max($colCredit, $liveCredit);
        $targetCashPaid = max(0.0, round($totalAmount - $creditApplied, 2));

        $hasPtErpId = Connection::columnExists($conn, 'process_tracker', 'erp_invoice_id');
        $hasPtMethod = Connection::columnExists($conn, 'process_tracker', 'payment_method');
        $hasPtIdem = Connection::columnExists($conn, 'process_tracker', 'idempotency_key');
        $hasPtChargedBy = Connection::columnExists($conn, 'process_tracker', 'charged_by')
            && Connection::columnExists($conn, 'process_tracker', 'charged_by_name');

        // Match existing process_tracker rows by erp_invoice_id OR normalized (customer/pharmacy, inv_number)
        $ptWhere = [];
        $ptTypes = '';
        $ptParams = [];
        if ($hasPtErpId) {
            $ptWhere[] = 'erp_invoice_id = ?';
            $ptTypes .= 'i';
            $ptParams[] = $erpInvoiceId;
        }
        if ($invNormCompact !== '') {
            $invExpr = "REPLACE(REPLACE(UPPER(TRIM(LEADING '#' FROM TRIM(COALESCE(inv_number, '')))), ' ', ''), '-', '') = ?";
            if ($custId > 0 && $custName !== '') {
                $ptWhere[] = "((customer_id = ? OR UPPER(TRIM(COALESCE(pharmacy_name, ''))) = ?) AND {$invExpr})";
                $ptTypes .= 'iss';
                array_push($ptParams, $custId, $custName, $invNormCompact);
            } elseif ($custId > 0) {
                $ptWhere[] = "(customer_id = ? AND {$invExpr})";
                $ptTypes .= 'is';
                array_push($ptParams, $custId, $invNormCompact);
            } elseif ($custName !== '') {
                $ptWhere[] = "(UPPER(TRIM(COALESCE(pharmacy_name, ''))) = ? AND {$invExpr})";
                $ptTypes .= 'ss';
                array_push($ptParams, $custName, $invNormCompact);
            } else {
                $ptWhere[] = $invExpr;
                $ptTypes .= 's';
                $ptParams[] = $invNormCompact;
            }
        }

        $ptRows = [];
        if (!empty($ptWhere)) {
            $ptCols = 'proc_trackerid, customer_id, pharmacy_name, inv_number, processed_amount, status, notes'
                . ($hasPtErpId ? ', erp_invoice_id' : ', NULL AS erp_invoice_id')
                . ($hasPtMethod ? ', payment_method' : ", '' AS payment_method");
            $ptRows = Connection::fetchAll(
                $conn,
                "SELECT {$ptCols} FROM process_tracker WHERE (" . implode(' OR ', $ptWhere) . ') ORDER BY proc_trackerid ASC',
                $ptTypes,
                $ptParams
            );
        }

        $paidViaPt = 0.0;
        $openPtRows = [];
        foreach ($ptRows as $pr) {
            $stUpper = strtoupper(trim((string)($pr['status'] ?? '')));
            if (in_array($stUpper, self::COLLECTED_STATUSES, true)) {
                $amt = round((float)($pr['processed_amount'] ?? 0), 2);
                if ($amt > 0.0) {
                    $paidViaPt = round($paidViaPt + $amt, 2);
                }
            } elseif (in_array($stUpper, ['', 'PENDING', 'UNPAID', 'TO PROCESS'], true)) {
                $openPtRows[] = $pr;
            }
        }

        $cashDelta = max(0.0, round($targetCashPaid - $paidViaPt, 2));
        if ($cashDelta <= 0.004) {
            return [
                'action'         => 'already_covered',
                'cash_delta'     => 0.0,
                'paid_via_pt'    => $paidViaPt,
                'credit_applied' => $creditApplied,
                'proc_trackerid' => null,
            ];
        }

        // Resolve honest payment date: explicit context -> paid_at date -> today in America/New_York
        $payDate = '';
        $ctxDate = trim((string)($context['payment_date'] ?? ''));
        if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $ctxDate) && $ctxDate !== '0000-00-00') {
            $payDate = $ctxDate;
        } elseif (!empty($inv['paid_at']) && preg_match('/^(\d{4}-\d{2}-\d{2})/', trim((string)$inv['paid_at']), $dm) && $dm[1] !== '0000-00-00') {
            $payDate = $dm[1];
        } else {
            $payDate = (new \DateTimeImmutable('now', new \DateTimeZone('America/New_York')))->format('Y-m-d');
        }

        $sourceLabel = trim((string)($context['source'] ?? 'OneUp ERP Invoice')) ?: 'OneUp ERP Invoice';
        $payMethod = trim((string)($context['payment_method'] ?? ($inv['payment_method'] ?? '')));
        $actorName = trim((string)($context['actor_name'] ?? ($_SESSION['full_name'] ?? $_SESSION['username'] ?? 'System'))) ?: 'System';
        $actorUpper = strtoupper($actorName);
        $actorId = (int)($context['actor_id'] ?? ($_SESSION['user_id'] ?? 0));
        $syncNote = "Auto-synced Paid from {$sourceLabel}" . ($payMethod !== '' ? " ({$payMethod})" : '');
        $cashStr = number_format($cashDelta, 2, '.', '');
        $custIdParam = $custId > 0 ? $custId : null;

        // If an open queue row exists, settle ONLY the first open row with the uncovered $cashDelta (never double-count)
        if (!empty($openPtRows)) {
            $opr = $openPtRows[0];
            $oprId = (int)$opr['proc_trackerid'];
            $existingNotes = trim((string)($opr['notes'] ?? ''));
            $nextNotes = $existingNotes !== '' ? ($existingNotes . ' | ' . $syncNote) : $syncNote;
            $nextPharm = trim((string)($opr['pharmacy_name'] ?? '')) !== '' ? (string)$opr['pharmacy_name'] : $custName;
            $nextInv = trim((string)($opr['inv_number'] ?? '')) !== '' ? (string)$opr['inv_number'] : $invNoUpper;
            $nextCid = (int)($opr['customer_id'] ?? 0) > 0 ? (int)$opr['customer_id'] : $custIdParam;
            $nextMethod = trim((string)($opr['payment_method'] ?? '')) !== '' ? (string)$opr['payment_method'] : ($payMethod !== '' ? $payMethod : null);

            if ($hasPtErpId && $hasPtMethod && $hasPtChargedBy) {
                Connection::execute(
                    $conn,
                    "UPDATE process_tracker
                     SET status = 'PAID', processed_amount = ?, date = ?, customer_id = ?, erp_invoice_id = ?,
                         pharmacy_name = ?, inv_number = ?, payment_method = ?, charged_by = COALESCE(charged_by, ?),
                         charged_by_name = COALESCE(NULLIF(charged_by_name, ''), ?), notes = ?
                     WHERE proc_trackerid = ?",
                    'ssiisssissi',
                    [
                        $cashStr,
                        $payDate,
                        $nextCid,
                        $erpInvoiceId,
                        $nextPharm,
                        $nextInv,
                        $nextMethod,
                        $actorId > 0 ? $actorId : null,
                        $actorName,
                        $nextNotes,
                        $oprId,
                    ]
                );
            } elseif ($hasPtErpId && $hasPtMethod) {
                Connection::execute(
                    $conn,
                    "UPDATE process_tracker
                     SET status = 'PAID', processed_amount = ?, date = ?, customer_id = ?, erp_invoice_id = ?,
                         pharmacy_name = ?, inv_number = ?, payment_method = ?, notes = ?
                     WHERE proc_trackerid = ?",
                    'ssiissssi',
                    [$cashStr, $payDate, $nextCid, $erpInvoiceId, $nextPharm, $nextInv, $nextMethod, $nextNotes, $oprId]
                );
            } else {
                Connection::execute(
                    $conn,
                    "UPDATE process_tracker
                     SET status = 'PAID', processed_amount = ?, date = ?, pharmacy_name = ?, inv_number = ?, notes = ?
                     WHERE proc_trackerid = ?",
                    'sssssi',
                    [$cashStr, $payDate, $nextPharm, $nextInv, $nextNotes, $oprId]
                );
            }

            if (Connection::tableExists($conn, 'process_tracker_logs')) {
                Connection::execute(
                    $conn,
                    'INSERT INTO process_tracker_logs (proc_trackerid, description) VALUES (?, ?)',
                    'is',
                    [$oprId, "{$actorUpper} synced {$invNoUpper} status to PAID ($" . number_format($cashDelta, 2) . ") from {$sourceLabel}."]
                );
            }

            return [
                'action'         => 'updated_open_pt',
                'cash_delta'     => $cashDelta,
                'paid_via_pt'    => $paidViaPt,
                'credit_applied' => $creditApplied,
                'proc_trackerid' => $oprId,
            ];
        }

        // No open queue row exists (e.g. saved directly as Paid in ERP or Main Tracker): insert idempotently
        $idemKey = 'SYNC_PAID_ERP_' . $erpInvoiceId;
        if ($hasPtIdem) {
            $existingByIdem = Connection::fetchOne(
                $conn,
                'SELECT proc_trackerid, status FROM process_tracker WHERE idempotency_key = ? LIMIT 1',
                's',
                [$idemKey]
            );
            if ($existingByIdem) {
                $exId = (int)$existingByIdem['proc_trackerid'];
                $exSt = strtoupper(trim((string)($existingByIdem['status'] ?? '')));
                if (!in_array($exSt, self::COLLECTED_STATUSES, true)) {
                    Connection::execute(
                        $conn,
                        "UPDATE process_tracker SET status = 'PAID', processed_amount = ?, date = ?, notes = ? WHERE proc_trackerid = ?",
                        'sssi',
                        [$cashStr, $payDate, $syncNote, $exId]
                    );
                    if (Connection::tableExists($conn, 'process_tracker_logs')) {
                        Connection::execute(
                            $conn,
                            'INSERT INTO process_tracker_logs (proc_trackerid, description) VALUES (?, ?)',
                            'is',
                            [$exId, "{$actorUpper} re-synced {$invNoUpper} status to PAID ($" . number_format($cashDelta, 2) . ") from {$sourceLabel}."]
                        );
                    }
                    return [
                        'action'         => 'updated_idem_pt',
                        'cash_delta'     => $cashDelta,
                        'paid_via_pt'    => $paidViaPt,
                        'credit_applied' => $creditApplied,
                        'proc_trackerid' => $exId,
                    ];
                }
                return [
                    'action'         => 'already_covered_idem',
                    'cash_delta'     => 0.0,
                    'paid_via_pt'    => $paidViaPt,
                    'credit_applied' => $creditApplied,
                    'proc_trackerid' => $exId,
                ];
            }
        }

        $newPtId = null;
        if ($hasPtIdem && $hasPtErpId && $hasPtMethod && $hasPtChargedBy) {
            $newPtId = Connection::insert(
                $conn,
                "INSERT IGNORE INTO process_tracker
                    (customer_id, idempotency_key, erp_invoice_id, date, ccdigit, pharmacy_name, inv_number, processed_amount, authorization_form, payment_method, trans_number, charged_by, charged_by_name, status, email, notes)
                 VALUES (?, ?, ?, ?, '', ?, ?, ?, ?, ?, '0', ?, ?, 'PAID', ?, ?)",
                'isissssssisss',
                [
                    $custIdParam,
                    $idemKey,
                    $erpInvoiceId,
                    $payDate,
                    $custName,
                    $invNoUpper,
                    $cashStr,
                    $actorUpper,
                    $payMethod !== '' ? $payMethod : null,
                    $actorId > 0 ? $actorId : null,
                    $actorName,
                    $custEmail,
                    $syncNote,
                ]
            );
        } elseif ($hasPtErpId && $hasPtMethod) {
            $newPtId = Connection::insert(
                $conn,
                "INSERT INTO process_tracker
                    (customer_id, erp_invoice_id, date, ccdigit, pharmacy_name, inv_number, processed_amount, authorization_form, payment_method, trans_number, status, email, notes)
                 VALUES (?, ?, ?, '', ?, ?, ?, ?, ?, '0', 'PAID', ?, ?)",
                'iissssssss',
                [
                    $custIdParam,
                    $erpInvoiceId,
                    $payDate,
                    $custName,
                    $invNoUpper,
                    $cashStr,
                    $actorUpper,
                    $payMethod !== '' ? $payMethod : null,
                    $custEmail,
                    $syncNote,
                ]
            );
        } else {
            $newPtId = Connection::insert(
                $conn,
                "INSERT INTO process_tracker
                    (customer_id, date, ccdigit, pharmacy_name, inv_number, processed_amount, authorization_form, trans_number, status, email, notes)
                 VALUES (?, ?, '', ?, ?, ?, ?, '0', 'PAID', ?, ?)",
                'isssssss',
                [
                    $custIdParam,
                    $payDate,
                    $custName,
                    $invNoUpper,
                    $cashStr,
                    $actorUpper,
                    $custEmail,
                    $syncNote,
                ]
            );
        }

        if ($newPtId > 0 && Connection::tableExists($conn, 'process_tracker_logs')) {
            Connection::execute(
                $conn,
                'INSERT INTO process_tracker_logs (proc_trackerid, description) VALUES (?, ?)',
                'is',
                [$newPtId, "{$actorUpper} auto-created PAID payment row for {$invNoUpper} ($" . number_format($cashDelta, 2) . ") from {$sourceLabel}."]
            );
        }

        return [
            'action'         => $newPtId > 0 ? 'inserted_pt' : 'insert_ignored',
            'cash_delta'     => $cashDelta,
            'paid_via_pt'    => $paidViaPt,
            'credit_applied' => $creditApplied,
            'proc_trackerid' => $newPtId > 0 ? $newPtId : null,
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
        $hasPtRowsForInvoice = false;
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
                    $hasPtRowsForInvoice = true;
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

            $hasPayVerifiedCols = Connection::columnExists($conn, 'erp_invoices', 'payment_verified_by');
            $verifierId = (int)($_SESSION['user_id'] ?? 0);
            $verifierName = trim((string)($_SESSION['full_name'] ?? $_SESSION['username'] ?? ''));

            $preserveDirectVerifiedPaid = ($invTotal <= 0.004 && strcasecmp($currStatus, 'Paid') === 0 && !empty($erpInv['payment_verified_by']))
                || ($paidTotal <= 0.004 && $creditApplied <= 0.004 && empty($hasPtRowsForInvoice) && strcasecmp($currStatus, 'Paid') === 0 && !empty($erpInv['payment_verified_by']) && round((float)($erpInv['amount_paid'] ?? 0), 2) >= ($invTotal - 0.004));

            if (strcasecmp($currStatus, 'Cancelled') !== 0 && strcasecmp($currStatus, 'Draft') !== 0) {
                if ($isFullySettled || $preserveDirectVerifiedPaid) {
                    $nextStatus = 'Paid';
                    $effectivePaidTotal = $preserveDirectVerifiedPaid
                        ? max($paidTotal, round((float)($erpInv['amount_paid'] ?? $invTotal), 2))
                        : $paidTotal;
                    $effectiveBalanceDue = $preserveDirectVerifiedPaid ? 0.0 : $balanceDue;
                    $paidAtVal = ($latestCollectedDate && preg_match('/^\d{4}-\d{2}-\d{2}$/', $latestCollectedDate))
                        ? ($latestCollectedDate . ' ' . date('H:i:s'))
                        : date('Y-m-d H:i:s');
                    $paidMethodVal = $latestCollectedMethod !== '' ? $latestCollectedMethod : ($creditApplied > 0 && $effectivePaidTotal <= 0 ? 'Credit Memo' : ($erpInv['payment_method'] ?? null));
                    if (Connection::columnExists($conn, 'erp_invoices', 'amount_paid')) {
                        if ($hasPayVerifiedCols && RoleGuard::canVerifyInvoicePayment() && $verifierName !== '') {
                            Connection::execute(
                                $conn,
                                'UPDATE erp_invoices SET amount_paid = ?, credit_applied = ?, balance_due = ?, status = ?, payment_method = ?, paid_at = COALESCE(paid_at, ?), payment_verified_by = COALESCE(payment_verified_by, ?), payment_verified_by_name = COALESCE(payment_verified_by_name, ?), payment_verified_at = COALESCE(payment_verified_at, NOW()) WHERE erp_invoice_id = ?',
                                'dddsssisi',
                                [$effectivePaidTotal, $creditApplied, $effectiveBalanceDue, $nextStatus, $paidMethodVal, $paidAtVal, $verifierId > 0 ? $verifierId : null, $verifierName, $erpInvoiceId]
                            );
                        } else {
                            Connection::execute(
                                $conn,
                                'UPDATE erp_invoices SET amount_paid = ?, credit_applied = ?, balance_due = ?, status = ?, payment_method = ?, paid_at = COALESCE(paid_at, ?) WHERE erp_invoice_id = ?',
                                'dddsssi',
                                [$effectivePaidTotal, $creditApplied, $effectiveBalanceDue, $nextStatus, $paidMethodVal, $paidAtVal, $erpInvoiceId]
                            );
                        }
                    } else {
                        Connection::execute($conn, 'UPDATE erp_invoices SET status = ? WHERE erp_invoice_id = ?', 'si', [$nextStatus, $erpInvoiceId]);
                    }
                } else {
                    $nextStatus = 'Unpaid';
                    if (Connection::columnExists($conn, 'erp_invoices', 'amount_paid')) {
                        if ($hasPayVerifiedCols) {
                            Connection::execute(
                                $conn,
                                'UPDATE erp_invoices SET amount_paid = ?, credit_applied = ?, balance_due = ?, status = ?, payment_method = NULL, paid_at = NULL, payment_verified_by = NULL, payment_verified_by_name = NULL, payment_verified_at = NULL WHERE erp_invoice_id = ?',
                                'dddsi',
                                [$paidTotal, $creditApplied, $balanceDue, $nextStatus, $erpInvoiceId]
                            );
                        } else {
                            Connection::execute(
                                $conn,
                                'UPDATE erp_invoices SET amount_paid = ?, credit_applied = ?, balance_due = ?, status = ?, payment_method = NULL, paid_at = NULL WHERE erp_invoice_id = ?',
                                'dddsi',
                                [$paidTotal, $creditApplied, $balanceDue, $nextStatus, $erpInvoiceId]
                            );
                        }
                    } else {
                        Connection::execute($conn, 'UPDATE erp_invoices SET status = ? WHERE erp_invoice_id = ?', 'si', [$nextStatus, $erpInvoiceId]);
                    }
                }
            }
        }

        if ($mtRow) {
            $currMtStatus = strtoupper(trim((string)($mtRow['payment_status'] ?? '')));
            if ($currMtStatus !== 'CANCELLED') {
                $resolvedPaidMtStatus = $latestCollectedStatus !== ''
                    ? strtoupper(self::canonicalizePaidAlias($latestCollectedStatus))
                    : 'PAID';
                if ($isFullySettled) {
                    $nextMtStatus = $resolvedPaidMtStatus;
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
                ? ($latestCollectedStatus !== '' ? strtoupper(self::canonicalizePaidAlias($latestCollectedStatus)) : 'PAID')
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
            NotificationService::buildSafeLink('/erp', [
                'view'              => 'invoices',
                'highlight_invoice' => $erpInvoiceId,
                'invoice_no'        => $invNo,
            ]),
            $actorName
        );

        if ($soId > 0) {
            $soOwner = Connection::fetchOne($conn, 'SELECT submitted_by, created_by FROM erp_sales_orders WHERE so_header_id = ? LIMIT 1', 'i', [$soId]);
            $targetUid = (int)($soOwner['submitted_by'] ?? $soOwner['created_by'] ?? 0);
            if ($targetUid > 0) {
                ErpDirectoryService::notifyUser(
                    $conn,
                    $targetUid,
                    'so_cancelled',
                    "Sales Order {$inv['source_so_code']} Cancelled",
                    "{$actorName} cancelled Invoice {$invNo} and linked Sales Order {$inv['source_so_code']}. Reason: {$cleanReason}",
                    NotificationService::buildSafeLink('/erp', [
                        'view'         => 'sales_orders',
                        'highlight_so' => $soId,
                        'so_code'      => (string)$inv['source_so_code'],
                    ]),
                    $actorName
                );
            }
        }

        return ['erp_invoice_id' => $erpInvoiceId, 'status' => 'Cancelled'];
    }

    /**
     * Checks whether a Main Tracker inv_no represents a real invoice rather than a placeholder or Sales Order ref.
     */
    public static function isSyncableTrackerInvoiceNo(string $invNo): bool
    {
        $clean = strtoupper(trim($invNo));
        if ($clean === '' || in_array($clean, ['PENDING', 'N/A', 'NA', '0', 'NONE', '-', '--'], true)) {
            return false;
        }
        if (strpos($clean, '#SORD') === 0 || strpos($clean, 'SORD-') === 0) {
            return false;
        }
        return true;
    }

    /**
     * Maps Main Tracker payment_status and settlement figures into erp_invoices state.
     *
     * @return array{status:string,amount_paid:float,credit_applied:float,balance_due:float,is_verified:int}
     */
    public static function mapTrackerStatusToErpState(
        string $paymentStatus,
        float $totalAmount,
        float $amountPaid = 0.0,
        float $creditApplied = 0.0
    ): array {
        $upper = strtoupper(trim($paymentStatus));
        $total = max(0.0, round($totalAmount, 2));
        $paid = max(0.0, round($amountPaid, 2));
        $cred = max(0.0, round($creditApplied, 2));

        if ($upper === 'DRAFT') {
            return [
                'status'         => 'Draft',
                'amount_paid'    => 0.0,
                'credit_applied' => 0.0,
                'balance_due'    => $total,
                'is_verified'    => 0,
            ];
        }

        if (strpos($upper, 'CANCEL') !== false) {
            return [
                'status'         => 'Cancelled',
                'amount_paid'    => $paid,
                'credit_applied' => $cred,
                'balance_due'    => 0.0,
                'is_verified'    => 1,
            ];
        }

        $paidStatuses = ['PAID', 'PAID IN ONE UP', 'WEBSITE PAID', 'PAYLINK PAID', 'COMPLETED', 'COLLECTED'];
        $settled = round($paid + $cred, 2);
        if (in_array($upper, $paidStatuses, true) || ($total > 0.004 && $settled >= $total - 0.004)) {
            if ($settled <= 0.004 && $total > 0.004) {
                $paid = $total;
            }
            return [
                'status'         => 'Paid',
                'amount_paid'    => $paid,
                'credit_applied' => $cred,
                'balance_due'    => 0.0,
                'is_verified'    => 1,
            ];
        }

        return [
            'status'         => 'Unpaid',
            'amount_paid'    => $paid,
            'credit_applied' => $cred,
            'balance_due'    => max(0.0, round($total - $paid - $cred, 2)),
            'is_verified'    => 1,
        ];
    }

    /**
     * Backfills Main Tracker invoices missing from OneUp ERP `erp_invoices` without overwriting Tracker statuses.
     */
    public static function syncMissingTrackerInvoicesToErp(mysqli $conn, string $searchQ = '', int $limit = 500): int
    {
        static $didFullSweep = false;
        $cleanQ = trim($searchQ);
        if ($cleanQ === '' && $didFullSweep) {
            return 0;
        }

        self::ensureAccountingSchema($conn);
        if (!Connection::tableExists($conn, 'erp_invoices') || !Connection::tableExists($conn, 'mgp_maintracker')) {
            return 0;
        }
        if ($cleanQ === '') {
            $didFullSweep = true;
        }

        $hasMtErpCol = Connection::columnExists($conn, 'mgp_maintracker', 'erp_invoice_id');
        if (!$hasMtErpCol) {
            return 0;
        }

        $limit = max(1, min(1000, $limit));
        $optMtCols = [];
        $hasMtDue = Connection::columnExists($conn, 'mgp_maintracker', 'due_date');
        $hasMtTerms = Connection::columnExists($conn, 'mgp_maintracker', 'terms_label_applied');
        $hasMtDays = Connection::columnExists($conn, 'mgp_maintracker', 'terms_days_applied');
        $hasMtPaid = Connection::columnExists($conn, 'mgp_maintracker', 'amount_paid');
        $hasMtCred = Connection::columnExists($conn, 'mgp_maintracker', 'credit_applied');

        $optMtCols[] = $hasMtDue ? 'due_date' : 'NULL AS due_date';
        $optMtCols[] = $hasMtTerms ? 'terms_label_applied' : 'NULL AS terms_label_applied';
        $optMtCols[] = $hasMtDays ? 'terms_days_applied' : 'NULL AS terms_days_applied';
        $optMtCols[] = $hasMtPaid ? 'amount_paid' : '0.00 AS amount_paid';
        $optMtCols[] = $hasMtCred ? 'credit_applied' : '0.00 AS credit_applied';
        $optSelect = implode(', ', $optMtCols);

        $where = [
            '(is_deleted = 0 OR is_deleted IS NULL)',
            '(erp_invoice_id IS NULL OR erp_invoice_id = 0)',
            "TRIM(COALESCE(inv_no, '')) != ''",
            "UPPER(TRIM(inv_no)) NOT IN ('PENDING', 'N/A', 'NA', '0', 'NONE', '-', '--')",
            "UPPER(TRIM(inv_no)) NOT LIKE '#SORD%'",
            "UPPER(TRIM(inv_no)) NOT LIKE 'SORD-%'",
        ];
        $types = '';
        $params = [];
        if ($cleanQ !== '') {
            $like = '%' . $cleanQ . '%';
            $where[] = '(inv_no LIKE ? OR account_name LIKE ?)';
            $types .= 'ss';
            array_push($params, $like, $like);
        }
        $params[] = $limit;
        $types .= 'i';

        $whereSql = implode(' AND ', $where);
        $missingRows = Connection::fetchAll(
            $conn,
            "SELECT mgptracker_id, customerID, date, account_name, inv_no, total_amount, payment_status, notes, {$optSelect}
             FROM mgp_maintracker
             WHERE {$whereSql}
             ORDER BY COALESCE(NULLIF(DATE(date), '0000-00-00'), '1970-01-01') DESC, mgptracker_id DESC
             LIMIT ?",
            $types,
            $params
        );

        if (empty($missingRows)) {
            return 0;
        }

        // Preload customers & existing erp_invoices for O(1) lookup without N+1 queries
        $custById = [];
        $custByName = [];
        $hasCustTerms = Connection::columnExists($conn, 'customer', 'payment_terms_label');
        $hasCustDays = Connection::columnExists($conn, 'customer', 'payment_terms_days');
        $cTermsSel = $hasCustTerms ? 'payment_terms_label' : "'NET 30' AS payment_terms_label";
        $cDaysSel = $hasCustDays ? 'payment_terms_days' : '30 AS payment_terms_days';
        foreach (Connection::fetchAll(
            $conn,
            "SELECT customer_id, customer_name, is_deleted, {$cTermsSel}, {$cDaysSel} FROM customer"
        ) as $cRow) {
            $cid = (int)$cRow['customer_id'];
            $custById[$cid] = $cRow;
            $cKey = strtoupper(trim((string)($cRow['customer_name'] ?? '')));
            if ($cKey !== '' && (!isset($custByName[$cKey]) || empty($cRow['is_deleted']))) {
                $custByName[$cKey] = $cRow;
            }
        }

        $hasInvMainTracker = Connection::columnExists($conn, 'erp_invoices', 'main_tracker_id');
        $mtColSel = $hasInvMainTracker ? 'main_tracker_id' : '0 AS main_tracker_id';
        $erpByExact = [];
        $erpByNorm = [];
        $erpByTrackerId = [];
        foreach (Connection::fetchAll(
            $conn,
            "SELECT erp_invoice_id, invoice_no, customer_id, {$mtColSel} FROM erp_invoices"
        ) as $eRow) {
            $eid = (int)$eRow['erp_invoice_id'];
            $exact = strtoupper(trim((string)($eRow['invoice_no'] ?? '')));
            $norm = ErpService::normalizeInvoiceNoKey($exact);
            if ($exact !== '') {
                $erpByExact[$exact] = $eRow;
            }
            if ($norm !== '') {
                $erpByNorm[$norm][] = $eRow;
            }
            $emtid = (int)($eRow['main_tracker_id'] ?? 0);
            if ($emtid > 0) {
                $erpByTrackerId[$emtid] = $eRow;
            }
        }

        $hasInvExt = Connection::columnExists($conn, 'erp_invoices', 'is_verified');
        $hasInvBal = Connection::columnExists($conn, 'erp_invoices', 'balance_due');
        $userId = (int)($_SESSION['user_id'] ?? 0);

        $syncedCount = 0;
        foreach ($missingRows as $mt) {
            $mtId = (int)$mt['mgptracker_id'];
            $rawInvNo = trim((string)($mt['inv_no'] ?? ''));
            if (!self::isSyncableTrackerInvoiceNo($rawInvNo)) {
                continue;
            }
            $normKey = ErpService::normalizeInvoiceNoKey($rawInvNo);
            if ($normKey === '') {
                continue;
            }

            $custId = (int)($mt['customerID'] ?? 0);
            $accUpper = strtoupper(trim((string)($mt['account_name'] ?? '')));
            $custMeta = ($custId > 0 && isset($custById[$custId]))
                ? $custById[$custId]
                : ($accUpper !== '' ? ($custByName[$accUpper] ?? null) : null);
            if ($custId <= 0 && $custMeta) {
                $custId = (int)$custMeta['customer_id'];
            }

            // Look for an already-existing matching erp_invoices row
            $matchedErp = $erpByTrackerId[$mtId] ?? null;
            if (!$matchedErp && isset($erpByNorm[$normKey])) {
                foreach ($erpByNorm[$normKey] as $cand) {
                    $cCustId = (int)$cand['customer_id'];
                    if ($cCustId === $custId || $custId === 0 || $cCustId === 0) {
                        $matchedErp = $cand;
                        break;
                    }
                }
            }

            if ($matchedErp) {
                $linkedId = (int)$matchedErp['erp_invoice_id'];
                Connection::execute(
                    $conn,
                    'UPDATE mgp_maintracker SET erp_invoice_id = ? WHERE mgptracker_id = ?',
                    'ii',
                    [$linkedId, $mtId]
                );
                if ($hasInvMainTracker && empty($matchedErp['main_tracker_id'])) {
                    Connection::execute(
                        $conn,
                        'UPDATE erp_invoices SET main_tracker_id = ? WHERE erp_invoice_id = ? AND (main_tracker_id IS NULL OR main_tracker_id = 0)',
                        'ii',
                        [$mtId, $linkedId]
                    );
                }
                $syncedCount++;
                continue;
            }

            // Pick a unique invoice_no (disambiguate only if another customer already holds this exact invoice_no)
            $cleanInvNo = mb_substr($rawInvNo, 0, 60);
            $upperInvNo = strtoupper($cleanInvNo);
            if (isset($erpByExact[$upperInvNo])) {
                $holder = $erpByExact[$upperInvNo];
                if ((int)$holder['customer_id'] !== $custId) {
                    $cleanInvNo = mb_substr($rawInvNo . '-T' . $mtId, 0, 60);
                    $upperInvNo = strtoupper($cleanInvNo);
                }
            }
            if (isset($erpByExact[$upperInvNo])) {
                continue;
            }

            $rawDate = substr(trim((string)($mt['date'] ?? '')), 0, 10);
            $invDate = (preg_match('/^\d{4}-\d{2}-\d{2}$/', $rawDate) && $rawDate !== '0000-00-00')
                ? $rawDate
                : date('Y-m-d');

            $termsLabel = trim((string)($mt['terms_label_applied'] ?? ($custMeta['payment_terms_label'] ?? 'NET 30'))) ?: 'NET 30';
            $termsDays = isset($mt['terms_days_applied']) && is_numeric($mt['terms_days_applied'])
                ? (int)$mt['terms_days_applied']
                : (isset($custMeta['payment_terms_days']) && is_numeric($custMeta['payment_terms_days']) ? (int)$custMeta['payment_terms_days'] : 30);
            $termsMeta = self::resolveTermsAndDueDate($invDate, $termsLabel, $termsDays);

            $rawDue = substr(trim((string)($mt['due_date'] ?? '')), 0, 10);
            $dueDate = (preg_match('/^\d{4}-\d{2}-\d{2}$/', $rawDue) && $rawDue !== '0000-00-00')
                ? $rawDue
                : $termsMeta['due_date'];

            $totalAmt = max(0.0, round((float)($mt['total_amount'] ?? 0), 2));
            $state = self::mapTrackerStatusToErpState(
                (string)($mt['payment_status'] ?? ''),
                $totalAmt,
                (float)($mt['amount_paid'] ?? 0),
                (float)($mt['credit_applied'] ?? 0)
            );
            $docNote = trim((string)($mt['notes'] ?? ''));

            try {
                $newErpId = self::insertErpInvoiceFromTrackerRow($conn, [
                    'invoice_no'     => $cleanInvNo,
                    'customer_id'    => $custId,
                    'main_tracker_id'=> $mtId,
                    'invoice_date'   => $invDate,
                    'due_date'       => $dueDate,
                    'payment_terms'  => $termsMeta['label'],
                    'total_amount'   => $totalAmt,
                    'amount_paid'    => $state['amount_paid'],
                    'credit_applied' => $state['credit_applied'],
                    'balance_due'    => $state['balance_due'],
                    'status'         => $state['status'],
                    'document_note'  => $docNote,
                    'is_verified'    => $state['is_verified'],
                    'created_by'     => $userId,
                ], $hasInvExt, $hasInvBal, $hasInvMainTracker);

                if ($newErpId > 0) {
                    Connection::execute(
                        $conn,
                        'UPDATE mgp_maintracker SET erp_invoice_id = ? WHERE mgptracker_id = ?',
                        'ii',
                        [$newErpId, $mtId]
                    );
                    $newCacheRow = [
                        'erp_invoice_id'  => $newErpId,
                        'invoice_no'      => $cleanInvNo,
                        'customer_id'     => $custId,
                        'main_tracker_id' => $mtId,
                    ];
                    $erpByExact[$upperInvNo] = $newCacheRow;
                    $erpByNorm[$normKey][] = $newCacheRow;
                    $erpByTrackerId[$mtId] = $newCacheRow;
                    $syncedCount++;
                }
            } catch (\Throwable $e) {
                error_log("syncMissingTrackerInvoicesToErp skipped tracker #{$mtId}: " . $e->getMessage());
            }
        }

        return $syncedCount;
    }

    /**
     * Syncs a single Main Tracker row into OneUp ERP `erp_invoices` (insert, link, or update non-SO fields).
     */
    public static function syncTrackerRowToErp(mysqli $conn, int $trackerId): int
    {
        if ($trackerId <= 0) {
            return 0;
        }
        self::ensureAccountingSchema($conn);
        if (!Connection::tableExists($conn, 'erp_invoices') || !Connection::tableExists($conn, 'mgp_maintracker')) {
            return 0;
        }

        $mt = Connection::fetchOne(
            $conn,
            'SELECT * FROM mgp_maintracker WHERE mgptracker_id = ? AND (is_deleted = 0 OR is_deleted IS NULL) LIMIT 1',
            'i',
            [$trackerId]
        );
        if (!$mt || !self::isSyncableTrackerInvoiceNo((string)($mt['inv_no'] ?? ''))) {
            return 0;
        }

        $linkedId = Connection::columnExists($conn, 'mgp_maintracker', 'erp_invoice_id')
            ? (int)($mt['erp_invoice_id'] ?? 0)
            : 0;
        $existingErp = null;
        if ($linkedId > 0) {
            $existingErp = Connection::fetchOne($conn, 'SELECT * FROM erp_invoices WHERE erp_invoice_id = ? LIMIT 1', 'i', [$linkedId]);
        }

        if ($existingErp) {
            // Update Tracker-originated ERP invoices cleanly when Main Tracker edits date/total/status/note
            $isSoOrigin = !empty($existingErp['source_so_id']);
            if (!$isSoOrigin) {
                $totalAmt = max(0.0, round((float)($mt['total_amount'] ?? 0), 2));
                $paid = Connection::columnExists($conn, 'mgp_maintracker', 'amount_paid')
                    ? round((float)($mt['amount_paid'] ?? 0), 2)
                    : 0.0;
                $cred = Connection::columnExists($conn, 'erp_invoices', 'credit_applied')
                    ? round((float)($existingErp['credit_applied'] ?? 0), 2)
                    : 0.0;
                $state = self::mapTrackerStatusToErpState((string)($mt['payment_status'] ?? ''), $totalAmt, $paid, $cred);
                $wasPaid = strcasecmp((string)($existingErp['status'] ?? ''), 'Paid') === 0;
                $canVerifyPaid = RoleGuard::canVerifyInvoicePayment();
                if (($state['status'] === 'Paid' && !$wasPaid && !$canVerifyPaid) || ($wasPaid && $state['status'] !== 'Paid' && !$canVerifyPaid)) {
                    $state['status'] = (string)($existingErp['status'] ?? 'Unpaid');
                    $state['amount_paid'] = round((float)($existingErp['amount_paid'] ?? 0), 2);
                    $state['balance_due'] = round((float)($existingErp['balance_due'] ?? $totalAmt), 2);
                }

                $rawDate = substr(trim((string)($mt['date'] ?? '')), 0, 10);
                $invDate = (preg_match('/^\d{4}-\d{2}-\d{2}$/', $rawDate) && $rawDate !== '0000-00-00')
                    ? $rawDate
                    : (string)$existingErp['invoice_date'];

                $hasBalCols = Connection::columnExists($conn, 'erp_invoices', 'balance_due');
                $hasNoteCol = Connection::columnExists($conn, 'erp_invoices', 'document_note');
                $docNote = trim((string)($mt['notes'] ?? ''));

                if ($hasBalCols && $hasNoteCol) {
                    Connection::execute(
                        $conn,
                        'UPDATE erp_invoices
                         SET invoice_date = ?, subtotal = ?, total_amount = ?, amount_paid = ?, balance_due = ?, status = ?, document_note = ?
                         WHERE erp_invoice_id = ?',
                        'sddddssi',
                        [$invDate, $totalAmt, $totalAmt, $state['amount_paid'], $state['balance_due'], $state['status'], $docNote, (int)$existingErp['erp_invoice_id']]
                    );
                } else {
                    Connection::execute(
                        $conn,
                        'UPDATE erp_invoices SET invoice_date = ?, subtotal = ?, total_amount = ?, status = ? WHERE erp_invoice_id = ?',
                        'sddsi',
                        [$invDate, $totalAmt, $totalAmt, $state['status'], (int)$existingErp['erp_invoice_id']]
                    );
                }
            }
            return (int)$existingErp['erp_invoice_id'];
        }

        // Not linked yet: run targeted backfill matching inv_no
        $invNo = trim((string)$mt['inv_no']);
        self::syncMissingTrackerInvoicesToErp($conn, $invNo, 50);
        if (Connection::columnExists($conn, 'mgp_maintracker', 'erp_invoice_id')) {
            $refreshed = Connection::fetchOne($conn, 'SELECT erp_invoice_id FROM mgp_maintracker WHERE mgptracker_id = ? LIMIT 1', 'i', [$trackerId]);
            return (int)($refreshed['erp_invoice_id'] ?? 0);
        }
        return 0;
    }

    private static function insertErpInvoiceFromTrackerRow(
        mysqli $conn,
        array $row,
        bool $hasInvExt,
        bool $hasInvBal,
        bool $hasInvMainTracker
    ): int {
        if ($hasInvExt && $hasInvBal && $hasInvMainTracker) {
            return Connection::insert(
                $conn,
                'INSERT INTO erp_invoices
                    (invoice_no, customer_id, main_tracker_id, invoice_date, due_date, payment_terms, subtotal, discount_rate, discount_amount, total_amount, amount_paid, credit_applied, balance_due, status, document_note, is_verified, verified_at, created_by)
                 VALUES (?, ?, ?, ?, ?, ?, ?, 0.00, 0.00, ?, ?, ?, ?, ?, ?, ?, NOW(), ?)',
                'siisssdddddssii',
                [
                    $row['invoice_no'],
                    $row['customer_id'],
                    $row['main_tracker_id'],
                    $row['invoice_date'],
                    $row['due_date'],
                    $row['payment_terms'],
                    $row['total_amount'],
                    $row['total_amount'],
                    $row['amount_paid'],
                    $row['credit_applied'],
                    $row['balance_due'],
                    $row['status'],
                    $row['document_note'],
                    $row['is_verified'],
                    $row['created_by'],
                ]
            );
        }

        if ($hasInvExt) {
            return Connection::insert(
                $conn,
                'INSERT INTO erp_invoices
                    (invoice_no, customer_id, invoice_date, due_date, payment_terms, subtotal, discount_rate, discount_amount, total_amount, status, document_note, is_verified, verified_at, created_by)
                 VALUES (?, ?, ?, ?, ?, ?, 0.00, 0.00, ?, ?, ?, ?, NOW(), ?)',
                'sisssddssii',
                [
                    $row['invoice_no'],
                    $row['customer_id'],
                    $row['invoice_date'],
                    $row['due_date'],
                    $row['payment_terms'],
                    $row['total_amount'],
                    $row['total_amount'],
                    $row['status'],
                    $row['document_note'],
                    $row['is_verified'],
                    $row['created_by'],
                ]
            );
        }

        return Connection::insert(
            $conn,
            'INSERT INTO erp_invoices (invoice_no, customer_id, invoice_date, due_date, subtotal, discount_amount, total_amount, status, created_by)
             VALUES (?, ?, ?, ?, ?, 0.00, ?, ?, ?)',
            'sissddsi',
            [
                $row['invoice_no'],
                $row['customer_id'],
                $row['invoice_date'],
                $row['due_date'],
                $row['total_amount'],
                $row['total_amount'],
                $row['status'],
                $row['created_by'],
            ]
        );
    }
}
