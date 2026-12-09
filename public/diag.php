<?php
// TEMPORARY deep diagnostic — delete after debugging.
// Run while logged in; exercises the same code paths as the failing endpoints.
error_reporting(E_ALL);
ini_set('display_errors', '1');
header('Content-Type: application/json; charset=UTF-8');

$out = ['php' => PHP_VERSION];
$bootstrap = null;
foreach ([
    __DIR__ . '/backend/bootstrap/app.php',
    dirname(__DIR__) . '/backend/bootstrap/app.php',
] as $p) {
    if (is_file($p)) { $bootstrap = $p; break; }
}
if ($bootstrap === null) {
    echo json_encode(['error' => 'bootstrap not found']);
    exit;
}
require_once $bootstrap;

// --- Session / auth (same as endpoints) ---
try {
    require_once MDASH_BACKEND_ROOT . '/access/auth_check.php';
    $out['auth'] = 'passed';
    $out['session_user'] = $_SESSION['username'] ?? null;
    $out['session_role'] = $_SESSION['user_type'] ?? null;
} catch (\Throwable $e) {
    $out['auth'] = 'FAIL: ' . get_class($e) . ': ' . $e->getMessage() . ' @ ' . $e->getFile() . ':' . $e->getLine();
    echo json_encode($out, JSON_PRETTY_PRINT);
    exit;
}

// --- DB ---
try {
    include(MDASH_BACKEND_ROOT . '/database/connect.php');
    $out['db'] = 'connected';
} catch (\Throwable $e) {
    $out['db'] = 'FAIL: ' . $e->getMessage();
    echo json_encode($out, JSON_PRETTY_PRINT);
    exit;
}

// --- add_user.php path: check user table + prepare statements ---
try {
    $cols = [];
    $colMeta = [];
    $res = $conn->query("SHOW COLUMNS FROM user");
    if ($res) {
        while ($r = $res->fetch_assoc()) {
            $cols[] = $r['Field'];
            $colMeta[$r['Field']] = ['type' => $r['Type'], 'null' => $r['Null'], 'default' => $r['Default']];
        }
        $res->free();
    }
    $out['user_table_columns'] = $cols;
    $out['user_table_meta'] = $colMeta;

    foreach ([
        'check_user' => "SELECT emp_id FROM user WHERE emp_user = ?",
        'check_email' => "SELECT emp_id FROM user WHERE LOWER(email) = ?",
        'insert' => "INSERT INTO user (emp_name, emp_user, email, emp_pass, emp_type, photo) VALUES (?, ?, ?, ?, ?, ?)",
        'log' => "INSERT INTO log_entries (date, description, log_type, username) VALUES (NOW(), ?, ?, ?)",
    ] as $label => $sql) {
        $stmt = @$conn->prepare($sql);
        $out['prepare'][$label] = $stmt ? 'ok' : ('FAIL: ' . $conn->error);
        if ($stmt) { $stmt->close(); }
    }
    $t = @$conn->query("SHOW TABLES LIKE 'log_entries'");
    $out['log_entries_table'] = ($t && $t->num_rows > 0) ? 'exists' : 'MISSING';
    if ($t) { $t->free(); }
} catch (\Throwable $e) {
    $out['add_user_checks'] = 'FAIL: ' . get_class($e) . ': ' . $e->getMessage();
}

// --- fetch_aging_report.php path ---
try {
    require_once MDASH_BACKEND_ROOT . '/services/AgingReportService.php';
    $out['aging_service'] = 'loaded';
} catch (\Throwable $e) {
    $out['aging_service'] = 'FAIL: ' . get_class($e) . ': ' . $e->getMessage() . ' @ ' . $e->getFile() . ':' . $e->getLine();
    echo json_encode($out, JSON_PRETTY_PRINT);
    exit;
}

try {
    agingSyncMysqlTimezone($conn);
    $out['sync_tz'] = 'ok';
    $today = agingGetToday();
    $month = agingParseMonth($_GET['month'] ?? null) ?? $today->format('Y-m');
    $out['month'] = $month;
    agingAutoClosePreviousMonthIfDue($conn);
    $out['auto_close'] = 'ok';
    $report = agingFetchMonthlyReportFromDb($conn, $month, $today, true);
    $out['fetch_report'] = 'ok, rows=' . count($report['rows'] ?? []);
} catch (\Throwable $e) {
    $out['fetch_report'] = 'FAIL: ' . get_class($e) . ': ' . $e->getMessage() . ' @ ' . $e->getFile() . ':' . $e->getLine();
}

// --- replicate the REST of the fetch_report action (post-fetch payload) ---
try {
    $report = agingFetchMonthlyReportFromDb($conn, $month, $today, true);

    $compactRows = array_map(static function ($row) {
        $row['future_invoice_count'] = count($row['future_invoices'] ?? []);
        unset($row['invoices'], $row['future_invoices'], $row['payments'], $row['credit_memos']);
        return $row;
    }, $report['rows']);

    $userRole = strtoupper((string)($_SESSION['user_type'] ?? ''));
    $canEditAccounting = in_array($userRole, ['ADMIN', 'ACCOUNTING'], true);
    $customersList = [];
    if ($canEditAccounting) {
        $hasTermsCols = agingCustomerHasTermsColumns($conn);
        $cSql = $hasTermsCols
            ? "SELECT customer_id, customer_name, payment_terms_label, payment_terms_days FROM customer WHERE (is_deleted = 0 OR is_deleted IS NULL) AND customer_name IS NOT NULL AND TRIM(customer_name) != '' ORDER BY customer_name ASC"
            : "SELECT customer_id, customer_name FROM customer WHERE (is_deleted = 0 OR is_deleted IS NULL) AND customer_name IS NOT NULL AND TRIM(customer_name) != '' ORDER BY customer_name ASC";
        if ($cRes = $conn->query($cSql)) {
            while ($cr = $cRes->fetch_assoc()) {
                $terms = agingNormalizeTerms($cr['payment_terms_label'] ?? null, $cr['payment_terms_days'] ?? null);
                $customersList[] = [
                    'customer_id'   => (int)$cr['customer_id'],
                    'customer_name' => agingNormalizePharmacyName($cr['customer_name']) ?: trim((string)$cr['customer_name']),
                    'terms_label'   => $terms['label'],
                    'terms_days'    => $terms['days'],
                    'terms_is_set'  => $terms['is_set'],
                ];
            }
            $cRes->free();
        } else {
            $out['customers_query_error'] = $conn->error;
        }
    }
    $out['customers_count'] = count($customersList);
    $out['available_months'] = count(agingListAvailableMonths($conn, $today));

    $payload = [
        'success'           => true,
        'month'             => $report['month'],
        'month_label'       => $report['month_label'],
        'as_of_date'        => $report['as_of_date'],
        'default_as_of_day' => $report['default_as_of_day'],
        'timezone'          => $report['timezone'],
        'period'            => $report['period'],
        'permissions'       => [],
        'rows'              => $compactRows,
        'grand_totals'      => $report['grand_totals'],
        'summary_report'    => $report['summary_report'],
        'needs_review'      => $report['needs_review'],
        'available_months'  => agingListAvailableMonths($conn, $today),
        'customers'         => $customersList,
    ];
    $json = json_encode($payload);
    $out['json_encode'] = $json === false ? ('FAIL: ' . json_last_error_msg()) : ('ok, ' . strlen($json) . ' bytes');
    $out['post_fetch_payload'] = 'ok';
} catch (\Throwable $e) {
    $out['post_fetch_payload'] = 'FAIL: ' . get_class($e) . ': ' . $e->getMessage() . ' @ ' . $e->getFile() . ':' . $e->getLine();
}

echo json_encode($out, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
