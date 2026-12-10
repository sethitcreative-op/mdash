<?php
require_once (is_file(dirname(__DIR__) . '/backend/bootstrap/app.php') ? dirname(__DIR__) . '/backend/bootstrap/app.php' : dirname(__DIR__, 2) . '/backend/bootstrap/app.php');
ini_set('display_errors', 0);
error_reporting(0);

require_once MDASH_BACKEND_ROOT . '/access/auth_check.php';
require_once MDASH_BACKEND_ROOT . '/access/RoleGuard.php';
require_once MDASH_BACKEND_ROOT . '/access/CsrfGuard.php';
require_once MDASH_BACKEND_ROOT . '/access/UploadGuard.php';

require_role(['ACCOUNTING', 'ADMIN', 'EMPLOYEE']);

ob_start();
header('Content-Type: application/json');

include(MDASH_BACKEND_ROOT . '/database/connect.php');

$autoloadPath = MDASH_VENDOR_AUTOLOAD;

if (file_exists($autoloadPath)) {
    require_once $autoloadPath;
}

$GLOBALS['mdash_stage_file'] = null;
register_shutdown_function(function () {
    $stage = $GLOBALS['mdash_stage_file'] ?? null;
    if (is_string($stage) && $stage !== '' && is_file($stage)) {
        @unlink($stage);
    }
});

function cleanup_staged_file() {
    $stage = $GLOBALS['mdash_stage_file'] ?? null;
    if (is_string($stage) && $stage !== '' && is_file($stage)) {
        @unlink($stage);
    }
    $GLOBALS['mdash_stage_file'] = null;
}

function json_fail($message, $statusCode = 400) {
    cleanup_staged_file();
    http_response_code($statusCode);
    if (ob_get_level() > 0) {
        ob_clean();
    }
    echo json_encode([
        'success' => false,
        'message' => $message
    ]);
    exit;
}

function upload_error_message($errorCode) {
    switch ($errorCode) {
        case UPLOAD_ERR_INI_SIZE:
        case UPLOAD_ERR_FORM_SIZE:
            return 'Uploaded file is too large.';
        case UPLOAD_ERR_PARTIAL:
            return 'File upload was only partially completed. Please try again.';
        case UPLOAD_ERR_NO_FILE:
            return 'No file was uploaded.';
        case UPLOAD_ERR_NO_TMP_DIR:
            return 'Server upload temp directory is missing.';
        case UPLOAD_ERR_CANT_WRITE:
            return 'Server failed to write uploaded file.';
        case UPLOAD_ERR_EXTENSION:
            return 'Upload was blocked by a server extension.';
        default:
            return 'No valid file uploaded.';
    }
}

function clear_upload_lock($lockKey) {
    if ($lockKey === '') {
        return;
    }

    if (session_status() !== PHP_SESSION_ACTIVE) {
        @session_start();
    }

    unset($_SESSION[$lockKey]);
    session_write_close();
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    json_fail('Invalid request method.', 405);
}

verify_csrf_token();

// Track whether the upload was streamed (CDN-friendly path) so we can
// use rename() instead of move_uploaded_file() further down.
$isStreamUpload = false;

// Path 1 (preferred): raw binary body via Content-Type: application/octet-stream,
// metadata in $_GET. Smallest, most CDN-friendly POST.
$ctype = strtolower($_SERVER['CONTENT_TYPE'] ?? '');
if (strpos($ctype, 'application/octet-stream') === 0 && empty($_FILES['order_file'])) {
    $raw = file_get_contents('php://input');
    if ($raw === false || $raw === '') {
        json_fail('Empty upload body.', 400);
    }

    $stagingDir = mdash_storage_path('sales_orders') . DIRECTORY_SEPARATOR;
    if (!is_dir($stagingDir)) { @mkdir($stagingDir, 0755, true); }

    $tmpUpload = $stagingDir . '.stage_' . bin2hex(random_bytes(8));
    if (file_put_contents($tmpUpload, $raw) === false) {
        json_fail('Failed to stage uploaded file.', 500);
    }
    $GLOBALS['mdash_stage_file'] = $tmpUpload;

    $_FILES['order_file'] = [
        'name'     => $_GET['file_name'] ?? 'upload.bin',
        'type'     => $_GET['file_type'] ?? 'application/octet-stream',
        'tmp_name' => $tmpUpload,
        'error'    => UPLOAD_ERR_OK,
        'size'     => strlen($raw),
    ];
    foreach (['memberId', 'assigned_to', 'notes'] as $k) {
        if (!isset($_POST[$k]) && isset($_GET[$k])) { $_POST[$k] = $_GET[$k]; }
    }
    $isStreamUpload = true;
    unset($raw);
}

// Path 2 (fallback): base64-encoded file in $_POST.
if (!empty($_POST['order_file_b64']) && empty($_FILES['order_file'])) {
    $decoded = base64_decode($_POST['order_file_b64'], true);

    if ($decoded === false || $decoded === '') {
        json_fail('Invalid uploaded file encoding.', 400);
    }

    $stagingDir = mdash_storage_path('sales_orders') . DIRECTORY_SEPARATOR;
    if (!is_dir($stagingDir)) { @mkdir($stagingDir, 0755, true); }

    $tmpUpload = $stagingDir . '.stage_' . bin2hex(random_bytes(8));
    if (file_put_contents($tmpUpload, $decoded) === false) {
        json_fail('Failed to stage uploaded file.', 500);
    }
    $GLOBALS['mdash_stage_file'] = $tmpUpload;

    $_FILES['order_file'] = [
        'name'     => $_POST['order_file_name'] ?? 'upload.bin',
        'type'     => $_POST['order_file_type'] ?? 'application/octet-stream',
        'tmp_name' => $tmpUpload,
        'error'    => UPLOAD_ERR_OK,
        'size'     => strlen($decoded),
    ];
    $isStreamUpload = true;
    unset($decoded);
}

$isB64Upload = $isStreamUpload;

if (!isset($_FILES['order_file']) || $_FILES['order_file']['error'] !== UPLOAD_ERR_OK) {
    $errorCode = $_FILES['order_file']['error'] ?? UPLOAD_ERR_NO_FILE;
    json_fail(upload_error_message($errorCode), 400);
}

$customerID = $_POST['memberId'] ?? null;
$assigned_to = trim($_POST['assigned_to'] ?? ($_SESSION['full_name'] ?? $_SESSION['username'] ?? 'Unknown User'));
$notes = trim($_POST['notes'] ?? '');

if (!$customerID || !ctype_digit((string)$customerID)) {
    json_fail('Invalid customer ID.', 400);
}

$customerID = (int)$customerID;

// Cap string fields to fit VARCHAR(255) and avoid strict-mode insert failures
$assigned_to = mb_substr($assigned_to, 0, 255);
$notes       = mb_substr($notes, 0, 255);

$currentUserId = (int)($_SESSION['user_id'] ?? 0);
$actor = $_SESSION['full_name'] ?? $_SESSION['username'] ?? 'Unknown User';

// Release the PHP session lock immediately so concurrent AJAX requests
// (e.g. uploading invoice and sales order at the same time, or polling
// endpoints like get_unread_count) are not serialized behind this upload.
$lockKey = '';
if (session_status() === PHP_SESSION_ACTIVE) {
    session_write_close();
}

$file = $_FILES['order_file'];
$maxSize = 10 * 1024 * 1024;

if ((int)$file['size'] <= 0) {
    clear_upload_lock($lockKey);
    json_fail('Uploaded file is empty.', 400);
}

if ((int)$file['size'] > $maxSize) {
    clear_upload_lock($lockKey);
    json_fail('File is too large. Maximum 10MB allowed.', 400);
}

$finfo = finfo_open(FILEINFO_MIME_TYPE);

if (!$finfo) {
    clear_upload_lock($lockKey);
    json_fail('Could not validate uploaded file.', 500);
}

$mimeType = finfo_file($finfo, $file['tmp_name']);
finfo_close($finfo);

$allowedMimes = [
    'application/pdf' => 'pdf',
    'image/jpeg' => 'jpg',
    'image/png' => 'png'
];

if (!isset($allowedMimes[$mimeType])) {
    clear_upload_lock($lockKey);
    json_fail('Invalid file type. Only PDF, JPG, JPEG, and PNG are allowed.', 400);
}

$ext = $allowedMimes[$mimeType];

if ($ext === 'pdf') {
    $fh = @fopen($file['tmp_name'], 'rb');
    $headerBytes = $fh ? fread($fh, 5) : '';
    if ($fh) {
        fclose($fh);
    }
    if ($headerBytes !== '%PDF-') {
        clear_upload_lock($lockKey);
        json_fail('Uploaded PDF file is corrupted or invalid.', 400);
    }
} else {
    $imgInfo = @getimagesize($file['tmp_name']);
    if ($imgInfo === false) {
        clear_upload_lock($lockKey);
        json_fail('Uploaded image file is corrupted or invalid.', 400);
    }
}

$uploadDir = mdash_storage_path('sales_orders') . DIRECTORY_SEPARATOR;

if (!is_dir($uploadDir)) {
    if (!mkdir($uploadDir, 0755, true)) {
        clear_upload_lock($lockKey);
        json_fail('Failed to create upload directory.', 500);
    }
}

try {
    $safeFileName = 'SO_' . bin2hex(random_bytes(16)) . '.' . $ext;
} catch (Throwable $e) {
    error_log("Sales order filename generation failed: " . $e->getMessage());
    clear_upload_lock($lockKey);
    json_fail('Server error while creating filename.', 500);
}

$targetPath = $uploadDir . $safeFileName;

$moveOk = $isB64Upload
    ? @rename($file['tmp_name'], $targetPath)
    : @move_uploaded_file($file['tmp_name'], $targetPath);

if (!$moveOk) {
    if ($isB64Upload && is_file($file['tmp_name'])) {
        @unlink($file['tmp_name']);
    }
    clear_upload_lock($lockKey);
    json_fail('Failed to move uploaded file.', 500);
}
$GLOBALS['mdash_stage_file'] = null;

$orderNumber = 'PENDING';
$totalAmount = 0.00;
$pharmacyName = 'PENDING';
$salesDate = date('Y-m-d');
$transactionStarted = false;

try {
    if ($ext === 'pdf' && class_exists('\Smalot\PdfParser\Parser')) {
        try {
            $parser = new \Smalot\PdfParser\Parser();
            $pdf = $parser->parseFile($targetPath);
            $text = $pdf->getText();

            // Cap captured tokens to 30 chars to avoid grabbing surrounding text
            $orderPatterns = [
                '/Sales\s+Order\s*#?\s*[:\-]?\s*([A-Z0-9\-]{1,30})/i',
                '/SO[-#\s]*(\d{4,15})/i',
                '/Order\s*#?\s*[:\-]?\s*([A-Z0-9\-]{1,30})/i',
                '/S\.?O\.?\s*#?\s*[:\-]?\s*([A-Z0-9\-]{1,30})/i',
                '/PO\s*#?\s*[:\-]?\s*([A-Z0-9\-]{1,30})/i',
                '/Purchase\s+Order\s*#?\s*[:\-]?\s*([A-Z0-9\-]{1,30})/i'
            ];

            foreach ($orderPatterns as $pattern) {
                if (preg_match($pattern, $text, $match)) {
                    $orderNumber = trim($match[1]);
                    if (preg_match('/^\d+$/', $orderNumber)) {
                        $orderNumber = 'SO-' . $orderNumber;
                    }
                    break;
                }
            }

            $datePatterns = [
                '/Date[:\s]+(\d{1,2}\/\d{1,2}\/\d{4})/i',
                '/Order\s+Date[:\s]+(\d{1,2}\/\d{1,2}\/\d{4})/i',
                '/(\d{1,2}\/\d{1,2}\/\d{4})/',
                '/(\d{4}-\d{2}-\d{2})/',
                '/(\d{2}-\d{2}-\d{4})/'
            ];

            foreach ($datePatterns as $pattern) {
                if (preg_match($pattern, substr($text, 0, 1000), $dateMatch)) {
                    $dateStr = $dateMatch[1];
                    $dateFormats = ['m/d/Y', 'Y-m-d', 'd-m-Y', 'm-d-Y'];

                    foreach ($dateFormats as $format) {
                        $dateObj = DateTime::createFromFormat($format, $dateStr);
                        if ($dateObj) {
                            $salesDate = $dateObj->format('Y-m-d');
                            break 2;
                        }
                    }
                }
            }

            $amountPatterns = [
                '/Grand\s+Total\s*[:\-]?\s*\$?\s*([\d,]+\.?\d{0,2})/i',
                '/Order\s+Total\s*[:\-]?\s*\$?\s*([\d,]+\.?\d{0,2})/i',
                '/Total\s*[:\-]?\s*\$?\s*([\d,]+\.?\d{0,2})/i',
                '/Amount\s*[:\-]?\s*\$?\s*([\d,]+\.?\d{0,2})/i'
            ];

            $lastSection = substr($text, (int)(strlen($text) * 0.7));

            foreach ($amountPatterns as $pattern) {
                if (preg_match($pattern, $lastSection, $totalMatch)) {
                    $totalAmount = (float)str_replace(',', '', $totalMatch[1]);
                    break;
                }
            }

            if ($totalAmount <= 0.0) {
                foreach ($amountPatterns as $pattern) {
                    if (preg_match($pattern, $text, $totalMatch)) {
                        $totalAmount = (float)str_replace(',', '', $totalMatch[1]);
                        break;
                    }
                }
            }
        } catch (Throwable $e) {
            error_log('Sales order PDF parsing error: ' . $e->getMessage());
        }
    }

    $stmtCustomer = $conn->prepare("
        SELECT customer_name 
        FROM customer 
        WHERE customer_id = ?
          AND (is_deleted = 0 OR is_deleted IS NULL)
        LIMIT 1
    ");

    if (!$stmtCustomer) {
        throw new Exception("Customer lookup prepare failed: " . $conn->error);
    }

    $stmtCustomer->bind_param('i', $customerID);
    $stmtCustomer->execute();

    $customerRow = $stmtCustomer->get_result()->fetch_assoc();
    $stmtCustomer->close();

    if (!$customerRow) {
        if (is_file($targetPath)) {
            unlink($targetPath);
        }

        clear_upload_lock($lockKey);
        json_fail('Customer not found.', 404);
    }

    $pharmacyName = mb_substr((string)$customerRow['customer_name'], 0, 255);
    $orderNumber  = mb_substr((string)$orderNumber, 0, 50);

    $conn->begin_transaction();
    $transactionStarted = true;

    $stmt = $conn->prepare("
        INSERT INTO sales_order 
            (customerID, account_name, order_no, order_file, assigned_to, total_amount, notes, sales_date)
        VALUES 
            (?, ?, ?, ?, ?, ?, ?, ?)
    ");

    if (!$stmt) {
        throw new Exception('Prepare failed: ' . $conn->error);
    }

    $stmt->bind_param(
        'issssdss',
        $customerID,
        $pharmacyName,
        $orderNumber,
        $safeFileName,
        $assigned_to,
        $totalAmount,
        $notes,
        $salesDate
    );

    if (!$stmt->execute()) {
        throw new Exception('Execute failed: ' . $stmt->error);
    }

    $order_id = $stmt->insert_id;
    $stmt->close();

    $logDescription = "{$actor} uploaded sales order {$orderNumber} for {$pharmacyName}. File: {$safeFileName}.";

    $logStmt = $conn->prepare("INSERT INTO log_entries (date, description) VALUES (NOW(), ?)");
    if ($logStmt) {
        $logStmt->bind_param("s", $logDescription);
        $logStmt->execute();
        $logStmt->close();
    }

    $conn->commit();
    $transactionStarted = false;

    $notif_title = "New Sales Order Uploaded";
    $notif_message = "{$assigned_to} uploaded sales order {$orderNumber} for {$pharmacyName}. Amount: $" . number_format($totalAmount, 2);
    $notif_link = "/access/operations/customer.php";
    $notif_type = "sales_order";

    $users_stmt = $conn->prepare("SELECT emp_id FROM user WHERE emp_type = 'ACCOUNTING' AND emp_id != ?");
    if ($users_stmt) {
        $users_stmt->bind_param('i', $currentUserId);
        $users_stmt->execute();
        $users_result = $users_stmt->get_result();

        while ($user = $users_result->fetch_assoc()) {
            $notif_stmt = $conn->prepare("
                INSERT INTO notifications 
                    (user_id, type, title, message, link, created_by, date) 
                VALUES 
                    (?, ?, ?, ?, ?, ?, NOW())
            ");

            if ($notif_stmt) {
                $notif_stmt->bind_param('isssss', $user['emp_id'], $notif_type, $notif_title, $notif_message, $notif_link, $assigned_to);
                $notif_stmt->execute();
                $notif_stmt->close();
            }
        }

        $users_stmt->close();
    }

    clear_upload_lock($lockKey);

    if (ob_get_level() > 0) {
        ob_clean();
    }
    echo json_encode([
        'success' => true,
        'message' => 'Sales order uploaded successfully.',
        'order_id' => $order_id,
        'extracted_data' => [
            'order_number' => $orderNumber,
            'pharmacy_name' => $pharmacyName,
            'total_amount' => number_format($totalAmount, 2),
            'sales_date' => $salesDate,
            'filename' => $safeFileName,
            'pdf_parsed' => ($orderNumber !== 'PENDING')
        ]
    ]);
    exit;
} catch (Throwable $e) {
    if ($transactionStarted && isset($conn)) {
        $conn->rollback();
    }

    if (isset($targetPath) && is_file($targetPath)) {
        unlink($targetPath);
    }

    clear_upload_lock($lockKey);

    error_log('Sales order upload error: ' . $e->getMessage());

    // Persist a record of the failure for admin visibility
    if (isset($conn) && $conn instanceof mysqli) {
        $failDesc = mb_substr(
            ($actor ?? 'Unknown') . ' failed to upload sales order for customerID ' . ($customerID ?? '?') . ': ' . $e->getMessage(),
            0,
            255
        );
        if ($failStmt = @$conn->prepare("INSERT INTO log_entries (date, description) VALUES (NOW(), ?)")) {
            $failStmt->bind_param('s', $failDesc);
            @$failStmt->execute();
            $failStmt->close();
        }
        $conn->close();
    }

    http_response_code(500);
    echo json_encode(['success' => false, 'message' => 'Server error while uploading sales order.']);
    exit;
} finally {
    if (isset($conn) && $conn instanceof mysqli) {
        @$conn->close();
    }
}