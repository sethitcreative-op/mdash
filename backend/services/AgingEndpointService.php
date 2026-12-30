<?php

namespace Mdash\Services;

use Mdash\Access\RoleGuard;
use Mdash\Database\Connection;
use mysqli;

require_once MDASH_BACKEND_ROOT . '/access/TextNormalizer.php';
require_once MDASH_BACKEND_ROOT . '/access/UploadGuard.php';
require_once MDASH_BACKEND_ROOT . '/services/AgingReportService.php';

/**
 * Pure-PHP Aging Report Action & Export Handler Service
 */
class AgingEndpointService
{
    public static function dispatch(mysqli $conn, array $get, array $post, array $request, string $method): array
    {
        agingSyncMysqlTimezone($conn);

        $userRole = strtoupper((string)($_SESSION['user_type'] ?? ''));
        $sessionUserId = (int)($_SESSION['user_id'] ?? 0);
        $sessionUsername = (string)($_SESSION['username'] ?? '');
        $canEditAccounting = in_array($userRole, ['ADMIN', 'ACCOUNTING'], true);
        $canReopenMonth = agingCanUserReopenMonth($conn, $userRole, $sessionUserId);
        $canCloseMonth = agingCanUserCloseMonth($conn, $userRole, $sessionUserId);

        $actor = [
            'id'       => $sessionUserId,
            'name'     => (string)($_SESSION['full_name'] ?? $_SESSION['username'] ?? 'User'),
            'username' => $sessionUsername,
            'role'     => $userRole,
        ];

        if (isset($get['export']) && in_array($get['export'], ['csv', 'xlsx', 'xls', 'excel', 'summary_pdf'], true)) {
            self::streamExport($conn, $get, $actor);
            exit;
        }

        $action = trim((string)($request['action'] ?? 'fetch_report'));

        if (in_array($action, ['invoice_file', 'credit_memo_file', 'incident_report_file'], true)) {
            $dirMap = [
                'invoice_file'         => ['invoices', 'Invoice file not found.'],
                'credit_memo_file'     => ['uploads/credit_memos', 'Credit memo file not found.'],
                'incident_report_file' => ['uploads/incident_reports', 'Supporting document not found.'],
            ];
            [$subDir, $notFound] = $dirMap[$action];
            FileStreamService::serveDirectoryFile(
                $subDir,
                trim((string)($get['file'] ?? '')),
                (string)($get['mode'] ?? 'preview'),
                $notFound
            );
            exit;
        }

        if ($action === 'fetch_report') {
            return self::fetchReport($conn, $request, $canEditAccounting, $canCloseMonth, $canReopenMonth);
        }
        if ($action === 'fetch_summary_preview') {
            return self::fetchSummaryPreview($conn, $request);
        }
        if ($action === 'fetch_pharmacy_details') {
            return self::fetchPharmacyDetails($conn, $request);
        }
        if ($action === 'resolve_review') {
            self::assertPostAndCanEdit($method, $canEditAccounting, 'Only Admin and Accounting can resolve review items.');
            return self::resolveReview($conn, $post, $actor);
        }
        if ($action === 'dismiss_review') {
            self::assertPostAndCanEdit($method, $canEditAccounting, 'Only Admin and Accounting can dismiss review items.');
            return self::dismissReview($conn, $post, $actor);
        }
        if ($action === 'update_unapplied_payment') {
            self::assertPostAndCanEdit($method, $canEditAccounting, 'Only Admin and Accounting can edit unapplied payments.');
            return self::updateUnappliedPayment($conn, $post, $actor);
        }
        if ($action === 'update_customer_terms' || $action === 'bulk_update_customer_terms') {
            self::assertPostAndCanEdit($method, $canEditAccounting, 'Only Admin and Accounting can edit customer payment terms.');
            return self::updateCustomerTerms($conn, $action, $post, $actor);
        }
        if ($action === 'override_invoice_due_date') {
            self::assertPostAndCanEdit($method, $canEditAccounting, 'Only Admin and Accounting can override invoice due dates.');
            return self::overrideDueDate($conn, $post, $actor);
        }
        if ($action === 'update_as_of_date') {
            self::assertPostAndCanEdit($method, $canEditAccounting, 'Only Admin and Accounting can update the as-of date.');
            return self::updateAsOfDate($conn, $post, $actor);
        }
        if ($action === 'close_month') {
            self::assertPostAndCanEdit($method, $canCloseMonth, 'Only ADMIN or authorized Accounting users can close a month.');
            return self::closeMonth($conn, $post, $actor);
        }
        if ($action === 'reopen_month') {
            self::assertPostAndCanEdit($method, $canReopenMonth, 'Only ADMIN or authorized Accounting users can reopen a closed month.');
            return self::reopenMonth($conn, $post, $actor);
        }
        if ($action === 'sync_payment_applications') {
            self::assertPostAndCanEdit($method, $canEditAccounting, 'Only Admin and Accounting can synchronize payment applications.');
            $today = agingGetToday();
            $month = agingParseMonth($post['month'] ?? null) ?? $today->format('Y-m');
            $synced = agingFetchMonthlyReportFromDb($conn, $month, $today, true);
            return [
                'success' => true,
                'month'   => $synced['month'],
                'count'   => count($synced['payment_applications_log'] ?? []),
            ];
        }
        if ($action === 'run_auto_close') {
            self::assertPostAndCanEdit($method, $canCloseMonth, 'Only ADMIN or authorized Accounting users can run auto-close.');
            agingAutoClosePreviousMonthIfDue($conn);
            return ['success' => true];
        }

        throw new \InvalidArgumentException('Unknown action.');
    }

    private static function assertPostAndCanEdit(string $method, bool $allowed, string $denyDetail): void
    {
        if (strtoupper($method) !== 'POST') {
            throw new \RuntimeException('POST method required.', 405);
        }
        if (!$allowed) {
            throw new \RuntimeException('Access denied. ' . $denyDetail, 403);
        }
    }

    private static function parseDateRangeInputs(array $src, \DateTimeImmutable $today, bool $forExport): array
    {
        $rawDateFrom = trim((string)($src['date_from'] ?? ''));
        $rawDateTo = trim((string)($src['date_to'] ?? ''));
        $rawReportDate = trim((string)($src['report_date'] ?? ''));
        $customReportDate = null;
        $customRangeFrom = null;

        if ($rawDateFrom !== '' || $rawDateTo !== '') {
            $parsedFrom = agingParseDate($rawDateFrom);
            $parsedTo = agingParseDate($rawDateTo);
            if ($parsedFrom === null || $parsedTo === null) {
                throw new \InvalidArgumentException(
                    $forExport
                        ? 'Invalid date range. Both From Date and To Date must be valid (YYYY-MM-DD).'
                        : 'Please enter valid From and To dates (YYYY-MM-DD).'
                );
            }
            $customRangeFrom = $parsedFrom->format('Y-m-d');
            $customReportDate = $parsedTo->format('Y-m-d');
            if ($customRangeFrom > $customReportDate) {
                throw new \InvalidArgumentException('From Date cannot be later than To Date.');
            }
            $month = $parsedTo->format('Y-m');
        } elseif ($rawReportDate !== '') {
            $parsedReportDate = agingParseDate($rawReportDate);
            if ($parsedReportDate === null) {
                throw new \InvalidArgumentException(
                    $forExport
                        ? 'Invalid report date. Expected YYYY-MM-DD.'
                        : 'Please enter a valid date (YYYY-MM-DD).'
                );
            }
            $customReportDate = $parsedReportDate->format('Y-m-d');
            $month = $parsedReportDate->format('Y-m');
        } else {
            $month = agingParseMonth($src['month'] ?? null) ?? $today->format('Y-m');
        }

        return [$month, $customReportDate, $customRangeFrom];
    }

    private static function streamExport(mysqli $conn, array $get, array $actor): void
    {
        $exportType = (string)$get['export'];
        $today = agingGetToday();

        try {
            [$month, $customReportDate, $customRangeFrom] = self::parseDateRangeInputs($get, $today, true);
        } catch (\InvalidArgumentException $e) {
            http_response_code(400);
            exit($e->getMessage());
        }

        $company = CompanySettingsService::getSettings($conn);
        $companyName = trim((string)($company['company_name'] ?? '')) ?: 'Medical General Products, LLC';
        $companyTitleUpper = mb_strtoupper($companyName, 'UTF-8');
        $report = agingFetchMonthlyReportFromDb($conn, $month, $today, false, $customReportDate, $customRangeFrom);
        $filteredRows = agingFilterAndSortRows($report['rows'], $get);
        $totals = agingComputeGrandTotals($filteredRows);
        $summary = agingComputeSummaryReport($totals, $report['month'], $customRangeFrom, $customReportDate, $companyTitleUpper);

        $scopeDesc = $customRangeFrom !== null && $customReportDate !== null
            ? "{$customRangeFrom}..{$customReportDate}"
            : ($customReportDate !== null ? "as_of={$customReportDate}" : $report['month']);
        agingWriteAuditLog(
            $conn,
            'export_report',
            'aging_report_export',
            null,
            $report['month'],
            $actor,
            "Format={$exportType}",
            null,
            "{$scopeDesc} rows=" . count($filteredRows),
            "{$actor['name']} exported Aging Report ({$exportType}) for {$scopeDesc} (" . count($filteredRows) . " rows)."
        );

        if ($exportType === 'summary_pdf') {
            require_once MDASH_BACKEND_ROOT . '/services/AgingPdfService.php';
            $filterNotes = agingDescribeActiveFilters($get);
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
                'logo_path'     => CompanySettingsService::getLogoFilePath($conn),
            ]);

            while (ob_get_level() > 0) {
                @ob_end_clean();
            }

            if ($customRangeFrom !== null && $customReportDate !== null) {
                $filename = 'aging_summary_report_' . $customRangeFrom . '_to_' . $customReportDate . '.pdf';
            } elseif ($customReportDate !== null) {
                $filename = 'aging_summary_report_as_of_' . $customReportDate . '.pdf';
            } else {
                $filename = 'aging_summary_report_' . $report['month'] . '.pdf';
            }
            $disposition = (($get['mode'] ?? 'download') === 'preview') ? 'inline' : 'attachment';

            header('Content-Type: application/pdf');
            header('Content-Disposition: ' . $disposition . '; filename="' . $filename . '"');
            header('Content-Length: ' . strlen($pdfBytes));
            header('X-Content-Type-Options: nosniff');
            header('Cache-Control: private, no-cache, no-store, must-revalidate');
            header('Pragma: no-cache');
            header('Expires: 0');
            echo $pdfBytes;
            exit;
        }

        $requestedFmt = strtolower(trim((string)($get['format'] ?? '')));
        $fmt = in_array($requestedFmt, ['xlsx', 'xls', 'csv'], true)
            ? $requestedFmt
            : AgingExportService::normalizeFormat($exportType);

        AgingExportService::streamExport(
            $report,
            $filteredRows,
            $totals,
            $summary,
            $get,
            $actor,
            $companyName,
            $fmt
        );
    }

    private static function fetchReport(
        mysqli $conn,
        array $request,
        bool $canEditAccounting,
        bool $canCloseMonth,
        bool $canReopenMonth
    ): array {
        $today = agingGetToday();
        $month = agingParseMonth($request['month'] ?? null) ?? $today->format('Y-m');
        $report = agingFetchMonthlyReportFromDb($conn, $month, $today, false);
        $company = CompanySettingsService::getSettings($conn);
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

        if (isset($report['needs_review']['unapplied_payments']) && is_array($report['needs_review']['unapplied_payments'])) {
            foreach ($report['needs_review']['unapplied_payments'] as &$upItem) {
                unset($upItem['ccdigit']);
            }
            unset($upItem);
        }

        return [
            'success'                 => true,
            'month'                   => $report['month'],
            'month_label'             => $report['month_label'],
            'as_of_date'              => $report['as_of_date'],
            'default_as_of_day'       => $report['default_as_of_day'],
            'timezone'                => $report['timezone'],
            'period'                  => $report['period'],
            'duplicate_skipped_count' => (int)($report['duplicate_skipped_count'] ?? 0),
            'permissions'             => [
                'can_resolve_review'    => $canEditAccounting,
                'can_edit_terms'        => $canEditAccounting,
                'can_override_due_date' => $canEditAccounting,
                'can_edit_as_of'        => $canEditAccounting,
                'can_close_month'       => $canCloseMonth,
                'can_reopen_month'      => $canReopenMonth,
            ],
            'rows'             => $compactRows,
            'grand_totals'     => $report['grand_totals'],
            'summary_report'   => $report['summary_report'],
            'needs_review'     => $report['needs_review'],
            'available_months' => agingListAvailableMonths($conn, $today),
            'customers'        => $customersList,
        ];
    }

    private static function fetchSummaryPreview(mysqli $conn, array $request): array
    {
        $today = agingGetToday();
        [$month, $customReportDate, $customRangeFrom] = self::parseDateRangeInputs($request, $today, false);

        $report = agingFetchMonthlyReportFromDb($conn, $month, $today, false, $customReportDate, $customRangeFrom);
        $filteredRows = agingFilterAndSortRows($report['rows'], $request);
        $totals = agingComputeGrandTotals($filteredRows);
        $company = CompanySettingsService::getSettings($conn);
        $companyTitleUpper = mb_strtoupper(trim((string)($company['company_name'] ?? '')) ?: 'MEDICAL GENERAL PRODUCTS', 'UTF-8');
        $summary = agingComputeSummaryReport($totals, $report['month'], $customRangeFrom, $customReportDate, $companyTitleUpper);

        return [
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
        ];
    }

    private static function fetchPharmacyDetails(mysqli $conn, array $request): array
    {
        $targetKey = agingNormalizePharmacyName(trim((string)($request['pharmacy_key'] ?? '')));
        if ($targetKey === '') {
            throw new \InvalidArgumentException('Pharmacy key is required.');
        }

        $today = agingGetToday();
        $month = agingParseMonth($request['month'] ?? null) ?? $today->format('Y-m');
        $report = agingFetchMonthlyReportFromDb($conn, $month, $today);

        $matched = null;
        foreach ($report['rows'] as $row) {
            if ($row['pharmacy_key'] === $targetKey) {
                $matched = $row;
                break;
            }
        }
        if ($matched === null) {
            throw new \RuntimeException('Pharmacy not found in this period.', 404);
        }
        if (!empty($matched['payments']) && is_array($matched['payments'])) {
            foreach ($matched['payments'] as &$pItem) {
                unset($pItem['ccdigit']);
            }
            unset($pItem);
        }
        self::enrichPharmacyInvoiceViewMetadata($conn, $matched);

        return [
            'success'     => true,
            'month'       => $report['month'],
            'month_label' => $report['month_label'],
            'as_of_date'  => $report['as_of_date'],
            'today_date'  => $today->format('Y-m-d'),
            'period'      => $report['period'],
            'pharmacy'    => $matched,
        ];
    }

    private static function resolveReview(mysqli $conn, array $post, array $actor): array
    {
        $trackerId = (int)($post['mgptracker_id'] ?? 0);
        $customerId = (int)($post['customer_id'] ?? 0);
        $accountName = trim((string)($post['account_name'] ?? ''));
        $invNo = trim((string)($post['inv_no'] ?? ''));
        $dateStr = trim((string)($post['date'] ?? ''));
        $amountRaw = str_replace([',', '$', ' '], '', trim((string)($post['total_amount'] ?? '')));
        $amount = is_numeric($amountRaw) ? round((float)$amountRaw, 2) : 0.0;
        $hasNotesArg = array_key_exists('notes', $post);
        $notesInput = $hasNotesArg ? mb_substr(trim((string)($post['notes'] ?? '')), 0, 255) : null;
        $hasStatusArg = array_key_exists('payment_status', $post);
        $statusInput = $hasStatusArg
            ? mb_substr(strtoupper(InvoiceSyncService::canonicalizePaidAlias((string)($post['payment_status'] ?? ''))), 0, 255)
            : null;

        if ($trackerId <= 0) {
            throw new \InvalidArgumentException('Invalid tracker record ID.');
        }
        $parsedDate = agingParseDate($dateStr);
        if ($parsedDate === null) {
            throw new \InvalidArgumentException('Please enter a valid invoice date (YYYY-MM-DD).');
        }
        if ($amount <= 0.0) {
            throw new \InvalidArgumentException('Invoice amount must be greater than $0.00.');
        }
        $normInvNo = agingNormalizeInvoiceNo($invNo);
        if ($normInvNo === '') {
            throw new \InvalidArgumentException('Please enter a valid invoice number (cannot be PENDING).');
        }

        $hasTermsColsOrig = agingTrackerHasTermsColumns($conn);
        $origCols = $hasTermsColsOrig
            ? 'mgptracker_id, customerID, account_name, inv_no, date, total_amount, payment_status, notes, terms_days_applied, terms_label_applied, due_date'
            : 'mgptracker_id, customerID, account_name, inv_no, date, total_amount, payment_status, notes';
        $origRow = Connection::fetchOne(
            $conn,
            "SELECT {$origCols} FROM mgp_maintracker WHERE mgptracker_id = ? AND (is_deleted = 0 OR is_deleted IS NULL) LIMIT 1",
            'i',
            [$trackerId]
        );
        if (!$origRow) {
            throw new \RuntimeException('Invoice record not found.', 404);
        }

        $hasCustTermsCols = agingCustomerHasTermsColumns($conn);
        [$customerId, $accountName, $normPharm, $custTermsLabel, $custTermsDays] = self::resolveCustomerForReviewOrPayment(
            $conn,
            $customerId,
            $accountName,
            $hasCustTermsCols
        );

        $dup = agingFindDuplicateInvoice($conn, $customerId, $accountName, $normInvNo, $trackerId);
        if ($dup !== null) {
            throw new \RuntimeException("Invoice already exists: {$normInvNo} for {$normPharm} (Tracker ID #{$dup['mgptracker_id']}).", 409);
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
            Connection::execute(
                $conn,
                'UPDATE mgp_maintracker
                 SET customerID = ?, account_name = ?, inv_no = ?, date = ?, total_amount = ?,
                     payment_status = ?, notes = ?, needs_review = 0, review_reason = NULL,
                     terms_days_applied = ?, terms_label_applied = ?, due_date = ?
                 WHERE mgptracker_id = ?',
                'isssdssissi',
                [$customerId, $cleanAccountName, $cleanInvNo, $cleanDate, $amount, $finalPayStatus, $finalNotes, $effectiveTermsDays, $effectiveTermsLabel, $effectiveDueDate, $trackerId]
            );
        } elseif ($hasReviewCols) {
            Connection::execute(
                $conn,
                'UPDATE mgp_maintracker
                 SET customerID = ?, account_name = ?, inv_no = ?, date = ?, total_amount = ?,
                     payment_status = ?, notes = ?, needs_review = 0, review_reason = NULL
                 WHERE mgptracker_id = ?',
                'isssdssi',
                [$customerId, $cleanAccountName, $cleanInvNo, $cleanDate, $amount, $finalPayStatus, $finalNotes, $trackerId]
            );
        } else {
            Connection::execute(
                $conn,
                'UPDATE mgp_maintracker
                 SET customerID = ?, account_name = ?, inv_no = ?, date = ?, total_amount = ?,
                     payment_status = ?, notes = ?
                 WHERE mgptracker_id = ?',
                'isssdssi',
                [$customerId, $cleanAccountName, $cleanInvNo, $cleanDate, $amount, $finalPayStatus, $finalNotes, $trackerId]
            );
        }

        $origInvNo = (string)($origRow['inv_no'] ?? '');
        if ($origCustId > 0 && agingNormalizeInvoiceNo($origInvNo) !== '') {
            $stmtInvUpd = $conn->prepare('UPDATE invoice SET customerID = ?, invoice_no = ? WHERE customerID = ? AND invoice_no = ?');
            if ($stmtInvUpd) {
                $stmtInvUpd->bind_param('isis', $customerId, $cleanInvNo, $origCustId, $origInvNo);
                @$stmtInvUpd->execute();
                $stmtInvUpd->close();
            }
        } elseif ($origCustId > 0 && $origInvNo !== '') {
            $stmtInvUpd = $conn->prepare('UPDATE invoice SET customerID = ?, invoice_no = ? WHERE customerID = ? AND invoice_no = ? ORDER BY invoice_id DESC LIMIT 1');
            if ($stmtInvUpd) {
                $stmtInvUpd->bind_param('isis', $customerId, $cleanInvNo, $origCustId, $origInvNo);
                @$stmtInvUpd->execute();
                $stmtInvUpd->close();
            }
        }

        try {
            if (class_exists('\Mdash\Services\InvoiceSyncService')) {
                InvoiceSyncService::syncTrackerRowToErp($conn, $trackerId);
            }
        } catch (\Throwable $syncEx) {
            error_log('Aging resolve_review ERP sync notice: ' . $syncEx->getMessage());
        }

        $prepaymentsApplied = $effectiveDueDate !== null
            ? agingAutoApplyPrepaymentsForInvoice($conn, $trackerId, $customerId, $cleanAccountName, $cleanInvNo, $cleanDate, $effectiveDueDate)
            : [];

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
            "{$cleanInvNo} ({$cleanDate}, due {$effectiveDueDate}, $" . number_format($amount, 2) . ')',
            "{$actor['name']} resolved Aging Report review item #{$trackerId}: {$normPharm} ({$cleanInvNo}, {$cleanDate}, due {$effectiveDueDate}, $" . number_format($amount, 2) . ')'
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
                    "{$actorName} fixed unreadable upload #{$trackerId}: {$normPharm} ({$cleanInvNo}, {$cleanDate}, due {$effectiveDueDate}, $" . number_format($amount, 2) . ") -> {$movedTargetNotif}.",
                    0,
                    255
                );
                $recLink = NotificationService::buildSafeLink('/aging', [
                    'month'             => $entryMonth ?: null,
                    'highlight_tracker' => $trackerId > 0 ? $trackerId : null,
                    'inv_no'            => $cleanInvNo !== '' ? $cleanInvNo : null,
                    'pharmacy'          => $normPharm !== '' ? mb_substr($normPharm, 0, 80) : null,
                ]);
                $userStmt = $actorId > 0
                    ? $conn->prepare("SELECT emp_id, emp_type FROM user WHERE UPPER(TRIM(emp_type)) IN ('ADMIN', 'ACCOUNTING') AND emp_id != ?")
                    : $conn->prepare("SELECT emp_id, emp_type FROM user WHERE UPPER(TRIM(emp_type)) IN ('ADMIN', 'ACCOUNTING')");
                if ($userStmt) {
                    if ($actorId > 0) {
                        $userStmt->bind_param('i', $actorId);
                    }
                    if ($userStmt->execute()) {
                        $uRes = $userStmt->get_result();
                        $insNotif = $conn->prepare('INSERT INTO notifications (user_id, type, title, message, link, created_by, date, is_read) VALUES (?, ?, ?, ?, ?, ?, UTC_TIMESTAMP(), 0)');
                        if ($insNotif) {
                            while ($uRow = $uRes->fetch_assoc()) {
                                $recId = (int)($uRow['emp_id'] ?? 0);
                                if ($recId <= 0) {
                                    continue;
                                }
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
        } catch (\Throwable $notifEx) {
            error_log('Aging review resolved notification error: ' . $notifEx->getMessage());
        }

        $movedTarget = $entryMonthLabel ? "{$entryMonthLabel} Aging Report" : 'Aging Report';
        $responseMessage = "Invoice {$cleanInvNo} for {$normPharm} ($" . number_format($amount, 2) . ") has been fixed and moved to {$movedTarget}.";
        if (!empty($prepaymentsApplied)) {
            $ppCount = count($prepaymentsApplied);
            $responseMessage .= ' ' . $ppCount . ' matching ' . ($ppCount === 1 ? 'prepayment was' : 'prepayments were') . ' automatically applied.';
        }

        return [
            'success'            => true,
            'message'            => $responseMessage,
            'notifications_sent' => $notificationsSent,
            'resolved'           => $resolvedDetails,
        ];
    }

    private static function dismissReview(mysqli $conn, array $post, array $actor): array
    {
        $trackerId = (int)($post['mgptracker_id'] ?? 0);
        $mode = strtolower(trim((string)($post['mode'] ?? 'cancel')));
        $reason = mb_substr(trim((string)($post['reason'] ?? '')), 0, 255);

        if ($trackerId <= 0 || !in_array($mode, ['cancel', 'delete'], true)) {
            throw new \InvalidArgumentException('Invalid review dismissal request.');
        }

        $origRow = Connection::fetchOne(
            $conn,
            'SELECT mgptracker_id, customerID, account_name, inv_no, date, total_amount, payment_status, notes
             FROM mgp_maintracker
             WHERE mgptracker_id = ? AND (is_deleted = 0 OR is_deleted IS NULL) LIMIT 1',
            'i',
            [$trackerId]
        );
        if (!$origRow) {
            throw new \RuntimeException('Invoice record not found.', 404);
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
            Connection::execute($conn, $sql, 'si', [$updatedNotes, $trackerId]);

            try {
                if (class_exists('\Mdash\Services\ErpService')) {
                    ErpService::syncInvoiceStatusFromTracker(
                        $conn,
                        (string)($origRow['inv_no'] ?? ''),
                        'CANCELLED',
                        (int)($origRow['customerID'] ?? 0),
                        null,
                        $trackerId
                    );
                }
            } catch (\Throwable $syncEx) {
                error_log('Aging dismiss_review ERP cancel sync notice: ' . $syncEx->getMessage());
            }
        } else {
            $sql = $hasReviewCols
                ? 'UPDATE mgp_maintracker SET is_deleted = 1, notes = ?, needs_review = 0, review_reason = NULL WHERE mgptracker_id = ?'
                : 'UPDATE mgp_maintracker SET is_deleted = 1, notes = ? WHERE mgptracker_id = ?';
            Connection::execute($conn, $sql, 'si', [$updatedNotes, $trackerId]);

            $rbInv = trim((string)($origRow['inv_no'] ?? ''));
            $rbAcct = trim((string)($origRow['account_name'] ?? ''));
            RecycleBinService::recordDeletion(
                $conn,
                'main_tracker',
                $trackerId,
                ($rbInv !== '' ? "INV {$rbInv}" : "Tracker #{$trackerId}") . ($rbAcct !== '' ? " — {$rbAcct}" : ''),
                [
                    'Invoice No'     => $rbInv,
                    'Account'        => $rbAcct,
                    'Amount'         => isset($origRow['total_amount']) ? '$' . number_format((float)$origRow['total_amount'], 2) : '',
                    'Date'           => $origRow['date'] ?? '',
                    'Payment Status' => $origRow['payment_status'] ?? '',
                ],
                null,
                $reason !== '' ? $reason : 'Removed from Aging Needs Review'
            );

            try {
                if (agingHasTable($conn, 'erp_invoices') && agingHasColumn($conn, 'erp_invoices', 'main_tracker_id')) {
                    Connection::execute($conn, 'UPDATE erp_invoices SET main_tracker_id = NULL WHERE main_tracker_id = ?', 'i', [$trackerId]);
                }
            } catch (\Throwable $syncEx) {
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

        return [
            'success' => true,
            'message' => $mode === 'cancel'
                ? "Entry {$invLabel} marked as CANCELLED and cleared from Needs Review."
                : "Entry {$invLabel} removed and cleared from Needs Review.",
        ];
    }

    private static function updateUnappliedPayment(mysqli $conn, array $post, array $actor): array
    {
        $procId = (int)($post['proc_trackerid'] ?? 0);
        $customerId = (int)($post['customer_id'] ?? 0);
        $pharmacyName = trim((string)($post['pharmacy_name'] ?? ''));
        $invNumber = trim((string)($post['inv_number'] ?? ''));
        $dateStr = trim((string)($post['date'] ?? ''));
        $amountRaw = str_replace([',', '$', ' '], '', trim((string)($post['processed_amount'] ?? '')));
        $amount = is_numeric($amountRaw) ? round((float)$amountRaw, 2) : -1.0;
        $statusInput = trim((string)($post['status'] ?? ''));
        $hasNotesArg = array_key_exists('notes', $post);
        $notesInput = $hasNotesArg ? trim((string)($post['notes'] ?? '')) : null;

        if ($procId <= 0) {
            throw new \InvalidArgumentException('Invalid payment record ID.');
        }
        $parsedDate = agingParseDate($dateStr);
        if ($parsedDate === null) {
            throw new \InvalidArgumentException('Please enter a valid payment date (YYYY-MM-DD).');
        }
        if ($amount < 0.0) {
            throw new \InvalidArgumentException('Please enter a valid payment amount ($0.00 or greater).');
        }

        $origPay = Connection::fetchOne($conn, 'SELECT * FROM process_tracker WHERE proc_trackerid = ? LIMIT 1', 'i', [$procId]);
        if (!$origPay) {
            throw new \RuntimeException('Payment record not found.', 404);
        }

        [$customerId, $pharmacyName, $normPharm] = self::resolveCustomerForReviewOrPayment($conn, $customerId, $pharmacyName, false);

        $normInvNo = agingNormalizeInvoiceNo($invNumber);
        $cleanInvNumber = $normInvNo !== '' ? mb_substr($normInvNo, 0, 255) : mb_substr(strtoupper($invNumber), 0, 255);
        $cleanPharmacy = mb_substr(strtoupper($pharmacyName), 0, 255);
        $cleanDate = $parsedDate->format('Y-m-d');
        $cleanStatusInput = InvoiceSyncService::canonicalizePaidAlias($statusInput);
        $finalStatus = $cleanStatusInput !== '' ? mb_substr($cleanStatusInput, 0, 255) : (string)($origPay['status'] ?? '');
        $finalNotes = $hasNotesArg ? (string)$notesInput : (string)($origPay['notes'] ?? '');
        $custIdParam = $customerId > 0 ? $customerId : null;

        $matchedErpId = null;
        $matchedTracker = false;
        if ($normInvNo !== '') {
            if (agingHasTable($conn, 'erp_invoices')) {
                $erpRows = $customerId > 0
                    ? Connection::fetchAll($conn, 'SELECT erp_invoice_id, invoice_no FROM erp_invoices WHERE customer_id = ?', 'i', [$customerId])
                    : Connection::fetchAll($conn, 'SELECT erp_invoice_id, invoice_no FROM erp_invoices');
                foreach ($erpRows as $er) {
                    if (agingNormalizeInvoiceNo($er['invoice_no'] ?? '') === $normInvNo) {
                        $matchedErpId = (int)$er['erp_invoice_id'];
                        break;
                    }
                }
            }

            $mtRows = Connection::fetchAll(
                $conn,
                "SELECT mgptracker_id, customerID, account_name, inv_no, payment_status, needs_review
                 FROM mgp_maintracker
                 WHERE (is_deleted = 0 OR is_deleted IS NULL)
                   AND UPPER(TRIM(COALESCE(payment_status, ''))) NOT LIKE '%CANCEL%'"
            );
            foreach ($mtRows as $mr) {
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
        }

        if (agingHasColumn($conn, 'process_tracker', 'erp_invoice_id')) {
            Connection::execute(
                $conn,
                'UPDATE process_tracker SET customer_id = ?, pharmacy_name = ?, inv_number = ?, date = ?, processed_amount = ?, status = ?, notes = ?, erp_invoice_id = ? WHERE proc_trackerid = ?',
                'isssdssii',
                [$custIdParam, $cleanPharmacy, $cleanInvNumber, $cleanDate, $amount, $finalStatus, $finalNotes, $matchedErpId, $procId]
            );
        } else {
            Connection::execute(
                $conn,
                'UPDATE process_tracker SET customer_id = ?, pharmacy_name = ?, inv_number = ?, date = ?, processed_amount = ?, status = ?, notes = ? WHERE proc_trackerid = ?',
                'isssdssi',
                [$custIdParam, $cleanPharmacy, $cleanInvNumber, $cleanDate, $amount, $finalStatus, $finalNotes, $procId]
            );
        }

        try {
            if (class_exists('\Mdash\Services\InvoiceSyncService')) {
                $oldInvNo = trim((string)($origPay['inv_number'] ?? ''));
                $oldCustId = (int)($origPay['customer_id'] ?? 0);
                if ($oldInvNo !== '') {
                    InvoiceSyncService::recalculateInvoiceSettlement($conn, null, null, $oldInvNo, $oldCustId > 0 ? $oldCustId : null);
                }
                if ($cleanInvNumber !== '') {
                    InvoiceSyncService::recalculateInvoiceSettlement($conn, $matchedErpId, null, $cleanInvNumber, $customerId > 0 ? $customerId : null, '', $cleanDate);
                }
            }
        } catch (\Throwable $syncEx) {
            error_log('Aging update_unapplied_payment settlement sync notice: ' . $syncEx->getMessage());
        }

        if (agingHasTable($conn, 'process_tracker_logs')) {
            $logDesc = mb_substr(strtoupper((string)$actor['name']) . " updated payment #{$procId} ({$cleanPharmacy}, Inv: {$cleanInvNumber}, $" . number_format($amount, 2) . ", Status: {$finalStatus}) via Aging Review Queue", 0, 255);
            if ($ptLog = $conn->prepare('INSERT INTO process_tracker_logs (proc_trackerid, description) VALUES (?, ?)')) {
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
            "{$actor['name']} updated unapplied payment #{$procId} ({$cleanPharmacy}, Inv: " . ($cleanInvNumber !== '' ? $cleanInvNumber : 'N/A') . ', $' . number_format($amount, 2) . ')'
        );

        $msg = $matchedTracker
            ? "Payment #{$procId} updated and matched to invoice {$cleanInvNumber} for {$cleanPharmacy}."
            : "Payment #{$procId} updated ({$cleanPharmacy}, " . ($cleanInvNumber !== '' ? $cleanInvNumber : 'no invoice #') . ').';

        return ['success' => true, 'message' => $msg, 'matched_invoice' => $matchedTracker];
    }

    private static function updateCustomerTerms(mysqli $conn, string $action, array $post, array $actor): array
    {
        $termsLabel = trim((string)($post['terms_label'] ?? ''));
        $termsDaysRaw = trim((string)($post['terms_days'] ?? ''));
        $reason = trim((string)($post['reason'] ?? ''));
        if ($reason === '') {
            throw new \InvalidArgumentException('Reason is required when setting customer payment terms.');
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
                throw new \InvalidArgumentException('Please enter a valid non-negative number of days for custom terms.');
            }
            $upperLabel = 'CUSTOM';
            $termsDays = (int)$termsDaysRaw;
        }
        $reasonClean = mb_substr($reason, 0, 255);

        if ($action === 'bulk_update_customer_terms') {
            $rawIds = $post['customer_ids'] ?? '';
            $idList = is_array($rawIds) ? $rawIds : explode(',', (string)$rawIds);
            $customerIds = array_values(array_unique(array_filter(array_map('intval', $idList), static fn(int $cid): bool => $cid > 0)));
            if (empty($customerIds)) {
                throw new \InvalidArgumentException('Select at least one customer to update terms.');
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
            } catch (\Throwable $bulkEx) {
                $conn->rollback();
                throw $bulkEx;
            }

            $displayStr = $lastSaved['display'] ?? "{$upperLabel} ({$termsDays}d)";
            return [
                'success'       => true,
                'updated_count' => $updatedCount,
                'message'       => "Updated payment terms to {$displayStr} for {$updatedCount} customer(s).",
                'terms'         => $lastSaved,
            ];
        }

        $customerId = (int)($post['customer_id'] ?? 0);
        if ($customerId <= 0) {
            throw new \InvalidArgumentException('Valid customer ID is required.');
        }

        $saved = agingUpdateCustomerTerms($conn, $customerId, $upperLabel, $termsDays, $actor, $reasonClean);
        return [
            'success' => true,
            'message' => "Customer terms updated to {$saved['display']}. Existing invoices retain their snapshotted terms.",
            'terms'   => $saved,
            'reason'  => $reasonClean,
        ];
    }

    private static function overrideDueDate(mysqli $conn, array $post, array $actor): array
    {
        $trackerId = (int)($post['mgptracker_id'] ?? 0);
        $overrideDate = trim((string)($post['due_date_override'] ?? ''));
        $reason = trim((string)($post['reason'] ?? ''));
        if ($trackerId <= 0) {
            throw new \InvalidArgumentException('Valid invoice ID is required.');
        }
        if ($reason === '') {
            throw new \InvalidArgumentException('Reason is required when overriding a due date.');
        }
        $res = agingOverrideInvoiceDueDate($conn, $trackerId, $overrideDate === '' ? null : $overrideDate, $reason, $actor);
        return [
            'success' => true,
            'message' => $overrideDate === '' ? 'Invoice due date override cleared.' : "Invoice due date overridden to {$res['due_date_override']}.",
            'data'    => $res,
        ];
    }

    private static function updateAsOfDate(mysqli $conn, array $post, array $actor): array
    {
        $month = agingParseMonth($post['month'] ?? null);
        $asOfDate = trim((string)($post['as_of_date'] ?? ''));
        $defaultDayRaw = trim((string)($post['default_as_of_day'] ?? ''));

        if ($defaultDayRaw !== '') {
            if (!is_numeric($defaultDayRaw) || (int)$defaultDayRaw < 1 || (int)$defaultDayRaw > 31) {
                throw new \InvalidArgumentException('Default day of month must be between 1 and 31.');
            }
            agingSetDefaultAsOfDay($conn, (int)$defaultDayRaw, $actor);
        }

        $updatedPeriod = ($month !== null && $asOfDate !== '')
            ? agingUpdatePeriodAsOfDate($conn, $month, $asOfDate, $actor)
            : null;

        return [
            'success'           => true,
            'message'           => 'As-of date settings updated.',
            'default_as_of_day' => agingGetDefaultAsOfDay($conn),
            'period'            => $updatedPeriod,
        ];
    }

    private static function closeMonth(mysqli $conn, array $post, array $actor): array
    {
        $month = agingParseMonth($post['month'] ?? null);
        if ($month === null) {
            throw new \InvalidArgumentException('Valid month (YYYY-MM) is required.');
        }
        $closedReport = agingClosePeriod($conn, $month, $actor);
        return [
            'success' => true,
            'message' => "{$closedReport['month_label']} has been closed and frozen.",
            'period'  => $closedReport['period'],
        ];
    }

    private static function reopenMonth(mysqli $conn, array $post, array $actor): array
    {
        $month = agingParseMonth($post['month'] ?? null);
        $password = (string)($post['password'] ?? '');
        if ($month === null) {
            throw new \InvalidArgumentException('Valid month (YYYY-MM) is required.');
        }
        if ($password === '') {
            throw new \InvalidArgumentException('Universal Password is required to reopen a closed month.');
        }

        $rateKey = (int)($actor['id'] ?? 0) > 0
            ? (string)$actor['id']
            : (function_exists('mdash_get_client_ip') ? mdash_get_client_ip() : '0.0.0.0');
        $rl = mdash_rate_limit_check($conn, 'aging_reopen', $rateKey);
        if ($rl['blocked']) {
            $mins = max(1, (int)ceil($rl['retry_after'] / 60));
            throw new \RuntimeException("Too many failed reopen attempts. Please try again in {$mins} minute(s).", 429);
        }

        $pwdCheck = agingVerifyUniversalPassword($conn, $password);
        if (!$pwdCheck['configured']) {
            throw new \RuntimeException('Universal Password is not configured in system settings.', 500);
        }
        if (!$pwdCheck['valid']) {
            $attempts = mdash_rate_limit_hit($conn, 'aging_reopen', $rateKey, 0, 900);
            if ($attempts >= 5) {
                mdash_rate_limit_set_lock($conn, 'aging_reopen', $rateKey, 900);
            }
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
                "{$actor['name']} failed to reopen Aging Report for {$month}: incorrect Universal Password (attempt #{$attempts})."
            );
            $msg = $attempts >= 5
                ? 'Too many failed reopen attempts (5 of 5). Locked for 15 minutes.'
                : "Incorrect Universal Password (attempt {$attempts} of 5 before 15-minute lockout).";
            throw new \RuntimeException($msg, 403);
        }

        mdash_rate_limit_reset($conn, 'aging_reopen', $rateKey);
        $reasonInput = trim((string)($post['reason'] ?? $post['audit_note'] ?? ''));
        $auditReason = $reasonInput !== '' ? $reasonInput : 'Verified via Universal Password';
        $reopenedReport = agingReopenPeriod($conn, $month, $auditReason, $actor);
        return [
            'success' => true,
            'message' => "{$reopenedReport['month_label']} has been reopened.",
            'period'  => $reopenedReport['period'],
        ];
    }

    /**
     * Resolve customer ID, exact name, and normalized pharmacy key for review/payment reconciliation.
     */
    private static function resolveCustomerForReviewOrPayment(
        mysqli $conn,
        int $customerId,
        string $accountName,
        bool $includeTermsCols
    ): array {
        $custTermsLabel = null;
        $custTermsDays = null;

        if ($customerId > 0) {
            $cSel = $includeTermsCols ? 'customer_name, payment_terms_label, payment_terms_days' : 'customer_name';
            $custRow = Connection::fetchOne(
                $conn,
                "SELECT {$cSel} FROM customer WHERE customer_id = ? AND (is_deleted = 0 OR is_deleted IS NULL) LIMIT 1",
                'i',
                [$customerId]
            );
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
            throw new \InvalidArgumentException('Please select or enter a valid pharmacy name.');
        }

        if ($customerId <= 0) {
            $cSelAll = $includeTermsCols ? 'customer_id, customer_name, payment_terms_label, payment_terms_days' : 'customer_id, customer_name';
            foreach (Connection::fetchAll($conn, "SELECT {$cSelAll} FROM customer WHERE is_deleted = 0 OR is_deleted IS NULL") as $cr) {
                if (agingNormalizePharmacyName($cr['customer_name'] ?? '') === $normPharm) {
                    $customerId = (int)$cr['customer_id'];
                    $accountName = trim((string)$cr['customer_name']);
                    $custTermsLabel = $cr['payment_terms_label'] ?? null;
                    $custTermsDays = $cr['payment_terms_days'] ?? null;
                    break;
                }
            }
        }

        return [$customerId, $accountName, $normPharm, $custTermsLabel, $custTermsDays];
    }

    /**
     * Resolve OneUp ERP invoice linkage (`erp_invoice_id`, `has_erp_items`) for a single pharmacy's drilldown rows
     * across both live open periods and frozen closed snapshots.
     */
    private static function enrichPharmacyInvoiceViewMetadata(mysqli $conn, array &$matched): void
    {
        $sections = ['invoices', 'future_invoices'];
        $mtIdsNeedErp = [];
        $erpIds = [];
        $candNos = [];

        $fileExistsCache = [];
        foreach ($sections as $sec) {
            if (empty($matched[$sec]) || !is_array($matched[$sec])) {
                continue;
            }
            foreach ($matched[$sec] as &$row) {
                $row['erp_invoice_id'] = (int)($row['erp_invoice_id'] ?? 0);
                $row['has_erp_items'] = false;
                $invFileRaw = trim((string)($row['invoice_file'] ?? ''));
                if ($invFileRaw !== '') {
                    $cleanInvFile = basename(str_replace('\\', '/', $invFileRaw));
                    if ($cleanInvFile !== '' && $cleanInvFile !== '.' && $cleanInvFile !== '..') {
                        if (!array_key_exists($cleanInvFile, $fileExistsCache)) {
                            $resolvedInvPath = mdash_resolve_storage_file('invoices', $cleanInvFile, ['uploads/invoices', 'uploads', 'invoices']);
                            $fileExistsCache[$cleanInvFile] = ($resolvedInvPath !== null && is_file($resolvedInvPath) && is_readable($resolvedInvPath));
                        }
                        $row['invoice_file_exists'] = $fileExistsCache[$cleanInvFile];
                    } else {
                        $row['invoice_file_exists'] = false;
                    }
                } else {
                    $row['invoice_file_exists'] = false;
                }
                $mtId = (int)($row['mgptracker_id'] ?? 0);
                if ($row['erp_invoice_id'] <= 0 && $mtId > 0) {
                    $mtIdsNeedErp[$mtId] = true;
                }
                if ($row['erp_invoice_id'] > 0) {
                    $erpIds[$row['erp_invoice_id']] = true;
                }
                $rawNo = trim((string)($row['inv_no'] ?? ''));
                $normNo = agingNormalizeInvoiceNo($rawNo);
                if ($rawNo !== '') {
                    $candNos[$rawNo] = true;
                }
                if ($normNo !== '') {
                    $candNos[$normNo] = true;
                    $candNos['#' . $normNo] = true;
                }
            }
            unset($row);
        }

        if (
            !empty($mtIdsNeedErp)
            && Connection::tableExists($conn, 'mgp_maintracker')
            && Connection::columnExists($conn, 'mgp_maintracker', 'erp_invoice_id')
        ) {
            $mtIdList = array_keys($mtIdsNeedErp);
            $ph = implode(', ', array_fill(0, count($mtIdList), '?'));
            $mtToErp = [];
            foreach (Connection::fetchAll(
                $conn,
                "SELECT mgptracker_id, erp_invoice_id FROM mgp_maintracker WHERE mgptracker_id IN ({$ph}) AND erp_invoice_id > 0",
                str_repeat('i', count($mtIdList)),
                $mtIdList
            ) as $mtRow) {
                $eid = (int)($mtRow['erp_invoice_id'] ?? 0);
                if ($eid > 0) {
                    $mtToErp[(int)$mtRow['mgptracker_id']] = $eid;
                    $erpIds[$eid] = true;
                }
            }
            if (!empty($mtToErp)) {
                foreach ($sections as $sec) {
                    if (empty($matched[$sec]) || !is_array($matched[$sec])) {
                        continue;
                    }
                    foreach ($matched[$sec] as &$row) {
                        $mtId = (int)($row['mgptracker_id'] ?? 0);
                        if ((int)($row['erp_invoice_id'] ?? 0) <= 0 && $mtId > 0 && isset($mtToErp[$mtId])) {
                            $row['erp_invoice_id'] = $mtToErp[$mtId];
                        }
                    }
                    unset($row);
                }
            }
        }

        if (!Connection::tableExists($conn, 'erp_invoices')) {
            return;
        }

        $custIdsMap = [];
        foreach ((array)($matched['customer_ids'] ?? []) as $cid) {
            $cidInt = (int)$cid;
            if ($cidInt > 0) {
                $custIdsMap[$cidInt] = true;
            }
        }
        $primaryCid = (int)($matched['primary_customer_id'] ?? 0);
        if ($primaryCid > 0) {
            $custIdsMap[$primaryCid] = true;
        }
        $custIdList = array_keys($custIdsMap);

        $whereParts = [];
        $types = '';
        $params = [];
        if (!empty($erpIds)) {
            $idList = array_keys($erpIds);
            $whereParts[] = 'erp_invoice_id IN (' . implode(', ', array_fill(0, count($idList), '?')) . ')';
            $types .= str_repeat('i', count($idList));
            $params = array_merge($params, $idList);
        }
        if (!empty($custIdList)) {
            $whereParts[] = 'customer_id IN (' . implode(', ', array_fill(0, count($custIdList), '?')) . ')';
            $types .= str_repeat('i', count($custIdList));
            $params = array_merge($params, $custIdList);
        }
        if (!empty($candNos)) {
            $noList = array_keys($candNos);
            $whereParts[] = 'invoice_no IN (' . implode(', ', array_fill(0, count($noList), '?')) . ')';
            $types .= str_repeat('s', count($noList));
            $params = array_merge($params, $noList);
        }
        if (empty($whereParts)) {
            return;
        }

        $hasErpItemsTable = Connection::tableExists($conn, 'erp_invoice_items');
        $hasItemsCol = $hasErpItemsTable
            ? 'EXISTS(SELECT 1 FROM erp_invoice_items ii WHERE ii.erp_invoice_id = erp_invoices.erp_invoice_id) AS has_erp_items'
            : '0 AS has_erp_items';

        $erpRows = Connection::fetchAll(
            $conn,
            "SELECT erp_invoice_id, invoice_no, customer_id, source_so_id, status, {$hasItemsCol}
             FROM erp_invoices
             WHERE LOWER(COALESCE(status, '')) != 'draft'
               AND (" . implode(' OR ', $whereParts) . ")
             ORDER BY CASE WHEN LOWER(COALESCE(status, '')) = 'cancelled' THEN 1 ELSE 0 END ASC, erp_invoice_id DESC",
            $types,
            $params
        );

        $erpById = [];
        $erpByCustAndNo = [];
        $erpByNo = [];
        foreach ($erpRows as $er) {
            $eid = (int)($er['erp_invoice_id'] ?? 0);
            if ($eid <= 0) {
                continue;
            }
            $erpById[$eid] = $er;
            $k = agingNormalizeInvoiceNo($er['invoice_no'] ?? '');
            if ($k === '') {
                continue;
            }
            $ck = (int)($er['customer_id'] ?? 0) . '|' . $k;
            if (!isset($erpByCustAndNo[$ck])) {
                $erpByCustAndNo[$ck] = $er;
            }
            if (!isset($erpByNo[$k])) {
                $erpByNo[$k] = $er;
            }
        }

        foreach ($sections as $sec) {
            if (empty($matched[$sec]) || !is_array($matched[$sec])) {
                continue;
            }
            foreach ($matched[$sec] as &$row) {
                $rowErpId = (int)($row['erp_invoice_id'] ?? 0);
                $k = agingNormalizeInvoiceNo($row['inv_no'] ?? '');
                $erpMatch = ($rowErpId > 0 && isset($erpById[$rowErpId])) ? $erpById[$rowErpId] : null;
                if ($erpMatch === null && $k !== '') {
                    foreach ($custIdList as $cid) {
                        if (isset($erpByCustAndNo[$cid . '|' . $k])) {
                            $erpMatch = $erpByCustAndNo[$cid . '|' . $k];
                            break;
                        }
                    }
                }
                if ($erpMatch === null && $k !== '' && isset($erpByNo[$k])) {
                    $fallbackCid = (int)($erpByNo[$k]['customer_id'] ?? 0);
                    if (empty($custIdsMap) || isset($custIdsMap[$fallbackCid])) {
                        $erpMatch = $erpByNo[$k];
                    }
                }
                if ($erpMatch !== null) {
                    $row['erp_invoice_id'] = (int)$erpMatch['erp_invoice_id'];
                    $row['has_erp_items'] = (!empty($erpMatch['source_so_id']) || !empty($erpMatch['has_erp_items']));
                }
            }
            unset($row);
        }
    }
}
