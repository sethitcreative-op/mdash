<?php
require_once dirname(__DIR__, 2) . '/backend/bootstrap/app.php';
session_start();
include(MDASH_BACKEND_ROOT . '/database/connect.php');

header('Content-Type: application/json');

if (!isset($_SESSION['user_id'])) {
    echo json_encode(['is_typing' => false]);
    exit;
}

$current_user_id = $_SESSION['user_id'];
$other_user_id = isset($_GET['user_id']) ? intval($_GET['user_id']) : 0;

$is_typing = isset($_SESSION['typing_status'][$current_user_id][$other_user_id]) && $_SESSION['typing_status'][$current_user_id][$other_user_id];

echo json_encode(['is_typing' => (bool)$is_typing]);
?>