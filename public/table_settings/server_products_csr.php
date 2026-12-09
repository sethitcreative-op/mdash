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
    0 => 'name',
    1 => 'description',
    2 => 'collection',
    3 => 'sku',
    4 => 'final_price'
];

$whereClauses = [];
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
    $like = '%' . $globalSearch . '%';
    $whereClauses[] = "(name LIKE ? OR description LIKE ? OR collection LIKE ? OR sku LIKE ? OR final_price LIKE ?)";
    for ($i = 0; $i < 5; $i++) {
        $params[] = $like;
        $types .= 's';
    }
}

$whereSql = !empty($whereClauses) ? (' WHERE ' . implode(' AND ', $whereClauses)) : '';

$totalRes = $conn->query("SELECT COUNT(*) AS total FROM products");
$totalData = ($totalRes && ($r = $totalRes->fetch_assoc())) ? (int)$r['total'] : 0;

$filteredStmt = $conn->prepare("SELECT COUNT(*) AS total FROM products{$whereSql}");
if ($types !== '') {
    $filteredStmt->bind_param($types, ...$params);
}
$filteredStmt->execute();
$totalFiltered = (int)($filteredStmt->get_result()->fetch_assoc()['total'] ?? 0);
$filteredStmt->close();

$orderReq = $_POST['order'][0] ?? $_GET['order'][0] ?? [];
$orderColumnIndex = isset($orderReq['column']) ? (int)$orderReq['column'] : 0;
$orderColumn = $columns[$orderColumnIndex] ?? 'name';
$orderDir = (strtolower((string)($orderReq['dir'] ?? 'asc')) === 'desc') ? 'DESC' : 'ASC';

$sql = "SELECT name, description, collection, sku, final_price FROM products{$whereSql} ORDER BY {$orderColumn} {$orderDir}";
$dataParams = $params;
$dataTypes  = $types;

$length = (int)($_POST['length'] ?? $_GET['length'] ?? 10);
$start  = max(0, (int)($_POST['start'] ?? $_GET['start'] ?? 0));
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
    $data[] = [
        htmlspecialchars(str_replace("\\'", "'", (string)($row['name'] ?? '')), ENT_QUOTES, 'UTF-8'),
        htmlspecialchars(str_replace("\\'", "'", (string)($row['description'] ?? '')), ENT_QUOTES, 'UTF-8'),
        htmlspecialchars(str_replace("\\'", "'", (string)($row['collection'] ?? '')), ENT_QUOTES, 'UTF-8'),
        htmlspecialchars(str_replace("\\'", "'", (string)($row['sku'] ?? '')), ENT_QUOTES, 'UTF-8'),
        htmlspecialchars(str_replace("\\'", "'", (string)($row['final_price'] ?? '')), ENT_QUOTES, 'UTF-8'),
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
