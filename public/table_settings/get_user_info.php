<?php
require_once (is_file(dirname(__DIR__) . '/backend/bootstrap/app.php') ? dirname(__DIR__) . '/backend/bootstrap/app.php' : dirname(__DIR__, 2) . '/backend/bootstrap/app.php');
error_reporting(0);
ini_set('display_errors', 0);

require_once MDASH_BACKEND_ROOT . '/access/auth_check.php';
require_once MDASH_BACKEND_ROOT . '/access/RoleGuard.php';
require_once MDASH_BACKEND_ROOT . '/access/CsrfGuard.php';

require_role(['ADMIN']);
header('Content-Type: application/json');

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verify_csrf_token();
}

include(MDASH_BACKEND_ROOT . '/database/connect.php');

$emp_id = isset($_POST['emp_id']) ? (int)$_POST['emp_id'] : (isset($_GET['emp_id']) ? (int)$_GET['emp_id'] : 0);

if ($emp_id <= 0) {
    echo json_encode(['success' => false, 'message' => 'Missing employee ID']);
    exit;
}

$stmt = $conn->prepare("SELECT emp_id, emp_name, emp_user, email, emp_type, photo, is_blocked FROM user WHERE emp_id = ? LIMIT 1");
if (!$stmt) {
    // Fallback if is_blocked column is not yet migrated in a test DB
    $stmt = $conn->prepare("SELECT emp_id, emp_name, emp_user, email, emp_type, photo FROM user WHERE emp_id = ? LIMIT 1");
}

if (!$stmt) {
    error_log('get_user_info prepare error: ' . $conn->error);
    http_response_code(500);
    echo json_encode(['success' => false, 'message' => 'Server error while loading employee']);
    exit;
}

$stmt->bind_param('i', $emp_id);
$stmt->execute();
$result = $stmt->get_result();

if ($result && $row = $result->fetch_assoc()) {
    $safePhoto = !empty($row['photo']) ? basename((string)$row['photo']) : 'default.png';
    if (!file_exists(MDASH_PUBLIC_ROOT . '/img/userspic/' . $safePhoto)) {
        $safePhoto = 'default.png';
    }

    echo json_encode([
        'success' => true,
        'data' => [
            'emp_id'     => (int)$row['emp_id'],
            'emp_name'   => (string)$row['emp_name'],
            'emp_user'   => (string)$row['emp_user'],
            'email'      => (string)$row['email'],
            'emp_type'   => (string)$row['emp_type'],
            'is_blocked' => isset($row['is_blocked']) ? (int)$row['is_blocked'] : 0,
            'photo'      => '/img/userspic/' . rawurlencode($safePhoto)
        ]
    ]);
} else {
    echo json_encode(['success' => false, 'message' => 'Employee not found']);
}

$stmt->close();
$conn->close();
