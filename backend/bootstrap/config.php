<?php
/**
 * Pure PHP Configuration Loader
 * Resolves config.ini safely from outside the public web root.
 */

if (!function_exists('mdash_find_config_file')) {
    function mdash_find_config_file(): ?string
    {
        $candidates = [
            dirname(__DIR__, 2) . '/config.ini',
            dirname(__DIR__, 3) . '/config.ini',
            dirname(__DIR__) . '/config.ini',
        ];

        $docRoot = (string)($_SERVER['DOCUMENT_ROOT'] ?? '');
        if ($docRoot !== '') {
            $trimmed = rtrim($docRoot, '/\\');
            $candidates[] = dirname($trimmed) . '/config.ini';
            $candidates[] = dirname(dirname($trimmed)) . '/config.ini';
            $candidates[] = $trimmed . '/config.ini';
        }

        foreach ($candidates as $path) {
            $real = @realpath($path);
            if ($real !== false && @is_file($real) && @is_readable($real)) {
                return $real;
            }
        }

        return null;
    }
}

if (!function_exists('mdash_config')) {
    function mdash_config(): array
    {
        static $cached = null;
        if ($cached !== null) {
            return $cached;
        }

        $path = mdash_find_config_file();
        if ($path === null) {
            $cached = [];
            return $cached;
        }

        $parsed = @parse_ini_file($path, true);
        $cached = is_array($parsed) ? $parsed : [];
        return $cached;
    }
}

if (!function_exists('mdash_db_config')) {
    function mdash_db_config(): array
    {
        $cfg = mdash_config();
        return [
            'host'     => (string)($cfg['database']['host'] ?? 'localhost'),
            'username' => (string)($cfg['database']['username'] ?? ''),
            'password' => (string)($cfg['database']['password'] ?? ''),
            'name'     => (string)($cfg['database']['name'] ?? ''),
        ];
    }
}

if (!function_exists('mdash_email_config')) {
    function mdash_email_config(): array
    {
        $cfg = mdash_config();
        return [
            'admin_email' => (string)($cfg['email']['admin_email'] ?? 'td.itcreative@impactproph.com'),
            'username'    => (string)($cfg['email']['username'] ?? ''),
            'password'    => (string)($cfg['email']['password'] ?? ''),
            'host'        => (string)($cfg['email']['host'] ?? 'smtp.gmail.com'),
            'port'        => (int)($cfg['email']['port'] ?? 587),
        ];
    }
}
