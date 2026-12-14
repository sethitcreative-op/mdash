-- MDash & OneUp ERP Extension Migration 011 (Idempotent / MariaDB-safe)
-- Ensures system_settings exists and seeds default website/company branding configuration.

SET SQL_MODE = "NO_AUTO_VALUE_ON_ZERO";
SET NAMES utf8mb4;

CREATE TABLE IF NOT EXISTS `system_settings` (
    `setting_key` VARCHAR(100) NOT NULL PRIMARY KEY,
    `setting_value` TEXT NULL,
    `updated_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT IGNORE INTO `system_settings` (`setting_key`, `setting_value`) VALUES (
    'company_settings',
    '{"website_name":"MDash & OneUp ERP","company_name":"Medical General Products, LLC","address_line1":"7211 Austin Street","address_line2":"","address_line3":"","city":"Forest Hills","state":"New York","zip_code":"11375","country":"United States","phone":"(888) 803-6975","fax":"(917) 512-6124","email":"","website":"www.mgpwholesale.com","ein":"81-2087521","sales_tax_number":"","incorporation_status":"None","logo_filename":"","logo_updated_at":""}'
);
