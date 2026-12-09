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

$customer_id = isset($_POST['customer_id']) ? (int)$_POST['customer_id'] : 0;

$customer_no = normalize_upper($_POST['customer_no'] ?? '');
$customer_name = normalize_upper($_POST['customer_name'] ?? '');
$dba = normalize_upper($_POST['dba'] ?? '');
$direct_number = trim($_POST['direct_number'] ?? '');
$customer_phone = trim($_POST['customer_phone'] ?? '');
$customer_email = normalize_email($_POST['customer_email'] ?? '');
$customer_fax = trim($_POST['customer_fax'] ?? '');
$shipping_address = normalize_upper($_POST['shipping_address'] ?? '');
$billing_address = normalize_upper($_POST['billing_address'] ?? '');
$acct_payable = normalize_upper($_POST['acct_payable'] ?? '');
$customer_contact = normalize_upper($_POST['customer_contact'] ?? '');
$pharmacy_status = normalize_upper($_POST['pharmacy_status'] ?? 'ACTIVE');

if ($customer_id <= 0) {
    echo json_encode([
        'success' => false,
        'message' => 'Missing customer ID.'
    ]);
    exit;
}

if ($customer_name === '') {
    echo json_encode([
        'success' => false,
        'message' => 'Pharmacy Name is required.'
    ]);
    exit;
}

if ($customer_phone === '') {
    echo json_encode([
        'success' => false,
        'message' => 'Pharmacy Phone is required.'
    ]);
    exit;
}

if ($shipping_address === '') {
    echo json_encode([
        'success' => false,
        'message' => 'Shipping Address is required.'
    ]);
    exit;
}

if ($customer_contact === '') {
    echo json_encode([
        'success' => false,
        'message' => 'Contact Person is required.'
    ]);
    exit;
}

// Normalize empty 'CUS-' prefix and standardize 10-digit phone numbers
if ($customer_no === 'CUS-') {
    $customer_no = '';
} elseif ($customer_no !== '' && ctype_digit($customer_no)) {
    $customer_no = 'CUS-' . $customer_no;
}

$normalizePhone = function (string $val): string {
    $trimmed = trim($val);
    if ($trimmed === '') {
        return '';
    }
    $digits = preg_replace('/\D+/', '', $trimmed);
    if (strlen($digits) === 10) {
        return substr($digits, 0, 3) . '-' . substr($digits, 3, 3) . '-' . substr($digits, 6, 4);
    }
    if (strlen($digits) === 11 && $digits[0] === '1') {
        $d10 = substr($digits, 1);
        return substr($d10, 0, 3) . '-' . substr($d10, 3, 3) . '-' . substr($d10, 6, 4);
    }
    return $trimmed;
};

$customer_phone = $normalizePhone($customer_phone);
$direct_number  = $normalizePhone($direct_number);
$customer_fax   = $normalizePhone($customer_fax);

if ($customer_no !== '' && !preg_match('/^CUS-[0-9]+$/', $customer_no)) {
    echo json_encode([
        'success' => false,
        'message' => 'Customer No. must be in CUS-123 format.'
    ]);
    exit;
}

if ($customer_phone !== '' && !preg_match('/^[0-9+\-\(\)\.\s]{7,25}$/', $customer_phone)) {
    echo json_encode([
        'success' => false,
        'message' => 'Please enter a valid Pharmacy Phone number (e.g. 123-456-7890).'
    ]);
    exit;
}

if ($customer_email !== '' && !filter_var($customer_email, FILTER_VALIDATE_EMAIL)) {
    echo json_encode([
        'success' => false,
        'message' => 'Please enter a valid email address.'
    ]);
    exit;
}

if ($pharmacy_status !== 'ACTIVE' && $pharmacy_status !== 'INACTIVE') {
    $pharmacy_status = 'ACTIVE';
}

$checkDba = $conn->query("SHOW COLUMNS FROM customer LIKE 'dba'");

if (!$checkDba || $checkDba->num_rows === 0) {
    error_log('update_customer_ajax.php: missing dba column on customer table');
    http_response_code(500);
    echo json_encode([
        'success' => false,
        'message' => 'Database schema error. Please contact your administrator.'
    ]);
    exit;
}

$stmt = $conn->prepare("
    UPDATE customer
    SET
        customer_no = ?,
        customer_name = ?,
        dba = ?,
        direct_number = ?,
        customer_phone = ?,
        customer_email = ?,
        customer_fax = ?,
        shipping_address = ?,
        billing_address = ?,
        acct_payable = ?,
        customer_contact = ?,
        pharmacy_status = ?
    WHERE customer_id = ?
      AND (is_deleted = 0 OR is_deleted IS NULL)
");

if (!$stmt) {
    error_log('update_customer_ajax.php prepare failed: ' . $conn->error);
    http_response_code(500);
    echo json_encode([
        'success' => false,
        'message' => 'Unable to prepare customer update.'
    ]);
    exit;
}

$stmt->bind_param(
    "ssssssssssssi",
    $customer_no,
    $customer_name,
    $dba,
    $direct_number,
    $customer_phone,
    $customer_email,
    $customer_fax,
    $shipping_address,
    $billing_address,
    $acct_payable,
    $customer_contact,
    $pharmacy_status,
    $customer_id
);

if ($stmt->execute()) {
    echo json_encode([
        'success' => true,
        'message' => 'Customer updated successfully.'
    ]);
} else {
    error_log('update_customer_ajax.php execute failed: ' . $stmt->error);
    http_response_code(500);
    echo json_encode([
        'success' => false,
        'message' => 'Database update failed. Please try again.'
    ]);
}

$stmt->close();
$conn->close();
?>