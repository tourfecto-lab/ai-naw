<?php

require_once __DIR__ . '/OutreachNeeds.php';
require_once __DIR__ . '/OutreachAudit.php';

/**
 * Tourfecto - فاحص موقع واحد (صفحة «فحص موقع» في الأدمن): بياخد لينك أي موقع ويطلّع
 * كل بيانات التواصل (إيميلات، تليفونات، واتساب، سوشيال، عنوان، فورم) واحتياجات الموقع (نواقص + درجة + خدمات المنصة المناسبة).
 * الطلبات بتعدّي على SafeHttp (حماية SSRF). مفيش قاعدة بيانات هنا ومفيش حفظ: الفحص للعرض بس.
 */
class SiteContactScanner
{
    private const MAX_PAGES = 6;
    private const BUDGET_SECONDS = 45;
    private const BAD_LOCAL = '/^(no-?reply|donotreply|do-not-reply|mailer-daemon|postmaster|abuse|example|test|user|email|your|name|username|yourname|nome|ad|isim)$/i';
    private const BAD_DOMAIN = '/(example\.(com|org)|sentry(-next)?\.io|wixpress\.com|domain\.com|email\.com|yourdomain|godaddy\.com|schema\.org|w3\.org|\.(png|jpe?g|gif|webp|svg|css|js|woff2?)$)/i';
    private const GENERIC_LOCAL = '/^(info|contact|hello|hi|sales|booking|bookings|reservations?|reservation|office|admin|support|enquiries|enquiry|inquiries|mail|team|help|service|tours|travel)$/i';

    private const GAP_LABEL = [
        'no_website' => 'مفيش موقع أصلًا', 'site_down' => 'الموقع مش بيفتح', 'no_mobile' => 'مش متوافق مع الموبايل', 'slow' => 'بطيء ({load} ثانية)', 'heavy' => 'صفحته ثقيلة ({mb} ميجا)',
        'no_https' => 'من غير HTTPS (آمن)', 'seo_basics' => 'السيو الأساسي ناقص ({missing})', 'no_schema' => 'مفيش بيانات منظّمة (Schema) لجوجل', 'one_language' => 'بلغة واحدة بس',
        'outdated' => 'شكله قديم (آخر حقوق نشر {year})', 'no_blog' => 'مفيش مدونة أو مقالات', 'no_booking' => 'مفيش حجز ودفع أونلاين', 'no_chat' => 'مفيش واتساب أو شات للرد الفوري',
        'no_social' => 'مفيش روابط سوشيال ميديا', 'missing_social' => 'سوشيال ناقص ({missing})', 'no_tracking' => 'مفيش تتبع (Meta Pixel ولا Google Analytics)', 'no_pixel' => 'مفيش Meta Pixel للإعلانات',
    ];
    private const SEO_PART = ['title' => 'عنوان الصفحة', 'description' => 'وصف جوجل', 'h1' => 'العنوان الرئيسي H1'];
    private const NET = ['facebook' => 'فيسبوك', 'instagram' => 'إنستجرام', 'tiktok' => 'تيك توك', 'youtube' => 'يوتيوب', 'linkedin' => 'لينكدإن', 'x' => 'X (تويتر)', 'tripadvisor' => 'تريب أدفايزر'];
    private const TRACK = [
        'website' => ['الموقع', 'موقع جديد أو إصلاح الموقع الحالي'], 'seo' => ['السيو والظهور في جوجل', 'فحص السيو وإصلاح النواقص والظهور في جوجل وإجابات الذكاء الاصطناعي'],
        'direct_booking' => ['الحجز المباشر', 'محرّك حجز ودفع على الموقع من غير عمولة'], 'chat' => ['الرد الفوري', 'شات ذكي وواتساب على الموقع'],
        'social' => ['السوشيال ميديا', 'محتوى شهر كامل ونشر على فيسبوك وإنستجرام'], 'ads' => ['الإعلانات والتتبع', 'ربط Meta Pixel وGoogle Analytics وحملات إعلانية'],
        'reputation' => ['السمعة', 'ردود جاهزة على التقييمات'], 'crm' => ['متابعة العملاء', 'CRM وتسويق بالبريد'],
    ];

    /** يضيف https:// لو ناقص ويرفض أي حاجة مش دومين سليم. null = لينك غير صالح */
    public static function normalizeUrl(string $in): ?string
    {
        $in = trim(preg_replace('/[\x{200B}-\x{200F}\x{202A}-\x{202E}\x{FEFF}]/u', '', $in));
        if ($in === '' || strlen($in) > 300 || preg_match('/\s/', $in)) {
            return null;
        }
        if (!preg_match('#^https?://#i', $in)) {
            $in = 'https://' . ltrim($in, '/');
        }
        $p = parse_url($in);
        $host = strtolower((string) ($p['host'] ?? ''));
        if ($host === '' || !preg_match('/^[a-z0-9\x{0600}-\x{06FF}\-]+(\.[a-z0-9\x{0600}-\x{06FF}\-]+)+$/iu', $host) || isset($p['user']) || isset($p['pass'])) {
            return null;
        }
        return $p['scheme'] . '://' . $host . (isset($p['port']) ? ':' . (int) $p['port'] : '') . ($p['path'] ?? '/') . (isset($p['query']) ? '?' . $p['query'] : '');
    }

    /**
     * @param callable(string,int):?array{body:string,url:string} $fetch
     * @param callable(string):string|null $probe يفسّر ليه الموقع مافتحش ('down' | 'blocked' | 'error')
     */
    public static function scan(string $input, callable $fetch, ?callable $probe = null): array
    {
        $url = self::normalizeUrl($input);
        if ($url === null) {
            return ['ok' => false, 'error' => 'اللينك مش صحيح. اكتبي الدومين زي example.com'];
        }
        $t0 = microtime(true);
        $home = $fetch($url, 2500000);
        $ms = (int) round((microtime(true) - $t0) * 1000);
        if (!$home && preg_match('#^https://#', $url)) {
            // بعض المواقع القديمة من غير HTTPS: نجرّب http قبل ما نقول مافتحش
            $alt = $fetch('http://' . substr($url, 8), 2500000);
            if ($alt) {
                $home = $alt;
            }
        }
        if (!$home) {
            $st = $probe ? $probe($url) : 'error';
            return ['ok' => false, 'url' => $url, 'status' => $st,
                'error' => $st === 'down' ? 'الموقع واقع أو الدومين مش موجود' : 'الموقع رفض الفحص الآلي أو مارجعش صفحة (ممكن يكون شغال عادي للناس). بيانات التواصل لازم تتجمّع يدويًا.'];
        }
        $finalUrl = (string) $home['url'];
        $host = strtolower((string) preg_replace('/^www\./i', '', (string) parse_url($finalUrl, PHP_URL_HOST)));
        $pages = [['url' => $finalUrl, 'body' => (string) $home['body']]];
        $seen = [self::pageKey($finalUrl) => true];
        $queue = self::candidateLinks((string) $home['body'], $finalUrl, $host);
        foreach ($queue as $u) {
            if (count($pages) >= self::MAX_PAGES || microtime(true) - $t0 > self::BUDGET_SECONDS) {
                break;
            }
            if (isset($seen[self::pageKey($u)])) {
                continue;
            }
            $seen[self::pageKey($u)] = true;
            if ($p = $fetch($u, 2000000)) {
                $pages[] = ['url' => (string) $p['url'], 'body' => (string) $p['body']];
            }
        }
        // مفيش إيميل ولا تليفون في الصفحات اللي جبناها: نجرّب صفحات التواصل المعروفة
        $found = self::extractAll($pages);
        if (!$found['emails'] && !$found['phones']) {
            $origin = (string) parse_url($finalUrl, PHP_URL_SCHEME) . '://' . (string) parse_url($finalUrl, PHP_URL_HOST);
            foreach (['/contact', '/contact-us', '/iletisim', '/contact.html'] as $path) {
                if (count($pages) >= self::MAX_PAGES + 2 || microtime(true) - $t0 > self::BUDGET_SECONDS || isset($seen[self::pageKey($origin . $path)])) {
                    continue;
                }
                $seen[self::pageKey($origin . $path)] = true;
                if ($p = $fetch($origin . $path, 2000000)) {
                    $pages[] = ['url' => (string) $p['url'], 'body' => (string) $p['body']];
                }
            }
            $found = self::extractAll($pages);
        }
        $parsed = array_map(static fn ($p) => OutreachAudit::parsePage($p['body'], $p['url']), $pages);
        $origin = (string) parse_url($finalUrl, PHP_URL_SCHEME) . '://' . (string) parse_url($finalUrl, PHP_URL_HOST);
        $sm = $fetch($origin . '/sitemap.xml', 3000000);
        $site = OutreachAudit::mergePages($parsed, $ms, stripos($finalUrl, 'https://') === 0, $sm ? (bool) preg_match('/<(urlset|sitemapindex)\b/i', $sm['body']) : false);
        $lead = ['website' => $finalUrl, 'domain' => $host, 'rating' => null, 'reviews' => 0, 'company' => $found['name']];
        $gaps = OutreachAudit::gaps($lead, [], $site, ['checked' => false], []);
        $score = OutreachAudit::score($gaps, true);
        return [
            'ok' => true, 'url' => $finalUrl, 'domain' => $host, 'name' => $found['name'], 'description' => $found['description'], 'pages_scanned' => count($pages),
            'contacts' => ['emails' => $found['emails'], 'phones' => $found['phones'], 'whatsapp' => $found['whatsapp'], 'social' => self::socialList($pages, $found['sameAs']),
                'address' => $found['address'], 'maps' => $found['maps'], 'contact_form' => !empty($site['contact_form']), 'contact_page' => $parsed[0]['links']['contact'] ?? null],
            'tech' => ['https' => !empty($site['https']), 'load_s' => round($ms / 1000, 1), 'mobile' => !empty($site['viewport']), 'meta_pixel' => !empty($site['meta_pixel']), 'google_tag' => !empty($site['google_tag']),
                'whatsapp_widget' => !empty($site['whatsapp']), 'chat_widget' => !empty($site['chat_widget']), 'booking_engine' => !empty($site['booking_engine']), 'payments' => !empty($site['payments']),
                'blog' => !empty($site['blog']), 'languages' => array_values((array) $site['langs']), 'sitemap' => !empty($site['sitemap']), 'copyright_year' => $site['copyright_year'] ?? null],
            'score' => (int) $score['total'],
            'gaps' => array_map([self::class, 'gapView'], $gaps),
            'needs' => self::needsView($gaps),
        ];
    }

    private static function pageKey(string $u): string
    {
        return strtolower(rtrim((string) preg_replace('/^https?:\/\/(www\.)?/i', '', preg_replace('/[#].*$/', '', $u)), '/'));
    }

    /** صفحات تواصل ومن نحن وخدمات: أهم أماكن بيانات التواصل */
    private static function candidateLinks(string $html, string $pageUrl, string $host): array
    {
        $base = (string) parse_url($pageUrl, PHP_URL_SCHEME) . '://' . (string) parse_url($pageUrl, PHP_URL_HOST);
        $dir = rtrim(dirname((string) parse_url($pageUrl, PHP_URL_PATH) ?: '/'), '/');
        $scored = [];
        if (!preg_match_all('#href=["\']([^"\'\#\s]+)["\']#i', $html, $m)) {
            return [];
        }
        foreach (array_unique($m[1]) as $href) {
            $href = html_entity_decode($href, ENT_QUOTES, 'UTF-8');
            if (preg_match('#^(mailto|tel|javascript|whatsapp|sms):#i', $href)) {
                continue;
            }
            $abs = preg_match('#^https?://#i', $href) ? $href : (str_starts_with($href, '//') ? 'https:' . $href : (str_starts_with($href, '/') ? $base . $href : $base . $dir . '/' . $href));
            if (strtolower((string) preg_replace('/^www\./i', '', (string) parse_url($abs, PHP_URL_HOST))) !== $host) {
                continue;
            }
            $path = strtolower(rawurldecode((string) parse_url($abs, PHP_URL_PATH)));
            if (preg_match('#\.(jpe?g|png|gif|webp|svg|pdf|css|js|zip|mp4|xml)$#', $path)) {
                continue;
            }
            $s = 0;
            if (preg_match('#(contact|iletisim|bize-ulas|اتصل|تواصل|contacto|kontakt)#u', $path)) {
                $s = 10;
            } elseif (preg_match('#(about|hakkimizda|hakkinda|من-نحن|من_نحن|عن-|team|nosotros)#u', $path)) {
                $s = 8;
            } elseif (preg_match('#(impressum|privacy|terms|gizlilik|policy)#', $path)) {
                $s = 4;
            } elseif (preg_match('#(tours?|excursions?|activities|packages|trips|turlar|booking|book)#', $path)) {
                $s = 3;
            }
            if ($s > 0) {
                $scored[$abs] = max($scored[$abs] ?? 0, $s);
            }
        }
        arsort($scored);
        return array_keys($scored);
    }

    /** إيميلات وتليفونات وواتساب وعنوان واسم من كل الصفحات */
    private static function extractAll(array $pages): array
    {
        $emails = [];
        $phones = [];
        $wa = [];
        $maps = null;
        $addr = null;
        $name = '';
        $desc = '';
        $sameAs = [];
        foreach ($pages as $i => $p) {
            $h = substr($p['body'], 0, 1500000);
            $src = (string) (parse_url($p['url'], PHP_URL_PATH) ?: '/');
            $noScript = preg_replace('#<(script|style)\b[^>]*>.*?</\1>#is', ' ', $h);
            $text = html_entity_decode(strip_tags(preg_replace('#<br\s*/?>|</(p|div|li|tr|h\d)>#i', "\n", (string) $noScript)), ENT_QUOTES, 'UTF-8');

            // إيميل: mailto، نص، إيميلات Cloudflare المشفّرة، وصيغة name [at] domain [dot] com
            $cands = [];
            if (preg_match_all('#mailto:([^"\'?\s>]+)#i', $h, $m)) {
                foreach ($m[1] as $e) {
                    $cands[] = rawurldecode(html_entity_decode($e));
                }
            }
            if (preg_match_all('#data-cfemail=["\']([0-9a-f]{6,})["\']#i', $h, $m)) {
                foreach ($m[1] as $hex) {
                    $cands[] = self::decodeCf($hex);
                }
            }
            if (preg_match_all('/[A-Za-z0-9._%+\-]+@[A-Za-z0-9\-]+(?:\.[A-Za-z0-9\-]+)*\.[A-Za-z]{2,}/', $text . ' ' . $h, $m)) {
                $cands = array_merge($cands, $m[0]);
            }
            if (preg_match_all('/([A-Za-z0-9._%+\-]+)\s*[\[\(]\s*(?:at|AT)\s*[\]\)]\s*([A-Za-z0-9\-]+)\s*[\[\(]\s*(?:dot|DOT)\s*[\]\)]\s*([A-Za-z]{2,})/', $text, $m, PREG_SET_ORDER)) {
                foreach ($m as $x) {
                    $cands[] = $x[1] . '@' . $x[2] . '.' . $x[3];
                }
            }
            foreach ($cands as $e) {
                $e = strtolower(trim($e, " \t\n\r.,;:<>()[]\"'"));
                if (!filter_var($e, FILTER_VALIDATE_EMAIL) || strlen($e) > 120) {
                    continue;
                }
                [$local, $dom] = explode('@', $e, 2);
                if (preg_match(self::BAD_LOCAL, $local) || preg_match(self::BAD_DOMAIN, $dom) || preg_match('/\d{3,}x\d{3,}/', $e) || preg_match('/@\d/', $e)) {
                    continue;
                }
                $emails[$e] ??= ['email' => $e, 'where' => $src, 'generic' => preg_match(self::GENERIC_LOCAL, $local) === 1];
            }

            // واتساب: wa.me وapi.whatsapp.com وwhatsapp://send
            if (preg_match_all('#(?:wa\.me/(?:message/)?\+?(\d{8,15})|whatsapp\.com/send/?\?[^"\'\s>]*?phone=\+?(\d{8,15})|whatsapp://send\?[^"\'\s>]*?phone=\+?(\d{8,15}))#i', $h, $m, PREG_SET_ORDER)) {
                foreach ($m as $x) {
                    $d = $x[1] ?: ($x[2] ?: $x[3]);
                    $wa[$d] ??= ['number' => '+' . $d, 'link' => 'https://wa.me/' . $d, 'where' => $src];
                }
            }

            // تليفونات: tel: ثم أرقام دولية أو جنب كلمة تليفون
            if (preg_match_all('#href=["\']tel:([^"\']+)["\']#i', $h, $m)) {
                foreach ($m[1] as $t) {
                    self::addPhone($phones, rawurldecode(html_entity_decode($t)), $src, 'tel');
                }
            }
            if (preg_match_all('/(?:tel(?:ephone)?|phone|mobile|mob|call|whats\s?app|gsm|fax|telefon|هاتف|تليفون|موبايل|جوال|اتصل|واتساب|رقم)[^\d+\n]{0,25}(\+?[\d][\d\s().\-]{7,18}\d)/iu', $text, $m)) {
                foreach ($m[1] as $t) {
                    self::addPhone($phones, $t, $src, 'text');
                }
            }
            if (preg_match_all('/(?<![\d\w])((?:\+|00)\d{1,3}[\s.\-]?\(?\d{1,4}\)?(?:[\s.\-]?\d{2,4}){2,4})(?![\d])/', $text, $m)) {
                foreach ($m[1] as $t) {
                    self::addPhone($phones, $t, $src, 'text');
                }
            }
            foreach ($wa as $d => $_) {
                self::addPhone($phones, '+' . $d, $src, 'whatsapp');
            }

            // JSON-LD: اسم وعنوان وتليفون وإيميل وروابط
            if (preg_match_all('#<script[^>]+type=["\']application/ld\+json["\'][^>]*>(.*?)</script>#is', $h, $blocks)) {
                foreach ($blocks[1] as $b) {
                    $j = json_decode(trim(html_entity_decode($b)), true);
                    if (is_array($j)) {
                        self::walkLd($j, $name, $addr, $emails, $phones, $sameAs, $src);
                    }
                }
            }
            if ($i === 0) {
                if (preg_match('#<meta[^>]+property=["\']og:site_name["\'][^>]+content=["\']([^"\']{2,80})#i', $h, $m) && $name === '') {
                    $name = trim(html_entity_decode($m[1], ENT_QUOTES, 'UTF-8'));
                }
                if ($name === '' && preg_match('#<title[^>]*>\s*([^<]{2,120})</title>#i', $h, $m)) {
                    $name = trim(preg_split('/\s[|\-–—•·]\s/u', html_entity_decode($m[1], ENT_QUOTES, 'UTF-8'))[0]);
                }
                if (preg_match('#<meta[^>]+name=["\']description["\'][^>]+content=["\']([^"\']{10,300})#i', $h, $m)) {
                    $desc = trim(html_entity_decode($m[1], ENT_QUOTES, 'UTF-8'));
                }
            }
            if ($maps === null && preg_match('#https?://(?:www\.)?(?:google\.[a-z.]+/maps[^"\'\s<>]*|maps\.app\.goo\.gl/[A-Za-z0-9]+|goo\.gl/maps/[A-Za-z0-9]+)#i', $h, $m)) {
                $maps = html_entity_decode($m[0]);
            }
            if ($addr === null && preg_match('#<address\b[^>]*>(.*?)</address>#is', $h, $m)) {
                $a = trim(preg_replace('/\s+/u', ' ', html_entity_decode(strip_tags(preg_replace('#<br\s*/?>#i', ', ', $m[1])), ENT_QUOTES, 'UTF-8')));
                if (mb_strlen($a) >= 8 && mb_strlen($a) <= 250) {
                    $addr = $a;
                }
            }
        }
        // الإيميلات: دومين الموقع الأول، وبعدين الأقرب لـ info/contact
        $dom0 = strtolower((string) preg_replace('/^www\./i', '', (string) parse_url($pages[0]['url'], PHP_URL_HOST)));
        $emails = array_values($emails);
        foreach ($emails as &$e) {
            $e['own_domain'] = str_ends_with(explode('@', $e['email'])[1], $dom0) || str_ends_with($dom0, explode('@', $e['email'])[1]);
        }
        unset($e);
        usort($emails, static fn ($a, $b) => [(int) $b['own_domain'], (int) $b['generic']] <=> [(int) $a['own_domain'], (int) $a['generic']]);
        $phones = array_values($phones);
        usort($phones, static fn ($a, $b) => [(int) $b['verified'], $a['digits']] <=> [(int) $a['verified'], $b['digits']]);
        return ['emails' => array_slice($emails, 0, 15), 'phones' => array_slice($phones, 0, 15), 'whatsapp' => array_values($wa), 'maps' => $maps, 'address' => $addr, 'name' => mb_substr($name, 0, 100), 'description' => mb_substr($desc, 0, 300), 'sameAs' => $sameAs];
    }

    private static function decodeCf(string $hex): string
    {
        $key = hexdec(substr($hex, 0, 2));
        $out = '';
        for ($i = 2; $i + 1 < strlen($hex); $i += 2) {
            $out .= chr(hexdec(substr($hex, $i, 2)) ^ $key);
        }
        return $out;
    }

    /** يطبّع الرقم ويرفض اللي شكله تاريخ أو سعر أو معرّف. tel: وواتساب أوثق من نص الصفحة */
    private static function addPhone(array &$phones, string $raw, string $where, string $how): void
    {
        $raw = trim($raw);
        $intl = (bool) preg_match('/^\s*(\+|00)/', $raw);
        $d = (string) preg_replace('/\D+/', '', $raw);
        if ($intl && str_starts_with($d, '00')) {
            $d = substr($d, 2);
        }
        if (strlen($d) < 8 || strlen($d) > 15 || preg_match('/^(\d)\1{6,}$/', $d) || (!$intl && in_array(strlen($d), [8, 14], true) && preg_match('/^(19|20)\d{2}[01]\d[0-3]\d/', $d))) {
            return;
        }
        $key = substr($d, -9); // نفس الرقم بصيغ مختلفة (0111… و+20111…) رقم واحد
        $row = ['display' => ($intl ? '+' : '') . $d, 'raw' => mb_substr($raw, 0, 30), 'digits' => $d, 'international' => $intl, 'where' => $where, 'how' => $how, 'verified' => in_array($how, ['tel', 'whatsapp'], true), 'wa_link' => $intl ? 'https://wa.me/' . $d : null];
        if (!isset($phones[$key]) || (!$phones[$key]['verified'] && $row['verified']) || (!$phones[$key]['international'] && $intl)) {
            $phones[$key] = $row + ($phones[$key] ?? []);
            $phones[$key]['verified'] = ($phones[$key]['verified'] ?? false) || $row['verified'];
        }
    }

    private static function walkLd(array $node, string &$name, ?string &$addr, array &$emails, array &$phones, array &$sameAs, string $src): void
    {
        $type = $node['@type'] ?? null;
        $types = array_map('strval', (array) $type);
        $isOrg = (bool) array_intersect($types, ['Organization', 'LocalBusiness', 'TravelAgency', 'TouristInformationCenter', 'Corporation', 'Store', 'ProfessionalService', 'LodgingBusiness']);
        if ($isOrg) {
            if ($name === '' && !empty($node['name']) && is_string($node['name'])) {
                $name = trim($node['name']);
            }
            foreach ((array) ($node['telephone'] ?? []) as $t) {
                if (is_string($t)) {
                    self::addPhone($phones, $t, $src, 'tel');
                }
            }
            if (!empty($node['email']) && is_string($node['email'])) {
                $e = strtolower(trim(preg_replace('/^mailto:/i', '', $node['email'])));
                if (filter_var($e, FILTER_VALIDATE_EMAIL)) {
                    $emails[$e] ??= ['email' => $e, 'where' => $src, 'generic' => preg_match(self::GENERIC_LOCAL, explode('@', $e)[0]) === 1];
                }
            }
            $a = $node['address'] ?? null;
            if ($addr === null && is_array($a)) {
                $parts = array_filter(array_map(static fn ($k) => is_string($a[$k] ?? null) ? trim($a[$k]) : (is_array($a[$k] ?? null) ? trim((string) ($a[$k]['name'] ?? '')) : ''), ['streetAddress', 'addressLocality', 'addressRegion', 'postalCode', 'addressCountry']));
                if ($parts) {
                    $addr = implode('، ', $parts);
                }
            } elseif ($addr === null && is_string($a) && mb_strlen($a) > 6) {
                $addr = trim($a);
            }
            foreach ((array) ($node['sameAs'] ?? []) as $s) {
                if (is_string($s) && preg_match('#^https?://#i', $s)) {
                    $sameAs[] = $s;
                }
            }
        }
        foreach ($node as $v) {
            if (is_array($v)) {
                self::walkLd($v, $name, $addr, $emails, $phones, $sameAs, $src);
            }
        }
    }

    /** لينكات السوشيال الكاملة (مش بس الاسم) من كل الصفحات + sameAs */
    private static function socialList(array $pages, array $sameAs): array
    {
        $re = [
            'facebook' => '#https?://(?:www\.|m\.|web\.)?facebook\.com/(?!sharer|plugins|tr\b|dialog|share)([A-Za-z0-9._\-/]+)#i',
            'instagram' => '#https?://(?:www\.)?instagram\.com/(?!p/|explore|share|reel)([A-Za-z0-9._]+)#i',
            'tiktok' => '#https?://(?:www\.)?tiktok\.com/@([A-Za-z0-9._]+)#i',
            'youtube' => '#https?://(?:www\.)?youtube\.com/((?:@|c/|channel/|user/)[A-Za-z0-9._\-]+)#i',
            'linkedin' => '#https?://(?:[a-z]{2,3}\.)?linkedin\.com/((?:company|in)/[A-Za-z0-9._\-]+)#i',
            'x' => '#https?://(?:www\.)?(?:twitter|x)\.com/(?!intent|share|home)([A-Za-z0-9_]+)#i',
            'tripadvisor' => '#https?://(?:[a-z]{2,3}\.)?tripadvisor\.[a-z.]+/((?:Attraction_Review|AttractionProductReview|Hotel_Review|Restaurant_Review|Profile|Tourism)[A-Za-z0-9._\-/%]*)#i',
        ];
        $all = implode("\n", $sameAs);
        foreach ($pages as $p) {
            $all .= "\n" . html_entity_decode(substr($p['body'], 0, 1500000));
        }
        $out = [];
        foreach ($re as $net => $r) {
            if (preg_match_all($r, $all, $m, PREG_SET_ORDER)) {
                foreach ($m as $x) {
                    $handle = trim($x[1], '/');
                    if ($net === 'tripadvisor' || OutreachAudit::socialHandleOk($net, $handle)) {
                        $out[] = ['network' => $net, 'label' => self::NET[$net], 'handle' => $handle, 'url' => rtrim($x[0], '/\\"\''), 'strict' => true];
                        break;
                    }
                }
            }
        }
        return $out;
    }

    private static function gapView(array $g): array
    {
        $v = (array) ($g['vars'] ?? []);
        $miss = array_map(static fn ($k) => self::SEO_PART[$k] ?? (self::NET[$k] ?? $k), (array) ($v['missing'] ?? []));
        $text = strtr(self::GAP_LABEL[$g['id']] ?? $g['id'], ['{load}' => (string) ($v['load'] ?? ''), '{mb}' => (string) ($v['mb'] ?? ''), '{year}' => (string) ($v['year'] ?? ''), '{missing}' => implode('، ', $miss)]);
        return ['id' => $g['id'], 'text' => $text, 'severity' => (int) $g['sev'], 'track' => $g['track']];
    }

    private static function needsView(array $gaps): array
    {
        $out = [];
        foreach (OutreachAudit::needsFromGaps($gaps) as $n) {
            [$label, $service] = self::TRACK[$n['track']] ?? [$n['track'], ''];
            $out[] = ['track' => $n['track'], 'label' => $label, 'service' => $service, 'score' => (int) $n['score'], 'count' => count($n['facts']['gaps'] ?? [])];
        }
        return $out;
    }
}
