-- Creative Studio brand kit (one row per workspace = account owner). New table only; plain CREATE TABLE IF NOT EXISTS (MySQL/MariaDB).
-- The feature works without it (no kit = prompts and templates use defaults); apply it to enable saving a kit.
CREATE TABLE IF NOT EXISTS `creative_brand_kits` (
  `id` INT(11) NOT NULL AUTO_INCREMENT,
  `user_id` INT(11) NOT NULL,
  `logo_path` VARCHAR(80) NULL,
  `primary_color` CHAR(7) NOT NULL DEFAULT '#0F4C81',
  `secondary_color` CHAR(7) NOT NULL DEFAULT '#F5A623',
  `font_key` VARCHAR(30) NOT NULL DEFAULT 'tajawal',
  `tone_words` VARCHAR(300) NOT NULL DEFAULT '',
  `default_cta` VARCHAR(120) NOT NULL DEFAULT '',
  `created_at` DATETIME NULL,
  `updated_at` DATETIME NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_creative_brand_kit_user` (`user_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
