<?php
require_once (is_file(dirname(__DIR__) . '/backend/bootstrap/app.php') ? dirname(__DIR__) . '/backend/bootstrap/app.php' : dirname(__DIR__, 2) . '/backend/bootstrap/app.php');
// fetch_process_tracker.php - COMPLETE BACKEND
ini_set('display_errors', 0);
error_reporting(0);

require_once MDASH_BACKEND_ROOT . '/access/auth_check.php';
require_once MDASH_BACKEND_ROOT . '/access/RoleGuard.php';
require_once MDASH_BACKEND_ROOT . '/access/CsrfGuard.php';

require_role(\Mdash\Access\RoleGuard::ALL_ROLES);

if (!(isset($_GET['export']) && $_GET['export'] === 'csv')) {
    header('Content-Type: application/json');
}
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verify_csrf_token();
}

include(MDASH_BACKEND_ROOT . '/database/connect.php');
require_once MDASH_BACKEND_ROOT . '/access/TextNormalizer.php';

$table = 'process_tracker';
$primaryKey = 'proc_trackerid';

// ✅ COLUMN MAPPING
$colMap = [
    'date'               => 'date',
    'ccdigit'            => 'ccdigit',
    'pharmacy_name'      => 'pharmacy_name',
    'inv_number'         => 'inv_number',
    'processed_amount'   => 'processed_amount',
    'authorization_form' => 'authorization_form',
    'trans_number'       => 'trans_number',
    'status'             => 'status',
    'email'              => 'email',
    'notes'              => 'notes',
    'id'                 => 'proc_trackerid'
];

$db_columns = [
    'proc_trackerid', 'customer_id', 'date', 'ccdigit', 'pharmacy_name', 
    'inv_number', 'processed_amount', 'authorization_form', 'trans_number', 
    'status', 'email', 'notes'
];

// ======================================================================
// 🔍 2. FILTERING LOGIC
// ======================================================================
$status_filter_sql = "";
$req_filter = $_REQUEST['filter_status'] ?? '';

if ($req_filter === 'pending') {
    $status_filter_sql = " AND (status = 'Pending' OR status = 'pending' OR LOWER(TRIM(COALESCE(status, ''))) = 'unpaid' OR status = '' OR status IS NULL) ";
} elseif ($req_filter === 'processed') {
    // Added: paid in one up, sent, website order, website paid, paylink, paylink paid
    $status_filter_sql = " AND UPPER(TRIM(COALESCE(status, ''))) IN ('COMPLETED', 'CANCELLED', 'PAID', 'PAID IN ONE UP', 'DECLINED', 'WEBSITE', 'TO PROCESS', 'PAST DUE', 'WEBSITE ORDER', 'WEBSITE PAID', 'PAYLINK', 'PAYLINK PAID', 'SENT') ";
}

$start_date = trim((string)($_REQUEST['start_date'] ?? ''));
$end_date = trim((string)($_REQUEST['end_date'] ?? ''));
if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $start_date)) { $start_date = ''; }
if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $end_date)) { $end_date = ''; }
$date_filter_sql = "";

if ($start_date !== '' && $end_date !== '') {
    $date_filter_sql = " AND date BETWEEN '" . $start_date . "' AND '" . $end_date . "' ";
} elseif ($start_date !== '') {
    $date_filter_sql = " AND date >= '" . $start_date . "' ";
} elseif ($end_date !== '') {
    $date_filter_sql = " AND date <= '" . $end_date . "' ";
}

$final_filter_sql = $status_filter_sql . $date_filter_sql;

// ======================================================================
// ⚡ 3. HELPER ACTIONS
// ======================================================================

if (isset($_POST['action'])) {
    
    // [GET PHARMACIES] - STRICT (Active Only, normalized ALL CAPS)
    if ($_POST['action'] === 'get_pharmacies') {
        $stmt = $conn->prepare("
            SELECT DISTINCT UPPER(TRIM(customer_name)) as clean_name 
            FROM customer 
            WHERE (is_deleted = 0 OR is_deleted IS NULL) 
            AND customer_name IS NOT NULL 
            AND TRIM(customer_name) != ''
            ORDER BY clean_name ASC
        ");
        $stmt->execute();
        $res = $stmt->get_result();
        $data = [];
        while ($row = $res->fetch_assoc()) {
            $data[] = normalize_upper($row['clean_name']);
        }
        $data = array_values(array_unique(array_filter($data, function ($v) { return $v !== ''; })));
        echo json_encode(['success' => true, 'pharmacies' => $data]);
        exit;
    }

    // [GET UNPAID INVOICES] - FIXED & ROBUST
    if ($_POST['action'] === 'get_unpaid_invoices') {
        $name = trim($_POST['pharmacy_name'] ?? '');
        if (empty($name)) { echo json_encode(['success' => false, 'message' => 'Name required']); exit; }

        // STEP 1: Validate Customer is Active (Separate check avoids JOIN fail on collation)
        // We check if the name matches an ACTIVE customer (Case Insensitive)
        $checkStmt = $conn->prepare("SELECT customer_id FROM customer WHERE TRIM(LOWER(customer_name)) = TRIM(LOWER(?)) AND is_deleted = 0 LIMIT 1");
        $checkStmt->bind_param("s", $name);
        $checkStmt->execute();
        $checkStmt->store_result();
        
        // If no active customer found, return empty (don't show invoices for deleted customers)
        if ($checkStmt->num_rows === 0) {
            echo json_encode(['success' => true, 'invoices' => []]);
            exit;
        }
        $checkStmt->close();

        // STEP 2: Fetch Invoices from Tracker (Case Insensitive Match)
        // We removed the INNER JOIN here because we already validated the customer above.
        // This ensures that if the Invoice name is "PHARMACY A" and Customer is "Pharmacy A", it still works.
$stmt = $conn->prepare("
    SELECT inv_no, date, total_amount 
    FROM mgp_maintracker 
    WHERE TRIM(LOWER(account_name)) = TRIM(LOWER(?)) 
    AND (is_deleted = 0 OR is_deleted IS NULL)
    AND (
        payment_status IS NULL 
        OR TRIM(payment_status) = '' 
        OR payment_status NOT IN ('PAID', 'WEBSITE', 'WEBSITE PAID', 'WEBSITE ORDER', 'WEBSITE PAID', 'PAYLINK', 'PAYLINK PAID')
    ) 
    ORDER BY date DESC
");
        $stmt->bind_param("s", $name);
        $stmt->execute();
        $res = $stmt->get_result();
        $data = [];
        
        // Helper to track duplicates if tracker has dirty data
        $seenInvoices = []; 

        while ($row = $res->fetch_assoc()) {
            // Deduplicate by Invoice Number in PHP (Safer than GROUP BY for SQL Modes)
            if (in_array($row['inv_no'], $seenInvoices)) continue;
            $seenInvoices[] = $row['inv_no'];

            $cleanAmount = preg_replace('/[^0-9.]/', '', $row['total_amount']);
            $data[] = [
                'inv_no' => $row['inv_no'],
                'total_amount' => $cleanAmount,
                'formatted_amount' => number_format((float)$cleanAmount, 2)
            ];
        }
        echo json_encode(['success' => true, 'invoices' => $data]);
        exit;
    }

    // [FETCH SINGLE]
    if ($_POST['action'] === 'fetch_single') {
        $id = intval($_POST['id']);
        $stmt = $conn->prepare("SELECT * FROM $table WHERE $primaryKey = ?");
        $stmt->bind_param("i", $id);
        $stmt->execute();
        echo json_encode($stmt->get_result()->fetch_assoc() ?: []);
        exit;
    }

    // [DELETE]
    if ($_POST['action'] === 'delete') {
        $id = intval($_POST['id']);
        $oldDel = \Mdash\Database\Connection::fetchOne($conn, "SELECT status, pharmacy_name, inv_number FROM {$table} WHERE {$primaryKey} = ? LIMIT 1", 'i', [$id]);
        if ($oldDel && \Mdash\Services\InvoiceSyncService::isPaidOrCollectedStatus((string)($oldDel['status'] ?? '')) && !\Mdash\Access\RoleGuard::canVerifyInvoicePayment()) {
            http_response_code(403);
            echo json_encode(['success' => false, 'message' => 'Only Accounting and Admin can delete or modify Paid payment records.']);
            exit;
        }
        if ($oldDel && in_array(strtoupper(trim((string)($oldDel['status'] ?? ''))), \Mdash\Services\InvoiceSyncService::PAID_TRIGGER_STATUSES, true)) {
            http_response_code(409);
            echo json_encode(['success' => false, 'message' => 'Cannot delete a Paid record directly. Revert its status to Unpaid with a reason first so Transactions and Invoices remain auditable.']);
            exit;
        }
        $stmt = $conn->prepare("DELETE FROM $table WHERE $primaryKey = ?");
        $stmt->bind_param("i", $id);
        $ok = $stmt->execute();
        if ($ok && $oldDel) {
            $actor = (string)($_SESSION['full_name'] ?? $_SESSION['username'] ?? 'User');
            \Mdash\Services\AuditLogService::writeActivity(
                $conn,
                "{$actor} deleted pending Process Tracker entry #{$id} ({$oldDel['pharmacy_name']} / {$oldDel['inv_number']}).",
                'Process Tracker'
            );
        }
        echo json_encode(['success' => $ok]);
        exit;
    }

// [SAVE ACTION - WITH DETAILED LOGGING & BI-DIRECTIONAL ERP/TRANSACTION SYNC]
    if ($_POST['action'] === 'save') {
        \Mdash\Services\InvoiceSyncService::ensureAccountingSchema($conn);
        $id = isset($_POST['id']) && is_numeric($_POST['id']) ? intval($_POST['id']) : 0;
        $user_name = (string)($_SESSION['full_name'] ?? $_SESSION['username'] ?? 'System');
        
        // Data from Form (normalized)
        $new = [
            'date'               => trim((string)($_POST['date'] ?? '')),
            'ccdigit'            => normalize_upper($_POST['ccdigit'] ?? ''),
            'pharmacy_name'      => normalize_upper($_POST['pharmacy_name'] ?? ''),
            'inv_number'         => normalize_upper($_POST['inv_number'] ?? ''),
            'processed_amount'   => trim((string)($_POST['processed_amount'] ?? '')),
            'authorization_form' => normalize_upper($_POST['authorization_form'] ?? ''),
            'trans_number'       => normalize_upper($_POST['trans_number'] ?? '0'),
            'status'             => trim((string)($_POST['status'] ?? '')),
            'email'              => normalize_email($_POST['email'] ?? ''),
            'notes'              => normalize_note($_POST['notes'] ?? '')
        ];
        $paymentMethod = normalize_upper($_POST['payment_method'] ?? '');
        $revertReason  = trim((string)($_POST['revert_reason'] ?? ''));
        $reqErpInvId   = isset($_POST['erp_invoice_id']) && is_numeric($_POST['erp_invoice_id']) ? (int)$_POST['erp_invoice_id'] : 0;

        $old = null;
        $description = "";
        $paid_statuses = \Mdash\Services\InvoiceSyncService::PAID_TRIGGER_STATUSES;

        if ($id > 0) {
            // 1. Fetch current data BEFORE update
            $stmt_old = $conn->prepare("SELECT * FROM $table WHERE $primaryKey = ?");
            $stmt_old->bind_param("i", $id);
            $stmt_old->execute();
            $old = $stmt_old->get_result()->fetch_assoc();
            $stmt_old->close();
        }

        $oldStatusUpper = strtoupper(trim((string)($old['status'] ?? '')));
        $newStatusUpper = strtoupper(trim((string)$new['status']));
        $old_status_was_paid = ($old !== null) && in_array($oldStatusUpper, $paid_statuses, true);
        $new_status_is_paid  = in_array($newStatusUpper, $paid_statuses, true);
        $isReversal          = $old_status_was_paid && !$new_status_is_paid;

        $old_is_paid_or_collected = ($old !== null) && \Mdash\Services\InvoiceSyncService::isPaidOrCollectedStatus((string)($old['status'] ?? ''));
        $new_is_paid_or_collected = \Mdash\Services\InvoiceSyncService::isPaidOrCollectedStatus((string)$new['status']);
        if (($old_is_paid_or_collected || $new_is_paid_or_collected) && !\Mdash\Access\RoleGuard::canVerifyInvoicePayment()) {
            http_response_code(403);
            echo json_encode([
                'success' => false,
                'message' => 'Only Accounting and Admin can verify, mark, modify, or revert Paid invoice payments.',
            ]);
            exit;
        }

        if ($isReversal && $revertReason === '') {
            http_response_code(400);
            echo json_encode([
                'success' => false,
                'message' => 'A reversal reason is required when reverting a Paid payment back to ' . ($new['status'] ?: 'Unpaid') . '.',
            ]);
            exit;
        }

        if ($id > 0 && $old) {
            $diffs = [];
            $labels = [
                'date' => 'Date', 
                'ccdigit' => 'CC Digits', 
                'pharmacy_name' => 'Pharmacy Name', 
                'inv_number' => 'Invoice Number', 
                'processed_amount' => 'Processed Amount', 
                'authorization_form' => 'Authorized By', 
                'trans_number' => 'Transaction Number', 
                'status' => 'Status', 
                'email' => 'Email Address', 
                'notes' => 'Notes'
            ];

            foreach ($new as $key => $new_val) {
                $old_val = $old[$key] ?? '';
                if (trim((string)$old_val) !== trim((string)$new_val)) {
                    $old_display = ($old_val === '' || $old_val === null) ? 'N/A' : $old_val;
                    $new_display = ($new_val === '' || $new_val === null) ? 'N/A' : $new_val;
                    $diffs[] = $labels[$key] . " from $old_display to $new_display";
                }
            }

            $uName = strtoupper($user_name);
            $pName = strtoupper((string)($old['pharmacy_name'] ?? $new['pharmacy_name']));

            if (!empty($diffs)) {
                $description = "$uName updated $pName: " . implode(", ", $diffs);
            } else {
                $description = "$uName saved $pName without changes.";
            }
            if ($isReversal) {
                $description .= " | REVERT REASON: {$revertReason}";
            }
        } else {
            $uName = strtoupper($user_name);
            $pName = strtoupper($new['pharmacy_name']);
            $description = "$uName created record for $pName (Inv: " . $new['inv_number'] . ")";
        }

        // Get Customer ID & ERP Invoice ID
        $custId = null;
        $cs = $conn->prepare("SELECT customer_id FROM customer WHERE UPPER(TRIM(customer_name)) = ? AND (is_deleted = 0 OR is_deleted IS NULL) LIMIT 1");
        $cs->bind_param("s", $new['pharmacy_name']);
        $cs->execute();
        if ($r = $cs->get_result()->fetch_assoc()) {
            $custId = (int)$r['customer_id'];
        }
        $cs->close();

        $erpInvId = $reqErpInvId > 0 ? $reqErpInvId : (int)($old['erp_invoice_id'] ?? 0);
        if ($erpInvId <= 0 && $new['inv_number'] !== '' && \Mdash\Database\Connection::tableExists($conn, 'erp_invoices')) {
            $invRow = $custId
                ? \Mdash\Database\Connection::fetchOne($conn, 'SELECT erp_invoice_id FROM erp_invoices WHERE customer_id = ? AND UPPER(TRIM(invoice_no)) = ? LIMIT 1', 'is', [$custId, $new['inv_number']])
                : \Mdash\Database\Connection::fetchOne($conn, 'SELECT erp_invoice_id FROM erp_invoices WHERE UPPER(TRIM(invoice_no)) = ? LIMIT 1', 's', [$new['inv_number']]);
            if ($invRow) {
                $erpInvId = (int)$invRow['erp_invoice_id'];
            }
        }
        $erpInvParam = $erpInvId > 0 ? $erpInvId : null;

        $hasPtExt = \Mdash\Database\Connection::columnExists($conn, $table, 'payment_method')
            && \Mdash\Database\Connection::columnExists($conn, $table, 'revert_reason');

        if ($id === 0) {
            if ($hasPtExt) {
                $stmt = $conn->prepare("INSERT INTO $table (date, ccdigit, pharmacy_name, customer_id, erp_invoice_id, inv_number, processed_amount, authorization_form, payment_method, trans_number, status, email, notes) VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?)");
                $stmt->bind_param("sssiissssssss", $new['date'], $new['ccdigit'], $new['pharmacy_name'], $custId, $erpInvParam, $new['inv_number'], $new['processed_amount'], $new['authorization_form'], $paymentMethod, $new['trans_number'], $new['status'], $new['email'], $new['notes']);
            } else {
                $stmt = $conn->prepare("INSERT INTO $table (date, ccdigit, pharmacy_name, customer_id, inv_number, processed_amount, authorization_form, trans_number, status, email, notes) VALUES (?,?,?,?,?,?,?,?,?,?,?)");
                $stmt->bind_param("sssisssssss", $new['date'], $new['ccdigit'], $new['pharmacy_name'], $custId, $new['inv_number'], $new['processed_amount'], $new['authorization_form'], $new['trans_number'], $new['status'], $new['email'], $new['notes']);
            }
        } else {
            if ($hasPtExt) {
                if ($isReversal) {
                    $revReasonShort = mb_substr($revertReason, 0, 255);
                    $revBy = mb_substr($user_name, 0, 150);
                    $stmt = $conn->prepare("UPDATE $table SET date=?, ccdigit=?, pharmacy_name=?, customer_id=?, erp_invoice_id=?, inv_number=?, processed_amount=?, authorization_form=?, payment_method=?, trans_number=?, status=?, email=?, notes=?, revert_reason=?, reverted_by=?, reverted_at=NOW() WHERE $primaryKey=?");
                    $stmt->bind_param("sssiissssssssssi", $new['date'], $new['ccdigit'], $new['pharmacy_name'], $custId, $erpInvParam, $new['inv_number'], $new['processed_amount'], $new['authorization_form'], $paymentMethod, $new['trans_number'], $new['status'], $new['email'], $new['notes'], $revReasonShort, $revBy, $id);
                } else {
                    $stmt = $conn->prepare("UPDATE $table SET date=?, ccdigit=?, pharmacy_name=?, customer_id=?, erp_invoice_id=?, inv_number=?, processed_amount=?, authorization_form=?, payment_method=?, trans_number=?, status=?, email=?, notes=? WHERE $primaryKey=?");
                    $stmt->bind_param("sssiissssssssi", $new['date'], $new['ccdigit'], $new['pharmacy_name'], $custId, $erpInvParam, $new['inv_number'], $new['processed_amount'], $new['authorization_form'], $paymentMethod, $new['trans_number'], $new['status'], $new['email'], $new['notes'], $id);
                }
            } else {
                $stmt = $conn->prepare("UPDATE $table SET date=?, ccdigit=?, pharmacy_name=?, customer_id=?, inv_number=?, processed_amount=?, authorization_form=?, trans_number=?, status=?, email=?, notes=? WHERE $primaryKey=?");
                $stmt->bind_param("sssisssssssi", $new['date'], $new['ccdigit'], $new['pharmacy_name'], $custId, $new['inv_number'], $new['processed_amount'], $new['authorization_form'], $new['trans_number'], $new['status'], $new['email'], $new['notes'], $id);
            }
        }

        if ($stmt->execute()) {
            $final_id = ($id === 0) ? $conn->insert_id : $id;

            // 4. INSERT INTO PROCESS TRACKER LOGS
            $log_stmt = $conn->prepare("INSERT INTO process_tracker_logs (proc_trackerid, description) VALUES (?, ?)");
            $log_stmt->bind_param("is", $final_id, $description);
            $log_stmt->execute();
            $log_stmt->close();

            // 5. INSERT INTO TRANSACTION TABLE WHEN NEWLY PAID
            $trans_no_clean = trim($new['trans_number']);
            $trans_no_valid = !empty($trans_no_clean) && $trans_no_clean !== '0';
            $should_insert_trans = $new_status_is_paid && $trans_no_valid && !$old_status_was_paid;

            if ($should_insert_trans) {
                $dup_check = $conn->prepare("SELECT trans_id FROM `transaction` WHERE UPPER(TRIM(trans_no)) = ? AND UPPER(TRIM(trans_status)) NOT IN ('VOID', 'DECLINED') LIMIT 1");
                $dup_check->bind_param("s", $trans_no_clean);
                $dup_check->execute();
                $dup_check->store_result();
                $already_exists = $dup_check->num_rows > 0;
                $dup_check->close();

                if (!$already_exists) {
                    $trans_user = normalize_upper($_SESSION['full_name'] ?? $_SESSION['username'] ?? 'System');
                    $hasTxExt = \Mdash\Database\Connection::columnExists($conn, 'transaction', 'proc_trackerid');
                    if ($hasTxExt) {
                        $trans_stmt = $conn->prepare("
                            INSERT INTO `transaction`
                                (customer_id, proc_trackerid, erp_invoice_id, trans_date, trans_invoice, trans_sales, trans_no, trans_status, trans_cc, trans_user, card_used, customer_name, ar_comment)
                            VALUES
                                (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
                        ");
                        $trans_stmt->bind_param(
                            "iiissssssssss",
                            $custId,
                            $final_id,
                            $erpInvParam,
                            $new['date'],
                            $new['inv_number'],
                            $new['processed_amount'],
                            $trans_no_clean,
                            $new['status'],
                            $new['ccdigit'],
                            $trans_user,
                            $new['authorization_form'],
                            $new['pharmacy_name'],
                            $new['notes']
                        );
                    } else {
                        $trans_stmt = $conn->prepare("
                            INSERT INTO `transaction`
                                (customer_id, trans_date, trans_invoice, trans_sales, trans_no, trans_status, trans_cc, trans_user, card_used, ar_comment)
                            VALUES
                                (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
                        ");
                        $trans_stmt->bind_param(
                            "isssssssss",
                            $custId,
                            $new['date'],
                            $new['inv_number'],
                            $new['processed_amount'],
                            $trans_no_clean,
                            $new['status'],
                            $new['ccdigit'],
                            $trans_user,
                            $new['authorization_form'],
                            $new['notes']
                        );
                    }
                    $trans_stmt->execute();
                    $trans_stmt->close();
                }
            }

            // 6. REVERSAL FROM PAID -> UNPAID / DECLINED / PENDING: VOID TRANSACTION (PRESERVE HISTORY) + NOTIFY TEAM
            if ($isReversal) {
                $targetTxStatus = ($newStatusUpper === 'DECLINED' || $newStatusUpper === 'DECLINE') ? 'DECLINED' : 'VOID';
                $actorName = $user_name;
                $voidStamp = "[{$targetTxStatus} " . date('Y-m-d H:i') . " by {$actorName}: {$revertReason}]";
                $oldTransNo = trim((string)($old['trans_number'] ?? ''));

                $hasTxVoidCols = \Mdash\Database\Connection::columnExists($conn, 'transaction', 'proc_trackerid')
                    && \Mdash\Database\Connection::columnExists($conn, 'transaction', 'void_reason');

                $matchedTx = [];
                if ($hasTxVoidCols) {
                    $matchedTx = \Mdash\Database\Connection::fetchAll(
                        $conn,
                        "SELECT trans_id, ar_comment FROM `transaction` WHERE proc_trackerid = ? AND UPPER(TRIM(trans_status)) NOT IN ('VOID', 'DECLINED')",
                        'i',
                        [$final_id]
                    );
                }
                if (empty($matchedTx) && $new['inv_number'] !== '') {
                    $txNumToMatch = ($oldTransNo !== '' && $oldTransNo !== '0') ? $oldTransNo : $trans_no_clean;
                    if ($txNumToMatch !== '' && $txNumToMatch !== '0') {
                        $matchedTx = \Mdash\Database\Connection::fetchAll(
                            $conn,
                            "SELECT trans_id, ar_comment FROM `transaction` WHERE UPPER(TRIM(trans_invoice)) = ? AND UPPER(TRIM(trans_no)) = ? AND UPPER(TRIM(trans_status)) NOT IN ('VOID', 'DECLINED')",
                            'ss',
                            [$new['inv_number'], $txNumToMatch]
                        );
                    } elseif ($custId) {
                        $matchedTx = \Mdash\Database\Connection::fetchAll(
                            $conn,
                            "SELECT trans_id, ar_comment FROM `transaction` WHERE customer_id = ? AND UPPER(TRIM(trans_invoice)) = ? AND UPPER(TRIM(trans_status)) IN ('PAID', 'PAID IN ONE UP', 'WEBSITE PAID', 'PAYLINK PAID', 'SUCCESS')",
                            'is',
                            [$custId, $new['inv_number']]
                        );
                    }
                }

                foreach ($matchedTx as $mtx) {
                    $prevComment = trim((string)($mtx['ar_comment'] ?? ''));
                    $nextComment = mb_substr(trim($prevComment !== '' ? ($prevComment . ' ' . $voidStamp) : $voidStamp), 0, 255);
                    if ($hasTxVoidCols) {
                        \Mdash\Database\Connection::execute(
                            $conn,
                            "UPDATE `transaction` SET trans_status = ?, ar_comment = ?, void_reason = ?, voided_by = ?, voided_at = NOW() WHERE trans_id = ?",
                            'ssssi',
                            [$targetTxStatus, $nextComment, mb_substr($revertReason, 0, 255), mb_substr($actorName, 0, 150), (int)$mtx['trans_id']]
                        );
                    } else {
                        \Mdash\Database\Connection::execute(
                            $conn,
                            "UPDATE `transaction` SET trans_status = ?, ar_comment = ? WHERE trans_id = ?",
                            'ssi',
                            [$targetTxStatus, $nextComment, (int)$mtx['trans_id']]
                        );
                    }
                }

                \Mdash\Services\AuditLogService::writeActivity(
                    $conn,
                    "{$actorName} reverted payment for {$new['pharmacy_name']} (Inv: {$new['inv_number']}) from {$oldStatusUpper} to {$new['status']}. Linked transaction(s) marked {$targetTxStatus}. Reason: {$revertReason}",
                    'Payment Reversal'
                );

                \Mdash\Services\AuditLogService::notifyRoles(
                    $conn,
                    ['ADMIN', 'ACCOUNTING', 'ADMIN_SALES'],
                    'payment_reverted',
                    "Payment Reverted to {$new['status']}: {$new['inv_number']}",
                    "{$actorName} reverted {$new['pharmacy_name']} invoice {$new['inv_number']} from {$oldStatusUpper} to {$new['status']}. Reason: {$revertReason}",
                    '/trackers?tab=process',
                    $actorName
                );
            } elseif ($new_status_is_paid && !$old_status_was_paid) {
                \Mdash\Services\AuditLogService::writeActivity(
                    $conn,
                    "{$user_name} posted {$new['status']} payment for {$new['pharmacy_name']} (Inv: {$new['inv_number']}, Amount: $" . number_format((float)$new['processed_amount'], 2) . ').',
                    'Process Tracker'
                );
            }

            // 7. BI-DIRECTIONAL SETTLEMENT RECALCULATION ACROSS ONEUP ERP, MAIN TRACKER & LEGACY INVOICES
            if ($new['inv_number'] !== '' || $erpInvId > 0) {
                if (in_array($newStatusUpper, ['CANCELLED', 'CANCELED'], true)) {
                    \Mdash\Services\ErpService::syncInvoiceStatusFromTracker(
                        $conn,
                        $new['inv_number'],
                        $new['status'],
                        (int)($custId ?? 0),
                        (int)($erpInvParam ?? 0)
                    );
                } else {
                    \Mdash\Services\InvoiceSyncService::recalculateInvoiceSettlement(
                        $conn,
                        $erpInvParam,
                        null,
                        $new['inv_number'],
                        $custId,
                        $paymentMethod,
                        $new['date']
                    );
                }
            }

            echo json_encode([
                'success' => true,
                'message' => $isReversal
                    ? "Reverted to {$new['status']}. Transaction marked for audit history and invoice reopened."
                    : 'Saved and Logged successfully',
                'reverted' => $isReversal,
            ]);
        } else {
            echo json_encode(['success' => false, 'message' => $stmt->error]);
        }
        exit;
    }

    // [FETCH HISTORY ACTION]
    if ($_POST['action'] === 'fetch_history') {
        $id = intval($_POST['id']);
        $stmt = $conn->prepare("SELECT description, log_date FROM process_tracker_logs WHERE proc_trackerid = ? ORDER BY log_date DESC");
        $stmt->bind_param("i", $id);
        $stmt->execute();
        $res = $stmt->get_result();
        $history = [];
        while ($row = $res->fetch_assoc()) {
            $history[] = [
                'desc' => $row['description'],
                'date' => date('M d, Y h:i A', strtotime($row['log_date']))
            ];
        }
        echo json_encode(['success' => true, 'history' => $history]);
        exit;
    }

// [GET REGISTERED CARDS] - NEW ACTION
if ($_POST['action'] === 'get_pharmacy_cards') {
    $name = trim($_POST['pharmacy_name'] ?? '');
    
    // Find customer_id
    $stmt = $conn->prepare("SELECT customer_id FROM customer WHERE TRIM(LOWER(customer_name)) = TRIM(LOWER(?)) AND is_deleted = 0 LIMIT 1");
    $stmt->bind_param("s", $name);
    $stmt->execute();
    $res = $stmt->get_result();
    $cust = $res->fetch_assoc();

    if (!$cust) {
        echo json_encode(['success' => true, 'cards' => []]);
        exit;
    }

    // Fetch AVAILABLE payments
    $stmt = $conn->prepare("
        SELECT customer_cc_last4, customer_mop, card_name 
        FROM payment 
        WHERE customer_id = ? 
        AND customer_status = 'AVAILABLE'
    ");
    $stmt->bind_param("i", $cust['customer_id']);
    $stmt->execute();
    $res = $stmt->get_result();
    
    $cards = [];
    while ($row = $res->fetch_assoc()) {
        $cards[] = [
            'last4'     => $row['customer_cc_last4'],
            'mop'       => $row['customer_mop'],
            'card_name' => $row['card_name'] ?: 'Unnamed Card'
        ];
    }

    // Even if $cards is empty, success is true, length will be 0
    echo json_encode(['success' => true, 'cards' => $cards]);
    exit;
}
}

// ======================================================================
// 📊 4. DATATABLES FETCH & SEARCH
// ======================================================================

$sql_base = "SELECT " . implode(", ", $db_columns) . " FROM $table";
$sql_total = "SELECT COUNT($primaryKey) FROM $table";

if ($status_filter_sql) {
    $sql_total .= " WHERE 1=1 $status_filter_sql";
}

$where_sql = "";
$params = [];
$types = "";

if (!empty($_REQUEST['search']['value'])) {
    $val = $_REQUEST['search']['value'];
    $where_sql = " WHERE (
        pharmacy_name LIKE ? OR 
        inv_number LIKE ? OR 
        notes LIKE ? OR 
        status LIKE ? OR
        email LIKE ? OR
        ccdigit LIKE ? OR
        authorization_form LIKE ? OR
        trans_number LIKE ?
    )";
    $term = "%$val%";
    $params = [$term, $term, $term, $term, $term, $term, $term, $term];
    $types = "ssssssss";
}

if (isset($_REQUEST['columns']) && is_array($_REQUEST['columns'])) {
    foreach ($_REQUEST['columns'] as $col) {
        $searchVal = $col['search']['value'] ?? '';
        $dataKey = $col['data'] ?? ''; 
        if ($searchVal !== '' && isset($colMap[$dataKey])) {
            if ($where_sql === "") {
                $where_sql = " WHERE ";
            } else {
                $where_sql .= " AND ";
            }
            $dbField = $colMap[$dataKey];
            $where_sql .= "$dbField LIKE ? ";
            $params[] = "%$searchVal%";
            $types .= "s";
        }
    }
}

if ($where_sql) {
    if ($final_filter_sql) $where_sql .= $final_filter_sql;
} else {
    if ($final_filter_sql) $where_sql = " WHERE 1=1 $final_filter_sql";
}

$sql_final = $sql_base . $where_sql . " ORDER BY date DESC";

if (isset($_POST['start']) && $_POST['length'] != -1) {
    $sql_final .= " LIMIT " . intval($_POST['start']) . ", " . intval($_POST['length']);
}

if (isset($_GET['export']) && $_GET['export'] === 'csv') {
    $stmt = $conn->prepare($sql_final); 
    if (!empty($params)) {
        $stmt->bind_param($types, ...$params);
    }
    $stmt->execute();
    $res = $stmt->get_result();
    
    header('Content-Type: text/csv');
    header('Content-Disposition: attachment; filename="process_tracker_export.csv"');
    $out = fopen('php://output', 'w');
    fputcsv($out, array_keys($colMap));
    while ($r = $res->fetch_assoc()) {
        $csvRow = [];
        foreach ($colMap as $k => $v) $csvRow[] = $r[$v] ?? '';
        fputcsv($out, $csvRow);
    }
    fclose($out);
    exit;
}

$cStmt = $conn->prepare($sql_total);
$cStmt->execute();
$cStmt->bind_result($recordsTotal);
$cStmt->fetch();
$cStmt->close();

$countSql = "SELECT COUNT($primaryKey) FROM $table " . $where_sql;
$fStmt = $conn->prepare($countSql);
if (!empty($params)) {
    $fStmt->bind_param($types, ...$params);
}
$fStmt->execute();
$fStmt->bind_result($recordsFiltered);
$fStmt->fetch();
$fStmt->close();

$stmt = $conn->prepare($sql_final);
if (!empty($params)) {
    $stmt->bind_param($types, ...$params);
}
$stmt->execute();
$res = $stmt->get_result();
$data = [];

while ($row = $res->fetch_assoc()) {
    $row['id'] = $row['proc_trackerid'];
    $row['processed_amount'] = '$' . number_format((float)$row['processed_amount'], 2);
    
    if (empty($row['customer_id']) || $row['customer_id'] == 0) {
        $n = trim($row['pharmacy_name']);
        $find = $conn->prepare("SELECT customer_id FROM customer WHERE LOWER(TRIM(customer_name)) = LOWER(TRIM(?)) LIMIT 1");
        $find->bind_param("s", $n);
        $find->execute();
        if ($f = $find->get_result()->fetch_assoc()) {
            $row['customer_id'] = $f['customer_id'];
            $up = $conn->prepare("UPDATE process_tracker SET customer_id = ? WHERE proc_trackerid = ?");
            $up->bind_param("ii", $f['customer_id'], $row['id']); $up->execute(); $up->close();
        }
        $find->close();
    }
    
    $data[] = $row;
}

echo json_encode([
    "draw" => intval($_POST['draw'] ?? 0),
    "recordsTotal" => $recordsTotal,
    "recordsFiltered" => $recordsFiltered,
    "data" => $data
]);
?>