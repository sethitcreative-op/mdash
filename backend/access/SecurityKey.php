<?php
/**
 * Encryption Key Loader (External config.ini only)
 */

require_once dirname(__DIR__) . '/bootstrap/config.php';

if (!defined('MDASH_ENCRYPTION_KEY_HEX')) {
    $cfg = mdash_config();
    if (empty($cfg['security']['encryption_key'])) {
        error_log('CRITICAL: encryption_key missing from config.ini');
        throw new RuntimeException('Encryption key not configured. Contact administrator.');
    }
    define('MDASH_ENCRYPTION_KEY_HEX', (string)$cfg['security']['encryption_key']);
}
