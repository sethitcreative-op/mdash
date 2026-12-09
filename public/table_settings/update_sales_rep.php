<?php
require_once (is_file(dirname(__DIR__) . '/backend/bootstrap/app.php') ? dirname(__DIR__) . '/backend/bootstrap/app.php' : dirname(__DIR__, 2) . '/backend/bootstrap/app.php');
ini_set('display_errors', 0);
error_reporting(0);

require_once MDASH_BACKEND_ROOT . '/access/auth_check.php';
require_once MDASH_BACKEND_ROOT . '/access/RoleGuard.php';
require_once MDASH_BACKEND_ROOT . '/access/CsrfGuard.php';

require_role(['ADMIN', 'ACCOUNTING', 'EMPLOYEE']);

header('Content-Type: application/json');

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    echo json_encode(['success' => false, 'message' => 'Invalid request method.']);
    exit;
}

verify_csrf_token();

include(MDASH_BACKEND_ROOT . '/database/connect.php');
require_once MDASH_BACKEND_ROOT . '/access/TextNormalizer.php';

$customerId = $_POST['customer_id'] ?? null;
$salesRep = normalize_upper($_POST['sales_rep'] ?? '');

if (!$customerId || !ctype_digit((string)$customerId)) {
    http_response_code(400);
    echo json_encode(['success' => false, 'message' => 'Invalid customer ID.']);
    exit;
}

$customerId = (int)$customerId;

try {
    $fetchStmt = $conn->prepare("
        SELECT sales_rep, customer_name 
        FROM customer 
        WHERE customer_id = ?
          AND (is_deleted = 0 OR is_deleted IS NULL)
        LIMIT 1
    ");

    if (!$fetchStmt) {
        throw new Exception("Customer lookup prepare failed: " . $conn->error);
    }

    $fetchStmt->bind_param("i", $customerId);
    $fetchStmt->execute();

    $customer = $fetchStmt->get_result()->fetch_assoc();
    $fetchStmt->close();

    if (!$customer) {
        http_response_code(404);
        echo json_encode(['success' => false, 'message' => 'Customer not found.']);
        exit;
    }

    $oldSalesRep = $customer['sales_rep'] ?? '';
    $pharmacyName = $customer['customer_name'] ?? 'Unknown Customer';
    $action = trim($oldSalesRep) === '' ? 'added' : 'updated';

    $stmt = $conn->prepare("
        UPDATE customer 
        SET sales_rep = ? 
        WHERE customer_id = ?
    ");

    if (!$stmt) {
        throw new Exception("Sales rep update prepare failed: " . $conn->error);
    }

    $stmt->bind_param("si", $salesRep, $customerId);

    if (!$stmt->execute()) {
        throw new Exception("Sales rep update failed: " . $stmt->error);
    }

    $stmt->close();

    $username = $_SESSION['full_name'] ?? $_SESSION['username'] ?? 'Unknown User';
    $description = "{$username} {$action} \"{$salesRep}\" as Account Owner in \"{$pharmacyName}\"";

    $logStmt = $conn->prepare("INSERT INTO log_entries (date, description) VALUES (NOW(), ?)");

    if ($logStmt) {
        $logStmt->bind_param("s", $description);
        $logStmt->execute();
        $logStmt->close();
    }

    echo json_encode([
        'success' => true,
        'message' => 'Account Owner updated successfully.'
    ]);
    exit;
} catch (Exception $e) {
    error_log("update_sales_rep error: " . $e->getMessage());

    http_response_code(500);
    echo json_encode([
        'success' => false,
        'message' => 'Server error while updating Account Owner.'
    ]);
    exit;
} finally {
    if (isset($conn)) {
        $conn->close();
    }
}
?>