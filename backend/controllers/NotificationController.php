<?php

namespace Mdash\Controllers;

use Mdash\Access\AuthGuard;
use Mdash\Access\RoleGuard;
use Mdash\Database\Connection;
use Mdash\Services\NotificationService;

require_once MDASH_BACKEND_ROOT . '/access/CsrfGuard.php';

/**
 * Pure-PHP Notifications Controller
 */
class NotificationController extends BaseController
{
    public static function list(): void
    {
        AuthGuard::requireAuth(true);
        RoleGuard::requireRole(RoleGuard::ALL_ROLES, true);

        try {
            $conn = Connection::getConnection();
            $userId = (int)($_SESSION['user_id'] ?? 0);
            $limit = (int)($_GET['limit'] ?? 50);
            $offset = (int)($_GET['offset'] ?? 0);
            $badgeOnly = isset($_GET['badge_only']) && $_GET['badge_only'] == '1';
            self::jsonRaw(NotificationService::getNotifications($conn, $userId, $limit, $badgeOnly, $offset));
        } catch (\Throwable $e) {
            error_log('NotificationController::list error: ' . $e->getMessage());
            self::jsonError('Failed to load notifications.', 500);
        }
    }

    public static function markRead(): void
    {
        AuthGuard::requireAuth(true);
        RoleGuard::requireRole(RoleGuard::ALL_ROLES, true);
        self::requirePost();
        verify_csrf_token();

        try {
            $conn = Connection::getConnection();
            $input = self::readJsonOrPost();
            $userId = (int)($_SESSION['user_id'] ?? 0);
            $notifId = (int)($input['notif_id'] ?? 0);
            $affected = NotificationService::markRead($conn, $userId, $notifId);
            self::jsonRaw(['success' => true, 'rows_affected' => $affected]);
        } catch (\Throwable $e) {
            error_log('NotificationController::markRead error: ' . $e->getMessage());
            self::jsonError('Failed to update notification.', 500);
        }
    }
}
