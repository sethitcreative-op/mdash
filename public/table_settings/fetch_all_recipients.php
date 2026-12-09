<?php
require_once (is_file(dirname(__DIR__) . '/backend/bootstrap/app.php') ? dirname(__DIR__) . '/backend/bootstrap/app.php' : dirname(__DIR__, 2) . '/backend/bootstrap/app.php');
ini_set('display_errors', 0);
error_reporting(0);

require_once MDASH_BACKEND_ROOT . '/access/auth_check.php';
require_once MDASH_BACKEND_ROOT . '/access/RoleGuard.php';

require_role(['ADMIN', 'ACCOUNTING', 'EMPLOYEE']);
header('Content-Type: application/json');
include(MDASH_BACKEND_ROOT . '/database/connect.php');

try {
    // ✅ Direct SQL query instead of stored procedure
    $query = "SELECT emp_id, emp_name, email, emp_type 
              FROM user 
              WHERE email IS NOT NULL 
                AND email != '' 
              ORDER BY emp_name ASC";
    
    $stmt = $conn->prepare($query);
    
    if (!$stmt) {
        throw new Exception("Prepare failed: " . $conn->error);
    }
    
    $stmt->execute();
    $result = $stmt->get_result();
    
    $users = [];
    while ($row = $result->fetch_assoc()) {
        $users[] = [
            'id' => $row['emp_id'],
            'name' => $row['emp_name'],
            'email' => $row['email'],
            'type' => $row['emp_type']
        ];
    }
    
    $stmt->close();
    
    echo json_encode([
        'success' => true, 
        'data' => $users,
        'count' => count($users)
    ]);
    
} catch (Exception $e) {
    error_log('fetch_all_recipients error: ' . $e->getMessage());
    http_response_code(500);
    echo json_encode([
        'success' => false,
        'message' => 'Failed to load recipients.'
    ]);
} finally {
    if (isset($conn)) {
        $conn->close();
    }
}
?>