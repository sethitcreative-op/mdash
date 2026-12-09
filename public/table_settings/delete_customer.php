<?php
require_once (is_file(dirname(__DIR__) . '/backend/bootstrap/app.php') ? dirname(__DIR__) . '/backend/bootstrap/app.php' : dirname(__DIR__, 2) . '/backend/bootstrap/app.php');
ini_set('display_errors', 0);
error_reporting(0);

require_once MDASH_BACKEND_ROOT . '/access/auth_check.php';
require_once MDASH_BACKEND_ROOT . '/access/RoleGuard.php';
require_once MDASH_BACKEND_ROOT . '/access/CsrfGuard.php';

require_role(['ADMIN', 'ACCOUNTING', 'EMPLOYEE']);

header('Content-Type: application/json');

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);

    echo json_encode([
        'success' => false,
        'message' => 'Invalid request method.'
    ]);
    exit;
}

verify_csrf_token();

include(MDASH_BACKEND_ROOT . '/database/connect.php');
require_once MDASH_BACKEND_ROOT . '/access/TextNormalizer.php';

$customer_id = $_POST['customer_id'] ?? null;

if (!$customer_id || !ctype_digit((string)$customer_id)) {
    http_response_code(400);

    echo json_encode([
        'success' => false,
        'message' => 'Invalid customer ID.'
    ]);
    exit;
}

$customer_id = (int)$customer_id;

$delete_reason = normalize_note($_POST['delete_reason'] ?? $_POST['reason'] ?? '');

if ($delete_reason === '') {
    http_response_code(400);

    echo json_encode([
        'success' => false,
        'message' => 'Please provide a reason for deleting this customer.'
    ]);
    exit;
}

$reason_length = function_exists('mb_strlen')
    ? mb_strlen($delete_reason, 'UTF-8')
    : strlen($delete_reason);

if ($reason_length > 500) {
    http_response_code(400);

    echo json_encode([
        'success' => false,
        'message' => 'Delete reason must be 500 characters or fewer.'
    ]);
    exit;
}

try {
    $conn->begin_transaction();

    $checkStmt = $conn->prepare("
        SELECT 
            customer_id,
            customer_name,
            customer_no,
            direct_number,
            customer_phone,
            customer_email,
            customer_fax,
            shipping_address,
            billing_address,
            acct_payable,
            customer_contact,
            pharmacy_status
        FROM customer 
        WHERE customer_id = ? 
          AND (is_deleted = 0 OR is_deleted IS NULL)
        LIMIT 1
    ");

    if (!$checkStmt) {
        throw new Exception("Customer lookup prepare failed: " . $conn->error);
    }

    $checkStmt->bind_param("i", $customer_id);
    $checkStmt->execute();

    $result = $checkStmt->get_result();
    $customer = $result->fetch_assoc();

    $checkStmt->close();

    if (!$customer) {
        $conn->rollback();

        http_response_code(404);

        echo json_encode([
            'success' => false,
            'message' => 'Customer not found or already deleted.'
        ]);
        exit;
    }

    $paymentCheckStmt = $conn->prepare("
        SELECT COUNT(*) AS count 
        FROM payment 
        WHERE customer_id = ?
    ");

    if (!$paymentCheckStmt) {
        throw new Exception("Payment count prepare failed: " . $conn->error);
    }

    $paymentCheckStmt->bind_param("i", $customer_id);
    $paymentCheckStmt->execute();

    $paymentCountRow = $paymentCheckStmt->get_result()->fetch_assoc();
    $paymentCount = (int)($paymentCountRow['count'] ?? 0);

    $paymentCheckStmt->close();

    $full_name = $_SESSION['full_name'] ?? $_SESSION['username'] ?? 'Unknown User';
    $username = $_SESSION['username'] ?? null;

    // Detect optional audit columns on `customer` so soft-delete still succeeds
    // even before the SQL migration is executed.
    $customerAuditCols = [];
    if ($colRes = $conn->query("SHOW COLUMNS FROM customer WHERE Field IN ('delete_reason', 'deleted_by', 'deleted_at')")) {
        while ($colRow = $colRes->fetch_assoc()) {
            $customerAuditCols[$colRow['Field']] = true;
        }
        $colRes->close();
    }

    $setClauses = ['is_deleted = 1'];
    $bindTypes = '';
    $bindParams = [];

    if (!empty($customerAuditCols['delete_reason'])) {
        $setClauses[] = 'delete_reason = ?';
        $bindTypes .= 's';
        $bindParams[] = $delete_reason;
    }

    if (!empty($customerAuditCols['deleted_by'])) {
        $deletedByVal = function_exists('mb_substr')
            ? mb_substr((string)$full_name, 0, 150, 'UTF-8')
            : substr((string)$full_name, 0, 150);
        $setClauses[] = 'deleted_by = ?';
        $bindTypes .= 's';
        $bindParams[] = $deletedByVal;
    }

    if (!empty($customerAuditCols['deleted_at'])) {
        $setClauses[] = 'deleted_at = NOW()';
    }

    $bindTypes .= 'i';
    $bindParams[] = $customer_id;

    $softDeleteStmt = $conn->prepare("
        UPDATE customer
        SET " . implode(', ', $setClauses) . "
        WHERE customer_id = ?
          AND (is_deleted = 0 OR is_deleted IS NULL)
    ");

    if (!$softDeleteStmt) {
        throw new Exception("Customer soft delete prepare failed: " . $conn->error);
    }

    $softDeleteStmt->bind_param($bindTypes, ...$bindParams);
    $softDeleteStmt->execute();

    if ($softDeleteStmt->affected_rows <= 0) {
        $softDeleteStmt->close();
        $conn->rollback();

        http_response_code(404);

        echo json_encode([
            'success' => false,
            'message' => 'Customer not found or already deleted.'
        ]);
        exit;
    }

    $softDeleteStmt->close();

    $customer_details = sprintf(
        "Name: %s, Customer No: %s, Direct Number: %s, Phone: %s, Email: %s, Fax: %s, Shipping Address: %s, Billing Address: %s, Account Payable: %s, Contact: %s, Status: %s",
        $customer['customer_name'] ?? 'N/A',
        $customer['customer_no'] ?? 'N/A',
        $customer['direct_number'] ?? 'N/A',
        $customer['customer_phone'] ?? 'N/A',
        $customer['customer_email'] ?? 'N/A',
        $customer['customer_fax'] ?? 'N/A',
        $customer['shipping_address'] ?? 'N/A',
        $customer['billing_address'] ?? 'N/A',
        $customer['acct_payable'] ?? 'N/A',
        $customer['customer_contact'] ?? 'N/A',
        $customer['pharmacy_status'] ?? 'N/A'
    );

    $log_description = sprintf(
        "%s soft-deleted customer %s (%s, ID %d). Reason: %s. Details: %s. Payment records count: %d.",
        $full_name,
        $customer['customer_name'] ?? 'N/A',
        $customer['customer_no'] ?? 'N/A',
        $customer_id,
        $delete_reason,
        $customer_details,
        $paymentCount
    );

    // Respect current column max length if log_entries.description is still VARCHAR(N)
    if ($descColRes = $conn->query("SHOW COLUMNS FROM log_entries LIKE 'description'")) {
        $descCol = $descColRes->fetch_assoc();
        $descColRes->close();
        if ($descCol && isset($descCol['Type']) && preg_match('/^varchar\((\d+)\)/i', (string)$descCol['Type'], $m)) {
            $maxLen = (int)$m[1];
            $curLen = function_exists('mb_strlen')
                ? mb_strlen($log_description, 'UTF-8')
                : strlen($log_description);
            if ($maxLen > 3 && $curLen > $maxLen) {
                $log_description = (function_exists('mb_substr')
                    ? mb_substr($log_description, 0, $maxLen - 3, 'UTF-8')
                    : substr($log_description, 0, $maxLen - 3)) . '...';
            }
        }
    }

    try {
        $log_stmt = $conn->prepare("
            INSERT INTO log_entries
                (date, description, log_type, username)
            VALUES
                (NOW(), ?, 'DELETE_CUSTOMER', ?)
        ");

        if ($log_stmt) {
            $log_stmt->bind_param("ss", $log_description, $username);
            $log_stmt->execute();
            $log_stmt->close();
        } else {
            error_log("delete_customer log prepare failed: " . $conn->error);
        }
    } catch (\Throwable $logErr) {
        error_log("delete_customer log insert failed: " . $logErr->getMessage());
    }

    $conn->commit();

    echo json_encode([
        'success' => true,
        'message' => 'Customer deleted successfully.',
        'delete_reason' => $delete_reason,
        'payment_records_count' => $paymentCount
    ]);
    exit;
} catch (\Throwable $e) {
    if (isset($conn)) {
        $conn->rollback();
    }

    error_log("Error deleting customer: " . $e->getMessage());

    http_response_code(500);

    echo json_encode([
        'success' => false,
        'message' => 'Server error occurred.'
    ]);
    exit;
} finally {
    if (isset($conn)) {
        $conn->close();
    }
}
?>