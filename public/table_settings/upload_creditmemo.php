<?php
require_once (is_file(dirname(__DIR__) . '/backend/bootstrap/app.php') ? dirname(__DIR__) . '/backend/bootstrap/app.php' : dirname(__DIR__, 2) . '/backend/bootstrap/app.php');
error_reporting(0);
ini_set('display_errors', 0);

require_once MDASH_BACKEND_ROOT . '/access/auth_check.php';
require_once MDASH_BACKEND_ROOT . '/access/RoleGuard.php';
require_once MDASH_BACKEND_ROOT . '/access/CsrfGuard.php';
require_once MDASH_BACKEND_ROOT . '/access/UploadGuard.php';

require_role(\Mdash\Access\RoleGuard::ALL_ROLES);
header('Content-Type: application/json');

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    echo json_encode(['success' => false, 'message' => 'Invalid request method']);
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

if (empty($_POST['customer_id'])) {
    echo json_encode(['success' => false, 'message' => 'Please select a pharmacy']);
    exit;
}

if (!isset($_FILES['credit_memo_pdf'])) {
    echo json_encode(['success' => false, 'message' => 'Please upload a valid PDF file']);
    exit;
}

$pdfCheck = mdash_validate_pdf_upload($_FILES['credit_memo_pdf'], 10 * 1024 * 1024);
if (!$pdfCheck['ok']) {
    echo json_encode(['success' => false, 'message' => $pdfCheck['error']]);
    exit;
}

$customer_id = intval($_POST['customer_id']);
$file = $_FILES['credit_memo_pdf'];

// ✅ Get pharmacy name
$stmt = $conn->prepare("SELECT customer_name FROM customer WHERE customer_id = ?");
$stmt->bind_param('i', $customer_id);
$stmt->execute();
$result = $stmt->get_result();
if ($result->num_rows === 0) {
    echo json_encode(['success' => false, 'message' => 'Invalid pharmacy selected']);
    exit;
}
$pharmacy_name = $result->fetch_assoc()['customer_name'];

// ✅ Upload directory
$upload_dir = mdash_storage_path('credit_memos') . DIRECTORY_SEPARATOR;
if (!file_exists($upload_dir)) mkdir($upload_dir, 0755, true);

// ✅ Save uploaded file
$unique_filename = 'CM_' . $customer_id . '_' . time() . '_' . uniqid() . '.pdf';
$file_path = $upload_dir . $unique_filename;
$relative_path = '/uploads/credit_memos/' . $unique_filename;

if (!move_uploaded_file($file['tmp_name'], $file_path)) {
    echo json_encode(['success' => false, 'message' => 'Failed to save uploaded file']);
    exit;
}

// ✅ Extract data from PDF using Smalot
try {
    $parser = new Parser();
    $pdf = $parser->parseFile($file_path);
    $text = $pdf->getText();
    
    // DEBUG: Log the extracted text (uncomment to see what's being extracted)
    error_log("=== PDF TEXT EXTRACT ===\n" . $text . "\n=== END PDF TEXT ===");

    // ✅ Extract Date (supports various formats)
    $date = null;
    $date_patterns = [
        '/Date\s*[\r\n]+\s*(\d{2}\/\d{2}\/\d{4})/',  // "Date" label followed by newline then date
        '/(\d{2}\/\d{2}\/\d{4})/',                    // MM/DD/YYYY
        '/(\d{4}-\d{2}-\d{2})/',                      // YYYY-MM-DD
        '/(\d{2}-\d{2}-\d{4})/',                      // MM-DD-YYYY
    ];
    foreach ($date_patterns as $pattern) {
        if (preg_match($pattern, $text, $m)) {
            $date = date('Y-m-d', strtotime($m[1]));
            error_log("Date extracted: " . $date);
            break;
        }
    }
    if (!$date) $date = date('Y-m-d'); // fallback

    // ✅ Extract Credit No - IMPROVED PATTERNS
    $credit_no = null;
    $credit_patterns = [
        '/Credit\s*No\.?\s*[\r\n\s]+(\d{6,})/i',              // "Credit No." followed by whitespace/newline then 6+ digit number
        '/Credit\s*No\.?\s*[:\s]+([\dA-Z\-]+)/i',             // "Credit No." followed by colon/space then alphanumeric
        '/Credit\s*(?:Memo)?\s*#?\s*[:\s]*(\d{6,})/i',        // "Credit Memo" or "Credit" with optional # and 6+ digits
        '/(?:CM|Credit)\s*#?\s*[:\-\s]*([\dA-Z\-]{5,})/i',    // CM or Credit with # and 5+ characters
    ];
    foreach ($credit_patterns as $pattern) {
        if (preg_match($pattern, $text, $m)) {
            $credit_no = trim($m[1]);
            error_log("Credit No extracted: " . $credit_no);
            break;
        }
    }
    if (!$credit_no) $credit_no = 'CM-' . time();

    // ✅ Extract Balance Credit - FIXED TO HANDLE NEGATIVE VALUES AND EXACT STRUCTURE
    $balance_credit = 0.00;
    
    // Strategy 1: Look for "Balance Credit" followed by amount (handles negative and positive)
    $balance_patterns = [
        '/Balance\s+Credit\s*[\r\n\s]*\$?\s*-?\s*([\d,]+\.\d{2})/i',    // With optional negative sign
        '/Balance\s+Credit\s+\$\s*-?\s*([\d,]+\.\d{2})/i',              // Direct format
        '/Balance\s*Credit[:\s]*\$?\s*-?\s*([\d,]+\.\d{2})/i',          // With colon
    ];
    
    foreach ($balance_patterns as $pattern) {
        if (preg_match($pattern, $text, $m)) {
            $balance_credit = floatval(str_replace(',', '', $m[1]));
            error_log("Balance Credit found via pattern: " . $balance_credit);
            if ($balance_credit != 0) break;
        }
    }
    
    // Strategy 2: Look for the specific table structure (Total, Invoices, Balance Credit)
    if ($balance_credit == 0.00) {
        // Match: Total ... Invoices ... Balance Credit ... amount
        if (preg_match('/Total.*?Invoices.*?Balance\s+Credit\s*\$?\s*-?\s*([\d,]+\.\d{2})/is', $text, $m)) {
            $balance_credit = floatval(str_replace(',', '', $m[1]));
            error_log("Balance Credit found via table structure: " . $balance_credit);
        }
    }
    
    // Strategy 3: Find position of "Balance Credit" and get the next amount
    if ($balance_credit == 0.00) {
        $balance_credit_pos = stripos($text, 'Balance Credit');
        
        if ($balance_credit_pos !== false) {
            // Get text after "Balance Credit"
            $text_after = substr($text, $balance_credit_pos);
            
            // Look for the first dollar amount after "Balance Credit" (within 50 characters)
            if (preg_match('/\$\s*-?\s*([\d,]+\.\d{2})/i', substr($text_after, 0, 100), $m)) {
                $balance_credit = floatval(str_replace(',', '', $m[1]));
                error_log("Balance Credit found after text position: " . $balance_credit);
            }
        }
    }
    
    // Strategy 4: Extract all amounts and analyze
    if ($balance_credit == 0.00) {
        // Get ALL dollar amounts (including negative) with their positions
        if (preg_match_all('/\$\s*(-?\s*[\d,]+\.\d{2})/i', $text, $matches, PREG_OFFSET_CAPTURE)) {
            error_log("Found " . count($matches[1]) . " dollar amounts in PDF");
            
            $balance_pos = stripos($text, 'Balance Credit');
            
            if ($balance_pos !== false) {
                // Find amounts that appear after "Balance Credit" text
                foreach ($matches[1] as $idx => $amount_data) {
                    $amount_str = str_replace([',', ' '], '', $amount_data[0]);
                    $amount_value = floatval($amount_str);
                    $amount_pos = $amount_data[1];
                    
                    error_log("Amount found: $" . $amount_str . " at position " . $amount_pos);
                    
                    // Get amount after Balance Credit position
                    if ($amount_pos > $balance_pos && $amount_value != 0) {
                        $balance_credit = abs($amount_value); // Store as positive
                        error_log("Selected Balance Credit (after Balance Credit text): " . $balance_credit);
                        break;
                    }
                }
            }
            
            // Last resort: Get the very last amount
            if ($balance_credit == 0.00 && count($matches[1]) > 0) {
                $last_amount = end($matches[1]);
                $amount_str = str_replace([',', ' '], '', $last_amount[0]);
                $balance_credit = abs(floatval($amount_str));
                error_log("Using last amount as Balance Credit: " . $balance_credit);
            }
        }
    }
    
    // Final check: Make sure we have a valid amount
    if ($balance_credit == 0.00) {
        error_log("WARNING: Balance Credit could not be extracted!");
    }

} catch (Exception $e) {
    if (isset($file_path) && is_file($file_path)) {
        @unlink($file_path);
    }
    error_log("PDF parsing exception: " . $e->getMessage());
    http_response_code(422);
    echo json_encode(['success' => false, 'message' => 'Unable to parse uploaded PDF. Please verify the file format.']);
    exit;
}

// H5 Fix: Store basename `$unique_filename` consistently and explicitly set `IRfile = ''` (NOT NULL)
$uploaded_by = (string)($_SESSION['full_name'] ?? $_SESSION['username'] ?? 'User');
$irFileEmpty = '';
$query = "INSERT INTO credit_memo (customer_id, date, pharmacy_name, credit_no, balance_credit, creditfile, uploaded_by, uploaded_at, IRfile)
          VALUES (?, ?, ?, ?, ?, ?, ?, NOW(), ?)";
$stmt = $conn->prepare($query);
$stmt->bind_param('isssdsss', $customer_id, $date, $pharmacy_name, $credit_no, $balance_credit, $unique_filename, $uploaded_by, $irFileEmpty);

if ($stmt->execute()) {
    $newCmId = (int)$stmt->insert_id;
    $stmt->close();

    // Best-effort log & notifications (never fail upload or crash on missing columns)
    try {
        $actorUser = (string)($_SESSION['username'] ?? '');
        $log_description = "{$uploaded_by} uploaded Credit Memo for {$pharmacy_name}. Credit No: {$credit_no}, Balance: \$" . number_format($balance_credit, 2);
        $log_stmt = @$conn->prepare("INSERT INTO log_entries (date, description, username) VALUES (NOW(), ?, ?)");
        if ($log_stmt) {
            $log_stmt->bind_param('ss', $log_description, $actorUser);
            $log_stmt->execute();
            $log_stmt->close();
        }

        // H5 Fix: `user` table column is `emp_type` (not `user_type`)
        $notif_title   = 'New Credit Memo Uploaded';
        $notif_message = "{$uploaded_by} uploaded a credit memo for {$pharmacy_name}. Amount: \$" . number_format($balance_credit, 2);
        $notif_link    = '/access/receivable/credit_memo.php';
        $notif_type    = 'credit_memo';
        $current_user_id = (int)($_SESSION['user_id'] ?? 0);

        $users_stmt = @$conn->prepare("SELECT emp_id FROM user WHERE emp_type IN ('ACCOUNTING', 'ADMIN_SALES') AND emp_id != ?");
        if ($users_stmt) {
            $users_stmt->bind_param('i', $current_user_id);
            $users_stmt->execute();
            $users_result = $users_stmt->get_result();
            while ($user = $users_result->fetch_assoc()) {
                $notif_stmt = @$conn->prepare(
                    "INSERT INTO notifications (user_id, type, title, message, link, created_by, date)
                     VALUES (?, ?, ?, ?, ?, ?, NOW())"
                );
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
        error_log('upload_creditmemo notification warning: ' . $notifyErr->getMessage());
    }

    $safeCreditNo = htmlspecialchars((string)$credit_no, ENT_QUOTES, 'UTF-8');
    $safeDate     = htmlspecialchars((string)$date, ENT_QUOTES, 'UTF-8');
    echo json_encode([
        'success' => true,
        'message' => "Credit Memo uploaded<br><strong>Credit No:</strong> {$safeCreditNo}<br><strong>Date:</strong> {$safeDate}<br><strong>Amount:</strong> \$" . number_format($balance_credit, 2),
        'data' => [
            'creditmemo_id'  => $newCmId,
            'credit_no'      => $credit_no,
            'date'           => $date,
            'balance_credit' => $balance_credit,
            'file'           => '/table_settings/download_document.php?type=credit_memo&id=' . $newCmId . '&inline=1'
        ]
    ]);
} else {
    if (isset($file_path) && is_file($file_path)) {
        @unlink($file_path);
    }
    error_log('upload_creditmemo DB insert failed: ' . $conn->error);
    http_response_code(500);
    echo json_encode(['success' => false, 'message' => 'Failed to save credit memo record.']);
}
$conn->close();