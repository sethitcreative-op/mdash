<?php
require_once (is_file(dirname(__DIR__) . '/backend/bootstrap/app.php') ? dirname(__DIR__) . '/backend/bootstrap/app.php' : dirname(__DIR__, 2) . '/backend/bootstrap/app.php');
ini_set('display_errors', 0);
error_reporting(0);

require_once MDASH_BACKEND_ROOT . '/access/auth_check.php';
require_once MDASH_BACKEND_ROOT . '/access/RoleGuard.php';
require_once MDASH_BACKEND_ROOT . '/access/CsrfGuard.php';

require_role(['ADMIN', 'ACCOUNTING', 'EMPLOYEE']);
header('Content-Type: application/json');

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verify_csrf_token();
}

include(MDASH_BACKEND_ROOT . '/database/connect.php');

$requestData = $_POST;

$columns = [
    0 => 'c.customer_no',
    1 => 'c.customer_name',
    2 => 'c.shipping_address',
    3 => 'c.customer_phone',
    4 => 'c.customer_email',
    5 => 'c.customer_contact',
    6 => 'p.cc_password'
];

$totalResult = $conn->query("SELECT COUNT(*) AS total FROM customer c LEFT JOIN payment p ON c.customer_id = p.customer_id WHERE (c.is_deleted = 0 OR c.is_deleted IS NULL)");
$totalData = ($totalResult && ($r = $totalResult->fetch_assoc())) ? (int)$r['total'] : 0;

$whereClauses = ['(c.is_deleted = 0 OR c.is_deleted IS NULL)'];
$params = [];
$types = '';

// Per-column filtering (allowlisted columns, prepared parameters)
foreach ($columns as $i => $col) {
    if ($i === 6) {
        continue; // Never allow searching raw cc_password column
    }
    $key = 'search_' . $i;
    if (!empty($requestData[$key]) && is_string($requestData[$key])) {
        $whereClauses[] = "{$col} LIKE ?";
        $params[] = '%' . trim($requestData[$key]) . '%';
        $types .= 's';
    }
}

$globalSearch = trim((string)($requestData['search']['value'] ?? ''));
if ($globalSearch !== '') {
    $like = '%' . $globalSearch . '%';
    $whereClauses[] = "(c.customer_no LIKE ? OR c.customer_name LIKE ? OR c.shipping_address LIKE ? OR c.customer_phone LIKE ? OR c.customer_email LIKE ? OR c.customer_contact LIKE ?)";
    for ($k = 0; $k < 6; $k++) {
        $params[] = $like;
        $types .= 's';
    }
}

$whereSql = 'WHERE ' . implode(' AND ', $whereClauses);

// Filtered count
$filteredSql = "SELECT COUNT(*) AS total FROM customer c LEFT JOIN payment p ON c.customer_id = p.customer_id {$whereSql}";
$filteredStmt = $conn->prepare($filteredSql);
if (!$filteredStmt) {
    error_log('server_customer_pass filtered prepare error: ' . $conn->error);
    http_response_code(500);
    echo json_encode(['error' => 'Database query error.']);
    exit;
}
if ($types !== '') {
    $filteredStmt->bind_param($types, ...$params);
}
$filteredStmt->execute();
$filteredRes = $filteredStmt->get_result();
$totalFiltered = ($filteredRes && ($fr = $filteredRes->fetch_assoc())) ? (int)$fr['total'] : 0;
$filteredStmt->close();

// Allowlisted ordering
$colIndex = isset($requestData['order'][0]['column']) ? (int)$requestData['order'][0]['column'] : 0;
$colName  = ($colIndex >= 0 && $colIndex < 6 && isset($columns[$colIndex])) ? $columns[$colIndex] : 'c.customer_no';
$colDir   = (strtolower((string)($requestData['order'][0]['dir'] ?? 'asc')) === 'desc') ? 'DESC' : 'ASC';

// Safe pagination bounds
$start  = max(0, (int)($requestData['start'] ?? 0));
$length = (int)($requestData['length'] ?? 10);

$sql = "SELECT
            c.customer_id,
            c.customer_no,
            c.customer_name,
            c.shipping_address,
            c.customer_phone,
            c.customer_email,
            c.customer_contact
        FROM customer c
        LEFT JOIN payment p ON c.customer_id = p.customer_id
        {$whereSql}
        ORDER BY {$colName} {$colDir}";

$dataParams = $params;
$dataTypes  = $types;
if ($length > 0) {
    $length = min($length, 500);
    $sql .= " LIMIT ?, ?";
    $dataParams[] = $start;
    $dataParams[] = $length;
    $dataTypes .= 'ii';
}

$stmt = $conn->prepare($sql);
if (!$stmt) {
    error_log('server_customer_pass data prepare error: ' . $conn->error);
    http_response_code(500);
    echo json_encode(['error' => 'Database query error.']);
    exit;
}
if ($dataTypes !== '') {
    $stmt->bind_param($dataTypes, ...$dataParams);
}
$stmt->execute();
$query = $stmt->get_result();

$data = [];
if ($query) {
    while ($row = $query->fetch_assoc()) {
        $data[] = [
            htmlspecialchars((string)($row['customer_no'] ?? ''), ENT_QUOTES, 'UTF-8'),
            htmlspecialchars((string)($row['customer_name'] ?? ''), ENT_QUOTES, 'UTF-8'),
            htmlspecialchars((string)($row['shipping_address'] ?? ''), ENT_QUOTES, 'UTF-8'),
            htmlspecialchars((string)($row['customer_phone'] ?? ''), ENT_QUOTES, 'UTF-8'),
            htmlspecialchars((string)($row['customer_email'] ?? ''), ENT_QUOTES, 'UTF-8'),
            htmlspecialchars((string)($row['customer_contact'] ?? ''), ENT_QUOTES, 'UTF-8'),
            '********'
        ];
    }
}
$stmt->close();
$conn->close();

echo json_encode([
    'draw'            => (int)($requestData['draw'] ?? 0),
    'recordsTotal'    => $totalData,
    'recordsFiltered' => $totalFiltered,
    'data'            => $data
]);
exit;
