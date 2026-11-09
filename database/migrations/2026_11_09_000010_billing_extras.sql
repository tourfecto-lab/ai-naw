-- Billing extras: sequential invoice counter, referral program.
-- Plain CREATE TABLE IF NOT EXISTS (safe on MySQL). Code tolerates these tables being absent.
CREATE TABLE IF NOT EXISTS billing_counters (
    name VARCHAR(40) NOT NULL PRIMARY KEY,
    value BIGINT UNSIGNED NOT NULL DEFAULT 0
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS referral_codes (
    user_id INT(11) NOT NULL PRIMARY KEY,
    code VARCHAR(16) NOT NULL,
    created_ip VARCHAR(45) NULL DEFAULT NULL,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    UNIQUE KEY uq_referral_code (code)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS referrals (
    id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    referrer_user_id INT(11) NOT NULL,
    referred_user_id INT(11) NOT NULL,
    code VARCHAR(16) NOT NULL,
    status VARCHAR(16) NOT NULL DEFAULT 'pending',
    flags VARCHAR(255) NULL DEFAULT NULL,
    signup_ip VARCHAR(45) NULL DEFAULT NULL,
    reward_cents INT NOT NULL DEFAULT 0,
    reward_tx_id INT NULL DEFAULT NULL,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    rewarded_at TIMESTAMP NULL DEFAULT NULL,
    UNIQUE KEY uq_referred_user (referred_user_id),
    KEY idx_referrer (referrer_user_id),
    KEY idx_status (status)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
