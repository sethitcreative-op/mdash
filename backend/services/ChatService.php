<?php

namespace Mdash\Services;

use Mdash\Database\Connection;
use mysqli;

require_once MDASH_BACKEND_ROOT . '/access/UploadGuard.php';

/**
 * Pure-PHP Internal Team Chat Service
 */
class ChatService
{
    private static function schemaMode(mysqli $conn): string
    {
        return Connection::columnExists($conn, 'chat', 'sender_id') ? 'modern' : 'legacy';
    }

    public static function getUsersWithUnread(mysqli $conn, int $currentUserId): array
    {
        $mode = self::schemaMode($conn);
        if ($mode === 'modern') {
            $rows = Connection::fetchAll(
                $conn,
                "SELECT u.emp_id, u.emp_name, u.photo,
                        COALESCE((SELECT COUNT(*) FROM chat c WHERE c.sender_id = u.emp_id AND c.recipient_id = ? AND (c.is_read = 0 OR c.is_read IS NULL)), 0) AS unread_count
                 FROM user u
                 WHERE u.emp_id != ?
                 ORDER BY unread_count DESC, u.emp_name ASC",
                'ii',
                [$currentUserId, $currentUserId]
            );
        } else {
            $rows = Connection::fetchAll(
                $conn,
                "SELECT u.emp_id, u.emp_name, u.photo,
                        COALESCE((SELECT COUNT(*) FROM chat c WHERE c.emp_id = u.emp_id AND c.recipient = ? AND c.status = 'unread'), 0) AS unread_count
                 FROM user u
                 WHERE u.emp_id != ?
                 ORDER BY unread_count DESC, u.emp_name ASC",
                'ii',
                [$currentUserId, $currentUserId]
            );
        }

        foreach ($rows as &$row) {
            $photoVal = (string)($row['photo'] ?? '');
            if ($photoVal !== '' && strpos($photoVal, '/img/userspic/') === 0) {
                $row['photo_url'] = $photoVal;
            } elseif ($photoVal !== '') {
                $row['photo_url'] = '/img/userspic/' . rawurlencode(basename($photoVal));
            } else {
                $row['photo_url'] = '/img/userspic/default.png';
            }
        }
        unset($row);

        return $rows;
    }

    public static function getUnreadCount(mysqli $conn, int $userId): int
    {
        if (self::schemaMode($conn) === 'modern') {
            $row = Connection::fetchOne(
                $conn,
                'SELECT COUNT(*) AS unread_count FROM chat WHERE recipient_id = ? AND (is_read = 0 OR is_read IS NULL)',
                'i',
                [$userId]
            );
        } else {
            $row = Connection::fetchOne(
                $conn,
                "SELECT COUNT(*) AS unread_count FROM chat WHERE recipient = ? AND status = 'unread'",
                'i',
                [$userId]
            );
        }
        return (int)($row['unread_count'] ?? 0);
    }

    public static function fetchConversation(mysqli $conn, int $currentUserId, int $otherUserId): array
    {
        if ($otherUserId <= 0) {
            throw new \InvalidArgumentException('User ID required.');
        }

        if (self::schemaMode($conn) === 'modern') {
            return Connection::fetchAll(
                $conn,
                "SELECT c.chat_id, c.sender_id, c.recipient_id, c.message, c.file, c.date, c.is_read,
                        CASE
                            WHEN e.photo IS NULL OR e.photo = '' THEN '/img/userspic/default.png'
                            WHEN e.photo LIKE '/img/userspic/%' THEN e.photo
                            ELSE CONCAT('/img/userspic/', e.photo)
                        END AS sender_photo,
                        e.emp_name AS sender_name,
                        CASE WHEN c.sender_id = ? THEN 1 ELSE 0 END AS is_mine
                 FROM chat c
                 LEFT JOIN user e ON c.sender_id = e.emp_id
                 WHERE (c.sender_id = ? AND c.recipient_id = ?)
                    OR (c.sender_id = ? AND c.recipient_id = ?)
                 ORDER BY c.date ASC",
                'iiiii',
                [$currentUserId, $currentUserId, $otherUserId, $otherUserId, $currentUserId]
            );
        }

        return Connection::fetchAll(
            $conn,
            "SELECT c.chat_id, c.emp_id AS sender_id, c.recipient AS recipient_id, c.message, c.file, c.date, c.status,
                    e.photo AS sender_photo, e.emp_name AS sender_name,
                    CASE WHEN c.emp_id = ? THEN 1 ELSE 0 END AS is_mine
             FROM chat c
             LEFT JOIN user e ON c.emp_id = e.emp_id
             WHERE (c.emp_id = ? AND c.recipient = ?) OR (c.emp_id = ? AND c.recipient = ?)
             ORDER BY c.date ASC",
            'iiiii',
            [$currentUserId, $currentUserId, $otherUserId, $otherUserId, $currentUserId]
        );
    }

    public static function markAsRead(mysqli $conn, int $currentUserId, int $senderId): int
    {
        if ($senderId <= 0) {
            throw new \InvalidArgumentException('Sender ID required.');
        }

        if (self::schemaMode($conn) === 'modern') {
            return Connection::execute(
                $conn,
                'UPDATE chat SET is_read = 1 WHERE sender_id = ? AND recipient_id = ? AND (is_read = 0 OR is_read IS NULL)',
                'ii',
                [$senderId, $currentUserId]
            );
        }

        return Connection::execute(
            $conn,
            "UPDATE chat SET status = 'read' WHERE emp_id = ? AND recipient = ? AND status = 'unread'",
            'ii',
            [$senderId, $currentUserId]
        );
    }

    public static function sendMessage(mysqli $conn, int $senderId, int $recipientId, string $message, ?array $attachment = null): bool
    {
        if ($recipientId <= 0) {
            throw new \InvalidArgumentException('Recipient not specified.');
        }

        $cleanMsg = trim($message);
        $fileName = null;

        if ($attachment && isset($attachment['error']) && $attachment['error'] !== UPLOAD_ERR_NO_FILE) {
            if ($attachment['error'] !== UPLOAD_ERR_OK) {
                throw new \InvalidArgumentException('Attachment upload failed.');
            }
            $ext = strtolower(pathinfo((string)$attachment['name'], PATHINFO_EXTENSION));
            $allowedExt = ['jpg', 'jpeg', 'png', 'pdf', 'docx', 'xlsx', 'doc', 'xls', 'gif', 'webp'];
            if (!in_array($ext, $allowedExt, true)) {
                throw new \InvalidArgumentException('Invalid file type.');
            }
            if ((int)($attachment['size'] ?? 0) > 5 * 1024 * 1024) {
                throw new \InvalidArgumentException('File size exceeds the 5MB limit.');
            }
            $dir = mdash_storage_path('chat_attachments');
            $fileName = 'chat_' . bin2hex(random_bytes(8)) . '.' . $ext;
            if (!move_uploaded_file($attachment['tmp_name'], $dir . DIRECTORY_SEPARATOR . $fileName)) {
                throw new \RuntimeException('Failed to save attachment.');
            }
        }

        if ($cleanMsg === '' && $fileName === null) {
            throw new \InvalidArgumentException('Message cannot be empty.');
        }

        if (self::schemaMode($conn) === 'modern') {
            // Try stored procedure if present, fallback to direct INSERT (avoids Hostinger DEFINER lock-in)
            try {
                $stmt = @$conn->prepare('CALL sp_insert_message(?, ?, ?, ?)');
                if ($stmt) {
                    $stmt->bind_param('iiss', $senderId, $recipientId, $cleanMsg, $fileName);
                    $ok = $stmt->execute();
                    $stmt->close();
                    if ($ok) {
                        while ($conn->more_results()) {
                            $conn->next_result();
                        }
                        return true;
                    }
                }
            } catch (\Throwable $e) {
                // Fall back to direct INSERT below.
            }
            Connection::execute(
                $conn,
                'INSERT INTO chat (sender_id, recipient_id, message, file, date, is_read) VALUES (?, ?, ?, ?, NOW(), 0)',
                'iiss',
                [$senderId, $recipientId, $cleanMsg, $fileName]
            );
            return true;
        }

        Connection::execute(
            $conn,
            "INSERT INTO chat (emp_id, recipient, message, file, date, status) VALUES (?, ?, ?, ?, NOW(), 'unread')",
            'iiss',
            [$senderId, $recipientId, $cleanMsg, $fileName]
        );
        return true;
    }
}
