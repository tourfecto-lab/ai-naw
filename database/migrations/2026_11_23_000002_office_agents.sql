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
