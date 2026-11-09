-- AI CEO: قياس أثر القرارات قبل وبعد (إضافة بس: جدول جديد)
-- كل صف = مرة اتعلّم فيها قرار "اتنفّذ": قيمة المؤشر وقتها (baseline) وقيمته بعد المدة (after_value) والحكم.
CREATE TABLE IF NOT EXISTS aiceo_measurements (
 id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
 decision_id BIGINT UNSIGNED NOT NULL,
 decision_key VARCHAR(120) NOT NULL,
 area VARCHAR(30) NOT NULL,
 metric VARCHAR(60) NOT NULL,
 direction VARCHAR(4) NOT NULL,
 baseline_value DECIMAL(14,2) NOT NULL,
 baseline_at DATETIME NOT NULL,
 due_at DATETIME NOT NULL,
 after_value DECIMAL(14,2) NULL,
 outcome VARCHAR(12) NULL,
 measured_at DATETIME NULL,
 KEY ix_aiceo_meas_due (outcome, due_at),
 KEY ix_aiceo_meas_decision (decision_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
