<?php

namespace Mdash\Controllers;

/**
 * Pure-PHP Base Controller
 */
class BaseController
{
    public static function jsonRaw(array $payload, int $status = 200): void
    {
        while (ob_get_level() > 0) {
            @ob_end_clean();
        }
        $json = json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
        if ($json === false) {
            error_log('BaseController::jsonRaw json_encode failed: ' . json_last_error_msg());
            $status = 500;
            $json = json_encode([
                'success' => false,
                'status'  => 'error',
                'message' => 'Failed to encode server response.',
            ]);
        }
        http_response_code($status);
        if (!headers_sent()) {
            header('Content-Type: application/json; charset=UTF-8');
        }
        echo $json;
        exit;
    }

    public static function jsonSuccess($data = null, string $message = '', int $status = 200): void
    {
        $payload = ['success' => true];
        if ($message !== '') {
            $payload['message'] = $message;
        }
        if ($data !== null) {
            $payload['data'] = $data;
        }
        self::jsonRaw($payload, $status);
    }

    public static function jsonError(string $message, int $status = 400, array $extra = []): void
    {
        self::jsonRaw(array_merge([
            'success' => false,
            'status'  => 'error',
            'message' => $message,
        ], $extra), $status);
    }

    public static function readJsonOrPost(): array
    {
        $contentType = strtolower((string)($_SERVER['CONTENT_TYPE'] ?? ''));
        if (strpos($contentType, 'application/json') !== false) {
            $raw = file_get_contents('php://input');
            if (is_string($raw) && trim($raw) !== '') {
                $decoded = json_decode($raw, true);
                if (is_array($decoded)) {
                    return array_merge($_POST, $decoded);
                }
            }
        }
        return $_POST;
    }

    public static function requirePost(): void
    {
        if (strtoupper((string)($_SERVER['REQUEST_METHOD'] ?? 'GET')) !== 'POST') {
            self::jsonError('Invalid request method.', 405);
        }
    }
}
