<?php
require_once (is_file(dirname(__DIR__, 2) . '/backend/bootstrap/app.php') ? dirname(__DIR__, 2) . '/backend/bootstrap/app.php' : dirname(__DIR__, 3) . '/backend/bootstrap/app.php');
$method = strtoupper((string)($_SERVER['REQUEST_METHOD'] ?? 'GET'));
if ($method === 'POST') {
    $_POST['action'] = isset($_POST['deleteBtn']) ? 'training_delete' : 'training_upload';
    if (isset($_POST['file_id'])) {
        $_POST['id'] = $_POST['file_id'];
    }
    if (isset($_FILES['fileToUpload']) && !isset($_FILES['file'])) {
        $_FILES['file'] = $_FILES['fileToUpload'];
    }
} else {
    $_GET['action'] = 'training_list';
}
\Mdash\Controllers\RoleAccessController::handle('operations');
