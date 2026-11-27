-- Tourfecto: تحديث قاعدة البيانات المعلّق - المدير التنفيذي (COO) في المكتب: أهداف الشركة، المبادرات، سجل القرارات، المخاطر، التقارير
-- 5 جداول جداد (CREATE TABLE عادي، مفيش ALTER). مكتب المكتب (migrations 2026_11_23) مطبّقة قبل كده على الإنتاج؛ الملف ده مستقل عنها.
-- لو الجداول موجودة قبل كده الأمر هيفشل: اتأكد إنه ماتطبقش قبل كده. خد Export الأول، بعدين الصق الملف كله في phpMyAdmin > SQL > Go.
SET FOREIGN_KEY_CHECKS = 0;

-- ===== 2026_11_27_000001_office_coo.sql =====
-- Tourfecto - المدير التنفيذي (COO) في المكتب: أهداف الشركة (OKRs)، المبادرات الأسبوعية، سجل قرارات التوزيع، سجل المخاطر، وتقارير الإدارة.
-- 5 جداول جديدة بس (CREATE TABLE عادي، من غير ALTER). الكود شغّال قبل التطبيق: تبويب «خطة الشركة» بيعرض "التحديث لسه ماتطبقش" والـ COO بيتخطى.
CREATE TABLE office_okrs (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    period VARCHAR(8) NOT NULL,
    metric VARCHAR(30) NOT NULL,
    target DECIMAL(14,2) NOT NULL DEFAULT 0,
    source VARCHAR(10) NOT NULL DEFAULT 'owner',
    status VARCHAR(10) NOT NULL DEFAULT 'active',
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    UNIQUE KEY uq_office_okr (period, metric)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE office_initiatives (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    okr_id BIGINT UNSIGNED NOT NULL,
    dept VARCHAR(20) NOT NULL,
    owner_employee VARCHAR(40) NOT NULL,
    title VARCHAR(255) NOT NULL,
    expected_impact VARCHAR(255) NULL,
    due_date DATE NULL,
    week CHAR(8) NOT NULL,
    score DECIMAL(6,2) NOT NULL DEFAULT 0,
    priority TINYINT UNSIGNED NOT NULL DEFAULT 2,
    rationale TEXT NULL,
    task_id BIGINT UNSIGNED NULL,
    status VARCHAR(12) NOT NULL DEFAULT 'planned',
    signature VARCHAR(190) NOT NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    UNIQUE KEY uq_office_init_sig (signature),
    KEY idx_office_init_week (week, dept),
    KEY idx_office_init_okr (okr_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE office_assignments (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    task_id BIGINT UNSIGNED NULL,
    kind VARCHAR(12) NOT NULL,
    from_employee VARCHAR(40) NULL,
    to_employee VARCHAR(40) NULL,
    score DECIMAL(6,2) NOT NULL DEFAULT 0,
    rationale TEXT NULL,
    undone TINYINT(1) NOT NULL DEFAULT 0,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    KEY idx_office_asg_task (task_id),
    KEY idx_office_asg_created (created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE office_risks (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    area VARCHAR(20) NOT NULL,
    title VARCHAR(255) NOT NULL,
    level VARCHAR(8) NOT NULL DEFAULT 'medium',
    evidence TEXT NULL,
    status VARCHAR(8) NOT NULL DEFAULT 'open',
    signature VARCHAR(120) NOT NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    UNIQUE KEY uq_office_risk_sig (signature),
    KEY idx_office_risk_status (status, level)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE office_coo_reports (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    kind VARCHAR(10) NOT NULL,
    period VARCHAR(10) NOT NULL,
    body MEDIUMTEXT NOT NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    UNIQUE KEY uq_office_coo_report (kind, period)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT INTO `schema_migrations` (`migration`,`checksum`) VALUES
('2026_11_27_000001_office_coo.sql','47c2016ff06f86c346e14bd4f9161dceda361137775b482d93050a47402edfdb')
ON DUPLICATE KEY UPDATE `checksum`=VALUES(`checksum`);
SET FOREIGN_KEY_CHECKS = 1;
