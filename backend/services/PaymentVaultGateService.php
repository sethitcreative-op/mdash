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
 * Payment Vault Gate, Schema, Listing, Decryption & Security Audit Service
 */
class PaymentVaultGateService
{
    public const PAYMENT_GATE_TTL = 1800; // 30 minutes sliding window
    private static bool $schemaEnsured = false;

    public static function ensurePaymentModuleSchema(mysqli $conn): void
    {
        if (self::$schemaEnsured) {
            return;
        }
        self::$schemaEnsured = true;

        Connection::runSchemaOnce($conn, 'schema_v_payment_module', '3', static function (mysqli $db): void {
            $statements = [];
            if (!Connection::columnExists($db, 'user', 'payment_security_code')) {
                $statements[] = "ALTER TABLE `user` ADD COLUMN IF NOT EXISTS `payment_security_code` VARCHAR(255) NULL, ADD COLUMN IF NOT EXISTS `payment_security_code_updated_at` DATETIME NULL";
            }
            if (!Connection::columnExists($db, 'user', 'can_manage_aging_periods')) {
                $statements[] = "ALTER TABLE `user` ADD COLUMN IF NOT EXISTS `can_manage_aging_periods` TINYINT(1) NOT NULL DEFAULT 0";
            }
            if (Connection::tableExists($db, 'payment') && !Connection::columnExists($db, 'payment', 'card_brand')) {
                $statements[] = "ALTER TABLE `payment`
                    ADD COLUMN IF NOT EXISTS `card_brand` VARCHAR(60) NULL,
                    ADD COLUMN IF NOT EXISTS `card_type` VARCHAR(40) NULL,
                    ADD COLUMN IF NOT EXISTS `card_level` VARCHAR(60) NULL,
                    ADD COLUMN IF NOT EXISTS `card_issuer` VARCHAR(160) NULL,
                    ADD COLUMN IF NOT EXISTS `card_country` VARCHAR(16) NULL,
                    ADD COLUMN IF NOT EXISTS `card_bin` VARCHAR(12) NULL,
                    ADD COLUMN IF NOT EXISTS `card_is_valid` TINYINT(1) NULL,
                    ADD COLUMN IF NOT EXISTS `card_is_test` TINYINT(1) NOT NULL DEFAULT 0,
                    ADD COLUMN IF NOT EXISTS `card_risk_level` VARCHAR(30) NULL,
                    ADD COLUMN IF NOT EXISTS `card_risk_score` INT NULL,
                    ADD COLUMN IF NOT EXISTS `card_validated_at` DATETIME NULL";
            }
            if (
                Connection::tableExists($db, 'process_tracker') &&
                (!Connection::columnExists($db, 'process_tracker', 'pay_id') || !Connection::columnExists($db, 'process_tracker', 'auth_code'))
            ) {
                $statements[] = "ALTER TABLE `process_tracker`
                    ADD COLUMN IF NOT EXISTS `pay_id` INT NULL AFTER `customer_id`,
                    ADD COLUMN IF NOT EXISTS `auth_code` VARCHAR(100) NULL AFTER `trans_number`,
                    ADD COLUMN IF NOT EXISTS `charged_by` INT NULL,
                    ADD COLUMN IF NOT EXISTS `charged_by_name` VARCHAR(150) NULL,
                    ADD COLUMN IF NOT EXISTS `receipt_emailed_to` VARCHAR(255) NULL,
                    ADD COLUMN IF NOT EXISTS `receipt_emailed_at` DATETIME NULL";
            }
            if (Connection::tableExists($db, 'process_tracker') && !Connection::columnExists($db, 'process_tracker', 'idempotency_key')) {
                $statements[] = "ALTER TABLE `process_tracker` ADD COLUMN `idempotency_key` VARCHAR(80) NULL, ADD UNIQUE KEY `uq_pt_idempotency` (`idempotency_key`)";
            }
            if (!Connection::tableExists($db, 'payment_charge_logs')) {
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
                    @$db->query($sql);
                } catch (\Throwable $e) {
                    error_log('PaymentService schema sync skipped: ' . $e->getMessage());
                }
            }

            // Scrub any legacy stored CVV / security codes at rest (PCI-DSS compliance)
            try {
                if (Connection::tableExists($db, 'payment') && Connection::columnExists($db, 'payment', 'security_code')) {
                    $hasLegacyCvv = Connection::fetchOne(
                        $db,
                        'SELECT 1 AS found FROM payment WHERE security_code IS NOT NULL OR security_code_encrypted <> 0 LIMIT 1'
                    );
                    if ($hasLegacyCvv) {
                        @$db->query('UPDATE payment SET security_code = NULL, security_code_encrypted = 0 WHERE security_code IS NOT NULL OR security_code_encrypted <> 0');
                    }
                }
            } catch (\Throwable $e) {
                error_log('PaymentService legacy CVV scrub skipped: ' . $e->getMessage());
            }
        });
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

    public static function paymentValidatorSelectExpr(mysqli $conn, string $tableAlias = ''): string
    {
        $prefix = $tableAlias !== '' ? rtrim($tableAlias, '.') . '.' : '';
        if (CardValidatorService::hasValidatorColumns($conn)) {
            return implode(', ', [
                "{$prefix}card_brand",
                "{$prefix}card_type",
                "{$prefix}card_level",
                "{$prefix}card_issuer",
                "{$prefix}card_country",
                "{$prefix}card_bin",
                "{$prefix}card_is_valid",
                "{$prefix}card_is_test",
                "{$prefix}card_risk_level",
                "{$prefix}card_risk_score",
                "{$prefix}card_validated_at",
            ]);
        }
        return "NULL AS card_brand, NULL AS card_type, NULL AS card_level, NULL AS card_issuer, "
            . "NULL AS card_country, NULL AS card_bin, NULL AS card_is_valid, 0 AS card_is_test, "
            . "NULL AS card_risk_level, NULL AS card_risk_score, NULL AS card_validated_at";
    }

    public static function normalizeValidatorRowFields(array &$row): void
    {
        $row['card_is_valid'] = array_key_exists('card_is_valid', $row) && $row['card_is_valid'] !== null
            ? ((int)$row['card_is_valid'] === 1)
            : null;
        $row['card_is_test'] = !empty($row['card_is_test']);
        $row['card_risk_score'] = array_key_exists('card_risk_score', $row) && $row['card_risk_score'] !== null && $row['card_risk_score'] !== ''
            ? (int)$row['card_risk_score']
            : null;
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
            $msg = $attempts >= 5
                ? 'Too many failed attempts (5 of 5). Security gate locked for 15 minutes.'
                : "Incorrect personal payment security code (attempt {$attempts} of 5 before 15-minute lockout).";
            return ['success' => false, 'code' => 403, 'message' => $msg];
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
        if (!preg_match('/^(?=.*[a-z])(?=.*[A-Z])(?=.*\d)(?=.*[^A-Za-z0-9\s])\S{8,32}$/', $cleanNew)) {
            return ['success' => false, 'code' => 400, 'message' => 'Security code must be 8–32 non-space chars with uppercase, lowercase, digit, and special character.'];
        }
        if (trim($loginPassword) === '') {
            return ['success' => false, 'code' => 400, 'message' => 'Your MDash login password is required to set or update your security code.'];
        }

        $rl = mdash_rate_limit_check($conn, 'set_security_code', (string)$userId);
        if ($rl['blocked']) {
            $mins = max(1, (int)ceil($rl['retry_after'] / 60));
            return ['success' => false, 'code' => 429, 'message' => "Too many failed password attempts. Try again in {$mins} minute(s)."];
        }

        $userRow = Connection::fetchOne($conn, 'SELECT emp_pass FROM user WHERE emp_id = ? LIMIT 1', 'i', [$userId]);
        if (!$userRow) {
            return ['success' => false, 'code' => 404, 'message' => 'User account not found.'];
        }

        $pwdCheck = AuthService::verifyUserPasswordValue($loginPassword, (string)($userRow['emp_pass'] ?? ''));
        if (!$pwdCheck['matched']) {
            $attempts = mdash_rate_limit_hit($conn, 'set_security_code', (string)$userId, 0, 900);
            if ($attempts >= 5) {
                mdash_rate_limit_set_lock($conn, 'set_security_code', (string)$userId, 900);
            }
            $msg = $attempts >= 5
                ? 'Too many failed password attempts (5 of 5). Locked for 15 minutes.'
                : 'Incorrect MDash login password.';
            return ['success' => false, 'code' => $attempts >= 5 ? 429 : 403, 'message' => $msg];
        }
        mdash_rate_limit_reset($conn, 'set_security_code', (string)$userId);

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
        $valExpr = self::paymentValidatorSelectExpr($conn, 'p');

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
                p.customer_status, p.payment_date, {$valExpr}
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
            self::normalizeValidatorRowFields($r);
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

    public static function getPaymentMethodById(mysqli $conn, int $payId): ?array
    {
        self::ensurePaymentModuleSchema($conn);
        if ($payId <= 0) {
            return null;
        }

        $role = strtoupper(trim((string)($_SESSION['user_type'] ?? '')));
        $canReveal = in_array($role, ['ADMIN', 'ACCOUNTING'], true);
        $expExpr = self::paymentExpSelectExpr($conn, 'p');
        $valExpr = self::paymentValidatorSelectExpr($conn, 'p');

        $row = Connection::fetchOne(
            $conn,
            "SELECT
                p.pay_id, p.customer_id,
                COALESCE(c.customer_name, 'Unknown') AS customer_name,
                COALESCE(c.customer_no, '') AS customer_no,
                COALESCE(c.customer_email, '') AS customer_email,
                p.customer_mop, p.payment_terms, p.customer_cc_last4,
                p.card_name, {$expExpr}, p.bank_name, p.routing_number,
                p.name_on_bank, p.cc_billing_address, p.bank_billing_address,
                p.customer_status, p.payment_date, {$valExpr}
             FROM payment p
             LEFT JOIN customer c ON p.customer_id = c.customer_id
             WHERE p.pay_id = ?
               AND (c.is_deleted = 0 OR c.is_deleted IS NULL)
             LIMIT 1",
            'i',
            [$payId]
        );

        if (!$row) {
            return null;
        }

        $expRaw = trim((string)($row['expiration'] ?? ''));
        $expYm = '';
        $expDisp = '';
        if (preg_match('/^(\d{4})-(\d{2})/', $expRaw, $m)) {
            $expYm = $m[1] . '-' . $m[2];
            $expDisp = $m[2] . '/' . $m[1];
        }
        $row['exp_ym'] = $expYm;
        $row['expiration'] = $expDisp ?: $expRaw;
        $row['can_reveal'] = $canReveal;
        self::normalizeValidatorRowFields($row);

        $processedBy = '';
        if (Connection::tableExists($conn, 'payment_charge_logs')) {
            $lr = Connection::fetchOne(
                $conn,
                "SELECT actor_name FROM payment_charge_logs WHERE pay_id = ? AND actor_name IS NOT NULL AND actor_name != '' ORDER BY charge_log_id DESC LIMIT 1",
                'i',
                [$payId]
            );
            if ($lr && !empty($lr['actor_name'])) {
                $processedBy = (string)$lr['actor_name'];
            }
        }
        if ($processedBy === '' && !empty($row['customer_id']) && Connection::tableExists($conn, 'process_tracker')) {
            $ptCols = Connection::columnExists($conn, 'process_tracker', 'charged_by_name')
                ? "COALESCE(NULLIF(charged_by_name, ''), NULLIF(authorization_form, '')) AS proc_actor"
                : "NULLIF(authorization_form, '') AS proc_actor";
            $pr = Connection::fetchOne(
                $conn,
                "SELECT {$ptCols} FROM process_tracker WHERE customer_id = ? ORDER BY proc_trackerid DESC LIMIT 1",
                'i',
                [(int)$row['customer_id']]
            );
            if ($pr && !empty($pr['proc_actor'])) {
                $processedBy = (string)$pr['proc_actor'];
            }
        }
        $row['processed_by'] = $processedBy;

        return $row;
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
        if ($storedHash === '' && Connection::tableExists($conn, 'system_settings')) {
            $defSetting = Connection::fetchOne($conn, "SELECT setting_value FROM system_settings WHERE setting_key = 'payment_default_cc_password_hash' LIMIT 1");
            $storedHash = trim((string)($defSetting['setting_value'] ?? ''));
        }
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
                'details'     => "Incorrect vault password during credential reveal (attempt #{$attempts}).",
            ]);
            $msg = $attempts >= 5
                ? 'Too many failed attempts (5 of 5). Vault reveal locked for 15 minutes.'
                : "Incorrect verification password (attempt {$attempts} of 5 before 15-minute lockout).";
            return ['success' => false, 'code' => 403, 'message' => $msg];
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
            'success'           => true,
            'status'            => 'success',
            'card_number'       => $cardOrAcc,
            'account_number'    => $cardOrAcc,
            'has_stored_number' => ($cardOrAcc !== ''),
            'security_code'     => '',
            'cvv'               => '',
            'cvv_stored'        => false,
        ];
    }

    public static function pickNonEmptyField(array $record, array $keys): string
    {
        foreach ($keys as $key) {
            if (isset($record[$key]) && trim((string)$record[$key]) !== '') {
                return (string)$record[$key];
            }
        }
        return '';
    }

    public static function safeDecryptField(string $raw, ?int $flag): string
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

    public static function decryptPaymentAccount(array $row): string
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

    public static function resolveNewMethodVaultPasswordHash(mysqli $conn, string $explicitPassword = ''): string
    {
        $clean = trim($explicitPassword);
        if ($clean !== '') {
            if (!preg_match('/^(?=.*[a-z])(?=.*[A-Z])(?=.*\d)(?=.*[^A-Za-z0-9\s])\S{8,64}$/', $clean)) {
                throw new \InvalidArgumentException('Payment vault password must be 8–64 chars with uppercase, lowercase, digit, and special character.');
            }
            return (string)password_hash($clean, PASSWORD_DEFAULT);
        }
        if (Connection::tableExists($conn, 'system_settings')) {
            $row = Connection::fetchOne($conn, "SELECT setting_value FROM system_settings WHERE setting_key = 'payment_default_cc_password_hash' LIMIT 1");
            $hash = trim((string)($row['setting_value'] ?? ''));
            if ($hash !== '') {
                return $hash;
            }
        }
        return '';
    }

}
