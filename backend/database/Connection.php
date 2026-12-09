<?php

namespace Mdash\Database;

use mysqli;
use RuntimeException;

/**
 * Pure-PHP MySQLi Database Connection & Query Helper
 */
class Connection
{
    private static ?mysqli $instance = null;

    public static function getConnection(): mysqli
    {
        if (self::$instance instanceof mysqli) {
            if (@self::$instance->ping()) {
                return self::$instance;
            }
        }

        date_default_timezone_set('Asia/Manila');

        $configFile = mdash_find_config_file();
        if ($configFile === null) {
            error_log('CRITICAL: config.ini not found for DB connection.');
            throw new RuntimeException('Server configuration error. Please contact the administrator.');
        }

        $db = mdash_db_config();
        $conn = @mysqli_connect($db['host'], $db['username'], $db['password'], $db['name']);
        if (!$conn) {
            error_log('DB Connection failed: ' . mysqli_connect_error());
            throw new RuntimeException('Database connection error. Please contact the administrator.');
        }

        mysqli_set_charset($conn, 'utf8mb4');
        self::$instance = $conn;
        return $conn;
    }

    public static function tableExists(mysqli $conn, string $table): bool
    {
        $clean = preg_replace('/[^a-zA-Z0-9_]/', '', $table);
        if ($clean === '') {
            return false;
        }
        $res = @$conn->query("SHOW TABLES LIKE '" . $conn->real_escape_string($clean) . "'");
        return ($res && $res->num_rows > 0);
    }

    public static function columnExists(mysqli $conn, string $table, string $column): bool
    {
        $t = preg_replace('/[^a-zA-Z0-9_]/', '', $table);
        $c = preg_replace('/[^a-zA-Z0-9_]/', '', $column);
        if ($t === '' || $c === '') {
            return false;
        }
        $res = @$conn->query("SHOW COLUMNS FROM `{$t}` LIKE '" . $conn->real_escape_string($c) . "'");
        return ($res && $res->num_rows > 0);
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

    public static function execute(mysqli $conn, string $sql, string $types = '', array $params = []): int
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
        $stmt->close();
        return $affected;
    }
}
