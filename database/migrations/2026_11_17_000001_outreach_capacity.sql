-- Outreach capacity (2026-11-17): provider-aware throttling for platform outreach.
-- Adds two columns to platform_leads so a message the mail provider deferred (451 Ratelimit and similar)
-- goes back to the queue with an exponential backoff, without being counted as failed or bounced.
-- The application also adds these columns itself on first use (PlatformOutreachService::ensureSchema), and
-- every feature works before this file is applied: the queue simply ignores deferral until the columns exist.
-- Plain MySQL: no ADD COLUMN IF NOT EXISTS. Each ALTER runs only when the table exists and the column is missing.
-- Everything else is stored as settings (system_settings rows outreach_*), so no other schema change is needed.

SET @tf_sql := (
    SELECT IF(
        EXISTS (SELECT 1 FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'platform_leads')
        AND NOT EXISTS (SELECT 1 FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'platform_leads' AND COLUMN_NAME = 'defer_until'),
        'ALTER TABLE platform_leads ADD COLUMN defer_until DATETIME NULL',
        'SELECT 1'
    )
);
PREPARE tf_stmt FROM @tf_sql;
EXECUTE tf_stmt;
DEALLOCATE PREPARE tf_stmt;

SET @tf_sql := (
    SELECT IF(
        EXISTS (SELECT 1 FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'platform_leads')
        AND NOT EXISTS (SELECT 1 FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'platform_leads' AND COLUMN_NAME = 'defer_count'),
        'ALTER TABLE platform_leads ADD COLUMN defer_count TINYINT UNSIGNED NOT NULL DEFAULT 0',
        'SELECT 1'
    )
);
PREPARE tf_stmt FROM @tf_sql;
EXECUTE tf_stmt;
DEALLOCATE PREPARE tf_stmt;
