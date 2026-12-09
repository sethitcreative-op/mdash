<?php
require_once (is_file(dirname(__DIR__) . '/backend/bootstrap/app.php') ? dirname(__DIR__) . '/backend/bootstrap/app.php' : dirname(__DIR__, 2) . '/backend/bootstrap/app.php');
ini_set('display_errors', 0);
error_reporting(0);

require_once MDASH_BACKEND_ROOT . '/access/auth_check.php';
require_once MDASH_BACKEND_ROOT . '/access/RoleGuard.php';

require_role(['ADMIN', 'ACCOUNTING', 'EMPLOYEE']);
header('Content-Type: application/json');
include(MDASH_BACKEND_ROOT . '/database/connect.php');

$result = $conn->query("SELECT customer_name FROM customer WHERE (is_deleted = 0 OR is_deleted IS NULL) ORDER BY customer_name ASC");

$customers = [];
if ($result) {
    while ($row = $result->fetch_assoc()) {
        $customers[] = [
            'name' => $row['customer_name']
        ];
    }
}

echo json_encode($customers);
$conn->close();
