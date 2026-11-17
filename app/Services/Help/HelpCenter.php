<?php

/**
 * Tourfecto - Help Center: versioned article files (app/Content/help/articles_*.php), no DB.
 * Search is a small keyword retrieval (Arabic/English normalisation, weighted fields). The support assistant uses the same
 * retrieval, so it can only answer from these files.
 */
class HelpCenter
{
    public const MIN_SCORE = 6.0;

    private static ?array $cache = null;

    private const STOP = ['في', 'من', 'على', 'علي', 'الى', 'الي', 'عن', 'هو', 'هي', 'ده', 'دي', 'ايه', 'اي', 'انا', 'عايز', 'عاوز', 'ازاي', 'كيف', 'هل', 'ما', 'ماذا', 'لو', 'مع', 'او', 'و', 'يا', 'لا', 'مش',
        'the', 'a', 'an', 'to', 'of', 'in', 'on', 'is', 'are', 'how', 'do', 'i', 'my', 'me', 'can', 'what', 'and', 'or', 'it', 'for', 'with', 'be'];

    /** screen path prefix => article slug (the "?" button) */
    private const SCREEN_MAP = [
        '/website-builder' => 'connect-website', '/dashboard/sites' => 'connect-website', '/overview' => 'first-day-checklist',
        '/integrations' => 'integrations-connect', '/availability' => 'set-availability', '/trips-today' => 'set-availability',
        '/bookings' => 'take-booking-deposit', '/subscription' => 'plans-billing', '/plans' => 'plans-billing',
        '/crm/import' => 'import-contacts', '/email-marketing' => 'send-campaign', '/automation' => 'automation-recipes',
        '/crm/today' => 'today-tasks', '/crm/team' => 'team-members', '/monthly-report' => 'monthly-report',
        '/creative-studio' => 'brand-kit', '/social' => 'social-publish', '/review-requests' => 'reviews-requests', '/reputation' => 'reviews-requests',
        '/profile/security' => 'two-factor-auth', '/support' => 'contact-support', '/seo-expert' => 'seo-basics', '/ai-visibility' => 'seo-basics',
        '/knowledge-base' => 'knowledge-base', '/gbp-content' => 'google-business', '/chat' => 'chat-assistant-bot', '/crm' => 'today-tasks',
    ];

    /** @return array<string,array> slug => article */
    public static function all(): array
    {
        if (self::$cache !== null) {
            return self::$cache;
        }
        $out = [];
        $files = glob(dirname(__DIR__, 2) . '/Content/help/articles_*.php') ?: [];
        sort($files);
        foreach ($files as $f) {
            $list = require $f;
            foreach (is_array($list) ? $list : [] as $a) {
                if (!empty($a['slug']) && isset($a['ar'], $a['en'])) {
                    $out[$a['slug']] = $a;
                }
            }
        }
        return self::$cache = $out;
    }

    public static function find(string $slug): ?array
    {
        return self::all()[$slug] ?? null;
    }

    public static function lang(string $lang): string
    {
        return $lang === 'en' ? 'en' : 'ar';
    }

    /** public, safe-to-serve shape of one article in one language */
    public static function view(array $a, string $lang): array
    {
        $l = self::lang($lang);
        $t = $a[$l];
        $related = [];
        foreach ($a['related'] ?? [] as $r) {
            if ($x = self::find($r)) {
                $related[] = ['slug' => $r, 'title' => $x[$l]['title']];
            }
        }
        return ['slug' => $a['slug'], 'version' => (int) ($a['version'] ?? 1), 'service' => $a['service'] ?? '', 'title' => $t['title'], 'tldr' => $t['tldr'],
            'steps' => $t['steps'] ?? [], 'tips' => $t['tips'] ?? [], 'screen' => $a['screen'] ?? '', 'related' => $related];
    }

    public static function listViews(string $lang): array
    {
        $out = [];
        foreach (self::all() as $a) {
            $v = self::view($a, $lang);
            $out[] = ['slug' => $v['slug'], 'service' => $v['service'], 'title' => $v['title'], 'tldr' => $v['tldr'], 'screen' => $v['screen']];
        }
        return $out;
    }

    /** the article for a screen path (longest matching prefix), or null */
    public static function slugForPath(string $path): ?string
    {
        $path = '/' . trim((string) parse_url($path, PHP_URL_PATH), '/');
        $best = null;
        foreach (self::SCREEN_MAP as $prefix => $slug) {
            if (($path === $prefix || strpos($path, $prefix . '/') === 0) && ($best === null || strlen($prefix) > strlen($best[0]))) {
                $best = [$prefix, $slug];
            }
        }
        return $best[1] ?? null;
    }

    public static function screenMap(): array
    {
        return self::SCREEN_MAP;
    }

    // ------------------------------------------------------------------ search

    public static function normalize(string $s): string
    {
        $s = mb_strtolower($s, 'UTF-8');
        $s = preg_replace('/[\x{064B}-\x{065F}\x{0640}]/u', '', $s) ?? $s;
        $s = strtr($s, ['أ' => 'ا', 'إ' => 'ا', 'آ' => 'ا', 'ى' => 'ي', 'ة' => 'ه', 'ؤ' => 'و', 'ئ' => 'ي']);
        return trim(preg_replace('/[^\p{L}\p{N}]+/u', ' ', $s) ?? $s);
    }

    private static function stem(string $w): string
    {
        if (preg_match('/^[a-z0-9]+$/', $w)) {
            return strlen($w) > 4 && substr($w, -1) === 's' && substr($w, -2) !== 'ss' ? substr($w, 0, -1) : $w;
        }
        if (mb_substr($w, 0, 2) === 'ال' && mb_strlen($w) > 4) {
            $w = mb_substr($w, 2);
        }
        foreach (['ات', 'ين', 'ون', 'ها', 'هم', 'نا', 'ي', 'ه', 'ك'] as $suf) {
            $n = mb_strlen($suf);
            if (mb_strlen($w) - $n >= 3 && mb_substr($w, -$n) === $suf) {
                return mb_substr($w, 0, -$n);
            }
        }
        return $w;
    }

    /** @return string[] stemmed, de-duplicated, stop words removed */
    public static function tokens(string $s): array
    {
        $out = [];
        foreach (explode(' ', self::normalize($s)) as $w) {
            if ($w === '' || in_array($w, self::STOP, true) || mb_strlen($w) < 2) {
                continue;
            }
            $out[self::stem($w)] = true;
        }
        return array_keys($out);
    }

    private static ?array $index = null;

    /** per article: token sets for title / keywords / summary / body (both languages merged) + document frequency per token */
    private static function index(): array
    {
        if (self::$index !== null) {
            return self::$index;
        }
        $docs = [];
        $df = [];
        foreach (self::all() as $slug => $a) {
            $f = ['title' => [], 'kw' => self::tokens(implode(' ', $a['keywords'] ?? [])), 'tldr' => [], 'body' => []];
            foreach (['ar', 'en'] as $ln) {
                $f['title'] = array_merge($f['title'], self::tokens($a[$ln]['title']));
                $f['tldr'] = array_merge($f['tldr'], self::tokens($a[$ln]['tldr']));
                $f['body'] = array_merge($f['body'], self::tokens(implode(' ', $a[$ln]['steps'] ?? []) . ' ' . implode(' ', $a[$ln]['tips'] ?? [])));
            }
            foreach ($f as $k => $v) {
                $f[$k] = array_flip($v);
            }
            $docs[$slug] = $f;
            foreach (array_keys($f['title'] + $f['kw'] + $f['tldr'] + $f['body']) as $t) {
                $df[$t] = ($df[$t] ?? 0) + 1;
            }
        }
        return self::$index = ['docs' => $docs, 'df' => $df, 'n' => max(1, count($docs))];
    }

    private static function inSet(string $t, array $set): bool
    {
        if (isset($set[$t])) {
            return true;
        }
        if (mb_strlen($t) >= 5) {
            foreach ($set as $k => $_) {
                $k = (string) $k;
                if (mb_strlen($k) >= 5 && (strpos($k, $t) === 0 || strpos($t, $k) === 0)) {
                    return true;
                }
            }
        }
        return false;
    }

    /**
     * @return array<int,array{slug:string,score:float,matched:int,strong:bool}> best first.
     * score = sum over query tokens of rarity x field weight (title 5, keyword 4, summary 2, body 1).
     * strong = a rare query token sits in this article's title/keywords (enough on its own for a one-word question).
     */
    public static function rank(string $query, string $lang = 'ar'): array
    {
        $q = self::tokens($query);
        if (!$q) {
            return [];
        }
        $ix = self::index();
        $res = [];
        foreach ($ix['docs'] as $slug => $f) {
            $score = 0.0;
            $matched = 0;
            $strong = false;
            foreach ($q as $t) {
                $w = log(1 + $ix['n'] / max(1, $ix['df'][$t] ?? 1));
                $s = 0.0;
                $inTK = false;
                if (self::inSet($t, $f['title'])) {
                    $s += 5;
                    $inTK = true;
                }
                if (self::inSet($t, $f['kw'])) {
                    $s += 4;
                    $inTK = true;
                }
                if (self::inSet($t, $f['tldr'])) {
                    $s += 2;
                }
                if (self::inSet($t, $f['body'])) {
                    $s += 1;
                }
                if ($s > 0) {
                    $matched++;
                    $score += $w * $s;
                    if ($inTK && ($ix['df'][$t] ?? 1) <= 4) {
                        $strong = true;
                    }
                }
            }
            if ($matched > 0) {
                $res[] = ['slug' => $slug, 'score' => $score, 'matched' => $matched, 'strong' => $strong];
            }
        }
        usort($res, fn ($x, $y) => $y['score'] <=> $x['score']);
        return $res;
    }

    private static function confident(array $r): bool
    {
        return $r['score'] >= self::MIN_SCORE && ($r['matched'] >= 2 || $r['strong']);
    }

    /** @return array<int,array> list views of the best matches (score above the floor) */
    public static function search(string $query, string $lang = 'ar', int $limit = 6): array
    {
        $out = [];
        // كلمة واحدة شائعة («حجز» / booking) موجودة في مقالات كتير، فمش «قوية» ومطابقتها واحدة: كانت بترجّع ولا مقال. للبحث في الصندوق نقبلها،
        // والمساعد (retrieve) فاضل صارم.
        $single = count(self::tokens($query)) === 1;
        foreach (self::rank($query, $lang) as $r) {
            if ($single ? $r['score'] <= 0 : ($r['score'] < 3 || !($r['matched'] >= 2 || $r['strong']))) {
                continue;
            }
            $v = self::view(self::all()[$r['slug']], $lang);
            $out[] = ['slug' => $v['slug'], 'service' => $v['service'], 'title' => $v['title'], 'tldr' => $v['tldr'], 'screen' => $v['screen'], 'score' => round($r['score'], 1)];
            if (count($out) >= $limit) {
                break;
            }
        }
        return $out;
    }

    /** articles confident enough to answer from (assistant): up to $max with score >= MIN_SCORE */
    public static function retrieve(string $query, string $lang = 'ar', int $max = 3): array
    {
        $out = [];
        foreach (self::rank($query, $lang) as $r) {
            if (!self::confident($r)) {
                continue;
            }
            $out[] = self::all()[$r['slug']];
            if (count($out) >= $max) {
                break;
            }
        }
        return $out;
    }
}
