<?php
require_once (is_file(dirname(__DIR__) . '/backend/bootstrap/app.php') ? dirname(__DIR__) . '/backend/bootstrap/app.php' : dirname(__DIR__, 2) . '/backend/bootstrap/app.php');
/**
 * Authenticated Document Streamer for Protected Upload Folders
 * Supports:
 *   - type=credit_memo&id=<creditmemo_id>[&inline=1]
 *   - type=incident_report&id=<creditmemo_id>[&inline=1]
 *   - type=junk&file=<filename>[&inline=1]
 */
error_reporting(0);
ini_set('display_errors', 0);

require_once MDASH_BACKEND_ROOT . '/access/auth_check.php';
require_once MDASH_BACKEND_ROOT . '/access/RoleGuard.php';
require_once MDASH_BACKEND_ROOT . '/access/UploadGuard.php';

require_role(['ADMIN', 'ACCOUNTING', 'EMPLOYEE']);

include(MDASH_BACKEND_ROOT . '/database/connect.php');

$type   = strtolower(trim((string)($_GET['type'] ?? '')));
$id     = isset($_GET['id']) ? (int)$_GET['id'] : 0;
$file   = trim((string)($_GET['file'] ?? ''));
$inline = isset($_GET['inline']) && $_GET['inline'] === '1';

$baseDir = null;
$fileName = null;

if ($type === 'credit_memo' || $type === 'incident_report') {
    if ($id <= 0) {
        http_response_code(400);
        exit('Invalid document ID.');
    }

    $col = ($type === 'credit_memo') ? 'creditfile' : 'IRfile';
    $stmt = $conn->prepare("SELECT {$col} AS fname FROM credit_memo WHERE creditmemo_id = ? LIMIT 1");
    $stmt->bind_param('i', $id);
    $stmt->execute();
    $res = $stmt->get_result();
    $row = $res ? $res->fetch_assoc() : null;
    $stmt->close();

    if (!$row || empty($row['fname'])) {
        http_response_code(404);
        exit('Document not found.');
    }

    $fileName = basename((string)$row['fname']);
    $baseDir = ($type === 'credit_memo')
        ? (mdash_storage_path('credit_memos'))
        : (mdash_storage_path('incident_reports'));
} elseif ($type === 'training') {
    if ($file === '') {
        http_response_code(400);
        exit('Invalid filename.');
    }
    $fileName = basename($file);
    if ($fileName === '.htaccess' || strpos($fileName, '.') === 0) {
        http_response_code(403);
        exit('Access denied.');
    }
    $baseDir = mdash_storage_path('training');
} elseif ($type === 'junk') {
    require_role(['ADMIN', 'ACCOUNTING']);
    if ($file === '') {
        http_response_code(400);
        exit('Invalid filename.');
    }
    $fileName = basename($file);
    if ($fileName === '.htaccess' || strpos($fileName, '.') === 0) {
        http_response_code(403);
        exit('Access denied.');
    }
    $baseDir = mdash_storage_path('files');
} else {
    http_response_code(400);
    exit('Unsupported document type.');
}

$safePath = mdash_resolve_safe_path($baseDir, $fileName);
if ($safePath === null) {
    http_response_code(404);
    exit('File not found on server.');
}

$finfo = new finfo(FILEINFO_MIME_TYPE);
$mime = (string)$finfo->file($safePath);
$allowedInlineMimes = ['application/pdf', 'image/jpeg', 'image/png', 'image/gif', 'image/webp'];
if (!in_array($mime, $allowedInlineMimes, true)) {
    $mime = 'application/octet-stream';
    $inline = false;
}

$safeDownloadName = preg_replace('/[^a-zA-Z0-9._-]/', '_', basename($safePath));
$disposition = $inline ? 'inline' : 'attachment';

header('X-Content-Type-Options: nosniff');
header('Content-Type: ' . $mime);
header('Content-Disposition: ' . $disposition . '; filename="' . $safeDownloadName . '"');
header('Content-Length: ' . filesize($safePath));
header('Cache-Control: private, no-store, max-age=0');

while (ob_get_level() > 0) {
    ob_end_clean();
}

readfile($safePath);
$conn->close();
exit;
