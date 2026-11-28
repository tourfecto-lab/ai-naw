-- Tourfecto - أحداث قمع التحويل بعد التقرير المجاني (report_view, cta_click, signup_started, signup_done, first_value, stuck_email_sent)
-- جدول جديد بس. الكود بيعمله لوحده لو مش موجود (CREATE TABLE IF NOT EXISTS)، فالتطبيق اليدوي اختياري ومفيهوش ضرر لو الجدول موجود.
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
