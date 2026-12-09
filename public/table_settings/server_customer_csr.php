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

$columns = [
    0 => 'customer_name',
    1 => 'customer_phone',
    2 => 'customer_email',
    3 => 'customer_fax',
    4 => 'shipping_address',
    5 => 'customer_contact',
    6 => 'pharmacy_status',
    7 => 'csr_comment'
];

$whereClauses = ['(is_deleted = 0 OR is_deleted IS NULL)'];
$params = [];
$types = '';

foreach ($columns as $index => $column) {
    $searchValue = isset($_POST['search_' . $index]) ? trim((string)$_POST['search_' . $index]) : '';
    if ($searchValue !== '') {
        $whereClauses[] = "{$column} LIKE ?";
        $params[] = '%' . $searchValue . '%';
        $types .= 's';
    }
}

$globalSearch = trim((string)($_POST['search']['value'] ?? $_GET['search']['value'] ?? ''));
if ($globalSearch !== '') {
    $parts = [];
    foreach ($columns as $col) {
        $parts[] = "{$col} LIKE ?";
        $params[] = '%' . $globalSearch . '%';
        $types .= 's';
    }
    $whereClauses[] = '(' . implode(' OR ', $parts) . ')';
}

$whereSql = ' WHERE ' . implode(' AND ', $whereClauses);

$totalRes = $conn->query("SELECT COUNT(*) AS total FROM customer WHERE (is_deleted = 0 OR is_deleted IS NULL)");
$totalData = ($totalRes && ($r = $totalRes->fetch_assoc())) ? (int)$r['total'] : 0;

$filteredStmt = $conn->prepare("SELECT COUNT(*) AS total FROM customer{$whereSql}");
if ($types !== '') {
    $filteredStmt->bind_param($types, ...$params);
}
$filteredStmt->execute();
$totalFiltered = (int)($filteredStmt->get_result()->fetch_assoc()['total'] ?? 0);
$filteredStmt->close();

$orderReq = $_POST['order'][0] ?? $_GET['order'][0] ?? [];
$orderColumnIndex = isset($orderReq['column']) ? (int)$orderReq['column'] : 0;
$orderColumn = $columns[$orderColumnIndex] ?? 'customer_name';
$orderDir = (strtolower((string)($orderReq['dir'] ?? 'asc')) === 'desc') ? 'DESC' : 'ASC';

$sql = "SELECT customer_id, customer_name, customer_phone, customer_email, customer_fax, shipping_address, customer_contact, pharmacy_status, csr_comment
        FROM customer{$whereSql}
        ORDER BY {$orderColumn} {$orderDir}";

$dataParams = $params;
$dataTypes  = $types;
$start  = max(0, (int)($_POST['start'] ?? $_GET['start'] ?? 0));
$length = (int)($_POST['length'] ?? $_GET['length'] ?? 10);
if ($length > 0) {
    $length = min($length, 500);
    $sql .= " LIMIT ?, ?";
    $dataParams[] = $start;
    $dataParams[] = $length;
    $dataTypes .= 'ii';
}

$stmt = $conn->prepare($sql);
if ($dataTypes !== '') {
    $stmt->bind_param($dataTypes, ...$dataParams);
}
$stmt->execute();
$result = $stmt->get_result();

$data = [];
while ($row = $result->fetch_assoc()) {
    $cid = (int)$row['customer_id'];
    $data[] = [
        htmlspecialchars((string)($row['customer_name'] ?? ''), ENT_QUOTES, 'UTF-8'),
        htmlspecialchars((string)($row['customer_phone'] ?? ''), ENT_QUOTES, 'UTF-8'),
        htmlspecialchars((string)($row['customer_email'] ?? ''), ENT_QUOTES, 'UTF-8'),
        htmlspecialchars((string)($row['customer_fax'] ?? ''), ENT_QUOTES, 'UTF-8'),
        htmlspecialchars((string)($row['shipping_address'] ?? ''), ENT_QUOTES, 'UTF-8'),
        htmlspecialchars((string)($row['customer_contact'] ?? ''), ENT_QUOTES, 'UTF-8'),
        htmlspecialchars((string)($row['pharmacy_status'] ?? ''), ENT_QUOTES, 'UTF-8'),
        htmlspecialchars((string)($row['csr_comment'] ?? ''), ENT_QUOTES, 'UTF-8'),
        '<button class="btn btn-success btn-sm" onclick="viewCSR(' . $cid . ')" title="Edit CSR Comment"><i class="bi bi-chat-left-dots"></i></button> ' .
        '<button class="btn btn-info btn-sm" onclick="viewAR(' . $cid . ')" title="View AR Comment"><i class="bi bi-eye"></i></button>'
    ];
}

$stmt->close();
mysqli_close($conn);

echo json_encode([
    'draw'            => (int)($_POST['draw'] ?? $_GET['draw'] ?? 0),
    'recordsTotal'    => $totalData,
    'recordsFiltered' => $totalFiltered,
    'data'            => $data
]);
