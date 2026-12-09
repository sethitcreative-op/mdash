<?php
$spaEntry = __DIR__ . '/app/index.html';
if (is_file($spaEntry)) {
    if (!headers_sent()) {
        header('Content-Type: text/html; charset=UTF-8');
        header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
    }
    readfile($spaEntry);
    exit;
}

http_response_code(503);
echo 'React application build not found. Run npm run build inside frontend/.';
