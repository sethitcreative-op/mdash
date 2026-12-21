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
    public const PASSWORD_POLICY_REGEX = '/^(?=.*[a-z])(?=.*[A-Z])(?=.*\d)(?=.*[^A-Za-z0-9\s])\S{8,128}$/';
    private const OTP_TIMEZONE = 'Asia/Manila';

    public static function ensureAuthSecuritySchema(mysqli $conn): void
    {
        Connection::runSchemaOnce($conn, 'schema_v_auth_security', '1', static function (mysqli $db): void {
            if (!Connection::tableExists($db, 'user')) {
                return;
            }
            if (!Connection::columnExists($db, 'user', 'session_version')) {
                try {
                    @$db->query("ALTER TABLE `user` ADD COLUMN `session_version` INT NOT NULL DEFAULT 1");
                } catch (\Throwable $e) {
                    // Ignore if DDL restricted
                }
            }
            try {
                $col = Connection::fetchOne(
                    $db,
                    "SELECT CHARACTER_MAXIMUM_LENGTH AS max_len FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'user' AND COLUMN_NAME = 'otp_code' LIMIT 1"
                );
                if ($col && (int)($col['max_len'] ?? 0) < 255) {
                    @$db->query("ALTER TABLE `user` MODIFY COLUMN `otp_code` VARCHAR(255) NULL DEFAULT NULL");
                }
            } catch (\Throwable $e) {
                // Ignore if DDL restricted
            }
        });
    }

    public static function bumpSessionVersion(mysqli $conn, int $empId): int
    {
        if ($empId <= 0 || !Connection::columnExists($conn, 'user', 'session_version')) {
            return 1;
        }
        Connection::execute(
            $conn,
            'UPDATE user SET session_version = COALESCE(session_version, 1) + 1 WHERE emp_id = ?',
            'i',
            [$empId]
        );
        $row = Connection::fetchOne($conn, 'SELECT session_version FROM user WHERE emp_id = ? LIMIT 1', 'i', [$empId]);
        return (int)($row['session_version'] ?? 1);
    }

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
        date_default_timezone_set('America/New_York');
        self::ensureAuthSecuritySchema($conn);

        $emailCfg = mdash_email_config();
        $adminEmail = CompanySettingsService::getAdminSecurityEmail($conn);
        $smtpUser   = $emailCfg['username'];
        $smtpPass   = $emailCfg['password'];
        $smtpHost   = $emailCfg['host'];
        $smtpPort   = $emailCfg['port'];
        $clientIp   = mdash_get_client_ip();

        // Step 1: Email + Password -> OTP dispatch
        if (isset($post['email'], $post['password'])) {
            $email = strtolower(trim((string)$post['email']));
            $password = (string)$post['password'];

            if ($email === '' || trim($password) === '' || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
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

            $rows = Connection::fetchAll(
                $conn,
                "SELECT * FROM user
                 WHERE LOWER(TRIM(COALESCE(email, ''))) = ?
                    OR LOWER(TRIM(COALESCE(emp_user, ''))) = ?
                 ORDER BY (LOWER(TRIM(COALESCE(email, ''))) = ?) DESC, emp_id ASC",
                'sss',
                [$email, $email, $email]
            );
            if (!empty($rows)) {
                $matchedRow = null;
                $primaryUnblockedRow = null;
                $allBlocked = true;

                foreach ($rows as $candidate) {
                    if (isset($candidate['is_blocked']) && (int)$candidate['is_blocked'] === 1) {
                        continue;
                    }
                    $allBlocked = false;
                    if ($primaryUnblockedRow === null) {
                        $primaryUnblockedRow = $candidate;
                    }
                    if (self::verifyUserPasswordAndUpgrade($conn, (int)$candidate['emp_id'], $password, (string)($candidate['emp_pass'] ?? ''))) {
                        $matchedRow = $candidate;
                        break;
                    }
                }

                if ($allBlocked) {
                    $firstRow = $rows[0];
                    AuditLogService::writeActivity($conn, "{$email} blocked login attempt from {$clientIp}.", 'Login', $firstRow['emp_user'] ?? null);
                    return [
                        'status'  => 'error',
                        'message' => self::blockedAccountMessage($conn),
                    ];
                }

                $row = $matchedRow ?? $primaryUnblockedRow;
                if ($matchedRow !== null) {
                    mdash_rate_limit_reset($conn, 'login_email', $email);
                    mdash_rate_limit_reset($conn, 'login_ip', $clientIp);
                    mdash_rate_limit_reset($conn, 'otp_user', (string)$row['emp_id']);

                    AuditLogService::writeActivity($conn, "{$email} successfully authenticated and requested OTP.", 'Login', $row['emp_user'] ?? null);

                    $_SESSION['temp_user_id']   = (int)$row['emp_id'];
                    $_SESSION['temp_email']     = strtolower(trim((string)($row['email'] ?? $email))) ?: $email;
                    $_SESSION['temp_user_type'] = $row['emp_type'] ?? '';
                    $_SESSION['temp_user_name'] = $row['emp_name'] ?? '';

                    $otpTz = new DateTimeZone(self::OTP_TIMEZONE);
                    $now = new DateTime('now', $otpTz);
                    $expiry = self::computeNextOtpExpiry($now);

                    $existingOtp = trim((string)($row['otp_code'] ?? ''));
                    $existingExpiry = self::parseOtpExpiry($row['otp_expiry'] ?? null, $otpTz);

                    $needNewOtp = ($existingOtp === '' || !$existingExpiry || $now >= $existingExpiry);
                    if ($needNewOtp) {
                        $otpColInfo = Connection::fetchOne(
                            $conn,
                            "SELECT CHARACTER_MAXIMUM_LENGTH AS max_len FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'user' AND COLUMN_NAME = 'otp_code' LIMIT 1"
                        );
                        if ($otpColInfo && (int)($otpColInfo['max_len'] ?? 0) < 60) {
                            error_log('CRITICAL: user.otp_code column is too short for password_hash(). Run migration 015_audit_remediation.sql.');
                            return [
                                'status'  => 'error',
                                'message' => 'Authentication schema update required. Please contact your administrator.',
                            ];
                        }
                        if ($adminEmail === '' || !filter_var($adminEmail, FILTER_VALIDATE_EMAIL)) {
                            error_log("OTP email skipped for {$email} (admin/OTP recipient email is not configured).");
                            return [
                                'status'  => 'error',
                                'message' => 'Administrator OTP email is not configured. Please ask an Admin to set it in Company Settings or server config.',
                            ];
                        }
                        if (!class_exists(\PHPMailer\PHPMailer\PHPMailer::class) || $smtpUser === '' || $smtpPass === '') {
                            error_log("OTP email skipped for {$email} (PHPMailer or SMTP config missing).");
                            return [
                                'status'  => 'error',
                                'message' => 'Could not send OTP email. Please ensure SMTP settings and PHPMailer are configured.',
                            ];
                        }

                        $otp = (string)random_int(100000, 999999);
                        $otpHash = password_hash($otp, PASSWORD_DEFAULT);
                        $otpExpiry = $expiry->format('Y-m-d H:i:s');
                        $expiryDisplay = $expiry->format('F j, Y \a\t g:i A');

                        $safeEmpUser = htmlspecialchars((string)($row['emp_user'] ?? ''), ENT_QUOTES, 'UTF-8');
                        $safeEmpName = htmlspecialchars((string)($row['emp_name'] ?? ''), ENT_QUOTES, 'UTF-8');
                        $safeSubjectName = preg_replace('/[\r\n]+/', ' ', (string)($row['emp_name'] ?? ''));

                        $mail = new \PHPMailer\PHPMailer\PHPMailer(true);
                        try {
                            $mail->isSMTP();
                            $mail->Host       = $smtpHost;
                            $mail->SMTPAuth   = true;
                            $mail->Username   = $smtpUser;
                            $mail->Password   = $smtpPass;
                            $mail->SMTPSecure = ($smtpPort === 465)
                                ? \PHPMailer\PHPMailer\PHPMailer::ENCRYPTION_SMTPS
                                : \PHPMailer\PHPMailer\PHPMailer::ENCRYPTION_STARTTLS;
                            $mail->Port       = $smtpPort;
                            $mail->Timeout    = 15;

                            $companyCfg = CompanySettingsService::getSettings($conn, true);
                            $siteBrand = trim((string)($companyCfg['website_name'] ?? '')) ?: 'MDASH';
                            $mail->setFrom($smtpUser, strtoupper($siteBrand) . ' AUTHENTICATION');
                            $mail->addAddress($adminEmail);
                            $mail->isHTML(true);
                            $mail->Subject = $siteBrand . ' OTP for ' . $safeSubjectName;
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

                        Connection::execute(
                            $conn,
                            'UPDATE user SET otp_code = ?, otp_expiry = ? WHERE emp_id = ?',
                            'ssi',
                            [$otpHash, $otpExpiry, (int)$row['emp_id']]
                        );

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
                        self::bumpSessionVersion($conn, (int)$row['emp_id']);
                    } catch (\Throwable $blockErr) {
                        error_log('is_blocked update skipped: ' . $blockErr->getMessage());
                    }
                    mdash_rate_limit_set_lock($conn, 'login_email', $email, 900);
                    AuditLogService::writeActivity($conn, "{$email} failed to login: Incorrect password (Attempt {$attempts}) from {$clientIp}. Account blocked.", 'Login', $row['emp_user'] ?? null);
                    return ['status' => 'error', 'message' => self::blockedAccountMessage($conn)];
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
                return ['status' => 'error', 'message' => self::blockedAccountMessage($conn)];
            }

            $otpTz = new DateTimeZone(self::OTP_TIMEZONE);
            $now = new DateTime('now', $otpTz);
            $storedOtp = trim((string)($user['otp_code'] ?? ''));
            $expiry = self::parseOtpExpiry($user['otp_expiry'] ?? null, $otpTz);

            $otpNotExpired = ($expiry !== null && $now < $expiry);
            $otpMatches = false;
            if ($storedOtp !== '') {
                $otpInfo = password_get_info($storedOtp);
                if (!empty($otpInfo['algo']) || str_starts_with($storedOtp, '$')) {
                    $otpMatches = password_verify($enteredOtp, $storedOtp);
                } else {
                    $otpMatches = hash_equals($storedOtp, $enteredOtp);
                }
            }

            if ($otpMatches && $otpNotExpired) {
                // Keep the hashed OTP active until the 7:00 AM Asia/Manila cutoff so re-logins reuse it.
                mdash_rate_limit_reset($conn, 'otp_user', (string)$userId);
                mdash_rate_limit_reset($conn, 'otp_ip', $clientIp);
                AuditLogService::writeActivity($conn, "{$email} verified OTP and logged into the system from {$clientIp}.", 'Login', $user['emp_user'] ?? null);

                session_regenerate_id(true);
                $_SESSION['csrf_token']      = bin2hex(random_bytes(32));
                $_SESSION['logged_in']       = true;
                $_SESSION['user_id']         = (int)$user['emp_id'];
                $_SESSION['full_name']       = $user['emp_name'] ?? '';
                $_SESSION['user_type']       = strtoupper(trim((string)($user['emp_type'] ?? '')));
                $_SESSION['username']        = $user['emp_user'] ?? '';
                $_SESSION['email']           = $user['email'] ?? '';
                $_SESSION['photo']           = $user['photo'] ?? '';
                $_SESSION['session_version'] = (int)($user['session_version'] ?? 1);

                $nowEastern = new DateTime('now', new DateTimeZone('America/New_York'));
                $sessionExpiry = new DateTime('tomorrow 7:00', new DateTimeZone('America/New_York'));
                if ((int)$nowEastern->format('G') < 7) {
                    $sessionExpiry = new DateTime('today 7:00', new DateTimeZone('America/New_York'));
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

    public static function verifyUniversalSettingPassword(mysqli $conn, string $password): array
    {
        if (!Connection::tableExists($conn, 'system_settings')) {
            return ['configured' => false, 'valid' => false];
        }
        $setting = Connection::fetchOne($conn, "SELECT setting_value FROM system_settings WHERE setting_key = 'universal_password' LIMIT 1");
        $storedHash = isset($setting['setting_value']) ? (string)$setting['setting_value'] : '';
        if ($storedHash === '') {
            return ['configured' => false, 'valid' => false];
        }
        return [
            'configured' => true,
            'valid'      => $password !== '' && password_verify($password, $storedHash),
        ];
    }

    public static function verifyUniversalOrCurrentPassword(mysqli $conn, int $userId, string $input): array
    {
        $rl = mdash_rate_limit_check($conn, 'universal_pwd', (string)$userId);
        if ($rl['blocked']) {
            $mins = max(1, (int)ceil($rl['retry_after'] / 60));
            return ['success' => false, 'code' => 429, 'message' => "Too many failed attempts. Please try again in {$mins} minute(s)."];
        }

        $verified = false;
        $user = Connection::fetchOne($conn, 'SELECT emp_pass FROM user WHERE emp_id = ? LIMIT 1', 'i', [$userId]);
        if ($user && self::verifyUserPasswordAndUpgrade($conn, $userId, $input, (string)($user['emp_pass'] ?? ''))) {
            $verified = true;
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
        return ['success' => false, 'code' => 200, 'message' => 'Incorrect current password.'];
    }

    public static function updateOwnPassword(mysqli $conn, int $userId, string $newPwd): array
    {
        self::ensureAuthSecuritySchema($conn);
        if (empty($_SESSION['universal_verified']) || (time() - (int)$_SESSION['universal_verified']) > 600) {
            return ['success' => false, 'code' => 403, 'message' => 'Please verify your current password first.'];
        }
        if (!preg_match(self::PASSWORD_POLICY_REGEX, $newPwd)) {
            return ['success' => false, 'code' => 400, 'message' => 'Password must be 8–128 non-space chars with uppercase, lowercase, digit, and special character.'];
        }

        $hashed = password_hash($newPwd, PASSWORD_DEFAULT);
        Connection::execute($conn, 'UPDATE user SET emp_pass = ? WHERE emp_id = ?', 'si', [$hashed, $userId]);
        $newVer = self::bumpSessionVersion($conn, $userId);
        if ((int)($_SESSION['user_id'] ?? 0) === $userId) {
            session_regenerate_id(true);
            $_SESSION['session_version'] = $newVer;
        }
        unset($_SESSION['universal_verified']);

        $actor = (string)($_SESSION['full_name'] ?? $_SESSION['username'] ?? 'User');
        AuditLogService::writeActivity($conn, "{$actor} updated their own account password.", 'Security');
        return ['success' => true, 'message' => 'Password updated successfully.'];
    }

    /**
     * Verify a submitted password against a stored password_hash() value, with safe
     * fallback for legacy/trimmed hashes or unhashed entries that are upgraded on login.
     *
     * @return array{matched: bool, needs_upgrade: bool}
     */
    public static function verifyUserPasswordValue(string $password, string $storedHash): array
    {
        $trimmedStored = trim($storedHash);
        if ($password === '' || $trimmedStored === '') {
            return ['matched' => false, 'needs_upgrade' => false];
        }

        $info = password_get_info($trimmedStored);
        if (!empty($info['algo'])) {
            if (password_verify($password, $trimmedStored)) {
                return [
                    'matched'       => true,
                    'needs_upgrade' => ($trimmedStored !== $storedHash) || password_needs_rehash($trimmedStored, PASSWORD_DEFAULT),
                ];
            }
            return ['matched' => false, 'needs_upgrade' => false];
        }

        // Never treat unrecognized $-prefixed hashes (e.g. truncated bcrypt) as plaintext.
        if ($trimmedStored[0] === '$') {
            if (password_verify($password, $trimmedStored)) {
                return ['matched' => true, 'needs_upgrade' => true];
            }
            if (strlen($trimmedStored) < 60 && strpos($trimmedStored, '$2') === 0) {
                error_log('AuthService warning: truncated bcrypt hash detected in user.emp_pass (length ' . strlen($trimmedStored) . ').');
            }
            return ['matched' => false, 'needs_upgrade' => false];
        }

        $legacyAlgos = [32 => 'md5', 40 => 'sha1', 64 => 'sha256'];
        $len = strlen($trimmedStored);
        if (isset($legacyAlgos[$len]) && ctype_xdigit($trimmedStored)) {
            return [
                'matched'       => hash_equals(strtolower($trimmedStored), hash($legacyAlgos[$len], $password)),
                'needs_upgrade' => true,
            ];
        }

        return [
            'matched'       => hash_equals($storedHash, $password),
            'needs_upgrade' => true,
        ];
    }

    /**
     * Compute the next 7:00 AM cutoff in the OTP timezone.
     */
    private static function computeNextOtpExpiry(DateTime $now): DateTime
    {
        $tz = $now->getTimezone();
        $expiry = new DateTime($now->format('Y-m-d') . ' 07:00:00', $tz);
        if ((int)$now->format('G') >= 7) {
            $expiry->modify('+1 day');
        }
        return $expiry;
    }

    /**
     * Parse a stored otp_expiry DATETIME string in the OTP timezone.
     */
    private static function parseOtpExpiry($rawExpiry, DateTimeZone $tz): ?DateTime
    {
        $value = trim((string)$rawExpiry);
        if ($value === '') {
            return null;
        }
        try {
            return new DateTime($value, $tz);
        } catch (\Throwable $e) {
            return null;
        }
    }

    private static function blockedAccountMessage(mysqli $conn): string
    {
        $supportEmail = CompanySettingsService::getSupportEmail($conn);
        if ($supportEmail !== '') {
            return "Account blocked. Please contact {$supportEmail} to unblock.";
        }
        return 'Account blocked. Please contact your system administrator to unblock.';
    }

    private static function verifyUserPasswordAndUpgrade(mysqli $conn, int $empId, string $password, string $storedHash): bool
    {
        $res = self::verifyUserPasswordValue($password, $storedHash);
        if (!$res['matched']) {
            return false;
        }
        if ($res['needs_upgrade'] && $empId > 0) {
            try {
                $newHash = password_hash($password, PASSWORD_DEFAULT);
                if (is_string($newHash) && $newHash !== '') {
                    Connection::execute(
                        $conn,
                        'UPDATE user SET emp_pass = ? WHERE emp_id = ?',
                        'si',
                        [$newHash, $empId]
                    );
                }
            } catch (\Throwable $e) {
                error_log('AuthService password hash upgrade skipped: ' . $e->getMessage());
            }
        }
        return true;
    }
}
