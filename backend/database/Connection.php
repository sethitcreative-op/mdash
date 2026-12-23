<?php

namespace Mdash\Database;

use mysqli;
use mysqli_result;
use RuntimeException;

/**
 * Pure-PHP MySQLi Database Connection & Query Helper
 */
class Connection
{
    private static ?mysqli $instance = null;

    public static function getConnection(): mysqli
    {
        if (function_exists('mysqli_report')) {
            mysqli_report(MYSQLI_REPORT_OFF);
        }

        if (self::$instance instanceof mysqli) {
            try {
                $probe = @self::$instance->query('SELECT 1');
                if ($probe instanceof mysqli_result) {
                    $probe->free();
                    return self::$instance;
                }
            } catch (\Throwable $e) {
                // Closed or dropped connection; fall through to reconnect.
            }
            self::$instance = null;
        }

        date_default_timezone_set('America/New_York');

        $configFile = (function_exists('mdash_find_php_config_file') ? mdash_find_php_config_file() : null)
            ?? mdash_find_config_file();
        $db = mdash_db_config();

        $cfg = function_exists('mdash_config') ? mdash_config() : [];
        $appEnv = strtolower(trim((string)($cfg['app_env'] ?? (function_exists('mdash_app_config') ? mdash_app_config()['env'] : 'production'))));
        $encKey = (string)($cfg['security']['encryption_key'] ?? '');
        if ($appEnv === 'production' && $encKey === '') {
            error_log('CRITICAL: Missing APP_KEY / encryption_key in production environment.');
            throw new RuntimeException('Server configuration error. Please contact the administrator.');
        }

        if ($db['username'] === '' || $db['name'] === '') {
            if ($configFile === null) {
                error_log('CRITICAL: Neither config.php nor config.ini was found, and DB environment variables are not configured.');
            } else {
                error_log('CRITICAL: Incomplete database credentials in ' . $configFile . ' (username or database name missing).');
            }
            throw new RuntimeException('Server configuration error. Please contact the administrator.');
        }

        [$conn, $errno, $errMsg] = self::openConnection(
            $db['host'],
            $db['username'],
            $db['password'],
            $db['name'],
            $db['port'],
            $db['socket']
        );

        // If local Unix socket or loopback port resolution fails for 'localhost', retry TCP loopback once.
        if (!$conn && strtolower($db['host']) === 'localhost' && $db['socket'] === '' && in_array($errno, [2002, 2003], true)) {
            [$tcpConn, $tcpErrno, $tcpErrMsg] = self::openConnection(
                '127.0.0.1',
                $db['username'],
                $db['password'],
                $db['name'],
                $db['port'],
                ''
            );
            if ($tcpConn instanceof mysqli) {
                $conn = $tcpConn;
            } else {
                error_log(sprintf('DB loopback fallback (127.0.0.1) failed [%d]: %s', $tcpErrno, $tcpErrMsg));
            }
        }

        if (!$conn instanceof mysqli) {
            error_log(sprintf(
                'DB Connection failed [%d] (host=%s, port=%s, db=%s, user=%s): %s',
                $errno,
                $db['host'],
                $db['port'] !== null ? (string)$db['port'] : 'default',
                $db['name'],
                $db['username'],
                $errMsg
            ));
            throw new RuntimeException('Database connection error. Please contact the administrator.');
        }

        $charset = $db['charset'] !== '' ? $db['charset'] : 'utf8mb4';
        if (!@mysqli_set_charset($conn, $charset)) {
            error_log('DB charset warning (' . $charset . '): ' . mysqli_error($conn));
        }

        // Keep SQL connection in UTC to match LogsService (SYSTEM_LOGS_DB_TZ = 'UTC');
        // Aging Report workflows explicitly sync MySQL session time_zone when needed.
        @$conn->query("SET time_zone = '+00:00'");

        self::$instance = $conn;
        return $conn;
    }

    private static function openConnection(
        string $host,
        string $username,
        string $password,
        string $database,
        ?int $port,
        string $socket
    ): array {
        $conn = @mysqli_init();
        if (!$conn instanceof mysqli) {
            return [null, 0, 'mysqli_init failed'];
        }

        @mysqli_options($conn, MYSQLI_OPT_CONNECT_TIMEOUT, 3);

        $resolvedPort = ($port !== null && $port > 0)
            ? $port
            : (int)(ini_get('mysqli.default_port') ?: 3306);
        $resolvedSocket = $socket !== '' ? $socket : null;

        try {
            $ok = @mysqli_real_connect(
                $conn,
                $host,
                $username,
                $password,
                $database,
                $resolvedPort,
                $resolvedSocket
            );
        } catch (\Throwable $e) {
            return [null, (int)$e->getCode(), $e->getMessage()];
        }

        if (!$ok) {
            $errno = (int)(mysqli_connect_errno() ?: $conn->connect_errno);
            $errMsg = (string)(mysqli_connect_error() ?: $conn->connect_error);
            return [null, $errno, $errMsg !== '' ? $errMsg : 'Unknown connection error'];
        }

        return [$conn, 0, ''];
    }

    public static function tableExists(mysqli $conn, string $table): bool
    {
        $clean = preg_replace('/[^a-zA-Z0-9_]/', '', $table);
        if ($clean === '') {
            return false;
        }
        try {
            $res = @$conn->query("SHOW TABLES LIKE '" . $conn->real_escape_string($clean) . "'");
            if ($res instanceof mysqli_result) {
                $exists = $res->num_rows > 0;
                $res->free();
                return $exists;
            }
        } catch (\Throwable $e) {
            return false;
        }
        return false;
    }

    public static function columnExists(mysqli $conn, string $table, string $column): bool
    {
        $t = preg_replace('/[^a-zA-Z0-9_]/', '', $table);
        $c = preg_replace('/[^a-zA-Z0-9_]/', '', $column);
        if ($t === '' || $c === '') {
            return false;
        }
        try {
            $res = @$conn->query("SHOW COLUMNS FROM `{$t}` LIKE '" . $conn->real_escape_string($c) . "'");
            if ($res instanceof mysqli_result) {
                $exists = $res->num_rows > 0;
                $res->free();
                return $exists;
            }
        } catch (\Throwable $e) {
            return false;
        }
        return false;
    }

    public static function fetchAll(mysqli $conn, string $sql, string $types = '', array $params = []): array
    {
        $stmt = $conn->prepare($sql);
        if (!$stmt) {
            throw new RuntimeException('Prepare failed: ' . $conn->error);
        }
        if ($types !== '' && !empty($params)) {
            $stmt->bind_param($types, ...$params);
        }
        if (!$stmt->execute()) {
            $err = $stmt->error;
            $stmt->close();
            throw new RuntimeException('Execute failed: ' . $err);
        }
        $res = $stmt->get_result();
        $rows = [];
        if ($res) {
            while ($row = $res->fetch_assoc()) {
                $rows[] = $row;
            }
        }
        $stmt->close();
        return $rows;
    }

    public static function fetchOne(mysqli $conn, string $sql, string $types = '', array $params = []): ?array
    {
        $rows = self::fetchAll($conn, $sql, $types, $params);
        return $rows[0] ?? null;
    }

    private static function runStatement(mysqli $conn, string $sql, string $types = '', array $params = []): array
    {
        $stmt = $conn->prepare($sql);
        if (!$stmt) {
            throw new RuntimeException('Prepare failed: ' . $conn->error);
        }
        if ($types !== '' && !empty($params)) {
            $stmt->bind_param($types, ...$params);
        }
        if (!$stmt->execute()) {
            $err = $stmt->error;
            $stmt->close();
            throw new RuntimeException('Execute failed: ' . $err);
        }
        $affected = $stmt->affected_rows;
        $insertId = (int)$conn->insert_id;
        $stmt->close();
        return ['affected' => $affected, 'insert_id' => $insertId];
    }

    public static function execute(mysqli $conn, string $sql, string $types = '', array $params = []): int
    {
        $result = self::runStatement($conn, $sql, $types, $params);
        return $result['affected'];
    }

    public static function insert(mysqli $conn, string $sql, string $types = '', array $params = []): int
    {
        $result = self::runStatement($conn, $sql, $types, $params);
        return $result['insert_id'];
    }

    private static array $schemaMemo = [];

    public static function runSchemaOnce(mysqli $conn, string $markerKey, string $version, callable $ddlFn): void
    {
        if (isset(self::$schemaMemo[$markerKey]) && self::$schemaMemo[$markerKey] === $version) {
            return;
        }
        if (
            PHP_SAPI !== 'cli' &&
            session_status() === PHP_SESSION_ACTIVE &&
            isset($_SESSION['mdash_schema_markers'][$markerKey]) &&
            $_SESSION['mdash_schema_markers'][$markerKey] === $version
        ) {
            self::$schemaMemo[$markerKey] = $version;
            return;
        }

        try {
            $res = @$conn->query("SELECT setting_value FROM `system_settings` WHERE setting_key = '" . $conn->real_escape_string($markerKey) . "' LIMIT 1");
            if ($res instanceof mysqli_result) {
                $row = $res->fetch_assoc();
                $res->free();
                if ($row && (string)($row['setting_value'] ?? '') === $version) {
                    self::$schemaMemo[$markerKey] = $version;
                    if (session_status() === PHP_SESSION_ACTIVE) {
                        $_SESSION['mdash_schema_markers'][$markerKey] = $version;
                    }
                    return;
                }
            }
        } catch (\Throwable $e) {
            // system_settings may not exist yet; fall through to run DDL check.
        }

        $ddlFn($conn);
        self::$schemaMemo[$markerKey] = $version;
        if (session_status() === PHP_SESSION_ACTIVE) {
            $_SESSION['mdash_schema_markers'][$markerKey] = $version;
        }

        try {
            $stmt = @$conn->prepare('INSERT INTO system_settings (setting_key, setting_value) VALUES (?, ?) ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value)');
            if ($stmt) {
                $stmt->bind_param('ss', $markerKey, $version);
                @$stmt->execute();
                $stmt->close();
            }
        } catch (\Throwable $e) {
            // Ignore safely if DDL or system_settings write is unavailable.
        }
    }

    public static function ensureDashboardGoalsTable(mysqli $conn): void
    {
        if (self::tableExists($conn, 'dashboard_goals')) {
            return;
        }
        @$conn->query(
            "CREATE TABLE IF NOT EXISTS dashboard_goals (
                goal_id INT AUTO_INCREMENT PRIMARY KEY,
                period_type VARCHAR(20) NOT NULL,
                period_value VARCHAR(20) NOT NULL,
                goal_amount DECIMAL(14,2) NOT NULL DEFAULT 0.00,
                updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
                UNIQUE KEY uq_period (period_type, period_value)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4"
        );
    }
}
