-- Customer-visible health of the scheduled SEO re-audit and IndexNow re-submission.
-- Plain ALTER TABLE (production is MySQL: no ADD COLUMN IF NOT EXISTS). Apply once.
ALTER TABLE `websites`
    ADD COLUMN `seo_audit_last_error` VARCHAR(500) NULL,
    ADD COLUMN `seo_audit_last_error_at` DATETIME NULL,
    ADD COLUMN `indexnow_last_error` VARCHAR(500) NULL,
    ADD COLUMN `indexnow_last_error_at` DATETIME NULL;
