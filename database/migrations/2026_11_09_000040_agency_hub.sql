-- =====================================================================
-- Agency hub (roadmap section 16): sender name + markup, agency->client invoices, bulk report tracking.
-- New tables only (plain CREATE TABLE IF NOT EXISTS, MySQL safe). The agency dashboard, branding and
-- commissions overview work before this migration; settings/invoices/bulk reports need these tables.
-- =====================================================================
CREATE TABLE IF NOT EXISTS `agency_settings` (
  `agency_id` INT NOT NULL,
  `sender_name` VARCHAR(80) NULL DEFAULT NULL,
  `markup_percent` DECIMAL(6,2) NOT NULL DEFAULT 0.00,
  `updated_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`agency_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `agency_invoices` (
  `id` INT NOT NULL AUTO_INCREMENT,
  `agency_id` INT NOT NULL,
  `agency_client_id` INT NOT NULL,
  `client_user_id` INT NOT NULL,
  `period` CHAR(7) NOT NULL COMMENT 'YYYY-MM billed month',
  `number` VARCHAR(40) NULL DEFAULT NULL,
  `base_amount` DECIMAL(12,2) NOT NULL DEFAULT 0.00 COMMENT 'plan price paid to Tourfecto (monthly equivalent)',
  `markup_percent` DECIMAL(6,2) NOT NULL DEFAULT 0.00,
  `total_amount` DECIMAL(12,2) NOT NULL DEFAULT 0.00 COMMENT 'what the agency bills its client',
  `currency` VARCHAR(3) NOT NULL DEFAULT 'USD',
  `status` VARCHAR(12) NOT NULL DEFAULT 'issued' COMMENT 'issued / paid / void',
  `note` VARCHAR(255) NULL DEFAULT NULL,
  `issued_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `paid_at` DATETIME NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_agency_invoice_client_period` (`agency_id`, `agency_client_id`, `period`),
  KEY `idx_agency_invoice_status` (`agency_id`, `status`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `agency_bulk_items` (
  `id` INT NOT NULL AUTO_INCREMENT,
  `agency_id` INT NOT NULL,
  `kind` VARCHAR(20) NOT NULL COMMENT 'monthly_report / seo_summary',
  `period` CHAR(7) NOT NULL,
  `client_user_id` INT NOT NULL,
  `send_to_client` TINYINT(1) NOT NULL DEFAULT 0,
  `status` VARCHAR(12) NOT NULL DEFAULT 'queued' COMMENT 'queued / processing / done / failed / skipped',
  `attempts` TINYINT NOT NULL DEFAULT 0,
  `error` VARCHAR(255) NULL DEFAULT NULL,
  `result_html` MEDIUMTEXT NULL,
  `emailed_at` DATETIME NULL DEFAULT NULL,
  `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_agency_bulk` (`agency_id`, `kind`, `period`, `client_user_id`),
  KEY `idx_agency_bulk_status` (`agency_id`, `status`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
