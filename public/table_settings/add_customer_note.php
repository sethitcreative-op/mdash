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
    echo json_encode(['success' => false, 'message' => 'Invalid request method']);
    exit;
}

verify_csrf_token();
include(MDASH_BACKEND_ROOT . '/database/connect.php');

$customer_id = isset($_POST['customer_id']) ? intval($_POST['customer_id']) : 0;
$notes = isset($_POST['notes']) ? trim($_POST['notes']) : '';
$user_id = $_SESSION['user_id'];
$full_name = $_SESSION['full_name'] ?? 'Unknown User';

if ($customer_id === 0) {
    echo json_encode(['success' => false, 'message' => 'Customer ID required']);
    exit;
}

if (empty($notes)) {
    echo json_encode(['success' => false, 'message' => 'Note cannot be empty']);
    exit;
}

try {
    // Get customer name
    $customer_stmt = $conn->prepare("SELECT customer_name FROM customer WHERE customer_id = ?");
    $customer_stmt->bind_param("i", $customer_id);
    $customer_stmt->execute();
    $customer_result = $customer_stmt->get_result();
    $customer_row = $customer_result->fetch_assoc();
    $customer_name = $customer_row['customer_name'] ?? 'Unknown Customer';
    $customer_stmt->close();
    
    // Insert note
    $stmt = $conn->prepare("
        INSERT INTO customer_notes (customer_id, user_id, notes, date) 
        VALUES (?, ?, ?, NOW())
    ");
    
    $stmt->bind_param("iis", $customer_id, $user_id, $notes);
    
    if ($stmt->execute()) {
        // cREATE LOG ENTRY
        $log_description = "$full_name added a note for customer $customer_name: \"$notes\"";
        
        $log_stmt = $conn->prepare("INSERT INTO log_entries (date, description) VALUES (NOW(), ?)");
        $log_stmt->bind_param("s", $log_description);
        $log_stmt->execute();
        $log_stmt->close();
        
        echo json_encode(['success' => true, 'message' => 'Note added successfully']);
    } else {
        throw new Exception("Failed to add note: " . $stmt->error);
    }
    
    $stmt->close();
} catch (Exception $e) {
    error_log("Error adding customer note: " . $e->getMessage());
    http_response_code(500);
    echo json_encode(['success' => false, 'message' => 'Failed to save note. Please try again.']);
}

$conn->close();
?>