-- Additive, owner-scoped SEO operations. No existing prices, OAuth settings or customer data are modified.
CREATE TABLE IF NOT EXISTS seo_outcome_sources (
 website_id INT NOT NULL PRIMARY KEY, user_id INT NOT NULL, key_id CHAR(16) NOT NULL,
 secret_enc TEXT NOT NULL, enabled TINYINT NOT NULL DEFAULT 0, version INT NOT NULL DEFAULT 1,
 site_url VARCHAR(1000) NOT NULL, started_at DATETIME NOT NULL, last_received_at DATETIME NULL,
 created_at DATETIME NOT NULL, updated_at DATETIME NOT NULL, KEY owner_site(user_id,website_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
CREATE TABLE IF NOT EXISTS seo_outcome_receipts (
 id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, website_id INT NOT NULL, user_id INT NOT NULL,
 event_key VARCHAR(100) CHARACTER SET ascii COLLATE ascii_bin NOT NULL, object_key VARCHAR(100) CHARACTER SET ascii COLLATE ascii_bin NOT NULL, event_type VARCHAR(24) NOT NULL,
 payment_key VARCHAR(100) CHARACTER SET ascii COLLATE ascii_bin NULL, amount_minor BIGINT NOT NULL DEFAULT 0, currency CHAR(3) NULL,
 page_path VARCHAR(1000) NULL, channel VARCHAR(16) NOT NULL DEFAULT 'unknown',
 occurred_at DATETIME NOT NULL, received_at DATETIME NOT NULL, payload_hash CHAR(64) NOT NULL,
 UNIQUE KEY event_identity(website_id,event_key), KEY report_period(website_id,user_id,occurred_at),
 KEY payment_reference(website_id,payment_key,event_type)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
CREATE TABLE IF NOT EXISTS seo_improvement_workflows (
 id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, website_id INT NOT NULL, user_id INT NOT NULL,
 source_kind VARCHAR(16) NOT NULL, source_id BIGINT NOT NULL, source_hash CHAR(64) NOT NULL,
 profile_hash CHAR(64) NOT NULL, target_url VARCHAR(1000) NOT NULL,
 task_id BIGINT NULL, state VARCHAR(40) NOT NULL DEFAULT 'draft', version INT NOT NULL DEFAULT 1,
 draft_json MEDIUMTEXT NOT NULL, evidence_json MEDIUMTEXT NOT NULL,
 verified_at DATETIME NULL, created_at DATETIME NOT NULL, updated_at DATETIME NOT NULL,
 UNIQUE KEY source_workflow(website_id,source_kind,source_id), KEY owner_site(user_id,website_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
CREATE TABLE IF NOT EXISTS seo_external_locale_maps (
 website_id INT NOT NULL PRIMARY KEY, user_id INT NOT NULL, version INT NOT NULL DEFAULT 1,
 state VARCHAR(20) NOT NULL DEFAULT 'draft', map_json TEXT NOT NULL, replace_existing TINYINT NOT NULL DEFAULT 0,
 verification_json MEDIUMTEXT NOT NULL, verification_hash CHAR(64) NULL,
 verified_at DATETIME NULL, approved_at DATETIME NULL, updated_at DATETIME NOT NULL,
 KEY owner_site(user_id,website_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
