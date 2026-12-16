<?php
/**
 * Shared Aging Report Service
 *
 * Single source of truth for:
 * - America/New_York (US/Eastern) date, month-boundary & DST-safe age calculations
 * - Customer payment terms (AUTOPAY, NET15, NET30, CUSTOM) & invoice snapshot terms
 * - Pharmacy name & invoice number normalization (ID-first join, normalized name fallback)
 * - Monthly terms-based aging (due_date entry month, as_of_date freezing, multi-month carry-over)
 * - Early (prepayment), on-time, partial, late, and overpayment handling
 * - Open/Closed monthly snapshots, due date overrides, terms edits & audit logging
 */

date_default_timezone_set('America/New_York');

const AGING_TIMEZONE = 'America/New_York';
const AGING_DEFAULT_TERMS_DAYS = 30;
const AGING_DEFAULT_TERMS_LABEL = 'NET30';
const AGING_DEFAULT_AUTOPAY_DAYS = 8;
const AGING_DEFAULT_AS_OF_DAY = 31;

/**
 * Determine whether a user is authorized to reopen a closed Aging Report month.
 * Allowed:
 * - Any ADMIN user
 * - ACCOUNTING users with `user.can_manage_aging_periods = 1`
 */
function agingCanUserReopenMonth(?mysqli $conn, string $userRole, ?int $userId = null): bool
{
    $roleUpper = strtoupper(trim($userRole));
    if ($roleUpper === 'ADMIN') {
        return true;
    }

    if ($roleUpper !== 'ACCOUNTING') {
        return false;
    }

    $uid = $userId ?? (int)($_SESSION['user_id'] ?? 0);
    if ($uid <= 0 || !$conn instanceof mysqli) {
        return false;
    }

    if (!agingHasColumn($conn, 'user', 'can_manage_aging_periods')) {
        return false;
    }

    $stmt = @$conn->prepare('SELECT can_manage_aging_periods FROM `user` WHERE emp_id = ? LIMIT 1');
    if (!$stmt) {
        return false;
    }
    $stmt->bind_param('i', $uid);
    $stmt->execute();
    $res = $stmt->get_result();
    $row = $res ? $res->fetch_assoc() : null;
    $stmt->close();

    return !empty($row) && (int)($row['can_manage_aging_periods'] ?? 0) === 1;
}

/**
 * Determine whether a user is authorized to close an Aging Report month.
 * Allowed:
 * - Any ADMIN user
 * - ACCOUNTING users with `user.can_manage_aging_periods = 1`
 */
function agingCanUserCloseMonth(?mysqli $conn, string $userRole, ?int $userId = null): bool
{
    return agingCanUserReopenMonth($conn, $userRole, $userId);
}

/**
 * Sync the MySQL connection session time_zone to America/New_York's current UTC offset
 * so CURDATE() / NOW() / DATE() in SQL queries never drift to Asia/Manila or UTC.
 */
function agingSyncMysqlTimezone(mysqli $conn): void
{
    static $synced = [];
    $id = spl_object_id($conn);
    if (isset($synced[$id])) {
        return;
    }

    date_default_timezone_set(AGING_TIMEZONE);
    $tz = new DateTimeZone(AGING_TIMEZONE);
    $offset = (new DateTimeImmutable('now', $tz))->format('P');
    @$conn->query("SET time_zone = '" . $conn->real_escape_string($offset) . "'");
    $synced[$id] = true;
}

/**
 * Compute "today" once per request in America/New_York at midnight (00:00:00).
 * Accepts an optional Y-m-d or Y-m-d H:i:s override for deterministic testing.
 */
function agingGetToday(?string $overrideYmd = null): DateTimeImmutable
{
    date_default_timezone_set(AGING_TIMEZONE);
    $tz = new DateTimeZone(AGING_TIMEZONE);
    if ($overrideYmd !== null && trim($overrideYmd) !== '') {
        $raw = trim($overrideYmd);
        $dt = DateTimeImmutable::createFromFormat('!Y-m-d', $raw, $tz);
        if ($dt !== false) {
            return $dt;
        }
        $dtFull = DateTimeImmutable::createFromFormat('Y-m-d H:i:s', $raw, $tz);
        if ($dtFull !== false) {
            return $dtFull->setTime(0, 0, 0);
        }
    }
    return (new DateTimeImmutable('now', $tz))->setTime(0, 0, 0);
}

/**
 * Resolve YYYY-MM from a timestamp or date string strictly in America/New_York.
 * Ensures 23:59:59 vs 00:00:00 Eastern boundaries never shift months.
 */
function agingResolveMonthFromTimestamp(?string $timestampStr = null): string
{
    date_default_timezone_set(AGING_TIMEZONE);
    $tz = new DateTimeZone(AGING_TIMEZONE);
    $raw = trim((string)$timestampStr);
    if ($raw === '') {
        return (new DateTimeImmutable('now', $tz))->format('Y-m');
    }

    foreach (['Y-m-d H:i:s', 'Y-m-d\TH:i:sP', 'Y-m-d\TH:i:s', '!Y-m-d'] as $fmt) {
        $dt = DateTimeImmutable::createFromFormat($fmt, $raw, $tz);
        if ($dt !== false) {
            return $dt->setTimezone($tz)->format('Y-m');
        }
    }

    try {
        return (new DateTimeImmutable($raw, $tz))->setTimezone($tz)->format('Y-m');
    } catch (Throwable $e) {
        return (new DateTimeImmutable('now', $tz))->format('Y-m');
    }
}

/**
 * Parse a Y-m-d date string strictly in America/New_York at 00:00:00.
 * Returns null for empty, '0000-00-00', pre-2000, or invalid calendar dates.
 */
function agingParseDate(?string $dateStr): ?DateTimeImmutable
{
    $trimmed = trim((string)$dateStr);
    if ($trimmed === '' || $trimmed === '0000-00-00') {
        return null;
    }

    if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $trimmed)) {
        return null;
    }

    $tz = new DateTimeZone(AGING_TIMEZONE);
    $dt = DateTimeImmutable::createFromFormat('!Y-m-d', $trimmed, $tz);
    if ($dt === false || $dt->format('Y-m-d') !== $trimmed) {
        return null;
    }

    if ((int)$dt->format('Y') < 2000) {
        return null;
    }

    return $dt;
}

/**
 * Validate a YYYY-MM month string. Returns normalized YYYY-MM or null.
 */
function agingParseMonth(?string $ym): ?string
{
    $trimmed = trim((string)$ym);
    if (!preg_match('/^(\d{4})-(0[1-9]|1[0-2])$/', $trimmed)) {
        return null;
    }
    return $trimmed;
}

/**
 * Format YYYY-MM as "September 2026".
 */
function agingFormatMonthLabel(string $ym): string
{
    $valid = agingParseMonth($ym);
    if ($valid === null) {
        return $ym;
    }
    $tz = new DateTimeZone(AGING_TIMEZONE);
    $dt = DateTimeImmutable::createFromFormat('!Y-m-d', $valid . '-01', $tz);
    return $dt ? $dt->format('F Y') : $ym;
}

/**
 * Return start date, end date, and number of days for YYYY-MM in America/New_York.
 */
function agingGetMonthBounds(string $ym): array
{
    $valid = agingParseMonth($ym) ?? agingGetToday()->format('Y-m');
    $tz = new DateTimeZone(AGING_TIMEZONE);
    $first = DateTimeImmutable::createFromFormat('!Y-m-d', $valid . '-01', $tz);
    $daysInMonth = (int)$first->format('t');
    $last = $first->setDate((int)$first->format('Y'), (int)$first->format('m'), $daysInMonth);

    return [
        'month'         => $valid,
        'start'         => $first->format('Y-m-d'),
        'end'           => $last->format('Y-m-d'),
        'days_in_month' => $daysInMonth,
    ];
}

/**
 * Resolve the as-of date (Y-m-d) for a given YYYY-MM period.
 * Uses $customAsOfDate if valid within $ym; otherwise clamps $defaultDayOfMonth (1..31) to month length.
 */
function agingResolvePeriodAsOfDate(string $ym, int $defaultDayOfMonth = AGING_DEFAULT_AS_OF_DAY, ?string $customAsOfDate = null): string
{
    $bounds = agingGetMonthBounds($ym);
    if ($customAsOfDate !== null && trim($customAsOfDate) !== '') {
        $parsed = agingParseDate($customAsOfDate);
        if ($parsed !== null && $parsed->format('Y-m') === $bounds['month']) {
            return $parsed->format('Y-m-d');
        }
    }

    $clampedDay = max(1, min($bounds['days_in_month'], $defaultDayOfMonth));
    return sprintf('%s-%02d', $bounds['month'], $clampedDay);
}

/**
 * Normalize customer/invoice payment terms into canonical label, days, is_set flag, and display text.
 * Supports: AUTOPAY (custom days, default 8), NET15 (15), NET30 (30), CUSTOM (N days).
 * Unset terms default to NET30 (30 days) with is_set = false.
 */
function agingNormalizeTerms(?string $label, $days = null): array
{
    $rawLabel = strtoupper(trim((string)$label));
    $hasDays = ($days !== null && $days !== '' && is_numeric($days) && (int)$days >= 0);
    $intDays = $hasDays ? (int)$days : null;

    if ($rawLabel === '' && $intDays === null) {
        return [
            'label'   => AGING_DEFAULT_TERMS_LABEL,
            'days'    => AGING_DEFAULT_TERMS_DAYS,
            'is_set'  => false,
            'display' => 'NET30 (Default - Not Set)',
        ];
    }

    if (strpos($rawLabel, 'RECEIPT') !== false || $rawLabel === 'COD' || strpos($rawLabel, 'AUTOPAY COD') !== false) {
        return [
            'label'   => 'CUSTOM',
            'days'    => 0,
            'is_set'  => true,
            'display' => 'Due on receipt (0d)',
        ];
    }

    if (strpos($rawLabel, 'AUTOPAY') === 0) {
        $d = $intDays ?? AGING_DEFAULT_AUTOPAY_DAYS;
        return [
            'label'   => 'AUTOPAY',
            'days'    => $d,
            'is_set'  => true,
            'display' => "AUTOPAY ({$d}d)",
        ];
    }

    if ($rawLabel === 'NET15' || $rawLabel === 'NET 15') {
        $d = $intDays ?? 15;
        return [
            'label'   => 'NET15',
            'days'    => $d,
            'is_set'  => true,
            'display' => 'NET15',
        ];
    }

    if ($rawLabel === 'NET30' || $rawLabel === 'NET 30') {
        $d = $intDays ?? 30;
        return [
            'label'   => 'NET30',
            'days'    => $d,
            'is_set'  => true,
            'display' => 'NET30',
        ];
    }

    if ($rawLabel === 'CUSTOM') {
        $d = $intDays ?? AGING_DEFAULT_TERMS_DAYS;
        return [
            'label'   => 'CUSTOM',
            'days'    => $d,
            'is_set'  => true,
            'display' => "CUSTOM ({$d}d)",
        ];
    }

    if (preg_match('/^NET\s*(\d+)$/', $rawLabel, $m)) {
        $d = $intDays ?? (int)$m[1];
        $normLabel = ($d === 15) ? 'NET15' : (($d === 30) ? 'NET30' : 'CUSTOM');
        return [
            'label'   => $normLabel,
            'days'    => $d,
            'is_set'  => true,
            'display' => ($normLabel === 'CUSTOM') ? "NET{$d} ({$d}d)" : $normLabel,
        ];
    }

    if ($intDays !== null) {
        $normLabel = ($intDays === 15) ? 'NET15' : (($intDays === 30) ? 'NET30' : 'CUSTOM');
        return [
            'label'   => $normLabel,
            'days'    => $intDays,
            'is_set'  => true,
            'display' => ($normLabel === 'CUSTOM') ? "CUSTOM ({$intDays}d)" : $normLabel,
        ];
    }

    return [
        'label'   => AGING_DEFAULT_TERMS_LABEL,
        'days'    => AGING_DEFAULT_TERMS_DAYS,
        'is_set'  => false,
        'display' => 'NET30 (Default - Not Set)',
    ];
}

/**
 * Compute due date = invoice_date + terms_days in America/New_York.
 */
function agingComputeDueDate(string $invoiceDateStr, int $termsDays): ?string
{
    $invDate = agingParseDate($invoiceDateStr);
    if ($invDate === null) {
        return null;
    }

    $days = max(0, $termsDays);
    return $invDate->modify("+{$days} days")->format('Y-m-d');
}

/**
 * Compute calendar-day age (as_of_date - target_date) in America/New_York.
 * Uses DateInterval '%r%a' calendar diff so DST transitions (23h/25h days) never shift buckets.
 */
function agingComputeAgeDays(string $dateStr, DateTimeImmutable $asOfDate): ?int
{
    $parsed = agingParseDate($dateStr);
    if ($parsed === null) {
        return null;
    }

    $asOfMidnight = $asOfDate->setTime(0, 0, 0);
    $diff = $parsed->diff($asOfMidnight);

    return (int)$diff->format('%r%a');
}

/**
 * Semantic alias: compute age in days from due_date to as_of_date.
 */
function agingComputeAgeFromDueDate(string $dueDateStr, DateTimeImmutable $asOfDate): ?int
{
    return agingComputeAgeDays($dueDateStr, $asOfDate);
}

/**
 * Map integer age in days (as_of_date - due_date) to the aging bucket key.
 * - <= 0: current
 * - 1..10: 1_10
 * - 11..30: 11_30
 * - 31..60: 31_60
 * - 61..90: 61_90
 * - > 90: 90_plus
 */
function agingResolveBucket(int $ageDays): string
{
    if ($ageDays <= 0) {
        return 'current';
    }
    if ($ageDays <= 10) {
        return '1_10';
    }
    if ($ageDays <= 30) {
        return '11_30';
    }
    if ($ageDays <= 60) {
        return '31_60';
    }
    if ($ageDays <= 90) {
        return '61_90';
    }
    return '90_plus';
}

/**
 * Human-readable label for a bucket key.
 */
function agingBucketLabel(string $bucketKey): string
{
    $labels = [
        'current' => 'Current',
        '1_10'    => '1-10',
        '11_30'   => '11-30',
        '31_60'   => '31-60',
        '61_90'   => '61-90',
        '90_plus' => '90+',
    ];
    return $labels[$bucketKey] ?? $bucketKey;
}

/**
 * Normalize a pharmacy name: strip backslashes, trim, uppercase, normalize dashes, collapse spaces.
 * Collapses variants like "ABC PHARMACY- BLAINE ST RIVERSIDE" and "ABC PHARMACY - BLAINE ST RIVERSIDE".
 * Returns '' if blank, 'PENDING', or 'N/A'.
 */
function agingNormalizePharmacyName(?string $name): string
{
    $s = stripslashes((string)$name);
    $s = trim($s);
    if ($s === '') {
        return '';
    }

    $s = mb_strtoupper($s, 'UTF-8');
    $s = preg_replace('/\s*[-–—]\s*/u', ' - ', $s);
    $s = preg_replace('/\s+/u', ' ', trim((string)$s));

    if ($s === '' || $s === 'PENDING' || $s === 'N/A') {
        return '';
    }

    return $s;
}

/**
 * Normalize an invoice number for display/deduplication/payment matching.
 * Excludes 'PENDING', 'N/A', '0', and blank values (returns '' so 'PENDING' is never deduped).
 */
function agingNormalizeInvoiceNo(?string $invNo): string
{
    $s = trim(stripslashes((string)$invNo));
    if ($s === '') {
        return '';
    }

    $s = mb_strtoupper($s, 'UTF-8');
    $s = preg_replace('/^#+\s*/u', '', $s);
    $s = preg_replace('/\s+/u', ' ', trim((string)$s));
    $s = preg_replace('/^CINV[\s\-]*(\d+)$/u', 'CINV-$1', $s);

    if ($s === '' || $s === 'PENDING' || $s === 'N/A' || $s === '0') {
        return '';
    }

    return $s;
}

/**
 * Determine if a process_tracker status counts toward Collected.
 * Confirmed Collected: PAID, COMPLETED, WEBSITE PAID, PAYLINK PAID, PAID IN ONE UP, SENT, WEBSITE, PAYLINK.
 * Never counted: Pending, DECLINED, DECLINE, Cancelled, TO PROCESS, PAST DUE, EMAILED, card errors, etc.
 */
function agingIsCollectedPaymentStatus(?string $status): bool
{
    $st = strtoupper(trim((string)$status));
    if ($st === '') {
        return false;
    }

    static $collectedStatuses = [
        'PAID',
        'COMPLETED',
        'WEBSITE PAID',
        'PAYLINK PAID',
        'PAID IN ONE UP',
        'SENT',
        'WEBSITE',
        'PAYLINK',
    ];

    return in_array($st, $collectedStatuses, true);
}

/**
 * Read-only schema check: does table exist? Cached per mysqli connection.
 */
function agingHasTable(mysqli $conn, string $table): bool
{
    static $cache = [];
    $key = spl_object_id($conn) . ':' . $table;
    if (isset($cache[$key])) {
        return $cache[$key];
    }

    $has = false;
    $safeTable = $conn->real_escape_string($table);
    $res = @$conn->query("SHOW TABLES LIKE '{$safeTable}'");
    if ($res instanceof mysqli_result) {
        $has = ($res->num_rows > 0);
        $res->free();
    }

    $cache[$key] = $has;
    return $has;
}

/**
 * Read-only schema check: does column exist on table? Cached per mysqli connection.
 */
function agingHasColumn(mysqli $conn, string $table, string $column): bool
{
    static $cache = [];
    $key = spl_object_id($conn) . ':' . $table . '.' . $column;
    if (isset($cache[$key])) {
        return $cache[$key];
    }

    $has = false;
    $safeTable = str_replace('`', '', $table);
    $safeCol = $conn->real_escape_string($column);
    $res = @$conn->query("SHOW COLUMNS FROM `{$safeTable}` LIKE '{$safeCol}'");
    if ($res instanceof mysqli_result) {
        $has = ($res->num_rows > 0);
        $res->free();
    }

    $cache[$key] = $has;
    return $has;
}

function agingTrackerHasReviewColumns(mysqli $conn): bool
{
    return agingHasColumn($conn, 'mgp_maintracker', 'needs_review');
}

function agingTrackerHasTermsColumns(mysqli $conn): bool
{
    return agingHasColumn($conn, 'mgp_maintracker', 'terms_days_applied')
        && agingHasColumn($conn, 'mgp_maintracker', 'due_date');
}

function agingTrackerHasOverrideColumns(mysqli $conn): bool
{
    return agingHasColumn($conn, 'mgp_maintracker', 'due_date_override');
}

function agingCustomerHasTermsColumns(mysqli $conn): bool
{
    return agingHasColumn($conn, 'customer', 'payment_terms_days')
        && agingHasColumn($conn, 'customer', 'payment_terms_label');
}

/**
 * Check if a non-PENDING invoice already exists for the same pharmacy in mgp_maintracker.
 * Matches by customerID first, falling back to normalized pharmacy name.
 */
function agingFindDuplicateInvoice(
    mysqli $conn,
    int $customerId,
    string $pharmacyName,
    string $invoiceNumber,
    int $excludeTrackerId = 0
): ?array {
    $normInv = agingNormalizeInvoiceNo($invoiceNumber);
    if ($normInv === '') {
        return null;
    }

    $normPharm = agingNormalizePharmacyName($pharmacyName);
    if ($customerId <= 0 && $normPharm === '') {
        return null;
    }

    $sql = "
        SELECT mgptracker_id, customerID, account_name, inv_no, date, total_amount
        FROM mgp_maintracker
        WHERE (is_deleted = 0 OR is_deleted IS NULL)
          AND UPPER(TRIM(COALESCE(payment_status, ''))) NOT LIKE '%CANCEL%'
          AND UPPER(TRIM(COALESCE(inv_no, ''))) NOT IN ('', 'PENDING', 'N/A', '0')
    ";

    if ($excludeTrackerId > 0) {
        $sql .= " AND mgptracker_id != " . (int)$excludeTrackerId;
    }

    $res = $conn->query($sql);
    if (!$res) {
        return null;
    }

    while ($row = $res->fetch_assoc()) {
        $rowInv = agingNormalizeInvoiceNo($row['inv_no'] ?? '');
        if ($rowInv !== $normInv) {
            continue;
        }

        $rowCustId = (int)($row['customerID'] ?? 0);
        if ($customerId > 0 && $rowCustId > 0) {
            if ($rowCustId === $customerId) {
                $res->free();
                return $row;
            }
            continue;
        }

        if ($normPharm !== '' && agingNormalizePharmacyName($row['account_name'] ?? '') === $normPharm) {
            $res->free();
            return $row;
        }
    }

    $res->free();
    return null;
}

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
                'payment_status' => $inv['payment_status'] ?? '',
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
            'raw_payment_status'       => $inv['payment_status'] ?? '',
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
                'status'             => $pay['status'] ?? '',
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
                'status'             => $pay['status'] ?? '',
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
            'status'            => $pay['status'] ?? '',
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
 * Filter & sort aging rows consistently for both API responses and CSV exports.
 */
function agingFilterAndSortRows(array $rows, array $params): array
{
    $search = mb_strtoupper(trim((string)($params['search'] ?? '')), 'UTF-8');
    $quickMode = trim((string)($params['quick_filter'] ?? 'all'));

    $numericCols = ['current', '1_10', '11_30', '31_60', '61_90', '90_plus', 'total_due', 'collected', 'balance'];

    $filtered = array_filter($rows, static function ($row) use ($search, $quickMode, $params, $numericCols) {
        if ($search !== '' && mb_strpos($row['pharmacy_name'], $search, 0, 'UTF-8') === false) {
            return false;
        }

        if ($quickMode === 'nonzero_balance' && abs((float)$row['balance']) < 0.005) {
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
 * Write an audit log entry to aging_report_audit_log (if table exists) and log_entries.
 */
function agingWriteAuditLog(
    mysqli $conn,
    string $actionType,
    string $targetType,
    ?int $targetId,
    ?string $periodMonth,
    array $actor,
    ?string $reason,
    ?string $oldValue,
    ?string $newValue,
    string $summaryText
): void {
    $actorId = isset($actor['id']) ? (int)$actor['id'] : null;
    $actorName = mb_substr((string)($actor['name'] ?? 'System'), 0, 150);
    $actorRole = mb_substr((string)($actor['role'] ?? 'SYSTEM'), 0, 50);
    $reasonClean = $reason !== null ? mb_substr(trim($reason), 0, 255) : null;

    if (agingHasTable($conn, 'aging_report_audit_log')) {
        $stmt = $conn->prepare("
            INSERT INTO aging_report_audit_log
                (action_type, target_type, target_id, period_month, actor_id, actor_name, actor_role, reason, old_value, new_value, created_at)
            VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, NOW())
        ");
        if ($stmt) {
            $stmt->bind_param(
                'ssisssssss',
                $actionType,
                $targetType,
                $targetId,
                $periodMonth,
                $actorId,
                $actorName,
                $actorRole,
                $reasonClean,
                $oldValue,
                $newValue
            );
            @$stmt->execute();
            $stmt->close();
        }
    }

    $logDesc = mb_substr($summaryText, 0, 255);
    if ($logStmt = $conn->prepare("INSERT INTO log_entries (date, description) VALUES (NOW(), ?)")) {
        $logStmt->bind_param('s', $logDesc);
        @$logStmt->execute();
        $logStmt->close();
    }
}

/**
 * Read configurable default as-of day of month (1..31, default 31 = EOM) from system_settings.
 */
function agingGetDefaultAsOfDay(mysqli $conn): int
{
    if (!agingHasTable($conn, 'system_settings')) {
        return AGING_DEFAULT_AS_OF_DAY;
    }

    $res = @$conn->query("SELECT setting_value FROM system_settings WHERE setting_key = 'aging_default_as_of_day' LIMIT 1");
    if ($res instanceof mysqli_result) {
        $row = $res->fetch_assoc();
        $res->free();
        if ($row && is_numeric($row['setting_value'])) {
            $day = (int)$row['setting_value'];
            return max(1, min(31, $day));
        }
    }

    return AGING_DEFAULT_AS_OF_DAY;
}

/**
 * Update the configurable default as-of day of month (1..31) in system_settings.
 */
function agingSetDefaultAsOfDay(mysqli $conn, int $day, array $actor): int
{
    $clamped = max(1, min(31, $day));
    $oldDay = agingGetDefaultAsOfDay($conn);
    $valStr = (string)$clamped;

    $stmt = $conn->prepare("
        INSERT INTO system_settings (setting_key, setting_value, updated_at)
        VALUES ('aging_default_as_of_day', ?, NOW())
        ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value), updated_at = NOW()
    ");
    if ($stmt) {
        $stmt->bind_param('s', $valStr);
        $stmt->execute();
        $stmt->close();
    }

    agingWriteAuditLog(
        $conn,
        'as_of_date_edit',
        'system_settings',
        null,
        null,
        $actor,
        'Updated default monthly as-of day',
        (string)$oldDay,
        $valStr,
        "{$actor['name']} updated Aging Report default as-of day from {$oldDay} to {$valStr}"
    );

    return $clamped;
}

/**
 * Update the as-of date for an open monthly Aging Report period.
 */
function agingUpdatePeriodAsOfDate(mysqli $conn, string $month, string $newAsOfDateStr, array $actor): array
{
    agingSyncMysqlTimezone($conn);
    $validMonth = agingParseMonth($month);
    if ($validMonth === null) {
        throw new InvalidArgumentException('Invalid month format (expected YYYY-MM).');
    }

    $parsedDate = agingParseDate($newAsOfDateStr);
    if ($parsedDate === null || $parsedDate->format('Y-m') !== $validMonth) {
        throw new InvalidArgumentException("As-of date must fall inside {$validMonth} (YYYY-MM-DD).");
    }

    if (!agingHasTable($conn, 'aging_report_period')) {
        throw new RuntimeException('Aging Report period table is not installed yet. Run migrations/aging_report_migration.sql first.');
    }

    $period = agingGetOrCreatePeriod($conn, $validMonth);
    if (($period['status'] ?? 'open') === 'closed') {
        throw new RuntimeException("Month {$validMonth} is closed. Reopen it before changing its as-of date.");
    }

    $oldAsOf = (string)($period['as_of_date'] ?? '');
    $newAsOf = $parsedDate->format('Y-m-d');
    $periodId = (int)$period['id'];

    $upd = $conn->prepare("UPDATE aging_report_period SET as_of_date = ? WHERE id = ?");
    $upd->bind_param('si', $newAsOf, $periodId);
    if (!$upd->execute()) {
        throw new RuntimeException('Failed to update period as-of date: ' . $upd->error);
    }
    $upd->close();

    agingWriteAuditLog(
        $conn,
        'as_of_date_edit',
        'aging_report_period',
        $periodId,
        $validMonth,
        $actor,
        'Updated period as-of date',
        $oldAsOf,
        $newAsOf,
        "{$actor['name']} changed {$validMonth} as-of date from {$oldAsOf} to {$newAsOf}"
    );

    $period['as_of_date'] = $newAsOf;
    return $period;
}

/**
 * Load or create the aging_report_period record for YYYY-MM.
 */
function agingGetOrCreatePeriod(mysqli $conn, string $month): array
{
    $validMonth = agingParseMonth($month) ?? agingGetToday()->format('Y-m');
    $defaultDay = agingGetDefaultAsOfDay($conn);
    $defaultAsOf = agingResolvePeriodAsOfDate($validMonth, $defaultDay);

    if (!agingHasTable($conn, 'aging_report_period')) {
        return [
            'id'            => null,
            'month'         => $validMonth,
            'as_of_date'    => $defaultAsOf,
            'status'        => 'open',
            'closed_at'     => null,
            'closed_by'     => null,
            'reopened_at'   => null,
            'reopened_by'   => null,
            'reopen_reason' => null,
        ];
    }

    $stmt = $conn->prepare("SELECT * FROM aging_report_period WHERE month = ? LIMIT 1");
    if ($stmt) {
        $stmt->bind_param('s', $validMonth);
        $stmt->execute();
        $row = $stmt->get_result()->fetch_assoc();
        $stmt->close();
        if ($row) {
            return $row;
        }
    }

    $ins = $conn->prepare("INSERT IGNORE INTO aging_report_period (month, as_of_date, status) VALUES (?, ?, 'open')");
    if ($ins) {
        $ins->bind_param('ss', $validMonth, $defaultAsOf);
        $ins->execute();
        $ins->close();
    }

    $stmt2 = $conn->prepare("SELECT * FROM aging_report_period WHERE month = ? LIMIT 1");
    if ($stmt2) {
        $stmt2->bind_param('s', $validMonth);
        $stmt2->execute();
        $row = $stmt2->get_result()->fetch_assoc();
        $stmt2->close();
        if ($row) {
            return $row;
        }
    }

    return [
        'id'            => null,
        'month'         => $validMonth,
        'as_of_date'    => $defaultAsOf,
        'status'        => 'open',
        'closed_at'     => null,
        'closed_by'     => null,
        'reopened_at'   => null,
        'reopened_by'   => null,
        'reopen_reason' => null,
    ];
}

/**
 * Load a lookup map of active uploaded invoice files from `invoice`,
 * indexed by (customerID|normalized_inv_no) and normalized_inv_no.
 */
function agingLoadInvoiceFileMap(mysqli $conn): array
{
    $byCust = [];
    $byNorm = [];

    $sql = "
        SELECT customerID, invoice_no, invoice_file
        FROM invoice
        WHERE (is_deleted = 0 OR is_deleted IS NULL)
          AND invoice_file IS NOT NULL
          AND TRIM(invoice_file) != ''
        ORDER BY date_uploaded DESC
    ";
    if ($res = @$conn->query($sql)) {
        while ($r = $res->fetch_assoc()) {
            $file = basename(trim((string)($r['invoice_file'] ?? '')));
            if ($file === '' || $file === '.' || $file === '..') {
                continue;
            }
            $norm = agingNormalizeInvoiceNo($r['invoice_no'] ?? '');
            if ($norm === '') {
                continue;
            }
            $custId = (int)($r['customerID'] ?? 0);
            if ($custId > 0 && !isset($byCust[$custId . '|' . $norm])) {
                $byCust[$custId . '|' . $norm] = $file;
            }
            if (!isset($byNorm[$norm])) {
                $byNorm[$norm] = $file;
            }
        }
        $res->free();
    }

    return [
        'by_cust' => $byCust,
        'by_norm' => $byNorm,
    ];
}

/**
 * Resolve an invoice's file basename using existing value or normalized lookup fallback.
 */
function agingResolveInvoiceFile(?string $rawFile, int $custId, string $normInvNo, array $fileMap): string
{
    $clean = basename(trim((string)$rawFile));
    if ($clean !== '' && $clean !== '.' && $clean !== '..') {
        return $clean;
    }
    if ($normInvNo === '') {
        return '';
    }
    if ($custId > 0 && isset($fileMap['by_cust'][$custId . '|' . $normInvNo])) {
        return $fileMap['by_cust'][$custId . '|' . $normInvNo];
    }
    return $fileMap['by_norm'][$normInvNo] ?? '';
}

/**
 * Fetch live data from MySQL and build monthly report data (helper for live views and closing).
 */
function agingFetchLiveInputsFromDb(mysqli $conn): array
{
    $custCols = agingCustomerHasTermsColumns($conn)
        ? 'customer_id, customer_name, is_deleted, payment_terms_days, payment_terms_label'
        : 'customer_id, customer_name, is_deleted';

    $customers = [];
    if ($custRes = $conn->query("SELECT {$custCols} FROM customer WHERE is_deleted = 0 OR is_deleted IS NULL")) {
        while ($r = $custRes->fetch_assoc()) {
            $customers[] = $r;
        }
        $custRes->free();
    }

    $selectExtra = [];
    $selectExtra[] = agingHasColumn($conn, 'mgp_maintracker', 'erp_invoice_id')
        ? 'm.erp_invoice_id'
        : '0 AS erp_invoice_id';
    $selectExtra[] = agingTrackerHasReviewColumns($conn)
        ? 'm.needs_review, m.review_reason'
        : '0 AS needs_review, NULL AS review_reason';
    $selectExtra[] = agingTrackerHasTermsColumns($conn)
        ? 'm.terms_days_applied, m.terms_label_applied, m.due_date'
        : 'NULL AS terms_days_applied, NULL AS terms_label_applied, NULL AS due_date';
    $selectExtra[] = agingTrackerHasOverrideColumns($conn)
        ? 'm.due_date_override, m.due_date_override_by, m.due_date_override_at, m.due_date_override_reason'
        : 'NULL AS due_date_override, NULL AS due_date_override_by, NULL AS due_date_override_at, NULL AS due_date_override_reason';

    $extraSql = implode(",\n            ", $selectExtra);

    $invoices = [];
    $invSql = "
        SELECT
            m.mgptracker_id,
            m.customerID,
            m.date,
            m.account_name,
            m.inv_no,
            m.total_amount,
            m.payment_status,
            m.notes,
            m.uploaded_by,
            m.is_deleted,
            {$extraSql},
            inv_files.invoice_file
        FROM mgp_maintracker m
        LEFT JOIN (
            SELECT customerID, invoice_no, MAX(invoice_file) AS invoice_file
            FROM invoice
            WHERE is_deleted = 0 OR is_deleted IS NULL
            GROUP BY customerID, invoice_no
        ) inv_files
            ON inv_files.customerID = m.customerID
           AND inv_files.invoice_no COLLATE utf8mb4_unicode_ci = m.inv_no COLLATE utf8mb4_unicode_ci
        WHERE (m.is_deleted = 0 OR m.is_deleted IS NULL)
        ORDER BY m.date DESC, m.mgptracker_id DESC
    ";
    if ($invRes = $conn->query($invSql)) {
        while ($r = $invRes->fetch_assoc()) {
            $invoices[] = $r;
        }
        $invRes->free();
    }

    $payments = [];
    $paySql = "
        SELECT proc_trackerid, customer_id, date, ccdigit, pharmacy_name, inv_number, processed_amount, trans_number, status, notes
        FROM process_tracker
        ORDER BY date DESC, proc_trackerid DESC
    ";
    if ($payRes = $conn->query($paySql)) {
        while ($r = $payRes->fetch_assoc()) {
            $payments[] = $r;
        }
        $payRes->free();
    }

    $fileMap = agingLoadInvoiceFileMap($conn);
    $creditMemos = agingFetchCreditMemosFromDb($conn);
    $creditApplications = agingFetchCreditApplicationsFromDb($conn);

    return [
        'customers'           => $customers,
        'invoices'            => $invoices,
        'payments'            => $payments,
        'file_map'            => $fileMap,
        'credit_memos'        => $creditMemos,
        'credit_applications' => $creditApplications,
    ];
}

function agingFetchCreditApplicationsFromDb(mysqli $conn): array
{
    if (!agingHasTable($conn, 'erp_credit_memo_applications')) {
        return [];
    }
    $rows = [];
    $sql = "
        SELECT a.*, cm.credit_no, cm.pharmacy_name
        FROM erp_credit_memo_applications a
        LEFT JOIN credit_memo cm ON cm.creditmemo_id = a.creditmemo_id
        WHERE a.is_reversed = 0
        ORDER BY a.app_id ASC
    ";
    if ($res = $conn->query($sql)) {
        while ($r = $res->fetch_assoc()) {
            $rows[] = $r;
        }
        $res->free();
    }
    return $rows;
}

/**
 * Fetch credit memo records from `credit_memo` table (safe if table is absent).
 */
function agingFetchCreditMemosFromDb(mysqli $conn): array
{
    if (!agingHasTable($conn, 'credit_memo')) {
        return [];
    }

    $hasExt = agingHasColumn($conn, 'credit_memo', 'remaining_credit');
    $extCols = $hasExt ? ', applied_amount, remaining_credit, status, reason' : ", 0.00 AS applied_amount, 0.00 AS remaining_credit, 'Legacy' AS status, 'Damaged Items' AS reason";
    $rows = [];
    $sql = "
        SELECT
            creditmemo_id,
            customer_id,
            date,
            pharmacy_name,
            credit_no,
            balance_credit{$extCols},
            creditfile,
            uploaded_by,
            uploaded_at,
            IRfile
        FROM credit_memo
        ORDER BY date DESC, creditmemo_id DESC
    ";
    if ($res = $conn->query($sql)) {
        while ($r = $res->fetch_assoc()) {
            $rows[] = $r;
        }
        $res->free();
    }

    return $rows;
}

/**
 * Enrich aging pharmacy rows with Credit Memo totals, available store credits, net balance after remaining CM,
 * and drilldown items matched via ID-first + normalized pharmacy fallback up to $asOfDateStr.
 */
function agingEnrichRowsWithCreditMemos(
    array &$rows,
    array $creditMemos,
    string $asOfDateStr,
    ?string $reportMonth = null,
    ?string $rangeStartDateStr = null
): void {
    $custIdToRowIdx = [];
    $pharmKeyToRowIdx = [];

    foreach ($rows as $idx => &$row) {
        $row['credit_memo_total'] = 0.0;
        $row['available_store_credit_total'] = 0.0;
        $row['credit_memo_count'] = 0;
        $row['credit_memos'] = [];
        $row['net_balance_after_cm'] = round((float)($row['balance'] ?? 0.0), 2);

        $pkey = (string)($row['pharmacy_key'] ?? '');
        if ($pkey !== '') {
            $pharmKeyToRowIdx[$pkey] = $idx;
        }
        foreach ((array)($row['customer_ids'] ?? []) as $cid) {
            $cidInt = (int)$cid;
            if ($cidInt > 0) {
                $custIdToRowIdx[$cidInt] = $idx;
            }
        }
        $primaryId = (int)($row['primary_customer_id'] ?? 0);
        if ($primaryId > 0) {
            $custIdToRowIdx[$primaryId] = $idx;
        }
    }
    unset($row);

    if (empty($creditMemos)) {
        return;
    }

    $seenIds = [];
    foreach ($creditMemos as $cm) {
        $cmId = (int)($cm['creditmemo_id'] ?? 0);
        if ($cmId > 0) {
            if (isset($seenIds[$cmId])) {
                continue;
            }
            $seenIds[$cmId] = true;
        }

        $cmStatus = (string)($cm['status'] ?? 'Legacy');
        if (strcasecmp($cmStatus, 'Void') === 0) {
            continue;
        }
        $amt = round((float)str_replace(',', '', (string)($cm['balance_credit'] ?? 0)), 2);
        if ($amt <= 0.004) {
            continue;
        }

        $isActiveStoreCredit = in_array(strtoupper($cmStatus), ['AVAILABLE', 'PARTIALLY APPLIED'], true);
        $remCredit = $isActiveStoreCredit
            ? round((float)str_replace(',', '', (string)($cm['remaining_credit'] ?? $amt)), 2)
            : 0.0;

        $cmDateObj = agingParseDate($cm['date'] ?? null);
        if ($cmDateObj === null) {
            continue;
        }
        $cmDateStr = $cmDateObj->format('Y-m-d');
        if ($asOfDateStr !== '' && $cmDateStr > $asOfDateStr) {
            continue;
        }
        if ($rangeStartDateStr !== null && $rangeStartDateStr !== '' && $cmDateStr < $rangeStartDateStr) {
            continue;
        }

        $cmCustId = (int)($cm['customer_id'] ?? 0);
        $cmNormName = agingNormalizePharmacyName($cm['pharmacy_name'] ?? '');

        $targetIdx = null;
        if ($cmCustId > 0 && isset($custIdToRowIdx[$cmCustId])) {
            $targetIdx = $custIdToRowIdx[$cmCustId];
        } elseif ($cmNormName !== '' && isset($pharmKeyToRowIdx[$cmNormName])) {
            $targetIdx = $pharmKeyToRowIdx[$cmNormName];
        }

        if ($targetIdx === null) {
            continue;
        }

        $rows[$targetIdx]['credit_memo_total'] = round($rows[$targetIdx]['credit_memo_total'] + $amt, 2);
        if ($isActiveStoreCredit && $remCredit > 0.004) {
            $rows[$targetIdx]['available_store_credit_total'] = round($rows[$targetIdx]['available_store_credit_total'] + $remCredit, 2);
        }
        $rows[$targetIdx]['credit_memo_count']++;
        $rows[$targetIdx]['credit_memos'][] = [
            'creditmemo_id'      => $cmId,
            'customer_id'        => $cmCustId,
            'date'               => $cmDateStr,
            'pharmacy_name'      => trim((string)($cm['pharmacy_name'] ?? $rows[$targetIdx]['pharmacy_name'])),
            'credit_no'          => trim((string)($cm['credit_no'] ?? '')),
            'balance_credit'     => $amt,
            'remaining_credit'   => $remCredit,
            'status'             => $cmStatus,
            'reason'             => (string)($cm['reason'] ?? 'Damaged Items'),
            'creditfile'         => basename(trim((string)($cm['creditfile'] ?? ''))),
            'ir_file'            => basename(trim((string)($cm['IRfile'] ?? ''))),
            'uploaded_by'        => trim((string)($cm['uploaded_by'] ?? '')),
            'is_in_period_month' => ($reportMonth !== null && $reportMonth !== '' && substr($cmDateStr, 0, 7) === $reportMonth),
        ];
    }

    foreach ($rows as &$row) {
        if (!empty($row['credit_memos'])) {
            usort($row['credit_memos'], static function ($a, $b) {
                $cmp = strcmp((string)$b['date'], (string)$a['date']);
                return $cmp !== 0 ? $cmp : ((int)$b['creditmemo_id'] <=> (int)$a['creditmemo_id']);
            });
        }
        $row['net_balance_after_cm'] = round((float)($row['balance'] ?? 0.0) - (float)$row['available_store_credit_total'], 2);
    }
    unset($row);
}

/**
 * Load a closed period's frozen snapshot from aging_report_snapshot & aging_report_snapshot_line.
 */
function agingLoadClosedSnapshotFromDb(mysqli $conn, array $period, array $liveNeedsReview = [], array $fileMap = []): array
{
    $periodId = (int)$period['id'];
    $month = $period['month'];
    $rows = [];
    $snapById = [];

    $stmtSnap = $conn->prepare("
        SELECT *
        FROM aging_report_snapshot
        WHERE period_id = ?
        ORDER BY pharmacy_name ASC
    ");
    $stmtSnap->bind_param('i', $periodId);
    $stmtSnap->execute();
    $resSnap = $stmtSnap->get_result();
    while ($s = $resSnap->fetch_assoc()) {
        $row = agingCreateEmptyPharmacyRow($s['pharmacy_key']);
        $row['pharmacy_name'] = $s['pharmacy_name'];
        $row['primary_customer_id'] = (int)$s['customerID'];
        if ((int)$s['customerID'] > 0) {
            $row['customer_ids'] = [(int)$s['customerID']];
        }
        $row['terms_label'] = $s['terms_label'] ?: AGING_DEFAULT_TERMS_LABEL;
        $row['terms_days'] = $s['terms_days'] !== null ? (int)$s['terms_days'] : AGING_DEFAULT_TERMS_DAYS;
        $row['terms_is_set'] = ((int)$s['terms_is_set'] === 1);
        $termsMeta = agingNormalizeTerms($row['terms_is_set'] ? $row['terms_label'] : null, $row['terms_is_set'] ? $row['terms_days'] : null);
        $row['terms_display'] = $termsMeta['display'];

        $row['current']   = round((float)$s['current_amt'], 2);
        $row['1_10']      = round((float)$s['bucket_1_10'], 2);
        $row['11_30']     = round((float)$s['bucket_11_30'], 2);
        $row['31_60']     = round((float)$s['bucket_31_60'], 2);
        $row['61_90']     = round((float)$s['bucket_61_90'], 2);
        $row['90_plus']   = round((float)$s['bucket_90_plus'], 2);
        $row['total_due'] = round((float)$s['total_due'], 2);
        $row['collected'] = round((float)$s['collected'], 2);
        $row['balance']   = round((float)$s['balance'], 2);
        $row['invoice_count'] = (int)$s['invoice_count'];
        $row['payment_count'] = (int)$s['payment_count'];
        $row['has_multi_buckets'] = ((int)$s['has_multi_buckets'] === 1);
        $row['has_positive_balance'] = ($row['balance'] > 0.004);
        $row['is_credit'] = ($row['balance'] < -0.004);
        $row['row_notes_text'] = (string)($s['row_notes'] ?? '');
        $row['row_notes'] = $row['row_notes_text'] !== '' ? explode('; ', $row['row_notes_text']) : [];

        $snapId = (int)$s['id'];
        $snapById[$snapId] = count($rows);
        $rows[] = $row;
    }
    $stmtSnap->close();

    if (!empty($snapById)) {
        if (empty($fileMap)) {
            $fileMap = agingLoadInvoiceFileMap($conn);
        }
        $stmtLines = $conn->prepare("
            SELECT *
            FROM aging_report_snapshot_line
            WHERE period_id = ?
            ORDER BY id ASC
        ");
        $stmtLines->bind_param('i', $periodId);
        $stmtLines->execute();
        $resLines = $stmtLines->get_result();
        while ($ln = $resLines->fetch_assoc()) {
            $snapId = (int)$ln['snapshot_id'];
            if (!isset($snapById[$snapId])) {
                continue;
            }
            $idx = $snapById[$snapId];
            $tags = [];
            if (!empty($ln['tags_json'])) {
                $decoded = json_decode((string)$ln['tags_json'], true);
                if (is_array($decoded)) {
                    $tags = $decoded;
                }
            }

            $lineNormInv = trim((string)($ln['normalized_inv_no'] ?? ''));
            if ($lineNormInv === '') {
                $lineNormInv = agingNormalizeInvoiceNo($ln['inv_no'] ?? '');
            }
            $lineCustId = (int)($rows[$idx]['primary_customer_id'] ?? 0);
            $lineFile = agingResolveInvoiceFile($ln['invoice_file'] ?? null, $lineCustId, $lineNormInv, $fileMap);

            if ($ln['line_type'] === 'payment') {
                $rows[$idx]['payments'][] = [
                    'proc_trackerid' => (int)($ln['proc_trackerid'] ?? 0),
                    'date'           => $ln['payment_date'] ?? '',
                    'inv_number'     => $ln['inv_no'] ?? '',
                    'invoice_file'   => $lineFile,
                    'amount'         => round((float)$ln['paid_amount'], 2),
                    'ccdigit'        => $ln['ccdigit'] ?? '',
                    'trans_number'   => $ln['trans_number'] ?? '',
                    'status'         => $ln['raw_status'] ?? '',
                ];
            } else {
                $item = [
                    'mgptracker_id'            => (int)($ln['mgptracker_id'] ?? 0),
                    'inv_no'                   => $ln['inv_no'] ?? '',
                    'normalized_inv_no'        => $ln['normalized_inv_no'] ?? '',
                    'date'                     => $ln['invoice_date'] ?? '',
                    'terms_label'              => $ln['terms_label'] ?? AGING_DEFAULT_TERMS_LABEL,
                    'terms_days'               => $ln['terms_days'] !== null ? (int)$ln['terms_days'] : AGING_DEFAULT_TERMS_DAYS,
                    'terms_display'            => trim((string)($ln['terms_label'] ?? 'NET30')) . ($ln['terms_days'] !== null ? " ({$ln['terms_days']}d)" : ''),
                    'due_date'                 => $ln['due_date'] ?? '',
                    'due_date_override'        => $ln['due_date_override'] ?? null,
                    'is_due_overridden'        => !empty($ln['due_date_override']),
                    'amount'                   => round((float)$ln['amount'], 2),
                    'open_amount'              => round((float)$ln['open_amount'], 2),
                    'paid_in_month'            => round((float)$ln['paid_amount'], 2),
                    'remaining_balance'        => round((float)$ln['open_amount'] - (float)$ln['paid_amount'], 2),
                    'age_days'                 => $ln['age_days'] !== null ? (int)$ln['age_days'] : null,
                    'true_age_days'            => !empty($ln['due_date']) ? agingComputeAgeFromDueDate($ln['due_date'], agingGetToday()) : null,
                    'bucket'                   => $ln['bucket'] ?? 'current',
                    'bucket_label'             => $ln['bucket_label'] ?? '',
                    'paid_status'              => $ln['paid_status'] ?? '',
                    'payment_date'             => $ln['payment_date'] ?? '',
                    'orig_month'               => $ln['orig_month'] ?? '',
                    'orig_month_label'         => !empty($ln['orig_month']) ? agingFormatMonthLabel($ln['orig_month']) : '',
                    'tags'                     => $tags,
                    'invoice_file'             => $lineFile,
                ];
                if ($ln['line_type'] === 'future_invoice') {
                    $rows[$idx]['future_invoices'][] = $item;
                } else {
                    $rows[$idx]['invoices'][] = $item;
                }
            }
        }
        $stmtLines->close();
    }

    if (!empty($liveNeedsReview) && !empty($rows)) {
        $revByKey = [];
        foreach ((array)($liveNeedsReview['items'] ?? []) as $revItem) {
            $pk = agingNormalizePharmacyName($revItem['account_name'] ?? '');
            if ($pk !== '') {
                $revByKey[$pk] = ($revByKey[$pk] ?? 0) + 1;
            }
        }
        $unappByKey = [];
        foreach ((array)($liveNeedsReview['unapplied_payments'] ?? []) as $uItem) {
            $pk = agingNormalizePharmacyName($uItem['pharmacy_key'] ?? ($uItem['pharmacy_name'] ?? ''));
            if ($pk !== '') {
                $unappByKey[$pk] = ($unappByKey[$pk] ?? 0) + 1;
            }
        }
        foreach ($rows as &$r) {
            $pk = (string)($r['pharmacy_key'] ?? '');
            $r['needs_review_count'] = (int)($revByKey[$pk] ?? 0);
            $r['unapplied_payment_count'] = (int)($unappByKey[$pk] ?? 0);
        }
        unset($r);
    }

    $grandTotals = agingComputeGrandTotals($rows);

    return [
        'month'             => $month,
        'month_label'       => agingFormatMonthLabel($month),
        'as_of_date'        => $period['as_of_date'],
        'default_as_of_day' => agingGetDefaultAsOfDay($conn),
        'timezone'          => AGING_TIMEZONE,
        'period'            => $period,
        'rows'              => $rows,
        'grand_totals'      => $grandTotals,
        'summary_report'    => agingComputeSummaryReport($grandTotals, $month),
        'needs_review'      => $liveNeedsReview ?: [
            'count'                 => 0,
            'total_amount'          => 0.0,
            'unapplied_count'       => 0,
            'unapplied_total'       => 0.0,
            'terms_not_set_count'   => 0,
            'total_attention_count' => 0,
            'items'                 => [],
            'invoices'              => [],
            'unapplied_payments'    => [],
            'terms_not_set'         => [],
        ],
    ];
}

/**
 * Sync payment_application table from computed live payment applications (no double counting).
 * Uses a diff-aware sync so read-only GET requests do not run destructive DELETE+INSERT cycles
 * or burn AUTO_INCREMENT IDs when rows are already up to date.
 */
function agingSyncPaymentApplications(mysqli $conn, array $applications): void
{
    if (!agingHasTable($conn, 'payment_application') || empty($applications)) {
        return;
    }

    // Load existing rows once so unchanged records are skipped cleanly
    $existingByProc = [];
    if ($res = @$conn->query("SELECT id, proc_trackerid, mgptracker_id, customer_id, pharmacy_key, normalized_inv_no, payment_date, payment_month, applied_month, amount_applied, unapplied_amount, status, notes FROM payment_application")) {
        while ($row = $res->fetch_assoc()) {
            $pId = (int)$row['proc_trackerid'];
            $existingByProc[$pId][] = $row;
        }
        $res->free();
    }

    $delById      = $conn->prepare("DELETE FROM payment_application WHERE id = ?");
    $delUnapplied = $conn->prepare("DELETE FROM payment_application WHERE proc_trackerid = ? AND mgptracker_id IS NULL");
    $delNullDup   = $conn->prepare("DELETE FROM payment_application WHERE proc_trackerid = ? AND mgptracker_id IS NOT NULL");
    $updUnapplied = $conn->prepare("
        UPDATE payment_application
        SET customer_id = ?, pharmacy_key = ?, normalized_inv_no = ?, payment_date = ?,
            payment_month = ?, applied_month = ?, amount_applied = ?, unapplied_amount = ?,
            status = ?, notes = ?
        WHERE id = ?
    ");
    $ins = $conn->prepare("
        INSERT INTO payment_application
            (proc_trackerid, mgptracker_id, customer_id, pharmacy_key, normalized_inv_no, payment_date, payment_month, applied_month, amount_applied, unapplied_amount, status, applied_date, notes)
        VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, NOW(), ?)
        ON DUPLICATE KEY UPDATE
            customer_id = VALUES(customer_id),
            pharmacy_key = VALUES(pharmacy_key),
            normalized_inv_no = VALUES(normalized_inv_no),
            payment_date = VALUES(payment_date),
            payment_month = VALUES(payment_month),
            applied_month = VALUES(applied_month),
            amount_applied = VALUES(amount_applied),
            unapplied_amount = VALUES(unapplied_amount),
            status = VALUES(status),
            notes = VALUES(notes)
    ");

    if (!$ins) {
        if ($delById) $delById->close();
        if ($delUnapplied) $delUnapplied->close();
        if ($delNullDup) $delNullDup->close();
        if ($updUnapplied) $updUnapplied->close();
        return;
    }

    $rowMatches = static function (array $ex, ?int $mgpId, int $custId, string $pk, string $normInv, string $pDate, string $pMonth, ?string $aMonth, float $amtApplied, float $amtUnapplied, string $status, string $notes): bool {
        $exMgp = ($ex['mgptracker_id'] !== null && $ex['mgptracker_id'] !== '') ? (int)$ex['mgptracker_id'] : null;
        $exAMonth = ($ex['applied_month'] !== null && $ex['applied_month'] !== '') ? (string)$ex['applied_month'] : null;
        return $exMgp === $mgpId
            && (int)$ex['customer_id'] === $custId
            && (string)$ex['pharmacy_key'] === $pk
            && (string)$ex['normalized_inv_no'] === $normInv
            && (string)$ex['payment_date'] === $pDate
            && (string)$ex['payment_month'] === $pMonth
            && $exAMonth === $aMonth
            && abs((float)$ex['amount_applied'] - $amtApplied) < 0.005
            && abs((float)$ex['unapplied_amount'] - $amtUnapplied) < 0.005
            && (string)$ex['status'] === $status
            && (string)($ex['notes'] ?? '') === $notes;
    };

    foreach ($applications as $app) {
        $procId = (int)$app['proc_trackerid'];
        if ($procId <= 0) {
            continue;
        }
        $mgpId = $app['mgptracker_id'] !== null ? (int)$app['mgptracker_id'] : null;
        $custId = (int)$app['customer_id'];
        $pk = mb_substr((string)$app['pharmacy_key'], 0, 255);
        $normInv = mb_substr((string)$app['normalized_inv_no'], 0, 100);
        $pDate = (string)$app['payment_date'];
        $pMonth = (string)$app['payment_month'];
        $aMonth = $app['applied_month'] !== null ? (string)$app['applied_month'] : null;
        $amtApplied = (float)$app['amount_applied'];
        $amtUnapplied = (float)$app['unapplied_amount'];
        $status = (string)$app['status'];
        $notes = mb_substr((string)$app['notes'], 0, 255);

        $existingRows = $existingByProc[$procId] ?? [];

        if ($mgpId === null) {
            // Unapplied payment: keep at most one NULL-mgptracker_id row and update it in place
            $nullRows = [];
            $hasApplied = false;
            foreach ($existingRows as $ex) {
                if ($ex['mgptracker_id'] === null || $ex['mgptracker_id'] === '') {
                    $nullRows[] = $ex;
                } else {
                    $hasApplied = true;
                }
            }
            if (!$hasApplied && count($nullRows) === 1 && $rowMatches($nullRows[0], null, $custId, $pk, $normInv, $pDate, $pMonth, $aMonth, $amtApplied, $amtUnapplied, $status, $notes)) {
                continue; // Already identical — zero DB writes
            }
            if ($hasApplied && $delNullDup) {
                $delNullDup->bind_param('i', $procId);
                @$delNullDup->execute();
            }
            if (count($nullRows) > 1 && $delById) {
                for ($i = 1; $i < count($nullRows); $i++) {
                    $dupId = (int)$nullRows[$i]['id'];
                    $delById->bind_param('i', $dupId);
                    @$delById->execute();
                }
            }
            if (count($nullRows) >= 1 && $updUnapplied) {
                $keepId = (int)$nullRows[0]['id'];
                if (!$rowMatches($nullRows[0], null, $custId, $pk, $normInv, $pDate, $pMonth, $aMonth, $amtApplied, $amtUnapplied, $status, $notes)) {
                    $updUnapplied->bind_param(
                        'isssssddssi',
                        $custId,
                        $pk,
                        $normInv,
                        $pDate,
                        $pMonth,
                        $aMonth,
                        $amtApplied,
                        $amtUnapplied,
                        $status,
                        $notes,
                        $keepId
                    );
                    @$updUnapplied->execute();
                }
                continue;
            }
        } else {
            // Applied payment: check if exact row already exists and no stale unapplied row exists
            $hasStaleUnapplied = false;
            $exactFound = false;
            foreach ($existingRows as $ex) {
                if ($ex['mgptracker_id'] === null || $ex['mgptracker_id'] === '') {
                    $hasStaleUnapplied = true;
                } elseif ((int)$ex['mgptracker_id'] === $mgpId && $rowMatches($ex, $mgpId, $custId, $pk, $normInv, $pDate, $pMonth, $aMonth, $amtApplied, $amtUnapplied, $status, $notes)) {
                    $exactFound = true;
                }
            }
            if ($exactFound && !$hasStaleUnapplied) {
                continue; // Already up to date — zero DB writes
            }
            if ($hasStaleUnapplied && $delUnapplied) {
                $delUnapplied->bind_param('i', $procId);
                @$delUnapplied->execute();
            }
        }

        $ins->bind_param(
            'iiisssssddss',
            $procId,
            $mgpId,
            $custId,
            $pk,
            $normInv,
            $pDate,
            $pMonth,
            $aMonth,
            $amtApplied,
            $amtUnapplied,
            $status,
            $notes
        );
        @$ins->execute();
    }

    $ins->close();
    if ($delById) $delById->close();
    if ($delUnapplied) $delUnapplied->close();
    if ($delNullDup) $delNullDup->close();
    if ($updUnapplied) $updUnapplied->close();
}

/**
 * Fetch and return the monthly Aging Report from DB.
 * - Closed months are read exclusively from frozen snapshot tables.
 * - Open months are computed live from customer, mgp_maintracker, and process_tracker.
 */
function agingFetchMonthlyReportFromDb(
    mysqli $conn,
    ?string $month = null,
    ?DateTimeImmutable $today = null,
    bool $syncPayments = false,
    ?string $customAsOfDate = null,
    ?string $rangeStartDate = null
): array {
    agingSyncMysqlTimezone($conn);
    $todayObj = $today ?? agingGetToday();
    $defaultDay = agingGetDefaultAsOfDay($conn);

    if ($customAsOfDate !== null && trim($customAsOfDate) !== '') {
        $parsedCustom = agingParseDate($customAsOfDate);
        if ($parsedCustom === null) {
            throw new InvalidArgumentException('Invalid report date (expected YYYY-MM-DD).');
        }
        $customDateStr = $parsedCustom->format('Y-m-d');
        $cleanRangeStart = null;
        if ($rangeStartDate !== null && trim($rangeStartDate) !== '') {
            $parsedStart = agingParseDate($rangeStartDate);
            if ($parsedStart === null) {
                throw new InvalidArgumentException('Invalid From Date (expected YYYY-MM-DD).');
            }
            $cleanRangeStart = $parsedStart->format('Y-m-d');
            if ($cleanRangeStart > $customDateStr) {
                throw new InvalidArgumentException('From Date cannot be later than To Date.');
            }
        }
        $targetMonth = $parsedCustom->format('Y-m');
        $inputs = agingFetchLiveInputsFromDb($conn);
        $fileMap = $inputs['file_map'] ?? [];
        $customPeriod = [
            'id'            => null,
            'month'         => $targetMonth,
            'as_of_date'    => $customDateStr,
            'status'        => ($cleanRangeStart !== null ? 'date_range' : 'point_in_time'),
            'closed_at'     => null,
            'closed_by'     => null,
            'reopened_at'   => null,
            'reopened_by'   => null,
            'reopen_reason' => null,
        ];
        return agingBuildMonthlyReportData(
            $inputs['customers'],
            $inputs['invoices'],
            $inputs['payments'],
            $targetMonth,
            $customDateStr,
            $todayObj,
            $customPeriod,
            $defaultDay,
            $fileMap,
            $customDateStr,
            $cleanRangeStart,
            $inputs['credit_memos'] ?? [],
            $inputs['credit_applications'] ?? []
        );
    }

    $targetMonth = agingParseMonth($month) ?? $todayObj->format('Y-m');
    $period = agingGetOrCreatePeriod($conn, $targetMonth);

    $inputs = agingFetchLiveInputsFromDb($conn);
    $fileMap = $inputs['file_map'] ?? [];
    $creditMemos = $inputs['credit_memos'] ?? [];
    $liveReport = agingBuildMonthlyReportData(
        $inputs['customers'],
        $inputs['invoices'],
        $inputs['payments'],
        $targetMonth,
        $period['as_of_date'] ?? null,
        $todayObj,
        $period,
        $defaultDay,
        $fileMap,
        null,
        null,
        $creditMemos,
        $inputs['credit_applications'] ?? []
    );

    if (($period['status'] ?? 'open') === 'closed' && !empty($period['id']) && agingHasTable($conn, 'aging_report_snapshot')) {
        $closedReport = agingLoadClosedSnapshotFromDb($conn, $period, $liveReport['needs_review'], $fileMap);
        agingEnrichRowsWithCreditMemos(
            $closedReport['rows'],
            $creditMemos,
            (string)($closedReport['as_of_date'] ?? ''),
            (string)($closedReport['month'] ?? $targetMonth)
        );
        return $closedReport;
    }

    if ($syncPayments) {
        agingSyncPaymentApplications($conn, $liveReport['payment_applications_log']);
    }

    return $liveReport;
}

/**
 * List available YYYY-MM months spanning existing periods, invoice due dates, and current month + 2.
 */
function agingListAvailableMonths(mysqli $conn, ?DateTimeImmutable $today = null): array
{
    agingSyncMysqlTimezone($conn);
    $todayObj = $today ?? agingGetToday();
    $curMonth = $todayObj->format('Y-m');
    $maxMonth = $todayObj->modify('first day of +2 months')->format('Y-m');
    $minMonth = $todayObj->modify('first day of -12 months')->format('Y-m');

    if ($res = @$conn->query("SELECT MIN(DATE_FORMAT(date, '%Y-%m')) AS min_m, MAX(DATE_FORMAT(date, '%Y-%m')) AS max_m FROM mgp_maintracker WHERE (is_deleted = 0 OR is_deleted IS NULL) AND date IS NOT NULL AND CAST(date AS CHAR(10)) != '0000-00-00'")) {
        if ($r = $res->fetch_assoc()) {
            if (!empty($r['min_m']) && agingParseMonth($r['min_m'])) {
                $minMonth = min($minMonth, $r['min_m']);
            }
            if (!empty($r['max_m']) && agingParseMonth($r['max_m'])) {
                $maxMonth = max($maxMonth, $r['max_m']);
            }
        }
        $res->free();
    }

    if (agingHasTable($conn, 'aging_report_period')) {
        if ($resP = @$conn->query("SELECT MIN(month) AS min_m, MAX(month) AS max_m FROM aging_report_period")) {
            if ($rp = $resP->fetch_assoc()) {
                if (!empty($rp['min_m']) && agingParseMonth($rp['min_m'])) {
                    $minMonth = min($minMonth, $rp['min_m']);
                }
                if (!empty($rp['max_m']) && agingParseMonth($rp['max_m'])) {
                    $maxMonth = max($maxMonth, $rp['max_m']);
                }
            }
            $resP->free();
        }
    }

    $maxMonth = max($maxMonth, $curMonth);
    $tz = new DateTimeZone(AGING_TIMEZONE);
    $cursor = DateTimeImmutable::createFromFormat('!Y-m-d', $maxMonth . '-01', $tz);
    $stop = DateTimeImmutable::createFromFormat('!Y-m-d', $minMonth . '-01', $tz);

    $months = [];
    while ($cursor && $stop && $cursor >= $stop && count($months) < 120) {
        $ym = $cursor->format('Y-m');
        $months[] = [
            'month' => $ym,
            'label' => $cursor->format('F Y'),
        ];
        $cursor = $cursor->modify('-1 month');
    }

    return $months;
}

/**
 * Close a monthly Aging Report period, freezing all pharmacy summary rows and drilldown lines.
 */
function agingClosePeriod(mysqli $conn, string $month, array $actor, ?DateTimeImmutable $today = null): array
{
    agingSyncMysqlTimezone($conn);
    $actorRoleUpper = strtoupper(trim((string)($actor['role'] ?? '')));
    if (
        $actorRoleUpper !== 'SYSTEM'
        && !agingCanUserCloseMonth(
            $conn,
            $actorRoleUpper,
            isset($actor['id']) ? (int)$actor['id'] : null
        )
    ) {
        throw new RuntimeException('Access denied. Only ADMIN or authorized Accounting users can close a month.');
    }
    $validMonth = agingParseMonth($month);
    if ($validMonth === null) {
        throw new InvalidArgumentException('Invalid month format (expected YYYY-MM).');
    }
    if (!agingHasTable($conn, 'aging_report_period') || !agingHasTable($conn, 'aging_report_snapshot')) {
        throw new RuntimeException('Aging Report migration tables are not installed yet. Run migrations/aging_report_migration.sql first.');
    }

    $period = agingGetOrCreatePeriod($conn, $validMonth);
    $periodId = (int)$period['id'];

    $todayObj = $today ?? agingGetToday();
    $defaultDay = agingGetDefaultAsOfDay($conn);

    $conn->begin_transaction();
    try {
        // Lock the period row inside the transaction to prevent concurrent close/auto-close races
        $lockStmt = $conn->prepare("
            SELECT id, month, as_of_date, status, closed_at, closed_by, reopened_at, reopened_by, reopen_reason
            FROM aging_report_period
            WHERE id = ?
            FOR UPDATE
        ");
        if (!$lockStmt) {
            throw new RuntimeException('Failed to lock aging period row.');
        }
        $lockStmt->bind_param('i', $periodId);
        $lockStmt->execute();
        $lockedPeriod = $lockStmt->get_result()->fetch_assoc();
        $lockStmt->close();

        if (!$lockedPeriod) {
            throw new RuntimeException("Period {$validMonth} could not be found.");
        }
        if (($lockedPeriod['status'] ?? 'open') === 'closed') {
            throw new RuntimeException("Month {$validMonth} is already closed.");
        }
        $period = $lockedPeriod;

        $inputs = agingFetchLiveInputsFromDb($conn);
        $fileMap = $inputs['file_map'] ?? [];
        $report = agingBuildMonthlyReportData(
            $inputs['customers'],
            $inputs['invoices'],
            $inputs['payments'],
            $validMonth,
            $period['as_of_date'],
            $todayObj,
            $period,
            $defaultDay,
            $fileMap
        );

        $closedBy = mb_substr((string)($actor['name'] ?? 'User'), 0, 150);

        $updPeriod = $conn->prepare("
            UPDATE aging_report_period
            SET status = 'closed', closed_at = NOW(), closed_by = ?, as_of_date = ?
            WHERE id = ? AND status != 'closed'
        ");
        $updPeriod->bind_param('ssi', $closedBy, $report['as_of_date'], $periodId);
        if (!$updPeriod->execute()) {
            throw new RuntimeException('Failed to update period status: ' . $updPeriod->error);
        }
        if ($updPeriod->affected_rows === 0) {
            $updPeriod->close();
            throw new RuntimeException("Month {$validMonth} is already closed.");
        }
        $updPeriod->close();

        $delLines = $conn->prepare("DELETE FROM aging_report_snapshot_line WHERE period_id = ?");
        $delLines->bind_param('i', $periodId);
        $delLines->execute();
        $delLines->close();

        $delSnap = $conn->prepare("DELETE FROM aging_report_snapshot WHERE period_id = ?");
        $delSnap->bind_param('i', $periodId);
        $delSnap->execute();
        $delSnap->close();

        $insSnap = $conn->prepare("
            INSERT INTO aging_report_snapshot
                (period_id, customerID, pharmacy_key, pharmacy_name, terms_label, terms_days, terms_is_set,
                 current_amt, bucket_1_10, bucket_11_30, bucket_31_60, bucket_61_90, bucket_90_plus,
                 total_due, collected, balance, invoice_count, payment_count, has_multi_buckets, row_notes)
            VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
        ");

        $insLine = $conn->prepare("
            INSERT INTO aging_report_snapshot_line
                (period_id, snapshot_id, line_type, mgptracker_id, proc_trackerid, inv_no, normalized_inv_no,
                 invoice_date, terms_label, terms_days, due_date, due_date_override, orig_month,
                 amount, open_amount, paid_amount, age_days, bucket, bucket_label, paid_status, payment_date,
                 tags_json, invoice_file, ccdigit, trans_number, raw_status)
            VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
        ");

        foreach ($report['rows'] as $row) {
            $custId = (int)$row['primary_customer_id'];
            $pk = mb_substr((string)$row['pharmacy_key'], 0, 255);
            $pName = mb_substr((string)$row['pharmacy_name'], 0, 255);
            $tLabel = mb_substr((string)$row['terms_label'], 0, 50);
            $tDays = (int)$row['terms_days'];
            $tIsSet = $row['terms_is_set'] ? 1 : 0;
            $invCnt = (int)$row['invoice_count'];
            $payCnt = (int)$row['payment_count'];
            $multiB = $row['has_multi_buckets'] ? 1 : 0;
            $rNotes = mb_substr((string)$row['row_notes_text'], 0, 255);

            $insSnap->bind_param(
                'iisssiidddddddddiiis',
                $periodId,
                $custId,
                $pk,
                $pName,
                $tLabel,
                $tDays,
                $tIsSet,
                $row['current'],
                $row['1_10'],
                $row['11_30'],
                $row['31_60'],
                $row['61_90'],
                $row['90_plus'],
                $row['total_due'],
                $row['collected'],
                $row['balance'],
                $invCnt,
                $payCnt,
                $multiB,
                $rNotes
            );
            if (!$insSnap->execute()) {
                throw new RuntimeException('Failed to write snapshot row: ' . $insSnap->error);
            }
            $snapId = $insSnap->insert_id;

            foreach ($row['invoices'] as $inv) {
                $lineType = 'invoice';
                $mgpId = (int)$inv['mgptracker_id'];
                $procId = null;
                $invNo = mb_substr((string)$inv['inv_no'], 0, 255);
                $normInv = mb_substr((string)$inv['normalized_inv_no'], 0, 100);
                $invDate = $inv['date'] ?: null;
                $invTLabel = mb_substr((string)$inv['terms_label'], 0, 50);
                $invTDays = (int)$inv['terms_days'];
                $dueDate = $inv['due_date'] ?: null;
                $dueOv = $inv['due_date_override'] ?: null;
                $origM = $inv['orig_month'] ?: null;
                $amt = (float)$inv['amount'];
                $openAmt = (float)$inv['open_amount'];
                $paidAmt = (float)$inv['paid_in_month'];
                $age = $inv['age_days'] !== null ? (int)$inv['age_days'] : null;
                $bKey = (string)$inv['bucket'];
                $bLabel = (string)$inv['bucket_label'];
                $pStat = (string)$inv['paid_status'];
                $pDate = $inv['payment_date'] !== '' ? $inv['payment_date'] : null;
                $tagsJson = json_encode($inv['tags'] ?? []);
                $invFile = $inv['invoice_file'] ?: null;
                $ccNull = null;
                $trNull = null;
                $rsNull = null;

                $insLine->bind_param(
                    'iisiissssisssdddisssssssss',
                    $periodId,
                    $snapId,
                    $lineType,
                    $mgpId,
                    $procId,
                    $invNo,
                    $normInv,
                    $invDate,
                    $invTLabel,
                    $invTDays,
                    $dueDate,
                    $dueOv,
                    $origM,
                    $amt,
                    $openAmt,
                    $paidAmt,
                    $age,
                    $bKey,
                    $bLabel,
                    $pStat,
                    $pDate,
                    $tagsJson,
                    $invFile,
                    $ccNull,
                    $trNull,
                    $rsNull
                );
                if (!$insLine->execute()) {
                    throw new RuntimeException('Failed to write snapshot invoice line: ' . $insLine->error);
                }
            }

            foreach ($row['future_invoices'] as $finv) {
                $lineType = 'future_invoice';
                $mgpId = (int)$finv['mgptracker_id'];
                $procId = null;
                $invNo = mb_substr((string)$finv['inv_no'], 0, 255);
                $normInv = mb_substr((string)$finv['normalized_inv_no'], 0, 100);
                $invDate = $finv['date'] ?: null;
                $invTLabel = mb_substr((string)$finv['terms_label'], 0, 50);
                $invTDays = (int)$finv['terms_days'];
                $dueDate = $finv['due_date'] ?: null;
                $dueOv = $finv['due_date_override'] ?: null;
                $origM = $finv['orig_month'] ?: null;
                $amt = (float)$finv['amount'];
                $openAmt = (float)$finv['open_amount'];
                $paidAmt = 0.0;
                $age = $finv['age_days'] !== null ? (int)$finv['age_days'] : null;
                $bKey = 'future';
                $bLabel = 'Not Yet Due';
                $pStat = 'NOT YET DUE';
                $pDate = null;
                $tagsJson = json_encode($finv['tags'] ?? []);
                $invFile = $finv['invoice_file'] ?: null;
                $ccNull = null;
                $trNull = null;
                $rsNull = null;

                $insLine->bind_param(
                    'iisiissssisssdddisssssssss',
                    $periodId,
                    $snapId,
                    $lineType,
                    $mgpId,
                    $procId,
                    $invNo,
                    $normInv,
                    $invDate,
                    $invTLabel,
                    $invTDays,
                    $dueDate,
                    $dueOv,
                    $origM,
                    $amt,
                    $openAmt,
                    $paidAmt,
                    $age,
                    $bKey,
                    $bLabel,
                    $pStat,
                    $pDate,
                    $tagsJson,
                    $invFile,
                    $ccNull,
                    $trNull,
                    $rsNull
                );
                $insLine->execute();
            }

            foreach ($row['payments'] as $pay) {
                $lineType = 'payment';
                $mgpId = null;
                $procId = (int)$pay['proc_trackerid'];
                $invNo = mb_substr((string)$pay['inv_number'], 0, 255);
                $normInv = mb_substr((string)($pay['normalized_inv_no'] ?? ''), 0, 100);
                $invDate = null;
                $invTLabel = null;
                $invTDays = null;
                $dueDate = null;
                $dueOv = null;
                $origM = null;
                $amt = (float)$pay['amount'];
                $openAmt = 0.0;
                $paidAmt = (float)$pay['amount'];
                $age = null;
                $bKey = null;
                $bLabel = null;
                $pStat = null;
                $pDate = $pay['date'] !== '' ? $pay['date'] : null;
                $tagsJson = null;
                $invFile = !empty($pay['invoice_file']) ? $pay['invoice_file'] : null;
                $cc = mb_substr((string)($pay['ccdigit'] ?? ''), 0, 255);
                $tr = mb_substr((string)($pay['trans_number'] ?? ''), 0, 100);
                $rs = mb_substr((string)($pay['status'] ?? ''), 0, 100);

                $insLine->bind_param(
                    'iisiissssisssdddisssssssss',
                    $periodId,
                    $snapId,
                    $lineType,
                    $mgpId,
                    $procId,
                    $invNo,
                    $normInv,
                    $invDate,
                    $invTLabel,
                    $invTDays,
                    $dueDate,
                    $dueOv,
                    $origM,
                    $amt,
                    $openAmt,
                    $paidAmt,
                    $age,
                    $bKey,
                    $bLabel,
                    $pStat,
                    $pDate,
                    $tagsJson,
                    $invFile,
                    $cc,
                    $tr,
                    $rs
                );
                if (!$insLine->execute()) {
                    throw new RuntimeException('Failed to write snapshot payment line: ' . $insLine->error);
                }
            }
        }

        $insSnap->close();
        $insLine->close();

        agingSyncPaymentApplications($conn, $report['payment_applications_log']);

        agingWriteAuditLog(
            $conn,
            'close_month',
            'aging_report_period',
            $periodId,
            $validMonth,
            $actor,
            'Month closed and frozen',
            'open',
            'closed (as_of=' . $report['as_of_date'] . ', balance=$' . number_format($report['grand_totals']['balance'], 2) . ')',
            "{$closedBy} closed Aging Report for {$validMonth} (As of {$report['as_of_date']}). Grand Balance: $" . number_format($report['grand_totals']['balance'], 2)
        );

        $conn->commit();
        return agingFetchMonthlyReportFromDb($conn, $validMonth, $todayObj);
    } catch (Throwable $e) {
        $conn->rollback();
        throw $e;
    }
}

/**
 * Pure helper: verify a plaintext password against a stored password hash.
 */
function agingVerifyUniversalPasswordHash(string $password, ?string $storedHash): bool
{
    if ($password === '' || $storedHash === null || $storedHash === '') {
        return false;
    }
    return password_verify($password, $storedHash);
}

/**
 * Verify the system-wide Universal Password stored in system_settings (`universal_password`).
 * Returns ['configured' => bool, 'valid' => bool].
 */
function agingVerifyUniversalPassword(mysqli $conn, string $password): array
{
    if (!agingHasTable($conn, 'system_settings')) {
        return ['configured' => false, 'valid' => false];
    }

    $stmt = $conn->prepare("SELECT setting_value FROM system_settings WHERE setting_key = 'universal_password' LIMIT 1");
    if (!$stmt) {
        return ['configured' => false, 'valid' => false];
    }

    $stmt->execute();
    $row = $stmt->get_result()->fetch_assoc();
    $stmt->close();

    $storedHash = isset($row['setting_value']) ? (string)$row['setting_value'] : '';
    if ($storedHash === '') {
        return ['configured' => false, 'valid' => false];
    }

    return [
        'configured' => true,
        'valid'      => agingVerifyUniversalPasswordHash($password, $storedHash),
    ];
}

/**
 * Reopen a closed month (ADMIN and authorized Accounting leads only).
 * Removes frozen snapshot rows so the month computes live again.
 */
function agingReopenPeriod(mysqli $conn, string $month, string $auditNote, array $actor): array
{
    agingSyncMysqlTimezone($conn);
    if (!agingCanUserReopenMonth(
        $conn,
        (string)($actor['role'] ?? ''),
        isset($actor['id']) ? (int)$actor['id'] : null
    )) {
        throw new RuntimeException('Access denied. Only ADMIN or authorized Accounting users can reopen a closed month.');
    }

    $validMonth = agingParseMonth($month);
    if ($validMonth === null) {
        throw new InvalidArgumentException('Invalid month format (expected YYYY-MM).');
    }

    $cleanNote = trim($auditNote);
    if ($cleanNote === '') {
        $cleanNote = 'Verified via Universal Password';
    }

    if (!agingHasTable($conn, 'aging_report_period')) {
        throw new RuntimeException('Aging Report period table is not installed yet.');
    }

    $period = agingGetOrCreatePeriod($conn, $validMonth);
    if (($period['status'] ?? 'open') !== 'closed') {
        throw new RuntimeException("Month {$validMonth} is already open.");
    }

    $periodId = (int)$period['id'];
    $reopenedBy = mb_substr((string)($actor['name'] ?? 'Admin'), 0, 150);
    $noteShort = mb_substr($cleanNote, 0, 255);

    $conn->begin_transaction();
    try {
        $upd = $conn->prepare("
            UPDATE aging_report_period
            SET status = 'open', reopened_at = NOW(), reopened_by = ?, reopen_reason = ?
            WHERE id = ?
        ");
        $upd->bind_param('ssi', $reopenedBy, $noteShort, $periodId);
        if (!$upd->execute()) {
            throw new RuntimeException('Failed to reopen period: ' . $upd->error);
        }
        $upd->close();

        if (agingHasTable($conn, 'aging_report_snapshot_line')) {
            $delL = $conn->prepare("DELETE FROM aging_report_snapshot_line WHERE period_id = ?");
            $delL->bind_param('i', $periodId);
            $delL->execute();
            $delL->close();
        }
        if (agingHasTable($conn, 'aging_report_snapshot')) {
            $delS = $conn->prepare("DELETE FROM aging_report_snapshot WHERE period_id = ?");
            $delS->bind_param('i', $periodId);
            $delS->execute();
            $delS->close();
        }

        agingWriteAuditLog(
            $conn,
            'reopen_month',
            'aging_report_period',
            $periodId,
            $validMonth,
            $actor,
            $noteShort,
            'closed',
            'open',
            "{$reopenedBy} reopened Aging Report for {$validMonth} ({$noteShort})."
        );

        $conn->commit();
        return agingFetchMonthlyReportFromDb($conn, $validMonth);
    } catch (Throwable $e) {
        $conn->rollback();
        throw $e;
    }
}

/**
 * Optionally auto-close the previous month on/after 12:00 AM America/New_York on the 1st of the new month
 * when system_settings['aging_auto_close_enabled'] === '1'.
 */
function agingAutoClosePreviousMonthIfDue(mysqli $conn, ?DateTimeImmutable $nowEastern = null): void
{
    if (!agingHasTable($conn, 'system_settings') || !agingHasTable($conn, 'aging_report_period')) {
        return;
    }

    agingSyncMysqlTimezone($conn);
    $tz = new DateTimeZone(AGING_TIMEZONE);
    $now = $nowEastern ?? new DateTimeImmutable('now', $tz);

    $res = @$conn->query("SELECT setting_value FROM system_settings WHERE setting_key = 'aging_auto_close_enabled' LIMIT 1");
    $enabled = false;
    if ($res instanceof mysqli_result) {
        $r = $res->fetch_assoc();
        $res->free();
        $enabled = ($r && trim((string)$r['setting_value']) === '1');
    }
    if (!$enabled) {
        return;
    }

    $prevMonth = $now->modify('first day of last month')->format('Y-m');
    $stmt = $conn->prepare("SELECT status FROM aging_report_period WHERE month = ? LIMIT 1");
    if (!$stmt) {
        return;
    }
    $stmt->bind_param('s', $prevMonth);
    $stmt->execute();
    $row = $stmt->get_result()->fetch_assoc();
    $stmt->close();

    if ($row && $row['status'] === 'open') {
        try {
            agingClosePeriod($conn, $prevMonth, [
                'id'   => 0,
                'name' => 'SYSTEM (Auto-Close)',
                'role' => 'SYSTEM',
            ], $now->setTime(0, 0, 0));
        } catch (Throwable $e) {
            error_log('Aging auto-close error for ' . $prevMonth . ': ' . $e->getMessage());
        }
    }
}

/**
 * Pure helper: format the audit log summary string for a customer payment terms update.
 */
function agingFormatTermsAuditSummary(
    string $actorName,
    string $customerName,
    int $customerId,
    string $oldDesc,
    string $newDesc,
    string $reason = ''
): string {
    $cleanActor = trim($actorName) !== '' ? trim($actorName) : 'User';
    $cleanReason = trim($reason);
    $base = "{$cleanActor} set payment terms for {$customerName} (#{$customerId}) from {$oldDesc} to {$newDesc}";
    if ($cleanReason !== '') {
        $base .= ". Reason: {$cleanReason}";
    }
    return mb_substr($base, 0, 255);
}

/**
 * Update a customer's payment terms (AUTOPAY, NET15, NET30, or CUSTOM days).
 * Existing invoices retain their snapshotted terms_days_applied.
 */
function agingUpdateCustomerTerms(mysqli $conn, int $customerId, string $termsLabel, int $termsDays, array $actor, string $reason = ''): array
{
    if (!agingCustomerHasTermsColumns($conn)) {
        throw new RuntimeException('Customer payment terms columns are missing. Please run migrations/aging_report_migration.sql.');
    }

    $terms = agingNormalizeTerms($termsLabel, $termsDays);
    $stmtOld = $conn->prepare("SELECT customer_name, payment_terms_label, payment_terms_days FROM customer WHERE customer_id = ? LIMIT 1");
    $stmtOld->bind_param('i', $customerId);
    $stmtOld->execute();
    $oldRow = $stmtOld->get_result()->fetch_assoc();
    $stmtOld->close();

    if (!$oldRow) {
        throw new RuntimeException('Customer not found.');
    }

    $upd = $conn->prepare("UPDATE customer SET payment_terms_label = ?, payment_terms_days = ? WHERE customer_id = ?");
    $upd->bind_param('sii', $terms['label'], $terms['days'], $customerId);
    if (!$upd->execute()) {
        throw new RuntimeException('Failed to update customer payment terms: ' . $upd->error);
    }
    $upd->close();

    $oldDesc = ($oldRow['payment_terms_label'] ?? 'UNSET') . ' (' . ($oldRow['payment_terms_days'] ?? 'NULL') . 'd)';
    $newDesc = $terms['label'] . ' (' . $terms['days'] . 'd)';
    $cleanReason = trim($reason);
    $reasonForAudit = $cleanReason !== '' ? mb_substr($cleanReason, 0, 255) : 'Updated customer payment terms';
    $summaryText = agingFormatTermsAuditSummary(
        (string)($actor['name'] ?? 'User'),
        (string)$oldRow['customer_name'],
        $customerId,
        $oldDesc,
        $newDesc,
        $cleanReason
    );

    agingWriteAuditLog(
        $conn,
        'terms_edit',
        'customer',
        $customerId,
        null,
        $actor,
        $reasonForAudit,
        $oldDesc,
        $newDesc,
        $summaryText
    );

    $terms['reason'] = $reasonForAudit;
    return $terms;
}

/**
 * Manually override the due date of a single invoice (logged with who, when, why).
 */
function agingOverrideInvoiceDueDate(mysqli $conn, int $trackerId, ?string $overrideDateStr, string $reason, array $actor): array
{
    agingSyncMysqlTimezone($conn);
    if (!agingTrackerHasOverrideColumns($conn)) {
        throw new RuntimeException('Invoice due date override columns are missing. Please run migrations/aging_report_migration.sql.');
    }

    $cleanReason = trim($reason);
    if ($cleanReason === '') {
        throw new InvalidArgumentException('A reason is required to override an invoice due date.');
    }

    $parsedOv = null;
    if ($overrideDateStr !== null && trim($overrideDateStr) !== '') {
        $parsedOv = agingParseDate($overrideDateStr);
        if ($parsedOv === null) {
            throw new InvalidArgumentException('Please provide a valid due date (YYYY-MM-DD).');
        }
    }

    $stmtOld = $conn->prepare("SELECT inv_no, account_name, due_date, due_date_override FROM mgp_maintracker WHERE mgptracker_id = ? AND (is_deleted = 0 OR is_deleted IS NULL) LIMIT 1");
    $stmtOld->bind_param('i', $trackerId);
    $stmtOld->execute();
    $oldRow = $stmtOld->get_result()->fetch_assoc();
    $stmtOld->close();

    if (!$oldRow) {
        throw new RuntimeException('Invoice record not found.');
    }

    $ovVal = $parsedOv ? $parsedOv->format('Y-m-d') : null;
    $actorName = mb_substr((string)($actor['name'] ?? 'User'), 0, 150);
    $reasonShort = mb_substr($cleanReason, 0, 255);

    if ($ovVal !== null) {
        $upd = $conn->prepare("
            UPDATE mgp_maintracker
            SET due_date_override = ?, due_date_override_by = ?, due_date_override_at = NOW(), due_date_override_reason = ?
            WHERE mgptracker_id = ?
        ");
        $upd->bind_param('sssi', $ovVal, $actorName, $reasonShort, $trackerId);
    } else {
        $upd = $conn->prepare("
            UPDATE mgp_maintracker
            SET due_date_override = NULL, due_date_override_by = ?, due_date_override_at = NOW(), due_date_override_reason = ?
            WHERE mgptracker_id = ?
        ");
        $upd->bind_param('ssi', $actorName, $reasonShort, $trackerId);
    }

    if (!$upd->execute()) {
        throw new RuntimeException('Failed to update due date override: ' . $upd->error);
    }
    $upd->close();

    $oldEff = $oldRow['due_date_override'] ?: ($oldRow['due_date'] ?? 'NULL');
    $newEff = $ovVal ?: ($oldRow['due_date'] ?? 'RESET');

    agingWriteAuditLog(
        $conn,
        'due_date_override',
        'mgp_maintracker',
        $trackerId,
        $ovVal ? substr($ovVal, 0, 7) : null,
        $actor,
        $reasonShort,
        (string)$oldEff,
        (string)$newEff,
        "{$actorName} overrode due date for {$oldRow['inv_no']} ({$oldRow['account_name']}) from {$oldEff} to {$newEff}. Reason: {$reasonShort}"
    );

    return [
        'mgptracker_id' => $trackerId,
        'due_date_override' => $ovVal,
        'due_date_override_by' => $actorName,
        'due_date_override_reason' => $reasonShort,
    ];
}

/**
 * When a new valid invoice is uploaded or resolved, find any confirmed unapplied/early payments
 * in process_tracker matching (customerID / normalized pharmacy name + normalized inv_no) and
 * record them in payment_application so they auto-apply without double counting.
 */
function agingAutoApplyPrepaymentsForInvoice(
    mysqli $conn,
    int $trackerId,
    int $customerId,
    string $pharmacyName,
    string $invNo,
    string $invoiceDate,
    string $dueDate
): array {
    $normInv = agingNormalizeInvoiceNo($invNo);
    $normPharm = agingNormalizePharmacyName($pharmacyName);
    if ($trackerId <= 0 || $normInv === '' || ($customerId <= 0 && $normPharm === '')) {
        return [];
    }

    $entryMonth = substr($dueDate, 0, 7);
    $res = $conn->query("
        SELECT proc_trackerid, customer_id, date, pharmacy_name, inv_number, processed_amount, status
        FROM process_tracker
        ORDER BY date ASC, proc_trackerid ASC
    ");
    if (!$res) {
        return [];
    }

    $matched = [];
    while ($p = $res->fetch_assoc()) {
        if (!agingIsCollectedPaymentStatus($p['status'] ?? '')) {
            continue;
        }
        if (agingNormalizeInvoiceNo($p['inv_number'] ?? '') !== $normInv) {
            continue;
        }
        $pCust = (int)($p['customer_id'] ?? 0);
        $pPharm = agingNormalizePharmacyName($p['pharmacy_name'] ?? '');
        $sameCustomer = ($customerId > 0 && $pCust > 0)
            ? ($pCust === $customerId)
            : ($normPharm !== '' && $pPharm === $normPharm);
        if (!$sameCustomer) {
            continue;
        }

        $amt = is_numeric($p['processed_amount'] ?? null) ? round((float)$p['processed_amount'], 2) : 0.0;
        if ($amt == 0.0) {
            continue;
        }

        $payDateObj = agingParseDate($p['date'] ?? null);
        $pDateStr = $payDateObj ? $payDateObj->format('Y-m-d') : $invoiceDate;
        $pMonth = substr($pDateStr, 0, 7);
        $appMonth = ($pMonth > $entryMonth) ? $pMonth : $entryMonth;

        $matched[] = [
            'proc_trackerid'    => (int)$p['proc_trackerid'],
            'mgptracker_id'     => $trackerId,
            'customer_id'       => $customerId > 0 ? $customerId : $pCust,
            'pharmacy_key'      => $normPharm,
            'normalized_inv_no' => $normInv,
            'payment_date'      => $pDateStr,
            'payment_month'     => $pMonth,
            'applied_month'     => $appMonth,
            'amount_applied'    => $amt,
            'unapplied_amount'  => 0.0,
            'status'            => 'applied',
            'notes'             => ($pMonth < $entryMonth || $pDateStr < $invoiceDate)
                ? 'Prepaid auto-applied on invoice upload'
                : 'Auto-applied on invoice upload',
        ];
    }
    $res->free();

    if (!empty($matched)) {
        agingSyncPaymentApplications($conn, $matched);
    }

    return $matched;
}

/**
 * Pure helper: build the notification payload for a resolved unreadable upload.
 * Keeps title/message safely within VARCHAR(255) and returns role-specific Aging Report links.
 */
function agingBuildReviewResolvedNotificationPayload(array $resolved, array $actor): array
{
    $actorName = trim((string)($actor['name'] ?? 'Accounting'));
    if ($actorName === '') {
        $actorName = 'Accounting';
    }

    $trackerId = (int)($resolved['mgptracker_id'] ?? 0);
    $pharmacyName = trim((string)($resolved['pharmacy_name'] ?? 'Unknown Pharmacy'));
    $invNo = trim((string)($resolved['inv_no'] ?? ''));
    $dateStr = trim((string)($resolved['date'] ?? ''));
    $dueDateStr = trim((string)($resolved['due_date'] ?? ''));
    $amount = round((float)($resolved['amount'] ?? 0.0), 2);
    $entryMonth = agingParseMonth($resolved['entry_month'] ?? ($dueDateStr !== '' ? substr($dueDateStr, 0, 7) : null));
    $entryMonthLabel = $entryMonth !== null ? agingFormatMonthLabel($entryMonth) : '';

    $amountFormatted = '$' . number_format($amount, 2);
    $detailsParts = [];
    if ($invNo !== '') {
        $detailsParts[] = $invNo;
    }
    if ($dateStr !== '') {
        $detailsParts[] = $dateStr;
    }
    if ($dueDateStr !== '') {
        $detailsParts[] = 'due ' . $dueDateStr;
    }
    $detailsParts[] = $amountFormatted;

    $idPrefix = $trackerId > 0 ? " #{$trackerId}" : '';
    $movedSuffix = $entryMonthLabel !== '' ? " -> {$entryMonthLabel} Aging Report" : ' -> Aging Report';

    $message = "{$actorName} fixed unreadable upload{$idPrefix}: {$pharmacyName} (" . implode(', ', $detailsParts) . "){$movedSuffix}.";
    $querySuffix = $entryMonth !== null ? ('?month=' . rawurlencode($entryMonth)) : '';

    return [
        'type'       => 'aging_review_resolved',
        'title'      => mb_substr('Unreadable Upload Fixed (Aging Report)', 0, 255),
        'message'    => mb_substr($message, 0, 255),
        'created_by' => mb_substr($actorName, 0, 255),
        'links'      => [
            'ADMIN'      => '/access/admin/aging_report.php' . $querySuffix,
            'ACCOUNTING' => '/access/receivable/aging_report.php' . $querySuffix,
        ],
    ];
}

/**
 * Insert in-app notifications for ADMIN and ACCOUNTING users (excluding the acting user)
 * when an unreadable upload is resolved in the Aging Report module.
 * Returns the number of notifications created.
 */
function agingSendReviewResolvedNotifications(mysqli $conn, array $resolved, array $actor): int
{
    if (!agingHasTable($conn, 'notifications') || !agingHasTable($conn, 'user')) {
        return 0;
    }

    $payload = agingBuildReviewResolvedNotificationPayload($resolved, $actor);
    $actorId = (int)($actor['id'] ?? 0);

    if ($actorId > 0) {
        $userStmt = $conn->prepare("
            SELECT emp_id, emp_type
            FROM user
            WHERE UPPER(TRIM(emp_type)) IN ('ADMIN', 'ACCOUNTING')
              AND emp_id != ?
        ");
        if (!$userStmt) {
            return 0;
        }
        $userStmt->bind_param('i', $actorId);
    } else {
        $userStmt = $conn->prepare("
            SELECT emp_id, emp_type
            FROM user
            WHERE UPPER(TRIM(emp_type)) IN ('ADMIN', 'ACCOUNTING')
        ");
        if (!$userStmt) {
            return 0;
        }
    }

    if (!$userStmt->execute()) {
        $userStmt->close();
        return 0;
    }

    $usersRes = $userStmt->get_result();
    $recipients = [];
    while ($u = $usersRes->fetch_assoc()) {
        $recipients[] = $u;
    }
    $userStmt->close();

    if (empty($recipients)) {
        return 0;
    }

    $insStmt = $conn->prepare("
        INSERT INTO notifications
            (user_id, type, title, message, link, created_by, date, is_read)
        VALUES
            (?, ?, ?, ?, ?, ?, UTC_TIMESTAMP(), 0)
    ");
    if (!$insStmt) {
        return 0;
    }

    $sentCount = 0;
    foreach ($recipients as $rec) {
        $recipientId = (int)($rec['emp_id'] ?? 0);
        if ($recipientId <= 0) {
            continue;
        }
        $roleUpper = strtoupper(trim((string)($rec['emp_type'] ?? '')));
        $link = $payload['links'][$roleUpper] ?? $payload['links']['ACCOUNTING'];
        $linkClean = mb_substr($link, 0, 255);

        $insStmt->bind_param(
            'isssss',
            $recipientId,
            $payload['type'],
            $payload['title'],
            $payload['message'],
            $linkClean,
            $payload['created_by']
        );
        if (@$insStmt->execute()) {
            $sentCount++;
        }
    }
    $insStmt->close();

    return $sentCount;
}
