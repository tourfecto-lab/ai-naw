-- Trip availability: weekly schedule, cut-off / unpaid-hold settings, embeddable booking widget domains.
-- New tables only (no ALTER), safe on MySQL and MariaDB. Code degrades gracefully before this is applied.
-- Per-date seats and closed dates keep living in the existing `inventory` table.
CREATE TABLE IF NOT EXISTS `trip_availability_settings` (
  `product_id` INT NOT NULL,
  `user_id` INT NOT NULL,
  `cutoff_hours` SMALLINT UNSIGNED NOT NULL DEFAULT 0,
  `departure_time` TIME NULL DEFAULT NULL,
  `hold_minutes` SMALLINT UNSIGNED NOT NULL DEFAULT 0,
  `horizon_days` SMALLINT UNSIGNED NOT NULL DEFAULT 120,
  `updated_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`product_id`),
  KEY `idx_tas_user` (`user_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `trip_availability_weekly` (
  `id` INT NOT NULL AUTO_INCREMENT,
  `product_id` INT NOT NULL,
  `user_id` INT NOT NULL,
  `weekday` TINYINT UNSIGNED NOT NULL COMMENT '0=Sunday .. 6=Saturday',
  `seats` INT NOT NULL DEFAULT 0,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_taw_product_weekday` (`product_id`, `weekday`),
  KEY `idx_taw_user` (`user_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `booking_widget_settings` (
  `user_id` INT NOT NULL,
  `enabled` TINYINT(1) NOT NULL DEFAULT 0,
  `allowed_domains` TEXT NULL,
  `updated_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`user_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
