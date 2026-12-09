<?php

namespace Mdash\Services;

use DateTime;
use DateTimeZone;
use Mdash\Access\AuthGuard;
use Mdash\Access\RoleGuard;
use Mdash\Database\Connection;
use mysqli;

require_once MDASH_BACKEND_ROOT . '/access/SessionBootstrap.php';
require_once MDASH_BACKEND_ROOT . '/access/CsrfGuard.php';

/**
 * Pure-PHP Authentication, OTP, Session & Password Service
 */
class AuthService
{
    public static function getSessionResponse(): array
    {
        $status = AuthGuard::checkSessionStatus();
        $token = csrf_token();
        $user = $status['authenticated'] ? AuthGuard::currentUser() : null;

        return [
            'success'       => true,
            'authenticated' => (bool)$status['authenticated'] && $user !== null,
            'expired'       => (bool)$status['expired'],
            'csrf_token'    => $token,
            'user'          => $user,
        ];
    }

    public static function logout(): array
    {
        mdash_destroy_session();
        mdash_start_session();
        $token = csrf_token();
        return [
            'success'    => true,
            'csrf_token' => $token,
        ];
    }

    public static function handleLoginStep(mysqli $conn, array $post): array
    {
        mdash_start_session();
        date_default_timezone_set('Asia/Manila');

        $emailCfg = mdash_email_config();
        $adminEmail = $emailCfg['admin_email'];
        $smtpUser   = $emailCfg['username'];
        $smtpPass   = $emailCfg['password'];
        $smtpHost   = $emailCfg['host'];
        $smtpPort   = $emailCfg['port'];
        $clientIp   = mdash_get_client_ip();

        // Step 1: Email + Password -> OTP dispatch
        if (isset($post['email'], $post['password'])) {
            $email = strtolower(trim((string)$post['email']));
            $password = trim((string)$post['password']);

            if ($email === '' || $password === '' || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
                return ['status' => 'invalid', 'message' => 'Invalid email or password.'];
            }

            $emailLimit = mdash_rate_limit_check($conn, 'login_email', $email);
            $ipLimit    = mdash_rate_limit_check($conn, 'login_ip', $clientIp);
            if ($emailLimit['blocked'] || $ipLimit['blocked']) {
                $retry = max($emailLimit['retry_after'], $ipLimit['retry_after']);
                $remaining = max(1, (int)ceil($retry / 60));
                return [
                    'status'  => 'error',
                    'message' => "Too many failed attempts. Please try again in {$remaining} minute(s).",
                ];
            }

            usleep(500000);

            $row = Connection::fetchOne($conn, 'SELECT * FROM user WHERE LOWER(TRIM(email)) = ? LIMIT 1', 's', [$email]);
            if ($row) {
                if (isset($row['is_blocked']) && (int)$row['is_blocked'] === 1) {
                    AuditLogService::writeActivity($conn, "{$email} blocked login attempt from {$clientIp}.", 'Login', $row['emp_user'] ?? null);
                    return [
                        'status'  => 'error',
                        'message' => 'Account blocked. Please contact td.itcreative@impactproph.com to unblock.',
                    ];
                }

                if (password_verify($password, trim((string)$row['emp_pass']))) {
                    mdash_rate_limit_reset($conn, 'login_email', $email);
                    mdash_rate_limit_reset($conn, 'login_ip', $clientIp);
                    mdash_rate_limit_reset($conn, 'otp_user', (string)$row['emp_id']);

                    AuditLogService::writeActivity($conn, "{$email} successfully authenticated and requested OTP.", 'Login', $row['emp_user'] ?? null);

                    $_SESSION['temp_user_id']   = (int)$row['emp_id'];
                    $_SESSION['temp_email']     = $email;
                    $_SESSION['temp_user_type'] = $row['emp_type'];
                    $_SESSION['temp_user_name'] = $row['emp_name'];

                    $now = new DateTime('now', new DateTimeZone('Asia/Manila'));
                    $expiry = new DateTime('tomorrow 7:00', new DateTimeZone('Asia/Manila'));
                    if ((int)$now->format('G') < 7) {
                        $expiry = new DateTime('today 7:00', new DateTimeZone('Asia/Manila'));
                    }

                    $existingOtp = trim((string)($row['otp_code'] ?? ''));
                    $existingExpiry = null;
                    if (!empty($row['otp_expiry'])) {
                        try {
                            $existingExpiry = new DateTime((string)$row['otp_expiry'], new DateTimeZone('Asia/Manila'));
                        } catch (\Throwable $e) {
                            $existingExpiry = null;
                        }
                    }

                    $needNewOtp = ($existingOtp === '' || !$existingExpiry || $now >= $existingExpiry);
                    if ($needNewOtp) {
                        $otp = (string)random_int(100000, 999999);
                        $otpExpiry = $expiry->format('Y-m-d H:i:s');
                        Connection::execute(
                            $conn,
                            'UPDATE user SET otp_code = ?, otp_expiry = ? WHERE emp_id = ?',
                            'ssi',
                            [$otp, $otpExpiry, (int)$row['emp_id']]
                        );

                        $expiryDisplay = $expiry->format('F j, Y \a\t g:i A');
                        if (!class_exists(\PHPMailer\PHPMailer\PHPMailer::class) || $smtpUser === '' || $smtpPass === '') {
                            error_log("OTP generated for {$email} (PHPMailer or SMTP config missing).");
                            return [
                                'status'  => 'error',
                                'message' => 'Could not send OTP email. Please ensure SMTP settings and PHPMailer are configured.',
                            ];
                        }

                        $safeEmpUser = htmlspecialchars((string)$row['emp_user'], ENT_QUOTES, 'UTF-8');
                        $safeEmpName = htmlspecialchars((string)$row['emp_name'], ENT_QUOTES, 'UTF-8');
                        $safeSubjectName = preg_replace('/[\r\n]+/', ' ', (string)$row['emp_name']);

                        $mail = new \PHPMailer\PHPMailer\PHPMailer(true);
                        try {
                            $mail->isSMTP();
                            $mail->Host       = $smtpHost;
                            $mail->SMTPAuth   = true;
                            $mail->Username   = $smtpUser;
                            $mail->Password   = $smtpPass;
                            $mail->SMTPSecure = \PHPMailer\PHPMailer\PHPMailer::ENCRYPTION_STARTTLS;
                            $mail->Port       = $smtpPort;

                            $mail->setFrom($smtpUser, 'MDASH AUTHENTICATION');
                            $mail->addAddress($adminEmail);
                            $mail->isHTML(true);
                            $mail->Subject = 'MDASH OTP for ' . $safeSubjectName;
                            $mail->Body = "
                                <p><strong>Login Attempt Detected</strong></p>
                                <p>User: <strong>{$safeEmpUser}</strong> ({$safeEmpName})</p>
                                <p>OTP Code: <strong style='font-size:18px;'>{$otp}</strong></p>
                                <p>This OTP will expire on <b>{$expiryDisplay}</b>.</p>
                            ";
                            $mail->send();
                        } catch (\Throwable $e) {
                            error_log('Mail error: ' . ($mail->ErrorInfo ?: $e->getMessage()));
                            return ['status' => 'error', 'message' => 'Could not send OTP email. Please try again.'];
                        }

                        return [
                            'status'  => 'otp_sent',
                            'message' => 'New OTP sent to administrator email.',
                            'expiry'  => $expiryDisplay,
                        ];
                    }

                    return [
                        'status'  => 'otp_existing',
                        'message' => 'Existing OTP is still valid. Please request it from your administrator.',
                        'expiry'  => $existingExpiry->format('F j, Y \a\t g:i A'),
                    ];
                }

                $attempts = mdash_rate_limit_hit($conn, 'login_email', $email, 0, 3600);
                $ipAttempts = mdash_rate_limit_hit($conn, 'login_ip', $clientIp, 0, 3600);
                if ($ipAttempts >= 15) {
                    mdash_rate_limit_set_lock($conn, 'login_ip', $clientIp, 900);
                }

                if ($attempts === 2 || $attempts === 4) {
                    mdash_rate_limit_set_lock($conn, 'login_email', $email, 60);
                    AuditLogService::writeActivity($conn, "{$email} failed to login: Incorrect password (Attempt {$attempts}) from {$clientIp}. Locked out for 60s.", 'Login', $row['emp_user'] ?? null);
                    return ['status' => 'error', 'message' => 'Too many failed attempts. Please try again in 1 minute.'];
                }
                if ($attempts >= 5) {
                    try {
                        Connection::execute($conn, 'UPDATE user SET is_blocked = 1 WHERE emp_id = ?', 'i', [(int)$row['emp_id']]);
                    } catch (\Throwable $blockErr) {
                        error_log('is_blocked update skipped: ' . $blockErr->getMessage());
                    }
                    mdash_rate_limit_set_lock($conn, 'login_email', $email, 900);
                    AuditLogService::writeActivity($conn, "{$email} failed to login: Incorrect password (Attempt {$attempts}) from {$clientIp}. Account blocked.", 'Login', $row['emp_user'] ?? null);
                    return ['status' => 'error', 'message' => 'Account blocked. Please contact td.itcreative@impactproph.com to unblock.'];
                }

                AuditLogService::writeActivity($conn, "{$email} failed to login: Incorrect password from {$clientIp}.", 'Login', $row['emp_user'] ?? null);
                return ['status' => 'invalid', 'message' => 'Invalid email or password.'];
            }

            $attempts = mdash_rate_limit_hit($conn, 'login_email', $email, 0, 3600);
            $ipAttempts = mdash_rate_limit_hit($conn, 'login_ip', $clientIp, 0, 3600);
            if ($ipAttempts >= 15) {
                mdash_rate_limit_set_lock($conn, 'login_ip', $clientIp, 900);
            }
            if ($attempts === 2 || $attempts === 4) {
                mdash_rate_limit_set_lock($conn, 'login_email', $email, 60);
                AuditLogService::writeActivity($conn, "{$email} failed to login: Unknown email (Attempt {$attempts}) from {$clientIp}. Locked out for 60s.", 'Login');
                return ['status' => 'error', 'message' => 'Too many failed attempts. Please try again in 1 minute.'];
            }
            if ($attempts >= 5) {
                mdash_rate_limit_set_lock($conn, 'login_email', $email, 900);
                AuditLogService::writeActivity($conn, "{$email} failed to login: Unknown email (Attempt {$attempts}) from {$clientIp}. Locked out for 15 minutes.", 'Login');
                return ['status' => 'error', 'message' => 'Too many failed attempts. Please try again later.'];
            }

            AuditLogService::writeActivity($conn, "{$email} failed to login: Unknown email from {$clientIp}.", 'Login');
            return ['status' => 'invalid', 'message' => 'Invalid email or password.'];
        }

        // Step 2: Verify OTP
        if (isset($post['otp_code'])) {
            $enteredOtp = trim((string)$post['otp_code']);
            $userId = isset($_SESSION['temp_user_id']) ? (int)$_SESSION['temp_user_id'] : 0;
            $email = (string)($_SESSION['temp_email'] ?? 'Unknown Email');

            if ($userId <= 0) {
                return ['status' => 'error', 'message' => 'Session expired. Please log in again.'];
            }
            if (!preg_match('/^\d{6}$/', $enteredOtp)) {
                return ['status' => 'error', 'message' => 'Please enter a valid 6-digit OTP code.'];
            }

            $otpUserLimit = mdash_rate_limit_check($conn, 'otp_user', (string)$userId);
            $otpIpLimit   = mdash_rate_limit_check($conn, 'otp_ip', $clientIp);
            if ($otpUserLimit['blocked'] || $otpIpLimit['blocked']) {
                $retry = max($otpUserLimit['retry_after'], $otpIpLimit['retry_after']);
                $remaining = max(1, (int)ceil($retry / 60));
                AuditLogService::writeActivity($conn, "{$email} OTP blocked due to too many failed attempts from {$clientIp}.", 'Login');
                return ['status' => 'error', 'message' => "Too many failed attempts. Please try again in {$remaining} minute(s)."];
            }

            $user = Connection::fetchOne($conn, 'SELECT * FROM user WHERE emp_id = ? LIMIT 1', 'i', [$userId]);
            if (!$user) {
                return ['status' => 'error', 'message' => 'Could not verify user.'];
            }
            if (isset($user['is_blocked']) && (int)$user['is_blocked'] === 1) {
                return ['status' => 'error', 'message' => 'Account blocked. Please contact td.itcreative@impactproph.com to unblock.'];
            }

            $now = new DateTime('now', new DateTimeZone('Asia/Manila'));
            $storedOtp = trim((string)($user['otp_code'] ?? ''));
            $expiry = null;
            if (!empty($user['otp_expiry'])) {
                try {
                    $expiry = new DateTime((string)$user['otp_expiry'], new DateTimeZone('Asia/Manila'));
                } catch (\Throwable $e) {
                    $expiry = null;
                }
            }

            $otpNotExpired = ($expiry !== null && $now < $expiry);
            $otpMatches = ($storedOtp !== '' && hash_equals($storedOtp, $enteredOtp));

            if ($otpMatches && $otpNotExpired) {
                mdash_rate_limit_reset($conn, 'otp_user', (string)$userId);
                mdash_rate_limit_reset($conn, 'otp_ip', $clientIp);
                AuditLogService::writeActivity($conn, "{$email} verified OTP and logged into the system from {$clientIp}.", 'Login', $user['emp_user'] ?? null);

                session_regenerate_id(true);
                $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
                $_SESSION['logged_in']  = true;
                $_SESSION['user_id']    = (int)$user['emp_id'];
                $_SESSION['full_name']  = $user['emp_name'];
                $_SESSION['user_type']  = strtoupper(trim((string)$user['emp_type']));
                $_SESSION['username']   = $user['emp_user'];
                $_SESSION['email']      = $user['email'];
                $_SESSION['photo']      = $user['photo'];

                $nowManila = new DateTime('now', new DateTimeZone('Asia/Manila'));
                $sessionExpiry = new DateTime('tomorrow 7:00', new DateTimeZone('Asia/Manila'));
                if ((int)$nowManila->format('G') < 7) {
                    $sessionExpiry = new DateTime('today 7:00', new DateTimeZone('Asia/Manila'));
                }
                $_SESSION['session_expires_at'] = $sessionExpiry->getTimestamp();
                $_SESSION['last_activity'] = time();

                unset(
                    $_SESSION['temp_user_id'],
                    $_SESSION['temp_email'],
                    $_SESSION['temp_user_type'],
                    $_SESSION['temp_user_name']
                );

                $role = $_SESSION['user_type'];
                return [
                    'status'     => 'success',
                    'redirect'   => '/dashboard',
                    'role'       => $role,
                    'csrf_token' => $_SESSION['csrf_token'],
                    'user'       => AuthGuard::currentUser(),
                ];
            }

            $otpAttempts = mdash_rate_limit_hit($conn, 'otp_user', (string)$userId, 0, 900);
            $ipAttempts  = mdash_rate_limit_hit($conn, 'otp_ip', $clientIp, 0, 900);
            if ($otpAttempts >= 5) {
                mdash_rate_limit_set_lock($conn, 'otp_user', (string)$userId, 900);
                AuditLogService::writeActivity($conn, "{$email} LOCKED OUT after 5 failed OTP attempts from {$clientIp}.", 'Login', $user['emp_user'] ?? null);
            }
            if ($ipAttempts >= 15) {
                mdash_rate_limit_set_lock($conn, 'otp_ip', $clientIp, 900);
            }

            $failReason = !$otpNotExpired ? 'Expired' : 'Incorrect';
            AuditLogService::writeActivity($conn, "{$email} failed OTP verification ({$failReason}). Attempt #{$otpAttempts} from {$clientIp}.", 'Login', $user['emp_user'] ?? null);

            return [
                'status'  => 'error',
                'message' => !$otpNotExpired ? 'OTP has expired. Please log in again to request a new OTP.' : 'Invalid OTP code.',
            ];
        }

        return ['status' => 'error', 'message' => 'Invalid request.'];
    }

    public static function verifyUniversalOrCurrentPassword(mysqli $conn, int $userId, string $input): array
    {
        $rl = mdash_rate_limit_check($conn, 'universal_pwd', (string)$userId);
        if ($rl['blocked']) {
            $mins = max(1, (int)ceil($rl['retry_after'] / 60));
            return ['success' => false, 'code' => 429, 'message' => "Too many failed attempts. Please try again in {$mins} minute(s)."];
        }

        $verified = false;
        if (Connection::tableExists($conn, 'system_settings')) {
            $setting = Connection::fetchOne($conn, "SELECT setting_value FROM system_settings WHERE setting_key = 'universal_password' LIMIT 1");
            if ($setting && password_verify($input, (string)$setting['setting_value'])) {
                $verified = true;
            }
        }

        if (!$verified) {
            $user = Connection::fetchOne($conn, 'SELECT emp_pass FROM user WHERE emp_id = ? LIMIT 1', 'i', [$userId]);
            if ($user && password_verify($input, (string)$user['emp_pass'])) {
                $verified = true;
            }
        }

        if ($verified) {
            mdash_rate_limit_reset($conn, 'universal_pwd', (string)$userId);
            $_SESSION['universal_verified'] = time();
            return ['success' => true];
        }

        $attempts = mdash_rate_limit_hit($conn, 'universal_pwd', (string)$userId, 0, 900);
        if ($attempts >= 5) {
            mdash_rate_limit_set_lock($conn, 'universal_pwd', (string)$userId, 900);
        }
        return ['success' => false, 'code' => 200, 'message' => 'Incorrect Universal Password.'];
    }

    public static function updateOwnPassword(mysqli $conn, int $userId, string $newPwd): array
    {
        if (empty($_SESSION['universal_verified']) || (time() - (int)$_SESSION['universal_verified']) > 600) {
            return ['success' => false, 'code' => 403, 'message' => 'Please verify your current or universal password first.'];
        }
        if (!preg_match('/^(?=.*[a-z])(?=.*[A-Z])(?=.*\d)(?=.*[^A-Za-z0-9\s])\S{8,128}$/', $newPwd)) {
            return ['success' => false, 'code' => 400, 'message' => 'Password must be 8–128 non-space chars with uppercase, lowercase, digit, and special character.'];
        }

        $hashed = password_hash($newPwd, PASSWORD_DEFAULT);
        Connection::execute($conn, 'UPDATE user SET emp_pass = ? WHERE emp_id = ?', 'si', [$hashed, $userId]);
        unset($_SESSION['universal_verified']);

        $actor = (string)($_SESSION['full_name'] ?? $_SESSION['username'] ?? 'User');
        AuditLogService::writeActivity($conn, "{$actor} updated their own account password.", 'Security');
        return ['success' => true, 'message' => 'Password updated successfully.'];
    }
}
