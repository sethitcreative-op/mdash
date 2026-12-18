<?php
require_once (is_file(dirname(__DIR__) . '/backend/bootstrap/app.php') ? dirname(__DIR__) . '/backend/bootstrap/app.php' : dirname(__DIR__, 2) . '/backend/bootstrap/app.php');
ini_set('display_errors', 0);
error_reporting(0);

require_once MDASH_BACKEND_ROOT . '/access/auth_check.php';
require_once MDASH_BACKEND_ROOT . '/access/RoleGuard.php';
require_once MDASH_BACKEND_ROOT . '/access/CsrfGuard.php';

require_role(\Mdash\Access\RoleGuard::ACCOUNTING_MANAGERS);
header('Content-Type: application/json');

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    echo json_encode(['success' => false, 'message' => 'Invalid request method']);
    exit;
}

verify_csrf_token();
include(MDASH_BACKEND_ROOT . '/database/connect.php');
\Mdash\Services\PaymentService::requirePaymentGateUnlocked($conn);

$pay_id = isset($_POST['pay_id']) ? intval($_POST['pay_id']) : 0;
$notes = isset($_POST['notes']) ? trim($_POST['notes']) : '';
$user_id = $_SESSION['user_id'];

if ($pay_id === 0) {
    echo json_encode(['success' => false, 'message' => 'Payment ID required']);
    exit;
}

if (empty($notes)) {
    echo json_encode(['success' => false, 'message' => 'Note cannot be empty']);
    exit;
}

try {
    $stmt = $conn->prepare("
        INSERT INTO payment_notes (pay_id, user_id, notes, date) 
        VALUES (?, ?, ?, NOW())
    ");
    
    $stmt->bind_param("iis", $pay_id, $user_id, $notes);
    
    if ($stmt->execute()) {
        echo json_encode(['success' => true, 'message' => 'Note added successfully']);
    } else {
        throw new Exception("Failed to add note: " . $stmt->error);
    }
    
    $stmt->close();
} catch (Exception $e) {
    error_log("Error adding payment note: " . $e->getMessage());
    http_response_code(500);
    echo json_encode(['success' => false, 'message' => 'Failed to save payment note.']);
}

$conn->close();
?>