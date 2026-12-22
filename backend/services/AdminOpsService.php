<?php

namespace Mdash\Services;

use Mdash\Access\RoleGuard;
use Mdash\Access\Roles\AdminAccess;
use Mdash\Access\Roles\OperationsAccess;
use Mdash\Database\Connection;
use mysqli;

require_once MDASH_BACKEND_ROOT . '/access/SessionBootstrap.php';
require_once MDASH_BACKEND_ROOT . '/access/UploadGuard.php';

/**
 * Pure-PHP Admin & Operations Shared Service
 * Serves /api/admin_ops (credit_memos, junk_files, training_list/upload/delete, users_list/user_add/user_update)
 */
class AdminOpsService
{
    public static function listCreditMemos(
        mysqli $conn,
        string $q = '',
        int $page = 1,
        int $limit = 25,
        string $status = 'All',
        int $customerId = 0,
        int $locateId = 0,
        string $locateCode = ''
    ): array {
        return CreditMemoService::listCreditMemos($conn, $q, $status, $customerId, $page, $limit, $locateId, $locateCode);
    }

    public static function listUsers(mysqli $conn): array
    {
        PaymentService::ensurePaymentModuleSchema($conn);
        $hasBlocked = Connection::columnExists($conn, 'user', 'is_blocked');
        $hasPayCode = Connection::columnExists($conn, 'user', 'payment_security_code');
        $hasAgingPerm = Connection::columnExists($conn, 'user', 'can_manage_aging_periods');
        $cols = ['emp_id', 'emp_name', 'emp_user', 'email', 'emp_type', 'photo'];
        if ($hasBlocked) {
            $cols[] = 'is_blocked';
        }
        $cols[] = $hasPayCode
            ? "(CASE WHEN payment_security_code IS NOT NULL AND payment_security_code != '' THEN 1 ELSE 0 END) AS has_payment_code"
            : '0 AS has_payment_code';
        $cols[] = $hasAgingPerm
            ? 'COALESCE(can_manage_aging_periods, 0) AS can_manage_aging_periods'
            : '0 AS can_manage_aging_periods';
        $colSql = implode(', ', $cols);
        $rows = Connection::fetchAll($conn, "SELECT {$colSql} FROM user ORDER BY emp_id ASC");
        foreach ($rows as &$r) {
            $photo = !empty($r['photo']) ? basename((string)$r['photo']) : 'default.png';
            $r['photo_url'] = '/img/userspic/' . rawurlencode($photo);
        }
        unset($r);
        return $rows;
    }

    public static function listJunkFiles(): array
    {
        return AdminAccess::listJunkFiles();
    }

    public static function listTraining(mysqli $conn): array
    {
        return OperationsAccess::listTraining($conn);
    }

    public static function uploadTraining(mysqli $conn, string $title, string $description, array $file): array
    {
        return OperationsAccess::uploadTraining($conn, $title, $description, $file);
    }

    public static function deleteTraining(mysqli $conn, int $id): bool
    {
        return OperationsAccess::deleteTraining($conn, $id);
    }

    public static function requestVaultCodeOtp(mysqli $conn, int $empId): array
    {
        if ($empId <= 0) {
            throw new \InvalidArgumentException('Missing or invalid employee ID.');
        }

        $user = Connection::fetchOne(
            $conn,
            'SELECT emp_id, emp_name, emp_user, email, emp_type FROM user WHERE emp_id = ? LIMIT 1',
            'i',
            [$empId]
        );
        if (!$user) {
            throw new \InvalidArgumentException('User account not found.');
        }

        $role = strtoupper(trim((string)($user['emp_type'] ?? '')));
        if (!in_array($role, ['ADMIN', 'ACCOUNTING'], true)) {
            throw new \InvalidArgumentException('Vault Code is only applicable for ADMIN and ACCOUNTING users.');
        }

        $targetEmail = strtolower(trim((string)($user['email'] ?? '')));
        if ($targetEmail === '' || !filter_var($targetEmail, FILTER_VALIDATE_EMAIL)) {
            throw new \InvalidArgumentException('This user does not have a valid registered email address.');
        }

        $rl = mdash_rate_limit_check($conn, 'vault_otp_req', (string)$empId);
        if ($rl['blocked']) {
            $mins = max(1, (int)ceil($rl['retry_after'] / 60));
            throw new \InvalidArgumentException("Too many OTP requests. Please try again in {$mins} minute(s).");
        }

        $existing = $_SESSION['vault_code_otp'][$empId] ?? null;
        if (is_array($existing) && isset($existing['sent_at']) && (time() - (int)$existing['sent_at']) < 30) {
            $wait = 30 - (time() - (int)$existing['sent_at']);
            throw new \InvalidArgumentException("Please wait {$wait} second(s) before requesting another OTP.");
        }

        $emailCfg = mdash_email_config();
        $smtpUser = (string)($emailCfg['username'] ?? '');
        $smtpPass = (string)($emailCfg['password'] ?? '');
        $smtpHost = (string)($emailCfg['host'] ?? 'smtp.gmail.com');
        $smtpPort = (int)($emailCfg['port'] ?? 587);

        if (!class_exists(\PHPMailer\PHPMailer\PHPMailer::class) || $smtpUser === '' || $smtpPass === '') {
            throw new \RuntimeException('Could not send OTP email. Please ensure SMTP settings and PHPMailer are configured.');
        }

        $otp = (string)random_int(100000, 999999);
        $safeEmpUser = htmlspecialchars((string)($user['emp_user'] ?? ''), ENT_QUOTES, 'UTF-8');
        $safeEmpName = htmlspecialchars((string)($user['emp_name'] ?? ''), ENT_QUOTES, 'UTF-8');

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

            $mail->setFrom($smtpUser, 'MDASH SECURITY');
            $mail->addAddress($targetEmail, (string)($user['emp_name'] ?? ''));
            $mail->isHTML(true);
            $mail->Subject = 'MDASH Payment Vault Code Change OTP';
            $mail->Body = "
                <p><strong>Payment Vault Code Change Verification</strong></p>
                <p>A request was made to change the Payment Vault Code for <strong>{$safeEmpName}</strong> (@{$safeEmpUser}).</p>
                <p>Your 6-digit OTP code is: <strong style='font-size:20px;letter-spacing:2px;'>{$otp}</strong></p>
                <p>This OTP will expire in <b>10 minutes</b>. If you did not expect this, please contact your administrator immediately.</p>
            ";
            $mail->send();
        } catch (\Throwable $e) {
            error_log('Vault OTP mail error: ' . ($mail->ErrorInfo ?: $e->getMessage()));
            throw new \RuntimeException('Could not send OTP email. Please try again.');
        }

        if (!isset($_SESSION['vault_code_otp']) || !is_array($_SESSION['vault_code_otp'])) {
            $_SESSION['vault_code_otp'] = [];
        }
        $_SESSION['vault_code_otp'][$empId] = [
            'hash'       => password_hash($otp, PASSWORD_DEFAULT),
            'email'      => $targetEmail,
            'expires_at' => time() + 600,
            'sent_at'    => time(),
            'attempts'   => 0,
        ];

        $reqHits = mdash_rate_limit_hit($conn, 'vault_otp_req', (string)$empId, 0, 900);
        if ($reqHits >= 5) {
            mdash_rate_limit_set_lock($conn, 'vault_otp_req', (string)$empId, 900);
        }

        $actorName = (string)($_SESSION['full_name'] ?? $_SESSION['username'] ?? 'Admin');
        AuditLogService::writeActivity(
            $conn,
            "{$actorName} sent a Payment Vault Code OTP to {$targetEmail} for user #{$empId} ({$user['emp_user']}).",
            'Security'
        );

        return [
            'emp_id'     => $empId,
            'email'      => $targetEmail,
            'expires_in' => 600,
        ];
    }

    public static function changeVaultCodeWithOtp(mysqli $conn, int $empId, string $otp, string $newCode): array
    {
        PaymentService::ensurePaymentModuleSchema($conn);

        if ($empId <= 0) {
            throw new \InvalidArgumentException('Missing or invalid employee ID.');
        }

        $cleanOtp = trim($otp);
        if (!preg_match('/^\d{6}$/', $cleanOtp)) {
            throw new \InvalidArgumentException('Please enter a valid 6-digit OTP code.');
        }

        $cleanCode = trim($newCode);
        if (!preg_match('/^(?=.*[a-z])(?=.*[A-Z])(?=.*\d)(?=.*[^A-Za-z0-9\s])\S{8,32}$/', $cleanCode)) {
            throw new \InvalidArgumentException('Vault Code must be 8–32 non-space chars with uppercase, lowercase, digit, and special character.');
        }

        $user = Connection::fetchOne(
            $conn,
            'SELECT emp_id, emp_name, emp_user, email, emp_type FROM user WHERE emp_id = ? LIMIT 1',
            'i',
            [$empId]
        );
        if (!$user) {
            throw new \InvalidArgumentException('User account not found.');
        }

        $role = strtoupper(trim((string)($user['emp_type'] ?? '')));
        if (!in_array($role, ['ADMIN', 'ACCOUNTING'], true)) {
            throw new \InvalidArgumentException('Vault Code is only applicable for ADMIN and ACCOUNTING users.');
        }

        $record = $_SESSION['vault_code_otp'][$empId] ?? null;
        if (!is_array($record)) {
            throw new \InvalidArgumentException('No active OTP found. Please request an OTP first.');
        }

        if (time() > (int)($record['expires_at'] ?? 0)) {
            unset($_SESSION['vault_code_otp'][$empId]);
            throw new \InvalidArgumentException('OTP has expired. Please request a new OTP.');
        }

        if ((int)($record['attempts'] ?? 0) >= 5) {
            unset($_SESSION['vault_code_otp'][$empId]);
            throw new \InvalidArgumentException('Too many invalid OTP attempts. Please request a new OTP.');
        }

        if (!password_verify($cleanOtp, (string)($record['hash'] ?? ''))) {
            $_SESSION['vault_code_otp'][$empId]['attempts'] = (int)($record['attempts'] ?? 0) + 1;
            $remaining = max(0, 5 - (int)$_SESSION['vault_code_otp'][$empId]['attempts']);
            if ($remaining === 0) {
                unset($_SESSION['vault_code_otp'][$empId]);
                throw new \InvalidArgumentException('Too many invalid OTP attempts. Please request a new OTP.');
            }
            throw new \InvalidArgumentException("Invalid OTP code. {$remaining} attempt(s) remaining.");
        }

        unset($_SESSION['vault_code_otp'][$empId]);
        mdash_rate_limit_reset($conn, 'vault_otp_req', (string)$empId);
        mdash_rate_limit_reset($conn, 'payment_gate', (string)$empId);

        $hash = password_hash($cleanCode, PASSWORD_DEFAULT);
        Connection::execute(
            $conn,
            'UPDATE user SET payment_security_code = ?, payment_security_code_updated_at = NOW() WHERE emp_id = ?',
            'si',
            [$hash, $empId]
        );

        $actorName = (string)($_SESSION['full_name'] ?? $_SESSION['username'] ?? 'Admin');
        AuditLogService::logSensitiveAccess(
            $conn,
            'PAYMENT_SECURITY_CODE_OTP_CHANGE',
            'user',
            $empId,
            null,
            'SUCCESS',
            "Updated Payment Vault Code via email OTP for {$user['emp_user']}"
        );
        AuditLogService::writeActivity(
            $conn,
            "{$actorName} updated Payment Vault Code for user #{$empId} ({$user['emp_user']}) via email OTP.",
            'Security'
        );

        return [
            'emp_id'           => $empId,
            'has_payment_code' => 1,
        ];
    }

    public static function addUser(mysqli $conn, array $input, ?array $photoFile = null): array
    {
        PaymentService::ensurePaymentModuleSchema($conn);
        AuthService::ensureAuthSecuritySchema($conn);
        $data = self::validateUserInput($input, false);

        $uploadDir = MDASH_PUBLIC_ROOT . '/img/userspic/';
        $photoFilename = self::handleUserPhotoUpload($photoFile, $uploadDir, 0);

        $hashedPassword = password_hash($data['password'], PASSWORD_DEFAULT);
        $payCodeHash = ($data['payment_security_code'] !== '' && in_array($data['emp_type'], ['ADMIN', 'ACCOUNTING'], true))
            ? password_hash($data['payment_security_code'], PASSWORD_DEFAULT)
            : null;

        $hasPayCodeCol = Connection::columnExists($conn, 'user', 'payment_security_code');
        $hasAgingPermCol = Connection::columnExists($conn, 'user', 'can_manage_aging_periods');

        $insCols = ['emp_name', 'emp_user', 'email', 'emp_pass', 'emp_type', 'photo'];
        $insPlaceholders = ['?', '?', '?', '?', '?', '?'];
        $insTypes = 'ssssss';
        $insParams = [$data['emp_name'], $data['emp_user'], $data['email'], $hashedPassword, $data['emp_type'], $photoFilename];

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
            $insParams[] = $data['can_manage_aging_periods'];
        }

        $conn->begin_transaction();
        try {
            $dupUser = Connection::fetchOne($conn, 'SELECT emp_id FROM user WHERE LOWER(TRIM(emp_user)) = LOWER(TRIM(?)) LIMIT 1 FOR UPDATE', 's', [$data['emp_user']]);
            if ($dupUser) {
                throw new \InvalidArgumentException('Username already exists');
            }
            $dupEmail = Connection::fetchOne($conn, 'SELECT emp_id FROM user WHERE LOWER(TRIM(email)) = LOWER(TRIM(?)) LIMIT 1 FOR UPDATE', 's', [$data['email']]);
            if ($dupEmail) {
                throw new \InvalidArgumentException('Email already exists');
            }

            $newId = Connection::insert(
                $conn,
                'INSERT INTO user (' . implode(', ', $insCols) . ') VALUES (' . implode(', ', $insPlaceholders) . ')',
                $insTypes,
                $insParams
            );
            $conn->commit();
        } catch (\InvalidArgumentException $e) {
            $conn->rollback();
            self::removeUploadedPhoto($uploadDir, $photoFilename);
            throw $e;
        } catch (\Throwable $e) {
            $conn->rollback();
            self::removeUploadedPhoto($uploadDir, $photoFilename);
            if (str_contains($e->getMessage(), 'Duplicate entry')) {
                throw new \InvalidArgumentException('Username or email already exists');
            }
            error_log('AdminOpsService::addUser insert error: ' . $e->getMessage());
            throw new \RuntimeException('Failed to register employee. Please try again.', 500, $e);
        }

        $actorName = (string)($_SESSION['full_name'] ?? $_SESSION['username'] ?? 'Admin');
        AuditLogService::writeActivity(
            $conn,
            "{$actorName} added new user: {$data['emp_name']} ({$data['emp_user']}) as {$data['emp_type']}",
            'User Management'
        );

        return [
            'emp_id'  => $newId,
            'message' => 'Employee Added',
        ];
    }

    public static function updateUser(mysqli $conn, int $empId, array $input, ?array $photoFile = null): array
    {
        PaymentService::ensurePaymentModuleSchema($conn);
        AuthService::ensureAuthSecuritySchema($conn);
        if ($empId <= 0) {
            throw new \InvalidArgumentException('Missing or invalid employee ID');
        }

        $data = self::validateUserInput($input, true);

        $uploadDir = MDASH_PUBLIC_ROOT . '/img/userspic/';
        $photoPath = self::handleUserPhotoUpload($photoFile, $uploadDir, $empId);
        $currentUserId = (int)($_SESSION['user_id'] ?? 0);

        $updates = [
            'emp_name = ?',
            'emp_user = ?',
            'email = ?',
            'emp_type = ?',
        ];
        $types = 'ssss';
        $params = [$data['emp_name'], $data['emp_user'], $data['email'], $data['emp_type']];

        if ($data['password'] !== '') {
            $updates[] = 'emp_pass = ?';
            $types .= 's';
            $params[] = password_hash($data['password'], PASSWORD_DEFAULT);
        }

        if ($photoPath !== null) {
            $updates[] = 'photo = ?';
            $types .= 's';
            $params[] = $photoPath;
        }

        if ($data['unblock_user']) {
            $updates[] = 'is_blocked = ?';
            $types .= 'i';
            $params[] = 0;
        }

        if (Connection::columnExists($conn, 'user', 'payment_security_code')) {
            if ($data['clear_payment_security_code'] || !in_array($data['emp_type'], ['ADMIN', 'ACCOUNTING'], true)) {
                $updates[] = 'payment_security_code = NULL';
                $updates[] = 'payment_security_code_updated_at = NULL';
            } elseif ($data['payment_security_code'] !== '') {
                $updates[] = 'payment_security_code = ?';
                $types .= 's';
                $params[] = password_hash($data['payment_security_code'], PASSWORD_DEFAULT);
                $updates[] = 'payment_security_code_updated_at = NOW()';
            }
        }

        if (Connection::columnExists($conn, 'user', 'can_manage_aging_periods')) {
            if ($data['emp_type'] !== 'ACCOUNTING') {
                $updates[] = 'can_manage_aging_periods = 0';
            } elseif ($data['has_aging_perm_input']) {
                $updates[] = 'can_manage_aging_periods = ?';
                $types .= 'i';
                $params[] = $data['can_manage_aging_periods'];
            }
        }

        $types .= 'i';
        $params[] = $empId;

        $affected = 0;
        $roleChanged = false;
        $shouldBumpSession = false;

        $conn->begin_transaction();
        try {
            $existingUser = Connection::fetchOne(
                $conn,
                'SELECT emp_id, emp_type, is_blocked FROM user WHERE emp_id = ? LIMIT 1 FOR UPDATE',
                'i',
                [$empId]
            );
            if (!$existingUser) {
                throw new \RuntimeException('Employee record not found.', 404);
            }

            $oldRole = strtoupper(trim((string)($existingUser['emp_type'] ?? '')));
            $wasBlocked = (int)($existingUser['is_blocked'] ?? 0) === 1;
            $roleChanged = ($oldRole !== $data['emp_type']);
            $shouldBumpSession = $roleChanged || $data['password'] !== '' || ($data['unblock_user'] && $wasBlocked);

            if ($oldRole === 'ADMIN' && !$wasBlocked && $data['emp_type'] !== 'ADMIN') {
                if ($empId === $currentUserId) {
                    throw new \RuntimeException('You cannot demote your own ADMIN account.', 409);
                }
                $otherAdmin = Connection::fetchOne(
                    $conn,
                    "SELECT COUNT(*) AS cnt FROM user WHERE emp_type = 'ADMIN' AND (is_blocked = 0 OR is_blocked IS NULL) AND emp_id <> ? FOR UPDATE",
                    'i',
                    [$empId]
                );
                if ((int)($otherAdmin['cnt'] ?? 0) <= 0) {
                    throw new \RuntimeException('Cannot demote the last active ADMIN account.', 409);
                }
            }

            $dup = Connection::fetchOne(
                $conn,
                'SELECT emp_id FROM user WHERE (LOWER(TRIM(emp_user)) = LOWER(TRIM(?)) OR LOWER(TRIM(email)) = LOWER(TRIM(?))) AND emp_id <> ? LIMIT 1 FOR UPDATE',
                'ssi',
                [$data['emp_user'], $data['email'], $empId]
            );
            if ($dup) {
                throw new \InvalidArgumentException('Username or email is already used by another employee');
            }

            $affected = Connection::execute(
                $conn,
                'UPDATE user SET ' . implode(', ', $updates) . ' WHERE emp_id = ?',
                $types,
                $params
            );

            if ($shouldBumpSession) {
                $newVer = AuthService::bumpSessionVersion($conn, $empId);
                if ($empId === $currentUserId && !$roleChanged && $data['password'] !== '') {
                    $_SESSION['session_version'] = $newVer;
                }
            }

            $conn->commit();
        } catch (\InvalidArgumentException $e) {
            $conn->rollback();
            self::removeUploadedPhoto($uploadDir, $photoPath);
            throw $e;
        } catch (\RuntimeException $e) {
            $conn->rollback();
            self::removeUploadedPhoto($uploadDir, $photoPath);
            throw $e;
        } catch (\Throwable $e) {
            $conn->rollback();
            self::removeUploadedPhoto($uploadDir, $photoPath);
            if (str_contains($e->getMessage(), 'Duplicate entry')) {
                throw new \InvalidArgumentException('Username or email is already used by another employee');
            }
            error_log('AdminOpsService::updateUser error: ' . $e->getMessage());
            throw new \RuntimeException('Failed to update employee. Please try again.', 500, $e);
        }

        if ($data['unblock_user']) {
            mdash_rate_limit_reset($conn, 'login_email', $data['email']);
            mdash_rate_limit_reset($conn, 'otp_user', (string)$empId);
        }

        if (
            $data['payment_security_code'] !== '' ||
            $data['clear_payment_security_code'] ||
            !in_array($data['emp_type'], ['ADMIN', 'ACCOUNTING'], true)
        ) {
            mdash_rate_limit_reset($conn, 'payment_gate', (string)$empId);
            if (
                ($data['clear_payment_security_code'] || !in_array($data['emp_type'], ['ADMIN', 'ACCOUNTING'], true)) &&
                $empId === (int)($_SESSION['user_id'] ?? 0)
            ) {
                unset($_SESSION['payment_gate_unlocked_at'], $_SESSION['payment_gate_user_id']);
            }
        }

        $actorName = (string)($_SESSION['full_name'] ?? $_SESSION['username'] ?? 'Admin');
        $changes = [];
        if ($data['password'] !== '') {
            $changes[] = 'password changed';
        }
        if ($data['unblock_user']) {
            $changes[] = 'account unblocked';
        }
        if ($data['payment_security_code'] !== '') {
            $changes[] = 'payment security code updated';
        } elseif ($data['clear_payment_security_code']) {
            $changes[] = 'payment security code cleared';
        }
        if ($data['has_aging_perm_input'] && $data['emp_type'] === 'ACCOUNTING') {
            $changes[] = $data['can_manage_aging_periods'] === 1
                ? 'aging period close/reopen enabled'
                : 'aging period close/reopen disabled';
        }
        $suffix = !empty($changes) ? ' [' . implode(', ', $changes) . ']' : '';
        AuditLogService::writeActivity(
            $conn,
            "{$actorName} updated user #{$empId} ({$data['emp_user']}, role: {$data['emp_type']}){$suffix}",
            'User Management'
        );

        return [
            'emp_id'   => $empId,
            'affected' => $affected,
            'message'  => $affected > 0 ? 'Employee updated successfully!' : 'No changes made',
        ];
    }

    /**
     * Validate and normalize shared add/update user input fields.
     */
    private static function validateUserInput(array $input, bool $isUpdate): array
    {
        $empName = trim((string)($input['emp_name'] ?? ''));
        $empUser = trim((string)($input['emp_user'] ?? ''));
        $email = strtolower(trim((string)($input['email'] ?? '')));
        $empType = strtoupper(trim((string)($input['emp_type'] ?? '')));
        $password = (string)($input['password'] ?? '');
        $paymentSecurityCode = trim((string)($input['payment_security_code'] ?? ''));
        $clearPaymentCode = (string)($input['clear_payment_security_code'] ?? '') === '1';
        $unblockUser = (string)($input['unblock_user'] ?? '') === '1';
        $hasAgingPermInput = array_key_exists('can_manage_aging_periods', $input);
        $canManageAging = ($empType === 'ACCOUNTING' && (string)($input['can_manage_aging_periods'] ?? '') === '1') ? 1 : 0;

        if ($isUpdate) {
            if ($empName === '' || $empUser === '' || $email === '' || $empType === '') {
                throw new \InvalidArgumentException('All required fields must be filled');
            }
        } elseif ($empName === '' || $empUser === '' || $email === '' || $empType === '' || $password === '') {
            throw new \InvalidArgumentException('All fields are required');
        }

        if (!in_array($empType, RoleGuard::ALL_ROLES, true)) {
            throw new \InvalidArgumentException('Invalid role selected');
        }

        if ($paymentSecurityCode !== '') {
            if (!in_array($empType, ['ADMIN', 'ACCOUNTING'], true)) {
                throw new \InvalidArgumentException('Payment Security Code is only applicable for ADMIN and ACCOUNTING users');
            }
            if (!preg_match('/^(?=.*[a-z])(?=.*[A-Z])(?=.*\d)(?=.*[^A-Za-z0-9\s])\S{8,32}$/', $paymentSecurityCode)) {
                throw new \InvalidArgumentException('Payment Security Code must be 8–32 non-space chars with uppercase, lowercase, digit, and special character');
            }
        }

        if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
            throw new \InvalidArgumentException('Invalid email format');
        }

        if ($isUpdate) {
            if ($password !== '' && !preg_match(AuthService::PASSWORD_POLICY_REGEX, $password)) {
                throw new \InvalidArgumentException('New password must be 8–128 non-space chars with uppercase, lowercase, digit, and special character');
            }
        } elseif (!preg_match(AuthService::PASSWORD_POLICY_REGEX, $password)) {
            throw new \InvalidArgumentException('Password must be 8–128 non-space chars with uppercase, lowercase, digit, and special character');
        }

        return [
            'emp_name'                    => $empName,
            'emp_user'                    => $empUser,
            'email'                       => $email,
            'emp_type'                    => $empType,
            'password'                    => $password,
            'payment_security_code'       => $paymentSecurityCode,
            'clear_payment_security_code' => $clearPaymentCode,
            'unblock_user'                => $unblockUser,
            'has_aging_perm_input'        => $hasAgingPermInput,
            'can_manage_aging_periods'    => $canManageAging,
        ];
    }

    /**
     * Validate and move an uploaded user profile image into MDASH_PUBLIC_ROOT/img/userspic/.
     */
    private static function handleUserPhotoUpload(?array $photoFile, string $uploadDir, int $empId): ?string
    {
        if (!is_array($photoFile) || !isset($photoFile['error']) || $photoFile['error'] === UPLOAD_ERR_NO_FILE) {
            return null;
        }

        $imgCheck = mdash_validate_image_upload($photoFile, 5 * 1024 * 1024);
        if (!$imgCheck['ok']) {
            throw new \InvalidArgumentException((string)($imgCheck['error'] ?? 'Invalid photo upload'));
        }

        if (!is_dir($uploadDir) && !@mkdir($uploadDir, 0755, true) && !is_dir($uploadDir)) {
            throw new \RuntimeException('Failed to prepare user photo directory');
        }

        $prefix = $empId > 0 ? ('emp_' . $empId . '_') : 'emp_';
        $bytes = $empId > 0 ? 6 : 8;
        $filename = $prefix . bin2hex(random_bytes($bytes)) . '.' . $imgCheck['ext'];
        $targetPath = $uploadDir . $filename;

        if (!@move_uploaded_file((string)$photoFile['tmp_name'], $targetPath)) {
            throw new \RuntimeException($empId > 0 ? 'Failed to upload image' : 'Failed to upload photo');
        }

        return $filename;
    }

    private static function removeUploadedPhoto(string $uploadDir, ?string $filename): void
    {
        if ($filename !== null && $filename !== '' && is_file($uploadDir . $filename)) {
            @unlink($uploadDir . $filename);
        }
    }
}
