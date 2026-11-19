-- Tourfecto - التحقق برقم الموبايل (OTP) - مقفول افتراضيًا (system_settings: otp_enabled = 0).
-- جدولين جداد بس (CREATE TABLE عادي، من غير ALTER على users). الكود شغّال قبل تطبيق الملف: الميزة بتتجاهل نفسها لحد ما الجداول تتعمل.
CREATE TABLE phone_otp_codes (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    user_id INT UNSIGNED NULL,
    phone VARCHAR(20) NOT NULL,
    code_hash CHAR(64) NOT NULL,
    provider VARCHAR(20) NOT NULL DEFAULT 'log',
    ip VARCHAR(45) NULL,
    attempts TINYINT UNSIGNED NOT NULL DEFAULT 0,
    status ENUM('pending','verified','expired','locked','failed') NOT NULL DEFAULT 'pending',
    expires_at DATETIME NOT NULL,
    created_at DATETIME NOT NULL,
    verified_at DATETIME NULL,
    KEY idx_otp_phone (phone, created_at),
    KEY idx_otp_ip (ip, created_at),
    KEY idx_otp_user (user_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE phone_verifications (
    user_id INT UNSIGNED NOT NULL PRIMARY KEY,
    phone VARCHAR(20) NOT NULL,
    provider VARCHAR(20) NOT NULL DEFAULT 'log',
    verified_at DATETIME NOT NULL,
    KEY idx_phone_verif_phone (phone)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
