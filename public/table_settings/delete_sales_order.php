<?php
require_once (is_file(dirname(__DIR__) . '/backend/bootstrap/app.php') ? dirname(__DIR__) . '/backend/bootstrap/app.php' : dirname(__DIR__, 2) . '/backend/bootstrap/app.php');
ini_set('display_errors', 0);
ini_set('display_startup_errors', 0);
error_reporting(0);

require_once MDASH_BACKEND_ROOT . '/access/auth_check.php';
require_once MDASH_BACKEND_ROOT . '/access/RoleGuard.php';
require_once MDASH_BACKEND_ROOT . '/access/CsrfGuard.php';

require_role(['ADMIN', 'ACCOUNTING', 'EMPLOYEE']);
header('Content-Type: application/json');

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    echo json_encode(['success' => false, 'message' => 'Invalid request method']);
    exit;
}

verify_csrf_token();
include(MDASH_BACKEND_ROOT . '/database/connect.php');

$orderId = isset($_POST['order_id']) ? (int)$_POST['order_id'] : 0;

if ($orderId <= 0) {
    http_response_code(400);
    echo json_encode(['success' => false, 'message' => 'Invalid order ID.']);
    exit;
}

try {
    $conn->begin_transaction();

    $updateStmt = $conn->prepare("UPDATE sales_order SET is_deleted = 1 WHERE sales_order = ?");
    $updateStmt->bind_param('i', $orderId);

    if (!$updateStmt->execute()) {
        throw new Exception($updateStmt->error);
    }

    $updateStmt->close();
    $conn->commit();

    error_log("Sales order soft-deleted - ID: {$orderId}, By: " . ($_SESSION['username'] ?? 'Unknown'));

    echo json_encode([
        'success' => true,
        'message' => 'Sales order has been deleted.'
    ]);
} catch (Exception $e) {
    $conn->rollback();
    error_log('Error soft-deleting sales order: ' . $e->getMessage());
    http_response_code(500);
    echo json_encode([
        'success' => false,
        'message' => 'An error occurred while deleting the sales order.'
    ]);
}

$conn->close();
