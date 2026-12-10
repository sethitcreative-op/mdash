-- MDash & OneUp ERP Extension Migration 003 (Idempotent / MariaDB-safe)
-- Adds ADMIN_SALES role migration, Lead/Customer stage, Quotes tables,
-- Sales Order submission/verification columns, and Invoice verification/items.

SET SQL_MODE = "NO_AUTO_VALUE_ON_ZERO";
SET NAMES utf8mb4;

-- 1. Migrate Admin Sales accounts (Ann, Daniel, Jessica) to ADMIN_SALES
UPDATE `user`
SET `emp_type` = 'ADMIN_SALES'
WHERE LOWER(TRIM(COALESCE(`email`, ''))) IN (
        'ann.mgpsales@gmail.com',
        'daniel.mgpsales@gmail.com',
        'jessica.mgpsales@gmail.com'
      )
   OR UPPER(TRIM(COALESCE(`emp_name`, ''))) IN (
        'ANN RAMOS',
        'DANIEL PEREZ',
        'JESSICA RAMOS'
      );

-- 2. Customer / Lead Customer stage
ALTER TABLE `customer`
    ADD COLUMN IF NOT EXISTS `customer_stage` VARCHAR(30) NOT NULL DEFAULT 'CUSTOMER' AFTER `pharmacy_status`;

-- 3. Quotes & Quote Line Items
CREATE TABLE IF NOT EXISTS `erp_quotes` (
    `quote_id` INT AUTO_INCREMENT PRIMARY KEY,
    `quote_code` VARCHAR(40) NOT NULL UNIQUE,
    `customer_id` INT NOT NULL,
    `recipient_contact` VARCHAR(150) NULL,
    `shipping_address` TEXT NULL,
    `billing_address` TEXT NULL,
    `quote_date` DATE NOT NULL,
    `expiry_date` DATE NULL,
    `payment_terms` VARCHAR(100) DEFAULT 'Due on receipt',
    `status` VARCHAR(40) NOT NULL DEFAULT 'Draft',
    `discount_rate` DECIMAL(6,2) NOT NULL DEFAULT 0.00,
    `subtotal` DECIMAL(14,2) NOT NULL DEFAULT 0.00,
    `discount_amount` DECIMAL(14,2) NOT NULL DEFAULT 0.00,
    `total_amount` DECIMAL(14,2) NOT NULL DEFAULT 0.00,
    `document_note` TEXT NULL,
    `attachment_file` VARCHAR(255) NULL,
    `converted_so_id` INT NULL,
    `converted_so_code` VARCHAR(40) NULL,
    `created_by` INT NULL,
    `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    `updated_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    INDEX `idx_erp_quote_cust` (`customer_id`),
    INDEX `idx_erp_quote_status` (`status`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS `erp_quote_items` (
    `quote_item_id` INT AUTO_INCREMENT PRIMARY KEY,
    `quote_id` INT NOT NULL,
    `product_id` INT NULL,
    `sku` VARCHAR(80) NULL,
    `description` VARCHAR(255) NOT NULL,
    `pack_qty` DECIMAL(10,2) NOT NULL DEFAULT 1.00,
    `qty` DECIMAL(12,2) NOT NULL DEFAULT 1.00,
    `unit_price` DECIMAL(12,2) NOT NULL DEFAULT 0.00,
    `discount_pct` DECIMAL(6,2) NOT NULL DEFAULT 0.00,
    `line_total` DECIMAL(14,2) NOT NULL DEFAULT 0.00,
    `location` VARCHAR(120) DEFAULT 'MAIN WAREHOUSE',
    INDEX `idx_erp_qi_hdr` (`quote_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- 4. Sales Order submission & Admin Sales verification audit columns
ALTER TABLE `erp_sales_orders`
    ADD COLUMN IF NOT EXISTS `submitted_by` INT NULL AFTER `created_by`,
    ADD COLUMN IF NOT EXISTS `submitted_by_name` VARCHAR(150) NULL AFTER `submitted_by`,
    ADD COLUMN IF NOT EXISTS `submitted_at` DATETIME NULL AFTER `submitted_by_name`,
    ADD COLUMN IF NOT EXISTS `verified_by` INT NULL AFTER `submitted_at`,
    ADD COLUMN IF NOT EXISTS `verified_by_name` VARCHAR(150) NULL AFTER `verified_by`,
    ADD COLUMN IF NOT EXISTS `verified_at` DATETIME NULL AFTER `verified_by_name`,
    ADD COLUMN IF NOT EXISTS `verification_notes` TEXT NULL AFTER `verified_at`;

-- 5. ERP Invoice verification, editable metadata, and line items
ALTER TABLE `erp_invoices`
    ADD COLUMN IF NOT EXISTS `payment_terms` VARCHAR(100) NULL DEFAULT 'Due on receipt' AFTER `due_date`,
    ADD COLUMN IF NOT EXISTS `discount_rate` DECIMAL(6,2) NOT NULL DEFAULT 0.00 AFTER `subtotal`,
    ADD COLUMN IF NOT EXISTS `document_note` TEXT NULL AFTER `status`,
    ADD COLUMN IF NOT EXISTS `is_verified` TINYINT(1) NOT NULL DEFAULT 0 AFTER `document_note`,
    ADD COLUMN IF NOT EXISTS `verified_by` INT NULL AFTER `is_verified`,
    ADD COLUMN IF NOT EXISTS `verified_at` DATETIME NULL AFTER `verified_by`,
    ADD COLUMN IF NOT EXISTS `updated_by` INT NULL AFTER `created_by`,
    ADD COLUMN IF NOT EXISTS `updated_at` TIMESTAMP NULL DEFAULT NULL ON UPDATE CURRENT_TIMESTAMP AFTER `created_at`;

-- Existing non-Draft ERP invoices remain verified/visible
UPDATE `erp_invoices`
SET `is_verified` = 1
WHERE `is_verified` = 0
  AND LOWER(COALESCE(`status`, '')) != 'draft';

CREATE TABLE IF NOT EXISTS `erp_invoice_items` (
    `inv_item_id` INT AUTO_INCREMENT PRIMARY KEY,
    `erp_invoice_id` INT NOT NULL,
    `product_id` INT NULL,
    `sku` VARCHAR(80) NULL,
    `description` VARCHAR(255) NOT NULL,
    `pack_qty` DECIMAL(10,2) NOT NULL DEFAULT 1.00,
    `qty` DECIMAL(12,2) NOT NULL DEFAULT 1.00,
    `unit_price` DECIMAL(12,2) NOT NULL DEFAULT 0.00,
    `discount_pct` DECIMAL(6,2) NOT NULL DEFAULT 0.00,
    `line_total` DECIMAL(14,2) NOT NULL DEFAULT 0.00,
    `location` VARCHAR(120) DEFAULT 'MAIN WAREHOUSE',
    INDEX `idx_erp_ii_hdr` (`erp_invoice_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
