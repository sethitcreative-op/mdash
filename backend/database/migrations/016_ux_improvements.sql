-- MDash & OneUp ERP Extension Migration 016 (Idempotent / MariaDB-safe)
-- Adds Agent submission & Admin approval workflow columns to credit_memo.

SET SQL_MODE = "NO_AUTO_VALUE_ON_ZERO";
SET NAMES utf8mb4;

ALTER TABLE `credit_memo`
    ADD COLUMN IF NOT EXISTS `submitted_by_id` INT NULL AFTER `uploaded_at`,
    ADD COLUMN IF NOT EXISTS `submitted_by_name` VARCHAR(150) NULL AFTER `submitted_by_id`,
    ADD COLUMN IF NOT EXISTS `approved_by_id` INT NULL AFTER `submitted_by_name`,
    ADD COLUMN IF NOT EXISTS `approved_by_name` VARCHAR(150) NULL AFTER `approved_by_id`,
    ADD COLUMN IF NOT EXISTS `approved_at` DATETIME NULL AFTER `approved_by_name`,
    ADD COLUMN IF NOT EXISTS `approval_notes` TEXT NULL AFTER `approved_at`;
