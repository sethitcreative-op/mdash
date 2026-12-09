<?php
/**
 * Compatibility Database Connection Wrapper
 * Exposes $conn (mysqli) for procedural/legacy callers while using Connection::getConnection().
 */

require_once dirname(__DIR__) . '/bootstrap/app.php';

try {
    $conn = \Mdash\Database\Connection::getConnection();
} catch (\Throwable $e) {
    http_response_code(500);
    if (!headers_sent()) {
        header('Content-Type: application/json');
    }
    die(json_encode([
        'success' => false,
        'status'  => 'error',
        'error'   => $e->getMessage(),
        'message' => $e->getMessage(),
    ]));
}
