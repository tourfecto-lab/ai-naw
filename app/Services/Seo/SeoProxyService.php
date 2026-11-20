<?php

/**
 * Tourfecto - SEO Server-Side Proxy (Edge Rewriting)
 * @version 1.0.0
 *
 * التنفيذ التلقائي الحقيقي Server-Side: بدل الاعتماد على embed.js اللي
 * بيشتغل في المتصفح بس (واللي روبوتات الزحف ممكن تتجاهله)، الخدمة دي
 * بتجيب صفحة الموقع الأصلي وتعيد كتابة الـ HTML على مستوى السيرفر قبل
 * ما ترجع للمستخدم/للروبوت. النتيجة: جوجل وChatGPT وكل الزوّار بيشوفوا
 * النسخة المحسّنة مباشرة - مش مجرد حقن مؤقت في المتصفح.
 *
 * ده نفس اللي بتعمله Cloudflare (HTML Rewriter) وSearchPilot (SEO A/B)،
 * بس معمول للمواقع الخارجية من غير ما العميل يلمس سيرفر الاستضافة.
 */
class SeoProxyService
{
    /** @var Database */
    private $db;

    private $transport;

    public function __construct(Database $db, ?callable $transport = null)
    {
        $this->db = $db;
        $this->transport = $transport;
    }

    /** Same reply for an unknown token and for a site owned by someone else, so the token's validity is not revealed. */
    public const PREVIEW_UNAVAILABLE = 'Tourfecto proxy preview: sign in with the account that owns this connected site.';

    /**
     * معاينة /s/{token}: صفحة موقع العميل بعد إعادة كتابتها، لصاحب الموقع بس.
     * المسار ده بيعرض HTML العميل على دومين المنصة نفسه، فلو كان عام كان أي حساب
     * يقدر يخدم سكربت بتاعه من tourfecto.pro (نفس origin لوحة التحكم).
     *
     * @param string $embedToken توكن الموقع (من connectWebsite)
     * @param string $path المسار المطلوب
     * @param int $ownerId المستخدم المسجّل دخول؛ لازم يكون صاحب الموقع
     * @return array ['status'=>int, 'content_type'=>string, 'body'=>string]
     */
    public function render(string $embedToken, string $path, int $ownerId): array
    {
        $sites = $ownerId > 0 ? $this->db->query(
            "SELECT id, main_url, company_name, auto_pilot_mode, indexnow_key FROM websites
              WHERE embed_token = ? AND user_id = ? AND is_connected = 1 LIMIT 1",
            [$embedToken, $ownerId]
        ) : [];
        if (empty($sites)) {
            return ['status' => 404, 'content_type' => 'text/plain; charset=utf-8', 'body' => self::PREVIEW_UNAVAILABLE];
        }

        return $this->renderSite($sites[0], $path);
    }

    /**
     * خدمة صفحة/ملف لموقع معيّن بعد إعادة كتابته Server-Side.
     * بيُستخدم من render() (عبر embed_token) ومن وضع CNAME (عبر Host header).
     */
    public function renderSite(array $site, string $path = '/'): array
    {
        $origin = rtrim((string) $site['main_url'], '/');
        if ($path === '' || $path[0] !== '/' || str_starts_with($path, '//') || preg_match('/[\x00-\x20\\\\]/', $path)) {
            return ['status'=>400, 'content_type'=>'text/plain; charset=utf-8', 'body'=>'Invalid request target'];
        }
        $filePath = parse_url($path, PHP_URL_PATH) ?: '/';

        // ملف مفتاح IndexNow (بروتوكول IndexNow بيطلب وجود الملف على جذر
        // الدومين عشان يتحقق من ملكية المفتاح): بنخدمه Server-Side هنا.
        if (!empty($site['indexnow_key']) && $filePath === '/' . $site['indexnow_key'] . '.txt') {
            return ['status' => 200, 'content_type' => 'text/plain; charset=utf-8', 'body' => (string) $site['indexnow_key']];
        }

        // ملفات خاصة بيتم خدمتها Server-Side من غير ما نتعدى على الأصل
        if (in_array($filePath, ['/robots.txt','/llms.txt','/llms-full.txt','/sitemap.xml'], true) && !str_contains($path, '?')) {
            return $this->serveAuxFile($site, $filePath, $origin);
        }

        // حماية من الحلقة: الـ origin لازم يكون موقع العميل مش المنصة نفسها
        if (self::isPlatformHost((string) (parse_url($origin, PHP_URL_HOST) ?? ''))) {
            return ['status' => 421, 'content_type' => 'text/plain; charset=utf-8', 'body' => 'Tourfecto proxy: origin points to the platform itself'];
        }

        $originUrl = $origin . $path;
        $fetched = $this->fetch($originUrl);
        if ($fetched['body'] === null) {
            return ['status' => 502, 'content_type' => 'text/plain; charset=utf-8', 'body' => 'Tourfecto proxy: origin unreachable (' . ($fetched['error'] ?: "HTTP {$fetched['code']}") . ')'];
        }

        $status = (int) $fetched['code'];
        $contentType = (string) ($fetched['content_type'] ?? 'application/octet-stream');
        $body = (string) $fetched['body'];
        // Rewrite successful HTML only. Errors, redirects, XML and binary assets retain their semantics.
        if ($status === 200 && preg_match('~^(?:text/html|application/xhtml\+xml)(?:;|$)~i', $contentType)) {
            $body = $this->rewrite((int) $site['id'], $body, $originUrl, $_SERVER['HTTP_USER_AGENT'] ?? null);
        }
        $result = ['status'=>$status ?: 502, 'content_type'=>$contentType, 'body'=>$body, 'origin_headers'=>$fetched['origin_headers']??[]];
        if (in_array($status, [301,302,303,307,308], true) && !empty($fetched['location'])) $result['location']=$fetched['location'];
        return $result;
    }

    /**
     * إعادة كتابة الـ HTML Server-Side بناء على الإصلاحات المعتمدة.
     *
     * @param string|null $userAgent لتوزيع نسخ تجارب SEO A/B بشكل حتمي
     */
    public static function sameHomepage(string $pageUrl,string $homepage): bool
    {
        return strtolower((string)parse_url($pageUrl,PHP_URL_HOST))===strtolower((string)parse_url($homepage,PHP_URL_HOST)) && rtrim((string)parse_url($pageUrl,PHP_URL_PATH),'/')===rtrim((string)parse_url($homepage,PHP_URL_PATH),'/') && (string)parse_url($pageUrl,PHP_URL_QUERY)===(string)parse_url($homepage,PHP_URL_QUERY);
    }

    public function rewrite(int $websiteId, string $html, string $pageUrl, ?string $userAgent = null): string
    {
        $fixes = $this->db->query(
            "SELECT field_name, injected_code FROM auto_seo_applied_fixes
              WHERE website_id = ? AND is_active = 1",
            [$websiteId]
        );

        // SEO A/B Testing: أي تجربة نشطة على حقل معيّن بتاخد أولوية على
        // القيمة الثابتة من auto_seo_applied_fixes (توزيع حتمي لكل صفحة).
        $abService = new SeoAbTestService($this->db);

        $homeRows=$this->db->query('SELECT main_url FROM websites WHERE id=?',[$websiteId]);
        $homepage=(string)($homeRows[0]['main_url']??'');
        $isHomepage = $homepage !== '' && self::sameHomepage($pageUrl, $homepage);
        // نسخة التجربة بتتختار مرة واحدة لكل حقل في الصفحة (كل اختيار بيتسجل عرض)
        $variants = [];
        $variantFor = function (string $field) use (&$variants, $abService, $websiteId, $pageUrl, $userAgent, $isHomepage): ?array {
            if (!array_key_exists($field, $variants)) {
                $variants[$field] = $abService->pickVariant($websiteId, $field, $pageUrl, $userAgent, $isHomepage);
            }
            return $variants[$field];
        };
        $applied = [];
        foreach ($fixes as $fix) {
            if(in_array($fix['field_name'],['seo_title','seo_description','canonical_url','json_ld','faq_schema','speakable','og_tags'],true)&&!$isHomepage)continue;
            $field = (string) $fix['field_name'];
            $code  = (string) $fix['injected_code'];

            $variant = $variantFor($field);
            if ($variant !== null) {
                $code = $variant['value'];
            }

            $html = $this->applyRewrite($html, $field, $code, $pageUrl, $websiteId);
            $applied[$field] = true;
        }
        // تجربة على صفحة مالهاش إصلاح محفوظ للحقل ده (مثلًا عنوان صفحة رحلة): النسخة بتتطبق برضه
        foreach ($abService->runningFields($websiteId) as $field) {
            if (isset($applied[$field])) {
                continue;
            }
            $variant = $variantFor($field);
            if ($variant !== null) {
                $html = $this->applyRewrite($html, $field, (string) $variant['value'], $pageUrl, $websiteId);
            }
        }

        $active=CompetitorSiteExecutionService::activePatch($websiteId);
        if ($active && self::sameHomepage($pageUrl,$active['url'])) $html=CompetitorSiteExecutionService::rewrite($html,$active['patch']);

        // علامة صغيرة بتوضح إن الصفحة معدّلة Server-Side (للتصحيح مش أكتر)
        if (stripos($html, 'tourfecto-seo-proxy') === false) {
            $html = str_ireplace(
                '</head>',
                "<!-- tourfecto-seo-proxy: optimized server-side -->\n</head>",
                $html
            );
        }

        return $html;
    }

    /**
     * دومينات المنصة نفسها (APP_URL + اسم الـ vhost الفعلي + PLATFORM_HOSTS في .env).
     * الـ proxy ممنوع يمسك أي طلب عليها، وإلا هيحوّل المنصة لنفسها ويفضل يلف
     * (طلب -> proxy -> نفس الدومين -> proxy ...) لحد ما يطلع "origin unreachable
     * (Operation timed out after 20002 milliseconds)". ده بيحصل لو عميل ربط
     * https://tourfecto.pro نفسه كموقع Auto SEO وحالته is_connected = 1.
     *
     * @return string[] دومينات صغيرة الحروف بدون www ولا بورت
     */
    public static function platformHosts(): array
    {
        $hosts = [];
        $add = static function ($h) use (&$hosts) {
            $h = strtolower(trim((string) $h));
            if (strpos($h, '://') !== false) {
                $h = (string) parse_url($h, PHP_URL_HOST);
            }
            if (($p = strpos($h, ':')) !== false) {
                $h = substr($h, 0, $p);
            }
            $h = preg_replace('/^www\./', '', $h);
            if ($h !== '' && $h !== 'localhost' && !filter_var($h, FILTER_VALIDATE_IP)) {
                $hosts[$h] = true;
            }
        };
        $add(function_exists('env') ? env('APP_URL') : (getenv('APP_URL') ?: ''));
        $add($_SERVER['SERVER_NAME'] ?? '');
        foreach (explode(',', (string) (function_exists('env') ? env('PLATFORM_HOSTS') : getenv('PLATFORM_HOSTS'))) as $h) {
            $add($h);
        }
        return array_keys($hosts);
    }

    /** هل الدومين ده (أو أي subdomain منه) تبع المنصة نفسها؟ */
    public static function isPlatformHost(string $host): bool
    {
        $host = strtolower(trim($host));
        if (($p = strpos($host, ':')) !== false) {
            $host = substr($host, 0, $p);
        }
        $host = preg_replace('/^www\./', '', $host);
        if ($host === '') {
            return false;
        }
        foreach (self::platformHosts() as $ph) {
            if ($host === $ph || substr($host, -strlen('.' . $ph)) === '.' . $ph) {
                return true;
            }
        }
        return false;
    }

    /**
     * البحث عن موقع مربوط من خلال الـ Host header (وضع CNAME الحقيقي).
     * العميل بيشير CNAME من subdomain بتاعه لسيرفرنا، فالطلب بيوصل من غير
     * مسار /s/{token} والـ Host header بيبقى دومينه هو.
     */
    public function findByHost(string $host): ?array
    {
        $host = strtolower(trim($host));
        if (($pos = strpos($host, ':')) !== false) {
            $host = substr($host, 0, $pos);
        }
        $host = rtrim($host, '.');
        if ($host === '') {
            return null;
        }
        // المنصة نفسها: ما نمسكهاش أبدًا حتى لو في موقع عميل مربوط بنفس الدومين
        if (self::isPlatformHost($host)) {
            return null;
        }

        // بس المواقع اللي ملكيتها اتأكدت (ملف/meta/DNS TXT/إيميل الدومين/أدمن ووردبريس).
        // ربط Auto SEO لوحده مش إثبات ملكية: أي حساب كان يقدر يكتب دومين عميل تاني
        // (أو لاحقة زي com.eg) فيمسك زياراته لو الدومين ده مشاور على سيرفرنا.
        // نضيّق في SQL بآخر لفظين من الهوست (blog.x.com -> x.com)؛ المطابقة الدقيقة بتتعمل تحت.
        // قبل كده كل المواقع المتحقق منها كانت بتتسحب وتتفحص في PHP مع كل طلب لدومين عميل.
        $labels = explode('.', $host);
        $tail = implode('.', array_slice($labels, -2));
        $sites = $this->db->query(
            "SELECT id, user_id, main_url, company_name, auto_pilot_mode, indexnow_key FROM websites
              WHERE is_connected = 1 AND is_verified = 1 AND LOWER(main_url) LIKE ? ESCAPE '!' ORDER BY id ASC",
            ['%' . str_replace(['!', '%', '_'], ['!!', '!%', '!_'], $tail) . '%']
        );
        $best = null;
        $bestLength = -1;
        $ambiguous = false;
        foreach ($sites as $site) {
            $domain = rtrim(strtolower((string) (parse_url((string) $site['main_url'], PHP_URL_HOST) ?? '')), '.');
            if ($domain === '' || self::isPlatformHost($domain)) {
                continue;
            }
            // مطابقة مباشرة (www.example.com === www.example.com) أو أي
            // subdomain يشير CNAME لنا (blog.example.com -> example.com).
            if ($host !== $domain && substr($host, -strlen('.' . $domain)) !== '.' . $domain) {
                continue;
            }
            // الأدق يكسب (shop.example.com قبل example.com). نفس الدقة عند حسابين مختلفين = غموض، فما نخدمش حد.
            $length = strlen($domain);
            if ($length > $bestLength) {
                [$best, $bestLength, $ambiguous] = [$site, $length, false];
            } elseif ($length === $bestLength && (int) $site['user_id'] !== (int) $best['user_id']) {
                $ambiguous = true;
            }
        }
        if ($best === null) {
            return null;
        }
        if ($ambiguous) {
            if (class_exists('Logger')) {
                Logger::warning('SeoProxy CNAME: host claimed by more than one verified account; not served', ['host' => $host]);
            }
            return null;
        }
        // دومين متحقق لموقع Website Builder أو وكالة عند حساب تاني ليه توجيهه الخاص؛ ما نسحبوش منه.
        $owners = $this->verifiedRoutedDomainOwners($host);
        if ($owners && !in_array((int) $best['user_id'], $owners, true)) {
            return null;
        }
        return $best;
    }

    /**
     * أصحاب الدومين ده لو هو دومين متحقق في Website Builder/المدونة المستضافة أو دومين وكالة.
     * @return int[]
     */
    private function verifiedRoutedDomainOwners(string $host): array
    {
        $names = array_values(array_unique([$host, preg_replace('/^www\./', '', $host), 'www.' . preg_replace('/^www\./', '', $host)]));
        $marks = implode(',', array_fill(0, count($names), '?'));
        $owners = [];
        foreach ([
            "SELECT user_id FROM site_custom_domains WHERE state = 'verified' AND domain IN ({$marks})",
            "SELECT user_id FROM agency_domain_setups WHERE dns_state = 'verified' AND domain IN ({$marks})",
        ] as $sql) {
            try {
                foreach ($this->db->query($sql, $names) as $row) {
                    $owners[] = (int) $row['user_id'];
                }
            } catch (Throwable $e) {
                // الجدول مش موجود في البيئة دي: مفيش دومينات متحققة نحميها
            }
        }
        return array_values(array_unique($owners));
    }

    /** تطبيق إعادة كتابة واحدة على الـ HTML */
    private function applyRewrite(string $html, string $field, string $code, string $pageUrl, ?int $websiteId = null): string
    {
        switch ($field) {
            case 'seo_title':
                $title = trim(strip_tags($code));
                if ($title !== '') {
                    if (preg_match('/<title[^>]*>.*?<\/title>/is', $html)) {
                        $html = preg_replace('/<title[^>]*>.*?<\/title>/is', '<title>' . htmlspecialchars($title, ENT_QUOTES, 'UTF-8') . '</title>', $html, 1);
                    } else {
                        $html = str_ireplace('<head>', "<head>\n<title>" . htmlspecialchars($title, ENT_QUOTES, 'UTF-8') . '</title>', $html);
                    }
                }
                break;

            case 'seo_description':
                $desc = mb_substr(trim(strip_tags($code)), 0, 160);
                if ($desc !== '') {
                    $safe = htmlspecialchars($desc, ENT_QUOTES, 'UTF-8');
                    if (preg_match('/<meta\s+name=["\']description["\'][^>]*>/i', $html)) {
                        $html = preg_replace('/<meta\s+name=["\']description["\'][^>]*>/i', '<meta name="description" content="' . $safe . '">', $html, 1);
                    } else {
                        $html = str_ireplace('<head>', "<head>\n<meta name=\"description\" content=\"{$safe}\">", $html);
                    }
                }
                break;

            case 'canonical_url':
                $canonical = trim($code) !== '' ? trim($code) : $pageUrl;
                $safe = htmlspecialchars($canonical, ENT_QUOTES, 'UTF-8');
                if (preg_match('/<link\s+[^>]*rel=["\']canonical["\'][^>]*>/i', $html)) {
                    $html = preg_replace('/<link\s+[^>]*rel=["\']canonical["\'][^>]*>/i', '<link rel="canonical" href="' . $safe . '">', $html, 1);
                } else {
                    $html = str_ireplace('<head>', "<head>\n<link rel=\"canonical\" href=\"{$safe}\">", $html);
                }
                break;

            case 'viewport':
                if (preg_match('/<meta\s+[^>]*name=["\']viewport["\'][^>]*>/i', $html)) {
                    $html = preg_replace('/<meta\s+[^>]*name=["\']viewport["\'][^>]*>/i', '<meta name="viewport" content="width=device-width, initial-scale=1">', $html, 1);
                } else {
                    $html = str_ireplace('<head>', '<head>' . "\n" . '<meta name="viewport" content="width=device-width, initial-scale=1">', $html);
                }
                break;

            case 'robots_meta':
                if (preg_match('/<meta\s+[^>]*name=["\']robots["\'][^>]*>/i', $html)) {
                    $html = preg_replace('/<meta\s+[^>]*name=["\']robots["\'][^>]*>/i', '<meta name="robots" content="' . htmlspecialchars(trim(strip_tags($code)), ENT_QUOTES, 'UTF-8') . '">', $html, 1);
                } else {
                    $html = str_ireplace('<head>', '<head>' . "\n" . '<meta name="robots" content="' . htmlspecialchars(trim(strip_tags($code)), ENT_QUOTES, 'UTF-8') . '">', $html);
                }
                break;

            case 'json_ld':
            case 'faq_schema':
            case 'speakable':
                $json = $this->normalizeJsonLd($code);
                if ($json !== '') {
                    $block = "\n<script type=\"application/ld+json\">\n" . $json . "\n</script>\n";
                    $html = str_ireplace('<head>', "<head>{$block}", $html);
                }
                break;

            case 'og_tags':
                // code بيحتوي على وسوم <meta property="og:..."> جاهزة
                if (trim(strip_tags($code)) === trim($code) && trim($code) !== '') {
                    // نص عادي مش HTML - نتجاهل (مش تنسيق OG صحيح)
                    break;
                }
                // نسمح بوسوم meta/link فقط، ونشيل أي وسوم خطرة (script/iframe)
                // أو معالجات أحداث من القيمة المحفوظة قبل حقنها في الـ head.
                $code = strip_tags($code, '<meta><link>');
                $code = preg_replace('/\son[a-z0-9_]+\s*=\s*("[^"]*"|\'[^\']*\'|[^\s>]*)/i', '', $code);
                $code = preg_replace('/javascript\s*:/i', '', $code);
                $code = trim($code);
                if ($code === '') {
                    break;
                }
                $html = str_ireplace('<head>', "<head>\n" . $code . "\n", $html);
                break;

            case 'image_alt':
                // Server-side: إضافة alt للصور من غير alt (تقريبية)
                $html = preg_replace_callback('/<img\s+([^>]*?)>/i', function ($m) {
                    $tag = $m[0];
                    if (preg_match('/alt=/i', $tag)) {
                        return $tag;
                    }
                    return str_replace('<img', '<img alt=""', $tag);
                }, $html);
                break;

            case 'image_lazy_load':
                $html = $this->applyLazyLoadingToHtml($html);
                break;

            case 'image_webp_convert':
                $html = $this->applyWebpConversion($html, $pageUrl);
                break;

            case 'hreflang_tags':
                $html = $this->applyHreflang($html, $pageUrl, $websiteId);
                break;

            default:
                break;
        }

        return $html;
    }

    private function applyLazyLoadingToHtml(string $html): string
    {
        $service = new ImageOptimizationService();
        return $service->applyLazyLoading($html);
    }

    private function applyWebpConversion(string $html, string $pageUrl): string
    {
        $service = new ImageOptimizationService();
        return $service->rewriteImageSrc($html, $pageUrl);
    }

    private function applyHreflang(string $html, string $pageUrl, ?int $websiteId): string
    {
        if (!$websiteId) {
            return $html;
        }

        $rows = $this->db->query(
            "SELECT target_languages FROM websites WHERE id = ? LIMIT 1",
            [$websiteId]
        );
        if (empty($rows) || empty($rows[0]['target_languages'])) {
            return $html;
        }

        $langs = json_decode((string) $rows[0]['target_languages'], true);
        if (!is_array($langs) || empty($langs)) {
            return $html;
        }

        $tags = [];
        foreach ($langs as $lang) {
            $langCode = is_array($lang) ? ($lang['code'] ?? '') : $lang;
            if ($langCode === '') {
                continue;
            }
            $href = $this->buildHreflangUrl($pageUrl, $langCode);
            $tags[] = '<link rel="alternate" hreflang="' . htmlspecialchars($langCode, ENT_QUOTES, 'UTF-8') . '" href="' . htmlspecialchars($href, ENT_QUOTES, 'UTF-8') . '">';
        }

        $tags[] = '<link rel="alternate" hreflang="x-default" href="' . htmlspecialchars($pageUrl, ENT_QUOTES, 'UTF-8') . '">';
        $block = "\n" . implode("\n", $tags) . "\n";

        if (stripos($html, '</head>') !== false) {
            $html = str_ireplace('</head>', $block . '</head>', $html);
        } else {
            $html = $block . $html;
        }

        return $html;
    }

    private function buildHreflangUrl(string $pageUrl, string $langCode): string
    {
        $parsed = parse_url($pageUrl);
        $scheme = $parsed['scheme'] ?? 'https';
        $host = $parsed['host'] ?? '';
        $port = !empty($parsed['port']) ? ':' . $parsed['port'] : '';
        $path = $parsed['path'] ?? '/';
        return "{$scheme}://{$host}{$port}/" . strtolower($langCode) . $path;
    }

    /** تحويل الكود المحفوظ لـ JSON-LD نظيف */
    private function normalizeJsonLd(string $code): string
    {
        $code = trim($code);
        // لو الكود جاي كـ <script type="application/ld+json">...</script>
        if (preg_match('/<script[^>]*>([\s\S]*?)<\/script>/i', $code, $m)) {
            $code = trim($m[1]);
        }
        $decoded = json_decode($code, true);
        if ($decoded !== null) {
            return json_encode($decoded, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT);
        }
        return htmlspecialchars($code, ENT_QUOTES, 'UTF-8');
    }

    /** خدمة ملفات robots.txt / llms.txt / sitemap من إصلاحاتنا (لو موجودة) */
    private function serveAuxFile(array $site, string $path, string $origin): array
    {
        $fieldMap = [
            '/robots.txt' => 'robots_txt',
            '/llms.txt' => 'llms_txt',
            '/sitemap.xml' => 'sitemap',
        ];
        $field = $fieldMap[$path] ?? null;

        if ($field !== null) {
            $rows = $this->db->query(
                "SELECT injected_code FROM auto_seo_applied_fixes
                  WHERE website_id = ? AND field_name = ? AND is_active = 1
                  ORDER BY id DESC LIMIT 1",
                [$site['id'], $field]
            );
            if (!empty($rows) && trim((string) $rows[0]['injected_code']) !== '') {
                $ct = $path === '/sitemap.xml' ? 'application/xml; charset=utf-8' : 'text/plain; charset=utf-8';
                return ['status' => 200, 'content_type' => $ct, 'body' => (string) $rows[0]['injected_code']];
            }
        }

        // لو مفيش نسخة محسّنة، نجيب الأصل
        $res = $this->fetch($origin . $path);
        if ($res['body'] !== null) {
            $result=['status'=>(int)$res['code'] ?: 502,'content_type'=>$res['content_type']??'application/octet-stream','body'=>(string)$res['body'],'origin_headers'=>$res['origin_headers']??[]];
            if(in_array((int)$res['code'],[301,302,303,307,308],true)&&!empty($res['location']))$result['location']=$res['location'];
            return $result;
        }
        return ['status'=>502,'content_type'=>'text/plain; charset=utf-8','body'=>'Origin unavailable'];
    }

    /** جلب صفحة من السيرفر الأصلي (مع حماية SSRF + كاش) */
    private function fetch(string $url): array
    {
        require_once __DIR__ . '/../../Security/SafeHttp.php';
        $cache = new Cache();
        $cacheKey = 'seo_origin_v3_' . md5($url);
        $cached = $cache->get($cacheKey);
        if (is_array($cached) && isset($cached['body'], $cached['content_type'])) return $cached;
        $headers = []; $originHeaders=[];
        $opts = [
            CURLOPT_RETURNTRANSFER=>true, CURLOPT_TIMEOUT=>20, CURLOPT_CONNECTTIMEOUT=>10,
            CURLOPT_SSL_VERIFYPEER=>true, CURLOPT_USERAGENT=>'TourfectoSeoProxy/1.1',
            CURLOPT_HTTPHEADER=>['X-Tourfecto-Proxy: 1'],
            CURLOPT_HEADERFUNCTION=>static function ($handle, string $line) use (&$headers,&$originHeaders): int {
                if (preg_match('~^HTTP/~i', $line)) {$headers=[];$originHeaders=[];}
                elseif (str_contains($line, ':')) {
                    [$key,$value]=explode(':',$line,2);$key=strtolower(trim($key));$value=trim($value);$headers[$key]=$value;
                    if(in_array($key,['x-robots-tag','link','content-language','retry-after','last-modified','x-content-type-options'],true)&&!preg_match('/[\r\n]/',$value))$originHeaders[$key][]=$value;
                }
                return strlen($line);
            },
        ];
        // Relay redirects rather than hiding them. SafeHttp validates and pins the origin DNS;
        // no redirect target is fetched by this public proxy.
        $response = $this->transport ? ($this->transport)($url,$opts,0) : SafeHttp::exec($url,$opts,0);
        $body = $response['response'] ?? false;
        $type = $headers['content-type'] ?? 'application/octet-stream';
        if (preg_match('/[\r\n]/', $type)) $type='application/octet-stream';
        $result = ['body'=>$body===false?null:$body, 'code'=>(int)($response['code']??0),
            'error'=>(string)($response['error']??''), 'content_type'=>$type, 'origin_headers'=>$originHeaders,
            'location'=>isset($headers['location'])&&!preg_match('/[\r\n]/',$headers['location'])?$headers['location']:null];
        if ($body!==false && $result['code']===200) $cache->set($cacheKey,$result,60);
        return $result;
    }

    /**
     * معاينة التغييرات المقترحة قبل التطبيق الفعلي (بدون أي كتابة في قاعدة البيانات).
     *
     * بيجيب صفحة الموقع الأصلية، ويطبّق الإصلاحات الحالية النشطة + التغييرات
     * المقترحة، ويرجّع الـ title والوصف قبل/بعد عشان العميل يشوف الفرق.
     *
     * @param array $changes خريطة field_name => قيمة مقترحة (مثال: seo_title)
     * @return array ['success'=>bool, 'before'=>[], 'after'=>[], 'error'=>?string]
     */
    public function previewChanges(int $websiteId, array $changes): array
    {
        $sites = $this->db->query("SELECT main_url FROM websites WHERE id = ? LIMIT 1", [$websiteId]);
        if (empty($sites)) {
            return ['success' => false, 'error' => 'site not found'];
        }

        $origin = rtrim((string) $sites[0]['main_url'], '/');
        $fetched = $this->fetch($origin . '/');
        if ($fetched['body'] === null) {
            return ['success' => false, 'error' => 'origin unreachable (' . ($fetched['error'] ?: "HTTP {$fetched['code']}") . ')'];
        }

        $html = (string) $fetched['body'];
        $before = $this->extractSeoMeta($html);

        // طبّق الإصلاحات النشطة الحالية، وبعدها التغييرات المقترحة (تتجاوزها)
        $active = $this->db->query(
            "SELECT field_name, injected_code FROM auto_seo_applied_fixes WHERE website_id = ? AND is_active = 1",
            [$websiteId]
        );
        foreach ($active as $fix) {
            $html = $this->applyRewrite($html, (string) $fix['field_name'], (string) $fix['injected_code'], $origin . '/', $websiteId);
        }
        foreach ($changes as $field => $value) {
            $html = $this->applyRewrite($html, (string) $field, (string) $value, $origin . '/', $websiteId);
        }

        return ['success' => true, 'before' => $before, 'after' => $this->extractSeoMeta($html)];
    }

    /** استخراج title + meta description من HTML (للمعاينة والتقارير) */
    private function extractSeoMeta(string $html): array
    {
        $title = '';
        if (preg_match('/<title[^>]*>(.*?)<\/title>/is', $html, $m)) {
            $title = trim(strip_tags($m[1]));
        }
        $description = '';
        if (preg_match('/<meta\s+name=["\']description["\'][^>]*content=["\']([^"\']*)["\'][^>]*>/i', $html, $m)
            || preg_match('/<meta\s+[^>]*content=["\']([^"\']*)["\'][^>]*name=["\']description["\'][^>]*>/i', $html, $m)) {
            $description = trim(html_entity_decode($m[1], ENT_QUOTES, 'UTF-8'));
        }
        return ['title' => $title, 'description' => $description];
    }
}
