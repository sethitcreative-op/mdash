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
    echo json_encode(['success' => false, 'message' => 'Invalid request method.']);
    exit;
}

verify_csrf_token();

include(MDASH_BACKEND_ROOT . '/database/connect.php');

use PHPMailer\PHPMailer\PHPMailer;
use PHPMailer\PHPMailer\Exception;

function writeSystemLog(mysqli $conn, string $description): void
{
    $actorUser = (string)($_SESSION['username'] ?? '');
    $stmt = @$conn->prepare("INSERT INTO log_entries (date, description, username) VALUES (NOW(), ?, ?)");
    if ($stmt) {
        $stmt->bind_param('ss', $description, $actorUser);
        $stmt->execute();
        $stmt->close();
    }
}

function notifyAuthorizedUsers(mysqli $conn, string $title, string $message, $createdBy): void
{
    $createdByStr = (string)$createdBy;
    $res = @$conn->query("SELECT emp_id FROM user WHERE emp_type IN ('ADMIN', 'ACCOUNTING')");
    if ($res && $res->num_rows > 0) {
        $stmt = @$conn->prepare(
            "INSERT INTO notifications (user_id, type, title, message, date, is_read, created_by, link)
             VALUES (?, 'SECURITY_ALERT', ?, ?, NOW(), 0, ?, '')"
        );
        if ($stmt) {
            while ($row = $res->fetch_assoc()) {
                $uid = (int)$row['emp_id'];
                $stmt->bind_param('isss', $uid, $title, $message, $createdByStr);
                $stmt->execute();
            }
            $stmt->close();
        }
    }
}

function getEmailConfig(): ?array
{
    $cfg = mdash_config();
    return !empty($cfg) ? $cfg : null;
}

$current_user_id   = isset($_SESSION['user_id']) ? (int)$_SESSION['user_id'] : 0;
$current_user_type = strtoupper(trim((string)($_SESSION['user_type'] ?? '')));
$actor             = (string)($_SESSION['full_name'] ?? $_SESSION['username'] ?? 'Unknown User');

$allowed_roles = ['ADMIN', 'ACCOUNTING'];
if ($current_user_id <= 0 || !in_array($current_user_type, $allowed_roles, true)) {
    $msg = "Unauthorized Access Attempt: {$actor} tried to access bulk payment password reset.";
    writeSystemLog($conn, $msg);
    notifyAuthorizedUsers($conn, 'Security Alert', $msg, 0);
    http_response_code(403);
    echo json_encode(['success' => false, 'message' => 'Unauthorized.']);
    exit;
}

$action = trim((string)($_POST['action'] ?? ''));

switch ($action) {
    case 'send_otp':
    case 'request_otp':
        $otp = (string)random_int(100000, 999999);
        $_SESSION['reset_otp_code']     = $otp;
        $_SESSION['reset_otp_expiry']   = time() + (10 * 60);
        $_SESSION['reset_otp_attempts'] = 0;
        $_SESSION['otp_verified']       = false;
        $_SESSION['login_verified']     = false;

        $emailConfig = mdash_email_config();
        $to = \Mdash\Services\CompanySettingsService::getAdminSecurityEmail($conn);

        if ($to === '' || !filter_var($to, FILTER_VALIDATE_EMAIL)) {
            http_response_code(500);
            echo json_encode(['success' => false, 'message' => 'Admin / OTP email is not configured. Please set it in Company Settings or server config.']);
            exit;
        }

        if (!class_exists(PHPMailer::class)) {
            http_response_code(500);
            echo json_encode(['success' => false, 'message' => 'Email mailer dependency is not installed. Please run composer install in backend/.']);
            exit;
        }
        if ($emailConfig['username'] === '' || $emailConfig['password'] === '') {
            http_response_code(500);
            echo json_encode(['success' => false, 'message' => 'SMTP email credentials are not configured.']);
            exit;
        }

        try {
            $mail = new PHPMailer(true);
            $mail->isSMTP();
            $mail->Host       = $emailConfig['host'];
            $mail->SMTPAuth   = true;
            $mail->Username   = $emailConfig['username'];
            $mail->Password   = $emailConfig['password'];
            $mail->SMTPSecure = PHPMailer::ENCRYPTION_STARTTLS;
            $mail->Port       = (int)$emailConfig['port'];

            $mail->setFrom($emailConfig['username'], 'MDash Portal Security');
            $mail->addAddress($to);
            $mail->isHTML(true);
            $mail->Subject = 'MDASH - Password Reset Code';

            $safeActor = htmlspecialchars($actor, ENT_QUOTES, 'UTF-8');
            $mail->Body = "
            <div style='background-color: #f4f7f6; padding: 40px 10px; font-family: Helvetica, Arial, sans-serif;'>
                <div style='max-width: 600px; margin: 0 auto; background-color: #ffffff; border-radius: 8px; border: 1px solid #e1e4e8; overflow: hidden; box-shadow: 0 4px 12px rgba(0,0,0,0.1);'>
                    <div style='background-color: #16476A; padding: 25px; text-align: center;'>
                        <h1 style='color: #ffffff; margin: 0; font-size: 24px; letter-spacing: 1px;'>MDash Portal</h1>
                    </div>
                    <div style='padding: 40px 30px;'>
                        <h2 style='color: #333333; margin-top: 0;'>Authorization Required</h2>
                        <p style='color: #555555; line-height: 1.6; font-size: 16px;'>Hello Admin,</p>
                        <p style='color: #555555; line-height: 1.6; font-size: 16px;'>
                            A request has been initiated by <strong>{$safeActor}</strong> to perform a password reset of all customer payment method passwords.
                        </p>
                        <div style='background-color: #f0f4f8; border: 1px dashed #16476A; padding: 20px; text-align: center; border-radius: 4px;'>
                            <span style='font-size: 32px; font-weight: bold; color: #16476A; letter-spacing: 8px;'>{$otp}</span>
                        </div>
                        <p style='color: #888888; font-size: 14px; text-align: center; margin-top: 30px;'>
                            This code will expire in <strong>10 minutes</strong>.
                        </p>
                    </div>
                </div>
            </div>";
            $mail->AltBody = "Authorization Code: {$otp}. Requested by {$actor}. This code expires in 10 minutes.";
            $mail->send();

            writeSystemLog($conn, "{$actor} requested an OTP for bulk payment password reset.");
            notifyAuthorizedUsers($conn, 'OTP Requested', "{$actor} requested an authorization code for a payment password reset.", $current_user_id);

            echo json_encode(['success' => true, 'message' => 'OTP sent.']);
        } catch (Exception $e) {
            error_log('set_all_passwords Mailer Error: ' . $mail->ErrorInfo);
            writeSystemLog($conn, "{$actor} failed to send OTP for bulk payment password reset.");
            http_response_code(500);
            echo json_encode(['success' => false, 'message' => 'Failed to send email.']);
        }
        exit;

    case 'verify_otp':
        $user_otp = trim((string)($_POST['otp'] ?? ''));

        $rlCheck = mdash_rate_limit_check($conn, 'bulk_reset_otp', (string)$current_user_id);
        if ($rlCheck['blocked']) {
            $mins = max(1, (int)ceil($rlCheck['retry_after'] / 60));
            http_response_code(429);
            echo json_encode(['success' => false, 'message' => "Too many failed OTP attempts. Try again in {$mins} minute(s)."]);
            exit;
        }

        if (empty($_SESSION['reset_otp_code']) || time() > (int)($_SESSION['reset_otp_expiry'] ?? 0)) {
            writeSystemLog($conn, "{$actor} bulk-reset OTP attempt failed: OTP expired.");
            echo json_encode(['success' => false, 'message' => 'OTP has expired. Please request a new code.']);
            exit;
        }

        // H7 Fix: Strict constant-time string comparison (prevents '123' == '000123' juggling)
        $storedOtp = (string)$_SESSION['reset_otp_code'];
        if (preg_match('/^\d{6}$/', $user_otp) && hash_equals($storedOtp, $user_otp)) {
            $_SESSION['otp_verified'] = true;
            unset($_SESSION['reset_otp_code'], $_SESSION['reset_otp_expiry'], $_SESSION['reset_otp_attempts']);
            mdash_rate_limit_reset($conn, 'bulk_reset_otp', (string)$current_user_id);
            writeSystemLog($conn, "{$actor} successfully verified the bulk-reset authorization OTP.");
            echo json_encode(['success' => true]);
        } else {
            $attempts = mdash_rate_limit_hit($conn, 'bulk_reset_otp', (string)$current_user_id, 0, 900);
            $_SESSION['reset_otp_attempts'] = (int)($_SESSION['reset_otp_attempts'] ?? 0) + 1;
            if ($attempts >= 5 || $_SESSION['reset_otp_attempts'] >= 5) {
                mdash_rate_limit_set_lock($conn, 'bulk_reset_otp', (string)$current_user_id, 900);
                unset($_SESSION['reset_otp_code'], $_SESSION['reset_otp_expiry']);
                writeSystemLog($conn, "{$actor} LOCKED OUT after 5 failed bulk-reset OTP attempts.");
                notifyAuthorizedUsers($conn, 'Security Alert: Bulk Reset OTP Lockout', "{$actor} failed bulk-reset OTP 5 times and was locked out.", $current_user_id);
                http_response_code(429);
                echo json_encode(['success' => false, 'message' => 'Too many failed attempts. OTP invalidated; please try again in 15 minutes.']);
                exit;
            }
            writeSystemLog($conn, "{$actor} failed bulk-reset OTP verification (Attempt #{$attempts}).");
            notifyAuthorizedUsers($conn, 'Failed OTP Attempt', "{$actor} entered an incorrect OTP during password reset authorization.", $current_user_id);
            echo json_encode(['success' => false, 'message' => 'Incorrect verification code.']);
        }
        exit;

    case 'verify_login':
        if (empty($_SESSION['otp_verified']) || $_SESSION['otp_verified'] !== true) {
            echo json_encode(['success' => false, 'message' => 'OTP verification required first.']);
            exit;
        }

        $rlLogin = mdash_rate_limit_check($conn, 'bulk_reset_login', (string)$current_user_id);
        if ($rlLogin['blocked']) {
            $mins = max(1, (int)ceil($rlLogin['retry_after'] / 60));
            http_response_code(429);
            echo json_encode(['success' => false, 'message' => "Too many failed attempts. Try again in {$mins} minute(s)."]);
            exit;
        }

        $password = (string)($_POST['login_password'] ?? '');
        try {
            $userStmt = $conn->prepare("SELECT emp_pass FROM user WHERE emp_id = ? LIMIT 1");
            $userStmt->bind_param('i', $current_user_id);
            $userStmt->execute();
            $currentUser = $userStmt->get_result()->fetch_assoc();
            $userStmt->close();

            if ($currentUser && password_verify($password, (string)$currentUser['emp_pass'])) {
                $_SESSION['login_verified'] = true;
                mdash_rate_limit_reset($conn, 'bulk_reset_login', (string)$current_user_id);
                writeSystemLog($conn, "{$actor} successfully verified login credentials for bulk payment password reset.");
                echo json_encode(['success' => true]);
            } else {
                $attempts = mdash_rate_limit_hit($conn, 'bulk_reset_login', (string)$current_user_id, 0, 900);
                if ($attempts >= 5) {
                    mdash_rate_limit_set_lock($conn, 'bulk_reset_login', (string)$current_user_id, 900);
                    unset($_SESSION['otp_verified']);
                }
                writeSystemLog($conn, "{$actor} failed login verification during bulk payment password reset (Attempt #{$attempts}).");
                notifyAuthorizedUsers($conn, 'Security Alert: Verification Failed', "{$actor} passed OTP but failed login password confirmation.", $current_user_id);
                echo json_encode(['success' => false, 'message' => 'Incorrect MDASH login password.']);
            }
        } catch (Exception $e) {
            error_log('set_all_passwords verify_login error: ' . $e->getMessage());
            http_response_code(500);
            echo json_encode(['success' => false, 'message' => 'Server error.']);
        }
        exit;

    case 'reset_password':
        if (
            empty($_SESSION['otp_verified']) || $_SESSION['otp_verified'] !== true ||
            empty($_SESSION['login_verified']) || $_SESSION['login_verified'] !== true
        ) {
            http_response_code(403);
            echo json_encode(['success' => false, 'message' => 'Security sequence incomplete.']);
            exit;
        }

        $new_password = (string)($_POST['password'] ?? '');
        if (strlen($new_password) < 8) {
            http_response_code(400);
            echo json_encode(['success' => false, 'message' => 'Password must be at least 8 characters long.']);
            exit;
        }

        try {
            $conn->begin_transaction();
            $hashed = password_hash($new_password, PASSWORD_DEFAULT);

            // H7 Fix: Support widened DATETIME column, with safe fallback if VARCHAR(7) not yet migrated
            $colInfoRes = @$conn->query("SHOW COLUMNS FROM payment LIKE 'date_password_change'");
            $colType = '';
            if ($colInfoRes && ($colRow = $colInfoRes->fetch_assoc())) {
                $colType = strtolower((string)($colRow['Type'] ?? ''));
            }
            $isLegacyVarchar7 = (strpos($colType, 'varchar(7)') !== false);

            if ($isLegacyVarchar7) {
                $dateStamp = date('Y-m');
                $stmt = $conn->prepare("UPDATE payment SET cc_password = ?, date_password_change = ?");
                $stmt->bind_param('ss', $hashed, $dateStamp);
            } else {
                $stmt = $conn->prepare("UPDATE payment SET cc_password = ?, date_password_change = NOW()");
                $stmt->bind_param('s', $hashed);
            }

            if (!$stmt || !$stmt->execute()) {
                throw new Exception($stmt ? $stmt->error : $conn->error);
            }
            $affectedRows = $stmt->affected_rows;
            $stmt->close();

            writeSystemLog($conn, "{$actor} performed a bulk password reset of payment passwords. Rows updated: {$affectedRows}.");
            $conn->commit();

            notifyAuthorizedUsers($conn, 'Password Reset Success', "Payment passwords have been updated by {$actor} ({$affectedRows} records).", $current_user_id);

            unset($_SESSION['reset_otp_code'], $_SESSION['reset_otp_expiry'], $_SESSION['reset_otp_attempts'], $_SESSION['otp_verified'], $_SESSION['login_verified']);

            echo json_encode(['success' => true, 'message' => 'All customer payment passwords updated successfully.']);
        } catch (Exception $e) {
            if (isset($conn) && $conn instanceof mysqli) {
                $conn->rollback();
            }
            error_log('set_all_passwords reset error: ' . $e->getMessage());
            writeSystemLog($conn, "{$actor} failed final bulk payment password reset update.");
            notifyAuthorizedUsers($conn, 'Password Reset ERROR', "System failed to update payment passwords during {$actor}'s request.", $current_user_id);
            http_response_code(500);
            echo json_encode(['success' => false, 'message' => 'Database error while updating passwords.']);
        }
        exit;

    default:
        http_response_code(400);
        echo json_encode(['success' => false, 'message' => 'Invalid action.']);
        exit;
}
