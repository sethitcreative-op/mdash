<?php

namespace Mdash\Services;

use DateTimeImmutable;
use DateTimeZone;
use Mdash\Database\Connection;
use mysqli;

require_once MDASH_BACKEND_ROOT . '/access/SessionBootstrap.php';

/**
 * APIVerve Card Validator Integration Service
 *
 * Validates credit/debit card numbers (and optional MM/YYYY expiration) server-side
 * without ever transmitting CVV/CVC or storing raw PANs in logs or session caches.
 */
class CardValidatorService
{
    private const DEFAULT_ENDPOINT = 'https://api.apiverve.com/v1/cardvalidator';
    private const SETTING_API_KEY = 'card_validator_api_key';
    private const SETTING_BLOCK_TEST = 'card_validator_block_test_cards';
    private const SETTING_BLOCK_HIGH_RISK = 'card_validator_block_high_risk';
    private const CACHE_TTL_SECONDS = 900;
    private const CACHE_MAX_ENTRIES = 50;

    /** @var callable|null Optional transport hook for automated testing */
    private static $httpTransport = null;

    /** @var array<string, array{expires_at:int, result:array}> In-request fallback cache */
    private static array $requestCache = [];

    public static function setHttpTransport(?callable $transport): void
    {
        self::$httpTransport = $transport;
    }

    public static function clearSessionCache(): void
    {
        self::$requestCache = [];
        if (session_status() === PHP_SESSION_ACTIVE) {
            unset($_SESSION['mdash_card_validator_cache']);
        }
    }

    public static function hasValidatorColumns(mysqli $conn): bool
    {
        static $confirmed = false;
        if ($confirmed) {
            return true;
        }
        if (Connection::tableExists($conn, 'payment') && Connection::columnExists($conn, 'payment', 'card_brand')) {
            $confirmed = true;
            return true;
        }
        return false;
    }

    public static function getConfig(mysqli $conn): array
    {
        $base = function_exists('mdash_card_validator_config')
            ? mdash_card_validator_config()
            : ['api_key' => '', 'endpoint' => self::DEFAULT_ENDPOINT];

        $dbSettings = [];
        if (Connection::tableExists($conn, 'system_settings')) {
            $rows = Connection::fetchAll(
                $conn,
                'SELECT setting_key, setting_value FROM system_settings WHERE setting_key IN (?, ?, ?)',
                'sss',
                [self::SETTING_API_KEY, self::SETTING_BLOCK_TEST, self::SETTING_BLOCK_HIGH_RISK]
            );
            foreach ($rows as $r) {
                $dbSettings[(string)$r['setting_key']] = trim((string)($r['setting_value'] ?? ''));
            }
        }

        $dbKey = $dbSettings[self::SETTING_API_KEY] ?? '';
        $cfgKey = trim((string)($base['api_key'] ?? ''));
        $apiKey = $dbKey !== '' ? $dbKey : $cfgKey;
        $source = $dbKey !== '' ? 'database' : ($cfgKey !== '' ? 'config' : 'none');

        $endpoint = trim((string)($base['endpoint'] ?? '')) ?: self::DEFAULT_ENDPOINT;
        $blockTest = ($dbSettings[self::SETTING_BLOCK_TEST] ?? '0') === '1';
        $blockHighRisk = ($dbSettings[self::SETTING_BLOCK_HIGH_RISK] ?? '0') === '1';

        return [
            'api_key'          => $apiKey,
            'endpoint'         => $endpoint,
            'configured'       => $apiKey !== '',
            'source'           => $source,
            'block_test_cards' => $blockTest,
            'block_high_risk'  => $blockHighRisk,
        ];
    }

    public static function getPublicConfig(mysqli $conn): array
    {
        $cfg = self::getConfig($conn);
        return [
            'configured'       => $cfg['configured'],
            'masked_key'       => self::maskApiKey($cfg['api_key']),
            'source'           => $cfg['source'],
            'endpoint'         => $cfg['endpoint'],
            'block_test_cards' => $cfg['block_test_cards'],
            'block_high_risk'  => $cfg['block_high_risk'],
        ];
    }

    public static function saveConfig(
        mysqli $conn,
        ?string $apiKey = null,
        ?bool $blockTestCards = null,
        ?bool $blockHighRisk = null
    ): array {
        if (!Connection::tableExists($conn, 'system_settings')) {
            Connection::execute(
                $conn,
                'CREATE TABLE IF NOT EXISTS system_settings (
                    setting_key VARCHAR(100) NOT NULL PRIMARY KEY,
                    setting_value TEXT NULL,
                    updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4'
            );
        }

        $upsertSql = 'INSERT INTO system_settings (setting_key, setting_value) VALUES (?, ?) ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value)';
        $changes = [];

        if ($apiKey !== null) {
            $cleanKey = trim($apiKey);
            if ($cleanKey !== '' && strlen($cleanKey) < 8) {
                throw new \InvalidArgumentException('Card Validator API key appears too short.');
            }
            Connection::execute($conn, $upsertSql, 'ss', [self::SETTING_API_KEY, $cleanKey]);
            $changes[] = $cleanKey !== '' ? 'updated API key' : 'cleared DB API key override';
        }
        if ($blockTestCards !== null) {
            Connection::execute($conn, $upsertSql, 'ss', [self::SETTING_BLOCK_TEST, $blockTestCards ? '1' : '0']);
            $changes[] = 'block_test_cards=' . ($blockTestCards ? 'on' : 'off');
        }
        if ($blockHighRisk !== null) {
            Connection::execute($conn, $upsertSql, 'ss', [self::SETTING_BLOCK_HIGH_RISK, $blockHighRisk ? '1' : '0']);
            $changes[] = 'block_high_risk=' . ($blockHighRisk ? 'on' : 'off');
        }

        self::clearSessionCache();

        if (!empty($changes)) {
            $actor = (string)($_SESSION['full_name'] ?? $_SESSION['username'] ?? 'Admin');
            AuditLogService::writeActivity(
                $conn,
                "{$actor} updated Card Validator settings (" . implode(', ', $changes) . ').',
                'Payment Settings'
            );
        }

        return self::getPublicConfig($conn);
    }

    /**
     * Validate a credit/debit card number (and optional expiry) via APIVerve Card Validator.
     * Never transmits CVV/CVC.
     */
    public static function validateCard(mysqli $conn, string $cardNumber, string $expiryRaw = '', array $options = []): array
    {
        $requireValid = !empty($options['require_valid']);
        $allowExpired = !empty($options['allow_expired']);
        $forceRefresh = !empty($options['force_refresh']);
        $payId = (int)($options['pay_id'] ?? 0);
        $logActivity = !empty($options['log_activity']);
        $customerId = (int)($options['customer_id'] ?? 0);

        $digits = (string)preg_replace('/[\s-]+/', '', trim($cardNumber));
        if (!ctype_digit($digits) || strlen($digits) < 12 || strlen($digits) > 19) {
            $msg = 'Credit card number must be 12 to 19 digits.';
            if ($requireValid) {
                throw new \InvalidArgumentException($msg);
            }
            return self::buildLocalInvalidResult($digits, $msg);
        }

        $expiryParsed = self::parseExpiry($expiryRaw);
        if (trim($expiryRaw) !== '' && $expiryParsed === null) {
            $msg = 'Invalid expiration date format. Use MM/YY, MM/YYYY, or YYYY-MM.';
            if ($requireValid) {
                throw new \InvalidArgumentException($msg);
            }
            return self::buildLocalInvalidResult($digits, $msg);
        }

        $expiryApi = $expiryParsed ? $expiryParsed['api'] : '';
        $expiryYm = $expiryParsed ? $expiryParsed['ym'] : '';

        $cfg = self::getConfig($conn);
        $cacheKey = self::buildCacheKey($digits, $expiryApi);
        $cachedResult = !$forceRefresh ? self::readSessionCache($cacheKey) : null;

        if ($cachedResult !== null) {
            $result = $cachedResult;
            $result['cached'] = true;
        } else {
            if ($cfg['api_key'] === '') {
                throw new \RuntimeException(
                    'Card Validator API key is not configured. Configure it in config.php or Payment Validator Settings.',
                    400
                );
            }

            $query = ['number' => $digits];
            if ($expiryApi !== '') {
                $query['expiry'] = $expiryApi;
            }
            $url = $cfg['endpoint'] . (strpos($cfg['endpoint'], '?') === false ? '?' : '&') . http_build_query($query);

            $resp = self::performGetRequest($url, [
                'x-api-key: ' . $cfg['api_key'],
                'Accept: application/json',
            ]);

            $result = self::parseApiResponse($resp, $digits, $expiryYm, $requireValid);
            if (!empty($result['is_valid']) || empty($result['error'])) {
                self::writeSessionCache($cacheKey, $result);
            }
        }

        if ($payId > 0) {
            self::persistValidationResult($conn, $payId, $result);
        }

        if ($logActivity) {
            $last4 = $result['last4'] ?: substr($digits, -4);
            $brandLabel = $result['brand'] ?: 'Card';
            $statusLabel = $result['is_valid'] ? 'VALID' : 'INVALID';
            $riskPart = $result['risk_level'] !== '' ? " | Risk: {$result['risk_level']}" : '';
            $testPart = $result['is_test_card'] ? ' | TEST CARD' : '';
            PaymentVaultGateService::logChargeActivity($conn, [
                'pay_id'      => $payId > 0 ? $payId : null,
                'customer_id' => $customerId,
                'card_last4'  => $last4,
                'action_type' => 'CARD_VALIDATED',
                'status'      => $statusLabel,
                'details'     => "Validated {$brandLabel} •••• {$last4}: {$statusLabel}{$riskPart}{$testPart}",
            ]);
        }

        if ($requireValid) {
            self::assertPolicyCompliance($result, $cfg, $allowExpired);
        }

        return $result;
    }

    /**
     * Decrypts a stored CREDIT CARD payment row and validates it server-side.
     * Returns null when the row is not a CREDIT CARD or is a legacy record without a stored full PAN.
     */
    public static function validateStoredPaymentMethod(
        mysqli $conn,
        array $paymentRow,
        string $overrideExpiry = '',
        array $options = []
    ): ?array {
        $mop = strtoupper(trim((string)($paymentRow['customer_mop'] ?? '')));
        if ($mop !== 'CREDIT CARD') {
            return null;
        }

        $payId = (int)($paymentRow['pay_id'] ?? 0);
        $customerId = (int)($paymentRow['customer_id'] ?? 0);
        $storedPan = PaymentVaultGateService::decryptPaymentAccount($paymentRow);
        $digits = (string)preg_replace('/[\s-]+/', '', trim($storedPan));

        if ($digits === '' || !ctype_digit($digits) || strlen($digits) < 12) {
            return null;
        }

        $expiry = trim($overrideExpiry) !== ''
            ? trim($overrideExpiry)
            : trim((string)($paymentRow['customer_exp'] ?? $paymentRow['expiration'] ?? ''));

        $opts = array_merge($options, [
            'pay_id'      => $payId,
            'customer_id' => $customerId,
        ]);

        return self::validateCard($conn, $digits, $expiry, $opts);
    }

    public static function persistValidationResult(mysqli $conn, int $payId, array $result): void
    {
        if ($payId <= 0 || !self::hasValidatorColumns($conn)) {
            return;
        }

        try {
            $brand = mb_substr(trim((string)($result['brand'] ?? '')), 0, 60) ?: null;
            $cardType = mb_substr(trim((string)($result['card_type'] ?? '')), 0, 40) ?: null;
            $level = mb_substr(trim((string)($result['level'] ?? '')), 0, 60) ?: null;
            $issuer = mb_substr(trim((string)($result['issuer_name'] ?? '')), 0, 160) ?: null;
            $country = mb_substr(trim((string)($result['issuer_country_code'] ?: $result['issuer_country'] ?: '')), 0, 16) ?: null;
            $bin = mb_substr(trim((string)($result['bin'] ?? '')), 0, 12) ?: null;
            $isValid = !empty($result['is_valid']) ? 1 : 0;
            $isTest = !empty($result['is_test_card']) ? 1 : 0;
            $riskLevel = mb_substr(strtolower(trim((string)($result['risk_level'] ?? ''))), 0, 30) ?: null;
            $riskScore = isset($result['risk_score']) && is_numeric($result['risk_score']) ? (int)$result['risk_score'] : null;

            Connection::execute(
                $conn,
                'UPDATE payment
                 SET card_brand = ?, card_type = ?, card_level = ?, card_issuer = ?,
                     card_country = ?, card_bin = ?, card_is_valid = ?, card_is_test = ?,
                     card_risk_level = ?, card_risk_score = ?, card_validated_at = NOW()
                 WHERE pay_id = ?',
                'ssssssiisii',
                [$brand, $cardType, $level, $issuer, $country, $bin, $isValid, $isTest, $riskLevel, $riskScore, $payId]
            );
        } catch (\Throwable $e) {
            error_log('CardValidatorService::persistValidationResult skipped: ' . $e->getMessage());
        }
    }

    public static function assertPolicyCompliance(array $result, array $cfg, bool $allowExpired = false): void
    {
        $brand = trim((string)($result['brand'] ?? ''));
        $last4 = trim((string)($result['last4'] ?? ''));
        $label = trim(($brand !== '' ? $brand . ' ' : '') . ($last4 !== '' ? "•••• {$last4}" : 'card'));

        if (empty($result['is_valid'])) {
            $detail = trim((string)($result['error'] ?? ''));
            throw new \InvalidArgumentException(
                $detail !== ''
                    ? "Card validation failed ({$label}): {$detail}"
                    : "Card validation failed: {$label} is not a valid credit card number."
            );
        }

        if (!$allowExpired && ($result['expired'] === true || $result['expiry_valid'] === false)) {
            throw new \InvalidArgumentException("Card validation failed: {$label} expiration date is expired or invalid.");
        }

        if (!empty($cfg['block_test_cards']) && !empty($result['is_test_card'])) {
            throw new \InvalidArgumentException("Card validation failed: Test card numbers ({$label}) are blocked by payment policy.");
        }

        if (!empty($cfg['block_high_risk']) && strtolower((string)($result['risk_level'] ?? '')) === 'high') {
            $score = isset($result['risk_score']) ? (string)$result['risk_score'] : 'N/A';
            throw new \InvalidArgumentException("Card validation failed: High-risk card ({$label}, risk score {$score}) is blocked by payment policy.");
        }
    }

    public static function passesLuhn(string $digits): bool
    {
        if (!ctype_digit($digits) || strlen($digits) < 12) {
            return false;
        }
        $sum = 0;
        $alt = false;
        for ($i = strlen($digits) - 1; $i >= 0; $i--) {
            $n = (int)$digits[$i];
            if ($alt) {
                $n *= 2;
                if ($n > 9) {
                    $n -= 9;
                }
            }
            $sum += $n;
            $alt = !$alt;
        }
        return ($sum % 10) === 0;
    }

    private static function parseExpiry(string $raw): ?array
    {
        $clean = trim($raw);
        if ($clean === '') {
            return null;
        }
        if (preg_match('/^(\d{4})-(0[1-9]|1[0-2])(?:-\d{2})?$/', $clean, $m)) {
            return [
                'ym'  => $m[1] . '-' . $m[2],
                'api' => $m[2] . '/' . $m[1],
            ];
        }
        if (preg_match('/^(0?[1-9]|1[0-2])\/(\d{2,4})$/', $clean, $m)) {
            $yr = strlen($m[2]) === 2 ? ('20' . $m[2]) : $m[2];
            $mo = str_pad($m[1], 2, '0', STR_PAD_LEFT);
            return [
                'ym'  => $yr . '-' . $mo,
                'api' => $mo . '/' . $yr,
            ];
        }
        return null;
    }

    private static function isYmPast(string $ym): bool
    {
        $curYm = (new DateTimeImmutable('now', new DateTimeZone('America/New_York')))->format('Y-m');
        return $ym < $curYm;
    }

    private static function performGetRequest(string $url, array $headers): array
    {
        if (self::$httpTransport !== null) {
            return (self::$httpTransport)($url, $headers);
        }

        if (function_exists('curl_init')) {
            $ch = curl_init($url);
            if ($ch === false) {
                throw new \RuntimeException('Unable to initialize HTTP client for Card Validator.', 500);
            }
            curl_setopt_array($ch, [
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_HTTPHEADER     => $headers,
                CURLOPT_CONNECTTIMEOUT => 6,
                CURLOPT_TIMEOUT        => 12,
                CURLOPT_FOLLOWLOCATION => false,
                CURLOPT_SSL_VERIFYPEER => true,
                CURLOPT_SSL_VERIFYHOST => 2,
                CURLOPT_USERAGENT      => 'MDash-PaymentValidator/1.0',
            ]);
            $body = curl_exec($ch);
            $errno = curl_errno($ch);
            $err = curl_error($ch);
            $status = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
            curl_close($ch);

            if ($body === false || $errno !== 0) {
                throw new \RuntimeException('Card Validator connection failed: ' . ($err ?: 'Network error'), 502);
            }

            return ['status' => $status, 'body' => (string)$body];
        }

        $ctx = stream_context_create([
            'http' => [
                'method'        => 'GET',
                'header'        => implode("\r\n", $headers) . "\r\n",
                'timeout'       => 12,
                'ignore_errors' => true,
            ],
            'ssl' => [
                'verify_peer'      => true,
                'verify_peer_name' => true,
            ],
        ]);
        $body = @file_get_contents($url, false, $ctx);
        if ($body === false) {
            throw new \RuntimeException('Card Validator request failed over HTTPS.', 502);
        }
        $status = 200;
        if (isset($http_response_header) && is_array($http_response_header)) {
            foreach ($http_response_header as $hdr) {
                if (preg_match('/^HTTP\/\S+\s+(\d{3})/', $hdr, $m)) {
                    $status = (int)$m[1];
                    break;
                }
            }
        }
        return ['status' => $status, 'body' => (string)$body];
    }

    private static function parseApiResponse(array $resp, string $digits, string $expiryYm, bool $throwOnInvalidInput = false): array
    {
        $httpCode = (int)($resp['status'] ?? 0);
        $rawBody = (string)($resp['body'] ?? '');
        $decoded = json_decode($rawBody, true);

        if ($httpCode === 401 || $httpCode === 403) {
            throw new \RuntimeException('Card Validator API key was rejected (HTTP ' . $httpCode . '). Please verify the APIVerve key.', 400);
        }
        if ($httpCode === 402 || $httpCode === 429) {
            throw new \RuntimeException('Card Validator API credit/rate limit reached (HTTP ' . $httpCode . ').', 429);
        }
        if (!is_array($decoded)) {
            throw new \RuntimeException('Card Validator returned an invalid response (HTTP ' . $httpCode . ').', 502);
        }

        $apiStatus = strtolower((string)($decoded['status'] ?? ''));
        $apiErr = $decoded['error'] ?? null;
        $errMsg = is_string($apiErr) ? trim($apiErr) : (is_array($apiErr) ? trim((string)($apiErr['message'] ?? json_encode($apiErr))) : '');
        if ($errMsg === '' && !empty($decoded['message']) && $apiStatus !== 'ok') {
            $errMsg = trim((string)$decoded['message']);
        }

        if ($httpCode >= 400 || $apiStatus !== 'ok' || !is_array($decoded['data'] ?? null)) {
            $msg = $errMsg !== '' ? $errMsg : ('Card Validator request failed (HTTP ' . $httpCode . ').');
            if ($httpCode >= 500) {
                throw new \RuntimeException($msg, 502);
            }
            if ($throwOnInvalidInput) {
                throw new \InvalidArgumentException($msg);
            }
            return self::buildLocalInvalidResult($digits, $msg);
        }

        $d = $decoded['data'];
        $cardMeta = is_array($d['card'] ?? null) ? $d['card'] : [];
        $codeMeta = is_array($cardMeta['code'] ?? null) ? $cardMeta['code'] : [];

        $last4 = trim((string)($d['last4'] ?? substr($digits, -4)));
        $brand = trim((string)($d['brand'] ?? $cardMeta['niceType'] ?? ''));
        $isValid = (bool)($d['isValid'] ?? false);
        $isPotentiallyValid = (bool)($d['isPotentiallyValid'] ?? false);
        $isTestCard = (bool)($d['isTestCard'] ?? false);
        $riskScore = isset($d['riskScore']) && is_numeric($d['riskScore']) ? (int)$d['riskScore'] : null;
        $riskLevel = strtolower(trim((string)($d['riskLevel'] ?? '')));

        $expiryValid = array_key_exists('expiryValid', $d) ? $d['expiryValid'] : null;
        $expired = array_key_exists('expired', $d) ? $d['expired'] : null;
        if ($expiryYm !== '' && $expired === null && $expiryValid === null) {
            $past = self::isYmPast($expiryYm);
            $expired = $past;
            $expiryValid = !$past;
        }

        $nowUtc = (new DateTimeImmutable('now', new DateTimeZone('UTC')))->format('Y-m-d H:i:s');

        return [
            'is_valid'            => $isValid,
            'is_potentially_valid'=> $isPotentiallyValid,
            'brand'               => $brand,
            'type'                => trim((string)($cardMeta['type'] ?? '')),
            'nice_type'           => trim((string)($cardMeta['niceType'] ?? $brand)),
            'masked_number'       => trim((string)($d['cardNumber'] ?? (str_repeat('*', max(0, strlen($digits) - 4)) . $last4))),
            'bin'                 => trim((string)($d['bin'] ?? substr($digits, 0, 6))),
            'last4'               => $last4,
            'is_test_card'        => $isTestCard,
            'risk_score'          => $riskScore,
            'risk_level'          => $riskLevel,
            'issuer_name'         => trim((string)($d['issuerName'] ?? '')),
            'issuer_country'      => trim((string)($d['issuerCountry'] ?? '')),
            'issuer_country_code' => trim((string)($d['issuerCountryCode'] ?? '')),
            'card_type'           => strtoupper(trim((string)($d['cardType'] ?? ''))),
            'is_prepaid'          => (bool)($d['isPrepaid'] ?? false),
            'is_commercial'       => (bool)($d['isCommercial'] ?? false),
            'level'               => strtoupper(trim((string)($d['level'] ?? ''))),
            'expiry_valid'        => $expiryValid === null ? null : (bool)$expiryValid,
            'expired'             => $expired === null ? null : (bool)$expired,
            'code_name'           => trim((string)($codeMeta['name'] ?? 'CVV')),
            'code_size'           => isset($codeMeta['size']) ? (int)$codeMeta['size'] : 3,
            'gaps'                => is_array($cardMeta['gaps'] ?? null) ? array_values($cardMeta['gaps']) : [4, 8, 12],
            'lengths'             => is_array($cardMeta['lengths'] ?? null) ? array_values($cardMeta['lengths']) : [16],
            'validated_at'        => $nowUtc,
            'cached'              => false,
            'error'               => null,
        ];
    }

    private static function buildLocalInvalidResult(string $digits, string $message): array
    {
        $last4 = strlen($digits) >= 4 ? substr($digits, -4) : $digits;
        return [
            'is_valid'            => false,
            'is_potentially_valid'=> false,
            'brand'               => '',
            'type'                => '',
            'nice_type'           => '',
            'masked_number'       => $last4 !== '' ? str_repeat('*', max(0, strlen($digits) - 4)) . $last4 : '',
            'bin'                 => strlen($digits) >= 6 ? substr($digits, 0, 6) : '',
            'last4'               => $last4,
            'is_test_card'        => false,
            'risk_score'          => null,
            'risk_level'          => '',
            'issuer_name'         => '',
            'issuer_country'      => '',
            'issuer_country_code' => '',
            'card_type'           => '',
            'is_prepaid'          => false,
            'is_commercial'       => false,
            'level'               => '',
            'expiry_valid'        => null,
            'expired'             => null,
            'code_name'           => 'CVV',
            'code_size'           => 3,
            'gaps'                => [4, 8, 12],
            'lengths'             => [16],
            'validated_at'        => gmdate('Y-m-d H:i:s'),
            'cached'              => false,
            'error'               => $message,
        ];
    }

    private static function buildCacheKey(string $digits, string $expiryApi): string
    {
        $secret = defined('MDASH_ENCRYPTION_KEY_HEX') ? (string)MDASH_ENCRYPTION_KEY_HEX : __FILE__;
        return hash_hmac('sha256', $digits . '|' . $expiryApi, $secret);
    }

    private static function readSessionCache(string $key): ?array
    {
        if (isset(self::$requestCache[$key])) {
            $reqEntry = self::$requestCache[$key];
            if ((int)($reqEntry['expires_at'] ?? 0) > time() && is_array($reqEntry['result'] ?? null)) {
                return $reqEntry['result'];
            }
            unset(self::$requestCache[$key]);
        }
        if (session_status() !== PHP_SESSION_ACTIVE) {
            return null;
        }
        $bucket = $_SESSION['mdash_card_validator_cache'] ?? null;
        if (!is_array($bucket) || !isset($bucket[$key]) || !is_array($bucket[$key])) {
            return null;
        }
        $entry = $bucket[$key];
        $expiresAt = (int)($entry['expires_at'] ?? 0);
        if ($expiresAt <= time() || !is_array($entry['result'] ?? null)) {
            unset($_SESSION['mdash_card_validator_cache'][$key]);
            return null;
        }
        self::$requestCache[$key] = $entry;
        return $entry['result'];
    }

    private static function writeSessionCache(string $key, array $result): void
    {
        $entry = [
            'expires_at' => time() + self::CACHE_TTL_SECONDS,
            'result'     => $result,
        ];
        self::$requestCache[$key] = $entry;
        if (count(self::$requestCache) > self::CACHE_MAX_ENTRIES) {
            self::$requestCache = array_slice(self::$requestCache, -self::CACHE_MAX_ENTRIES, null, true);
        }
        if (session_status() !== PHP_SESSION_ACTIVE) {
            return;
        }
        if (!isset($_SESSION['mdash_card_validator_cache']) || !is_array($_SESSION['mdash_card_validator_cache'])) {
            $_SESSION['mdash_card_validator_cache'] = [];
        }
        $_SESSION['mdash_card_validator_cache'][$key] = $entry;
        if (count($_SESSION['mdash_card_validator_cache']) > self::CACHE_MAX_ENTRIES) {
            $_SESSION['mdash_card_validator_cache'] = array_slice(
                $_SESSION['mdash_card_validator_cache'],
                -self::CACHE_MAX_ENTRIES,
                null,
                true
            );
        }
    }

    private static function maskApiKey(string $key): string
    {
        $trimmed = trim($key);
        if ($trimmed === '') {
            return '';
        }
        $len = strlen($trimmed);
        if ($len <= 10) {
            return str_repeat('*', $len);
        }
        return substr($trimmed, 0, 8) . str_repeat('*', max(4, $len - 12)) . substr($trimmed, -4);
    }
}
