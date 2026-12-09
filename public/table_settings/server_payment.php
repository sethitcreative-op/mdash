<?php
require_once (is_file(dirname(__DIR__) . '/backend/bootstrap/app.php') ? dirname(__DIR__) . '/backend/bootstrap/app.php' : dirname(__DIR__, 2) . '/backend/bootstrap/app.php');
// server_payment.php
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

$userType = $_SESSION['user_type'] ?? '';
$canModifyPayment = in_array($userType, ['ADMIN', 'ACCOUNTING'], true);

$customer_id = filter_input(INPUT_POST, 'customer_id', FILTER_VALIDATE_INT);

if (!$customer_id) {
    echo json_encode([
        'draw' => intval($_POST['draw'] ?? 0),
        'recordsTotal' => 0,
        'recordsFiltered' => 0,
        'data' => [],
        'error' => 'Invalid customer ID'
    ]);
    exit;
}

$draw = intval($_POST['draw'] ?? 0);
$start = max(0, intval($_POST['start'] ?? 0));
$length = intval($_POST['length'] ?? 10);

$search_0 = trim($_POST['search_0'] ?? '');
$search_1 = trim($_POST['search_1'] ?? '');
$search_2 = trim($_POST['search_2'] ?? '');
$search_3 = trim($_POST['search_3'] ?? '');
$search_4 = trim($_POST['search_4'] ?? '');
$search_5 = trim($_POST['search_5'] ?? '');
$search_6 = trim($_POST['search_6'] ?? '');
$search_7 = trim($_POST['search_7'] ?? '');
$search_8 = trim($_POST['search_8'] ?? '');

try {
    $whereClause = "WHERE p.customer_id = ?";
    $params = [$customer_id];
    $types = "i";

    if ($search_0 !== '') {
        $whereClause .= " AND p.customer_mop LIKE ?";
        $params[] = "%$search_0%";
        $types .= "s";
    }

    if ($search_1 !== '') {
        $whereClause .= " AND p.payment_terms LIKE ?";
        $params[] = "%$search_1%";
        $types .= "s";
    }

    if ($search_2 !== '') {
        $whereClause .= " AND c.customer_name LIKE ?";
        $params[] = "%$search_2%";
        $types .= "s";
    }

    if ($search_3 !== '') {
        $whereClause .= " AND p.customer_cc_last4 LIKE ?";
        $params[] = "%$search_3%";
        $types .= "s";
    }

    if ($search_4 !== '') {
        $whereClause .= " AND p.card_name LIKE ?";
        $params[] = "%$search_4%";
        $types .= "s";
    }

    if ($search_5 !== '') {
        $whereClause .= " AND p.bank_name LIKE ?";
        $params[] = "%$search_5%";
        $types .= "s";
    }

    if ($search_6 !== '') {
        $whereClause .= " AND p.routing_number LIKE ?";
        $params[] = "%$search_6%";
        $types .= "s";
    }

    if ($search_7 !== '') {
        $whereClause .= " AND DATE_FORMAT(p.customer_exp, '%m/%Y') LIKE ?";
        $params[] = "%$search_7%";
        $types .= "s";
    }

    if ($search_8 !== '') {
        $whereClause .= " AND p.customer_status LIKE ?";
        $params[] = "%$search_8%";
        $types .= "s";
    }

    $countQuery = "
        SELECT COUNT(*) AS total
        FROM payment p
        LEFT JOIN customer c ON p.customer_id = c.customer_id
        WHERE p.customer_id = ?
    ";

    $countStmt = $conn->prepare($countQuery);

    if (!$countStmt) {
        throw new Exception("Count prepare failed: " . $conn->error);
    }

    $countStmt->bind_param("i", $customer_id);
    $countStmt->execute();

    $totalRecords = (int)$countStmt->get_result()->fetch_assoc()['total'];
    $countStmt->close();

    $filteredQuery = "
        SELECT COUNT(*) AS total
        FROM payment p
        LEFT JOIN customer c ON p.customer_id = c.customer_id
        $whereClause
    ";

    $filteredStmt = $conn->prepare($filteredQuery);

    if (!$filteredStmt) {
        throw new Exception("Filtered count prepare failed: " . $conn->error);
    }

    $filteredStmt->bind_param($types, ...$params);
    $filteredStmt->execute();

    $filteredRecords = (int)$filteredStmt->get_result()->fetch_assoc()['total'];
    $filteredStmt->close();

    $query = "
        SELECT 
            p.pay_id,
            p.customer_id,
            p.customer_mop,
            p.payment_terms,
            p.customer_cc_last4,
            p.card_name,
            p.bank_name,
            p.routing_number,
            DATE_FORMAT(p.customer_exp, '%m/%Y') AS customer_exp,
            p.customer_status,
            p.security_code_encrypted,
            p.name_on_bank,
            p.payment_date,
            p.cc_billing_address,
            p.bank_billing_address,
            c.customer_name AS pharmacy_name
        FROM payment p
        LEFT JOIN customer c ON p.customer_id = c.customer_id
        $whereClause
        ORDER BY p.pay_id DESC
        LIMIT ?, ?
    ";

    $stmt = $conn->prepare($query);

    if (!$stmt) {
        throw new Exception("Data query prepare failed: " . $conn->error);
    }

    $params[] = $start;
    $params[] = $length;
    $types .= "ii";

    $stmt->bind_param($types, ...$params);
    $stmt->execute();

    $result = $stmt->get_result();

    $data = [];

    while ($row = $result->fetch_assoc()) {
        $payId = (int)$row['pay_id'];
        $last4 = $row['customer_cc_last4'] ?? '';

        if ($last4 !== '') {
            if ($userType === 'EMPLOYEE') {
                $ccWithIcon = '<span class="text-danger fw-bold">' . htmlspecialchars($last4, ENT_QUOTES, 'UTF-8') . '</span>';
            } else {
                $ccnum_masked = str_repeat('*', 12) . $last4;

                $ccWithIcon = '
                    <span class="masked-cc" id="cc-mask-' . $payId . '">' . htmlspecialchars($ccnum_masked, ENT_QUOTES, 'UTF-8') . '</span>
                    <button class="btn btn-link btn-sm text-primary p-0 ms-1 view-cc-btn" data-payid="' . $payId . '" title="View full CC number">
                        <i class="bi bi-eye-fill"></i>
                    </button>
                ';
            }
        } else {
            $ccWithIcon = '<span class="text-muted">N/A</span>';
        }

        switch (strtoupper($row['customer_status'] ?? '')) {
            case 'AVAILABLE':
                $statusBadge = '<span class="badge bg-success">Available</span>';
                break;

            case 'ON-HOLD':
                $statusBadge = '<span class="badge bg-warning text-dark">On-Hold</span>';
                break;

            case 'CANCELLED':
                $statusBadge = '<span class="badge bg-danger">Cancelled</span>';
                break;

            case 'TEMPORARY':
                $statusBadge = '<span class="badge bg-info">Temporary</span>';
                break;

            case 'ONE-TIME PAYMENT':
                $statusBadge = '<span class="badge bg-secondary">One-Time Payment</span>';
                break;

            default:
                $statusBadge = '<span class="badge bg-primary">' . htmlspecialchars($row['customer_status'] ?? '', ENT_QUOTES, 'UTF-8') . '</span>';
                break;
        }

        $security_code_display = !empty($row['security_code_encrypted']) ? '•••' : '';

        if ($canModifyPayment) {
            $actions = '
                <div class="d-flex gap-1 justify-content-end action-cell">
                    <button class="btn btn-sm btn-primary" onclick="editPayment(' . $payId . ')" title="Edit Payment">
                        <i class="bi bi-pencil-square"></i>
                    </button>

                    <button class="btn btn-sm btn-info" onclick="openNotesModal(' . $payId . ')" title="View Notes">
                        <i class="bi bi-chat-left-text"></i>
                    </button>

                    <button class="btn btn-sm btn-danger" onclick="deletePayment(' . $payId . ')" title="Delete Payment">
                        <i class="bi bi-trash"></i>
                    </button>
                </div>
            ';
        } else {
            $actions = '
                <div class="d-flex gap-1 justify-content-end action-cell">
                    <button class="btn btn-sm btn-secondary" disabled style="opacity:0.45; cursor:not-allowed;" title="Employees cannot edit payment methods">
                        <i class="bi bi-pencil-square"></i>
                    </button>

                    <button class="btn btn-sm btn-secondary" disabled style="opacity:0.45; cursor:not-allowed;" title="Employees cannot delete payment methods">
                        <i class="bi bi-trash"></i>
                    </button>
                </div>
            ';
        }

        $nameToDisplay = $row['card_name'] !== '' ? $row['card_name'] : ($row['name_on_bank'] ?? '');
        $billingAddress = $row['cc_billing_address'] !== '' ? $row['cc_billing_address'] : ($row['bank_billing_address'] ?? '');

        $rowData = [
            htmlspecialchars($row['customer_mop'] ?? '', ENT_QUOTES, 'UTF-8'),
            htmlspecialchars($row['payment_date'] ?? '', ENT_QUOTES, 'UTF-8'),
            htmlspecialchars($row['payment_terms'] ?? '', ENT_QUOTES, 'UTF-8'),
            htmlspecialchars($row['pharmacy_name'] ?? '', ENT_QUOTES, 'UTF-8'),
            $ccWithIcon,
            htmlspecialchars($nameToDisplay, ENT_QUOTES, 'UTF-8'),
            htmlspecialchars($row['bank_name'] ?? 'N/A', ENT_QUOTES, 'UTF-8'),
            htmlspecialchars($row['routing_number'] ?? 'N/A', ENT_QUOTES, 'UTF-8'),
            htmlspecialchars($billingAddress, ENT_QUOTES, 'UTF-8'),
            htmlspecialchars($row['customer_exp'] ?? '', ENT_QUOTES, 'UTF-8'),
            $statusBadge,
            $security_code_display,
            $actions
        ];

        $rowData['DT_RowId'] = 'row_' . $payId;
        $rowData['pay_id'] = $payId;

        $data[] = $rowData;
    }

    $stmt->close();

    echo json_encode([
        'draw' => $draw,
        'recordsTotal' => $totalRecords,
        'recordsFiltered' => $filteredRecords,
        'data' => $data
    ]);
} catch (Exception $e) {
    error_log("server_payment.php error: " . $e->getMessage());

    echo json_encode([
        'draw' => $draw,
        'recordsTotal' => 0,
        'recordsFiltered' => 0,
        'data' => [],
        'error' => 'Database error.'
    ]);
}

if (isset($conn)) {
    $conn->close();
}
?>