<?php

namespace Mdash\Services;

use Mdash\Access\Roles\AdminAccess;
use Mdash\Access\Roles\OperationsAccess;
use Mdash\Database\Connection;
use mysqli;

/**
 * Pure-PHP Admin & Operations Shared Service
 * Serves /api/admin_ops.php (credit_memos, junk_files, training_list/upload/delete, users_list)
 */
class AdminOpsService
{
    public static function listCreditMemos(mysqli $conn, string $q = '', int $page = 1, int $limit = 25): array
    {
        $page = max(1, $page);
        $limit = max(1, min(200, $limit));
        $offset = ($page - 1) * $limit;

        $where = ['1=1'];
        $types = '';
        $params = [];
        if (trim($q) !== '') {
            $like = '%' . trim($q) . '%';
            $where[] = '(pharmacy_name LIKE ? OR credit_no LIKE ? OR date LIKE ?)';
            array_push($params, $like, $like, $like);
            $types .= 'sss';
        }

        $whereSql = 'WHERE ' . implode(' AND ', $where);
        $countRow = Connection::fetchOne($conn, "SELECT COUNT(*) AS total FROM credit_memo {$whereSql}", $types, $params);
        $rows = Connection::fetchAll(
            $conn,
            "SELECT creditmemo_id, customer_id, date, pharmacy_name, credit_no, balance_credit, creditfile, IRfile
             FROM credit_memo
             {$whereSql}
             ORDER BY date DESC, creditmemo_id DESC
             LIMIT ?, ?",
            $types . 'ii',
            array_merge($params, [$offset, $limit])
        );

        foreach ($rows as &$r) {
            $id = (int)$r['creditmemo_id'];
            $hasCm = !empty($r['creditfile']);
            $hasIr = !empty($r['IRfile']);
            $r['cm_view_url'] = $hasCm
                ? '/table_settings/download_document.php?type=credit_memo&id=' . $id . '&inline=1'
                : '';
            $r['cm_download_url'] = $hasCm
                ? '/table_settings/download_document.php?type=credit_memo&id=' . $id
                : '';
            $r['generated_pdf_url'] = '/table_settings/erp_so_pdf.php?type=cm&id=' . $id;
            $r['generated_download_url'] = '/table_settings/erp_so_pdf.php?type=cm&id=' . $id . '&download=1';
            $r['ir_view_url'] = $hasIr
                ? '/table_settings/download_document.php?type=incident_report&id=' . $id . '&inline=1'
                : '';
            $r['ir_download_url'] = $hasIr
                ? '/table_settings/download_document.php?type=incident_report&id=' . $id
                : '';
        }
        unset($r);

        return [
            'rows'  => $rows,
            'total' => (int)($countRow['total'] ?? 0),
        ];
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
        if (strlen($cleanCode) < 4 || strlen($cleanCode) > 32) {
            throw new \InvalidArgumentException('Vault Code must be between 4 and 32 characters.');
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
}
