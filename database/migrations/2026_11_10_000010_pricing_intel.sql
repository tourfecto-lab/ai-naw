-- Pricing intelligence (roadmap section 15): audit log for applied price suggestions + weekly competitor digest tracking.
-- New tables only (no ALTER); safe on MySQL and MariaDB. Code degrades gracefully before this is applied
-- (suggestions and comparison work; "apply price" and the weekly email stay off until the tables exist).
CREATE TABLE IF NOT EXISTS `price_suggestion_log` (
  `id` INT NOT NULL AUTO_INCREMENT,
  `user_id` INT NOT NULL,
  `product_id` INT NOT NULL,
  `actor_user_id` INT NOT NULL,
  `old_price` DECIMAL(14,2) NOT NULL,
  `new_price` DECIMAL(14,2) NOT NULL,
  `currency` VARCHAR(10) NOT NULL,
  `direction` VARCHAR(10) NOT NULL,
  `confidence` VARCHAR(10) NOT NULL,
  `reason` VARCHAR(1000) NULL,
  `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `idx_psl_user` (`user_id`, `created_at`),
  KEY `idx_psl_product` (`product_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `competitor_digest_log` (
  `user_id` INT NOT NULL,
  `period` VARCHAR(10) NOT NULL COMMENT 'ISO week, e.g. 2026-W46',
  `status` VARCHAR(24) NOT NULL DEFAULT 'sending',
  `attempts` TINYINT UNSIGNED NOT NULL DEFAULT 1,
  `error` VARCHAR(255) NULL,
  `updated_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`user_id`, `period`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `competitor_digest_settings` (
  `user_id` INT NOT NULL,
  `enabled` TINYINT(1) NOT NULL DEFAULT 1,
  `updated_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`user_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
