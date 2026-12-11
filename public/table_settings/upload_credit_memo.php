<?php
require_once (is_file(dirname(__DIR__) . '/backend/bootstrap/app.php') ? dirname(__DIR__) . '/backend/bootstrap/app.php' : dirname(__DIR__, 2) . '/backend/bootstrap/app.php');
ini_set('display_errors', 0);
error_reporting(0);

require_once MDASH_BACKEND_ROOT . '/access/auth_check.php';
require_once MDASH_BACKEND_ROOT . '/access/RoleGuard.php';
require_once MDASH_BACKEND_ROOT . '/access/CsrfGuard.php';
require_once MDASH_BACKEND_ROOT . '/access/UploadGuard.php';

require_role(\Mdash\Access\RoleGuard::ALL_ROLES);
header('Content-Type: application/json');

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    echo json_encode(['success' => false, 'message' => 'Invalid request method.']);
    exit;
}

verify_csrf_token();
include(MDASH_BACKEND_ROOT . '/database/connect.php');

use Smalot\PdfParser\Parser;

if (!class_exists(Parser::class)) {
    http_response_code(500);
    echo json_encode(['success' => false, 'message' => 'PDF parser dependency is not installed. Please run composer install in backend/.']);
    exit;
}

if (!isset($_FILES['credit_memo_pdf'])) {
    echo json_encode(['success' => false, 'message' => 'No PDF file was uploaded.']);
    exit;
}

$pdfCheck = mdash_validate_pdf_upload($_FILES['credit_memo_pdf'], 10 * 1024 * 1024);
if (!$pdfCheck['ok']) {
    echo json_encode(['success' => false, 'message' => $pdfCheck['error']]);
    exit;
}

if (empty($_POST['customer_name'])) {
    echo json_encode(['success' => false, 'message' => 'Pharmacy Name was not provided.']);
    exit;
}

$uploadDir = mdash_storage_path('credit_memos') . DIRECTORY_SEPARATOR;
if (!is_dir($uploadDir)) {
    mkdir($uploadDir, 0755, true);
}

$unique_filename = time() . '_' . bin2hex(random_bytes(6)) . '.pdf';
$targetPath = $uploadDir . $unique_filename;

if (!move_uploaded_file($_FILES['credit_memo_pdf']['tmp_name'], $targetPath)) {
    echo json_encode(['success' => false, 'message' => 'Failed to move uploaded file.']);
    exit;
}

try {
    $parser = new Parser();
    $pdf = $parser->parseFile($targetPath);
    $text = $pdf->getText();
    
    if (empty($text)) {
        echo json_encode(['success' => false, 'message' => 'Could not extract text from PDF.']);
        unlink($targetPath);
        exit;
    }
    
    // Log extracted text for debugging
    error_log("=== PDF TEXT ===\n" . $text . "\n=== END ===");
    
    $pharmacy_name = mb_substr(trim($_POST['customer_name']), 0, 255);
    
    // --- EXTRACT DATE ---
    $date_string = null;
    $date_patterns = [
        '/Date\s+Credit No\.\s+([\d\/]+)/i',
        '/Date\s*:?\s*([\d\/]+)/i',
        '/(\d{1,2}\/\d{1,2}\/\d{4})/'
    ];
    
    foreach ($date_patterns as $pattern) {
        if (preg_match($pattern, $text, $matches)) {
            $date_string = $matches[1];
            break;
        }
    }
    
    // --- EXTRACT CREDIT NO ---
    $creditNo = null;
    $credit_no_patterns = [
        '/Credit No\.\s+(\d+)/i',
        '/Date\s+Credit No\.\s+\d+\/\d+\/\d+\s+(\d+)/i',
        '/Credit\s*#?\s*:?\s*(\d{5,})/i'
    ];
    
    foreach ($credit_no_patterns as $pattern) {
        if (preg_match($pattern, $text, $matches)) {
            $creditNo = $matches[1];
            break;
        }
    }
    
    // --- EXTRACT BALANCE CREDIT (IMPROVED FOR YOUR PDF FORMAT) ---
    $balance_credit = null;
    
    // Strategy 1: Look for "Balance Credit" followed by amount
    if (preg_match('/Balance\s+Credit\s+\$?\s*(-?[\d\.,]+)/is', $text, $matches)) {
        $balance_credit = $matches[1];
        error_log("Found Balance Credit via Strategy 1: " . $balance_credit);
    }
    
    // Strategy 2: Look for the table structure (Total, Invoices, Balance Credit)
    if ($balance_credit === null) {
        if (preg_match('/Total\s+\$?\s*(-?[\d\.,]+).*?Invoices\s+\$?\s*(-?[\d\.,]+).*?Balance\s+Credit\s+\$?\s*(-?[\d\.,]+)/is', $text, $matches)) {
            $balance_credit = $matches[3];
            error_log("Found Balance Credit via Strategy 2: " . $balance_credit);
        }
    }
    
    // Strategy 3: Get all dollar amounts and find the one after "Balance Credit"
    if ($balance_credit === null) {
        $balance_pos = stripos($text, 'Balance Credit');
        if ($balance_pos !== false) {
            $text_after = substr($text, $balance_pos);
            // Look for the first dollar amount after "Balance Credit"
            if (preg_match('/\$\s*(-?[\d\.,]+)/i', $text_after, $matches)) {
                $balance_credit = $matches[1];
                error_log("Found Balance Credit via Strategy 3: " . $balance_credit);
            }
        }
    }
    
    // Strategy 4: Extract all dollar amounts and get the last one (usually the balance)
    if ($balance_credit === null) {
        if (preg_match_all('/\$\s*(-?[\d\.,]+)/i', $text, $matches)) {
            // Get the last amount (usually the balance credit)
            $amounts = $matches[1];
            if (count($amounts) > 0) {
                $balance_credit = end($amounts);
                error_log("Found Balance Credit via Strategy 4 (last amount): " . $balance_credit);
            }
        }
    }
    
    // --- VALIDATION ---
    if (!$date_string) {
        if (is_file($targetPath)) { @unlink($targetPath); }
        echo json_encode(['success' => false, 'message' => 'Could not parse Date from PDF.']);
        exit;
    }

    if (!$creditNo) {
        if (is_file($targetPath)) { @unlink($targetPath); }
        echo json_encode(['success' => false, 'message' => 'Could not parse Credit No. from PDF.']);
        exit;
    }

    if ($balance_credit === null) {
        if (is_file($targetPath)) { @unlink($targetPath); }
        echo json_encode(['success' => false, 'message' => 'Could not find Balance Credit amount in PDF. Please check the PDF format.']);
        exit;
    }
    
    // --- FORMAT DATA ---
    $date_object = DateTime::createFromFormat('m/d/Y', $date_string);
    $date_formatted = $date_object ? $date_object->format('Y-m-d') : date('Y-m-d');
    
    // Convert balance to float and store as absolute value (remove negative sign)
    $balance_numeric = abs(floatval(str_replace([',', '$', ' '], '', $balance_credit)));
    
    $uploaded_by = mb_substr((string)($_SESSION['full_name'] ?? $_SESSION['username'] ?? 'Unknown User'), 0, 255);
    $creditNo    = mb_substr((string)$creditNo, 0, 50);
    
    // --- INSERT INTO DATABASE ---
    // First, try to get customer_id from the pharmacy name
    $customer_id = null;
    $customer_stmt = $conn->prepare("SELECT customer_id FROM customer WHERE customer_name = ? LIMIT 1");
    $customer_stmt->bind_param("s", $pharmacy_name);
    $customer_stmt->execute();
    $customer_result = $customer_stmt->get_result();
    
    if ($customer_row = $customer_result->fetch_assoc()) {
        $customer_id = $customer_row['customer_id'];
    }
    $customer_stmt->close();
    
    // H5 Fix: Always supply customer_id (0 if unmatched) and IRfile = '' (both NOT NULL in SQL)
    \Mdash\Services\InvoiceSyncService::ensureAccountingSchema($conn);
    $customer_id_val = $customer_id ? (int)$customer_id : 0;
    $irFileEmpty = '';
    $reasonVal = mb_substr(trim((string)($_POST['reason'] ?? 'Damaged Items')) ?: 'Damaged Items', 0, 120);
    $notesVal = trim((string)($_POST['notes'] ?? ''));
    $hasExtCm = \Mdash\Database\Connection::columnExists($conn, 'credit_memo', 'remaining_credit');
    if ($hasExtCm) {
        $stmt = $conn->prepare("
            INSERT INTO credit_memo (customer_id, date, pharmacy_name, credit_no, balance_credit, applied_amount, remaining_credit, status, reason, notes, creditfile, uploaded_by, uploaded_at, IRfile)
            VALUES (?, ?, ?, ?, ?, 0.00, ?, 'Available', ?, ?, ?, ?, NOW(), ?)
        ");
        $stmt->bind_param('isssddsssss', $customer_id_val, $date_formatted, $pharmacy_name, $creditNo, $balance_numeric, $balance_numeric, $reasonVal, $notesVal, $unique_filename, $uploaded_by, $irFileEmpty);
    } else {
        $stmt = $conn->prepare("
            INSERT INTO credit_memo (customer_id, date, pharmacy_name, credit_no, balance_credit, creditfile, uploaded_by, uploaded_at, IRfile)
            VALUES (?, ?, ?, ?, ?, ?, ?, NOW(), ?)
        ");
        $stmt->bind_param('isssdsss', $customer_id_val, $date_formatted, $pharmacy_name, $creditNo, $balance_numeric, $unique_filename, $uploaded_by, $irFileEmpty);
    }

    if (!$stmt->execute()) {
        if (is_file($targetPath)) {
            @unlink($targetPath);
        }
        error_log('upload_credit_memo DB insert error: ' . $stmt->error);
        http_response_code(500);
        echo json_encode(['success' => false, 'message' => 'Failed to save credit memo record.']);
        $stmt->close();
        $conn->close();
        exit;
    }

    try {
        $current_user_id = (int)($_SESSION['user_id'] ?? 0);
        $notif_title = 'New Credit Memo Uploaded';
        $notif_message = "{$uploaded_by} uploaded credit memo #{$creditNo} for {$pharmacy_name}. Amount: \$" . number_format($balance_numeric, 2);
        $notif_link = '/access/receivable/credit_memo.php';
        $notif_type = 'credit_memo';

        $users_stmt = @$conn->prepare("SELECT emp_id FROM user WHERE emp_type IN ('ACCOUNTING', 'ADMIN_SALES') AND emp_id != ?");
        if ($users_stmt) {
            $users_stmt->bind_param('i', $current_user_id);
            $users_stmt->execute();
            $users_result = $users_stmt->get_result();

            while ($user = $users_result->fetch_assoc()) {
                $notif_stmt = @$conn->prepare("
                    INSERT INTO notifications (user_id, type, title, message, link, created_by, date)
                    VALUES (?, ?, ?, ?, ?, ?, NOW())
                ");
                if ($notif_stmt) {
                    $uid = (int)$user['emp_id'];
                    $notif_stmt->bind_param('isssss', $uid, $notif_type, $notif_title, $notif_message, $notif_link, $uploaded_by);
                    $notif_stmt->execute();
                    $notif_stmt->close();
                }
            }
            $users_stmt->close();
        }
    } catch (\Throwable $notifyErr) {
        error_log('upload_credit_memo notification warning: ' . $notifyErr->getMessage());
    }

    echo json_encode([
        'success' => true,
        'message' => "Credit Memo #{$creditNo} uploaded successfully! Amount: \$" . number_format($balance_numeric, 2)
    ]);
    $stmt->close();

} catch (Throwable $e) {
    error_log('Credit Memo Error: ' . $e->getMessage());
    if (isset($targetPath) && is_file($targetPath)) {
        @unlink($targetPath);
    }
    http_response_code(500);
    echo json_encode(['success' => false, 'message' => 'Failed to process credit memo PDF.']);
}

if (isset($conn) && $conn instanceof mysqli) {
    @$conn->close();
}