<?php
/**
 * Aging Report Repository: DB reads, invoice attachment mapping, credit memo enrichment, snapshot loader & payment sync.
 */

/**
 * Write an audit log entry to aging_report_audit_log (if table exists) and log_entries.
 */
function agingWriteAuditLog(
    mysqli $conn,
    string $actionType,
    string $targetType,
    ?int $targetId,
    ?string $periodMonth,
    array $actor,
    ?string $reason,
    ?string $oldValue,
    ?string $newValue,
    string $summaryText
): void {
    $actorId = isset($actor['id']) ? (int)$actor['id'] : null;
    $actorName = mb_substr((string)($actor['name'] ?? 'System'), 0, 150);
    $actorRole = mb_substr((string)($actor['role'] ?? 'SYSTEM'), 0, 50);
    $reasonClean = $reason !== null ? mb_substr(trim($reason), 0, 255) : null;

    if (agingHasTable($conn, 'aging_report_audit_log')) {
        $stmt = $conn->prepare("
            INSERT INTO aging_report_audit_log
                (action_type, target_type, target_id, period_month, actor_id, actor_name, actor_role, reason, old_value, new_value, created_at)
            VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, NOW())
        ");
        if ($stmt) {
            $stmt->bind_param(
                'ssisssssss',
                $actionType,
                $targetType,
                $targetId,
                $periodMonth,
                $actorId,
                $actorName,
                $actorRole,
                $reasonClean,
                $oldValue,
                $newValue
            );
            $ok = $stmt->execute();
            if (!$ok) {
                error_log('Aging audit log insert failed: ' . $stmt->error);
            }
            $stmt->close();
        }
    }

    $logDesc = mb_substr($summaryText, 0, 255);
    if ($logStmt = $conn->prepare("INSERT INTO log_entries (date, description) VALUES (UTC_TIMESTAMP(), ?)")) {
        $logStmt->bind_param('s', $logDesc);
        if (!$logStmt->execute()) {
            error_log('log_entries insert failed: ' . $logStmt->error);
        }
        $logStmt->close();
    }
}

/**
 * Read configurable default as-of day of month (1..31, default 31 = EOM) from system_settings.
 */
function agingGetDefaultAsOfDay(mysqli $conn): int
{
    if (!agingHasTable($conn, 'system_settings')) {
        return AGING_DEFAULT_AS_OF_DAY;
    }

    $res = @$conn->query("SELECT setting_value FROM system_settings WHERE setting_key = 'aging_default_as_of_day' LIMIT 1");
    if ($res instanceof mysqli_result) {
        $row = $res->fetch_assoc();
        $res->free();
        if ($row && is_numeric($row['setting_value'])) {
            $day = (int)$row['setting_value'];
            return max(1, min(31, $day));
        }
    }

    return AGING_DEFAULT_AS_OF_DAY;
}

/**
 * Update the configurable default as-of day of month (1..31) in system_settings.
 */
function agingSetDefaultAsOfDay(mysqli $conn, int $day, array $actor): int
{
    $clamped = max(1, min(31, $day));
    $oldDay = agingGetDefaultAsOfDay($conn);
    $valStr = (string)$clamped;

    $stmt = $conn->prepare("
        INSERT INTO system_settings (setting_key, setting_value, updated_at)
        VALUES ('aging_default_as_of_day', ?, NOW())
        ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value), updated_at = NOW()
    ");
    if ($stmt) {
        $stmt->bind_param('s', $valStr);
        $stmt->execute();
        $stmt->close();
    }

    agingWriteAuditLog(
        $conn,
        'as_of_date_edit',
        'system_settings',
        null,
        null,
        $actor,
        'Updated default monthly as-of day',
        (string)$oldDay,
        $valStr,
        "{$actor['name']} updated Aging Report default as-of day from {$oldDay} to {$valStr}"
    );

    return $clamped;
}

/**
 * Update the as-of date for an open monthly Aging Report period.
 */
function agingUpdatePeriodAsOfDate(mysqli $conn, string $month, string $newAsOfDateStr, array $actor): array
{
    agingSyncMysqlTimezone($conn);
    $validMonth = agingParseMonth($month);
    if ($validMonth === null) {
        throw new InvalidArgumentException('Invalid month format (expected YYYY-MM).');
    }

    $parsedDate = agingParseDate($newAsOfDateStr);
    if ($parsedDate === null || $parsedDate->format('Y-m') !== $validMonth) {
        throw new InvalidArgumentException("As-of date must fall inside {$validMonth} (YYYY-MM-DD).");
    }

    if (!agingHasTable($conn, 'aging_report_period')) {
        throw new RuntimeException('Aging Report period table is not installed yet. Run migrations/aging_report_migration.sql first.');
    }

    $period = agingGetOrCreatePeriod($conn, $validMonth);
    if (($period['status'] ?? 'open') === 'closed') {
        throw new RuntimeException("Month {$validMonth} is closed. Reopen it before changing its as-of date.");
    }

    $oldAsOf = (string)($period['as_of_date'] ?? '');
    $newAsOf = $parsedDate->format('Y-m-d');
    $periodId = (int)$period['id'];

    $upd = $conn->prepare("UPDATE aging_report_period SET as_of_date = ? WHERE id = ?");
    $upd->bind_param('si', $newAsOf, $periodId);
    if (!$upd->execute()) {
        throw new RuntimeException('Failed to update period as-of date: ' . $upd->error);
    }
    $upd->close();

    agingWriteAuditLog(
        $conn,
        'as_of_date_edit',
        'aging_report_period',
        $periodId,
        $validMonth,
        $actor,
        'Updated period as-of date',
        $oldAsOf,
        $newAsOf,
        "{$actor['name']} changed {$validMonth} as-of date from {$oldAsOf} to {$newAsOf}"
    );

    $period['as_of_date'] = $newAsOf;
    return $period;
}

/**
 * Load or create the aging_report_period record for YYYY-MM.
 */
function agingGetOrCreatePeriod(mysqli $conn, string $month, bool $createIfMissing = true): array
{
    $validMonth = agingParseMonth($month) ?? agingGetToday()->format('Y-m');
    $defaultDay = agingGetDefaultAsOfDay($conn);
    $defaultAsOf = agingResolvePeriodAsOfDate($validMonth, $defaultDay);

    if (!agingHasTable($conn, 'aging_report_period')) {
        return [
            'id'            => null,
            'month'         => $validMonth,
            'as_of_date'    => $defaultAsOf,
            'status'        => 'open',
            'closed_at'     => null,
            'closed_by'     => null,
            'reopened_at'   => null,
            'reopened_by'   => null,
            'reopen_reason' => null,
        ];
    }

    $stmt = $conn->prepare("SELECT * FROM aging_report_period WHERE month = ? LIMIT 1");
    if ($stmt) {
        $stmt->bind_param('s', $validMonth);
        $stmt->execute();
        $row = $stmt->get_result()->fetch_assoc();
        $stmt->close();
        if ($row) {
            return $row;
        }
    }

    if (!$createIfMissing) {
        return [
            'id'            => null,
            'month'         => $validMonth,
            'as_of_date'    => $defaultAsOf,
            'status'        => 'open',
            'closed_at'     => null,
            'closed_by'     => null,
            'reopened_at'   => null,
            'reopened_by'   => null,
            'reopen_reason' => null,
        ];
    }

    $ins = $conn->prepare("INSERT IGNORE INTO aging_report_period (month, as_of_date, status) VALUES (?, ?, 'open')");
    if ($ins) {
        $ins->bind_param('ss', $validMonth, $defaultAsOf);
        $ins->execute();
        $ins->close();
    }

    $stmt2 = $conn->prepare("SELECT * FROM aging_report_period WHERE month = ? LIMIT 1");
    if ($stmt2) {
        $stmt2->bind_param('s', $validMonth);
        $stmt2->execute();
        $row = $stmt2->get_result()->fetch_assoc();
        $stmt2->close();
        if ($row) {
            return $row;
        }
    }

    return [
        'id'            => null,
        'month'         => $validMonth,
        'as_of_date'    => $defaultAsOf,
        'status'        => 'open',
        'closed_at'     => null,
        'closed_by'     => null,
        'reopened_at'   => null,
        'reopened_by'   => null,
        'reopen_reason' => null,
    ];
}

/**
 * Load a lookup map of active uploaded invoice files from `invoice`,
 * indexed by (customerID|normalized_inv_no) and normalized_inv_no.
 */
function agingLoadInvoiceFileMap(mysqli $conn): array
{
    $byCust = [];
    $byNorm = [];

    $sql = "
        SELECT customerID, invoice_no, invoice_file
        FROM invoice
        WHERE (is_deleted = 0 OR is_deleted IS NULL)
          AND invoice_file IS NOT NULL
          AND TRIM(invoice_file) != ''
        ORDER BY date_uploaded DESC
    ";
    if ($res = @$conn->query($sql)) {
        while ($r = $res->fetch_assoc()) {
            $file = basename(trim((string)($r['invoice_file'] ?? '')));
            if ($file === '' || $file === '.' || $file === '..') {
                continue;
            }
            $norm = agingNormalizeInvoiceNo($r['invoice_no'] ?? '');
            if ($norm === '') {
                continue;
            }
            $custId = (int)($r['customerID'] ?? 0);
            if ($custId > 0 && !isset($byCust[$custId . '|' . $norm])) {
                $byCust[$custId . '|' . $norm] = $file;
            }
            if (!isset($byNorm[$norm])) {
                $byNorm[$norm] = $file;
            }
        }
        $res->free();
    }

    return [
        'by_cust' => $byCust,
        'by_norm' => $byNorm,
    ];
}

/**
 * Resolve an invoice's file basename using existing value or normalized lookup fallback.
 */
function agingResolveInvoiceFile(?string $rawFile, int $custId, string $normInvNo, array $fileMap): string
{
    $clean = basename(trim((string)$rawFile));
    if ($clean !== '' && $clean !== '.' && $clean !== '..') {
        return $clean;
    }
    if ($normInvNo === '') {
        return '';
    }
    if ($custId > 0 && isset($fileMap['by_cust'][$custId . '|' . $normInvNo])) {
        return $fileMap['by_cust'][$custId . '|' . $normInvNo];
    }
    return $fileMap['by_norm'][$normInvNo] ?? '';
}

/**
 * Fetch live data from MySQL and build monthly report data (helper for live views and closing).
 */
function agingFetchLiveInputsFromDb(mysqli $conn): array
{
    $custCols = agingCustomerHasTermsColumns($conn)
        ? 'customer_id, customer_name, is_deleted, payment_terms_days, payment_terms_label'
        : 'customer_id, customer_name, is_deleted';

    $customers = [];
    if ($custRes = $conn->query("SELECT {$custCols} FROM customer")) {
        while ($r = $custRes->fetch_assoc()) {
            $customers[] = $r;
        }
        $custRes->free();
    }

    $hasErpTable = agingHasTable($conn, 'erp_invoices');
    $hasMtErpId = agingHasColumn($conn, 'mgp_maintracker', 'erp_invoice_id');
    $canJoinErp = $hasErpTable && $hasMtErpId;
    $hasErpPaidCol = $hasErpTable && agingHasColumn($conn, 'erp_invoices', 'amount_paid');
    $hasErpPaidAtCol = $hasErpTable && agingHasColumn($conn, 'erp_invoices', 'paid_at');

    $selectExtra = [];
    $selectExtra[] = $hasMtErpId
        ? 'm.erp_invoice_id'
        : '0 AS erp_invoice_id';
    if ($canJoinErp) {
        $custIdSelect = 'COALESCE(NULLIF(m.customerID, 0), ei.customer_id, 0) AS customerID';
        $selectExtra[] = "COALESCE(ei.status, '') AS erp_status";
        $selectExtra[] = $hasErpPaidCol ? 'COALESCE(ei.amount_paid, 0.00) AS erp_amount_paid' : '0.00 AS erp_amount_paid';
        $selectExtra[] = $hasErpPaidAtCol ? 'ei.paid_at AS erp_paid_at' : 'NULL AS erp_paid_at';
        $erpJoinSql = 'LEFT JOIN erp_invoices ei ON ei.erp_invoice_id = m.erp_invoice_id';
    } else {
        $custIdSelect = 'm.customerID';
        $selectExtra[] = "'' AS erp_status";
        $selectExtra[] = '0.00 AS erp_amount_paid';
        $selectExtra[] = 'NULL AS erp_paid_at';
        $erpJoinSql = '';
    }
    $selectExtra[] = agingTrackerHasReviewColumns($conn)
        ? 'm.needs_review, m.review_reason'
        : '0 AS needs_review, NULL AS review_reason';
    $selectExtra[] = agingTrackerHasTermsColumns($conn)
        ? 'm.terms_days_applied, m.terms_label_applied, m.due_date'
        : 'NULL AS terms_days_applied, NULL AS terms_label_applied, NULL AS due_date';
    $selectExtra[] = agingTrackerHasOverrideColumns($conn)
        ? 'm.due_date_override, m.due_date_override_by, m.due_date_override_at, m.due_date_override_reason'
        : 'NULL AS due_date_override, NULL AS due_date_override_by, NULL AS due_date_override_at, NULL AS due_date_override_reason';

    $extraSql = implode(",\n            ", $selectExtra);

    $invoices = [];
    $invSql = "
        SELECT
            m.mgptracker_id,
            {$custIdSelect},
            m.date,
            m.account_name,
            m.inv_no,
            m.total_amount,
            m.payment_status,
            m.notes,
            m.uploaded_by,
            m.is_deleted,
            {$extraSql},
            inv_files.invoice_file
        FROM mgp_maintracker m
        {$erpJoinSql}
        LEFT JOIN (
            SELECT customerID, invoice_no, MAX(invoice_file) AS invoice_file
            FROM invoice
            WHERE is_deleted = 0 OR is_deleted IS NULL
            GROUP BY customerID, invoice_no
        ) inv_files
            ON inv_files.customerID = m.customerID
           AND inv_files.invoice_no COLLATE utf8mb4_unicode_ci = m.inv_no COLLATE utf8mb4_unicode_ci
        WHERE (m.is_deleted = 0 OR m.is_deleted IS NULL)
        ORDER BY m.date DESC, m.mgptracker_id DESC
    ";
    $linkedErpIds = [];
    $trackerInvKeys = [];
    if ($invRes = $conn->query($invSql)) {
        while ($r = $invRes->fetch_assoc()) {
            $invoices[] = $r;
            $eId = (int)($r['erp_invoice_id'] ?? 0);
            if ($eId > 0) {
                $linkedErpIds[$eId] = true;
            }
            $kNorm = agingNormalizeInvoiceNo($r['inv_no'] ?? '');
            $cId = (int)($r['customerID'] ?? 0);
            if ($kNorm !== '') {
                $trackerInvKeys[$cId . '||' . $kNorm] = true;
            }
        }
        $invRes->free();
    }

    // Merge unlinked OneUp ERP invoices so Aging AR reconciles with ERP & Balance Sheet AR
    if ($hasErpTable) {
        $unlinkedPaidSelect = $hasErpPaidCol ? 'COALESCE(ei.amount_paid, 0.00) AS amount_paid' : '0.00 AS amount_paid';
        $unlinkedPaidAtSelect = $hasErpPaidAtCol ? 'ei.paid_at' : 'NULL AS paid_at';
        $erpSql = "
            SELECT
                ei.erp_invoice_id,
                ei.customer_id,
                ei.invoice_date,
                ei.due_date,
                ei.invoice_no,
                ei.total_amount,
                ei.status,
                {$unlinkedPaidSelect},
                {$unlinkedPaidAtSelect},
                COALESCE(c.customer_name, '') AS customer_name,
                c.payment_terms_days,
                c.payment_terms_label
            FROM erp_invoices ei
            LEFT JOIN customer c ON c.customer_id = ei.customer_id
            WHERE UPPER(TRIM(COALESCE(ei.status, ''))) NOT IN ('DRAFT', 'CANCELLED', 'VOID', 'DECLINED')
            ORDER BY ei.invoice_date DESC, ei.erp_invoice_id DESC
        ";
        if ($erpRes = @$conn->query($erpSql)) {
            while ($er = $erpRes->fetch_assoc()) {
                $eId = (int)($er['erp_invoice_id'] ?? 0);
                $cId = (int)($er['customer_id'] ?? 0);
                $kNorm = agingNormalizeInvoiceNo($er['invoice_no'] ?? '');
                if ($eId > 0 && isset($linkedErpIds[$eId])) {
                    continue;
                }
                if ($kNorm !== '' && isset($trackerInvKeys[$cId . '||' . $kNorm])) {
                    continue;
                }
                $invoices[] = [
                    'mgptracker_id'            => 0,
                    'erp_invoice_id'           => $eId,
                    'customerID'               => $cId,
                    'date'                     => $er['invoice_date'],
                    'account_name'             => (string)($er['customer_name'] ?? ''),
                    'inv_no'                   => (string)($er['invoice_no'] ?? ''),
                    'total_amount'             => $er['total_amount'],
                    'payment_status'           => (string)($er['status'] ?? 'Unpaid'),
                    'erp_status'               => (string)($er['status'] ?? ''),
                    'erp_amount_paid'          => (float)($er['amount_paid'] ?? 0.0),
                    'erp_paid_at'              => $er['paid_at'] ?? null,
                    'notes'                    => 'OneUp ERP Invoice',
                    'uploaded_by'              => '',
                    'is_deleted'               => 0,
                    'needs_review'             => 0,
                    'review_reason'            => null,
                    'terms_days_applied'       => $er['payment_terms_days'] ?? null,
                    'terms_label_applied'      => $er['payment_terms_label'] ?? null,
                    'due_date'                 => $er['due_date'] ?? null,
                    'due_date_override'        => null,
                    'due_date_override_by'     => null,
                    'due_date_override_at'     => null,
                    'due_date_override_reason' => null,
                    'invoice_file'             => null,
                ];
            }
            $erpRes->free();
        }
    }

    $payErpCol = agingHasColumn($conn, 'process_tracker', 'erp_invoice_id')
        ? 'erp_invoice_id'
        : '0 AS erp_invoice_id';

    $payments = [];
    $paySql = "
        SELECT proc_trackerid, customer_id, {$payErpCol}, date, '' AS ccdigit, pharmacy_name, inv_number, processed_amount, trans_number, status, notes
        FROM process_tracker
        ORDER BY date DESC, proc_trackerid DESC
    ";
    if ($payRes = $conn->query($paySql)) {
        while ($r = $payRes->fetch_assoc()) {
            $payments[] = $r;
        }
        $payRes->free();
    }

    $fileMap = agingLoadInvoiceFileMap($conn);
    $creditMemos = agingFetchCreditMemosFromDb($conn);
    $creditApplications = agingFetchCreditApplicationsFromDb($conn);

    return [
        'customers'           => $customers,
        'invoices'            => $invoices,
        'payments'            => $payments,
        'file_map'            => $fileMap,
        'credit_memos'        => $creditMemos,
        'credit_applications' => $creditApplications,
    ];
}

function agingFetchCreditApplicationsFromDb(mysqli $conn): array
{
    if (!agingHasTable($conn, 'erp_credit_memo_applications')) {
        return [];
    }
    $rows = [];
    $sql = "
        SELECT a.*, cm.credit_no, cm.pharmacy_name
        FROM erp_credit_memo_applications a
        LEFT JOIN credit_memo cm ON cm.creditmemo_id = a.creditmemo_id
        ORDER BY a.app_id ASC
    ";
    if ($res = $conn->query($sql)) {
        while ($r = $res->fetch_assoc()) {
            $rows[] = $r;
        }
        $res->free();
    }
    return $rows;
}

/**
 * Fetch credit memo records from `credit_memo` table (safe if table is absent).
 */
function agingFetchCreditMemosFromDb(mysqli $conn): array
{
    if (!agingHasTable($conn, 'credit_memo')) {
        return [];
    }

    $hasExt = agingHasColumn($conn, 'credit_memo', 'remaining_credit');
    $extCols = $hasExt ? ', applied_amount, remaining_credit, status, reason' : ", 0.00 AS applied_amount, 0.00 AS remaining_credit, 'Legacy' AS status, 'Damaged Items' AS reason";
    $rows = [];
    $sql = "
        SELECT
            creditmemo_id,
            customer_id,
            date,
            pharmacy_name,
            credit_no,
            balance_credit{$extCols},
            creditfile,
            uploaded_by,
            uploaded_at,
            IRfile
        FROM credit_memo
        ORDER BY date DESC, creditmemo_id DESC
    ";
    if ($res = $conn->query($sql)) {
        while ($r = $res->fetch_assoc()) {
            $rows[] = $r;
        }
        $res->free();
    }

    return $rows;
}

/**
 * Enrich aging pharmacy rows with Credit Memo totals, available store credits, net balance after remaining CM,
 * and drilldown items matched via ID-first + normalized pharmacy fallback up to $asOfDateStr.
 */
function agingEnrichRowsWithCreditMemos(
    array &$rows,
    array $creditMemos,
    string $asOfDateStr,
    ?string $reportMonth = null,
    ?string $rangeStartDateStr = null
): void {
    $custIdToRowIdx = [];
    $pharmKeyToRowIdx = [];

    foreach ($rows as $idx => &$row) {
        $row['credit_memo_total'] = 0.0;
        $row['available_store_credit_total'] = 0.0;
        $row['credit_memo_count'] = 0;
        $row['credit_memos'] = [];
        $row['net_balance_after_cm'] = round((float)($row['balance'] ?? 0.0), 2);

        $pkey = (string)($row['pharmacy_key'] ?? '');
        if ($pkey !== '') {
            $pharmKeyToRowIdx[$pkey] = $idx;
        }
        foreach ((array)($row['customer_ids'] ?? []) as $cid) {
            $cidInt = (int)$cid;
            if ($cidInt > 0) {
                $custIdToRowIdx[$cidInt] = $idx;
            }
        }
        $primaryId = (int)($row['primary_customer_id'] ?? 0);
        if ($primaryId > 0) {
            $custIdToRowIdx[$primaryId] = $idx;
        }
    }
    unset($row);

    if (empty($creditMemos)) {
        return;
    }

    $seenIds = [];
    foreach ($creditMemos as $cm) {
        $cmId = (int)($cm['creditmemo_id'] ?? 0);
        if ($cmId > 0) {
            if (isset($seenIds[$cmId])) {
                continue;
            }
            $seenIds[$cmId] = true;
        }

        $cmStatus = (string)($cm['status'] ?? 'Legacy');
        $cmStatusUpper = strtoupper(trim($cmStatus));
        if (in_array($cmStatusUpper, ['VOID', 'PENDING APPROVAL', 'REJECTED'], true)) {
            continue;
        }
        $amt = round((float)str_replace(',', '', (string)($cm['balance_credit'] ?? 0)), 2);
        if ($amt <= 0.004) {
            continue;
        }

        $isActiveStoreCredit = in_array(strtoupper($cmStatus), ['AVAILABLE', 'PARTIALLY APPLIED'], true);
        $remCredit = $isActiveStoreCredit
            ? round((float)str_replace(',', '', (string)($cm['remaining_credit'] ?? $amt)), 2)
            : 0.0;

        $cmDateObj = agingParseDate($cm['date'] ?? null);
        if ($cmDateObj === null) {
            continue;
        }
        $cmDateStr = $cmDateObj->format('Y-m-d');
        if ($asOfDateStr !== '' && $cmDateStr > $asOfDateStr) {
            continue;
        }
        if ($rangeStartDateStr !== null && $rangeStartDateStr !== '' && $cmDateStr < $rangeStartDateStr) {
            continue;
        }

        $cmCustId = (int)($cm['customer_id'] ?? 0);
        $cmNormName = agingNormalizePharmacyName($cm['pharmacy_name'] ?? '');

        $targetIdx = null;
        if ($cmCustId > 0 && isset($custIdToRowIdx[$cmCustId])) {
            $targetIdx = $custIdToRowIdx[$cmCustId];
        } elseif ($cmNormName !== '' && isset($pharmKeyToRowIdx[$cmNormName])) {
            $targetIdx = $pharmKeyToRowIdx[$cmNormName];
        }

        if ($targetIdx === null) {
            continue;
        }

        $rows[$targetIdx]['credit_memo_total'] = round($rows[$targetIdx]['credit_memo_total'] + $amt, 2);
        if ($isActiveStoreCredit && $remCredit > 0.004) {
            $rows[$targetIdx]['available_store_credit_total'] = round($rows[$targetIdx]['available_store_credit_total'] + $remCredit, 2);
        }
        $rows[$targetIdx]['credit_memo_count']++;
        $rows[$targetIdx]['credit_memos'][] = [
            'creditmemo_id'      => $cmId,
            'customer_id'        => $cmCustId,
            'date'               => $cmDateStr,
            'pharmacy_name'      => trim((string)($cm['pharmacy_name'] ?? $rows[$targetIdx]['pharmacy_name'])),
            'credit_no'          => trim((string)($cm['credit_no'] ?? '')),
            'balance_credit'     => $amt,
            'remaining_credit'   => $remCredit,
            'status'             => $cmStatus,
            'reason'             => (string)($cm['reason'] ?? 'Damaged Items'),
            'creditfile'         => basename(trim((string)($cm['creditfile'] ?? ''))),
            'ir_file'            => basename(trim((string)($cm['IRfile'] ?? ''))),
            'uploaded_by'        => trim((string)($cm['uploaded_by'] ?? '')),
            'is_in_period_month' => ($reportMonth !== null && $reportMonth !== '' && substr($cmDateStr, 0, 7) === $reportMonth),
        ];
    }

    foreach ($rows as &$row) {
        if (!empty($row['credit_memos'])) {
            usort($row['credit_memos'], static function ($a, $b) {
                $cmp = strcmp((string)$b['date'], (string)$a['date']);
                return $cmp !== 0 ? $cmp : ((int)$b['creditmemo_id'] <=> (int)$a['creditmemo_id']);
            });
        }
        $row['net_balance_after_cm'] = round((float)($row['balance'] ?? 0.0) - (float)$row['available_store_credit_total'], 2);
    }
    unset($row);
}

/**
 * Load a closed period's frozen snapshot from aging_report_snapshot & aging_report_snapshot_line.
 */
function agingLoadClosedSnapshotFromDb(mysqli $conn, array $period, array $liveNeedsReview = [], array $fileMap = []): array
{
    $periodId = (int)$period['id'];
    $month = $period['month'];
    $rows = [];
    $snapById = [];
    $hasArchiveCol = agingHasColumn($conn, 'aging_report_snapshot', 'is_archived');
    $hasLineArchiveCol = agingHasColumn($conn, 'aging_report_snapshot_line', 'is_archived');
    $hasFrozenCmCols = agingHasColumn($conn, 'aging_report_snapshot', 'credit_memos_json');
    $hasCreditAppliedCol = agingHasColumn($conn, 'aging_report_snapshot_line', 'credit_applied');
    $hasBaseDueCol = agingHasColumn($conn, 'aging_report_snapshot_line', 'base_due_date');
    $allHaveFrozenCms = $hasFrozenCmCols;

    $snapWhere = $hasArchiveCol ? 'WHERE period_id = ? AND is_archived = 0' : 'WHERE period_id = ?';
    $stmtSnap = $conn->prepare("
        SELECT *
        FROM aging_report_snapshot
        {$snapWhere}
        ORDER BY pharmacy_name ASC
    ");
    $stmtSnap->bind_param('i', $periodId);
    $stmtSnap->execute();
    $resSnap = $stmtSnap->get_result();
    while ($s = $resSnap->fetch_assoc()) {
        $row = agingCreateEmptyPharmacyRow($s['pharmacy_key']);
        $row['pharmacy_name'] = $s['pharmacy_name'];
        $row['primary_customer_id'] = (int)$s['customerID'];
        if ((int)$s['customerID'] > 0) {
            $row['customer_ids'] = [(int)$s['customerID']];
        }
        $row['terms_label'] = $s['terms_label'] ?: AGING_DEFAULT_TERMS_LABEL;
        $row['terms_days'] = $s['terms_days'] !== null ? (int)$s['terms_days'] : AGING_DEFAULT_TERMS_DAYS;
        $row['terms_is_set'] = ((int)$s['terms_is_set'] === 1);
        $termsMeta = agingNormalizeTerms($row['terms_is_set'] ? $row['terms_label'] : null, $row['terms_is_set'] ? $row['terms_days'] : null);
        $row['terms_display'] = $termsMeta['display'];

        $row['current']   = round((float)$s['current_amt'], 2);
        $row['1_10']      = round((float)$s['bucket_1_10'], 2);
        $row['11_30']     = round((float)$s['bucket_11_30'], 2);
        $row['31_60']     = round((float)$s['bucket_31_60'], 2);
        $row['61_90']     = round((float)$s['bucket_61_90'], 2);
        $row['90_plus']   = round((float)$s['bucket_90_plus'], 2);
        $row['total_due'] = round((float)$s['total_due'], 2);
        $row['collected'] = round((float)$s['collected'], 2);
        $row['balance']   = round((float)$s['balance'], 2);
        $row['invoice_count'] = (int)$s['invoice_count'];
        $row['payment_count'] = (int)$s['payment_count'];
        $row['has_multi_buckets'] = ((int)$s['has_multi_buckets'] === 1);
        $row['has_positive_balance'] = ($row['balance'] > 0.004);
        $row['is_credit'] = ($row['balance'] < -0.004);
        $row['row_notes_text'] = (string)($s['row_notes'] ?? '');
        $row['row_notes'] = $row['row_notes_text'] !== '' ? explode('; ', $row['row_notes_text']) : [];

        if ($hasFrozenCmCols && isset($s['credit_memos_json']) && $s['credit_memos_json'] !== null) {
            $decodedCms = json_decode((string)$s['credit_memos_json'], true);
            $row['credit_memo_total'] = round((float)($s['credit_memo_total'] ?? 0.0), 2);
            $row['available_store_credit_total'] = round((float)($s['available_store_credit_total'] ?? 0.0), 2);
            $row['net_balance_after_cm'] = round((float)($s['net_balance_after_cm'] ?? ($row['balance'] - $row['available_store_credit_total'])), 2);
            $row['credit_memo_count'] = (int)($s['credit_memo_count'] ?? (is_array($decodedCms) ? count($decodedCms) : 0));
            $row['credit_memos'] = is_array($decodedCms) ? $decodedCms : [];
        } else {
            $allHaveFrozenCms = false;
            $row['net_balance_after_cm'] = $row['balance'];
        }

        $snapId = (int)$s['id'];
        $snapById[$snapId] = count($rows);
        $rows[] = $row;
    }
    $stmtSnap->close();

    if (!empty($snapById)) {
        if (empty($fileMap)) {
            $fileMap = agingLoadInvoiceFileMap($conn);
        }
        $lineWhere = $hasLineArchiveCol ? 'WHERE period_id = ? AND is_archived = 0' : 'WHERE period_id = ?';
        $stmtLines = $conn->prepare("
            SELECT *
            FROM aging_report_snapshot_line
            {$lineWhere}
            ORDER BY id ASC
        ");
        $stmtLines->bind_param('i', $periodId);
        $stmtLines->execute();
        $resLines = $stmtLines->get_result();
        while ($ln = $resLines->fetch_assoc()) {
            $snapId = (int)$ln['snapshot_id'];
            if (!isset($snapById[$snapId])) {
                continue;
            }
            $idx = $snapById[$snapId];
            $tags = [];
            if (!empty($ln['tags_json'])) {
                $decoded = json_decode((string)$ln['tags_json'], true);
                if (is_array($decoded)) {
                    $tags = $decoded;
                }
            }

            $lineNormInv = trim((string)($ln['normalized_inv_no'] ?? ''));
            if ($lineNormInv === '') {
                $lineNormInv = agingNormalizeInvoiceNo($ln['inv_no'] ?? '');
            }
            $lineCustId = (int)($rows[$idx]['primary_customer_id'] ?? 0);
            $lineFile = agingResolveInvoiceFile($ln['invoice_file'] ?? null, $lineCustId, $lineNormInv, $fileMap);

            if ($ln['line_type'] === 'payment') {
                $rows[$idx]['payments'][] = [
                    'proc_trackerid' => (int)($ln['proc_trackerid'] ?? 0),
                    'date'           => $ln['payment_date'] ?? '',
                    'inv_number'     => $ln['inv_no'] ?? '',
                    'invoice_file'   => $lineFile,
                    'amount'         => round((float)$ln['paid_amount'], 2),
                    'trans_number'   => $ln['trans_number'] ?? '',
                    'status'         => $ln['raw_status'] ?? '',
                ];
            } else {
                $lnTermsMeta = agingNormalizeTerms(
                    $ln['terms_label'] ?? null,
                    $ln['terms_days'] !== null ? (int)$ln['terms_days'] : null
                );
                $item = [
                    'mgptracker_id'            => (int)($ln['mgptracker_id'] ?? 0),
                    'inv_no'                   => $ln['inv_no'] ?? '',
                    'normalized_inv_no'        => $ln['normalized_inv_no'] ?? '',
                    'date'                     => $ln['invoice_date'] ?? '',
                    'terms_label'              => $lnTermsMeta['label'],
                    'terms_days'               => $lnTermsMeta['days'],
                    'terms_display'            => $lnTermsMeta['display'],
                    'due_date'                 => $ln['due_date'] ?? '',
                    'base_due_date'            => $hasBaseDueCol ? ($ln['base_due_date'] ?? ($ln['due_date'] ?? '')) : ($ln['due_date'] ?? ''),
                    'due_date_override'        => $ln['due_date_override'] ?? null,
                    'is_due_overridden'        => !empty($ln['due_date_override']),
                    'amount'                   => round((float)$ln['amount'], 2),
                    'credit_applied'           => $hasCreditAppliedCol ? round((float)($ln['credit_applied'] ?? 0), 2) : 0.0,
                    'open_amount'              => round((float)$ln['open_amount'], 2),
                    'paid_in_month'            => round((float)$ln['paid_amount'], 2),
                    'remaining_balance'        => round((float)$ln['open_amount'] - (float)$ln['paid_amount'], 2),
                    'age_days'                 => $ln['age_days'] !== null ? (int)$ln['age_days'] : null,
                    'true_age_days'            => !empty($ln['due_date']) ? agingComputeAgeFromDueDate($ln['due_date'], agingGetToday()) : null,
                    'bucket'                   => $ln['bucket'] ?? 'current',
                    'bucket_label'             => $ln['bucket_label'] ?? '',
                    'paid_status'              => $ln['paid_status'] ?? '',
                    'payment_date'             => $ln['payment_date'] ?? '',
                    'orig_month'               => $ln['orig_month'] ?? '',
                    'orig_month_label'         => !empty($ln['orig_month']) ? agingFormatMonthLabel($ln['orig_month']) : '',
                    'tags'                     => $tags,
                    'invoice_file'             => $lineFile,
                ];
                if ($ln['line_type'] === 'future_invoice') {
                    $rows[$idx]['future_invoices'][] = $item;
                } else {
                    $rows[$idx]['invoices'][] = $item;
                }
            }
        }
        $stmtLines->close();
    }

    $frozenNeedsReview = null;
    if (!empty($period['needs_review_json'])) {
        $decodedRev = json_decode((string)$period['needs_review_json'], true);
        if (is_array($decodedRev)) {
            $frozenNeedsReview = $decodedRev;
        }
    }
    $resolvedNeedsReview = $frozenNeedsReview ?? (!empty($liveNeedsReview) ? $liveNeedsReview : [
        'count'                 => 0,
        'total_amount'          => 0.0,
        'unapplied_count'       => 0,
        'unapplied_total'       => 0.0,
        'terms_not_set_count'   => 0,
        'duplicate_count'       => 0,
        'total_attention_count' => 0,
        'items'                 => [],
        'invoices'              => [],
        'unapplied_payments'    => [],
        'terms_not_set'         => [],
        'duplicates'            => [],
    ]);

    if (!empty($resolvedNeedsReview) && !empty($rows)) {
        $revByKey = [];
        foreach ((array)($resolvedNeedsReview['items'] ?? []) as $revItem) {
            $pk = agingNormalizePharmacyName($revItem['account_name'] ?? '');
            if ($pk !== '') {
                $revByKey[$pk] = ($revByKey[$pk] ?? 0) + 1;
            }
        }
        $unappByKey = [];
        foreach ((array)($resolvedNeedsReview['unapplied_payments'] ?? []) as $uItem) {
            $pk = agingNormalizePharmacyName($uItem['pharmacy_key'] ?? ($uItem['pharmacy_name'] ?? ''));
            if ($pk !== '') {
                $unappByKey[$pk] = ($unappByKey[$pk] ?? 0) + 1;
            }
        }
        foreach ($rows as &$r) {
            $pk = (string)($r['pharmacy_key'] ?? '');
            $r['needs_review_count'] = (int)($revByKey[$pk] ?? 0);
            $r['unapplied_payment_count'] = (int)($unappByKey[$pk] ?? 0);
        }
        unset($r);
    }

    if (!$allHaveFrozenCms && !empty($rows)) {
        $legacyCms = agingFetchCreditMemosFromDb($conn);
        agingEnrichRowsWithCreditMemos($rows, $legacyCms, (string)($period['as_of_date'] ?? ''), $month);
    }

    $grandTotals = agingComputeGrandTotals($rows);

    return [
        'month'                   => $month,
        'month_label'             => agingFormatMonthLabel($month),
        'as_of_date'              => $period['as_of_date'],
        'default_as_of_day'       => agingGetDefaultAsOfDay($conn),
        'timezone'                => AGING_TIMEZONE,
        'period'                  => $period,
        'rows'                    => $rows,
        'grand_totals'            => $grandTotals,
        'summary_report'          => agingComputeSummaryReport($grandTotals, $month),
        'duplicate_skipped_count' => (int)($resolvedNeedsReview['duplicate_count'] ?? 0),
        'needs_review'            => $resolvedNeedsReview,
    ];
}

/**
 * Sync payment_application table from computed live payment applications (no double counting).
 * Uses a diff-aware sync so read-only GET requests do not run destructive DELETE+INSERT cycles
 * or burn AUTO_INCREMENT IDs when rows are already up to date.
 */
function agingSyncPaymentApplications(mysqli $conn, array $applications): void
{
    if (!agingHasTable($conn, 'payment_application') || empty($applications)) {
        return;
    }

    $hasNnKeyCol = agingHasColumn($conn, 'payment_application', 'mgptracker_id_key');

    // Load existing rows once so unchanged records are skipped cleanly
    $existingByProc = [];
    if ($res = @$conn->query("SELECT id, proc_trackerid, mgptracker_id, customer_id, pharmacy_key, normalized_inv_no, payment_date, payment_month, applied_month, amount_applied, unapplied_amount, status, notes FROM payment_application")) {
        while ($row = $res->fetch_assoc()) {
            $pId = (int)$row['proc_trackerid'];
            $existingByProc[$pId][] = $row;
        }
        $res->free();
    }

    $delById      = $conn->prepare("DELETE FROM payment_application WHERE id = ?");
    $delUnapplied = $conn->prepare("DELETE FROM payment_application WHERE proc_trackerid = ? AND mgptracker_id IS NULL");
    $delNullDup   = $conn->prepare("DELETE FROM payment_application WHERE proc_trackerid = ? AND mgptracker_id IS NOT NULL");
    $updUnapplied = $conn->prepare("
        UPDATE payment_application
        SET customer_id = ?, pharmacy_key = ?, normalized_inv_no = ?, payment_date = ?,
            payment_month = ?, applied_month = ?, amount_applied = ?, unapplied_amount = ?,
            status = ?, notes = ?
        WHERE id = ?
    ");
    $insSql = $hasNnKeyCol
        ? "
        INSERT INTO payment_application
            (proc_trackerid, mgptracker_id, mgptracker_id_key, customer_id, pharmacy_key, normalized_inv_no, payment_date, payment_month, applied_month, amount_applied, unapplied_amount, status, applied_date, notes)
        VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, NOW(), ?)
        ON DUPLICATE KEY UPDATE
            customer_id = VALUES(customer_id),
            pharmacy_key = VALUES(pharmacy_key),
            normalized_inv_no = VALUES(normalized_inv_no),
            payment_date = VALUES(payment_date),
            payment_month = VALUES(payment_month),
            applied_month = VALUES(applied_month),
            amount_applied = VALUES(amount_applied),
            unapplied_amount = VALUES(unapplied_amount),
            status = VALUES(status),
            notes = VALUES(notes)
        "
        : "
        INSERT INTO payment_application
            (proc_trackerid, mgptracker_id, customer_id, pharmacy_key, normalized_inv_no, payment_date, payment_month, applied_month, amount_applied, unapplied_amount, status, applied_date, notes)
        VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, NOW(), ?)
        ON DUPLICATE KEY UPDATE
            customer_id = VALUES(customer_id),
            pharmacy_key = VALUES(pharmacy_key),
            normalized_inv_no = VALUES(normalized_inv_no),
            payment_date = VALUES(payment_date),
            payment_month = VALUES(payment_month),
            applied_month = VALUES(applied_month),
            amount_applied = VALUES(amount_applied),
            unapplied_amount = VALUES(unapplied_amount),
            status = VALUES(status),
            notes = VALUES(notes)
        ";
    $ins = $conn->prepare($insSql);

    if (!$ins) {
        if ($delById) $delById->close();
        if ($delUnapplied) $delUnapplied->close();
        if ($delNullDup) $delNullDup->close();
        if ($updUnapplied) $updUnapplied->close();
        return;
    }

    $rowMatches = static function (array $ex, ?int $mgpId, int $custId, string $pk, string $normInv, string $pDate, string $pMonth, ?string $aMonth, float $amtApplied, float $amtUnapplied, string $status, string $notes): bool {
        $exMgp = ($ex['mgptracker_id'] !== null && $ex['mgptracker_id'] !== '') ? (int)$ex['mgptracker_id'] : null;
        $exAMonth = ($ex['applied_month'] !== null && $ex['applied_month'] !== '') ? (string)$ex['applied_month'] : null;
        return $exMgp === $mgpId
            && (int)$ex['customer_id'] === $custId
            && (string)$ex['pharmacy_key'] === $pk
            && (string)$ex['normalized_inv_no'] === $normInv
            && (string)$ex['payment_date'] === $pDate
            && (string)$ex['payment_month'] === $pMonth
            && $exAMonth === $aMonth
            && abs((float)$ex['amount_applied'] - $amtApplied) < 0.005
            && abs((float)$ex['unapplied_amount'] - $amtUnapplied) < 0.005
            && (string)$ex['status'] === $status
            && (string)($ex['notes'] ?? '') === $notes;
    };

    foreach ($applications as $app) {
        $procId = (int)$app['proc_trackerid'];
        if ($procId <= 0) {
            continue;
        }
        $mgpId = $app['mgptracker_id'] !== null ? (int)$app['mgptracker_id'] : null;
        $custId = (int)$app['customer_id'];
        $pk = mb_substr((string)$app['pharmacy_key'], 0, 255);
        $normInv = mb_substr((string)$app['normalized_inv_no'], 0, 100);
        $pDate = (string)$app['payment_date'];
        $pMonth = (string)$app['payment_month'];
        $aMonth = $app['applied_month'] !== null ? (string)$app['applied_month'] : null;
        $amtApplied = (float)$app['amount_applied'];
        $amtUnapplied = (float)$app['unapplied_amount'];
        $status = (string)$app['status'];
        $notes = mb_substr((string)$app['notes'], 0, 255);

        $existingRows = $existingByProc[$procId] ?? [];

        if ($mgpId === null) {
            // Unapplied payment: keep at most one NULL-mgptracker_id row and update it in place
            $nullRows = [];
            $hasApplied = false;
            foreach ($existingRows as $ex) {
                if ($ex['mgptracker_id'] === null || $ex['mgptracker_id'] === '') {
                    $nullRows[] = $ex;
                } else {
                    $hasApplied = true;
                }
            }
            if (!$hasApplied && count($nullRows) === 1 && $rowMatches($nullRows[0], null, $custId, $pk, $normInv, $pDate, $pMonth, $aMonth, $amtApplied, $amtUnapplied, $status, $notes)) {
                continue; // Already identical — zero DB writes
            }
            if ($hasApplied && $delNullDup) {
                $delNullDup->bind_param('i', $procId);
                @$delNullDup->execute();
            }
            if (count($nullRows) > 1 && $delById) {
                for ($i = 1; $i < count($nullRows); $i++) {
                    $dupId = (int)$nullRows[$i]['id'];
                    $delById->bind_param('i', $dupId);
                    @$delById->execute();
                }
            }
            if (count($nullRows) >= 1 && $updUnapplied) {
                $keepId = (int)$nullRows[0]['id'];
                if (!$rowMatches($nullRows[0], null, $custId, $pk, $normInv, $pDate, $pMonth, $aMonth, $amtApplied, $amtUnapplied, $status, $notes)) {
                    $updUnapplied->bind_param(
                        'isssssddssi',
                        $custId,
                        $pk,
                        $normInv,
                        $pDate,
                        $pMonth,
                        $aMonth,
                        $amtApplied,
                        $amtUnapplied,
                        $status,
                        $notes,
                        $keepId
                    );
                    @$updUnapplied->execute();
                }
                continue;
            }
        } else {
            // Applied payment: check if exact row already exists and no stale unapplied row exists
            $hasStaleUnapplied = false;
            $exactFound = false;
            foreach ($existingRows as $ex) {
                if ($ex['mgptracker_id'] === null || $ex['mgptracker_id'] === '') {
                    $hasStaleUnapplied = true;
                } elseif ((int)$ex['mgptracker_id'] === $mgpId && $rowMatches($ex, $mgpId, $custId, $pk, $normInv, $pDate, $pMonth, $aMonth, $amtApplied, $amtUnapplied, $status, $notes)) {
                    $exactFound = true;
                }
            }
            if ($exactFound && !$hasStaleUnapplied) {
                continue; // Already up to date — zero DB writes
            }
            if ($hasStaleUnapplied && $delUnapplied) {
                $delUnapplied->bind_param('i', $procId);
                @$delUnapplied->execute();
            }
        }

        if ($hasNnKeyCol) {
            $mgpKey = $mgpId ?? 0;
            $ins->bind_param(
                'iiiisssssddss',
                $procId,
                $mgpId,
                $mgpKey,
                $custId,
                $pk,
                $normInv,
                $pDate,
                $pMonth,
                $aMonth,
                $amtApplied,
                $amtUnapplied,
                $status,
                $notes
            );
        } else {
            $ins->bind_param(
                'iiisssssddss',
                $procId,
                $mgpId,
                $custId,
                $pk,
                $normInv,
                $pDate,
                $pMonth,
                $aMonth,
                $amtApplied,
                $amtUnapplied,
                $status,
                $notes
            );
        }
        $ins->execute();
    }

    $ins->close();
    if ($delById) $delById->close();
    if ($delUnapplied) $delUnapplied->close();
    if ($delNullDup) $delNullDup->close();
    if ($updUnapplied) $updUnapplied->close();
}

/**
 * Fetch and return the monthly Aging Report from DB.
 * - Closed months are read exclusively from frozen snapshot tables.
 * - Open months are computed live from customer, mgp_maintracker, and process_tracker.
 */
function agingFetchMonthlyReportFromDb(
    mysqli $conn,
    ?string $month = null,
    ?DateTimeImmutable $today = null,
    bool $syncPayments = false,
    ?string $customAsOfDate = null,
    ?string $rangeStartDate = null
): array {
    agingSyncMysqlTimezone($conn);
    $todayObj = $today ?? agingGetToday();
    $defaultDay = agingGetDefaultAsOfDay($conn);

    if ($customAsOfDate !== null && trim($customAsOfDate) !== '') {
        $parsedCustom = agingParseDate($customAsOfDate);
        if ($parsedCustom === null) {
            throw new InvalidArgumentException('Invalid report date (expected YYYY-MM-DD).');
        }
        $customDateStr = $parsedCustom->format('Y-m-d');
        $cleanRangeStart = null;
        if ($rangeStartDate !== null && trim($rangeStartDate) !== '') {
            $parsedStart = agingParseDate($rangeStartDate);
            if ($parsedStart === null) {
                throw new InvalidArgumentException('Invalid From Date (expected YYYY-MM-DD).');
            }
            $cleanRangeStart = $parsedStart->format('Y-m-d');
            if ($cleanRangeStart > $customDateStr) {
                throw new InvalidArgumentException('From Date cannot be later than To Date.');
            }
        }
        $targetMonth = $parsedCustom->format('Y-m');
        $periodForCustom = agingGetOrCreatePeriod($conn, $targetMonth, false);

        // Enforce closed period immutability when querying the closed month's full EOM snapshot
        if (
            $cleanRangeStart === null
            && ($periodForCustom['status'] ?? 'open') === 'closed'
            && !empty($periodForCustom['id'])
            && $customDateStr === (string)($periodForCustom['as_of_date'] ?? '')
            && agingHasTable($conn, 'aging_report_snapshot')
        ) {
            return agingLoadClosedSnapshotFromDb($conn, $periodForCustom);
        }

        $inputs = agingFetchLiveInputsFromDb($conn);
        $fileMap = $inputs['file_map'] ?? [];
        $customPeriod = [
            'id'            => null,
            'month'         => $targetMonth,
            'as_of_date'    => $customDateStr,
            'status'        => ($cleanRangeStart !== null ? 'date_range' : 'point_in_time'),
            'closed_at'     => null,
            'closed_by'     => null,
            'reopened_at'   => null,
            'reopened_by'   => null,
            'reopen_reason' => null,
        ];
        return agingBuildMonthlyReportData(
            $inputs['customers'],
            $inputs['invoices'],
            $inputs['payments'],
            $targetMonth,
            $customDateStr,
            $todayObj,
            $customPeriod,
            $defaultDay,
            $fileMap,
            $customDateStr,
            $cleanRangeStart,
            $inputs['credit_memos'] ?? [],
            $inputs['credit_applications'] ?? []
        );
    }

    $targetMonth = agingParseMonth($month) ?? $todayObj->format('Y-m');
    $period = agingGetOrCreatePeriod($conn, $targetMonth, false);

    // Return immutable frozen snapshot for closed periods without live recalculation or live CM mutation
    if (($period['status'] ?? 'open') === 'closed' && !empty($period['id']) && agingHasTable($conn, 'aging_report_snapshot')) {
        return agingLoadClosedSnapshotFromDb($conn, $period);
    }

    $inputs = agingFetchLiveInputsFromDb($conn);
    $fileMap = $inputs['file_map'] ?? [];
    $creditMemos = $inputs['credit_memos'] ?? [];
    $liveReport = agingBuildMonthlyReportData(
        $inputs['customers'],
        $inputs['invoices'],
        $inputs['payments'],
        $targetMonth,
        $period['as_of_date'] ?? null,
        $todayObj,
        $period,
        $defaultDay,
        $fileMap,
        null,
        null,
        $creditMemos,
        $inputs['credit_applications'] ?? []
    );

    if ($syncPayments) {
        agingSyncPaymentApplications($conn, $liveReport['payment_applications_log']);
    }

    return $liveReport;
}

/**
 * List available YYYY-MM months spanning existing periods, invoice due dates, and current month + 2.
 */
function agingListAvailableMonths(mysqli $conn, ?DateTimeImmutable $today = null): array
{
    agingSyncMysqlTimezone($conn);
    $todayObj = $today ?? agingGetToday();
    $curMonth = $todayObj->format('Y-m');
    $maxMonth = $todayObj->modify('first day of +2 months')->format('Y-m');
    $minMonth = $todayObj->modify('first day of -12 months')->format('Y-m');

    // Sargable MIN(date)/MAX(date) scan using idx_date instead of DATE_FORMAT(date, ...)
    if ($res = @$conn->query("SELECT MIN(date) AS min_d, MAX(date) AS max_d FROM mgp_maintracker WHERE (is_deleted = 0 OR is_deleted IS NULL) AND date >= '1970-01-01'")) {
        if ($r = $res->fetch_assoc()) {
            $minYm = !empty($r['min_d']) ? substr((string)$r['min_d'], 0, 7) : '';
            $maxYm = !empty($r['max_d']) ? substr((string)$r['max_d'], 0, 7) : '';
            if ($minYm !== '' && agingParseMonth($minYm)) {
                $minMonth = min($minMonth, $minYm);
            }
            if ($maxYm !== '' && agingParseMonth($maxYm)) {
                $maxMonth = max($maxMonth, $maxYm);
            }
        }
        $res->free();
    }

    if (agingHasTable($conn, 'aging_report_period')) {
        if ($resP = @$conn->query("SELECT MIN(month) AS min_m, MAX(month) AS max_m FROM aging_report_period")) {
            if ($rp = $resP->fetch_assoc()) {
                if (!empty($rp['min_m']) && agingParseMonth($rp['min_m'])) {
                    $minMonth = min($minMonth, $rp['min_m']);
                }
                if (!empty($rp['max_m']) && agingParseMonth($rp['max_m'])) {
                    $maxMonth = max($maxMonth, $rp['max_m']);
                }
            }
            $resP->free();
        }
    }

    $maxMonth = max($maxMonth, $curMonth);
    $tz = new DateTimeZone(AGING_TIMEZONE);
    $cursor = DateTimeImmutable::createFromFormat('!Y-m-d', $maxMonth . '-01', $tz);
    $stop = DateTimeImmutable::createFromFormat('!Y-m-d', $minMonth . '-01', $tz);

    $months = [];
    while ($cursor && $stop && $cursor >= $stop && count($months) < 120) {
        $ym = $cursor->format('Y-m');
        $months[] = [
            'month' => $ym,
            'label' => $cursor->format('F Y'),
        ];
        $cursor = $cursor->modify('-1 month');
    }

    return $months;
}

