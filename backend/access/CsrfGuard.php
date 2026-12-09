<?php
/**
 * CSRF Token Protection
 */

require_once __DIR__ . '/SessionBootstrap.php';
mdash_start_session();

if (!function_exists('csrf_token')) {
    function csrf_token(): string
    {
        if (empty($_SESSION['csrf_token']) || !is_string($_SESSION['csrf_token'])) {
            $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
        }
        return $_SESSION['csrf_token'];
    }
}

if (!function_exists('csrf_input')) {
    function csrf_input(): string
    {
        return '<input type="hidden" name="csrf_token" value="' . htmlspecialchars(csrf_token(), ENT_QUOTES, 'UTF-8') . '">';
    }
}

if (!function_exists('csrf_meta_tag')) {
    function csrf_meta_tag(): string
    {
        return '<meta name="csrf-token" content="' . htmlspecialchars(csrf_token(), ENT_QUOTES, 'UTF-8') . '">';
    }
}

if (!function_exists('verify_csrf_token')) {
    function verify_csrf_token(): void
    {
        $method = strtoupper((string)($_SERVER['REQUEST_METHOD'] ?? 'GET'));
        if (!in_array($method, ['POST', 'PUT', 'PATCH', 'DELETE'], true)) {
            return;
        }

        $submitted = '';
        if (isset($_POST['csrf_token']) && is_string($_POST['csrf_token'])) {
            $submitted = trim($_POST['csrf_token']);
        } elseif (!empty($_SERVER['HTTP_X_CSRF_TOKEN']) && is_string($_SERVER['HTTP_X_CSRF_TOKEN'])) {
            $submitted = trim($_SERVER['HTTP_X_CSRF_TOKEN']);
        } else {
            $contentType = strtolower((string)($_SERVER['CONTENT_TYPE'] ?? ''));
            if (strpos($contentType, 'application/json') !== false) {
                $rawBody = file_get_contents('php://input');
                if (is_string($rawBody) && $rawBody !== '') {
                    $decoded = json_decode($rawBody, true);
                    if (is_array($decoded) && isset($decoded['csrf_token']) && is_string($decoded['csrf_token'])) {
                        $submitted = trim($decoded['csrf_token']);
                    }
                }
            }
        }

        $stored = isset($_SESSION['csrf_token']) && is_string($_SESSION['csrf_token'])
            ? $_SESSION['csrf_token']
            : '';

        if ($submitted === '' || $stored === '' || !hash_equals($stored, $submitted)) {
            while (ob_get_level() > 0) {
                @ob_end_clean();
            }
            http_response_code(403);
            if (!headers_sent()) {
                header('Content-Type: application/json; charset=UTF-8');
            }
            echo json_encode([
                'success' => false,
                'status'  => 'error',
                'message' => 'Invalid security token. Please refresh the page and try again.',
            ], JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
            exit;
        }
    }
}
