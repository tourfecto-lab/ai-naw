-- ============================================================
-- Tourfecto - تسعير v4 / المرحلة 1: الخدمات الشغالة دلوقتي
-- @date 2026-11-08
--
-- السبب: واتساب/ماسنجر/إنستجرام والإعلانات والنشر وتقييمات جوجل واقفين لحد ما مراجعة Meta و Google تخلص،
-- فمينفعش الباقات تبيع رسائل شات وردود تقييمات مش شغالة.
--
-- 1) الباقات الشاملة (سيو + محتوى + استوديو):
--    الانطلاقة 79$ | النمو 149$ | الريادة 389$ | الوكالات 699$ (جديدة)   - السنوي = 10 شهور.
--    رسائل الشات وردود التقييمات = 0 في الباقات لحد الموافقة (رسائل مساعد الداشبورد لسه شغالة).
-- 2) باقات السيو لوحدها: 49$ / 129$ / 349$ (نفس الأكواد القديمة seo-essential / seo-growth / seo-agency).
-- 3) باقات المحتوى والمواقع لوحدها (جديدة): 19$ / 49$ / 119$.
--
-- بيعدّل بيانات حقيقية: اعمل نسخة احتياطية من subscription_plans و plan_pricing_display قبل التشغيل.
-- الباقات الموجودة بتتعدّل بـ JSON_SET عشان ميتمسحش أي إعداد الأدمن حطه (زي social_tier).
-- ملحوظة: "studio_credit_usd" قيمة مسجلة للعرض فقط، وتطبيقها كرصيد شهري محتاج ربط في كود الاستوديو.
-- ملحوظة: السعر الجديد بيسري على أي اشتراك بيتجدد بعد التشغيل؛ تثبيت سعر المؤسسين للمشتركين الحاليين محتاج كود منفصل.
-- ============================================================

-- ---------- 1) الباقات الشاملة الحالية ----------

-- الانطلاقة
UPDATE `subscription_plans` SET
    `price` = CASE `billing_cycle` WHEN 'yearly' THEN 790.00 ELSE 79.00 END,
    `ai_analysis_limit` = 5, `ai_message_limit` = 0, `review_auto_reply_limit` = 0, `websites_limit` = 1,
    `features_json` = JSON_SET(COALESCE(`features_json`, JSON_OBJECT()),
        '$.whatsapp_bot', false, '$.competitor_analysis', 1, '$.multiple_websites', 1, '$.ai_assistant_messages', 400,
        '$.ai_visibility', 30, '$.seo_data', 300, '$.seo_markets', 1, '$.seo_cycles', 2, '$.seo_max_pages', 100,
        '$.website_generations', 3, '$.website_items', 80, '$.articles', 12, '$.marketing_tools', 100,
        '$.media_images', 10, '$.media_videos', 0, '$.ai_tools', 120, '$.studio_credit_usd', 5)
WHERE `plan_code` IN ('starter_monthly', 'starter_yearly');

-- النمو
UPDATE `subscription_plans` SET
    `price` = CASE `billing_cycle` WHEN 'yearly' THEN 1490.00 ELSE 149.00 END,
    `ai_analysis_limit` = 20, `ai_message_limit` = 0, `review_auto_reply_limit` = 0, `websites_limit` = 2,
    `features_json` = JSON_SET(COALESCE(`features_json`, JSON_OBJECT()),
        '$.whatsapp_bot', false, '$.competitor_analysis', 3, '$.multiple_websites', 2, '$.ai_assistant_messages', 1500,
        '$.ai_visibility', 150, '$.seo_data', 1500, '$.seo_markets', 3, '$.seo_cycles', 4, '$.seo_max_pages', 300,
        '$.website_generations', 5, '$.website_items', 150, '$.articles', 14, '$.marketing_tools', 250,
        '$.media_images', 40, '$.media_videos', 2, '$.ai_tools', 250, '$.studio_credit_usd', 15)
WHERE `plan_code` IN ('professional_monthly', 'professional_yearly');

-- الريادة
UPDATE `subscription_plans` SET
    `price` = CASE `billing_cycle` WHEN 'yearly' THEN 3890.00 ELSE 389.00 END,
    `ai_analysis_limit` = 60, `ai_message_limit` = 0, `review_auto_reply_limit` = 0, `websites_limit` = 5,
    `features_json` = JSON_SET(COALESCE(`features_json`, JSON_OBJECT()),
        '$.whatsapp_bot', false, '$.competitor_analysis', 10, '$.multiple_websites', 5, '$.ai_assistant_messages', 5000,
        '$.ai_visibility', 600, '$.seo_data', 5000, '$.seo_markets', 6, '$.seo_cycles', 4, '$.seo_max_pages', 500,
        '$.website_generations', 12, '$.website_items', 300, '$.articles', 52, '$.marketing_tools', 500,
        '$.media_images', 120, '$.media_videos', 6, '$.ai_tools', 800, '$.studio_credit_usd', 40)
WHERE `plan_code` IN ('enterprise_monthly', 'enterprise_yearly');

-- ---------- 2) باقات السيو لوحدها ----------

-- سيو أساسي
UPDATE `subscription_plans` SET
    `price` = CASE `billing_cycle` WHEN 'yearly' THEN 490.00 ELSE 49.00 END,
    `ai_analysis_limit` = 3, `websites_limit` = 1,
    `features_json` = JSON_SET(COALESCE(`features_json`, JSON_OBJECT()),
        '$.competitor_analysis', 1, '$.multiple_websites', 1, '$.ai_assistant_messages', 60,
        '$.ai_visibility', 30, '$.seo_data', 300, '$.seo_markets', 1, '$.seo_cycles', 2, '$.seo_max_pages', 100,
        '$.articles', 2, '$.marketing_tools', 2, '$.ai_tools', 30)
WHERE `plan_code` IN ('seo-essential_monthly', 'seo-essential_yearly');

-- سيو النمو
UPDATE `subscription_plans` SET
    `price` = CASE `billing_cycle` WHEN 'yearly' THEN 1290.00 ELSE 129.00 END,
    `ai_analysis_limit` = 8, `websites_limit` = 2,
    `features_json` = JSON_SET(COALESCE(`features_json`, JSON_OBJECT()),
        '$.competitor_analysis', 3, '$.multiple_websites', 2, '$.ai_assistant_messages', 200,
        '$.ai_visibility', 150, '$.seo_data', 1500, '$.seo_markets', 3, '$.seo_cycles', 4, '$.seo_max_pages', 300,
        '$.articles', 4, '$.marketing_tools', 4, '$.ai_tools', 100)
WHERE `plan_code` IN ('seo-growth_monthly', 'seo-growth_yearly');

-- سيو الوكالات
UPDATE `subscription_plans` SET
    `price` = CASE `billing_cycle` WHEN 'yearly' THEN 3490.00 ELSE 349.00 END,
    `ai_analysis_limit` = 20, `websites_limit` = 5,
    `features_json` = JSON_SET(COALESCE(`features_json`, JSON_OBJECT()),
        '$.competitor_analysis', 10, '$.multiple_websites', 5, '$.ai_assistant_messages', 600,
        '$.ai_visibility', 600, '$.seo_data', 5000, '$.seo_markets', 6, '$.seo_cycles', 4, '$.seo_max_pages', 500,
        '$.articles', 12, '$.marketing_tools', 12, '$.ai_tools', 300)
WHERE `plan_code` IN ('seo-agency_monthly', 'seo-agency_yearly');

-- ---------- 3) باقات جديدة (الشهري بالقيم الصريحة، والسنوي بيتنسخ منه بـ 10 شهور) ----------
-- كل الحدود مكتوبة صراحةً لأن أي حد ناقص بياخد قيمة باقة الانطلاقة الافتراضية.

INSERT INTO `subscription_plans`
    (`plan_code`, `name`, `billing_cycle`, `price`, `currency`, `ai_analysis_limit`, `ai_message_limit`, `review_auto_reply_limit`, `websites_limit`, `features_json`, `is_active`, `sort_order`)
VALUES
    ('agency_monthly', 'الوكالات', 'monthly', 699.00, 'USD', 120, 0, 0, 15,
     JSON_OBJECT('whatsapp_bot', false, 'auto_pilot', true, 'advanced_analytics', true, 'white_label', true,
                 'competitor_analysis', 20, 'multiple_websites', 15, 'ai_assistant_messages', 8000,
                 'ai_visibility', 1200, 'seo_data', 10000, 'seo_markets', 12, 'seo_cycles', 4, 'seo_max_pages', 500,
                 'website_generations', 25, 'website_items', 600, 'articles', 80, 'marketing_tools', 800,
                 'media_images', 250, 'media_videos', 12, 'ai_tools', 1500, 'studio_credit_usd', 80), 1, 4),
    ('content-lite_monthly', 'محتوى أساسي', 'monthly', 19.00, 'USD', 0, 0, 0, 1,
     JSON_OBJECT('whatsapp_bot', false, 'auto_pilot', false, 'advanced_analytics', false,
                 'competitor_analysis', 0, 'multiple_websites', 1, 'ai_assistant_messages', 60,
                 'ai_visibility', 0, 'seo_data', 0, 'seo_markets', 0, 'seo_cycles', 0, 'seo_max_pages', 100,
                 'website_generations', 1, 'website_items', 20, 'articles', 2, 'marketing_tools', 20,
                 'media_images', 10, 'media_videos', 0, 'ai_tools', 30), 1, 13),
    ('content-pro_monthly', 'محتوى احترافي', 'monthly', 49.00, 'USD', 0, 0, 0, 3,
     JSON_OBJECT('whatsapp_bot', false, 'auto_pilot', false, 'advanced_analytics', false,
                 'competitor_analysis', 0, 'multiple_websites', 3, 'ai_assistant_messages', 200,
                 'ai_visibility', 0, 'seo_data', 0, 'seo_markets', 0, 'seo_cycles', 0, 'seo_max_pages', 100,
                 'website_generations', 3, 'website_items', 80, 'articles', 10, 'marketing_tools', 100,
                 'media_images', 30, 'media_videos', 1, 'ai_tools', 120), 1, 14),
    ('content-max_monthly', 'محتوى ماكس', 'monthly', 119.00, 'USD', 0, 0, 0, 10,
     JSON_OBJECT('whatsapp_bot', false, 'auto_pilot', false, 'advanced_analytics', false,
                 'competitor_analysis', 0, 'multiple_websites', 10, 'ai_assistant_messages', 600,
                 'ai_visibility', 0, 'seo_data', 0, 'seo_markets', 0, 'seo_cycles', 0, 'seo_max_pages', 100,
                 'website_generations', 10, 'website_items', 300, 'articles', 40, 'marketing_tools', 400,
                 'media_images', 80, 'media_videos', 3, 'ai_tools', 400), 1, 15)
ON DUPLICATE KEY UPDATE `price` = VALUES(`price`), `features_json` = VALUES(`features_json`), `ai_analysis_limit` = VALUES(`ai_analysis_limit`),
    `ai_message_limit` = VALUES(`ai_message_limit`), `review_auto_reply_limit` = VALUES(`review_auto_reply_limit`), `websites_limit` = VALUES(`websites_limit`);

INSERT INTO `subscription_plans`
    (`plan_code`, `name`, `billing_cycle`, `price`, `currency`, `ai_analysis_limit`, `ai_message_limit`, `review_auto_reply_limit`, `websites_limit`, `features_json`, `is_active`, `sort_order`)
SELECT REPLACE(`plan_code`, '_monthly', '_yearly'), `name`, 'yearly', `price` * 10, `currency`, `ai_analysis_limit`, `ai_message_limit`, `review_auto_reply_limit`, `websites_limit`, `features_json`, `is_active`, `sort_order`
FROM `subscription_plans`
WHERE `plan_code` IN ('agency_monthly', 'content-lite_monthly', 'content-pro_monthly', 'content-max_monthly')
ON DUPLICATE KEY UPDATE `price` = VALUES(`price`), `features_json` = VALUES(`features_json`), `ai_analysis_limit` = VALUES(`ai_analysis_limit`),
    `ai_message_limit` = VALUES(`ai_message_limit`), `review_auto_reply_limit` = VALUES(`review_auto_reply_limit`), `websites_limit` = VALUES(`websites_limit`);

-- ---------- جدول العرض (صفحة الأسعار) ----------

UPDATE `plan_pricing_display` SET `price_monthly` = 79.00,  `price_yearly` = 790.00,  `ai_analysis` = 5,  `competitor_analysis` = 1,  `chat_credits` = 0, `review_credits` = 0, `multiple_websites` = 1, `whatsapp_bot` = 0 WHERE `plan_key` = 'starter';
UPDATE `plan_pricing_display` SET `price_monthly` = 149.00, `price_yearly` = 1490.00, `ai_analysis` = 20, `competitor_analysis` = 3,  `chat_credits` = 0, `review_credits` = 0, `multiple_websites` = 2, `whatsapp_bot` = 0 WHERE `plan_key` = 'professional';
UPDATE `plan_pricing_display` SET `price_monthly` = 389.00, `price_yearly` = 3890.00, `ai_analysis` = 60, `competitor_analysis` = 10, `chat_credits` = 0, `review_credits` = 0, `multiple_websites` = 5, `whatsapp_bot` = 0 WHERE `plan_key` = 'enterprise';
UPDATE `plan_pricing_display` SET `price_monthly` = 49.00,  `price_yearly` = 490.00,  `ai_analysis` = 3,  `competitor_analysis` = 1,  `multiple_websites` = 1 WHERE `plan_key` = 'seo-essential';
UPDATE `plan_pricing_display` SET `price_monthly` = 129.00, `price_yearly` = 1290.00, `ai_analysis` = 8,  `competitor_analysis` = 3,  `multiple_websites` = 2 WHERE `plan_key` = 'seo-growth';
UPDATE `plan_pricing_display` SET `price_monthly` = 349.00, `price_yearly` = 3490.00, `ai_analysis` = 20, `competitor_analysis` = 10, `multiple_websites` = 5 WHERE `plan_key` = 'seo-agency';

INSERT INTO `plan_pricing_display`
    (`plan_key`, `name`, `price_monthly`, `price_yearly`, `currency`, `currency_symbol`, `ai_analysis`, `competitor_analysis`, `chat_credits`, `review_credits`, `multiple_websites`, `whatsapp_bot`, `auto_pilot`, `advanced_analytics`, `sort_order`, `is_active`)
VALUES
    ('agency',       'الوكالات',      699.00, 6990.00, 'USD', '$', 120, 20, 0, 0, 15, 0, 1, 1, 4,  1),
    ('content-lite', 'محتوى أساسي',   19.00,  190.00,  'USD', '$', 0,   0,  0, 0, 1,  0, 0, 0, 13, 1),
    ('content-pro',  'محتوى احترافي', 49.00,  490.00,  'USD', '$', 0,   0,  0, 0, 3,  0, 0, 0, 14, 1),
    ('content-max',  'محتوى ماكس',    119.00, 1190.00, 'USD', '$', 0,   0,  0, 0, 10, 0, 0, 0, 15, 1)
ON DUPLICATE KEY UPDATE `price_monthly` = VALUES(`price_monthly`), `price_yearly` = VALUES(`price_yearly`), `ai_analysis` = VALUES(`ai_analysis`),
    `competitor_analysis` = VALUES(`competitor_analysis`), `multiple_websites` = VALUES(`multiple_websites`);

-- للمراجعة بعد التشغيل
SELECT `plan_code`, `price`, `ai_analysis_limit`, `ai_message_limit`, `review_auto_reply_limit`, `websites_limit`, `is_active` FROM `subscription_plans` WHERE `is_active` = 1 ORDER BY `sort_order`, `id`;
