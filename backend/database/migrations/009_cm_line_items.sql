-- MDash & OneUp ERP Extension Migration 009 (Idempotent / MariaDB-safe)
-- Adds product line items and billing/discount summary fields to Credit Memos.

SET SQL_MODE = "NO_AUTO_VALUE_ON_ZERO";
SET NAMES utf8mb4;

ALTER TABLE `credit_memo`
    ADD COLUMN IF NOT EXISTS `recipient_contact` VARCHAR(150) NULL AFTER `notes`,
    ADD COLUMN IF NOT EXISTS `address` TEXT NULL AFTER `recipient_contact`,
    ADD COLUMN IF NOT EXISTS `payment_terms` VARCHAR(100) NULL DEFAULT 'Due on receipt' AFTER `address`,
    ADD COLUMN IF NOT EXISTS `subtotal` DECIMAL(12,2) NOT NULL DEFAULT 0.00 AFTER `payment_terms`,
    ADD COLUMN IF NOT EXISTS `discount_rate` DECIMAL(6,2) NOT NULL DEFAULT 0.00 AFTER `subtotal`,
    ADD COLUMN IF NOT EXISTS `discount_amount` DECIMAL(12,2) NOT NULL DEFAULT 0.00 AFTER `discount_rate`;

CREATE TABLE IF NOT EXISTS `erp_credit_memo_items` (
    `cm_item_id` INT AUTO_INCREMENT PRIMARY KEY,
    `creditmemo_id` INT NOT NULL,
    `product_id` INT NULL,
    `sku` VARCHAR(60) NULL,
    `description` VARCHAR(255) NOT NULL,
    `pack_qty` DECIMAL(12,2) NOT NULL DEFAULT 1.00,
    `qty` DECIMAL(12,2) NOT NULL DEFAULT 1.00,
    `unit_price` DECIMAL(12,2) NOT NULL DEFAULT 0.00,
    `discount_pct` DECIMAL(6,2) NOT NULL DEFAULT 0.00,
    `line_total` DECIMAL(12,2) NOT NULL DEFAULT 0.00,
    `location` VARCHAR(120) NULL DEFAULT 'MAIN WAREHOUSE',
    INDEX `idx_cm_items_cm` (`creditmemo_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
