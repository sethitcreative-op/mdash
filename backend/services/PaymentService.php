<?php

namespace Mdash\Services;

use DateTime;
use DateTimeZone;
use Mdash\Access\AuthGuard;
use Mdash\Access\RoleGuard;
use Mdash\Database\Connection;
use mysqli;

require_once MDASH_BACKEND_ROOT . '/access/SecurityCrypto.php';
require_once MDASH_BACKEND_ROOT . '/access/TextNormalizer.php';
require_once MDASH_BACKEND_ROOT . '/access/SessionBootstrap.php';
require_once MDASH_BACKEND_ROOT . '/access/UploadGuard.php';

/**
 * Pure-PHP Payment Vault, Security Gate, Manual Authorization, Import & Audit Service
 */
class PaymentService
{
    public const PAYMENT_GATE_TTL = 1800; // 30 minutes sliding window
    private static bool $schemaEnsured = false;

    public static function ensurePaymentModuleSchema(mysqli $conn): void
    {
        if (self::$schemaEnsured) {
            return;
        }
        self::$schemaEnsured = true;

        $statements = [];
        if (!Connection::columnExists($conn, 'user', 'payment_security_code')) {
            $statements[] = "ALTER TABLE `user` ADD COLUMN IF NOT EXISTS `payment_security_code` VARCHAR(255) NULL, ADD COLUMN IF NOT EXISTS `payment_security_code_updated_at` DATETIME NULL";
        }
        if (!Connection::columnExists($conn, 'user', 'can_manage_aging_periods')) {
            $statements[] = "ALTER TABLE `user` ADD COLUMN IF NOT EXISTS `can_manage_aging_periods` TINYINT(1) NOT NULL DEFAULT 0";
        }
        if (
            Connection::tableExists($conn, 'process_tracker') &&
            (!Connection::columnExists($conn, 'process_tracker', 'pay_id') || !Connection::columnExists($conn, 'process_tracker', 'auth_code'))
        ) {
            $statements[] = "ALTER TABLE `process_tracker`
                ADD COLUMN IF NOT EXISTS `pay_id` INT NULL AFTER `customer_id`,
                ADD COLUMN IF NOT EXISTS `auth_code` VARCHAR(100) NULL AFTER `trans_number`,
                ADD COLUMN IF NOT EXISTS `charged_by` INT NULL,
                ADD COLUMN IF NOT EXISTS `charged_by_name` VARCHAR(150) NULL,
                ADD COLUMN IF NOT EXISTS `receipt_emailed_to` VARCHAR(255) NULL,
                ADD COLUMN IF NOT EXISTS `receipt_emailed_at` DATETIME NULL";
        }
        if (!Connection::tableExists($conn, 'payment_charge_logs')) {
            $statements[] = "CREATE TABLE IF NOT EXISTS `payment_charge_logs` (
                `charge_log_id` INT AUTO_INCREMENT PRIMARY KEY,
                `pay_id` INT NULL,
                `customer_id` INT NOT NULL DEFAULT 0,
                `proc_trackerid` INT NULL,
                `trans_id` INT NULL,
                `erp_invoice_id` INT NULL,
                `invoice_no` VARCHAR(100) NULL,
                `card_last4` VARCHAR(16) NULL,
                `action_type` VARCHAR(60) NOT NULL,
                `amount` DECIMAL(14,2) NOT NULL DEFAULT 0.00,
                `auth_code` VARCHAR(100) NULL,
                `trans_number` VARCHAR(100) NULL,
                `status` VARCHAR(60) NULL,
                `actor_id` INT NULL,
                `actor_name` VARCHAR(150) NULL,
                `actor_role` VARCHAR(50) NULL,
                `recipient_email` VARCHAR(255) NULL,
                `details` TEXT NULL,
                `ip_address` VARCHAR(45) NULL,
                `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
                INDEX `idx_pcl_pay_created` (`pay_id`, `created_at`),
                INDEX `idx_pcl_cust_created` (`customer_id`, `created_at`),
                INDEX `idx_pcl_last4_created` (`card_last4`, `created_at`),
                INDEX `idx_pcl_proc` (`proc_trackerid`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci";
        }

        foreach ($statements as $sql) {
            try {
                @$conn->query($sql);
            } catch (\Throwable $e) {
                error_log('PaymentService schema sync skipped: ' . $e->getMessage());
            }
        }

        // Scrub any legacy stored CVV / security codes at rest (PCI-DSS compliance)
        try {
            if (Connection::tableExists($conn, 'payment') && Connection::columnExists($conn, 'payment', 'security_code')) {
                $hasLegacyCvv = Connection::fetchOne(
                    $conn,
                    'SELECT 1 AS found FROM payment WHERE security_code IS NOT NULL OR security_code_encrypted <> 0 LIMIT 1'
                );
                if ($hasLegacyCvv) {
                    @$conn->query('UPDATE payment SET security_code = NULL, security_code_encrypted = 0 WHERE security_code IS NOT NULL OR security_code_encrypted <> 0');
                }
            }
        } catch (\Throwable $e) {
            error_log('PaymentService legacy CVV scrub skipped: ' . $e->getMessage());
        }
    }

    /**
     * Resolves a SELECT projection expression for payment expiration across both
     * legacy (`customer_exp`) and normalized (`expiration`) schemas.
     */
    public static function paymentExpSelectExpr(mysqli $conn, string $tableAlias = ''): string
    {
        $prefix = $tableAlias !== '' ? rtrim($tableAlias, '.') . '.' : '';
        $hasCustomerExp = Connection::columnExists($conn, 'payment', 'customer_exp');
        $hasExpiration  = Connection::columnExists($conn, 'payment', 'expiration');

        if ($hasCustomerExp && $hasExpiration) {
            return "COALESCE(NULLIF({$prefix}customer_exp, ''), NULLIF({$prefix}expiration, '')) AS expiration";
        }
        if ($hasCustomerExp) {
            return "{$prefix}customer_exp AS expiration";
        }
        if ($hasExpiration) {
            return "{$prefix}expiration AS expiration";
        }
        return "'' AS expiration";
    }

    // ------------------------------------------------------------------
    // Per-User Payment Module Security Gate (ADMIN & ACCOUNTING only)
    // ------------------------------------------------------------------

    public static function getSecurityGateStatus(mysqli $conn): array
    {
        self::ensurePaymentModuleSchema($conn);
        $role = RoleGuard::currentRole();
        if (!in_array($role, ['ADMIN', 'ACCOUNTING'], true)) {
            return ['allowed' => false, 'has_code' => false, 'unlocked' => false, 'updated_at' => null];
        }

        $userId = (int)($_SESSION['user_id'] ?? 0);
        if ($userId <= 0) {
            return ['allowed' => false, 'has_code' => false, 'unlocked' => false, 'updated_at' => null];
        }

        $userRow = Connection::fetchOne(
            $conn,
            'SELECT payment_security_code, payment_security_code_updated_at FROM user WHERE emp_id = ? LIMIT 1',
            'i',
            [$userId]
        );
        $storedHash = trim((string)($userRow['payment_security_code'] ?? ''));
        $hasCode = ($storedHash !== '');
        $updatedAt = $userRow['payment_security_code_updated_at'] ?? null;

        $unlockedAt = (int)($_SESSION['payment_gate_unlocked_at'] ?? 0);
        $unlockedUser = (int)($_SESSION['payment_gate_user_id'] ?? 0);
        $unlocked = $hasCode && $unlockedUser === $userId && $unlockedAt > 0 && (time() - $unlockedAt) <= self::PAYMENT_GATE_TTL;

        if ($unlocked) {
            $_SESSION['payment_gate_unlocked_at'] = time();
        } else {
            unset($_SESSION['payment_gate_unlocked_at'], $_SESSION['payment_gate_user_id']);
        }

        return [
            'allowed'    => true,
            'has_code'   => $hasCode,
            'unlocked'   => $unlocked,
            'updated_at' => $updatedAt,
        ];
    }

    public static function verifySecurityCode(mysqli $conn, string $code): array
    {
        self::ensurePaymentModuleSchema($conn);
        $role = RoleGuard::currentRole();
        $userId = (int)($_SESSION['user_id'] ?? 0);
        if ($userId <= 0 || !in_array($role, ['ADMIN', 'ACCOUNTING'], true)) {
            return ['success' => false, 'code' => 403, 'message' => 'Only Admin and Accounting roles can access Payments.'];
        }

        $rl = mdash_rate_limit_check($conn, 'payment_gate', (string)$userId);
        if ($rl['blocked']) {
            $mins = max(1, (int)ceil($rl['retry_after'] / 60));
            return ['success' => false, 'code' => 429, 'message' => "Too many failed security code attempts. Try again in {$mins} minute(s)."];
        }

        $userRow = Connection::fetchOne(
            $conn,
            'SELECT emp_name, emp_user, payment_security_code FROM user WHERE emp_id = ? LIMIT 1',
            'i',
            [$userId]
        );
        $storedHash = trim((string)($userRow['payment_security_code'] ?? ''));
        if ($storedHash === '') {
            return ['success' => false, 'code' => 400, 'has_code' => false, 'message' => 'No personal payment security code is configured yet. Please set one first.'];
        }

        $cleanCode = trim($code);
        if ($cleanCode === '' || !password_verify($cleanCode, $storedHash)) {
            $attempts = mdash_rate_limit_hit($conn, 'payment_gate', (string)$userId, 0, 900);
            if ($attempts >= 5) {
                mdash_rate_limit_set_lock($conn, 'payment_gate', (string)$userId, 900);
            }
            AuditLogService::logSensitiveAccess($conn, 'PAYMENT_GATE_FAILED', 'payment_module', null, null, 'FAILED', "Failed personal payment security code (attempt #{$attempts})");
            self::logChargeActivity($conn, [
                'action_type' => 'SECURITY_CODE_FAILED',
                'status'      => 'FAILED',
                'details'     => "Failed personal payment security code attempt #{$attempts}.",
            ]);
            return ['success' => false, 'code' => 403, 'message' => 'Incorrect personal payment security code.'];
        }

        mdash_rate_limit_reset($conn, 'payment_gate', (string)$userId);
        $_SESSION['payment_gate_unlocked_at'] = time();
        $_SESSION['payment_gate_user_id'] = $userId;

        $actor = (string)($_SESSION['full_name'] ?? $_SESSION['username'] ?? 'User');
        AuditLogService::logSensitiveAccess($conn, 'PAYMENT_GATE_UNLOCKED', 'payment_module', null, null, 'SUCCESS', 'Entered Payments module using personal security code');
        AuditLogService::writeActivity($conn, "{$actor} unlocked the Payments module using their personal security code.", 'Security');
        self::logChargeActivity($conn, [
            'action_type' => 'SECURITY_CODE_VERIFIED',
            'status'      => 'SUCCESS',
            'details'     => "{$actor} unlocked Payments module.",
        ]);

        return ['success' => true, 'code' => 200, 'unlocked' => true, 'message' => 'Payments module unlocked.'];
    }

    public static function setOwnSecurityCode(mysqli $conn, string $loginPassword, string $newCode): array
    {
        self::ensurePaymentModuleSchema($conn);
        $role = RoleGuard::currentRole();
        $userId = (int)($_SESSION['user_id'] ?? 0);
        if ($userId <= 0 || !in_array($role, ['ADMIN', 'ACCOUNTING'], true)) {
            return ['success' => false, 'code' => 403, 'message' => 'Only Admin and Accounting roles can set a Payment Security Code.'];
        }

        $cleanNew = trim($newCode);
        if (strlen($cleanNew) < 4 || strlen($cleanNew) > 32) {
            return ['success' => false, 'code' => 400, 'message' => 'Security code must be between 4 and 32 characters.'];
        }
        if (trim($loginPassword) === '') {
            return ['success' => false, 'code' => 400, 'message' => 'Your MDash login password is required to set or update your security code.'];
        }

        $userRow = Connection::fetchOne($conn, 'SELECT emp_pass FROM user WHERE emp_id = ? LIMIT 1', 'i', [$userId]);
        if (!$userRow) {
            return ['success' => false, 'code' => 404, 'message' => 'User account not found.'];
        }

        $pwdCheck = AuthService::verifyUserPasswordValue($loginPassword, (string)($userRow['emp_pass'] ?? ''));
        if (!$pwdCheck['matched']) {
            return ['success' => false, 'code' => 403, 'message' => 'Incorrect MDash login password.'];
        }

        $hash = password_hash($cleanNew, PASSWORD_DEFAULT);
        Connection::execute(
            $conn,
            'UPDATE user SET payment_security_code = ?, payment_security_code_updated_at = NOW() WHERE emp_id = ?',
            'si',
            [$hash, $userId]
        );

        mdash_rate_limit_reset($conn, 'payment_gate', (string)$userId);
        $_SESSION['payment_gate_unlocked_at'] = time();
        $_SESSION['payment_gate_user_id'] = $userId;

        $actor = (string)($_SESSION['full_name'] ?? $_SESSION['username'] ?? 'User');
        AuditLogService::logSensitiveAccess($conn, 'PAYMENT_SECURITY_CODE_SET', 'user', $userId, null, 'SUCCESS', 'Updated personal Payment Security Code');
        AuditLogService::writeActivity($conn, "{$actor} set/updated their personal Payment Security Code.", 'Security');
        self::logChargeActivity($conn, [
            'action_type' => 'SECURITY_CODE_UPDATED',
            'status'      => 'SUCCESS',
            'details'     => "{$actor} updated personal Payment Security Code.",
        ]);

        return ['success' => true, 'code' => 200, 'has_code' => true, 'unlocked' => true, 'message' => 'Personal Payment Security Code saved.'];
    }

    public static function lockSecurityGate(): void
    {
        unset($_SESSION['payment_gate_unlocked_at'], $_SESSION['payment_gate_user_id']);
    }

    public static function requirePaymentGateUnlocked(mysqli $conn): void
    {
        AuthGuard::requireAuth(true);
        RoleGuard::requireRole(['ADMIN', 'ACCOUNTING'], true);

        $st = self::getSecurityGateStatus($conn);
        if (!$st['unlocked']) {
            while (ob_get_level() > 0) {
                @ob_end_clean();
            }
            http_response_code(423);
            if (!headers_sent()) {
                header('Content-Type: application/json; charset=UTF-8');
            }
            echo json_encode([
                'success'  => false,
                'locked'   => true,
                'has_code' => $st['has_code'],
                'message'  => $st['has_code']
                    ? 'Please enter your personal Payment Security Code to continue.'
                    : 'Please set your personal Payment Security Code first.',
            ], JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
            exit;
        }
    }

    // ------------------------------------------------------------------
    // Charge & Audit Logging Helper
    // ------------------------------------------------------------------

    public static function logChargeActivity(mysqli $conn, array $entry): void
    {
        self::ensurePaymentModuleSchema($conn);
        $payId          = !empty($entry['pay_id']) ? (int)$entry['pay_id'] : null;
        $customerId     = (int)($entry['customer_id'] ?? 0);
        $procTrackerId  = !empty($entry['proc_trackerid']) ? (int)$entry['proc_trackerid'] : null;
        $transId        = !empty($entry['trans_id']) ? (int)$entry['trans_id'] : null;
        $erpInvoiceId   = !empty($entry['erp_invoice_id']) ? (int)$entry['erp_invoice_id'] : null;
        $invoiceNo      = trim((string)($entry['invoice_no'] ?? '')) ?: null;
        $cardLast4      = trim((string)($entry['card_last4'] ?? '')) ?: null;
        $actionType     = trim((string)($entry['action_type'] ?? 'CHARGE_EVENT'));
        $amount         = round((float)($entry['amount'] ?? 0), 2);
        $authCode       = trim((string)($entry['auth_code'] ?? '')) ?: null;
        $transNumber    = trim((string)($entry['trans_number'] ?? '')) ?: null;
        $status         = trim((string)($entry['status'] ?? '')) ?: null;
        $actorId        = (int)($entry['actor_id'] ?? $_SESSION['user_id'] ?? 0) ?: null;
        $actorName      = (string)($entry['actor_name'] ?? $_SESSION['full_name'] ?? $_SESSION['username'] ?? 'System');
        $actorRole      = (string)($entry['actor_role'] ?? $_SESSION['user_type'] ?? '');
        $recipientEmail = trim((string)($entry['recipient_email'] ?? '')) ?: null;
        $details        = trim((string)($entry['details'] ?? '')) ?: null;
        $ipAddress      = function_exists('mdash_get_client_ip') ? mdash_get_client_ip() : ($_SERVER['REMOTE_ADDR'] ?? null);

        try {
            $stmt = @$conn->prepare(
                'INSERT INTO payment_charge_logs
                    (pay_id, customer_id, proc_trackerid, trans_id, erp_invoice_id, invoice_no, card_last4, action_type, amount, auth_code, trans_number, status, actor_id, actor_name, actor_role, recipient_email, details, ip_address, created_at)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, NOW())'
            );
            if ($stmt) {
                $stmt->bind_param(
                    'iiiiisssdsssisssss',
                    $payId,
                    $customerId,
                    $procTrackerId,
                    $transId,
                    $erpInvoiceId,
                    $invoiceNo,
                    $cardLast4,
                    $actionType,
                    $amount,
                    $authCode,
                    $transNumber,
                    $status,
                    $actorId,
                    $actorName,
                    $actorRole,
                    $recipientEmail,
                    $details,
                    $ipAddress
                );
                $stmt->execute();
                $stmt->close();
            }
        } catch (\Throwable $e) {
            error_log('PaymentService::logChargeActivity error: ' . $e->getMessage());
        }
    }

    // ------------------------------------------------------------------
    // Payment Listing & Vault Reveal
    // ------------------------------------------------------------------

    public static function listPayments(mysqli $conn, string $q = '', string $status = 'All', string $mop = 'All', int $page = 1, int $limit = 25, int $customerId = 0): array
    {
        self::ensurePaymentModuleSchema($conn);
        $page = max(1, $page);
        $limit = max(1, min(200, $limit));
        $offset = ($page - 1) * $limit;

        $role = strtoupper(trim((string)($_SESSION['user_type'] ?? '')));
        $canReveal = in_array($role, ['ADMIN', 'ACCOUNTING'], true);

        $where = ['(c.is_deleted = 0 OR c.is_deleted IS NULL)'];
        $types = '';
        $params = [];

        if ($customerId > 0) {
            $where[] = 'p.customer_id = ?';
            $params[] = $customerId;
            $types .= 'i';
        }

        $search = trim($q);
        if ($search !== '') {
            $like = '%' . $search . '%';
            $where[] = '(c.customer_name LIKE ? OR c.customer_no LIKE ? OR p.card_name LIKE ? OR p.bank_name LIKE ? OR p.customer_cc_last4 LIKE ? OR p.routing_number LIKE ?)';
            array_push($params, $like, $like, $like, $like, $like, $like);
            $types .= 'ssssss';
        }

        $statusNorm = strtoupper(trim($status));
        if ($statusNorm !== '' && $statusNorm !== 'ALL') {
            $where[] = 'UPPER(COALESCE(p.customer_status, "")) = ?';
            $params[] = $statusNorm;
            $types .= 's';
        }

        $mopNorm = strtoupper(trim($mop));
        if ($mopNorm !== '' && $mopNorm !== 'ALL') {
            $where[] = 'UPPER(COALESCE(p.customer_mop, "")) = ?';
            $params[] = $mopNorm;
            $types .= 's';
        }

        $whereSql = 'WHERE ' . implode(' AND ', $where);
        $countRow = Connection::fetchOne(
            $conn,
            "SELECT COUNT(*) AS total FROM payment p LEFT JOIN customer c ON p.customer_id = c.customer_id {$whereSql}",
            $types,
            $params
        );
        $total = (int)($countRow['total'] ?? 0);

        $expExpr = self::paymentExpSelectExpr($conn, 'p');

        $rows = Connection::fetchAll(
            $conn,
            "SELECT
                p.pay_id, p.customer_id,
                COALESCE(c.customer_name, 'Unknown') AS customer_name,
                COALESCE(c.customer_no, '') AS customer_no,
                COALESCE(c.customer_email, '') AS customer_email,
                p.customer_mop, p.payment_terms, p.customer_cc_last4,
                p.card_name, {$expExpr}, p.bank_name, p.routing_number,
                p.name_on_bank, p.cc_billing_address, p.bank_billing_address,
                p.customer_status, p.payment_date
             FROM payment p
             LEFT JOIN customer c ON p.customer_id = c.customer_id
             {$whereSql}
             ORDER BY p.pay_id DESC
             LIMIT ?, ?",
            $types . 'ii',
            array_merge($params, [$offset, $limit])
        );

        // Batch-resolve last processed_by actor for displayed rows
        $payIds = array_values(array_filter(array_map(static fn($r) => (int)$r['pay_id'], $rows)));
        $custIds = array_values(array_unique(array_filter(array_map(static fn($r) => (int)$r['customer_id'], $rows))));
        $actorByPay = [];
        $actorByCust = [];
        if (!empty($payIds) && Connection::tableExists($conn, 'payment_charge_logs')) {
            $ph = implode(',', array_fill(0, count($payIds), '?'));
            $logRows = Connection::fetchAll(
                $conn,
                "SELECT pay_id, actor_name FROM payment_charge_logs WHERE pay_id IN ({$ph}) AND actor_name IS NOT NULL AND actor_name != '' ORDER BY charge_log_id DESC",
                str_repeat('i', count($payIds)),
                $payIds
            );
            foreach ($logRows as $lr) {
                $pid = (int)$lr['pay_id'];
                if (!isset($actorByPay[$pid])) {
                    $actorByPay[$pid] = (string)$lr['actor_name'];
                }
            }
        }
        if (!empty($custIds) && Connection::tableExists($conn, 'process_tracker')) {
            $cph = implode(',', array_fill(0, count($custIds), '?'));
            $ptCols = Connection::columnExists($conn, 'process_tracker', 'charged_by_name')
                ? "COALESCE(NULLIF(charged_by_name, ''), NULLIF(authorization_form, '')) AS proc_actor"
                : "NULLIF(authorization_form, '') AS proc_actor";
            $ptRows = Connection::fetchAll(
                $conn,
                "SELECT customer_id, {$ptCols} FROM process_tracker WHERE customer_id IN ({$cph}) ORDER BY proc_trackerid DESC",
                str_repeat('i', count($custIds)),
                $custIds
            );
            foreach ($ptRows as $pr) {
                $cid = (int)$pr['customer_id'];
                if (!isset($actorByCust[$cid]) && !empty($pr['proc_actor'])) {
                    $actorByCust[$cid] = (string)$pr['proc_actor'];
                }
            }
        }

        foreach ($rows as &$r) {
            $expRaw = trim((string)($r['expiration'] ?? ''));
            $expYm = '';
            $expDisp = '';
            if (preg_match('/^(\d{4})-(\d{2})/', $expRaw, $m)) {
                $expYm = $m[1] . '-' . $m[2];
                $expDisp = $m[2] . '/' . $m[1];
            }
            $r['exp_ym'] = $expYm;
            $r['expiration'] = $expDisp ?: $expRaw;
            $r['can_reveal'] = $canReveal;
            $pid = (int)$r['pay_id'];
            $cid = (int)$r['customer_id'];
            $r['processed_by'] = $actorByPay[$pid] ?? ($actorByCust[$cid] ?? '');
        }
        unset($r);

        // Live KPIs matching PaymentsPage.tsx
        $monthYm = date('Y-m');
        $mtdProcRow = Connection::fetchOne(
            $conn,
            "SELECT COALESCE(SUM(processed_amount), 0) AS total
             FROM process_tracker
             WHERE UPPER(COALESCE(status, '')) IN ('PAID', 'PAID IN ONE UP', 'WEBSITE', 'SENT', 'WEBSITE PAID', 'PAYLINK PAID')
               AND DATE_FORMAT(date, '%Y-%m') = ?",
            's',
            [$monthYm]
        );
        $pendProcRow = Connection::fetchOne(
            $conn,
            "SELECT COUNT(*) AS cnt FROM process_tracker WHERE status IS NULL OR TRIM(status) = '' OR LOWER(TRIM(status)) = 'pending'"
        );
        $pendTrackRow = Connection::fetchOne(
            $conn,
            "SELECT COALESCE(SUM(total_amount), 0) AS total
             FROM mgp_maintracker
             WHERE (is_deleted = 0 OR is_deleted IS NULL)
               AND UPPER(TRIM(COALESCE(payment_status, ''))) NOT IN ('PAID', 'PAID IN ONE UP', 'WEBSITE PAID', 'PAYLINK PAID', 'DECLINE', 'CANCELLED')"
        );
        $availRow = Connection::fetchOne(
            $conn,
            "SELECT COUNT(*) AS cnt FROM payment WHERE UPPER(COALESCE(customer_status, '')) = 'AVAILABLE'"
        );

        return [
            'summary' => [
                'mtd_processed_amount'    => round((float)($mtdProcRow['total'] ?? 0), 2),
                'pending_process_count'   => (int)($pendProcRow['cnt'] ?? 0),
                'pending_tracker_amount'  => round((float)($pendTrackRow['total'] ?? 0), 2),
                'available_methods_count' => (int)($availRow['cnt'] ?? 0),
            ],
            'rows'  => $rows,
            'total' => $total,
        ];
    }

    public static function revealPayment(mysqli $conn, int $payId, string $password): array
    {
        self::ensurePaymentModuleSchema($conn);
        $role = strtoupper(trim((string)($_SESSION['user_type'] ?? '')));
        if (!in_array($role, ['ADMIN', 'ACCOUNTING'], true)) {
            return ['success' => false, 'code' => 403, 'message' => 'Access denied.'];
        }

        $userId = (int)($_SESSION['user_id'] ?? 0);
        $rl = mdash_rate_limit_check($conn, 'vault_reveal', (string)$userId);
        if ($rl['blocked']) {
            $mins = max(1, (int)ceil($rl['retry_after'] / 60));
            return ['success' => false, 'code' => 429, 'message' => "Too many failed attempts. Try again in {$mins} minute(s)."];
        }

        $row = Connection::fetchOne($conn, 'SELECT * FROM payment WHERE pay_id = ? LIMIT 1', 'i', [$payId]);
        if (!$row) {
            return ['success' => false, 'code' => 404, 'message' => 'Payment record not found.'];
        }

        $storedHash = (string)($row['cc_password'] ?? '');
        if ($storedHash === '') {
            AuditLogService::logSensitiveAccess($conn, 'REVEAL_FAILED', 'payment', $payId, (int)$row['customer_id'], 'FAILED', 'Vault password not configured');
            return ['success' => false, 'code' => 400, 'message' => 'No vault password is configured for this payment method.'];
        }
        if (!password_verify($password, $storedHash)) {
            $attempts = mdash_rate_limit_hit($conn, 'vault_reveal', (string)$userId, 0, 900);
            if ($attempts >= 5) {
                mdash_rate_limit_set_lock($conn, 'vault_reveal', (string)$userId, 900);
            }
            AuditLogService::logSensitiveAccess($conn, 'REVEAL_FAILED', 'payment', $payId, (int)$row['customer_id'], 'FAILED', 'Incorrect vault password');
            self::logChargeActivity($conn, [
                'pay_id'      => $payId,
                'customer_id' => (int)$row['customer_id'],
                'card_last4'  => (string)($row['customer_cc_last4'] ?? ''),
                'action_type' => 'REVEAL_FAILED',
                'status'      => 'FAILED',
                'details'     => 'Incorrect vault password during credential reveal.',
            ]);
            return ['success' => false, 'code' => 403, 'message' => 'Incorrect verification password.'];
        }

        mdash_rate_limit_reset($conn, 'vault_reveal', (string)$userId);

        $mop = strtoupper((string)($row['customer_mop'] ?? ''));
        $cardOrAcc = self::decryptPaymentAccount($row);

        try {
            AuditLogService::logSensitiveAccess($conn, 'REVEAL_SUCCESS', 'payment', $payId, (int)$row['customer_id'], 'SUCCESS', "Revealed {$mop} details");
            $actor = (string)($_SESSION['full_name'] ?? $_SESSION['username'] ?? 'User');
            AuditLogService::writeActivity($conn, "{$actor} revealed payment vault record #{$payId} ({$mop}).", 'Security');
            self::logChargeActivity($conn, [
                'pay_id'      => $payId,
                'customer_id' => (int)$row['customer_id'],
                'card_last4'  => (string)($row['customer_cc_last4'] ?? ''),
                'action_type' => 'CARD_REVEALED',
                'status'      => 'SUCCESS',
                'details'     => "{$actor} revealed {$mop} credentials (•••• " . ($row['customer_cc_last4'] ?? 'N/A') . ').',
            ]);
        } catch (\Throwable $e) {
            error_log('Reveal audit logging error: ' . $e->getMessage());
        }

        return [
            'success'        => true,
            'status'         => 'success',
            'card_number'    => $cardOrAcc,
            'account_number' => $cardOrAcc,
            'security_code'  => '',
            'cvv'            => '',
            'cvv_stored'     => false,
        ];
    }

    private static function pickNonEmptyField(array $record, array $keys): string
    {
        foreach ($keys as $key) {
            if (isset($record[$key]) && trim((string)$record[$key]) !== '') {
                return (string)$record[$key];
            }
        }
        return '';
    }

    private static function safeDecryptField(string $raw, ?int $flag): string
    {
        if ($raw === '') {
            return '';
        }
        if ($flag === 0) {
            return $raw;
        }
        try {
            return decrypt_sensitive_value($raw) ?? '';
        } catch (\Throwable $e) {
            error_log('Payment decryption failed: ' . $e->getMessage());
            return '';
        }
    }

    private static function decryptPaymentAccount(array $row): string
    {
        $mop = strtoupper((string)($row['customer_mop'] ?? ''));
        $ccFlag = array_key_exists('customer_cc_encrypted', $row) && $row['customer_cc_encrypted'] !== null
            ? (int)$row['customer_cc_encrypted']
            : null;

        if ($mop === 'CREDIT CARD') {
            $rawCard = self::pickNonEmptyField($row, ['customer_cc_enc', 'customer_cc']);
            return self::safeDecryptField($rawCard, $ccFlag);
        }

        $rawBank = self::pickNonEmptyField($row, ['account_number_enc', 'account_number']);
        if ($rawBank !== '') {
            return self::safeDecryptField($rawBank, null);
        }
        $rawFallback = self::pickNonEmptyField($row, ['customer_cc_enc', 'customer_cc']);
        return self::safeDecryptField($rawFallback, $ccFlag);
    }

    // ------------------------------------------------------------------
    // Detailed Charge History & Audit Logs
    // ------------------------------------------------------------------

    public static function getDetailedChargeHistory(
        mysqli $conn,
        int $customerId,
        int $payId = 0,
        string $last4 = '',
        string $q = '',
        string $status = 'All',
        string $startDate = '',
        string $endDate = ''
    ): array {
        self::ensurePaymentModuleSchema($conn);

        // If pay_id is supplied, resolve customer_id & last4 from payment table
        $resolvedLast4 = trim($last4);
        if ($payId > 0) {
            $payRow = Connection::fetchOne(
                $conn,
                'SELECT pay_id, customer_id, customer_cc_last4, customer_mop, card_name, bank_name FROM payment WHERE pay_id = ? LIMIT 1',
                'i',
                [$payId]
            );
            if ($payRow) {
                if ($customerId <= 0) {
                    $customerId = (int)$payRow['customer_id'];
                }
                if ($resolvedLast4 === '') {
                    $resolvedLast4 = trim((string)($payRow['customer_cc_last4'] ?? ''));
                }
            }
        }

        if ($customerId <= 0 && $payId <= 0) {
            throw new \InvalidArgumentException('Valid customer_id or pay_id is required.');
        }

        $hasPtExt = Connection::columnExists($conn, 'process_tracker', 'pay_id')
            && Connection::columnExists($conn, 'process_tracker', 'auth_code');
        $hasPtMethod = Connection::columnExists($conn, 'process_tracker', 'payment_method');
        $hasPtRevert = Connection::columnExists($conn, 'process_tracker', 'revert_reason');
        $hasPtErpId  = Connection::columnExists($conn, 'process_tracker', 'erp_invoice_id');

        $where = [];
        $types = '';
        $params = [];

        if ($customerId > 0) {
            $where[] = 'pt.customer_id = ?';
            $params[] = $customerId;
            $types .= 'i';
        }
        if ($payId > 0) {
            if ($hasPtExt && $resolvedLast4 !== '') {
                $where[] = '(pt.pay_id = ? OR (pt.pay_id IS NULL AND RIGHT(TRIM(COALESCE(pt.ccdigit, "")), 4) = ?))';
                $params[] = $payId;
                $params[] = $resolvedLast4;
                $types .= 'is';
            } elseif ($hasPtExt) {
                $where[] = 'pt.pay_id = ?';
                $params[] = $payId;
                $types .= 'i';
            } elseif ($resolvedLast4 !== '') {
                $where[] = 'RIGHT(TRIM(COALESCE(pt.ccdigit, "")), 4) = ?';
                $params[] = $resolvedLast4;
                $types .= 's';
            }
        } elseif ($resolvedLast4 !== '') {
            $where[] = 'RIGHT(TRIM(COALESCE(pt.ccdigit, "")), 4) = ?';
            $params[] = $resolvedLast4;
            $types .= 's';
        }

        if (trim($q) !== '') {
            $like = '%' . trim($q) . '%';
            $qParts = ['pt.inv_number LIKE ?', 'pt.trans_number LIKE ?', 'pt.ccdigit LIKE ?', 'pt.notes LIKE ?', 'pt.authorization_form LIKE ?', 'pt.email LIKE ?'];
            array_push($params, $like, $like, $like, $like, $like, $like);
            $types .= 'ssssss';
            if ($hasPtExt) {
                $qParts[] = 'pt.auth_code LIKE ?';
                $params[] = $like;
                $types .= 's';
            }
            $where[] = '(' . implode(' OR ', $qParts) . ')';
        }

        $statusNorm = strtoupper(trim($status));
        if ($statusNorm !== '' && $statusNorm !== 'ALL') {
            $where[] = 'UPPER(TRIM(COALESCE(pt.status, ""))) = ?';
            $params[] = $statusNorm;
            $types .= 's';
        }

        if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $startDate)) {
            $where[] = 'pt.date >= ?';
            $params[] = $startDate;
            $types .= 's';
        }
        if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $endDate)) {
            $where[] = 'pt.date <= ?';
            $params[] = $endDate;
            $types .= 's';
        }

        $whereSql = !empty($where) ? ('WHERE ' . implode(' AND ', $where)) : '';

        $extSelect = implode(', ', [
            $hasPtExt ? 'pt.pay_id, pt.auth_code, pt.charged_by_name, pt.receipt_emailed_to, pt.receipt_emailed_at' : 'NULL AS pay_id, NULL AS auth_code, NULL AS charged_by_name, NULL AS receipt_emailed_to, NULL AS receipt_emailed_at',
            $hasPtMethod ? 'pt.payment_method' : "'' AS payment_method",
            $hasPtRevert ? 'pt.revert_reason, pt.reverted_by, pt.reverted_at' : 'NULL AS revert_reason, NULL AS reverted_by, NULL AS reverted_at',
            $hasPtErpId ? 'pt.erp_invoice_id' : 'NULL AS erp_invoice_id',
        ]);

        $ptRows = Connection::fetchAll(
            $conn,
            "SELECT pt.proc_trackerid, pt.customer_id, pt.date, pt.ccdigit, pt.pharmacy_name,
                    pt.inv_number, pt.processed_amount, pt.authorization_form, pt.trans_number,
                    pt.status, pt.email, pt.notes, {$extSelect}
             FROM process_tracker pt
             {$whereSql}
             ORDER BY pt.date DESC, pt.proc_trackerid DESC
             LIMIT 200",
            $types,
            $params
        );

        // Fetch per-charge logs from process_tracker_logs
        $ptIds = array_values(array_filter(array_map(static fn($r) => (int)$r['proc_trackerid'], $ptRows)));
        $logsByPt = [];
        if (!empty($ptIds) && Connection::tableExists($conn, 'process_tracker_logs')) {
            $ph = implode(',', array_fill(0, count($ptIds), '?'));
            $ptLogRows = Connection::fetchAll(
                $conn,
                "SELECT log_id, proc_trackerid, description, log_date FROM process_tracker_logs WHERE proc_trackerid IN ({$ph}) ORDER BY log_date DESC, log_id DESC",
                str_repeat('i', count($ptIds)),
                $ptIds
            );
            foreach ($ptLogRows as $lr) {
                $pid = (int)$lr['proc_trackerid'];
                $logsByPt[$pid][] = [
                    'log_id'      => (int)$lr['log_id'],
                    'description' => (string)$lr['description'],
                    'date'        => self::formatEtTimestamp((string)($lr['log_date'] ?? '')),
                ];
            }
        }

        // Fetch linked transactions for matching customer / proc_trackerids
        $txByPt = [];
        $txByInv = [];
        if (Connection::tableExists($conn, 'transaction') && $customerId > 0) {
            $hasTxPt = Connection::columnExists($conn, 'transaction', 'proc_trackerid');
            $txCols = $hasTxPt
                ? 'trans_id, proc_trackerid, trans_date, trans_invoice, trans_sales, trans_no, trans_status, trans_cc, trans_user, card_used, ar_comment'
                : 'trans_id, NULL AS proc_trackerid, trans_date, trans_invoice, trans_sales, trans_no, trans_status, trans_cc, trans_user, card_used, ar_comment';
            $txRows = Connection::fetchAll(
                $conn,
                "SELECT {$txCols} FROM `transaction` WHERE customer_id = ? ORDER BY trans_date DESC, trans_id DESC LIMIT 200",
                'i',
                [$customerId]
            );
            foreach ($txRows as $tx) {
                if (!empty($tx['proc_trackerid'])) {
                    $txByPt[(int)$tx['proc_trackerid']] = $tx;
                }
                $invKey = strtoupper(trim((string)($tx['trans_invoice'] ?? '')));
                if ($invKey !== '' && !isset($txByInv[$invKey])) {
                    $txByInv[$invKey] = $tx;
                }
            }
        }

        $history = [];
        $totalCharged = 0.0;
        $paidCount = 0;
        $declinedCount = 0;
        $pendingCount = 0;
        $lastChargeDate = null;

        foreach ($ptRows as $r) {
            $pid = (int)$r['proc_trackerid'];
            $amt = round((float)($r['processed_amount'] ?? 0), 2);
            $stUpper = strtoupper(trim((string)($r['status'] ?? 'PENDING')));
            if (in_array($stUpper, InvoiceSyncService::COLLECTED_STATUSES, true)) {
                $totalCharged += $amt;
                $paidCount++;
            } elseif (strpos($stUpper, 'DECLIN') !== false || $stUpper === 'CANCELLED') {
                $declinedCount++;
            } else {
                $pendingCount++;
            }
            if ($lastChargeDate === null && !empty($r['date'])) {
                $lastChargeDate = (string)$r['date'];
            }

            $invKey = strtoupper(trim((string)($r['inv_number'] ?? '')));
            $linkedTx = $txByPt[$pid] ?? ($invKey !== '' ? ($txByInv[$invKey] ?? null) : null);

            $history[] = [
                'proc_trackerid'     => $pid,
                'pay_id'             => !empty($r['pay_id']) ? (int)$r['pay_id'] : null,
                'customer_id'        => (int)($r['customer_id'] ?? $customerId),
                'erp_invoice_id'     => !empty($r['erp_invoice_id']) ? (int)$r['erp_invoice_id'] : null,
                'date'               => $r['date'] ?? null,
                'ccdigit'            => (string)($r['ccdigit'] ?? ''),
                'pharmacy_name'      => (string)($r['pharmacy_name'] ?? ''),
                'inv_number'         => (string)($r['inv_number'] ?? ''),
                'processed_amount'   => $amt,
                'authorization_form' => (string)($r['authorization_form'] ?? ''),
                'payment_method'     => (string)($r['payment_method'] ?? ''),
                'trans_number'       => (string)($r['trans_number'] ?? ''),
                'auth_code'          => (string)($r['auth_code'] ?? ''),
                'charged_by_name'    => (string)($r['charged_by_name'] ?? ''),
                'receipt_emailed_to' => (string)($r['receipt_emailed_to'] ?? ''),
                'receipt_emailed_at' => !empty($r['receipt_emailed_at']) ? self::formatEtTimestamp((string)$r['receipt_emailed_at']) : '',
                'status'             => (string)($r['status'] ?? 'PENDING'),
                'email'              => (string)($r['email'] ?? ''),
                'notes'              => (string)($r['notes'] ?? ''),
                'revert_reason'      => (string)($r['revert_reason'] ?? ''),
                'reverted_by'        => (string)($r['reverted_by'] ?? ''),
                'reverted_at'        => !empty($r['reverted_at']) ? self::formatEtTimestamp((string)$r['reverted_at']) : '',
                'transaction'        => $linkedTx,
                'logs'               => $logsByPt[$pid] ?? [],
                'receipt_pdf_url'    => '/api/payments?action=receipt_pdf&proc_trackerid=' . $pid,
            ];
        }

        // Combined chronological audit logs: payment_charge_logs + sensitive_access_logs + process_tracker_logs
        $auditLogs = [];
        if (Connection::tableExists($conn, 'payment_charge_logs')) {
            $pclWhere = [];
            $pclTypes = '';
            $pclParams = [];
            if ($payId > 0) {
                $pclWhere[] = '(pay_id = ?' . ($resolvedLast4 !== '' ? ' OR card_last4 = ?' : '') . ($customerId > 0 ? ' OR (pay_id IS NULL AND customer_id = ?)' : '') . ')';
                $pclParams[] = $payId;
                $pclTypes .= 'i';
                if ($resolvedLast4 !== '') {
                    $pclParams[] = $resolvedLast4;
                    $pclTypes .= 's';
                }
                if ($customerId > 0) {
                    $pclParams[] = $customerId;
                    $pclTypes .= 'i';
                }
            } else {
                $pclWhere[] = 'customer_id = ?';
                $pclParams[] = $customerId;
                $pclTypes .= 'i';
            }
            $pclRows = Connection::fetchAll(
                $conn,
                'SELECT * FROM payment_charge_logs WHERE ' . implode(' AND ', $pclWhere) . ' ORDER BY created_at DESC, charge_log_id DESC LIMIT 150',
                $pclTypes,
                $pclParams
            );
            foreach ($pclRows as $lr) {
                $auditLogs[] = [
                    'source'          => 'charge_log',
                    'id'              => 'pcl-' . $lr['charge_log_id'],
                    'action_type'     => (string)$lr['action_type'],
                    'status'          => (string)($lr['status'] ?? ''),
                    'amount'          => (float)($lr['amount'] ?? 0),
                    'invoice_no'      => (string)($lr['invoice_no'] ?? ''),
                    'card_last4'      => (string)($lr['card_last4'] ?? ''),
                    'auth_code'       => (string)($lr['auth_code'] ?? ''),
                    'trans_number'    => (string)($lr['trans_number'] ?? ''),
                    'actor_name'      => (string)($lr['actor_name'] ?? ''),
                    'actor_role'      => (string)($lr['actor_role'] ?? ''),
                    'recipient_email' => (string)($lr['recipient_email'] ?? ''),
                    'details'         => (string)($lr['details'] ?? ''),
                    'ip_address'      => (string)($lr['ip_address'] ?? ''),
                    'created_at'      => (string)$lr['created_at'],
                    'formatted_date'  => self::formatEtTimestamp((string)$lr['created_at']),
                ];
            }
        }

        if (Connection::tableExists($conn, 'sensitive_access_logs') && ($customerId > 0 || $payId > 0)) {
            $salSql = $payId > 0
                ? 'SELECT * FROM sensitive_access_logs WHERE (reference_type = "payment" AND reference_id = ?) OR (customer_id = ? AND reference_type = "payment") ORDER BY created_at DESC LIMIT 80'
                : 'SELECT * FROM sensitive_access_logs WHERE customer_id = ? ORDER BY created_at DESC LIMIT 80';
            $salParams = $payId > 0 ? [$payId, $customerId] : [$customerId];
            $salTypes = $payId > 0 ? 'ii' : 'i';
            $salRows = Connection::fetchAll($conn, $salSql, $salTypes, $salParams);
            foreach ($salRows as $sr) {
                $auditLogs[] = [
                    'source'          => 'vault_access',
                    'id'              => 'sal-' . $sr['log_id'],
                    'action_type'     => (string)$sr['action'],
                    'status'          => (string)($sr['status'] ?? ''),
                    'amount'          => 0,
                    'invoice_no'      => '',
                    'card_last4'      => '',
                    'auth_code'       => '',
                    'trans_number'    => '',
                    'actor_name'      => (string)($sr['user_email'] ?? ''),
                    'actor_role'      => (string)($sr['user_role'] ?? ''),
                    'recipient_email' => '',
                    'details'         => (string)($sr['details'] ?? ''),
                    'ip_address'      => (string)($sr['ip_address'] ?? ''),
                    'created_at'      => (string)$sr['created_at'],
                    'formatted_date'  => self::formatEtTimestamp((string)$sr['created_at']),
                ];
            }
        }

        usort($auditLogs, static fn($a, $b) => strcmp((string)$b['created_at'], (string)$a['created_at']));

        return [
            'history'    => $history,
            'audit_logs' => array_slice($auditLogs, 0, 200),
            'summary'    => [
                'total_charged'    => round($totalCharged, 2),
                'charge_count'     => count($history),
                'paid_count'       => $paidCount,
                'declined_count'   => $declinedCount,
                'pending_count'    => $pendingCount,
                'last_charge_date' => $lastChargeDate,
            ],
        ];
    }

    private static function formatEtTimestamp(string $raw): string
    {
        $clean = trim($raw);
        if ($clean === '' || $clean === '0000-00-00 00:00:00') {
            return '';
        }
        try {
            $dt = new DateTime($clean, new DateTimeZone('UTC'));
            $dt->setTimezone(new DateTimeZone('America/New_York'));
            return $dt->format('M d, Y h:i A') . ' ET';
        } catch (\Throwable $e) {
            return $clean;
        }
    }

    // ------------------------------------------------------------------
    // Specific Customer Payment Profile Page
    // ------------------------------------------------------------------

    public static function getCustomerPaymentProfile(mysqli $conn, int $customerId): ?array
    {
        self::ensurePaymentModuleSchema($conn);
        if ($customerId <= 0) {
            return null;
        }

        $customer = Connection::fetchOne(
            $conn,
            'SELECT customer_id, customer_no, customer_name, dba, customer_phone, customer_email, customer_fax,
                    shipping_address, billing_address, customer_contact, pharmacy_status, payment_terms_label, sales_rep
             FROM customer
             WHERE customer_id = ? AND (is_deleted = 0 OR is_deleted IS NULL)
             LIMIT 1',
            'i',
            [$customerId]
        );
        if (!$customer) {
            return null;
        }

        $paymentsList = self::listPayments($conn, '', 'All', 'All', 1, 200, $customerId);
        $methods = $paymentsList['rows'];

        // Open / unpaid invoices from OneUp ERP + Main Tracker
        $openInvoices = [];
        $seenNos = [];
        if (Connection::tableExists($conn, 'erp_invoices')) {
            $hasBalCols = Connection::columnExists($conn, 'erp_invoices', 'balance_due');
            $balExpr = $hasBalCols
                ? 'COALESCE(balance_due, GREATEST(0, total_amount - amount_paid - credit_applied))'
                : 'total_amount';
            $erpRows = Connection::fetchAll(
                $conn,
                "SELECT erp_invoice_id, invoice_no, invoice_date, due_date, total_amount, {$balExpr} AS balance_due, status
                 FROM erp_invoices
                 WHERE customer_id = ?
                   AND LOWER(COALESCE(status, '')) NOT IN ('paid', 'cancelled', 'draft')
                   AND {$balExpr} > 0.004
                 ORDER BY invoice_date DESC, erp_invoice_id DESC
                 LIMIT 100",
                'i',
                [$customerId]
            );
            foreach ($erpRows as $er) {
                $no = strtoupper(trim((string)$er['invoice_no']));
                $seenNos[$no] = true;
                $openInvoices[] = [
                    'source'         => 'erp',
                    'erp_invoice_id' => (int)$er['erp_invoice_id'],
                    'mgptracker_id'  => null,
                    'invoice_no'     => (string)$er['invoice_no'],
                    'invoice_date'   => (string)($er['invoice_date'] ?? ''),
                    'due_date'       => (string)($er['due_date'] ?? ''),
                    'total_amount'   => round((float)$er['total_amount'], 2),
                    'balance_due'    => round((float)$er['balance_due'], 2),
                    'status'         => (string)$er['status'],
                ];
            }
        }

        if (Connection::tableExists($conn, 'mgp_maintracker')) {
            $hasMtBal = Connection::columnExists($conn, 'mgp_maintracker', 'balance_due');
            $hasMtErp = Connection::columnExists($conn, 'mgp_maintracker', 'erp_invoice_id');
            $mtBalExpr = $hasMtBal ? 'COALESCE(balance_due, total_amount)' : 'total_amount';
            $mtErpExpr = $hasMtErp ? 'erp_invoice_id' : 'NULL AS erp_invoice_id';
            $mtRows = Connection::fetchAll(
                $conn,
                "SELECT mgptracker_id, {$mtErpExpr}, inv_no, date, due_date, total_amount, {$mtBalExpr} AS balance_due, payment_status
                 FROM mgp_maintracker
                 WHERE (customerID = ? OR UPPER(TRIM(account_name)) = UPPER(TRIM(?)))
                   AND (is_deleted = 0 OR is_deleted IS NULL)
                   AND UPPER(TRIM(COALESCE(payment_status, ''))) NOT IN ('PAID', 'PAID IN ONE UP', 'WEBSITE PAID', 'PAYLINK PAID', 'CANCELLED', 'DECLINE')
                 ORDER BY date DESC, mgptracker_id DESC
                 LIMIT 100",
                'is',
                [$customerId, (string)$customer['customer_name']]
            );
            foreach ($mtRows as $mr) {
                $no = strtoupper(trim((string)($mr['inv_no'] ?? '')));
                if ($no === '' || isset($seenNos[$no])) {
                    continue;
                }
                $seenNos[$no] = true;
                $openInvoices[] = [
                    'source'         => 'tracker',
                    'erp_invoice_id' => !empty($mr['erp_invoice_id']) ? (int)$mr['erp_invoice_id'] : null,
                    'mgptracker_id'  => (int)$mr['mgptracker_id'],
                    'invoice_no'     => (string)$mr['inv_no'],
                    'invoice_date'   => (string)($mr['date'] ?? ''),
                    'due_date'       => (string)($mr['due_date'] ?? ''),
                    'total_amount'   => round((float)($mr['total_amount'] ?? 0), 2),
                    'balance_due'    => round((float)($mr['balance_due'] ?? 0), 2),
                    'status'         => (string)($mr['payment_status'] ?: 'PENDING'),
                ];
            }
        }

        $chargeData = self::getDetailedChargeHistory($conn, $customerId);
        $openBalance = array_reduce($openInvoices, static fn($acc, $inv) => $acc + (float)$inv['balance_due'], 0.0);
        $activeMethods = count(array_filter($methods, static fn($m) => strtoupper((string)($m['customer_status'] ?? '')) === 'AVAILABLE'));

        return [
            'customer'       => $customer,
            'payments'       => $methods,
            'open_invoices'  => $openInvoices,
            'charge_history' => $chargeData['history'],
            'audit_logs'     => $chargeData['audit_logs'],
            'summary'        => [
                'total_charged'       => $chargeData['summary']['total_charged'],
                'charge_count'        => $chargeData['summary']['charge_count'],
                'open_balance'        => round($openBalance, 2),
                'open_invoices_count' => count($openInvoices),
                'active_methods'      => $activeMethods,
                'total_methods'       => count($methods),
            ],
        ];
    }

    // ------------------------------------------------------------------
    // Manual Authorization (Charge Card + Sync + Auto-Email CC/Invoice)
    // ------------------------------------------------------------------

    public static function processManualAuthorization(mysqli $conn, array $input): array
    {
        self::ensurePaymentModuleSchema($conn);
        InvoiceSyncService::ensureAccountingSchema($conn);

        $customerId = (int)($input['customer_id'] ?? 0);
        $payId      = (int)($input['pay_id'] ?? 0);
        $amount     = round((float)($input['amount'] ?? 0), 2);
        $chargeDate = trim((string)($input['charge_date'] ?? date('Y-m-d')));
        if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $chargeDate)) {
            $chargeDate = date('Y-m-d');
        }

        $invNumber    = normalize_upper($input['inv_number'] ?? '');
        $erpInvoiceId = (int)($input['erp_invoice_id'] ?? 0);
        $status       = normalize_upper($input['status'] ?? 'PAID');
        $allowedStatuses = ['PAID', 'PAID IN ONE UP', 'PENDING', 'DECLINED', 'TO PROCESS'];
        if (!in_array($status, $allowedStatuses, true)) {
            $status = 'PAID';
        }

        $authCode = normalize_upper($input['auth_code'] ?? '');
        if ($authCode === '') {
            $authCode = 'AUTH-' . date('Ymd') . '-' . strtoupper(substr(bin2hex(random_bytes(3)), 0, 4));
        }

        $transNumberRaw = trim((string)($input['trans_number'] ?? ''));
        if ($transNumberRaw === '' || $transNumberRaw === '0') {
            $transNumberRaw = date('ymdHis') . random_int(10, 99);
        }

        $actorId   = (int)($_SESSION['user_id'] ?? 0);
        $actorName = (string)($_SESSION['full_name'] ?? $_SESSION['username'] ?? 'Accounting');
        $actorRole = (string)($_SESSION['user_type'] ?? '');
        $authorizedBy = normalize_upper($input['authorized_by'] ?? $actorName);
        $notes        = normalize_note($input['notes'] ?? '');

        $sendEmail      = filter_var($input['send_email'] ?? true, FILTER_VALIDATE_BOOLEAN);
        $recipientEmail = normalize_email($input['recipient_email'] ?? '');
        $ccEmails       = trim((string)($input['cc_emails'] ?? ''));
        $emailSubject   = trim((string)($input['email_subject'] ?? ''));
        $emailMessage   = trim((string)($input['email_message'] ?? ''));

        if ($customerId <= 0 || $payId <= 0) {
            throw new \InvalidArgumentException('Customer and payment card are required.');
        }
        if ($amount <= 0) {
            throw new \InvalidArgumentException('Charge amount must be greater than $0.00.');
        }

        $customer = Connection::fetchOne(
            $conn,
            'SELECT customer_id, customer_no, customer_name, customer_email, billing_address FROM customer WHERE customer_id = ? AND (is_deleted = 0 OR is_deleted IS NULL) LIMIT 1',
            'i',
            [$customerId]
        );
        if (!$customer) {
            throw new \RuntimeException('Customer not found.', 404);
        }

        $payment = Connection::fetchOne(
            $conn,
            'SELECT * FROM payment WHERE pay_id = ? AND customer_id = ? LIMIT 1',
            'ii',
            [$payId, $customerId]
        );
        if (!$payment) {
            throw new \RuntimeException('Selected payment card does not belong to this customer.', 404);
        }

        if ($recipientEmail === '') {
            $recipientEmail = normalize_email((string)($customer['customer_email'] ?? ''));
        }

        $last4 = trim((string)($payment['customer_cc_last4'] ?? ''));
        $mop   = normalize_upper($payment['customer_mop'] ?? 'CREDIT CARD');
        $pharmName = normalize_upper((string)$customer['customer_name']);

        // Auto-resolve erp_invoice_id by invoice number if not passed
        if ($erpInvoiceId <= 0 && $invNumber !== '' && Connection::tableExists($conn, 'erp_invoices')) {
            $invMatch = Connection::fetchOne(
                $conn,
                'SELECT erp_invoice_id FROM erp_invoices WHERE customer_id = ? AND UPPER(TRIM(invoice_no)) = ? LIMIT 1',
                'is',
                [$customerId, $invNumber]
            );
            if ($invMatch) {
                $erpInvoiceId = (int)$invMatch['erp_invoice_id'];
            }
        }
        $erpInvParam = $erpInvoiceId > 0 ? $erpInvoiceId : null;
        $transNumDigits = preg_replace('/\D+/', '', $transNumberRaw);
        $transNumDb = $transNumDigits !== '' ? $transNumDigits : (string)time();

        $conn->begin_transaction();
        try {
            $procTrackerId = Connection::insert(
                $conn,
                "INSERT INTO process_tracker
                    (customer_id, pay_id, erp_invoice_id, date, ccdigit, pharmacy_name, inv_number, processed_amount, authorization_form, payment_method, trans_number, auth_code, charged_by, charged_by_name, status, email, notes)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)",
                'iiissssdssssissss',
                [
                    $customerId,
                    $payId,
                    $erpInvParam,
                    $chargeDate,
                    $last4,
                    $pharmName,
                    $invNumber,
                    $amount,
                    $authorizedBy,
                    $mop,
                    $transNumDb,
                    $authCode,
                    $actorId,
                    $actorName,
                    $status,
                    $recipientEmail,
                    $notes,
                ]
            );

            $ptLogDesc = strtoupper($actorName) . " processed Manual Authorization ({$mop} •••• {$last4}) for {$pharmName}: $" . number_format($amount, 2)
                . ($invNumber !== '' ? " | Inv: {$invNumber}" : '')
                . " | Auth: {$authCode} | Trans #: {$transNumDb} | Status: {$status}";
            if (Connection::tableExists($conn, 'process_tracker_logs')) {
                Connection::execute(
                    $conn,
                    'INSERT INTO process_tracker_logs (proc_trackerid, description) VALUES (?, ?)',
                    'is',
                    [$procTrackerId, $ptLogDesc]
                );
            }

            $transId = null;
            $isPaidStatus = in_array($status, InvoiceSyncService::PAID_TRIGGER_STATUSES, true);
            if ($isPaidStatus) {
                $txStatus = 'SUCCESS';
                $cardLabel = trim((string)($payment['card_name'] ?: $mop));
                $txAmtStr = number_format($amount, 2, '.', '');
                $hasTxExt = Connection::columnExists($conn, 'transaction', 'proc_trackerid');
                if ($hasTxExt) {
                    $transId = Connection::insert(
                        $conn,
                        'INSERT INTO `transaction`
                            (customer_id, proc_trackerid, erp_invoice_id, trans_date, trans_invoice, trans_sales, trans_no, trans_status, trans_cc, trans_user, card_used, customer_name, ar_comment)
                         VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)',
                        'iiissssssssss',
                        [
                            $customerId,
                            $procTrackerId,
                            $erpInvParam,
                            $chargeDate,
                            $invNumber,
                            $txAmtStr,
                            $transNumDb,
                            $txStatus,
                            $last4,
                            strtoupper($actorName),
                            $cardLabel,
                            $pharmName,
                            $notes,
                        ]
                    );
                } else {
                    $transId = Connection::insert(
                        $conn,
                        'INSERT INTO `transaction`
                            (customer_id, trans_date, trans_invoice, trans_sales, trans_no, trans_status, trans_cc, trans_user, card_used, customer_name, ar_comment)
                         VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)',
                        'issssssssss',
                        [
                            $customerId,
                            $chargeDate,
                            $invNumber,
                            $txAmtStr,
                            $transNumDb,
                            $txStatus,
                            $last4,
                            strtoupper($actorName),
                            $cardLabel,
                            $pharmName,
                            $notes,
                        ]
                    );
                }
            }

            if ($invNumber !== '' || $erpInvoiceId > 0) {
                InvoiceSyncService::recalculateInvoiceSettlement(
                    $conn,
                    $erpInvParam,
                    null,
                    $invNumber,
                    $customerId,
                    $mop,
                    $chargeDate
                );
            }

            self::logChargeActivity($conn, [
                'pay_id'         => $payId,
                'customer_id'    => $customerId,
                'proc_trackerid' => $procTrackerId,
                'trans_id'       => $transId,
                'erp_invoice_id' => $erpInvParam,
                'invoice_no'     => $invNumber,
                'card_last4'     => $last4,
                'action_type'    => 'MANUAL_CHARGE',
                'amount'         => $amount,
                'auth_code'      => $authCode,
                'trans_number'   => $transNumDb,
                'status'         => $status,
                'actor_id'       => $actorId,
                'actor_name'     => $actorName,
                'actor_role'     => $actorRole,
                'details'        => $ptLogDesc,
            ]);

            AuditLogService::writeActivity($conn, $ptLogDesc, 'Payment');

            $conn->commit();
        } catch (\Throwable $e) {
            $conn->rollback();
            throw $e;
        }

        // Send Receipt + Invoice Email after commit (so SMTP issues never roll back a recorded charge)
        $emailSent = false;
        $emailTo = $recipientEmail;
        $emailError = '';
        if ($sendEmail) {
            if ($recipientEmail === '' || !filter_var($recipientEmail, FILTER_VALIDATE_EMAIL)) {
                $emailError = 'No valid registered pharmacy email address provided.';
                self::logChargeActivity($conn, [
                    'pay_id'          => $payId,
                    'customer_id'     => $customerId,
                    'proc_trackerid'  => $procTrackerId,
                    'erp_invoice_id'  => $erpInvParam,
                    'invoice_no'      => $invNumber,
                    'card_last4'      => $last4,
                    'action_type'     => 'EMAIL_SKIPPED',
                    'amount'          => $amount,
                    'auth_code'       => $authCode,
                    'trans_number'    => $transNumDb,
                    'status'          => 'SKIPPED',
                    'recipient_email' => $recipientEmail,
                    'details'         => $emailError,
                ]);
            } else {
                try {
                    $mailRes = self::sendChargeReceiptEmail($conn, $procTrackerId, $recipientEmail, $ccEmails, $emailSubject, $emailMessage);
                    $emailSent = true;
                    $emailTo = $mailRes['sent_to'];
                } catch (\Throwable $mailEx) {
                    $emailError = $mailEx->getMessage();
                    error_log('Manual Auth receipt email failed: ' . $emailError);
                }
            }
        }

        return [
            'proc_trackerid'  => $procTrackerId,
            'trans_id'        => $transId,
            'trans_number'    => $transNumDb,
            'auth_code'       => $authCode,
            'amount'          => $amount,
            'status'          => $status,
            'email_sent'      => $emailSent,
            'email_to'        => $emailTo,
            'email_error'     => $emailError,
            'receipt_pdf_url' => '/api/payments?action=receipt_pdf&proc_trackerid=' . $procTrackerId,
        ];
    }

    public static function buildReceiptPdfForProcessTracker(mysqli $conn, int $procTrackerId): array
    {
        self::ensurePaymentModuleSchema($conn);
        if ($procTrackerId <= 0) {
            throw new \InvalidArgumentException('Invalid charge record ID.');
        }

        return self::buildReceiptPdfFromLoadedRow($conn, $procTrackerId);
    }

    private static function buildReceiptPdfFromLoadedRow(mysqli $conn, int $procTrackerId): array
    {
        $expExpr = self::paymentExpSelectExpr($conn, 'p');
        $hasExt = Connection::columnExists($conn, 'process_tracker', 'pay_id');
        $joinPay = $hasExt ? 'LEFT JOIN payment p ON p.pay_id = pt.pay_id' : 'LEFT JOIN payment p ON p.customer_id = pt.customer_id';

        $row = Connection::fetchOne(
            $conn,
            "SELECT pt.*,
                    c.customer_no, c.customer_name AS c_name, c.customer_email, c.billing_address,
                    p.customer_mop, p.card_name, p.customer_cc_last4, p.cc_billing_address, {$expExpr}
             FROM process_tracker pt
             LEFT JOIN customer c ON c.customer_id = pt.customer_id
             {$joinPay}
             WHERE pt.proc_trackerid = ?
             LIMIT 1",
            'i',
            [$procTrackerId]
        );
        if (!$row) {
            throw new \RuntimeException('Charge record not found.', 404);
        }

        $expRaw = trim((string)($row['expiration'] ?? ''));
        if (preg_match('/^(\d{4})-(\d{2})/', $expRaw, $m)) {
            $expRaw = $m[2] . '/' . $m[1];
        }

        $last4 = trim((string)($row['ccdigit'] ?? $row['customer_cc_last4'] ?? ''));
        $invNo = trim((string)($row['inv_number'] ?? ''));
        $company = CompanySettingsService::getSettings($conn);
        $company['logo_path'] = CompanySettingsService::getLogoFilePath($conn);
        $binary = PdfGeneratorService::buildManualAuthReceiptPdf([
            'proc_trackerid'  => $procTrackerId,
            'date'            => (string)($row['date'] ?? date('Y-m-d')),
            'status'          => (string)($row['status'] ?? 'PAID'),
            'customer_name'   => (string)($row['c_name'] ?: $row['pharmacy_name'] ?: 'Customer'),
            'customer_no'     => (string)($row['customer_no'] ?? ''),
            'customer_email'  => (string)($row['email'] ?: $row['customer_email'] ?: ''),
            'billing_address' => (string)($row['cc_billing_address'] ?: $row['billing_address'] ?: ''),
            'payment_method'  => (string)($row['payment_method'] ?? $row['customer_mop'] ?? 'CREDIT CARD'),
            'card_name'       => (string)($row['card_name'] ?? ''),
            'card_last4'      => $last4,
            'expiration'      => $expRaw,
            'inv_number'      => $invNo !== '' ? $invNo : 'MANUAL',
            'auth_code'       => (string)($row['auth_code'] ?? ''),
            'trans_number'    => (string)($row['trans_number'] ?? ''),
            'authorized_by'   => (string)($row['authorization_form'] ?? ''),
            'processed_by'    => (string)($row['charged_by_name'] ?? $row['authorization_form'] ?? 'Accounting'),
            'amount'          => (float)($row['processed_amount'] ?? 0),
            'notes'           => (string)($row['notes'] ?? ''),
            'company'         => $company,
        ]);

        $safeInv = preg_replace('/[^A-Za-z0-9_-]/', '_', $invNo !== '' ? $invNo : (string)$procTrackerId);
        return [
            'binary'   => $binary,
            'filename' => "CC_Authorization_Receipt_{$safeInv}.pdf",
            'row'      => $row,
        ];
    }

    public static function sendChargeReceiptEmail(
        mysqli $conn,
        int $procTrackerId,
        string $toEmail = '',
        string $ccEmails = '',
        string $subject = '',
        string $message = ''
    ): array {
        self::ensurePaymentModuleSchema($conn);
        $receipt = self::buildReceiptPdfFromLoadedRow($conn, $procTrackerId);
        $row = $receipt['row'];

        $cleanTo = normalize_email($toEmail !== '' ? $toEmail : (string)($row['email'] ?: $row['customer_email'] ?: ''));
        if ($cleanTo === '' || !filter_var($cleanTo, FILTER_VALIDATE_EMAIL)) {
            throw new \InvalidArgumentException('Please enter a valid registered pharmacy email address.');
        }

        $emailCfg = function_exists('mdash_email_config')
            ? mdash_email_config()
            : ['host' => '', 'port' => 587, 'username' => '', 'password' => ''];
        if (empty($emailCfg['username']) || empty($emailCfg['password'])) {
            throw new \RuntimeException('SMTP email credentials are not configured on the server.');
        }
        if (!class_exists(\PHPMailer\PHPMailer\PHPMailer::class)) {
            throw new \RuntimeException('PHPMailer library is not available.');
        }

        $pharmName = (string)($row['c_name'] ?: $row['pharmacy_name'] ?: 'Customer');
        $invNo     = trim((string)($row['inv_number'] ?? ''));
        $amtStr    = '$' . number_format((float)($row['processed_amount'] ?? 0), 2);
        $last4     = trim((string)($row['ccdigit'] ?? $row['customer_cc_last4'] ?? ''));
        $authCode  = trim((string)($row['auth_code'] ?? ''));
        $transNo   = trim((string)($row['trans_number'] ?? ''));

        // Resolve attached Invoice PDF (ERP invoice -> legacy uploaded invoice -> summary fallback)
        $invoiceAttachment = null;
        $erpInvId = (int)($row['erp_invoice_id'] ?? 0);
        if ($erpInvId <= 0 && $invNo !== '' && Connection::tableExists($conn, 'erp_invoices')) {
            $mInv = Connection::fetchOne(
                $conn,
                'SELECT erp_invoice_id FROM erp_invoices WHERE customer_id = ? AND UPPER(TRIM(invoice_no)) = ? LIMIT 1',
                'is',
                [(int)$row['customer_id'], strtoupper($invNo)]
            );
            if ($mInv) {
                $erpInvId = (int)$mInv['erp_invoice_id'];
            }
        }
        if ($erpInvId > 0) {
            try {
                $invoiceAttachment = ErpService::generateDocumentPdf($conn, 'inv', $erpInvId, false);
            } catch (\Throwable $e) {
                error_log('Auto-attach ERP invoice PDF skipped: ' . $e->getMessage());
            }
        }
        if ($invoiceAttachment === null && $invNo !== '' && Connection::tableExists($conn, 'invoice')) {
            $legInv = Connection::fetchOne(
                $conn,
                "SELECT invoice_file FROM invoice WHERE (is_deleted = 0 OR is_deleted IS NULL) AND invoice_file != '' AND UPPER(TRIM(invoice_no)) = ? ORDER BY invoice_id DESC LIMIT 1",
                's',
                [strtoupper($invNo)]
            );
            if ($legInv && !empty($legInv['invoice_file'])) {
                $safeFile = mdash_resolve_storage_file('invoices', (string)$legInv['invoice_file'], ['uploads/invoices', 'uploads', 'invoices']);
                if ($safeFile !== null && is_file($safeFile)) {
                    $invoiceAttachment = [
                        'filename' => basename($safeFile),
                        'binary'   => (string)file_get_contents($safeFile),
                    ];
                }
            }
        }
        $company = CompanySettingsService::getSettings($conn);
        $company['logo_path'] = CompanySettingsService::getLogoFilePath($conn);
        $companyName = trim((string)($company['company_name'] ?? '')) ?: 'Medical General Products, LLC';

        if ($invoiceAttachment === null && $invNo !== '') {
            $fallbackBinary = PdfGeneratorService::buildSimpleDocumentPdf(
                'INVOICE #' . $invNo,
                [
                    'Pharmacy: ' . $pharmName,
                    'Date: ' . (string)($row['date'] ?? date('Y-m-d')),
                    'Payment Status: ' . (string)($row['status'] ?? 'PAID'),
                    'Card Charged: **** ' . ($last4 ?: 'N/A'),
                ],
                ['Invoice #', 'Amount Charged', 'Status'],
                [[$invNo, $amtStr, (string)($row['status'] ?? 'PAID')]],
                ['Total Paid: ' . $amtStr],
                $company
            );
            $safeInvFile = preg_replace('/[^A-Za-z0-9_-]/', '_', $invNo);
            $invoiceAttachment = [
                'filename' => "Invoice_{$safeInvFile}.pdf",
                'binary'   => $fallbackBinary,
            ];
        }

        $cleanSubject = str_replace(
            ["\r", "\n"],
            ' ',
            mb_substr(
                trim($subject) ?: ("Payment Receipt & Invoice" . ($invNo !== '' ? " #{$invNo}" : '') . " - {$companyName}"),
                0,
                200
            )
        );
        $defaultBody = "Hello {$pharmName},\n\n"
            . "Your credit card ending in " . ($last4 ?: 'XXXX') . " has been charged {$amtStr}"
            . ($invNo !== '' ? " for Invoice #{$invNo}" : '') . ".\n"
            . ($authCode !== '' ? "Authorization Code: {$authCode}\n" : '')
            . ($transNo !== '' ? "Transaction #: {$transNo}\n" : '')
            . "\nPlease find the attached Credit Card Charge Receipt"
            . ($invoiceAttachment !== null ? ' and Invoice PDF' : '')
            . ".\n\nThank you for your business,\n{$companyName}";
        $bodyText = trim($message) ?: $defaultBody;

        $mail = new \PHPMailer\PHPMailer\PHPMailer(true);
        try {
            $mail->isSMTP();
            $mail->Host       = (string)$emailCfg['host'];
            $mail->SMTPAuth   = true;
            $mail->Username   = (string)$emailCfg['username'];
            $mail->Password   = (string)$emailCfg['password'];
            $mail->SMTPSecure = ((int)($emailCfg['port'] ?? 587) === 465)
                ? \PHPMailer\PHPMailer\PHPMailer::ENCRYPTION_SMTPS
                : \PHPMailer\PHPMailer\PHPMailer::ENCRYPTION_STARTTLS;
            $mail->Port       = (int)($emailCfg['port'] ?? 587);
            $mail->Timeout    = 20;
            $mail->setFrom((string)$emailCfg['username'], $companyName);
            $mail->addAddress($cleanTo);

            if ($ccEmails !== '') {
                foreach (preg_split('/[,;\s]+/', $ccEmails) ?: [] as $cc) {
                    $cleanCc = trim($cc);
                    if ($cleanCc !== '' && filter_var($cleanCc, FILTER_VALIDATE_EMAIL)) {
                        $mail->addCC($cleanCc);
                    }
                }
            }

            $mail->isHTML(true);
            $mail->Subject = $cleanSubject;
            $mail->Body    = nl2br(htmlspecialchars($bodyText, ENT_QUOTES, 'UTF-8'));
            $mail->AltBody = $bodyText;
            $mail->addStringAttachment((string)$receipt['binary'], (string)$receipt['filename'], 'base64', 'application/pdf');
            if ($invoiceAttachment !== null && !empty($invoiceAttachment['binary'])) {
                $mail->addStringAttachment((string)$invoiceAttachment['binary'], (string)$invoiceAttachment['filename'], 'base64', 'application/pdf');
            }
            $mail->send();
        } catch (\Throwable $e) {
            self::logChargeActivity($conn, [
                'pay_id'          => !empty($row['pay_id']) ? (int)$row['pay_id'] : null,
                'customer_id'     => (int)$row['customer_id'],
                'proc_trackerid'  => $procTrackerId,
                'erp_invoice_id'  => $erpInvId ?: null,
                'invoice_no'      => $invNo,
                'card_last4'      => $last4,
                'action_type'     => 'EMAIL_FAILED',
                'amount'          => (float)($row['processed_amount'] ?? 0),
                'auth_code'       => $authCode,
                'trans_number'    => $transNo,
                'status'          => 'FAILED',
                'recipient_email' => $cleanTo,
                'details'         => 'Failed sending CC/Invoice email: ' . $e->getMessage(),
            ]);
            throw new \RuntimeException('Failed to send email: ' . $e->getMessage());
        }

        if (Connection::columnExists($conn, 'process_tracker', 'receipt_emailed_to')) {
            Connection::execute(
                $conn,
                'UPDATE process_tracker SET receipt_emailed_to = ?, receipt_emailed_at = NOW() WHERE proc_trackerid = ?',
                'si',
                [$cleanTo, $procTrackerId]
            );
        }

        $attachedNames = [$receipt['filename']];
        if ($invoiceAttachment !== null) {
            $attachedNames[] = $invoiceAttachment['filename'];
        }
        $actor = (string)($_SESSION['full_name'] ?? $_SESSION['username'] ?? 'User');
        $logDetail = "{$actor} emailed " . implode(' + ', $attachedNames) . " to {$cleanTo}.";

        if (Connection::tableExists($conn, 'process_tracker_logs')) {
            Connection::execute(
                $conn,
                'INSERT INTO process_tracker_logs (proc_trackerid, description) VALUES (?, ?)',
                'is',
                [$procTrackerId, $logDetail]
            );
        }
        self::logChargeActivity($conn, [
            'pay_id'          => !empty($row['pay_id']) ? (int)$row['pay_id'] : null,
            'customer_id'     => (int)$row['customer_id'],
            'proc_trackerid'  => $procTrackerId,
            'erp_invoice_id'  => $erpInvId ?: null,
            'invoice_no'      => $invNo,
            'card_last4'      => $last4,
            'action_type'     => 'RECEIPT_EMAILED',
            'amount'          => (float)($row['processed_amount'] ?? 0),
            'auth_code'       => $authCode,
            'trans_number'    => $transNo,
            'status'          => 'SENT',
            'recipient_email' => $cleanTo,
            'details'         => $logDetail,
        ]);
        AuditLogService::writeActivity($conn, $logDetail, 'Payment');

        return [
            'sent_to'     => $cleanTo,
            'attachments' => $attachedNames,
        ];
    }

    // ------------------------------------------------------------------
    // Import CC / ACH Information (PDF + CSV + XLSX)
    // ------------------------------------------------------------------

    public static function parseImportFile(mysqli $conn, array $file, int $customerId = 0): array
    {
        self::ensurePaymentModuleSchema($conn);
        if (!isset($file['error']) || $file['error'] !== UPLOAD_ERR_OK || empty($file['tmp_name']) || !is_uploaded_file($file['tmp_name'])) {
            throw new \InvalidArgumentException('Please upload a valid PDF, CSV, or Excel (.xlsx) file.');
        }

        $origName = (string)($file['name'] ?? '');
        $ext = strtolower(pathinfo($origName, PATHINFO_EXTENSION));
        if (!in_array($ext, ['pdf', 'csv', 'txt', 'xlsx'], true)) {
            throw new \InvalidArgumentException('Unsupported file format. Upload PDF, CSV, or XLSX.');
        }

        if ($ext === 'pdf') {
            $pdfCheck = mdash_validate_pdf_upload($file, 20 * 1024 * 1024);
            if (!$pdfCheck['ok']) {
                throw new \InvalidArgumentException($pdfCheck['error']);
            }
            $rawRows = self::parsePdfImport($conn, (string)$file['tmp_name'], $customerId);
        } elseif ($ext === 'xlsx') {
            $rawRows = self::parseXlsxImport((string)$file['tmp_name']);
        } else {
            $rawRows = self::parseCsvImport((string)$file['tmp_name']);
        }

        return self::normalizeImportedRows($conn, $rawRows, $customerId);
    }

    private static function parsePdfImport(mysqli $conn, string $tmpPath, int $customerId): array
    {
        if (function_exists('mdash_load_vendor_autoload')) {
            mdash_load_vendor_autoload();
        }
        if (!class_exists(\Smalot\PdfParser\Parser::class)) {
            throw new \RuntimeException('PDF parser dependency is not installed in backend/vendor.');
        }

        $parser = new \Smalot\PdfParser\Parser();
        $pdf = $parser->parseFile($tmpPath);
        $text = str_replace('_', '', (string)$pdf->getText());

        $parsedCustName = '';
        if (preg_match('/(?:Pharmacy Name|Customer Name)\s*:\s*([^\n\r]+?)(?:\s+Customer No|\s*$)/i', $text, $m)) {
            $parsedCustName = normalize_upper($m[1]);
        }

        $rows = [];

        // 1. Labeled single CC form fields
        $ccNum = '';
        $expRaw = '';
        $cardName = '';
        $ccBillAddr = '';
        if (preg_match('/(?:Card Number|CC Number|Number)\s*[:\.\-\s]*([0-9\s\-]{12,23})/i', $text, $m)) {
            $ccNum = preg_replace('/\D+/', '', $m[1]);
        }
        if (preg_match('/(?:Exp(?:\.|iration)?\s*Date)\s*[:\.\-\s]*([0-9]{2}\/[0-9]{2,4})/i', $text, $m)) {
            $expRaw = trim($m[1]);
        }
        if (preg_match('/(?:Name as it appears on the Card|Name on Card|Cardholder Name)\s*[:\.\-\s]*([^\n\r]+)/i', $text, $m)) {
            $cardName = normalize_upper($m[1]);
        }
        if (preg_match('/Billing Address\s*[:\.\-\s]*([^\n\r]+)/i', $text, $m)) {
            $ccBillAddr = normalize_upper($m[1]);
        }

        if ($ccNum !== '' && strlen($ccNum) >= 12) {
            $rows[] = [
                'customer_id'        => $customerId,
                'customer_name'      => $parsedCustName,
                'modeofpayment'      => 'CREDIT CARD',
                'payment_terms'      => 'NET 30',
                'status'             => 'AVAILABLE',
                'ccnum'              => $ccNum,
                'expiration'         => $expRaw,
                'security_code'      => '',
                'card_name'          => $cardName,
                'cc_billing_address' => $ccBillAddr,
            ];
        }

        // 2. Labeled ACH form fields
        $nameOnBank = '';
        $bankName   = '';
        $accNum     = '';
        $routing    = '';
        $bankAddr   = '';
        if (preg_match('/(?:Name on (?:the )?Account|Name on Bank)\s*[:\.\-\s]*([^\n\r]+)/i', $text, $m)) {
            $nameOnBank = normalize_upper($m[1]);
        }
        if (preg_match('/Bank Name\s*[:\.\-\s]*([^\n\r]+?)(?:\s+Account No|$)/i', $text, $m)) {
            $bankName = normalize_upper($m[1]);
        }
        if (preg_match('/(?:Account No\.?|ACCOUNT #|Account Number)\s*[:\.\-\s]*([0-9\s\-]{5,20})/i', $text, $m)) {
            $accNum = preg_replace('/\D+/', '', $m[1]);
        }
        if (preg_match('/(?:Routing No\.?|ROUTING #|Routing Number)\s*[:\.\-\s]*([0-9]{9})/i', $text, $m)) {
            $routing = trim($m[1]);
        }
        if (preg_match('/Bank Address\s*[:\.\-\s]*([^\n\r]+)/i', $text, $m)) {
            $bankAddr = normalize_upper($m[1]);
        }

        if ($accNum !== '' || $routing !== '') {
            $rows[] = [
                'customer_id'          => $customerId,
                'customer_name'        => $parsedCustName,
                'modeofpayment'        => 'ACH',
                'payment_terms'        => 'NET 30',
                'status'               => 'AVAILABLE',
                'acc_num'              => $accNum,
                'routing_number'       => $routing,
                'bank_name'            => $bankName,
                'name_on_bank'         => $nameOnBank,
                'bank_billing_address' => $bankAddr,
            ];
        }

        // 3. Fallback tabular extraction when labeled regex didn't catch multi-row PDFs
        if (empty($rows)) {
            if (preg_match_all('/(?:^|\s)((?:0[1-9]|1[0-2])[\/\-](?:20[2-9]\d))/', $text, $expMatches, PREG_OFFSET_CAPTURE)) {
                preg_match_all('/\b(\d{12,19})\b/', $text, $ccMatches);
                $ccCount = count($expMatches[1]);
                for ($i = 0; $i < $ccCount; $i++) {
                    $num = $ccMatches[1][$i] ?? '';
                    if ($num === '') {
                        continue;
                    }
                    $area = substr($text, $expMatches[1][$i][1] + strlen($expMatches[1][$i][0]), 90);
                    $cvvMatchVal = '';
                    if (preg_match('/^[^\d]*(\d{3,4})/', $area, $cm)) {
                        $cvvMatchVal = $cm[1];
                        $area = preg_replace('/' . preg_quote($cvvMatchVal, '/') . '/', ' ', $area, 1);
                    }
                    $parts = array_values(array_filter(array_map('trim', preg_split('/[\t\r\n]+|\s{2,}/', trim((string)$area)) ?: [])));
                    $rows[] = [
                        'customer_id'        => $customerId,
                        'customer_name'      => $parsedCustName,
                        'modeofpayment'      => 'CREDIT CARD',
                        'payment_terms'      => 'NET 30',
                        'status'             => 'AVAILABLE',
                        'ccnum'              => $num,
                        'expiration'         => $expMatches[1][$i][0],
                        'security_code'      => '',
                        'card_name'          => normalize_upper($parts[0] ?? ''),
                        'cc_billing_address' => normalize_upper($parts[1] ?? ''),
                    ];
                }
            }
            if (preg_match_all('/\b(\d{1,2}[\/\-]\d{1,2}[\/\-]\d{2,4})\s+(\d{9})\s+(\d{5,17})\b/', $text, $achMatches, PREG_OFFSET_CAPTURE)) {
                $achCount = count($achMatches[0]);
                for ($i = 0; $i < $achCount; $i++) {
                    $rows[] = [
                        'customer_id'    => $customerId,
                        'customer_name'  => $parsedCustName,
                        'modeofpayment'  => 'ACH',
                        'payment_terms'  => 'NET 30',
                        'status'         => 'AVAILABLE',
                        'routing_number' => trim($achMatches[2][$i][0]),
                        'acc_num'        => trim($achMatches[3][$i][0]),
                    ];
                }
            }
        }

        if (empty($rows)) {
            throw new \InvalidArgumentException('Could not detect Credit Card or ACH account fields inside the uploaded PDF.');
        }

        return $rows;
    }

    private static function parseCsvImport(string $tmpPath): array
    {
        $fh = @fopen($tmpPath, 'rb');
        if (!$fh) {
            throw new \RuntimeException('Unable to read uploaded CSV file.');
        }
        $rows = [];
        $headers = null;
        while (($line = fgetcsv($fh)) !== false) {
            if ($headers === null) {
                if (isset($line[0])) {
                    $line[0] = preg_replace('/^\xEF\xBB\xBF/', '', (string)$line[0]) ?? (string)$line[0];
                }
                $headers = array_map(static fn($h) => self::canonicalImportHeader((string)$h), $line);
                continue;
            }
            $nonEmpty = array_filter($line, static fn($v) => trim((string)$v) !== '');
            if (empty($nonEmpty)) {
                continue;
            }
            $assoc = [];
            foreach ($headers as $idx => $key) {
                if ($key !== '') {
                    $assoc[$key] = trim((string)($line[$idx] ?? ''));
                }
            }
            if (!empty($assoc)) {
                $rows[] = $assoc;
            }
        }
        fclose($fh);

        if (empty($rows)) {
            throw new \InvalidArgumentException('CSV file contains no data rows.');
        }
        return $rows;
    }

    private static function parseXlsxImport(string $tmpPath): array
    {
        if (!class_exists(\ZipArchive::class)) {
            throw new \RuntimeException('PHP ZipArchive extension is required to read .xlsx files. Please upload CSV or PDF.');
        }
        $zip = new \ZipArchive();
        if ($zip->open($tmpPath) !== true) {
            throw new \InvalidArgumentException('Unable to open uploaded .xlsx workbook.');
        }

        $sharedStrings = [];
        $ssXml = $zip->getFromName('xl/sharedStrings.xml');
        if ($ssXml !== false) {
            $sx = @simplexml_load_string($ssXml);
            if ($sx !== false) {
                foreach ($sx->si as $si) {
                    if (isset($si->t)) {
                        $sharedStrings[] = (string)$si->t;
                    } else {
                        $buf = '';
                        foreach ($si->r as $r) {
                            $buf .= (string)$r->t;
                        }
                        $sharedStrings[] = $buf;
                    }
                }
            }
        }

        $sheetXml = $zip->getFromName('xl/worksheets/sheet1.xml');
        $zip->close();
        if ($sheetXml === false) {
            throw new \InvalidArgumentException('Worksheet sheet1.xml not found in .xlsx file.');
        }

        $xml = @simplexml_load_string($sheetXml);
        if ($xml === false || !isset($xml->sheetData)) {
            throw new \InvalidArgumentException('Unable to parse .xlsx worksheet XML.');
        }

        $colLettersToIndex = static function (string $cellRef): int {
            $letters = preg_replace('/[^A-Z]/', '', strtoupper($cellRef));
            $idx = 0;
            for ($i = 0; $i < strlen($letters); $i++) {
                $idx = $idx * 26 + (ord($letters[$i]) - ord('A') + 1);
            }
            return max(0, $idx - 1);
        };

        $matrix = [];
        foreach ($xml->sheetData->row as $rowNode) {
            $rowArr = [];
            foreach ($rowNode->c as $cell) {
                $colIdx = $colLettersToIndex((string)$cell['r']);
                $type = (string)$cell['t'];
                $val = '';
                if ($type === 's') {
                    $sIdx = (int)$cell->v;
                    $val = $sharedStrings[$sIdx] ?? '';
                } elseif ($type === 'inlineStr') {
                    $val = (string)$cell->is->t;
                } else {
                    $val = (string)$cell->v;
                }
                $rowArr[$colIdx] = trim($val);
            }
            if (!empty(array_filter($rowArr, static fn($v) => $v !== ''))) {
                $matrix[] = $rowArr;
            }
        }

        if (count($matrix) < 2) {
            throw new \InvalidArgumentException('Excel workbook contains no data rows.');
        }

        $headerRow = $matrix[0];
        $maxCol = max(array_keys($headerRow));
        $headers = [];
        for ($i = 0; $i <= $maxCol; $i++) {
            $headers[$i] = self::canonicalImportHeader((string)($headerRow[$i] ?? ''));
        }

        $out = [];
        for ($r = 1; $r < count($matrix); $r++) {
            $assoc = [];
            foreach ($headers as $colIdx => $key) {
                if ($key !== '') {
                    $assoc[$key] = trim((string)($matrix[$r][$colIdx] ?? ''));
                }
            }
            if (!empty(array_filter($assoc, static fn($v) => $v !== ''))) {
                $out[] = $assoc;
            }
        }
        return $out;
    }

    private static function canonicalImportHeader(string $raw): string
    {
        $norm = strtolower(preg_replace('/[^a-z0-9]+/', '_', trim($raw)) ?? '');
        $norm = trim($norm, '_');
        $map = [
            'customer_id'          => 'customer_id',
            'cust_id'              => 'customer_id',
            'customer_no'          => 'customer_no',
            'cus_no'               => 'customer_no',
            'cus_id'               => 'customer_no',
            'customer_name'        => 'customer_name',
            'pharmacy_name'        => 'customer_name',
            'pharmacy'             => 'customer_name',
            'modeofpayment'        => 'modeofpayment',
            'mode_of_payment'      => 'modeofpayment',
            'mop'                  => 'modeofpayment',
            'payment_terms'        => 'payment_terms',
            'terms'                => 'payment_terms',
            'status'               => 'status',
            'ccnum'                => 'ccnum',
            'card_number'          => 'ccnum',
            'cc_number'            => 'ccnum',
            'expiration'           => 'expiration',
            'exp'                  => 'expiration',
            'exp_date'             => 'expiration',
            'security_code'        => 'security_code',
            'cvv'                  => 'security_code',
            'card_name'            => 'card_name',
            'cardholder_name'      => 'card_name',
            'cc_billing_address'   => 'cc_billing_address',
            'billing_address'      => 'cc_billing_address',
            'acc_num'              => 'acc_num',
            'account_number'       => 'acc_num',
            'account_no'           => 'acc_num',
            'routing_number'       => 'routing_number',
            'routing_no'           => 'routing_number',
            'routing'              => 'routing_number',
            'bank_name'            => 'bank_name',
            'name_on_bank'         => 'name_on_bank',
            'name_on_account'      => 'name_on_bank',
            'bank_billing_address' => 'bank_billing_address',
            'bank_address'         => 'bank_billing_address',
        ];
        return $map[$norm] ?? $norm;
    }

    private static function normalizeImportedRows(mysqli $conn, array $rawRows, int $fallbackCustomerId): array
    {
        $customers = Connection::fetchAll(
            $conn,
            'SELECT customer_id, customer_no, customer_name FROM customer WHERE (is_deleted = 0 OR is_deleted IS NULL)'
        );
        $byId = [];
        $byNo = [];
        $byName = [];
        foreach ($customers as $c) {
            $cid = (int)$c['customer_id'];
            $byId[$cid] = $c;
            $noKey = strtoupper(trim((string)($c['customer_no'] ?? '')));
            if ($noKey !== '') {
                $byNo[$noKey] = $c;
            }
            $nameKey = strtoupper(trim((string)($c['customer_name'] ?? '')));
            if ($nameKey !== '') {
                $byName[$nameKey] = $c;
            }
        }

        $out = [];
        foreach ($rawRows as $idx => $r) {
            $cid = (int)($r['customer_id'] ?? 0);
            $matched = ($cid > 0 && isset($byId[$cid])) ? $byId[$cid] : null;
            if (!$matched && !empty($r['customer_no'])) {
                $matched = $byNo[strtoupper(trim((string)$r['customer_no']))] ?? null;
            }
            if (!$matched && !empty($r['customer_name'])) {
                $matched = $byName[strtoupper(trim((string)$r['customer_name']))] ?? null;
            }
            if (!$matched && $fallbackCustomerId > 0 && isset($byId[$fallbackCustomerId])) {
                $matched = $byId[$fallbackCustomerId];
            }

            $mop = normalize_upper((string)($r['modeofpayment'] ?? ''));
            $ccDigits = preg_replace('/\D+/', '', (string)($r['ccnum'] ?? ''));
            $accDigits = preg_replace('/\D+/', '', (string)($r['acc_num'] ?? ''));
            $routing = preg_replace('/\D+/', '', (string)($r['routing_number'] ?? ''));
            if ($mop === '') {
                $mop = ($accDigits !== '' || $routing !== '' || !empty($r['bank_name'])) ? 'ACH' : 'CREDIT CARD';
            }

            $expNorm = self::normalizeExpYm((string)($r['expiration'] ?? ''));
            $rawCvvIgnored = preg_replace('/\D+/', '', (string)($r['security_code'] ?? ''));
            $terms = normalize_upper((string)($r['payment_terms'] ?? 'NET 30')) ?: 'NET 30';
            $status = normalize_upper((string)($r['status'] ?? 'AVAILABLE')) ?: 'AVAILABLE';

            $warnings = [];
            if ($rawCvvIgnored !== '') {
                $warnings[] = 'CVV/CVC is ignored (not stored per PCI compliance)';
            }
            if (!$matched) {
                $warnings[] = 'Customer not auto-matched — select manually';
            }
            if ($mop === 'CREDIT CARD') {
                if (strlen($ccDigits) < 12 || strlen($ccDigits) > 19) {
                    $warnings[] = 'Card number must be 12–19 digits';
                }
            } else {
                if (trim((string)($r['bank_name'] ?? '')) === '') {
                    $warnings[] = 'Bank name recommended/required';
                }
                if ($routing === '') {
                    $warnings[] = 'Routing number missing';
                }
            }

            $acctForLast4 = ($mop === 'CREDIT CARD') ? $ccDigits : $accDigits;
            $last4 = $acctForLast4 !== '' ? substr($acctForLast4, -4) : '';

            $out[] = [
                'row_index'            => $idx + 1,
                'customer_id'          => $matched ? (int)$matched['customer_id'] : 0,
                'customer_name'        => $matched ? (string)$matched['customer_name'] : (string)($r['customer_name'] ?? ''),
                'customer_no'          => $matched ? (string)$matched['customer_no'] : (string)($r['customer_no'] ?? ''),
                'modeofpayment'        => $mop,
                'payment_terms'        => $terms,
                'status'               => $status,
                'ccnum'                => $ccDigits,
                'expiration'           => $expNorm,
                'security_code'        => '',
                'card_name'            => normalize_upper((string)($r['card_name'] ?? '')),
                'cc_billing_address'   => normalize_upper((string)($r['cc_billing_address'] ?? '')),
                'acc_num'              => $accDigits,
                'routing_number'       => $routing,
                'bank_name'            => normalize_upper((string)($r['bank_name'] ?? '')),
                'name_on_bank'         => normalize_upper((string)($r['name_on_bank'] ?? '')),
                'bank_billing_address' => normalize_upper((string)($r['bank_billing_address'] ?? '')),
                'last4'                => $last4,
                'valid'                => empty($warnings),
                'warnings'             => $warnings,
            ];
        }
        return $out;
    }

    private static function normalizeExpYm(string $raw): string
    {
        $s = trim($raw);
        if ($s === '') {
            return '';
        }
        if (preg_match('/^(\d{4})[\/\-](0[1-9]|1[0-2])/', $s, $m)) {
            return $m[1] . '-' . $m[2];
        }
        if (preg_match('/^(0?[1-9]|1[0-2])[\/\-](\d{2,4})$/', $s, $m)) {
            $year = strlen($m[2]) === 2 ? ('20' . $m[2]) : $m[2];
            $month = str_pad($m[1], 2, '0', STR_PAD_LEFT);
            return $year . '-' . $month;
        }
        return '';
    }

    public static function commitImportedPayments(mysqli $conn, array $records): array
    {
        self::ensurePaymentModuleSchema($conn);
        if (empty($records)) {
            throw new \InvalidArgumentException('No payment rows selected to import.');
        }

        $existingPwd = '';
        $pwdRow = Connection::fetchOne($conn, "SELECT cc_password FROM payment WHERE cc_password IS NOT NULL AND cc_password != '' LIMIT 1");
        if ($pwdRow) {
            $existingPwd = (string)$pwdRow['cc_password'];
        }

        $allowedModes = ['ACH', 'CHEQUE', 'CREDIT CARD', 'ACH CHEQUE', 'COD'];
        $allowedTerms = ['NET 30', 'NET 15', 'NET 10', 'AUTOPAY ON DUE', 'AUTOPAY COD'];
        $allowedStatuses = ['AVAILABLE', 'ON-HOLD', 'CANCELLED', 'TEMPORARY', 'ONE-TIME PAYMENT'];

        $imported = 0;
        $skipped = 0;
        $errors = [];

        $conn->begin_transaction();
        try {
            foreach ($records as $idx => $rec) {
                $rowNo = $idx + 1;
                $custId = (int)($rec['customer_id'] ?? 0);
                if ($custId <= 0) {
                    $skipped++;
                    $errors[] = "Row #{$rowNo}: Customer is required.";
                    continue;
                }
                $mop = normalize_upper((string)($rec['modeofpayment'] ?? 'CREDIT CARD'));
                if (!in_array($mop, $allowedModes, true)) {
                    $mop = 'CREDIT CARD';
                }
                $terms = normalize_upper((string)($rec['payment_terms'] ?? 'NET 30'));
                if (!in_array($terms, $allowedTerms, true)) {
                    $terms = 'NET 30';
                }
                $status = normalize_upper((string)($rec['status'] ?? 'AVAILABLE'));
                if (!in_array($status, $allowedStatuses, true)) {
                    $status = 'AVAILABLE';
                }

                $isCc = ($mop === 'CREDIT CARD');
                $acctPlain = preg_replace('/\D+/', '', (string)($isCc ? ($rec['ccnum'] ?? '') : ($rec['acc_num'] ?? '')));
                $routing = preg_replace('/\D+/', '', (string)($rec['routing_number'] ?? ''));
                $bankName = normalize_upper((string)($rec['bank_name'] ?? ''));

                if ($isCc && (strlen($acctPlain) < 12 || strlen($acctPlain) > 19)) {
                    $skipped++;
                    $errors[] = "Row #{$rowNo}: Invalid credit card number.";
                    continue;
                }
                if (!$isCc && ($bankName === '' || $routing === '')) {
                    $skipped++;
                    $errors[] = "Row #{$rowNo}: Bank name and routing number are required for ACH/Cheque.";
                    continue;
                }

                // Duplicate account check for customer
                if ($acctPlain !== '') {
                    $dupRows = Connection::fetchAll(
                        $conn,
                        "SELECT customer_cc, customer_cc_encrypted FROM payment WHERE customer_id = ? AND customer_status != 'CANCELLED'",
                        'i',
                        [$custId]
                    );
                    $isDup = false;
                    foreach ($dupRows as $dr) {
                        $existingVal = self::safeDecryptField((string)($dr['customer_cc'] ?? ''), !empty($dr['customer_cc_encrypted']) ? 1 : 0);
                        if (preg_replace('/\D+/', '', $existingVal) === $acctPlain) {
                            $isDup = true;
                            break;
                        }
                    }
                    if ($isDup) {
                        $skipped++;
                        $errors[] = "Row #{$rowNo}: Duplicate card/account number for this customer.";
                        continue;
                    }
                }

                $expYm = self::normalizeExpYm((string)($rec['expiration'] ?? ''));
                $expDate = $expYm !== '' ? ($expYm . '-01') : null;

                $ccEnc = $acctPlain !== '' ? encrypt_sensitive_value($acctPlain) : null;
                $last4 = $acctPlain !== '' ? substr($acctPlain, -4) : null;
                $ccFlag = $acctPlain !== '' ? 1 : 0;

                // PCI-DSS: Never store CVV / security codes at rest
                $cvvEnc = null;
                $cvvFlag = 0;

                $cardName = normalize_upper((string)($rec['card_name'] ?? ''));
                $ccBillAddr = normalize_upper((string)($rec['cc_billing_address'] ?? ''));
                $nameOnBank = normalize_upper((string)($rec['name_on_bank'] ?? ''));
                $bankBillAddr = normalize_upper((string)($rec['bank_billing_address'] ?? ''));
                $today = date('Y-m-d');

                $payId = Connection::insert(
                    $conn,
                    "INSERT INTO payment
                        (customer_id, bank_name, routing_number, customer_mop, customer_cc, customer_cc_last4, customer_cc_encrypted,
                         customer_exp, customer_status, card_name, payment_terms, security_code, security_code_encrypted, cc_password,
                         cc_billing_address, name_on_bank, bank_billing_address, payment_date)
                     VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)",
                    'isssssisssssisssss',
                    [
                        $custId,
                        $bankName,
                        $routing,
                        $mop,
                        $ccEnc,
                        $last4,
                        $ccFlag,
                        $expDate,
                        $status,
                        $cardName,
                        $terms,
                        $cvvEnc,
                        $cvvFlag,
                        $existingPwd,
                        $ccBillAddr,
                        $nameOnBank,
                        $bankBillAddr,
                        $today,
                    ]
                );

                self::logChargeActivity($conn, [
                    'pay_id'      => $payId,
                    'customer_id' => $custId,
                    'card_last4'  => $last4 ?: '',
                    'action_type' => 'IMPORT_CC_ACH',
                    'status'      => 'IMPORTED',
                    'details'     => "Imported {$mop} method (•••• " . ($last4 ?: 'N/A') . ') into vault.',
                ]);
                $imported++;
            }

            $conn->commit();
        } catch (\Throwable $e) {
            $conn->rollback();
            throw $e;
        }

        $actor = (string)($_SESSION['full_name'] ?? $_SESSION['username'] ?? 'User');
        AuditLogService::writeActivity($conn, "{$actor} imported {$imported} CC/ACH payment method(s) (skipped: {$skipped}).", 'Payment');

        return [
            'imported_count' => $imported,
            'skipped_count'  => $skipped,
            'errors'         => $errors,
        ];
    }

    public static function buildImportTemplateCsv(): string
    {
        $fp = fopen('php://temp', 'r+');
        fputcsv($fp, [
            'customer_no', 'customer_name', 'modeofpayment', 'payment_terms', 'status',
            'card_name', 'ccnum', 'expiration', 'cc_billing_address',
            'bank_name', 'name_on_bank', 'acc_num', 'routing_number', 'bank_billing_address',
        ]);
        fputcsv($fp, [
            'CUS-0001', 'SAMPLE PHARMACY', 'CREDIT CARD', 'NET 30', 'AVAILABLE',
            'JOHN DOE', '4111111111111111', '2028-12', '123 MAIN ST, NEW YORK, NY 10001',
            '', '', '', '', '',
        ]);
        fputcsv($fp, [
            'CUS-0001', 'SAMPLE PHARMACY', 'ACH', 'NET 30', 'AVAILABLE',
            '', '', '', '',
            'CHASE BANK', 'SAMPLE PHARMACY LLC', '9876543210', '021000021', '456 BANK AVE, NEW YORK, NY 10001',
        ]);
        rewind($fp);
        $csv = (string)stream_get_contents($fp);
        fclose($fp);
        return $csv;
    }

    // ------------------------------------------------------------------
    // CC / ACH Authorization Form PDF Export
    // ------------------------------------------------------------------

    public static function buildPaymentAuthFormPdfFromPayId(mysqli $conn, int $payId, bool $includeFull = false): array
    {
        self::ensurePaymentModuleSchema($conn);
        $expExpr = self::paymentExpSelectExpr($conn, 'p');
        $row = Connection::fetchOne(
            $conn,
            "SELECT p.*, {$expExpr},
                    c.customer_no, c.customer_name, c.customer_phone, c.customer_fax, c.customer_email,
                    c.shipping_address, c.billing_address
             FROM payment p
             LEFT JOIN customer c ON c.customer_id = p.customer_id
             WHERE p.pay_id = ?
             LIMIT 1",
            'i',
            [$payId]
        );
        if (!$row) {
            throw new \RuntimeException('Payment method not found.', 404);
        }

        $expDisp = trim((string)($row['expiration'] ?? ''));
        if (preg_match('/^(\d{4})-(\d{2})/', $expDisp, $m)) {
            $expDisp = $m[2] . '/' . $m[1];
        }

        $ccNum = '';
        $accNum = '';
        $mop = strtoupper((string)($row['customer_mop'] ?? 'CREDIT CARD'));
        if ($includeFull) {
            $decrypted = self::decryptPaymentAccount($row);
            if ($mop === 'CREDIT CARD') {
                $ccNum = $decrypted;
            } else {
                $accNum = $decrypted;
            }
        }

        $company = CompanySettingsService::getSettings($conn);
        $company['logo_path'] = CompanySettingsService::getLogoFilePath($conn);
        $payload = [
            'customer_name'        => (string)($row['customer_name'] ?? ''),
            'customer_no'          => (string)($row['customer_no'] ?? ''),
            'shipping_address'     => (string)($row['shipping_address'] ?: $row['billing_address'] ?: ''),
            'customer_phone'       => (string)($row['customer_phone'] ?? ''),
            'customer_fax'         => (string)($row['customer_fax'] ?? ''),
            'customer_email'       => (string)($row['customer_email'] ?? ''),
            'modeofpayment'        => $mop,
            'payment_terms'        => (string)($row['payment_terms'] ?? 'NET 30'),
            'status'               => (string)($row['customer_status'] ?? 'AVAILABLE'),
            'card_name'            => (string)($row['card_name'] ?? ''),
            'cc_num'               => $ccNum,
            'last4'                => (string)($row['customer_cc_last4'] ?? ''),
            'expiration'           => $expDisp,
            'cvv'                  => $mop === 'CREDIT CARD' ? 'Not retained (PCI)' : '',
            'cc_billing_address'   => (string)($row['cc_billing_address'] ?? ''),
            'name_on_bank'         => (string)($row['name_on_bank'] ?? ''),
            'bank_name'            => (string)($row['bank_name'] ?? ''),
            'acc_num'              => $accNum,
            'routing_number'       => (string)($row['routing_number'] ?? ''),
            'bank_billing_address' => (string)($row['bank_billing_address'] ?? ''),
            'company'              => $company,
        ];

        $binary = PdfGeneratorService::buildPaymentAuthorizationFormPdf($payload);
        $actor = (string)($_SESSION['full_name'] ?? $_SESSION['username'] ?? 'User');
        AuditLogService::logSensitiveAccess($conn, 'EXPORT_CC_ACH_FORM', 'payment', $payId, (int)$row['customer_id'], 'SUCCESS', "Exported CC/ACH form for {$row['customer_name']}");
        self::logChargeActivity($conn, [
            'pay_id'      => $payId,
            'customer_id' => (int)$row['customer_id'],
            'card_last4'  => (string)($row['customer_cc_last4'] ?? ''),
            'action_type' => 'FORM_EXPORTED',
            'status'      => 'SUCCESS',
            'details'     => "{$actor} exported CC/ACH Authorization Form PDF.",
        ]);

        $safeCust = preg_replace('/[^A-Za-z0-9_-]/', '_', (string)($row['customer_name'] ?: 'Customer'));
        return [
            'binary'   => $binary,
            'filename' => "CC_ACH_Authorization_{$safeCust}.pdf",
        ];
    }

    public static function buildPaymentAuthFormPdfFromInput(mysqli $conn, array $input): array
    {
        self::ensurePaymentModuleSchema($conn);
        $customerId = (int)($input['customer_id'] ?? $input['customer_pay_id'] ?? 0);
        $cust = $customerId > 0
            ? Connection::fetchOne(
                $conn,
                'SELECT customer_no, customer_name, customer_phone, customer_fax, customer_email, shipping_address, billing_address FROM customer WHERE customer_id = ? LIMIT 1',
                'i',
                [$customerId]
            )
            : null;

        $expRaw = trim((string)($input['expiration'] ?? ''));
        if (preg_match('/^(\d{4})-(\d{2})/', $expRaw, $m)) {
            $expRaw = $m[2] . '/' . $m[1];
        }

        $ccNum = trim((string)($input['ccnum'] ?? ''));
        $accNum = trim((string)($input['acc_num'] ?? ''));
        $mop = normalize_upper((string)($input['modeofpayment'] ?? 'CREDIT CARD'));
        $last4 = $mop === 'CREDIT CARD'
            ? substr(preg_replace('/\D+/', '', $ccNum), -4)
            : substr(preg_replace('/\D+/', '', $accNum), -4);

        $company = CompanySettingsService::getSettings($conn);
        $company['logo_path'] = CompanySettingsService::getLogoFilePath($conn);
        $payload = [
            'customer_name'        => (string)($cust['customer_name'] ?? $input['customer_name'] ?? ''),
            'customer_no'          => (string)($cust['customer_no'] ?? ''),
            'shipping_address'     => (string)($cust['shipping_address'] ?? $cust['billing_address'] ?? ''),
            'customer_phone'       => (string)($cust['customer_phone'] ?? ''),
            'customer_fax'         => (string)($cust['customer_fax'] ?? ''),
            'customer_email'       => (string)($cust['customer_email'] ?? ''),
            'modeofpayment'        => $mop,
            'payment_terms'        => normalize_upper((string)($input['payment_terms'] ?? 'NET 30')),
            'status'               => normalize_upper((string)($input['status'] ?? 'AVAILABLE')),
            'card_name'            => normalize_upper((string)($input['card_name'] ?? '')),
            'cc_num'               => $ccNum,
            'last4'                => $last4,
            'expiration'           => $expRaw,
            'cvv'                  => trim((string)($input['security_code'] ?? '')),
            'cc_billing_address'   => normalize_upper((string)($input['cc_billing_address'] ?? $input['billing_address'] ?? '')),
            'name_on_bank'         => normalize_upper((string)($input['name_on_bank'] ?? '')),
            'bank_name'            => normalize_upper((string)($input['bank_name'] ?? '')),
            'acc_num'              => $accNum,
            'routing_number'       => trim((string)($input['routing_number'] ?? '')),
            'bank_billing_address' => normalize_upper((string)($input['bank_billing_address'] ?? $input['billing_address'] ?? '')),
            'company'              => $company,
        ];

        $binary = PdfGeneratorService::buildPaymentAuthorizationFormPdf($payload);
        $actor = (string)($_SESSION['full_name'] ?? $_SESSION['username'] ?? 'User');
        self::logChargeActivity($conn, [
            'customer_id' => $customerId,
            'card_last4'  => $last4,
            'action_type' => 'FORM_EXPORTED',
            'status'      => 'SUCCESS',
            'details'     => "{$actor} exported CC/ACH Authorization Form from form input.",
        ]);

        $safeCust = preg_replace('/[^A-Za-z0-9_-]/', '_', $payload['customer_name'] ?: 'Customer');
        return [
            'binary'   => $binary,
            'filename' => "CC_ACH_Authorization_{$safeCust}.pdf",
        ];
    }
}
