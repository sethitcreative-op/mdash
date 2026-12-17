<?php
require_once (is_file(dirname(__DIR__) . '/backend/bootstrap/app.php') ? dirname(__DIR__) . '/backend/bootstrap/app.php' : dirname(__DIR__, 2) . '/backend/bootstrap/app.php');
ini_set('display_errors', 0);
ini_set('display_startup_errors', 0);
error_reporting(0);

require_once MDASH_BACKEND_ROOT . '/access/auth_check.php';
require_once MDASH_BACKEND_ROOT . '/access/RoleGuard.php';
require_once MDASH_BACKEND_ROOT . '/access/CsrfGuard.php';

require_role(['ACCOUNTING', 'ADMIN']);
header('Content-Type: application/json');

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    echo json_encode(['success' => false, 'status' => 'error', 'message' => 'Invalid request method.']);
    exit;
}

verify_csrf_token();

include(MDASH_BACKEND_ROOT . '/database/connect.php');
\Mdash\Services\PaymentService::requirePaymentGateUnlocked($conn);
require_once MDASH_BACKEND_ROOT . '/access/SecurityCrypto.php';
require_once MDASH_BACKEND_ROOT . '/access/TextNormalizer.php';

function mdash_parse_payment_exp_ym(string $raw): ?string {
    $clean = trim($raw);
    if ($clean === '') {
        return null;
    }
    if (preg_match('/^(\d{4})-(0[1-9]|1[0-2])(?:-\d{2})?$/', $clean, $m)) {
        return $m[1] . '-' . $m[2];
    }
    if (preg_match('/^(0?[1-9]|1[0-2])\/(\d{2,4})$/', $clean, $m)) {
        $yr = strlen($m[2]) === 2 ? ('20' . $m[2]) : $m[2];
        $mo = str_pad($m[1], 2, '0', STR_PAD_LEFT);
        return $yr . '-' . $mo;
    }
    return null;
}

function mdash_is_exp_ym_past(string $ym): bool {
    $tz = new DateTimeZone('America/New_York');
    $curYm = (new DateTimeImmutable('now', $tz))->format('Y-m');
    return $ym < $curYm;
}

function mdash_is_valid_aba_routing(string $raw): bool {
    $d = preg_replace('/\D+/', '', $raw);
    if ($d === null || strlen($d) !== 9) {
        return false;
    }
    $sum = 3 * ((int)$d[0] + (int)$d[3] + (int)$d[6])
         + 7 * ((int)$d[1] + (int)$d[4] + (int)$d[7])
         + ((int)$d[2] + (int)$d[5] + (int)$d[8]);
    return $sum > 0 && ($sum % 10) === 0;
}

// Global Data Collection
$customer_id = filter_input(INPUT_POST, 'customer_pay_id', FILTER_VALIDATE_INT);
$global_mop = normalize_upper($_POST['modeofpayment'] ?? '');
$status = normalize_upper($_POST['status'] ?? '');
$payment_terms = normalize_upper($_POST['payment_terms'] ?? '');

$allowedPaymentModes = ['ACH', 'CHEQUE', 'CREDIT CARD', 'ACH CHEQUE', 'COD'];
$allowedStatuses = ['AVAILABLE', 'ON-HOLD', 'CANCELLED', 'TEMPORARY', 'ONE-TIME PAYMENT', 'EXPIRED', 'DECLINED', 'INACTIVE'];
$allowedPaymentTerms = ['NET 30', 'NET 15', 'NET 10', 'NET 7', 'NET 60', 'AUTOPAY ON DUE', 'AUTOPAY COD', 'CC', 'ACH', 'COD', 'PREPAID'];

if (!$customer_id || $customer_id <= 0) {
    echo json_encode(['success' => false, 'message' => 'Customer ID is required.']);
    exit;
}
if ($global_mop === '' || !in_array($global_mop, $allowedPaymentModes, true)) {
    echo json_encode(['success' => false, 'message' => 'Invalid mode of payment.']);
    exit;
}
if ($payment_terms === '' || !in_array($payment_terms, $allowedPaymentTerms, true)) {
    echo json_encode(['success' => false, 'message' => 'Invalid payment terms.']);
    exit;
}
if ($status === '' || !in_array($status, $allowedStatuses, true)) {
    echo json_encode(['success' => false, 'message' => 'Invalid payment status.']);
    exit;
}

// Convert inputs to arrays if they are strings (to support single entries like from edit form)
function toArray($val) {
    if (is_array($val)) return $val;
    return $val !== null ? [$val] : [];
}

$ccnums = toArray($_POST['ccnum'] ?? []);
$expirations = toArray($_POST['expiration'] ?? []);
$security_codes = toArray($_POST['security_code'] ?? []);
$card_names = toArray($_POST['card_name'] ?? []);
$cc_dates = toArray($_POST['cc_date'] ?? []);
$cc_billing_addresses = toArray($_POST['cc_billing_address'] ?? []);

$acc_nums = toArray($_POST['acc_num'] ?? []);
$routing_numbers = toArray($_POST['routing_number'] ?? []);
$bank_names = toArray($_POST['bank_name'] ?? []);
$ach_dates = toArray($_POST['ach_date'] ?? []);
$name_on_banks = toArray($_POST['name_on_bank'] ?? []);
$bank_billing_addresses = toArray($_POST['bank_billing_address'] ?? []);

$payments_to_process = [];

// Prepare CC data
$cc_count = max(count($ccnums), 1);
for ($i = 0; $i < $cc_count; $i++) {
    $cc = trim($ccnums[$i] ?? '');
    if ($cc !== '') {
        $payments_to_process[] = [
            'type' => 'CREDIT CARD',
            'mop' => 'CREDIT CARD',
            'cc_num' => $cc,
            'expiration' => trim($expirations[$i] ?? ''),
            'security_code' => trim($security_codes[$i] ?? ''),
            'card_name' => normalize_upper($card_names[$i] ?? ''),
            'cc_billing_address' => normalize_upper($cc_billing_addresses[$i] ?? ''),
            'payment_date' => trim($cc_dates[$i] ?? ''),
            'acc_num' => '',
            'routing_number' => '',
            'bank_name' => '',
            'name_on_bank' => '',
            'bank_billing_address' => ''
        ];
    }
}

// Prepare ACH data
$bank_mop = in_array($global_mop, ['ACH', 'CHEQUE', 'ACH CHEQUE', 'COD']) ? $global_mop : 'ACH';
$ach_count = max(count($acc_nums), count($routing_numbers), 1);
for ($i = 0; $i < $ach_count; $i++) {
    $acc = trim($acc_nums[$i] ?? '');
    $route = trim($routing_numbers[$i] ?? '');
    $bname = normalize_upper($bank_names[$i] ?? '');
    
    if ($acc !== '' || $route !== '' || $bname !== '') {
        $payments_to_process[] = [
            'type' => 'BANK',
            'mop' => $bank_mop,
            'cc_num' => '',
            'expiration' => '',
            'security_code' => '',
            'card_name' => '',
            'cc_billing_address' => '',
            'payment_date' => trim($ach_dates[$i] ?? ''),
            'acc_num' => $acc,
            'routing_number' => $route,
            'bank_name' => $bname,
            'name_on_bank' => normalize_upper($name_on_banks[$i] ?? ''),
            'bank_billing_address' => normalize_upper($bank_billing_addresses[$i] ?? '')
        ];
    }
}

if (empty($payments_to_process)) {
    echo json_encode(['success' => false, 'message' => 'No valid payment details provided.']);
    exit;
}

try {
    if (!function_exists('encrypt_sensitive_value')) {
        throw new Exception('Encryption function is not loaded.');
    }

    // 1. Logic to fetch the EXISTING global password (H8 Fix: default '' for NOT NULL column)
    $existing_cc_password = '';
    $pwdQuery = "SELECT cc_password FROM payment WHERE cc_password IS NOT NULL AND cc_password != '' LIMIT 1";
    $pwdRes = $conn->query($pwdQuery);
    if ($pwdRes && $pwdRow = $pwdRes->fetch_assoc()) {
        $existing_cc_password = (string)$pwdRow['cc_password'];
    }

    // 2. Customer Lookup for Logging
    $customerStmt = $conn->prepare("SELECT customer_name FROM customer WHERE customer_id = ? AND (is_deleted = 0 OR is_deleted IS NULL) LIMIT 1");
    if (!$customerStmt) {
        throw new Exception("Prepare failed: " . $conn->error);
    }
    $customerStmt->bind_param("i", $customer_id);
    $customerStmt->execute();
    $customer = $customerStmt->get_result()->fetch_assoc();
    $customerStmt->close();

    if (!$customer) {
        echo json_encode(['success' => false, 'message' => 'Customer not found.']);
        exit;
    }

    $conn->begin_transaction();
    
    $last_pay_id = null;
    $success_count = 0;

    foreach ($payments_to_process as $payment) {
        $expiration = null;
        if ($payment['expiration'] !== '') {
            $expYm = mdash_parse_payment_exp_ym($payment['expiration']);
            if ($expYm === null) {
                throw new Exception('Invalid expiration date. Use MM/YY or YYYY-MM format.');
            }
            if ($payment['type'] === 'CREDIT CARD' && mdash_is_exp_ym_past($expYm)) {
                throw new Exception('Card expiration date is expired. Please enter a current or future date.');
            }
            $expiration = $expYm . '-01';
        } elseif ($payment['type'] === 'CREDIT CARD') {
            throw new Exception('Expiration date is required for Credit Card payments.');
        }

        $cc_num = '';
        $customer_cc_encrypted_value = null;
        $customer_cc_last4 = null;
        $customer_cc_encrypted_flag = 0;
        
        // PCI-DSS: Never store CVV / security codes at rest
        $security_code_encrypted_value = null;
        $security_code_encrypted_flag = 0;

        if ($payment['type'] === 'CREDIT CARD') {
            $ccClean = preg_replace('/[\s-]+/', '', $payment['cc_num']);
            if (!ctype_digit($ccClean) || strlen($ccClean) < 12 || strlen($ccClean) > 19) {
                throw new Exception('Invalid credit card number format.');
            }
            if (trim((string)$payment['cc_billing_address']) === '') {
                throw new Exception('Billing address is required.');
            }
            $cc_num = $ccClean;
        } else {
            $isCod = ($payment['mop'] === 'COD');
            if ($payment['acc_num'] !== '') {
                $ccClean = preg_replace('/[\s-]+/', '', $payment['acc_num']);
                if (!ctype_digit($ccClean) || (!$isCod && strlen($ccClean) < 4)) {
                    throw new Exception('Invalid account number format.');
                }
                $cc_num = $ccClean;
            } elseif (!$isCod) {
                throw new Exception('Account number is required for ACH/CHEQUE payments.');
            }
            if (!$isCod) {
                if (trim((string)$payment['name_on_bank']) === '') {
                    throw new Exception('Name on bank is required for ACH/CHEQUE payments.');
                }
                if ($payment['bank_name'] === '') {
                    throw new Exception('Bank name is required for ACH/CHEQUE payments.');
                }
                $cleanRoute = preg_replace('/\D+/', '', (string)$payment['routing_number']);
                if ($cleanRoute === '' || !mdash_is_valid_aba_routing($cleanRoute)) {
                    throw new Exception('Valid 9-digit ABA routing number is required for ACH/CHEQUE payments.');
                }
                $payment['routing_number'] = $cleanRoute;
                if (trim((string)$payment['bank_billing_address']) === '') {
                    throw new Exception('Billing address is required.');
                }
            }
        }

        // Duplicate CC Check
        if ($cc_num !== '') {
            $check_stmt = $conn->prepare("SELECT customer_cc, customer_cc_encrypted FROM payment WHERE customer_id = ? AND customer_status != 'CANCELLED'");
            if (!$check_stmt) {
                throw new Exception("Prepare failed: " . $conn->error);
            }
            $check_stmt->bind_param("i", $customer_id);
            $check_stmt->execute();
            $existing_payments = $check_stmt->get_result();

            while ($existing = $existing_payments->fetch_assoc()) {
                $existing_cc = $existing['customer_cc'];
                if ($existing['customer_cc_encrypted']) {
                    $existing_cc = decrypt_sensitive_value($existing_cc);
                }
                
                $clean_existing = preg_replace('/\s+/', '', (string)$existing_cc);
                $clean_new = preg_replace('/\s+/', '', (string)$cc_num);
                
                if ($clean_existing === $clean_new) {
                    throw new Exception('Duplicate Credit Card or Account Number found for this pharmacy.');
                }
            }
            $check_stmt->close();
        }

        // Data Encryption
        if ($cc_num !== '') {
            $customer_cc_encrypted_value = encrypt_sensitive_value($cc_num);
            $customer_cc_last4 = substr($cc_num, -4);
            $customer_cc_encrypted_flag = 1;
        }

        $stmt = $conn->prepare("
            INSERT INTO payment 
                (
                    customer_id, bank_name, routing_number, customer_mop, 
                    customer_cc, customer_cc_last4, customer_cc_encrypted, 
                    customer_exp, customer_status, card_name, payment_terms, 
                    security_code, security_code_encrypted, cc_password,
                    cc_billing_address, name_on_bank, bank_billing_address, payment_date
                )
            VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
        ");

        if (!$stmt) {
            throw new Exception("Prepare failed: " . $conn->error);
        }

        $payment_date = $payment['payment_date'] !== '' ? $payment['payment_date'] : null;

        $stmt->bind_param(
            "isssssisssssisssss",
            $customer_id,
            $payment['bank_name'],
            $payment['routing_number'],
            $payment['mop'],
            $customer_cc_encrypted_value,
            $customer_cc_last4,
            $customer_cc_encrypted_flag,
            $expiration,
            $status,
            $payment['card_name'],
            $payment_terms,
            $security_code_encrypted_value,
            $security_code_encrypted_flag,
            $existing_cc_password,
            $payment['cc_billing_address'],
            $payment['name_on_bank'],
            $payment['bank_billing_address'],
            $payment_date
        );

        if (!$stmt->execute()) {
            throw new Exception("Insert failed: " . $stmt->error);
        }

        $last_pay_id = $stmt->insert_id;
        $stmt->close();

        // Logging
        $full_name = $_SESSION['full_name'] ?? $_SESSION['username'] ?? 'Unknown User';
        $log_description = $full_name . " registered payment for " . $customer['customer_name'] . " (Inherited security password). Last 4: " . ($customer_cc_last4 ?: 'N/A');

        $log_stmt = @$conn->prepare("INSERT INTO log_entries (date, description) VALUES (NOW(), ?)");
        if ($log_stmt) {
            $log_stmt->bind_param("s", $log_description);
            $log_stmt->execute();
            $log_stmt->close();
        }

        \Mdash\Services\PaymentService::logChargeActivity($conn, [
            'pay_id'      => $last_pay_id,
            'customer_id' => $customer_id,
            'card_last4'  => $customer_cc_last4 ?: '',
            'action_type' => 'METHOD_ADDED',
            'status'      => $status,
            'details'     => $log_description,
        ]);

        $success_count++;
    }

    $conn->commit();

    echo json_encode([
        'success' => true,
        'status' => 'success',
        'message' => "Successfully registered $success_count payment method(s).",
        'pay_id' => $last_pay_id
    ]);

} catch (InvalidArgumentException $e) {
    if (isset($conn) && $conn instanceof mysqli) $conn->rollback();
    http_response_code(400);
    echo json_encode(['success' => false, 'message' => $e->getMessage()]);
} catch (Exception $e) {
    if (isset($conn) && $conn instanceof mysqli) $conn->rollback();
    error_log("add_payment error: " . $e->getMessage());
    $safeMessages = [
        'Invalid expiration date. Use MM/YY or YYYY-MM format.',
        'Card expiration date is expired. Please enter a current or future date.',
        'Expiration date is required for Credit Card payments.',
        'Invalid credit card number format.',
        'Invalid account number format.',
        'Billing address is required.',
        'Account number is required for ACH/CHEQUE payments.',
        'Name on bank is required for ACH/CHEQUE payments.',
        'Bank name is required for ACH/CHEQUE payments.',
        'Valid 9-digit ABA routing number is required for ACH/CHEQUE payments.',
        'Duplicate Credit Card or Account Number found for this pharmacy.'
    ];
    $msg = in_array($e->getMessage(), $safeMessages, true)
        ? $e->getMessage()
        : 'Server error while registering payment method.';
    echo json_encode(['success' => false, 'message' => $msg]);
} finally {
    if (isset($conn) && $conn instanceof mysqli) $conn->close();
}