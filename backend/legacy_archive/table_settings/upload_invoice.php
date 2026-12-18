<?php
require_once (is_file(dirname(__DIR__) . '/backend/bootstrap/app.php') ? dirname(__DIR__) . '/backend/bootstrap/app.php' : dirname(__DIR__, 2) . '/backend/bootstrap/app.php');
ini_set('display_errors', 0);
error_reporting(0);

require_once MDASH_BACKEND_ROOT . '/access/auth_check.php';
require_once MDASH_BACKEND_ROOT . '/access/RoleGuard.php';
require_once MDASH_BACKEND_ROOT . '/access/CsrfGuard.php';
require_once MDASH_BACKEND_ROOT . '/access/UploadGuard.php';

require_role(\Mdash\Access\RoleGuard::ALL_ROLES);

ob_start();
header('Content-Type: application/json');

include(MDASH_BACKEND_ROOT . '/database/connect.php');
require_once MDASH_BACKEND_ROOT . '/services/AgingReportService.php';
agingSyncMysqlTimezone($conn);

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
if (strpos($ctype, 'application/octet-stream') === 0 && empty($_FILES['invoice_file'])) {
    $raw = file_get_contents('php://input');
    if ($raw === false || $raw === '') {
        json_fail('Empty upload body.', 400);
    }

    $stagingDir = mdash_storage_path('invoices') . DIRECTORY_SEPARATOR;
    if (!is_dir($stagingDir)) { @mkdir($stagingDir, 0755, true); }

    $tmpUpload = $stagingDir . '.stage_' . bin2hex(random_bytes(8));
    if (file_put_contents($tmpUpload, $raw) === false) {
        json_fail('Failed to stage uploaded file.', 500);
    }
    $GLOBALS['mdash_stage_file'] = $tmpUpload;

    $_FILES['invoice_file'] = [
        'name'     => $_GET['file_name'] ?? 'upload.bin',
        'type'     => $_GET['file_type'] ?? 'application/octet-stream',
        'tmp_name' => $tmpUpload,
        'error'    => UPLOAD_ERR_OK,
        'size'     => strlen($raw),
    ];
    // Promote query-string metadata to $_POST so the rest of the script sees it.
    foreach (['memberId', 'invstatus', 'status', 'other_status', 'assigned_to', 'notes'] as $k) {
        if (!isset($_POST[$k]) && isset($_GET[$k])) { $_POST[$k] = $_GET[$k]; }
    }
    $isStreamUpload = true;
    unset($raw);
}

// Path 2 (fallback): base64-encoded file in $_POST.
if (!empty($_POST['invoice_file_b64']) && empty($_FILES['invoice_file'])) {
    $decoded = base64_decode($_POST['invoice_file_b64'], true);

    if ($decoded === false || $decoded === '') {
        json_fail('Invalid uploaded file encoding.', 400);
    }

    $stagingDir = mdash_storage_path('invoices') . DIRECTORY_SEPARATOR;
    if (!is_dir($stagingDir)) { @mkdir($stagingDir, 0755, true); }

    $tmpUpload = $stagingDir . '.stage_' . bin2hex(random_bytes(8));
    if (file_put_contents($tmpUpload, $decoded) === false) {
        json_fail('Failed to stage uploaded file.', 500);
    }
    $GLOBALS['mdash_stage_file'] = $tmpUpload;

    $_FILES['invoice_file'] = [
        'name'     => $_POST['invoice_file_name'] ?? 'upload.bin',
        'type'     => $_POST['invoice_file_type'] ?? 'application/octet-stream',
        'tmp_name' => $tmpUpload,
        'error'    => UPLOAD_ERR_OK,
        'size'     => strlen($decoded),
    ];
    $isStreamUpload = true;
    unset($decoded);
}

// Keep legacy variable for compatibility further down.
$isB64Upload = $isStreamUpload;

if (!isset($_FILES['invoice_file']) || $_FILES['invoice_file']['error'] !== UPLOAD_ERR_OK) {
    $errorCode = $_FILES['invoice_file']['error'] ?? UPLOAD_ERR_NO_FILE;
    json_fail(upload_error_message($errorCode), 400);
}

$customerID = $_POST['memberId'] ?? null;
$statusRaw = trim($_POST['status'] ?? $_POST['invstatus'] ?? '');
$otherStatus = trim($_POST['other_status'] ?? '');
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

$canVerifyPaid = \Mdash\Access\RoleGuard::canVerifyInvoicePayment();

// Release the PHP session lock immediately so concurrent AJAX requests
// (e.g. uploading invoice and sales order at the same time, or polling
// endpoints like get_unread_count) are not serialized behind this upload.
$lockKey = '';
if (session_status() === PHP_SESSION_ACTIVE) {
    session_write_close();
}

$statusUpper = strtoupper($statusRaw);

if ($statusUpper === 'OTHER') {
    $status = $otherStatus !== '' ? strtoupper(substr($otherStatus, 0, 50)) : '';
} else {
    $allowedStatuses = [
        '',
        'N/A',
        'PAID',
        'DECLINE',
        'PENDING',
        'TO PROCESS',
        'PAST DUE',
        'WEBSITE',
        'PAYLINK',
        'UNPAID',
        'PARTIAL',
        'OVERDUE',
        'CANCELLED'
    ];

    $status = in_array($statusUpper, $allowedStatuses, true)
        ? $statusUpper
        : '';
}

if (\Mdash\Services\InvoiceSyncService::isTrackerPaidStatus($status) && !$canVerifyPaid) {
    json_fail('Only Accounting and Admin can upload or verify an invoice as Paid.', 403);
}

$file = $_FILES['invoice_file'];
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

$uploadDir = mdash_storage_path('invoices') . DIRECTORY_SEPARATOR;

if (!is_dir($uploadDir)) {
    if (!mkdir($uploadDir, 0755, true)) {
        clear_upload_lock($lockKey);
        json_fail('Failed to create upload directory.', 500);
    }
}

try {
    $newFileName = 'INV_' . bin2hex(random_bytes(16)) . '.' . $ext;
} catch (Throwable $e) {
    error_log("Invoice filename generation failed: " . $e->getMessage());
    clear_upload_lock($lockKey);
    json_fail('Server error while creating filename.', 500);
}

$targetPath = $uploadDir . $newFileName;

$moveOk = $isB64Upload
    ? @rename($file['tmp_name'], $targetPath)
    : @move_uploaded_file($file['tmp_name'], $targetPath);

if (!$moveOk) {
    // For base64 uploads tmp_name is a regular temp file, not an uploaded one.
    if ($isB64Upload && is_file($file['tmp_name'])) {
        @unlink($file['tmp_name']);
    }
    clear_upload_lock($lockKey);
    json_fail('Failed to move uploaded file.', 500);
}
$GLOBALS['mdash_stage_file'] = null;

$invoiceNumber = '';
$totalAmount = 0.00;
$invoiceDate = '';
$pharmacyName = '';
$parsedInvNo = false;
$parsedDate = false;
$parsedAmount = false;
$transactionStarted = false;

try {
    $hasCustTermsCols = agingCustomerHasTermsColumns($conn);
    $custSelect = $hasCustTermsCols
        ? 'customer_name, payment_terms_days, payment_terms_label'
        : 'customer_name';

    $stmtCustomer = $conn->prepare("
        SELECT {$custSelect}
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

    $customerResult = $stmtCustomer->get_result();
    $customerRow = $customerResult->fetch_assoc();

    $stmtCustomer->close();

    if (!$customerRow) {
        if (is_file($targetPath)) {
            unlink($targetPath);
        }

        clear_upload_lock($lockKey);
        json_fail('Customer not found.', 404);
    }

    $pharmacyName  = mb_substr(trim((string)$customerRow['customer_name']), 0, 255);
    $termsInfo = agingNormalizeTerms(
        $customerRow['payment_terms_label'] ?? null,
        $customerRow['payment_terms_days'] ?? null
    );
    $termsDaysApplied = (int)$termsInfo['days'];
    $termsLabelApplied = (string)$termsInfo['label'];

    if ($ext === 'pdf' && class_exists('\Smalot\PdfParser\Parser')) {
        try {
            $parser = new \Smalot\PdfParser\Parser();
            $pdf = $parser->parseFile($targetPath);
            $text = $pdf->getText();

            if (preg_match('/CINV[-\s]*(\d{1,20})/i', $text, $invMatch)) {
                $invoiceNumber = agingNormalizeInvoiceNo('CINV-' . $invMatch[1]);
                $parsedInvNo = ($invoiceNumber !== '');
            } elseif (preg_match('/#?\s*(CINV[-\s]*\d{1,20})/i', $text, $invMatch)) {
                $invoiceNumber = agingNormalizeInvoiceNo($invMatch[1]);
                $parsedInvNo = ($invoiceNumber !== '');
            } elseif (preg_match('/Invoice\s*#?\s*[:\-]?\s*([A-Z0-9\-]{1,30})/i', $text, $invMatch)) {
                $normCandidate = agingNormalizeInvoiceNo($invMatch[1]);
                if ($normCandidate !== '') {
                    $invoiceNumber = $normCandidate;
                    $parsedInvNo = true;
                }
            }

            $tzEastern = new DateTimeZone(AGING_TIMEZONE);
            $rawDateCandidate = null;
            if (preg_match('/CINV[-\s]*\d+\s*\n?\s*(\d{1,2}\/\d{1,2}\/\d{4})/i', $text, $dateMatch)) {
                $rawDateCandidate = $dateMatch[1];
            } elseif (preg_match('/(\d{1,2}\/\d{1,2}\/\d{4})/', substr($text, 0, 500), $dateMatch)) {
                $rawDateCandidate = $dateMatch[1];
            }
            if ($rawDateCandidate !== null) {
                foreach (['!n/j/Y', '!m/d/Y'] as $dFmt) {
                    $dateObj = DateTimeImmutable::createFromFormat($dFmt, trim($rawDateCandidate), $tzEastern);
                    if ($dateObj && agingParseDate($dateObj->format('Y-m-d')) !== null) {
                        $invoiceDate = $dateObj->format('Y-m-d');
                        $parsedDate = true;
                        break;
                    }
                }
            }

            if (preg_match('/Total\s*[:\-]?\s*\$?([\d,]+\.?\d{0,2})/i', $text, $totalMatch)) {
                $totalAmount = round((float)str_replace(',', '', $totalMatch[1]), 2);
                if ($totalAmount > 0) {
                    $parsedAmount = true;
                }
            } elseif (preg_match('/Amount\s*Due\s*[:\-]?\s*\$?([\d,]+\.?\d{0,2})/i', $text, $totalMatch)) {
                $totalAmount = round((float)str_replace(',', '', $totalMatch[1]), 2);
                if ($totalAmount > 0) {
                    $parsedAmount = true;
                }
            } elseif (preg_match('/Balance\s*[:\-]?\s*\$?([\d,]+\.?\d{0,2})/i', $text, $totalMatch)) {
                $totalAmount = round((float)str_replace(',', '', $totalMatch[1]), 2);
                if ($totalAmount > 0) {
                    $parsedAmount = true;
                }
            }
        } catch (Throwable $e) {
            error_log('Invoice PDF parsing error: ' . $e->getMessage());
        }
    }

    // Duplicate guard: skip duplicate non-PENDING invoice without modifying existing row
    if ($parsedInvNo && agingNormalizeInvoiceNo($invoiceNumber) !== '') {
        $existingDup = agingFindDuplicateInvoice($conn, $customerID, $pharmacyName, $invoiceNumber);
        if ($existingDup !== null) {
            if (is_file($targetPath)) {
                @unlink($targetPath);
            }
            clear_upload_lock($lockKey);
            json_fail("Invoice already exists: {$invoiceNumber} for {$pharmacyName} was skipped.", 409);
        }
    }

    // Flag uploads where pharmacy name, invoice #, amount, or date could not be extracted (no silent defaults)
    $reviewReasons = [];
    if (agingNormalizePharmacyName($pharmacyName) === '') {
        $reviewReasons[] = 'Unreadable pharmacy name';
    }
    if (!$parsedInvNo || agingNormalizeInvoiceNo($invoiceNumber) === '') {
        $reviewReasons[] = 'Unreadable invoice number';
    }
    if (!$parsedAmount || $totalAmount <= 0) {
        $reviewReasons[] = 'Unreadable or $0.00 invoice amount';
    }
    if (!$parsedDate || agingParseDate($invoiceDate) === null) {
        $reviewReasons[] = 'Unreadable invoice date';
    }
    $needsReview = empty($reviewReasons) ? 0 : 1;
    $reviewReasonStr = empty($reviewReasons) ? null : mb_substr(implode('; ', $reviewReasons), 0, 255);

    $dbInvoiceNumber = $parsedInvNo ? mb_substr($invoiceNumber, 0, 50) : 'PENDING';
    $dbInvoiceDate   = ($parsedDate && agingParseDate($invoiceDate) !== null) ? $invoiceDate : null;
    $dbPharmacyName  = agingNormalizePharmacyName($pharmacyName) !== '' ? $pharmacyName : 'PENDING';
    $dueDate         = ($parsedDate && agingParseDate($invoiceDate) !== null)
        ? agingComputeDueDate($invoiceDate, $termsDaysApplied)
        : null;

    $conn->begin_transaction();
    $transactionStarted = true;

    $stmt1 = $conn->prepare("
        INSERT INTO invoice 
            (customerID, invoice_no, status, assigned_to, notes, invoice_file)
        VALUES 
            (?, ?, ?, ?, ?, ?)
    ");

    if (!$stmt1) {
        throw new Exception('Prepare failed invoice: ' . $conn->error);
    }

    $stmt1->bind_param('isssss', $customerID, $dbInvoiceNumber, $status, $assigned_to, $notes, $newFileName);

    if (!$stmt1->execute()) {
        throw new Exception('Execute failed invoice: ' . $stmt1->error);
    }

    $invoice_id = $stmt1->insert_id;
    $stmt1->close();

    $delivery_status = '';
    $hasReviewCols = agingTrackerHasReviewColumns($conn);
    $hasTermsCols  = agingTrackerHasTermsColumns($conn);

    if ($hasReviewCols && $hasTermsCols) {
        $stmt2 = $conn->prepare("
            INSERT INTO mgp_maintracker 
                (customerID, date, account_name, inv_no, total_amount, payment_status, delivery_status, notes, uploaded_by, needs_review, review_reason, terms_days_applied, terms_label_applied, due_date)
            VALUES 
                (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
        ");
    } elseif ($hasReviewCols) {
        $stmt2 = $conn->prepare("
            INSERT INTO mgp_maintracker 
                (customerID, date, account_name, inv_no, total_amount, payment_status, delivery_status, notes, uploaded_by, needs_review, review_reason)
            VALUES 
                (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
        ");
    } else {
        $stmt2 = $conn->prepare("
            INSERT INTO mgp_maintracker 
                (customerID, date, account_name, inv_no, total_amount, payment_status, delivery_status, notes, uploaded_by)
            VALUES 
                (?, ?, ?, ?, ?, ?, ?, ?, ?)
        ");
    }

    if (!$stmt2) {
        throw new Exception('Prepare failed tracker: ' . $conn->error);
    }

    if ($hasReviewCols && $hasTermsCols) {
        $stmt2->bind_param(
            'isssdssssisiss',
            $customerID,
            $dbInvoiceDate,
            $dbPharmacyName,
            $dbInvoiceNumber,
            $totalAmount,
            $status,
            $delivery_status,
            $notes,
            $assigned_to,
            $needsReview,
            $reviewReasonStr,
            $termsDaysApplied,
            $termsLabelApplied,
            $dueDate
        );
    } elseif ($hasReviewCols) {
        $stmt2->bind_param(
            'isssdssssis',
            $customerID,
            $dbInvoiceDate,
            $dbPharmacyName,
            $dbInvoiceNumber,
            $totalAmount,
            $status,
            $delivery_status,
            $notes,
            $assigned_to,
            $needsReview,
            $reviewReasonStr
        );
    } else {
        $stmt2->bind_param(
            'isssdssss',
            $customerID,
            $dbInvoiceDate,
            $dbPharmacyName,
            $dbInvoiceNumber,
            $totalAmount,
            $status,
            $delivery_status,
            $notes,
            $assigned_to
        );
    }

    if (!$stmt2->execute()) {
        throw new Exception('Execute failed tracker: ' . $stmt2->error);
    }

    $tracker_id = $stmt2->insert_id;
    $stmt2->close();

    $logDescription = "{$actor} uploaded invoice {$dbInvoiceNumber} for {$dbPharmacyName}. File: {$newFileName}.";

    $logStmt = $conn->prepare("INSERT INTO log_entries (date, description) VALUES (NOW(), ?)");
    if ($logStmt) {
        $logStmt->bind_param("s", $logDescription);
        $logStmt->execute();
        $logStmt->close();
    }

    $conn->commit();
    $transactionStarted = false;

    $prepaymentsApplied = [];
    if ($needsReview === 0 && $dueDate !== null) {
        $prepaymentsApplied = agingAutoApplyPrepaymentsForInvoice(
            $conn,
            $tracker_id,
            $customerID,
            $dbPharmacyName,
            $dbInvoiceNumber,
            $dbInvoiceDate,
            $dueDate
        );
    }

    if (!empty($tracker_id)) {
        try {
            \Mdash\Services\InvoiceSyncService::syncTrackerRowToErp($conn, (int)$tracker_id);
        } catch (\Throwable $syncErr) {
            error_log('upload_invoice ERP sync skipped: ' . $syncErr->getMessage());
        }
    }

    $notif_title = "New Invoice Uploaded";
    $notif_message = "{$assigned_to} uploaded invoice {$dbInvoiceNumber} for {$dbPharmacyName}. Amount: $" . number_format($totalAmount, 2);
    $notif_link = "/access/receivable/mgp_maintracker.php";
    $notif_type = "invoice";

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
        'message' => 'Invoice uploaded successfully.',
        'invoice_id' => $invoice_id,
        'tracker_id' => $tracker_id,
        'extracted_data' => [
            'invoice_number' => $parsedInvNo ? $dbInvoiceNumber : null,
            'pharmacy_name' => $dbPharmacyName,
            'total_amount' => number_format($totalAmount, 2),
            'invoice_date' => $parsedDate ? $dbInvoiceDate : null,
            'due_date' => $dueDate,
            'terms_days_applied' => $termsDaysApplied,
            'terms_label_applied' => $termsLabelApplied,
            'prepayment_applied' => !empty($prepaymentsApplied),
            'prepayment_count' => count($prepaymentsApplied),
            'status' => $status,
            'pdf_parsed' => ($parsedInvNo && $parsedDate && $parsedAmount),
            'needs_review' => (bool)$needsReview,
            'review_reason' => $reviewReasonStr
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

    error_log('Invoice upload error: ' . $e->getMessage());

    // Persist a record of the failure for admin visibility
    if (isset($conn) && $conn instanceof mysqli) {
        $failDesc = mb_substr(
            ($actor ?? 'Unknown') . ' failed to upload invoice for customerID ' . ($customerID ?? '?') . ': ' . $e->getMessage(),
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
    if (ob_get_level() > 0) {
        ob_clean();
    }
    echo json_encode(['success' => false, 'message' => 'Server error while uploading invoice.']);
    exit;
} finally {
    if (isset($conn) && $conn instanceof mysqli) {
        @$conn->close();
    }
}