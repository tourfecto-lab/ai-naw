-- ============================================================
-- Tourfecto - وصفات الأتمتة الجاهزة + سجل التشغيل + قاطع الأمان
-- إضافة فقط (CREATE TABLE IF NOT EXISTS)، آمنة على MySQL وبتنفع تتشغّل أكتر من مرة.
-- الميزة بتشتغل حتى لو الملف ده ماتشغّلش (الجداول بتتعمل تلقائيًا أول استخدام).
-- @date 2026-11-18
-- ============================================================

SET NAMES utf8mb4;

CREATE TABLE IF NOT EXISTS `automation_account_settings` (
    `user_id` INT NOT NULL,
    `kill_switch` TINYINT(1) NOT NULL DEFAULT 0 COMMENT 'إيقاف كل الأتمتة للحساب',
    `quiet_enabled` TINYINT(1) NOT NULL DEFAULT 1,
    `quiet_start` TINYINT UNSIGNED NOT NULL DEFAULT 21 COMMENT 'ساعة بداية الهدوء بتوقيت صاحب الحساب',
    `quiet_end` TINYINT UNSIGNED NOT NULL DEFAULT 8 COMMENT 'ساعة نهاية الهدوء',
    `freq_cap_hours` SMALLINT UNSIGNED NOT NULL DEFAULT 24 COMMENT 'أقل فترة بين إيميلين تلقائيين لنفس الشخص (0 = بدون حد)',
    `updated_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (`user_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `automation_recipes` (
    `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
    `user_id` INT NOT NULL,
    `recipe_key` VARCHAR(40) NOT NULL,
    `enabled` TINYINT(1) NOT NULL DEFAULT 0,
    `content_json` MEDIUMTEXT NULL COMMENT 'تعديلات العميل على النصوص والإعدادات',
    `consecutive_failures` SMALLINT UNSIGNED NOT NULL DEFAULT 0,
    `paused_by_breaker` TINYINT(1) NOT NULL DEFAULT 0,
    `paused_reason` VARCHAR(255) NULL,
    `paused_at` DATETIME NULL,
    `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `updated_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uq_automation_recipe_user_key` (`user_id`, `recipe_key`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `automation_runs` (
    `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    `user_id` INT NOT NULL,
    `recipe_key` VARCHAR(40) NOT NULL,
    `trigger_event` VARCHAR(40) NOT NULL,
    `event_key` VARCHAR(120) NOT NULL COMMENT 'مفتاح عدم التكرار: حدث + إجراء',
    `action` VARCHAR(20) NOT NULL COMMENT 'email / task / tag / notify',
    `contact_id` INT NULL,
    `contact_email` VARCHAR(191) NULL,
    `contact_name` VARCHAR(191) NULL,
    `booking_id` INT NULL,
    `result` ENUM('sent','skipped','failed','deferred') NOT NULL DEFAULT 'deferred',
    `reason` VARCHAR(60) NULL,
    `detail` VARCHAR(500) NULL,
    `attempts` TINYINT UNSIGNED NOT NULL DEFAULT 0,
    `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `updated_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uq_automation_run_event` (`user_id`, `recipe_key`, `event_key`),
    KEY `idx_automation_run_user_time` (`user_id`, `created_at`),
    KEY `idx_automation_run_contact` (`user_id`, `contact_email`, `result`, `updated_at`),
    KEY `idx_automation_run_created` (`created_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
