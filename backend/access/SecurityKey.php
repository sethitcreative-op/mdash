<?php
/**
 * Encryption Key Loader (External config.php / config.ini / env)
 */

require_once dirname(__DIR__) . '/bootstrap/config.php';

if (!defined('MDASH_ENCRYPTION_KEY_HEX')) {
    $cfg = mdash_config();
    if (empty($cfg['security']['encryption_key'])) {
        error_log('CRITICAL: encryption_key / app_key missing from config');
        throw new RuntimeException('Encryption key not configured. Contact administrator.');
    }
    define('MDASH_ENCRYPTION_KEY_HEX', (string)$cfg['security']['encryption_key']);
}
