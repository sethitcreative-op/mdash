<?php

namespace Mdash\Services;

use Mdash\Database\Connection;
use mysqli;

require_once MDASH_BACKEND_ROOT . '/access/UploadGuard.php';

/**
 * Unified System Recycle Bin Service
 * Captures soft-deleted and hard-deleted records across MDash into `recycle_bin`,
 * supports search/filter/date-range/deleted-by queries, single & bulk restore,
 * single & bulk permanent delete, quarantined file recovery, and auto-purge retention.
 */
class RecycleBinService
{
    private const QUARANTINE_SUBDIR = 'recycle_bin';

    /** Allowed retention day options (0 = never auto-purge). */
    public const ALLOWED_RETENTION_DAYS = [0, 7, 14, 30, 60, 90, 180, 365];

    /**
     * Authoritative metadata for every entity type tracked by the Recycle Bin.
     */
    private const ENTITY_META = [
        'customer' => [
            'label'        => 'Customers',
            'table'        => 'customer',
            'pk'           => 'customer_id',
            'restore_mode' => 'soft',
            'restorable'   => true,
        ],
        'main_tracker' => [
            'label'        => 'Main Tracker',
            'table'        => 'mgp_maintracker',
            'pk'           => 'mgptracker_id',
            'restore_mode' => 'soft',
            'restorable'   => true,
        ],
        'invoice' => [
            'label'        => 'Invoices',
            'table'        => 'invoice',
            'pk'           => 'invoice_id',
            'restore_mode' => 'soft',
            'restorable'   => true,
        ],
        'process_tracker' => [
            'label'        => 'Process Tracker',
            'table'        => 'process_tracker',
            'pk'           => 'proc_trackerid',
            'restore_mode' => 'snapshot',
            'restorable'   => true,
        ],
        'credit_memo' => [
            'label'        => 'Credit Memos',
            'table'        => 'credit_memo',
            'pk'           => 'creditmemo_id',
            'restore_mode' => 'snapshot',
            'restorable'   => true,
        ],
        'payment' => [
            'label'        => 'Payment Vault',
            'table'        => 'payment',
            'pk'           => 'pay_id',
            'restore_mode' => 'metadata',
            'restorable'   => false,
        ],
        'expense' => [
            'label'        => 'Expenses',
            'table'        => 'erp_expenses',
            'pk'           => 'expense_id',
            'restore_mode' => 'soft',
            'restorable'   => true,
        ],
        'cash_adjustment' => [
            'label'        => 'Cash Adjustments',
            'table'        => 'erp_cash_adjustments',
            'pk'           => 'adj_id',
            'restore_mode' => 'soft',
            'restorable'   => true,
        ],
        'training' => [
            'label'        => 'Training',
            'table'        => 'training_uploads',
            'pk'           => 'id',
            'restore_mode' => 'snapshot',
            'restorable'   => true,
        ],
        'user' => [
            'label'        => 'Users',
            'table'        => 'user',
            'pk'           => 'emp_id',
            'restore_mode' => 'snapshot',
            'restorable'   => true,
        ],
        'erp_invoice' => [
            'label'        => 'ERP Invoices',
            'table'        => 'erp_invoices',
            'pk'           => 'erp_invoice_id',
            'restore_mode' => 'snapshot',
            'restorable'   => true,
        ],
    ];

    /** Columns that must NEVER be stored inside `snapshot_json` or returned to the client. */
    private const STRIP_SNAPSHOT_COLS = [
        'payment_security_code',
        'payment_security_code_updated_at',
        'cc_number',
        'cc_cvv',
        'customer_cc_number',
        'customer_cc_cvv',
        'customer_cc_enc',
        'customer_cc_password',
        'vault_password_hash',
        'two_fa_secret',
        'otp_hash',
    ];

    public static function ensureSchema(mysqli $conn): void
    {
        Connection::runSchemaOnce($conn, 'schema_v_recycle_bin', '1', static function (mysqli $db): void {
            try {
                @$db->query("
                    CREATE TABLE IF NOT EXISTS `recycle_bin` (
                      `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
                      `entity_type` VARCHAR(50) NOT NULL,
                      `entity_id` VARCHAR(64) NOT NULL DEFAULT '',
                      `module_label` VARCHAR(80) NOT NULL,
                      `display_label` VARCHAR(255) NOT NULL,
                      `summary_json` LONGTEXT NULL,
                      `snapshot_json` LONGTEXT NULL,
                      `related_files_json` LONGTEXT NULL,
                      `is_restorable` TINYINT(1) NOT NULL DEFAULT 1,
                      `restore_mode` VARCHAR(20) NOT NULL DEFAULT 'soft',
                      `deleted_by_id` INT NULL,
                      `deleted_by_name` VARCHAR(160) NOT NULL DEFAULT 'System',
                      `deleted_reason` VARCHAR(500) NULL,
                      `deleted_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
                      `expires_at` DATETIME NULL,
                      PRIMARY KEY (`id`),
                      KEY `idx_rb_entity` (`entity_type`, `entity_id`),
                      KEY `idx_rb_deleted_at` (`deleted_at`),
                      KEY `idx_rb_deleted_by` (`deleted_by_name`),
                      KEY `idx_rb_expires_at` (`expires_at`)
                    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
                ");
            } catch (\Throwable $e) {
                error_log('RecycleBinService schema creation skipped: ' . $e->getMessage());
            }
        });

        Connection::runSchemaOnce($conn, 'schema_v_recycle_bin_backfill', '1', static function (mysqli $db): void {
            self::backfillLegacySoftDeleted($db);
        });
    }

    /**
     * One-time backfill of rows already marked `is_deleted = 1` before Recycle Bin existed.
     */
    private static function backfillLegacySoftDeleted(mysqli $conn): void
    {
        if (!Connection::tableExists($conn, 'recycle_bin')) {
            return;
        }
        $retentionDays = self::getRetentionDays($conn);
        $expiresSql = $retentionDays > 0 ? "DATE_ADD(NOW(), INTERVAL {$retentionDays} DAY)" : 'NULL';

        $sources = [
            [
                'type' => 'customer',
                'table' => 'customer',
                'pk' => 'customer_id',
                'label' => static fn(array $r): string => trim((string)($r['customer_name'] ?? '')) ?: ('Customer #' . $r['customer_id']),
                'summary' => static fn(array $r): array => [
                    'Customer ID' => $r['customer_id'] ?? '',
                    'Name'        => $r['customer_name'] ?? '',
                    'Email'       => $r['customer_email'] ?? '',
                    'Phone'       => $r['customer_number'] ?? '',
                ],
            ],
            [
                'type' => 'main_tracker',
                'table' => 'mgp_maintracker',
                'pk' => 'mgptracker_id',
                'label' => static fn(array $r): string => trim(
                    (trim((string)($r['inv_no'] ?? '')) !== '' ? 'INV ' . trim((string)$r['inv_no']) : 'Tracker #' . $r['mgptracker_id'])
                    . (trim((string)($r['account_name'] ?? '')) !== '' ? ' — ' . trim((string)$r['account_name']) : '')
                ),
                'summary' => static fn(array $r): array => [
                    'Invoice No'     => $r['inv_no'] ?? '',
                    'Account'        => $r['account_name'] ?? '',
                    'Amount'         => isset($r['total_amount']) ? '$' . number_format((float)$r['total_amount'], 2) : '',
                    'Date'           => $r['date'] ?? '',
                    'Payment Status' => $r['payment_status'] ?? '',
                ],
            ],
            [
                'type' => 'invoice',
                'table' => 'invoice',
                'pk' => 'invoice_id',
                'label' => static fn(array $r): string => trim((string)($r['invoice_no'] ?? '')) !== ''
                    ? 'Invoice ' . trim((string)$r['invoice_no'])
                    : ('Invoice #' . $r['invoice_id']),
                'summary' => static fn(array $r): array => [
                    'Invoice ID' => $r['invoice_id'] ?? '',
                    'Invoice No' => $r['invoice_no'] ?? '',
                    'Status'     => $r['status'] ?? '',
                    'Date'       => $r['date_uploaded'] ?? '',
                ],
            ],
            [
                'type' => 'expense',
                'table' => 'erp_expenses',
                'pk' => 'expense_id',
                'label' => static fn(array $r): string => trim((string)($r['description'] ?? '')) !== ''
                    ? trim((string)$r['description'])
                    : ('Expense #' . $r['expense_id']),
                'summary' => static fn(array $r): array => [
                    'Category' => $r['category'] ?? '',
                    'Vendor'   => $r['vendor_name'] ?? '',
                    'Amount'   => isset($r['amount']) ? '$' . number_format((float)$r['amount'], 2) : '',
                    'Date'     => $r['expense_date'] ?? '',
                    'Status'   => $r['status'] ?? '',
                ],
            ],
            [
                'type' => 'cash_adjustment',
                'table' => 'erp_cash_adjustments',
                'pk' => 'adj_id',
                'label' => static fn(array $r): string => trim((string)($r['label'] ?? '')) !== ''
                    ? trim((string)$r['label'])
                    : ('Adjustment #' . $r['adj_id']),
                'summary' => static fn(array $r): array => [
                    'Type'   => $r['entry_type'] ?? '',
                    'Bucket' => $r['account_bucket'] ?? '',
                    'Amount' => isset($r['amount']) ? '$' . number_format((float)$r['amount'], 2) : '',
                    'Date'   => $r['adj_date'] ?? '',
                ],
            ],
        ];

        foreach ($sources as $src) {
            if (!Connection::tableExists($conn, $src['table']) || !Connection::columnExists($conn, $src['table'], 'is_deleted')) {
                continue;
            }
            try {
                $rows = Connection::fetchAll(
                    $conn,
                    "SELECT * FROM `{$src['table']}` WHERE is_deleted = 1 ORDER BY `{$src['pk']}` DESC LIMIT 500"
                );
                foreach ($rows as $r) {
                    $entityId = (string)($r[$src['pk']] ?? '');
                    if ($entityId === '') {
                        continue;
                    }
                    $exists = Connection::fetchOne(
                        $conn,
                        'SELECT id FROM recycle_bin WHERE entity_type = ? AND entity_id = ? LIMIT 1',
                        'ss',
                        [$src['type'], $entityId]
                    );
                    if ($exists) {
                        continue;
                    }
                    $meta = self::ENTITY_META[$src['type']];
                    $label = mb_substr($src['label']($r), 0, 255);
                    $summaryJson = json_encode(self::cleanSummary($src['summary']($r)), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
                    Connection::execute(
                        $conn,
                        "INSERT INTO recycle_bin (entity_type, entity_id, module_label, display_label, summary_json, snapshot_json, related_files_json, is_restorable, restore_mode, deleted_by_id, deleted_by_name, deleted_reason, deleted_at, expires_at)
                         VALUES (?, ?, ?, ?, ?, NULL, NULL, 1, 'soft', NULL, 'Legacy Archive', 'Previously archived record', NOW(), {$expiresSql})",
                        'sssss',
                        [$src['type'], $entityId, $meta['label'], $label, (string)$summaryJson]
                    );
                }
            } catch (\Throwable $e) {
                error_log("RecycleBinService backfill skipped for {$src['table']}: " . $e->getMessage());
            }
        }
    }

    public static function getRetentionDays(mysqli $conn): int
    {
        try {
            $settings = CompanySettingsService::getSettings($conn, false, false);
            $raw = $settings['recycle_bin_retention_days'] ?? 30;
            $days = is_numeric($raw) ? (int)$raw : 30;
            return in_array($days, self::ALLOWED_RETENTION_DAYS, true) ? $days : 30;
        } catch (\Throwable $e) {
            return 30;
        }
    }

    /**
     * Update `expires_at` on every active Recycle Bin entry when the retention policy changes.
     */
    public static function recalculateExpirations(mysqli $conn, int $retentionDays): void
    {
        self::ensureSchema($conn);
        if (!Connection::tableExists($conn, 'recycle_bin')) {
            return;
        }
        if ($retentionDays <= 0) {
            Connection::execute($conn, 'UPDATE recycle_bin SET expires_at = NULL');
        } else {
            $safeDays = max(1, min(3650, $retentionDays));
            Connection::execute(
                $conn,
                "UPDATE recycle_bin SET expires_at = DATE_ADD(deleted_at, INTERVAL {$safeDays} DAY)"
            );
        }
    }

    /**
     * Quarantine a file from its active storage directory into `storage/recycle_bin/`
     * so hard-deleted records (Credit Memos, Incident Reports, Training) can be restored.
     */
    public static function quarantineFile(string $primarySubDir, array $legacyDirs, string $rawFileName, string $tag = 'file'): ?array
    {
        $cleanName = basename(str_replace('\\', '/', trim($rawFileName)));
        if ($cleanName === '' || $cleanName === '.' || $cleanName === '..') {
            return null;
        }
        $srcPath = mdash_resolve_storage_file($primarySubDir, $cleanName, $legacyDirs);
        if ($srcPath === null || !is_file($srcPath)) {
            return null;
        }

        $qDir = mdash_storage_path(self::QUARANTINE_SUBDIR);
        if (!is_dir($qDir) && !@mkdir($qDir, 0755, true) && !is_dir($qDir)) {
            return null;
        }

        $safeTag = (string)preg_replace('/[^a-zA-Z0-9_-]/', '', $tag) ?: 'file';
        $safeBase = (string)preg_replace('/[^a-zA-Z0-9._-]/', '_', $cleanName);
        $qName = $safeTag . '_' . bin2hex(random_bytes(5)) . '_' . substr($safeBase, -120);
        $destPath = $qDir . DIRECTORY_SEPARATOR . $qName;

        if (@rename($srcPath, $destPath)) {
            return [
                'primary_subdir'  => $primarySubDir,
                'original_name'   => $cleanName,
                'quarantine_name' => $qName,
            ];
        }
        if (@copy($srcPath, $destPath)) {
            @unlink($srcPath);
            return [
                'primary_subdir'  => $primarySubDir,
                'original_name'   => $cleanName,
                'quarantine_name' => $qName,
            ];
        }
        return null;
    }

    /**
     * Record any deletion (soft, snapshot, or PCI-safe metadata-only) into `recycle_bin`.
     * Never throws to break an otherwise successful delete if optional DDL is restricted; logs errors cleanly.
     */
    public static function recordDeletion(
        mysqli $conn,
        string $entityType,
        $entityId,
        string $displayLabel,
        array $summary = [],
        ?array $snapshotRow = null,
        string $reason = '',
        array $relatedFiles = []
    ): ?int {
        if (!isset(self::ENTITY_META[$entityType])) {
            return null;
        }
        self::ensureSchema($conn);
        if (!Connection::tableExists($conn, 'recycle_bin')) {
            return null;
        }

        $meta = self::ENTITY_META[$entityType];
        $entityIdStr = (string)$entityId;
        $actorId = isset($_SESSION['user_id']) ? (int)$_SESSION['user_id'] : null;
        $actorName = trim((string)($_SESSION['full_name'] ?? $_SESSION['username'] ?? 'System'));
        if ($actorName === '') {
            $actorName = 'System';
        }
        $cleanReason = trim($reason) !== '' ? mb_substr(trim($reason), 0, 500) : null;
        $cleanLabel = mb_substr(trim($displayLabel) !== '' ? trim($displayLabel) : ($meta['label'] . ' #' . $entityIdStr), 0, 255);

        $cleanSummary = self::cleanSummary($summary);
        $summaryJson = !empty($cleanSummary)
            ? json_encode($cleanSummary, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)
            : null;

        $snapshotJson = null;
        if ($meta['restore_mode'] === 'snapshot' && is_array($snapshotRow) && !empty($snapshotRow)) {
            $sanitized = $snapshotRow;
            foreach (self::STRIP_SNAPSHOT_COLS as $col) {
                unset($sanitized[$col]);
            }
            $snapshotJson = json_encode($sanitized, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        }

        $cleanFiles = array_values(array_filter($relatedFiles, static fn($f) => is_array($f) && !empty($f['quarantine_name'])));
        $filesJson = !empty($cleanFiles)
            ? json_encode($cleanFiles, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)
            : null;

        $retentionDays = self::getRetentionDays($conn);
        $expiresSql = $retentionDays > 0 ? "DATE_ADD(NOW(), INTERVAL {$retentionDays} DAY)" : 'NULL';
        $isRestorable = $meta['restorable'] ? 1 : 0;

        try {
            // Avoid duplicate active soft-delete entries for the exact same entity
            if ($meta['restore_mode'] === 'soft' && $entityIdStr !== '') {
                Connection::execute(
                    $conn,
                    'DELETE FROM recycle_bin WHERE entity_type = ? AND entity_id = ?',
                    'ss',
                    [$entityType, $entityIdStr]
                );
            }

            return Connection::insert(
                $conn,
                "INSERT INTO recycle_bin (entity_type, entity_id, module_label, display_label, summary_json, snapshot_json, related_files_json, is_restorable, restore_mode, deleted_by_id, deleted_by_name, deleted_reason, deleted_at, expires_at)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, NOW(), {$expiresSql})",
                'sssssssisiss',
                [
                    $entityType,
                    $entityIdStr,
                    $meta['label'],
                    $cleanLabel,
                    $summaryJson,
                    $snapshotJson,
                    $filesJson,
                    $isRestorable,
                    $meta['restore_mode'],
                    $actorId,
                    $actorName,
                    $cleanReason,
                ]
            );
        } catch (\Throwable $e) {
            error_log("RecycleBinService::recordDeletion error ({$entityType}#{$entityIdStr}): " . $e->getMessage());
            return null;
        }
    }

    /**
     * Remove a Recycle Bin entry when a soft-deleted record is restored directly inside its own module.
     */
    public static function removeEntryForEntity(mysqli $conn, string $entityType, $entityId): void
    {
        if (!Connection::tableExists($conn, 'recycle_bin')) {
            return;
        }
        try {
            Connection::execute(
                $conn,
                'DELETE FROM recycle_bin WHERE entity_type = ? AND entity_id = ?',
                'ss',
                [$entityType, (string)$entityId]
            );
        } catch (\Throwable $e) {
            error_log("RecycleBinService::removeEntryForEntity error: " . $e->getMessage());
        }
    }

    /**
     * List Recycle Bin rows with search, module filter, deleted_by filter, date range, and pagination.
     * Automatically purges expired items based on the retention policy.
     */
    public static function listItems(mysqli $conn, array $filters = []): array
    {
        self::ensureSchema($conn);
        if (!Connection::tableExists($conn, 'recycle_bin')) {
            return [
                'rows' => [],
                'total' => 0,
                'page' => 1,
                'limit' => 25,
                'retention_days' => self::getRetentionDays($conn),
                'purged_count' => 0,
                'modules' => [],
                'deleted_by_options' => [],
            ];
        }

        $purgedCount = self::purgeExpired($conn);
        $retentionDays = self::getRetentionDays($conn);

        $q = trim((string)($filters['q'] ?? ''));
        $entityType = trim((string)($filters['entity_type'] ?? 'ALL'));
        $deletedBy = trim((string)($filters['deleted_by'] ?? 'ALL'));
        $startDate = trim((string)($filters['start_date'] ?? ''));
        $endDate = trim((string)($filters['end_date'] ?? ''));
        $page = max(1, (int)($filters['page'] ?? 1));
        $limit = max(1, min(100, (int)($filters['limit'] ?? 25)));
        $offset = ($page - 1) * $limit;

        $where = ['1=1'];
        $types = '';
        $params = [];

        if ($q !== '') {
            $like = '%' . $q . '%';
            $where[] = '(display_label LIKE ? OR module_label LIKE ? OR entity_id LIKE ? OR deleted_by_name LIKE ? OR COALESCE(deleted_reason, "") LIKE ? OR COALESCE(summary_json, "") LIKE ?)';
            $types .= 'ssssss';
            array_push($params, $like, $like, $like, $like, $like, $like);
        }
        if ($entityType !== '' && strtoupper($entityType) !== 'ALL') {
            $where[] = 'entity_type = ?';
            $types .= 's';
            $params[] = $entityType;
        }
        if ($deletedBy !== '' && strtoupper($deletedBy) !== 'ALL') {
            $where[] = 'deleted_by_name = ?';
            $types .= 's';
            $params[] = $deletedBy;
        }
        if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $startDate)) {
            $where[] = 'deleted_at >= ?';
            $types .= 's';
            $params[] = $startDate . ' 00:00:00';
        }
        if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $endDate)) {
            $where[] = 'deleted_at <= ?';
            $types .= 's';
            $params[] = $endDate . ' 23:59:59';
        }

        $whereSql = implode(' AND ', $where);
        $totalRow = Connection::fetchOne($conn, "SELECT COUNT(*) AS cnt FROM recycle_bin WHERE {$whereSql}", $types, $params);
        $total = (int)($totalRow['cnt'] ?? 0);

        $rowTypes = $types . 'ii';
        $rowParams = array_merge($params, [$limit, $offset]);
        $rawRows = Connection::fetchAll(
            $conn,
            "SELECT id, entity_type, entity_id, module_label, display_label, summary_json,
                    related_files_json, is_restorable, restore_mode, deleted_by_id,
                    deleted_by_name, deleted_reason, deleted_at, expires_at,
                    CASE
                      WHEN expires_at IS NULL THEN NULL
                      ELSE GREATEST(0, CEIL(TIMESTAMPDIFF(SECOND, NOW(), expires_at) / 86400))
                    END AS days_left
             FROM recycle_bin
             WHERE {$whereSql}
             ORDER BY deleted_at DESC, id DESC
             LIMIT ? OFFSET ?",
            $rowTypes,
            $rowParams
        );

        $rows = array_map([self::class, 'formatRowForApi'], $rawRows);

        $modulesRaw = Connection::fetchAll(
            $conn,
            'SELECT entity_type, module_label, COUNT(*) AS cnt FROM recycle_bin GROUP BY entity_type, module_label ORDER BY module_label ASC'
        );
        $modules = array_map(static fn(array $m): array => [
            'entity_type'  => (string)$m['entity_type'],
            'module_label' => (string)$m['module_label'],
            'count'        => (int)$m['cnt'],
        ], $modulesRaw);

        $deletedByRaw = Connection::fetchAll(
            $conn,
            "SELECT DISTINCT deleted_by_name FROM recycle_bin WHERE deleted_by_name IS NOT NULL AND TRIM(deleted_by_name) != '' ORDER BY deleted_by_name ASC"
        );
        $deletedByOptions = array_map(static fn(array $d): string => (string)$d['deleted_by_name'], $deletedByRaw);

        return [
            'rows'               => $rows,
            'total'              => $total,
            'page'               => $page,
            'limit'              => $limit,
            'retention_days'     => $retentionDays,
            'purged_count'       => $purgedCount,
            'modules'            => $modules,
            'deleted_by_options' => $deletedByOptions,
        ];
    }

    public static function getItemDetail(mysqli $conn, int $id): array
    {
        self::ensureSchema($conn);
        if ($id <= 0) {
            throw new \InvalidArgumentException('Invalid Recycle Bin ID.');
        }
        $row = Connection::fetchOne(
            $conn,
            "SELECT id, entity_type, entity_id, module_label, display_label, summary_json,
                    related_files_json, is_restorable, restore_mode, deleted_by_id,
                    deleted_by_name, deleted_reason, deleted_at, expires_at,
                    CASE
                      WHEN expires_at IS NULL THEN NULL
                      ELSE GREATEST(0, CEIL(TIMESTAMPDIFF(SECOND, NOW(), expires_at) / 86400))
                    END AS days_left
             FROM recycle_bin
             WHERE id = ? LIMIT 1",
            'i',
            [$id]
        );
        if (!$row) {
            throw new \RuntimeException('Recycle Bin item not found.', 404);
        }
        return self::formatRowForApi($row);
    }

    public static function restoreItem(mysqli $conn, int $id): array
    {
        self::ensureSchema($conn);
        if ($id <= 0) {
            throw new \InvalidArgumentException('Invalid Recycle Bin ID.');
        }

        $entry = Connection::fetchOne($conn, 'SELECT * FROM recycle_bin WHERE id = ? LIMIT 1', 'i', [$id]);
        if (!$entry) {
            throw new \RuntimeException('Recycle Bin item not found.', 404);
        }

        $entityType = (string)$entry['entity_type'];
        $meta = self::ENTITY_META[$entityType] ?? null;
        if (!$meta || !(int)$entry['is_restorable']) {
            throw new \RuntimeException('This item is metadata-only (PCI protected) and cannot be restored.', 409);
        }

        $table = $meta['table'];
        $pk = $meta['pk'];
        $entityId = $entry['entity_id'];
        $relatedFiles = json_decode((string)($entry['related_files_json'] ?? '[]'), true);
        if (!is_array($relatedFiles)) {
            $relatedFiles = [];
        }

        $conn->begin_transaction();
        try {
            if ($entry['restore_mode'] === 'soft') {
                if (!Connection::tableExists($conn, $table)) {
                    throw new \RuntimeException("Target table {$table} is unavailable.");
                }
                $existing = Connection::fetchOne(
                    $conn,
                    "SELECT `{$pk}` FROM `{$table}` WHERE `{$pk}` = ? LIMIT 1",
                    'i',
                    [(int)$entityId]
                );
                if (!$existing) {
                    throw new \RuntimeException('Original record no longer exists in the database.', 404);
                }
                Connection::execute(
                    $conn,
                    "UPDATE `{$table}` SET is_deleted = 0 WHERE `{$pk}` = ?",
                    'i',
                    [(int)$entityId]
                );
            } elseif ($entry['restore_mode'] === 'snapshot') {
                $snapshot = json_decode((string)($entry['snapshot_json'] ?? ''), true);
                if (!is_array($snapshot) || empty($snapshot)) {
                    throw new \RuntimeException('Snapshot backup is missing; this item cannot be restored.', 409);
                }

                // Special conflict checks for user accounts
                if ($entityType === 'user') {
                    $uName = trim((string)($snapshot['emp_user'] ?? ''));
                    $uEmail = trim((string)($snapshot['email'] ?? ''));
                    if ($uName !== '' || $uEmail !== '') {
                        $dup = Connection::fetchOne(
                            $conn,
                            'SELECT emp_id FROM `user` WHERE LOWER(TRIM(emp_user)) = LOWER(TRIM(?)) OR LOWER(TRIM(email)) = LOWER(TRIM(?)) LIMIT 1',
                            'ss',
                            [$uName, $uEmail]
                        );
                        if ($dup) {
                            throw new \RuntimeException('Cannot restore user: username or email is already in use.', 409);
                        }
                    }
                }

                // Whitelist columns against live DB table schema
                $liveCols = self::getTableColumns($conn, $table);
                $insertCols = [];
                $placeholders = [];
                $types = '';
                $params = [];

                foreach ($snapshot as $col => $val) {
                    if (!in_array($col, $liveCols, true)) {
                        continue;
                    }
                    // Strip sensitive security columns even if somehow present
                    if (in_array($col, self::STRIP_SNAPSHOT_COLS, true)) {
                        continue;
                    }
                    // If the original PK is already occupied, skip PK so MySQL auto-assigns a new one
                    if ($col === $pk && $val !== null && is_numeric($val)) {
                        $occupied = Connection::fetchOne(
                            $conn,
                            "SELECT `{$pk}` FROM `{$table}` WHERE `{$pk}` = ? LIMIT 1",
                            'i',
                            [(int)$val]
                        );
                        if ($occupied) {
                            continue;
                        }
                    }
                    $insertCols[] = "`{$col}`";
                    $placeholders[] = '?';
                    if (is_int($val)) {
                        $types .= 'i';
                        $params[] = $val;
                    } elseif (is_float($val)) {
                        $types .= 'd';
                        $params[] = $val;
                    } elseif ($val === null) {
                        $types .= 's';
                        $params[] = null;
                    } else {
                        $types .= 's';
                        $params[] = (string)$val;
                    }
                }

                if (empty($insertCols)) {
                    throw new \RuntimeException('No valid columns available to restore this record.', 409);
                }

                Connection::execute(
                    $conn,
                    "INSERT INTO `{$table}` (" . implode(', ', $insertCols) . ') VALUES (' . implode(', ', $placeholders) . ')',
                    $types,
                    $params
                );
            }

            Connection::execute($conn, 'DELETE FROM recycle_bin WHERE id = ?', 'i', [$id]);
            $conn->commit();
        } catch (\Throwable $e) {
            $conn->rollback();
            throw $e;
        }

        // Restore any quarantined files after DB commit succeeds
        foreach ($relatedFiles as $fileInfo) {
            self::restoreQuarantinedFile($fileInfo);
        }

        $actor = (string)($_SESSION['full_name'] ?? $_SESSION['username'] ?? 'Admin');
        AuditLogService::writeActivity(
            $conn,
            "{$actor} restored {$entry['module_label']} item '{$entry['display_label']}' from Recycle Bin.",
            'Recycle Bin'
        );

        return [
            'id'            => $id,
            'display_label' => (string)$entry['display_label'],
            'module_label'  => (string)$entry['module_label'],
        ];
    }

    public static function bulkRestore(mysqli $conn, array $ids): array
    {
        $cleanIds = self::sanitizeIdList($ids);
        if (empty($cleanIds)) {
            throw new \InvalidArgumentException('Select at least one item to restore.');
        }

        $restored = 0;
        $skipped = 0;
        $errors = [];

        foreach ($cleanIds as $id) {
            try {
                self::restoreItem($conn, $id);
                $restored++;
            } catch (\Throwable $e) {
                $skipped++;
                if (count($errors) < 5) {
                    $errors[] = "#{$id}: " . $e->getMessage();
                }
            }
        }

        return [
            'restored' => $restored,
            'skipped'  => $skipped,
            'errors'   => $errors,
        ];
    }

    public static function permanentlyDeleteItem(mysqli $conn, int $id, bool $writeAudit = true): array
    {
        self::ensureSchema($conn);
        if ($id <= 0) {
            throw new \InvalidArgumentException('Invalid Recycle Bin ID.');
        }

        $entry = Connection::fetchOne($conn, 'SELECT * FROM recycle_bin WHERE id = ? LIMIT 1', 'i', [$id]);
        if (!$entry) {
            throw new \RuntimeException('Recycle Bin item not found.', 404);
        }

        $entityType = (string)$entry['entity_type'];
        $meta = self::ENTITY_META[$entityType] ?? null;
        $relatedFiles = json_decode((string)($entry['related_files_json'] ?? '[]'), true);
        if (!is_array($relatedFiles)) {
            $relatedFiles = [];
        }

        $invoiceFileToUnlink = null;
        $conn->begin_transaction();
        try {
            if ($meta && $entry['restore_mode'] === 'soft' && Connection::tableExists($conn, $meta['table'])) {
                $table = $meta['table'];
                $pk = $meta['pk'];
                $entityId = (int)$entry['entity_id'];

                if ($entityType === 'invoice') {
                    $invRow = Connection::fetchOne($conn, 'SELECT invoice_file FROM invoice WHERE invoice_id = ? LIMIT 1', 'i', [$entityId]);
                    if ($invRow && !empty($invRow['invoice_file'])) {
                        $invoiceFileToUnlink = (string)$invRow['invoice_file'];
                    }
                }

                // Only hard-delete rows that are still marked soft-deleted
                Connection::execute(
                    $conn,
                    "DELETE FROM `{$table}` WHERE `{$pk}` = ? AND is_deleted = 1",
                    'i',
                    [$entityId]
                );
            }

            Connection::execute($conn, 'DELETE FROM recycle_bin WHERE id = ?', 'i', [$id]);
            $conn->commit();
        } catch (\Throwable $e) {
            $conn->rollback();
            throw $e;
        }

        foreach ($relatedFiles as $fileInfo) {
            self::unlinkQuarantinedFile($fileInfo);
        }

        if ($invoiceFileToUnlink !== null && $invoiceFileToUnlink !== '') {
            $invPath = mdash_resolve_storage_file('invoices', $invoiceFileToUnlink, ['uploads/invoices', 'uploads', 'invoices']);
            if ($invPath !== null && is_file($invPath)) {
                @unlink($invPath);
            }
        }

        if ($writeAudit) {
            $actor = (string)($_SESSION['full_name'] ?? $_SESSION['username'] ?? 'Admin');
            AuditLogService::writeActivity(
                $conn,
                "{$actor} permanently deleted {$entry['module_label']} item '{$entry['display_label']}' from Recycle Bin.",
                'Recycle Bin'
            );
        }

        return [
            'id'            => $id,
            'display_label' => (string)$entry['display_label'],
            'module_label'  => (string)$entry['module_label'],
        ];
    }

    public static function bulkDelete(mysqli $conn, array $ids): array
    {
        $cleanIds = self::sanitizeIdList($ids);
        if (empty($cleanIds)) {
            throw new \InvalidArgumentException('Select at least one item to delete permanently.');
        }

        $deleted = 0;
        $failed = 0;
        foreach ($cleanIds as $id) {
            try {
                self::permanentlyDeleteItem($conn, $id, false);
                $deleted++;
            } catch (\Throwable $e) {
                $failed++;
            }
        }

        if ($deleted > 0) {
            $actor = (string)($_SESSION['full_name'] ?? $_SESSION['username'] ?? 'Admin');
            AuditLogService::writeActivity(
                $conn,
                "{$actor} permanently deleted {$deleted} item(s) from Recycle Bin (bulk action).",
                'Recycle Bin'
            );
        }

        return [
            'deleted' => $deleted,
            'failed'  => $failed,
        ];
    }

    /**
     * Permanently purge all expired items (`expires_at <= NOW()`).
     */
    public static function purgeExpired(mysqli $conn): int
    {
        if (!Connection::tableExists($conn, 'recycle_bin')) {
            return 0;
        }
        $expired = Connection::fetchAll(
            $conn,
            'SELECT id FROM recycle_bin WHERE expires_at IS NOT NULL AND expires_at <= NOW() ORDER BY id ASC LIMIT 200'
        );
        if (empty($expired)) {
            return 0;
        }
        $count = 0;
        foreach ($expired as $row) {
            try {
                self::permanentlyDeleteItem($conn, (int)$row['id'], false);
                $count++;
            } catch (\Throwable $e) {
                error_log('RecycleBinService::purgeExpired error: ' . $e->getMessage());
            }
        }
        if ($count > 0) {
            AuditLogService::writeActivity(
                $conn,
                "Recycle Bin auto-purged {$count} expired item(s) per retention policy.",
                'Recycle Bin'
            );
        }
        return $count;
    }

    private static function restoreQuarantinedFile(array $fileInfo): void
    {
        $qName = (string)($fileInfo['quarantine_name'] ?? '');
        $origName = (string)($fileInfo['original_name'] ?? '');
        $subDir = (string)($fileInfo['primary_subdir'] ?? '');
        if ($qName === '' || $origName === '' || $subDir === '') {
            return;
        }
        $qDir = mdash_storage_path(self::QUARANTINE_SUBDIR);
        $src = mdash_resolve_safe_path($qDir, $qName);
        if ($src === null || !is_file($src)) {
            return;
        }
        $destDir = mdash_storage_path($subDir);
        if (!is_dir($destDir) && !@mkdir($destDir, 0755, true) && !is_dir($destDir)) {
            return;
        }
        $dest = $destDir . DIRECTORY_SEPARATOR . basename($origName);
        if (!@rename($src, $dest)) {
            if (@copy($src, $dest)) {
                @unlink($src);
            }
        }
    }

    private static function unlinkQuarantinedFile(array $fileInfo): void
    {
        $qName = (string)($fileInfo['quarantine_name'] ?? '');
        if ($qName === '') {
            return;
        }
        $qDir = mdash_storage_path(self::QUARANTINE_SUBDIR);
        $src = mdash_resolve_safe_path($qDir, $qName);
        if ($src !== null && is_file($src)) {
            @unlink($src);
        }
    }

    private static function getTableColumns(mysqli $conn, string $table): array
    {
        $clean = preg_replace('/[^a-zA-Z0-9_]/', '', $table);
        if ($clean === '') {
            return [];
        }
        $cols = [];
        $res = @$conn->query("SHOW COLUMNS FROM `{$clean}`");
        if ($res instanceof \mysqli_result) {
            while ($row = $res->fetch_assoc()) {
                if (!empty($row['Field'])) {
                    $cols[] = (string)$row['Field'];
                }
            }
            $res->free();
        }
        return $cols;
    }

    private static function cleanSummary(array $summary): array
    {
        $out = [];
        foreach ($summary as $k => $v) {
            if ($v === null) {
                continue;
            }
            $str = is_scalar($v) ? trim((string)$v) : '';
            if ($str !== '') {
                $out[(string)$k] = $str;
            }
        }
        return $out;
    }

    private static function sanitizeIdList(array $ids): array
    {
        $out = [];
        foreach ($ids as $id) {
            $n = (int)$id;
            if ($n > 0) {
                $out[$n] = $n;
            }
        }
        return array_values($out);
    }

    private static function formatRowForApi(array $row): array
    {
        $summary = json_decode((string)($row['summary_json'] ?? '{}'), true);
        if (!is_array($summary)) {
            $summary = [];
        }
        $files = json_decode((string)($row['related_files_json'] ?? '[]'), true);
        $fileNames = [];
        if (is_array($files)) {
            foreach ($files as $f) {
                if (is_array($f) && !empty($f['original_name'])) {
                    $fileNames[] = (string)$f['original_name'];
                }
            }
        }
        return [
            'id'              => (int)$row['id'],
            'entity_type'     => (string)$row['entity_type'],
            'entity_id'       => (string)$row['entity_id'],
            'module_label'    => (string)$row['module_label'],
            'display_label'   => (string)$row['display_label'],
            'summary'         => $summary,
            'related_files'   => $fileNames,
            'is_restorable'   => (int)$row['is_restorable'] === 1,
            'restore_mode'    => (string)$row['restore_mode'],
            'deleted_by_id'   => $row['deleted_by_id'] !== null ? (int)$row['deleted_by_id'] : null,
            'deleted_by_name' => (string)$row['deleted_by_name'],
            'deleted_reason'  => (string)($row['deleted_reason'] ?? ''),
            'deleted_at'      => (string)$row['deleted_at'],
            'expires_at'      => $row['expires_at'] !== null ? (string)$row['expires_at'] : null,
            'days_left'       => $row['days_left'] !== null ? (int)$row['days_left'] : null,
        ];
    }
}

