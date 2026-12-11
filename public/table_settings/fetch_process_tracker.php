<?php
require_once (is_file(dirname(__DIR__) . '/backend/bootstrap/app.php') ? dirname(__DIR__) . '/backend/bootstrap/app.php' : dirname(__DIR__, 2) . '/backend/bootstrap/app.php');
// fetch_process_tracker.php - COMPLETE BACKEND
ini_set('display_errors', 0);
error_reporting(0);

require_once MDASH_BACKEND_ROOT . '/access/auth_check.php';
require_once MDASH_BACKEND_ROOT . '/access/RoleGuard.php';
require_once MDASH_BACKEND_ROOT . '/access/CsrfGuard.php';

require_role(\Mdash\Access\RoleGuard::ALL_ROLES);

if (!(isset($_GET['export']) && $_GET['export'] === 'csv')) {
    header('Content-Type: application/json');
}
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verify_csrf_token();
}

include(MDASH_BACKEND_ROOT . '/database/connect.php');
require_once MDASH_BACKEND_ROOT . '/access/TextNormalizer.php';

$table = 'process_tracker';
$primaryKey = 'proc_trackerid';

// ✅ COLUMN MAPPING
$colMap = [
    'date'               => 'date',
    'ccdigit'            => 'ccdigit',
    'pharmacy_name'      => 'pharmacy_name',
    'inv_number'         => 'inv_number',
    'processed_amount'   => 'processed_amount',
    'authorization_form' => 'authorization_form',
    'trans_number'       => 'trans_number',
    'status'             => 'status',
    'email'              => 'email',
    'notes'              => 'notes',
    'id'                 => 'proc_trackerid'
];

$db_columns = [
    'proc_trackerid', 'customer_id', 'date', 'ccdigit', 'pharmacy_name', 
    'inv_number', 'processed_amount', 'authorization_form', 'trans_number', 
    'status', 'email', 'notes'
];

// ======================================================================
// 🔍 2. FILTERING LOGIC
// ======================================================================
$status_filter_sql = "";
$req_filter = $_REQUEST['filter_status'] ?? '';

if ($req_filter === 'pending') {
    $status_filter_sql = " AND (status = 'Pending' OR status = 'pending' OR status = '' OR status IS NULL) ";
} elseif ($req_filter === 'processed') {
    // Added: website order, website paid, paylink, paylink paid
    $status_filter_sql = " AND status IN ('Completed', 'Cancelled', 'PAID', 'DECLINED', 'WEBSITE', 'TO PROCESS', 'PAST DUE', 'WEBSITE ORDER', 'WEBSITE PAID', 'PAYLINK', 'PAYLINK PAID') ";
}

$start_date = trim((string)($_REQUEST['start_date'] ?? ''));
$end_date = trim((string)($_REQUEST['end_date'] ?? ''));
if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $start_date)) { $start_date = ''; }
if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $end_date)) { $end_date = ''; }
$date_filter_sql = "";

if ($start_date !== '' && $end_date !== '') {
    $date_filter_sql = " AND date BETWEEN '" . $start_date . "' AND '" . $end_date . "' ";
} elseif ($start_date !== '') {
    $date_filter_sql = " AND date >= '" . $start_date . "' ";
} elseif ($end_date !== '') {
    $date_filter_sql = " AND date <= '" . $end_date . "' ";
}

$final_filter_sql = $status_filter_sql . $date_filter_sql;

// ======================================================================
// ⚡ 3. HELPER ACTIONS
// ======================================================================

if (isset($_POST['action'])) {
    
    // [GET PHARMACIES] - STRICT (Active Only, normalized ALL CAPS)
    if ($_POST['action'] === 'get_pharmacies') {
        $stmt = $conn->prepare("
            SELECT DISTINCT UPPER(TRIM(customer_name)) as clean_name 
            FROM customer 
            WHERE (is_deleted = 0 OR is_deleted IS NULL) 
            AND customer_name IS NOT NULL 
            AND TRIM(customer_name) != ''
            ORDER BY clean_name ASC
        ");
        $stmt->execute();
        $res = $stmt->get_result();
        $data = [];
        while ($row = $res->fetch_assoc()) {
            $data[] = normalize_upper($row['clean_name']);
        }
        $data = array_values(array_unique(array_filter($data, function ($v) { return $v !== ''; })));
        echo json_encode(['success' => true, 'pharmacies' => $data]);
        exit;
    }

    // [GET UNPAID INVOICES] - FIXED & ROBUST
    if ($_POST['action'] === 'get_unpaid_invoices') {
        $name = trim($_POST['pharmacy_name'] ?? '');
        if (empty($name)) { echo json_encode(['success' => false, 'message' => 'Name required']); exit; }

        // STEP 1: Validate Customer is Active (Separate check avoids JOIN fail on collation)
        // We check if the name matches an ACTIVE customer (Case Insensitive)
        $checkStmt = $conn->prepare("SELECT customer_id FROM customer WHERE TRIM(LOWER(customer_name)) = TRIM(LOWER(?)) AND is_deleted = 0 LIMIT 1");
        $checkStmt->bind_param("s", $name);
        $checkStmt->execute();
        $checkStmt->store_result();
        
        // If no active customer found, return empty (don't show invoices for deleted customers)
        if ($checkStmt->num_rows === 0) {
            echo json_encode(['success' => true, 'invoices' => []]);
            exit;
        }
        $checkStmt->close();

        // STEP 2: Fetch Invoices from Tracker (Case Insensitive Match)
        // We removed the INNER JOIN here because we already validated the customer above.
        // This ensures that if the Invoice name is "PHARMACY A" and Customer is "Pharmacy A", it still works.
$stmt = $conn->prepare("
    SELECT inv_no, date, total_amount 
    FROM mgp_maintracker 
    WHERE TRIM(LOWER(account_name)) = TRIM(LOWER(?)) 
    AND (is_deleted = 0 OR is_deleted IS NULL)
    AND (
        payment_status IS NULL 
        OR TRIM(payment_status) = '' 
        OR payment_status NOT IN ('PAID', 'WEBSITE', 'WEBSITE PAID', 'WEBSITE ORDER', 'WEBSITE PAID', 'PAYLINK', 'PAYLINK PAID')
    ) 
    ORDER BY date DESC
");
        $stmt->bind_param("s", $name);
        $stmt->execute();
        $res = $stmt->get_result();
        $data = [];
        
        // Helper to track duplicates if tracker has dirty data
        $seenInvoices = []; 

        while ($row = $res->fetch_assoc()) {
            // Deduplicate by Invoice Number in PHP (Safer than GROUP BY for SQL Modes)
            if (in_array($row['inv_no'], $seenInvoices)) continue;
            $seenInvoices[] = $row['inv_no'];

            $cleanAmount = preg_replace('/[^0-9.]/', '', $row['total_amount']);
            $data[] = [
                'inv_no' => $row['inv_no'],
                'total_amount' => $cleanAmount,
                'formatted_amount' => number_format((float)$cleanAmount, 2)
            ];
        }
        echo json_encode(['success' => true, 'invoices' => $data]);
        exit;
    }

    // [FETCH SINGLE]
    if ($_POST['action'] === 'fetch_single') {
        $id = intval($_POST['id']);
        $stmt = $conn->prepare("SELECT * FROM $table WHERE $primaryKey = ?");
        $stmt->bind_param("i", $id);
        $stmt->execute();
        echo json_encode($stmt->get_result()->fetch_assoc() ?: []);
        exit;
    }

    // [DELETE]
    if ($_POST['action'] === 'delete') {
        $id = intval($_POST['id']);
        $stmt = $conn->prepare("DELETE FROM $table WHERE $primaryKey = ?");
        $stmt->bind_param("i", $id);
        echo json_encode(['success' => $stmt->execute()]);
        exit;
    }

// [SAVE ACTION - WITH DETAILED LOGGING]
    if ($_POST['action'] === 'save') {
        $id = isset($_POST['id']) && is_numeric($_POST['id']) ? intval($_POST['id']) : 0;
        $user_name = $_SESSION['full_name'] ?? $_SESSION['username'] ?? 'System';
        
        // Data from Form (normalized)
        $new = [
            'date'               => trim($_POST['date'] ?? ''),
            'ccdigit'            => normalize_upper($_POST['ccdigit'] ?? ''),
            'pharmacy_name'      => normalize_upper($_POST['pharmacy_name'] ?? ''),
            'inv_number'         => normalize_upper($_POST['inv_number'] ?? ''),
            'processed_amount'   => trim($_POST['processed_amount'] ?? ''),
            'authorization_form' => normalize_upper($_POST['authorization_form'] ?? ''),
            'trans_number'       => normalize_upper($_POST['trans_number'] ?? '0'),
            'status'             => trim($_POST['status'] ?? ''),
            'email'              => normalize_email($_POST['email'] ?? ''),
            'notes'              => normalize_note($_POST['notes'] ?? '')
        ];

        $description = "";

if ($id > 0) {
            // 1. Fetch current data BEFORE update
            $stmt_old = $conn->prepare("SELECT * FROM $table WHERE $primaryKey = ?");
            $stmt_old->bind_param("i", $id);
            $stmt_old->execute();
            $old = $stmt_old->get_result()->fetch_assoc();
            $stmt_old->close();

            $diffs = [];
            $labels = [
                'date' => 'Date', 
                'ccdigit' => 'CC Digits', 
                'pharmacy_name' => 'Pharmacy Name', 
                'inv_number' => 'Invoice Number', 
                'processed_amount' => 'Processed Amount', 
                'authorization_form' => 'Authorized By', 
                'trans_number' => 'Transaction Number', 
                'status' => 'Status', 
                'email' => 'Email Address', 
                'notes' => 'Notes'
            ];

            // 2. Compare fields and build the specific string format
            foreach ($new as $key => $new_val) {
                $old_val = $old[$key] ?? '';
                
                // Only log if values are actually different
                if (trim((string)$old_val) !== trim((string)$new_val)) {
                    // Make "blank" values readable
                    $old_display = ($old_val === '' || $old_val === null) ? 'N/A' : $old_val;
                    $new_display = ($new_val === '' || $new_val === null) ? 'N/A' : $new_val;
                    
                    // Format: "Notes from old value to new value"
                    $diffs[] = $labels[$key] . " from $old_display to $new_display";
                }
            }

            // 3. Construct Final Description
            $uName = strtoupper($user_name); // ERICA
            $pName = strtoupper($old['pharmacy_name']); // M & M PHARMACY

            if (!empty($diffs)) {
                // Result: ERICA updated M & M PHARMACY: Notes from X to Y, Status from A to B
                $description = "$uName updated $pName: " . implode(", ", $diffs);
            } else {
                $description = "$uName saved $pName without changes.";
            }
        } else {
            // Log for NEW records
            $uName = strtoupper($user_name);
            $pName = strtoupper($new['pharmacy_name']);
            $description = "$uName created record for $pName (Inv: " . $new['inv_number'] . ")";
        }

        // 3. Perform the actual Save/Update
$paid_statuses = ['PAID', 'PAID IN ONE UP', 'WEBSITE PAID', 'PAYLINK PAID', 'COMPLETED'];
$cancel_statuses = ['CANCELLED', 'CANCELED'];
$should_update_invoice = false;
$statusUpperNorm = strtoupper(trim((string)$new['status']));
if (in_array($statusUpperNorm, array_merge($paid_statuses, $cancel_statuses), true)) {
    $should_update_invoice = true;
    // Do NOT overwrite status — keep whatever the user selected
}

        // Get Customer ID (case-insensitive & trimmed match against active customers)
        $custId = null;
        $cs = $conn->prepare("SELECT customer_id FROM customer WHERE UPPER(TRIM(customer_name)) = ? AND (is_deleted = 0 OR is_deleted IS NULL) LIMIT 1");
        $cs->bind_param("s", $new['pharmacy_name']); $cs->execute(); 
        if ($r = $cs->get_result()->fetch_assoc()) $custId = $r['customer_id'];

        if ($id === 0) {
            $stmt = $conn->prepare("INSERT INTO $table (date, ccdigit, pharmacy_name, customer_id, inv_number, processed_amount, authorization_form, trans_number, status, email, notes) VALUES (?,?,?,?,?,?,?,?,?,?,?)");
            $stmt->bind_param("sssisssssss", $new['date'], $new['ccdigit'], $new['pharmacy_name'], $custId, $new['inv_number'], $new['processed_amount'], $new['authorization_form'], $new['trans_number'], $new['status'], $new['email'], $new['notes']);
        } else {
            $stmt = $conn->prepare("UPDATE $table SET date=?, ccdigit=?, pharmacy_name=?, customer_id=?, inv_number=?, processed_amount=?, authorization_form=?, trans_number=?, status=?, email=?, notes=? WHERE $primaryKey=?");
            $stmt->bind_param("sssisssssssi", $new['date'], $new['ccdigit'], $new['pharmacy_name'], $custId, $new['inv_number'], $new['processed_amount'], $new['authorization_form'], $new['trans_number'], $new['status'], $new['email'], $new['notes'], $id);
        }

        if ($stmt->execute()) {
            $final_id = ($id === 0) ? $conn->insert_id : $id;
            
            // 4. INSERT INTO LOGS
            $log_stmt = $conn->prepare("INSERT INTO process_tracker_logs (proc_trackerid, description) VALUES (?, ?)");
            $log_stmt->bind_param("is", $final_id, $description);
            $log_stmt->execute();

// ✅ INSERT INTO TRANSACTION TABLE (new records AND edits that become paid)
            $paid_statuses_for_trans = ['PAID', 'WEBSITE PAID', 'PAYLINK PAID'];
            $trans_no_clean = trim($new['trans_number']);

            // For EDIT: only insert if status is NEWLY changed to a paid status
            // For NEW: insert if status is paid and trans_number is valid
            $old_status_was_paid = isset($old) && in_array($old['status'] ?? '', $paid_statuses_for_trans);
            $new_status_is_paid  = in_array($new['status'], $paid_statuses_for_trans);
            $trans_no_valid      = !empty($trans_no_clean) && $trans_no_clean !== '0';

            $should_insert_trans = $new_status_is_paid && $trans_no_valid && !$old_status_was_paid;

            if ($should_insert_trans) {
                // ✅ Duplicate guard: don't insert if trans_no already exists in transaction table
                $dup_check = $conn->prepare("SELECT trans_id FROM transaction WHERE UPPER(TRIM(trans_no)) = ? LIMIT 1");
                $dup_check->bind_param("s", $trans_no_clean);
                $dup_check->execute();
                $dup_check->store_result();
                $already_exists = $dup_check->num_rows > 0;
                $dup_check->close();

                if (!$already_exists) {
                    $trans_user = normalize_upper($_SESSION['full_name'] ?? $_SESSION['username'] ?? 'System');
                    $trans_stmt = $conn->prepare("
                        INSERT INTO transaction 
                            (customer_id, trans_date, trans_invoice, trans_sales, trans_no, trans_status, trans_cc, trans_user, card_used, ar_comment)
                        VALUES 
                            (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
                    ");
                    $trans_stmt->bind_param(
                        "isssssssss",
                        $custId,                    // customer_id  → resolved from pharmacy_name lookup
                        $new['date'],               // trans_date   → Date field
                        $new['inv_number'],         // trans_invoice → Invoice Number field
                        $new['processed_amount'],   // trans_sales  → Processed Amount
                        $trans_no_clean,            // trans_no     → Transaction Number field
                        $new['status'],             // trans_status → Status field
                        $new['ccdigit'],            // trans_cc     → Last Four Digits field
                        $trans_user,                // trans_user   → logged-in session user
                        $new['authorization_form'], // card_used    → Authorized By field
                        $new['notes']               // ar_comment   → Notes field
                    );
                    $trans_stmt->execute();
                    $trans_stmt->close();
                }
            }

            // Handle Invoice status updates (Existing logic + OneUp ERP sync)
if ($should_update_invoice && !empty($new['inv_number'])) {
    $normProcInv = \Mdash\Services\ErpService::normalizeInvoiceNoKey($new['inv_number']);
    $rawProcInv = trim((string)$new['inv_number']);
    $bareProcInv = ltrim($rawProcInv, "# \t");
    $candList = array_values(array_unique(array_filter([$rawProcInv, $normProcInv, '#' . $normProcInv, $bareProcInv, '#' . $bareProcInv])));
    if (!empty($candList)) {
        $ph = implode(', ', array_fill(0, count($candList), '?'));
        $tStr = 's' . str_repeat('s', count($candList));
        $paramsList = array_merge([$new['status']], $candList);

        $upTracker = $conn->prepare("UPDATE mgp_maintracker SET payment_status = ? WHERE (is_deleted = 0 OR is_deleted IS NULL) AND TRIM(inv_no) IN ({$ph})");
        if ($upTracker) {
            $upTracker->bind_param($tStr, ...$paramsList);
            $upTracker->execute();
            $upTracker->close();
        }
        $upInvoice = $conn->prepare("UPDATE invoice SET status = ? WHERE is_deleted = 0 AND TRIM(invoice_no) IN ({$ph})");
        if ($upInvoice) {
            $upInvoice->bind_param($tStr, ...$paramsList);
            $upInvoice->execute();
            $upInvoice->close();
        }
    }
    try {
        \Mdash\Services\ErpService::syncInvoiceStatusFromTracker($conn, $new['inv_number'], $new['status'], (int)($custId ?? 0));
    } catch (\Throwable $e) {
        error_log('fetch_process_tracker ERP sync skipped: ' . $e->getMessage());
    }
}
            echo json_encode(['success' => true, 'message' => 'Saved and Logged successfully']);
        } else {
            echo json_encode(['success' => false, 'message' => $stmt->error]);
        }
        exit;
    }

    // [FETCH HISTORY ACTION]
    if ($_POST['action'] === 'fetch_history') {
        $id = intval($_POST['id']);
        $stmt = $conn->prepare("SELECT description, log_date FROM process_tracker_logs WHERE proc_trackerid = ? ORDER BY log_date DESC");
        $stmt->bind_param("i", $id);
        $stmt->execute();
        $res = $stmt->get_result();
        $history = [];
        while ($row = $res->fetch_assoc()) {
            $history[] = [
                'desc' => $row['description'],
                'date' => date('M d, Y h:i A', strtotime($row['log_date']))
            ];
        }
        echo json_encode(['success' => true, 'history' => $history]);
        exit;
    }

// [GET REGISTERED CARDS] - NEW ACTION
if ($_POST['action'] === 'get_pharmacy_cards') {
    $name = trim($_POST['pharmacy_name'] ?? '');
    
    // Find customer_id
    $stmt = $conn->prepare("SELECT customer_id FROM customer WHERE TRIM(LOWER(customer_name)) = TRIM(LOWER(?)) AND is_deleted = 0 LIMIT 1");
    $stmt->bind_param("s", $name);
    $stmt->execute();
    $res = $stmt->get_result();
    $cust = $res->fetch_assoc();

    if (!$cust) {
        echo json_encode(['success' => true, 'cards' => []]);
        exit;
    }

    // Fetch AVAILABLE payments
    $stmt = $conn->prepare("
        SELECT customer_cc_last4, customer_mop, card_name 
        FROM payment 
        WHERE customer_id = ? 
        AND customer_status = 'AVAILABLE'
    ");
    $stmt->bind_param("i", $cust['customer_id']);
    $stmt->execute();
    $res = $stmt->get_result();
    
    $cards = [];
    while ($row = $res->fetch_assoc()) {
        $cards[] = [
            'last4'     => $row['customer_cc_last4'],
            'mop'       => $row['customer_mop'],
            'card_name' => $row['card_name'] ?: 'Unnamed Card'
        ];
    }

    // Even if $cards is empty, success is true, length will be 0
    echo json_encode(['success' => true, 'cards' => $cards]);
    exit;
}
}

// ======================================================================
// 📊 4. DATATABLES FETCH & SEARCH
// ======================================================================

$sql_base = "SELECT " . implode(", ", $db_columns) . " FROM $table";
$sql_total = "SELECT COUNT($primaryKey) FROM $table";

if ($status_filter_sql) {
    $sql_total .= " WHERE 1=1 $status_filter_sql";
}

$where_sql = "";
$params = [];
$types = "";

if (!empty($_REQUEST['search']['value'])) {
    $val = $_REQUEST['search']['value'];
    $where_sql = " WHERE (
        pharmacy_name LIKE ? OR 
        inv_number LIKE ? OR 
        notes LIKE ? OR 
        status LIKE ? OR
        email LIKE ? OR
        ccdigit LIKE ? OR
        authorization_form LIKE ? OR
        trans_number LIKE ?
    )";
    $term = "%$val%";
    $params = [$term, $term, $term, $term, $term, $term, $term, $term];
    $types = "ssssssss";
}

if (isset($_REQUEST['columns']) && is_array($_REQUEST['columns'])) {
    foreach ($_REQUEST['columns'] as $col) {
        $searchVal = $col['search']['value'] ?? '';
        $dataKey = $col['data'] ?? ''; 
        if ($searchVal !== '' && isset($colMap[$dataKey])) {
            if ($where_sql === "") {
                $where_sql = " WHERE ";
            } else {
                $where_sql .= " AND ";
            }
            $dbField = $colMap[$dataKey];
            $where_sql .= "$dbField LIKE ? ";
            $params[] = "%$searchVal%";
            $types .= "s";
        }
    }
}

if ($where_sql) {
    if ($final_filter_sql) $where_sql .= $final_filter_sql;
} else {
    if ($final_filter_sql) $where_sql = " WHERE 1=1 $final_filter_sql";
}

$sql_final = $sql_base . $where_sql . " ORDER BY date DESC";

if (isset($_POST['start']) && $_POST['length'] != -1) {
    $sql_final .= " LIMIT " . intval($_POST['start']) . ", " . intval($_POST['length']);
}

if (isset($_GET['export']) && $_GET['export'] === 'csv') {
    $stmt = $conn->prepare($sql_final); 
    if (!empty($params)) {
        $stmt->bind_param($types, ...$params);
    }
    $stmt->execute();
    $res = $stmt->get_result();
    
    header('Content-Type: text/csv');
    header('Content-Disposition: attachment; filename="process_tracker_export.csv"');
    $out = fopen('php://output', 'w');
    fputcsv($out, array_keys($colMap));
    while ($r = $res->fetch_assoc()) {
        $csvRow = [];
        foreach ($colMap as $k => $v) $csvRow[] = $r[$v] ?? '';
        fputcsv($out, $csvRow);
    }
    fclose($out);
    exit;
}

$cStmt = $conn->prepare($sql_total);
$cStmt->execute();
$cStmt->bind_result($recordsTotal);
$cStmt->fetch();
$cStmt->close();

$countSql = "SELECT COUNT($primaryKey) FROM $table " . $where_sql;
$fStmt = $conn->prepare($countSql);
if (!empty($params)) {
    $fStmt->bind_param($types, ...$params);
}
$fStmt->execute();
$fStmt->bind_result($recordsFiltered);
$fStmt->fetch();
$fStmt->close();

$stmt = $conn->prepare($sql_final);
if (!empty($params)) {
    $stmt->bind_param($types, ...$params);
}
$stmt->execute();
$res = $stmt->get_result();
$data = [];

while ($row = $res->fetch_assoc()) {
    $row['id'] = $row['proc_trackerid'];
    $row['processed_amount'] = '$' . number_format((float)$row['processed_amount'], 2);
    
    if (empty($row['customer_id']) || $row['customer_id'] == 0) {
        $n = trim($row['pharmacy_name']);
        $find = $conn->prepare("SELECT customer_id FROM customer WHERE LOWER(TRIM(customer_name)) = LOWER(TRIM(?)) LIMIT 1");
        $find->bind_param("s", $n);
        $find->execute();
        if ($f = $find->get_result()->fetch_assoc()) {
            $row['customer_id'] = $f['customer_id'];
            $up = $conn->prepare("UPDATE process_tracker SET customer_id = ? WHERE proc_trackerid = ?");
            $up->bind_param("ii", $f['customer_id'], $row['id']); $up->execute(); $up->close();
        }
        $find->close();
    }
    
    $data[] = $row;
}

echo json_encode([
    "draw" => intval($_POST['draw'] ?? 0),
    "recordsTotal" => $recordsTotal,
    "recordsFiltered" => $recordsFiltered,
    "data" => $data
]);
?>