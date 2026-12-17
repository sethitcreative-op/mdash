<?php
require_once (is_file(dirname(__DIR__) . '/backend/bootstrap/app.php') ? dirname(__DIR__) . '/backend/bootstrap/app.php' : dirname(__DIR__, 2) . '/backend/bootstrap/app.php');
ini_set('display_errors', 0);
error_reporting(0);

require_once MDASH_BACKEND_ROOT . '/access/auth_check.php';
require_once MDASH_BACKEND_ROOT . '/access/RoleGuard.php';
require_once MDASH_BACKEND_ROOT . '/access/CsrfGuard.php';

require_role(\Mdash\Access\RoleGuard::ALL_ROLES);

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verify_csrf_token();
}

include(MDASH_BACKEND_ROOT . '/database/connect.php');

function json_response(array $data, int $code = 200): void
{
    http_response_code($code);
    header('Content-Type: application/json; charset=UTF-8');
    echo json_encode($data);
    exit;
}

function safe_trim($value): string
{
    return trim((string)($value ?? ''));
}

// ======================================================
// FETCH HISTORY
// ======================================================
if (isset($_POST['action']) && $_POST['action'] === 'fetch_history') {
    $id = isset($_POST['id']) ? (int)$_POST['id'] : 0;
    if ($id <= 0) {
        json_response(['status' => 'error', 'message' => 'Record ID missing.'], 400);
    }

    $stmt = $conn->prepare("
        SELECT
            DATE_FORMAT(date, '%b %d, %Y %h:%i %p') AS formatted_date,
            description
        FROM mgptracker_logs
        WHERE mgptracker_id = ?
        ORDER BY date DESC
    ");
    if (!$stmt) {
        error_log('update_tracker history prepare failed: ' . $conn->error);
        json_response(['status' => 'error', 'message' => 'Failed to load history.'], 500);
    }

    $stmt->bind_param('i', $id);
    if (!$stmt->execute()) {
        error_log('update_tracker history execute failed: ' . $stmt->error);
        $stmt->close();
        json_response(['status' => 'error', 'message' => 'Failed to fetch history.'], 500);
    }

    $result = $stmt->get_result();
    $logs = [];
    while ($row = $result->fetch_assoc()) {
        $logs[] = [
            'date'        => $row['formatted_date'],
            'description' => $row['description']
        ];
    }

    $stmt->close();
    json_response(['status' => 'success', 'data' => $logs]);
}

// ======================================================
// CSV EXPORT (Preserves live Tracking Number column)
// ======================================================
if ((isset($_GET['export']) && $_GET['export'] === 'csv') || (isset($_GET['action']) && $_GET['action'] === 'export_csv')) {
    $mode        = strtolower(safe_trim($_GET['mode'] ?? 'all'));
    if (!in_array($mode, ['all', 'open', 'processed'], true)) {
        $mode = 'all';
    }
    $searchValue = safe_trim($_GET['search'] ?? $_GET['q'] ?? '');
    $startDate   = safe_trim($_GET['start_date'] ?? '');
    $endDate     = safe_trim($_GET['end_date'] ?? '');

    if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $startDate)) { $startDate = ''; }
    if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $endDate)) { $endDate = ''; }

    $filename = $mode === 'open'
        ? 'open_invoices'
        : ($mode === 'processed' ? 'processed_invoices' : 'maintracker_data');
    if ($startDate !== '' && $endDate !== '') {
        $filename .= '_' . $startDate . '_to_' . $endDate;
    }
    if ($searchValue !== '') {
        $filename .= '_filtered';
    }
    $filename .= '_' . date('Y-m-d_H-i-s') . '.csv';

    header('Content-Type: text/csv; charset=UTF-8');
    header('Content-Disposition: attachment; filename="' . $filename . '"');
    header('Pragma: no-cache');
    header('Expires: 0');

    $output = fopen('php://output', 'w');

    fputcsv($output, [
        'ID',
        'Date',
        'Account Name',
        'Invoice No',
        'Total Amount',
        'Payment Status',
        'Delivery Status',
        'Tracking Number',
        'Notes',
        'Uploaded By'
    ]);

    $whereConditions = ['(is_deleted = 0 OR is_deleted IS NULL)'];
    if ($mode === 'open') {
        $whereConditions[] = "UPPER(TRIM(COALESCE(payment_status, ''))) NOT IN ('PAID', 'PAID IN ONE UP', 'WEBSITE PAID', 'PAYLINK PAID', 'DECLINE', 'CANCELLED')";
    } elseif ($mode === 'processed') {
        $whereConditions[] = "UPPER(TRIM(COALESCE(payment_status, ''))) IN ('PAID', 'PAID IN ONE UP', 'WEBSITE PAID', 'PAYLINK PAID')";
    }
    $params = [];
    $types = '';

    if ($searchValue !== '') {
        $likeSearch = '%' . $searchValue . '%';
        $whereConditions[] = "(account_name LIKE ? OR inv_no LIKE ? OR payment_status LIKE ? OR delivery_status LIKE ? OR tracking_number LIKE ? OR notes LIKE ?)";
        array_push($params, $likeSearch, $likeSearch, $likeSearch, $likeSearch, $likeSearch, $likeSearch);
        $types .= 'ssssss';
    }

    if ($startDate !== '' && $endDate !== '') {
        $whereConditions[] = "DATE(date) BETWEEN ? AND ?";
        array_push($params, $startDate, $endDate);
        $types .= 'ss';
    }

    $whereClause = 'WHERE ' . implode(' AND ', $whereConditions);

    $sql = "
        SELECT
            mgptracker_id AS id,
            date,
            account_name,
            inv_no,
            total_amount,
            payment_status,
            delivery_status,
            tracking_number,
            notes,
            uploaded_by
        FROM mgp_maintracker
        {$whereClause}
        ORDER BY date DESC
    ";

    if (!empty($params)) {
        $stmt = $conn->prepare($sql);
        if (!$stmt) {
            error_log('update_tracker CSV prepare failed: ' . $conn->error);
            fclose($output);
            exit;
        }
        $stmt->bind_param($types, ...$params);
        if (!$stmt->execute()) {
            error_log('update_tracker CSV execute failed: ' . $stmt->error);
            $stmt->close();
            fclose($output);
            exit;
        }
        $result = $stmt->get_result();
    } else {
        $result = $conn->query($sql);
        if (!$result) {
            error_log('update_tracker CSV query failed: ' . $conn->error);
            fclose($output);
            exit;
        }
    }

    while ($row = $result->fetch_assoc()) {
        fputcsv($output, [
            $row['id'],
            $row['date'],
            $row['account_name'],
            $row['inv_no'],
            $row['total_amount'],
            $row['payment_status'],
            $row['delivery_status'],
            $row['tracking_number'] ?? '',
            $row['notes'] ?? '',
            $row['uploaded_by'] ?? 'N/A'
        ]);
    }

    if (isset($stmt) && $stmt instanceof mysqli_stmt) {
        $stmt->close();
    }

    fclose($output);
    $conn->close();
    exit;
}

// ======================================================
// ADD ENTRY (Preserves live Tracking Number)
// ======================================================
if (isset($_POST['action']) && $_POST['action'] === 'add') {
    $date            = safe_trim($_POST['date'] ?? '');
    $account_name    = safe_trim($_POST['account_name'] ?? '');
    $inv_no          = safe_trim($_POST['inv_no'] ?? '');
    $total_amount    = (float)str_replace([',', '$', ' '], '', (string)($_POST['total_amount'] ?? '0'));
    $payment_status  = safe_trim($_POST['payment_status'] ?? '');
    $delivery_status = safe_trim($_POST['delivery_status'] ?? '');
    $tracking_number = safe_trim($_POST['tracking_number'] ?? '');
    $notes           = safe_trim($_POST['notes'] ?? '');
    $uploaded_by     = (string)($_SESSION['username'] ?? '');

    if ($date === '' || $account_name === '' || $inv_no === '') {
        json_response(['status' => 'error', 'message' => 'Missing required fields.'], 400);
    }

    $canVerifyPaid = \Mdash\Access\RoleGuard::canVerifyInvoicePayment();
    if (\Mdash\Services\InvoiceSyncService::isTrackerPaidStatus($payment_status) && !$canVerifyPaid) {
        json_response([
            'status'  => 'error',
            'success' => false,
            'message' => 'Only Accounting and Admin can mark or verify an invoice as Paid.'
        ], 403);
    }

    \Mdash\Services\ErpService::ensureTrackerLinkSchema($conn);

    $resolvedCustomerId = 0;
    if ($custStmt = @$conn->prepare("SELECT customer_id FROM customer WHERE UPPER(TRIM(customer_name)) = UPPER(TRIM(?)) AND (is_deleted = 0 OR is_deleted IS NULL) LIMIT 1")) {
        $custStmt->bind_param('s', $account_name);
        if ($custStmt->execute()) {
            $cRow = $custStmt->get_result()->fetch_assoc();
            if ($cRow) {
                $resolvedCustomerId = (int)$cRow['customer_id'];
            }
        }
        $custStmt->close();
    }

    $stmt = $conn->prepare("
        INSERT INTO mgp_maintracker
        (customerID, date, account_name, inv_no, total_amount, payment_status, delivery_status, tracking_number, notes, uploaded_by)
        VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
    ");
    if (!$stmt) {
        error_log('update_tracker add prepare failed: ' . $conn->error);
        json_response(['status' => 'error', 'message' => 'Failed to add entry.'], 500);
    }

    $stmt->bind_param(
        'isssdsssss',
        $resolvedCustomerId,
        $date,
        $account_name,
        $inv_no,
        $total_amount,
        $payment_status,
        $delivery_status,
        $tracking_number,
        $notes,
        $uploaded_by
    );

    if (!$stmt->execute()) {
        error_log('update_tracker add execute failed: ' . $stmt->error);
        $stmt->close();
        json_response(['status' => 'error', 'message' => 'Failed to add entry.'], 500);
    }

    $new_id = (int)$conn->insert_id;
    $stmt->close();

    try {
        $syncedErpId = \Mdash\Services\InvoiceSyncService::syncTrackerRowToErp($conn, $new_id);
        if (in_array(strtoupper(trim($payment_status)), ['CANCELLED', 'CANCELED'], true) && $syncedErpId > 0) {
            \Mdash\Services\ErpService::syncInvoiceStatusFromTracker($conn, $inv_no, $payment_status, $resolvedCustomerId, $syncedErpId, $new_id);
        } elseif (
            $canVerifyPaid
            && \Mdash\Services\InvoiceSyncService::isTrackerPaidStatus($payment_status)
            && $syncedErpId > 0
            && \Mdash\Database\Connection::columnExists($conn, 'erp_invoices', 'payment_verified_by')
        ) {
            $vId = (int)($_SESSION['user_id'] ?? 0);
            $vName = trim((string)($_SESSION['full_name'] ?? $_SESSION['username'] ?? 'User')) ?: 'User';
            \Mdash\Database\Connection::execute(
                $conn,
                "UPDATE erp_invoices SET paid_at = COALESCE(paid_at, NOW()), payment_verified_by = COALESCE(payment_verified_by, ?), payment_verified_by_name = COALESCE(payment_verified_by_name, ?), payment_verified_at = COALESCE(payment_verified_at, NOW()) WHERE erp_invoice_id = ? AND status = 'Paid'",
                'isi',
                [$vId > 0 ? $vId : null, $vName, $syncedErpId]
            );
        }
    } catch (\Throwable $e) {
        error_log('update_tracker add ERP sync skipped: ' . $e->getMessage());
    }

    $uName = strtoupper((string)($_SESSION['full_name'] ?? $_SESSION['username'] ?? 'User'));
    $log_desc = "{$uName} CREATED NEW ENTRY FOR " . strtoupper($account_name) . ": INV# {$inv_no}";

    $l1 = @$conn->prepare("INSERT INTO mgptracker_logs (mgptracker_id, description) VALUES (?, ?)");
    if ($l1) {
        $l1->bind_param('is', $new_id, $log_desc);
        $l1->execute();
        $l1->close();
    }

    $l2 = @$conn->prepare("INSERT INTO log_entries (date, description, log_type, username) VALUES (NOW(), ?, 'Main_tracker', ?)");
    if ($l2) {
        $l2->bind_param('ss', $log_desc, $uploaded_by);
        $l2->execute();
        $l2->close();
    }

    json_response(['status' => 'success', 'message' => 'Entry added successfully.']);
}

// ======================================================
// UPDATE ENTRY (Preserves live Tracking Number)
// ======================================================
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $id              = isset($_POST['id']) ? (int)$_POST['id'] : 0;
    $date            = safe_trim($_POST['date'] ?? '');
    $account_name    = safe_trim($_POST['account_name'] ?? '');
    $inv_no          = safe_trim($_POST['inv_no'] ?? '');
    $total_amount    = (float)str_replace([',', '$', ' '], '', (string)($_POST['total_amount'] ?? '0'));
    $payment_status  = safe_trim($_POST['payment_status'] ?? '');
    $delivery_status = safe_trim($_POST['delivery_status'] ?? '');
    $notes           = safe_trim($_POST['notes'] ?? '');

    if ($id <= 0 || $date === '' || $account_name === '' || $inv_no === '') {
        json_response(['status' => 'error', 'message' => 'Missing required fields.'], 400);
    }

    $stmt_old = $conn->prepare("SELECT * FROM mgp_maintracker WHERE mgptracker_id = ? LIMIT 1");
    if (!$stmt_old) {
        error_log('update_tracker old prepare failed: ' . $conn->error);
        json_response(['status' => 'error', 'message' => 'Failed to load existing record.'], 500);
    }
    $stmt_old->bind_param('i', $id);
    if (!$stmt_old->execute()) {
        error_log('update_tracker old execute failed: ' . $stmt_old->error);
        $stmt_old->close();
        json_response(['status' => 'error', 'message' => 'Failed to fetch existing record.'], 500);
    }

    $old = $stmt_old->get_result()->fetch_assoc();
    $stmt_old->close();

    if (!$old) {
        json_response(['status' => 'error', 'message' => 'Record not found.'], 404);
    }

    $canVerifyPaid = \Mdash\Access\RoleGuard::canVerifyInvoicePayment();
    $oldPayStatUpper = strtoupper(trim((string)($old['payment_status'] ?? '')));
    $newPayStatUpper = strtoupper(trim($payment_status));
    $oldIsPaid = \Mdash\Services\InvoiceSyncService::isTrackerPaidStatus($oldPayStatUpper);
    $newIsPaid = \Mdash\Services\InvoiceSyncService::isTrackerPaidStatus($newPayStatUpper);

    $linkedErpPaid = false;
    if (\Mdash\Database\Connection::tableExists($conn, 'erp_invoices')) {
        $linkedErpIdOld = (int)($old['erp_invoice_id'] ?? 0);
        if ($linkedErpIdOld > 0) {
            $eRow = \Mdash\Database\Connection::fetchOne($conn, 'SELECT status FROM erp_invoices WHERE erp_invoice_id = ? LIMIT 1', 'i', [$linkedErpIdOld]);
            $linkedErpPaid = ($eRow && strcasecmp((string)($eRow['status'] ?? ''), 'Paid') === 0);
        } elseif (trim((string)($old['inv_no'] ?? '')) !== '') {
            $normKey = \Mdash\Services\ErpService::normalizeInvoiceNoKey((string)$old['inv_no']);
            if ($normKey !== '') {
                $eRow = \Mdash\Database\Connection::fetchOne(
                    $conn,
                    "SELECT status FROM erp_invoices WHERE REPLACE(UPPER(TRIM(LEADING '#' FROM TRIM(invoice_no))), ' ', '') = ? LIMIT 1",
                    's',
                    [$normKey]
                );
                $linkedErpPaid = ($eRow && strcasecmp((string)($eRow['status'] ?? ''), 'Paid') === 0);
            }
        }
    }

    if (!$canVerifyPaid) {
        if ($newIsPaid && !$oldIsPaid) {
            json_response([
                'status'  => 'error',
                'success' => false,
                'message' => 'Only Accounting and Admin can mark or verify an invoice as Paid.'
            ], 403);
        }
        if ($oldIsPaid || $linkedErpPaid) {
            if ($newPayStatUpper !== $oldPayStatUpper) {
                json_response([
                    'status'  => 'error',
                    'success' => false,
                    'message' => 'Only Accounting and Admin can change a Paid invoice payment status.'
                ], 403);
            }
            if (round((float)($old['total_amount'] ?? 0), 2) !== round($total_amount, 2)
                || strtoupper(trim((string)($old['inv_no'] ?? ''))) !== strtoupper(trim($inv_no))) {
                json_response([
                    'status'  => 'error',
                    'success' => false,
                    'message' => 'Only Accounting and Admin can change the invoice number or total amount on a Paid invoice.'
                ], 403);
            }
        }
    }

    // Preserve existing tracking_number if field not sent in POST
    $tracking_number = array_key_exists('tracking_number', $_POST)
        ? safe_trim($_POST['tracking_number'])
        : safe_trim($old['tracking_number'] ?? '');

    $diffs = [];
    $user_name = strtoupper((string)($_SESSION['full_name'] ?? $_SESSION['username'] ?? 'User'));
    $actorUser = (string)($_SESSION['username'] ?? '');
    $pName     = strtoupper((string)($old['account_name'] ?? ''));
    $invoice   = strtoupper((string)($old['inv_no'] ?? ''));

    $fields = [
        'date'            => 'Date',
        'account_name'    => 'Pharmacy Name',
        'inv_no'          => 'Invoice No',
        'total_amount'    => 'Total Amount',
        'payment_status'  => 'Payment Status',
        'delivery_status' => 'Delivery Status',
        'tracking_number' => 'Tracking Number',
        'notes'           => 'Notes'
    ];

    $newValues = [
        'date'            => $date,
        'account_name'    => $account_name,
        'inv_no'          => $inv_no,
        'total_amount'    => (string)$total_amount,
        'payment_status'  => $payment_status,
        'delivery_status' => $delivery_status,
        'tracking_number' => $tracking_number,
        'notes'           => $notes
    ];

    foreach ($fields as $key => $label) {
        $old_val = trim((string)($old[$key] ?? ''));
        $new_val = trim((string)($newValues[$key] ?? ''));
        if ($old_val !== $new_val) {
            $old_display = ($old_val === '') ? 'N/A' : $old_val;
            $new_display = ($new_val === '') ? 'N/A' : $new_val;
            $diffs[] = "{$label} from {$old_display} to {$new_display}";
        }
    }

    $stmt = $conn->prepare("
        UPDATE mgp_maintracker
        SET
            date = ?,
            account_name = ?,
            inv_no = ?,
            total_amount = ?,
            payment_status = ?,
            delivery_status = ?,
            tracking_number = ?,
            notes = ?
        WHERE mgptracker_id = ?
          AND (is_deleted = 0 OR is_deleted IS NULL)
    ");
    if (!$stmt) {
        error_log('update_tracker update prepare failed: ' . $conn->error);
        json_response(['status' => 'error', 'message' => 'Failed to update record.'], 500);
    }

    $stmt->bind_param(
        'sssdssssi',
        $date,
        $account_name,
        $inv_no,
        $total_amount,
        $payment_status,
        $delivery_status,
        $tracking_number,
        $notes,
        $id
    );

    if (!$stmt->execute()) {
        error_log('update_tracker update execute failed: ' . $stmt->error);
        $stmt->close();
        json_response(['status' => 'error', 'message' => 'Update failed.'], 500);
    }

    $stmt->close();

    $erpSync = null;
    try {
        $syncedErpId = \Mdash\Services\InvoiceSyncService::syncTrackerRowToErp($conn, $id);
        if ($syncedErpId > 0) {
            $erpSync = ['changed' => true];
        }
        $oldPayStat = strtoupper(trim((string)($old['payment_status'] ?? '')));
        $newPayStat = strtoupper(trim($payment_status));
        if ($oldPayStat !== $newPayStat) {
            if (in_array($newPayStat, ['CANCELLED', 'CANCELED'], true)) {
                $erpSync = \Mdash\Services\ErpService::syncInvoiceStatusFromTracker(
                    $conn,
                    $inv_no,
                    $payment_status,
                    (int)($old['customerID'] ?? 0),
                    $syncedErpId > 0 ? $syncedErpId : (int)($old['erp_invoice_id'] ?? 0),
                    $id
                );
            } elseif ($syncedErpId > 0) {
                $erpRowCheck = \Mdash\Database\Connection::fetchOne(
                    $conn,
                    'SELECT source_so_id, credit_applied FROM erp_invoices WHERE erp_invoice_id = ? LIMIT 1',
                    'i',
                    [$syncedErpId]
                );
                if ($erpRowCheck && (!empty($erpRowCheck['source_so_id']) || (float)($erpRowCheck['credit_applied'] ?? 0) > 0.004)) {
                    $erpSync = \Mdash\Services\ErpService::syncInvoiceStatusFromTracker(
                        $conn,
                        $inv_no,
                        $payment_status,
                        (int)($old['customerID'] ?? 0),
                        $syncedErpId,
                        $id
                    );
                }
            }
            if ($canVerifyPaid && $newIsPaid && $syncedErpId > 0 && \Mdash\Database\Connection::columnExists($conn, 'erp_invoices', 'payment_verified_by')) {
                $vId = (int)($_SESSION['user_id'] ?? 0);
                $vName = trim((string)($_SESSION['full_name'] ?? $_SESSION['username'] ?? 'User')) ?: 'User';
                \Mdash\Database\Connection::execute(
                    $conn,
                    "UPDATE erp_invoices SET paid_at = COALESCE(paid_at, NOW()), payment_verified_by = COALESCE(payment_verified_by, ?), payment_verified_by_name = COALESCE(payment_verified_by_name, ?), payment_verified_at = COALESCE(payment_verified_at, NOW()) WHERE erp_invoice_id = ? AND status = 'Paid'",
                    'isi',
                    [$vId > 0 ? $vId : null, $vName, $syncedErpId]
                );
            }
        }
    } catch (\Throwable $e) {
        error_log('update_tracker ERP sync skipped: ' . $e->getMessage());
    }

    if (!empty($diffs)) {
        $log_desc = "{$user_name} UPDATED invoice {$invoice} for {$pName} - " . implode(', ', $diffs);

        $log_stmt = @$conn->prepare("INSERT INTO mgptracker_logs (mgptracker_id, description) VALUES (?, ?)");
        if ($log_stmt) {
            $log_stmt->bind_param('is', $id, $log_desc);
            $log_stmt->execute();
            $log_stmt->close();
        }

        $global_stmt = @$conn->prepare("INSERT INTO log_entries (date, description, log_type, username) VALUES (NOW(), ?, 'Main_tracker', ?)");
        if ($global_stmt) {
            $global_stmt->bind_param('ss', $log_desc, $actorUser);
            $global_stmt->execute();
            $global_stmt->close();
        }
    }

    json_response([
        'status'     => 'success',
        'message'    => 'Record updated successfully.',
        'erp_synced' => !empty($erpSync['changed']),
    ]);
}

json_response(['status' => 'error', 'message' => 'Invalid request.'], 400);
