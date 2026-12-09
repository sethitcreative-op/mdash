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
        foreach ($allowedList as $allowed) {
            if ($allowed === '*' || $normOrigin === rtrim(strtolower($allowed), '/')) {
                $matched = true;
                break;
            }
        }
        if ($matched) {
            header('Access-Control-Allow-Origin: ' . $origin);
            header('Vary: Origin');
            header('Access-Control-Allow-Credentials: true');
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
