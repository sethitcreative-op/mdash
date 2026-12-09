<?php
/**
 * AES-256-GCM Sensitive Value Crypto Helpers
 */

require_once __DIR__ . '/SecurityKey.php';

if (!function_exists('get_app_encryption_key')) {
    function get_app_encryption_key(): string
    {
        if (!defined('MDASH_ENCRYPTION_KEY_HEX')) {
            throw new Exception('Encryption key constant is missing.');
        }

        $keyHex = trim((string)MDASH_ENCRYPTION_KEY_HEX);
        if (!preg_match('/^[a-f0-9]{64}$/i', $keyHex)) {
            throw new Exception('Encryption key must be exactly 64 hexadecimal characters. Current length: ' . strlen($keyHex));
        }

        $key = hex2bin($keyHex);
        if ($key === false) {
            throw new Exception('Invalid encryption key.');
        }

        return $key;
    }
}

if (!function_exists('encrypt_sensitive_value')) {
    function encrypt_sensitive_value(?string $plainText): ?string
    {
        if ($plainText === null || $plainText === '') {
            return null;
        }

        $key = get_app_encryption_key();
        $iv = random_bytes(12);
        $tag = '';

        $cipherText = openssl_encrypt(
            $plainText,
            'aes-256-gcm',
            $key,
            OPENSSL_RAW_DATA,
            $iv,
            $tag
        );

        if ($cipherText === false) {
            throw new Exception('Encryption failed.');
        }

        return base64_encode($iv . $tag . $cipherText);
    }
}

if (!function_exists('decrypt_sensitive_value')) {
    function decrypt_sensitive_value(?string $encryptedValue): ?string
    {
        if ($encryptedValue === null || $encryptedValue === '') {
            return null;
        }

        $decoded = base64_decode($encryptedValue, true);
        if ($decoded === false || strlen($decoded) < 29) {
            return $encryptedValue;
        }

        $iv = substr($decoded, 0, 12);
        $tag = substr($decoded, 12, 16);
        $cipherText = substr($decoded, 28);

        $key = get_app_encryption_key();
        $plainText = openssl_decrypt(
            $cipherText,
            'aes-256-gcm',
            $key,
            OPENSSL_RAW_DATA,
            $iv,
            $tag
        );

        if ($plainText === false) {
            throw new Exception('Decryption failed.');
        }

        return $plainText;
    }
}

if (!function_exists('normalize_digits')) {
    function normalize_digits(?string $value): string
    {
        return preg_replace('/\D+/', '', (string)$value);
    }
}

if (!function_exists('get_last4')) {
    function get_last4(?string $value): ?string
    {
        $digits = normalize_digits($value);
        if ($digits === '') {
            return null;
        }
        return substr($digits, -4);
    }
}
