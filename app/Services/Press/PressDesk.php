<?php

/**
 * مكتب الأخبار (Press desk): 25 خبر صحفي جاهزين للنشر عند مورّد خارجي.
 * المورّد بيفتح صفحة برابط سري (من غير تسجيل دخول)، ينسخ كل خبر ويحمّل صورته، يعلّم "تم" ويحط رابط المنشور.
 * الحالة بتتخزّن في system_settings (press_item_NN كـ JSON صغير) فمفيش migration مطلوبة.
 * التحقق من الرابط المنشور بيعدّي على SafeHttp (مفيش SSRF).
 */
class PressDesk
{
    public const COUNT = 25;
    private const TOKEN_KEY = 'press_desk_token';

    /** @var array<int,array<string,mixed>>|null */
    private static $articles = null;

    /** @return array<int,array<string,mixed>> مرتبين بالرقم */
    public static function articles(): array
    {
        if (self::$articles === null) {
            $raw = @file_get_contents(dirname(__DIR__, 2) . '/Content/press/articles.json');
            $list = $raw ? json_decode($raw, true) : [];
            self::$articles = is_array($list) ? $list : [];
        }
        return self::$articles;
    }

    public static function article(int $n): ?array
    {
        foreach (self::articles() as $a) {
            if ((int) $a['n'] === $n) {
                return $a;
            }
        }
        return null;
    }

    private static function settings(): SystemSettingsService
    {
        return new SystemSettingsService();
    }

    // ---------------------------------------------------------------- التوكن

    public static function token(): string
    {
        try {
            return trim(self::settings()->get(self::TOKEN_KEY, ''));
        } catch (Throwable $e) {
            return '';
        }
    }

    public static function ensureToken(): string
    {
        $t = self::token();
        if ($t === '') {
            $t = bin2hex(random_bytes(16));
            self::settings()->set(self::TOKEN_KEY, $t);
        }
        return $t;
    }

    public static function regenerateToken(): string
    {
        $t = bin2hex(random_bytes(16));
        self::settings()->set(self::TOKEN_KEY, $t);
        return $t;
    }

    public static function validToken(string $given): bool
    {
        $t = self::token();
        return $t !== '' && strlen($given) === strlen($t) && hash_equals($t, $given);
    }

    // ---------------------------------------------------------------- الحالة

    private static function key(int $n): string
    {
        return sprintf('press_item_%02d', $n);
    }

    /** @return array{url:string,at:string,verified?:array<string,mixed>}|null */
    public static function state(int $n): ?array
    {
        $raw = self::settings()->get(self::key($n), '');
        if ($raw === '') {
            return null;
        }
        $d = json_decode($raw, true);
        return is_array($d) && !empty($d['url']) ? $d : null;
    }

    /** @return array<int,array<string,mixed>|null> */
    public static function states(): array
    {
        $out = [];
        for ($n = 1; $n <= self::COUNT; $n++) {
            $out[$n] = self::state($n);
        }
        return $out;
    }

    public static function doneCount(): int
    {
        return count(array_filter(self::states()));
    }

    /**
     * رابط المنشور لازم يكون http(s) عام، مش دومين المنصة نفسها، ومش عنوان داخلي.
     * @return array{ok:bool,url?:string,error?:string}
     */
    public static function cleanUrl(string $url): array
    {
        $url = trim($url);
        if ($url === '' || strlen($url) > 600) {
            return ['ok' => false, 'error' => 'الرابط فاضي أو طويل جدًا'];
        }
        if (!preg_match('#^https?://#i', $url) || preg_match('/[\s<>"\']/', $url)) {
            return ['ok' => false, 'error' => 'اكتب رابط كامل يبدأ بـ https://'];
        }
        $host = strtolower((string) parse_url($url, PHP_URL_HOST));
        if ($host === '' || strpos($host, '.') === false) {
            return ['ok' => false, 'error' => 'الرابط غير صالح'];
        }
        if (preg_match('/(^|\.)tourfecto\.(pro|com)$|(^|\.)tourfectoai\.pro$/', $host)) {
            return ['ok' => false, 'error' => 'ده رابط الموقع نفسه. حط رابط الخبر المنشور على الموقع الإخباري'];
        }
        $url = preg_replace('/#.*$/', '', $url);
        return ['ok' => true, 'url' => (string) $url];
    }

    /** @return array{ok:bool,error?:string} */
    public static function save(int $n, string $url): array
    {
        if (!self::article($n)) {
            return ['ok' => false, 'error' => 'رقم خبر غلط'];
        }
        $c = self::cleanUrl($url);
        if (!$c['ok']) {
            return $c;
        }
        $old = self::state($n);
        $data = ['url' => $c['url'], 'at' => date('Y-m-d H:i:s')];
        if ($old && ($old['url'] ?? '') === $c['url'] && !empty($old['verified'])) {
            $data['verified'] = $old['verified'];
        }
        self::settings()->set(self::key($n), json_encode($data, JSON_UNESCAPED_UNICODE));
        return ['ok' => true];
    }

    public static function clear(int $n): void
    {
        if (self::article($n)) {
            self::settings()->set(self::key($n), '');
        }
    }

    // ---------------------------------------------------------------- التحقق من المنشور

    /**
     * يفتح رابط المنشور ويشوف: هل الصفحة بتفتح، فيها لينك الخبر (utm_content=NN)، عليه rel=sponsored/nofollow، ومش noindex.
     * @return array<string,mixed>
     */
    public static function verify(int $n): array
    {
        $st = self::state($n);
        if (!$st) {
            return ['ok' => false, 'error' => 'لسه مفيش رابط منشور للخبر ده'];
        }
        $r = SafeHttp::exec((string) $st['url'], [
            CURLOPT_TIMEOUT => 15, CURLOPT_CONNECTTIMEOUT => 8, CURLOPT_HEADER => true,
            CURLOPT_USERAGENT => 'Mozilla/5.0 (compatible; TourfectoCheck/1.0)', CURLOPT_ENCODING => '',
            CURLOPT_HTTPHEADER => ['Accept: text/html'],
        ]);
        $res = ['checked_at' => date('Y-m-d H:i:s'), 'http' => (int) $r['code']];
        if ($r['response'] === false || $r['code'] < 200 || $r['code'] >= 400) {
            $res += ['reachable' => false, 'error' => $r['error'] !== '' ? $r['error'] : 'HTTP ' . $r['code']];
        } else {
            $headers = substr((string) $r['response'], 0, (int) $r['header_size']);
            $html = substr((string) $r['response'], (int) $r['header_size'], 600000);
            $res += self::inspect($html, $headers, $n);
            $res['reachable'] = true;
        }
        $st['verified'] = $res;
        self::settings()->set(self::key($n), json_encode($st, JSON_UNESCAPED_UNICODE));
        return $res;
    }

    /** تحليل الـ HTML (بدون شبكة، للاختبار) @return array<string,mixed> */
    public static function inspect(string $html, string $headers, int $n): array
    {
        $needle = 'utm_content=' . sprintf('%02d', $n);
        $found = false;
        $rel = '';
        if (preg_match_all('/<a\b[^>]*>/i', $html, $m)) {
            foreach ($m[0] as $tag) {
                $href = '';
                if (preg_match('/\bhref\s*=\s*("([^"]*)"|\'([^\']*)\')/i', $tag, $h)) {
                    $href = html_entity_decode($h[2] !== '' ? $h[2] : ($h[3] ?? ''), ENT_QUOTES | ENT_HTML5);
                }
                if ($href !== '' && stripos($href, 'tourfecto.pro') !== false && stripos($href, $needle) !== false) {
                    $found = true;
                    if (preg_match('/\brel\s*=\s*("([^"]*)"|\'([^\']*)\')/i', $tag, $r)) {
                        $rel = strtolower(trim($r[2] !== '' ? $r[2] : ($r[3] ?? '')));
                    }
                    break;
                }
            }
        }
        $noindex = (bool) preg_match('/<meta[^>]+name\s*=\s*["\']robots["\'][^>]*content\s*=\s*["\'][^"\']*noindex/i', $html)
            || (bool) preg_match('/^x-robots-tag:[^\r\n]*noindex/im', $headers);
        return [
            'has_link' => $found,
            'rel' => $rel,
            'sponsored' => $found && (bool) preg_match('/\b(sponsored|nofollow)\b/', $rel),
            'noindex' => $noindex,
        ];
    }
}
