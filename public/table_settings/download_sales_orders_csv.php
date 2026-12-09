<?php
require_once (is_file(dirname(__DIR__) . '/backend/bootstrap/app.php') ? dirname(__DIR__) . '/backend/bootstrap/app.php' : dirname(__DIR__, 2) . '/backend/bootstrap/app.php');
ini_set('display_errors', 0);
error_reporting(0);

require_once MDASH_BACKEND_ROOT . '/access/auth_check.php';
require_once MDASH_BACKEND_ROOT . '/access/RoleGuard.php';

require_role(['ADMIN', 'ACCOUNTING', 'EMPLOYEE']);
include(MDASH_BACKEND_ROOT . '/database/connect.php');

$type = $_GET['type'] ?? 'all';
$search = trim((string)($_GET['search'] ?? ''));

$startDate = trim((string)($_GET['start_date'] ?? ''));
$endDate = trim((string)($_GET['end_date'] ?? ''));
if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $startDate)) { $startDate = ''; }
if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $endDate)) { $endDate = ''; }

// Build filename with date range if filtered
$filename = 'sales_orders';
if (!empty($startDate) && !empty($endDate)) {
    $filename .= '_' . $startDate . '_to_' . $endDate;
}
if ($type === 'filtered') {
    $filename .= '_filtered';
}
$filename .= '_' . date('Y-m-d_H-i-s') . '.csv';

// Set headers for CSV download
header('Content-Type: text/csv; charset=utf-8');
header('Content-Disposition: attachment; filename="' . $filename . '"');

// Create output stream
$output = fopen('php://output', 'w');

// Add BOM for proper Excel UTF-8 encoding
fprintf($output, chr(0xEF).chr(0xBB).chr(0xBF));

// Write CSV headers
fputcsv($output, [
    'Sales Date',
    'Account Name',
    'Order Number',
    'Total Amount',
    'File Name',
    'Notes',
    'Assigned To',
    'Tracking Number',
    'Payment Status',
    'Delivery Status',
    'Date Uploaded'
]);

// Build WHERE conditions
$whereConditions = ["so.is_deleted = 0"];
$params = [];
$types = '';

// Add search filter
if ($type === 'filtered' && !empty($search)) {
    $whereConditions[] = "(
        so.sales_date LIKE ? OR
        c.customer_name LIKE ? OR
        so.order_no LIKE ? OR
        so.order_file LIKE ? OR
        so.notes LIKE ? OR
        so.assigned_to LIKE ? OR
        so.tracking_number LIKE ? OR
        so.payment_status LIKE ? OR
        so.delivery_status LIKE ?
    )";
    $searchParam = "%{$search}%";
    $params = array_merge($params, [
        $searchParam, $searchParam, $searchParam,
        $searchParam, $searchParam, $searchParam,
        $searchParam, $searchParam, $searchParam
    ]);
    $types .= 'sssssssss';
}

// NEW: Add date filter
if (!empty($startDate) && !empty($endDate)) {
    $whereConditions[] = "DATE(so.sales_date) BETWEEN ? AND ?";
    $params = array_merge($params, [$startDate, $endDate]);
    $types .= 'ss';
}

// Build final WHERE clause
$whereClause = 'WHERE ' . implode(' AND ', $whereConditions);

// Build SQL query
$sql = "
    SELECT 
        so.sales_date,
        c.customer_name,
        so.order_no,
        so.total_amount,
        so.order_file,
        so.notes,
        so.assigned_to,
        so.tracking_number,
        so.payment_status,
        so.delivery_status,
        so.date_uploaded
    FROM sales_order so
    LEFT JOIN customer c ON so.customerID = c.customer_id
    $whereClause
    ORDER BY so.sales_date DESC
";

// Execute query
if (!empty($params)) {
    $stmt = $conn->prepare($sql);
    $stmt->bind_param($types, ...$params);
    $stmt->execute();
    $result = $stmt->get_result();
} else {
    $result = $conn->query($sql);
}

// Write data rows
if ($result && $result->num_rows > 0) {
    while ($row = $result->fetch_assoc()) {
        fputcsv($output, [
            $row['sales_date'] ? date('m/d/Y', strtotime($row['sales_date'])) : 'N/A',
            $row['customer_name'] ?? 'N/A',
            $row['order_no'] ?? 'N/A',
            $row['total_amount'] ? '$' . number_format($row['total_amount'], 2) : '$0.00',
            $row['order_file'] ?? 'N/A',
            $row['notes'] ?? '',
            $row['assigned_to'] ?? 'N/A',
            $row['tracking_number'] ?? 'N/A',
            $row['payment_status'] ?? 'N/A',
            $row['delivery_status'] ?? 'Pending',
            $row['date_uploaded'] ? date('m/d/Y h:i A', strtotime($row['date_uploaded'])) : 'N/A'
        ]);
    }
}

// Close output stream
fclose($output);

// Close database connection
if (isset($stmt)) {
    $stmt->close();
}
$conn->close();
exit;
?>