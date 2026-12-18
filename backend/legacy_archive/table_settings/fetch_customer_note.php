<?php
require_once (is_file(dirname(__DIR__) . '/backend/bootstrap/app.php') ? dirname(__DIR__) . '/backend/bootstrap/app.php' : dirname(__DIR__, 2) . '/backend/bootstrap/app.php');
require_once MDASH_BACKEND_ROOT . '/access/auth_check.php';

header('Content-Type: application/json');

include(MDASH_BACKEND_ROOT . '/database/connect.php');

if (!isset($_SESSION['user_id'])) {
    http_response_code(401);
    echo json_encode(['success' => false, 'message' => 'Unauthorized']);
    exit;
}

$customer_id = isset($_GET['customer_id']) ? intval($_GET['customer_id']) : 0;

if ($customer_id <= 0) {
    http_response_code(400);
    echo json_encode(['success' => false, 'message' => 'Customer ID required']);
    exit;
}

$current_user_id = (int)$_SESSION['user_id'];

try {
    $customerStmt = $conn->prepare("
        SELECT customer_id 
        FROM customer 
        WHERE customer_id = ?
          AND (is_deleted = 0 OR is_deleted IS NULL)
        LIMIT 1
    ");

    if (!$customerStmt) {
        throw new Exception("Customer check prepare failed: " . $conn->error);
    }

    $customerStmt->bind_param("i", $customer_id);
    $customerStmt->execute();

    $customer = $customerStmt->get_result()->fetch_assoc();
    $customerStmt->close();

    if (!$customer) {
        http_response_code(404);
        echo json_encode(['success' => false, 'message' => 'Customer not found or deleted']);
        exit;
    }

    $query = "
        SELECT 
            cn.notes_id,
            cn.customer_id,
            cn.user_id,
            cn.notes,
            cn.date,
            COALESCE(u.emp_name, 'Unknown User') AS user_name,
            COALESCE(u.photo, 'default.png') AS user_photo
        FROM customer_notes cn
        LEFT JOIN user u ON cn.user_id = u.emp_id
        WHERE cn.customer_id = ?
        ORDER BY cn.date ASC
    ";

    $stmt = $conn->prepare($query);

    if (!$stmt) {
        throw new Exception("Prepare failed: " . $conn->error);
    }

    $stmt->bind_param("i", $customer_id);

    if (!$stmt->execute()) {
        throw new Exception("Execute failed: " . $stmt->error);
    }

    $result = $stmt->get_result();
    $notes = [];

    while ($row = $result->fetch_assoc()) {
        $notes[] = [
            'notes_id' => $row['notes_id'],
            'customer_id' => $row['customer_id'],
            'user_id' => $row['user_id'],
            'notes' => $row['notes'],
            'date' => $row['date'],
            'user_name' => $row['user_name'],
            'user_photo' => $row['user_photo'],
            'is_mine' => ((int)$row['user_id'] === $current_user_id)
        ];
    }

    $stmt->close();

    echo json_encode(['success' => true, 'notes' => $notes]);
    exit;
} catch (Exception $e) {
    error_log("Error fetching customer notes: " . $e->getMessage());

    http_response_code(500);

    echo json_encode([
        'success' => false,
        'message' => 'Database error'
    ]);
    exit;
} finally {
    if (isset($conn)) {
        $conn->close();
    }
}
?>