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
    default:
        \Mdash\Controllers\BaseController::jsonSuccess([
            'service' => 'MDash Pure PHP API',
            'routes'  => ['session', 'login', 'dashboard', 'customers', 'payments', 'trackers', 'admin_ops', 'role_access', 'erp', 'chat', 'notifications'],
        ]);
}
