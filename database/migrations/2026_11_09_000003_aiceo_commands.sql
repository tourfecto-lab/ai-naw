-- AI CEO: أوامر صاحب المنصة من الشات (إضافة بس: جدول جديد)
-- كل إجراء بيغيّر حاجة بيتحفظ هنا "مقترح" الأول، وما بيتنفّذش غير لما صاحب المنصة يضغط تنفيذ.
CREATE TABLE IF NOT EXISTS aiceo_commands (
 id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
 action VARCHAR(40) NOT NULL,
 params_json TEXT NOT NULL,
 summary VARCHAR(500) NOT NULL,
 status VARCHAR(12) NOT NULL DEFAULT 'pending',
 result_json TEXT NULL,
 created_by BIGINT UNSIGNED NOT NULL,
 created_at DATETIME NOT NULL,
 executed_by BIGINT UNSIGNED NULL,
 executed_at DATETIME NULL,
 KEY ix_aiceo_cmd_status (status, id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
