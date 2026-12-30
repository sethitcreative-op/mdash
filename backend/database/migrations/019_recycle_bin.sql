-- 019_recycle_bin.sql
-- Central Recycle Bin table to store deleted items across the entire MDash system.
CREATE TABLE IF NOT EXISTS `recycle_bin` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `entity_type` VARCHAR(50) NOT NULL,
  `entity_id` VARCHAR(64) NOT NULL DEFAULT '',
  `module_label` VARCHAR(80) NOT NULL,
  `display_label` VARCHAR(255) NOT NULL,
  `summary_json` LONGTEXT NULL,
  `snapshot_json` LONGTEXT NULL,
  `related_files_json` LONGTEXT NULL,
  `is_restorable` TINYINT(1) NOT NULL DEFAULT 1,
  `restore_mode` VARCHAR(20) NOT NULL DEFAULT 'soft',
  `deleted_by_id` INT NULL,
  `deleted_by_name` VARCHAR(160) NOT NULL DEFAULT 'System',
  `deleted_reason` VARCHAR(500) NULL,
  `deleted_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `expires_at` DATETIME NULL,
  PRIMARY KEY (`id`),
  KEY `idx_rb_entity` (`entity_type`, `entity_id`),
  KEY `idx_rb_deleted_at` (`deleted_at`),
  KEY `idx_rb_deleted_by` (`deleted_by_name`),
  KEY `idx_rb_expires_at` (`expires_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

