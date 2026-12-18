<?php
require_once (is_file(dirname(__DIR__) . '/backend/bootstrap/app.php') ? dirname(__DIR__) . '/backend/bootstrap/app.php' : dirname(__DIR__, 2) . '/backend/bootstrap/app.php');
ini_set('display_errors', 0);
error_reporting(0);

require_once MDASH_BACKEND_ROOT . '/access/auth_check.php';
require_once MDASH_BACKEND_ROOT . '/access/RoleGuard.php';
require_once MDASH_BACKEND_ROOT . '/access/CsrfGuard.php';

require_role(\Mdash\Access\RoleGuard::INVOICE_MANAGERS);
header('Content-Type: application/json');

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    echo json_encode(['success' => false, 'message' => 'Invalid request method.']);
    exit;
}

verify_csrf_token();
include(MDASH_BACKEND_ROOT . '/database/connect.php');

$creditmemo_id  = isset($_POST['creditmemo_id']) ? (int)$_POST['creditmemo_id'] : 0;
$date           = trim((string)($_POST['date'] ?? ''));
$credit_no      = trim((string)($_POST['credit_no'] ?? ''));
$balance_credit = isset($_POST['balance_credit']) ? (float)$_POST['balance_credit'] : 0.0;
$pharmacy_name  = trim((string)($_POST['pharmacy_name'] ?? ''));

if ($creditmemo_id <= 0) {
    http_response_code(400);
    echo json_encode(['success' => false, 'message' => 'Invalid Credit Memo ID.']);
    exit;
}
if ($date === '' || !preg_match('/^\d{4}-\d{2}-\d{2}$/', $date) || $credit_no === '') {
    http_response_code(400);
    echo json_encode(['success' => false, 'message' => 'Valid Date and Credit No. are required.']);
    exit;
}

try {
    $oldStmt = $conn->prepare("SELECT customer_id, pharmacy_name, credit_no, balance_credit, date FROM credit_memo WHERE creditmemo_id = ? LIMIT 1");
    $oldStmt->bind_param('i', $creditmemo_id);
    $oldStmt->execute();
    $oldRow = $oldStmt->get_result()->fetch_assoc();
    $oldStmt->close();

    if (!$oldRow) {
        http_response_code(404);
        echo json_encode(['success' => false, 'message' => 'Credit Memo record not found.']);
        $conn->close();
        exit;
    }

    $finalPharmacy = $pharmacy_name !== '' ? mb_substr($pharmacy_name, 0, 255) : (string)$oldRow['pharmacy_name'];
    $finalCustomerId = (int)$oldRow['customer_id'];

    if ($pharmacy_name !== '' && strcasecmp($finalPharmacy, (string)$oldRow['pharmacy_name']) !== 0) {
        $custStmt = $conn->prepare("SELECT customer_id FROM customer WHERE LOWER(TRIM(customer_name)) = LOWER(TRIM(?)) LIMIT 1");
        if ($custStmt) {
            $custStmt->bind_param('s', $finalPharmacy);
            $custStmt->execute();
            $custRow = $custStmt->get_result()->fetch_assoc();
            $custStmt->close();
            if ($custRow) {
                $finalCustomerId = (int)$custRow['customer_id'];
            }
        }
    }

    $stmt = $conn->prepare("UPDATE credit_memo SET customer_id = ?, pharmacy_name = ?, date = ?, credit_no = ?, balance_credit = ? WHERE creditmemo_id = ?");
    $stmt->bind_param('isssdi', $finalCustomerId, $finalPharmacy, $date, $credit_no, $balance_credit, $creditmemo_id);

    if ($stmt->execute()) {
        if (\Mdash\Database\Connection::columnExists($conn, 'credit_memo', 'remaining_credit')) {
            \Mdash\Services\CreditMemoService::refreshCreditMemoTotals($conn, $creditmemo_id);
        }
        $actor = (string)($_SESSION['full_name'] ?? $_SESSION['username'] ?? 'User');
        \Mdash\Services\AuditLogService::writeActivity(
            $conn,
            "{$actor} updated Credit Memo #{$credit_no} (ID {$creditmemo_id}, {$finalPharmacy}, Amount: $" . number_format($balance_credit, 2) . ").",
            'Credit Memo'
        );
        echo json_encode(['success' => true, 'message' => 'Credit Memo details updated successfully!']);
    } else {
        error_log('update_credit_memo_row execute error: ' . $stmt->error);
        http_response_code(500);
        echo json_encode(['success' => false, 'message' => 'Database update failed.']);
    }
    $stmt->close();
} catch (Exception $e) {
    error_log('Error updating credit memo: ' . $e->getMessage());
    http_response_code(500);
    echo json_encode(['success' => false, 'message' => 'A server error occurred.']);
}

$conn->close();
