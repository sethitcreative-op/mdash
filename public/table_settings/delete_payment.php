<?php
require_once (is_file(dirname(__DIR__) . '/backend/bootstrap/app.php') ? dirname(__DIR__) . '/backend/bootstrap/app.php' : dirname(__DIR__, 2) . '/backend/bootstrap/app.php');
ini_set('display_errors', 0);
error_reporting(0);

require_once MDASH_BACKEND_ROOT . '/access/auth_check.php';
require_once MDASH_BACKEND_ROOT . '/access/RoleGuard.php';
require_once MDASH_BACKEND_ROOT . '/access/CsrfGuard.php';

require_role(['ACCOUNTING', 'ADMIN']);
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
\Mdash\Services\PaymentService::requirePaymentGateUnlocked($conn);

$pay_id = $_POST['pay_id'] ?? null;

if (!$pay_id || !ctype_digit((string)$pay_id)) {
    http_response_code(400);

    echo json_encode([
        'success' => false,
        'message' => 'Invalid payment ID.'
    ]);
    exit;
}

$pay_id = (int)$pay_id;

try {
    $conn->begin_transaction();

    $checkStmt = $conn->prepare("
        SELECT 
            pay_id,
            customer_id,
            customer_cc_last4,
            customer_mop,
            payment_terms,
            customer_status
        FROM payment 
        WHERE pay_id = ?
        LIMIT 1
    ");

    if (!$checkStmt) {
        throw new Exception("Payment lookup prepare failed: " . $conn->error);
    }

    $checkStmt->bind_param("i", $pay_id);
    $checkStmt->execute();

    $paymentData = $checkStmt->get_result()->fetch_assoc();
    $checkStmt->close();

    if (!$paymentData) {
        $conn->rollback();

        http_response_code(404);

        echo json_encode([
            'success' => false,
            'message' => 'Payment method not found.'
        ]);
        exit;
    }

    $deleteStmt = $conn->prepare("
        DELETE FROM payment 
        WHERE pay_id = ?
    ");

    if (!$deleteStmt) {
        throw new Exception("Payment delete prepare failed: " . $conn->error);
    }

    $deleteStmt->bind_param("i", $pay_id);
    $deleteStmt->execute();

    if ($deleteStmt->affected_rows <= 0) {
        $deleteStmt->close();
        $conn->rollback();

        http_response_code(404);

        echo json_encode([
            'success' => false,
            'message' => 'Payment method not found or already deleted.'
        ]);
        exit;
    }

    $deleteStmt->close();

    $actor = $_SESSION['full_name'] ?? $_SESSION['username'] ?? 'Unknown User';

    $logDescription = sprintf(
        "%s deleted payment method ID %d. Mode: %s, Terms: %s, Status: %s.",
        $actor,
        $pay_id,
        $paymentData['customer_mop'] ?? 'N/A',
        $paymentData['payment_terms'] ?? 'N/A',
        $paymentData['customer_status'] ?? 'N/A'
    );

    $logStmt = $conn->prepare("
        INSERT INTO log_entries 
            (date, description) 
        VALUES 
            (NOW(), ?)
    ");

    if ($logStmt) {
        $logStmt->bind_param("s", $logDescription);
        $logStmt->execute();
        $logStmt->close();
    } else {
        error_log("delete_payment log prepare failed: " . $conn->error);
    }

    \Mdash\Services\PaymentService::logChargeActivity($conn, [
        'pay_id'      => $pay_id,
        'customer_id' => (int)($paymentData['customer_id'] ?? 0),
        'card_last4'  => (string)($paymentData['customer_cc_last4'] ?? ''),
        'action_type' => 'METHOD_DELETED',
        'status'      => 'DELETED',
        'details'     => $logDescription,
    ]);

    $conn->commit();

    echo json_encode([
        'success' => true,
        'message' => 'Payment method deleted successfully.'
    ]);
    exit;
} catch (Exception $e) {
    if (isset($conn)) {
        $conn->rollback();
    }

    error_log("Error deleting payment: " . $e->getMessage());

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