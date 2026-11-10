-- Roadmap section 5: article approval before scheduling, repurposed drafts, translation variants (hreflang).
-- Plain CREATE TABLE IF NOT EXISTS (safe on MySQL). The code also creates these tables on demand (ArticleWorkflowService::ensureTables),
-- so the features work before this file is applied by hand. No change to ai_articles / its status enum.

CREATE TABLE IF NOT EXISTS `article_approvals` (
  `article_id` INT NOT NULL,
  `user_id` INT NOT NULL,
  `content_hash` CHAR(64) NOT NULL COMMENT 'sha256 of title+meta+slug+content+faqs at approval time',
  `approved_by` INT NOT NULL,
  `approved_at` DATETIME NOT NULL,
  PRIMARY KEY (`article_id`),
  KEY `idx_article_approvals_user` (`user_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `article_derivatives` (
  `id` INT NOT NULL AUTO_INCREMENT,
  `article_id` INT NOT NULL,
  `user_id` INT NOT NULL,
  `kind` VARCHAR(20) NOT NULL COMMENT 'social_post / newsletter / video_script',
  `body` MEDIUMTEXT NOT NULL,
  `lang` VARCHAR(10) NOT NULL DEFAULT 'en',
  `source_hash` CHAR(64) NULL COMMENT 'article content hash when generated (stale detection)',
  `created_at` DATETIME NOT NULL,
  `updated_at` DATETIME NOT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_article_kind` (`article_id`, `kind`),
  KEY `idx_article_derivatives_user` (`user_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `article_variants` (
  `article_id` INT NOT NULL COMMENT 'the translated draft (an ai_articles row)',
  `source_article_id` INT NOT NULL COMMENT 'the original article',
  `user_id` INT NOT NULL,
  `lang` VARCHAR(10) NOT NULL,
  `created_at` DATETIME NOT NULL,
  PRIMARY KEY (`article_id`),
  UNIQUE KEY `uq_variant_source_lang` (`source_article_id`, `lang`),
  KEY `idx_article_variants_user` (`user_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
