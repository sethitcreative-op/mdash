<?php
/**
 * Aging Report Calculator: row builders, monthly aging computation, snapshot payload & filtering/sorting.
 */

/**
 * Build an empty pharmacy row structure.
 */
function agingCreateEmptyPharmacyRow(string $pharmacyKey): array
{
    return [
        'pharmacy_key'         => $pharmacyKey,
        'pharmacy_name'        => $pharmacyKey,
        'customer_ids'         => [],
        'primary_customer_id'  => 0,
        'terms_label'          => AGING_DEFAULT_TERMS_LABEL,
        'terms_days'           => AGING_DEFAULT_TERMS_DAYS,
        'terms_is_set'         => false,
        'terms_display'        => 'NET30 (Default - Not Set)',
        'current'              => 0.0,
        '1_10'                 => 0.0,
        '11_30'                => 0.0,
        '31_60'                => 0.0,
        '61_90'                => 0.0,
        '90_plus'              => 0.0,
        'total_due'            => 0.0,
        'collected'            => 0.0,
        'balance'              => 0.0,
        'invoice_count'        => 0,
        'payment_count'        => 0,
        'bucket_count_nonzero' => 0,
        'has_multi_buckets'    => false,
        'has_positive_balance' => false,
        'is_credit'            => false,
        'row_notes'            => [],
        'row_notes_text'       => '',
        'credit_memo_total'    => 0.0,
        'credit_memo_count'    => 0,
        'net_balance_after_cm' => 0.0,
        'needs_review_count'   => 0,
        'unapplied_payment_count' => 0,
        'credit_memos'         => [],
        'invoices'             => [],
        'future_invoices'      => [],
        'payments'             => [],
    ];
}

/**
 * Compute grand totals across an array of pharmacy rows.
 */
function agingComputeGrandTotals(array $rows): array
{
    $totals = [
        'current'   => 0.0,
        '1_10'      => 0.0,
        '11_30'     => 0.0,
        '31_60'     => 0.0,
        '61_90'     => 0.0,
        '90_plus'   => 0.0,
        'total_due' => 0.0,
        'collected' => 0.0,
        'balance'   => 0.0,
    ];

    foreach ($rows as $row) {
        $totals['current']   += (float)($row['current'] ?? 0);
        $totals['1_10']      += (float)($row['1_10'] ?? 0);
        $totals['11_30']     += (float)($row['11_30'] ?? 0);
        $totals['31_60']     += (float)($row['31_60'] ?? 0);
        $totals['61_90']     += (float)($row['61_90'] ?? 0);
        $totals['90_plus']   += (float)($row['90_plus'] ?? 0);
        $totals['total_due'] += (float)($row['total_due'] ?? 0);
        $totals['collected'] += (float)($row['collected'] ?? 0);
    }

    foreach ($totals as $k => $v) {
        if ($k !== 'balance') {
            $totals[$k] = round($v, 2);
        }
    }
    $totals['balance'] = round($totals['total_due'] - $totals['collected'], 2);

    return $totals;
}

/**
 * Compute the executive Summary Report directly from Aging Report grand totals.
 * - Current  = current
 * - 1-30     = 1_10 + 11_30
 * - 30 +     = 31_60 + 61_90 + 90_plus
 * - Total AR = Current + 1-30 + 30 + (= total_due)
 * - Collections = collected (with collection rate % = collected / Total AR * 100)
 * - AR Balance  = Total AR - Collections (= balance)
 */
function agingComputeSummaryReport(
    array $grandTotals,
    string $reportMonth,
    ?string $rangeStartDate = null,
    ?string $rangeEndDate = null,
    string $companyTitle = 'MEDICAL GENERAL PRODUCTS'
): array {
    $validMonth = agingParseMonth($reportMonth) ?? agingGetToday()->format('Y-m');
    $tz = new DateTimeZone(AGING_TIMEZONE);
    $dt = DateTimeImmutable::createFromFormat('!Y-m-d', $validMonth . '-01', $tz);
    $monthShort = $dt ? strtoupper($dt->format('M')) : strtoupper($validMonth);

    $totalArLabel = 'Total AR (' . $monthShort . ')';
    $startObj = ($rangeStartDate !== null && trim($rangeStartDate) !== '') ? agingParseDate($rangeStartDate) : null;
    $endObj = ($rangeEndDate !== null && trim($rangeEndDate) !== '') ? agingParseDate($rangeEndDate) : null;
    if ($startObj !== null && $endObj !== null) {
        $startShort = strtoupper($startObj->format('M'));
        $endShort = strtoupper($endObj->format('M'));
        if ($startObj->format('Y-m') !== $endObj->format('Y-m')) {
            $totalArLabel = 'Total AR (' . $startShort . ' - ' . $endShort . ')';
        } else {
            $totalArLabel = 'Total AR (' . $endShort . ')';
        }
    }

    $current    = round((float)($grandTotals['current'] ?? 0.0), 2);
    $days1To30  = round((float)($grandTotals['1_10'] ?? 0.0) + (float)($grandTotals['11_30'] ?? 0.0), 2);
    $days30Plus = round(
        (float)($grandTotals['31_60'] ?? 0.0)
        + (float)($grandTotals['61_90'] ?? 0.0)
        + (float)($grandTotals['90_plus'] ?? 0.0),
        2
    );
    $totalAr     = round($current + $days1To30 + $days30Plus, 2);
    $collections = round((float)($grandTotals['collected'] ?? 0.0), 2);
    $arBalance   = round($totalAr - $collections, 2);
    $ratePct     = ($totalAr > 0.004) ? round(($collections / $totalAr) * 100, 2) : 0.00;

    $cleanCompanyTitle = trim($companyTitle) !== '' ? mb_strtoupper(trim($companyTitle), 'UTF-8') : 'MEDICAL GENERAL PRODUCTS';

    return [
        'company_title'       => $cleanCompanyTitle,
        'month'               => $validMonth,
        'month_short'         => $monthShort,
        'total_ar_label'      => $totalArLabel,
        'current'             => $current,
        'days_1_30'           => $days1To30,
        'days_30_plus'        => $days30Plus,
        'total_ar'            => $totalAr,
        'collections'         => $collections,
        'collection_rate_pct' => $ratePct,
        'ar_balance'          => $arBalance,
    ];
}

/**
 * Pure monthly terms-based aging aggregation engine.
 * Separates calculation logic from MySQL I/O so every rule can be deterministically unit-tested.
 */
function agingBuildMonthlyReportData(
    array $customers,
    array $invoices,
    array $payments,
    string $reportMonth,
    ?string $periodAsOfDateStr = null,
    ?DateTimeImmutable $today = null,
    array $periodMeta = [],
    int $defaultAsOfDay = AGING_DEFAULT_AS_OF_DAY,
    array $invoiceFileMap = [],
    ?string $cutoffDateStr = null,
    ?string $rangeStartDateStr = null,
    array $creditMemos = [],
    array $creditApplications = []
): array {
    $todayMidnight = ($today ?? agingGetToday())->setTime(0, 0, 0);
    $cutoffDateObj = ($cutoffDateStr !== null && trim($cutoffDateStr) !== '') ? agingParseDate($cutoffDateStr) : null;
    $cutoffDate = $cutoffDateObj ? $cutoffDateObj->format('Y-m-d') : null;
    $rangeStartObj = ($rangeStartDateStr !== null && trim($rangeStartDateStr) !== '') ? agingParseDate($rangeStartDateStr) : null;
    $rangeStart = ($rangeStartObj && $cutoffDate !== null && $rangeStartObj->format('Y-m-d') <= $cutoffDate)
        ? $rangeStartObj->format('Y-m-d')
        : null;

    if ($cutoffDate !== null) {
        $validMonth = substr($cutoffDate, 0, 7);
        $asOfDateStr = $cutoffDate;
        $asOfDateObj = $cutoffDateObj;
    } else {
        $validMonth = agingParseMonth($reportMonth) ?? $todayMidnight->format('Y-m');
        $asOfDateStr = agingResolvePeriodAsOfDate($validMonth, $defaultAsOfDay, $periodAsOfDateStr);
        $asOfDateObj = agingParseDate($asOfDateStr) ?? $todayMidnight;
    }

    $pharmacies = [];
    $customerIdToKey = [];
    $customerTermsById = [];
    $termsNotSetItems = [];

    // 1. Index all active customers (ID-first mapping, collapsing name variants into one canonical row)
    foreach ($customers as $c) {
        if ((int)($c['is_deleted'] ?? 0) === 1) {
            continue;
        }
        $custId = (int)($c['customer_id'] ?? 0);
        $rawName = (string)($c['customer_name'] ?? '');
        $normName = agingNormalizePharmacyName($rawName);
        if ($normName === '') {
            continue;
        }

        $terms = agingNormalizeTerms(
            $c['payment_terms_label'] ?? ($c['payment_terms'] ?? null),
            $c['payment_terms_days'] ?? null
        );

        if (!isset($pharmacies[$normName])) {
            $pharmacies[$normName] = agingCreateEmptyPharmacyRow($normName);
        }

        if ($custId > 0) {
            $customerIdToKey[$custId] = $normName;
            $customerTermsById[$custId] = $terms;
            if (!in_array($custId, $pharmacies[$normName]['customer_ids'], true)) {
                $pharmacies[$normName]['customer_ids'][] = $custId;
            }
            if ($pharmacies[$normName]['primary_customer_id'] === 0) {
                $pharmacies[$normName]['primary_customer_id'] = $custId;
            }
        }

        if ($terms['is_set'] && !$pharmacies[$normName]['terms_is_set']) {
            $pharmacies[$normName]['terms_label'] = $terms['label'];
            $pharmacies[$normName]['terms_days'] = $terms['days'];
            $pharmacies[$normName]['terms_is_set'] = true;
            $pharmacies[$normName]['terms_display'] = $terms['display'];
            if ($custId > 0) {
                $pharmacies[$normName]['primary_customer_id'] = $custId;
            }
        } elseif (!$pharmacies[$normName]['terms_is_set']) {
            $pharmacies[$normName]['terms_label'] = $terms['label'];
            $pharmacies[$normName]['terms_days'] = $terms['days'];
            $pharmacies[$normName]['terms_display'] = $terms['display'];
        }

        if (!$terms['is_set'] && $custId > 0) {
            $termsNotSetItems[] = [
                'customer_id'   => $custId,
                'pharmacy_key'  => $normName,
                'pharmacy_name' => $normName,
                'default_label' => AGING_DEFAULT_TERMS_LABEL,
                'default_days'  => AGING_DEFAULT_TERMS_DAYS,
            ];
        }
    }

    $resolvePharmacyKey = static function (int $custId, ?string $rawName) use (&$pharmacies, &$customerIdToKey): string {
        if ($custId > 0 && isset($customerIdToKey[$custId])) {
            return $customerIdToKey[$custId];
        }

        $norm = agingNormalizePharmacyName($rawName);
        if ($norm !== '') {
            if (!isset($pharmacies[$norm])) {
                $pharmacies[$norm] = agingCreateEmptyPharmacyRow($norm);
            }
            if ($custId > 0) {
                $customerIdToKey[$custId] = $norm;
                if (!in_array($custId, $pharmacies[$norm]['customer_ids'], true)) {
                    $pharmacies[$norm]['customer_ids'][] = $custId;
                }
                if ($pharmacies[$norm]['primary_customer_id'] === 0) {
                    $pharmacies[$norm]['primary_customer_id'] = $custId;
                }
            }
            return $norm;
        }

        return '';
    };

    $validInvoices = [];
    $needsReviewInvoices = [];
    $needsReviewTotalAmount = 0.0;
    $duplicateSkippedCount = 0;

    // 2. Validate, deduplicate, and compute terms/due dates for invoices
    foreach ($invoices as $inv) {
        if ((int)($inv['is_deleted'] ?? 0) === 1) {
            continue;
        }

        $paymentStatus = strtoupper(trim((string)($inv['payment_status'] ?? '')));
        if ($paymentStatus !== '' && strpos($paymentStatus, 'CANCEL') !== false) {
            continue;
        }

        $rawInvNo = trim((string)($inv['inv_no'] ?? ''));
        if (preg_match('/^#?\s*SORD/i', $rawInvNo)) {
            continue;
        }

        $custId = (int)($inv['customerID'] ?? 0);
        $rawAccountName = trim((string)($inv['account_name'] ?? ''));
        $pharmacyKey = $resolvePharmacyKey($custId, $rawAccountName);
        $normInvNo = agingNormalizeInvoiceNo($rawInvNo);
        $amount = is_numeric($inv['total_amount'] ?? null) ? round((float)$inv['total_amount'], 2) : 0.0;
        $rawDate = trim((string)($inv['date'] ?? ''));
        $parsedDate = agingParseDate($rawDate);
        $explicitFlag = ((int)($inv['needs_review'] ?? 0) === 1);
        $resolvedFile = agingResolveInvoiceFile($inv['invoice_file'] ?? null, $custId, $normInvNo, $invoiceFileMap);

        $reasons = [];
        if ($pharmacyKey === '') {
            $reasons[] = 'Unreadable pharmacy name';
        }
        if ($normInvNo === '') {
            $reasons[] = 'Unreadable or PENDING invoice #';
        }
        if ($amount <= 0.0) {
            $reasons[] = 'Unreadable or $0.00 amount';
        }
        if ($parsedDate === null) {
            $reasons[] = 'Unreadable or invalid date';
        }
        if ($explicitFlag && empty($reasons)) {
            $existingReason = trim((string)($inv['review_reason'] ?? ''));
            $reasons[] = $existingReason !== '' ? $existingReason : 'Flagged for review';
        }

        if ($explicitFlag || !empty($reasons)) {
            $needsReviewTotalAmount += max(0.0, $amount);
            if ($pharmacyKey !== '' && isset($pharmacies[$pharmacyKey])) {
                $pharmacies[$pharmacyKey]['needs_review_count']++;
            }
            $needsReviewInvoices[] = [
                'mgptracker_id'  => (int)($inv['mgptracker_id'] ?? 0),
                'customer_id'    => $custId,
                'account_name'   => $pharmacyKey !== '' ? $pharmacyKey : $rawAccountName,
                'inv_no'         => $rawInvNo,
                'date'           => $rawDate,
                'total_amount'   => round(max(0.0, $amount), 2),
                'payment_status' => agingNormalizePaidAlias($inv['payment_status'] ?? ''),
                'notes'          => $inv['notes'] ?? '',
                'review_reason'  => $inv['review_reason'] ?? '',
                'uploaded_by'    => $inv['uploaded_by'] ?? '',
                'invoice_file'   => $resolvedFile,
                'reasons'        => $reasons,
            ];
            continue;
        }

        $dedupeKey = $pharmacyKey . '||' . $normInvNo;
        if (isset($validInvoices[$dedupeKey])) {
            $duplicateSkippedCount++;
            continue;
        }

        // Snapshot terms on invoice take precedence over current customer terms
        $hasSnapDays = isset($inv['terms_days_applied']) && $inv['terms_days_applied'] !== null && $inv['terms_days_applied'] !== '';
        if ($hasSnapDays) {
            $invTerms = agingNormalizeTerms($inv['terms_label_applied'] ?? null, (int)$inv['terms_days_applied']);
        } elseif ($custId > 0 && isset($customerTermsById[$custId])) {
            $invTerms = $customerTermsById[$custId];
        } else {
            $invTerms = agingNormalizeTerms(
                $pharmacies[$pharmacyKey]['terms_label'] ?? null,
                $pharmacies[$pharmacyKey]['terms_days'] ?? null
            );
        }

        $invDateStr = $parsedDate->format('Y-m-d');
        if ($cutoffDate !== null && $invDateStr > $cutoffDate) {
            continue;
        }
        $storedDueObj = agingParseDate($inv['due_date'] ?? null);
        $baseDueDateStr = $storedDueObj !== null
            ? $storedDueObj->format('Y-m-d')
            : (agingComputeDueDate($invDateStr, $invTerms['days']) ?? $invDateStr);

        $overrideDueObj = agingParseDate($inv['due_date_override'] ?? null);
        $isDueOverridden = ($overrideDueObj !== null);
        $effectiveDueStr = $isDueOverridden ? $overrideDueObj->format('Y-m-d') : $baseDueDateStr;
        $entryMonth = substr($effectiveDueStr, 0, 7);

        $validInvoices[$dedupeKey] = [
            'dedupe_key'               => $dedupeKey,
            'mgptracker_id'            => (int)($inv['mgptracker_id'] ?? 0),
            'erp_invoice_id'           => (int)($inv['erp_invoice_id'] ?? 0),
            'customer_id'              => $custId,
            'pharmacy_key'             => $pharmacyKey,
            'inv_no'                   => $rawInvNo,
            'normalized_inv_no'        => $normInvNo,
            'invoice_date'             => $invDateStr,
            'invoice_month'            => substr($invDateStr, 0, 7),
            'terms_label'              => $invTerms['label'],
            'terms_days'               => $invTerms['days'],
            'terms_display'            => $invTerms['display'],
            'base_due_date'            => $baseDueDateStr,
            'due_date_override'        => $isDueOverridden ? $effectiveDueStr : null,
            'due_date_override_by'     => $inv['due_date_override_by'] ?? null,
            'due_date_override_at'     => $inv['due_date_override_at'] ?? null,
            'due_date_override_reason' => $inv['due_date_override_reason'] ?? null,
            'is_due_overridden'        => $isDueOverridden,
            'effective_due_date'       => $effectiveDueStr,
            'entry_month'              => $entryMonth,
            'amount'                   => $amount,
            'raw_payment_status'       => agingNormalizePaidAlias($inv['payment_status'] ?? ''),
            'uploaded_by'              => $inv['uploaded_by'] ?? '',
            'invoice_file'             => $resolvedFile,
        ];
    }

    // 3. Match collected payments by (pharmacy_key, normalized_inv_no)
    $matchedPaymentsByInv = [];
    $unappliedPayments = [];
    $paymentApplicationsLog = [];

    foreach ($payments as $pay) {
        if (!agingIsCollectedPaymentStatus($pay['status'] ?? '')) {
            continue;
        }

        $paidAmt = is_numeric($pay['processed_amount'] ?? null) ? round((float)$pay['processed_amount'], 2) : 0.0;
        if ($paidAmt == 0.0) {
            continue;
        }

        $procId = (int)($pay['proc_trackerid'] ?? 0);
        $custId = (int)($pay['customer_id'] ?? 0);
        $rawPharmName = trim((string)($pay['pharmacy_name'] ?? ''));
        $pharmacyKey = $resolvePharmacyKey($custId, $rawPharmName);
        $rawPayInv = trim((string)($pay['inv_number'] ?? ''));
        $normPayInv = agingNormalizeInvoiceNo($rawPayInv);
        $payDateObj = agingParseDate($pay['date'] ?? null);
        $payDateStr = $payDateObj ? $payDateObj->format('Y-m-d') : '';
        $payMonth = $payDateObj ? $payDateObj->format('Y-m') : '';

        // Future payments after the cutoff date (or selected report month) do not affect this report
        if ($cutoffDate !== null) {
            if ($payDateStr !== '' && $payDateStr > $cutoffDate) {
                continue;
            }
        } elseif ($payMonth !== '' && $payMonth > $validMonth) {
            continue;
        }

        $matchKey = ($pharmacyKey !== '' && $normPayInv !== '') ? ($pharmacyKey . '||' . $normPayInv) : '';
        $matchedInv = ($matchKey !== '' && isset($validInvoices[$matchKey])) ? $validInvoices[$matchKey] : null;

        if ($matchedInv === null) {
            $reason = ($normPayInv === '')
                ? 'Collected payment has missing/unreadable invoice #'
                : 'Prepayment / No matching invoice in tracker yet';
            if ($pharmacyKey !== '' && isset($pharmacies[$pharmacyKey])) {
                $pharmacies[$pharmacyKey]['unapplied_payment_count']++;
            }
            $unappliedPayments[] = [
                'proc_trackerid'     => $procId,
                'customer_id'        => $custId,
                'pharmacy_key'       => $pharmacyKey,
                'pharmacy_name'      => $pharmacyKey !== '' ? $pharmacyKey : $rawPharmName,
                'inv_number'         => $rawPayInv,
                'normalized_inv_no'  => $normPayInv,
                'invoice_file'       => agingResolveInvoiceFile($pay['invoice_file'] ?? null, $custId, $normPayInv, $invoiceFileMap),
                'date'               => $payDateStr,
                'payment_month'      => $payMonth,
                'amount'             => $paidAmt,
                'ccdigit'            => $pay['ccdigit'] ?? '',
                'trans_number'       => $pay['trans_number'] ?? '',
                'status'             => agingNormalizePaidAlias($pay['status'] ?? ''),
                'notes'              => $pay['notes'] ?? '',
                'is_future_prepay'   => false,
                'reason'             => $reason,
            ];
            $paymentApplicationsLog[] = [
                'proc_trackerid'    => $procId,
                'mgptracker_id'     => null,
                'customer_id'       => $custId,
                'pharmacy_key'      => $pharmacyKey !== '' ? $pharmacyKey : agingNormalizePharmacyName($rawPharmName),
                'normalized_inv_no' => $normPayInv,
                'payment_date'      => $payDateStr !== '' ? $payDateStr : $asOfDateStr,
                'payment_month'     => $payMonth !== '' ? $payMonth : $validMonth,
                'applied_month'     => null,
                'amount_applied'    => 0.0,
                'unapplied_amount'  => $paidAmt,
                'status'            => 'unapplied',
                'notes'             => $reason,
            ];
            continue;
        }

        $invEntryMonth = $matchedInv['entry_month'];
        // Payment arrived in/before $validMonth, but invoice has not entered report yet ($invEntryMonth > $validMonth)
        if ($validMonth < $invEntryMonth) {
            $reason = 'Prepayment for ' . $matchedInv['inv_no'] . ' (enters ' . agingFormatMonthLabel($invEntryMonth) . ')';
            $mPk = $matchedInv['pharmacy_key'];
            if ($mPk !== '' && isset($pharmacies[$mPk])) {
                $pharmacies[$mPk]['unapplied_payment_count']++;
            }
            $unappliedPayments[] = [
                'proc_trackerid'     => $procId,
                'mgptracker_id'      => $matchedInv['mgptracker_id'],
                'customer_id'        => $custId > 0 ? $custId : $matchedInv['customer_id'],
                'pharmacy_key'       => $mPk,
                'pharmacy_name'      => $mPk,
                'inv_number'         => $rawPayInv !== '' ? $rawPayInv : $matchedInv['inv_no'],
                'normalized_inv_no'  => $normPayInv,
                'invoice_file'       => $matchedInv['invoice_file'] ?? '',
                'date'               => $payDateStr,
                'payment_month'      => $payMonth,
                'amount'             => $paidAmt,
                'ccdigit'            => $pay['ccdigit'] ?? '',
                'trans_number'       => $pay['trans_number'] ?? '',
                'status'             => agingNormalizePaidAlias($pay['status'] ?? ''),
                'notes'              => $pay['notes'] ?? '',
                'is_future_prepay'   => true,
                'reason'             => $reason,
            ];
            continue;
        }

        $effAppMonth = ($payMonth !== '' && $payMonth > $invEntryMonth) ? $payMonth : $invEntryMonth;
        $isPrepaid = ($payMonth !== '' && ($payMonth < $invEntryMonth || $payDateStr < $matchedInv['invoice_date']));
        $isLate = ($payMonth !== '' && $payMonth > $invEntryMonth);

        $matchedPaymentsByInv[$matchKey][] = [
            'proc_trackerid'    => $procId,
            'customer_id'       => $custId,
            'date'              => $payDateStr,
            'payment_month'     => $payMonth,
            'eff_app_month'     => $effAppMonth,
            'inv_number'        => $rawPayInv !== '' ? $rawPayInv : $matchedInv['inv_no'],
            'normalized_inv_no' => $normPayInv,
            'invoice_file'      => $matchedInv['invoice_file'] ?? '',
            'amount'            => $paidAmt,
            'ccdigit'           => $pay['ccdigit'] ?? '',
            'trans_number'      => $pay['trans_number'] ?? '',
            'status'            => agingNormalizePaidAlias($pay['status'] ?? ''),
            'is_prepaid'        => $isPrepaid,
            'is_late'           => $isLate,
        ];

        $paymentApplicationsLog[] = [
            'proc_trackerid'    => $procId,
            'mgptracker_id'     => $matchedInv['mgptracker_id'],
            'customer_id'       => $custId > 0 ? $custId : $matchedInv['customer_id'],
            'pharmacy_key'      => $matchedInv['pharmacy_key'],
            'normalized_inv_no' => $normPayInv,
            'payment_date'      => $payDateStr !== '' ? $payDateStr : $matchedInv['effective_due_date'],
            'payment_month'     => $payMonth !== '' ? $payMonth : $effAppMonth,
            'applied_month'     => $effAppMonth,
            'amount_applied'    => $paidAmt,
            'unapplied_amount'  => 0.0,
            'status'            => 'applied',
            'notes'             => $isPrepaid ? 'Prepaid auto-applied' : ($isLate ? 'Late payment applied' : 'Applied'),
        ];
    }

    // 3b. Index non-reversed Credit Memo Applications by target invoice
    $creditsByMtId = [];
    $creditsByErpId = [];
    $creditsByNormKey = [];
    foreach ($creditApplications as $cma) {
        if ((int)($cma['is_reversed'] ?? 0) === 1) {
            continue;
        }
        $cmaAmt = round((float)($cma['applied_amount'] ?? 0), 2);
        if ($cmaAmt <= 0.004) {
            continue;
        }
        $appDateObj = agingParseDate($cma['applied_at'] ?? null);
        $appDateStr = $appDateObj ? $appDateObj->format('Y-m-d') : '';
        $appMonth = $appDateObj ? $appDateObj->format('Y-m') : '';
        if ($cutoffDate !== null && $appDateStr !== '' && $appDateStr > $cutoffDate) {
            continue;
        } elseif ($cutoffDate === null && $appMonth !== '' && $appMonth > $validMonth) {
            continue;
        }

        $cmaEntry = [
            'amount'    => $cmaAmt,
            'date'      => $appDateStr,
            'app_month' => $appMonth,
            'credit_no' => trim((string)($cma['credit_no'] ?? '')),
        ];
        $mtId = (int)($cma['mgptracker_id'] ?? 0);
        $erpId = (int)($cma['erp_invoice_id'] ?? 0);
        $cCustId = (int)($cma['customer_id'] ?? 0);
        $cPharmKey = $resolvePharmacyKey($cCustId, (string)($cma['pharmacy_name'] ?? ''));
        $cNormInv = agingNormalizeInvoiceNo($cma['invoice_no'] ?? '');

        if ($mtId > 0) {
            $creditsByMtId[$mtId][] = $cmaEntry;
        } elseif ($erpId > 0) {
            $creditsByErpId[$erpId][] = $cmaEntry;
        } elseif ($cPharmKey !== '' && $cNormInv !== '') {
            $creditsByNormKey[$cPharmKey . '||' . $cNormInv][] = $cmaEntry;
        }
    }

    // 4. Evaluate each valid invoice for $validMonth (future, carry-over, current month, collected, buckets)
    foreach ($validInvoices as $dedupeKey => $inv) {
        $pk = $inv['pharmacy_key'];
        $entryMonth = $inv['entry_month'];

        if ($entryMonth > $validMonth) {
            if ($inv['invoice_month'] <= $validMonth) {
                $pharmacies[$pk]['future_invoices'][] = [
                    'mgptracker_id'            => $inv['mgptracker_id'],
                    'inv_no'                   => $inv['inv_no'],
                    'normalized_inv_no'        => $inv['normalized_inv_no'],
                    'date'                     => $inv['invoice_date'],
                    'terms_label'              => $inv['terms_label'],
                    'terms_days'               => $inv['terms_days'],
                    'terms_display'            => $inv['terms_display'],
                    'due_date'                 => $inv['effective_due_date'],
                    'base_due_date'            => $inv['base_due_date'],
                    'due_date_override'        => $inv['due_date_override'],
                    'is_due_overridden'        => $inv['is_due_overridden'],
                    'due_date_override_by'     => $inv['due_date_override_by'],
                    'due_date_override_reason' => $inv['due_date_override_reason'],
                    'amount'                   => $inv['amount'],
                    'open_amount'              => $inv['amount'],
                    'paid_in_month'            => 0.0,
                    'remaining_balance'        => $inv['amount'],
                    'age_days'                 => agingComputeAgeFromDueDate($inv['effective_due_date'], $asOfDateObj),
                    'true_age_days'            => agingComputeAgeFromDueDate($inv['effective_due_date'], $todayMidnight),
                    'bucket'                   => 'future',
                    'bucket_label'             => 'Not Yet Due',
                    'paid_status'              => 'NOT YET DUE',
                    'payment_date'             => '',
                    'orig_month'               => $entryMonth,
                    'orig_month_label'         => agingFormatMonthLabel($entryMonth),
                    'tags'                     => ['Not yet due - appears in ' . agingFormatMonthLabel($entryMonth)],
                    'invoice_file'             => $inv['invoice_file'],
                ];
            }
            continue;
        }

        if ($rangeStart !== null && $inv['effective_due_date'] < $rangeStart && $inv['invoice_date'] < $rangeStart) {
            continue;
        }

        $invPayments = $matchedPaymentsByInv[$dedupeKey] ?? [];
        $paidBefore = 0.0;
        $paidInMonth = 0.0;
        $paymentsInMonth = [];
        $hasPrepaidInMonth = false;
        $latestPayDate = '';

        foreach ($invPayments as $mp) {
            $mpDate = (string)($mp['date'] ?? '');
            if ($rangeStart !== null) {
                if ($mpDate !== '' && $mpDate < $rangeStart && $inv['effective_due_date'] < $rangeStart) {
                    $paidBefore += $mp['amount'];
                } else {
                    $paidInMonth += $mp['amount'];
                    $paymentsInMonth[] = $mp;
                    if ($mp['is_prepaid'] || ($mpDate !== '' && $mpDate < $rangeStart)) {
                        $hasPrepaidInMonth = true;
                    }
                    if ($mpDate !== '' && ($latestPayDate === '' || strcmp($mpDate, $latestPayDate) > 0)) {
                        $latestPayDate = $mpDate;
                    }
                }
            } elseif ($mp['eff_app_month'] < $validMonth) {
                $paidBefore += $mp['amount'];
            } elseif ($mp['eff_app_month'] === $validMonth) {
                $paidInMonth += $mp['amount'];
                $paymentsInMonth[] = $mp;
                if ($mp['is_prepaid']) {
                    $hasPrepaidInMonth = true;
                }
                if ($mpDate !== '' && ($latestPayDate === '' || strcmp($mpDate, $latestPayDate) > 0)) {
                    $latestPayDate = $mpDate;
                }
            }
        }

        $invCreditApps = [];
        if ((int)$inv['mgptracker_id'] > 0 && isset($creditsByMtId[(int)$inv['mgptracker_id']])) {
            $invCreditApps = $creditsByMtId[(int)$inv['mgptracker_id']];
        } elseif ((int)($inv['erp_invoice_id'] ?? 0) > 0 && isset($creditsByErpId[(int)$inv['erp_invoice_id']])) {
            $invCreditApps = $creditsByErpId[(int)$inv['erp_invoice_id']];
        } elseif (isset($creditsByNormKey[$dedupeKey])) {
            $invCreditApps = $creditsByNormKey[$dedupeKey];
        }

        $creditBefore = 0.0;
        $creditInMonth = 0.0;
        foreach ($invCreditApps as $cmaItem) {
            $cDate = (string)($cmaItem['date'] ?? '');
            $cMonth = (string)($cmaItem['app_month'] ?? '');
            if ($rangeStart !== null) {
                if ($cDate !== '' && $cDate < $rangeStart && $inv['effective_due_date'] < $rangeStart) {
                    $creditBefore += $cmaItem['amount'];
                } else {
                    $creditInMonth += $cmaItem['amount'];
                }
            } elseif ($cMonth !== '' && $cMonth < $validMonth && $entryMonth < $validMonth) {
                $creditBefore += $cmaItem['amount'];
            } else {
                $creditInMonth += $cmaItem['amount'];
            }
        }
        $creditBefore = round($creditBefore, 2);
        $creditInMonth = round($creditInMonth, 2);
        $totalCreditAppliedOnInv = round($creditBefore + $creditInMonth, 2);

        $paidBefore = round($paidBefore, 2);
        $paidInMonth = round($paidInMonth, 2);
        $openAtStart = round(max(0.0, $inv['amount'] - $paidBefore - $creditBefore), 2);
        $isPriorCarry = ($rangeStart !== null)
            ? ($inv['effective_due_date'] < $rangeStart)
            : ($entryMonth < $validMonth);

        // Already settled in a prior month/period -> stops carrying over
        if ($isPriorCarry && $openAtStart <= 0.004) {
            // If an extra payment still arrived this month against an already-settled invoice, record as overpayment credit
            if (abs($paidInMonth) >= 0.005) {
                $pharmacies[$pk]['collected'] += $paidInMonth;
                $pharmacies[$pk]['payment_count'] += count($paymentsInMonth);
                foreach ($paymentsInMonth as $mp) {
                    $pharmacies[$pk]['payments'][] = $mp;
                }
                $pharmacies[$pk]['row_notes'][] = 'Overpayment credit: ' . $inv['inv_no'];
                $pharmacies[$pk]['invoices'][] = [
                    'mgptracker_id'            => $inv['mgptracker_id'],
                    'inv_no'                   => $inv['inv_no'],
                    'normalized_inv_no'        => $inv['normalized_inv_no'],
                    'date'                     => $inv['invoice_date'],
                    'terms_label'              => $inv['terms_label'],
                    'terms_days'               => $inv['terms_days'],
                    'terms_display'            => $inv['terms_display'],
                    'due_date'                 => $inv['effective_due_date'],
                    'base_due_date'            => $inv['base_due_date'],
                    'due_date_override'        => $inv['due_date_override'],
                    'is_due_overridden'        => $inv['is_due_overridden'],
                    'due_date_override_by'     => $inv['due_date_override_by'],
                    'due_date_override_reason' => $inv['due_date_override_reason'],
                    'amount'                   => $inv['amount'],
                    'open_amount'              => 0.0,
                    'paid_in_month'            => $paidInMonth,
                    'remaining_balance'        => round(-$paidInMonth, 2),
                    'age_days'                 => agingComputeAgeFromDueDate($inv['effective_due_date'], $asOfDateObj),
                    'true_age_days'            => agingComputeAgeFromDueDate($inv['effective_due_date'], $todayMidnight),
                    'bucket'                   => 'current',
                    'bucket_label'             => 'Credit',
                    'paid_status'              => 'OVERPAID (CREDIT)',
                    'payment_date'             => $latestPayDate,
                    'orig_month'               => $entryMonth,
                    'orig_month_label'         => agingFormatMonthLabel($entryMonth),
                    'tags'                     => ['Overpayment / Credit'],
                    'invoice_file'             => $inv['invoice_file'],
                ];
            }
            continue;
        }

        $grossDueInMonth = $isPriorCarry ? $openAtStart : $inv['amount'];
        $dueInMonth = max(0.0, round($grossDueInMonth - $creditInMonth, 2));
        $ageDays = agingComputeAgeFromDueDate($inv['effective_due_date'], $asOfDateObj);
        $trueAgeDays = agingComputeAgeFromDueDate($inv['effective_due_date'], $todayMidnight);
        $bucket = agingResolveBucket((int)$ageDays);

        $pharmacies[$pk][$bucket] += $dueInMonth;
        $pharmacies[$pk]['total_due'] += $dueInMonth;
        $pharmacies[$pk]['collected'] += $paidInMonth;
        $pharmacies[$pk]['invoice_count']++;
        $pharmacies[$pk]['payment_count'] += count($paymentsInMonth);

        foreach ($paymentsInMonth as $mp) {
            $pharmacies[$pk]['payments'][] = $mp;
        }

        $remainingAtEom = round($dueInMonth - $paidInMonth, 2);
        $tags = [];
        if ($entryMonth < $validMonth) {
            $tags[] = 'Carry-over (orig. month: ' . agingFormatMonthLabel($entryMonth) . ')';
        }
        if ($paidInMonth > 0.0 && $entryMonth < $validMonth) {
            $tags[] = 'Paid late (orig. month: ' . agingFormatMonthLabel($entryMonth) . ')';
        }
        if ($hasPrepaidInMonth) {
            $tags[] = 'Prepaid';
            $pharmacies[$pk]['row_notes'][] = 'Prepaid applied: ' . $inv['inv_no'];
        }
        if ($totalCreditAppliedOnInv > 0.004) {
            $tags[] = 'Credit Memo Applied ($' . number_format($totalCreditAppliedOnInv, 2) . ')';
        }
        if ($remainingAtEom < -0.004) {
            $tags[] = 'Overpayment / Credit';
        }
        if ($inv['is_due_overridden']) {
            $tags[] = 'Due Date Overridden';
        }

        if ($remainingAtEom < -0.004) {
            $paidStatus = 'OVERPAID (CREDIT)';
        } elseif ($remainingAtEom <= 0.004) {
            $paidStatus = 'PAID';
        } elseif ($paidInMonth > 0.0 || $paidBefore > 0.0 || $totalCreditAppliedOnInv > 0.004) {
            $paidStatus = 'PARTIAL';
        } else {
            $paidStatus = 'UNPAID';
        }

        $pharmacies[$pk]['invoices'][] = [
            'mgptracker_id'            => $inv['mgptracker_id'],
            'inv_no'                   => $inv['inv_no'],
            'normalized_inv_no'        => $inv['normalized_inv_no'],
            'date'                     => $inv['invoice_date'],
            'terms_label'              => $inv['terms_label'],
            'terms_days'               => $inv['terms_days'],
            'terms_display'            => $inv['terms_display'],
            'due_date'                 => $inv['effective_due_date'],
            'base_due_date'            => $inv['base_due_date'],
            'due_date_override'        => $inv['due_date_override'],
            'is_due_overridden'        => $inv['is_due_overridden'],
            'due_date_override_by'     => $inv['due_date_override_by'],
            'due_date_override_reason' => $inv['due_date_override_reason'],
            'amount'                   => $inv['amount'],
            'credit_applied'           => $totalCreditAppliedOnInv,
            'open_amount'              => round($dueInMonth, 2),
            'paid_in_month'            => $paidInMonth,
            'remaining_balance'        => $remainingAtEom,
            'age_days'                 => $ageDays,
            'true_age_days'            => $trueAgeDays,
            'bucket'                   => $bucket,
            'bucket_label'             => agingBucketLabel($bucket),
            'paid_status'              => $paidStatus,
            'payment_date'             => $latestPayDate,
            'orig_month'               => $entryMonth,
            'orig_month_label'         => agingFormatMonthLabel($entryMonth),
            'tags'                     => $tags,
            'invoice_file'             => $inv['invoice_file'],
        ];
    }

    // 5. Finalize rounding, Balance = Total Due - Collected, multi-bucket/green flags, and A-Z default sort
    $bucketKeys = ['current', '1_10', '11_30', '31_60', '61_90', '90_plus'];
    $rows = array_values($pharmacies);
    foreach ($rows as &$row) {
        $nonZeroBuckets = 0;
        foreach ($bucketKeys as $bk) {
            $row[$bk] = round($row[$bk], 2);
            if (abs($row[$bk]) >= 0.005) {
                $nonZeroBuckets++;
            }
        }
        $row['total_due'] = round($row['total_due'], 2);
        $row['collected'] = round($row['collected'], 2);
        $row['balance'] = round($row['total_due'] - $row['collected'], 2);
        $row['bucket_count_nonzero'] = $nonZeroBuckets;
        $row['has_multi_buckets'] = ($nonZeroBuckets > 1);
        $row['has_positive_balance'] = ($row['balance'] > 0.004);
        $row['is_credit'] = ($row['balance'] < -0.004);
        $row['row_notes'] = array_values(array_unique($row['row_notes']));
        $row['row_notes_text'] = implode('; ', $row['row_notes']);

        usort($row['invoices'], static function ($a, $b) {
            return strcmp((string)$b['due_date'], (string)$a['due_date']);
        });
        usort($row['future_invoices'], static function ($a, $b) {
            return strcmp((string)$a['due_date'], (string)$b['due_date']);
        });
        usort($row['payments'], static function ($a, $b) {
            return strcmp((string)$b['date'], (string)$a['date']);
        });
    }
    unset($row);

    usort($rows, static function ($a, $b) {
        return strcmp($a['pharmacy_name'], $b['pharmacy_name']);
    });

    usort($termsNotSetItems, static function ($a, $b) {
        return strcmp($a['pharmacy_name'], $b['pharmacy_name']);
    });

    $unappliedTotal = 0.0;
    foreach ($unappliedPayments as $up) {
        $unappliedTotal += (float)($up['amount'] ?? 0);
    }

    agingEnrichRowsWithCreditMemos($rows, $creditMemos, $asOfDateStr, $validMonth, $rangeStart);

    $grandTotals = agingComputeGrandTotals($rows);

    return [
        'month'                    => $validMonth,
        'month_label'              => agingFormatMonthLabel($validMonth),
        'as_of_date'               => $asOfDateStr,
        'is_custom_date'           => ($cutoffDate !== null),
        'custom_date'              => $cutoffDate,
        'date_from'                => $rangeStart,
        'date_to'                  => ($rangeStart !== null ? $cutoffDate : null),
        'default_as_of_day'        => $defaultAsOfDay,
        'timezone'                 => AGING_TIMEZONE,
        'period'                   => array_merge([
            'id'            => null,
            'month'         => $validMonth,
            'as_of_date'    => $asOfDateStr,
            'status'        => 'open',
            'closed_at'     => null,
            'closed_by'     => null,
            'reopened_at'   => null,
            'reopened_by'   => null,
            'reopen_reason' => null,
        ], $periodMeta),
        'rows'                     => $rows,
        'grand_totals'             => $grandTotals,
        'summary_report'           => agingComputeSummaryReport($grandTotals, $validMonth, $rangeStart, $cutoffDate),
        'duplicate_skipped_count'  => $duplicateSkippedCount,
        'payment_applications_log' => $paymentApplicationsLog,
        'needs_review'             => [
            'count'                 => count($needsReviewInvoices),
            'total_amount'          => round($needsReviewTotalAmount, 2),
            'unapplied_count'       => count($unappliedPayments),
            'unapplied_total'       => round($unappliedTotal, 2),
            'terms_not_set_count'   => count($termsNotSetItems),
            'total_attention_count' => count($needsReviewInvoices) + count($unappliedPayments) + count($termsNotSetItems),
            'items'                 => $needsReviewInvoices,
            'invoices'              => $needsReviewInvoices,
            'unapplied_payments'    => $unappliedPayments,
            'terms_not_set'         => $termsNotSetItems,
        ],
    ];
}

/**
 * Create an immutable in-memory snapshot payload from a computed report (used for DB closing & unit tests).
 */
function agingCreateFrozenSnapshotPayload(array $report, string $closedBy, string $closedAt): array
{
    $frozenRows = [];
    foreach ($report['rows'] as $row) {
        $frozenRows[] = $row;
    }
    $grandTotals = agingComputeGrandTotals($frozenRows);

    return [
        'month'             => $report['month'],
        'month_label'       => $report['month_label'],
        'as_of_date'        => $report['as_of_date'],
        'default_as_of_day' => $report['default_as_of_day'],
        'timezone'          => $report['timezone'],
        'period'            => [
            'id'            => $report['period']['id'] ?? null,
            'month'         => $report['month'],
            'as_of_date'    => $report['as_of_date'],
            'status'        => 'closed',
            'closed_at'     => $closedAt,
            'closed_by'     => $closedBy,
            'reopened_at'   => $report['period']['reopened_at'] ?? null,
            'reopened_by'   => $report['period']['reopened_by'] ?? null,
            'reopen_reason' => $report['period']['reopen_reason'] ?? null,
        ],
        'rows'              => $frozenRows,
        'grand_totals'      => $grandTotals,
        'summary_report'    => agingComputeSummaryReport($grandTotals, (string)$report['month']),
        'needs_review'      => $report['needs_review'],
    ];
}

/**
 * Filter & sort aging rows consistently for API responses, PDFs, and Excel/CSV exports.
 */
function agingFilterAndSortRows(array $rows, array $params): array
{
    $search = mb_strtoupper(trim((string)($params['search'] ?? '')), 'UTF-8');
    $quickMode = trim((string)($params['quick_filter'] ?? 'all'));
    $onlyNeedsReview = in_array(strtolower(trim((string)($params['only_needs_review'] ?? ''))), ['1', 'true', 'yes'], true);

    $numericCols = ['current', '1_10', '11_30', '31_60', '61_90', '90_plus', 'total_due', 'collected', 'balance'];

    $filtered = array_filter($rows, static function ($row) use ($search, $quickMode, $onlyNeedsReview, $params, $numericCols) {
        if ($onlyNeedsReview
            && ($row['terms_is_set'] ?? true) !== false
            && (int)($row['needs_review_count'] ?? 0) <= 0
            && (int)($row['unapplied_payment_count'] ?? 0) <= 0
        ) {
            return false;
        }

        if ($search !== '' && mb_strpos($row['pharmacy_name'], $search, 0, 'UTF-8') === false) {
            return false;
        }

        if ($quickMode === 'nonzero_balance' && (float)$row['balance'] <= 0.004) {
            return false;
        } elseif ($quickMode === 'nonzero_due' && (float)$row['total_due'] <= 0.0) {
            return false;
        } elseif ($quickMode === 'multi_bucket' && empty($row['has_multi_buckets'])) {
            return false;
        } elseif ($quickMode === 'with_cm' && (int)($row['credit_memo_count'] ?? 0) <= 0) {
            return false;
        }

        $fPharm = mb_strtoupper(trim((string)($params['f_pharmacy'] ?? '')), 'UTF-8');
        if ($fPharm !== '' && mb_strpos($row['pharmacy_name'], $fPharm, 0, 'UTF-8') === false) {
            return false;
        }

        foreach ($numericCols as $col) {
            $val = (float)($row[$col] ?? 0.0);
            $mode = trim((string)($params['f_' . $col . '_mode'] ?? 'all'));
            if ($mode === 'nonzero' && abs($val) < 0.005) {
                return false;
            } elseif ($mode === 'zero' && abs($val) >= 0.005) {
                return false;
            } elseif ($mode === 'negative' && $val >= 0.0) {
                return false;
            }

            $minRaw = trim((string)($params['f_' . $col . '_min'] ?? ''));
            $maxRaw = trim((string)($params['f_' . $col . '_max'] ?? ''));
            if ($minRaw !== '' && is_numeric($minRaw) && $val < (float)$minRaw) {
                return false;
            }
            if ($maxRaw !== '' && is_numeric($maxRaw) && $val > (float)$maxRaw) {
                return false;
            }
        }

        return true;
    });

    $filtered = array_values($filtered);

    $sortCol = trim((string)($params['sort_col'] ?? 'pharmacy_name'));
    $sortDir = strtolower(trim((string)($params['sort_dir'] ?? 'asc'))) === 'desc' ? 'desc' : 'asc';
    $allowedSortCols = array_merge(['pharmacy_name'], $numericCols);
    if (!in_array($sortCol, $allowedSortCols, true)) {
        $sortCol = 'pharmacy_name';
    }

    usort($filtered, static function ($a, $b) use ($sortCol, $sortDir) {
        if ($sortCol === 'pharmacy_name') {
            $cmp = strcmp($a['pharmacy_name'], $b['pharmacy_name']);
        } else {
            $va = (float)($a[$sortCol] ?? 0);
            $vb = (float)($b[$sortCol] ?? 0);
            $cmp = $va <=> $vb;
            if ($cmp === 0) {
                $cmp = strcmp($a['pharmacy_name'], $b['pharmacy_name']);
            }
        }
        return $sortDir === 'desc' ? -$cmp : $cmp;
    });

    return $filtered;
}

/**
 * Build active filter description strings from Aging Report query parameters.
 */
function agingDescribeActiveFilters(array $params): array
{
    $notes = [];

    $search = trim((string)($params['search'] ?? ''));
    if ($search !== '') {
        $notes[] = 'Search: "' . $search . '"';
    }

    $quick = trim((string)($params['quick_filter'] ?? 'all'));
    $quickLabels = [
        'nonzero_due'     => 'With Invoices (> $0)',
        'nonzero_balance' => 'Balance > $0',
        'multi_bucket'    => 'Multiple Buckets',
        'with_cm'         => 'With Credit Memo',
    ];
    if (isset($quickLabels[$quick])) {
        $notes[] = 'Filter: ' . $quickLabels[$quick];
    }

    $onlyNeedsReview = in_array(strtolower(trim((string)($params['only_needs_review'] ?? ''))), ['1', 'true', 'yes'], true);
    if ($onlyNeedsReview) {
        $notes[] = 'Needs Review Only';
    }

    $fPharm = trim((string)($params['f_pharmacy'] ?? ''));
    if ($fPharm !== '') {
        $notes[] = 'Pharmacy contains: "' . $fPharm . '"';
    }

    $colLabels = [
        'current'   => 'Current',
        '1_10'      => '1-10',
        '11_30'     => '11-30',
        '31_60'     => '31-60',
        '61_90'     => '61-90',
        '90_plus'   => '90+',
        'total_due' => 'Total Due',
        'collected' => 'Collected',
        'balance'   => 'Balance',
    ];
    $modeLabels = [
        'nonzero'  => 'Non-Zero',
        'zero'     => 'Zero / Blank',
        'negative' => 'Negative (< $0)',
    ];

    $fmtAmt = static function (float $amount): string {
        return ($amount < -0.004 ? '-$' : '$') . number_format(abs($amount), 2);
    };

    foreach ($colLabels as $col => $label) {
        $mode = trim((string)($params["f_{$col}_mode"] ?? 'all'));
        $minRaw = trim((string)($params["f_{$col}_min"] ?? ''));
        $maxRaw = trim((string)($params["f_{$col}_max"] ?? ''));

        $parts = [];
        if (isset($modeLabels[$mode])) {
            $parts[] = $modeLabels[$mode];
        }
        if ($minRaw !== '' && is_numeric($minRaw)) {
            $parts[] = 'Min ' . $fmtAmt((float)$minRaw);
        }
        if ($maxRaw !== '' && is_numeric($maxRaw)) {
            $parts[] = 'Max ' . $fmtAmt((float)$maxRaw);
        }
        if (!empty($parts)) {
            $notes[] = $label . ': ' . implode(', ', $parts);
        }
    }

    return $notes;
}

