-- سجل نشاط الأدمن (الحوكمة): مين غيّر إيه ومتى ومن أنهي IP، مع القيمة قبل/بعد (من غير أي أسرار).
-- الكود بيشتغل من غيره (بيتخطى التسجيل لو الجدول لسه ماتعملش).
CREATE TABLE IF NOT EXISTS `admin_activity_log` (
    `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    `actor_id` INT NULL,
    `actor_email` VARCHAR(191) NULL,
    `actor_role` VARCHAR(30) NULL,
    `action` VARCHAR(80) NOT NULL,
    `target_type` VARCHAR(40) NULL,
    `target_id` VARCHAR(64) NULL,
    `target_label` VARCHAR(191) NULL,
    `before_json` TEXT NULL,
    `after_json` TEXT NULL,
    `meta_json` TEXT NULL,
    `ip_address` VARCHAR(45) NULL,
    `user_agent` VARCHAR(255) NULL,
    `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    KEY `idx_aal_created` (`created_at`),
    KEY `idx_aal_actor` (`actor_id`, `created_at`),
    KEY `idx_aal_action` (`action`, `created_at`),
    KEY `idx_aal_target` (`target_type`, `target_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
