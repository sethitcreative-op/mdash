-- Migration 014: Payment Card Validator Metadata Columns (PCI-safe, no PAN/CVV stored)
-- Idempotent for MariaDB / MySQL 8+

SET SQL_MODE = "NO_AUTO_VALUE_ON_ZERO";
SET NAMES utf8mb4;

ALTER TABLE `payment`
    ADD COLUMN IF NOT EXISTS `card_brand` VARCHAR(60) NULL,
    ADD COLUMN IF NOT EXISTS `card_type` VARCHAR(40) NULL,
    ADD COLUMN IF NOT EXISTS `card_level` VARCHAR(60) NULL,
    ADD COLUMN IF NOT EXISTS `card_issuer` VARCHAR(160) NULL,
    ADD COLUMN IF NOT EXISTS `card_country` VARCHAR(16) NULL,
    ADD COLUMN IF NOT EXISTS `card_bin` VARCHAR(12) NULL,
    ADD COLUMN IF NOT EXISTS `card_is_valid` TINYINT(1) NULL,
    ADD COLUMN IF NOT EXISTS `card_is_test` TINYINT(1) NOT NULL DEFAULT 0,
    ADD COLUMN IF NOT EXISTS `card_risk_level` VARCHAR(30) NULL,
    ADD COLUMN IF NOT EXISTS `card_risk_score` INT NULL,
    ADD COLUMN IF NOT EXISTS `card_validated_at` DATETIME NULL;
