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

require_role(\Mdash\Access\RoleGuard::ALL_ROLES);

$type   = strtolower(trim((string)($_GET['type'] ?? '')));
$id     = isset($_GET['id']) ? (int)$_GET['id'] : 0;
$file   = trim((string)($_GET['file'] ?? ''));
$inline = isset($_GET['inline']) && $_GET['inline'] === '1';

if ($type === 'junk') {
    require_role(['ADMIN']);
}

$primarySubDir = null;
$legacyDirs = [];
$fileName = null;
$downloadName = null;
$conn = null;

if ($type === 'credit_memo' || $type === 'incident_report') {
    include(MDASH_BACKEND_ROOT . '/database/connect.php');
    if ($id <= 0) {
        http_response_code(400);
        exit('Invalid document ID.');
    }

    $col = ($type === 'credit_memo') ? 'creditfile' : 'IRfile';
    $stmt = $conn->prepare(
        "SELECT cm.{$col} AS fname,
                COALESCE(NULLIF(TRIM(c.customer_name), ''), cm.pharmacy_name, '') AS pharmacy_name,
                COALESCE(cm.credit_no, '') AS credit_no
         FROM credit_memo cm
         LEFT JOIN customer c ON cm.customer_id = c.customer_id
         WHERE cm.creditmemo_id = ? LIMIT 1"
    );
    $stmt->bind_param('i', $id);
    $stmt->execute();
    $res = $stmt->get_result();
    $row = $res ? $res->fetch_assoc() : null;
    $stmt->close();

    if (!$row || empty($row['fname'])) {
        http_response_code(404);
        exit('Document not found.');
    }

    $fileName = basename(str_replace('\\', '/', (string)$row['fname']));
    $safePharm = trim((string)preg_replace('/[^A-Za-z0-9_-]+/', '_', (string)($row['pharmacy_name'] ?? '')), '_');
    $safeCredit = trim((string)preg_replace('/[^A-Za-z0-9_-]+/', '_', (string)($row['credit_no'] ?? '')), '_');
    $ext = strtolower(pathinfo($fileName, PATHINFO_EXTENSION)) ?: 'pdf';
    $kindPrefix = ($type === 'credit_memo') ? 'CM' : 'IR';
    if ($safePharm !== '' && $safeCredit !== '') {
        $codePart = preg_match('/^' . $kindPrefix . '[-_]?/i', $safeCredit) ? $safeCredit : ($kindPrefix . '_' . $safeCredit);
        $downloadName = substr($safePharm, 0, 60) . '_' . $codePart . '.' . $ext;
    } elseif ($safeCredit !== '') {
        $downloadName = $kindPrefix . '_' . $safeCredit . '.' . $ext;
    }
    $primarySubDir = ($type === 'credit_memo') ? 'credit_memos' : 'incident_reports';
    $legacyDirs = ($type === 'credit_memo')
        ? ['uploads/credit_memos', 'credit_memos']
        : ['uploads/incident_reports', 'incident_reports'];
} elseif ($type === 'training') {
    if ($file === '') {
        http_response_code(400);
        exit('Invalid filename.');
    }
    $fileName = basename(str_replace('\\', '/', $file));
    if ($fileName === '.htaccess' || strpos($fileName, '.') === 0) {
        http_response_code(403);
        exit('Access denied.');
    }
    $primarySubDir = 'training';
    $legacyDirs = ['uploads/training', 'training', 'img', 'uploads/img'];
} elseif ($type === 'junk') {
    require_role(['ADMIN']);
    if ($file === '') {
        http_response_code(400);
        exit('Invalid filename.');
    }
    $fileName = basename(str_replace('\\', '/', $file));
    if ($fileName === '.htaccess' || strpos($fileName, '.') === 0) {
        http_response_code(403);
        exit('Access denied.');
    }
    $primarySubDir = 'files';
    $legacyDirs = ['files', 'uploads/files'];
} else {
    http_response_code(400);
    exit('Unsupported document type.');
}

$safePath = mdash_resolve_storage_file($primarySubDir, $fileName, $legacyDirs);
if ($safePath === null) {
    http_response_code(404);
    exit('File not found on server.');
}

if ($conn instanceof mysqli) {
    $conn->close();
}
mdash_stream_safe_file($safePath, $downloadName ?: basename($safePath), $inline);
exit;
