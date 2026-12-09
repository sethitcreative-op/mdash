<?php

namespace Mdash\Services;

use DateTime;
use DateTimeZone;
use Mdash\Database\Connection;
use mysqli;

/**
 * Pure-PHP Notifications Service
 */
class NotificationService
{
    public static function getNotifications(mysqli $conn, int $userId, int $limit = 10, bool $badgeOnly = false): array
    {
        $limit = max(1, min(100, $limit));
        $countRow = Connection::fetchOne(
            $conn,
            'SELECT COUNT(*) AS unread_count FROM notifications WHERE user_id = ? AND is_read = 0',
            'i',
            [$userId]
        );
        $unreadCount = (int)($countRow['unread_count'] ?? 0);

        if ($badgeOnly) {
            return [
                'success'      => true,
                'unread_count' => $unreadCount,
            ];
        }

        $rows = Connection::fetchAll(
            $conn,
            'SELECT notif_id, type, title, message, link, is_read, date, created_by
             FROM notifications
             WHERE user_id = ?
             ORDER BY date DESC
             LIMIT ?',
            'ii',
            [$userId, $limit]
        );

        foreach ($rows as &$row) {
            try {
                $date = new DateTime((string)$row['date'], new DateTimeZone('UTC'));
                $date->setTimezone(new DateTimeZone('America/New_York'));
                $row['formatted_us_time'] = $date->format('M j, Y h:i A');
            } catch (\Throwable $e) {
                $row['formatted_us_time'] = (string)$row['date'];
            }
        }
        unset($row);

        return [
            'success'       => true,
            'unread_count'  => $unreadCount,
            'notifications' => $rows,
        ];
    }

    public static function markRead(mysqli $conn, int $userId, int $notifId = 0): int
    {
        if ($notifId <= 0) {
            return Connection::execute(
                $conn,
                'UPDATE notifications SET is_read = 1 WHERE user_id = ? AND is_read = 0',
                'i',
                [$userId]
            );
        }
        return Connection::execute(
            $conn,
            'UPDATE notifications SET is_read = 1 WHERE notif_id = ? AND user_id = ?',
            'ii',
            [$notifId, $userId]
        );
    }
}
