<?php
require_once (is_file(dirname(__DIR__) . '/backend/bootstrap/app.php') ? dirname(__DIR__) . '/backend/bootstrap/app.php' : dirname(__DIR__, 2) . '/backend/bootstrap/app.php');
ini_set('display_errors', 0);
error_reporting(0);

require_once MDASH_BACKEND_ROOT . '/access/auth_check.php';
require_once MDASH_BACKEND_ROOT . '/access/RoleGuard.php';
require_once MDASH_BACKEND_ROOT . '/access/CsrfGuard.php';

header('Content-Type: application/json');

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    echo json_encode(['status' => 'error', 'success' => false, 'message' => 'Invalid request method']);
    exit;
}

verify_csrf_token();
require_role(['ACCOUNTING', 'ADMIN']);

include(MDASH_BACKEND_ROOT . '/database/connect.php');
require_once MDASH_BACKEND_ROOT . '/access/SecurityCrypto.php';

function log_sensitive_access_cc(
    mysqli $conn,
    string $action,
    string $referenceType,
    ?int $referenceId,
    ?int $customerId,
    string $status,
    string $details = ''
): void {
    $userId    = $_SESSION['user_id'] ?? null;
    $userEmail = $_SESSION['email'] ?? $_SESSION['username'] ?? null;
    $userRole  = $_SESSION['user_type'] ?? null;
    $ipAddress = mdash_get_client_ip();
    $userAgent = $_SERVER['HTTP_USER_AGENT'] ?? null;

    $stmt = @$conn->prepare("
        INSERT INTO sensitive_access_logs
            (user_id, user_email, user_role, action, reference_type, reference_id,
             customer_id, ip_address, user_agent, status, details, created_at)
        VALUES
            (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, NOW())
    ");
    if ($stmt) {
        $stmt->bind_param(
            'issssiissss',
            $userId,
            $userEmail,
            $userRole,
            $action,
            $referenceType,
            $referenceId,
            $customerId,
            $ipAddress,
            $userAgent,
            $status,
            $details
        );
        $stmt->execute();
        $stmt->close();
    }
}

$pay_id      = isset($_POST['pay_id']) ? (int)$_POST['pay_id'] : 0;
$customer_id = isset($_POST['customer_id']) ? (int)$_POST['customer_id'] : 0;
$password    = (string)($_POST['password'] ?? '');

if (($pay_id <= 0 && $customer_id <= 0) || $password === '') {
    http_response_code(400);
    echo json_encode(['status' => 'error', 'success' => false, 'message' => 'Missing required fields']);
    exit;
}

// C9 Fix: Brute-force rate limiting shared with check_password.php
$userKey = (string)($_SESSION['user_id'] ?? $_SESSION['username'] ?? '0');
$ipKey   = mdash_get_client_ip();
$userRl  = mdash_rate_limit_check($conn, 'cc_reveal_user', $userKey);
$ipRl    = mdash_rate_limit_check($conn, 'cc_reveal_ip', $ipKey);

if ($userRl['blocked'] || $ipRl['blocked']) {
    $retry = max($userRl['retry_after'], $ipRl['retry_after']);
    $mins  = max(1, (int)ceil($retry / 60));
    http_response_code(429);
    echo json_encode([
        'status'  => 'error',
        'success' => false,
        'message' => "Too many incorrect password attempts. Please try again in {$mins} minute(s)."
    ]);
    exit;
}

try {
    // C9 Fix: Query by pay_id when supplied; never ignore pay_id
    if ($pay_id > 0) {
        $stmt = $conn->prepare("
            SELECT pay_id, customer_id, card_name, customer_cc, customer_cc_encrypted,
                   security_code, security_code_encrypted, customer_exp, customer_status,
                   payment_terms, cc_password, date_password_change
            FROM payment
            WHERE pay_id = ?
            LIMIT 1
        ");
        $stmt->bind_param('i', $pay_id);
    } else {
        $stmt = $conn->prepare("
            SELECT pay_id, customer_id, card_name, customer_cc, customer_cc_encrypted,
                   security_code, security_code_encrypted, customer_exp, customer_status,
                   payment_terms, cc_password, date_password_change
            FROM payment
            WHERE customer_id = ?
            ORDER BY pay_id DESC
            LIMIT 1
        ");
        $stmt->bind_param('i', $customer_id);
    }

    if (!$stmt) {
        throw new Exception('Prepare failed: ' . $conn->error);
    }

    $stmt->execute();
    $result = $stmt->get_result();

    if (!$result || $result->num_rows === 0) {
        $stmt->close();
        log_sensitive_access_cc($conn, 'VIEW_FULL_CARD', 'payment', $pay_id ?: null, $customer_id ?: null, 'FAILED', 'Payment record not found.');
        http_response_code(404);
        echo json_encode(['status' => 'error', 'success' => false, 'message' => 'Payment record not found']);
        exit;
    }

    $row = $result->fetch_assoc();
    $stmt->close();

    $resolvedPayId = (int)$row['pay_id'];
    $resolvedCustId = isset($row['customer_id']) ? (int)$row['customer_id'] : null;

    if (empty($row['cc_password'])) {
        log_sensitive_access_cc($conn, 'VIEW_FULL_CARD', 'payment', $resolvedPayId, $resolvedCustId, 'FAILED', 'No password set.');
        echo json_encode(['status' => 'error', 'success' => false, 'message' => 'No password set for this payment method']);
        exit;
    }

    if (!password_verify($password, (string)$row['cc_password'])) {
        $uAttempts  = mdash_rate_limit_hit($conn, 'cc_reveal_user', $userKey, 0, 900);
        $ipAttempts = mdash_rate_limit_hit($conn, 'cc_reveal_ip', $ipKey, 0, 900);
        if ($uAttempts >= 5) {
            mdash_rate_limit_set_lock($conn, 'cc_reveal_user', $userKey, 900);
        }
        if ($ipAttempts >= 10) {
            mdash_rate_limit_set_lock($conn, 'cc_reveal_ip', $ipKey, 900);
        }

        log_sensitive_access_cc($conn, 'VIEW_FULL_CARD', 'payment', $resolvedPayId, $resolvedCustId, 'FAILED', "Incorrect password (attempt #{$uAttempts}).");
        echo json_encode(['status' => 'error', 'success' => false, 'message' => 'Invalid password']);
        exit;
    }

    mdash_rate_limit_reset($conn, 'cc_reveal_user', $userKey);
    mdash_rate_limit_reset($conn, 'cc_reveal_ip', $ipKey);

    $rawCc = (string)($row['customer_cc'] ?? '');
    $full_cc = ($rawCc !== '' && !empty($row['customer_cc_encrypted']))
        ? decrypt_sensitive_value($rawCc)
        : $rawCc;

    $rawCvv = (string)($row['security_code'] ?? '');
    $security_code = $rawCvv !== ''
        ? (!empty($row['security_code_encrypted']) ? decrypt_sensitive_value($rawCvv) : $rawCvv)
        : 'N/A';

    log_sensitive_access_cc($conn, 'VIEW_FULL_CARD', 'payment', $resolvedPayId, $resolvedCustId, 'SUCCESS', 'User confirmed password and viewed full card details.');

    $actor = (string)($_SESSION['full_name'] ?? $_SESSION['username'] ?? 'Unknown User');
    $actorUser = (string)($_SESSION['username'] ?? '');
    $generalLog = "{$actor} viewed full card details for payment ID {$resolvedPayId} after password confirmation.";
    $logStmt = @$conn->prepare("INSERT INTO log_entries (date, description, username) VALUES (NOW(), ?, ?)");
    if ($logStmt) {
        $logStmt->bind_param('ss', $generalLog, $actorUser);
        $logStmt->execute();
        $logStmt->close();
    }

    echo json_encode([
        'status'  => 'success',
        'success' => true,
        'message' => 'Password verified successfully',
        'data'    => [
            'pay_id'               => $resolvedPayId,
            'card_name'            => $row['card_name'],
            'customer_cc'          => $full_cc,
            'security_code'        => $security_code,
            'customer_exp'         => $row['customer_exp'],
            'customer_status'      => $row['customer_status'],
            'payment_terms'        => $row['payment_terms'],
            'date_password_change' => $row['date_password_change']
        ]
    ]);
    exit;
} catch (Exception $e) {
    error_log('check_ccpassword error: ' . $e->getMessage());
    log_sensitive_access_cc($conn, 'VIEW_FULL_CARD', 'payment', $pay_id ?: null, $customer_id ?: null, 'ERROR', 'Server error during full-card reveal.');
    http_response_code(500);
    echo json_encode(['status' => 'error', 'success' => false, 'message' => 'Server error occurred']);
} finally {
    if (isset($conn) && $conn instanceof mysqli) {
        $conn->close();
    }
}
