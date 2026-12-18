<?php
require_once (is_file(dirname(__DIR__) . '/backend/bootstrap/app.php') ? dirname(__DIR__) . '/backend/bootstrap/app.php' : dirname(__DIR__, 2) . '/backend/bootstrap/app.php');
ini_set('display_errors', 0);
error_reporting(0);

require_once MDASH_BACKEND_ROOT . '/access/auth_check.php';
require_once MDASH_BACKEND_ROOT . '/access/RoleGuard.php';

require_role(\Mdash\Access\RoleGuard::ACCOUNTING_MANAGERS);
header('Content-Type: application/json');
include(MDASH_BACKEND_ROOT . '/database/connect.php');
\Mdash\Services\PaymentService::requirePaymentGateUnlocked($conn);

$pay_id = isset($_GET['pay_id']) ? intval($_GET['pay_id']) : 0;

if ($pay_id === 0) {
    echo json_encode(['success' => false, 'message' => 'Payment ID required']);
    exit;
}

try {
    // Fixed: Changed describe_user to user
    $stmt = $conn->prepare("
        SELECT 
            pn.notes_id,
            pn.pay_id,
            pn.user_id,
            pn.notes,
            pn.date,
            u.emp_name AS user_name,
            u.photo AS user_photo
        FROM payment_notes pn
        LEFT JOIN user u ON pn.user_id = u.emp_id
        WHERE pn.pay_id = ?
        ORDER BY pn.date ASC
    ");
    
    $stmt->bind_param("i", $pay_id);
    
    if (!$stmt->execute()) {
        throw new Exception("Execute failed: " . $stmt->error);
    }
    
    $result = $stmt->get_result();
    $notes = [];
    
    while ($row = $result->fetch_assoc()) {
        $notes[] = [
            'notes_id' => $row['notes_id'],
            'pay_id' => $row['pay_id'],
            'user_id' => $row['user_id'],
            'notes' => $row['notes'],
            'date' => $row['date'],
            'user_name' => $row['user_name'] ?? 'Unknown User',
            'user_photo' => $row['user_photo'] ?? 'default.png',
            'is_mine' => ($row['user_id'] == $_SESSION['user_id'])
        ];
    }
    
    echo json_encode(['success' => true, 'notes' => $notes]);
    
    $stmt->close();
} catch (Exception $e) {
    error_log("Error fetching payment notes: " . $e->getMessage());
    http_response_code(500);
    echo json_encode(['success' => false, 'message' => 'Failed to load payment notes.']);
}

$conn->close();
?>