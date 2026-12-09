<?php

namespace Mdash\Controllers;

use Mdash\Access\AuthGuard;
use Mdash\Access\RoleGuard;
use Mdash\Database\Connection;
use Mdash\Services\ChatService;

require_once MDASH_BACKEND_ROOT . '/access/CsrfGuard.php';

/**
 * Pure-PHP Internal Chat Controller
 */
class ChatController extends BaseController
{
    public static function roster(): void
    {
        AuthGuard::requireAuth(true);
        RoleGuard::requireRole(['ADMIN', 'ACCOUNTING', 'EMPLOYEE'], true);

        try {
            $conn = Connection::getConnection();
            $users = ChatService::getUsersWithUnread($conn, (int)($_SESSION['user_id'] ?? 0));
            self::jsonRaw(['success' => true, 'users' => $users]);
        } catch (\Throwable $e) {
            error_log('ChatController::roster error: ' . $e->getMessage());
            self::jsonError('Failed to load chat roster.', 500);
        }
    }

    public static function unreadCount(): void
    {
        AuthGuard::requireAuth(true);
        RoleGuard::requireRole(['ADMIN', 'ACCOUNTING', 'EMPLOYEE'], true);

        try {
            $conn = Connection::getConnection();
            $count = ChatService::getUnreadCount($conn, (int)($_SESSION['user_id'] ?? 0));
            self::jsonRaw(['success' => true, 'unread_count' => $count]);
        } catch (\Throwable $e) {
            error_log('ChatController::unreadCount error: ' . $e->getMessage());
            self::jsonError('Failed to check unread messages.', 500);
        }
    }

    public static function fetchConversation(): void
    {
        AuthGuard::requireAuth(true);
        RoleGuard::requireRole(['ADMIN', 'ACCOUNTING', 'EMPLOYEE'], true);

        try {
            $conn = Connection::getConnection();
            $otherId = (int)($_GET['user_id'] ?? 0);
            $messages = ChatService::fetchConversation($conn, (int)($_SESSION['user_id'] ?? 0), $otherId);
            self::jsonRaw(['success' => true, 'messages' => $messages, 'count' => count($messages)]);
        } catch (\InvalidArgumentException $e) {
            self::jsonError($e->getMessage(), 400);
        } catch (\Throwable $e) {
            error_log('ChatController::fetchConversation error: ' . $e->getMessage());
            self::jsonError('Failed to load conversation.', 500);
        }
    }

    public static function markAsRead(): void
    {
        AuthGuard::requireAuth(true);
        RoleGuard::requireRole(['ADMIN', 'ACCOUNTING', 'EMPLOYEE'], true);
        self::requirePost();
        verify_csrf_token();

        try {
            $conn = Connection::getConnection();
            $input = self::readJsonOrPost();
            $senderId = (int)($input['sender_id'] ?? 0);
            $affected = ChatService::markAsRead($conn, (int)($_SESSION['user_id'] ?? 0), $senderId);
            self::jsonRaw(['success' => true, 'rows_affected' => $affected]);
        } catch (\InvalidArgumentException $e) {
            self::jsonError($e->getMessage(), 400);
        } catch (\Throwable $e) {
            error_log('ChatController::markAsRead error: ' . $e->getMessage());
            self::jsonError('Failed to mark messages read.', 500);
        }
    }

    public static function sendMessage(): void
    {
        AuthGuard::requireAuth(true);
        RoleGuard::requireRole(['ADMIN', 'ACCOUNTING', 'EMPLOYEE'], true);
        self::requirePost();
        verify_csrf_token();

        try {
            $conn = Connection::getConnection();
            $input = self::readJsonOrPost();
            $recipientId = (int)($input['recipient'] ?? 0);
            $message = (string)($input['message'] ?? '');
            $file = $_FILES['attachment'] ?? null;
            ChatService::sendMessage($conn, (int)($_SESSION['user_id'] ?? 0), $recipientId, $message, $file);
            self::jsonRaw(['success' => true, 'message' => 'Message sent successfully.']);
        } catch (\InvalidArgumentException $e) {
            self::jsonError($e->getMessage(), 400);
        } catch (\Throwable $e) {
            error_log('ChatController::sendMessage error: ' . $e->getMessage());
            self::jsonError('Failed to send message.', 500);
        }
    }
}
