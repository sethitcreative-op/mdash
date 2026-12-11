-- MDash & OneUp ERP Extension Migration 007 (Idempotent / MariaDB-safe)
-- Adds persistent per-document & global PDF document customization settings.

SET SQL_MODE = "NO_AUTO_VALUE_ON_ZERO";
SET NAMES utf8mb4;

CREATE TABLE IF NOT EXISTS `erp_document_settings` (
    `setting_id` INT AUTO_INCREMENT PRIMARY KEY,
    `scope_type` VARCHAR(20) NOT NULL DEFAULT 'document',
    `doc_type` VARCHAR(20) NOT NULL,
    `doc_id` INT NOT NULL DEFAULT 0,
    `settings_json` LONGTEXT NOT NULL,
    `updated_by` INT NULL,
    `updated_by_name` VARCHAR(150) NULL,
    `updated_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    UNIQUE KEY `uq_doc_custom_scope` (`scope_type`, `doc_type`, `doc_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
