-- ============================================================
-- Tourfecto - Migration: رسائل ما بعد الحجز (Post-booking drip)
--   - email_drip_settings  مفتاح التشغيل + القوالب المعدّلة لكل صاحب حساب (مقفول افتراضيًا)
--   - email_drip_log       سجل إرسال: حجز واحد × خطوة واحدة مرة واحدة (UNIQUE) = idempotent
-- إضافة جداول جديدة فقط (CREATE TABLE IF NOT EXISTS)، آمنة على MySQL ولا تلمس جداول موجودة.
-- @version 1.0.0  @date 2026-11-10
-- ============================================================

SET NAMES utf8mb4;

CREATE TABLE IF NOT EXISTS `email_drip_settings` (
    `user_id` INT(11) NOT NULL,
    `enabled` TINYINT(1) NOT NULL DEFAULT 0 COMMENT 'مفتاح التشغيل (مقفول افتراضيًا)',
    `review_url` VARCHAR(500) NULL DEFAULT NULL COMMENT 'رابط التقييم (Google/TripAdvisor) لخطوة طلب التقييم',
    `next_trip_url` VARCHAR(500) NULL DEFAULT NULL COMMENT 'رابط عرض الرحلة الجاية',
    `steps_json` MEDIUMTEXT NULL COMMENT 'JSON: {step_key:{enabled,ar:{subject,body},en:{subject,body}}}',
    `updated_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (`user_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci COMMENT='إعدادات رسائل ما بعد الحجز';

CREATE TABLE IF NOT EXISTS `email_drip_log` (
    `id` INT(11) NOT NULL AUTO_INCREMENT,
    `user_id` INT(11) NOT NULL,
    `booking_id` INT(11) NOT NULL,
    `step_key` VARCHAR(32) NOT NULL COMMENT 'thank_you / pre_trip / review_request / next_trip',
    `email` VARCHAR(191) NOT NULL,
    `status` ENUM('sending','sent','failed','skipped') NOT NULL DEFAULT 'sending',
    `reason` VARCHAR(191) NULL DEFAULT NULL COMMENT 'سبب التخطي/الفشل',
    `attempts` TINYINT UNSIGNED NOT NULL DEFAULT 1,
    `sent_at` DATETIME NULL DEFAULT NULL,
    `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uq_email_drip_booking_step` (`booking_id`, `step_key`),
    KEY `idx_email_drip_user` (`user_id`, `status`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci COMMENT='سجل رسائل ما بعد الحجز (مرة لكل حجز لكل خطوة)';
