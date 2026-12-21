<?php
/**
 * Shared Session Bootstrap, Secure Cookie Policy & DB-Backed Rate Limiter
 */

if (!function_exists('mdash_is_local_http')) {
    function mdash_is_local_http(): bool
    {
        $host = strtolower((string)($_SERVER['HTTP_HOST'] ?? ''));
        $hostNoPort = preg_replace('/:\d+$/', '', $host);
        $isLocalHost = in_array($hostNoPort, ['localhost', '127.0.0.1', '::1', '[::1]'], true);
        if (!$isLocalHost) {
            return false;
        }
        $httpsOn = (!empty($_SERVER['HTTPS']) && strtolower((string)$_SERVER['HTTPS']) !== 'off')
            || (isset($_SERVER['SERVER_PORT']) && (int)$_SERVER['SERVER_PORT'] === 443)
            || (strtolower((string)($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '')) === 'https');
        return !$httpsOn;
    }
}

if (!function_exists('mdash_cookie_params')) {
    function mdash_cookie_params(): array
    {
        return [
            'lifetime' => 0,
            'path'     => '/',
            'domain'   => '',
            'secure'   => !mdash_is_local_http(),
            'httponly' => true,
            'samesite' => 'Strict',
        ];
    }
}

if (!function_exists('mdash_start_session')) {
    function mdash_start_session(): void
    {
        if (session_status() === PHP_SESSION_NONE) {
            @ini_set('session.gc_maxlifetime', '86400');
            @ini_set('session.cookie_lifetime', '0');
            @ini_set('session.use_strict_mode', '1');
            @ini_set('session.use_only_cookies', '1');

            $params = mdash_cookie_params();
            @ini_set('session.cookie_httponly', '1');
            @ini_set('session.cookie_secure', $params['secure'] ? '1' : '0');
            @ini_set('session.cookie_samesite', $params['samesite']);

            if (!headers_sent()) {
                session_set_cookie_params($params);
            }
            @session_start();
        }
    }
}

if (!function_exists('mdash_destroy_session')) {
    function mdash_destroy_session(): void
    {
        if (session_status() === PHP_SESSION_NONE) {
            mdash_start_session();
        }

        $_SESSION = [];

        if (ini_get('session.use_cookies')) {
            $cookieName = session_name();
            $current = session_get_cookie_params();
            $secure = !mdash_is_local_http();
            $options = [
                'expires'  => time() - 42000,
                'path'     => $current['path'] ?: '/',
                'domain'   => $current['domain'] ?: '',
                'secure'   => $secure,
                'httponly' => true,
                'samesite' => 'Strict',
            ];
            if (!headers_sent()) {
                setcookie($cookieName, '', $options);
            }
        }

        if (session_status() === PHP_SESSION_ACTIVE) {
            session_destroy();
        }
    }
}

if (!function_exists('mdash_ip_in_cidr')) {
    function mdash_ip_in_cidr(string $ip, string $cidr): bool
    {
        if (strpos($cidr, '/') === false) {
            return $ip === $cidr;
        }
        [$subnet, $bitsStr] = explode('/', $cidr, 2);
        $bits = (int)$bitsStr;
        $ipBin = @inet_pton($ip);
        $subBin = @inet_pton($subnet);
        if ($ipBin === false || $subBin === false || strlen($ipBin) !== strlen($subBin)) {
            return false;
        }
        $maxBits = strlen($ipBin) * 8;
        if ($bits < 0 || $bits > $maxBits) {
            return false;
        }
        $bytes = intdiv($bits, 8);
        $rem = $bits % 8;
        if ($bytes > 0 && substr($ipBin, 0, $bytes) !== substr($subBin, 0, $bytes)) {
            return false;
        }
        if ($rem > 0) {
            $mask = (0xFF << (8 - $rem)) & 0xFF;
            if ((ord($ipBin[$bytes]) & $mask) !== (ord($subBin[$bytes]) & $mask)) {
                return false;
            }
        }
        return true;
    }
}

if (!function_exists('mdash_is_trusted_cloudflare_proxy')) {
    function mdash_is_trusted_cloudflare_proxy(string $remoteAddr): bool
    {
        if ($remoteAddr === '' || !filter_var($remoteAddr, FILTER_VALIDATE_IP)) {
            return false;
        }
        // Standard published Cloudflare edge CIDR ranges (only trust CF-Connecting-IP from verified Cloudflare origins)
        $cfCidrs = [
            '173.245.48.0/20', '103.21.244.0/22', '103.22.200.0/22', '103.31.4.0/22',
            '141.101.64.0/18', '108.162.192.0/18', '190.93.240.0/20', '188.114.96.0/20',
            '197.234.240.0/22', '198.41.128.0/17', '162.158.0.0/15', '104.16.0.0/13',
            '104.24.0.0/14', '172.64.0.0/13', '131.0.72.0/22',
            '2400:cb00::/32', '2606:4700::/32', '2803:f800::/32', '2405:b500::/32',
            '2405:8100::/32', '2a06:98c0::/29', '2c0f:f248::/32',
        ];
        foreach ($cfCidrs as $cidr) {
            if (mdash_ip_in_cidr($remoteAddr, $cidr)) {
                return true;
            }
        }
        return false;
    }
}

if (!function_exists('mdash_get_client_ip')) {
    function mdash_get_client_ip(): string
    {
        $remoteAddr = trim((string)($_SERVER['REMOTE_ADDR'] ?? ''));
        $cfIp = trim((string)($_SERVER['HTTP_CF_CONNECTING_IP'] ?? ''));
        if ($cfIp !== '' && filter_var($cfIp, FILTER_VALIDATE_IP) && mdash_is_trusted_cloudflare_proxy($remoteAddr)) {
            return $cfIp;
        }
        if ($remoteAddr !== '' && filter_var($remoteAddr, FILTER_VALIDATE_IP)) {
            return $remoteAddr;
        }
        return '0.0.0.0';
    }
}

if (!function_exists('mdash_rate_limit_key_hash')) {
    function mdash_rate_limit_key_hash(string $scope, string $identifier): string
    {
        return hash('sha256', strtolower(trim($scope)) . '|' . strtolower(trim($identifier)));
    }
}

if (!function_exists('mdash_rate_limit_check')) {
    function mdash_rate_limit_check(?mysqli $conn, string $scope, string $identifier): array
    {
        $now = time();
        $keyHash = mdash_rate_limit_key_hash($scope, $identifier);

        if ($conn instanceof mysqli) {
            try {
                $stmt = @$conn->prepare(
                    "SELECT attempts, TIMESTAMPDIFF(SECOND, UTC_TIMESTAMP(), locked_until) AS retry_after
                     FROM auth_rate_limits
                     WHERE rate_key = ?
                     LIMIT 1"
                );
                if ($stmt) {
                    $stmt->bind_param('s', $keyHash);
                    $stmt->execute();
                    $res = $stmt->get_result();
                    $row = $res ? $res->fetch_assoc() : null;
                    $stmt->close();

                    if ($row) {
                        $retryAfter = (int)($row['retry_after'] ?? 0);
                        $attempts = (int)($row['attempts'] ?? 0);
                        if ($retryAfter > 0) {
                            return [
                                'blocked'     => true,
                                'attempts'    => $attempts,
                                'retry_after' => $retryAfter,
                            ];
                        }
                        return [
                            'blocked'     => false,
                            'attempts'    => $attempts,
                            'retry_after' => 0,
                        ];
                    }
                    return ['blocked' => false, 'attempts' => 0, 'retry_after' => 0];
                }
            } catch (\Throwable $e) {
                // Fallback to session
            }
        }

        $sess = $_SESSION['_mdash_rl'][$keyHash] ?? ['attempts' => 0, 'locked_until' => 0];
        $lockedUntil = (int)($sess['locked_until'] ?? 0);
        return [
            'blocked'     => $lockedUntil > $now,
            'attempts'    => (int)($sess['attempts'] ?? 0),
            'retry_after' => max(0, $lockedUntil - $now),
        ];
    }
}

if (!function_exists('mdash_rate_limit_hit')) {
    function mdash_rate_limit_hit(
        ?mysqli $conn,
        string $scope,
        string $identifier,
        int $lockoutSeconds = 0,
        int $windowSeconds = 3600
    ): int {
        $now = time();
        $keyHash = mdash_rate_limit_key_hash($scope, $identifier);

        if ($conn instanceof mysqli) {
            try {
                $stmt = @$conn->prepare(
                    "SELECT attempts, TIMESTAMPDIFF(SECOND, last_attempt_at, UTC_TIMESTAMP()) AS elapsed_sec
                     FROM auth_rate_limits
                     WHERE rate_key = ?
                     LIMIT 1"
                );
                if ($stmt) {
                    $stmt->bind_param('s', $keyHash);
                    $stmt->execute();
                    $res = $stmt->get_result();
                    $row = $res ? $res->fetch_assoc() : null;
                    $stmt->close();

                    $attempts = 1;
                    if ($row && $row['elapsed_sec'] !== null) {
                        $elapsedSec = (int)$row['elapsed_sec'];
                        if ($elapsedSec >= 0 && $elapsedSec <= $windowSeconds) {
                            $attempts = (int)$row['attempts'] + 1;
                        }
                    }

                    $lockedUntilSql = $lockoutSeconds > 0
                        ? gmdate('Y-m-d H:i:s', $now + $lockoutSeconds)
                        : null;
                    $nowSql = gmdate('Y-m-d H:i:s', $now);

                    $up = @$conn->prepare(
                        "INSERT INTO auth_rate_limits (rate_key, scope, attempts, last_attempt_at, locked_until)
                         VALUES (?, ?, ?, ?, ?)
                         ON DUPLICATE KEY UPDATE
                             attempts = VALUES(attempts),
                             last_attempt_at = VALUES(last_attempt_at),
                             locked_until = COALESCE(VALUES(locked_until), locked_until)"
                    );
                    if ($up) {
                        $up->bind_param('ssiss', $keyHash, $scope, $attempts, $nowSql, $lockedUntilSql);
                        $up->execute();
                        $up->close();
                    }

                    $_SESSION['_mdash_rl'][$keyHash] = [
                        'attempts'     => $attempts,
                        'locked_until' => $lockoutSeconds > 0 ? ($now + $lockoutSeconds) : (int)($_SESSION['_mdash_rl'][$keyHash]['locked_until'] ?? 0),
                    ];
                    return $attempts;
                }
            } catch (\Throwable $e) {
                // Fallback to session
            }
        }

        $prev = $_SESSION['_mdash_rl'][$keyHash] ?? ['attempts' => 0, 'locked_until' => 0, 'last_ts' => 0];
        $attempts = ((int)($prev['last_ts'] ?? 0) > 0 && ($now - (int)$prev['last_ts']) <= $windowSeconds)
            ? ((int)$prev['attempts'] + 1)
            : 1;
        $lockedUntil = $lockoutSeconds > 0 ? ($now + $lockoutSeconds) : (int)($prev['locked_until'] ?? 0);
        $_SESSION['_mdash_rl'][$keyHash] = [
            'attempts'     => $attempts,
            'locked_until' => $lockedUntil,
            'last_ts'      => $now,
        ];
        return $attempts;
    }
}

if (!function_exists('mdash_rate_limit_set_lock')) {
    function mdash_rate_limit_set_lock(?mysqli $conn, string $scope, string $identifier, int $lockoutSeconds): void
    {
        $now = time();
        $keyHash = mdash_rate_limit_key_hash($scope, $identifier);
        $lockedUntilSql = gmdate('Y-m-d H:i:s', $now + $lockoutSeconds);

        if ($conn instanceof mysqli) {
            try {
                $stmt = @$conn->prepare("UPDATE auth_rate_limits SET locked_until = ? WHERE rate_key = ?");
                if ($stmt) {
                    $stmt->bind_param('ss', $lockedUntilSql, $keyHash);
                    $stmt->execute();
                    $stmt->close();
                }
            } catch (\Throwable $e) {
                // Ignore
            }
        }

        if (!isset($_SESSION['_mdash_rl'][$keyHash])) {
            $_SESSION['_mdash_rl'][$keyHash] = ['attempts' => 0, 'locked_until' => 0, 'last_ts' => $now];
        }
        $_SESSION['_mdash_rl'][$keyHash]['locked_until'] = $now + $lockoutSeconds;
    }
}

if (!function_exists('mdash_rate_limit_reset')) {
    function mdash_rate_limit_reset(?mysqli $conn, string $scope, string $identifier): void
    {
        $keyHash = mdash_rate_limit_key_hash($scope, $identifier);

        if ($conn instanceof mysqli) {
            try {
                $stmt = @$conn->prepare("DELETE FROM auth_rate_limits WHERE rate_key = ?");
                if ($stmt) {
                    $stmt->bind_param('s', $keyHash);
                    $stmt->execute();
                    $stmt->close();
                }
            } catch (\Throwable $e) {
                // Ignore
            }
        }

        unset($_SESSION['_mdash_rl'][$keyHash]);
    }
}
