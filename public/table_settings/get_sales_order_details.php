<?php
require_once (is_file(dirname(__DIR__) . '/backend/bootstrap/app.php') ? dirname(__DIR__) . '/backend/bootstrap/app.php' : dirname(__DIR__, 2) . '/backend/bootstrap/app.php');
ini_set('display_errors', 0);
ini_set('display_startup_errors', 0);
error_reporting(0);

require_once MDASH_BACKEND_ROOT . '/access/auth_check.php';
require_once MDASH_BACKEND_ROOT . '/access/RoleGuard.php';

require_role(['ADMIN', 'ACCOUNTING', 'EMPLOYEE']);
header('Content-Type: application/json');
include(MDASH_BACKEND_ROOT . '/database/connect.php');

$orderId = intval($_GET['id'] ?? 0); // Using GET for fetching, POST for updating

if ($orderId === 0) {
    echo json_encode(['success' => false, 'message' => 'Invalid sales order ID.']);
    exit;
}

try {
    $stmt = $conn->prepare("
        SELECT 
            so.sales_order,
            so.customerID,
            so.sales_date,
            c.customer_name,
            so.order_no,
            so.order_file,
            so.total_amount,
            so.payment_status,
            so.delivery_status,
            so.notes,
            so.assigned_to,
            so.tracking_number,
            so.date_uploaded
        FROM sales_order so
        LEFT JOIN customer c ON so.customerID = c.customer_id
        WHERE so.sales_order = ? AND so.is_deleted = 0
    ");
    $stmt->bind_param('i', $orderId);
    $stmt->execute();
    $result = $stmt->get_result();

    if ($result->num_rows > 0) {
        $data = $result->fetch_assoc();
        // Return raw data for easy population in form
        echo json_encode(['success' => true, 'data' => $data]);
    } else {
        echo json_encode(['success' => false, 'message' => 'Sales order not found or is deleted.']);
    }

    $stmt->close();
} catch (Exception $e) {
    error_log('Error fetching sales order details: ' . $e->getMessage());
    http_response_code(500);
    echo json_encode(['success' => false, 'message' => 'Failed to fetch sales order details.']);
}

$conn->close();
?>