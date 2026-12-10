<?php

namespace Mdash\Access {
    /**
     * Pure-PHP Role-Based Access Guard & Role Portal Mapping
     */
    class RoleGuard
    {
        public static function portalPrefixForRole(string $role): string
        {
            switch (strtoupper(trim($role))) {
                case 'ADMIN':
                    return '/access/admin';
                case 'ACCOUNTING':
                    return '/access/receivable';
                case 'EMPLOYEE':
                default:
                    return '/access/operations';
            }
        }

        public static function requireRole(array $allowedRoles, bool $forceJson = false): void
        {
            $userType = strtoupper(trim((string)($_SESSION['user_type'] ?? '')));
            $normalizedAllowed = array_map(static fn($r) => strtoupper(trim((string)$r)), $allowedRoles);

            if ($userType === '' || !in_array($userType, $normalizedAllowed, true)) {
                $accept = (string)($_SERVER['HTTP_ACCEPT'] ?? '');
                $requestUri = (string)($_SERVER['REQUEST_URI'] ?? '');
                $isAjax = strtolower((string)($_SERVER['HTTP_X_REQUESTED_WITH'] ?? '')) === 'xmlhttprequest';

                $expectsJson = $forceJson
                    || $isAjax
                    || stripos($accept, 'application/json') !== false
                    || stripos($requestUri, '/api/') !== false
                    || stripos($requestUri, '/table_settings/') !== false
                    || stripos($requestUri, '/access/') !== false;

                http_response_code(403);
                if ($expectsJson) {
                    while (ob_get_level() > 0) {
                        @ob_end_clean();
                    }
                    if (!headers_sent()) {
                        header('Content-Type: application/json; charset=UTF-8');
                    }
                    echo json_encode([
                        'success' => false,
                        'message' => 'Access denied.',
                    ], JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
                    exit;
                }

                exit('Access denied.');
            }
        }
    }
}

namespace {
    if (!function_exists('require_role')) {
        function require_role(array $allowed_roles, bool $force_json = false): void
        {
            \Mdash\Access\RoleGuard::requireRole($allowed_roles, $force_json);
        }
    }
}
