<?php
require_once dirname(__DIR__, 2) . '/backend/bootstrap/app.php';
require_once MDASH_BACKEND_ROOT . '/access/SessionBootstrap.php';

mdash_start_session();
header('Content-Type: application/json');

if (!isset($_SESSION['user_id'])) {
    echo json_encode(['is_typing' => false]);
    exit;
}

$current_user_id = (int)$_SESSION['user_id'];
$other_user_id = isset($_GET['user_id']) ? intval($_GET['user_id']) : 0;

$is_typing = isset($_SESSION['typing_status'][$current_user_id][$other_user_id]) && $_SESSION['typing_status'][$current_user_id][$other_user_id];

echo json_encode(['is_typing' => (bool)$is_typing]);
?>