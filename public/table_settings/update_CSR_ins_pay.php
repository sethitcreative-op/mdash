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
    echo json_encode(['status' => 'error', 'success' => false, 'message' => 'Invalid request method.']);
    exit;
}

verify_csrf_token();
include(MDASH_BACKEND_ROOT . '/database/connect.php');

$payId = isset($_POST['CSRIns_id']) ? (int)$_POST['CSRIns_id'] : 0;
$updatedSpecialIns = trim((string)($_POST['special_ins'] ?? ''));

if ($payId <= 0) {
    http_response_code(400);
    echo json_encode(['status' => 'error', 'success' => false, 'message' => 'Invalid payment ID.']);
    mysqli_close($conn);
    exit;
}

$stmt = $conn->prepare("UPDATE customer c INNER JOIN payment p ON c.customer_id = p.customer_id SET c.csr_comment = ? WHERE p.pay_id = ?");
if ($stmt) {
    $stmt->bind_param('si', $updatedSpecialIns, $payId);
    if ($stmt->execute()) {
        echo json_encode(['status' => 'success', 'success' => true, 'message' => 'Special instructions updated successfully.']);
    } else {
        error_log('update_CSR_ins_pay execute error: ' . $stmt->error);
        http_response_code(500);
        echo json_encode(['status' => 'error', 'success' => false, 'message' => 'Failed to update special instructions.']);
    }
    $stmt->close();
} else {
    error_log('update_CSR_ins_pay prepare error: ' . $conn->error);
    http_response_code(500);
    echo json_encode(['status' => 'error', 'success' => false, 'message' => 'Failed to prepare update.']);
}

mysqli_close($conn);
