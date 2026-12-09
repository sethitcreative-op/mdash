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
    define('MDASH_PUBLIC_ROOT', MDASH_ROOT . DIRECTORY_SEPARATOR . 'public');
}
if (!defined('MDASH_STORAGE_ROOT')) {
    define('MDASH_STORAGE_ROOT', MDASH_BACKEND_ROOT . DIRECTORY_SEPARATOR . 'storage');
}
if (!defined('MDASH_VENDOR_AUTOLOAD')) {
    define('MDASH_VENDOR_AUTOLOAD', MDASH_BACKEND_ROOT . DIRECTORY_SEPARATOR . 'vendor' . DIRECTORY_SEPARATOR . 'autoload.php');
}

require_once __DIR__ . '/config.php';

if (is_file(MDASH_VENDOR_AUTOLOAD)) {
    require_once MDASH_VENDOR_AUTOLOAD;
}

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
