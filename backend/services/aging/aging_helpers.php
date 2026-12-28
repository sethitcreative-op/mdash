<?php
/**
 * Aging Report Helpers: permissions, US/Eastern date utilities, terms parsing, normalization & schema probes.
 */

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
 * Parse a Y-m-d or Y-m-d H:i:s date/datetime string strictly in America/New_York at 00:00:00.
 * Returns null for empty, '0000-00-00', pre-2000, or invalid calendar dates.
 */
function agingParseDate(?string $dateStr): ?DateTimeImmutable
{
    $trimmed = trim((string)$dateStr);
    if ($trimmed === '' || strpos($trimmed, '0000-00-00') === 0) {
        return null;
    }

    if (!preg_match('/^(\d{4}-\d{2}-\d{2})(?:[T\s](\d{2}:\d{2}(?::\d{2})?)(?:\.\d+)?(Z|[+-]\d{2}:?\d{2})?)?$/', $trimmed, $m)) {
        return null;
    }

    $ymd = $m[1];
    $tz = new DateTimeZone(AGING_TIMEZONE);
    if (!empty($m[2])) {
        $timePart = strlen($m[2]) === 5 ? ($m[2] . ':00') : $m[2];
        $tzSuffix = $m[3] ?? '';
        if ($tzSuffix !== '') {
            $parsed = DateTimeImmutable::createFromFormat('Y-m-d H:i:sP', $ymd . ' ' . $timePart . ($tzSuffix === 'Z' ? '+00:00' : $tzSuffix));
            if ($parsed === false) {
                return null;
            }
            $dt = $parsed->setTimezone($tz)->setTime(0, 0, 0);
        } else {
            $parsed = DateTimeImmutable::createFromFormat('Y-m-d H:i:s', $ymd . ' ' . $timePart, $tz);
            if ($parsed === false || $parsed->format('Y-m-d') !== $ymd) {
                return null;
            }
            $dt = $parsed->setTime(0, 0, 0);
        }
    } else {
        $dt = DateTimeImmutable::createFromFormat('!Y-m-d', $ymd, $tz);
        if ($dt === false || $dt->format('Y-m-d') !== $ymd) {
            return null;
        }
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
 * Normalize legacy equivalent paid aliases (e.g. PAID IN ONE UP) to canonical PAID.
 */
function agingNormalizePaidAlias(?string $status): string
{
    $clean = trim((string)$status);
    if (strtoupper($clean) === 'PAID IN ONE UP') {
        return 'PAID';
    }
    return $clean;
}

/**
 * Determine if a process_tracker status counts toward Collected.
 * Settled statuses only: PAID, COMPLETED, WEBSITE PAID, PAYLINK PAID, PAID IN ONE UP.
 * Never counted: Pending, SENT, WEBSITE, PAYLINK, DECLINED, DECLINE, Cancelled, TO PROCESS, etc.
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

