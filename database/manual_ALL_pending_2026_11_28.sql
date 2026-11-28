-- Tourfecto: تحديث قاعدة البيانات المعلّق - أحداث قمع التحويل (جدول واحد، CREATE TABLE IF NOT EXISTS).
-- اختياري: الكود بيعمل الجدول لوحده أول ما حد يفتح تقرير. التطبيق ده بس بيسجّله في schema_migrations. خد Export الأول.
SET FOREIGN_KEY_CHECKS = 0;

-- ===== 2026_11_28_000001_platform_funnel_events.sql =====
CREATE TABLE IF NOT EXISTS platform_funnel_events (
    id BIGINT AUTO_INCREMENT PRIMARY KEY,
    event VARCHAR(30) NOT NULL,
    subject VARCHAR(40) NOT NULL,
    lead_id INT NULL,
    user_id BIGINT NULL,
    device VARCHAR(12) NULL,
    meta VARCHAR(255) NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    UNIQUE KEY uq_pfe_event_subject (event, subject),
    KEY idx_pfe_created (created_at),
    KEY idx_pfe_lead (lead_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT INTO `schema_migrations` (`migration`,`checksum`) VALUES
('2026_11_28_000001_platform_funnel_events.sql','e09c2bc0ee636c990233e256b9ed436b457a2fb3c52b4f69e9522d98b0fa3b34')
ON DUPLICATE KEY UPDATE `checksum`=VALUES(`checksum`);
SET FOREIGN_KEY_CHECKS = 1;
