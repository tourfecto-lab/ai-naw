-- ============================================================
-- Tourfecto - تسعير v4 / المرحلة 2 (تجهيز): شات AI + إدارة الإعلانات - مقفولة للبيع (is_active = 0)
-- @date 2026-11-08
--
-- الباقات دي بتتسجل دلوقتي بس مبتظهرش في صفحة الأسعار ومحدش يقدر يشتري منها.
-- التفعيل بعد موافقة Meta/Google بملف RUN_AFTER_REVIEW_pricing_v4_phase2_activate.sql.
--   شات AI (واتساب/ماسنجر/إنستجرام): 29$ / 79$ / 199$   | إدارة الإعلانات: 39$ / 99$ / 249$  (السنوي = 10 شهور)
-- ملحوظة: إنفاق الإعلانات نفسه بيتدفع لـ Meta/Google مباشرة، والباقة هنا رسوم الإدارة والذكاء الاصطناعي بس.
-- باقات السوشيال والسمعة مش هنا: بتتحكم فيها من لوحة الأدمن (for_sale) ومقفولة لحد الموافقة.
-- ============================================================

INSERT INTO `subscription_plans`
    (`plan_code`, `name`, `billing_cycle`, `price`, `currency`, `ai_analysis_limit`, `ai_message_limit`, `review_auto_reply_limit`, `websites_limit`, `features_json`, `is_active`, `sort_order`)
VALUES
    ('chat-lite_monthly', 'شات AI أساسي', 'monthly', 29.00, 'USD', 0, 300, 0, 1,
     JSON_OBJECT('whatsapp_bot', true, 'auto_pilot', false, 'advanced_analytics', false, 'competitor_analysis', 0, 'multiple_websites', 1, 'ai_assistant_messages', 60,
                 'ai_visibility', 0, 'seo_data', 0, 'seo_markets', 0, 'seo_cycles', 0, 'seo_max_pages', 100, 'website_generations', 0, 'website_items', 0,
                 'articles', 0, 'marketing_tools', 0, 'media_images', 0, 'media_videos', 0, 'ai_tools', 0, 'requires_review', true), 0, 30),
    ('chat-pro_monthly', 'شات AI احترافي', 'monthly', 79.00, 'USD', 0, 1500, 0, 1,
     JSON_OBJECT('whatsapp_bot', true, 'auto_pilot', true, 'advanced_analytics', false, 'competitor_analysis', 0, 'multiple_websites', 1, 'ai_assistant_messages', 200,
                 'ai_visibility', 0, 'seo_data', 0, 'seo_markets', 0, 'seo_cycles', 0, 'seo_max_pages', 100, 'website_generations', 0, 'website_items', 0,
                 'articles', 0, 'marketing_tools', 0, 'media_images', 0, 'media_videos', 0, 'ai_tools', 0, 'requires_review', true), 0, 31),
    ('chat-max_monthly', 'شات AI ماكس', 'monthly', 199.00, 'USD', 0, 6000, 0, 3,
     JSON_OBJECT('whatsapp_bot', true, 'auto_pilot', true, 'advanced_analytics', true, 'competitor_analysis', 0, 'multiple_websites', 3, 'ai_assistant_messages', 600,
                 'ai_visibility', 0, 'seo_data', 0, 'seo_markets', 0, 'seo_cycles', 0, 'seo_max_pages', 100, 'website_generations', 0, 'website_items', 0,
                 'articles', 0, 'marketing_tools', 0, 'media_images', 0, 'media_videos', 0, 'ai_tools', 0, 'requires_review', true), 0, 32),
    ('ads-lite_monthly', 'إدارة إعلانات أساسي', 'monthly', 39.00, 'USD', 0, 0, 0, 1,
     JSON_OBJECT('whatsapp_bot', false, 'auto_pilot', false, 'advanced_analytics', false, 'competitor_analysis', 0, 'multiple_websites', 1, 'ai_assistant_messages', 60,
                 'ai_visibility', 0, 'seo_data', 0, 'seo_markets', 0, 'seo_cycles', 0, 'seo_max_pages', 100, 'website_generations', 0, 'website_items', 0,
                 'articles', 0, 'marketing_tools', 0, 'media_images', 0, 'media_videos', 0, 'ai_tools', 30,
                 'ads_accounts', 1, 'ads_campaigns', 3, 'requires_review', true), 0, 33),
    ('ads-pro_monthly', 'إدارة إعلانات احترافي', 'monthly', 99.00, 'USD', 0, 0, 0, 1,
     JSON_OBJECT('whatsapp_bot', false, 'auto_pilot', true, 'advanced_analytics', false, 'competitor_analysis', 0, 'multiple_websites', 1, 'ai_assistant_messages', 200,
                 'ai_visibility', 0, 'seo_data', 0, 'seo_markets', 0, 'seo_cycles', 0, 'seo_max_pages', 100, 'website_generations', 0, 'website_items', 0,
                 'articles', 0, 'marketing_tools', 0, 'media_images', 0, 'media_videos', 0, 'ai_tools', 120,
                 'ads_accounts', 3, 'ads_campaigns', 10, 'requires_review', true), 0, 34),
    ('ads-max_monthly', 'إدارة إعلانات ماكس', 'monthly', 249.00, 'USD', 0, 0, 0, 1,
     JSON_OBJECT('whatsapp_bot', false, 'auto_pilot', true, 'advanced_analytics', true, 'competitor_analysis', 0, 'multiple_websites', 1, 'ai_assistant_messages', 600,
                 'ai_visibility', 0, 'seo_data', 0, 'seo_markets', 0, 'seo_cycles', 0, 'seo_max_pages', 100, 'website_generations', 0, 'website_items', 0,
                 'articles', 0, 'marketing_tools', 0, 'media_images', 0, 'media_videos', 0, 'ai_tools', 400,
                 'ads_accounts', 10, 'ads_campaigns', 100, 'requires_review', true), 0, 35)
ON DUPLICATE KEY UPDATE `price` = VALUES(`price`), `features_json` = VALUES(`features_json`), `ai_message_limit` = VALUES(`ai_message_limit`), `websites_limit` = VALUES(`websites_limit`);

INSERT INTO `subscription_plans`
    (`plan_code`, `name`, `billing_cycle`, `price`, `currency`, `ai_analysis_limit`, `ai_message_limit`, `review_auto_reply_limit`, `websites_limit`, `features_json`, `is_active`, `sort_order`)
SELECT REPLACE(`plan_code`, '_monthly', '_yearly'), `name`, 'yearly', `price` * 10, `currency`, `ai_analysis_limit`, `ai_message_limit`, `review_auto_reply_limit`, `websites_limit`, `features_json`, `is_active`, `sort_order`
FROM `subscription_plans`
WHERE `plan_code` IN ('chat-lite_monthly', 'chat-pro_monthly', 'chat-max_monthly', 'ads-lite_monthly', 'ads-pro_monthly', 'ads-max_monthly')
ON DUPLICATE KEY UPDATE `price` = VALUES(`price`), `features_json` = VALUES(`features_json`), `ai_message_limit` = VALUES(`ai_message_limit`), `websites_limit` = VALUES(`websites_limit`);

INSERT INTO `plan_pricing_display`
    (`plan_key`, `name`, `price_monthly`, `price_yearly`, `currency`, `currency_symbol`, `ai_analysis`, `competitor_analysis`, `chat_credits`, `review_credits`, `multiple_websites`, `whatsapp_bot`, `auto_pilot`, `advanced_analytics`, `sort_order`, `is_active`)
VALUES
    ('chat-lite', 'شات AI أساسي',          29.00,  290.00,  'USD', '$', 0, 0, 300,  0, 1, 1, 0, 0, 30, 0),
    ('chat-pro',  'شات AI احترافي',        79.00,  790.00,  'USD', '$', 0, 0, 1500, 0, 1, 1, 1, 0, 31, 0),
    ('chat-max',  'شات AI ماكس',           199.00, 1990.00, 'USD', '$', 0, 0, 6000, 0, 3, 1, 1, 1, 32, 0),
    ('ads-lite',  'إدارة إعلانات أساسي',   39.00,  390.00,  'USD', '$', 0, 0, 0,    0, 1, 0, 0, 0, 33, 0),
    ('ads-pro',   'إدارة إعلانات احترافي', 99.00,  990.00,  'USD', '$', 0, 0, 0,    0, 1, 0, 1, 0, 34, 0),
    ('ads-max',   'إدارة إعلانات ماكس',    249.00, 2490.00, 'USD', '$', 0, 0, 0,    0, 1, 0, 1, 1, 35, 0)
ON DUPLICATE KEY UPDATE `price_monthly` = VALUES(`price_monthly`), `price_yearly` = VALUES(`price_yearly`), `chat_credits` = VALUES(`chat_credits`);
