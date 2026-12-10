<?php
require_once (is_file(dirname(__DIR__) . '/backend/bootstrap/app.php') ? dirname(__DIR__) . '/backend/bootstrap/app.php' : dirname(__DIR__, 2) . '/backend/bootstrap/app.php');
ini_set('display_errors', 0);
ini_set('log_errors', 1);
error_reporting(0);

require_once MDASH_BACKEND_ROOT . '/access/auth_check.php';
require_once MDASH_BACKEND_ROOT . '/access/RoleGuard.php';
require_once MDASH_BACKEND_ROOT . '/access/CsrfGuard.php';

require_role(['ADMIN', 'ACCOUNTING', 'EMPLOYEE']);
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verify_csrf_token();
}

require_once MDASH_BACKEND_ROOT . '/services/LogsService.php';

$action = strtolower(trim((string)($_REQUEST['action'] ?? 'fetch')));
$draw = isset($_REQUEST['draw']) ? intval($_REQUEST['draw']) : 0;

$response = [
    'draw' => $draw,
    'recordsTotal' => 0,
    'recordsFiltered' => 0,
    'data' => [],
    'error' => '',
    'source' => 'activity',
    'summary' => [
        'total' => 0,
        'security' => 0,
        'changes' => 0,
        'failed' => 0,
        'counts' => [
            'all' => 0,
            'security' => 0,
            'create' => 0,
            'update' => 0,
            'delete' => 0,
            'failed' => 0,
        ],
    ],
];

// Authentication & Role Check (consistent across ADMIN, ACCOUNTING, EMPLOYEE logs pages)
$sessionUsername = trim((string)($_SESSION['username'] ?? ''));
$userRole = systemLogsNormalizeRole($_SESSION['user_type'] ?? '');

if ($sessionUsername === '' || (isset($_SESSION['logged_in']) && $_SESSION['logged_in'] !== true)) {
    http_response_code(401);
    if ($action === 'export_csv') {
        exit('Unauthorized. Please log in again.');
    }
    header('Content-Type: application/json; charset=UTF-8');
    $response['error'] = 'Unauthorized. Please log in again.';
    echo json_encode($response);
    exit;
}

if (!systemLogsIsRoleAllowed($userRole)) {
    http_response_code(403);
    if ($action === 'export_csv') {
        exit('Access denied.');
    }
    header('Content-Type: application/json; charset=UTF-8');
    $response['error'] = 'Access denied.';
    echo json_encode($response);
    exit;
}

$requestedSource = systemLogsNormalizeSource($_REQUEST['source'] ?? 'activity');
if (!systemLogsCanViewSource($requestedSource, $userRole)) {
    http_response_code(403);
    if ($action === 'export_csv') {
        exit('Access denied for requested log source.');
    }
    header('Content-Type: application/json; charset=UTF-8');
    $response['source'] = $requestedSource;
    $response['error'] = 'You do not have permission to view this audit log source.';
    echo json_encode($response);
    exit;
}

try {
    include(MDASH_BACKEND_ROOT . '/database/connect.php');

    if (!isset($conn) || !($conn instanceof mysqli) || $conn->connect_error) {
        throw new Exception('Database connection failed.');
    }

    $columns = ['date', 'category', 'description'];
    $orderColIndex = isset($_REQUEST['order'][0]['column']) ? intval($_REQUEST['order'][0]['column']) : 0;
    $orderColumn = ($orderColIndex === 0) ? 'date' : ($columns[$orderColIndex] ?? 'date');
    if (!in_array($orderColumn, ['log_id', 'date', 'description'], true)) {
        $orderColumn = 'date';
    }
    $orderDir = (isset($_REQUEST['order'][0]['dir']) && strtoupper((string)$_REQUEST['order'][0]['dir']) === 'ASC')
        ? 'ASC'
        : 'DESC';

    $searchValue = '';
    if (isset($_REQUEST['search']['value'])) {
        $searchValue = (string)$_REQUEST['search']['value'];
    } elseif (isset($_REQUEST['q'])) {
        $searchValue = (string)$_REQUEST['q'];
    }

    $params = [
        'source' => $requestedSource,
        'category' => $_REQUEST['category'] ?? '',
        'start_date' => $_REQUEST['start_date'] ?? '',
        'end_date' => $_REQUEST['end_date'] ?? '',
        'search' => $searchValue,
        'order_column' => $orderColumn,
        'order_dir' => $orderDir,
        'start' => isset($_REQUEST['start']) ? intval($_REQUEST['start']) : 0,
        'length' => isset($_REQUEST['length']) ? intval($_REQUEST['length']) : 25,
        'is_export' => ($action === 'export_csv'),
    ];

    $result = systemLogsFetch($conn, $params, $userRole);

    if ($action === 'export_csv') {
        $csvData = systemLogsBuildCsvExport($requestedSource, $result['rows']);
        $safeSource = preg_replace('/[^a-z0-9_]/i', '_', $requestedSource);
        $dateTag = (new DateTimeImmutable('now', new DateTimeZone(SYSTEM_LOGS_DISPLAY_TZ)))->format('Y-m-d_His');
        $filename = "mdash_logs_{$safeSource}_{$dateTag}.csv";

        header('Content-Type: text/csv; charset=UTF-8');
        header('Content-Disposition: attachment; filename="' . $filename . '"');
        header('X-Content-Type-Options: nosniff');
        header('Cache-Control: private, no-cache, no-store, must-revalidate');
        header('Pragma: no-cache');
        header('Expires: 0');

        $out = fopen('php://output', 'w');
        fwrite($out, "\xEF\xBB\xBF");
        fputcsv($out, $csvData['headers']);
        foreach ($csvData['rows'] as $csvRow) {
            fputcsv($out, $csvRow);
        }
        fclose($out);
        $conn->close();
        exit;
    }

    header('Content-Type: application/json; charset=UTF-8');
    $response['source'] = $requestedSource;
    $response['recordsTotal'] = $result['recordsTotal'];
    $response['recordsFiltered'] = $result['recordsFiltered'];
    $response['data'] = $result['rows'];
    $response['summary'] = $result['summary'];

    $conn->close();
} catch (Exception $e) {
    error_log('get_log_entries error: ' . $e->getMessage());
    if ($action === 'export_csv') {
        http_response_code(500);
        exit('Unable to export logs right now.');
    }
    header('Content-Type: application/json; charset=UTF-8');
    $response['error'] = 'Unable to load system logs. Please try again.';
}

echo json_encode($response);
