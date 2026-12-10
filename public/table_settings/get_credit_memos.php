<?php
require_once (is_file(dirname(__DIR__) . '/backend/bootstrap/app.php') ? dirname(__DIR__) . '/backend/bootstrap/app.php' : dirname(__DIR__, 2) . '/backend/bootstrap/app.php');
ini_set('display_errors', 0);
error_reporting(0);

require_once MDASH_BACKEND_ROOT . '/access/auth_check.php';
require_once MDASH_BACKEND_ROOT . '/access/RoleGuard.php';
require_once MDASH_BACKEND_ROOT . '/access/CsrfGuard.php';
require_once MDASH_BACKEND_ROOT . '/access/UploadGuard.php';

// H5 Fix: Include ADMIN alongside ACCOUNTING & EMPLOYEE
require_role(['ACCOUNTING', 'EMPLOYEE', 'ADMIN']);
header('Content-Type: application/json');

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verify_csrf_token();
}

include(MDASH_BACKEND_ROOT . '/database/connect.php');

$draw         = isset($_POST['draw']) ? (int)$_POST['draw'] : 0;
$start        = max(0, isset($_POST['start']) ? (int)$_POST['start'] : 0);
$length       = isset($_POST['length']) ? (int)$_POST['length'] : 10;
$search_value = trim((string)($_POST['search']['value'] ?? ''));

$columns = ['creditfile', 'date', 'pharmacy_name', 'credit_no', 'balance_credit', 'IRfile'];

$whereSql = 'WHERE 1=1';
$params = [];
$param_types = '';

if ($search_value !== '') {
    $search_term = '%' . $search_value . '%';
    $whereSql .= ' AND (pharmacy_name LIKE ? OR credit_no LIKE ? OR date LIKE ?)';
    $params[] = $search_term;
    $params[] = $search_term;
    $params[] = $search_term;
    $param_types .= 'sss';
}

$total_result = $conn->query("SELECT COUNT(*) AS total FROM credit_memo");
$total_records = ($total_result && ($r = $total_result->fetch_assoc())) ? (int)$r['total'] : 0;

$count_stmt = $conn->prepare("SELECT COUNT(*) AS total FROM credit_memo {$whereSql}");
if ($param_types !== '') {
    $count_stmt->bind_param($param_types, ...$params);
}
$count_stmt->execute();
$filtered_records = (int)($count_stmt->get_result()->fetch_assoc()['total'] ?? 0);
$count_stmt->close();

$order_column_index = isset($_POST['order'][0]['column']) ? (int)$_POST['order'][0]['column'] : 1;
$order_column_name  = $columns[$order_column_index] ?? 'date';
$order_dir          = (isset($_POST['order'][0]['dir']) && strtolower((string)$_POST['order'][0]['dir']) === 'asc') ? 'ASC' : 'DESC';
if (!in_array($order_column_name, ['date', 'pharmacy_name', 'credit_no', 'balance_credit'], true)) {
    $order_column_name = 'date';
}

$query = "SELECT creditmemo_id, customer_id, date, pharmacy_name, credit_no, balance_credit, creditfile, IRfile
          FROM credit_memo
          {$whereSql}
          ORDER BY {$order_column_name} {$order_dir}";

$dataParams = $params;
$dataTypes  = $param_types;

// H5 Fix: Handle DataTables "Show All" (length = -1) by omitting LIMIT
if ($length > 0) {
    $length = min($length, 500);
    $query .= ' LIMIT ?, ?';
    $dataParams[] = $start;
    $dataParams[] = $length;
    $dataTypes .= 'ii';
}

$stmt = $conn->prepare($query);
if (!$stmt) {
    error_log('get_credit_memos prepare error: ' . $conn->error);
    http_response_code(500);
    echo json_encode(['error' => 'A database error occurred.']);
    exit;
}
if ($dataTypes !== '') {
    $stmt->bind_param($dataTypes, ...$dataParams);
}
$stmt->execute();
$result = $stmt->get_result();

$irBaseDir = mdash_storage_path('incident_reports');
$data = [];
while ($row = $result->fetch_assoc()) {
    $cmId        = (int)$row['creditmemo_id'];
    $ir_filename = basename((string)($row['IRfile'] ?? ''));
    $file_exists = ($ir_filename !== '' && mdash_resolve_safe_path($irBaseDir, $ir_filename) !== null);

    // C6 Fix: Route both Credit Memo PDF and Incident Report PDF through authenticated proxy
    $ir_url = '/table_settings/download_document.php?type=incident_report&id=' . $cmId . '&inline=1';
    $view_link = $file_exists ? 'href="' . htmlspecialchars($ir_url, ENT_QUOTES, 'UTF-8') . '" target="_blank" rel="noopener"' : 'href="#" onclick="return false;"';
    $view_disabled_class = $file_exists ? '' : 'disabled';

    $rawDate = (string)($row['date'] ?? '');
    $ts = ($rawDate !== '' && $rawDate !== '0000-00-00') ? strtotime($rawDate) : false;
    $date_for_input = $ts ? date('Y-m-d', $ts) : '';
    $date_display   = $ts ? date('M d, Y', $ts) : 'N/A';

    $safeCreditNo = htmlspecialchars((string)($row['credit_no'] ?? ''), ENT_QUOTES, 'UTF-8');
    $safePharmacy = htmlspecialchars((string)($row['pharmacy_name'] ?? ''), ENT_QUOTES, 'UTF-8');
    $balanceVal   = (float)($row['balance_credit'] ?? 0);

    $ir_actions_html = '
    <div class="d-flex gap-1 justify-content-center">
        <button class="btn btn-sm btn-outline-primary upload-ir-btn"
                data-creditmemo-id="' . $cmId . '"
                data-credit-no="' . $safeCreditNo . '"
                title="Upload Supporting Document">
            <i class="bi bi-upload"></i>
        </button>
        <a class="btn btn-sm btn-success ' . $view_disabled_class . '" ' . $view_link . ' title="View Supporting Document">
            <i class="bi bi-eye"></i>
        </a>
        <button class="btn btn-sm btn-primary edit-row-btn"
                data-creditmemo-id="' . $cmId . '"
                data-date="' . htmlspecialchars($date_for_input, ENT_QUOTES, 'UTF-8') . '"
                data-pharmacy-name="' . $safePharmacy . '"
                data-credit-no="' . $safeCreditNo . '"
                data-balance="' . htmlspecialchars((string)$balanceVal, ENT_QUOTES, 'UTF-8') . '"
                title="Edit Row Details">
            <i class="bi bi-pencil-square"></i>
        </button>
        <button class="btn btn-sm btn-danger delete-row-btn"
                data-creditmemo-id="' . $cmId . '"
                data-credit-no="' . $safeCreditNo . '"
                title="Delete Entire Row">
            <i class="bi bi-trash"></i>
        </button>
    </div>';

    $pdf_url = '/table_settings/download_document.php?type=credit_memo&id=' . $cmId . '&inline=1';

    $data[] = [
        'creditfile'     => '<a href="' . htmlspecialchars($pdf_url, ENT_QUOTES, 'UTF-8') . '" target="_blank" rel="noopener" class="btn btn-sm btn-outline-danger"><i class="bi bi-file-earmark-pdf"></i> View PDF</a>',
        'date'           => $date_display,
        'pharmacy_name'  => $safePharmacy,
        'credit_no'      => $safeCreditNo,
        'balance_credit' => '$' . number_format($balanceVal, 2),
        'IRfile'         => $ir_actions_html
    ];
}

$stmt->close();
$conn->close();

echo json_encode([
    'draw'            => $draw,
    'recordsTotal'    => $total_records,
    'recordsFiltered' => $filtered_records,
    'data'            => $data
]);
