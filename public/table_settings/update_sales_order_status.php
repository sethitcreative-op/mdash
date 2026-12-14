<?php
require_once (is_file(dirname(__DIR__) . '/backend/bootstrap/app.php') ? dirname(__DIR__) . '/backend/bootstrap/app.php' : dirname(__DIR__, 2) . '/backend/bootstrap/app.php');
ini_set('display_errors', 0);
error_reporting(0);

require_once MDASH_BACKEND_ROOT . '/access/auth_check.php';
require_once MDASH_BACKEND_ROOT . '/access/RoleGuard.php';
require_once MDASH_BACKEND_ROOT . '/access/CsrfGuard.php';

require_role(\Mdash\Access\RoleGuard::ALL_ROLES);
header('Content-Type: application/json');

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    echo json_encode(['success' => false, 'message' => 'Invalid request method.']);
    exit;
}

verify_csrf_token();
include(MDASH_BACKEND_ROOT . '/database/connect.php');
require_once MDASH_BACKEND_ROOT . '/access/TextNormalizer.php';

$orderNo   = trim((string)($_POST['order_no'] ?? ''));
$newStatus = normalize_upper($_POST['status'] ?? '');

if ($orderNo === '' || $newStatus === '' || strlen($newStatus) > 100) {
    http_response_code(400);
    echo json_encode(['success' => false, 'message' => 'Missing or invalid order number or status.']);
    exit;
}

if (\Mdash\Services\InvoiceSyncService::isTrackerPaidStatus($newStatus) && !\Mdash\Access\RoleGuard::canVerifyInvoicePayment()) {
    http_response_code(403);
    echo json_encode(['success' => false, 'message' => 'Only Accounting and Admin can mark a payment status as Paid.']);
    exit;
}

try {
    $orderIdInt = ctype_digit($orderNo) ? (int)$orderNo : 0;
    if (!\Mdash\Access\RoleGuard::canVerifyInvoicePayment()) {
        $existingSo = \Mdash\Database\Connection::fetchOne(
            $conn,
            "SELECT payment_status FROM sales_order WHERE (order_no = ? OR sales_order = ?) AND is_deleted = 0 LIMIT 1",
            'si',
            [$orderNo, $orderIdInt]
        );
        if ($existingSo && \Mdash\Services\InvoiceSyncService::isTrackerPaidStatus((string)($existingSo['payment_status'] ?? ''))) {
            http_response_code(403);
            echo json_encode(['success' => false, 'message' => 'Only Accounting and Admin can modify a Paid status.']);
            exit;
        }
    }

    $stmt = $conn->prepare("UPDATE sales_order SET payment_status = ? WHERE (order_no = ? OR sales_order = ?) AND is_deleted = 0");
    $stmt->bind_param('ssi', $newStatus, $orderNo, $orderIdInt);

    if ($stmt->execute() && $stmt->affected_rows >= 0) {
        $actor = (string)($_SESSION['full_name'] ?? $_SESSION['username'] ?? 'User');
        $actorUser = (string)($_SESSION['username'] ?? '');
        $logDesc = "{$actor} updated Sales Order {$orderNo} payment status to {$newStatus}.";
        $logStmt = @$conn->prepare("INSERT INTO log_entries (date, description, username) VALUES (NOW(), ?, ?)");
        if ($logStmt) {
            $logStmt->bind_param('ss', $logDesc, $actorUser);
            $logStmt->execute();
            $logStmt->close();
        }
        echo json_encode(['success' => true, 'message' => 'Sales order status updated.']);
    } else {
        error_log('update_sales_order_status execute error: ' . $stmt->error);
        http_response_code(500);
        echo json_encode(['success' => false, 'message' => 'Failed to update sales order status.']);
    }
    $stmt->close();
} catch (Exception $e) {
    error_log('update_sales_order_status error: ' . $e->getMessage());
    http_response_code(500);
    echo json_encode(['success' => false, 'message' => 'Server error updating sales order status.']);
}

$conn->close();
