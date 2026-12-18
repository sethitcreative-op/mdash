<?php

namespace Mdash\Services;

use DateTimeImmutable;
use DateTimeZone;
use Mdash\Database\Connection;
use mysqli;

require_once MDASH_BACKEND_ROOT . '/access/SessionBootstrap.php';

/**
 * Local Open-Source Card Validator Service (Zero API Cost)
 *
 * Implements Braintree `credit-card-type` IIN/BIN network prefix, length, gap, and CVV rules,
 * Modulus-10 Luhn checksum validation, MM/YYYY expiration checks, and processor test-card detection
 * strictly on the server with zero external HTTP calls and zero per-request fees.
 */
class CardValidatorService
{
    private const SETTING_BLOCK_TEST = 'card_validator_block_test_cards';

    /**
     * Braintree credit-card-type network rules (MIT).
     * Each pattern is either an exact integer prefix or [min, max] integer prefix range.
     */
    private const CARD_TYPES = [
        [
            'niceType' => 'Visa',
            'type'     => 'visa',
            'patterns' => [4],
            'gaps'     => [4, 8, 12],
            'lengths'  => [13, 16, 18, 19],
            'code'     => ['name' => 'CVV', 'size' => 3],
        ],
        [
            'niceType' => 'Mastercard',
            'type'     => 'mastercard',
            'patterns' => [[51, 55], [2221, 2229], [223, 229], [23, 26], [270, 271], 2720],
            'gaps'     => [4, 8, 12],
            'lengths'  => [16],
            'code'     => ['name' => 'CVC', 'size' => 3],
        ],
        [
            'niceType' => 'American Express',
            'type'     => 'american-express',
            'patterns' => [34, 37],
            'gaps'     => [4, 10],
            'lengths'  => [15],
            'code'     => ['name' => 'CID', 'size' => 4],
        ],
        [
            'niceType' => 'Discover',
            'type'     => 'discover',
            'patterns' => [6011, [644, 649], 65],
            'gaps'     => [4, 8, 12],
            'lengths'  => [16, 19],
            'code'     => ['name' => 'CID', 'size' => 3],
        ],
        [
            'niceType' => 'Diners Club',
            'type'     => 'diners-club',
            'patterns' => [[300, 305], 36, 38, 39],
            'gaps'     => [4, 10],
            'lengths'  => [14, 16, 19],
            'code'     => ['name' => 'CVV', 'size' => 3],
        ],
        [
            'niceType' => 'JCB',
            'type'     => 'jcb',
            'patterns' => [2131, 1800, [3528, 3589]],
            'gaps'     => [4, 8, 12],
            'lengths'  => [16, 17, 18, 19],
            'code'     => ['name' => 'CVV', 'size' => 3],
        ],
        [
            'niceType' => 'UnionPay',
            'type'     => 'unionpay',
            'patterns' => [62, [810, 817]],
            'gaps'     => [4, 8, 12],
            'lengths'  => [14, 15, 16, 17, 18, 19],
            'code'     => ['name' => 'CVV', 'size' => 3],
        ],
        [
            'niceType' => 'Maestro',
            'type'     => 'maestro',
            'patterns' => [493698, [500000, 504174], [504176, 506698], [506779, 508999], [56, 59], 63, 67, 6],
            'gaps'     => [4, 8, 12],
            'lengths'  => [12, 13, 14, 15, 16, 17, 18, 19],
            'code'     => ['name' => 'CVC', 'size' => 3],
        ],
        [
            'niceType' => 'Elo',
            'type'     => 'elo',
            'patterns' => [
                401178, 401179, 431274, 438935, 451416, 457393, 457631, 457632,
                504175, [506699, 506778], [509000, 509999], 627780, 636297, 636368,
                [650031, 650033], [650035, 650051], [650405, 650439], [650485, 650538],
                [650541, 650598], [650700, 650718], [650720, 650727], [650901, 650978],
                [651652, 651679], [655000, 655019], [655021, 655058],
            ],
            'gaps'     => [4, 8, 12],
            'lengths'  => [16],
            'code'     => ['name' => 'CVE', 'size' => 3],
        ],
        [
            'niceType' => 'Mir',
            'type'     => 'mir',
            'patterns' => [[2200, 2204]],
            'gaps'     => [4, 8, 12],
            'lengths'  => [16, 17, 18, 19],
            'code'     => ['name' => 'CVP2', 'size' => 3],
        ],
        [
            'niceType' => 'Hiper',
            'type'     => 'hiper',
            'patterns' => [637095, 63737423, 63743358, 637568, 637599, 637609, 637612],
            'gaps'     => [4, 8, 12],
            'lengths'  => [16],
            'code'     => ['name' => 'CVC', 'size' => 3],
        ],
        [
            'niceType' => 'Hipercard',
            'type'     => 'hipercard',
            'patterns' => [606282],
            'gaps'     => [4, 8, 12],
            'lengths'  => [16],
            'code'     => ['name' => 'CVC', 'size' => 3],
        ],
    ];

    /** Well-known published gateway sandbox/processor test card numbers */
    private const KNOWN_TEST_CARDS = [
        '4111111111111111' => true,
        '4012888888881881' => true,
        '4000056655665556' => true,
        '4242424242424242' => true,
        '4000000000000002' => true,
        '4000000000000010' => true,
        '4000000000000051' => true,
        '4000000000000119' => true,
        '4000000000000127' => true,
        '4000000000000259' => true,
        '4000000000000341' => true,
        '4000000000000077' => true,
        '5555555555554444' => true,
        '5105105105105100' => true,
        '5500005555555559' => true,
        '5200828282828210' => true,
        '2223003122003222' => true,
        '378282246310005'  => true,
        '371449635398431'  => true,
        '378734493671000'  => true,
        '343434343434343'  => true,
        '6011111111111117' => true,
        '6011000990139424' => true,
        '30569309025904'   => true,
        '38520000023237'   => true,
        '3530111333300000' => true,
        '3566002020360505' => true,
        '6200000000000005' => true,
    ];

    public static function clearSessionCache(): void
    {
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
        $blockTest = false;
        if (Connection::tableExists($conn, 'system_settings')) {
            $row = Connection::fetchOne(
                $conn,
                'SELECT setting_value FROM system_settings WHERE setting_key = ? LIMIT 1',
                's',
                [self::SETTING_BLOCK_TEST]
            );
            $blockTest = trim((string)($row['setting_value'] ?? '0')) === '1';
        }

        return [
            'engine'           => 'local',
            'configured'       => true,
            'source'           => 'local',
            'block_test_cards' => $blockTest,
            'block_high_risk'  => false,
        ];
    }

    public static function getPublicConfig(mysqli $conn): array
    {
        $cfg = self::getConfig($conn);
        return [
            'engine'           => 'local',
            'configured'       => true,
            'source'           => 'local',
            'block_test_cards' => $cfg['block_test_cards'],
        ];
    }

    public static function saveConfig(
        mysqli $conn,
        ?bool $blockTestCards = null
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

        if ($blockTestCards !== null) {
            Connection::execute(
                $conn,
                'INSERT INTO system_settings (setting_key, setting_value) VALUES (?, ?) ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value)',
                'ss',
                [self::SETTING_BLOCK_TEST, $blockTestCards ? '1' : '0']
            );
            $actor = (string)($_SESSION['full_name'] ?? $_SESSION['username'] ?? 'Admin');
            AuditLogService::writeActivity(
                $conn,
                "{$actor} updated local Card Validator policy (block_test_cards=" . ($blockTestCards ? 'on' : 'off') . ').',
                'Payment Settings'
            );
        }

        return self::getPublicConfig($conn);
    }

    /**
     * Validates a credit/debit card number and optional expiry locally using
     * network IIN/BIN prefix + length rules, Luhn checksum, expiry date checks,
     * and known processor test-card detection. Never transmits PAN or CVV externally.
     */
    public static function validateCard(mysqli $conn, string $cardNumber, string $expiryRaw = '', array $options = []): array
    {
        $requireValid = !empty($options['require_valid']);
        $allowExpired = !empty($options['allow_expired']);
        $payId = (int)($options['pay_id'] ?? 0);
        $logActivity = !empty($options['log_activity']);
        $customerId = (int)($options['customer_id'] ?? 0);

        $digits = (string)preg_replace('/[\s-]+/', '', trim($cardNumber));
        $expiryTrimmed = trim($expiryRaw);
        $expiryParsed = $expiryTrimmed !== '' ? self::parseExpiry($expiryTrimmed) : null;

        if ($expiryTrimmed !== '' && $expiryParsed === null) {
            $msg = 'Invalid expiration date format. Use MM/YY, MM/YYYY, or YYYY-MM.';
            if ($requireValid) {
                throw new \InvalidArgumentException($msg);
            }
            return self::buildResult($digits, null, false, false, false, false, $msg);
        }

        $expiryValid = null;
        $expired = null;
        if ($expiryParsed !== null) {
            $expired = self::isYmPast($expiryParsed['ym']);
            $expiryValid = !$expired;
        }

        $cfg = self::getConfig($conn);
        $len = strlen($digits);

        if (!ctype_digit($digits) || $len < 12 || $len > 19) {
            $msg = 'Credit card number must be 12 to 19 digits.';
            $result = self::buildResult($digits, null, false, false, $expiryValid, $expired, $msg);
        } elseif (preg_match('/^(\d)\1+$/', $digits)) {
            $msg = 'Invalid card number pattern.';
            $result = self::buildResult($digits, null, false, false, $expiryValid, $expired, $msg);
        } else {
            $card = self::detectCardType($digits);
            $isTest = self::isKnownTestCard($digits);
            $luhnOk = self::passesLuhn($digits);

            if ($card === null) {
                $msg = 'Unrecognized credit card network prefix.';
                $result = self::buildResult($digits, null, false, $isTest, $expiryValid, $expired, $msg);
            } elseif (!in_array($len, $card['lengths'], true)) {
                $expectedLens = implode('/', $card['lengths']);
                $msg = "Invalid card number length for {$card['niceType']} (expected {$expectedLens} digits).";
                $result = self::buildResult($digits, $card, false, $isTest, $expiryValid, $expired, $msg);
            } elseif (!$luhnOk) {
                $msg = "Invalid {$card['niceType']} card number (failed Luhn checksum).";
                $result = self::buildResult($digits, $card, false, $isTest, $expiryValid, $expired, $msg);
            } else {
                $result = self::buildResult($digits, $card, true, $isTest, $expiryValid, $expired, null);
            }
        }

        if ($payId > 0) {
            self::persistValidationResult($conn, $payId, $result);
        }

        if ($logActivity) {
            $last4 = $result['last4'] ?: substr($digits, -4);
            $brandLabel = $result['brand'] ?: 'Card';
            $statusLabel = $result['is_valid'] ? 'VALID' : 'INVALID';
            $testPart = $result['is_test_card'] ? ' | TEST CARD' : '';
            PaymentVaultGateService::logChargeActivity($conn, [
                'pay_id'      => $payId > 0 ? $payId : null,
                'customer_id' => $customerId,
                'card_last4'  => $last4,
                'action_type' => 'CARD_VALIDATED',
                'status'      => $statusLabel,
                'details'     => "Validated {$brandLabel} •••• {$last4} locally: {$statusLabel}{$testPart}",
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
    }

    /**
     * Detects the highest-specificity matching card network using Braintree prefix rules.
     */
    public static function detectCardType(string $digits): ?array
    {
        if ($digits === '' || !ctype_digit($digits)) {
            return null;
        }

        $bestCard = null;
        $bestStrength = 0;

        foreach (self::CARD_TYPES as $card) {
            $cardStrength = 0;
            foreach ($card['patterns'] as $pattern) {
                $strength = self::matchPatternStrength($digits, $pattern);
                if ($strength > $cardStrength) {
                    $cardStrength = $strength;
                }
            }
            if ($cardStrength > $bestStrength) {
                $bestStrength = $cardStrength;
                $bestCard = $card;
                $bestCard['matchStrength'] = $cardStrength;
            }
        }

        return $bestCard;
    }

    public static function isKnownTestCard(string $digits): bool
    {
        return isset(self::KNOWN_TEST_CARDS[$digits]);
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

    private static function matchPatternStrength(string $digits, int|array $pattern): int
    {
        if (is_int($pattern)) {
            $prefixStr = (string)$pattern;
            $pLen = strlen($prefixStr);
            if (strlen($digits) >= $pLen && substr($digits, 0, $pLen) === $prefixStr) {
                return $pLen;
            }
            return 0;
        }

        $min = (int)$pattern[0];
        $max = (int)$pattern[1];
        $pLen = strlen((string)$min);
        if (strlen($digits) < $pLen) {
            return 0;
        }
        $prefixInt = (int)substr($digits, 0, $pLen);
        return ($prefixInt >= $min && $prefixInt <= $max) ? $pLen : 0;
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

    private static function buildResult(
        string $digits,
        ?array $card,
        bool $isValid,
        bool $isTestCard,
        ?bool $expiryValid,
        ?bool $expired,
        ?string $error
    ): array {
        $len = strlen($digits);
        $last4 = $len >= 4 ? substr($digits, -4) : $digits;
        $bin = $len >= 6 ? substr($digits, 0, 6) : '';
        $masked = $last4 !== '' ? (str_repeat('*', max(0, $len - 4)) . $last4) : '';
        $brand = $card['niceType'] ?? '';
        $code = $card['code'] ?? ['name' => 'CVV', 'size' => 3];

        $isPotentiallyValid = $isValid || ($card !== null && $len <= max($card['lengths']));
        $riskLevel = (!$isValid || $expired === true)
            ? 'high'
            : ($isTestCard ? 'medium' : 'low');

        return [
            'is_valid'             => $isValid,
            'is_potentially_valid' => $isPotentiallyValid,
            'brand'                => $brand,
            'type'                 => $card['type'] ?? '',
            'nice_type'            => $brand,
            'masked_number'        => $masked,
            'bin'                  => $bin,
            'last4'                => $last4,
            'is_test_card'         => $isTestCard,
            'risk_score'           => null,
            'risk_level'           => $riskLevel,
            'issuer_name'          => '',
            'issuer_country'       => '',
            'issuer_country_code'  => '',
            'card_type'            => '',
            'is_prepaid'           => false,
            'is_commercial'        => false,
            'level'                => '',
            'expiry_valid'         => $expiryValid,
            'expired'              => $expired,
            'code_name'            => $code['name'],
            'code_size'            => (int)$code['size'],
            'gaps'                 => $card['gaps'] ?? [4, 8, 12],
            'lengths'              => $card['lengths'] ?? [16],
            'validated_at'         => (new DateTimeImmutable('now', new DateTimeZone('UTC')))->format('Y-m-d H:i:s'),
            'engine'               => 'local',
            'cached'               => false,
            'error'                => $error,
        ];
    }
}
