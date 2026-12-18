<?php
/**
 * Pure PHP Configuration Loader
 * Resolves config.ini safely from outside the public web root with optional env/.env fallback.
 */

if (!function_exists('mdash_file_is_readable')) {
    /**
     * Checks file readability reliably on both POSIX and Windows ACL/AppContainer setups
     * where PHP is_readable() can return false despite readable handles.
     */
    function mdash_file_is_readable(string $path): bool
    {
        if (!@is_file($path)) {
            return false;
        }
        if (@is_readable($path)) {
            return true;
        }
        $fh = @fopen($path, 'rb');
        if ($fh === false) {
            return false;
        }
        @fclose($fh);
        return true;
    }
}

if (!function_exists('mdash_dotenv_map')) {
    function mdash_dotenv_map(): array
    {
        static $cached = null;
        if ($cached !== null) {
            return $cached;
        }

        $cached = [];
        $candidates = [
            dirname(__DIR__, 2) . '/.env',
            dirname(__DIR__, 3) . '/.env',
            dirname(__DIR__) . '/.env',
        ];
        $docRoot = (string)($_SERVER['DOCUMENT_ROOT'] ?? '');
        if ($docRoot !== '') {
            $trimmed = rtrim($docRoot, '/\\');
            $candidates[] = dirname($trimmed) . '/.env';
            $candidates[] = dirname($trimmed, 2) . '/.env';
        }

        foreach (array_unique($candidates) as $path) {
            $real = @realpath($path);
            $target = ($real !== false) ? $real : $path;
            if (!mdash_file_is_readable($target)) {
                continue;
            }
            $lines = @file($target, FILE_IGNORE_NEW_LINES);
            if (!is_array($lines)) {
                continue;
            }
            foreach ($lines as $idx => $line) {
                if ($idx === 0) {
                    $line = preg_replace('/^\xEF\xBB\xBF/', '', $line) ?? $line;
                }
                $trimmedLine = trim($line);
                if ($trimmedLine === '' || $trimmedLine[0] === '#' || $trimmedLine[0] === ';') {
                    continue;
                }
                if (stripos($trimmedLine, 'export ') === 0) {
                    $trimmedLine = ltrim(substr($trimmedLine, 7));
                }
                $eqPos = strpos($trimmedLine, '=');
                if ($eqPos === false) {
                    continue;
                }
                $key = trim(substr($trimmedLine, 0, $eqPos));
                $rawVal = substr($trimmedLine, $eqPos + 1);
                if ($key !== '') {
                    $cached[$key] = mdash_parse_ini_value($rawVal, $key);
                }
            }
            break;
        }

        return $cached;
    }
}

if (!function_exists('mdash_env_value')) {
    function mdash_env_value(array $keys, string $default = ''): string
    {
        foreach ($keys as $key) {
            if (isset($_ENV[$key]) && (string)$_ENV[$key] !== '') {
                return (string)$_ENV[$key];
            }
            if (isset($_SERVER[$key]) && (string)$_SERVER[$key] !== '') {
                return (string)$_SERVER[$key];
            }
            $val = getenv($key);
            if ($val !== false && $val !== '') {
                return (string)$val;
            }
        }

        $dotenv = mdash_dotenv_map();
        foreach ($keys as $key) {
            if (isset($dotenv[$key]) && $dotenv[$key] !== '') {
                return (string)$dotenv[$key];
            }
        }

        return $default;
    }
}

if (!function_exists('mdash_parse_ini_value')) {
    /**
     * Parses INI/env scalar values without PHP parse_ini_file() failing or truncating
     * on unquoted special characters common in Hostinger DB passwords (e.g. ; ! $ & ^ ~ ( )).
     */
    function mdash_parse_ini_value(string $rawVal, string $key = ''): string
    {
        $val = ltrim($rawVal);
        if ($val === '') {
            return '';
        }

        $quote = $val[0];
        if ($quote === '"' || $quote === "'") {
            $len = strlen($val);
            $out = '';
            $escaped = false;
            for ($i = 1; $i < $len; $i++) {
                $ch = $val[$i];
                if ($escaped) {
                    $out .= $ch;
                    $escaped = false;
                    continue;
                }
                if ($quote === '"' && $ch === '\\') {
                    $escaped = true;
                    continue;
                }
                if ($ch === $quote) {
                    return $out;
                }
                $out .= $ch;
            }
            return rtrim($val);
        }

        $keyLower = strtolower(trim($key));
        if ($keyLower !== 'password' && $keyLower !== 'encryption_key') {
            if (preg_match('/^(.*?)\s+[;#].*$/', $val, $m)) {
                $val = $m[1];
            }
        }

        return rtrim($val);
    }
}

if (!function_exists('mdash_parse_ini_file_safe')) {
    function mdash_parse_ini_file_safe(string $path): array
    {
        $lines = @file($path, FILE_IGNORE_NEW_LINES);
        if (!is_array($lines)) {
            $parsed = @parse_ini_file($path, true, INI_SCANNER_RAW);
            return is_array($parsed) ? $parsed : [];
        }

        $result = [];
        $currentSection = null;

        foreach ($lines as $idx => $line) {
            if ($idx === 0) {
                $line = preg_replace('/^\xEF\xBB\xBF/', '', $line) ?? $line;
            }
            $trimmed = trim($line);
            if ($trimmed === '' || $trimmed[0] === ';' || $trimmed[0] === '#') {
                continue;
            }

            if ($trimmed[0] === '[' && preg_match('/^\[([^\]]+)\](?:\s*[;#].*)?$/', $trimmed, $secMatch)) {
                $currentSection = trim($secMatch[1]);
                if (!isset($result[$currentSection]) || !is_array($result[$currentSection])) {
                    $result[$currentSection] = [];
                }
                continue;
            }

            $eqPos = strpos($trimmed, '=');
            if ($eqPos === false) {
                continue;
            }

            $key = trim(substr($trimmed, 0, $eqPos));
            if ($key === '') {
                continue;
            }

            $rawVal = substr($trimmed, $eqPos + 1);
            $val = mdash_parse_ini_value($rawVal, $key);

            if ($currentSection !== null) {
                $result[$currentSection][$key] = $val;
            } else {
                $result[$key] = $val;
            }
        }

        return $result;
    }
}

if (!function_exists('mdash_find_php_config_file')) {
    function mdash_find_php_config_file(): ?string
    {
        $candidates = [];

        $explicitPath = defined('MDASH_PHP_CONFIG_PATH')
            ? (string)MDASH_PHP_CONFIG_PATH
            : mdash_env_value(['MDASH_PHP_CONFIG_PATH', 'MDASH_CONFIG_PATH'], '');
        if ($explicitPath !== '' && strtolower(pathinfo($explicitPath, PATHINFO_EXTENSION)) === 'php') {
            $candidates[] = $explicitPath;
        }

        $candidates[] = dirname(__DIR__, 2) . '/config.php';
        $candidates[] = dirname(__DIR__, 3) . '/config.php';
        $candidates[] = dirname(__DIR__, 4) . '/config.php';
        $candidates[] = dirname(__DIR__) . '/config.php';
        $candidates[] = dirname(__DIR__) . '/config/app.php';
        $candidates[] = dirname(__DIR__) . '/config/database.php';

        $docRoot = (string)($_SERVER['DOCUMENT_ROOT'] ?? '');
        if ($docRoot !== '') {
            $trimmed = rtrim($docRoot, '/\\');
            $candidates[] = dirname($trimmed) . '/config.php';
            $candidates[] = dirname($trimmed, 2) . '/config.php';
            $candidates[] = dirname($trimmed, 3) . '/config.php';
            $candidates[] = $trimmed . '/config.php';
        }

        $selfReal = @realpath(__FILE__) ?: __FILE__;
        foreach (array_unique($candidates) as $path) {
            if ($path === '') {
                continue;
            }
            $real = @realpath($path);
            $target = ($real !== false) ? $real : $path;
            if ($target === $selfReal) {
                continue;
            }
            if (mdash_file_is_readable($target)) {
                return $target;
            }
        }

        return null;
    }
}

if (!function_exists('mdash_find_config_file')) {
    function mdash_find_config_file(): ?string
    {
        $candidates = [];

        $explicitPath = defined('MDASH_CONFIG_PATH')
            ? (string)MDASH_CONFIG_PATH
            : mdash_env_value(['MDASH_CONFIG_PATH'], '');
        if ($explicitPath !== '' && strtolower(pathinfo($explicitPath, PATHINFO_EXTENSION)) !== 'php') {
            $candidates[] = $explicitPath;
        }

        $candidates[] = dirname(__DIR__, 2) . '/config.ini';
        $candidates[] = dirname(__DIR__, 3) . '/config.ini';
        $candidates[] = dirname(__DIR__, 4) . '/config.ini';
        $candidates[] = dirname(__DIR__) . '/config.ini';

        $docRoot = (string)($_SERVER['DOCUMENT_ROOT'] ?? '');
        if ($docRoot !== '') {
            $trimmed = rtrim($docRoot, '/\\');
            $candidates[] = dirname($trimmed) . '/config.ini';
            $candidates[] = dirname($trimmed, 2) . '/config.ini';
            $candidates[] = dirname($trimmed, 3) . '/config.ini';
            $candidates[] = $trimmed . '/config.ini';
        }

        foreach (array_unique($candidates) as $path) {
            if ($path === '') {
                continue;
            }
            $real = @realpath($path);
            if ($real !== false && mdash_file_is_readable($real)) {
                return $real;
            }
            if (mdash_file_is_readable($path)) {
                return $path;
            }
        }

        return null;
    }
}

if (!function_exists('mdash_normalize_encryption_key')) {
    function mdash_normalize_encryption_key(string $rawKey): string
    {
        $trimmed = trim($rawKey);
        if ($trimmed === '') {
            return '';
        }
        if (preg_match('/^[a-f0-9]{64}$/i', $trimmed)) {
            return strtolower($trimmed);
        }
        if (stripos($trimmed, 'base64:') === 0) {
            $decoded = base64_decode(substr($trimmed, 7), true);
            if ($decoded !== false && strlen($decoded) === 32) {
                return bin2hex($decoded);
            }
        }
        $decoded = base64_decode($trimmed, true);
        if ($decoded !== false && strlen($decoded) === 32) {
            return bin2hex($decoded);
        }
        return '';
    }
}

if (!function_exists('mdash_config')) {
    function mdash_config(): array
    {
        static $cached = null;
        if ($cached !== null) {
            return $cached;
        }

        $iniPath = mdash_find_config_file();
        $iniCfg = ($iniPath !== null) ? mdash_parse_ini_file_safe($iniPath) : [];

        $phpPath = mdash_find_php_config_file();
        $phpCfg = [];
        if ($phpPath !== null) {
            $loaded = require $phpPath;
            if (is_array($loaded)) {
                $phpCfg = $loaded;
            }
        }

        $merged = $iniCfg;
        foreach ($phpCfg as $k => $v) {
            if (is_array($v) && isset($merged[$k]) && is_array($merged[$k])) {
                $merged[$k] = array_merge($merged[$k], $v);
            } else {
                $merged[$k] = $v;
            }
        }

        // Normalize PHP-style 'db' section alongside INI-style 'database'
        $normalizeDbAliases = static function (array $section): array {
            if (!array_key_exists('username', $section) && array_key_exists('user', $section)) {
                $section['username'] = $section['user'];
            }
            if (!array_key_exists('password', $section) && array_key_exists('pass', $section)) {
                $section['password'] = $section['pass'];
            }
            if (!array_key_exists('name', $section)) {
                if (array_key_exists('database', $section)) {
                    $section['name'] = $section['database'];
                } elseif (array_key_exists('dbname', $section)) {
                    $section['name'] = $section['dbname'];
                }
            }
            return $section;
        };

        $iniDb = is_array($iniCfg['database'] ?? null) ? $normalizeDbAliases($iniCfg['database']) : [];
        if (is_array($iniCfg['db'] ?? null)) {
            $iniDb = array_merge($iniDb, $normalizeDbAliases($iniCfg['db']));
        }
        $phpDb = is_array($phpCfg['database'] ?? null) ? $normalizeDbAliases($phpCfg['database']) : [];
        if (is_array($phpCfg['db'] ?? null)) {
            $phpDb = array_merge($phpDb, $normalizeDbAliases($phpCfg['db']));
        }
        if ($iniDb !== [] || $phpDb !== []) {
            $merged['database'] = array_merge($iniDb, $phpDb);
        }

        // Normalize security.encryption_key (PHP config app_key/security takes precedence over INI)
        $phpExplicitKey = (string)($phpCfg['security']['encryption_key'] ?? $phpCfg['app_key'] ?? '');
        $normalizedPhpKey = mdash_normalize_encryption_key($phpExplicitKey);
        if ($normalizedPhpKey !== '') {
            $merged['security']['encryption_key'] = $normalizedPhpKey;
        } else {
            $existingKey = (string)($merged['security']['encryption_key'] ?? '');
            $normalizedExisting = mdash_normalize_encryption_key($existingKey);
            if ($normalizedExisting !== '') {
                $merged['security']['encryption_key'] = $normalizedExisting;
            } else {
                $fallbackRaw = (string)($merged['app_key'] ?? mdash_env_value(['MDASH_ENCRYPTION_KEY', 'ENCRYPTION_KEY', 'APP_KEY'], ''));
                $normalizedFallback = mdash_normalize_encryption_key($fallbackRaw);
                if ($normalizedFallback !== '') {
                    $merged['security']['encryption_key'] = $normalizedFallback;
                }
            }
        }

        $cached = $merged;
        return $cached;
    }
}

if (!function_exists('mdash_app_config')) {
    function mdash_app_config(): array
    {
        $cfg = mdash_config();
        return [
            'env' => (string)($cfg['app_env'] ?? mdash_env_value(['APP_ENV'], 'production')),
            'url' => (string)($cfg['app_url'] ?? mdash_env_value(['APP_URL'], '')),
            'key' => (string)($cfg['app_key'] ?? mdash_env_value(['APP_KEY'], '')),
        ];
    }
}

if (!function_exists('mdash_cors_config')) {
    function mdash_cors_config(): array
    {
        $cfg = mdash_config();
        $rawAllowed = $cfg['cors']['allowed_origin']
            ?? $cfg['cors']['allowed_origins']
            ?? mdash_env_value(['CORS_ORIGIN'], '');

        $origins = [];
        if (is_array($rawAllowed)) {
            $origins = $rawAllowed;
        } elseif (is_string($rawAllowed) && trim($rawAllowed) !== '') {
            $origins = explode(',', $rawAllowed);
        }

        $clean = [];
        foreach ($origins as $origin) {
            $val = trim((string)$origin);
            if ($val !== '') {
                $clean[] = $val;
            }
        }

        return [
            'allowed_origin'  => $clean[0] ?? '',
            'allowed_origins' => $clean,
        ];
    }
}

if (!function_exists('mdash_parse_db_host_port')) {
    function mdash_parse_db_host_port(string $rawHost, ?int $explicitPort = null, string $explicitSocket = ''): array
    {
        $host = trim($rawHost);
        $port = ($explicitPort !== null && $explicitPort > 0) ? $explicitPort : null;
        $socket = trim($explicitSocket);

        if ($host === '') {
            $host = 'localhost';
        }

        if (preg_match('/^localhost:(\/.+)$/i', $host, $m)) {
            $host = 'localhost';
            if ($socket === '') {
                $socket = $m[1];
            }
        } elseif (preg_match('/^\[([^\]]+)\]:(\d+)$/', $host, $m)) {
            $host = $m[1];
            if ($port === null) {
                $port = (int)$m[2];
            }
        } elseif (preg_match('/^([^:]+):(\d+)$/', $host, $m)) {
            $host = trim($m[1]);
            if ($port === null) {
                $port = (int)$m[2];
            }
        }

        return [
            'host'   => $host,
            'port'   => ($port !== null && $port > 0) ? $port : null,
            'socket' => $socket,
        ];
    }
}

if (!function_exists('mdash_db_config')) {
    function mdash_db_config(): array
    {
        $cfg = mdash_config();
        $db = is_array($cfg['database'] ?? null) ? $cfg['database'] : [];

        $rawHost = (string)($db['host'] ?? '');
        if ($rawHost === '') {
            $rawHost = mdash_env_value(['MDASH_DB_HOST', 'DB_HOST', 'MYSQL_HOST'], 'localhost');
        }

        $rawPort = $db['port'] ?? mdash_env_value(['MDASH_DB_PORT', 'DB_PORT', 'MYSQL_PORT'], '');
        $explicitPort = is_numeric($rawPort) && (int)$rawPort > 0 ? (int)$rawPort : null;

        $rawSocket = (string)($db['socket'] ?? '');
        if ($rawSocket === '') {
            $rawSocket = mdash_env_value(['MDASH_DB_SOCKET', 'DB_SOCKET', 'MYSQL_SOCKET'], '');
        }

        $username = (string)($db['username'] ?? $db['user'] ?? '');
        if ($username === '') {
            $username = mdash_env_value(['MDASH_DB_USER', 'DB_USER', 'DB_USERNAME', 'MYSQL_USER'], '');
        }

        $password = array_key_exists('password', $db)
            ? (string)$db['password']
            : (array_key_exists('pass', $db)
                ? (string)$db['pass']
                : mdash_env_value(['MDASH_DB_PASS', 'DB_PASS', 'DB_PASSWORD', 'MYSQL_PASSWORD'], ''));

        $name = (string)($db['name'] ?? $db['database'] ?? '');
        if ($name === '') {
            $name = mdash_env_value(['MDASH_DB_NAME', 'DB_NAME', 'DB_DATABASE', 'MYSQL_DATABASE'], '');
        }

        $charset = (string)($db['charset'] ?? '');
        if ($charset === '') {
            $charset = mdash_env_value(['MDASH_DB_CHARSET', 'DB_CHARSET'], 'utf8mb4');
        }

        $endpoint = mdash_parse_db_host_port($rawHost, $explicitPort, $rawSocket);

        return [
            'host'     => $endpoint['host'],
            'port'     => $endpoint['port'],
            'socket'   => $endpoint['socket'],
            'username' => trim($username),
            'password' => $password,
            'name'     => trim($name),
            'charset'  => trim($charset) !== '' ? trim($charset) : 'utf8mb4',
        ];
    }
}

if (!function_exists('mdash_email_config')) {
    function mdash_email_config(): array
    {
        $cfg = mdash_config();
        $email = is_array($cfg['email'] ?? null) ? $cfg['email'] : [];

        $adminEmail = (string)($email['admin_email'] ?? '');
        if ($adminEmail === '') {
            $adminEmail = mdash_env_value(['MDASH_ADMIN_EMAIL', 'ADMIN_EMAIL'], '');
        }
        $username = (string)($email['username'] ?? '');
        if ($username === '') {
            $username = mdash_env_value(['MDASH_SMTP_USER', 'SMTP_USERNAME', 'MAIL_USERNAME'], '');
        }
        $password = array_key_exists('password', $email)
            ? (string)$email['password']
            : mdash_env_value(['MDASH_SMTP_PASS', 'SMTP_PASSWORD', 'MAIL_PASSWORD'], '');
        $host = (string)($email['host'] ?? '');
        if ($host === '') {
            $host = mdash_env_value(['MDASH_SMTP_HOST', 'SMTP_HOST', 'MAIL_HOST'], 'smtp.gmail.com');
        }
        $port = (int)($email['port'] ?? mdash_env_value(['MDASH_SMTP_PORT', 'SMTP_PORT', 'MAIL_PORT'], '587'));

        return [
            'admin_email' => $adminEmail,
            'username'    => $username,
            'password'    => $password,
            'host'        => $host,
            'port'        => $port > 0 ? $port : 587,
        ];
    }
}

if (!function_exists('mdash_maps_config')) {
    function mdash_maps_config(): array
    {
        $cfg = mdash_config();
        $geo = is_array($cfg['geoapify'] ?? null) ? $cfg['geoapify'] : [];
        $gm = is_array($cfg['google_maps'] ?? null) ? $cfg['google_maps'] : [];
        $maps = is_array($cfg['maps'] ?? null) ? $cfg['maps'] : [];

        $geoKey = trim((string)(
            $geo['api_key']
            ?? $cfg['geoapify_api_key']
            ?? mdash_env_value(['MDASH_GEOAPIFY_API_KEY', 'GEOAPIFY_API_KEY', 'VITE_GEOAPIFY_API_KEY'], '')
        ));

        $googleKey = trim((string)(
            $gm['api_key']
            ?? $cfg['google_maps_api_key']
            ?? mdash_env_value(['MDASH_GOOGLE_MAPS_API_KEY', 'GOOGLE_MAPS_API_KEY', 'VITE_GOOGLE_MAPS_API_KEY'], '')
        ));

        $explicitProvider = strtolower(trim((string)(
            $maps['provider']
            ?? $cfg['maps_provider']
            ?? mdash_env_value(['MDASH_MAPS_PROVIDER', 'MAPS_PROVIDER'], '')
        )));

        if (!in_array($explicitProvider, ['geoapify', 'google'], true)) {
            $explicitProvider = ($geoKey !== '' || $googleKey === '') ? 'geoapify' : 'google';
        }

        $activeKey = $explicitProvider === 'google' ? $googleKey : $geoKey;

        return [
            'provider'            => $explicitProvider,
            'api_key'             => $activeKey,
            'geoapify_api_key'    => $geoKey,
            'google_maps_api_key' => $googleKey,
        ];
    }
}

if (!function_exists('mdash_google_maps_config')) {
    function mdash_google_maps_config(): array
    {
        $cfg = mdash_maps_config();
        return [
            'api_key' => $cfg['google_maps_api_key'],
        ];
    }
}

if (!function_exists('mdash_card_validator_config')) {
    function mdash_card_validator_config(): array
    {
        $cfg = mdash_config();
        $cv = is_array($cfg['card_validator'] ?? null) ? $cfg['card_validator'] : [];
        $apv = is_array($cfg['apiverve'] ?? null) ? $cfg['apiverve'] : [];

        $apiKey = trim((string)(
            $cv['api_key']
            ?? $apv['api_key']
            ?? $cfg['card_validator_api_key']
            ?? $cfg['apiverve_api_key']
            ?? mdash_env_value(['MDASH_CARD_VALIDATOR_API_KEY', 'CARD_VALIDATOR_API_KEY', 'APIVERVE_API_KEY'], '')
        ));

        $endpoint = trim((string)(
            $cv['endpoint']
            ?? $apv['endpoint']
            ?? $cfg['card_validator_endpoint']
            ?? mdash_env_value(['MDASH_CARD_VALIDATOR_ENDPOINT', 'CARD_VALIDATOR_ENDPOINT'], '')
        ));

        return [
            'api_key'  => $apiKey,
            'endpoint' => $endpoint !== '' ? $endpoint : 'https://api.apiverve.com/v1/cardvalidator',
        ];
    }
}
