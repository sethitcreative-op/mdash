<?php
require_once (is_file(dirname(__DIR__) . '/backend/bootstrap/app.php') ? dirname(__DIR__) . '/backend/bootstrap/app.php' : dirname(__DIR__, 2) . '/backend/bootstrap/app.php');
ini_set('display_errors', 0);
ini_set('display_startup_errors', 0);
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

$orderId = intval($_POST['sales_order'] ?? 0);

if ($orderId === 0) {
    echo json_encode(['success' => false, 'message' => 'Invalid sales order ID for update.']);
    exit;
}

// Sanitize and validate inputs (add more as needed for other fields)
$salesDate = $_POST['sales_date'] ?? null;
$customerID = intval($_POST['customerID'] ?? 0); // Assuming you'll have a way to select customer
$orderNo = $_POST['order_no'] ?? null;
$totalAmount = floatval($_POST['total_amount'] ?? 0);
$paymentStatus = $_POST['payment_status'] ?? null;
$deliveryStatus = $_POST['delivery_status'] ?? null;
$notes = $_POST['notes'] ?? null;
$assignedTo = $_POST['assigned_to'] ?? null;
$trackingNumber = $_POST['tracking_number'] ?? null;

// Basic validation
if (empty($salesDate) || $customerID === 0 || empty($orderNo) || empty($paymentStatus) || empty($deliveryStatus) || empty($assignedTo)) {
    echo json_encode(['success' => false, 'message' => 'Please fill all required fields.']);
    exit;
}

try {
    $conn->begin_transaction();

    $existingSo = \Mdash\Database\Connection::fetchOne(
        $conn,
        'SELECT payment_status FROM sales_order WHERE sales_order = ? LIMIT 1',
        'i',
        [$orderId]
    );
    $oldPayStatusUpper = strtoupper(trim((string)($existingSo['payment_status'] ?? '')));
    $newPayStatusUpper = strtoupper(trim((string)$paymentStatus));
    $oldSoIsPaid = \Mdash\Services\InvoiceSyncService::isTrackerPaidStatus($oldPayStatusUpper);
    $newSoIsPaid = \Mdash\Services\InvoiceSyncService::isTrackerPaidStatus($newPayStatusUpper);
    if ((($newSoIsPaid && !$oldSoIsPaid) || ($oldSoIsPaid && $newPayStatusUpper !== $oldPayStatusUpper))
        && !\Mdash\Access\RoleGuard::canVerifyInvoicePayment()) {
        $conn->rollback();
        http_response_code(403);
        echo json_encode(['success' => false, 'message' => 'Only Accounting and Admin can mark or alter a Paid payment status.']);
        exit;
    }

    $stmt = $conn->prepare("
        UPDATE sales_order SET
            sales_date = ?,
            customerID = ?,
            order_no = ?,
            total_amount = ?,
            payment_status = ?,
            delivery_status = ?,
            notes = ?,
            assigned_to = ?,
            tracking_number = ?
        WHERE sales_order = ?
    ");
    $stmt->bind_param(
        'sisdsssssi',
        $salesDate,
        $customerID,
        $orderNo,
        $totalAmount,
        $paymentStatus,
        $deliveryStatus,
        $notes,
        $assignedTo,
        $trackingNumber,
        $orderId
    );

    if ($stmt->execute()) {
        $conn->commit();
        echo json_encode(['success' => true, 'message' => 'Sales order updated successfully.']);
    } else {
        throw new Exception('Failed to update sales order: ' . $stmt->error);
    }

    $stmt->close();

} catch (Exception $e) {
    $conn->rollback();
    error_log('Error updating sales order: ' . $e->getMessage());
    http_response_code(500);
    echo json_encode(['success' => false, 'message' => 'Failed to update sales order.']);
}

$conn->close();
?>