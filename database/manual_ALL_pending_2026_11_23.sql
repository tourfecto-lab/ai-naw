-- Tourfecto: تحديث قاعدة البيانات المعلّق - المكتب (Office) في لوحة الأدمن + وكلاء المكتب
-- 12 جدول جداد (CREATE TABLE عادي، مفيش ALTER). الميزة بتتجاهل نفسها لحد ما الجداول تتعمل، وتطبيق الملف مايغيّرش أي سلوك قائم.
-- لو الجداول موجودة قبل كده الأمر هيفشل: اتأكد إنه ماتطبقش قبل كده. خد Export الأول، بعدين الصق الملف كله في phpMyAdmin > SQL > Go.
SET FOREIGN_KEY_CHECKS = 0;

-- ===== 2026_11_23_000001_admin_office.sql =====
-- Tourfecto - المكتب (Office) في لوحة الأدمن: موظفين افتراضيين بمهام حقيقية على بيانات المنصة.
-- 8 جداول جديدة بس (CREATE TABLE عادي، من غير ALTER). الكود شغّال قبل تطبيق الملف: صفحة /admin/office بتعرض "التحديث لسه ماتطبقش"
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

-- محادثات المالك مع الموظفين (قواعد أولًا، AI اختياري) - سجل لكل موظف
CREATE TABLE office_chat (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    employee_key VARCHAR(40) NOT NULL,
    role VARCHAR(10) NOT NULL,
    body TEXT NOT NULL,
    meta VARCHAR(255) NULL,
    user_id BIGINT UNSIGNED NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    KEY idx_office_chat_emp (employee_key, id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- الاجتماعات ومحاضرها
CREATE TABLE office_meetings (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    title VARCHAR(200) NOT NULL,
    attendees TEXT NULL,
    agenda MEDIUMTEXT NULL,
    minutes MEDIUMTEXT NULL,
    action_items TEXT NULL,
    created_by BIGINT UNSIGNED NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    KEY idx_office_meet_created (created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- طابور تذاكر التطوير (الهندسة): بيتملي من إشارات حقيقية ويتصدّر JSON للـ coding agent
CREATE TABLE office_dev_tickets (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    signature VARCHAR(190) NOT NULL,
    title VARCHAR(255) NOT NULL,
    evidence TEXT NULL,
    severity VARCHAR(10) NOT NULL DEFAULT 'medium',
    service VARCHAR(40) NULL,
    source VARCHAR(40) NOT NULL DEFAULT 'manual',
    suggested_fix TEXT NULL,
    status VARCHAR(20) NOT NULL DEFAULT 'new',
    owner_employee VARCHAR(40) NULL,
    branch VARCHAR(120) NULL,
    commit_ref VARCHAR(80) NULL,
    qa_service VARCHAR(40) NULL,
    qa_score_before SMALLINT NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    UNIQUE KEY uq_office_dev_sig (signature),
    KEY idx_office_dev_status (status, severity)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- جولات التحقق من جودة الخدمات (درجة 0-100 مقابل قايمة خبير صريحة)
CREATE TABLE office_qa_runs (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    service VARCHAR(40) NOT NULL,
    score SMALLINT NULL,
    passed SMALLINT NOT NULL DEFAULT 0,
    total SMALLINT NOT NULL DEFAULT 0,
    details MEDIUMTEXT NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    KEY idx_office_qa_service (service, id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- تجارب النمو (A/B لعناوين الإيميل ونصوص الصفحات) ونتايجها
CREATE TABLE office_experiments (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    employee_key VARCHAR(40) NOT NULL,
    name VARCHAR(200) NOT NULL,
    hypothesis TEXT NULL,
    variant_a VARCHAR(255) NULL,
    variant_b VARCHAR(255) NULL,
    a_sent INT NOT NULL DEFAULT 0,
    a_wins INT NOT NULL DEFAULT 0,
    b_sent INT NOT NULL DEFAULT 0,
    b_wins INT NOT NULL DEFAULT 0,
    status VARCHAR(12) NOT NULL DEFAULT 'running',
    conclusion TEXT NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    KEY idx_office_exp_status (status)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ===== 2026_11_23_000002_office_agents.sql =====
-- Tourfecto - وكلاء المكتب (Agents): دورة عمل يومية بالذكاء الاصطناعي (مقفولة افتراضيًا) + سجل تدقيق + ذاكرة + أهداف شهرية.
-- 4 جداول جديدة بس (CREATE TABLE عادي، من غير ALTER). الكود شغّال قبل التطبيق: الوكلاء بيتخطوا والمكتب يكمّل بالقواعد.
CREATE TABLE office_agent_runs (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    employee_key VARCHAR(40) NOT NULL,
    run_date DATE NOT NULL,
    mode VARCHAR(10) NOT NULL DEFAULT 'live',
    status VARCHAR(12) NOT NULL DEFAULT 'running',
    reason VARCHAR(255) NULL,
    plan TEXT NULL,
    report TEXT NULL,
    steps SMALLINT UNSIGNED NOT NULL DEFAULT 0,
    cost_usd DECIMAL(10,6) NOT NULL DEFAULT 0,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    UNIQUE KEY uq_office_run (employee_key, run_date, mode),
    KEY idx_office_run_date (run_date)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE office_agent_audit (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    run_id BIGINT UNSIGNED NULL,
    employee_key VARCHAR(40) NOT NULL,
    tool VARCHAR(40) NOT NULL,
    args_hash CHAR(40) NOT NULL,
    args TEXT NULL,
    result TEXT NULL,
    status VARCHAR(12) NOT NULL,
    cost_usd DECIMAL(10,6) NOT NULL DEFAULT 0,
    idem_key VARCHAR(120) NOT NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    UNIQUE KEY uq_office_audit_idem (employee_key, idem_key),
    KEY idx_office_audit_run (run_id),
    KEY idx_office_audit_emp (employee_key, id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE office_agent_notes (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    employee_key VARCHAR(40) NOT NULL,
    kind VARCHAR(12) NOT NULL DEFAULT 'note',
    note VARCHAR(1000) NOT NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    KEY idx_office_notes_emp (employee_key, kind, id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE office_goals (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    month CHAR(7) NOT NULL,
    metric VARCHAR(20) NOT NULL,
    target DECIMAL(12,2) NOT NULL DEFAULT 0,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    UNIQUE KEY uq_office_goal (month, metric)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT INTO `schema_migrations` (`migration`,`checksum`) VALUES
('2026_11_23_000001_admin_office.sql','c0c8ff09edfd6a0e586e5c1aced104259c3ecb7073d99df90f1a023827dfed76'),
('2026_11_23_000002_office_agents.sql','447e70fd19abf51bde3857335ad008944f34d4ab1a73611fba7b5781d6d9d2d9')
ON DUPLICATE KEY UPDATE `checksum`=VALUES(`checksum`);
SET FOREIGN_KEY_CHECKS = 1;
