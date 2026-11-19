-- Tourfecto - أولويات بريد النظام: تأجيل/إعادة محاولة + تجميع تنبيهات الأدمن في ملخص واحد.
-- آمن على MySQL (من غير ADD COLUMN IF NOT EXISTS) وآمن يتشغّل أكتر من مرة.
-- الكود شغّال قبل تطبيق الملف ده (بيشتغل بالسلوك القديم لحد ما الجداول تتعمل).

-- 1) حالة "deferred" في سجل البريد (مؤجّلة بتتعاد؛ بتتحوّل sent أو failed بعد آخر محاولة)
ALTER TABLE mail_log MODIFY status ENUM('sent','failed','deferred') NOT NULL;

-- 2) طابور إعادة المحاولة (backoff 5/15/45/120 دقيقة، 5 محاولات، الحرج الأول). idem_key فريد للرسالة النشطة بس.
CREATE TABLE IF NOT EXISTS mail_retry_queue (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    idem_key CHAR(40) NULL,
    log_id BIGINT UNSIGNED NULL,
    priority VARCHAR(10) NOT NULL DEFAULT 'normal',
    to_email VARCHAR(255) NOT NULL,
    to_name VARCHAR(255) NULL,
    subject VARCHAR(500) NOT NULL,
    body_html MEDIUMTEXT NULL,
    headers_json TEXT NULL,
    context VARCHAR(60) NULL,
    from_email VARCHAR(255) NULL,
    from_name VARCHAR(255) NULL,
    user_id INT UNSIGNED NULL,
    attempts TINYINT UNSIGNED NOT NULL DEFAULT 0,
    reason VARCHAR(20) NOT NULL DEFAULT 'provider',
    status ENUM('pending','sending','sent','failed') NOT NULL DEFAULT 'pending',
    next_try_at DATETIME NOT NULL,
    last_error VARCHAR(1000) NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    locked_at DATETIME NULL,
    done_at DATETIME NULL,
    UNIQUE KEY uq_mail_retry_idem (idem_key),
    KEY idx_mail_retry_due (status, next_try_at),
    KEY idx_mail_retry_done (done_at),
    KEY idx_mail_retry_log (log_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 3) تنبيهات الأدمن المجمّعة (تسجيلات، دخول، تنبيهات) بتتبعت كلها في إيميل واحد كل 30 دقيقة (قابل للتعديل)
CREATE TABLE IF NOT EXISTS admin_mail_batch (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    kind VARCHAR(20) NOT NULL,
    dedupe_key VARCHAR(190) NOT NULL,
    severity VARCHAR(10) NOT NULL DEFAULT 'info',
    title VARCHAR(255) NOT NULL,
    body TEXT NULL,
    link VARCHAR(255) NULL,
    payload TEXT NULL,
    occurrences INT UNSIGNED NOT NULL DEFAULT 1,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    last_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    sent_at DATETIME NULL,
    KEY idx_admin_batch_pending (sent_at, kind),
    KEY idx_admin_batch_key (dedupe_key, sent_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
