-- Tourfecto: تحديث قاعدة البيانات المعلّق - المكتب (Office) في لوحة الأدمن
-- 3 جداول جداد (CREATE TABLE عادي، مفيش ALTER). الميزة بتتجاهل نفسها لحد ما الجداول تتعمل، وتطبيق الملف مايغيّرش أي سلوك قائم.
-- لو الجداول موجودة قبل كده الأمر هيفشل: اتأكد إنه ماتطبقش قبل كده. خد Export الأول، بعدين الصق الملف كله في phpMyAdmin > SQL > Go.
SET FOREIGN_KEY_CHECKS = 0;

-- ===== 2026_11_23_000001_admin_office.sql =====
-- Tourfecto - المكتب (Office) في لوحة الأدمن: موظفين افتراضيين بمهام حقيقية على بيانات المنصة.
-- 3 جداول جديدة بس (CREATE TABLE عادي، من غير ALTER). الكود شغّال قبل تطبيق الملف: صفحة /admin/office بتعرض "التحديث لسه ماتطبقش"
-- والـ cron بيتخطى من غير أي خطأ. الموظفين نفسهم متعرّفين في الكود (OfficeStaff)؛ جدول office_employees بيخزّن تعديلات الأدمن عليهم بس.
CREATE TABLE office_employees (
    employee_key VARCHAR(40) NOT NULL PRIMARY KEY,
    display_name VARCHAR(80) NULL,
    job_title VARCHAR(120) NULL,
    avatar VARCHAR(16) NULL,
    responsibilities TEXT NULL,
    work_from TINYINT UNSIGNED NULL,
    work_to TINYINT UNSIGNED NULL,
    enabled TINYINT(1) NULL,
    autonomy VARCHAR(24) NULL,
    daily_quota SMALLINT UNSIGNED NULL,
    updated_by BIGINT UNSIGNED NULL,
    updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE office_tasks (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    employee_key VARCHAR(40) NOT NULL,
    dedupe_key VARCHAR(190) NOT NULL,
    title VARCHAR(255) NOT NULL,
    why TEXT NULL,
    evidence TEXT NULL,
    action_type VARCHAR(40) NULL,
    action_payload TEXT NULL,
    link VARCHAR(255) NULL,
    status VARCHAR(20) NOT NULL DEFAULT 'new',
    priority TINYINT UNSIGNED NOT NULL DEFAULT 2,
    due_at DATETIME NULL,
    ai_draft MEDIUMTEXT NULL,
    result TEXT NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    completed_at DATETIME NULL,
    completed_by BIGINT UNSIGNED NULL,
    UNIQUE KEY uq_office_dedupe (dedupe_key),
    KEY idx_office_emp (employee_key, status),
    KEY idx_office_status (status, priority, due_at),
    KEY idx_office_created (created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE office_task_log (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    task_id BIGINT UNSIGNED NOT NULL,
    actor_id BIGINT UNSIGNED NULL,
    event VARCHAR(30) NOT NULL,
    detail TEXT NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    KEY idx_office_log_task (task_id, id),
    KEY idx_office_log_created (created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT INTO `schema_migrations` (`migration`,`checksum`) VALUES
('2026_11_23_000001_admin_office.sql','769ec9799d1351f531053ee5fd794d00b78abf32fb8b88ad660bf3d474e7ac29')
ON DUPLICATE KEY UPDATE `checksum`=VALUES(`checksum`);
SET FOREIGN_KEY_CHECKS = 1;
