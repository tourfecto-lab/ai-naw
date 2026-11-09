-- Roadmap section 4: rank tracker run log, monthly AI-answer checks, internal-link suggestions.
-- Plain CREATE TABLE IF NOT EXISTS (safe on MySQL); the code also creates these tables on demand (SeoGrowthSchema).
CREATE TABLE IF NOT EXISTS `seo_rank_check_log` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `website_id` INT NOT NULL,
  `user_id` INT NOT NULL,
  `run_date` DATE NOT NULL,
  `status` VARCHAR(24) NOT NULL,
  `keywords_checked` INT NOT NULL DEFAULT 0,
  `note` VARCHAR(190) NULL,
  `created_at` DATETIME NOT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_rank_log_day` (`website_id`,`run_date`,`status`),
  KEY `idx_rank_log_site` (`website_id`,`created_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `seo_ai_answer_checks` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `website_id` INT NOT NULL,
  `user_id` INT NOT NULL,
  `month_key` CHAR(7) NOT NULL,
  `provider` VARCHAR(24) NOT NULL,
  `question_hash` CHAR(64) NOT NULL,
  `question` VARCHAR(500) NOT NULL,
  `status` VARCHAR(24) NOT NULL DEFAULT 'pending',
  `mentioned_brand` TINYINT NULL,
  `cited_domain` TINYINT NULL,
  `competitors_mentioned` TEXT NULL,
  `cited_urls` MEDIUMTEXT NULL,
  `answer_excerpt` TEXT NULL,
  `cost` DECIMAL(14,6) NULL,
  `reserved_cost` DECIMAL(14,6) NOT NULL DEFAULT 0,
  `checked_at` DATETIME NOT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_ai_check_month` (`website_id`,`month_key`,`provider`,`question_hash`),
  KEY `idx_ai_check_month` (`month_key`,`status`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `seo_link_suggestions` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `website_id` INT NOT NULL,
  `user_id` INT NOT NULL,
  `suggestion_hash` CHAR(64) NOT NULL,
  `from_url` VARCHAR(1000) NOT NULL,
  `from_title` VARCHAR(300) NULL,
  `to_url` VARCHAR(1000) NOT NULL,
  `to_title` VARCHAR(300) NULL,
  `anchor_text` VARCHAR(200) NOT NULL,
  `reason` VARCHAR(300) NULL,
  `status` VARCHAR(16) NOT NULL DEFAULT 'new',
  `created_at` DATETIME NOT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_link_suggestion` (`website_id`,`suggestion_hash`),
  KEY `idx_link_site_status` (`website_id`,`status`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
