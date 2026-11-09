-- =====================================================================
-- Tourfecto - التقرير الشهري التلقائي لكل عميل
-- Plain CREATE TABLE IF NOT EXISTS (works on MySQL and MariaDB). Safe to run twice.
-- The feature works (preview/print, defaults) before this migration; sending needs these tables.
-- =====================================================================
CREATE TABLE IF NOT EXISTS `monthly_report_settings` (
  `user_id` INT NOT NULL,
  `enabled` TINYINT(1) NOT NULL DEFAULT 1,
  `language` VARCHAR(5) NOT NULL DEFAULT 'ar',
  `updated_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`user_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `monthly_report_log` (
  `id` INT NOT NULL AUTO_INCREMENT,
  `user_id` INT NOT NULL,
  `period` CHAR(7) NOT NULL COMMENT 'YYYY-MM = the month the report covers',
  `status` VARCHAR(30) NOT NULL DEFAULT 'sending' COMMENT 'sending / sent / failed / skipped_no_activity',
  `attempts` TINYINT NOT NULL DEFAULT 1,
  `error` VARCHAR(255) NULL DEFAULT NULL,
  `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_monthly_report_user_period` (`user_id`, `period`),
  KEY `idx_monthly_report_period` (`period`, `status`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
