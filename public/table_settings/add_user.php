<?php
require_once (is_file(dirname(__DIR__) . '/backend/bootstrap/app.php') ? dirname(__DIR__) . '/backend/bootstrap/app.php' : dirname(__DIR__, 2) . '/backend/bootstrap/app.php');
error_reporting(0);
ini_set('display_errors', 0);

require_once MDASH_BACKEND_ROOT . '/access/auth_check.php';
require_once MDASH_BACKEND_ROOT . '/access/RoleGuard.php';
require_once MDASH_BACKEND_ROOT . '/access/CsrfGuard.php';
require_once MDASH_BACKEND_ROOT . '/access/UploadGuard.php';

require_role(['ADMIN']);
header('Content-Type: application/json');

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    echo json_encode(['success' => false, 'message' => 'Invalid request method']);
    exit;
}

verify_csrf_token();
include(MDASH_BACKEND_ROOT . '/database/connect.php');
\Mdash\Services\PaymentService::ensurePaymentModuleSchema($conn);

$emp_name = trim((string)($_POST['emp_name'] ?? ''));
$emp_user = trim((string)($_POST['emp_user'] ?? ''));
$email    = strtolower(trim((string)($_POST['email'] ?? '')));
$emp_type = strtoupper(trim((string)($_POST['emp_type'] ?? '')));
$password = (string)($_POST['password'] ?? '');
$paymentSecurityCode = trim((string)($_POST['payment_security_code'] ?? ''));
$canManageAging = ($emp_type === 'ACCOUNTING' && (string)($_POST['can_manage_aging_periods'] ?? '') === '1') ? 1 : 0;

$allowedRoles = \Mdash\Access\RoleGuard::ALL_ROLES;

if ($emp_name === '' || $emp_user === '' || $email === '' || $emp_type === '' || $password === '') {
    echo json_encode(['success' => false, 'message' => 'All fields are required']);
    exit;
}

if (!in_array($emp_type, $allowedRoles, true)) {
    echo json_encode(['success' => false, 'message' => 'Invalid role selected']);
    exit;
}

if ($paymentSecurityCode !== '') {
    if (!in_array($emp_type, ['ADMIN', 'ACCOUNTING'], true)) {
        echo json_encode(['success' => false, 'message' => 'Payment Security Code is only applicable for ADMIN and ACCOUNTING users']);
        exit;
    }
    if (strlen($paymentSecurityCode) < 4 || strlen($paymentSecurityCode) > 32) {
        echo json_encode(['success' => false, 'message' => 'Payment Security Code must be 4 to 32 characters']);
        exit;
    }
}

if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
    echo json_encode(['success' => false, 'message' => 'Invalid email format']);
    exit;
}

if (strlen($password) < 6) {
    echo json_encode(['success' => false, 'message' => 'Password must be at least 6 characters']);
    exit;
}

// Check if username already exists
$check_user = $conn->prepare("SELECT emp_id FROM user WHERE emp_user = ?");
$check_user->bind_param('s', $emp_user);
$check_user->execute();
if ($check_user->get_result()->num_rows > 0) {
    $check_user->close();
    echo json_encode(['success' => false, 'message' => 'Username already exists']);
    exit;
}
$check_user->close();

// Check if email already exists
$check_email = $conn->prepare("SELECT emp_id FROM user WHERE LOWER(email) = ?");
$check_email->bind_param('s', $email);
$check_email->execute();
if ($check_email->get_result()->num_rows > 0) {
    $check_email->close();
    echo json_encode(['success' => false, 'message' => 'Email already exists']);
    exit;
}
$check_email->close();

$hashed_password = password_hash($password, PASSWORD_DEFAULT);

// Handle photo upload with server-side MIME & image verification
$photo_filename = null;
$upload_dir = MDASH_PUBLIC_ROOT . '/img/userspic/';
if (isset($_FILES['photo']) && $_FILES['photo']['error'] !== UPLOAD_ERR_NO_FILE) {
    $imgCheck = mdash_validate_image_upload($_FILES['photo'], 5 * 1024 * 1024);
    if (!$imgCheck['ok']) {
        echo json_encode(['success' => false, 'message' => $imgCheck['error']]);
        exit;
    }

    if (!is_dir($upload_dir)) {
        mkdir($upload_dir, 0755, true);
    }

    $photo_filename = 'emp_' . bin2hex(random_bytes(8)) . '.' . $imgCheck['ext'];
    $upload_path = $upload_dir . $photo_filename;

    if (!move_uploaded_file($_FILES['photo']['tmp_name'], $upload_path)) {
        echo json_encode(['success' => false, 'message' => 'Failed to upload photo']);
        exit;
    }
}

$payCodeHash = ($paymentSecurityCode !== '' && in_array($emp_type, ['ADMIN', 'ACCOUNTING'], true))
    ? password_hash($paymentSecurityCode, PASSWORD_DEFAULT)
    : null;

$hasPayCodeCol = \Mdash\Database\Connection::columnExists($conn, 'user', 'payment_security_code');
$hasAgingPermCol = \Mdash\Database\Connection::columnExists($conn, 'user', 'can_manage_aging_periods');

$insCols = ['emp_name', 'emp_user', 'email', 'emp_pass', 'emp_type', 'photo'];
$insPlaceholders = ['?', '?', '?', '?', '?', '?'];
$insTypes = 'ssssss';
$insParams = [$emp_name, $emp_user, $email, $hashed_password, $emp_type, $photo_filename];

if ($payCodeHash !== null && $hasPayCodeCol) {
    $insCols[] = 'payment_security_code';
    $insPlaceholders[] = '?';
    $insTypes .= 's';
    $insParams[] = $payCodeHash;
    $insCols[] = 'payment_security_code_updated_at';
    $insPlaceholders[] = 'NOW()';
}
if ($hasAgingPermCol) {
    $insCols[] = 'can_manage_aging_periods';
    $insPlaceholders[] = '?';
    $insTypes .= 'i';
    $insParams[] = $canManageAging;
}

$stmt = $conn->prepare('INSERT INTO user (' . implode(', ', $insCols) . ') VALUES (' . implode(', ', $insPlaceholders) . ')');
$stmt->bind_param($insTypes, ...$insParams);

if ($stmt->execute()) {
    $full_name = (string)($_SESSION['full_name'] ?? $_SESSION['username'] ?? 'Admin');
    $actorUser = (string)($_SESSION['username'] ?? '');
    $log_description = $full_name . ' added new user: ' . $emp_name . ' (' . $emp_user . ') as ' . $emp_type;
    $log_type = 'User Management';

    $log_stmt = @$conn->prepare("INSERT INTO log_entries (date, description, log_type, username) VALUES (NOW(), ?, ?, ?)");
    if ($log_stmt) {
        $log_stmt->bind_param('sss', $log_description, $log_type, $actorUser);
        $log_stmt->execute();
        $log_stmt->close();
    }

    echo json_encode([
        'success' => true,
        'message' => 'Employee Added'
    ]);
} else {
    error_log('add_user insert error: ' . $conn->error);
    if ($photo_filename && file_exists($upload_dir . $photo_filename)) {
        @unlink($upload_dir . $photo_filename);
    }
    http_response_code(500);
    echo json_encode(['success' => false, 'message' => 'Failed to register employee. Please try again.']);
}

$stmt->close();
$conn->close();
