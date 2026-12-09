<?php
require_once (is_file(dirname(__DIR__) . '/backend/bootstrap/app.php') ? dirname(__DIR__) . '/backend/bootstrap/app.php' : dirname(__DIR__, 2) . '/backend/bootstrap/app.php');
ini_set('display_errors', 0);
error_reporting(0);

require_once MDASH_BACKEND_ROOT . '/access/auth_check.php';
require_once MDASH_BACKEND_ROOT . '/access/RoleGuard.php';
require_once MDASH_BACKEND_ROOT . '/access/CsrfGuard.php';

require_role(['ADMIN', 'ACCOUNTING', 'EMPLOYEE']);
header('Content-Type: application/json');

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verify_csrf_token();
}

include(MDASH_BACKEND_ROOT . '/database/connect.php');

$customer_id = isset($_POST['customer_id']) ? (int)$_POST['customer_id'] : 0;

if ($customer_id <= 0) {
    echo json_encode([
        'success' => false,
        'message' => 'Missing customer ID.'
    ]);
    exit;
}

$dbaSelect = "'' AS dba";

$checkDba = $conn->query("SHOW COLUMNS FROM customer LIKE 'dba'");
if ($checkDba && $checkDba->num_rows > 0) {
    $dbaSelect = "dba";
}

$sql = "
    SELECT
        customer_id,
        customer_no,
        customer_name,
        $dbaSelect,
        direct_number,
        customer_phone,
        customer_email,
        customer_fax,
        shipping_address,
        billing_address,
        acct_payable,
        customer_contact,
        pharmacy_status,
        sales_rep
    FROM customer
    WHERE customer_id = ?
      AND (is_deleted = 0 OR is_deleted IS NULL)
    LIMIT 1
";

$stmt = $conn->prepare($sql);

if (!$stmt) {
    error_log('get_customer prepare failed: ' . $conn->error);
    http_response_code(500);
    echo json_encode([
        'success' => false,
        'message' => 'Failed to load customer details.'
    ]);
    exit;
}

$stmt->bind_param("i", $customer_id);
$stmt->execute();

$result = $stmt->get_result();
$customer = $result->fetch_assoc();

if (!$customer) {
    echo json_encode([
        'success' => false,
        'message' => 'Customer not found.'
    ]);
    $stmt->close();
    $conn->close();
    exit;
}

echo json_encode([
    'success' => true,
    'customer' => $customer
]);

$stmt->close();
$conn->close();
?>