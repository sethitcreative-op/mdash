<?php

namespace Mdash\Services;

use Mdash\Access\RoleGuard;
use Mdash\Database\Connection;
use mysqli;

require_once MDASH_BACKEND_ROOT . '/access/UploadGuard.php';

/**
 * Credit Memo & No-Refund Customer Store Credit Service
 * Supports direct Unpaid invoice deduction AND holding Paid-invoice credits for future orders.
 */
class CreditMemoService
{
    public const REASONS = [
        'Damaged Items',
        'Missing / Short Items',
        'Returned Items',
        'Delayed Order Compensation',
        'Price Adjustment',
        'Invoice Correction',
        'Other Client Compensation',
    ];

    public static function listCreditMemos(
        mysqli $conn,
        string $q = '',
        string $statusFilter = 'All',
        int $customerId = 0,
        int $page = 1,
        int $limit = 100,
        int $locateId = 0,
        string $locateCode = ''
    ): array {
        InvoiceSyncService::ensureAccountingSchema($conn);
        self::ensureApprovalSchema($conn);
        if (!Connection::tableExists($conn, 'credit_memo')) {
            return ['rows' => [], 'total' => 0, 'summary' => []];
        }

        $page = max(1, $page);
        $limit = max(1, min(300, $limit));
        $offset = ($page - 1) * $limit;

        $hasExt = Connection::columnExists($conn, 'credit_memo', 'remaining_credit');
        $hasApproval = Connection::columnExists($conn, 'credit_memo', 'approved_by_id');
        $where = ['1=1'];
        $types = '';
        $params = [];

        if ($customerId > 0) {
            $where[] = 'cm.customer_id = ?';
            $types .= 'i';
            $params[] = $customerId;
        }
        if ($hasExt && $statusFilter !== '' && strcasecmp($statusFilter, 'All') !== 0) {
            if (strcasecmp($statusFilter, 'Available Store Credit') === 0 || strcasecmp($statusFilter, 'Available') === 0) {
                $where[] = "cm.status IN ('Available', 'Partially Applied') AND cm.remaining_credit > 0.004";
            } else {
                $where[] = 'cm.status = ?';
                $types .= 's';
                $params[] = $statusFilter;
            }
        }
        if (trim($q) !== '') {
            $like = '%' . trim($q) . '%';
            if ($hasExt) {
                $where[] = '(cm.pharmacy_name LIKE ? OR cm.credit_no LIKE ? OR cm.source_invoice_no LIKE ? OR cm.reason LIKE ? OR cm.date LIKE ? OR cm.uploaded_by LIKE ?)';
                array_push($params, $like, $like, $like, $like, $like, $like);
                $types .= 'ssssss';
            } else {
                $where[] = '(cm.pharmacy_name LIKE ? OR cm.credit_no LIKE ? OR cm.date LIKE ?)';
                array_push($params, $like, $like, $like);
                $types .= 'sss';
            }
        }

        $whereSql = 'WHERE ' . implode(' AND ', $where);
        $cnt = Connection::fetchOne($conn, "SELECT COUNT(*) AS total FROM credit_memo cm {$whereSql}", $types, $params);

        $locatedId = 0;
        $cleanLocateCode = strtoupper(ltrim(trim($locateCode), "# \t"));
        if ($locateId > 0 || $cleanLocateCode !== '') {
            $idRows = Connection::fetchAll(
                $conn,
                "SELECT cm.creditmemo_id, cm.credit_no
                 FROM credit_memo cm
                 {$whereSql}
                 ORDER BY
                   CASE WHEN cm.status = 'Pending Approval' THEN 0 ELSE 1 END ASC,
                   cm.date DESC,
                   cm.creditmemo_id DESC",
                $types,
                $params
            );
            foreach ($idRows as $idx => $ir) {
                $rid = (int)($ir['creditmemo_id'] ?? 0);
                $rco = strtoupper(ltrim(trim((string)($ir['credit_no'] ?? '')), "# \t"));
                if (($locateId > 0 && $rid === $locateId) || ($cleanLocateCode !== '' && $rco === $cleanLocateCode)) {
                    $locatedId = $rid;
                    $page = intdiv((int)$idx, $limit) + 1;
                    $offset = ($page - 1) * $limit;
                    break;
                }
            }
        }

        $approvalCols = $hasApproval
            ? ', cm.submitted_by_id, cm.submitted_by_name, cm.approved_by_id, cm.approved_by_name, cm.approved_at, cm.approval_notes'
            : ", NULL AS submitted_by_id, cm.uploaded_by AS submitted_by_name, NULL AS approved_by_id, NULL AS approved_by_name, NULL AS approved_at, NULL AS approval_notes";

        $selectCols = $hasExt
            ? "cm.creditmemo_id, cm.customer_id, cm.source_invoice_id, cm.source_invoice_no, cm.source_main_tracker_id, cm.date, cm.pharmacy_name, cm.credit_no, cm.balance_credit, cm.applied_amount, cm.remaining_credit, cm.status, cm.reason, cm.notes, cm.creditfile, cm.IRfile, cm.uploaded_by, cm.uploaded_at{$approvalCols}"
            : "cm.creditmemo_id, cm.customer_id, NULL AS source_invoice_id, '' AS source_invoice_no, NULL AS source_main_tracker_id, cm.date, cm.pharmacy_name, cm.credit_no, cm.balance_credit, 0.00 AS applied_amount, 0.00 AS remaining_credit, 'Legacy' AS status, 'Damaged Items' AS reason, '' AS notes, cm.creditfile, cm.IRfile, cm.uploaded_by, cm.uploaded_at{$approvalCols}";

        $rows = Connection::fetchAll(
            $conn,
            "SELECT {$selectCols}
             FROM credit_memo cm
             {$whereSql}
             ORDER BY
               CASE WHEN cm.status = 'Pending Approval' THEN 0 ELSE 1 END ASC,
               cm.date DESC,
               cm.creditmemo_id DESC
             LIMIT ?, ?",
            $types . 'ii',
            array_merge($params, [$offset, $limit])
        );

        $appMap = [];
        if (Connection::tableExists($conn, 'erp_credit_memo_applications') && !empty($rows)) {
            $cmIds = array_map(static fn($r) => (int)$r['creditmemo_id'], $rows);
            $ph = implode(',', array_fill(0, count($cmIds), '?'));
            $appRows = Connection::fetchAll(
                $conn,
                "SELECT * FROM erp_credit_memo_applications WHERE creditmemo_id IN ({$ph}) ORDER BY app_id DESC",
                str_repeat('i', count($cmIds)),
                $cmIds
            );
            foreach ($appRows as $ar) {
                $appMap[(int)$ar['creditmemo_id']][] = $ar;
            }
        }

        foreach ($rows as &$r) {
            $id = (int)$r['creditmemo_id'];
            $hasCm = !empty($r['creditfile']);
            $hasIr = !empty($r['IRfile']);
            $r['cm_view_url'] = $hasCm
                ? '/table_settings/download_document.php?type=credit_memo&id=' . $id . '&inline=1'
                : '';
            $r['cm_download_url'] = $hasCm
                ? '/table_settings/download_document.php?type=credit_memo&id=' . $id
                : '';
            $r['cm_uploaded_download_url'] = $r['cm_download_url'];
            $r['generated_pdf_url'] = '/table_settings/erp_so_pdf.php?type=cm&id=' . $id;
            $r['generated_download_url'] = '/table_settings/erp_so_pdf.php?type=cm&id=' . $id . '&download=1';
            $r['ir_view_url'] = $hasIr
                ? '/table_settings/download_document.php?type=incident_report&id=' . $id . '&inline=1'
                : '';
            $r['ir_download_url'] = $hasIr
                ? '/table_settings/download_document.php?type=incident_report&id=' . $id
                : '';
            $r['applications'] = $appMap[$id] ?? [];
        }
        unset($r);

        $sumSql = $hasExt
            ? "SELECT
                    COALESCE(SUM(CASE WHEN status NOT IN ('Pending Approval', 'Rejected', 'Void') THEN balance_credit ELSE 0 END), 0) AS total_issued,
                    COALESCE(SUM(CASE WHEN status IN ('Available', 'Partially Applied') THEN remaining_credit ELSE 0 END), 0) AS available_store_credit,
                    COALESCE(SUM(CASE WHEN status NOT IN ('Pending Approval', 'Rejected', 'Void') THEN applied_amount ELSE 0 END), 0) AS applied_total,
                    COALESCE(SUM(CASE WHEN status IN ('Available', 'Partially Applied') AND remaining_credit > 0.004 THEN 1 ELSE 0 END), 0) AS available_count,
                    COALESCE(SUM(CASE WHEN status = 'Pending Approval' THEN 1 ELSE 0 END), 0) AS pending_approval_count,
                    COALESCE(SUM(CASE WHEN status = 'Pending Approval' THEN balance_credit ELSE 0 END), 0) AS pending_approval_total
               FROM credit_memo"
            : "SELECT COALESCE(SUM(balance_credit), 0) AS total_issued, 0 AS available_store_credit, 0 AS applied_total, 0 AS available_count, 0 AS pending_approval_count, 0 AS pending_approval_total FROM credit_memo";
        $summaryRow = Connection::fetchOne($conn, $sumSql) ?: [];

        return [
            'rows'          => $rows,
            'total'         => (int)($cnt['total'] ?? 0),
            'resolved_page' => $page,
            'located_id'    => $locatedId,
            'summary'       => [
                'total_issued'           => round((float)($summaryRow['total_issued'] ?? 0), 2),
                'available_store_credit' => round((float)($summaryRow['available_store_credit'] ?? 0), 2),
                'applied_total'          => round((float)($summaryRow['applied_total'] ?? 0), 2),
                'available_count'        => (int)($summaryRow['available_count'] ?? 0),
                'pending_approval_count' => (int)($summaryRow['pending_approval_count'] ?? 0),
                'pending_approval_total' => round((float)($summaryRow['pending_approval_total'] ?? 0), 2),
            ],
        ];
    }

    /**
     * Returns customers' open store credits available for applying to new/unpaid invoices.
     */
    public static function listCustomerAvailableCredits(mysqli $conn, int $customerId): array
    {
        InvoiceSyncService::ensureAccountingSchema($conn);
        if ($customerId <= 0 || !Connection::tableExists($conn, 'credit_memo') || !Connection::columnExists($conn, 'credit_memo', 'remaining_credit')) {
            return [];
        }

        return Connection::fetchAll(
            $conn,
            "SELECT creditmemo_id, date, credit_no, balance_credit, applied_amount, remaining_credit, status, reason, source_invoice_no
             FROM credit_memo
             WHERE customer_id = ?
               AND status IN ('Available', 'Partially Applied')
               AND remaining_credit > 0.004
             ORDER BY date ASC, creditmemo_id ASC",
            'i',
            [$customerId]
        );
    }

    /**
     * Returns open/verified Sales Orders for the same customer that have already earmarked store credit
     * (soft awareness so staff don't accidentally over-promise the same credit twice).
     */
    public static function listCustomerSoCreditReservations(mysqli $conn, int $customerId, int $excludeSoId = 0): array
    {
        if (
            $customerId <= 0
            || !Connection::tableExists($conn, 'erp_sales_orders')
            || !Connection::columnExists($conn, 'erp_sales_orders', 'credit_choice')
        ) {
            return [];
        }

        return Connection::fetchAll(
            $conn,
            "SELECT so_header_id, so_code, order_date, total_amount, status, credit_choice, planned_credit_amount
             FROM erp_sales_orders
             WHERE customer_id = ?
               AND so_header_id <> ?
               AND status NOT IN ('Converted', 'Cancelled')
               AND credit_choice = 'use'
               AND planned_credit_amount > 0.004
             ORDER BY order_date DESC, so_header_id DESC",
            'ii',
            [$customerId, $excludeSoId]
        );
    }

    /**
     * Pure allocation calculator supporting combined FIFO ("auto") across multiple CMs
     * or explicit per-CM partial amounts ("manual"), safely capped at order/invoice cap.
     */
    public static function allocateCreditAmounts(
        array $availableCredits,
        float $maxApplicableTotal,
        string $allocationMode = 'auto',
        float $requestedTotal = 0.0,
        array $manualItems = []
    ): array {
        $cap = max(0.0, round($maxApplicableTotal, 2));
        $totalAvail = 0.0;
        $byId = [];
        foreach ($availableCredits as $cm) {
            $rem = max(0.0, round((float)($cm['remaining_credit'] ?? 0), 2));
            if ($rem <= 0.004) {
                continue;
            }
            $id = (int)($cm['creditmemo_id'] ?? 0);
            if ($id <= 0) {
                continue;
            }
            $totalAvail = round($totalAvail + $rem, 2);
            $byId[$id] = [
                'creditmemo_id'    => $id,
                'credit_no'        => (string)($cm['credit_no'] ?? ('CM-' . $id)),
                'remaining_credit' => $rem,
            ];
        }

        $allocations = [];
        $appliedTotal = 0.0;

        if ($allocationMode === 'manual' && !empty($manualItems)) {
            $capLeft = $cap;
            $seen = [];
            foreach ($manualItems as $item) {
                $id = (int)($item['creditmemo_id'] ?? 0);
                $want = max(0.0, round((float)($item['amount'] ?? 0), 2));
                if ($id <= 0 || $want <= 0.004 || isset($seen[$id]) || !isset($byId[$id]) || $capLeft <= 0.004) {
                    continue;
                }
                $seen[$id] = true;
                $take = min($want, $byId[$id]['remaining_credit'], $capLeft);
                if ($take > 0.004) {
                    $allocations[] = [
                        'creditmemo_id' => $id,
                        'credit_no'     => $byId[$id]['credit_no'],
                        'amount'        => round($take, 2),
                    ];
                    $appliedTotal = round($appliedTotal + $take, 2);
                    $capLeft = round($capLeft - $take, 2);
                }
            }
            $desired = $requestedTotal > 0 ? min($cap, round($requestedTotal, 2)) : $appliedTotal;
        } else {
            $desired = $requestedTotal > 0 ? min($cap, round($requestedTotal, 2)) : min($cap, $totalAvail);
            $need = $desired;
            foreach ($byId as $id => $cm) {
                if ($need <= 0.004) {
                    break;
                }
                $take = min($need, $cm['remaining_credit']);
                if ($take > 0.004) {
                    $allocations[] = [
                        'creditmemo_id' => $id,
                        'credit_no'     => $cm['credit_no'],
                        'amount'        => round($take, 2),
                    ];
                    $appliedTotal = round($appliedTotal + $take, 2);
                    $need = round($need - $take, 2);
                }
            }
        }

        return [
            'allocations'         => $allocations,
            'applied_total'       => round($appliedTotal, 2),
            'total_available'     => round($totalAvail, 2),
            'remaining_after'     => max(0.0, round($totalAvail - $appliedTotal, 2)),
            'unfulfilled_amount'  => max(0.0, round(($desired ?? $appliedTotal) - $appliedTotal, 2)),
        ];
    }

    /**
     * Applies one or more available Credit Memos against an unpaid invoice using either
     * combined FIFO total or explicit per-CM selection.
     */
    public static function applyMultipleCreditMemos(
        mysqli $conn,
        string $targetType,
        int $targetId,
        array $plan,
        string $notes = '',
        string $applicationType = 'Store Credit Applied'
    ): array {
        InvoiceSyncService::ensureAccountingSchema($conn);
        $conn->begin_transaction();
        try {
            $res = self::applyMultipleCreditMemosLocked($conn, $targetType, $targetId, $plan, $notes, $applicationType);
            $conn->commit();
        } catch (\Throwable $e) {
            $conn->rollback();
            throw $e;
        }

        foreach ($res['audit_items'] as $desc) {
            AuditLogService::writeActivity($conn, $desc, 'Credit Memo');
        }
        unset($res['audit_items']);
        return $res;
    }

    /**
     * Executes multi-credit-memo plan allocation inside an active DB transaction.
     */
    public static function applyMultipleCreditMemosLocked(
        mysqli $conn,
        string $targetType,
        int $targetId,
        array $plan,
        string $notes = '',
        string $applicationType = 'Store Credit Applied'
    ): array {
        $cleanType = strtoupper(trim($targetType)) === 'MAIN_TRACKER' ? 'MAIN_TRACKER' : 'ERP_INVOICE';
        $allocMode = ((string)($plan['allocation'] ?? 'auto') === 'manual') ? 'manual' : 'auto';
        $reqAmt = round((float)($plan['requested_amount'] ?? $plan['amount'] ?? 0), 2);
        $manualItems = is_array($plan['items'] ?? null) ? $plan['items'] : [];

        $applications = [];
        $appliedTotal = 0.0;
        $auditItems = [];

        $targetInfo = self::getTargetInvoiceMeta($conn, $cleanType, $targetId, true);
        if (!$targetInfo) {
            throw new \RuntimeException('Target invoice not found.', 404);
        }
        if ($targetInfo['balance_due'] <= 0.004 || strcasecmp($targetInfo['status'], 'Cancelled') === 0 || strcasecmp($targetInfo['status'], 'Draft') === 0) {
            throw new \RuntimeException('Target invoice has no unpaid balance available for credit application.', 409);
        }
        $invoiceNo = (string)$targetInfo['invoice_no'];
        $startBalance = (float)$targetInfo['balance_due'];

        $available = Connection::fetchAll(
            $conn,
            "SELECT creditmemo_id, date, credit_no, balance_credit, applied_amount, remaining_credit, status, reason, source_invoice_no
             FROM credit_memo
             WHERE customer_id = ?
               AND status IN ('Available', 'Partially Applied')
               AND remaining_credit > 0.004
             ORDER BY date ASC, creditmemo_id ASC
             FOR UPDATE",
            'i',
            [(int)$targetInfo['customer_id']]
        );

        $calc = self::allocateCreditAmounts($available, $startBalance, $allocMode, $reqAmt, $manualItems);
        if (empty($calc['allocations']) || $calc['applied_total'] <= 0.004) {
            throw new \InvalidArgumentException('No eligible available Store Credit amount was selected to apply.');
        }

        foreach ($calc['allocations'] as $alloc) {
            $res = self::applyCreditMemoLocked(
                $conn,
                (int)$alloc['creditmemo_id'],
                $cleanType,
                $targetId,
                (float)$alloc['amount'],
                $notes,
                $applicationType
            );
            $applications[] = [
                'app_id'         => (int)$res['app_id'],
                'creditmemo_id'  => (int)$alloc['creditmemo_id'],
                'credit_no'      => (string)$alloc['credit_no'],
                'applied_amount' => (float)$res['applied_amount'],
            ];
            $auditItems[] = $res['audit_description'];
            $appliedTotal = round($appliedTotal + (float)$res['applied_amount'], 2);
        }

        return [
            'applied_total'         => $appliedTotal,
            'applications'          => $applications,
            'unfulfilled_amount'    => $calc['unfulfilled_amount'],
            'invoice_no'            => $invoiceNo,
            'remaining_balance_due' => max(0.0, round($startBalance - $appliedTotal, 2)),
            'audit_items'           => $auditItems,
        ];
    }

    /**
     * Lists unpaid invoices (OneUp ERP + non-ERP Main Tracker) eligible to receive a Credit Memo.
     */
    public static function listCustomerOpenInvoicesForCredit(mysqli $conn, int $customerId): array
    {
        InvoiceSyncService::ensureAccountingSchema($conn);
        if ($customerId <= 0) {
            return [];
        }

        $results = [];
        if (Connection::tableExists($conn, 'erp_invoices')) {
            $hasBal = Connection::columnExists($conn, 'erp_invoices', 'balance_due');
            $sql = $hasBal
                ? "SELECT erp_invoice_id AS id, 'ERP_INVOICE' AS target_type, invoice_no, invoice_date, total_amount, balance_due, status
                   FROM erp_invoices
                   WHERE customer_id = ? AND status = 'Unpaid' AND balance_due > 0.004
                   ORDER BY invoice_date DESC, erp_invoice_id DESC"
                : "SELECT erp_invoice_id AS id, 'ERP_INVOICE' AS target_type, invoice_no, invoice_date, total_amount, total_amount AS balance_due, status
                   FROM erp_invoices
                   WHERE customer_id = ? AND status = 'Unpaid'
                   ORDER BY invoice_date DESC, erp_invoice_id DESC";
            foreach (Connection::fetchAll($conn, $sql, 'i', [$customerId]) as $row) {
                $results[] = $row;
            }
        }

        if (Connection::tableExists($conn, 'mgp_maintracker')) {
            $hasErpId = Connection::columnExists($conn, 'mgp_maintracker', 'erp_invoice_id');
            $hasBal = Connection::columnExists($conn, 'mgp_maintracker', 'balance_due');
            $extraFilter = $hasErpId ? ' AND (erp_invoice_id IS NULL OR erp_invoice_id = 0)' : '';
            $balCol = $hasBal ? 'COALESCE(balance_due, total_amount - amount_paid - credit_applied, total_amount)' : 'total_amount';
            $mtSql = "SELECT mgptracker_id AS id, 'MAIN_TRACKER' AS target_type, inv_no AS invoice_no, date AS invoice_date, total_amount, {$balCol} AS balance_due, payment_status AS status
                      FROM mgp_maintracker
                      WHERE customerID = ?
                        AND (is_deleted = 0 OR is_deleted IS NULL)
                        {$extraFilter}
                        AND UPPER(TRIM(COALESCE(payment_status, ''))) NOT IN ('PAID', 'PAID IN ONE UP', 'WEBSITE PAID', 'PAYLINK PAID', 'CANCELLED', 'DECLINE', 'DRAFT')
                      ORDER BY date DESC, mgptracker_id DESC";
            foreach (Connection::fetchAll($conn, $mtSql, 'i', [$customerId]) as $row) {
                if ((float)$row['balance_due'] > 0.004) {
                    $results[] = $row;
                }
            }
        }

        return $results;
    }

    private static function ensureCreditMemoItemsSchema(mysqli $conn): void
    {
        Connection::runSchemaOnce($conn, 'schema_v_credit_memo_items', '1', static function (mysqli $db): void {
            if (Connection::tableExists($db, 'credit_memo') && !Connection::columnExists($db, 'credit_memo', 'subtotal')) {
                try {
                    @$db->query(
                        "ALTER TABLE `credit_memo`
                         ADD COLUMN `recipient_contact` VARCHAR(150) NULL AFTER `notes`,
                         ADD COLUMN `address` TEXT NULL AFTER `recipient_contact`,
                         ADD COLUMN `payment_terms` VARCHAR(100) NULL DEFAULT 'Due on receipt' AFTER `address`,
                         ADD COLUMN `subtotal` DECIMAL(12,2) NOT NULL DEFAULT 0.00 AFTER `payment_terms`,
                         ADD COLUMN `discount_rate` DECIMAL(6,2) NOT NULL DEFAULT 0.00 AFTER `subtotal`,
                         ADD COLUMN `discount_amount` DECIMAL(12,2) NOT NULL DEFAULT 0.00 AFTER `discount_rate`"
                    );
                } catch (\Throwable $e) {
                    // Ignore cleanly if DDL is restricted
                }
            }
            if (!Connection::tableExists($db, 'erp_credit_memo_items')) {
                try {
                    @$db->query(
                        "CREATE TABLE IF NOT EXISTS `erp_credit_memo_items` (
                            `cm_item_id` INT AUTO_INCREMENT PRIMARY KEY,
                            `creditmemo_id` INT NOT NULL,
                            `product_id` INT NULL,
                            `sku` VARCHAR(60) NULL,
                            `description` VARCHAR(255) NOT NULL,
                            `pack_qty` DECIMAL(12,2) NOT NULL DEFAULT 1.00,
                            `qty` DECIMAL(12,2) NOT NULL DEFAULT 1.00,
                            `unit_price` DECIMAL(12,2) NOT NULL DEFAULT 0.00,
                            `discount_pct` DECIMAL(6,2) NOT NULL DEFAULT 0.00,
                            `line_total` DECIMAL(12,2) NOT NULL DEFAULT 0.00,
                            `location` VARCHAR(120) NULL DEFAULT 'MAIN WAREHOUSE',
                            INDEX `idx_cm_items_cm` (`creditmemo_id`)
                        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
                    );
                } catch (\Throwable $e) {
                    // Ignore cleanly if DDL is restricted
                }
            }
        });
    }

    public static function ensureApprovalSchema(mysqli $conn): void
    {
        Connection::runSchemaOnce($conn, 'schema_v_credit_memo_approval', '1', static function (mysqli $db): void {
            if (!Connection::tableExists($db, 'credit_memo') || Connection::columnExists($db, 'credit_memo', 'approved_by_id')) {
                return;
            }
            try {
                @$db->query(
                    "ALTER TABLE `credit_memo`
                     ADD COLUMN `submitted_by_id` INT NULL AFTER `uploaded_at`,
                     ADD COLUMN `submitted_by_name` VARCHAR(150) NULL AFTER `submitted_by_id`,
                     ADD COLUMN `approved_by_id` INT NULL AFTER `submitted_by_name`,
                     ADD COLUMN `approved_by_name` VARCHAR(150) NULL AFTER `approved_by_id`,
                     ADD COLUMN `approved_at` DATETIME NULL AFTER `approved_by_name`,
                     ADD COLUMN `approval_notes` TEXT NULL AFTER `approved_at`"
                );
            } catch (\Throwable $e) {
                // Ignore cleanly if DDL is restricted
            }
        });
    }

    /**
     * Creates a Credit Memo inside OneUp ERP (with optional PDF & Incident Report upload),
     * auto-applying directly if linked to an Unpaid invoice or holding as Available Store Credit if Paid.
     * Submissions by Agents (EMPLOYEE) are always placed in 'Pending Approval' for Admin review.
     */
    public static function createCreditMemo(
        mysqli $conn,
        array $input,
        ?array $cmPdfFile = null,
        ?array $irPdfFile = null,
        string $actorRole = 'ADMIN'
    ): array {
        InvoiceSyncService::ensureAccountingSchema($conn);
        self::ensureCreditMemoItemsSchema($conn);
        self::ensureApprovalSchema($conn);

        $isAgentSubmission = (strtoupper(trim($actorRole)) === 'EMPLOYEE');

        $customerId = (int)($input['customer_id'] ?? 0);
        $pharmacyName = trim((string)($input['pharmacy_name'] ?? ''));
        if ($customerId > 0) {
            $cRow = Connection::fetchOne(
                $conn,
                'SELECT customer_id, customer_name FROM customer WHERE customer_id = ? AND (is_deleted = 0 OR is_deleted IS NULL) LIMIT 1',
                'i',
                [$customerId]
            );
            if (!$cRow) {
                throw new \InvalidArgumentException('Selected Pharmacy / Customer was not found or is archived.');
            }
            $pharmacyName = (string)($cRow['customer_name'] ?? '');
        } elseif ($pharmacyName !== '') {
            $cRow = Connection::fetchOne(
                $conn,
                'SELECT customer_id, customer_name FROM customer WHERE LOWER(TRIM(customer_name)) = LOWER(TRIM(?)) AND (is_deleted = 0 OR is_deleted IS NULL) LIMIT 1',
                's',
                [$pharmacyName]
            );
            if ($cRow) {
                $customerId = (int)$cRow['customer_id'];
                $pharmacyName = (string)$cRow['customer_name'];
            }
        }
        if ($customerId <= 0 || $pharmacyName === '') {
            throw new \InvalidArgumentException('Please select a valid active Pharmacy / Customer.');
        }

        $cmDate = preg_match('/^\d{4}-\d{2}-\d{2}$/', trim((string)($input['date'] ?? '')))
            ? trim((string)$input['date'])
            : date('Y-m-d');
        $creditNo = mb_substr(trim((string)($input['credit_no'] ?? '')), 0, 100);
        $autoGenerateCode = ($creditNo === '');
        $insertCreditNo = $autoGenerateCode ? ('TMP-' . bin2hex(random_bytes(8))) : $creditNo;

        $rawItems = $input['items'] ?? [];
        if (is_string($rawItems)) {
            $decoded = json_decode($rawItems, true);
            $rawItems = is_array($decoded) ? $decoded : [];
        }
        $validItems = array_values(array_filter(
            is_array($rawItems) ? $rawItems : [],
            static fn($it) => is_array($it) && trim((string)($it['description'] ?? '')) !== ''
        ));

        $discRate = min(100.0, max(0.0, (float)($input['discount_rate'] ?? 0)));
        if (!empty($validItems)) {
            $calc = ErpService::computeTotals($validItems, $discRate);
            $subtotal = $calc['subtotal'];
            $discAmt = $calc['discAmt'];
            $amount = $calc['total'];
        } else {
            $amount = round(abs((float)str_replace([',', '$', ' '], '', (string)($input['balance_credit'] ?? '0'))), 2);
            $subtotal = $amount;
            $discAmt = 0.0;
        }
        if ($amount <= 0.0) {
            throw new \InvalidArgumentException('Credit amount (or item total) must be greater than zero.');
        }

        $reason = trim((string)($input['reason'] ?? 'Damaged Items')) ?: 'Damaged Items';
        $notes = trim((string)($input['notes'] ?? ''));
        $recipient = mb_substr(trim((string)($input['recipient_contact'] ?? '')), 0, 150);
        $address = trim((string)($input['address'] ?? ''));
        $paymentTerms = mb_substr(trim((string)($input['payment_terms'] ?? 'Due on receipt')) ?: 'Due on receipt', 0, 100);
        $sourceInvId = !empty($input['source_invoice_id']) ? (int)$input['source_invoice_id'] : null;
        $sourceMtId = !empty($input['source_main_tracker_id']) ? (int)$input['source_main_tracker_id'] : null;
        $sourceInvNo = trim((string)($input['source_invoice_no'] ?? ''));

        $cmFileName = '';
        $irFileName = '';

        if ($cmPdfFile && !empty($cmPdfFile['tmp_name'])) {
            $check = mdash_validate_pdf_upload($cmPdfFile, 15 * 1024 * 1024);
            if (!$check['ok']) {
                throw new \InvalidArgumentException($check['error']);
            }
            $cmFileName = time() . '_' . bin2hex(random_bytes(6)) . '.pdf';
            $dest = mdash_storage_path('credit_memos') . DIRECTORY_SEPARATOR . $cmFileName;
            if (!move_uploaded_file($cmPdfFile['tmp_name'], $dest)) {
                throw new \RuntimeException('Failed to store Credit Memo PDF.');
            }
        }

        if ($irPdfFile && !empty($irPdfFile['tmp_name'])) {
            $checkIr = mdash_validate_pdf_upload($irPdfFile, 20 * 1024 * 1024);
            if (!$checkIr['ok']) {
                throw new \InvalidArgumentException($checkIr['error']);
            }
            $irFileName = 'IR_' . time() . '_' . bin2hex(random_bytes(6)) . '.pdf';
            $destIr = mdash_storage_path('incident_reports') . DIRECTORY_SEPARATOR . $irFileName;
            if (!move_uploaded_file($irPdfFile['tmp_name'], $destIr)) {
                throw new \RuntimeException('Failed to store Incident Report PDF.');
            }
        }

        $userId = (int)($_SESSION['user_id'] ?? 0);
        $actorName = mb_substr((string)($_SESSION['full_name'] ?? $_SESSION['username'] ?? 'User'), 0, 100);
        $hasExt = Connection::columnExists($conn, 'credit_memo', 'remaining_credit');
        $hasApproval = Connection::columnExists($conn, 'credit_memo', 'approved_by_id');
        $initialStatus = $isAgentSubmission ? 'Pending Approval' : 'Available';
        $initialRemaining = $isAgentSubmission ? 0.00 : $amount;

        if ($sourceInvId && $sourceInvNo === '' && Connection::tableExists($conn, 'erp_invoices')) {
            $srcInv = Connection::fetchOne($conn, 'SELECT invoice_no FROM erp_invoices WHERE erp_invoice_id = ? LIMIT 1', 'i', [$sourceInvId]);
            $sourceInvNo = (string)($srcInv['invoice_no'] ?? '');
        } elseif ($sourceMtId && $sourceInvNo === '' && Connection::tableExists($conn, 'mgp_maintracker')) {
            $srcMt = Connection::fetchOne($conn, 'SELECT inv_no FROM mgp_maintracker WHERE mgptracker_id = ? LIMIT 1', 'i', [$sourceMtId]);
            $sourceInvNo = (string)($srcMt['inv_no'] ?? '');
        }

        $cmId = 0;
        $autoApplied = false;
        $conn->begin_transaction();
        try {
            if ($hasExt) {
                $cmId = Connection::insert(
                    $conn,
                    "INSERT INTO credit_memo
                        (customer_id, source_invoice_id, source_invoice_no, source_main_tracker_id, date, pharmacy_name, credit_no, balance_credit, applied_amount, remaining_credit, status, reason, notes, creditfile, uploaded_by, uploaded_at, IRfile)
                     VALUES (?, ?, ?, ?, ?, ?, ?, ?, 0.00, ?, ?, ?, ?, ?, ?, NOW(), ?)",
                    'iisisssddssssss',
                    [
                        $customerId,
                        $sourceInvId,
                        $sourceInvNo !== '' ? $sourceInvNo : null,
                        $sourceMtId,
                        $cmDate,
                        $pharmacyName,
                        $insertCreditNo,
                        $amount,
                        $initialRemaining,
                        $initialStatus,
                        $reason,
                        $notes !== '' ? $notes : null,
                        $cmFileName,
                        $actorName,
                        $irFileName,
                    ]
                );
            } else {
                $cmId = Connection::insert(
                    $conn,
                    "INSERT INTO credit_memo (customer_id, date, pharmacy_name, credit_no, balance_credit, creditfile, uploaded_by, uploaded_at, IRfile)
                     VALUES (?, ?, ?, ?, ?, ?, ?, NOW(), ?)",
                    'isssdsss',
                    [$customerId, $cmDate, $pharmacyName, $insertCreditNo, $amount, $cmFileName, $actorName, $irFileName]
                );
            }

            if ($autoGenerateCode) {
                $creditNo = 'CM-' . (1000 + $cmId);
                Connection::execute($conn, 'UPDATE credit_memo SET credit_no = ? WHERE creditmemo_id = ?', 'si', [$creditNo, $cmId]);
            }

            if ($hasApproval) {
                if ($isAgentSubmission) {
                    Connection::execute(
                        $conn,
                        'UPDATE credit_memo SET submitted_by_id = ?, submitted_by_name = ? WHERE creditmemo_id = ?',
                        'isi',
                        [$userId ?: null, $actorName, $cmId]
                    );
                } else {
                    Connection::execute(
                        $conn,
                        'UPDATE credit_memo SET submitted_by_id = ?, submitted_by_name = ?, approved_by_id = ?, approved_by_name = ?, approved_at = NOW() WHERE creditmemo_id = ?',
                        'isisi',
                        [$userId ?: null, $actorName, $userId ?: null, $actorName, $cmId]
                    );
                }
            }

            if (Connection::columnExists($conn, 'credit_memo', 'subtotal')) {
                Connection::execute(
                    $conn,
                    'UPDATE credit_memo SET recipient_contact = ?, address = ?, payment_terms = ?, subtotal = ?, discount_rate = ?, discount_amount = ? WHERE creditmemo_id = ?',
                    'sssdddi',
                    [$recipient !== '' ? $recipient : null, $address !== '' ? $address : null, $paymentTerms, $subtotal, $discRate, $discAmt, $cmId]
                );
            }

            if (!empty($validItems) && Connection::tableExists($conn, 'erp_credit_memo_items')) {
                ErpService::insertDocumentItems($conn, 'erp_credit_memo_items', 'creditmemo_id', $cmId, $validItems);
            }

            // Direct link only for non-agent (pre-approved) Credit Memos
            if (!$isAgentSubmission && $hasExt && ($sourceInvId || $sourceMtId)) {
                $targetType = $sourceInvId ? 'ERP_INVOICE' : 'MAIN_TRACKER';
                $targetId = (int)($sourceInvId ?: $sourceMtId);
                $targetMeta = self::getTargetInvoiceMeta($conn, $targetType, $targetId, true);
                if ($targetMeta && (float)$targetMeta['balance_due'] > 0.004) {
                    $applyAmt = min($amount, (float)$targetMeta['balance_due']);
                    self::applyCreditMemoLocked(
                        $conn,
                        $cmId,
                        $targetType,
                        $targetId,
                        $applyAmt,
                        "Direct link on Credit Memo creation ({$reason})",
                        'Direct Invoice Credit'
                    );
                    $autoApplied = true;
                }
            }

            $conn->commit();
        } catch (\Throwable $e) {
            $conn->rollback();
            if ($cmFileName !== '') {
                @unlink(mdash_storage_path('credit_memos') . DIRECTORY_SEPARATOR . $cmFileName);
            }
            if ($irFileName !== '') {
                @unlink(mdash_storage_path('incident_reports') . DIRECTORY_SEPARATOR . $irFileName);
            }
            if ($e instanceof \RuntimeException && str_contains($e->getMessage(), 'Duplicate entry')) {
                throw new \RuntimeException("Credit Memo number '{$creditNo}' already exists.", 409, $e);
            }
            throw $e;
        }

        if ($isAgentSubmission) {
            AuditLogService::writeActivity(
                $conn,
                "{$actorName} submitted Credit Memo #{$creditNo} for {$pharmacyName} ($" . number_format($amount, 2) . ", {$reason}) — Pending Admin Approval.",
                'Credit Memo'
            );

            AuditLogService::notifyRoles(
                $conn,
                ['ADMIN'],
                'credit_memo_pending',
                "Credit Memo Pending Approval #{$creditNo}",
                "{$actorName} submitted Credit Memo #{$creditNo} for {$pharmacyName} ($" . number_format($amount, 2) . " - {$reason}) awaiting Admin approval.",
                NotificationService::buildSafeLink('/credit-memos', [
                    'status'       => 'Pending Approval',
                    'highlight_cm' => $cmId,
                    'credit_no'    => $creditNo,
                ]),
                $actorName
            );
        } else {
            AuditLogService::writeActivity(
                $conn,
                "{$actorName} created Credit Memo #{$creditNo} for {$pharmacyName} ($" . number_format($amount, 2) . ", {$reason})" . ($autoApplied ? ' — directly applied to unpaid invoice.' : ' — held as Available Store Credit.'),
                'Credit Memo'
            );

            AuditLogService::notifyRoles(
                $conn,
                ['ACCOUNTING', 'ADMIN_SALES'],
                'credit_memo',
                "New Credit Memo #{$creditNo}",
                "{$actorName} recorded Credit Memo #{$creditNo} for {$pharmacyName} ($" . number_format($amount, 2) . " - {$reason}).",
                NotificationService::buildSafeLink('/credit-memos', [
                    'highlight_cm' => $cmId,
                    'credit_no'    => $creditNo,
                ]),
                $actorName
            );
        }

        return Connection::fetchOne($conn, 'SELECT * FROM credit_memo WHERE creditmemo_id = ? LIMIT 1', 'i', [$cmId]) ?: ['creditmemo_id' => $cmId];
    }

    /**
     * Admin approval or rejection of an Agent-submitted Credit Memo ('Pending Approval').
     */
    public static function reviewCreditMemo(
        mysqli $conn,
        int $creditMemoId,
        string $decision,
        string $notes = ''
    ): array {
        InvoiceSyncService::ensureAccountingSchema($conn);
        self::ensureApprovalSchema($conn);

        if ($creditMemoId <= 0) {
            throw new \InvalidArgumentException('Invalid Credit Memo ID.');
        }
        $decisionNorm = strtolower(trim($decision));
        if (!in_array($decisionNorm, ['approve', 'reject'], true)) {
            throw new \InvalidArgumentException('Decision must be approve or reject.');
        }

        $cleanNotes = trim($notes);
        $userId = (int)($_SESSION['user_id'] ?? 0);
        $actorName = mb_substr((string)($_SESSION['full_name'] ?? $_SESSION['username'] ?? 'Admin'), 0, 100);
        $hasApproval = Connection::columnExists($conn, 'credit_memo', 'approved_by_id');
        $autoApplied = false;
        $cm = null;

        $conn->begin_transaction();
        try {
            $cm = Connection::fetchOne($conn, 'SELECT * FROM credit_memo WHERE creditmemo_id = ? LIMIT 1 FOR UPDATE', 'i', [$creditMemoId]);
            if (!$cm) {
                throw new \RuntimeException('Credit Memo not found.', 404);
            }
            if ((string)($cm['status'] ?? '') !== 'Pending Approval') {
                throw new \RuntimeException('Only Credit Memos pending approval can be reviewed.', 409);
            }

            $amount = round((float)($cm['balance_credit'] ?? 0), 2);
            if ($decisionNorm === 'approve') {
                if ($hasApproval) {
                    Connection::execute(
                        $conn,
                        "UPDATE credit_memo
                         SET status = 'Available', applied_amount = 0.00, remaining_credit = ?,
                             approved_by_id = ?, approved_by_name = ?, approved_at = NOW(), approval_notes = ?
                         WHERE creditmemo_id = ?",
                        'dissi',
                        [$amount, $userId ?: null, $actorName, $cleanNotes !== '' ? $cleanNotes : null, $creditMemoId]
                    );
                } else {
                    Connection::execute(
                        $conn,
                        "UPDATE credit_memo SET status = 'Available', applied_amount = 0.00, remaining_credit = ? WHERE creditmemo_id = ?",
                        'di',
                        [$amount, $creditMemoId]
                    );
                }

                $sourceInvId = !empty($cm['source_invoice_id']) ? (int)$cm['source_invoice_id'] : 0;
                $sourceMtId = !empty($cm['source_main_tracker_id']) ? (int)$cm['source_main_tracker_id'] : 0;
                if ($sourceInvId > 0 || $sourceMtId > 0) {
                    $targetType = $sourceInvId > 0 ? 'ERP_INVOICE' : 'MAIN_TRACKER';
                    $targetId = $sourceInvId > 0 ? $sourceInvId : $sourceMtId;
                    $targetMeta = self::getTargetInvoiceMeta($conn, $targetType, $targetId, true);
                    if ($targetMeta && (float)$targetMeta['balance_due'] > 0.004) {
                        $applyAmt = min($amount, (float)$targetMeta['balance_due']);
                        self::applyCreditMemoLocked(
                            $conn,
                            $creditMemoId,
                            $targetType,
                            $targetId,
                            $applyAmt,
                            'Direct link applied upon Admin approval',
                            'Direct Invoice Credit'
                        );
                        $autoApplied = true;
                    }
                }
            } else {
                if ($hasApproval) {
                    Connection::execute(
                        $conn,
                        "UPDATE credit_memo
                         SET status = 'Rejected', remaining_credit = 0.00,
                             approved_by_id = ?, approved_by_name = ?, approved_at = NOW(), approval_notes = ?
                         WHERE creditmemo_id = ?",
                        'issi',
                        [$userId ?: null, $actorName, $cleanNotes !== '' ? $cleanNotes : null, $creditMemoId]
                    );
                } else {
                    Connection::execute(
                        $conn,
                        "UPDATE credit_memo SET status = 'Rejected', remaining_credit = 0.00 WHERE creditmemo_id = ?",
                        'i',
                        [$creditMemoId]
                    );
                }
            }
            $conn->commit();
        } catch (\Throwable $e) {
            $conn->rollback();
            throw $e;
        }

        $creditNo = (string)($cm['credit_no'] ?? ('#' . $creditMemoId));
        $pharmacy = (string)($cm['pharmacy_name'] ?? '');
        $amtStr = '$' . number_format((float)($cm['balance_credit'] ?? 0), 2);
        $submitterId = (int)($cm['submitted_by_id'] ?? 0);

        if ($decisionNorm === 'approve') {
            $cmLink = NotificationService::buildSafeLink('/credit-memos', [
                'highlight_cm' => $creditMemoId,
                'credit_no'    => $creditNo,
            ]);
            AuditLogService::writeActivity(
                $conn,
                "{$actorName} approved Credit Memo #{$creditNo} for {$pharmacy} ({$amtStr})" . ($autoApplied ? ' and applied to linked invoice.' : ' as Available Store Credit.'),
                'Credit Memo'
            );
            ErpDirectoryService::notifyUser(
                $conn,
                $submitterId,
                'credit_memo_approved',
                "Credit Memo Approved #{$creditNo}",
                "{$actorName} approved your Credit Memo #{$creditNo} for {$pharmacy} ({$amtStr})." . ($cleanNotes !== '' ? " Note: {$cleanNotes}" : ''),
                $cmLink,
                $actorName
            );
            AuditLogService::notifyRoles(
                $conn,
                ['ACCOUNTING', 'ADMIN_SALES'],
                'credit_memo',
                "Credit Memo Approved #{$creditNo}",
                "{$actorName} approved Credit Memo #{$creditNo} for {$pharmacy} ({$amtStr}).",
                $cmLink,
                $actorName
            );
        } else {
            AuditLogService::writeActivity(
                $conn,
                "{$actorName} rejected Credit Memo #{$creditNo} for {$pharmacy} ({$amtStr})." . ($cleanNotes !== '' ? " Reason: {$cleanNotes}" : ''),
                'Credit Memo'
            );
            ErpDirectoryService::notifyUser(
                $conn,
                $submitterId,
                'credit_memo_rejected',
                "Credit Memo Rejected #{$creditNo}",
                "{$actorName} rejected your Credit Memo #{$creditNo} for {$pharmacy} ({$amtStr})." . ($cleanNotes !== '' ? " Reason: {$cleanNotes}" : ''),
                NotificationService::buildSafeLink('/credit-memos', [
                    'status'       => 'Rejected',
                    'highlight_cm' => $creditMemoId,
                    'credit_no'    => $creditNo,
                ]),
                $actorName
            );
        }

        return Connection::fetchOne($conn, 'SELECT * FROM credit_memo WHERE creditmemo_id = ? LIMIT 1', 'i', [$creditMemoId]) ?: ['creditmemo_id' => $creditMemoId];
    }

    /**
     * Applies available Credit Memo funds against an Unpaid invoice (Direct link or Store Credit carry-over).
     */
    public static function applyCreditMemo(
        mysqli $conn,
        int $creditMemoId,
        string $targetType,
        int $targetId,
        float $amountToApply,
        string $notes = '',
        string $applicationType = 'Store Credit Applied'
    ): array {
        InvoiceSyncService::ensureAccountingSchema($conn);

        if ($creditMemoId <= 0 || $targetId <= 0) {
            throw new \InvalidArgumentException('Credit Memo ID and Target Invoice ID are required.');
        }

        $conn->begin_transaction();
        try {
            $res = self::applyCreditMemoLocked(
                $conn,
                $creditMemoId,
                $targetType,
                $targetId,
                $amountToApply,
                $notes,
                $applicationType
            );
            $conn->commit();
        } catch (\Throwable $e) {
            $conn->rollback();
            throw $e;
        }

        AuditLogService::writeActivity($conn, $res['audit_description'], 'Credit Memo');

        return [
            'app_id'         => $res['app_id'],
            'applied_amount' => $res['applied_amount'],
            'invoice_no'     => $res['invoice_no'],
        ];
    }

    /**
     * Executes credit memo application inside an active DB transaction using SELECT ... FOR UPDATE locks
     * on both the credit memo and target invoice rows.
     */
    private static function applyCreditMemoLocked(
        mysqli $conn,
        int $creditMemoId,
        string $targetType,
        int $targetId,
        float $amountToApply,
        string $notes = '',
        string $applicationType = 'Store Credit Applied'
    ): array {
        $cm = Connection::fetchOne($conn, 'SELECT * FROM credit_memo WHERE creditmemo_id = ? LIMIT 1 FOR UPDATE', 'i', [$creditMemoId]);
        if (!$cm) {
            throw new \RuntimeException('Credit Memo not found.', 404);
        }

        $cmCustId = (int)($cm['customer_id'] ?? 0);
        if ($cmCustId <= 0) {
            throw new \RuntimeException('This Credit Memo is not assigned to a customer. Please edit and assign a Customer before applying store credit.', 409);
        }

        if (in_array((string)($cm['status'] ?? ''), ['Legacy', 'Void', 'Pending Approval', 'Rejected'], true)) {
            throw new \RuntimeException('This Credit Memo is not active for store credit application.', 409);
        }

        $appSum = Connection::fetchOne(
            $conn,
            'SELECT COALESCE(SUM(applied_amount), 0) AS applied FROM erp_credit_memo_applications WHERE creditmemo_id = ? AND is_reversed = 0 FOR UPDATE',
            'i',
            [$creditMemoId]
        );
        $totalCredit = round((float)($cm['balance_credit'] ?? 0), 2);
        $alreadyApplied = round((float)($appSum['applied'] ?? 0), 2);
        $remaining = max(0.0, round($totalCredit - $alreadyApplied, 2));
        if ($remaining <= 0.004) {
            throw new \RuntimeException('This Credit Memo has no remaining available store credit.', 409);
        }

        $applyAmt = round($amountToApply, 2);
        if ($applyAmt <= 0.0) {
            throw new \InvalidArgumentException('Amount to apply must be greater than zero.');
        }
        if ($applyAmt > $remaining + 0.005) {
            throw new \InvalidArgumentException('Amount exceeds remaining available credit ($' . number_format($remaining, 2) . ').');
        }

        $cleanType = strtoupper(trim($targetType)) === 'MAIN_TRACKER' ? 'MAIN_TRACKER' : 'ERP_INVOICE';
        $targetInfo = self::getTargetInvoiceMeta($conn, $cleanType, $targetId, true);
        if (!$targetInfo) {
            throw new \RuntimeException('Target invoice not found.', 404);
        }
        if ($cmCustId !== (int)$targetInfo['customer_id']) {
            throw new \InvalidArgumentException('Credit Memo belongs to a different customer than the selected invoice.');
        }
        if ($targetInfo['balance_due'] <= 0.004 || strcasecmp($targetInfo['status'], 'Cancelled') === 0 || strcasecmp($targetInfo['status'], 'Draft') === 0) {
            throw new \RuntimeException('Target invoice has no unpaid balance available for credit application.', 409);
        }
        if ($applyAmt > $targetInfo['balance_due'] + 0.005) {
            $applyAmt = $targetInfo['balance_due'];
        }

        $userId = (int)($_SESSION['user_id'] ?? 0);
        $actorName = (string)($_SESSION['full_name'] ?? $_SESSION['username'] ?? 'User');
        $erpInvId = $cleanType === 'ERP_INVOICE' ? $targetId : ($targetInfo['erp_invoice_id'] ?: null);
        $mtId = $cleanType === 'MAIN_TRACKER' ? $targetId : ($targetInfo['main_tracker_id'] ?: null);

        $appId = Connection::insert(
            $conn,
            "INSERT INTO erp_credit_memo_applications
                (creditmemo_id, customer_id, target_type, erp_invoice_id, mgptracker_id, invoice_no, applied_amount, application_type, notes, applied_by, applied_by_name, applied_at)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, NOW())",
            'iisiisdssis',
            [
                $creditMemoId,
                $cmCustId,
                $cleanType,
                $erpInvId,
                $mtId,
                $targetInfo['invoice_no'],
                $applyAmt,
                $applicationType ?: 'Store Credit Applied',
                trim($notes) !== '' ? trim($notes) : null,
                $userId,
                $actorName,
            ]
        );

        self::refreshCreditMemoTotals($conn, $creditMemoId);
        InvoiceSyncService::recalculateInvoiceSettlement($conn, $erpInvId, $mtId, $targetInfo['invoice_no'], $cmCustId);

        return [
            'app_id'            => $appId,
            'applied_amount'    => $applyAmt,
            'invoice_no'        => $targetInfo['invoice_no'],
            'audit_description' => "{$actorName} applied $" . number_format($applyAmt, 2) . " from Credit Memo #{$cm['credit_no']} to Invoice {$targetInfo['invoice_no']}.",
        ];
    }

    /**
     * Reverses a Credit Memo application cleanly, restoring available store credit and reopening invoice balance.
     */
    public static function reverseApplication(mysqli $conn, int $appId, string $reason): array
    {
        InvoiceSyncService::ensureAccountingSchema($conn);
        $cleanReason = trim($reason);
        if ($appId <= 0 || $cleanReason === '') {
            throw new \InvalidArgumentException('Application ID and reversal reason are required.');
        }

        $actorName = (string)($_SESSION['full_name'] ?? $_SESSION['username'] ?? 'User');
        $app = null;

        $conn->begin_transaction();
        try {
            $app = Connection::fetchOne($conn, 'SELECT * FROM erp_credit_memo_applications WHERE app_id = ? LIMIT 1 FOR UPDATE', 'i', [$appId]);
            if (!$app) {
                throw new \RuntimeException('Credit Memo application not found.', 404);
            }
            if ((int)$app['is_reversed'] === 1) {
                throw new \RuntimeException('Credit Memo application is already reversed.', 409);
            }

            Connection::fetchOne($conn, 'SELECT creditmemo_id FROM credit_memo WHERE creditmemo_id = ? LIMIT 1 FOR UPDATE', 'i', [(int)$app['creditmemo_id']]);

            Connection::execute(
                $conn,
                'UPDATE erp_credit_memo_applications SET is_reversed = 1, reversed_by = ?, reversed_at = NOW(), reverse_reason = ? WHERE app_id = ?',
                'ssi',
                [$actorName, mb_substr($cleanReason, 0, 255), $appId]
            );

            self::refreshCreditMemoTotals($conn, (int)$app['creditmemo_id']);
            InvoiceSyncService::recalculateInvoiceSettlement(
                $conn,
                !empty($app['erp_invoice_id']) ? (int)$app['erp_invoice_id'] : null,
                !empty($app['mgptracker_id']) ? (int)$app['mgptracker_id'] : null,
                (string)$app['invoice_no'],
                (int)$app['customer_id']
            );
            $conn->commit();
        } catch (\Throwable $e) {
            $conn->rollback();
            throw $e;
        }

        AuditLogService::writeActivity(
            $conn,
            "{$actorName} reversed Credit Memo application #{$appId} ($" . number_format((float)$app['applied_amount'], 2) . " on {$app['invoice_no']}). Reason: {$cleanReason}",
            'Credit Memo'
        );

        return ['app_id' => $appId, 'reversed' => true];
    }

    /**
     * Activates a pre-migration 'Legacy' Credit Memo as Available Store Credit.
     */
    public static function activateLegacyCreditMemo(mysqli $conn, int $creditMemoId): array
    {
        InvoiceSyncService::ensureAccountingSchema($conn);
        $total = 0.0;
        $cm = null;

        $conn->begin_transaction();
        try {
            $cm = Connection::fetchOne($conn, 'SELECT * FROM credit_memo WHERE creditmemo_id = ? LIMIT 1 FOR UPDATE', 'i', [$creditMemoId]);
            if (!$cm) {
                throw new \RuntimeException('Credit Memo not found.', 404);
            }
            if ((string)($cm['status'] ?? '') !== 'Legacy') {
                throw new \RuntimeException('Only Legacy credit memos can be activated.', 409);
            }
            if ((int)($cm['customer_id'] ?? 0) <= 0) {
                throw new \RuntimeException('Please assign a Customer to this Legacy Credit Memo before activating Store Credit.', 409);
            }

            $total = round((float)($cm['balance_credit'] ?? 0), 2);
            if ($total <= 0.0) {
                throw new \InvalidArgumentException('Credit Memo balance must be greater than zero before activating.');
            }
            Connection::execute(
                $conn,
                "UPDATE credit_memo SET status = 'Available', applied_amount = 0.00, remaining_credit = ? WHERE creditmemo_id = ?",
                'di',
                [$total, $creditMemoId]
            );
            $conn->commit();
        } catch (\Throwable $e) {
            $conn->rollback();
            throw $e;
        }

        $actor = (string)($_SESSION['full_name'] ?? $_SESSION['username'] ?? 'User');
        AuditLogService::writeActivity($conn, "{$actor} activated Legacy Credit Memo #{$cm['credit_no']} ($" . number_format($total, 2) . ') as Available Store Credit.', 'Credit Memo');

        return ['creditmemo_id' => $creditMemoId, 'status' => 'Available', 'remaining_credit' => $total];
    }

    /**
     * Fetches full Credit Memo details (customer metadata + applications) for auto-generated PDF & preview.
     */
    public static function getCreditMemoDetail(mysqli $conn, int $id): ?array
    {
        InvoiceSyncService::ensureAccountingSchema($conn);
        self::ensureCreditMemoItemsSchema($conn);
        if ($id <= 0 || !Connection::tableExists($conn, 'credit_memo')) {
            return null;
        }

        $hasExt = Connection::columnExists($conn, 'credit_memo', 'remaining_credit');
        $hasLineCols = Connection::columnExists($conn, 'credit_memo', 'subtotal');
        $hasCustBilling = Connection::tableExists($conn, 'customer') && Connection::columnExists($conn, 'customer', 'billing_address');
        $hasCustShipping = Connection::tableExists($conn, 'customer') && Connection::columnExists($conn, 'customer', 'shipping_address');
        $hasCustAddr = Connection::tableExists($conn, 'customer') && Connection::columnExists($conn, 'customer', 'address');
        $hasCustEmail = Connection::tableExists($conn, 'customer') && Connection::columnExists($conn, 'customer', 'customer_email');

        $custAddrFallback = $hasCustAddr ? 'COALESCE(c.address, "")' : "''";
        $billingCol = $hasCustBilling ? 'COALESCE(c.billing_address, ' . $custAddrFallback . ')' : $custAddrFallback;
        $shippingCol = $hasCustShipping ? 'COALESCE(c.shipping_address, ' . $custAddrFallback . ')' : $custAddrFallback;
        $emailCol = $hasCustEmail ? 'COALESCE(c.customer_email, "")' : "''";
        $lineExtraCols = $hasLineCols
            ? ', cm.recipient_contact, cm.address, cm.payment_terms, cm.subtotal, cm.discount_rate, cm.discount_amount'
            : ", NULL AS recipient_contact, NULL AS address, 'Due on receipt' AS payment_terms, cm.balance_credit AS subtotal, 0.00 AS discount_rate, 0.00 AS discount_amount";

        $cols = $hasExt
            ? "cm.creditmemo_id, cm.customer_id, cm.source_invoice_id, cm.source_invoice_no, cm.source_main_tracker_id, cm.date, cm.pharmacy_name, cm.credit_no, cm.balance_credit, cm.applied_amount, cm.remaining_credit, cm.status, cm.reason, cm.notes, cm.creditfile, cm.IRfile, cm.uploaded_by, cm.uploaded_at{$lineExtraCols}"
            : "cm.creditmemo_id, cm.customer_id, NULL AS source_invoice_id, '' AS source_invoice_no, NULL AS source_main_tracker_id, cm.date, cm.pharmacy_name, cm.credit_no, cm.balance_credit, 0.00 AS applied_amount, cm.balance_credit AS remaining_credit, 'Legacy' AS status, 'Damaged Items' AS reason, '' AS notes, cm.creditfile, cm.IRfile, cm.uploaded_by, cm.uploaded_at{$lineExtraCols}";

        $row = Connection::fetchOne(
            $conn,
            "SELECT {$cols},
                    COALESCE(NULLIF(TRIM(c.customer_name), ''), cm.pharmacy_name, 'Unknown') AS customer_name,
                    {$billingCol} AS billing_address,
                    {$shippingCol} AS shipping_address,
                    {$emailCol} AS customer_email
             FROM credit_memo cm
             LEFT JOIN customer c ON c.customer_id = cm.customer_id
             WHERE cm.creditmemo_id = ? LIMIT 1",
            'i',
            [$id]
        );
        if (!$row) {
            return null;
        }

        $row['applications'] = [];
        if (Connection::tableExists($conn, 'erp_credit_memo_applications')) {
            $row['applications'] = Connection::fetchAll(
                $conn,
                'SELECT * FROM erp_credit_memo_applications WHERE creditmemo_id = ? ORDER BY app_id DESC',
                'i',
                [$id]
            );
        }

        $row['items'] = [];
        if (Connection::tableExists($conn, 'erp_credit_memo_items')) {
            $row['items'] = Connection::fetchAll(
                $conn,
                'SELECT * FROM erp_credit_memo_items WHERE creditmemo_id = ? ORDER BY cm_item_id ASC',
                'i',
                [$id]
            );
        }

        $totalCredit = round((float)($row['balance_credit'] ?? 0), 2);
        $appliedAmt = 0.0;
        foreach ($row['applications'] as $app) {
            if ((int)($app['is_reversed'] ?? 0) === 0) {
                $appliedAmt = round($appliedAmt + (float)($app['applied_amount'] ?? 0), 2);
            }
        }
        if ($hasExt) {
            $dbApplied = round((float)($row['applied_amount'] ?? 0), 2);
            if ($appliedAmt <= 0.004 && $dbApplied > 0.004) {
                $appliedAmt = $dbApplied;
            }
            $remCredit = isset($row['remaining_credit'])
                ? max(0.0, round((float)$row['remaining_credit'], 2))
                : max(0.0, round($totalCredit - $appliedAmt, 2));
        } else {
            $remCredit = max(0.0, round($totalCredit - $appliedAmt, 2));
        }

        $row['balance_credit'] = $totalCredit;
        $row['applied_amount'] = $appliedAmt;
        $row['remaining_credit'] = $remCredit;
        $row['cm_download_url'] = !empty($row['creditfile'])
            ? '/table_settings/download_document.php?type=credit_memo&id=' . $id . '&inline=1'
            : '';
        $row['generated_pdf_url'] = '/table_settings/erp_so_pdf.php?type=cm&id=' . $id;
        $row['generated_download_url'] = '/table_settings/erp_so_pdf.php?type=cm&id=' . $id . '&download=1';

        return $row;
    }

    public static function refreshCreditMemoTotals(mysqli $conn, int $creditMemoId): void
    {
        $cm = Connection::fetchOne($conn, 'SELECT balance_credit, status FROM credit_memo WHERE creditmemo_id = ? LIMIT 1 FOR UPDATE', 'i', [$creditMemoId]);
        if (!$cm || in_array((string)($cm['status'] ?? ''), ['Legacy', 'Void', 'Pending Approval', 'Rejected'], true)) {
            return;
        }

        $total = round((float)($cm['balance_credit'] ?? 0), 2);
        $sumRow = Connection::fetchOne(
            $conn,
            'SELECT COALESCE(SUM(applied_amount), 0) AS applied FROM erp_credit_memo_applications WHERE creditmemo_id = ? AND is_reversed = 0',
            'i',
            [$creditMemoId]
        );
        $applied = round((float)($sumRow['applied'] ?? 0), 2);
        if ($applied > $total + 0.005) {
            throw new \RuntimeException('Applied credit amount exceeds Credit Memo balance.', 409);
        }
        $remaining = max(0.0, round($total - $applied, 2));

        $status = 'Available';
        if ($remaining <= 0.004 && $total > 0) {
            $status = 'Fully Applied';
        } elseif ($applied > 0.004) {
            $status = 'Partially Applied';
        }

        Connection::execute(
            $conn,
            'UPDATE credit_memo SET applied_amount = ?, remaining_credit = ?, status = ? WHERE creditmemo_id = ?',
            'ddsi',
            [$applied, $remaining, $status, $creditMemoId]
        );
    }

    private static function getTargetInvoiceMeta(mysqli $conn, string $targetType, int $targetId, bool $forUpdate = false): ?array
    {
        $lockClause = $forUpdate ? ' FOR UPDATE' : '';
        if ($targetType === 'ERP_INVOICE' && Connection::tableExists($conn, 'erp_invoices')) {
            $row = Connection::fetchOne($conn, "SELECT * FROM erp_invoices WHERE erp_invoice_id = ? LIMIT 1{$lockClause}", 'i', [$targetId]);
            if (!$row) {
                return null;
            }
            $total = round((float)$row['total_amount'], 2);
            $paid = round((float)($row['amount_paid'] ?? 0), 2);
            $cred = round((float)($row['credit_applied'] ?? 0), 2);
            $bal = strcasecmp((string)$row['status'], 'Paid') === 0 ? 0.0 : max(0.0, round($total - $paid - $cred, 2));
            return [
                'erp_invoice_id'  => (int)$row['erp_invoice_id'],
                'main_tracker_id' => !empty($row['main_tracker_id']) ? (int)$row['main_tracker_id'] : null,
                'customer_id'     => (int)$row['customer_id'],
                'invoice_no'      => (string)$row['invoice_no'],
                'status'          => (string)$row['status'],
                'balance_due'     => $bal,
            ];
        }

        if ($targetType === 'MAIN_TRACKER' && Connection::tableExists($conn, 'mgp_maintracker')) {
            $row = Connection::fetchOne($conn, "SELECT * FROM mgp_maintracker WHERE mgptracker_id = ? AND (is_deleted = 0 OR is_deleted IS NULL) LIMIT 1{$lockClause}", 'i', [$targetId]);
            if (!$row) {
                return null;
            }
            $total = round((float)($row['total_amount'] ?? 0), 2);
            $paid = round((float)($row['amount_paid'] ?? 0), 2);
            $cred = round((float)($row['credit_applied'] ?? 0), 2);
            $paySt = strtoupper(trim((string)($row['payment_status'] ?? '')));
            $bal = in_array($paySt, ['PAID', 'PAID IN ONE UP', 'WEBSITE PAID', 'PAYLINK PAID', 'CANCELLED'], true)
                ? 0.0
                : max(0.0, round($total - $paid - $cred, 2));
            return [
                'erp_invoice_id'  => !empty($row['erp_invoice_id']) ? (int)$row['erp_invoice_id'] : null,
                'main_tracker_id' => (int)$row['mgptracker_id'],
                'customer_id'     => (int)$row['customerID'],
                'invoice_no'      => (string)$row['inv_no'],
                'status'          => InvoiceSyncService::canonicalizePaidAlias((string)($row['payment_status'] ?? 'PENDING')) ?: 'PENDING',
                'balance_due'     => $bal,
            ];
        }

        return null;
    }

    public static function uploadCreditMemoPdf(mysqli $conn, array $input, ?array $pdfFile): array
    {
        return CreditMemoPdfMutationService::uploadCreditMemoPdf($conn, $input, $pdfFile);
    }

    public static function updateCreditMemoRow(mysqli $conn, array $input): array
    {
        return CreditMemoPdfMutationService::updateCreditMemoRow($conn, $input);
    }

    public static function uploadIncidentReportPdf(mysqli $conn, int $creditMemoId, ?array $pdfFile): array
    {
        return CreditMemoPdfMutationService::uploadIncidentReportPdf($conn, $creditMemoId, $pdfFile);
    }

    public static function deleteCreditMemoRow(mysqli $conn, int $creditMemoId): array
    {
        return CreditMemoPdfMutationService::deleteCreditMemoRow($conn, $creditMemoId);
    }
}
