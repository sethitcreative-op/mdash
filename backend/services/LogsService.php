<?php
/**
 * Shared System Logs Service
 *
 * Read-only query, classification, timezone normalization, role filtering,
 * summary aggregation, and CSV export helpers across MDash audit tables:
 *   - log_entries (general activity)
 *   - sensitive_access_logs (card reveal audit — ADMIN & ACCOUNTING only)
 *   - aging_report_audit_log (aging period / terms / override audit)
 *   - mgptracker_logs (MGP Main Tracker field history)
 *   - process_tracker_logs (Process Tracker field history)
 *
 * Preserves existing database schema and sp_get_log_entries stored procedure.
 */

const SYSTEM_LOGS_DISPLAY_TZ = 'America/New_York';
const SYSTEM_LOGS_DB_TZ = 'UTC';

require_once MDASH_BACKEND_ROOT . '/access/TextNormalizer.php';

const SYSTEM_LOGS_ALLOWED_ROLES = ['ADMIN', 'ACCOUNTING', 'ADMIN_SALES', 'EMPLOYEE'];
const SYSTEM_LOGS_SENSITIVE_ROLES = ['ADMIN', 'ACCOUNTING'];

const SYSTEM_LOGS_SOURCES = [
    'activity',
    'sensitive',
    'payment_charges',
    'aging',
    'main_tracker',
    'process_tracker',
];

const SYSTEM_LOGS_CATEGORIES = [
    '',
    'security',
    'create',
    'update',
    'delete',
    'failed',
];

/**
 * Normalize an upper-trimmed user role string.
 */
function systemLogsNormalizeRole(?string $role): string
{
    return strtoupper(trim((string)$role));
}

/**
 * Determine if the role is allowed to access System Logs at all.
 */
function systemLogsIsRoleAllowed(?string $role): bool
{
    return in_array(systemLogsNormalizeRole($role), SYSTEM_LOGS_ALLOWED_ROLES, true);
}

/**
 * Determine if the role can view a specific log source.
 * Activity, sensitive card-reveal, and payment-charge logs are restricted to ADMIN and ACCOUNTING.
 */
function systemLogsCanViewSource(string $source, ?string $role): bool
{
    $normRole = systemLogsNormalizeRole($role);
    if (!in_array($normRole, SYSTEM_LOGS_ALLOWED_ROLES, true)) {
        return false;
    }

    if (in_array($source, ['activity', 'sensitive', 'payment_charges'], true)) {
        return in_array($normRole, SYSTEM_LOGS_SENSITIVE_ROLES, true);
    }

    return in_array($source, SYSTEM_LOGS_SOURCES, true);
}

/**
 * Normalize and validate a requested log source.
 */
function systemLogsNormalizeSource(?string $source): string
{
    $val = strtolower(trim((string)$source));
    if ($val === '' || !in_array($val, SYSTEM_LOGS_SOURCES, true)) {
        return 'activity';
    }
    return $val;
}

/**
 * Normalize and validate a requested category filter.
 */
function systemLogsNormalizeCategory(?string $category): string
{
    $val = strtolower(trim((string)$category));
    if ($val === 'all') {
        return '';
    }
    if ($val === 'otp' || $val === 'login') {
        return 'security';
    }
    if ($val === 'added') {
        return 'create';
    }
    if ($val === 'updated') {
        return 'update';
    }
    if ($val === 'deleted') {
        return 'delete';
    }
    if (!in_array($val, SYSTEM_LOGS_CATEGORIES, true)) {
        return '';
    }
    return $val;
}

/**
 * Validate a YYYY-MM-DD date string strictly.
 */
function systemLogsParseDateYmd(?string $value): ?string
{
    $raw = trim((string)$value);
    if ($raw === '' || !preg_match('/^\d{4}-\d{2}-\d{2}$/', $raw)) {
        return null;
    }

    $dt = DateTimeImmutable::createFromFormat('!Y-m-d', $raw, new DateTimeZone(SYSTEM_LOGS_DISPLAY_TZ));
    if ($dt === false || $dt->format('Y-m-d') !== $raw) {
        return null;
    }
    return $raw;
}

/**
 * Convert Eastern (America/New_York) inclusive start/end YYYY-MM-DD dates into
 * storage-timezone DATETIME strings ('Y-m-d H:i:s') for SQL WHERE filtering.
 */
function systemLogsEasternRangeToQueryBounds(?string $startYmd, ?string $endYmd, string $storageTz = SYSTEM_LOGS_DB_TZ): array
{
    $start = systemLogsParseDateYmd($startYmd);
    $end = systemLogsParseDateYmd($endYmd);

    if ($start !== null && $end !== null && $start > $end) {
        $tmp = $start;
        $start = $end;
        $end = $tmp;
    }

    $etTz = new DateTimeZone(SYSTEM_LOGS_DISPLAY_TZ);
    $targetTz = new DateTimeZone($storageTz);

    $startBound = null;
    $endBound = null;

    if ($start !== null) {
        $dtStart = new DateTimeImmutable($start . ' 00:00:00', $etTz);
        $startBound = $dtStart->setTimezone($targetTz)->format('Y-m-d H:i:s');
    }

    if ($end !== null) {
        $dtEnd = new DateTimeImmutable($end . ' 23:59:59', $etTz);
        $endBound = $dtEnd->setTimezone($targetTz)->format('Y-m-d H:i:s');
    }

    return [
        'start_ymd' => $start,
        'end_ymd' => $end,
        'start_sql' => $startBound,
        'end_sql' => $endBound,
    ];
}

/**
 * Convert a stored DB timestamp into America/New_York display strings.
 */
function systemLogsFormatDisplayTimestamp(?string $rawDate, string $storageTz = SYSTEM_LOGS_DB_TZ): array
{
    $raw = trim((string)$rawDate);
    if ($raw === '' || $raw === '0000-00-00 00:00:00') {
        return [
            'display' => '',
            'day' => '',
            'time' => '',
            'iso' => '',
        ];
    }

    try {
        $dt = new DateTimeImmutable($raw, new DateTimeZone($storageTz));
        $et = $dt->setTimezone(new DateTimeZone(SYSTEM_LOGS_DISPLAY_TZ));
        return [
            'display' => $et->format('M d, Y h:i A'),
            'day' => $et->format('M d, Y'),
            'time' => $et->format('h:i A'),
            'iso' => $et->format('Y-m-d H:i:s'),
        ];
    } catch (\Throwable $e) {
        return [
            'display' => $raw,
            'day' => $raw,
            'time' => '',
            'iso' => $raw,
        ];
    }
}

/**
 * Short human-readable device summary from HTTP User-Agent.
 */
function systemLogsDescribeUserAgent(?string $userAgent): string
{
    $ua = trim((string)$userAgent);
    if ($ua === '') {
        return 'Unknown device';
    }

    if (preg_match('/iPhone/i', $ua)) {
        $os = 'iPhone (iOS)';
    } elseif (preg_match('/iPad/i', $ua)) {
        $os = 'iPad (iOS)';
    } elseif (preg_match('/Android/i', $ua)) {
        $os = 'Android';
    } elseif (preg_match('/Windows NT 10/i', $ua)) {
        $os = 'Windows 10/11';
    } elseif (preg_match('/Windows NT/i', $ua)) {
        $os = 'Windows';
    } elseif (preg_match('/Mac OS X/i', $ua)) {
        $os = 'macOS';
    } elseif (preg_match('/Linux/i', $ua)) {
        $os = 'Linux';
    } else {
        $os = 'Unknown OS';
    }

    if (preg_match('/Edg\//i', $ua)) {
        $browser = 'Edge';
    } elseif (preg_match('/OPR\//i', $ua)) {
        $browser = 'Opera';
    } elseif (preg_match('/Chrome\//i', $ua) && !preg_match('/Chromium/i', $ua)) {
        $browser = 'Chrome';
    } elseif (preg_match('/Firefox\//i', $ua)) {
        $browser = 'Firefox';
    } elseif (preg_match('/Safari\//i', $ua) && !preg_match('/Chrome/i', $ua)) {
        $browser = 'Safari';
    } else {
        $browser = 'Unknown browser';
    }

    return $browser . ' on ' . $os;
}

/**
 * Neutralize spreadsheet formula injection when exporting CSV cells.
 */
function systemLogsSanitizeCsvCell($value): string
{
    return mdash_sanitize_csv_cell($value);
}

/**
 * Classify a log row into a normalized category key and human label.
 */
function systemLogsClassifyEntry(string $source, array $row): array
{
    if ($source === 'sensitive') {
        $status = strtoupper(trim((string)($row['status'] ?? '')));
        if ($status === 'SUCCESS') {
            return ['key' => 'security', 'label' => 'Authorized'];
        }
        if ($status === 'ERROR') {
            return ['key' => 'failed', 'label' => 'Error'];
        }
        return ['key' => 'failed', 'label' => 'Failed'];
    }

    if ($source === 'payment_charges') {
        $status = strtoupper(trim((string)($row['status'] ?? '')));
        $act = strtoupper(trim((string)($row['action_type'] ?? '')));
        if (in_array($status, ['DECLINED', 'FAILED', 'ERROR'], true) || $act === 'REVEAL_FAILED') {
            return ['key' => 'failed', 'label' => $status !== '' ? ucwords(strtolower($status)) : 'Failed'];
        }
        if ($act === 'METHOD_DELETED' || in_array($status, ['DELETED', 'VOID'], true)) {
            return ['key' => 'delete', 'label' => $status === 'VOID' ? 'Voided' : 'Deleted'];
        }
        if ($act === 'METHOD_ADDED') {
            return ['key' => 'create', 'label' => 'Method Added'];
        }
        if ($act === 'METHOD_UPDATED') {
            return ['key' => 'update', 'label' => 'Method Updated'];
        }
        return ['key' => 'security', 'label' => $act !== '' ? ucwords(strtolower(str_replace('_', ' ', $act))) : 'Charge Event'];
    }

    if ($source === 'aging') {
        $actionType = strtoupper(trim((string)($row['action_type'] ?? '')));
        $map = [
            'UPDATE_CUSTOMER_TERMS' => ['update', 'Terms Edit'],
            'TERMS_EDIT'            => ['update', 'Terms Edit'],
            'OVERRIDE_DUE_DATE'     => ['update', 'Due Override'],
            'DUE_DATE_OVERRIDE'     => ['update', 'Due Override'],
            'CLEAR_DUE_DATE_OVERRIDE' => ['update', 'Override Cleared'],
            'CLOSE_MONTH'           => ['security', 'Month Closed'],
            'REOPEN_MONTH'          => ['delete', 'Month Reopened'],
            'REOPEN_MONTH_FAILED'   => ['failed', 'Reopen Failed'],
            'RESOLVE_REVIEW'        => ['create', 'Review Resolved'],
            'UPDATE_AS_OF_DATE'     => ['update', 'As-Of Date'],
            'AS_OF_DATE_EDIT'       => ['update', 'As-Of Date'],
            'UPDATE_DEFAULT_AS_OF_DAY' => ['update', 'Default As-Of'],
        ];
        if (isset($map[$actionType])) {
            return ['key' => $map[$actionType][0], 'label' => $map[$actionType][1]];
        }
        $label = $actionType !== '' ? ucwords(strtolower(str_replace('_', ' ', $actionType))) : 'Aging Audit';
        if ($actionType !== '' && substr($actionType, -7) === '_FAILED') {
            return ['key' => 'failed', 'label' => $label];
        }
        return ['key' => 'update', 'label' => $label];
    }

    $desc = strtolower((string)($row['description'] ?? ''));
    $logType = strtolower(trim((string)($row['log_type'] ?? '')));

    if (
        $source === 'activity' &&
        preg_match('/\b(failed|incorrect|locked out|lockout|otp blocked|denied|invalid|expired)\b/i', $desc)
    ) {
        return ['key' => 'failed', 'label' => 'Failed'];
    }

    if (
        $logType === 'delete_customer' ||
        preg_match('/\b(delete[ds]?|soft-deleted|removed?)\b/i', $desc)
    ) {
        return ['key' => 'delete', 'label' => 'Deleted'];
    }

    if (preg_match('/\b(added|created?|registered|uploaded?|inserted|new entry)\b/i', $desc)) {
        return ['key' => 'create', 'label' => 'Added'];
    }

    if (preg_match('/\b(updated?|edited?|changed?|modified|override|overridden|resolved?|assigned|reassigned|closed|reopened)\b/i', $desc)) {
        return ['key' => 'update', 'label' => 'Updated'];
    }

    if (
        $logType === 'login' ||
        preg_match('/\b(otp|logged|login|logout|authenticated|password|cc information|card)\b/i', $desc)
    ) {
        return ['key' => 'security', 'label' => 'Login / Security'];
    }

    return ['key' => 'other', 'label' => 'Activity'];
}

/**
 * SQL predicate for filtering log_entries by semantic category.
 */
function systemLogsBuildActivityCategoryWhere(string $category, string $alias = 'le'): string
{
    $p = $alias !== '' ? ($alias . '.') : '';
    $desc = "LOWER(COALESCE({$p}description, ''))";
    $type = "LOWER(TRIM(COALESCE({$p}log_type, '')))";

    $failedCond = "({$desc} LIKE '%failed%' OR {$desc} LIKE '%incorrect%' OR {$desc} LIKE '%locked out%' OR {$desc} LIKE '%lockout%' OR {$desc} LIKE '%otp blocked%' OR {$desc} LIKE '%denied%' OR {$desc} LIKE '%invalid%' OR {$desc} LIKE '%expired%')";
    $deleteCond = "({$type} = 'delete_customer' OR {$desc} LIKE '%delete%' OR {$desc} LIKE '%soft-deleted%' OR {$desc} LIKE '%removed%')";
    $createCond = "({$desc} LIKE '%added%' OR {$desc} LIKE '%created%' OR {$desc} LIKE '%registered%' OR {$desc} LIKE '%uploaded%' OR {$desc} LIKE '%inserted%' OR {$desc} LIKE '%new entry%')";
    $updateCond = "({$desc} LIKE '%updated%' OR {$desc} LIKE '%edited%' OR {$desc} LIKE '%changed%' OR {$desc} LIKE '%modified%' OR {$desc} LIKE '%override%' OR {$desc} LIKE '%overridden%' OR {$desc} LIKE '%resolved%' OR {$desc} LIKE '%assigned%' OR {$desc} LIKE '%closed%' OR {$desc} LIKE '%reopened%')";
    $securityCond = "({$type} = 'login' OR {$desc} LIKE '%otp%' OR {$desc} LIKE '%logged%' OR {$desc} LIKE '%login%' OR {$desc} LIKE '%logout%' OR {$desc} LIKE '%authenticated%' OR {$desc} LIKE '%password%' OR {$desc} LIKE '%cc information%')";

    switch ($category) {
        case 'failed':
            return $failedCond;
        case 'delete':
            return "NOT {$failedCond} AND {$deleteCond}";
        case 'create':
            return "NOT {$failedCond} AND NOT {$deleteCond} AND {$createCond}";
        case 'update':
            return "NOT {$failedCond} AND NOT {$deleteCond} AND NOT {$createCond} AND {$updateCond}";
        case 'security':
            return $securityCond;
        default:
            return '1=1';
    }
}

/**
 * Check safely if a table exists in the active schema.
 */
function systemLogsHasTable(mysqli $conn, string $table): bool
{
    static $cache = [];
    $key = spl_object_id($conn) . ':' . $table;
    if (isset($cache[$key])) {
        return $cache[$key];
    }

    $escaped = $conn->real_escape_string($table);
    $res = @$conn->query("SHOW TABLES LIKE '{$escaped}'");
    $exists = ($res && $res->num_rows > 0);
    if ($res instanceof mysqli_result) {
        $res->close();
    }
    $cache[$key] = $exists;
    return $exists;
}

/**
 * Drain any trailing result sets left by a MySQL stored procedure CALL.
 */
function systemLogsDrainResults(mysqli $conn): void
{
    while ($conn->more_results()) {
        if ($conn->next_result()) {
            $extra = $conn->store_result();
            if ($extra instanceof mysqli_result) {
                $extra->free();
            }
        }
    }
}

/**
 * Helper to execute a prepared statement with dynamic params.
 */
function systemLogsExecPrepared(mysqli $conn, string $sql, string $types = '', array $params = []): array
{
    $stmt = $conn->prepare($sql);
    if (!$stmt) {
        throw new Exception('Prepare failed: ' . $conn->error);
    }

    if ($types !== '' && !empty($params)) {
        $stmt->bind_param($types, ...$params);
    }

    if (!$stmt->execute()) {
        $err = $stmt->error;
        $stmt->close();
        throw new Exception('Execute failed: ' . $err);
    }

    $res = $stmt->get_result();
    $rows = [];
    if ($res) {
        while ($row = $res->fetch_assoc()) {
            $rows[] = $row;
        }
        $res->free();
    }
    $stmt->close();
    return $rows;
}

/**
 * Build a human-readable summary string for an aging_report_audit_log row.
 */
function systemLogsFormatAgingDescription(array $row): string
{
    $actor = trim((string)($row['actor_name'] ?? 'System'));
    $role = trim((string)($row['actor_role'] ?? ''));
    $action = trim((string)($row['action_type'] ?? 'AUDIT'));
    $targetType = trim((string)($row['target_type'] ?? ''));
    $targetId = isset($row['target_id']) && $row['target_id'] !== null ? ('#' . $row['target_id']) : '';
    $period = trim((string)($row['period_month'] ?? ''));
    $reason = trim((string)($row['reason'] ?? ''));
    $oldVal = trim((string)($row['old_value'] ?? ''));
    $newVal = trim((string)($row['new_value'] ?? ''));

    $parts = [];
    $actorText = $role !== '' ? "{$actor} ({$role})" : $actor;
    $actionLabel = ucwords(strtolower(str_replace('_', ' ', $action)));
    $targetText = trim($targetType . ' ' . $targetId);

    $head = $actorText . ' performed ' . $actionLabel;
    if ($targetText !== '') {
        $head .= ' on ' . $targetText;
    }
    if ($period !== '') {
        $head .= ' [' . $period . ']';
    }
    $parts[] = $head . '.';

    if ($oldVal !== '' || $newVal !== '') {
        $parts[] = 'Change: ' . ($oldVal !== '' ? $oldVal : '—') . ' → ' . ($newVal !== '' ? $newVal : '—') . '.';
    }
    if ($reason !== '') {
        $parts[] = 'Reason: ' . $reason;
    }

    return implode(' ', $parts);
}

/**
 * Build a human-readable summary string for a sensitive_access_logs row.
 */
function systemLogsFormatSensitiveDescription(array $row): string
{
    $email = trim((string)($row['user_email'] ?? 'Unknown user'));
    $role = trim((string)($row['user_role'] ?? ''));
    $status = strtoupper(trim((string)($row['status'] ?? 'UNKNOWN')));
    $action = trim((string)($row['action'] ?? 'VIEW_FULL_CARD'));
    $customerName = trim((string)($row['customer_name'] ?? ''));
    $refType = trim((string)($row['reference_type'] ?? 'payment'));
    $refId = isset($row['reference_id']) && $row['reference_id'] !== null ? ('#' . $row['reference_id']) : '';
    $details = trim((string)($row['details'] ?? ''));
    $ip = trim((string)($row['ip_address'] ?? ''));

    $actor = $role !== '' ? "{$email} ({$role})" : $email;
    $target = $customerName !== '' ? $customerName : trim("{$refType} {$refId}");
    $msg = "{$actor} [{$status}] {$action}";
    if ($target !== '') {
        $msg .= " for {$target}";
    }
    if ($details !== '') {
        $msg .= " — {$details}";
    }
    if ($ip !== '') {
        $msg .= " (IP: {$ip})";
    }
    return $msg;
}

/**
 * Query logs, summary counts, or export rows across any supported source.
 * Preserves sp_get_log_entries for the default unfiltered Activity query.
 */
function systemLogsFetch(mysqli $conn, array $params, string $userRole): array
{
    $source = systemLogsNormalizeSource($params['source'] ?? 'activity');
    if (!systemLogsCanViewSource($source, $userRole)) {
        throw new Exception('Access denied for requested log source.');
    }

    $category = systemLogsNormalizeCategory($params['category'] ?? '');
    $search = trim((string)($params['search'] ?? ''));
    $orderDir = (strtoupper(trim((string)($params['order_dir'] ?? 'DESC'))) === 'ASC') ? 'ASC' : 'DESC';
    $start = max(0, (int)($params['start'] ?? 0));
    $length = (int)($params['length'] ?? 25);
    if ($length <= 0) {
        $length = 25;
    }
    if ($length > 200 && empty($params['is_export'])) {
        $length = 200;
    }
    if (!empty($params['is_export'])) {
        $start = 0;
        $length = 10000;
    }

    $storageTz = ($source === 'aging') ? SYSTEM_LOGS_DISPLAY_TZ : SYSTEM_LOGS_DB_TZ;
    $bounds = systemLogsEasternRangeToQueryBounds(
        $params['start_date'] ?? null,
        $params['end_date'] ?? null,
        $storageTz
    );

    $hasDateFilter = ($bounds['start_sql'] !== null || $bounds['end_sql'] !== null);

    $emptySummary = [
        'total' => 0,
        'security' => 0,
        'changes' => 0,
        'failed' => 0,
        'counts' => [
            'all' => 0,
            'security' => 0,
            'create' => 0,
            'update' => 0,
            'delete' => 0,
            'failed' => 0,
        ],
    ];

    if ($source === 'activity') {
        if (!systemLogsHasTable($conn, 'log_entries')) {
            return ['recordsTotal' => 0, 'recordsFiltered' => 0, 'rows' => [], 'summary' => $emptySummary];
        }

        // Always use direct parameterized SQL (eliminates stored-procedure DEFINER lock-in)
        $orderCol = (string)($params['order_column'] ?? 'date');
        if (!in_array($orderCol, ['log_id', 'date', 'description'], true)) {
            $orderCol = 'date';
        }

        $usedStoredProc = false;
        $rawRows = [];
        $recordsTotal = 0;
        $recordsFiltered = 0;

        // Build parameterized SQL filter for either filtered queries, exports, or SP fallback
        $baseWhere = [];
        $baseTypes = '';
        $baseParams = [];

        if ($bounds['start_sql'] !== null) {
            $baseWhere[] = 'le.date >= ?';
            $baseTypes .= 's';
            $baseParams[] = $bounds['start_sql'];
        }
        if ($bounds['end_sql'] !== null) {
            $baseWhere[] = 'le.date <= ?';
            $baseTypes .= 's';
            $baseParams[] = $bounds['end_sql'];
        }
        if ($search !== '') {
            $like = '%' . $search . '%';
            if ($usedStoredProc) {
                // Match sp_get_log_entries search columns so summary total equals recordsFiltered
                $baseWhere[] = "(le.description LIKE ? OR DATE_FORMAT(le.date, '%Y-%m-%d') LIKE ?)";
                $baseTypes .= 'ss';
                array_push($baseParams, $like, $like);
            } else {
                $baseWhere[] = "(le.description LIKE ? OR DATE_FORMAT(le.date, '%Y-%m-%d') LIKE ? OR COALESCE(le.username, '') LIKE ? OR COALESCE(le.log_type, '') LIKE ?)";
                $baseTypes .= 'ssss';
                array_push($baseParams, $like, $like, $like, $like);
            }
        }

        $baseSqlWhere = empty($baseWhere) ? '1=1' : implode(' AND ', $baseWhere);

        // Summary across date + search scope (independent of selected category chip)
        $failedPred = systemLogsBuildActivityCategoryWhere('failed', 'le');
        $deletePred = systemLogsBuildActivityCategoryWhere('delete', 'le');
        $createPred = systemLogsBuildActivityCategoryWhere('create', 'le');
        $updatePred = systemLogsBuildActivityCategoryWhere('update', 'le');
        $secPred = systemLogsBuildActivityCategoryWhere('security', 'le');

        $summarySql = "
            SELECT
                COUNT(*) AS total_cnt,
                SUM(CASE WHEN {$secPred} THEN 1 ELSE 0 END) AS security_cnt,
                SUM(CASE WHEN {$createPred} THEN 1 ELSE 0 END) AS create_cnt,
                SUM(CASE WHEN {$updatePred} THEN 1 ELSE 0 END) AS update_cnt,
                SUM(CASE WHEN {$deletePred} THEN 1 ELSE 0 END) AS delete_cnt,
                SUM(CASE WHEN {$failedPred} THEN 1 ELSE 0 END) AS failed_cnt
            FROM log_entries le
            WHERE {$baseSqlWhere}
        ";
        $sumRow = systemLogsExecPrepared($conn, $summarySql, $baseTypes, $baseParams)[0] ?? [];
        $summary = [
            'total' => (int)($sumRow['total_cnt'] ?? 0),
            'security' => (int)($sumRow['security_cnt'] ?? 0),
            'changes' => (int)($sumRow['create_cnt'] ?? 0) + (int)($sumRow['update_cnt'] ?? 0) + (int)($sumRow['delete_cnt'] ?? 0),
            'failed' => (int)($sumRow['failed_cnt'] ?? 0),
            'counts' => [
                'all' => (int)($sumRow['total_cnt'] ?? 0),
                'security' => (int)($sumRow['security_cnt'] ?? 0),
                'create' => (int)($sumRow['create_cnt'] ?? 0),
                'update' => (int)($sumRow['update_cnt'] ?? 0),
                'delete' => (int)($sumRow['delete_cnt'] ?? 0),
                'failed' => (int)($sumRow['failed_cnt'] ?? 0),
            ],
        ];

        if ($usedStoredProc && $recordsTotal === 0) {
            $totRow = systemLogsExecPrepared($conn, "SELECT COUNT(log_id) AS cnt FROM log_entries")[0] ?? [];
            $recordsTotal = (int)($totRow['cnt'] ?? 0);
        }

        if (!$usedStoredProc) {
            $totRow = systemLogsExecPrepared($conn, "SELECT COUNT(log_id) AS cnt FROM log_entries")[0] ?? [];
            $recordsTotal = (int)($totRow['cnt'] ?? 0);

            $filteredWhere = $baseSqlWhere;
            if ($category !== '') {
                $filteredWhere .= ' AND (' . systemLogsBuildActivityCategoryWhere($category, 'le') . ')';
            }

            $cntRow = systemLogsExecPrepared(
                $conn,
                "SELECT COUNT(le.log_id) AS cnt FROM log_entries le WHERE {$filteredWhere}",
                $baseTypes,
                $baseParams
            )[0] ?? [];
            $recordsFiltered = (int)($cntRow['cnt'] ?? 0);

            $dataTypes = $baseTypes . 'ii';
            $dataParams = array_merge($baseParams, [$start, $length]);
            $rawRows = systemLogsExecPrepared(
                $conn,
                "SELECT le.log_id, le.date, le.description, le.log_type, le.username
                 FROM log_entries le
                 WHERE {$filteredWhere}
                 ORDER BY le.{$orderCol} {$orderDir}, le.log_id {$orderDir}
                 LIMIT ?, ?",
                $dataTypes,
                $dataParams
            );
        }

        $rows = [];
        foreach ($rawRows as $r) {
            $ts = systemLogsFormatDisplayTimestamp($r['date'] ?? '', SYSTEM_LOGS_DB_TZ);
            $cls = systemLogsClassifyEntry('activity', $r);
            $rawDesc = (string)($r['description'] ?? '');
            $rows[] = [
                'id' => (int)($r['log_id'] ?? 0),
                'source' => 'activity',
                'date' => $ts['display'],
                'date_day' => $ts['day'],
                'date_time' => $ts['time'],
                'date_iso' => $ts['iso'],
                'category' => $cls['key'],
                'category_label' => $cls['label'],
                'description' => htmlspecialchars($rawDesc, ENT_QUOTES, 'UTF-8'),
                'raw_description' => $rawDesc,
                'actor' => (string)($r['username'] ?? ''),
                'log_type' => (string)($r['log_type'] ?? ''),
                'meta' => [],
            ];
        }

        return [
            'recordsTotal' => $recordsTotal,
            'recordsFiltered' => $recordsFiltered,
            'rows' => $rows,
            'summary' => $summary,
        ];
    }

    if ($source === 'sensitive') {
        if (!systemLogsHasTable($conn, 'sensitive_access_logs')) {
            return ['recordsTotal' => 0, 'recordsFiltered' => 0, 'rows' => [], 'summary' => $emptySummary];
        }

        $baseWhere = [];
        $baseTypes = '';
        $baseParams = [];

        if ($bounds['start_sql'] !== null) {
            $baseWhere[] = 's.created_at >= ?';
            $baseTypes .= 's';
            $baseParams[] = $bounds['start_sql'];
        }
        if ($bounds['end_sql'] !== null) {
            $baseWhere[] = 's.created_at <= ?';
            $baseTypes .= 's';
            $baseParams[] = $bounds['end_sql'];
        }
        if ($search !== '') {
            $like = '%' . $search . '%';
            $baseWhere[] = "(
                COALESCE(s.user_email, '') LIKE ?
                OR COALESCE(s.user_role, '') LIKE ?
                OR COALESCE(s.action, '') LIKE ?
                OR COALESCE(s.status, '') LIKE ?
                OR COALESCE(s.ip_address, '') LIKE ?
                OR COALESCE(s.details, '') LIKE ?
                OR COALESCE(c.customer_name, '') LIKE ?
            )";
            $baseTypes .= 'sssssss';
            array_push($baseParams, $like, $like, $like, $like, $like, $like, $like);
        }

        $baseSqlWhere = empty($baseWhere) ? '1=1' : implode(' AND ', $baseWhere);
        $sumSql = "
            SELECT
                COUNT(*) AS total_cnt,
                SUM(CASE WHEN UPPER(COALESCE(s.status, '')) = 'SUCCESS' THEN 1 ELSE 0 END) AS auth_cnt,
                SUM(CASE WHEN UPPER(COALESCE(s.status, '')) != 'SUCCESS' THEN 1 ELSE 0 END) AS fail_cnt
            FROM sensitive_access_logs s
            LEFT JOIN customer c ON c.customer_id = s.customer_id
            WHERE {$baseSqlWhere}
        ";
        $sumRow = systemLogsExecPrepared($conn, $sumSql, $baseTypes, $baseParams)[0] ?? [];
        $summary = [
            'total' => (int)($sumRow['total_cnt'] ?? 0),
            'security' => (int)($sumRow['auth_cnt'] ?? 0),
            'changes' => 0,
            'failed' => (int)($sumRow['fail_cnt'] ?? 0),
            'counts' => [
                'all' => (int)($sumRow['total_cnt'] ?? 0),
                'security' => (int)($sumRow['auth_cnt'] ?? 0),
                'create' => 0,
                'update' => 0,
                'delete' => 0,
                'failed' => (int)($sumRow['fail_cnt'] ?? 0),
            ],
        ];

        $totRow = systemLogsExecPrepared($conn, "SELECT COUNT(log_id) AS cnt FROM sensitive_access_logs")[0] ?? [];
        $recordsTotal = (int)($totRow['cnt'] ?? 0);

        $filteredWhere = $baseSqlWhere;
        if ($category === 'security') {
            $filteredWhere .= " AND UPPER(COALESCE(s.status, '')) = 'SUCCESS'";
        } elseif ($category === 'failed') {
            $filteredWhere .= " AND UPPER(COALESCE(s.status, '')) != 'SUCCESS'";
        }

        $cntRow = systemLogsExecPrepared(
            $conn,
            "SELECT COUNT(s.log_id) AS cnt
             FROM sensitive_access_logs s
             LEFT JOIN customer c ON c.customer_id = s.customer_id
             WHERE {$filteredWhere}",
            $baseTypes,
            $baseParams
        )[0] ?? [];
        $recordsFiltered = (int)($cntRow['cnt'] ?? 0);

        $dataTypes = $baseTypes . 'ii';
        $dataParams = array_merge($baseParams, [$start, $length]);
        $rawRows = systemLogsExecPrepared(
            $conn,
            "SELECT s.*, c.customer_name
             FROM sensitive_access_logs s
             LEFT JOIN customer c ON c.customer_id = s.customer_id
             WHERE {$filteredWhere}
             ORDER BY s.created_at {$orderDir}, s.log_id {$orderDir}
             LIMIT ?, ?",
            $dataTypes,
            $dataParams
        );

        $rows = [];
        foreach ($rawRows as $r) {
            $ts = systemLogsFormatDisplayTimestamp($r['created_at'] ?? '', SYSTEM_LOGS_DB_TZ);
            $cls = systemLogsClassifyEntry('sensitive', $r);
            $formatted = systemLogsFormatSensitiveDescription($r);
            $device = systemLogsDescribeUserAgent($r['user_agent'] ?? '');
            $rows[] = [
                'id' => (int)($r['log_id'] ?? 0),
                'source' => 'sensitive',
                'date' => $ts['display'],
                'date_day' => $ts['day'],
                'date_time' => $ts['time'],
                'date_iso' => $ts['iso'],
                'category' => $cls['key'],
                'category_label' => $cls['label'],
                'description' => htmlspecialchars($formatted, ENT_QUOTES, 'UTF-8'),
                'raw_description' => $formatted,
                'actor' => (string)($r['user_email'] ?? ''),
                'log_type' => (string)($r['action'] ?? ''),
                'meta' => [
                    'user_email' => (string)($r['user_email'] ?? ''),
                    'user_role' => (string)($r['user_role'] ?? ''),
                    'action' => (string)($r['action'] ?? ''),
                    'status' => (string)($r['status'] ?? ''),
                    'customer' => (string)($r['customer_name'] ?? ''),
                    'reference' => trim((string)($r['reference_type'] ?? '') . (isset($r['reference_id']) && $r['reference_id'] !== null ? ' #' . $r['reference_id'] : '')),
                    'ip_address' => (string)($r['ip_address'] ?? ''),
                    'device' => $device,
                    'details' => (string)($r['details'] ?? ''),
                ],
            ];
        }

        return [
            'recordsTotal' => $recordsTotal,
            'recordsFiltered' => $recordsFiltered,
            'rows' => $rows,
            'summary' => $summary,
        ];
    }

    if ($source === 'payment_charges') {
        $status = strtoupper(trim((string)($row['status'] ?? '')));
        $act = strtoupper(trim((string)($row['action_type'] ?? '')));
        if (in_array($status, ['DECLINED', 'FAILED', 'ERROR'], true) || $act === 'REVEAL_FAILED') {
            return ['key' => 'failed', 'label' => $status !== '' ? ucwords(strtolower($status)) : 'Failed'];
        }
        if ($act === 'METHOD_DELETED' || in_array($status, ['DELETED', 'VOID'], true)) {
            return ['key' => 'delete', 'label' => $status === 'VOID' ? 'Voided' : 'Deleted'];
        }
        if ($act === 'METHOD_ADDED') {
            return ['key' => 'create', 'label' => 'Method Added'];
        }
        if ($act === 'METHOD_UPDATED') {
            return ['key' => 'update', 'label' => 'Method Updated'];
        }
        return ['key' => 'security', 'label' => $act !== '' ? ucwords(strtolower(str_replace('_', ' ', $act))) : 'Charge Event'];
    }

    if ($source === 'aging') {
        if (!systemLogsHasTable($conn, 'aging_report_audit_log')) {
            return ['recordsTotal' => 0, 'recordsFiltered' => 0, 'rows' => [], 'summary' => $emptySummary];
        }

        $baseWhere = [];
        $baseTypes = '';
        $baseParams = [];

        if ($bounds['start_sql'] !== null) {
            $baseWhere[] = 'a.created_at >= ?';
            $baseTypes .= 's';
            $baseParams[] = $bounds['start_sql'];
        }
        if ($bounds['end_sql'] !== null) {
            $baseWhere[] = 'a.created_at <= ?';
            $baseTypes .= 's';
            $baseParams[] = $bounds['end_sql'];
        }
        if ($search !== '') {
            $like = '%' . $search . '%';
            $baseWhere[] = "(
                COALESCE(a.action_type, '') LIKE ?
                OR COALESCE(a.target_type, '') LIKE ?
                OR COALESCE(a.period_month, '') LIKE ?
                OR COALESCE(a.actor_name, '') LIKE ?
                OR COALESCE(a.actor_role, '') LIKE ?
                OR COALESCE(a.reason, '') LIKE ?
                OR COALESCE(a.old_value, '') LIKE ?
                OR COALESCE(a.new_value, '') LIKE ?
            )";
            $baseTypes .= 'ssssssss';
            array_push($baseParams, $like, $like, $like, $like, $like, $like, $like, $like);
        }

        $baseSqlWhere = empty($baseWhere) ? '1=1' : implode(' AND ', $baseWhere);
        $sumSql = "
            SELECT
                COUNT(*) AS total_cnt,
                SUM(CASE WHEN UPPER(a.action_type) IN ('CLOSE_MONTH') THEN 1 ELSE 0 END) AS sec_cnt,
                SUM(CASE WHEN UPPER(a.action_type) IN ('RESOLVE_REVIEW') THEN 1 ELSE 0 END) AS create_cnt,
                SUM(CASE WHEN UPPER(a.action_type) IN ('REOPEN_MONTH') THEN 1 ELSE 0 END) AS del_cnt,
                SUM(CASE WHEN UPPER(a.action_type) IN ('REOPEN_MONTH_FAILED') OR UPPER(a.action_type) LIKE '%_FAILED' THEN 1 ELSE 0 END) AS fail_cnt,
                SUM(CASE WHEN UPPER(a.action_type) NOT IN ('CLOSE_MONTH', 'RESOLVE_REVIEW', 'REOPEN_MONTH', 'REOPEN_MONTH_FAILED') AND UPPER(a.action_type) NOT LIKE '%_FAILED' THEN 1 ELSE 0 END) AS upd_cnt
            FROM aging_report_audit_log a
            WHERE {$baseSqlWhere}
        ";
        $sumRow = systemLogsExecPrepared($conn, $sumSql, $baseTypes, $baseParams)[0] ?? [];
        $failCnt = (int)($sumRow['fail_cnt'] ?? 0);
        $summary = [
            'total' => (int)($sumRow['total_cnt'] ?? 0),
            'security' => (int)($sumRow['sec_cnt'] ?? 0),
            'changes' => (int)($sumRow['create_cnt'] ?? 0) + (int)($sumRow['upd_cnt'] ?? 0) + (int)($sumRow['del_cnt'] ?? 0),
            'failed' => $failCnt,
            'counts' => [
                'all' => (int)($sumRow['total_cnt'] ?? 0),
                'security' => (int)($sumRow['sec_cnt'] ?? 0),
                'create' => (int)($sumRow['create_cnt'] ?? 0),
                'update' => (int)($sumRow['upd_cnt'] ?? 0),
                'delete' => (int)($sumRow['del_cnt'] ?? 0),
                'failed' => $failCnt,
            ],
        ];

        $totRow = systemLogsExecPrepared($conn, "SELECT COUNT(id) AS cnt FROM aging_report_audit_log")[0] ?? [];
        $recordsTotal = (int)($totRow['cnt'] ?? 0);

        $filteredWhere = $baseSqlWhere;
        if ($category === 'security') {
            $filteredWhere .= " AND UPPER(a.action_type) IN ('CLOSE_MONTH')";
        } elseif ($category === 'create') {
            $filteredWhere .= " AND UPPER(a.action_type) IN ('RESOLVE_REVIEW')";
        } elseif ($category === 'delete') {
            $filteredWhere .= " AND UPPER(a.action_type) IN ('REOPEN_MONTH')";
        } elseif ($category === 'failed') {
            $filteredWhere .= " AND (UPPER(a.action_type) IN ('REOPEN_MONTH_FAILED') OR UPPER(a.action_type) LIKE '%_FAILED')";
        } elseif ($category === 'update') {
            $filteredWhere .= " AND UPPER(a.action_type) NOT IN ('CLOSE_MONTH', 'RESOLVE_REVIEW', 'REOPEN_MONTH', 'REOPEN_MONTH_FAILED') AND UPPER(a.action_type) NOT LIKE '%_FAILED'";
        }

        $cntRow = systemLogsExecPrepared(
            $conn,
            "SELECT COUNT(a.id) AS cnt FROM aging_report_audit_log a WHERE {$filteredWhere}",
            $baseTypes,
            $baseParams
        )[0] ?? [];
        $recordsFiltered = (int)($cntRow['cnt'] ?? 0);

        $dataTypes = $baseTypes . 'ii';
        $dataParams = array_merge($baseParams, [$start, $length]);
        $rawRows = systemLogsExecPrepared(
            $conn,
            "SELECT a.*
             FROM aging_report_audit_log a
             WHERE {$filteredWhere}
             ORDER BY a.created_at {$orderDir}, a.id {$orderDir}
             LIMIT ?, ?",
            $dataTypes,
            $dataParams
        );

        $rows = [];
        foreach ($rawRows as $r) {
            // aging_report_audit_log timestamps are written while MySQL time_zone is set to America/New_York
            $ts = systemLogsFormatDisplayTimestamp($r['created_at'] ?? '', SYSTEM_LOGS_DISPLAY_TZ);
            $cls = systemLogsClassifyEntry('aging', $r);
            $formatted = systemLogsFormatAgingDescription($r);
            $rows[] = [
                'id' => (int)($r['id'] ?? 0),
                'source' => 'aging',
                'date' => $ts['display'],
                'date_day' => $ts['day'],
                'date_time' => $ts['time'],
                'date_iso' => $ts['iso'],
                'category' => $cls['key'],
                'category_label' => $cls['label'],
                'description' => htmlspecialchars($formatted, ENT_QUOTES, 'UTF-8'),
                'raw_description' => $formatted,
                'actor' => (string)($r['actor_name'] ?? ''),
                'log_type' => (string)($r['action_type'] ?? ''),
                'meta' => [
                    'actor' => (string)($r['actor_name'] ?? ''),
                    'actor_role' => (string)($r['actor_role'] ?? ''),
                    'action' => (string)($r['action_type'] ?? ''),
                    'period' => (string)($r['period_month'] ?? ''),
                    'target' => trim((string)($r['target_type'] ?? '') . (isset($r['target_id']) && $r['target_id'] !== null ? ' #' . $r['target_id'] : '')),
                    'reason' => (string)($r['reason'] ?? ''),
                    'old_value' => (string)($r['old_value'] ?? ''),
                    'new_value' => (string)($r['new_value'] ?? ''),
                ],
            ];
        }

        return [
            'recordsTotal' => $recordsTotal,
            'recordsFiltered' => $recordsFiltered,
            'rows' => $rows,
            'summary' => $summary,
        ];
    }

    if ($source === 'payment_charges') {
        if (!systemLogsHasTable($conn, 'payment_charge_logs')) {
            return ['recordsTotal' => 0, 'recordsFiltered' => 0, 'rows' => [], 'summary' => $emptySummary];
        }

        $baseWhere = [];
        $baseTypes = '';
        $baseParams = [];

        if ($bounds['start_sql'] !== null) {
            $baseWhere[] = 'pcl.created_at >= ?';
            $baseTypes .= 's';
            $baseParams[] = $bounds['start_sql'];
        }
        if ($bounds['end_sql'] !== null) {
            $baseWhere[] = 'pcl.created_at <= ?';
            $baseTypes .= 's';
            $baseParams[] = $bounds['end_sql'];
        }
        if ($search !== '') {
            $like = '%' . $search . '%';
            $baseWhere[] = "(
                COALESCE(pcl.actor_name, '') LIKE ?
                OR COALESCE(pcl.actor_role, '') LIKE ?
                OR COALESCE(pcl.action_type, '') LIKE ?
                OR COALESCE(pcl.invoice_no, '') LIKE ?
                OR COALESCE(pcl.card_last4, '') LIKE ?
                OR COALESCE(pcl.trans_number, '') LIKE ?
                OR COALESCE(pcl.auth_code, '') LIKE ?
                OR COALESCE(pcl.status, '') LIKE ?
                OR COALESCE(pcl.details, '') LIKE ?
                OR COALESCE(pcl.recipient_email, '') LIKE ?
                OR COALESCE(pcl.ip_address, '') LIKE ?
                OR COALESCE(c.customer_name, '') LIKE ?
            )";
            $baseTypes .= 'ssssssssssss';
            array_push($baseParams, $like, $like, $like, $like, $like, $like, $like, $like, $like, $like, $like, $like);
        }

        $baseSqlWhere = empty($baseWhere) ? '1=1' : implode(' AND ', $baseWhere);
        $failCond = "(UPPER(COALESCE(pcl.status, '')) IN ('DECLINED', 'FAILED', 'ERROR') OR UPPER(COALESCE(pcl.action_type, '')) = 'REVEAL_FAILED')";
        $delCond = "(UPPER(COALESCE(pcl.action_type, '')) = 'METHOD_DELETED' OR UPPER(COALESCE(pcl.status, '')) IN ('DELETED', 'VOID'))";
        $addCond = "(UPPER(COALESCE(pcl.action_type, '')) = 'METHOD_ADDED')";
        $updCond = "(UPPER(COALESCE(pcl.action_type, '')) = 'METHOD_UPDATED')";
        $secCond = "(NOT {$failCond} AND NOT {$delCond} AND NOT {$addCond} AND NOT {$updCond})";

        $sumSql = "
            SELECT
                COUNT(*) AS total_cnt,
                SUM(CASE WHEN {$secCond} THEN 1 ELSE 0 END) AS sec_cnt,
                SUM(CASE WHEN {$addCond} THEN 1 ELSE 0 END) AS add_cnt,
                SUM(CASE WHEN {$updCond} THEN 1 ELSE 0 END) AS upd_cnt,
                SUM(CASE WHEN {$delCond} THEN 1 ELSE 0 END) AS del_cnt,
                SUM(CASE WHEN {$failCond} THEN 1 ELSE 0 END) AS fail_cnt
            FROM payment_charge_logs pcl
            LEFT JOIN customer c ON c.customer_id = pcl.customer_id
            WHERE {$baseSqlWhere}
        ";
        $sumRow = systemLogsExecPrepared($conn, $sumSql, $baseTypes, $baseParams)[0] ?? [];
        $addCnt = (int)($sumRow['add_cnt'] ?? 0);
        $updCnt = (int)($sumRow['upd_cnt'] ?? 0);
        $delCnt = (int)($sumRow['del_cnt'] ?? 0);
        $summary = [
            'total'    => (int)($sumRow['total_cnt'] ?? 0),
            'security' => (int)($sumRow['sec_cnt'] ?? 0),
            'changes'  => $addCnt + $updCnt + $delCnt,
            'failed'   => (int)($sumRow['fail_cnt'] ?? 0),
            'counts'   => [
                'all'      => (int)($sumRow['total_cnt'] ?? 0),
                'security' => (int)($sumRow['sec_cnt'] ?? 0),
                'create'   => $addCnt,
                'update'   => $updCnt,
                'delete'   => $delCnt,
                'failed'   => (int)($sumRow['fail_cnt'] ?? 0),
            ],
        ];

        $totRow = systemLogsExecPrepared($conn, 'SELECT COUNT(charge_log_id) AS cnt FROM payment_charge_logs')[0] ?? [];
        $recordsTotal = (int)($totRow['cnt'] ?? 0);

        $filteredWhere = $baseSqlWhere;
        if ($category === 'security') {
            $filteredWhere .= " AND {$secCond}";
        } elseif ($category === 'create') {
            $filteredWhere .= " AND {$addCond}";
        } elseif ($category === 'update') {
            $filteredWhere .= " AND {$updCond}";
        } elseif ($category === 'delete') {
            $filteredWhere .= " AND {$delCond}";
        } elseif ($category === 'failed') {
            $filteredWhere .= " AND {$failCond}";
        }

        $cntRow = systemLogsExecPrepared(
            $conn,
            "SELECT COUNT(pcl.charge_log_id) AS cnt
             FROM payment_charge_logs pcl
             LEFT JOIN customer c ON c.customer_id = pcl.customer_id
             WHERE {$filteredWhere}",
            $baseTypes,
            $baseParams
        )[0] ?? [];
        $recordsFiltered = (int)($cntRow['cnt'] ?? 0);

        $dataTypes = $baseTypes . 'ii';
        $dataParams = array_merge($baseParams, [$start, $length]);
        $rawRows = systemLogsExecPrepared(
            $conn,
            "SELECT pcl.*, c.customer_name
             FROM payment_charge_logs pcl
             LEFT JOIN customer c ON c.customer_id = pcl.customer_id
             WHERE {$filteredWhere}
             ORDER BY pcl.created_at {$orderDir}, pcl.charge_log_id {$orderDir}
             LIMIT ?, ?",
            $dataTypes,
            $dataParams
        );

        $rows = [];
        foreach ($rawRows as $r) {
            $ts = systemLogsFormatDisplayTimestamp($r['created_at'] ?? '', SYSTEM_LOGS_DB_TZ);
            $cls = systemLogsClassifyEntry('payment_charges', $r);
            $actor = trim((string)($r['actor_name'] ?? '')) ?: 'System';
            $pharm = trim((string)($r['customer_name'] ?? ''));
            $invNo = trim((string)($r['invoice_no'] ?? ''));
            $last4 = trim((string)($r['card_last4'] ?? ''));
            $amt = (float)($r['amount'] ?? 0);
            $descText = trim((string)($r['details'] ?? ''));
            if ($descText === '') {
                $parts = [$actor, (string)($r['action_type'] ?? 'Charge Event')];
                if ($pharm !== '') {
                    $parts[] = "for {$pharm}";
                }
                if ($invNo !== '') {
                    $parts[] = "(Inv: {$invNo})";
                }
                if ($amt > 0) {
                    $parts[] = '$' . number_format($amt, 2);
                }
                if ($last4 !== '') {
                    $parts[] = "•••• {$last4}";
                }
                $descText = implode(' ', $parts);
            }

            $rows[] = [
                'id'              => (int)($r['charge_log_id'] ?? 0),
                'source'          => 'payment_charges',
                'date'            => $ts['display'],
                'date_day'        => $ts['day'],
                'date_time'       => $ts['time'],
                'date_iso'        => $ts['iso'],
                'category'        => $cls['key'],
                'category_label'  => $cls['label'],
                'description'     => htmlspecialchars($descText, ENT_QUOTES, 'UTF-8'),
                'raw_description' => $descText,
                'actor'           => $actor,
                'log_type'        => (string)($r['action_type'] ?? ''),
                'meta'            => [
                    'actor'      => $actor,
                    'actor_role' => (string)($r['actor_role'] ?? ''),
                    'action'     => (string)($r['action_type'] ?? ''),
                    'pharmacy'   => $pharm,
                    'invoice'    => $invNo,
                    'record_id'  => !empty($r['pay_id']) ? ('Pay #' . $r['pay_id']) : '',
                    'ip_address' => (string)($r['ip_address'] ?? ''),
                    'status'     => (string)($r['status'] ?? ''),
                    'card_last4' => $last4,
                    'amount'     => $amt > 0 ? ('$' . number_format($amt, 2)) : '',
                    'auth_code'  => (string)($r['auth_code'] ?? ''),
                    'trans_number' => (string)($r['trans_number'] ?? ''),
                    'details'    => $descText,
                ],
            ];
        }

        return [
            'recordsTotal'    => $recordsTotal,
            'recordsFiltered' => $recordsFiltered,
            'rows'            => $rows,
            'summary'         => $summary,
        ];
    }

    if ($source === 'main_tracker' || $source === 'process_tracker') {
        return systemLogsFetchTrackerLogs(
            $conn,
            $source,
            $bounds,
            $search,
            $category,
            $orderDir,
            $start,
            $length,
            $emptySummary
        );
    }

    return ['recordsTotal' => 0, 'recordsFiltered' => 0, 'rows' => [], 'summary' => $emptySummary];
}

/**
 * Shared fetcher for tracker audit log tables (mgptracker_logs & process_tracker_logs).
 */
function systemLogsFetchTrackerLogs(
    mysqli $conn,
    string $source,
    array $bounds,
    string $search,
    string $category,
    string $orderDir,
    int $start,
    int $length,
    array $emptySummary
): array {
    $cfg = ($source === 'main_tracker')
        ? [
            'table' => 'mgptracker_logs',
            'join_table' => 'mgp_maintracker',
            'pk' => 'mgptracker_id',
            'date_col' => 'date',
            'pharm_col' => 'account_name',
            'inv_col' => 'inv_no',
            'log_type' => 'Main_tracker',
        ]
        : [
            'table' => 'process_tracker_logs',
            'join_table' => 'process_tracker',
            'pk' => 'proc_trackerid',
            'date_col' => 'log_date',
            'pharm_col' => 'pharmacy_name',
            'inv_col' => 'inv_number',
            'log_type' => 'Process_tracker',
        ];

    if (!systemLogsHasTable($conn, $cfg['table'])) {
        return ['recordsTotal' => 0, 'recordsFiltered' => 0, 'rows' => [], 'summary' => $emptySummary];
    }

    $tbl = $cfg['table'];
    $jTbl = $cfg['join_table'];
    $pk = $cfg['pk'];
    $dCol = $cfg['date_col'];
    $pCol = $cfg['pharm_col'];
    $iCol = $cfg['inv_col'];

    $baseWhere = [];
    $baseTypes = '';
    $baseParams = [];

    if ($bounds['start_sql'] !== null) {
        $baseWhere[] = "l.{$dCol} >= ?";
        $baseTypes .= 's';
        $baseParams[] = $bounds['start_sql'];
    }
    if ($bounds['end_sql'] !== null) {
        $baseWhere[] = "l.{$dCol} <= ?";
        $baseTypes .= 's';
        $baseParams[] = $bounds['end_sql'];
    }
    if ($search !== '') {
        $like = '%' . $search . '%';
        $baseWhere[] = "(
            l.description LIKE ?
            OR COALESCE(j.{$iCol}, '') LIKE ?
            OR COALESCE(j.{$pCol}, '') LIKE ?
            OR DATE_FORMAT(l.{$dCol}, '%Y-%m-%d') LIKE ?
        )";
        $baseTypes .= 'ssss';
        array_push($baseParams, $like, $like, $like, $like);
    }

    $baseSqlWhere = empty($baseWhere) ? '1=1' : implode(' AND ', $baseWhere);
    $delPred = "(LOWER(l.description) LIKE '%delete%' OR LOWER(l.description) LIKE '%removed%')";
    $crePred = "(LOWER(l.description) LIKE '%created%' OR LOWER(l.description) LIKE '%added%' OR LOWER(l.description) LIKE '%uploaded%')";
    $updPred = "(LOWER(l.description) LIKE '%updated%' OR LOWER(l.description) LIKE '%changed%' OR LOWER(l.description) LIKE '%edited%')";

    $sumSql = "
        SELECT
            COUNT(*) AS total_cnt,
            SUM(CASE WHEN {$crePred} AND NOT {$delPred} THEN 1 ELSE 0 END) AS cre_cnt,
            SUM(CASE WHEN {$updPred} AND NOT {$delPred} AND NOT {$crePred} THEN 1 ELSE 0 END) AS upd_cnt,
            SUM(CASE WHEN {$delPred} THEN 1 ELSE 0 END) AS del_cnt
        FROM {$tbl} l
        LEFT JOIN {$jTbl} j ON j.{$pk} = l.{$pk}
        WHERE {$baseSqlWhere}
    ";
    $sumRow = systemLogsExecPrepared($conn, $sumSql, $baseTypes, $baseParams)[0] ?? [];
    $cre = (int)($sumRow['cre_cnt'] ?? 0);
    $upd = (int)($sumRow['upd_cnt'] ?? 0);
    $del = (int)($sumRow['del_cnt'] ?? 0);
    $summary = [
        'total' => (int)($sumRow['total_cnt'] ?? 0),
        'security' => 0,
        'changes' => $cre + $upd + $del,
        'failed' => 0,
        'counts' => [
            'all' => (int)($sumRow['total_cnt'] ?? 0),
            'security' => 0,
            'create' => $cre,
            'update' => $upd,
            'delete' => $del,
            'failed' => 0,
        ],
    ];

    $totRow = systemLogsExecPrepared($conn, "SELECT COUNT(log_id) AS cnt FROM {$tbl}")[0] ?? [];
    $recordsTotal = (int)($totRow['cnt'] ?? 0);

    $filteredWhere = $baseSqlWhere;
    if ($category === 'delete') {
        $filteredWhere .= " AND {$delPred}";
    } elseif ($category === 'create') {
        $filteredWhere .= " AND NOT {$delPred} AND {$crePred}";
    } elseif ($category === 'update') {
        $filteredWhere .= " AND NOT {$delPred} AND NOT {$crePred} AND {$updPred}";
    }

    $cntRow = systemLogsExecPrepared(
        $conn,
        "SELECT COUNT(l.log_id) AS cnt
         FROM {$tbl} l
         LEFT JOIN {$jTbl} j ON j.{$pk} = l.{$pk}
         WHERE {$filteredWhere}",
        $baseTypes,
        $baseParams
    )[0] ?? [];
    $recordsFiltered = (int)($cntRow['cnt'] ?? 0);

    $dataTypes = $baseTypes . 'ii';
    $dataParams = array_merge($baseParams, [$start, $length]);
    $rawRows = systemLogsExecPrepared(
        $conn,
        "SELECT l.log_id, l.{$pk} AS record_ref_id, l.description, l.{$dCol} AS row_date,
                j.{$pCol} AS pharmacy_name, j.{$iCol} AS inv_no
         FROM {$tbl} l
         LEFT JOIN {$jTbl} j ON j.{$pk} = l.{$pk}
         WHERE {$filteredWhere}
         ORDER BY l.{$dCol} {$orderDir}, l.log_id {$orderDir}
         LIMIT ?, ?",
        $dataTypes,
        $dataParams
    );

    $rows = [];
    foreach ($rawRows as $r) {
        $ts = systemLogsFormatDisplayTimestamp($r['row_date'] ?? '', SYSTEM_LOGS_DB_TZ);
        $cls = systemLogsClassifyEntry($source, $r);
        $rawDesc = (string)($r['description'] ?? '');
        $rows[] = [
            'id' => (int)($r['log_id'] ?? 0),
            'source' => $source,
            'date' => $ts['display'],
            'date_day' => $ts['day'],
            'date_time' => $ts['time'],
            'date_iso' => $ts['iso'],
            'category' => $cls['key'],
            'category_label' => $cls['label'],
            'description' => htmlspecialchars($rawDesc, ENT_QUOTES, 'UTF-8'),
            'raw_description' => $rawDesc,
            'actor' => '',
            'log_type' => $cfg['log_type'],
            'meta' => [
                'record_id' => '#' . (int)($r['record_ref_id'] ?? 0),
                'pharmacy' => (string)($r['pharmacy_name'] ?? ''),
                'invoice' => (string)($r['inv_no'] ?? ''),
            ],
        ];
    }

    return [
        'recordsTotal' => $recordsTotal,
        'recordsFiltered' => $recordsFiltered,
        'rows' => $rows,
        'summary' => $summary,
    ];
}

/**
 * Format fetched log rows into CSV headers + sanitized rows for export.
 */
function systemLogsBuildCsvExport(string $source, array $rows): array
{
    $sourceNames = [
        'activity' => 'Activity Trail',
        'sensitive' => 'Card Access Audit',
        'payment_charges' => 'Payment Charge Logs',
        'aging' => 'Aging Report Audit',
        'main_tracker' => 'Main Tracker History',
        'process_tracker' => 'Process Tracker History',
    ];
    $sourceLabel = $sourceNames[$source] ?? ucfirst($source);

    if ($source === 'payment_charges') {
        $headers = ['Timestamp (ET)', 'Source', 'Category', 'Actor', 'Role', 'Action', 'Customer', 'Invoice #', 'Card Last 4', 'Amount', 'Status', 'Auth Code', 'Trans #', 'IP Address', 'Details'];
        $csvRows = [];
        foreach ($rows as $row) {
            $meta = is_array($row['meta'] ?? null) ? $row['meta'] : [];
            $csvRows[] = array_map('systemLogsSanitizeCsvCell', [
                $row['date'] ?? '',
                $sourceLabel,
                $row['category_label'] ?? '',
                $meta['actor'] ?? ($row['actor'] ?? ''),
                $meta['actor_role'] ?? '',
                $meta['action'] ?? '',
                $meta['pharmacy'] ?? '',
                $meta['invoice'] ?? '',
                $meta['card_last4'] ?? '',
                $meta['amount'] ?? '',
                $meta['status'] ?? '',
                $meta['auth_code'] ?? '',
                $meta['trans_number'] ?? '',
                $meta['ip_address'] ?? '',
                $meta['details'] ?? ($row['raw_description'] ?? ''),
            ]);
        }
        return ['headers' => $headers, 'rows' => $csvRows];
    }

    if ($source === 'sensitive') {
        $headers = ['Timestamp (ET)', 'Source', 'Status', 'User Email', 'Role', 'Action', 'Customer', 'Reference', 'IP Address', 'Device', 'Details'];
        $csvRows = [];
        foreach ($rows as $row) {
            $meta = is_array($row['meta'] ?? null) ? $row['meta'] : [];
            $csvRows[] = array_map('systemLogsSanitizeCsvCell', [
                $row['date'] ?? '',
                $sourceLabel,
                $meta['status'] ?? ($row['category_label'] ?? ''),
                $meta['user_email'] ?? ($row['actor'] ?? ''),
                $meta['user_role'] ?? '',
                $meta['action'] ?? '',
                $meta['customer'] ?? '',
                $meta['reference'] ?? '',
                $meta['ip_address'] ?? '',
                $meta['device'] ?? '',
                $meta['details'] ?? ($row['raw_description'] ?? ''),
            ]);
        }
        return ['headers' => $headers, 'rows' => $csvRows];
    }

    if ($source === 'payment_charges') {
        $status = strtoupper(trim((string)($row['status'] ?? '')));
        $act = strtoupper(trim((string)($row['action_type'] ?? '')));
        if (in_array($status, ['DECLINED', 'FAILED', 'ERROR'], true) || $act === 'REVEAL_FAILED') {
            return ['key' => 'failed', 'label' => $status !== '' ? ucwords(strtolower($status)) : 'Failed'];
        }
        if ($act === 'METHOD_DELETED' || in_array($status, ['DELETED', 'VOID'], true)) {
            return ['key' => 'delete', 'label' => $status === 'VOID' ? 'Voided' : 'Deleted'];
        }
        if ($act === 'METHOD_ADDED') {
            return ['key' => 'create', 'label' => 'Method Added'];
        }
        if ($act === 'METHOD_UPDATED') {
            return ['key' => 'update', 'label' => 'Method Updated'];
        }
        return ['key' => 'security', 'label' => $act !== '' ? ucwords(strtolower(str_replace('_', ' ', $act))) : 'Charge Event'];
    }

    if ($source === 'aging') {
        $headers = ['Timestamp (ET)', 'Source', 'Action', 'Actor', 'Role', 'Period', 'Target', 'Old Value', 'New Value', 'Reason'];
        $csvRows = [];
        foreach ($rows as $row) {
            $meta = is_array($row['meta'] ?? null) ? $row['meta'] : [];
            $csvRows[] = array_map('systemLogsSanitizeCsvCell', [
                $row['date'] ?? '',
                $sourceLabel,
                $row['category_label'] ?? ($meta['action'] ?? ''),
                $meta['actor'] ?? ($row['actor'] ?? ''),
                $meta['actor_role'] ?? '',
                $meta['period'] ?? '',
                $meta['target'] ?? '',
                $meta['old_value'] ?? '',
                $meta['new_value'] ?? '',
                $meta['reason'] ?? '',
            ]);
        }
        return ['headers' => $headers, 'rows' => $csvRows];
    }

    if ($source === 'payment_charges') {
        if (!systemLogsHasTable($conn, 'payment_charge_logs')) {
            return ['recordsTotal' => 0, 'recordsFiltered' => 0, 'rows' => [], 'summary' => $emptySummary];
        }

        $baseWhere = [];
        $baseTypes = '';
        $baseParams = [];

        if ($bounds['start_sql'] !== null) {
            $baseWhere[] = 'pcl.created_at >= ?';
            $baseTypes .= 's';
            $baseParams[] = $bounds['start_sql'];
        }
        if ($bounds['end_sql'] !== null) {
            $baseWhere[] = 'pcl.created_at <= ?';
            $baseTypes .= 's';
            $baseParams[] = $bounds['end_sql'];
        }
        if ($search !== '') {
            $like = '%' . $search . '%';
            $baseWhere[] = "(
                COALESCE(pcl.actor_name, '') LIKE ?
                OR COALESCE(pcl.actor_role, '') LIKE ?
                OR COALESCE(pcl.action_type, '') LIKE ?
                OR COALESCE(pcl.invoice_no, '') LIKE ?
                OR COALESCE(pcl.card_last4, '') LIKE ?
                OR COALESCE(pcl.trans_number, '') LIKE ?
                OR COALESCE(pcl.auth_code, '') LIKE ?
                OR COALESCE(pcl.status, '') LIKE ?
                OR COALESCE(pcl.details, '') LIKE ?
                OR COALESCE(pcl.recipient_email, '') LIKE ?
                OR COALESCE(pcl.ip_address, '') LIKE ?
                OR COALESCE(c.customer_name, '') LIKE ?
            )";
            $baseTypes .= 'ssssssssssss';
            array_push($baseParams, $like, $like, $like, $like, $like, $like, $like, $like, $like, $like, $like, $like);
        }

        $baseSqlWhere = empty($baseWhere) ? '1=1' : implode(' AND ', $baseWhere);
        $failCond = "(UPPER(COALESCE(pcl.status, '')) IN ('DECLINED', 'FAILED', 'ERROR') OR UPPER(COALESCE(pcl.action_type, '')) = 'REVEAL_FAILED')";
        $delCond = "(UPPER(COALESCE(pcl.action_type, '')) = 'METHOD_DELETED' OR UPPER(COALESCE(pcl.status, '')) IN ('DELETED', 'VOID'))";
        $addCond = "(UPPER(COALESCE(pcl.action_type, '')) = 'METHOD_ADDED')";
        $updCond = "(UPPER(COALESCE(pcl.action_type, '')) = 'METHOD_UPDATED')";
        $secCond = "(NOT {$failCond} AND NOT {$delCond} AND NOT {$addCond} AND NOT {$updCond})";

        $sumSql = "
            SELECT
                COUNT(*) AS total_cnt,
                SUM(CASE WHEN {$secCond} THEN 1 ELSE 0 END) AS sec_cnt,
                SUM(CASE WHEN {$addCond} THEN 1 ELSE 0 END) AS add_cnt,
                SUM(CASE WHEN {$updCond} THEN 1 ELSE 0 END) AS upd_cnt,
                SUM(CASE WHEN {$delCond} THEN 1 ELSE 0 END) AS del_cnt,
                SUM(CASE WHEN {$failCond} THEN 1 ELSE 0 END) AS fail_cnt
            FROM payment_charge_logs pcl
            LEFT JOIN customer c ON c.customer_id = pcl.customer_id
            WHERE {$baseSqlWhere}
        ";
        $sumRow = systemLogsExecPrepared($conn, $sumSql, $baseTypes, $baseParams)[0] ?? [];
        $addCnt = (int)($sumRow['add_cnt'] ?? 0);
        $updCnt = (int)($sumRow['upd_cnt'] ?? 0);
        $delCnt = (int)($sumRow['del_cnt'] ?? 0);
        $summary = [
            'total'    => (int)($sumRow['total_cnt'] ?? 0),
            'security' => (int)($sumRow['sec_cnt'] ?? 0),
            'changes'  => $addCnt + $updCnt + $delCnt,
            'failed'   => (int)($sumRow['fail_cnt'] ?? 0),
            'counts'   => [
                'all'      => (int)($sumRow['total_cnt'] ?? 0),
                'security' => (int)($sumRow['sec_cnt'] ?? 0),
                'create'   => $addCnt,
                'update'   => $updCnt,
                'delete'   => $delCnt,
                'failed'   => (int)($sumRow['fail_cnt'] ?? 0),
            ],
        ];

        $totRow = systemLogsExecPrepared($conn, 'SELECT COUNT(charge_log_id) AS cnt FROM payment_charge_logs')[0] ?? [];
        $recordsTotal = (int)($totRow['cnt'] ?? 0);

        $filteredWhere = $baseSqlWhere;
        if ($category === 'security') {
            $filteredWhere .= " AND {$secCond}";
        } elseif ($category === 'create') {
            $filteredWhere .= " AND {$addCond}";
        } elseif ($category === 'update') {
            $filteredWhere .= " AND {$updCond}";
        } elseif ($category === 'delete') {
            $filteredWhere .= " AND {$delCond}";
        } elseif ($category === 'failed') {
            $filteredWhere .= " AND {$failCond}";
        }

        $cntRow = systemLogsExecPrepared(
            $conn,
            "SELECT COUNT(pcl.charge_log_id) AS cnt
             FROM payment_charge_logs pcl
             LEFT JOIN customer c ON c.customer_id = pcl.customer_id
             WHERE {$filteredWhere}",
            $baseTypes,
            $baseParams
        )[0] ?? [];
        $recordsFiltered = (int)($cntRow['cnt'] ?? 0);

        $dataTypes = $baseTypes . 'ii';
        $dataParams = array_merge($baseParams, [$start, $length]);
        $rawRows = systemLogsExecPrepared(
            $conn,
            "SELECT pcl.*, c.customer_name
             FROM payment_charge_logs pcl
             LEFT JOIN customer c ON c.customer_id = pcl.customer_id
             WHERE {$filteredWhere}
             ORDER BY pcl.created_at {$orderDir}, pcl.charge_log_id {$orderDir}
             LIMIT ?, ?",
            $dataTypes,
            $dataParams
        );

        $rows = [];
        foreach ($rawRows as $r) {
            $ts = systemLogsFormatDisplayTimestamp($r['created_at'] ?? '', SYSTEM_LOGS_DB_TZ);
            $cls = systemLogsClassifyEntry('payment_charges', $r);
            $actor = trim((string)($r['actor_name'] ?? '')) ?: 'System';
            $pharm = trim((string)($r['customer_name'] ?? ''));
            $invNo = trim((string)($r['invoice_no'] ?? ''));
            $last4 = trim((string)($r['card_last4'] ?? ''));
            $amt = (float)($r['amount'] ?? 0);
            $descText = trim((string)($r['details'] ?? ''));
            if ($descText === '') {
                $parts = [$actor, (string)($r['action_type'] ?? 'Charge Event')];
                if ($pharm !== '') {
                    $parts[] = "for {$pharm}";
                }
                if ($invNo !== '') {
                    $parts[] = "(Inv: {$invNo})";
                }
                if ($amt > 0) {
                    $parts[] = '$' . number_format($amt, 2);
                }
                if ($last4 !== '') {
                    $parts[] = "•••• {$last4}";
                }
                $descText = implode(' ', $parts);
            }

            $rows[] = [
                'id'              => (int)($r['charge_log_id'] ?? 0),
                'source'          => 'payment_charges',
                'date'            => $ts['display'],
                'date_day'        => $ts['day'],
                'date_time'       => $ts['time'],
                'date_iso'        => $ts['iso'],
                'category'        => $cls['key'],
                'category_label'  => $cls['label'],
                'description'     => htmlspecialchars($descText, ENT_QUOTES, 'UTF-8'),
                'raw_description' => $descText,
                'actor'           => $actor,
                'log_type'        => (string)($r['action_type'] ?? ''),
                'meta'            => [
                    'actor'      => $actor,
                    'actor_role' => (string)($r['actor_role'] ?? ''),
                    'action'     => (string)($r['action_type'] ?? ''),
                    'pharmacy'   => $pharm,
                    'invoice'    => $invNo,
                    'record_id'  => !empty($r['pay_id']) ? ('Pay #' . $r['pay_id']) : '',
                    'ip_address' => (string)($r['ip_address'] ?? ''),
                    'status'     => (string)($r['status'] ?? ''),
                    'card_last4' => $last4,
                    'amount'     => $amt > 0 ? ('$' . number_format($amt, 2)) : '',
                    'auth_code'  => (string)($r['auth_code'] ?? ''),
                    'trans_number' => (string)($r['trans_number'] ?? ''),
                    'details'    => $descText,
                ],
            ];
        }

        return [
            'recordsTotal'    => $recordsTotal,
            'recordsFiltered' => $recordsFiltered,
            'rows'            => $rows,
            'summary'         => $summary,
        ];
    }

    if ($source === 'main_tracker' || $source === 'process_tracker') {
        $headers = ['Timestamp (ET)', 'Source', 'Type', 'Record ID', 'Pharmacy', 'Invoice #', 'Description'];
        $csvRows = [];
        foreach ($rows as $row) {
            $meta = is_array($row['meta'] ?? null) ? $row['meta'] : [];
            $csvRows[] = array_map('systemLogsSanitizeCsvCell', [
                $row['date'] ?? '',
                $sourceLabel,
                $row['category_label'] ?? '',
                $meta['record_id'] ?? '',
                $meta['pharmacy'] ?? '',
                $meta['invoice'] ?? '',
                $row['raw_description'] ?? '',
            ]);
        }
        return ['headers' => $headers, 'rows' => $csvRows];
    }

    $headers = ['Timestamp (ET)', 'Source', 'Type', 'Actor', 'Log Type', 'Description'];
    $csvRows = [];
    foreach ($rows as $row) {
        $csvRows[] = array_map('systemLogsSanitizeCsvCell', [
            $row['date'] ?? '',
            $sourceLabel,
            $row['category_label'] ?? '',
            $row['actor'] ?? '',
            $row['log_type'] ?? '',
            $row['raw_description'] ?? '',
        ]);
    }
    return ['headers' => $headers, 'rows' => $csvRows];
}
