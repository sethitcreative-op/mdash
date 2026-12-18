<?php
require_once (is_file(dirname(__DIR__) . '/backend/bootstrap/app.php') ? dirname(__DIR__) . '/backend/bootstrap/app.php' : dirname(__DIR__, 2) . '/backend/bootstrap/app.php');
ini_set('display_errors', 0);
ini_set('log_errors', 1);
error_reporting(0);

require_once MDASH_BACKEND_ROOT . '/access/auth_check.php';
require_once MDASH_BACKEND_ROOT . '/access/RoleGuard.php';
require_once MDASH_BACKEND_ROOT . '/access/CsrfGuard.php';

require_role(\Mdash\Access\RoleGuard::INVOICE_PAYMENT_VERIFIERS);
header('Content-Type: application/json');

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    echo json_encode(['status' => 'error', 'success' => false, 'message' => 'Invalid request method.']);
    exit;
}

verify_csrf_token();

include(MDASH_BACKEND_ROOT . '/database/connect.php');
require_once MDASH_BACKEND_ROOT . '/access/TextNormalizer.php';

if (!$conn) {
    error_log('add_transaction DB connection failed: ' . mysqli_connect_error());
    http_response_code(500);
    echo json_encode(['status' => 'error', 'success' => false, 'message' => 'Database connection failed.']);
    exit;
}

try {
    $result = \Mdash\Services\PaymentService::recordManualTransaction($conn, $_POST);
    echo json_encode($result);
} catch (\InvalidArgumentException $e) {
    echo json_encode(['status' => 'error', 'success' => false, 'message' => $e->getMessage()]);
} catch (\Throwable $e) {
    error_log('add_transaction error: ' . $e->getMessage());
    http_response_code(500);
    echo json_encode(['status' => 'error', 'success' => false, 'message' => 'Failed to save transaction. Please try again.']);
} finally {
    if (isset($conn) && $conn instanceof mysqli) {
        $conn->close();
    }
}
