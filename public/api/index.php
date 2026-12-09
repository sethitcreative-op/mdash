<?php
require_once dirname(__DIR__, 2) . '/backend/bootstrap/app.php';

$path = trim((string)($_GET['route'] ?? ''), '/');
if ($path === '') {
    $uriPath = (string)parse_url($_SERVER['REQUEST_URI'] ?? '', PHP_URL_PATH);
    $path = trim(preg_replace('#^/api/?#', '', $uriPath) ?? '', '/');
    $path = preg_replace('/\.php$/i', '', $path) ?? '';
}

switch ($path) {
    case 'session':
        \Mdash\Controllers\AuthController::handleSession();
        break;
    case 'login':
        \Mdash\Controllers\AuthController::handleLogin();
        break;
    case 'dashboard':
        \Mdash\Controllers\DashboardController::handle();
        break;
    case 'customers':
        \Mdash\Controllers\CustomerController::handle();
        break;
    case 'payments':
        \Mdash\Controllers\PaymentController::handle();
        break;
    case 'trackers':
        \Mdash\Controllers\TrackerController::handle();
        break;
    case 'admin_ops':
        \Mdash\Controllers\AdminOpsController::handle();
        break;
    case 'role_access':
        \Mdash\Controllers\RoleAccessController::handle();
        break;
    case 'erp':
        \Mdash\Controllers\ErpController::handleApi();
        break;
    case 'chat':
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
        break;
    case 'notifications':
        $method = strtoupper((string)($_SERVER['REQUEST_METHOD'] ?? 'GET'));
        $action = strtolower(trim((string)($_GET['action'] ?? $_POST['action'] ?? ($method === 'POST' ? 'mark_read' : 'list'))));
        if ($action === 'mark_read' || $method === 'POST') {
            \Mdash\Controllers\NotificationController::markRead();
        } else {
            \Mdash\Controllers\NotificationController::list();
        }
        break;
    default:
        \Mdash\Controllers\BaseController::jsonSuccess([
            'service' => 'MDash Pure PHP API',
            'routes'  => ['session', 'login', 'dashboard', 'customers', 'payments', 'trackers', 'admin_ops', 'role_access', 'erp', 'chat', 'notifications'],
        ]);
}
