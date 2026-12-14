<?php
require_once (is_file(dirname(__DIR__) . '/backend/bootstrap/app.php') ? dirname(__DIR__) . '/backend/bootstrap/app.php' : dirname(__DIR__, 2) . '/backend/bootstrap/app.php');
ini_set('display_errors', 0);
error_reporting(0);

require_once MDASH_BACKEND_ROOT . '/access/auth_check.php';
require_once MDASH_BACKEND_ROOT . '/access/RoleGuard.php';

require_role(['ADMIN', 'ACCOUNTING'], true);
header('Content-Type: application/json; charset=UTF-8');

try {
    $conn = \Mdash\Database\Connection::getConnection();
    \Mdash\Services\PaymentService::requirePaymentGateUnlocked($conn);

    $customerId = (int)($_GET['customer_id'] ?? 0);
    $payId      = (int)($_GET['pay_id'] ?? 0);
    $last4      = (string)($_GET['last4'] ?? '');
    $q          = (string)($_GET['q'] ?? '');
    $status     = (string)($_GET['status'] ?? 'All');
    $startDate  = (string)($_GET['start_date'] ?? '');
    $endDate    = (string)($_GET['end_date'] ?? '');

    if ($customerId <= 0 && $payId <= 0) {
        http_response_code(400);
        echo json_encode(['success' => false, 'message' => 'Valid customer_id or pay_id is required.']);
        exit;
    }

    $data = \Mdash\Services\PaymentService::getDetailedChargeHistory(
        $conn,
        $customerId,
        $payId,
        $last4,
        $q,
        $status,
        $startDate,
        $endDate
    );

    echo json_encode([
        'success'    => true,
        'history'    => $data['history'],
        'audit_logs' => $data['audit_logs'],
        'summary'    => $data['summary'],
    ]);
} catch (\Throwable $e) {
    error_log('fetch_charge_history error: ' . $e->getMessage());
    http_response_code(500);
    echo json_encode(['success' => false, 'message' => 'Error fetching charge history.']);
}
