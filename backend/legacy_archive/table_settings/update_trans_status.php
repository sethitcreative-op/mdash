<?php
require_once (is_file(dirname(__DIR__) . '/backend/bootstrap/app.php') ? dirname(__DIR__) . '/backend/bootstrap/app.php' : dirname(__DIR__, 2) . '/backend/bootstrap/app.php');
ini_set('display_errors', 0);
error_reporting(0);

require_once MDASH_BACKEND_ROOT . '/access/auth_check.php';
require_once MDASH_BACKEND_ROOT . '/access/RoleGuard.php';
require_once MDASH_BACKEND_ROOT . '/access/CsrfGuard.php';

require_role(\Mdash\Access\RoleGuard::INVOICE_PAYMENT_VERIFIERS);
header('Content-Type: application/json');

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    echo json_encode(['status' => 'error', 'success' => false, 'message' => 'Invalid request method']);
    exit;
}

verify_csrf_token();
include(MDASH_BACKEND_ROOT . '/database/connect.php');
require_once MDASH_BACKEND_ROOT . '/access/TextNormalizer.php';

$transId = isset($_POST['trans_id']) ? (int)$_POST['trans_id'] : 0;
$newStatus = normalize_upper($_POST['new_status'] ?? '');

if ($transId <= 0 || $newStatus === '' || strlen($newStatus) > 50) {
    http_response_code(400);
    echo json_encode(['status' => 'error', 'success' => false, 'message' => 'Invalid input']);
    mysqli_close($conn);
    exit;
}

$stmt = $conn->prepare("UPDATE `transaction` SET trans_status = ? WHERE trans_id = ?");
if ($stmt) {
    $stmt->bind_param('si', $newStatus, $transId);
    if ($stmt->execute()) {
        echo json_encode(['status' => 'success', 'success' => true]);
    } else {
        error_log('update_trans_status execute error: ' . $stmt->error);
        http_response_code(500);
        echo json_encode(['status' => 'error', 'success' => false, 'message' => 'Failed to update the database']);
    }
    $stmt->close();
} else {
    error_log('update_trans_status prepare error: ' . $conn->error);
    http_response_code(500);
    echo json_encode(['status' => 'error', 'success' => false, 'message' => 'Failed to prepare database update']);
}

mysqli_close($conn);
