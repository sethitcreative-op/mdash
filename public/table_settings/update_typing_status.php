<?php
require_once dirname(__DIR__, 2) . '/backend/bootstrap/app.php';
require_once MDASH_BACKEND_ROOT . '/access/auth_check.php';

header('Content-Type: application/json');

$data = json_decode((string)file_get_contents('php://input'), true);
if (!is_array($data)) {
    http_response_code(400);
    echo json_encode(['success' => false, 'message' => 'Invalid payload.']);
    exit;
}

$sender_id = (int)($_SESSION['user_id'] ?? 0);
$recipient_id = (int)($data['recipient'] ?? 0);
$is_typing = !empty($data['is_typing']) ? 1 : 0;

if ($recipient_id > 0) {
    // Store ephemeral typing flag in session state.
    $_SESSION['typing_status'][$recipient_id][$sender_id] = $is_typing;
}

echo json_encode(['success' => true]);
?>