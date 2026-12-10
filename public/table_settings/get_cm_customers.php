<?php
require_once (is_file(dirname(__DIR__) . '/backend/bootstrap/app.php') ? dirname(__DIR__) . '/backend/bootstrap/app.php' : dirname(__DIR__, 2) . '/backend/bootstrap/app.php');
ini_set('display_errors', 0);
error_reporting(0);

require_once MDASH_BACKEND_ROOT . '/access/auth_check.php';
require_once MDASH_BACKEND_ROOT . '/access/RoleGuard.php';

// H5 Fix: Include ADMIN & EMPLOYEE alongside ACCOUNTING
require_role(['ACCOUNTING', 'ADMIN', 'EMPLOYEE']);
header('Content-Type: application/json');

include(MDASH_BACKEND_ROOT . '/database/connect.php');

try {
    // H3 Fix: Direct query instead of CALL sp_get_customers() (no DEFINER lock-in)
    $result = $conn->query(
        "SELECT customer_id, customer_no, customer_name
         FROM customer
         WHERE (is_deleted = 0 OR is_deleted IS NULL)
         ORDER BY customer_name ASC"
    );

    if (!$result) {
        throw new Exception($conn->error);
    }

    $customers = [];
    while ($row = $result->fetch_assoc()) {
        $customers[] = [
            'customer_id'   => (int)$row['customer_id'],
            'customer_no'   => (string)$row['customer_no'],
            'customer_name' => (string)$row['customer_name']
        ];
    }

    $result->free();
    $conn->close();

    echo json_encode([
        'success' => true,
        'data'    => $customers
    ]);
} catch (Exception $e) {
    error_log('get_cm_customers error: ' . $e->getMessage());
    http_response_code(500);
    echo json_encode([
        'success' => false,
        'message' => 'Failed to load customers.'
    ]);
}
