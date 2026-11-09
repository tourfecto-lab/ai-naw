-- عروض الأسعار للعملاء (CRM) برابط موقّع يقدر العميل يقبل/يرفض منه أونلاين.
-- بدون FOREIGN KEY عن قصد (نفس حذر باقي جداول CRM اللي بتتطبق يدويًا على MySQL).
-- الكود بيتحمّل غياب الجدول (بيرجّع رسالة واضحة) لحد ما الـmigration يتطبق.
CREATE TABLE IF NOT EXISTS `crm_quotes` (
    `id` INT(11) NOT NULL AUTO_INCREMENT,
    `user_id` INT(11) NOT NULL COMMENT 'صاحب الحساب (Tenant)',
    `contact_id` INT(11) NOT NULL,
    `created_by_user_id` INT(11) DEFAULT NULL,
    `quote_number` VARCHAR(30) NOT NULL,
    `title` VARCHAR(255) NOT NULL,
    `items_json` MEDIUMTEXT DEFAULT NULL COMMENT 'JSON: [{description, qty, unit_price}]',
    `currency` VARCHAR(10) NOT NULL DEFAULT 'USD',
    `subtotal` DECIMAL(12,2) NOT NULL DEFAULT 0,
    `discount` DECIMAL(12,2) NOT NULL DEFAULT 0,
    `total` DECIMAL(12,2) NOT NULL DEFAULT 0,
    `notes` TEXT DEFAULT NULL,
    `valid_until` DATE DEFAULT NULL,
    `token` VARCHAR(80) NOT NULL COMMENT 'رابط عام موقّع (random + HMAC)',
    `status` ENUM('draft','sent','accepted','declined','expired') NOT NULL DEFAULT 'draft',
    `sent_at` DATETIME DEFAULT NULL,
    `responded_at` DATETIME DEFAULT NULL,
    `response_name` VARCHAR(190) DEFAULT NULL COMMENT 'الاسم اللي العميل كتبه عند الرد',
    `response_ip` VARCHAR(64) DEFAULT NULL,
    `response_user_agent` VARCHAR(255) DEFAULT NULL,
    `response_note` VARCHAR(1000) DEFAULT NULL,
    `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `updated_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uq_crm_quotes_token` (`token`),
    UNIQUE KEY `uq_crm_quotes_number` (`user_id`, `quote_number`),
    KEY `idx_crm_quotes_contact` (`user_id`, `contact_id`),
    KEY `idx_crm_quotes_status` (`user_id`, `status`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci COMMENT='عروض أسعار CRM بقبول/رفض أونلاين';
