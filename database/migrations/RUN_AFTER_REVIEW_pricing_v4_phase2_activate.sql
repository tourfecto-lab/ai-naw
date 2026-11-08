-- ============================================================
-- Tourfecto - تسعير v4 / المرحلة 2 (تفعيل): شغّله بإيدك على السيرفر بعد موافقة Meta و Google بس.
-- مش بيتطبق تلقائيًا (الاسم مش بيبدأ بـ 20 فمش بيدخل في سلسلة الاختبار).
-- المتطلب: 2026_11_08_000001 و 2026_11_08_000002 اتشغلوا قبل كده. خد نسخة احتياطية من الجدولين الأول.
--
-- الباقات الشاملة بعد التفعيل (شهري / سنوي = 10 شهور):
--   الانطلاقة 129$ | النمو 279$ | الريادة 749$ | الوكالات 1,199$
-- المشتركين الحاليين: تثبيت السعر لأول 6 شهور محتاج كود منفصل، السعر الجديد هنا بيسري عند التجديد.
-- لازم كمان من لوحة الأدمن: تفعيل for_sale لباقات السوشيال والسمعة بعد الموافقة.
-- ============================================================

-- 1) فتح باقات الشات والإعلانات للبيع
UPDATE `subscription_plans` SET `is_active` = 1 WHERE `plan_code` LIKE 'chat-%' OR `plan_code` LIKE 'ads-%';
UPDATE `plan_pricing_display` SET `is_active` = 1 WHERE `plan_key` LIKE 'chat-%' OR `plan_key` LIKE 'ads-%';

-- 2) الباقات الشاملة: أسعار جديدة + رسائل الشات وردود التقييمات ترجع
UPDATE `subscription_plans` SET
    `price` = CASE `billing_cycle` WHEN 'yearly' THEN 1290.00 ELSE 129.00 END,
    `ai_message_limit` = 300, `review_auto_reply_limit` = 40,
    `features_json` = JSON_SET(COALESCE(`features_json`, JSON_OBJECT()), '$.whatsapp_bot', true)
WHERE `plan_code` IN ('starter_monthly', 'starter_yearly');

UPDATE `subscription_plans` SET
    `price` = CASE `billing_cycle` WHEN 'yearly' THEN 2790.00 ELSE 279.00 END,
    `ai_message_limit` = 1500, `review_auto_reply_limit` = 150,
    `features_json` = JSON_SET(COALESCE(`features_json`, JSON_OBJECT()), '$.whatsapp_bot', true)
WHERE `plan_code` IN ('professional_monthly', 'professional_yearly');

UPDATE `subscription_plans` SET
    `price` = CASE `billing_cycle` WHEN 'yearly' THEN 7490.00 ELSE 749.00 END,
    `ai_message_limit` = 6000, `review_auto_reply_limit` = 500,
    `features_json` = JSON_SET(COALESCE(`features_json`, JSON_OBJECT()), '$.whatsapp_bot', true)
WHERE `plan_code` IN ('enterprise_monthly', 'enterprise_yearly');

UPDATE `subscription_plans` SET
    `price` = CASE `billing_cycle` WHEN 'yearly' THEN 11990.00 ELSE 1199.00 END,
    `ai_message_limit` = 12000, `review_auto_reply_limit` = 1000,
    `features_json` = JSON_SET(COALESCE(`features_json`, JSON_OBJECT()), '$.whatsapp_bot', true)
WHERE `plan_code` IN ('agency_monthly', 'agency_yearly');

-- 3) جدول العرض
UPDATE `plan_pricing_display` SET `price_monthly` = 129.00,  `price_yearly` = 1290.00,  `chat_credits` = 300,   `review_credits` = 40,   `whatsapp_bot` = 1 WHERE `plan_key` = 'starter';
UPDATE `plan_pricing_display` SET `price_monthly` = 279.00,  `price_yearly` = 2790.00,  `chat_credits` = 1500,  `review_credits` = 150,  `whatsapp_bot` = 1 WHERE `plan_key` = 'professional';
UPDATE `plan_pricing_display` SET `price_monthly` = 749.00,  `price_yearly` = 7490.00,  `chat_credits` = 6000,  `review_credits` = 500,  `whatsapp_bot` = 1 WHERE `plan_key` = 'enterprise';
UPDATE `plan_pricing_display` SET `price_monthly` = 1199.00, `price_yearly` = 11990.00, `chat_credits` = 12000, `review_credits` = 1000, `whatsapp_bot` = 1 WHERE `plan_key` = 'agency';

SELECT `plan_code`, `price`, `ai_message_limit`, `review_auto_reply_limit`, `is_active` FROM `subscription_plans` WHERE `is_active` = 1 ORDER BY `sort_order`, `id`;
