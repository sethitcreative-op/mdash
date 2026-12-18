<?php
require_once (is_file(dirname(__DIR__) . '/backend/bootstrap/app.php') ? dirname(__DIR__) . '/backend/bootstrap/app.php' : dirname(__DIR__, 2) . '/backend/bootstrap/app.php');
error_reporting(0);
ini_set('display_errors', 0);

require_once MDASH_BACKEND_ROOT . '/access/auth_check.php';
require_once MDASH_BACKEND_ROOT . '/access/RoleGuard.php';
require_once MDASH_BACKEND_ROOT . '/access/CsrfGuard.php';
require_once MDASH_BACKEND_ROOT . '/access/UploadGuard.php';

require_role(\Mdash\Access\RoleGuard::INVOICE_MANAGERS);
header('Content-Type: application/json');

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    echo json_encode(['success' => false, 'message' => 'Invalid request method.']);
    exit;
}

verify_csrf_token();
include(MDASH_BACKEND_ROOT . '/database/connect.php');

$creditmemo_id = isset($_POST['creditmemo_id']) ? (int)$_POST['creditmemo_id'] : 0;
if ($creditmemo_id <= 0) {
    echo json_encode(['success' => false, 'message' => 'Invalid Credit Memo ID.']);
    exit;
}

if (!isset($_FILES['incident_report_pdf'])) {
    echo json_encode(['success' => false, 'message' => 'Please select a PDF file to upload.']);
    exit;
}

// Strict server-side MIME + %PDF header + 20MB limit validation
$pdfCheck = mdash_validate_pdf_upload($_FILES['incident_report_pdf'], 20 * 1024 * 1024);
if (!$pdfCheck['ok']) {
    echo json_encode(['success' => false, 'message' => $pdfCheck['error']]);
    exit;
}

$uploadDir = mdash_storage_path('incident_reports') . DIRECTORY_SEPARATOR;
if (!is_dir($uploadDir)) {
    mkdir($uploadDir, 0755, true);
}

$new_filename = 'IR_' . $creditmemo_id . '_' . time() . '_' . bin2hex(random_bytes(4)) . '.pdf';
$target_path = $uploadDir . $new_filename;

if (move_uploaded_file($_FILES['incident_report_pdf']['tmp_name'], $target_path)) {
    try {
        $stmt = $conn->prepare("UPDATE credit_memo SET IRfile = ? WHERE creditmemo_id = ?");
        $stmt->bind_param('si', $new_filename, $creditmemo_id);

        if ($stmt->execute()) {
            echo json_encode(['success' => true, 'message' => 'Supporting document uploaded successfully!']);
        } else {
            @unlink($target_path);
            error_log('upload_incident_report execute error: ' . $stmt->error);
            http_response_code(500);
            echo json_encode(['success' => false, 'message' => 'Database update failed.']);
        }
        $stmt->close();
    } catch (Exception $e) {
        @unlink($target_path);
        error_log('Error uploading IR file: ' . $e->getMessage());
        http_response_code(500);
        echo json_encode(['success' => false, 'message' => 'A server error occurred during database update.']);
    }
} else {
    http_response_code(500);
    echo json_encode(['success' => false, 'message' => 'Failed to store uploaded file.']);
}

$conn->close();
