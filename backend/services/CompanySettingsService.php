<?php

namespace Mdash\Services;

use Mdash\Database\Connection;
use mysqli;

require_once MDASH_BACKEND_ROOT . '/access/UploadGuard.php';

/**
 * Pure-PHP Website & Company Settings Service
 * Stores branding, website name, logo, address, contact, and tax metadata in `system_settings`.
 */
class CompanySettingsService
{
    private const SETTING_KEY = 'company_settings';
    private const LOGO_STORAGE_SUBDIR = 'branding';

    private static ?array $requestCache = null;

    private const US_STATE_ABBR = [
        'ALABAMA' => 'AL', 'ALASKA' => 'AK', 'ARIZONA' => 'AZ', 'ARKANSAS' => 'AR',
        'CALIFORNIA' => 'CA', 'COLORADO' => 'CO', 'CONNECTICUT' => 'CT', 'DELAWARE' => 'DE',
        'DISTRICT OF COLUMBIA' => 'DC', 'FLORIDA' => 'FL', 'GEORGIA' => 'GA', 'HAWAII' => 'HI',
        'IDAHO' => 'ID', 'ILLINOIS' => 'IL', 'INDIANA' => 'IN', 'IOWA' => 'IA',
        'KANSAS' => 'KS', 'KENTUCKY' => 'KY', 'LOUISIANA' => 'LA', 'MAINE' => 'ME',
        'MARYLAND' => 'MD', 'MASSACHUSETTS' => 'MA', 'MICHIGAN' => 'MI', 'MINNESOTA' => 'MN',
        'MISSISSIPPI' => 'MS', 'MISSOURI' => 'MO', 'MONTANA' => 'MT', 'NEBRASKA' => 'NE',
        'NEVADA' => 'NV', 'NEW HAMPSHIRE' => 'NH', 'NEW JERSEY' => 'NJ', 'NEW MEXICO' => 'NM',
        'NEW YORK' => 'NY', 'NORTH CAROLINA' => 'NC', 'NORTH DAKOTA' => 'ND', 'OHIO' => 'OH',
        'OKLAHOMA' => 'OK', 'OREGON' => 'OR', 'PENNSYLVANIA' => 'PA', 'PUERTO RICO' => 'PR',
        'RHODE ISLAND' => 'RI', 'SOUTH CAROLINA' => 'SC', 'SOUTH DAKOTA' => 'SD', 'TENNESSEE' => 'TN',
        'TEXAS' => 'TX', 'UTAH' => 'UT', 'VERMONT' => 'VT', 'VIRGINIA' => 'VA',
        'WASHINGTON' => 'WA', 'WEST VIRGINIA' => 'WV', 'WISCONSIN' => 'WI', 'WYOMING' => 'WY',
    ];

    public static function defaults(): array
    {
        return [
            'website_name'         => 'MDash & OneUp ERP',
            'company_name'         => 'Medical General Products, LLC',
            'address_line1'        => '7211 Austin Street',
            'address_line2'        => '',
            'address_line3'        => '',
            'city'                 => 'Forest Hills',
            'state'                => 'New York',
            'zip_code'             => '11375',
            'country'              => 'United States',
            'phone'                => '(888) 803-6975',
            'fax'                  => '(917) 512-6124',
            'email'                => '',
            'support_email'        => '',
            'admin_email'          => '',
            'website'              => 'www.mgpwholesale.com',
            'ein'                  => '81-2087521',
            'sales_tax_number'     => '',
            'incorporation_status'       => 'None',
            'recycle_bin_retention_days' => 30,
            'logo_filename'              => '',
            'logo_updated_at'            => '',
            'updated_at'                 => '',
        ];
    }

    public static function clearCache(): void
    {
        self::$requestCache = null;
    }

    public static function ensureSchema(mysqli $conn): void
    {
        Connection::runSchemaOnce($conn, 'schema_v_company_settings', '1', static function (mysqli $db): void {
            if (!Connection::tableExists($db, 'system_settings')) {
                try {
                    @$db->query("
                        CREATE TABLE IF NOT EXISTS `system_settings` (
                            `setting_key` VARCHAR(100) NOT NULL PRIMARY KEY,
                            `setting_value` TEXT NULL,
                            `updated_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
                        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
                    ");
                } catch (\Throwable $e) {
                    // Ignore cleanly if DDL is restricted
                }
                return;
            }

            // Legacy installs from 01_schema_all_tables.sql had VARCHAR(255) which truncates settings JSON
            try {
                $colRes = @$db->query("SHOW COLUMNS FROM `system_settings` LIKE 'setting_value'");
                if ($colRes instanceof \mysqli_result) {
                    $colRow = $colRes->fetch_assoc();
                    $colRes->free();
                    $colType = strtolower((string)($colRow['Type'] ?? ''));
                    if ($colType !== '' && strpos($colType, 'varchar') !== false) {
                        if (!@$db->query('ALTER TABLE `system_settings` MODIFY COLUMN `setting_value` TEXT NULL')) {
                            error_log('CompanySettingsService schema widen failed: ' . $db->error);
                        }
                    }
                }
            } catch (\Throwable $e) {
                error_log('CompanySettingsService schema check skipped: ' . $e->getMessage());
            }
        });
    }

    public static function getSettings(mysqli $conn, bool $publicOnly = false, bool $includeAdminFields = false): array
    {
        if (self::$requestCache === null) {
            $data = self::defaults();
            if (Connection::tableExists($conn, 'system_settings')) {
                $row = Connection::fetchOne(
                    $conn,
                    'SELECT setting_value, updated_at FROM system_settings WHERE setting_key = ? LIMIT 1',
                    's',
                    [self::SETTING_KEY]
                );
                if ($row && !empty($row['setting_value'])) {
                    $decoded = json_decode((string)$row['setting_value'], true);
                    if (is_array($decoded)) {
                        $data = self::mergeRaw($decoded, $data);
                    }
                    $data['updated_at'] = (string)($row['updated_at'] ?? '');
                }
            }

            $logoPath = self::resolveCustomLogoPath((string)($data['logo_filename'] ?? ''));
            $hasCustomLogo = ($logoPath !== null);
            if (!$hasCustomLogo) {
                $data['logo_filename'] = '';
            }
            $logoVersion = $hasCustomLogo
                ? ((string)($data['logo_updated_at'] ?? '') ?: (string)@filemtime($logoPath) ?: '1')
                : 'default';

            $data['has_custom_logo'] = $hasCustomLogo;
            $data['logo_version'] = $logoVersion;
            $data['logo_url'] = $hasCustomLogo
                ? ('/api/company_settings?action=logo&v=' . rawurlencode($logoVersion))
                : '/pics/mgp-clear.png';
            $data['formatted_address'] = self::formatDocumentAddressBlock($data);
            $data['single_line_address'] = self::formatSingleLineAddress($data);

            self::$requestCache = $data;
        }

        $full = self::$requestCache;
        if ($publicOnly) {
            return [
                'website_name'    => $full['website_name'],
                'company_name'    => $full['company_name'],
                'support_email'   => $full['support_email'],
                'website'         => $full['website'],
                'has_custom_logo' => $full['has_custom_logo'],
                'logo_version'    => $full['logo_version'],
                'logo_url'        => $full['logo_url'],
            ];
        }

        // Never leak server storage filename directly; restrict private admin/OTP email to ADMIN role
        $out = $full;
        unset($out['logo_filename']);
        if (!$includeAdminFields) {
            unset($out['admin_email']);
        }
        return $out;
    }

    public static function getSupportEmail(mysqli $conn): string
    {
        $settings = self::getSettings($conn, false, false);
        foreach (['support_email', 'email'] as $key) {
            $candidate = strtolower(trim((string)($settings[$key] ?? '')));
            if ($candidate !== '' && filter_var($candidate, FILTER_VALIDATE_EMAIL)) {
                return $candidate;
            }
        }
        return '';
    }

    public static function getAdminSecurityEmail(mysqli $conn): string
    {
        $settings = self::getSettings($conn, false, true);
        $configured = strtolower(trim((string)($settings['admin_email'] ?? '')));
        if ($configured !== '' && filter_var($configured, FILTER_VALIDATE_EMAIL)) {
            return $configured;
        }
        if (function_exists('mdash_email_config')) {
            $cfgEmail = strtolower(trim((string)(mdash_email_config()['admin_email'] ?? '')));
            if ($cfgEmail !== '' && filter_var($cfgEmail, FILTER_VALIDATE_EMAIL)) {
                return $cfgEmail;
            }
        }
        return '';
    }

    public static function getLogoFilePath(mysqli $conn): ?string
    {
        if (self::$requestCache === null) {
            self::getSettings($conn, false);
        }
        $fname = (string)(self::$requestCache['logo_filename'] ?? '');
        return self::resolveCustomLogoPath($fname);
    }

    public static function getDefaultPublicLogoPath(): ?string
    {
        $candidates = [];
        if (defined('MDASH_PUBLIC_ROOT')) {
            $candidates[] = rtrim(MDASH_PUBLIC_ROOT, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . 'pics' . DIRECTORY_SEPARATOR . 'mgp-clear.png';
        }
        if (defined('MDASH_ROOT')) {
            $candidates[] = rtrim(MDASH_ROOT, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . 'public' . DIRECTORY_SEPARATOR . 'pics' . DIRECTORY_SEPARATOR . 'mgp-clear.png';
        }
        foreach ($candidates as $path) {
            if (@is_file($path)) {
                return $path;
            }
        }
        return null;
    }

    public static function saveSettings(mysqli $conn, array $input, ?array $logoFile = null): array
    {
        self::ensureSchema($conn);
        $current = self::getRawStored($conn);

        $str = static function (string $key, int $maxLen, string $fallback) use ($input): string {
            if (!array_key_exists($key, $input)) {
                return $fallback;
            }
            return mb_substr(trim((string)$input[$key]), 0, $maxLen);
        };

        $websiteName = $str('website_name', 120, (string)$current['website_name']);
        if ($websiteName === '') {
            throw new \InvalidArgumentException('Website Name is required.');
        }
        $companyName = $str('company_name', 180, (string)$current['company_name']);
        if ($companyName === '') {
            throw new \InvalidArgumentException('Company Name is required.');
        }
        $country = $str('country', 100, (string)$current['country']);
        if ($country === '') {
            throw new \InvalidArgumentException('Country is required.');
        }

        $email = $str('email', 160, (string)$current['email']);
        if ($email !== '' && !filter_var($email, FILTER_VALIDATE_EMAIL)) {
            throw new \InvalidArgumentException('Please enter a valid company email address.');
        }

        $supportEmail = strtolower($str('support_email', 160, (string)$current['support_email']));
        if ($supportEmail !== '' && !filter_var($supportEmail, FILTER_VALIDATE_EMAIL)) {
            throw new \InvalidArgumentException('Please enter a valid IT / Support email address.');
        }

        $adminEmail = strtolower($str('admin_email', 160, (string)$current['admin_email']));
        if ($adminEmail !== '' && !filter_var($adminEmail, FILTER_VALIDATE_EMAIL)) {
            throw new \InvalidArgumentException('Please enter a valid Admin / OTP email address.');
        }

        $priorStoredAdminEmail = strtolower(trim((string)($current['admin_email'] ?? '')));
        $priorEffectiveAdminEmail = self::getAdminSecurityEmail($conn);
        if ($adminEmail !== $priorStoredAdminEmail) {
            self::verifyAdminEmailChangeStepUp($conn, $input, $priorEffectiveAdminEmail);
        }

        $rawRetention = array_key_exists('recycle_bin_retention_days', $input)
            ? (int)$input['recycle_bin_retention_days']
            : (int)($current['recycle_bin_retention_days'] ?? 30);
        if (!in_array($rawRetention, RecycleBinService::ALLOWED_RETENTION_DAYS, true)) {
            $rawRetention = 30;
        }
        $priorRetention = (int)($current['recycle_bin_retention_days'] ?? 30);

        $next = [
            'website_name'               => $websiteName,
            'company_name'               => $companyName,
            'address_line1'              => $str('address_line1', 200, (string)$current['address_line1']),
            'address_line2'              => $str('address_line2', 200, (string)$current['address_line2']),
            'address_line3'              => $str('address_line3', 200, (string)$current['address_line3']),
            'city'                       => $str('city', 120, (string)$current['city']),
            'state'                      => $str('state', 120, (string)$current['state']),
            'zip_code'                   => $str('zip_code', 40, (string)$current['zip_code']),
            'country'                    => $country,
            'phone'                      => $str('phone', 60, (string)$current['phone']),
            'fax'                        => $str('fax', 60, (string)$current['fax']),
            'email'                      => $email,
            'support_email'              => $supportEmail,
            'admin_email'                => $adminEmail,
            'website'                    => $str('website', 200, (string)$current['website']),
            'ein'                        => $str('ein', 60, (string)$current['ein']),
            'sales_tax_number'           => $str('sales_tax_number', 80, (string)$current['sales_tax_number']),
            'incorporation_status'       => $str('incorporation_status', 80, (string)$current['incorporation_status']) ?: 'None',
            'recycle_bin_retention_days' => $rawRetention,
            'logo_filename'              => (string)($current['logo_filename'] ?? ''),
            'logo_updated_at'            => (string)($current['logo_updated_at'] ?? ''),
        ];

        $removeLogo = filter_var($input['remove_logo'] ?? false, FILTER_VALIDATE_BOOLEAN);
        if ($removeLogo && (!$logoFile || ($logoFile['error'] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_NO_FILE)) {
            self::deleteLogoFile((string)$next['logo_filename']);
            $next['logo_filename'] = '';
            $next['logo_updated_at'] = '';
        }

        if ($logoFile !== null && isset($logoFile['error']) && $logoFile['error'] !== UPLOAD_ERR_NO_FILE) {
            $newFilename = self::storeUploadedLogo($logoFile);
            if ($next['logo_filename'] !== '' && $next['logo_filename'] !== $newFilename) {
                self::deleteLogoFile((string)$next['logo_filename']);
            }
            $next['logo_filename'] = $newFilename;
            $next['logo_updated_at'] = (string)time();
        }

        if (!Connection::tableExists($conn, 'system_settings')) {
            throw new \RuntimeException('System settings table could not be initialized.');
        }

        $json = json_encode($next, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        if ($json === false) {
            throw new \RuntimeException('Failed to encode company settings payload.');
        }

        $existingRow = Connection::fetchOne(
            $conn,
            'SELECT setting_key FROM system_settings WHERE setting_key = ? LIMIT 1',
            's',
            [self::SETTING_KEY]
        );
        if ($existingRow) {
            Connection::execute(
                $conn,
                'UPDATE system_settings SET setting_value = ? WHERE setting_key = ?',
                'ss',
                [(string)$json, self::SETTING_KEY]
            );
        } else {
            Connection::execute(
                $conn,
                'INSERT INTO system_settings (setting_key, setting_value) VALUES (?, ?)',
                'ss',
                [self::SETTING_KEY, (string)$json]
            );
        }

        if ($adminEmail !== $priorStoredAdminEmail) {
            unset($_SESSION['admin_email_change_otp']);
            $actorName = (string)($_SESSION['full_name'] ?? $_SESSION['username'] ?? 'Admin');
            AuditLogService::writeActivity(
                $conn,
                "{$actorName} changed Admin / OTP security email from '" . ($priorStoredAdminEmail ?: 'unset') . "' to '" . ($adminEmail ?: 'unset') . "'.",
                'Security'
            );
            if ($priorEffectiveAdminEmail !== '' && $priorEffectiveAdminEmail !== $adminEmail) {
                self::notifyPriorAdminEmailChanged($priorEffectiveAdminEmail, $adminEmail, $actorName);
            }
        }

        // Verify the full JSON persisted cleanly (catches silent VARCHAR(255) truncation in non-strict MySQL)
        $verifyRow = Connection::fetchOne(
            $conn,
            'SELECT setting_value FROM system_settings WHERE setting_key = ? LIMIT 1',
            's',
            [self::SETTING_KEY]
        );
        $verifyDecoded = $verifyRow ? json_decode((string)($verifyRow['setting_value'] ?? ''), true) : null;
        if (!is_array($verifyDecoded)) {
            throw new \RuntimeException(
                'Settings payload was truncated by database column system_settings.setting_value. Please run migration 013_pci_cvv_and_aging_permissions.sql in phpMyAdmin to change setting_value to TEXT.'
            );
        }

        self::clearCache();
        if ($rawRetention !== $priorRetention) {
            try {
                RecycleBinService::recalculateExpirations($conn, $rawRetention);
            } catch (\Throwable $e) {
                error_log('CompanySettingsService recycle bin retention recalc error: ' . $e->getMessage());
            }
        }
        $actor = (string)($_SESSION['full_name'] ?? $_SESSION['username'] ?? 'Admin');
        AuditLogService::writeActivity($conn, "{$actor} updated website & company settings ({$websiteName} / {$companyName}).", 'Settings');

        return self::getSettings($conn, false, true);
    }

    public static function streamLogo(mysqli $conn): void
    {
        $path = self::getLogoFilePath($conn);
        $isCustom = ($path !== null);
        if ($path === null) {
            $path = self::getDefaultPublicLogoPath();
        }
        if ($path === null || !is_file($path)) {
            http_response_code(404);
            exit('Logo not found.');
        }

        $mime = mdash_detect_stream_mime($path);
        if (!in_array($mime, ['image/png', 'image/jpeg', 'image/gif', 'image/webp'], true)) {
            $mime = 'image/png';
        }

        while (ob_get_level() > 0) {
            @ob_end_clean();
        }

        $hasVersion = isset($_GET['v']) && trim((string)$_GET['v']) !== '' && trim((string)$_GET['v']) !== 'default';
        header('X-Content-Type-Options: nosniff');
        header('Content-Type: ' . $mime);
        header('Content-Length: ' . (string)filesize($path));
        header('Cache-Control: ' . ($isCustom && $hasVersion ? 'public, max-age=31536000, immutable' : 'no-cache, must-revalidate'));

        readfile($path);
        exit;
    }

    public static function formatCityStateZip(array $settings): string
    {
        $city = trim((string)($settings['city'] ?? ''));
        $state = trim((string)($settings['state'] ?? ''));
        $zip = trim((string)($settings['zip_code'] ?? ''));
        $country = trim((string)($settings['country'] ?? ''));

        $stateDisplay = $state;
        if ($state !== '' && (strcasecmp($country, 'United States') === 0 || $country === '')) {
            $upperState = strtoupper($state);
            if (isset(self::US_STATE_ABBR[$upperState])) {
                $stateDisplay = self::US_STATE_ABBR[$upperState];
            }
        }

        $parts = [];
        if ($city !== '') {
            $parts[] = $city;
        }
        if ($stateDisplay !== '') {
            $parts[] = $stateDisplay;
        }
        $line = implode(($city !== '' && $stateDisplay !== '') ? ', ' : ' ', $parts);
        if ($zip !== '') {
            $line = trim($line . ' ' . $zip);
        }
        return $line;
    }

    public static function formatStreetLines(array $settings): array
    {
        $lines = [];
        foreach (['address_line1', 'address_line2', 'address_line3'] as $k) {
            $v = trim((string)($settings[$k] ?? ''));
            if ($v !== '') {
                $lines[] = $v;
            }
        }
        return $lines;
    }

    public static function formatSingleLineAddress(array $settings): string
    {
        $parts = self::formatStreetLines($settings);
        $csz = self::formatCityStateZip($settings);
        if ($csz !== '') {
            $parts[] = $csz;
        }
        $country = trim((string)($settings['country'] ?? ''));
        if ($country !== '' && strcasecmp($country, 'United States') !== 0 && strcasecmp($country, 'USA') !== 0) {
            $parts[] = $country;
        }
        return implode(', ', $parts);
    }

    public static function formatDocumentAddressBlock(array $settings): string
    {
        $lines = self::formatStreetLines($settings);
        $csz = self::formatCityStateZip($settings);
        if ($csz !== '') {
            $lines[] = $csz;
        }
        $country = trim((string)($settings['country'] ?? ''));
        if ($country !== '' && strcasecmp($country, 'United States') !== 0 && strcasecmp($country, 'USA') !== 0) {
            $lines[] = $country;
        }

        $phone = trim((string)($settings['phone'] ?? ''));
        $fax = trim((string)($settings['fax'] ?? ''));
        $email = trim((string)($settings['email'] ?? ''));
        $website = trim((string)($settings['website'] ?? ''));

        if ($phone !== '') {
            $lines[] = 'Phone : ' . $phone;
        }
        if ($fax !== '') {
            $lines[] = 'Fax : ' . $fax;
        }
        if ($email !== '') {
            $lines[] = 'Email : ' . $email;
        }
        if ($website !== '') {
            $lines[] = 'Website : ' . $website;
        }

        return implode("\n", $lines);
    }

    public static function formatContactLine(array $settings, bool $includeEmail = false): string
    {
        $parts = [];
        $phone = trim((string)($settings['phone'] ?? ''));
        $fax = trim((string)($settings['fax'] ?? ''));
        $email = trim((string)($settings['email'] ?? ''));
        $website = trim((string)($settings['website'] ?? ''));

        if ($phone !== '') {
            $parts[] = 'Phone: ' . $phone;
        }
        if ($fax !== '') {
            $parts[] = 'Fax: ' . $fax;
        }
        if ($includeEmail && $email !== '') {
            $parts[] = 'Email: ' . $email;
        }
        if ($website !== '') {
            $parts[] = $website;
        }
        return implode('  |  ', $parts);
    }

    public static function formatDefaultDocumentFooter(array $settings, string $docType): string
    {
        $cleanType = strtolower(trim($docType));
        $companyName = trim((string)($settings['company_name'] ?? '')) ?: 'Medical General Products, LLC';
        $addrLines = self::formatStreetLines($settings);
        $csz = self::formatCityStateZip($settings);
        if ($csz !== '') {
            $addrLines[] = $csz;
        }
        $addrStr = implode("\n", $addrLines);

        if ($cleanType === 'cm') {
            $head = "Store Credit Memo issued by {$companyName}";
            return $addrStr !== ''
                ? "{$head}\n{$addrStr}\nAvailable credit may be applied toward open or future invoices."
                : "{$head}\nAvailable credit may be applied toward open or future invoices.";
        }

        $body = $addrStr !== '' ? "{$companyName}\n{$addrStr}" : $companyName;
        return "PLEASE SEND ALL PAYMENTS TO:\n{$body}\n\nWe also accept Master Card, Visa, Discover and American Express.";
    }

    private static function getRawStored(mysqli $conn): array
    {
        $defaults = self::defaults();
        if (!Connection::tableExists($conn, 'system_settings')) {
            return $defaults;
        }
        $row = Connection::fetchOne(
            $conn,
            'SELECT setting_value FROM system_settings WHERE setting_key = ? LIMIT 1',
            's',
            [self::SETTING_KEY]
        );
        if ($row && !empty($row['setting_value'])) {
            $decoded = json_decode((string)$row['setting_value'], true);
            if (is_array($decoded)) {
                return self::mergeRaw($decoded, $defaults);
            }
        }
        return $defaults;
    }

    private static function mergeRaw(array $decoded, array $base): array
    {
        $keys = array_keys($base);
        foreach ($keys as $key) {
            if ($key === 'updated_at') {
                continue;
            }
            if ($key === 'recycle_bin_retention_days') {
                if (array_key_exists($key, $decoded) && is_numeric($decoded[$key])) {
                    $days = (int)$decoded[$key];
                    $base[$key] = in_array($days, RecycleBinService::ALLOWED_RETENTION_DAYS, true) ? $days : 30;
                }
                continue;
            }
            if (array_key_exists($key, $decoded)) {
                $base[$key] = trim((string)$decoded[$key]);
            }
        }
        if ($base['website_name'] === '') {
            $base['website_name'] = self::defaults()['website_name'];
        }
        if ($base['company_name'] === '') {
            $base['company_name'] = self::defaults()['company_name'];
        }
        if ($base['country'] === '') {
            $base['country'] = self::defaults()['country'];
        }
        if ($base['incorporation_status'] === '') {
            $base['incorporation_status'] = 'None';
        }
        return $base;
    }

    private static function resolveCustomLogoPath(string $filename): ?string
    {
        $clean = basename(trim($filename));
        if ($clean === '' || $clean === '.' || $clean === '..') {
            return null;
        }
        $dir = mdash_storage_path(self::LOGO_STORAGE_SUBDIR);
        return mdash_resolve_safe_path($dir, $clean);
    }

    private static function deleteLogoFile(string $filename): void
    {
        $path = self::resolveCustomLogoPath($filename);
        if ($path !== null && is_file($path)) {
            @unlink($path);
        }
    }

    private static function storeUploadedLogo(array $file): string
    {
        $check = mdash_validate_image_upload($file, 5242880);
        if (empty($check['ok'])) {
            throw new \InvalidArgumentException((string)($check['error'] ?? 'Invalid logo image file.'));
        }

        $dir = mdash_storage_path(self::LOGO_STORAGE_SUBDIR);
        $ext = (string)$check['ext'];
        $mime = (string)$check['mime'];
        $token = bin2hex(random_bytes(8));

        // Normalize via GD into a non-interlaced 8-bit PNG (or resized JPEG) so both
        // browsers and FPDF 1.8 render the logo reliably without interlacing/16-bit errors.
        if (function_exists('imagecreatefromstring') && function_exists('imagepng')) {
            $rawBytes = @file_get_contents((string)$file['tmp_name']);
            $srcImg = ($rawBytes !== false) ? @imagecreatefromstring($rawBytes) : false;
            if ($srcImg !== false) {
                if (function_exists('imagepalettetotruecolor') && !imageistruecolor($srcImg)) {
                    @imagepalettetotruecolor($srcImg);
                }
                $srcW = imagesx($srcImg);
                $srcH = imagesy($srcImg);
                $maxDim = 1200;
                $targetImg = $srcImg;

                if ($srcW > $maxDim || $srcH > $maxDim) {
                    $scale = min($maxDim / max(1, $srcW), $maxDim / max(1, $srcH));
                    $dstW = max(1, (int)round($srcW * $scale));
                    $dstH = max(1, (int)round($srcH * $scale));
                    $resized = imagecreatetruecolor($dstW, $dstH);
                    if ($resized !== false) {
                        imagealphablending($resized, false);
                        imagesavealpha($resized, true);
                        $transparent = imagecolorallocatealpha($resized, 0, 0, 0, 127);
                        imagefilledrectangle($resized, 0, 0, $dstW, $dstH, $transparent);
                        imagecopyresampled($resized, $srcImg, 0, 0, 0, 0, $dstW, $dstH, $srcW, $srcH);
                        $targetImg = $resized;
                    }
                }

                // Keep JPEG as JPEG when opaque and small; convert PNG/GIF/WEBP/large images to clean non-interlaced PNG
                if ($mime === 'image/jpeg' && $targetImg === $srcImg && filesize((string)$file['tmp_name']) <= 1048576) {
                    imageinterlace($targetImg, 0);
                    $destName = "company_logo_{$token}.jpg";
                    $destPath = $dir . DIRECTORY_SEPARATOR . $destName;
                    $saved = @imagejpeg($targetImg, $destPath, 92);
                } else {
                    imagealphablending($targetImg, false);
                    imagesavealpha($targetImg, true);
                    imageinterlace($targetImg, 0);
                    $destName = "company_logo_{$token}.png";
                    $destPath = $dir . DIRECTORY_SEPARATOR . $destName;
                    $saved = @imagepng($targetImg, $destPath, 6);
                }

                if ($targetImg !== $srcImg) {
                    imagedestroy($targetImg);
                }
                imagedestroy($srcImg);

                if (!empty($saved) && is_file($destPath)) {
                    @chmod($destPath, 0644);
                    return $destName;
                }
            }
        }

        // Fail closed if GD is unavailable or re-encoding failed
        throw new \RuntimeException('Image processing library (GD) failed or is unavailable; cannot safely process uploaded logo.');
    }

    public static function requestAdminEmailChangeOtp(mysqli $conn, string $currentPassword): array
    {
        $userId = (int)($_SESSION['user_id'] ?? 0);
        if ($userId <= 0) {
            throw new \RuntimeException('Session expired. Please log in again.', 401);
        }
        $rl = mdash_rate_limit_check($conn, 'admin_email_otp_req', (string)$userId);
        if ($rl['blocked']) {
            $mins = max(1, (int)ceil($rl['retry_after'] / 60));
            throw new \RuntimeException("Too many verification requests. Please try again in {$mins} minute(s).", 429);
        }

        self::verifyCurrentAdminPassword($conn, $userId, $currentPassword);

        $priorAdmin = self::getAdminSecurityEmail($conn);
        if ($priorAdmin === '' || !filter_var($priorAdmin, FILTER_VALIDATE_EMAIL)) {
            return ['otp_required' => false, 'message' => 'No prior Admin / OTP email configured; password confirmation verified.'];
        }

        $emailCfg = function_exists('mdash_email_config') ? mdash_email_config() : [];
        $smtpUser = (string)($emailCfg['username'] ?? '');
        $smtpPass = (string)($emailCfg['password'] ?? '');
        if (!class_exists(\PHPMailer\PHPMailer\PHPMailer::class) || $smtpUser === '' || $smtpPass === '') {
            throw new \RuntimeException('SMTP email credentials are required to confirm Admin / OTP email changes.');
        }

        $otp = (string)random_int(100000, 999999);
        $actor = (string)($_SESSION['full_name'] ?? $_SESSION['username'] ?? 'Admin');
        $safeActor = htmlspecialchars($actor, ENT_QUOTES, 'UTF-8');

        $mail = new \PHPMailer\PHPMailer\PHPMailer(true);
        try {
            $mail->isSMTP();
            $mail->Host       = (string)($emailCfg['host'] ?? 'smtp.gmail.com');
            $mail->SMTPAuth   = true;
            $mail->Username   = $smtpUser;
            $mail->Password   = $smtpPass;
            $port             = (int)($emailCfg['port'] ?? 587);
            $mail->SMTPSecure = ($port === 465) ? \PHPMailer\PHPMailer\PHPMailer::ENCRYPTION_SMTPS : \PHPMailer\PHPMailer\PHPMailer::ENCRYPTION_STARTTLS;
            $mail->Port       = $port;
            $mail->Timeout    = 15;
            $mail->setFrom($smtpUser, 'MDASH SECURITY');
            $mail->addAddress($priorAdmin);
            $mail->isHTML(true);
            $mail->Subject = 'MDASH Security Confirmation: Change Admin / OTP Email';
            $mail->Body = "<p><strong>Admin / OTP Email Change Request</strong></p><p>{$safeActor} requested to change the system Admin / OTP email.</p><p>Confirmation code: <strong style='font-size:20px;letter-spacing:2px;'>{$otp}</strong> (expires in 10 minutes).</p>";
            $mail->send();
        } catch (\Throwable $e) {
            error_log('Admin email change OTP mail error: ' . ($mail->ErrorInfo ?: $e->getMessage()));
            throw new \RuntimeException('Could not send verification OTP to the current Admin / OTP email.');
        }

        $_SESSION['admin_email_change_otp'] = [
            'hash'       => password_hash($otp, PASSWORD_DEFAULT),
            'expires_at' => time() + 600,
            'attempts'   => 0,
        ];
        $hits = mdash_rate_limit_hit($conn, 'admin_email_otp_req', (string)$userId, 0, 900);
        if ($hits >= 5) {
            mdash_rate_limit_set_lock($conn, 'admin_email_otp_req', (string)$userId, 900);
        }

        return ['otp_required' => true, 'sent_to' => $priorAdmin];
    }

    private static function verifyCurrentAdminPassword(mysqli $conn, int $userId, string $password): void
    {
        if (trim($password) === '') {
            throw new \RuntimeException('Current login password is required to modify Admin / OTP email.', 403);
        }
        $rl = mdash_rate_limit_check($conn, 'admin_email_pwd', (string)$userId);
        if ($rl['blocked']) {
            $mins = max(1, (int)ceil($rl['retry_after'] / 60));
            throw new \RuntimeException("Too many failed password attempts. Please try again in {$mins} minute(s).", 429);
        }
        $uRow = Connection::fetchOne($conn, 'SELECT emp_pass FROM user WHERE emp_id = ? LIMIT 1', 'i', [$userId]);
        $check = $uRow ? AuthService::verifyUserPasswordValue($password, (string)($uRow['emp_pass'] ?? '')) : ['matched' => false];
        if (empty($check['matched'])) {
            $hits = mdash_rate_limit_hit($conn, 'admin_email_pwd', (string)$userId, 0, 900);
            if ($hits >= 5) {
                mdash_rate_limit_set_lock($conn, 'admin_email_pwd', (string)$userId, 900);
            }
            throw new \RuntimeException('Incorrect current login password.', 403);
        }
        mdash_rate_limit_reset($conn, 'admin_email_pwd', (string)$userId);
    }

    private static function verifyAdminEmailChangeStepUp(mysqli $conn, array $input, string $priorAdminEmail): void
    {
        $userId = (int)($_SESSION['user_id'] ?? 0);
        if ($userId <= 0) {
            throw new \RuntimeException('Session expired. Please log in again.', 401);
        }
        self::verifyCurrentAdminPassword($conn, $userId, (string)($input['current_password'] ?? ''));

        if ($priorAdminEmail === '') {
            return;
        }
        $otpEntered = trim((string)($input['admin_email_otp'] ?? ''));
        $rec = $_SESSION['admin_email_change_otp'] ?? null;
        if (!is_array($rec) || time() > (int)($rec['expires_at'] ?? 0)) {
            unset($_SESSION['admin_email_change_otp']);
            throw new \RuntimeException('A verification OTP sent to the current Admin / OTP email is required before changing it.', 403);
        }
        if ((int)($rec['attempts'] ?? 0) >= 5) {
            unset($_SESSION['admin_email_change_otp']);
            throw new \RuntimeException('Too many invalid OTP attempts. Please request a new confirmation OTP.', 429);
        }
        if (!preg_match('/^\d{6}$/', $otpEntered) || !password_verify($otpEntered, (string)($rec['hash'] ?? ''))) {
            $_SESSION['admin_email_change_otp']['attempts'] = (int)($rec['attempts'] ?? 0) + 1;
            throw new \RuntimeException('Invalid confirmation OTP for Admin / OTP email change.', 403);
        }
    }

    private static function notifyPriorAdminEmailChanged(string $priorEmail, string $newEmail, string $actorName): void
    {
        if (!class_exists(\PHPMailer\PHPMailer\PHPMailer::class) || !function_exists('mdash_email_config')) {
            return;
        }
        $cfg = mdash_email_config();
        if (empty($cfg['username']) || empty($cfg['password'])) {
            return;
        }
        try {
            $mail = new \PHPMailer\PHPMailer\PHPMailer(true);
            $mail->isSMTP();
            $mail->Host       = (string)($cfg['host'] ?? 'smtp.gmail.com');
            $mail->SMTPAuth   = true;
            $mail->Username   = (string)$cfg['username'];
            $mail->Password   = (string)$cfg['password'];
            $port             = (int)($cfg['port'] ?? 587);
            $mail->SMTPSecure = ($port === 465) ? \PHPMailer\PHPMailer\PHPMailer::ENCRYPTION_SMTPS : \PHPMailer\PHPMailer\PHPMailer::ENCRYPTION_STARTTLS;
            $mail->Port       = $port;
            $mail->Timeout    = 10;
            $mail->setFrom((string)$cfg['username'], 'MDASH SECURITY');
            $mail->addAddress($priorEmail);
            $mail->isHTML(true);
            $mail->Subject = 'MDASH Security Notice: Admin / OTP Email Changed';
            $mail->Body = '<p>The MDASH Admin / OTP email was changed by <strong>'
                . htmlspecialchars($actorName, ENT_QUOTES, 'UTF-8')
                . '</strong> to <strong>'
                . htmlspecialchars($newEmail ?: '(cleared)', ENT_QUOTES, 'UTF-8')
                . '</strong>.</p>';
            $mail->send();
        } catch (\Throwable $e) {
            error_log('Prior admin email alert skipped: ' . $e->getMessage());
        }
    }
}
