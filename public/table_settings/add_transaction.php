<?php
require_once (is_file(dirname(__DIR__) . '/backend/bootstrap/app.php') ? dirname(__DIR__) . '/backend/bootstrap/app.php' : dirname(__DIR__, 2) . '/backend/bootstrap/app.php');
ini_set('display_errors', 0);
ini_set('log_errors', 1);
error_reporting(0);

require_once MDASH_BACKEND_ROOT . '/access/auth_check.php';
require_once MDASH_BACKEND_ROOT . '/access/RoleGuard.php';
require_once MDASH_BACKEND_ROOT . '/access/CsrfGuard.php';

require_role(\Mdash\Access\RoleGuard::INVOICE_PAYMENT_VERIFIERS);
header('Content-Type: application/json');

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    echo json_encode(['status' => 'error', 'success' => false, 'message' => 'Invalid request method.']);
    exit;
}

verify_csrf_token();

include(MDASH_BACKEND_ROOT . '/database/connect.php');
require_once MDASH_BACKEND_ROOT . '/access/TextNormalizer.php';

if (!$conn) {
    error_log('add_transaction DB connection failed: ' . mysqli_connect_error());
    http_response_code(500);
    echo json_encode(['status' => 'error', 'success' => false, 'message' => 'Database connection failed.']);
    exit;
}

try {
    $customer_id        = isset($_POST['customer_pay_id']) ? (int)$_POST['customer_pay_id'] : 0;
    $transaction_date   = trim((string)($_POST['transactionDate'] ?? ''));
    $invoice            = normalize_upper($_POST['invoice'] ?? '');
    $total_sales        = trim((string)($_POST['totalSales'] ?? ''));
    $transaction_number = normalize_upper($_POST['transactionNumber'] ?? '');
    $status             = normalize_upper($_POST['status'] ?? '');

    // H4 Fix: Align cardUsed (card brand or 'N/A' or 4-digit) vs trans_cc (last 4 digits)
    $card_used_raw = normalize_upper($_POST['cardUsed'] ?? '');
    $card_used     = ($card_used_raw !== '') ? $card_used_raw : 'N/A';
    $trans_cc      = normalize_upper($_POST['trans_cc'] ?? '');
    $sign          = normalize_upper($_POST['sign'] ?? '');

    $errors = [];

    if ($customer_id <= 0) {
        $errors[] = 'Invalid customer ID.';
    }
    if ($transaction_date === '') {
        $errors[] = 'Transaction date is required.';
    } elseif (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $transaction_date)) {
        $errors[] = 'Invalid transaction date format.';
    }
    if ($transaction_number === '') {
        $errors[] = 'Transaction number is required.';
    } elseif (strlen($transaction_number) < 3) {
        $errors[] = 'Transaction number must be at least 3 characters.';
    }
    if ($status === '') {
        $errors[] = 'Transaction status is required.';
    } elseif (!in_array($status, ['SUCCESS', 'DECLINED', 'REFUND', 'CARD INVALID', 'PENDING'], true)) {
        $errors[] = 'Invalid transaction status.';
    }
    if (strlen($card_used) > 50) {
        $errors[] = 'Card used value is too long.';
    }
    if ($trans_cc !== '' && $trans_cc !== 'N/A' && !preg_match('/^\d{4}$/', $trans_cc)) {
        $errors[] = 'Card last 4 digits (trans_cc) must be exactly 4 digits.';
    }

    if (!empty($errors)) {
        echo json_encode(['status' => 'error', 'success' => false, 'message' => implode(' ', $errors)]);
        exit;
    }

    $sales_value = 0.0;
    if ($total_sales !== '') {
        $cleaned_sales = preg_replace('/[^\d.]/', '', $total_sales);
        $parts = explode('.', $cleaned_sales);
        if (count($parts) > 2) {
            $cleaned_sales = implode('', array_slice($parts, 0, -1)) . '.' . end($parts);
        }
        $sales_value = (float)$cleaned_sales;
        if ($sales_value < 0) {
            echo json_encode(['status' => 'error', 'success' => false, 'message' => 'Sales amount cannot be negative.']);
            exit;
        }
        if ($sales_value > 99999999.99) {
            echo json_encode(['status' => 'error', 'success' => false, 'message' => 'Sales amount is too large.']);
            exit;
        }
    }
    $formatted_sales = number_format($sales_value, 2, '.', '');

    // Check duplicate transaction number for this customer
    $checkStmt = $conn->prepare("SELECT trans_id FROM `transaction` WHERE customer_id = ? AND UPPER(TRIM(trans_no)) = ? LIMIT 1");
    if (!$checkStmt) {
        throw new Exception('Check prepare failed: ' . $conn->error);
    }
    $checkStmt->bind_param('is', $customer_id, $transaction_number);
    $checkStmt->execute();
    if ($checkStmt->get_result()->num_rows > 0) {
        $checkStmt->close();
        echo json_encode(['status' => 'error', 'success' => false, 'message' => 'Transaction number already exists for this customer.']);
        exit;
    }
    $checkStmt->close();

    $stmt = $conn->prepare(
        "INSERT INTO `transaction`
            (customer_id, trans_date, trans_invoice, trans_sales, trans_no, trans_status, card_used, trans_cc, trans_user, ar_comment)
         VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)"
    );
    if (!$stmt) {
        throw new Exception('Insert prepare failed: ' . $conn->error);
    }

    $stmt->bind_param(
        'isssssssss',
        $customer_id,
        $transaction_date,
        $invoice,
        $formatted_sales,
        $transaction_number,
        $status,
        $card_used,
        $trans_cc,
        $sign,
        $sign
    );

    if (!$stmt->execute()) {
        throw new Exception('Insert execute failed: ' . $stmt->error);
    }

    $new_transaction_id = (int)$stmt->insert_id;
    $stmt->close();

    if ($new_transaction_id <= 0) {
        throw new Exception('No transaction ID returned after insert');
    }

    // Best-effort audit log
    $full_name = (string)($_SESSION['full_name'] ?? $_SESSION['username'] ?? 'Unknown User');
    $actorUser = (string)($_SESSION['username'] ?? '');
    $customer_name = 'Unknown Customer';
    $cq = @$conn->prepare("SELECT customer_name FROM customer WHERE customer_id = ? LIMIT 1");
    if ($cq) {
        $cq->bind_param('i', $customer_id);
        $cq->execute();
        $cr = $cq->get_result()->fetch_assoc();
        if (!empty($cr['customer_name'])) {
            $customer_name = $cr['customer_name'];
        }
        $cq->close();
    }

    $log_description = "{$full_name} added new transaction for {$customer_name}, Transaction #: {$transaction_number}, Invoice: {$invoice}, Date: {$transaction_date}, Amount: \${$formatted_sales}, Card Used: {$card_used}, Status: {$status}";
    $log_stmt = @$conn->prepare("INSERT INTO log_entries (date, description, username) VALUES (NOW(), ?, ?)");
    if ($log_stmt) {
        $log_stmt->bind_param('ss', $log_description, $actorUser);
        $log_stmt->execute();
        $log_stmt->close();
    }

    echo json_encode([
        'status'         => 'success',
        'success'        => true,
        'message'        => 'Transaction added successfully.',
        'transaction_id' => $new_transaction_id
    ]);
} catch (Exception $e) {
    error_log('add_transaction error: ' . $e->getMessage());
    http_response_code(500);
    echo json_encode(['status' => 'error', 'success' => false, 'message' => 'Failed to save transaction. Please try again.']);
} finally {
    if (isset($conn) && $conn instanceof mysqli) {
        $conn->close();
    }
}
