<?php

namespace Mdash\Services;

use Mdash\Database\Connection;
use mysqli;

require_once MDASH_BACKEND_ROOT . '/access/SecurityCrypto.php';
require_once MDASH_BACKEND_ROOT . '/access/TextNormalizer.php';
require_once MDASH_BACKEND_ROOT . '/access/SessionBootstrap.php';

/**
 * Pure-PHP Payment Vault Service
 */
class PaymentService
{
    public static function listPayments(mysqli $conn, string $q = '', string $status = 'All', string $mop = 'All', int $page = 1, int $limit = 25): array
    {
        $page = max(1, $page);
        $limit = max(1, min(200, $limit));
        $offset = ($page - 1) * $limit;

        $role = strtoupper(trim((string)($_SESSION['user_type'] ?? '')));
        $canReveal = in_array($role, ['ADMIN', 'ACCOUNTING'], true);

        $where = ['(c.is_deleted = 0 OR c.is_deleted IS NULL)'];
        $types = '';
        $params = [];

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

        $rows = Connection::fetchAll(
            $conn,
            "SELECT
                p.pay_id, p.customer_id,
                COALESCE(c.customer_name, 'Unknown') AS customer_name,
                COALESCE(c.customer_no, '') AS customer_no,
                p.customer_mop, p.payment_terms, p.customer_cc_last4,
                p.card_name, p.expiration, p.bank_name, p.routing_number,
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
        if ($storedHash === '' || !password_verify($password, $storedHash)) {
            $attempts = mdash_rate_limit_hit($conn, 'vault_reveal', (string)$userId, 0, 900);
            if ($attempts >= 5) {
                mdash_rate_limit_set_lock($conn, 'vault_reveal', (string)$userId, 900);
            }
            AuditLogService::logSensitiveAccess($conn, 'REVEAL_FAILED', 'payment', $payId, (int)$row['customer_id'], 'FAILED', 'Incorrect vault password');
            return ['success' => false, 'code' => 200, 'message' => 'Incorrect verification password.'];
        }

        mdash_rate_limit_reset($conn, 'vault_reveal', (string)$userId);

        $mop = strtoupper((string)($row['customer_mop'] ?? ''));
        $cardOrAcc = '';
        $cvv = '';
        if ($mop === 'CREDIT CARD') {
            $cardOrAcc = decrypt_sensitive_value($row['customer_cc_enc'] ?? $row['customer_cc'] ?? '') ?? '';
            $cvv = decrypt_sensitive_value($row['security_code_enc'] ?? $row['security_code'] ?? '') ?? '';
        } else {
            $cardOrAcc = decrypt_sensitive_value($row['account_number_enc'] ?? $row['account_number'] ?? '') ?? '';
        }

        AuditLogService::logSensitiveAccess($conn, 'REVEAL_SUCCESS', 'payment', $payId, (int)$row['customer_id'], 'SUCCESS', "Revealed {$mop} details");
        $actor = (string)($_SESSION['full_name'] ?? $_SESSION['username'] ?? 'User');
        AuditLogService::writeActivity($conn, "{$actor} revealed payment vault record #{$payId} ({$mop}).", 'Security');

        return [
            'success'        => true,
            'status'         => 'success',
            'card_number'    => $cardOrAcc,
            'account_number' => $cardOrAcc,
            'security_code'  => $cvv,
            'cvv'            => $cvv,
        ];
    }
}
