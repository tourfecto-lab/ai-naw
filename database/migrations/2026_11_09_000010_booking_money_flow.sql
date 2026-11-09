-- Booking money flow: deposit + balance, cancellation policy refunds, idempotency ledger.
-- Only new tables (no ALTER on existing ones), so it is safe on MySQL and MariaDB and code works before it is applied.
CREATE TABLE IF NOT EXISTS `booking_product_money_settings` (
  `product_id` INT NOT NULL,
  `user_id` INT NOT NULL,
  `deposit_percent` TINYINT UNSIGNED NOT NULL DEFAULT 0,
  `balance_due_days` SMALLINT UNSIGNED NOT NULL DEFAULT 7,
  `cancellation_tiers` TEXT NULL,
  `updated_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`product_id`),
  KEY `idx_bpms_user` (`user_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `booking_money_plans` (
  `booking_id` INT NOT NULL,
  `user_id` INT NOT NULL,
  `currency` VARCHAR(10) NOT NULL DEFAULT 'USD',
  `deposit_minor` BIGINT NOT NULL DEFAULT 0,
  `balance_due_date` DATE NULL DEFAULT NULL,
  `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`booking_id`),
  KEY `idx_bmp_user` (`user_id`),
  KEY `idx_bmp_due` (`balance_due_date`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- One row per (booking, event_key): the unique key is the idempotency guard for reminders, notices and refund legs.
CREATE TABLE IF NOT EXISTS `booking_money_events` (
  `id` INT NOT NULL AUTO_INCREMENT,
  `booking_id` INT NOT NULL,
  `event_key` VARCHAR(80) NOT NULL,
  `amount_minor` BIGINT NOT NULL DEFAULT 0,
  `status` VARCHAR(16) NOT NULL DEFAULT 'claimed',
  `detail` TEXT NULL,
  `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_bme_booking_key` (`booking_id`, `event_key`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `booking_cancellations` (
  `booking_id` INT NOT NULL,
  `user_id` INT NOT NULL,
  `currency` VARCHAR(10) NOT NULL DEFAULT 'USD',
  `days_before` INT NOT NULL DEFAULT 0,
  `refund_percent` TINYINT UNSIGNED NOT NULL DEFAULT 0,
  `paid_minor` BIGINT NOT NULL DEFAULT 0,
  `refund_minor` BIGINT NOT NULL DEFAULT 0,
  `refunded_minor` BIGINT NOT NULL DEFAULT 0,
  `refund_status` VARCHAR(16) NOT NULL DEFAULT 'none',
  `manual_receipt` VARCHAR(150) NULL DEFAULT NULL,
  `reason` VARCHAR(255) NULL DEFAULT NULL,
  `created_by` INT NULL DEFAULT NULL,
  `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`booking_id`),
  KEY `idx_bc_user` (`user_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
