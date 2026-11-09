-- فصل الزيارات البشرية عن الطلبات الآلية (بوتات/زواحف/فحوصات تشغيل) في visitor_logs.
-- الأرقام الخام بتفضل محفوظة، والـ Overview بيعد is_bot = 0 بس كـ «زوار حقيقيين». ALTER عادي (من غير IF NOT EXISTS: الإنتاج MySQL).
-- الكود بيشتغل قبل تطبيق الملف ده (VisitorQuality::hasBotColumn)، بس من غير تعليم is_bot.
ALTER TABLE visitor_logs ADD COLUMN is_bot TINYINT(1) NOT NULL DEFAULT 0 AFTER is_authenticated;
ALTER TABLE visitor_logs ADD INDEX ix_vl_ip_created (ip_address, created_at);
ALTER TABLE visitor_logs ADD INDEX ix_vl_bot_created (is_bot, created_at);

-- تعليم الماضي: وكيل آلي معروف
UPDATE visitor_logs SET is_bot = 1
WHERE is_bot = 0 AND (user_agent IS NULL OR user_agent = ''
   OR user_agent REGEXP 'TourfectoOpsCheck|HeadlessChrome|PhantomJS|python-|aiohttp|curl/|wget|Go-http-client|axios|node-fetch|okhttp|libwww|Java/|GuzzleHttp|PostmanRuntime|bot|crawl|spider|slurp|scrapy|facebookexternalhit|Lighthouse|Pingdom|monitor|scanner|headless'
   OR user_agent NOT REGEXP '^(Mozilla|Opera)/');

-- تعليم الماضي: IP طلع 20 visitor_id مختلف أو أكتر في اليوم من غير تسجيل دخول (كوكي مش بيرجع = مش متصفح حقيقي)
UPDATE visitor_logs v
JOIN (SELECT ip_address, DATE(created_at) d FROM visitor_logs
      WHERE is_authenticated = 0 AND ip_address IS NOT NULL AND ip_address <> ''
      GROUP BY ip_address, DATE(created_at) HAVING COUNT(DISTINCT visitor_id) >= 20) f
  ON f.ip_address = v.ip_address AND f.d = DATE(v.created_at)
SET v.is_bot = 1
WHERE v.is_authenticated = 0;
