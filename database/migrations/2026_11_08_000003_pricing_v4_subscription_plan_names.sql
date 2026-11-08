-- Allow active catalog keys such as content-lite, seo-essential and agency.
-- The original three-value ENUM rejects these paid subscriptions in strict SQL mode.
-- Only widen the legacy column; prices, plan activation and existing subscriptions are unchanged.
-- Preserve the current nullability, default, collation, comment and any legacy values.
-- A VARCHAR already at least 50 characters wide is deliberately left as configured.

SET @tf_plan_name_sql := (
    SELECT CASE
        WHEN DATA_TYPE = 'enum' OR (DATA_TYPE = 'varchar' AND CHARACTER_MAXIMUM_LENGTH < 50)
        THEN CONCAT(
            'ALTER TABLE `subscriptions` MODIFY COLUMN `plan_name` VARCHAR(',
            GREATEST(50, COALESCE(CHARACTER_MAXIMUM_LENGTH, 50)), ')',
            ' CHARACTER SET ', CHARACTER_SET_NAME, ' COLLATE ', COLLATION_NAME,
            IF(IS_NULLABLE = 'YES', ' NULL', ' NOT NULL'),
            CASE
                WHEN COLUMN_DEFAULT IS NULL THEN IF(IS_NULLABLE = 'YES', ' DEFAULT NULL', '')
                WHEN LOCATE('MariaDB', VERSION()) > 0 THEN CONCAT(' DEFAULT ', COLUMN_DEFAULT)
                ELSE CONCAT(' DEFAULT ', QUOTE(COLUMN_DEFAULT))
            END,
            ' COMMENT ', QUOTE(COLUMN_COMMENT)
        )
        ELSE 'SELECT 1'
    END
    FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'subscriptions' AND COLUMN_NAME = 'plan_name'
    LIMIT 1
);
SET @tf_plan_name_sql := COALESCE(@tf_plan_name_sql, 'SELECT 1');
PREPARE tf_plan_name_stmt FROM @tf_plan_name_sql;
EXECUTE tf_plan_name_stmt;
DEALLOCATE PREPARE tf_plan_name_stmt;
