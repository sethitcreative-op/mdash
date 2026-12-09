<?php
require_once dirname(__DIR__, 2) . '/backend/bootstrap/app.php';
require_once MDASH_BACKEND_ROOT . '/access/auth_check.php';
require_once MDASH_BACKEND_ROOT . '/access/UploadGuard.php';
include(MDASH_BACKEND_ROOT . '/database/connect.php');

$current_user_id = (int)($_SESSION['user_id'] ?? 0);
$chat_id = isset($_GET['chat_id']) ? intval($_GET['chat_id']) : 0;

if ($chat_id > 0 && $current_user_id > 0) {
    $stmt = $conn->prepare("SELECT sender_id, recipient_id, file FROM chat WHERE chat_id = ? LIMIT 1");
    if ($stmt) {
        $stmt->bind_param("i", $chat_id);
        $stmt->execute();
        $result = $stmt->get_result()->fetch_assoc();
        $stmt->close();

        if ($result && ((int)$result['sender_id'] === $current_user_id || (int)$result['recipient_id'] === $current_user_id)) {
            $storedFile = trim((string)($result['file'] ?? ''));
            $file_path = mdash_resolve_safe_path(mdash_storage_path('chat_attachments'), $storedFile);

            if ($file_path !== null) {
                header('Content-Description: File Transfer');
                header('Content-Type: application/octet-stream');
                header('Content-Disposition: attachment; filename="' . basename($file_path) . '"');
                header('Expires: 0');
                header('Cache-Control: must-revalidate');
                header('Pragma: public');
                header('Content-Length: ' . filesize($file_path));
                readfile($file_path);
                exit;
            }
        }
    }
}

http_response_code(404);
die("File not found or access denied.");
?>