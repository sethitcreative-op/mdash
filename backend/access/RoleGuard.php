<?php

namespace Mdash\Access {
    /**
     * Pure-PHP Role-Based Access Guard & Role Portal Mapping
     */
    class RoleGuard
    {
        public const ALL_ROLES = ['ADMIN', 'ACCOUNTING', 'ADMIN_SALES', 'EMPLOYEE'];
        public const SALES_VERIFIERS = ['ADMIN', 'ADMIN_SALES'];
        public const QUOTE_MANAGERS = ['ADMIN', 'ACCOUNTING', 'ADMIN_SALES', 'EMPLOYEE'];
        public const INVOICE_MANAGERS = ['ADMIN', 'ACCOUNTING', 'ADMIN_SALES'];
        public const PURCHASING_MANAGERS = ['ADMIN', 'ACCOUNTING', 'ADMIN_SALES'];
        public const ACCOUNTING_MANAGERS = ['ADMIN', 'ACCOUNTING'];
        public const INVOICE_PAYMENT_VERIFIERS = ['ADMIN', 'ACCOUNTING'];
        public const CREDIT_MEMO_DELETERS = ['ADMIN', 'ACCOUNTING', 'ADMIN_SALES'];
        public const INVENTORY_MANAGERS = ['ADMIN', 'ACCOUNTING'];

        public static function canVerifyInvoicePayment(): bool
        {
            return self::hasRole(self::INVOICE_PAYMENT_VERIFIERS);
        }

        public static function currentRole(): string
        {
            return strtoupper(trim((string)($_SESSION['user_type'] ?? '')));
        }

        public static function hasRole(array $roles): bool
        {
            $userType = self::currentRole();
            if ($userType === '') {
                return false;
            }
            $normalized = array_map(static fn($r) => strtoupper(trim((string)$r)), $roles);
            return in_array($userType, $normalized, true);
        }

        public static function portalPrefixForRole(string $role): string
        {
            switch (strtoupper(trim($role))) {
                case 'ADMIN':
                    return '/access/admin';
                case 'ACCOUNTING':
                    return '/access/receivable';
                case 'ADMIN_SALES':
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
