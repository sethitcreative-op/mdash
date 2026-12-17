<?php
require_once (is_file(dirname(__DIR__) . '/backend/bootstrap/app.php') ? dirname(__DIR__) . '/backend/bootstrap/app.php' : dirname(__DIR__, 2) . '/backend/bootstrap/app.php');
ini_set('display_errors', 0);
error_reporting(0);

require_once MDASH_BACKEND_ROOT . '/access/auth_check.php';
require_once MDASH_BACKEND_ROOT . '/access/RoleGuard.php';
require_once MDASH_BACKEND_ROOT . '/access/CsrfGuard.php';

require_role(['ACCOUNTING', 'ADMIN']);
header('Content-Type: application/json');

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    echo json_encode(['success' => false, 'message' => 'Invalid request method.']);
    exit;
}

verify_csrf_token();

include(MDASH_BACKEND_ROOT . '/database/connect.php');
\Mdash\Services\PaymentService::requirePaymentGateUnlocked($conn);
require_once MDASH_BACKEND_ROOT . '/access/SecurityCrypto.php';
require_once MDASH_BACKEND_ROOT . '/access/TextNormalizer.php';

$required = ['pay_id', 'modeofpayment', 'payment_terms', 'status'];
foreach ($required as $field) {
    if (!isset($_POST[$field]) || trim((string)$_POST[$field]) === '') {
        http_response_code(400);
        echo json_encode(['success' => false, 'message' => "Missing required field: {$field}"]);
        exit;
    }
}

$payIdRaw = (string)($_POST['pay_id'] ?? '');
if ($payIdRaw === '' || !ctype_digit($payIdRaw)) {
    http_response_code(400);
    echo json_encode(['success' => false, 'message' => 'Invalid payment ID.']);
    exit;
}
$payId = (int)$payIdRaw;

$modeofpayment        = normalize_upper($_POST['modeofpayment']);
$payment_terms        = normalize_upper($_POST['payment_terms']);
$status               = normalize_upper($_POST['status']);
$card_name            = normalize_upper($_POST['card_name'] ?? '');
$expiration           = trim((string)($_POST['expiration'] ?? ''));
$bank_name            = normalize_upper($_POST['bank_name'] ?? '');
$routing_number       = trim((string)($_POST['routing_number'] ?? ''));
$ccnum                = trim((string)($_POST['ccnum'] ?? ''));
$cc_billing_address   = normalize_upper($_POST['cc_billing_address'] ?? '');
$name_on_bank         = normalize_upper($_POST['name_on_bank'] ?? '');
$bank_billing_address = normalize_upper($_POST['bank_billing_address'] ?? '');
$payment_date         = trim((string)($_POST['payment_date'] ?? ''));

$expirationValue = null;
$expirationYmInput = null;
if ($expiration !== '') {
    if (preg_match('/^(\d{4})-(0[1-9]|1[0-2])(?:-\d{2})?$/', $expiration, $m)) {
        $expirationYmInput = $m[1] . '-' . $m[2];
    } elseif (preg_match('/^(0?[1-9]|1[0-2])\/(\d{2,4})$/', $expiration, $m)) {
        $yr = strlen($m[2]) === 2 ? ('20' . $m[2]) : $m[2];
        $expirationYmInput = $yr . '-' . str_pad($m[1], 2, '0', STR_PAD_LEFT);
    } else {
        http_response_code(400);
        echo json_encode(['success' => false, 'message' => 'Invalid expiration format. Use MM/YY or YYYY-MM.']);
        exit;
    }
    $expirationValue = $expirationYmInput . '-01';
}

if ($modeofpayment !== 'COD') {
    $effectiveBill = $modeofpayment === 'CREDIT CARD' ? $cc_billing_address : $bank_billing_address;
    if ($effectiveBill === '') {
        http_response_code(400);
        echo json_encode(['success' => false, 'message' => 'Billing address is required.']);
        exit;
    }
}
if (!in_array($modeofpayment, ['CREDIT CARD', 'COD'], true)) {
    $cleanRoute = preg_replace('/\D+/', '', $routing_number);
    if (strlen($cleanRoute) !== 9) {
        http_response_code(400);
        echo json_encode(['success' => false, 'message' => 'Valid 9-digit ABA routing number is required for ACH/CHEQUE payments.']);
        exit;
    }
    $abaSum = 3 * ((int)$cleanRoute[0] + (int)$cleanRoute[3] + (int)$cleanRoute[6])
            + 7 * ((int)$cleanRoute[1] + (int)$cleanRoute[4] + (int)$cleanRoute[7])
            + ((int)$cleanRoute[2] + (int)$cleanRoute[5] + (int)$cleanRoute[8]);
    if ($abaSum <= 0 || ($abaSum % 10) !== 0) {
        http_response_code(400);
        echo json_encode(['success' => false, 'message' => 'Valid 9-digit ABA routing number is required for ACH/CHEQUE payments.']);
        exit;
    }
    $routing_number = $cleanRoute;
    if ($bank_name === '') {
        http_response_code(400);
        echo json_encode(['success' => false, 'message' => 'Bank name is required for ACH/CHEQUE payments.']);
        exit;
    }
}

$payment_date_val = null;
if ($payment_date !== '') {
    if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $payment_date)) {
        http_response_code(400);
        echo json_encode(['success' => false, 'message' => 'Invalid payment date format.']);
        exit;
    }
    $payment_date_val = $payment_date;
}

// C8 Fix: Normalize and validate new card/account digits before encryption
$ccDigitsOnly = '';
if ($ccnum !== '') {
    $ccDigitsOnly = preg_replace('/[\s-]+/', '', $ccnum);
    if (!ctype_digit($ccDigitsOnly) || strlen($ccDigitsOnly) < 4 || strlen($ccDigitsOnly) > 25) {
        http_response_code(400);
        echo json_encode(['success' => false, 'message' => 'Invalid card/account number format.']);
        exit;
    }
    if ($modeofpayment === 'CREDIT CARD' && (strlen($ccDigitsOnly) < 12 || strlen($ccDigitsOnly) > 19)) {
        http_response_code(400);
        echo json_encode(['success' => false, 'message' => 'Credit card number must be 12 to 19 digits.']);
        exit;
    }
}

try {
    $conn->begin_transaction();

    $oldStmt = $conn->prepare("
        SELECT pay_id, customer_id, customer_cc_last4, customer_mop, payment_terms, customer_status, customer_exp,
               security_code, security_code_encrypted
        FROM payment
        WHERE pay_id = ?
        LIMIT 1
    ");
    if (!$oldStmt) {
        throw new Exception('Payment lookup prepare failed: ' . $conn->error);
    }

    $oldStmt->bind_param('i', $payId);
    $oldStmt->execute();
    $oldPayment = $oldStmt->get_result()->fetch_assoc();
    $oldStmt->close();

    if (!$oldPayment) {
        $conn->rollback();
        http_response_code(404);
        echo json_encode(['success' => false, 'message' => 'Payment record not found.']);
        exit;
    }

    // PCI-DSS: Never retain CVV at rest; clear any legacy stored security_code on update
    $security_code_encrypted_value = null;
    $security_code_encrypted_flag  = 0;

    if ($expirationValue === null) {
        $expirationValue = $oldPayment['customer_exp'];
    }
    if ($modeofpayment === 'CREDIT CARD' && $expirationYmInput !== null) {
        $tz = new DateTimeZone('America/New_York');
        $curYm = (new DateTimeImmutable('now', $tz))->format('Y-m');
        $oldExpYm = substr((string)($oldPayment['customer_exp'] ?? ''), 0, 7);
        $isActiveStatus = in_array($status, ['AVAILABLE', 'TEMPORARY', 'ONE-TIME PAYMENT'], true);
        if ($expirationYmInput < $curYm && ($expirationYmInput !== $oldExpYm || $isActiveStatus)) {
            $conn->rollback();
            http_response_code(400);
            echo json_encode(['success' => false, 'message' => 'Card expiration date is expired. Please enter a current or future date.']);
            exit;
        }
    }

    if ($ccDigitsOnly !== '') {
        // C8 Fix: Always encrypt PAN/account number and update last4 + encrypted flag
        $customer_cc_encrypted_value = encrypt_sensitive_value($ccDigitsOnly);
        $customer_cc_last4           = substr($ccDigitsOnly, -4);
        $customer_cc_encrypted_flag  = 1;

        $stmt = $conn->prepare("
            UPDATE payment
            SET bank_name = ?,
                routing_number = ?,
                customer_mop = ?,
                payment_terms = ?,
                customer_cc = ?,
                customer_cc_last4 = ?,
                customer_cc_encrypted = ?,
                card_name = ?,
                customer_exp = ?,
                customer_status = ?,
                security_code = ?,
                security_code_encrypted = ?,
                cc_billing_address = ?,
                name_on_bank = ?,
                bank_billing_address = ?,
                payment_date = ?
            WHERE pay_id = ?
        ");
        if (!$stmt) {
            throw new Exception('Prepare failed: ' . $conn->error);
        }

        $stmt->bind_param(
            'ssssssissssissssi',
            $bank_name,
            $routing_number,
            $modeofpayment,
            $payment_terms,
            $customer_cc_encrypted_value,
            $customer_cc_last4,
            $customer_cc_encrypted_flag,
            $card_name,
            $expirationValue,
            $status,
            $security_code_encrypted_value,
            $security_code_encrypted_flag,
            $cc_billing_address,
            $name_on_bank,
            $bank_billing_address,
            $payment_date_val,
            $payId
        );
    } else {
        $stmt = $conn->prepare("
            UPDATE payment
            SET bank_name = ?,
                routing_number = ?,
                customer_mop = ?,
                payment_terms = ?,
                card_name = ?,
                customer_exp = ?,
                customer_status = ?,
                security_code = ?,
                security_code_encrypted = ?,
                cc_billing_address = ?,
                name_on_bank = ?,
                bank_billing_address = ?,
                payment_date = ?
            WHERE pay_id = ?
        ");
        if (!$stmt) {
            throw new Exception('Prepare failed: ' . $conn->error);
        }

        $stmt->bind_param(
            'ssssssssissssi',
            $bank_name,
            $routing_number,
            $modeofpayment,
            $payment_terms,
            $card_name,
            $expirationValue,
            $status,
            $security_code_encrypted_value,
            $security_code_encrypted_flag,
            $cc_billing_address,
            $name_on_bank,
            $bank_billing_address,
            $payment_date_val,
            $payId
        );
    }

    if (!$stmt->execute()) {
        throw new Exception('Execute failed: ' . $stmt->error);
    }
    $stmt->close();

    $actor = (string)($_SESSION['full_name'] ?? $_SESSION['username'] ?? 'Unknown User');
    $actorUser = (string)($_SESSION['username'] ?? '');
    $logDescription = "{$actor} updated payment ID {$payId}. Mode: {$modeofpayment}, Terms: {$payment_terms}, Status: {$status}.";
    $logStmt = @$conn->prepare("INSERT INTO log_entries (date, description, username) VALUES (NOW(), ?, ?)");
    if ($logStmt) {
        $logStmt->bind_param('ss', $logDescription, $actorUser);
        $logStmt->execute();
        $logStmt->close();
    }

    \Mdash\Services\PaymentService::logChargeActivity($conn, [
        'pay_id'      => $payId,
        'customer_id' => (int)($oldPayment['customer_id'] ?? 0),
        'card_last4'  => $ccDigitsOnly !== '' ? substr($ccDigitsOnly, -4) : (string)($oldPayment['customer_cc_last4'] ?? ''),
        'action_type' => 'METHOD_UPDATED',
        'status'      => $status,
        'details'     => $logDescription,
    ]);

    $conn->commit();

    echo json_encode([
        'success' => true,
        'message' => 'Payment updated successfully.'
    ]);
    exit;
} catch (Exception $e) {
    if (isset($conn) && $conn instanceof mysqli) {
        $conn->rollback();
    }
    error_log('Error updating payment: ' . $e->getMessage());
    http_response_code(500);
    echo json_encode([
        'success' => false,
        'message' => 'Server error while updating payment.'
    ]);
    exit;
} finally {
    if (isset($conn) && $conn instanceof mysqli) {
        $conn->close();
    }
}
