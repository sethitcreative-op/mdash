<?php
require_once dirname(__DIR__, 2) . '/backend/bootstrap/app.php';

$action = strtolower(trim((string)($_GET['action'] ?? $_POST['action'] ?? 'roster')));
switch ($action) {
    case 'roster':
        \Mdash\Controllers\ChatController::roster();
        break;
    case 'unread_count':
        \Mdash\Controllers\ChatController::unreadCount();
        break;
    case 'messages':
        \Mdash\Controllers\ChatController::fetchConversation();
        break;
    case 'mark_read':
        \Mdash\Controllers\ChatController::markAsRead();
        break;
    case 'send':
        \Mdash\Controllers\ChatController::sendMessage();
        break;
    default:
        \Mdash\Controllers\BaseController::jsonError('Unsupported chat action.', 400);
}
