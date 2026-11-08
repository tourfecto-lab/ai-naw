-- توكن لمرة واحدة للدخول بحساب عميل من لوحة الأدمن على دومين تاني (جلسة منفصلة تمامًا عن جلسة الأدمن).
-- بيتخزن الهاش بس، وصلاحيته 60 ثانية.
CREATE TABLE IF NOT EXISTS `impersonation_tokens` (
    `id` INT(11) NOT NULL AUTO_INCREMENT,
    `token_hash` CHAR(64) NOT NULL,
    `admin_id` INT(11) NOT NULL,
    `target_user_id` INT(11) NOT NULL,
    `log_id` INT(11) NOT NULL DEFAULT 0,
    `expires_at` DATETIME NOT NULL,
    `used_at` DATETIME NULL DEFAULT NULL,
    `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uniq_token_hash` (`token_hash`),
    KEY `idx_expires_at` (`expires_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
