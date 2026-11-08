-- Restore a missing schema prerequisite before the October 11 catalog repair
-- and later SEO/v3/v4 pricing migrations. This adds no prices or sale activation.
-- Default 0 matches the existing application fallback; subsequent catalog
-- migrations set their explicit limits. An existing configured column is untouched.

SET @tf_website_limit_exists := (
    SELECT COUNT(*) FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'subscription_plans' AND COLUMN_NAME = 'websites_limit'
);
SET @tf_website_limit_sql := IF(@tf_website_limit_exists = 0,
    'ALTER TABLE `subscription_plans` ADD COLUMN `websites_limit` INT NOT NULL DEFAULT 0',
    'SELECT 1');
PREPARE tf_website_limit_stmt FROM @tf_website_limit_sql;
EXECUTE tf_website_limit_stmt;
DEALLOCATE PREPARE tf_website_limit_stmt;
