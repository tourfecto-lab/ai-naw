-- Activation: نوع النشاط + تتبع إيميلات التفعيل + دخول بالرابط السحري.
-- الكود بيتحمّل غياب الجداول دي (بيعمل CREATE TABLE IF NOT EXISTS لوحده لو الـ migration ماتطبّقتش).

CREATE TABLE IF NOT EXISTS `user_activation` (
    `user_id` INT(11) NOT NULL,
    `business_type` VARCHAR(30) NULL DEFAULT NULL,
    `unsub_token` CHAR(40) NOT NULL,
    `emails_unsubscribed_at` DATETIME NULL DEFAULT NULL,
    `activated_at` DATETIME NULL DEFAULT NULL,
    `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`user_id`),
    UNIQUE KEY `uniq_unsub_token` (`unsub_token`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS `activation_emails` (
    `id` INT(11) NOT NULL AUTO_INCREMENT,
    `user_id` INT(11) NOT NULL,
    `milestone` SMALLINT NOT NULL,
    `status` VARCHAR(12) NOT NULL DEFAULT 'sending',
    `sent_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uniq_user_milestone` (`user_id`, `milestone`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS `magic_login_tokens` (
    `id` INT(11) NOT NULL AUTO_INCREMENT,
    `user_id` INT(11) NOT NULL,
    `token_hash` CHAR(64) NOT NULL,
    `expires_at` DATETIME NOT NULL,
    `used_at` DATETIME NULL DEFAULT NULL,
    `request_ip` VARCHAR(45) NULL DEFAULT NULL,
    `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uniq_token_hash` (`token_hash`),
    KEY `idx_user_created` (`user_id`, `created_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
