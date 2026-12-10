<?php
require_once (is_file(dirname(__DIR__) . '/backend/bootstrap/app.php') ? dirname(__DIR__) . '/backend/bootstrap/app.php' : dirname(__DIR__, 2) . '/backend/bootstrap/app.php');
ini_set('display_errors', 0);
ini_set('display_startup_errors', 0);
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

$draw = (int)($_POST['draw'] ?? 1);
$start = max(0, (int)($_POST['start'] ?? 0));
$length = (int)($_POST['length'] ?? 10);
$searchValue = trim((string)($_POST['search']['value'] ?? ''));
$orderColumnIndex = (int)($_POST['order'][0]['column'] ?? 0);
$orderDirection = (strtolower((string)($_POST['order'][0]['dir'] ?? 'desc')) === 'asc') ? 'ASC' : 'DESC';

$startDate = trim((string)($_POST['start_date'] ?? ''));
$endDate   = trim((string)($_POST['end_date'] ?? ''));
$validDateRange = (
    preg_match('/^\d{4}-\d{2}-\d{2}$/', $startDate) &&
    preg_match('/^\d{4}-\d{2}-\d{2}$/', $endDate)
);

$columns = [
    0 => 'so.sales_date',
    1 => 'c.customer_name',
    2 => 'so.order_no',
    3 => 'so.total_amount',
    4 => 'so.order_file',
    5 => 'so.notes',
    6 => 'so.assigned_to',
    7 => 'so.tracking_number',
    8 => 'so.date_uploaded'
];

$orderColumn = $columns[$orderColumnIndex] ?? 'so.sales_date';

try {
    $baseConds = ['so.is_deleted = 0'];
    $baseParams = [];
    $baseTypes = '';

    if ($validDateRange) {
        $baseConds[] = 'DATE(so.sales_date) BETWEEN ? AND ?';
        $baseParams[] = $startDate;
        $baseParams[] = $endDate;
        $baseTypes .= 'ss';
    }

    $baseWhere = 'WHERE ' . implode(' AND ', $baseConds);

    $totalStmt = $conn->prepare("SELECT COUNT(*) AS total FROM sales_order so {$baseWhere}");
    if ($baseTypes !== '') {
        $totalStmt->bind_param($baseTypes, ...$baseParams);
    }
    $totalStmt->execute();
    $totalRecords = (int)($totalStmt->get_result()->fetch_assoc()['total'] ?? 0);
    $totalStmt->close();

    $baseFrom = "FROM sales_order so LEFT JOIN customer c ON so.customerID = c.customer_id";

    $conds = $baseConds;
    $params = $baseParams;
    $types = $baseTypes;

    if ($searchValue !== '') {
        $like = '%' . $searchValue . '%';
        $conds[] = "(
            so.order_no LIKE ? OR
            c.customer_name LIKE ? OR
            so.assigned_to LIKE ? OR
            so.notes LIKE ? OR
            so.order_file LIKE ? OR
            so.total_amount LIKE ? OR
            so.tracking_number LIKE ?
        )";
        for ($i = 0; $i < 7; $i++) {
            $params[] = $like;
            $types .= 's';
        }
    }

    $whereClause = 'WHERE ' . implode(' AND ', $conds);

    $filteredStmt = $conn->prepare("SELECT COUNT(*) AS total {$baseFrom} {$whereClause}");
    if ($types !== '') {
        $filteredStmt->bind_param($types, ...$params);
    }
    $filteredStmt->execute();
    $filteredRecords = (int)($filteredStmt->get_result()->fetch_assoc()['total'] ?? 0);
    $filteredStmt->close();

    $dataQuery = "
        SELECT
            so.sales_order,
            so.customerID,
            so.order_no,
            so.order_file,
            so.total_amount,
            so.sales_date,
            so.assigned_to,
            so.notes,
            so.tracking_number,
            so.date_uploaded,
            c.customer_name
        {$baseFrom}
        {$whereClause}
        ORDER BY {$orderColumn} {$orderDirection}
    ";

    $dataParams = $params;
    $dataTypes  = $types;
    if ($length > 0) {
        $length = min($length, 500);
        $dataQuery .= " LIMIT ?, ?";
        $dataParams[] = $start;
        $dataParams[] = $length;
        $dataTypes .= 'ii';
    }

    $dataStmt = $conn->prepare($dataQuery);
    if ($dataTypes !== '') {
        $dataStmt->bind_param($dataTypes, ...$dataParams);
    }
    $dataStmt->execute();
    $dataResult = $dataStmt->get_result();

    $data = [];
    while ($row = $dataResult->fetch_assoc()) {
        $salesDate = (!empty($row['sales_date']) && $row['sales_date'] !== '0000-00-00')
            ? date('m/d/Y', strtotime($row['sales_date']))
            : 'N/A';

        $accountName = htmlspecialchars((string)($row['customer_name'] ?? 'Unknown'), ENT_QUOTES, 'UTF-8');
        $orderNo     = htmlspecialchars((string)($row['order_no'] ?? ''), ENT_QUOTES, 'UTF-8');
        $totalAmount = $row['total_amount'] ? '$' . number_format((float)$row['total_amount'], 2) : '$0.00';

        $rawFile = basename((string)($row['order_file'] ?? ''));
        $filename = htmlspecialchars($rawFile, ENT_QUOTES, 'UTF-8');
        $ext = strtolower(pathinfo($rawFile, PATHINFO_EXTENSION));
        $iconClass = 'bi-file-earmark';
        if ($ext === 'pdf') {
            $iconClass = 'bi-file-pdf-fill text-danger';
        } elseif (in_array($ext, ['jpg', 'jpeg', 'png'], true)) {
            $iconClass = 'bi-file-image-fill text-primary';
        }

        $orderId = (int)$row['sales_order'];
        $fileDisplay = $rawFile !== ''
            ? '<a href="/table_settings/download_sales_order.php?id=' . $orderId . '&inline=1" target="_blank" rel="noopener" class="text-decoration-none"><i class="bi ' . $iconClass . ' me-1"></i>' . $filename . '</a>'
            : '<span class="text-muted">No File</span>';

        $rawNotes = (string)($row['notes'] ?? 'N/A');
        $notesTrunc = strlen($rawNotes) > 50 ? substr($rawNotes, 0, 50) . '...' : $rawNotes;
        $notesDisplay = htmlspecialchars($notesTrunc, ENT_QUOTES, 'UTF-8');

        $assignedTo     = htmlspecialchars((string)($row['assigned_to'] ?? 'N/A'), ENT_QUOTES, 'UTF-8');
        $trackingNumber = htmlspecialchars((string)($row['tracking_number'] ?? ' '), ENT_QUOTES, 'UTF-8');
        $dateUploaded   = !empty($row['date_uploaded']) ? date('m/d/Y h:i A', strtotime($row['date_uploaded'])) : 'N/A';

        $actions = '
            <div class="table-actions">
                <div class="btn-group" role="group">
                    <button type="button"
                            class="btn btn-sm btn-info btn-sm-icon"
                            onclick="editSalesOrder(' . $orderId . ')"
                            title="Edit">
                        <i class="bi bi-pencil-square"></i>
                    </button>
                    <button type="button"
                            class="btn btn-sm btn-danger btn-sm-icon"
                            onclick="deleteSalesOrder(' . $orderId . ')"
                            title="Delete">
                        <i class="bi bi-trash"></i>
                    </button>
                </div>
            </div>
        ';

        $data[] = [
            $salesDate,
            $accountName,
            $orderNo,
            $totalAmount,
            $fileDisplay,
            $notesDisplay,
            $assignedTo,
            $trackingNumber,
            $dateUploaded,
            $actions,
            'order_id'    => $orderId,
            'customer_id' => (int)$row['customerID']
        ];
    }
    $dataStmt->close();

    echo json_encode([
        'draw'            => $draw,
        'recordsTotal'    => $totalRecords,
        'recordsFiltered' => $filteredRecords,
        'data'            => $data
    ]);
} catch (Exception $e) {
    error_log('Error in server_sales_orders.php: ' . $e->getMessage());
    http_response_code(500);
    echo json_encode([
        'draw'            => $draw,
        'recordsTotal'    => 0,
        'recordsFiltered' => 0,
        'data'            => [],
        'error'           => 'Failed to load sales orders.'
    ]);
}

$conn->close();
