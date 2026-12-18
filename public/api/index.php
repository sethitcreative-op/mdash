<?php
require_once (is_file(dirname(__DIR__) . '/backend/bootstrap/app.php') ? dirname(__DIR__) . '/backend/bootstrap/app.php' : dirname(__DIR__, 2) . '/backend/bootstrap/app.php');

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
    case 'change_password':
        \Mdash\Controllers\AuthController::handleChangeOwnPassword();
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
    case 'erp_command_search':
        \Mdash\Controllers\ErpController::handleCommandSearch();
        break;
    case 'erp_pdf':
        \Mdash\Controllers\ErpController::handlePdf();
        break;
    case 'credit_memos':
        \Mdash\Controllers\CreditMemoController::handle();
        break;
    case 'aging':
        \Mdash\Controllers\AgingController::handle();
        break;
    case 'files':
        \Mdash\Controllers\FileStreamController::handle();
        break;
    case 'logs':
        \Mdash\Controllers\LogsController::handle();
        break;
    case 'company_settings':
        \Mdash\Controllers\CompanySettingsController::handle();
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
            'routes'  => ['session', 'login', 'change_password', 'dashboard', 'customers', 'payments', 'trackers', 'admin_ops', 'role_access', 'erp', 'erp_command_search', 'erp_pdf', 'credit_memos', 'aging', 'files', 'logs', 'company_settings', 'notifications'],
        ]);
}
