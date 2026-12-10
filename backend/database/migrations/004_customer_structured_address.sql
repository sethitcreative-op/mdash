-- MDash & OneUp ERP Extension Migration 004 (Idempotent / MariaDB-safe)
-- Adds structured billing/delivery address columns & customer_type on customer table.

SET SQL_MODE = "NO_AUTO_VALUE_ON_ZERO";
SET NAMES utf8mb4;

ALTER TABLE `customer`
    ADD COLUMN IF NOT EXISTS `customer_type` VARCHAR(30) NOT NULL DEFAULT 'COMPANY',
    ADD COLUMN IF NOT EXISTS `billing_street` VARCHAR(255) NULL,
    ADD COLUMN IF NOT EXISTS `billing_line2` VARCHAR(150) NULL,
    ADD COLUMN IF NOT EXISTS `billing_city` VARCHAR(120) NULL,
    ADD COLUMN IF NOT EXISTS `billing_state` VARCHAR(80) NULL,
    ADD COLUMN IF NOT EXISTS `billing_zip` VARCHAR(30) NULL,
    ADD COLUMN IF NOT EXISTS `billing_country` VARCHAR(100) NULL DEFAULT 'United States',
    ADD COLUMN IF NOT EXISTS `same_delivery_address` TINYINT(1) NOT NULL DEFAULT 1,
    ADD COLUMN IF NOT EXISTS `shipping_street` VARCHAR(255) NULL,
    ADD COLUMN IF NOT EXISTS `shipping_line2` VARCHAR(150) NULL,
    ADD COLUMN IF NOT EXISTS `shipping_city` VARCHAR(120) NULL,
    ADD COLUMN IF NOT EXISTS `shipping_state` VARCHAR(80) NULL,
    ADD COLUMN IF NOT EXISTS `shipping_zip` VARCHAR(30) NULL,
    ADD COLUMN IF NOT EXISTS `shipping_country` VARCHAR(100) NULL DEFAULT 'United States';
