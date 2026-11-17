-- Help center + support assistant: a small log of questions the assistant could not answer (no user id, text scrubbed of emails/numbers).
-- Plain CREATE TABLE IF NOT EXISTS (safe on production MySQL). SupportAssistant also creates it lazily, so the feature works before this is applied.
-- Support tickets need NO new columns: ticket number, priority-from-keywords, 14-day reopen window and first-response time are computed from existing columns.
CREATE TABLE IF NOT EXISTS `help_assistant_log` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `lang` VARCHAR(2) NOT NULL DEFAULT 'ar',
  `matched` TINYINT(1) NOT NULL DEFAULT 0,
  `used_ai` TINYINT(1) NOT NULL DEFAULT 0,
  `article_slug` VARCHAR(80) NOT NULL DEFAULT '',
  `question` VARCHAR(200) NOT NULL DEFAULT '',
  KEY `idx_hal_created` (`created_at`),
  KEY `idx_hal_matched` (`matched`, `created_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
