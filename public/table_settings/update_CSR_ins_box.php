<?php
require_once (is_file(dirname(__DIR__) . '/backend/bootstrap/app.php') ? dirname(__DIR__) . '/backend/bootstrap/app.php' : dirname(__DIR__, 2) . '/backend/bootstrap/app.php');
ini_set('display_errors', 0);
error_reporting(0);

require_once MDASH_BACKEND_ROOT . '/access/auth_check.php';
require_once MDASH_BACKEND_ROOT . '/access/RoleGuard.php';
require_once MDASH_BACKEND_ROOT . '/access/CsrfGuard.php';

require_role(['ADMIN', 'ACCOUNTING', 'EMPLOYEE']);
header('Content-Type: application/json');
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verify_csrf_token();
}
include(MDASH_BACKEND_ROOT . '/database/connect.php');


// Check if the request method is POST
if ($_SERVER["REQUEST_METHOD"] == "POST") {
    // Retrieve logistic_id and updated special_ins from POST data
    $CSRInsId = $_POST['CSRIns_id'];
    $updatedSpecialIns = $_POST['special_ins'];

    // Prepare update query
    $updateSpecialInsQuery = "UPDATE customer SET csr_comment = ? WHERE customer_id = ?";

    // Initialize prepared statement
    $stmt = mysqli_prepare($conn, $updateSpecialInsQuery);

    // Bind parameters
    mysqli_stmt_bind_param($stmt, "si", $updatedSpecialIns, $CSRInsId);

    // Execute statement
    $result = mysqli_stmt_execute($stmt);

    // Check execution result
    if ($result) {
        $response = array("status" => "success", "message" => "Special instructions updated successfully.");
    } else {
        $response = array("status" => "error", "message" => "Failed to update special instructions.");
    }

    // Close statement
    mysqli_stmt_close($stmt);

    // Close database connection
    mysqli_close($conn);

    // Return JSON response
    header('Content-Type: application/json');
    echo json_encode($response);
} else {
    // Invalid request method
    $response = array("status" => "error", "message" => "Invalid request method.");
    header('Content-Type: application/json');
    echo json_encode($response);
}
?>