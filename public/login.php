<?php
$method = strtoupper((string)($_SERVER['REQUEST_METHOD'] ?? 'GET'));
if ($method === 'GET' || $method === 'HEAD') {
    header('Location: /login', true, 302);
    exit;
}

require_once (is_file(__DIR__ . '/backend/bootstrap/app.php') ? __DIR__ . '/backend/bootstrap/app.php' : dirname(__DIR__) . '/backend/bootstrap/app.php');
\Mdash\Controllers\AuthController::handleLogin();
