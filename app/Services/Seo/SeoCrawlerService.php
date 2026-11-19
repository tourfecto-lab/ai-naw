<?php

require_once __DIR__ . '/SeoUrlResolver.php';
require_once __DIR__ . '/SeoRobotsPolicy.php';
require_once __DIR__ . '/../SeoExpert/SeoPageIdentity.php';

/**
 * Tourfecto - SEO: Multi-page Crawl Service (G1)
 * @version 1.1.0
 *
 * يسد فجوة "الزحف الكامل للموقع" (Ahrefs/SEMrush/Screaming Frog) بزحاف
 * نصي خفيف بـ PHP خالص (curl): يبدأ من الصفحة الرئيسية ويمشي بعرضٍ
 * (BFS) على الروابط الداخلية (نفس الدومين فقط) لحد حد أقصى من الصفحات
 * والعمق، ويفحص on-page أساسي لكل URL (title/meta description/H1/عدد
 * الكلمات/كود HTTP) ويحفظ النتائج في `seo_crawl_pages`، ويكشف التكرارات
 * (duplicate titles/H1) ويجمّع مقاييس على مستوى الموقع.
 *
 * المعايير (additive):
 *   - لا ينفّذ JavaScript ولا يحاكي متصفح (خارج النطاق G2 - يحتاج
 *     headless browser).
 *   - لا يزحف إلا روابط نفس الموقع (www وبدونها نفس الموقع) بتعمّق محدود،
 *     ويحترم robots.txt (مجموعة * أو TourfectoCrawler).
 *   - صفحات PHP المتحددة بمعامل (tour.php?id=5) صفحات مستقلة؛ معاملات التتبع
 *     بتتشال، والفلاتر/التقويم مابتتزحفش (SeoPageIdentity).
 *   - يفشل بأمان لو الموقع غير قابل للوصول (error موثّق، لا بيانات وهمية).
 *
 * الاختبار: الـ fetcher قابل للحقن لفحص منطق الزحف بدون شبكة حقيقية.
 */
class SeoCrawlerService
{
    public const USER_AGENT = 'TourfectoCrawler/1.0 (+SEO site crawler)';

    /** @var callable|null فاتح صفحات قابل للحقن (اختبارات) */
    private $fetcher;

    public function __construct($fetcher = null)
    {
        $this->fetcher = $fetcher;
    }

    /**
     * زحف الموقع بالكامل (محدود) وتخزين النتائج.
     *
     * @param Database $db
     * @param int      $websiteId
     * @param int      $userId
     * @param array    $opts {max_urls?:int, max_depth?:int, timeout?:int}
     * @return array{success:bool, website:?array, crawl_id:?string, summary:array, pages:array, error:?string}
     */
    public function crawl(Database $db, int $websiteId, int $userId, array $opts = []): array
    {
        $maxUrls = (int) ($opts['max_urls'] ?? 25);
        $maxUrls = max(3, min(100, $maxUrls));
        $maxDepth = (int) ($opts['max_depth'] ?? 3);
        $maxDepth = max(1, min(6, $maxDepth));

        $sites = $db->query(
            "SELECT id, user_id, main_url FROM websites WHERE id = ? AND user_id = ? LIMIT 1",
            [$websiteId, $userId]
        );
        if (empty($sites)) {
            return ['success' => false, 'website' => null, 'crawl_id' => null, 'summary' => [], 'pages' => [], 'error' => 'الموقع غير موجود'];
        }
        $site = $sites[0];
        $mainUrl = trim((string) ($site['main_url'] ?? ''));
        if (!preg_match('#^https?://#i', $mainUrl)) {
            return ['success' => false, 'website' => $site, 'crawl_id' => null, 'summary' => [], 'pages' => [], 'error' => 'رابط الموقع الأساسي غير صالح'];
        }

        $host = strtolower((string) parse_url($mainUrl, PHP_URL_HOST));
        $crawlId = 'crawl_' . date('Ymd_His') . '_' . substr(bin2hex(random_bytes(4)), 0, 8);
        $base = rtrim($mainUrl, '/');
        $origin = strtolower((string) parse_url($mainUrl, PHP_URL_SCHEME)) . '://' . $host . (parse_url($mainUrl, PHP_URL_PORT) ? ':' . (int) parse_url($mainUrl, PHP_URL_PORT) : '');

        // ---------- BFS ----------
        $visited = [];     // page key => depth (صفحات اتجابت فعلًا)
        $blocked = [];     // page key => true (ممنوعة في robots.txt)
        $alsoHosts = [];   // دومين الصفحة الرئيسية بعد التحويل (مثلًا example.com -> example.net)
        $queue = [[$base . '/', 0]];
        $pages = [];
        $checkedAt = date('Y-m-d H:i:s');
        $startWall = microtime(true);
        $timeBudget = (float) ($opts['time_budget'] ?? 90);
        $robots = $this->robotsTxt($origin);

        while (!empty($queue) && count($visited) < $maxUrls) {
            if (microtime(true) - $startWall > $timeBudget) {
                break;
            }
            [$url, $depth] = array_shift($queue);
            $key = self::pageKey($url);
            if ($key === null || isset($visited[$key]) || isset($blocked[$key])) {
                continue;
            }
            if ($robots !== '' && !SeoRobotsPolicy::access($robots, self::USER_AGENT, $url)['allowed']) {
                $blocked[$key] = true;
                continue;
            }
            $visited[$key] = $depth;

            $fetch = $this->fetch($url);
            $html = (string) ($fetch['body'] ?? '');
            $code = (int) ($fetch['code'] ?? 0);
            $finalUrl = is_string($fetch['url'] ?? null) && $fetch['url'] !== '' ? $fetch['url'] : $url;
            $page = [
                'url' => $url,
                'status_code' => $code,
                'depth' => $depth,
                'title' => null,
                'title_length' => null,
                'has_meta_description' => 0,
                'h1_count' => null,
                'h1_text' => null,
                'word_count' => null,
                'http_time_ms' => isset($fetch['time']) ? (int) round($fetch['time'] * 1000) : null,
                'fetch_error' => !empty($fetch['error']) ? mb_substr((string) $fetch['error'], 0, 250) : null,
            ];

            $parsed = empty($fetch['error']) && $html !== '' && $code < 400;
            if ($parsed) {
                $page['title'] = self::extractTitle($html);
                $page['title_length'] = $page['title'] !== null ? mb_strlen($page['title']) : null;
                $page['has_meta_description'] = (int) self::hasMetaDescription($html);
                [$page['h1_count'], $page['h1_text']] = self::extractH1($html);
                $page['word_count'] = self::extractWordCount($html);
            }

            $pages[] = $page;

            if ($depth === 0) {
                $finalHost = strtolower((string) parse_url($finalUrl, PHP_URL_HOST));
                if ($finalHost !== '' && self::siteHost($finalHost) !== self::siteHost($host)) {
                    $alsoHosts[] = $finalHost;
                }
            }

            // اكتشاف الروابط الداخلية (لو لسه في عمق للزحف). الروابط النسبية بتتحل على الرابط النهائي بعد التحويلات.
            if ($depth < $maxDepth && $parsed) {
                foreach (self::extractInternalLinks($html, $finalUrl, $host, $alsoHosts) as $link) {
                    $queue[] = [$link, $depth + 1];
                }
            }
        }

        // ---------- تخزين ----------
        $store = static function ($db) use ($websiteId, $userId, $crawlId, $pages, $checkedAt): void {
            $db->exec("DELETE FROM seo_crawl_pages WHERE website_id = ? AND user_id = ?", [$websiteId, $userId]);
            foreach ($pages as $p) {
                $db->query(
                    "INSERT INTO seo_crawl_pages
                        (website_id, user_id, crawl_id, url, status_code, depth, title, title_length,
                         has_meta_description, h1_count, h1_text, word_count, http_time_ms, fetch_error, checked_at)
                     VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)",
                    [
                        $websiteId, $userId, $crawlId, $p['url'], $p['status_code'], $p['depth'],
                        $p['title'], $p['title_length'], $p['has_meta_description'], $p['h1_count'],
                        $p['h1_text'], $p['word_count'], $p['http_time_ms'], $p['fetch_error'], $checkedAt,
                    ]
                );
            }
        };
        // الزحف القديم مايتمسحش إلا لو الجديد اتكتب كله
        method_exists($db, 'transaction') ? $db->transaction($store) : $store($db);

        $summary = self::aggregate($pages, $maxUrls);
        $summary['pages_blocked_by_robots'] = count($blocked);

        return [
            'success' => true,
            'website' => ['id' => (int) $site['id'], 'main_url' => $mainUrl, 'host' => $host],
            'crawl_id' => $crawlId,
            'summary' => $summary,
            'pages' => $pages,
            'error' => null,
        ];
    }

    /**
     * آخر زحف محفوظ لموقع + ملخصه.
     * @return array|null ['crawl_id', 'checked_at', 'pages', 'summary']
     */
    public function lastCrawl(Database $db, int $websiteId, int $userId): ?array
    {
        $rows = $db->query(
            "SELECT crawl_id, MAX(checked_at) AS checked_at FROM seo_crawl_pages
             WHERE website_id = ? AND user_id = ? GROUP BY crawl_id ORDER BY checked_at DESC LIMIT 1",
            [$websiteId, $userId]
        );
        if (empty($rows)) {
            return null;
        }
        $crawlId = $rows[0]['crawl_id'];
        $pages = $db->query(
            "SELECT url, status_code, depth, title, title_length, has_meta_description, h1_count,
                    h1_text, word_count, http_time_ms, fetch_error
             FROM seo_crawl_pages WHERE website_id = ? AND user_id = ? AND crawl_id = ?
             ORDER BY depth ASC, id ASC",
            [$websiteId, $userId, $crawlId]
        );
        return [
            'crawl_id' => $crawlId,
            'checked_at' => $rows[0]['checked_at'],
            'pages' => $pages,
            'summary' => self::aggregate($pages),
        ];
    }

    // ============================================================
    // Helpers (قابلة للاختبار المباشر)
    // ============================================================

    /** طلب HTTP فعلي (curl) أو عبر الـ fetcher المحقون (اختبارات). */
    public function fetch(string $url): array
    {
        if ($this->fetcher !== null) {
            $res = call_user_func($this->fetcher, $url);
            return is_array($res) ? $res : ['body' => null, 'code' => 0, 'error' => 'invalid fetcher', 'time' => 0];
        }
        $start = microtime(true);
        $safe = SafeHttp::exec($url, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => 8,
            CURLOPT_CONNECTTIMEOUT => 6,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_USERAGENT => self::USER_AGENT,
        ], 4);
        $body = $safe['response'];
        $code = $safe['code'];
        $error = $safe['error'];
        return ['body' => $body === false ? null : $body, 'code' => $code, 'error' => $error === '' ? null : $error, 'time' => microtime(true) - $start, 'url' => (string) ($safe['url'] ?? $url)];
    }

    /** robots.txt الموقع، أو '' لو مش موجود/مش متاح (يعني مسموح بكل حاجة). */
    private function robotsTxt(string $origin): string
    {
        $r = $this->fetch($origin . '/robots.txt');
        if (!empty($r['error']) || (int) ($r['code'] ?? 0) !== 200) {
            return '';
        }
        return mb_substr((string) ($r['body'] ?? ''), 0, 500000, '8bit');
    }

    /** الدومين من غير www: www.example.com وexample.com نفس الموقع. */
    public static function siteHost(string $host): string
    {
        return (string) preg_replace('/^www\./', '', rtrim(strtolower($host), '.'));
    }

    /**
     * رابط صالح للزحف: نفس الرابط من غير fragment ومن غير معاملات التتبع، أو null لو مش صفحة
     * (بروتوكول تاني، أو معاملات فلاتر/تقويم).
     */
    public static function normalizeUrl(string $url): ?string
    {
        $parts = parse_url($url);
        if (!$parts || empty($parts['scheme']) || empty($parts['host']) || isset($parts['user']) || isset($parts['pass'])) {
            return null;
        }
        $scheme = strtolower($parts['scheme']);
        if (!in_array($scheme, ['http', 'https'], true)) {
            return null;
        }
        $identity = SeoPageIdentity::normalize($parts['query'] ?? '');
        if (!$identity['ok']) {
            return null;
        }
        $host = strtolower((string) $parts['host']);
        $port = isset($parts['port']) ? ':' . (int) $parts['port'] : '';
        $path = (string) ($parts['path'] ?? '');
        if ($path === '') {
            $path = '/';
        }
        return $scheme . '://' . $host . $port . $path . ($identity['query'] !== '' ? '?' . $identity['query'] : '');
    }

    /** مفتاح منع التكرار: نفس الصفحة بـ http/https أو www/بدون أو / في الآخر تتعد مرة واحدة. */
    public static function pageKey(string $url): ?string
    {
        $normalized = self::normalizeUrl($url);
        if ($normalized === null) {
            return null;
        }
        $p = parse_url($normalized);
        $path = rtrim((string) ($p['path'] ?? '/'), '/');
        return self::siteHost((string) $p['host']) . (isset($p['port']) ? ':' . (int) $p['port'] : '') . ($path === '' ? '/' : $path) . (isset($p['query']) ? '?' . $p['query'] : '');
    }

    /**
     * استخراج الروابط الداخلية (نفس الموقع) من HTML مع حل المسارات النسبية و<base href>.
     * @param string[] $alsoHosts دومينات تانية بتاعة نفس الموقع (مثلًا بعد تحويل الصفحة الرئيسية)
     */
    public static function extractInternalLinks(string $html, string $baseUrl, string $host, array $alsoHosts = []): array
    {
        if (!preg_match_all('/<a\b[^>]*?\bhref\s*=\s*(?:"([^"]*)"|\'([^\']*)\'|([^\s"\'>]+))/i', $html, $m, PREG_SET_ORDER)) {
            return [];
        }
        if (preg_match('/<base\b[^>]*?\bhref\s*=\s*(?:"([^"]*)"|\'([^\']*)\'|([^\s"\'>]+))/i', $html, $bm)) {
            $declared = self::resolveUrl($baseUrl, (string) ($bm[3] ?? '') !== '' ? $bm[3] : ((string) ($bm[2] ?? '') !== '' ? $bm[2] : (string) $bm[1]));
            if ($declared !== null) {
                $baseUrl = $declared;
            }
        }
        $sameSite = [self::siteHost($host) => true];
        foreach ($alsoHosts as $h) {
            $sameSite[self::siteHost((string) $h)] = true;
        }
        $links = [];
        foreach ($m as $match) {
            $href = trim((string) (($match[3] ?? '') !== '' ? $match[3] : (($match[2] ?? '') !== '' ? $match[2] : $match[1])));
            if ($href === '' || $href[0] === '#' || preg_match('#^(mailto:|tel:|data:|javascript:|sms:|whatsapp:)#i', $href)) {
                continue;
            }
            $resolved = self::resolveUrl($baseUrl, $href);
            if ($resolved === null) {
                continue;
            }
            $linkHost = strtolower((string) parse_url($resolved, PHP_URL_HOST));
            if (!isset($sameSite[self::siteHost($linkHost)])) {
                continue; // خارجي - لا نزحف خارج الموقع
            }
            $path = (string) parse_url($resolved, PHP_URL_PATH);
            // تجاهل امتدادات الملفات الثابتة (صور/مستندات)
            if (preg_match('/\.(png|jpe?g|gif|webp|avif|svg|ico|css|js|pdf|zip|mp4|webm|woff2?|xml|gz|mp3)$/i', $path)) {
                continue;
            }
            $normalized = self::normalizeUrl($resolved);
            $key = $normalized !== null ? self::pageKey($normalized) : null;
            if ($key !== null && !isset($links[$key])) {
                $links[$key] = $normalized;
            }
        }
        return array_values($links);
    }

    /** حل رابط نسبي/مطلق مقابل رابط أساسي (RFC 3986، بدون الـ fragment). */
    public static function resolveUrl(string $base, string $link): ?string
    {
        $resolved = SeoUrlResolver::resolve($base, $link);
        if ($resolved === null) {
            return null;
        }
        return explode('#', $resolved, 2)[0];
    }

    public static function extractTitle(string $html): ?string
    {
        if (preg_match('/<title[^>]*>(.*?)<\/title>/is', $html, $m)) {
            $t = trim(html_entity_decode(strip_tags($m[1]), ENT_QUOTES | ENT_HTML5, 'UTF-8'));
            return $t === '' ? null : mb_substr($t, 0, 500);
        }
        return null;
    }

    /** وصف الصفحة موجود ومش فاضي، أيًا كان ترتيب الخصائص (content قبل name أو بعدها). */
    public static function hasMetaDescription(string $html): bool
    {
        if (!preg_match_all('/<meta\b[^>]*>/i', $html, $tags)) {
            return false;
        }
        foreach ($tags[0] as $tag) {
            $attrs = [];
            if (preg_match_all('/([a-zA-Z_:][-a-zA-Z0-9_:.]*)\s*=\s*(?:"([^"]*)"|\'([^\']*)\'|([^\s"\'>]+))/', $tag, $am, PREG_SET_ORDER)) {
                foreach ($am as $a) {
                    // PREG_SET_ORDER: المجموعات اللي بعد المطابقة مابتظهرش، فالموجودة الأخيرة هي القيمة
                    $attrs[strtolower($a[1])] = isset($a[4]) ? $a[4] : (isset($a[3]) ? $a[3] : $a[2]);
                }
            }
            if (strtolower(trim((string) ($attrs['name'] ?? ''))) === 'description'
                && trim(html_entity_decode((string) ($attrs['content'] ?? ''), ENT_QUOTES | ENT_HTML5, 'UTF-8')) !== '') {
                return true;
            }
        }
        return false;
    }

    /** @return array{0:int,1:?string} [عدد H1، نص أول H1] */
    public static function extractH1(string $html): array
    {
        if (preg_match_all('/<h1\b[^>]*>(.*?)<\/h1>/is', $html, $m)) {
            $text = trim(html_entity_decode(strip_tags($m[1][0]), ENT_QUOTES | ENT_HTML5, 'UTF-8'));
            return [count($m[0]), $text === '' ? null : mb_substr($text, 0, 500)];
        }
        return [0, null];
    }

    /** عدد كلمات النص المرئي (بعد إزالة script/style). */
    public static function extractWordCount(string $html): int
    {
        $body = '';
        if (preg_match('/<body[^>]*>(.*)<\/body>/is', $html, $bm)) {
            $body = $bm[1];
        }
        $text = preg_replace('/<(script|style|noscript)\b[^>]*>.*?<\/\1>/is', ' ', $body);
        $text = trim(preg_replace('/\s+/', ' ', strip_tags((string) $text)));
        $words = preg_split('/\s+/u', $text, -1, PREG_SPLIT_NO_EMPTY);
        return count($words);
    }

    /**
     * تجميع مقاييس الزحف من صفحاته. الصفحة الفاشلة بتتعد خطأ واحد بس، ومابتتحسبش
     * "ناقص وصف/H1" لأن محتواها ما اتقراش. الأرقام ممكن تيجي نصوص من قاعدة البيانات.
     */
    public static function aggregate(array $pages, int $maxUrls = 25): array
    {
        $ok = 0;
        $failed = 0;
        $missingMeta = 0;
        $missingH1 = 0;
        $avgTime = 0.0;
        $wordCounts = [];
        $titles = [];
        $h1s = [];

        foreach ($pages as $p) {
            $code = (int) ($p['status_code'] ?? 0);
            $isOk = $code >= 200 && $code < 400 && empty($p['fetch_error']);
            if ($isOk) {
                $ok++;
            } else {
                $failed++;
            }
            // اتقرت فعلًا = H1 اتعد (0 أو أكتر)
            $read = isset($p['h1_count']) && is_numeric($p['h1_count']);
            if ($read && !(int) ($p['has_meta_description'] ?? 0)) {
                $missingMeta++;
            }
            if ($read && (int) $p['h1_count'] === 0) {
                $missingH1++;
            }
            if (!empty($p['http_time_ms'])) {
                $avgTime += (float) $p['http_time_ms'];
            }
            if (isset($p['word_count']) && is_numeric($p['word_count'])) {
                $wordCounts[] = (int) $p['word_count'];
            }
            if (!empty($p['title'])) {
                $titles[mb_strtolower((string) $p['title'])][] = (string) $p['url'];
            }
            if (!empty($p['h1_text'])) {
                $h1s[mb_strtolower((string) $p['h1_text'])][] = (string) $p['url'];
            }
        }

        $duplicateTitles = array_values(array_filter(
            $titles,
            static fn ($urls) => count($urls) > 1
        ));

        $duplicateH1 = array_values(array_filter(
            $h1s,
            static fn ($urls) => count($urls) > 1
        ));

        return [
            'pages_checked' => count($pages),
            'pages_limit' => $maxUrls,
            'pages_ok' => $ok,
            'pages_with_errors' => $failed,
            'pages_missing_meta_description' => $missingMeta,
            'pages_missing_h1' => $missingH1,
            'duplicate_titles' => count($duplicateTitles),
            'duplicate_h1' => count($duplicateH1),
            'avg_response_ms' => count($pages) > 0 ? (int) round($avgTime / count($pages)) : 0,
            'avg_word_count' => count($wordCounts) > 0 ? (int) round(array_sum($wordCounts) / count($wordCounts)) : 0,
        ];
    }
}
