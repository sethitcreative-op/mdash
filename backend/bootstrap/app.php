<?php
/**
 * Pure PHP Application Bootstrap & PSR-Style Class Autoloader
 */

if (!defined('MDASH_ROOT')) {
    define('MDASH_ROOT', dirname(__DIR__, 2));
}
if (!defined('MDASH_BACKEND_ROOT')) {
    define('MDASH_BACKEND_ROOT', dirname(__DIR__));
}
if (!defined('MDASH_PUBLIC_ROOT')) {
    $resolvedPublicRoot = null;
    $docRoot = rtrim((string)($_SERVER['DOCUMENT_ROOT'] ?? ''), '/\\');
    if ($docRoot !== '' && @is_dir($docRoot) && (@is_file($docRoot . DIRECTORY_SEPARATOR . 'login.php') || @is_dir($docRoot . DIRECTORY_SEPARATOR . 'table_settings'))) {
        $resolvedPublicRoot = $docRoot;
    } elseif (@is_dir(MDASH_ROOT . DIRECTORY_SEPARATOR . 'public')) {
        $resolvedPublicRoot = MDASH_ROOT . DIRECTORY_SEPARATOR . 'public';
    } elseif (@is_dir(MDASH_ROOT . DIRECTORY_SEPARATOR . 'public_html')) {
        $resolvedPublicRoot = MDASH_ROOT . DIRECTORY_SEPARATOR . 'public_html';
    } else {
        $resolvedPublicRoot = MDASH_ROOT . DIRECTORY_SEPARATOR . 'public';
    }
    define('MDASH_PUBLIC_ROOT', $resolvedPublicRoot);
}
if (!defined('MDASH_STORAGE_ROOT')) {
    define('MDASH_STORAGE_ROOT', MDASH_BACKEND_ROOT . DIRECTORY_SEPARATOR . 'storage');
}
if (!defined('MDASH_VENDOR_AUTOLOAD')) {
    define('MDASH_VENDOR_AUTOLOAD', MDASH_BACKEND_ROOT . DIRECTORY_SEPARATOR . 'vendor' . DIRECTORY_SEPARATOR . 'autoload.php');
}

require_once __DIR__ . '/config.php';

if (!function_exists('mdash_is_api_request')) {
    function mdash_is_api_request(): bool
    {
        if (PHP_SAPI === 'cli') {
            return false;
        }
        $uriPath = (string)parse_url((string)($_SERVER['REQUEST_URI'] ?? ''), PHP_URL_PATH);
        $accept = strtolower((string)($_SERVER['HTTP_ACCEPT'] ?? ''));
        $isAjax = strtolower((string)($_SERVER['HTTP_X_REQUESTED_WITH'] ?? '')) === 'xmlhttprequest';
        return $isAjax
            || strpos($accept, 'application/json') !== false
            || preg_match('#^/api(/|$)#i', $uriPath) === 1;
    }
}

if (!function_exists('mdash_bootstrap_api_error_handling')) {
    function mdash_bootstrap_api_error_handling(): void
    {
        static $initialized = false;
        if ($initialized || PHP_SAPI === 'cli') {
            return;
        }
        $initialized = true;

        // Suppress PHP warnings/errors from leaking paths or stack details in HTTP responses.
        @ini_set('display_errors', '0');
        @ini_set('html_errors', '0');
        if (!headers_sent()) {
            @header_remove('X-Powered-By');
        }

        if (!mdash_is_api_request()) {
            return;
        }

        $uriPath = (string)parse_url((string)($_SERVER['REQUEST_URI'] ?? ''), PHP_URL_PATH);
        $isApiPath = preg_match('#^/api(/|$)#i', $uriPath) === 1;
        if ($isApiPath && ob_get_level() === 0) {
            ob_start();
        }

        register_shutdown_function(static function () use ($isApiPath): void {
            $err = error_get_last();
            $fatalTypes = [E_ERROR, E_PARSE, E_CORE_ERROR, E_COMPILE_ERROR, E_USER_ERROR, E_RECOVERABLE_ERROR];
            if ($err === null || !in_array($err['type'], $fatalTypes, true)) {
                return;
            }

            error_log(sprintf(
                'MDash API fatal error [%d]: %s in %s:%d',
                $err['type'],
                $err['message'] ?? '',
                $err['file'] ?? '',
                $err['line'] ?? 0
            ));

            while (ob_get_level() > 0) {
                @ob_end_clean();
            }

            if (!headers_sent()) {
                http_response_code(500);
                header('Content-Type: application/json; charset=UTF-8');
            }

            if ($isApiPath || !headers_sent()) {
                echo json_encode([
                    'success' => false,
                    'status'  => 'error',
                    'message' => 'A server error occurred while processing the request.',
                ], JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
            }
        });
    }
}

mdash_bootstrap_api_error_handling();

if (!function_exists('mdash_apply_cors')) {
    function mdash_apply_cors(): void
    {
        if (PHP_SAPI === 'cli' || headers_sent()) {
            return;
        }
        $origin = trim((string)($_SERVER['HTTP_ORIGIN'] ?? ''));
        if ($origin === '') {
            return;
        }
        $cors = mdash_cors_config();
        $allowedList = $cors['allowed_origins'] ?? [];
        if (empty($allowedList)) {
            return;
        }
        $normOrigin = rtrim(strtolower($origin), '/');
        $matched = false;
        $matchedWildcard = false;
        foreach ($allowedList as $allowed) {
            if ($allowed === '*') {
                $matched = true;
                $matchedWildcard = true;
                break;
            }
            if ($normOrigin === rtrim(strtolower($allowed), '/')) {
                $matched = true;
                break;
            }
        }
        if ($matched) {
            if ($matchedWildcard) {
                header('Access-Control-Allow-Origin: *');
            } else {
                header('Access-Control-Allow-Origin: ' . $origin);
                header('Vary: Origin');
                header('Access-Control-Allow-Credentials: true');
            }
            header('Access-Control-Allow-Methods: GET, POST, OPTIONS');
            header('Access-Control-Allow-Headers: Content-Type, X-CSRF-TOKEN, X-Requested-With');
            if (strtoupper((string)($_SERVER['REQUEST_METHOD'] ?? 'GET')) === 'OPTIONS') {
                http_response_code(204);
                exit;
            }
        }
    }
}

mdash_apply_cors();

if (!function_exists('mdash_load_vendor_autoload')) {
    function mdash_load_vendor_autoload(): bool
    {
        static $attempted = false;
        static $loaded = false;
        if ($attempted) {
            return $loaded;
        }
        $attempted = true;

        if (!@is_file(MDASH_VENDOR_AUTOLOAD)) {
            return false;
        }

        $vendorFilesIndex = MDASH_BACKEND_ROOT . DIRECTORY_SEPARATOR . 'vendor' . DIRECTORY_SEPARATOR . 'composer' . DIRECTORY_SEPARATOR . 'autoload_files.php';
        if (@is_file($vendorFilesIndex)) {
            $requiredVendorFiles = @require $vendorFilesIndex;
            if (is_array($requiredVendorFiles)) {
                foreach ($requiredVendorFiles as $vendorFile) {
                    if (!is_string($vendorFile) || !@is_file($vendorFile)) {
                        error_log('WARNING: Composer vendor packages are incomplete in ' . MDASH_BACKEND_ROOT . '/vendor; run composer install in backend/ for PDF/SMTP features.');
                        return false;
                    }
                }
            }
        }

        require_once MDASH_VENDOR_AUTOLOAD;
        $loaded = true;
        return true;
    }
}

mdash_load_vendor_autoload();

spl_autoload_register(static function (string $class): void {
    $prefix = 'Mdash\\';
    if (strpos($class, $prefix) !== 0) {
        return;
    }

    $relative = substr($class, strlen($prefix));
    $parts = explode('\\', $relative);
    if (count($parts) < 2) {
        return;
    }

    $namespaceMap = [
        'Database'    => MDASH_BACKEND_ROOT . DIRECTORY_SEPARATOR . 'database',
        'Access'      => MDASH_BACKEND_ROOT . DIRECTORY_SEPARATOR . 'access',
        'Services'    => MDASH_BACKEND_ROOT . DIRECTORY_SEPARATOR . 'services',
        'Controllers' => MDASH_BACKEND_ROOT . DIRECTORY_SEPARATOR . 'controllers',
    ];

    $top = array_shift($parts);
    if (!isset($namespaceMap[$top])) {
        return;
    }

    // Sub-namespaces map to lowercase directories (e.g. Mdash\Access\Roles\AdminAccess -> access/roles/AdminAccess.php)
    $classFile = array_pop($parts) . '.php';
    $subDirs = array_map('strtolower', $parts);
    $path = $namespaceMap[$top];
    if (!empty($subDirs)) {
        $path .= DIRECTORY_SEPARATOR . implode(DIRECTORY_SEPARATOR, $subDirs);
    }
    $fullPath = $path . DIRECTORY_SEPARATOR . $classFile;

    if (is_file($fullPath)) {
        require_once $fullPath;
    }
});

if (!function_exists('require_role')) {
    function require_role(array $allowed_roles, bool $force_json = false): void
    {
        \Mdash\Access\RoleGuard::requireRole($allowed_roles, $force_json);
    }
}

if (!function_exists('mdash_storage_path')) {
    function mdash_storage_path(string $subDir = ''): string
    {
        $clean = trim(str_replace(['..', '\\'], ['', '/'], $subDir), '/');
        $path = $clean === ''
            ? MDASH_STORAGE_ROOT
            : MDASH_STORAGE_ROOT . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $clean);
        if (!is_dir($path)) {
            @mkdir($path, 0755, true);
        }
        return $path;
    }
}
