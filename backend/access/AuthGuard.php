<?php

namespace Mdash\Access;

use DateTime;
use DateTimeZone;

require_once __DIR__ . '/SessionBootstrap.php';
require_once __DIR__ . '/CsrfGuard.php';

/**
 * Pure-PHP Authentication & Session Expiration Guard
 */
class AuthGuard
{
    public const DEFAULT_INACTIVITY_TIMEOUT_SECONDS = 1800; // 30 minutes

    /** @var array<string, int> Role-specific inactivity timeouts in seconds */
    public const ROLE_INACTIVITY_TIMEOUTS = [
        'ACCOUNTING' => 7200, // 2 hours
    ];

    /**
     * Resolve the inactivity timeout (in seconds) for the given role or active session role.
     */
    public static function inactivityTimeoutForRole(?string $role = null): int
    {
        $resolvedRole = strtoupper(trim((string)($role ?? ($_SESSION['user_type'] ?? ''))));
        return self::ROLE_INACTIVITY_TIMEOUTS[$resolvedRole] ?? self::DEFAULT_INACTIVITY_TIMEOUT_SECONDS;
    }

    public static function checkSessionStatus(): array
    {
        mdash_start_session();

        if (!headers_sent()) {
            header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
            header('Pragma: no-cache');
            header('Expires: 0');
        }

        $sessionExpired = false;
        if (!empty($_SESSION['logged_in']) && $_SESSION['logged_in'] === true) {
            if (empty($_SESSION['session_expires_at'])) {
                $sessionExpired = true;
            } else {
                $nowTimestamp = (new DateTime('now', new DateTimeZone('Asia/Manila')))->getTimestamp();
                if ($nowTimestamp >= (int)$_SESSION['session_expires_at']) {
                    $sessionExpired = true;
                }
            }

            if (!$sessionExpired && isset($_SESSION['shift_expiry']) && time() >= (int)$_SESSION['shift_expiry']) {
                $sessionExpired = true;
            }

            $inactivityTimeout = self::inactivityTimeoutForRole();
            if (!$sessionExpired && isset($_SESSION['last_activity']) && (time() - (int)$_SESSION['last_activity'] > $inactivityTimeout)) {
                $sessionExpired = true;
            }

            if (!$sessionExpired) {
                $sessionExpired = !self::revalidateSessionUserFromDb();
            }

            $isPolling = false;
            $uri = (string)($_SERVER['REQUEST_URI'] ?? '');
            if (
                stripos($uri, 'server_dashboard') !== false ||
                stripos($uri, 'notification') !== false
            ) {
                $isPolling = true;
            }

            if (!$sessionExpired && !$isPolling) {
                $_SESSION['last_activity'] = time();
            }
        }

        if ($sessionExpired) {
            mdash_destroy_session();
            mdash_start_session();
            return ['authenticated' => false, 'expired' => true];
        }

        $authenticated = !empty($_SESSION['logged_in']) && $_SESSION['logged_in'] === true;
        if ($authenticated) {
            csrf_token();
        }

        return ['authenticated' => $authenticated, 'expired' => false];
    }

    public static function requireAuth(bool $forceJson = false): void
    {
        $status = self::checkSessionStatus();

        if ($status['expired'] || !$status['authenticated']) {
            $accept = (string)($_SERVER['HTTP_ACCEPT'] ?? '');
            $requestUri = (string)($_SERVER['REQUEST_URI'] ?? '');
            $isAjax = strtolower((string)($_SERVER['HTTP_X_REQUESTED_WITH'] ?? '')) === 'xmlhttprequest';
            $expectsJson = $forceJson || $isAjax
                || stripos($accept, 'application/json') !== false
                || stripos($requestUri, '/api/') !== false
                || stripos($requestUri, '/table_settings/') !== false
                || stripos($requestUri, '/access/') !== false
                || stripos($requestUri, 'get_dashboard_data') !== false
                || stripos($requestUri, 'update_goal') !== false;

            if ($expectsJson) {
                while (ob_get_level() > 0) {
                    @ob_end_clean();
                }
                http_response_code(401);
                if (!headers_sent()) {
                    header('Content-Type: application/json; charset=UTF-8');
                }
                echo json_encode([
                    'success' => false,
                    'status'  => 'error',
                    'message' => $status['expired']
                        ? 'Session expired. Please log in again.'
                        : 'Unauthorized. Please log in again.',
                ], JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
                exit;
            }

            header('Location: /login');
            exit;
        }
    }

    public static function currentUser(): ?array
    {
        if (empty($_SESSION['logged_in']) || $_SESSION['logged_in'] !== true) {
            return null;
        }

        $role = strtoupper(trim((string)($_SESSION['user_type'] ?? 'EMPLOYEE')));
        $photo = !empty($_SESSION['photo']) ? basename((string)$_SESSION['photo']) : 'default.png';

        return [
            'id'            => (int)($_SESSION['user_id'] ?? 0),
            'username'      => (string)($_SESSION['username'] ?? ''),
            'full_name'     => (string)($_SESSION['full_name'] ?? $_SESSION['username'] ?? ''),
            'email'         => (string)($_SESSION['email'] ?? ''),
            'role'          => $role,
            'photo'         => $photo,
            'photo_url'     => '/img/userspic/' . rawurlencode($photo),
            'portal_prefix' => RoleGuard::portalPrefixForRole($role),
        ];
    }

    /**
     * Re-validates the signed-in user against the DB on every request so blocked,
     * deleted, password-reset, or role-changed accounts lose access immediately.
     */
    private static function revalidateSessionUserFromDb(): bool
    {
        $userId = (int)($_SESSION['user_id'] ?? 0);
        if ($userId <= 0 || !class_exists(\Mdash\Database\Connection::class)) {
            return false;
        }
        try {
            $conn = \Mdash\Database\Connection::getConnection();
            $hasSessionVer = \Mdash\Database\Connection::columnExists($conn, 'user', 'session_version');
            $cols = $hasSessionVer
                ? 'emp_type, is_blocked, session_version, emp_name, emp_user, email, photo'
                : 'emp_type, is_blocked, emp_name, emp_user, email, photo';
            $row = \Mdash\Database\Connection::fetchOne(
                $conn,
                "SELECT {$cols} FROM user WHERE emp_id = ? LIMIT 1",
                'i',
                [$userId]
            );
            if (!$row) {
                return false;
            }
            if (isset($row['is_blocked']) && (int)$row['is_blocked'] === 1) {
                return false;
            }

            $dbRole = strtoupper(trim((string)($row['emp_type'] ?? '')));
            $sessRole = strtoupper(trim((string)($_SESSION['user_type'] ?? '')));
            if ($dbRole === '' || $dbRole !== $sessRole) {
                return false;
            }

            if ($hasSessionVer) {
                $dbVer = (int)($row['session_version'] ?? 1);
                $sessVer = (int)($_SESSION['session_version'] ?? 1);
                if ($dbVer !== $sessVer) {
                    return false;
                }
            }

            $_SESSION['full_name'] = (string)($row['emp_name'] ?? $_SESSION['full_name'] ?? '');
            $_SESSION['username']  = (string)($row['emp_user'] ?? $_SESSION['username'] ?? '');
            $_SESSION['email']     = (string)($row['email'] ?? $_SESSION['email'] ?? '');
            $_SESSION['photo']     = (string)($row['photo'] ?? $_SESSION['photo'] ?? '');
            return true;
        } catch (\Throwable $e) {
            error_log('AuthGuard::revalidateSessionUserFromDb error: ' . $e->getMessage());
            return false;
        }
    }
}
