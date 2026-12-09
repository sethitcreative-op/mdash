<?php
require_once dirname(__DIR__, 2) . '/backend/bootstrap/app.php';
session_start();
include(MDASH_BACKEND_ROOT . '/database/connect.php');

if (!isset($_SESSION['user_id'])) exit;

$data = json_decode(file_get_contents('php://input'), true);
$sender_id = $_SESSION['user_id'];
$recipient_id = $data['recipient'];
$is_typing = $data['is_typing'] ? 1 : 0;

// This would typically be stored in a temporary, fast-access storage like Redis or Memcached.
// For simplicity, we can use a session variable.
$_SESSION['typing_status'][$recipient_id][$sender_id] = $is_typing;

echo json_encode(['success' => true]);
?>