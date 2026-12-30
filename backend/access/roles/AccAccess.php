<?php

namespace Mdash\Access\Roles;

use Mdash\Access\AuthGuard;
use Mdash\Access\RoleGuard;
use Mdash\Database\Connection;
use Mdash\Services\CardValidatorService;
use mysqli;

require_once MDASH_BACKEND_ROOT . '/access/TextNormalizer.php';

/**
 * ACC Access Backend (extracted from api/access/acc/*)
 * Handles Accounting-intake operations: customer_payment entry, ticket status queue
 * (Pending/Done/Denied), and Admin member management.
 */
class AccAccess
{
    public static function guard(): void
    {
        AuthGuard::requireAuth(true);
        RoleGuard::requireRole(['ACCOUNTING', 'ADMIN'], true);
    }

    public static function getSummary(mysqli $conn): array
    {
        self::guard();
        $ticketCounts = ['total' => 0, 'pending' => 0, 'done' => 0, 'denied' => 0];
        if (Connection::tableExists($conn, 'ticket')) {
            $row = Connection::fetchOne(
                $conn,
                "SELECT
                    COUNT(*) AS total,
                    SUM(CASE WHEN ticket_status = 'Pending' THEN 1 ELSE 0 END) AS pending,
                    SUM(CASE WHEN ticket_status = 'Done' THEN 1 ELSE 0 END) AS done,
                    SUM(CASE WHEN ticket_status = 'Denied' THEN 1 ELSE 0 END) AS denied
                 FROM ticket"
            );
            if ($row) {
                $ticketCounts = [
                    'total'   => (int)$row['total'],
                    'pending' => (int)$row['pending'],
                    'done'    => (int)$row['done'],
                    'denied'  => (int)$row['denied'],
                ];
            }
        }
        $custCount = 0;
        if (Connection::tableExists($conn, 'customer_payment')) {
            $r = Connection::fetchOne($conn, 'SELECT COUNT(*) AS total FROM customer_payment');
            $custCount = (int)($r['total'] ?? 0);
        }

        return [
            'role'             => 'ACC',
            'tickets'          => $ticketCounts,
            'customer_payment' => $custCount,
        ];
    }

    public static function listTickets(mysqli $conn): array
    {
        self::guard();
        if (!Connection::tableExists($conn, 'ticket')) {
            return [];
        }
        return Connection::fetchAll($conn, 'SELECT ticket_id, ticket_note, ticket_status, ticket_stamp FROM ticket ORDER BY ticket_id DESC');
    }

    public static function updateTicketStatus(mysqli $conn, int $ticketId, string $status): bool
    {
        self::guard();
        if ($ticketId <= 0) {
            throw new \InvalidArgumentException('Invalid ticket ID.');
        }
        if (!in_array($status, ['Pending', 'Done', 'Denied'], true)) {
            throw new \InvalidArgumentException('Invalid ticket status.');
        }
        if (!Connection::tableExists($conn, 'ticket')) {
            throw new \RuntimeException('Ticket module is not initialized in the database.');
        }
        $affected = Connection::execute($conn, 'UPDATE ticket SET ticket_status = ? WHERE ticket_id = ?', 'si', [$status, $ticketId]);
        return $affected >= 0;
    }

    public static function insertCustomerPayment(mysqli $conn, array $input): bool
    {
        self::guard();
        $customerName = normalize_upper($input['customer_name'] ?? '');
        $customerMop = normalize_upper($input['customer_mop'] ?? '');
        if ($customerName === '' || $customerMop === '') {
            throw new \InvalidArgumentException('Pharmacy Name and Method of Payment are required.');
        }

        $digitsCc = preg_replace('/\D+/', '', trim((string)($input['customer_cc'] ?? '')));
        $customerExp = trim((string)($input['customer_exp'] ?? ''));
        if ($digitsCc !== '' && (strpos($customerMop, 'CARD') !== false || $customerMop === 'CC')) {
            CardValidatorService::validateCard($conn, $digitsCc, $customerExp, [
                'require_valid' => true,
                'allow_expired' => false,
            ]);
        }
        $customerCc = $digitsCc !== '' ? ('****-' . substr($digitsCc, -4)) : '';

        Connection::execute(
            $conn,
            'INSERT INTO customer_payment (customer_name, customer_mop, customer_cc, customer_exp, customer_phone, customer_email, customer_fax, customer_street, customer_city, customer_state, customer_zip)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)',
            'sssssssssss',
            [
                $customerName,
                $customerMop,
                $customerCc,
                trim((string)($input['customer_exp'] ?? '')),
                trim((string)($input['customer_phone'] ?? '')),
                normalize_email($input['customer_email'] ?? ''),
                trim((string)($input['customer_fax'] ?? '')),
                normalize_upper($input['customer_street'] ?? ''),
                normalize_upper($input['customer_city'] ?? ''),
                normalize_upper($input['customer_state'] ?? ''),
                trim((string)($input['customer_zip'] ?? '')),
            ]
        );
        return true;
    }

    public static function listCustomerPayments(mysqli $conn): array
    {
        self::guard();
        if (!Connection::tableExists($conn, 'customer_payment')) {
            return [];
        }
        return Connection::fetchAll($conn, 'SELECT * FROM customer_payment ORDER BY 1 DESC LIMIT 500');
    }

    public static function listMembers(mysqli $conn): array
    {
        AuthGuard::requireAuth(true);
        RoleGuard::requireRole(['ADMIN'], true);
        return Connection::fetchAll($conn, 'SELECT emp_id, emp_name, emp_user, email, emp_type FROM user ORDER BY emp_id ASC');
    }

    public static function deleteMember(mysqli $conn, int $empId): bool
    {
        AuthGuard::requireAuth(true);
        RoleGuard::requireRole(['ADMIN'], true);
        $currentUserId = (int)($_SESSION['user_id'] ?? 0);
        if ($empId <= 0) {
            throw new \InvalidArgumentException('Invalid member ID.');
        }
        if ($empId === $currentUserId) {
            throw new \InvalidArgumentException('You cannot delete your own account.');
        }

        $target = null;
        \Mdash\Services\RecycleBinService::ensureSchema($conn);
        $conn->begin_transaction();
        try {
            $target = Connection::fetchOne(
                $conn,
                'SELECT * FROM user WHERE emp_id = ? LIMIT 1 FOR UPDATE',
                'i',
                [$empId]
            );
            if (!$target) {
                throw new \RuntimeException('Member account not found.', 404);
            }
            if (strtoupper(trim((string)($target['emp_type'] ?? ''))) === 'ADMIN' && (int)($target['is_blocked'] ?? 0) === 0) {
                $otherAdmin = Connection::fetchOne(
                    $conn,
                    "SELECT COUNT(*) AS cnt FROM user WHERE emp_type = 'ADMIN' AND (is_blocked = 0 OR is_blocked IS NULL) AND emp_id <> ? FOR UPDATE",
                    'i',
                    [$empId]
                );
                if ((int)($otherAdmin['cnt'] ?? 0) <= 0) {
                    throw new \RuntimeException('Cannot delete the last active ADMIN account.', 409);
                }
            }

            $affected = Connection::execute($conn, 'DELETE FROM user WHERE emp_id = ?', 'i', [$empId]);
            if ($affected <= 0) {
                throw new \RuntimeException('Member account not found.', 404);
            }
            \Mdash\Services\RecycleBinService::recordDeletion(
                $conn,
                'user',
                $empId,
                trim((string)($target['emp_name'] ?? '')) . ' (@' . trim((string)($target['emp_user'] ?? '')) . ')',
                [
                    'Employee ID' => $empId,
                    'Name'        => $target['emp_name'] ?? '',
                    'Username'    => $target['emp_user'] ?? '',
                    'Email'       => $target['email'] ?? '',
                    'Role'        => $target['emp_type'] ?? '',
                ],
                $target
            );
            $conn->commit();
        } catch (\Throwable $e) {
            $conn->rollback();
            throw $e;
        }

        $actor = (string)($_SESSION['full_name'] ?? $_SESSION['username'] ?? 'Admin');
        \Mdash\Services\AuditLogService::writeActivity(
            $conn,
            "{$actor} deleted user account #{$empId} ({$target['emp_user']}, role: {$target['emp_type']}).",
            'User Management'
        );
        return true;
    }
}
