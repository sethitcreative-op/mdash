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

$payId = filter_input(INPUT_POST, 'pay_id', FILTER_VALIDATE_INT);

if (!$payId || $payId <= 0) {
    http_response_code(400);

    echo json_encode([
        'success' => false,
        'message' => 'Invalid payment ID.'
    ]);
    exit;
}

try {
    $stmt = $conn->prepare("
        SELECT 
            pay_id,
            bank_name,
            routing_number,
            customer_mop,
            payment_terms,
            customer_cc_last4,
            card_name,
            DATE_FORMAT(customer_exp, '%Y-%m') AS expiration,
            customer_status,
            cc_billing_address,
            name_on_bank,
            bank_billing_address,
            payment_date
        FROM payment
        WHERE pay_id = ?
        LIMIT 1
    ");

    if (!$stmt) {
        throw new Exception("Prepare failed: " . $conn->error);
    }

    $stmt->bind_param("i", $payId);

    if (!$stmt->execute()) {
        throw new Exception("Execute failed: " . $stmt->error);
    }

    $result = $stmt->get_result();

    if (!$row = $result->fetch_assoc()) {
        echo json_encode([
            'success' => false,
            'message' => 'Payment not found.'
        ]);
        exit;
    }

    $stmt->close();

    $last4 = $row['customer_cc_last4'] ?? '';
    $ccMasked = $last4 !== '' ? '************' . $last4 : '';

    echo json_encode([
        'success' => true,
        'data' => [
            'pay_id' => (int)$row['pay_id'],
            'bank_name' => $row['bank_name'] ?? '',
            'routing_number' => $row['routing_number'] ?? '',
            'modeofpayment' => $row['customer_mop'] ?? '',
            'payment_terms' => $row['payment_terms'] ?? '',
            'card_name' => $row['card_name'] ?? '',
            'expiration' => $row['expiration'] ?? '',
            'status' => $row['customer_status'] ?? '',
            'security_code' => '',
            'ccnum_masked' => $ccMasked,
            'cc_billing_address' => $row['cc_billing_address'] ?? '',
            'name_on_bank' => $row['name_on_bank'] ?? '',
            'bank_billing_address' => $row['bank_billing_address'] ?? '',
            'payment_date' => $row['payment_date'] ?? ''
        ]
    ]);
    exit;

} catch (Exception $e) {
    error_log("fetch_payment_details error: " . $e->getMessage());

    http_response_code(500);

    echo json_encode([
        'success' => false,
        'message' => 'Could not fetch payment details.'
    ]);
    exit;

} finally {
    if (isset($conn)) {
        $conn->close();
    }
}
?>