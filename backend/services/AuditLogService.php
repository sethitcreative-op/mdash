<?php

namespace Mdash\Services;

use mysqli;

require_once MDASH_BACKEND_ROOT . '/access/SessionBootstrap.php';

/**
 * Pure-PHP Shared Audit Logging & Notifications Service
 */
class AuditLogService
{
    public static function writeActivity(mysqli $conn, string $description, ?string $logType = null, ?string $username = null): void
    {
        $safeDesc = mb_substr($description, 0, 1000);
        $user = $username ?? (string)($_SESSION['username'] ?? '');

        if ($logType !== null && $logType !== '') {
            $stmt = @$conn->prepare('INSERT INTO log_entries (date, description, log_type, username) VALUES (NOW(), ?, ?, ?)');
            if ($stmt) {
                $stmt->bind_param('sss', $safeDesc, $logType, $user);
                $stmt->execute();
                $stmt->close();
                return;
            }
        }

        $stmt = @$conn->prepare('INSERT INTO log_entries (date, description, username) VALUES (NOW(), ?, ?)');
        if ($stmt) {
            $stmt->bind_param('ss', $safeDesc, $user);
            $stmt->execute();
            $stmt->close();
            return;
        }

        $stmt2 = @$conn->prepare('INSERT INTO log_entries (date, description) VALUES (NOW(), ?)');
        if ($stmt2) {
            $stmt2->bind_param('s', $safeDesc);
            $stmt2->execute();
            $stmt2->close();
        }
    }

    public static function notifyRoles(
        mysqli $conn,
        array $roles,
        string $type,
        string $title,
        string $message,
        string $link = '',
        string $createdBy = '0'
    ): void {
        if (empty($roles)) {
            return;
        }
        $placeholders = implode(',', array_fill(0, count($roles), '?'));
        $types = str_repeat('s', count($roles));
        $stmtUsers = @$conn->prepare("SELECT emp_id FROM user WHERE emp_type IN ({$placeholders})");
        if (!$stmtUsers) {
            return;
        }
        $stmtUsers->bind_param($types, ...$roles);
        $stmtUsers->execute();
        $res = $stmtUsers->get_result();

        $ins = @$conn->prepare(
            'INSERT INTO notifications (user_id, type, title, message, date, is_read, created_by, link)
             VALUES (?, ?, ?, ?, NOW(), 0, ?, ?)'
        );
        if ($ins && $res) {
            while ($row = $res->fetch_assoc()) {
                $uid = (int)$row['emp_id'];
                $ins->bind_param('isssss', $uid, $type, $title, $message, $createdBy, $link);
                $ins->execute();
            }
            $ins->close();
        }
        $stmtUsers->close();
    }

    public static function logSensitiveAccess(
        mysqli $conn,
        string $action,
        string $referenceType,
        ?int $referenceId,
        ?int $customerId,
        string $status,
        string $details = ''
    ): void {
        $userId    = isset($_SESSION['user_id']) ? (int)$_SESSION['user_id'] : null;
        $userEmail = (string)($_SESSION['email'] ?? $_SESSION['username'] ?? 'Unknown User');
        $userRole  = $_SESSION['user_type'] ?? null;
        $ipAddress = mdash_get_client_ip();
        $userAgent = $_SERVER['HTTP_USER_AGENT'] ?? null;

        $stmt = @$conn->prepare(
            'INSERT INTO sensitive_access_logs
                (user_id, user_email, user_role, action, reference_type, reference_id, customer_id, status, details, ip_address, user_agent, created_at)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, NOW())'
        );
        if ($stmt) {
            $stmt->bind_param(
                'issssiissss',
                $userId,
                $userEmail,
                $userRole,
                $action,
                $referenceType,
                $referenceId,
                $customerId,
                $status,
                $details,
                $ipAddress,
                $userAgent
            );
            $stmt->execute();
            $stmt->close();
        }
    }
}
