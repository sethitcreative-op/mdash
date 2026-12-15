<?php
require_once (is_file(dirname(__DIR__) . '/backend/bootstrap/app.php') ? dirname(__DIR__) . '/backend/bootstrap/app.php' : dirname(__DIR__, 2) . '/backend/bootstrap/app.php');
require_once MDASH_BACKEND_ROOT . '/access/auth_check.php';
require_once MDASH_BACKEND_ROOT . '/access/RoleGuard.php';
require_once MDASH_BACKEND_ROOT . '/access/CsrfGuard.php';
require_once MDASH_BACKEND_ROOT . '/access/UploadGuard.php';

require_role(\Mdash\Access\RoleGuard::ALL_ROLES);

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verify_csrf_token();
}

include(MDASH_BACKEND_ROOT . '/database/connect.php');
require_once MDASH_BACKEND_ROOT . '/services/AgingReportService.php';

agingSyncMysqlTimezone($conn);

$userRole = strtoupper((string)($_SESSION['user_type'] ?? ''));
$sessionFullName = (string)($_SESSION['full_name'] ?? '');
$sessionUsername = (string)($_SESSION['username'] ?? '');
$canEditAccounting = in_array($userRole, ['ADMIN', 'ACCOUNTING'], true);
if (function_exists('agingCanUserReopenMonth')) {
    $canReopenMonth = agingCanUserReopenMonth($userRole, $sessionFullName, $sessionUsername);
} else {
    $normFull = preg_replace('/\s+/', ' ', strtoupper(trim($sessionFullName)));
    $normUser = preg_replace('/\s+/', ' ', strtoupper(trim($sessionUsername)));
    $allowedLeads = ['ALY JAVIER', 'ANGEL RUIZ'];
    $canReopenMonth = ($userRole === 'ADMIN')
        || ($userRole === 'ACCOUNTING' && (in_array($normFull, $allowedLeads, true) || in_array($normUser, $allowedLeads, true)));
}
$canCloseMonth = function_exists('agingCanUserCloseMonth')
    ? agingCanUserCloseMonth($userRole, $sessionFullName, $sessionUsername)
    : $canReopenMonth;

$actor = [
    'id'       => (int)($_SESSION['user_id'] ?? 0),
    'name'     => (string)($_SESSION['full_name'] ?? $_SESSION['username'] ?? 'User'),
    'username' => $sessionUsername,
    'role'     => $userRole,
];

if (isset($_GET['export']) && in_array($_GET['export'], ['csv', 'summary_pdf'], true)) {
    $exportType = $_GET['export'];
    $today = agingGetToday();
    $rawDateFrom = trim((string)($_GET['date_from'] ?? ''));
    $rawDateTo = trim((string)($_GET['date_to'] ?? ''));
    $rawReportDate = trim((string)($_GET['report_date'] ?? ''));
    $customReportDate = null;
    $customRangeFrom = null;

    if ($rawDateFrom !== '' || $rawDateTo !== '') {
        $parsedFrom = agingParseDate($rawDateFrom);
        $parsedTo = agingParseDate($rawDateTo);
        if ($parsedFrom === null || $parsedTo === null) {
            http_response_code(400);
            exit('Invalid date range. Both From Date and To Date must be valid (YYYY-MM-DD).');
        }
        $customRangeFrom = $parsedFrom->format('Y-m-d');
        $customReportDate = $parsedTo->format('Y-m-d');
        if ($customRangeFrom > $customReportDate) {
            http_response_code(400);
            exit('From Date cannot be later than To Date.');
        }
        $month = $parsedTo->format('Y-m');
    } elseif ($rawReportDate !== '') {
        $parsedReportDate = agingParseDate($rawReportDate);
        if ($parsedReportDate === null) {
            http_response_code(400);
            exit('Invalid report date. Expected YYYY-MM-DD.');
        }
        $customReportDate = $parsedReportDate->format('Y-m-d');
        $month = $parsedReportDate->format('Y-m');
    } else {
        $month = agingParseMonth($_GET['month'] ?? null) ?? $today->format('Y-m');
    }

    agingAutoClosePreviousMonthIfDue($conn);
    $company = \Mdash\Services\CompanySettingsService::getSettings($conn);
    $companyName = trim((string)($company['company_name'] ?? '')) ?: 'Medical General Products, LLC';
    $companyTitleUpper = mb_strtoupper($companyName, 'UTF-8');
    $report = agingFetchMonthlyReportFromDb($conn, $month, $today, false, $customReportDate, $customRangeFrom);
    $filteredRows = agingFilterAndSortRows($report['rows'], $_GET);
    $totals = agingComputeGrandTotals($filteredRows);
    $summary = agingComputeSummaryReport($totals, $report['month'], $customRangeFrom, $customReportDate, $companyTitleUpper);

    if ($exportType === 'summary_pdf') {
        require_once MDASH_BACKEND_ROOT . '/services/AgingPdfService.php';

        $filterNotes = agingDescribeActiveFilters($_GET);
        $totalRowCount = count($report['rows']);
        $filteredRowCount = count($filteredRows);
        $pdfBytes = agingBuildSummaryReportPdf($report, $summary, [
            'total_rows'    => $totalRowCount,
            'filtered_rows' => $filteredRowCount,
            'is_filtered'   => (!empty($filterNotes) || $filteredRowCount < $totalRowCount),
            'filter_notes'  => $filterNotes,
            'custom_date'   => $customReportDate ?? '',
            'date_from'     => $customRangeFrom ?? '',
            'date_to'       => ($customRangeFrom !== null ? ($customReportDate ?? '') : ''),
            'exported_by'   => $actor['name'],
            'company_name'  => $companyName,
            'website_name'  => (string)($company['website_name'] ?? 'MDash Portal'),
            'logo_path'     => \Mdash\Services\CompanySettingsService::getLogoFilePath($conn),
        ]);

        while (ob_get_level() > 0) {
            ob_end_clean();
        }

        if ($customRangeFrom !== null && $customReportDate !== null) {
            $filename = 'aging_summary_report_' . $customRangeFrom . '_to_' . $customReportDate . '.pdf';
        } elseif ($customReportDate !== null) {
            $filename = 'aging_summary_report_as_of_' . $customReportDate . '.pdf';
        } else {
            $filename = 'aging_summary_report_' . $report['month'] . '.pdf';
        }
        $disposition = (($_GET['mode'] ?? 'download') === 'preview') ? 'inline' : 'attachment';

        header('Content-Type: application/pdf');
        header('Content-Disposition: ' . $disposition . '; filename="' . $filename . '"');
        header('Content-Length: ' . strlen($pdfBytes));
        header('X-Content-Type-Options: nosniff');
        header('Cache-Control: private, no-cache, no-store, must-revalidate');
        header('Pragma: no-cache');
        header('Expires: 0');

        echo $pdfBytes;
        $conn->close();
        exit;
    }

    $filename = 'aging_report_' . $report['month'] . '.csv';
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="' . $filename . '"');
    header('Pragma: no-cache');
    header('Expires: 0');

    $out = fopen('php://output', 'w');
    fwrite($out, "\xEF\xBB\xBF");

    $fmt = static function ($amount, bool $blankIfZero = false): string {
        $num = (float)$amount;
        if ($blankIfZero && abs($num) < 0.005) {
            return '';
        }
        return ($num < -0.004 ? '-$' : '$') . number_format(abs($num), 2);
    };

    fputcsv($out, [$companyTitleUpper . ' - ACCOUNTS RECEIVABLE / COLLECTION']);
    fputcsv($out, [
        $report['month_label'],
        'As of: ' . $report['as_of_date'] . ' (America/New_York)',
        'Status: ' . strtoupper((string)($report['period']['status'] ?? 'open')),
    ]);
    fputcsv($out, []);

    fputcsv($out, [
        'Pharmacy',
        'Current',
        '1-10',
        '11-30',
        '31-60',
        '61-90',
        '90+',
        'Total Due',
        'Collected',
        'Balance'
    ]);

    foreach ($filteredRows as $row) {
        fputcsv($out, [
            $row['pharmacy_name'],
            $fmt($row['current'], true),
            $fmt($row['1_10'], true),
            $fmt($row['11_30'], true),
            $fmt($row['31_60'], true),
            $fmt($row['61_90'], true),
            $fmt($row['90_plus'], true),
            $fmt($row['total_due'], false),
            $fmt($row['collected'], false),
            $fmt($row['balance'], false)
        ]);
    }

    fputcsv($out, [
        'GRAND TOTAL',
        $fmt($totals['current'], false),
        $fmt($totals['1_10'], false),
        $fmt($totals['11_30'], false),
        $fmt($totals['31_60'], false),
        $fmt($totals['61_90'], false),
        $fmt($totals['90_plus'], false),
        $fmt($totals['total_due'], false),
        $fmt($totals['collected'], false),
        $fmt($totals['balance'], false)
    ]);

    fputcsv($out, []);
    fputcsv($out, [$summary['company_title'] . ' - SUMMARY REPORT']);
    fputcsv($out, ['', 'Amount', '']);
    fputcsv($out, ['Current', $fmt($summary['current'], false), '']);
    fputcsv($out, ['1-30', $fmt($summary['days_1_30'], false), '']);
    fputcsv($out, ['30 +', $fmt($summary['days_30_plus'], false), '']);
    fputcsv($out, [$summary['total_ar_label'], $fmt($summary['total_ar'], false), '']);
    fputcsv($out, ['Collections', $fmt($summary['collections'], false), number_format($summary['collection_rate_pct'], 2) . '%']);
    fputcsv($out, ['AR Balance', $fmt($summary['ar_balance'], false), '']);

    fclose($out);
    $conn->close();
    exit;
}

$action = trim((string)($_REQUEST['action'] ?? 'fetch_report'));

function agingServeSafeDirectoryFile(mysqli $conn, string $baseSubdir, string $rawFile, string $mode, string $notFoundMsg): void
{
    $cleanRaw = str_replace('\\', '/', $rawFile);
    $fileName = basename($cleanRaw);
    $cleanMode = ($mode === 'download') ? 'download' : 'preview';

    if (
        $fileName === '' ||
        $fileName === '.' ||
        $fileName === '..' ||
        strpos($rawFile, '..') !== false ||
        strpos($fileName, "\0") !== false
    ) {
        http_response_code(400);
        exit('Invalid file requested.');
    }

    $cleanSub = trim(str_replace('\\', '/', $baseSubdir), '/');
    $storageMap = [
        'invoices'                 => ['invoices', ['uploads/invoices', 'uploads', 'invoices']],
        'uploads/credit_memos'     => ['credit_memos', ['uploads/credit_memos', 'credit_memos']],
        'uploads/incident_reports' => ['incident_reports', ['uploads/incident_reports', 'incident_reports']],
    ];
    [$primarySubDir, $legacyDirs] = $storageMap[$cleanSub] ?? [$cleanSub, [$cleanSub]];
    $resolvedPath = mdash_resolve_storage_file($primarySubDir, $fileName, $legacyDirs);

    if ($resolvedPath === null) {
        http_response_code(404);
        exit($notFoundMsg);
    }

    $conn->close();
    mdash_stream_safe_file($resolvedPath, basename($resolvedPath), $cleanMode !== 'download');
    exit;
}

if ($action === 'invoice_file') {
    agingServeSafeDirectoryFile(
        $conn,
        'invoices',
        trim((string)($_GET['file'] ?? '')),
        (string)($_GET['mode'] ?? 'preview'),
        'Invoice file not found.'
    );
}

if ($action === 'credit_memo_file') {
    agingServeSafeDirectoryFile(
        $conn,
        'uploads/credit_memos',
        trim((string)($_GET['file'] ?? '')),
        (string)($_GET['mode'] ?? 'preview'),
        'Credit memo file not found.'
    );
}

if ($action === 'incident_report_file') {
    agingServeSafeDirectoryFile(
        $conn,
        'uploads/incident_reports',
        trim((string)($_GET['file'] ?? '')),
        (string)($_GET['mode'] ?? 'preview'),
        'Supporting document not found.'
    );
}

header('Content-Type: application/json; charset=utf-8');

try {
    if ($action === 'fetch_report') {
        $today = agingGetToday();
        $month = agingParseMonth($_REQUEST['month'] ?? null) ?? $today->format('Y-m');
        agingAutoClosePreviousMonthIfDue($conn);
        $report = agingFetchMonthlyReportFromDb($conn, $month, $today, true);
        $company = \Mdash\Services\CompanySettingsService::getSettings($conn);
        $companyTitleUpper = mb_strtoupper(trim((string)($company['company_name'] ?? '')) ?: 'MEDICAL GENERAL PRODUCTS', 'UTF-8');
        if (isset($report['summary_report']) && is_array($report['summary_report'])) {
            $report['summary_report']['company_title'] = $companyTitleUpper;
        }

        $compactRows = array_map(static function ($row) {
            $row['future_invoice_count'] = count($row['future_invoices'] ?? []);
            unset($row['invoices'], $row['future_invoices'], $row['payments'], $row['credit_memos']);
            return $row;
        }, $report['rows']);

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
            }
        }

        echo json_encode([
            'success'           => true,
            'month'             => $report['month'],
            'month_label'       => $report['month_label'],
            'as_of_date'        => $report['as_of_date'],
            'default_as_of_day' => $report['default_as_of_day'],
            'timezone'          => $report['timezone'],
            'period'            => $report['period'],
            'permissions'       => [
                'can_resolve_review'    => $canEditAccounting,
                'can_edit_terms'        => $canEditAccounting,
                'can_override_due_date' => $canEditAccounting,
                'can_edit_as_of'        => $canEditAccounting,
                'can_close_month'       => $canCloseMonth,
                'can_reopen_month'      => $canReopenMonth,
            ],
            'rows'              => $compactRows,
            'grand_totals'      => $report['grand_totals'],
            'summary_report'    => $report['summary_report'],
            'needs_review'      => $report['needs_review'],
            'available_months'  => agingListAvailableMonths($conn, $today),
            'customers'         => $customersList,
        ]);
        $conn->close();
        exit;
    }

    if ($action === 'fetch_summary_preview') {
        $today = agingGetToday();
        $rawDateFrom = trim((string)($_REQUEST['date_from'] ?? ''));
        $rawDateTo = trim((string)($_REQUEST['date_to'] ?? ''));
        $rawReportDate = trim((string)($_REQUEST['report_date'] ?? ''));
        $customReportDate = null;
        $customRangeFrom = null;

        if ($rawDateFrom !== '' || $rawDateTo !== '') {
            $parsedFrom = agingParseDate($rawDateFrom);
            $parsedTo = agingParseDate($rawDateTo);
            if ($parsedFrom === null || $parsedTo === null) {
                http_response_code(400);
                echo json_encode(['success' => false, 'message' => 'Please enter valid From and To dates (YYYY-MM-DD).']);
                $conn->close();
                exit;
            }
            $customRangeFrom = $parsedFrom->format('Y-m-d');
            $customReportDate = $parsedTo->format('Y-m-d');
            if ($customRangeFrom > $customReportDate) {
                http_response_code(400);
                echo json_encode(['success' => false, 'message' => 'From Date cannot be later than To Date.']);
                $conn->close();
                exit;
            }
            $month = $parsedTo->format('Y-m');
        } elseif ($rawReportDate !== '') {
            $parsedReportDate = agingParseDate($rawReportDate);
            if ($parsedReportDate === null) {
                http_response_code(400);
                echo json_encode(['success' => false, 'message' => 'Please enter a valid date (YYYY-MM-DD).']);
                $conn->close();
                exit;
            }
            $customReportDate = $parsedReportDate->format('Y-m-d');
            $month = $parsedReportDate->format('Y-m');
        } else {
            $month = agingParseMonth($_REQUEST['month'] ?? null) ?? $today->format('Y-m');
        }

        agingAutoClosePreviousMonthIfDue($conn);
        $report = agingFetchMonthlyReportFromDb($conn, $month, $today, false, $customReportDate, $customRangeFrom);
        $filteredRows = agingFilterAndSortRows($report['rows'], $_REQUEST);
        $totals = agingComputeGrandTotals($filteredRows);
        $company = \Mdash\Services\CompanySettingsService::getSettings($conn);
        $companyTitleUpper = mb_strtoupper(trim((string)($company['company_name'] ?? '')) ?: 'MEDICAL GENERAL PRODUCTS', 'UTF-8');
        $summary = agingComputeSummaryReport($totals, $report['month'], $customRangeFrom, $customReportDate, $companyTitleUpper);

        echo json_encode([
            'success'        => true,
            'month'          => $report['month'],
            'month_label'    => $report['month_label'],
            'as_of_date'     => $report['as_of_date'],
            'is_custom_date' => ($customReportDate !== null),
            'custom_date'    => $customReportDate,
            'date_from'      => $customRangeFrom,
            'date_to'        => ($customRangeFrom !== null ? $customReportDate : null),
            'period_status'  => (string)($report['period']['status'] ?? 'open'),
            'total_rows'     => count($report['rows']),
            'filtered_rows'  => count($filteredRows),
            'summary_report' => $summary,
        ]);
        $conn->close();
        exit;
    }

    if ($action === 'fetch_pharmacy_details') {
        $rawKey = trim((string)($_REQUEST['pharmacy_key'] ?? ''));
        $targetKey = agingNormalizePharmacyName($rawKey);
        if ($targetKey === '') {
            http_response_code(400);
            echo json_encode(['success' => false, 'message' => 'Pharmacy key is required.']);
            $conn->close();
            exit;
        }

        $today = agingGetToday();
        $month = agingParseMonth($_REQUEST['month'] ?? null) ?? $today->format('Y-m');
        $report = agingFetchMonthlyReportFromDb($conn, $month, $today);

        $matched = null;
        foreach ($report['rows'] as $row) {
            if ($row['pharmacy_key'] === $targetKey) {
                $matched = $row;
                break;
            }
        }

        if ($matched === null) {
            http_response_code(404);
            echo json_encode(['success' => false, 'message' => 'Pharmacy not found in this period.']);
            $conn->close();
            exit;
        }

        echo json_encode([
            'success'     => true,
            'month'       => $report['month'],
            'month_label' => $report['month_label'],
            'as_of_date'  => $report['as_of_date'],
            'today_date'  => $today->format('Y-m-d'),
            'period'      => $report['period'],
            'pharmacy'    => $matched,
        ]);
        $conn->close();
        exit;
    }

    if ($action === 'resolve_review') {
        if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
            http_response_code(405);
            echo json_encode(['success' => false, 'message' => 'POST method required.']);
            $conn->close();
            exit;
        }

        if (!$canEditAccounting) {
            http_response_code(403);
            echo json_encode(['success' => false, 'message' => 'Access denied. Only Admin and Accounting can resolve review items.']);
            $conn->close();
            exit;
        }

        $trackerId   = (int)($_POST['mgptracker_id'] ?? 0);
        $customerId  = (int)($_POST['customer_id'] ?? 0);
        $accountName = trim((string)($_POST['account_name'] ?? ''));
        $invNo       = trim((string)($_POST['inv_no'] ?? ''));
        $dateStr     = trim((string)($_POST['date'] ?? ''));
        $amountRaw   = str_replace([',', '$', ' '], '', trim((string)($_POST['total_amount'] ?? '')));
        $amount      = is_numeric($amountRaw) ? round((float)$amountRaw, 2) : 0.0;
        $hasNotesArg = array_key_exists('notes', $_POST);
        $notesInput  = $hasNotesArg ? mb_substr(trim((string)($_POST['notes'] ?? '')), 0, 255) : null;
        $hasStatusArg = array_key_exists('payment_status', $_POST);
        $statusInput = $hasStatusArg ? mb_substr(strtoupper(trim((string)($_POST['payment_status'] ?? ''))), 0, 255) : null;

        if ($trackerId <= 0) {
            http_response_code(400);
            echo json_encode(['success' => false, 'message' => 'Invalid tracker record ID.']);
            $conn->close();
            exit;
        }

        $parsedDate = agingParseDate($dateStr);
        if ($parsedDate === null) {
            http_response_code(400);
            echo json_encode(['success' => false, 'message' => 'Please enter a valid invoice date (YYYY-MM-DD).']);
            $conn->close();
            exit;
        }

        if ($amount <= 0.0) {
            http_response_code(400);
            echo json_encode(['success' => false, 'message' => 'Invoice amount must be greater than $0.00.']);
            $conn->close();
            exit;
        }

        $normInvNo = agingNormalizeInvoiceNo($invNo);
        if ($normInvNo === '') {
            http_response_code(400);
            echo json_encode(['success' => false, 'message' => 'Please enter a valid invoice number (cannot be PENDING).']);
            $conn->close();
            exit;
        }

        $hasTermsColsOrig = agingTrackerHasTermsColumns($conn);
        $origCols = $hasTermsColsOrig
            ? 'mgptracker_id, customerID, account_name, inv_no, date, total_amount, payment_status, notes, terms_days_applied, terms_label_applied, due_date'
            : 'mgptracker_id, customerID, account_name, inv_no, date, total_amount, payment_status, notes';
        $stmtOrig = $conn->prepare("
            SELECT {$origCols}
            FROM mgp_maintracker
            WHERE mgptracker_id = ?
              AND (is_deleted = 0 OR is_deleted IS NULL)
            LIMIT 1
        ");
        $stmtOrig->bind_param('i', $trackerId);
        $stmtOrig->execute();
        $origRow = $stmtOrig->get_result()->fetch_assoc();
        $stmtOrig->close();

        if (!$origRow) {
            http_response_code(404);
            echo json_encode(['success' => false, 'message' => 'Invoice record not found.']);
            $conn->close();
            exit;
        }

        $hasCustTermsCols = agingCustomerHasTermsColumns($conn);
        $custTermsLabel = null;
        $custTermsDays = null;

        if ($customerId > 0) {
            $cSel = $hasCustTermsCols
                ? 'customer_name, payment_terms_label, payment_terms_days'
                : 'customer_name';
            $stmtCust = $conn->prepare("
                SELECT {$cSel}
                FROM customer
                WHERE customer_id = ?
                  AND (is_deleted = 0 OR is_deleted IS NULL)
                LIMIT 1
            ");
            $stmtCust->bind_param('i', $customerId);
            $stmtCust->execute();
            $custRow = $stmtCust->get_result()->fetch_assoc();
            $stmtCust->close();

            if ($custRow) {
                $accountName = trim((string)$custRow['customer_name']);
                $custTermsLabel = $custRow['payment_terms_label'] ?? null;
                $custTermsDays = $custRow['payment_terms_days'] ?? null;
            } else {
                $customerId = 0;
            }
        }

        $normPharm = agingNormalizePharmacyName($accountName);
        if ($normPharm === '') {
            http_response_code(400);
            echo json_encode(['success' => false, 'message' => 'Please select or enter a valid pharmacy name.']);
            $conn->close();
            exit;
        }

        if ($customerId <= 0) {
            $cSelAll = $hasCustTermsCols
                ? 'customer_id, customer_name, payment_terms_label, payment_terms_days'
                : 'customer_id, customer_name';
            if ($cRes = $conn->query("SELECT {$cSelAll} FROM customer WHERE is_deleted = 0 OR is_deleted IS NULL")) {
                while ($cr = $cRes->fetch_assoc()) {
                    if (agingNormalizePharmacyName($cr['customer_name'] ?? '') === $normPharm) {
                        $customerId = (int)$cr['customer_id'];
                        $accountName = trim((string)$cr['customer_name']);
                        $custTermsLabel = $cr['payment_terms_label'] ?? null;
                        $custTermsDays = $cr['payment_terms_days'] ?? null;
                        break;
                    }
                }
                $cRes->free();
            }
        }

        $dup = agingFindDuplicateInvoice($conn, $customerId, $accountName, $normInvNo, $trackerId);
        if ($dup !== null) {
            http_response_code(409);
            echo json_encode([
                'success' => false,
                'message' => "Invoice already exists: {$normInvNo} for {$normPharm} (Tracker ID #{$dup['mgptracker_id']})."
            ]);
            $conn->close();
            exit;
        }

        $termsInfo = agingNormalizeTerms($custTermsLabel, $custTermsDays);
        $termsDaysApplied = (int)$termsInfo['days'];
        $termsLabelApplied = (string)$termsInfo['label'];
        $cleanDate = $parsedDate->format('Y-m-d');
        $dueDate = agingComputeDueDate($cleanDate, $termsDaysApplied);
        $cleanAccountName = mb_substr($accountName, 0, 255);
        $cleanInvNo = mb_substr($normInvNo, 0, 255);
        $finalNotes = $hasNotesArg ? (string)$notesInput : (string)($origRow['notes'] ?? '');
        $finalPayStatus = ($hasStatusArg && $statusInput !== null) ? $statusInput : (string)($origRow['payment_status'] ?? '');

        $origCustId = (int)($origRow['customerID'] ?? 0);
        $origDateObj = agingParseDate($origRow['date'] ?? null);
        $origDateNorm = $origDateObj ? $origDateObj->format('Y-m-d') : null;
        $origDueObj = $hasTermsColsOrig ? agingParseDate($origRow['due_date'] ?? null) : null;
        $shouldRecomputeTerms = ($origCustId <= 0)
            || ($origCustId !== $customerId)
            || ($origDateNorm !== $cleanDate)
            || ($origDueObj === null)
            || !isset($origRow['terms_days_applied'])
            || $origRow['terms_days_applied'] === null
            || $origRow['terms_days_applied'] === '';

        $effectiveTermsDays = $shouldRecomputeTerms ? $termsDaysApplied : (int)$origRow['terms_days_applied'];
        $effectiveTermsLabel = $shouldRecomputeTerms
            ? $termsLabelApplied
            : ((string)($origRow['terms_label_applied'] ?? '') !== '' ? (string)$origRow['terms_label_applied'] : $termsLabelApplied);
        $effectiveDueDate = $shouldRecomputeTerms
            ? $dueDate
            : ($origDueObj ? $origDueObj->format('Y-m-d') : $dueDate);

        $hasReviewCols = agingTrackerHasReviewColumns($conn);
        $hasTermsCols = agingTrackerHasTermsColumns($conn);

        if ($hasReviewCols && $hasTermsCols) {
            $stmtUpd = $conn->prepare("
                UPDATE mgp_maintracker
                SET customerID = ?, account_name = ?, inv_no = ?, date = ?, total_amount = ?,
                    payment_status = ?, notes = ?,
                    needs_review = 0, review_reason = NULL,
                    terms_days_applied = ?,
                    terms_label_applied = ?,
                    due_date = ?
                WHERE mgptracker_id = ?
            ");
            $stmtUpd->bind_param(
                'isssdssissi',
                $customerId,
                $cleanAccountName,
                $cleanInvNo,
                $cleanDate,
                $amount,
                $finalPayStatus,
                $finalNotes,
                $effectiveTermsDays,
                $effectiveTermsLabel,
                $effectiveDueDate,
                $trackerId
            );
        } elseif ($hasReviewCols) {
            $stmtUpd = $conn->prepare("
                UPDATE mgp_maintracker
                SET customerID = ?, account_name = ?, inv_no = ?, date = ?, total_amount = ?,
                    payment_status = ?, notes = ?, needs_review = 0, review_reason = NULL
                WHERE mgptracker_id = ?
            ");
            $stmtUpd->bind_param('isssdssi', $customerId, $cleanAccountName, $cleanInvNo, $cleanDate, $amount, $finalPayStatus, $finalNotes, $trackerId);
        } else {
            $stmtUpd = $conn->prepare("
                UPDATE mgp_maintracker
                SET customerID = ?, account_name = ?, inv_no = ?, date = ?, total_amount = ?,
                    payment_status = ?, notes = ?
                WHERE mgptracker_id = ?
            ");
            $stmtUpd->bind_param('isssdssi', $customerId, $cleanAccountName, $cleanInvNo, $cleanDate, $amount, $finalPayStatus, $finalNotes, $trackerId);
        }

        if (!$stmtUpd->execute()) {
            throw new Exception('Failed to update tracker record: ' . $stmtUpd->error);
        }
        $stmtUpd->close();

        $origInvNo = (string)($origRow['inv_no'] ?? '');
        if ($origCustId > 0 && agingNormalizeInvoiceNo($origInvNo) !== '') {
            if ($stmtInvUpd = $conn->prepare("UPDATE invoice SET customerID = ?, invoice_no = ? WHERE customerID = ? AND invoice_no = ?")) {
                $stmtInvUpd->bind_param('isis', $customerId, $cleanInvNo, $origCustId, $origInvNo);
                @$stmtInvUpd->execute();
                $stmtInvUpd->close();
            }
        } elseif ($origCustId > 0 && $origInvNo !== '') {
            if ($stmtInvUpd = $conn->prepare("UPDATE invoice SET customerID = ?, invoice_no = ? WHERE customerID = ? AND invoice_no = ? ORDER BY invoice_id DESC LIMIT 1")) {
                $stmtInvUpd->bind_param('isis', $customerId, $cleanInvNo, $origCustId, $origInvNo);
                @$stmtInvUpd->execute();
                $stmtInvUpd->close();
            }
        }

        try {
            if (class_exists('\Mdash\Services\InvoiceSyncService')) {
                \Mdash\Services\InvoiceSyncService::syncTrackerRowToErp($conn, $trackerId);
            }
        } catch (Throwable $syncEx) {
            error_log('Aging resolve_review ERP sync notice: ' . $syncEx->getMessage());
        }

        $prepaymentsApplied = [];
        if ($effectiveDueDate !== null) {
            $prepaymentsApplied = agingAutoApplyPrepaymentsForInvoice($conn, $trackerId, $customerId, $cleanAccountName, $cleanInvNo, $cleanDate, $effectiveDueDate);
        }

        $entryMonth = $effectiveDueDate ? substr($effectiveDueDate, 0, 7) : null;
        $entryMonthLabel = $entryMonth ? agingFormatMonthLabel($entryMonth) : null;

        agingWriteAuditLog(
            $conn,
            'resolve_review',
            'mgp_maintracker',
            $trackerId,
            $entryMonth,
            $actor,
            'Resolved Needs Review invoice',
            json_encode($origRow),
            "{$cleanInvNo} ({$cleanDate}, due {$effectiveDueDate}, \$" . number_format($amount, 2) . ")",
            "{$actor['name']} resolved Aging Report review item #{$trackerId}: {$normPharm} ({$cleanInvNo}, {$cleanDate}, due {$effectiveDueDate}, \$" . number_format($amount, 2) . ")"
        );

        $resolvedDetails = [
            'mgptracker_id'             => $trackerId,
            'customer_id'               => $customerId,
            'pharmacy_name'             => $normPharm,
            'inv_no'                    => $cleanInvNo,
            'date'                      => $cleanDate,
            'due_date'                  => $effectiveDueDate,
            'terms_label'               => $effectiveTermsLabel,
            'terms_days'                => $effectiveTermsDays,
            'amount'                    => $amount,
            'entry_month'               => $entryMonth,
            'entry_month_label'         => $entryMonthLabel,
            'prepayments_applied_count' => count($prepaymentsApplied),
        ];

        $notificationsSent = 0;
        try {
            if (function_exists('agingSendReviewResolvedNotifications')) {
                $notificationsSent = agingSendReviewResolvedNotifications($conn, $resolvedDetails, $actor);
            } elseif (agingHasTable($conn, 'notifications') && agingHasTable($conn, 'user')) {
                $actorId = (int)($actor['id'] ?? 0);
                $actorName = mb_substr(trim((string)($actor['name'] ?? 'Accounting')) ?: 'Accounting', 0, 255);
                $notifType = 'aging_review_resolved';
                $notifTitle = 'Unreadable Upload Fixed (Aging Report)';
                $movedTargetNotif = $entryMonthLabel ? "{$entryMonthLabel} Aging Report" : 'Aging Report';
                $notifMsg = mb_substr(
                    "{$actorName} fixed unreadable upload #{$trackerId}: {$normPharm} ({$cleanInvNo}, {$cleanDate}, due {$effectiveDueDate}, \$" . number_format($amount, 2) . ") -> {$movedTargetNotif}.",
                    0,
                    255
                );
                $querySuffix = $entryMonth ? ('?month=' . rawurlencode($entryMonth)) : '';
                $userStmt = $actorId > 0
                    ? $conn->prepare("SELECT emp_id, emp_type FROM user WHERE UPPER(TRIM(emp_type)) IN ('ADMIN', 'ACCOUNTING') AND emp_id != ?")
                    : $conn->prepare("SELECT emp_id, emp_type FROM user WHERE UPPER(TRIM(emp_type)) IN ('ADMIN', 'ACCOUNTING')");
                if ($userStmt) {
                    if ($actorId > 0) {
                        $userStmt->bind_param('i', $actorId);
                    }
                    if ($userStmt->execute()) {
                        $uRes = $userStmt->get_result();
                        $insNotif = $conn->prepare("INSERT INTO notifications (user_id, type, title, message, link, created_by, date, is_read) VALUES (?, ?, ?, ?, ?, ?, UTC_TIMESTAMP(), 0)");
                        if ($insNotif) {
                            while ($uRow = $uRes->fetch_assoc()) {
                                $recId = (int)($uRow['emp_id'] ?? 0);
                                if ($recId <= 0) {
                                    continue;
                                }
                                $recRole = strtoupper(trim((string)($uRow['emp_type'] ?? '')));
                                $recLink = ($recRole === 'ADMIN' ? '/access/admin/aging_report.php' : '/access/receivable/aging_report.php') . $querySuffix;
                                $insNotif->bind_param('isssss', $recId, $notifType, $notifTitle, $notifMsg, $recLink, $actorName);
                                if (@$insNotif->execute()) {
                                    $notificationsSent++;
                                }
                            }
                            $insNotif->close();
                        }
                    }
                    $userStmt->close();
                }
            }
        } catch (Throwable $notifEx) {
            error_log('Aging review resolved notification error: ' . $notifEx->getMessage());
        }

        $movedTarget = $entryMonthLabel ? "{$entryMonthLabel} Aging Report" : 'Aging Report';
        $responseMessage = "Invoice {$cleanInvNo} for {$normPharm} (\$" . number_format($amount, 2) . ") has been fixed and moved to {$movedTarget}.";
        if (!empty($prepaymentsApplied)) {
            $ppCount = count($prepaymentsApplied);
            $responseMessage .= ' ' . $ppCount . ' matching ' . ($ppCount === 1 ? 'prepayment was' : 'prepayments were') . ' automatically applied.';
        }

        echo json_encode([
            'success'            => true,
            'message'            => $responseMessage,
            'notifications_sent' => $notificationsSent,
            'resolved'           => $resolvedDetails,
        ]);
        $conn->close();
        exit;
    }

    if ($action === 'dismiss_review') {
        if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
            http_response_code(405);
            echo json_encode(['success' => false, 'message' => 'POST method required.']);
            $conn->close();
            exit;
        }
        if (!$canEditAccounting) {
            http_response_code(403);
            echo json_encode(['success' => false, 'message' => 'Access denied. Only Admin and Accounting can dismiss review items.']);
            $conn->close();
            exit;
        }

        $trackerId = (int)($_POST['mgptracker_id'] ?? 0);
        $mode      = strtolower(trim((string)($_POST['mode'] ?? 'cancel')));
        $reason    = mb_substr(trim((string)($_POST['reason'] ?? '')), 0, 255);

        if ($trackerId <= 0 || !in_array($mode, ['cancel', 'delete'], true)) {
            http_response_code(400);
            echo json_encode(['success' => false, 'message' => 'Invalid review dismissal request.']);
            $conn->close();
            exit;
        }

        $stmtOrig = $conn->prepare("
            SELECT mgptracker_id, customerID, account_name, inv_no, date, total_amount, payment_status, notes
            FROM mgp_maintracker
            WHERE mgptracker_id = ? AND (is_deleted = 0 OR is_deleted IS NULL)
            LIMIT 1
        ");
        $stmtOrig->bind_param('i', $trackerId);
        $stmtOrig->execute();
        $origRow = $stmtOrig->get_result()->fetch_assoc();
        $stmtOrig->close();

        if (!$origRow) {
            http_response_code(404);
            echo json_encode(['success' => false, 'message' => 'Invoice record not found.']);
            $conn->close();
            exit;
        }

        $hasReviewCols = agingTrackerHasReviewColumns($conn);
        $existingNotes = trim((string)($origRow['notes'] ?? ''));
        $updatedNotes = $reason !== ''
            ? mb_substr($existingNotes !== '' ? ($existingNotes . ' | ' . $reason) : $reason, 0, 255)
            : $existingNotes;

        if ($mode === 'cancel') {
            $sql = $hasReviewCols
                ? "UPDATE mgp_maintracker SET payment_status = 'CANCELLED', notes = ?, needs_review = 0, review_reason = NULL WHERE mgptracker_id = ?"
                : "UPDATE mgp_maintracker SET payment_status = 'CANCELLED', notes = ? WHERE mgptracker_id = ?";
            $stmtUpd = $conn->prepare($sql);
            $stmtUpd->bind_param('si', $updatedNotes, $trackerId);
            if (!$stmtUpd->execute()) {
                throw new Exception('Failed to cancel review entry: ' . $stmtUpd->error);
            }
            $stmtUpd->close();

            try {
                if (class_exists('\Mdash\Services\ErpService')) {
                    \Mdash\Services\ErpService::syncInvoiceStatusFromTracker(
                        $conn,
                        (string)($origRow['inv_no'] ?? ''),
                        'CANCELLED',
                        (int)($origRow['customerID'] ?? 0),
                        null,
                        $trackerId
                    );
                }
            } catch (Throwable $syncEx) {
                error_log('Aging dismiss_review ERP cancel sync notice: ' . $syncEx->getMessage());
            }
        } else {
            $sql = $hasReviewCols
                ? "UPDATE mgp_maintracker SET is_deleted = 1, notes = ?, needs_review = 0, review_reason = NULL WHERE mgptracker_id = ?"
                : "UPDATE mgp_maintracker SET is_deleted = 1, notes = ? WHERE mgptracker_id = ?";
            $stmtUpd = $conn->prepare($sql);
            $stmtUpd->bind_param('si', $updatedNotes, $trackerId);
            if (!$stmtUpd->execute()) {
                throw new Exception('Failed to remove review entry: ' . $stmtUpd->error);
            }
            $stmtUpd->close();

            try {
                if (agingHasTable($conn, 'erp_invoices') && agingHasColumn($conn, 'erp_invoices', 'main_tracker_id')) {
                    $updErp = $conn->prepare("UPDATE erp_invoices SET main_tracker_id = NULL WHERE main_tracker_id = ?");
                    if ($updErp) {
                        $updErp->bind_param('i', $trackerId);
                        @$updErp->execute();
                        $updErp->close();
                    }
                }
            } catch (Throwable $syncEx) {
                error_log('Aging dismiss_review ERP unlink notice: ' . $syncEx->getMessage());
            }
        }

        $auditReason = $reason !== '' ? $reason : ($mode === 'cancel' ? 'Marked cancelled from Needs Review' : 'Removed from Needs Review');
        $invLabel = trim((string)($origRow['inv_no'] ?? '')) ?: "#{$trackerId}";
        $acctLabel = trim((string)($origRow['account_name'] ?? '')) ?: 'Unknown Pharmacy';
        $actionLabel = $mode === 'cancel' ? 'marked cancelled' : 'removed';

        agingWriteAuditLog(
            $conn,
            'dismiss_review_' . $mode,
            'mgp_maintracker',
            $trackerId,
            null,
            $actor,
            $auditReason,
            json_encode($origRow),
            $mode === 'cancel' ? 'CANCELLED' : 'DELETED',
            "{$actor['name']} {$actionLabel} Needs Review item #{$trackerId} ({$acctLabel} / {$invLabel})."
        );

        echo json_encode([
            'success' => true,
            'message' => $mode === 'cancel'
                ? "Entry {$invLabel} marked as CANCELLED and cleared from Needs Review."
                : "Entry {$invLabel} removed and cleared from Needs Review.",
        ]);
        $conn->close();
        exit;
    }

    if ($action === 'update_unapplied_payment') {
        if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
            http_response_code(405);
            echo json_encode(['success' => false, 'message' => 'POST method required.']);
            $conn->close();
            exit;
        }
        if (!$canEditAccounting) {
            http_response_code(403);
            echo json_encode(['success' => false, 'message' => 'Access denied. Only Admin and Accounting can edit unapplied payments.']);
            $conn->close();
            exit;
        }

        $procId       = (int)($_POST['proc_trackerid'] ?? 0);
        $customerId   = (int)($_POST['customer_id'] ?? 0);
        $pharmacyName = trim((string)($_POST['pharmacy_name'] ?? ''));
        $invNumber    = trim((string)($_POST['inv_number'] ?? ''));
        $dateStr      = trim((string)($_POST['date'] ?? ''));
        $amountRaw    = str_replace([',', '$', ' '], '', trim((string)($_POST['processed_amount'] ?? '')));
        $amount       = is_numeric($amountRaw) ? round((float)$amountRaw, 2) : -1.0;
        $statusInput  = trim((string)($_POST['status'] ?? ''));
        $hasNotesArg  = array_key_exists('notes', $_POST);
        $notesInput   = $hasNotesArg ? trim((string)($_POST['notes'] ?? '')) : null;

        if ($procId <= 0) {
            http_response_code(400);
            echo json_encode(['success' => false, 'message' => 'Invalid payment record ID.']);
            $conn->close();
            exit;
        }

        $parsedDate = agingParseDate($dateStr);
        if ($parsedDate === null) {
            http_response_code(400);
            echo json_encode(['success' => false, 'message' => 'Please enter a valid payment date (YYYY-MM-DD).']);
            $conn->close();
            exit;
        }

        if ($amount < 0.0) {
            http_response_code(400);
            echo json_encode(['success' => false, 'message' => 'Please enter a valid payment amount ($0.00 or greater).']);
            $conn->close();
            exit;
        }

        $stmtOrig = $conn->prepare("SELECT * FROM process_tracker WHERE proc_trackerid = ? LIMIT 1");
        $stmtOrig->bind_param('i', $procId);
        $stmtOrig->execute();
        $origPay = $stmtOrig->get_result()->fetch_assoc();
        $stmtOrig->close();

        if (!$origPay) {
            http_response_code(404);
            echo json_encode(['success' => false, 'message' => 'Payment record not found.']);
            $conn->close();
            exit;
        }

        if ($customerId > 0) {
            $stmtCust = $conn->prepare("SELECT customer_name FROM customer WHERE customer_id = ? AND (is_deleted = 0 OR is_deleted IS NULL) LIMIT 1");
            $stmtCust->bind_param('i', $customerId);
            $stmtCust->execute();
            $custRow = $stmtCust->get_result()->fetch_assoc();
            $stmtCust->close();
            if ($custRow) {
                $pharmacyName = trim((string)$custRow['customer_name']);
            } else {
                $customerId = 0;
            }
        }

        $normPharm = agingNormalizePharmacyName($pharmacyName);
        if ($normPharm === '') {
            http_response_code(400);
            echo json_encode(['success' => false, 'message' => 'Please select or enter a valid pharmacy name.']);
            $conn->close();
            exit;
        }

        if ($customerId <= 0) {
            if ($cRes = $conn->query("SELECT customer_id, customer_name FROM customer WHERE is_deleted = 0 OR is_deleted IS NULL")) {
                while ($cr = $cRes->fetch_assoc()) {
                    if (agingNormalizePharmacyName($cr['customer_name'] ?? '') === $normPharm) {
                        $customerId = (int)$cr['customer_id'];
                        $pharmacyName = trim((string)$cr['customer_name']);
                        break;
                    }
                }
                $cRes->free();
            }
        }

        $normInvNo = agingNormalizeInvoiceNo($invNumber);
        $cleanInvNumber = $normInvNo !== '' ? mb_substr($normInvNo, 0, 255) : mb_substr(strtoupper($invNumber), 0, 255);
        $cleanPharmacy = mb_substr(strtoupper($pharmacyName), 0, 255);
        $cleanDate = $parsedDate->format('Y-m-d');
        $finalStatus = $statusInput !== '' ? mb_substr($statusInput, 0, 255) : (string)($origPay['status'] ?? '');
        $finalNotes = $hasNotesArg ? (string)$notesInput : (string)($origPay['notes'] ?? '');
        $custIdParam = $customerId > 0 ? $customerId : null;

        $matchedErpId = null;
        $matchedTracker = false;
        if ($normInvNo !== '') {
            if (agingHasTable($conn, 'erp_invoices')) {
                $erpSql = $customerId > 0
                    ? "SELECT erp_invoice_id, invoice_no FROM erp_invoices WHERE customer_id = ?"
                    : "SELECT erp_invoice_id, invoice_no FROM erp_invoices";
                $erpStmt = $conn->prepare($erpSql);
                if ($erpStmt) {
                    if ($customerId > 0) {
                        $erpStmt->bind_param('i', $customerId);
                    }
                    if ($erpStmt->execute()) {
                        $eRes = $erpStmt->get_result();
                        while ($er = $eRes->fetch_assoc()) {
                            if (agingNormalizeInvoiceNo($er['invoice_no'] ?? '') === $normInvNo) {
                                $matchedErpId = (int)$er['erp_invoice_id'];
                                break;
                            }
                        }
                    }
                    $erpStmt->close();
                }
            }

            $mtRes = $conn->query("
                SELECT mgptracker_id, customerID, account_name, inv_no, payment_status, needs_review
                FROM mgp_maintracker
                WHERE (is_deleted = 0 OR is_deleted IS NULL)
                  AND UPPER(TRIM(COALESCE(payment_status, ''))) NOT LIKE '%CANCEL%'
            ");
            if ($mtRes) {
                while ($mr = $mtRes->fetch_assoc()) {
                    if ((int)($mr['needs_review'] ?? 0) === 1) {
                        continue;
                    }
                    if (agingNormalizeInvoiceNo($mr['inv_no'] ?? '') !== $normInvNo) {
                        continue;
                    }
                    $mrCust = (int)($mr['customerID'] ?? 0);
                    $mrPharm = agingNormalizePharmacyName($mr['account_name'] ?? '');
                    if (($customerId > 0 && $mrCust === $customerId) || ($mrPharm !== '' && $mrPharm === $normPharm)) {
                        $matchedTracker = true;
                        break;
                    }
                }
                $mtRes->free();
            }
        }

        $hasPtErpId = agingHasColumn($conn, 'process_tracker', 'erp_invoice_id');
        if ($hasPtErpId) {
            $upd = $conn->prepare("
                UPDATE process_tracker
                SET customer_id = ?, pharmacy_name = ?, inv_number = ?, date = ?, processed_amount = ?, status = ?, notes = ?, erp_invoice_id = ?
                WHERE proc_trackerid = ?
            ");
            $upd->bind_param('isssdssii', $custIdParam, $cleanPharmacy, $cleanInvNumber, $cleanDate, $amount, $finalStatus, $finalNotes, $matchedErpId, $procId);
        } else {
            $upd = $conn->prepare("
                UPDATE process_tracker
                SET customer_id = ?, pharmacy_name = ?, inv_number = ?, date = ?, processed_amount = ?, status = ?, notes = ?
                WHERE proc_trackerid = ?
            ");
            $upd->bind_param('isssdssi', $custIdParam, $cleanPharmacy, $cleanInvNumber, $cleanDate, $amount, $finalStatus, $finalNotes, $procId);
        }
        if (!$upd->execute()) {
            throw new Exception('Failed to update payment record: ' . $upd->error);
        }
        $upd->close();

        try {
            if (class_exists('\Mdash\Services\InvoiceSyncService')) {
                $oldInvNo = trim((string)($origPay['inv_number'] ?? ''));
                $oldCustId = (int)($origPay['customer_id'] ?? 0);
                if ($oldInvNo !== '') {
                    \Mdash\Services\InvoiceSyncService::recalculateInvoiceSettlement($conn, null, null, $oldInvNo, $oldCustId > 0 ? $oldCustId : null);
                }
                if ($cleanInvNumber !== '') {
                    \Mdash\Services\InvoiceSyncService::recalculateInvoiceSettlement($conn, $matchedErpId, null, $cleanInvNumber, $customerId > 0 ? $customerId : null, '', $cleanDate);
                }
            }
        } catch (Throwable $syncEx) {
            error_log('Aging update_unapplied_payment settlement sync notice: ' . $syncEx->getMessage());
        }

        if (agingHasTable($conn, 'process_tracker_logs')) {
            $logDesc = mb_substr(strtoupper((string)$actor['name']) . " updated payment #{$procId} ({$cleanPharmacy}, Inv: {$cleanInvNumber}, $" . number_format($amount, 2) . ", Status: {$finalStatus}) via Aging Review Queue", 0, 255);
            if ($ptLog = $conn->prepare("INSERT INTO process_tracker_logs (proc_trackerid, description) VALUES (?, ?)")) {
                $ptLog->bind_param('is', $procId, $logDesc);
                @$ptLog->execute();
                $ptLog->close();
            }
        }

        agingWriteAuditLog(
            $conn,
            'resolve_unapplied_payment',
            'process_tracker',
            $procId,
            substr($cleanDate, 0, 7),
            $actor,
            'Updated unapplied payment from Aging Review Queue',
            json_encode([
                'customer_id'      => $origPay['customer_id'] ?? null,
                'pharmacy_name'    => $origPay['pharmacy_name'] ?? '',
                'inv_number'       => $origPay['inv_number'] ?? '',
                'date'             => $origPay['date'] ?? '',
                'processed_amount' => $origPay['processed_amount'] ?? 0,
                'status'           => $origPay['status'] ?? '',
            ]),
            "{$cleanPharmacy} | {$cleanInvNumber} | {$cleanDate} | $" . number_format($amount, 2) . " | {$finalStatus}",
            "{$actor['name']} updated unapplied payment #{$procId} ({$cleanPharmacy}, Inv: " . ($cleanInvNumber !== '' ? $cleanInvNumber : 'N/A') . ", $" . number_format($amount, 2) . ")"
        );

        $msg = $matchedTracker
            ? "Payment #{$procId} updated and matched to invoice {$cleanInvNumber} for {$cleanPharmacy}."
            : "Payment #{$procId} updated ({$cleanPharmacy}, " . ($cleanInvNumber !== '' ? $cleanInvNumber : 'no invoice #') . ").";

        echo json_encode([
            'success'         => true,
            'message'         => $msg,
            'matched_invoice' => $matchedTracker,
        ]);
        $conn->close();
        exit;
    }

    if ($action === 'update_customer_terms' || $action === 'bulk_update_customer_terms') {
        if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
            http_response_code(405);
            echo json_encode(['success' => false, 'message' => 'POST method required.']);
            $conn->close();
            exit;
        }
        if (!$canEditAccounting) {
            http_response_code(403);
            echo json_encode(['success' => false, 'message' => 'Access denied. Only Admin and Accounting can edit customer payment terms.']);
            $conn->close();
            exit;
        }

        $termsLabel = trim((string)($_POST['terms_label'] ?? ''));
        $termsDaysRaw = trim((string)($_POST['terms_days'] ?? ''));
        $reason = trim((string)($_POST['reason'] ?? ''));
        if ($reason === '') {
            http_response_code(400);
            echo json_encode(['success' => false, 'message' => 'Reason is required when setting customer payment terms.']);
            $conn->close();
            exit;
        }

        $upperLabel = strtoupper($termsLabel);
        if ($upperLabel === 'NET15') {
            $termsDays = 15;
        } elseif ($upperLabel === 'NET30') {
            $termsDays = 30;
        } elseif ($upperLabel === 'AUTOPAY') {
            $termsDays = ($termsDaysRaw !== '' && is_numeric($termsDaysRaw)) ? max(0, (int)$termsDaysRaw) : AGING_DEFAULT_AUTOPAY_DAYS;
        } else {
            if ($termsDaysRaw === '' || !is_numeric($termsDaysRaw) || (int)$termsDaysRaw < 0) {
                http_response_code(400);
                echo json_encode(['success' => false, 'message' => 'Please enter a valid non-negative number of days for custom terms.']);
                $conn->close();
                exit;
            }
            $upperLabel = 'CUSTOM';
            $termsDays = (int)$termsDaysRaw;
        }
        $reasonClean = mb_substr($reason, 0, 255);

        if ($action === 'bulk_update_customer_terms') {
            $rawIds = $_POST['customer_ids'] ?? '';
            $idList = is_array($rawIds) ? $rawIds : explode(',', (string)$rawIds);
            $customerIds = array_values(array_unique(array_filter(array_map('intval', $idList), static fn(int $cid): bool => $cid > 0)));
            if (empty($customerIds)) {
                http_response_code(400);
                echo json_encode(['success' => false, 'message' => 'Select at least one customer to update terms.']);
                $conn->close();
                exit;
            }

            $conn->begin_transaction();
            $updatedCount = 0;
            $lastSaved = null;
            try {
                foreach ($customerIds as $cid) {
                    $lastSaved = agingUpdateCustomerTerms($conn, $cid, $upperLabel, $termsDays, $actor, $reasonClean);
                    $updatedCount++;
                }
                $conn->commit();
            } catch (Throwable $bulkEx) {
                $conn->rollback();
                throw $bulkEx;
            }

            $displayStr = $lastSaved['display'] ?? "{$upperLabel} ({$termsDays}d)";
            echo json_encode([
                'success'       => true,
                'updated_count' => $updatedCount,
                'message'       => "Updated payment terms to {$displayStr} for {$updatedCount} customer(s).",
                'terms'         => $lastSaved,
            ]);
            $conn->close();
            exit;
        }

        $customerId = (int)($_POST['customer_id'] ?? 0);
        if ($customerId <= 0) {
            http_response_code(400);
            echo json_encode(['success' => false, 'message' => 'Valid customer ID is required.']);
            $conn->close();
            exit;
        }

        $saved = agingUpdateCustomerTerms($conn, $customerId, $upperLabel, $termsDays, $actor, $reasonClean);
        echo json_encode([
            'success' => true,
            'message' => "Customer terms updated to {$saved['display']}. Existing invoices retain their snapshotted terms.",
            'terms'   => $saved,
            'reason'  => $reasonClean,
        ]);
        $conn->close();
        exit;
    }

    if ($action === 'override_invoice_due_date') {
        if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
            http_response_code(405);
            echo json_encode(['success' => false, 'message' => 'POST method required.']);
            $conn->close();
            exit;
        }
        if (!$canEditAccounting) {
            http_response_code(403);
            echo json_encode(['success' => false, 'message' => 'Access denied. Only Admin and Accounting can override invoice due dates.']);
            $conn->close();
            exit;
        }

        $trackerId = (int)($_POST['mgptracker_id'] ?? 0);
        $overrideDate = trim((string)($_POST['due_date_override'] ?? ''));
        $reason = trim((string)($_POST['reason'] ?? ''));

        if ($trackerId <= 0) {
            http_response_code(400);
            echo json_encode(['success' => false, 'message' => 'Valid invoice ID is required.']);
            $conn->close();
            exit;
        }
        if ($reason === '') {
            http_response_code(400);
            echo json_encode(['success' => false, 'message' => 'Reason is required when overriding a due date.']);
            $conn->close();
            exit;
        }

        $res = agingOverrideInvoiceDueDate($conn, $trackerId, $overrideDate === '' ? null : $overrideDate, $reason, $actor);
        echo json_encode([
            'success' => true,
            'message' => $overrideDate === '' ? 'Invoice due date override cleared.' : "Invoice due date overridden to {$res['due_date_override']}.",
            'data'    => $res,
        ]);
        $conn->close();
        exit;
    }

    if ($action === 'update_as_of_date') {
        if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
            http_response_code(405);
            echo json_encode(['success' => false, 'message' => 'POST method required.']);
            $conn->close();
            exit;
        }
        if (!$canEditAccounting) {
            http_response_code(403);
            echo json_encode(['success' => false, 'message' => 'Access denied. Only Admin and Accounting can update the as-of date.']);
            $conn->close();
            exit;
        }

        $month = agingParseMonth($_POST['month'] ?? null);
        $asOfDate = trim((string)($_POST['as_of_date'] ?? ''));
        $defaultDayRaw = trim((string)($_POST['default_as_of_day'] ?? ''));

        if ($defaultDayRaw !== '') {
            if (!is_numeric($defaultDayRaw) || (int)$defaultDayRaw < 1 || (int)$defaultDayRaw > 31) {
                http_response_code(400);
                echo json_encode(['success' => false, 'message' => 'Default day of month must be between 1 and 31.']);
                $conn->close();
                exit;
            }
            agingSetDefaultAsOfDay($conn, (int)$defaultDayRaw, $actor);
        }

        $updatedPeriod = null;
        if ($month !== null && $asOfDate !== '') {
            $updatedPeriod = agingUpdatePeriodAsOfDate($conn, $month, $asOfDate, $actor);
        }

        echo json_encode([
            'success'           => true,
            'message'           => 'As-of date settings updated.',
            'default_as_of_day' => agingGetDefaultAsOfDay($conn),
            'period'            => $updatedPeriod,
        ]);
        $conn->close();
        exit;
    }

    if ($action === 'close_month') {
        if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
            http_response_code(405);
            echo json_encode(['success' => false, 'message' => 'POST method required.']);
            $conn->close();
            exit;
        }
        if (!$canCloseMonth) {
            http_response_code(403);
            echo json_encode(['success' => false, 'message' => 'Access denied. Only ADMIN or authorized Accounting users can close a month.']);
            $conn->close();
            exit;
        }

        $month = agingParseMonth($_POST['month'] ?? null);
        if ($month === null) {
            http_response_code(400);
            echo json_encode(['success' => false, 'message' => 'Valid month (YYYY-MM) is required.']);
            $conn->close();
            exit;
        }

        $closedReport = agingClosePeriod($conn, $month, $actor);
        echo json_encode([
            'success' => true,
            'message' => "{$closedReport['month_label']} has been closed and frozen.",
            'period'  => $closedReport['period'],
        ]);
        $conn->close();
        exit;
    }

    if ($action === 'reopen_month') {
        if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
            http_response_code(405);
            echo json_encode(['success' => false, 'message' => 'POST method required.']);
            $conn->close();
            exit;
        }
        if (!$canReopenMonth) {
            http_response_code(403);
            echo json_encode(['success' => false, 'message' => 'Access denied. Only ADMIN or authorized Accounting users can reopen a closed month.']);
            $conn->close();
            exit;
        }

        $month = agingParseMonth($_POST['month'] ?? null);
        $password = (string)($_POST['password'] ?? '');
        if ($month === null) {
            http_response_code(400);
            echo json_encode(['success' => false, 'message' => 'Valid month (YYYY-MM) is required.']);
            $conn->close();
            exit;
        }
        if ($password === '') {
            http_response_code(400);
            echo json_encode(['success' => false, 'message' => 'Universal Password is required to reopen a closed month.']);
            $conn->close();
            exit;
        }

        $pwdCheck = agingVerifyUniversalPassword($conn, $password);
        if (!$pwdCheck['configured']) {
            http_response_code(500);
            echo json_encode(['success' => false, 'message' => 'Universal Password is not configured in system settings.']);
            $conn->close();
            exit;
        }
        if (!$pwdCheck['valid']) {
            agingWriteAuditLog(
                $conn,
                'reopen_month_failed',
                'aging_report_period',
                null,
                $month,
                $actor,
                'Incorrect Universal Password',
                'closed',
                'closed',
                "{$actor['name']} failed to reopen Aging Report for {$month}: incorrect Universal Password."
            );
            http_response_code(403);
            echo json_encode(['success' => false, 'message' => 'Incorrect Universal Password.']);
            $conn->close();
            exit;
        }

        $reopenedReport = agingReopenPeriod($conn, $month, 'Verified via Universal Password', $actor);
        echo json_encode([
            'success' => true,
            'message' => "{$reopenedReport['month_label']} has been reopened.",
            'period'  => $reopenedReport['period'],
        ]);
        $conn->close();
        exit;
    }

    http_response_code(400);
    echo json_encode(['success' => false, 'message' => 'Unknown action.']);
} catch (InvalidArgumentException $e) {
    http_response_code(400);
    echo json_encode(['success' => false, 'message' => $e->getMessage()]);
} catch (RuntimeException $e) {
    error_log('Aging Report API runtime notice: ' . $e->getMessage());
    http_response_code(400);
    echo json_encode(['success' => false, 'message' => $e->getMessage()]);
} catch (Throwable $e) {
    error_log('Aging Report API error: ' . $e->getMessage());
    http_response_code(500);
    echo json_encode(['success' => false, 'message' => 'An unexpected error occurred while processing the Aging Report request.']);
}

if (isset($conn) && $conn instanceof mysqli) {
    @$conn->close();
}
