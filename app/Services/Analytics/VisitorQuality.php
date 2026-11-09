<?php

/**
 * Tourfecto - فصل الزوار البشر عن البوتات والزواحف وفحوصات التشغيل في visitor_logs.
 *
 * السبب اللي كان بيطلّع «زوار حقيقيين» وهميين: كل طلب من غير كوكي بياخد visitor_id جديد، فبوت واحد
 * (أو فحص تشغيل / زاحف من مركز بيانات في فرنسا مثلًا) بيعمل آلاف «الزوار». الفلتر القديم كان على اسم الـ user-agent بس.
 *
 * دلوقتي:
 *  1) user-agent معروف كبوت/سكريبت، أو مش بيبدأ بـ Mozilla/ أو Opera/ (المتصفحات الحقيقية كلها كده) = بوت.
 *  2) نفس الـ IP بيطلب من غير كوكي ويطلّع 12 visitor_id مختلف أو أكتر في ساعة = بوت (الصفوف دي بتتعلّم is_bot=1 بأثر رجعي).
 *  3) الصف بيتحفظ دايمًا (الأرقام الخام)، والعمود is_bot بيفصل «زيارة بشرية» عن «طلب آلي».
 *
 * العمود is_bot بييجي من migration (2026_11_09_000002). لحد ما يتطبق، الدوال هنا بتشتغل بالفلتر القديم من غير ما تكسر حاجة.
 */
class VisitorQuality
{
    public const NON_HUMAN_AGENT = '/TourfectoOpsCheck|HeadlessChrome|PhantomJS|python-requests|python-urllib|aiohttp|curl\/|wget|Go-http-client|axios|node-fetch|okhttp|libwww|Java\/|GuzzleHttp|PostmanRuntime|bot\b|crawl|spider|slurp|scrapy|facebookexternalhit|Bytespider|GPTBot|ClaudeBot|PerplexityBot|Lighthouse|UptimeRobot|Pingdom|monitor|scanner|headless|http-client|HTTrack/i';

    /** عدد الـ visitor_id المختلفة من نفس الـ IP (من غير كوكي) في ساعة اللي بعده يتحسب بوت */
    public const IP_FLOOD_THRESHOLD = 12;

    /** شروط الصفحة الحقيقية (مش API ولا أدمن ولا محاولة مسح) + الوكلاء الآليين بالاسم (بيشتغل حتى قبل الـ migration) */
    public const PAGE_FILTER = "page_url NOT LIKE '/api/%' AND page_url NOT LIKE '/i18n-dict%' AND page_url NOT LIKE '/admin%' AND COALESCE(user_agent,'') NOT REGEXP 'TourfectoOpsCheck|HeadlessChrome|python-requests|curl/|wget|Go-http-client|bot|crawl|spider|monitor' AND page_url NOT REGEXP '(wp-admin|wp-login|wp-content|wp-includes|xmlrpc|phpmyadmin|/[.]env|/[.]git|[.]php$|cgi-bin|/vendor/|/actuator|[.]js$|/widget/)'";

    /** نفس الشرط من غير فلتر الوكيل/is_bot: الأرقام «الخام» (للمقارنة) */
    public const RAW_FILTER = "page_url NOT LIKE '/api/%' AND page_url NOT LIKE '/i18n-dict%' AND page_url NOT LIKE '/admin%'";

    /** @var bool|null */
    private static $hasBotColumn = null;

    public static function isNonHumanAgent(?string $userAgent): bool
    {
        $ua = trim((string) $userAgent);
        if ($ua === '' || preg_match(self::NON_HUMAN_AGENT, $ua) === 1) {
            return true;
        }
        // أي متصفح حقيقي (Chrome/Safari/Firefox/Edge/Samsung/Opera) بيبدأ بـ Mozilla/ أو Opera/
        return stripos($ua, 'Mozilla/') !== 0 && stripos($ua, 'Opera/') !== 0;
    }

    /** هل جدول visitor_logs فيه عمود is_bot؟ (بنتحقق مرة في الطلب) */
    public static function hasBotColumn(?Database $db = null): bool
    {
        if (self::$hasBotColumn !== null) {
            return self::$hasBotColumn;
        }
        try {
            $db = $db ?: Database::getInstance();
            $rows = $db->query("SHOW COLUMNS FROM visitor_logs LIKE 'is_bot'");
            self::$hasBotColumn = !empty($rows);
        } catch (Throwable $e) {
            self::$hasBotColumn = false;
        }
        return self::$hasBotColumn;
    }

    /** للاختبارات */
    public static function resetColumnCache(): void
    {
        self::$hasBotColumn = null;
    }

    /** شرط SQL للزيارة البشرية الحقيقية */
    public static function humanSql(?Database $db = null): string
    {
        return self::PAGE_FILTER . (self::hasBotColumn($db) ? ' AND is_bot = 0' : '');
    }

    /** شرط SQL لكل الطلبات الخام (بشر + بوتات) على الصفحات */
    public static function rawSql(): string
    {
        return self::RAW_FILTER;
    }

    /**
     * هل الـ IP ده بيغرق الموقع بطلبات من غير كوكي؟ (قاعدة 2). لو أيوه بنعلّم صفوفه الأخيرة is_bot=1.
     */
    public static function isCookielessFlood(Database $db, string $ip): bool
    {
        if ($ip === '' || !self::hasBotColumn($db)) {
            return false;
        }
        try {
            $rows = $db->query(
                "SELECT COUNT(DISTINCT visitor_id) AS c FROM visitor_logs
                 WHERE ip_address = ? AND is_authenticated = 0 AND created_at >= DATE_SUB(NOW(), INTERVAL 1 HOUR)",
                [$ip]
            );
            $n = (int) ($rows[0]['c'] ?? 0);
            if ($n + 1 >= self::IP_FLOOD_THRESHOLD) {
                $db->exec(
                    "UPDATE visitor_logs SET is_bot = 1
                     WHERE ip_address = ? AND is_authenticated = 0 AND is_bot = 0 AND created_at >= DATE_SUB(NOW(), INTERVAL 1 HOUR)",
                    [$ip]
                );
                return true;
            }
        } catch (Throwable $e) {
            // فشل الفحص ما يوقفش التتبع
        }
        return false;
    }
}
