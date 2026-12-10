<?php
require_once (is_file(dirname(__DIR__) . '/backend/bootstrap/app.php') ? dirname(__DIR__) . '/backend/bootstrap/app.php' : dirname(__DIR__, 2) . '/backend/bootstrap/app.php');
ini_set('display_errors', 0);
error_reporting(0);

require_once MDASH_BACKEND_ROOT . '/access/auth_check.php';
require_once MDASH_BACKEND_ROOT . '/access/RoleGuard.php';
require_once MDASH_BACKEND_ROOT . '/access/CsrfGuard.php';

require_role(['ADMIN', 'ACCOUNTING', 'EMPLOYEE']);

header('Content-Type: application/json');

if ($_SERVER["REQUEST_METHOD"] !== "POST") {
    http_response_code(405);
    echo json_encode(["success" => false, "message" => "Invalid request method."]);
    exit;
}

verify_csrf_token();

include(MDASH_BACKEND_ROOT . '/database/connect.php');
require_once MDASH_BACKEND_ROOT . '/access/TextNormalizer.php';

$customer_number = preg_replace('/[^0-9]/', '', $_POST['customer_number'] ?? '');
$pharmacy_name = normalize_upper($_POST['pharmacy_name'] ?? '');
$direct_number = preg_replace('/[^0-9]/', '', $_POST['direct_number'] ?? '');
$phone = preg_replace('/[^0-9]/', '', $_POST['phone'] ?? '');
$email = normalize_email(filter_var($_POST['email'] ?? '', FILTER_SANITIZE_EMAIL));
$fax = preg_replace('/[^0-9]/', '', $_POST['fax'] ?? '');
$shipping_address = normalize_upper($_POST['shipping_address'] ?? '');
$billing_address = normalize_upper($_POST['billing_address'] ?? '');
$acct_payable = normalize_upper($_POST['acct_payable'] ?? '');
$contact_person = normalize_upper($_POST['contact_person'] ?? '');
$pharmacy_status = normalize_upper($_POST['pharmacy_status'] ?? '');

if (empty($pharmacy_name) || empty($phone) || empty($shipping_address) || empty($contact_person)) {
    http_response_code(400);
    echo json_encode([
        "success" => false,
        "message" => "All required fields must be filled out."
    ]);
    exit;
}

if (!empty($email) && !filter_var($email, FILTER_VALIDATE_EMAIL)) {
    http_response_code(400);
    echo json_encode([
        "success" => false,
        "message" => "Invalid email address."
    ]);
    exit;
}

if (!in_array($pharmacy_status, ['ACTIVE', 'INACTIVE'])) {
    $pharmacy_status = 'ACTIVE';
}

$check_stmt = mysqli_prepare($conn, "SELECT customer_id FROM customer WHERE (is_deleted = 0 OR is_deleted IS NULL) AND (UPPER(TRIM(customer_name)) = ? OR (LOWER(TRIM(customer_email)) = ? AND customer_email != '') OR (UPPER(TRIM(customer_no)) = ? AND customer_no != ''))");
if ($check_stmt) {
    mysqli_stmt_bind_param($check_stmt, "sss", $pharmacy_name, $email, $customer_number);
    mysqli_stmt_execute($check_stmt);
    mysqli_stmt_store_result($check_stmt);
    
    if (mysqli_stmt_num_rows($check_stmt) > 0) {
        echo json_encode([
            "success" => false,
            "message" => "Duplicated account! A customer with the same Pharmacy Name, Email, or Customer Number already exists."
        ]);
        mysqli_stmt_close($check_stmt);
        exit;
    }
    mysqli_stmt_close($check_stmt);
}

$stmt = mysqli_prepare($conn, "INSERT INTO customer (
    customer_no,
    customer_name,
    direct_number,
    customer_phone,
    customer_email,
    customer_fax,
    shipping_address,
    billing_address,
    acct_payable,
    customer_contact,
    pharmacy_status
) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)");

if (!$stmt) {
    http_response_code(500);
    echo json_encode([
        "success" => false,
        "message" => "Error preparing statement."
    ]);
    exit;
}

mysqli_stmt_bind_param(
    $stmt,
    "sssssssssss",
    $customer_number,
    $pharmacy_name,
    $direct_number,
    $phone,
    $email,
    $fax,
    $shipping_address,
    $billing_address,
    $acct_payable,
    $contact_person,
    $pharmacy_status
);

if (mysqli_stmt_execute($stmt)) {
    $full_name = $_SESSION['full_name'] ?? $_SESSION['username'] ?? 'Unknown User';

    $log_description = "$full_name added new customer: " .
        "Name: $pharmacy_name, " .
        "Customer No: $customer_number, " .
        "Direct Number: $direct_number, " .
        "Phone: $phone, " .
        "Email: $email, " .
        "Fax: $fax, " .
        "Shipping Address: $shipping_address, " .
        "Billing Address: $billing_address, " .
        "Account Payable: $acct_payable, " .
        "Contact: $contact_person, " .
        "Status: $pharmacy_status";

    $log_stmt = mysqli_prepare($conn, "INSERT INTO log_entries (date, description) VALUES (NOW(), ?)");

    if ($log_stmt) {
        mysqli_stmt_bind_param($log_stmt, "s", $log_description);
        mysqli_stmt_execute($log_stmt);
        mysqli_stmt_close($log_stmt);
    }

    echo json_encode([
        "success" => true,
        "message" => "New customer added successfully"
    ]);
} else {
    http_response_code(500);
    echo json_encode([
        "success" => false,
        "message" => "Error executing statement."
    ]);
}

mysqli_stmt_close($stmt);
mysqli_close($conn);
?>