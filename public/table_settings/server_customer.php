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

$userType = $_SESSION['user_type'] ?? '';

/*
    IMPORTANT:
    This must match the 14 columns in Customer.php:

    0  Customer No.
    1  Pharmacy Name
    2  DBA
    3  Account Owner
    4  Direct Number
    5  Pharmacy Phone
    6  Email
    7  Fax
    8  Shipping Address
    9  Billing Address
    10 Account Payable
    11 Contact Person
    12 Status
    13 Remarks / Buttons
*/

$columns = array(
    0 => 'customer_no',
    1 => 'customer_name',
    2 => 'dba',
    3 => 'sales_rep',
    4 => 'direct_number',
    5 => 'customer_phone',
    6 => 'customer_email',
    7 => 'customer_fax',
    8 => 'shipping_address',
    9 => 'billing_address',
    10 => 'acct_payable',
    11 => 'customer_contact',
    12 => 'pharmacy_status',
    13 => '',
);

/*
    If DBA column does not exist yet, this gives a clear error instead of breaking silently.
*/
$checkDba = mysqli_query($conn, "SHOW COLUMNS FROM customer LIKE 'dba'");

if (!$checkDba || mysqli_num_rows($checkDba) === 0) {
    http_response_code(500);
    echo json_encode([
        'error' => 'Missing database column: dba. Run: ALTER TABLE customer ADD COLUMN dba VARCHAR(255) NULL AFTER customer_name;'
    ]);
    mysqli_close($conn);
    exit;
}

$query = "SELECT 
    c.customer_id,
    c.customer_no,
    c.customer_name,
    c.dba,
    c.direct_number,
    c.customer_phone,
    c.customer_email,
    c.customer_fax,
    c.shipping_address,
    c.billing_address,
    c.acct_payable,
    c.customer_contact,
    c.pharmacy_status,
    c.ar_comment,
    c.csr_comment,
    c.sales_rep,
    COUNT(cn.notes_id) AS notes_count
FROM customer c
LEFT JOIN customer_notes cn ON c.customer_id = cn.customer_id
WHERE (c.is_deleted = 0 OR c.is_deleted IS NULL)
GROUP BY 
    c.customer_id,
    c.customer_no,
    c.customer_name,
    c.dba,
    c.direct_number,
    c.customer_phone,
    c.customer_email,
    c.customer_fax,
    c.shipping_address,
    c.billing_address,
    c.acct_payable,
    c.customer_contact,
    c.pharmacy_status,
    c.ar_comment,
    c.csr_comment,
    c.sales_rep
ORDER BY notes_count DESC, c.customer_name ASC";

$result = mysqli_query($conn, $query);

if (!$result) {
    error_log("Customer Query Error: " . mysqli_error($conn));
    http_response_code(500);
    echo json_encode(['error' => 'Database query error.']);
    mysqli_close($conn);
    exit;
}

$customers = [];

while ($row = mysqli_fetch_assoc($result)) {
    $customers[] = $row;
}

$searchData = [];

foreach ($customers as $row) {
    $match = true;

    foreach ($columns as $index => $column) {
        if (!empty($_POST['search_' . $index]) && $column !== '') {
            $searchValue = strtolower(trim($_POST['search_' . $index]));
            $fieldValue = isset($row[$column]) ? strtolower((string)$row[$column]) : '';

            /*
                Starts-with search:
                - Customer No.
                - Pharmacy Name
                - DBA

                Contains search:
                - All other searchable columns
            */
            if (in_array($index, [0, 1, 2])) {
                if (strpos($fieldValue, $searchValue) !== 0) {
                    $match = false;
                    break;
                }
            } else {
                if (strpos($fieldValue, $searchValue) === false) {
                    $match = false;
                    break;
                }
            }
        }
    }

    if ($match) {
        $searchData[] = $row;
    }
}

$totalData = count($customers);
$totalFiltered = count($searchData);

$orderColumnIndex = isset($_REQUEST['order'][0]['column']) ? (int)$_REQUEST['order'][0]['column'] : 1;
$orderColumn = isset($columns[$orderColumnIndex]) ? $columns[$orderColumnIndex] : 'customer_name';
$orderDir = isset($_REQUEST['order'][0]['dir']) ? strtolower($_REQUEST['order'][0]['dir']) : 'asc';

if (!in_array($orderDir, ['asc', 'desc'])) {
    $orderDir = 'asc';
}

usort($searchData, function($a, $b) use ($orderColumn, $orderDir) {
    $aNotesCount = isset($a['notes_count']) ? (int)$a['notes_count'] : 0;
    $bNotesCount = isset($b['notes_count']) ? (int)$b['notes_count'] : 0;

    // Always prioritize customers with notes first.
    if ($aNotesCount !== $bNotesCount) {
        return $bNotesCount - $aNotesCount;
    }

    if (!empty($orderColumn)) {
        $aValue = isset($a[$orderColumn]) ? (string)$a[$orderColumn] : '';
        $bValue = isset($b[$orderColumn]) ? (string)$b[$orderColumn] : '';

        $comparison = strcasecmp($aValue, $bValue);

        return ($orderDir === 'asc') ? $comparison : -$comparison;
    }

    return 0;
});

$start = max(0, isset($_REQUEST['start']) ? (int)$_REQUEST['start'] : 0);
$length = isset($_REQUEST['length']) ? (int)$_REQUEST['length'] : 10;

if ($length > 0) {
    $searchData = array_slice($searchData, $start, $length);
}

$data = [];

foreach ($searchData as $row) {
    $subArray = [];

    $customerId = (int)$row['customer_id'];

    $customerNameJs = json_encode(
        $row['customer_name'] ?: '',
        JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_TAG | JSON_HEX_AMP
    );

    $customerNumberJs = json_encode(
        $row['customer_no'] ?: '',
        JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_TAG | JSON_HEX_AMP
    );

    $notesCount = isset($row['notes_count']) ? (int)$row['notes_count'] : 0;

    // Column 0: Customer No.
    $subArray[] = htmlspecialchars($row['customer_no'] ?: '', ENT_QUOTES, 'UTF-8');

    // Column 1: Pharmacy Name.
    $subArray[] = '<button class="btn btn-sm" style="font-size: 12px" onclick="submitPaymentForm(' . $customerId . ')">' .
        htmlspecialchars($row['customer_name'] ?: '', ENT_QUOTES, 'UTF-8') .
    '</button>';

    // Column 2: DBA.
    $subArray[] = htmlspecialchars($row['dba'] ?: '', ENT_QUOTES, 'UTF-8');

    // Column 3: Account Owner / Sales Rep.
    $salesRep = htmlspecialchars($row['sales_rep'] ?: '', ENT_QUOTES, 'UTF-8');

    $subArray[] = '<input
        type="text"
        class="form-control form-control-sm sales-rep-input"
        data-customer-id="' . $customerId . '"
        value="' . $salesRep . '"
        placeholder="Account Owner..."
        style="min-width:0; border-radius:6px;"
        title="Press Enter to save"
    >';

    // Column 4: Direct Number.
    $subArray[] = htmlspecialchars($row['direct_number'] ?: '', ENT_QUOTES, 'UTF-8');

    // Column 5: Pharmacy Phone.
    $subArray[] = htmlspecialchars($row['customer_phone'] ?: '', ENT_QUOTES, 'UTF-8');

    // Column 6: Email.
    $subArray[] = htmlspecialchars($row['customer_email'] ?: '', ENT_QUOTES, 'UTF-8');

    // Column 7: Fax.
    $subArray[] = htmlspecialchars($row['customer_fax'] ?: '', ENT_QUOTES, 'UTF-8');

    // Column 8: Shipping Address.
    $subArray[] = htmlspecialchars($row['shipping_address'] ?: '', ENT_QUOTES, 'UTF-8');

    // Column 9: Billing Address.
    $subArray[] = htmlspecialchars($row['billing_address'] ?: '', ENT_QUOTES, 'UTF-8');

    // Column 10: Account Payable.
    $subArray[] = htmlspecialchars($row['acct_payable'] ?: '', ENT_QUOTES, 'UTF-8');

    // Column 11: Contact Person.
    $subArray[] = htmlspecialchars($row['customer_contact'] ?: '', ENT_QUOTES, 'UTF-8');

    // Column 12: Status.
    $status = $row['pharmacy_status'] ?: '';

    if ($status === 'ACTIVE') {
        $statusBadge = '<span class="badge bg-success">ACTIVE</span>';
    } elseif ($status === 'INACTIVE') {
        $statusBadge = '<span class="badge bg-secondary">INACTIVE</span>';
    } else {
        $statusBadge = htmlspecialchars($status, ENT_QUOTES, 'UTF-8');
    }

    $subArray[] = $statusBadge;

    // Column 13: Remarks / Buttons.
    $notesBadge = '';

    if ($notesCount > 0) {
        $notesBadge = '<span class="position-absolute top-0 start-100 translate-middle badge rounded-pill bg-danger" style="font-size: 0.65rem;">' .
            $notesCount .
        '</span>';
    }

    $buttons = '
        <div class="btn-group" role="group">
            <button class="btn btn-primary btn-sm position-relative" onclick=\'openCustomerNotesModal(' . $customerId . ', ' . $customerNameJs . ')\' title="Customer Notes">
                <i class="bi bi-chat-left-text"></i>
                ' . $notesBadge . '
            </button>

            <button class="btn btn-warning btn-sm" onclick=\'editPage(' . $customerId . ')\' title="Edit Customer">
                <i class="bi bi-pencil-fill"></i>
            </button>

            <button class="btn btn-danger btn-sm" onclick=\'deleteCustomer(' . $customerId . ', ' . $customerNameJs . ', ' . $customerNumberJs . ')\' title="Delete Customer">
                <i class="bi bi-trash-fill"></i>
            </button>
        </div>';

    $subArray[] = $buttons;

    $data[] = $subArray;
}

$response = [
    "draw" => intval($_REQUEST['draw'] ?? 1),
    "recordsTotal" => $totalData,
    "recordsFiltered" => $totalFiltered,
    "data" => $data
];

echo json_encode($response);

mysqli_close($conn);
?>