<?php
require_once (is_file(dirname(__DIR__) . '/backend/bootstrap/app.php') ? dirname(__DIR__) . '/backend/bootstrap/app.php' : dirname(__DIR__, 2) . '/backend/bootstrap/app.php');
error_reporting(0);
ini_set('display_errors', 0);

require_once MDASH_BACKEND_ROOT . '/access/auth_check.php';
require_once MDASH_BACKEND_ROOT . '/access/RoleGuard.php';
require_once MDASH_BACKEND_ROOT . '/access/UploadGuard.php';

require_role(['ADMIN', 'ACCOUNTING', 'EMPLOYEE']);

include(MDASH_BACKEND_ROOT . '/database/connect.php');

$orderId = isset($_GET['id']) ? (int)$_GET['id'] : 0;
$inline  = isset($_GET['inline']) && $_GET['inline'] === '1';

if ($orderId <= 0) {
    http_response_code(400);
    exit('Invalid order ID.');
}

try {
    // H6 Fix: Primary key column in `sales_order` is `sales_order` (not `sales_order_id`)
    $stmt = $conn->prepare("SELECT order_file, order_no FROM sales_order WHERE sales_order = ? AND is_deleted = 0 LIMIT 1");
    $stmt->bind_param('i', $orderId);
    $stmt->execute();
    $result = $stmt->get_result();

    if (!$result || $result->num_rows === 0) {
        $stmt->close();
        http_response_code(404);
        exit('Sales order not found.');
    }

    $row = $result->fetch_assoc();
    $orderFile = basename((string)$row['order_file']);
    $orderNo = (string)$row['order_no'];
    $stmt->close();

    $baseDir = mdash_storage_path('sales_orders');
    $filePath = mdash_resolve_safe_path($baseDir, $orderFile);

    if ($filePath === null) {
        http_response_code(404);
        exit('File not found on server.');
    }

    $finfo = new finfo(FILEINFO_MIME_TYPE);
    $contentType = (string)$finfo->file($filePath);
    $safeInline = ['application/pdf', 'image/jpeg', 'image/png', 'image/gif', 'image/webp'];
    if (!in_array($contentType, $safeInline, true)) {
        $contentType = 'application/octet-stream';
        $inline = false;
    }

    $ext = strtolower(pathinfo($filePath, PATHINFO_EXTENSION));
    $safeOrderNo = preg_replace('/[^a-zA-Z0-9._-]/', '_', $orderNo);
    $downloadName = 'SalesOrder_' . $safeOrderNo . ($ext !== '' ? '.' . $ext : '');
    $disposition = $inline ? 'inline' : 'attachment';

    header('X-Content-Type-Options: nosniff');
    header('Content-Type: ' . $contentType);
    header('Content-Disposition: ' . $disposition . '; filename="' . $downloadName . '"');
    header('Content-Length: ' . filesize($filePath));
    header('Cache-Control: private, no-store, max-age=0');

    while (ob_get_level() > 0) {
        ob_end_clean();
    }

    readfile($filePath);
} catch (Exception $e) {
    error_log('Error downloading sales order: ' . $e->getMessage());
    http_response_code(500);
    exit('Failed to download sales order.');
} finally {
    if (isset($conn) && $conn instanceof mysqli) {
        $conn->close();
    }
}
exit;
