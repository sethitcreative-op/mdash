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

$transId = isset($_POST['ARIns_id']) ? (int)$_POST['ARIns_id'] : 0;
if ($transId <= 0) {
    echo 'Invalid transaction ID.';
    mysqli_close($conn);
    exit;
}

$stmt = $conn->prepare("SELECT ar_comment FROM `transaction` WHERE trans_id = ? LIMIT 1");
if ($stmt) {
    $stmt->bind_param('i', $transId);
    $stmt->execute();
    $res = $stmt->get_result();
    $row = $res ? $res->fetch_assoc() : null;
    $stmt->close();

    $specialIns = $row['ar_comment'] ?? null;
    if ($specialIns === null || $specialIns === '') {
        echo 'No notes found for this transaction.';
    } else {
        echo htmlspecialchars((string)$specialIns, ENT_QUOTES, 'UTF-8');
    }
} else {
    error_log('fetch_AR_ins_trans prepare error: ' . $conn->error);
    echo 'Error fetching special instructions from database.';
}

mysqli_close($conn);
