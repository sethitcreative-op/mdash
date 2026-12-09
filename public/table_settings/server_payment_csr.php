<?php
require_once (is_file(dirname(__DIR__) . '/backend/bootstrap/app.php') ? dirname(__DIR__) . '/backend/bootstrap/app.php' : dirname(__DIR__, 2) . '/backend/bootstrap/app.php');
ini_set('display_errors', 0);
error_reporting(0);

require_once MDASH_BACKEND_ROOT . '/access/auth_check.php';
require_once MDASH_BACKEND_ROOT . '/access/RoleGuard.php';
require_once MDASH_BACKEND_ROOT . '/access/CsrfGuard.php';
require_once MDASH_BACKEND_ROOT . '/access/SecurityCrypto.php';

require_role(['ADMIN', 'ACCOUNTING', 'EMPLOYEE']);
header('Content-Type: application/json');

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verify_csrf_token();
}

include(MDASH_BACKEND_ROOT . '/database/connect.php');

$customerId = isset($_POST['customer_id']) ? (int)$_POST['customer_id'] : 0;

$columns = [
    0 => 'p.customer_mop',
    1 => 'p.customer_cc_last4',
    2 => 'p.customer_exp',
    3 => 'p.customer_status',
    4 => 'p.datestamp',
];

$baseFrom = "FROM payment p LEFT JOIN customer c ON c.customer_id = p.customer_id WHERE p.customer_id = ?";
$searchValue = trim((string)($_POST['search']['value'] ?? ''));

$searchQuery = '';
$searchParams = [$customerId];
$searchTypes = 'i';

if ($searchValue !== '') {
    $like = '%' . $searchValue . '%';
    $searchQuery = " AND (p.customer_mop LIKE ? OR p.customer_cc_last4 LIKE ? OR p.customer_exp LIKE ? OR p.customer_status LIKE ? OR p.card_name LIKE ?)";
    for ($i = 0; $i < 5; $i++) {
        $searchParams[] = $like;
        $searchTypes .= 's';
    }
}

$totalStmt = $conn->prepare("SELECT COUNT(*) AS total FROM payment WHERE customer_id = ?");
$totalStmt->bind_param('i', $customerId);
$totalStmt->execute();
$totalData = (int)($totalStmt->get_result()->fetch_assoc()['total'] ?? 0);
$totalStmt->close();

$filteredStmt = $conn->prepare("SELECT COUNT(*) AS total {$baseFrom}{$searchQuery}");
$filteredStmt->bind_param($searchTypes, ...$searchParams);
$filteredStmt->execute();
$totalFiltered = (int)($filteredStmt->get_result()->fetch_assoc()['total'] ?? 0);
$filteredStmt->close();

$orderColumnIndex = isset($_POST['order'][0]['column']) ? (int)$_POST['order'][0]['column'] : 0;
$orderColumn = $columns[$orderColumnIndex] ?? 'p.datestamp';
$orderDir = (strtolower((string)($_POST['order'][0]['dir'] ?? 'asc')) === 'desc') ? 'DESC' : 'ASC';

$query = "SELECT p.pay_id, p.customer_id, p.customer_mop, p.customer_cc, p.customer_cc_last4, p.customer_cc_encrypted,
                 p.customer_exp, p.customer_status, p.datestamp, c.ar_comment, c.csr_comment
          {$baseFrom}{$searchQuery}
          ORDER BY {$orderColumn} {$orderDir}";

$dataParams = $searchParams;
$dataTypes  = $searchTypes;

$length = isset($_POST['length']) ? (int)$_POST['length'] : 10;
$start  = max(0, (int)($_POST['start'] ?? 0));
if ($length > 0) {
    $length = min($length, 500);
    $query .= " LIMIT ?, ?";
    $dataParams[] = $start;
    $dataParams[] = $length;
    $dataTypes .= 'ii';
}

$stmt = $conn->prepare($query);
$stmt->bind_param($dataTypes, ...$dataParams);
$stmt->execute();
$result = $stmt->get_result();

$data = [];
while ($row = $result->fetch_assoc()) {
    // Safely resolve last 4 digits without slicing encrypted ciphertext
    $last4 = trim((string)($row['customer_cc_last4'] ?? ''));
    if ($last4 === '') {
        $rawCc = (string)($row['customer_cc'] ?? '');
        if (!empty($row['customer_cc_encrypted']) && $rawCc !== '') {
            try {
                $decrypted = (string)decrypt_sensitive_value($rawCc);
                $digits = preg_replace('/\D+/', '', $decrypted);
                $last4 = strlen($digits) >= 4 ? substr($digits, -4) : $digits;
            } catch (\Throwable $e) {
                $last4 = '****';
            }
        } elseif ($rawCc !== '') {
            $digits = preg_replace('/\D+/', '', $rawCc);
            $last4 = strlen($digits) >= 4 ? substr($digits, -4) : $digits;
        }
    }
    $formattedCc = '<strong style="color:red;">' . htmlspecialchars($last4 !== '' ? $last4 : 'N/A', ENT_QUOTES, 'UTF-8') . '</strong>';

    $expirationDate = (string)($row['customer_exp'] ?? '');
    $formattedDate = '';
    $status = '';
    $badgeClass = '';

    if ($expirationDate !== '' && $expirationDate !== '0000-00-00') {
        $expTs = strtotime($expirationDate);
        if ($expTs !== false) {
            $formattedDate = date('m/y', $expTs);
            $currTs = strtotime(date('Y-m-d'));
            $twoMonthsTs = strtotime('+2 months', $currTs);
            if ($expTs <= $currTs) {
                $badgeClass = 'badge bg-secondary rounded-pill';
                $status = 'Expired';
            } elseif ($expTs <= $twoMonthsTs) {
                $badgeClass = 'badge bg-danger rounded-pill';
                $status = 'Expiring';
            } else {
                $badgeClass = 'badge bg-success rounded-pill';
                $status = 'Not Expired';
            }
        }
    }

    $payId = (int)$row['pay_id'];
    $specialInsValueAR  = (string)($row['ar_comment'] ?? '');
    $specialInsValueCSR = (string)($row['csr_comment'] ?? '');
    $emptyMsg = 'No special instructions found for this payment information.';
    $iconClassAR  = ($specialInsValueAR === '' || $specialInsValueAR === $emptyMsg) ? 'bi bi-chat-left' : 'bi bi-chat-left-dots';
    $iconClassCSR = ($specialInsValueCSR === '' || $specialInsValueCSR === $emptyMsg) ? 'bi bi-chat-left' : 'bi bi-chat-left-dots';

    $data[] = [
        htmlspecialchars((string)($row['customer_mop'] ?? ''), ENT_QUOTES, 'UTF-8'),
        $formattedCc,
        htmlspecialchars($formattedDate, ENT_QUOTES, 'UTF-8') . ($status !== '' ? ' <span class="' . $badgeClass . '">' . $status . '</span>' : ''),
        htmlspecialchars((string)($row['customer_status'] ?? ''), ENT_QUOTES, 'UTF-8'),
        htmlspecialchars((string)($row['datestamp'] ?? ''), ENT_QUOTES, 'UTF-8'),
        '<button class="btn btn-info btn-sm" onclick="viewAR(' . $payId . ')"><i class="' . $iconClassAR . '"></i></button> ' .
        '<button class="btn btn-success btn-sm" onclick="viewCSR(' . $payId . ')"><i class="' . $iconClassCSR . '"></i></button>'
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
