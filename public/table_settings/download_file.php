<?php
require_once dirname(__DIR__, 2) . '/backend/bootstrap/app.php';
session_start();
include(MDASH_BACKEND_ROOT . '/database/connect.php');

if (!isset($_SESSION['user_id'])) {
    die("Access denied.");
}

$current_user_id = $_SESSION['user_id'];
$chat_id = isset($_GET['chat_id']) ? intval($_GET['chat_id']) : 0;

if ($chat_id > 0) {
    $stmt = $conn->prepare("SELECT sender_id, recipient_id, file FROM chat WHERE chat_id = ?");
    $stmt->bind_param("i", $chat_id);
    $stmt->execute();
    $result = $stmt->get_result()->fetch_assoc();

    if ($result && ($result['sender_id'] == $current_user_id || $result['recipient_id'] == $current_user_id)) {
        $file_path = mdash_storage_path('chat_attachments') . DIRECTORY_SEPARATOR . $result['file'];

        if (file_exists($file_path)) {
            header('Content-Description: File Transfer');
            header('Content-Type: application/octet-stream');
            header('Content-Disposition: attachment; filename="' . basename($result['file']) . '"');
            header('Expires: 0');
            header('Cache-Control: must-revalidate');
            header('Pragma: public');
            header('Content-Length: ' . filesize($file_path));
            readfile($file_path);
            exit;
        }
    }
}

die("File not found or access denied.");
?>