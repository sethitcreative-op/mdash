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

$customerId = isset($_POST['customer_id']) ? (int)$_POST['customer_id'] : 0;

$columns = [
    0 => 't.trans_date',
    1 => 't.trans_no',
    2 => 't.trans_invoice',
    3 => 'c.customer_name',
    4 => 't.customer_name',
    5 => 't.card_used',
    6 => 't.trans_cc',
    7 => 't.trans_sales',
    8 => 't.ar_comment'
];

$baseQuery = "FROM `transaction` t
              LEFT JOIN customer c ON t.customer_id = c.customer_id
              WHERE t.customer_id = ?";

$whereConditions = [];
$searchParams = [$customerId];
$paramTypes = 'i';

$globalSearch = isset($_POST['search']['value']) ? trim((string)$_POST['search']['value']) : '';
if ($globalSearch !== '') {
    $parts = [];
    foreach ($columns as $column) {
        $parts[] = "{$column} LIKE ?";
        $searchParams[] = '%' . $globalSearch . '%';
        $paramTypes .= 's';
    }
    $whereConditions[] = '(' . implode(' OR ', $parts) . ')';
}

if (isset($_POST['columns']) && is_array($_POST['columns'])) {
    foreach ($_POST['columns'] as $index => $columnData) {
        if (isset($columnData['search']['value']) && trim((string)$columnData['search']['value']) !== '') {
            $searchValue = trim((string)$columnData['search']['value']);
            $colIdx = (int)$index;
            if (isset($columns[$colIdx])) {
                $whereConditions[] = $columns[$colIdx] . ' LIKE ?';
                $searchParams[] = '%' . $searchValue . '%';
                $paramTypes .= 's';
            }
        }
    }
}

$whereClause = !empty($whereConditions) ? (' AND ' . implode(' AND ', $whereConditions)) : '';

$totalStmt = $conn->prepare("SELECT COUNT(*) AS total {$baseQuery}");
$totalStmt->bind_param('i', $customerId);
$totalStmt->execute();
$totalData = (int)($totalStmt->get_result()->fetch_assoc()['total'] ?? 0);
$totalStmt->close();

$filteredStmt = $conn->prepare("SELECT COUNT(*) AS total {$baseQuery}{$whereClause}");
$filteredStmt->bind_param($paramTypes, ...$searchParams);
$filteredStmt->execute();
$totalFiltered = (int)($filteredStmt->get_result()->fetch_assoc()['total'] ?? 0);
$filteredStmt->close();

$orderColumnIndex = isset($_POST['order'][0]['column']) ? (int)$_POST['order'][0]['column'] : 0;
$orderColumn = $columns[$orderColumnIndex] ?? $columns[0];
$orderDir = (isset($_POST['order'][0]['dir']) && strtoupper((string)$_POST['order'][0]['dir']) === 'DESC') ? 'DESC' : 'ASC';

$selectQuery = "SELECT t.*, c.customer_name AS pharmacy_name {$baseQuery}{$whereClause} ORDER BY {$orderColumn} {$orderDir}";

$dataParams = $searchParams;
$dataTypes  = $paramTypes;
$start  = max(0, (int)($_POST['start'] ?? 0));
$length = (int)($_POST['length'] ?? 10);
if ($length > 0) {
    $length = min($length, 500);
    $selectQuery .= " LIMIT ?, ?";
    $dataParams[] = $start;
    $dataParams[] = $length;
    $dataTypes .= 'ii';
}

$stmt = $conn->prepare($selectQuery);
$stmt->bind_param($dataTypes, ...$dataParams);
$stmt->execute();
$result = $stmt->get_result();

$data = [];
while ($row = $result->fetch_assoc()) {
    $trans_id = (int)$row['trans_id'];
    $cust_val = htmlspecialchars((string)($row['customer_name'] ?? ''), ENT_QUOTES, 'UTF-8');
    $card_val = htmlspecialchars((string)($row['card_used'] ?? ''), ENT_QUOTES, 'UTF-8');

    $sales_value = (float)str_replace(',', '', (string)($row['trans_sales'] ?? '0'));
    $formatted_sales = '$' . number_format($sales_value, 2);

    $specialInsValueAR = (string)($row['ar_comment'] ?? '');
    $emptyMsg = 'No notes found for this transaction.';
    $iconClassAR = ($specialInsValueAR === '' || $specialInsValueAR === $emptyMsg) ? 'bi bi-chat-left' : 'bi bi-chat-left-dots';

    $data[] = [
        htmlspecialchars((string)($row['trans_date'] ?? ''), ENT_QUOTES, 'UTF-8'),
        htmlspecialchars((string)($row['trans_no'] ?? ''), ENT_QUOTES, 'UTF-8'),
        htmlspecialchars((string)($row['trans_invoice'] ?? ''), ENT_QUOTES, 'UTF-8'),
        htmlspecialchars((string)(($row['pharmacy_name'] ?? '') !== '' ? $row['pharmacy_name'] : 'N/A'), ENT_QUOTES, 'UTF-8'),
        '<input type="text" class="inline-edit-field" data-trans-id="' . $trans_id . '" data-field="customer_name" value="' . $cust_val . '" placeholder="Enter name..." />',
        '<input type="text" class="inline-edit-field" data-trans-id="' . $trans_id . '" data-field="card_used" value="' . $card_val . '" placeholder="Card Used" />',
        htmlspecialchars((string)($row['trans_cc'] ?? ''), ENT_QUOTES, 'UTF-8'),
        $formatted_sales,
        '<button class="btn btn-info btn-sm" onclick="viewAR(' . $trans_id . ')"><i class="' . $iconClassAR . '"></i></button>'
    ];
}

$stmt->close();
mysqli_close($conn);

echo json_encode([
    'draw'            => (int)($_POST['draw'] ?? 1),
    'recordsTotal'    => $totalData,
    'recordsFiltered' => $totalFiltered,
    'data'            => $data
]);
