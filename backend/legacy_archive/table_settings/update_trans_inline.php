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

$trans_id = isset($_POST['trans_id']) ? (int)$_POST['trans_id'] : 0;
$field    = (string)($_POST['field'] ?? '');
$value    = normalize_upper($_POST['value'] ?? '');

$allowed_fields = ['card_used', 'customer_name'];
if ($trans_id <= 0 || !in_array($field, $allowed_fields, true)) {
    http_response_code(400);
    echo json_encode(['status' => 'error', 'success' => false, 'message' => 'Invalid field or ID']);
    exit;
}

$stmt = $conn->prepare("UPDATE `transaction` SET `{$field}` = ? WHERE trans_id = ?");
if (!$stmt) {
    error_log('update_trans_inline prepare error: ' . $conn->error);
    http_response_code(500);
    echo json_encode(['status' => 'error', 'success' => false, 'message' => 'Server error updating transaction']);
    exit;
}

$stmt->bind_param('si', $value, $trans_id);
if ($stmt->execute()) {
    $user = strtoupper((string)($_SESSION['full_name'] ?? $_SESSION['username'] ?? 'System'));
    $actorUser = (string)($_SESSION['username'] ?? '');
    $log  = "{$user} updated trans_id {$trans_id}: {$field} changed to \"{$value}\"";
    $log_stmt = @$conn->prepare("INSERT INTO log_entries (date, description, username) VALUES (NOW(), ?, ?)");
    if ($log_stmt) {
        $log_stmt->bind_param('ss', $log, $actorUser);
        $log_stmt->execute();
        $log_stmt->close();
    }
    echo json_encode(['status' => 'success', 'success' => true, 'value' => $value]);
} else {
    error_log('update_trans_inline execute error: ' . $stmt->error);
    http_response_code(500);
    echo json_encode(['status' => 'error', 'success' => false, 'message' => 'Failed to update transaction']);
}

$stmt->close();
$conn->close();
