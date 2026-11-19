-- Platform cost guard (2026-11-19): central cost ledger, monthly totals per provider, and the guard event log.
-- Plain MySQL statements (CREATE TABLE IF NOT EXISTS only). The application also creates these tables itself on first use
-- (CostLedger::tablesReady) and falls back to system_settings counters (cost_spend_YYYY-MM_provider) if it cannot,
-- so every feature works before this file is applied. Budgets, kill switches and alert flags live in system_settings
-- (cost_budget_<provider>, cost_budget_global, cost_paused_<provider>, cost_evt_*), so no other schema change is needed.

CREATE TABLE IF NOT EXISTS cost_ledger (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    created_at DATETIME NOT NULL,
    month CHAR(7) NOT NULL,
    provider VARCHAR(32) NOT NULL,
    feature VARCHAR(60) NOT NULL DEFAULT '',
    cost_usd DECIMAL(12,6) NOT NULL DEFAULT 0,
    units DECIMAL(14,3) NOT NULL DEFAULT 1,
    tenant_id BIGINT NULL,
    meta VARCHAR(500) NULL,
    KEY idx_cl_month (month, provider),
    KEY idx_cl_day (created_at),
    KEY idx_cl_tenant (tenant_id, month),
    KEY idx_cl_feature (month, feature)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS cost_monthly (
    month CHAR(7) NOT NULL,
    provider VARCHAR(32) NOT NULL,
    spend_usd DECIMAL(14,6) NOT NULL DEFAULT 0,
    calls INT UNSIGNED NOT NULL DEFAULT 0,
    updated_at DATETIME NOT NULL,
    PRIMARY KEY (month, provider)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS cost_guard_events (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    created_at DATETIME NOT NULL,
    month CHAR(7) NOT NULL,
    provider VARCHAR(32) NOT NULL,
    kind VARCHAR(20) NOT NULL,
    detail VARCHAR(255) NOT NULL DEFAULT '',
    spend_usd DECIMAL(14,6) NULL,
    budget_usd DECIMAL(14,2) NULL,
    actor_id BIGINT NULL,
    event_key VARCHAR(120) NULL,
    UNIQUE KEY uq_cge_key (event_key),
    KEY idx_cge_month (month, provider)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
