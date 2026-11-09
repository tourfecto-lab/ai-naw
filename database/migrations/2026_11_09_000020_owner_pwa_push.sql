-- =====================================================================
-- Tourfecto - تطبيق المالك (PWA): اشتراكات Web Push + تفضيلات الإشعارات
-- New tables only. Plain CREATE TABLE IF NOT EXISTS (MySQL and MariaDB). Safe to run twice.
-- The /app page works before this migration; push and saved preferences need these tables.
-- =====================================================================
CREATE TABLE IF NOT EXISTS `owner_push_subscriptions` (
  `id` INT NOT NULL AUTO_INCREMENT,
  `user_id` INT NOT NULL,
  `endpoint_hash` CHAR(64) NOT NULL COMMENT 'sha256 of the endpoint URL',
  `endpoint` VARCHAR(600) NOT NULL,
  `p256dh` VARCHAR(128) NOT NULL,
  `auth` VARCHAR(48) NOT NULL,
  `user_agent` VARCHAR(200) NULL DEFAULT NULL,
  `failures` TINYINT NOT NULL DEFAULT 0,
  `last_success_at` DATETIME NULL DEFAULT NULL,
  `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_owner_push_endpoint` (`endpoint_hash`),
  KEY `idx_owner_push_user` (`user_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `owner_notification_prefs` (
  `user_id` INT NOT NULL,
  `push_booking` TINYINT(1) NOT NULL DEFAULT 1,
  `push_lead` TINYINT(1) NOT NULL DEFAULT 1,
  `quiet_enabled` TINYINT(1) NOT NULL DEFAULT 0,
  `quiet_start` CHAR(5) NOT NULL DEFAULT '22:00',
  `quiet_end` CHAR(5) NOT NULL DEFAULT '08:00',
  `tz_offset` SMALLINT NOT NULL DEFAULT 0 COMMENT 'minutes east of UTC, sent by the browser',
  `updated_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`user_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
