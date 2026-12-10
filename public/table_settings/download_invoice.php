<?php
require_once (is_file(dirname(__DIR__) . '/backend/bootstrap/app.php') ? dirname(__DIR__) . '/backend/bootstrap/app.php' : dirname(__DIR__, 2) . '/backend/bootstrap/app.php');
error_reporting(0);
ini_set('display_errors', 0);

require_once MDASH_BACKEND_ROOT . '/access/auth_check.php';
require_once MDASH_BACKEND_ROOT . '/access/RoleGuard.php';
require_once MDASH_BACKEND_ROOT . '/access/UploadGuard.php';

require_role(['ADMIN', 'ACCOUNTING', 'EMPLOYEE']);

include(MDASH_BACKEND_ROOT . '/database/connect.php');

if (!$conn || $conn->connect_error) {
    http_response_code(500);
    exit('Database connection failed.');
}

$invoiceNo = trim((string)($_GET['id'] ?? ''));
$fileParam = trim((string)($_GET['file'] ?? ''));
$inline    = isset($_GET['inline']) && $_GET['inline'] === '1';

if ($invoiceNo === '' && $fileParam === '') {
    http_response_code(400);
    exit('Invalid invoice reference provided.');
}

if (strlen($invoiceNo) > 100 || strlen($fileParam) > 255) {
    http_response_code(400);
    exit('Invalid invoice parameter length.');
}

try {
    if ($invoiceNo !== '') {
        $stmt = $conn->prepare("SELECT invoice_file FROM invoice WHERE invoice_no = ? AND is_deleted = 0 ORDER BY invoice_id DESC LIMIT 1");
        $stmt->bind_param('s', $invoiceNo);
    } else {
        $cleanFileParam = basename($fileParam);
        $stmt = $conn->prepare("SELECT invoice_file FROM invoice WHERE invoice_file = ? AND is_deleted = 0 LIMIT 1");
        $stmt->bind_param('s', $cleanFileParam);
    }

    if (!$stmt || !$stmt->execute()) {
        throw new Exception('Query error');
    }

    $result = $stmt->get_result();
    $invoiceData = $result ? $result->fetch_assoc() : null;
    $stmt->close();

    if (!$invoiceData || empty($invoiceData['invoice_file'])) {
        http_response_code(404);
        exit('Invoice not found.');
    }

    $fileName = basename((string)$invoiceData['invoice_file']);
    $baseDir = mdash_storage_path('invoices');
    $filePath = mdash_resolve_safe_path($baseDir, $fileName);

    if ($filePath === null) {
        http_response_code(404);
        exit('Invoice file not found on server.');
    }

    $finfo = new finfo(FILEINFO_MIME_TYPE);
    $fileType = (string)$finfo->file($filePath);
    $safeInline = ['application/pdf', 'image/jpeg', 'image/png', 'image/gif', 'image/webp'];
    if (!in_array($fileType, $safeInline, true)) {
        $fileType = 'application/octet-stream';
        $inline = false;
    }

    $safeDownloadName = preg_replace('/[^a-zA-Z0-9._-]/', '_', basename($filePath));
    $disposition = $inline ? 'inline' : 'attachment';

    header('X-Content-Type-Options: nosniff');
    header('Content-Type: ' . $fileType);
    header('Content-Disposition: ' . $disposition . '; filename="' . $safeDownloadName . '"');
    header('Cache-Control: private, no-store, max-age=0');
    header('Content-Length: ' . filesize($filePath));

    while (ob_get_level() > 0) {
        ob_end_clean();
    }

    readfile($filePath);
    exit;
} catch (Exception $e) {
    error_log('Error downloading invoice: ' . $e->getMessage());
    http_response_code(500);
    exit('Failed to download invoice.');
} finally {
    if (isset($conn) && $conn instanceof mysqli) {
        $conn->close();
    }
}
