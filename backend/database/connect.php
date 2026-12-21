<?php
/**
 * Compatibility Database Connection Wrapper
 * Exposes $conn (mysqli) for procedural/legacy callers while using Connection::getConnection().
 */

require_once dirname(__DIR__) . '/bootstrap/app.php';

try {
    $conn = \Mdash\Database\Connection::getConnection();
} catch (\Throwable $e) {
    while (ob_get_level() > 0) {
        @ob_end_clean();
    }
    http_response_code(500);
    if (!headers_sent()) {
        header('Content-Type: application/json; charset=UTF-8');
    }
    error_log('Legacy connect.php DB failure: ' . $e->getMessage());
    die(json_encode([
        'success' => false,
        'status'  => 'error',
        'error'   => 'Database connection error.',
        'message' => 'Database connection error.',
    ], JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE));
}
