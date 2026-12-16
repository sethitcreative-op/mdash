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

$emp_id       = isset($_POST['emp_id']) ? (int)$_POST['emp_id'] : 0;
$emp_name     = trim((string)($_POST['emp_name'] ?? ''));
$emp_user     = trim((string)($_POST['emp_user'] ?? ''));
$email        = strtolower(trim((string)($_POST['email'] ?? '')));
$emp_type     = strtoupper(trim((string)($_POST['emp_type'] ?? '')));
$password     = (string)($_POST['password'] ?? '');
$unblock_user = (string)($_POST['unblock_user'] ?? '');
$paymentSecurityCode = trim((string)($_POST['payment_security_code'] ?? ''));
$clearPaymentCode = (string)($_POST['clear_payment_security_code'] ?? '') === '1';
$hasAgingPermInput = array_key_exists('can_manage_aging_periods', $_POST);
$canManageAging = ($emp_type === 'ACCOUNTING' && (string)($_POST['can_manage_aging_periods'] ?? '') === '1') ? 1 : 0;

$allowedRoles = \Mdash\Access\RoleGuard::ALL_ROLES;

if ($emp_id <= 0) {
    echo json_encode(['success' => false, 'message' => 'Missing or invalid employee ID']);
    exit;
}
if ($emp_name === '' || $emp_user === '' || $email === '' || $emp_type === '') {
    echo json_encode(['success' => false, 'message' => 'All required fields must be filled']);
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
if ($password !== '' && strlen($password) < 6) {
    echo json_encode(['success' => false, 'message' => 'New password must be at least 6 characters']);
    exit;
}

$photoPath = null;
$uploadDir = MDASH_PUBLIC_ROOT . '/img/userspic/';

if (isset($_FILES['photo']) && $_FILES['photo']['error'] !== UPLOAD_ERR_NO_FILE) {
    $imgCheck = mdash_validate_image_upload($_FILES['photo'], 5 * 1024 * 1024);
    if (!$imgCheck['ok']) {
        echo json_encode(['success' => false, 'message' => $imgCheck['error']]);
        exit;
    }

    if (!is_dir($uploadDir)) {
        mkdir($uploadDir, 0755, true);
    }

    $photoFileName = 'emp_' . $emp_id . '_' . bin2hex(random_bytes(6)) . '.' . $imgCheck['ext'];
    $targetFile = $uploadDir . $photoFileName;

    if (!move_uploaded_file($_FILES['photo']['tmp_name'], $targetFile)) {
        echo json_encode(['success' => false, 'message' => 'Failed to upload image']);
        exit;
    }

    $photoPath = $photoFileName;
}

try {
    // Check uniqueness for username/email excluding current emp_id
    $dup = $conn->prepare("SELECT emp_id FROM user WHERE (emp_user = ? OR LOWER(email) = ?) AND emp_id <> ? LIMIT 1");
    $dup->bind_param('ssi', $emp_user, $email, $emp_id);
    $dup->execute();
    if ($dup->get_result()->num_rows > 0) {
        $dup->close();
        if ($photoPath && file_exists($uploadDir . $photoPath)) {
            @unlink($uploadDir . $photoPath);
        }
        echo json_encode(['success' => false, 'message' => 'Username or email is already used by another employee']);
        exit;
    }
    $dup->close();

    $updates = [];
    $types = '';
    $params = [];

    $updates[] = 'emp_name = ?';
    $types .= 's';
    $params[] = $emp_name;

    $updates[] = 'emp_user = ?';
    $types .= 's';
    $params[] = $emp_user;

    $updates[] = 'email = ?';
    $types .= 's';
    $params[] = $email;

    $updates[] = 'emp_type = ?';
    $types .= 's';
    $params[] = $emp_type;

    if ($password !== '') {
        $hashedPassword = password_hash($password, PASSWORD_DEFAULT);
        $updates[] = 'emp_pass = ?';
        $types .= 's';
        $params[] = $hashedPassword;
    }

    if ($photoPath !== null) {
        $updates[] = 'photo = ?';
        $types .= 's';
        $params[] = $photoPath;
    }

    if ($unblock_user === '1') {
        $updates[] = 'is_blocked = ?';
        if (\Mdash\Database\Connection::columnExists($conn, 'user', 'can_manage_aging_periods')) {
        if ($emp_type !== 'ACCOUNTING') {
            $updates[] = 'can_manage_aging_periods = 0';
        } elseif ($hasAgingPermInput) {
            $updates[] = 'can_manage_aging_periods = ?';
            $types .= 'i';
            $params[] = $canManageAging;
        }
    }

    $types .= 'i';
        $params[] = 0;
    }

    if (\Mdash\Database\Connection::columnExists($conn, 'user', 'payment_security_code')) {
        if ($clearPaymentCode || !in_array($emp_type, ['ADMIN', 'ACCOUNTING'], true)) {
            $updates[] = 'payment_security_code = NULL';
            $updates[] = 'payment_security_code_updated_at = NULL';
        } elseif ($paymentSecurityCode !== '') {
            $updates[] = 'payment_security_code = ?';
            $types .= 's';
            $params[] = password_hash($paymentSecurityCode, PASSWORD_DEFAULT);
            $updates[] = 'payment_security_code_updated_at = NOW()';
        }
    }

    if (\Mdash\Database\Connection::columnExists($conn, 'user', 'can_manage_aging_periods')) {
        if ($emp_type !== 'ACCOUNTING') {
            $updates[] = 'can_manage_aging_periods = 0';
        } elseif ($hasAgingPermInput) {
            $updates[] = 'can_manage_aging_periods = ?';
            $types .= 'i';
            $params[] = $canManageAging;
        }
    }

    $types .= 'i';
    $params[] = $emp_id;

    $query = 'UPDATE user SET ' . implode(', ', $updates) . ' WHERE emp_id = ?';
    $stmt = $conn->prepare($query);
    if (!$stmt) {
        throw new Exception($conn->error);
    }

    $stmt->bind_param($types, ...$params);
    if (!$stmt->execute()) {
        throw new Exception($stmt->error);
    }
    $affected = $stmt->affected_rows;
    $stmt->close();

    if ($unblock_user === '1') {
        mdash_rate_limit_reset($conn, 'login_email', $email);
        mdash_rate_limit_reset($conn, 'otp_user', (string)$emp_id);
    }

    if ($paymentSecurityCode !== '' || $clearPaymentCode || !in_array($emp_type, ['ADMIN', 'ACCOUNTING'], true)) {
        mdash_rate_limit_reset($conn, 'payment_gate', (string)$emp_id);
        if (($clearPaymentCode || !in_array($emp_type, ['ADMIN', 'ACCOUNTING'], true)) && $emp_id === (int)($_SESSION['user_id'] ?? 0)) {
            unset($_SESSION['payment_gate_unlocked_at'], $_SESSION['payment_gate_user_id']);
        }
    }

    // Audit log
    $actorName = (string)($_SESSION['full_name'] ?? $_SESSION['username'] ?? 'Admin');
    $actorUser = (string)($_SESSION['username'] ?? '');
    $changes = [];
    if ($password !== '') {
        $changes[] = 'password changed';
    }
    if ($unblock_user === '1') {
        $changes[] = 'account unblocked';
    }
    if ($paymentSecurityCode !== '') {
        $changes[] = 'payment security code updated';
    } elseif ($clearPaymentCode) {
        $changes[] = 'payment security code cleared';
    }
    if ($hasAgingPermInput && $emp_type === 'ACCOUNTING') {
        $changes[] = $canManageAging === 1 ? 'aging period close/reopen enabled' : 'aging period close/reopen disabled';
    }
    $suffix = !empty($changes) ? ' [' . implode(', ', $changes) . ']' : '';
    $logDesc = "{$actorName} updated user #{$emp_id} ({$emp_user}, role: {$emp_type}){$suffix}";
    $logType = 'User Management';
    $logStmt = @$conn->prepare("INSERT INTO log_entries (date, description, log_type, username) VALUES (NOW(), ?, ?, ?)");
    if ($logStmt) {
        $logStmt->bind_param('sss', $logDesc, $logType, $actorUser);
        $logStmt->execute();
        $logStmt->close();
    }

    if ($affected > 0) {
        echo json_encode(['success' => true, 'message' => 'Employee updated successfully!']);
    } else {
        echo json_encode(['success' => true, 'message' => 'No changes made']);
    }
} catch (Exception $e) {
    error_log('update_user_info error: ' . $e->getMessage());
    if ($photoPath && file_exists($uploadDir . $photoPath)) {
        @unlink($uploadDir . $photoPath);
    }
    http_response_code(500);
    echo json_encode(['success' => false, 'message' => 'Failed to update employee. Please try again.']);
} finally {
    if (isset($conn) && $conn instanceof mysqli) {
        $conn->close();
    }
}
