<?php
require_once (is_file(dirname(__DIR__) . '/backend/bootstrap/app.php') ? dirname(__DIR__) . '/backend/bootstrap/app.php' : dirname(__DIR__, 2) . '/backend/bootstrap/app.php');
ini_set('display_errors', 0);
error_reporting(0);

require_once MDASH_BACKEND_ROOT . '/access/auth_check.php';
require_once MDASH_BACKEND_ROOT . '/access/RoleGuard.php';

require_role(\Mdash\Access\RoleGuard::ALL_ROLES);
include(MDASH_BACKEND_ROOT . '/database/connect.php');

$type = $_GET['type'] ?? 'filtered';
$search = trim((string)($_GET['q'] ?? ($type === 'filtered' ? ($_GET['search'] ?? '') : '')));
$startDate = trim((string)($_GET['start_date'] ?? ''));
$endDate = trim((string)($_GET['end_date'] ?? ''));

\Mdash\Controllers\TrackerController::exportTabCsv($conn, 'sales_orders', 'all', $search, $startDate, $endDate);
exit;
