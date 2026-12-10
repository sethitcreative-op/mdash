<?php
require_once (is_file(dirname(__DIR__) . '/backend/bootstrap/app.php') ? dirname(__DIR__) . '/backend/bootstrap/app.php' : dirname(__DIR__, 2) . '/backend/bootstrap/app.php');
ini_set('display_errors', 0);
error_reporting(0);

require_once MDASH_BACKEND_ROOT . '/access/auth_check.php';
require_once MDASH_BACKEND_ROOT . '/access/RoleGuard.php';
require_once MDASH_BACKEND_ROOT . '/access/CsrfGuard.php';

require_role(['ADMIN', 'ACCOUNTING', 'EMPLOYEE']);

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    echo 'Invalid request method.';
    exit;
}

verify_csrf_token();
include(MDASH_BACKEND_ROOT . '/database/connect.php');

$payId = isset($_POST['CSRIns_id']) ? (int)$_POST['CSRIns_id'] : 0;
if ($payId <= 0) {
    echo 'Invalid payment ID.';
    mysqli_close($conn);
    exit;
}

// `csr_comment` lives on `customer` (joined via payment.customer_id)
$stmt = $conn->prepare("SELECT c.csr_comment FROM payment p LEFT JOIN customer c ON c.customer_id = p.customer_id WHERE p.pay_id = ? LIMIT 1");
if ($stmt) {
    $stmt->bind_param('i', $payId);
    $stmt->execute();
    $res = $stmt->get_result();
    $row = $res ? $res->fetch_assoc() : null;
    $stmt->close();

    $specialIns = $row['csr_comment'] ?? null;
    if ($specialIns === null || $specialIns === '') {
        echo 'No special instructions found for this payment information.';
    } else {
        echo htmlspecialchars((string)$specialIns, ENT_QUOTES, 'UTF-8');
    }
} else {
    error_log('fetch_CSR_ins_pay prepare error: ' . $conn->error);
    echo 'Error fetching special instructions from database.';
}

mysqli_close($conn);
