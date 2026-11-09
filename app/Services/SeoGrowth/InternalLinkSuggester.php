<?php
/**
 * اقتراحات روابط داخلية بين مقالات العميل ورحلاته، من آخر زحف للموقع (seo_crawl_pages).
 * اقتراح فقط: مفيش أي تعديل على محتوى منشور، ولا طلبات خارجية، ولا ذكاء اصطناعي (صفر تكلفة).
 * التطابق بالكلمات المشتركة في العنوان/H1 (وزن أعلى للكلمة النادرة كاسم وجهة)، والعميل يقدر يتجاهل أي اقتراح.
 */
final class InternalLinkSuggester
{
    public const MAX_PER_SOURCE = 3;
    public const MAX_TOTAL = 30;
    private const STOP = ['tour', 'tours', 'trip', 'trips', 'from', 'with', 'best', 'the', 'and', 'for', 'your', 'guide', 'day', 'days', 'private', 'full',
        'رحله', 'رحلات', 'رحلة', 'جوله', 'جولات', 'مقال', 'افضل', 'أفضل', 'دليل', 'كل', 'في', 'من', 'الى', 'إلى', 'علي', 'على', 'عن', 'مع', 'يوم', 'ايام', 'أيام', 'اهم', 'أهم'];

    public static function isTripUrl(string $url): bool
    {
        $path = urldecode((string) parse_url($url, PHP_URL_PATH));
        return (bool) preg_match('~/(tours?|trips?|excursions?|packages?|experiences?|safari|cruises?|activities|رحل[ةات]|رحلة|جول[ةات]|برنامج|عروض)(/|-|$)~iu', $path);
    }

    public static function isArticleUrl(string $url): bool
    {
        $path = urldecode((string) parse_url($url, PHP_URL_PATH));
        return (bool) preg_match('~/(blog|articles?|news|guides?|posts?|مقال[ةات]?|مدون[ةه]|دليل)(/|$)~iu', $path);
    }

    /** كلمات مميزة للعنوان */
    public static function tokens(string $text): array
    {
        $n = AiVisibilityDetector::normalize($text);
        $stop = array_map([AiVisibilityDetector::class, 'normalize'], self::STOP);
        $out = [];
        foreach (explode(' ', $n) as $w) {
            if (mb_strlen($w) < 3 || in_array($w, $stop, true) || ctype_digit($w)) continue;
            $out[$w] = true;
        }
        return array_keys($out);
    }

    private static function clean(string $title): string
    {
        return trim((string) (preg_split('/\s+[|\x{2013}\x{2014}\x{00B7}]\s+|\s-\s/u', trim($title))[0] ?? ''));
    }

    /**
     * دالة نقية للاختبار. $pages صفوف [url,title,h1_text].
     * @return list<array{from_url:string,from_title:string,to_url:string,to_title:string,anchor_text:string,reason:string,score:float}>
     */
    public static function match(array $pages): array
    {
        $trips = []; $articles = []; $seen = [];
        foreach ($pages as $p) {
            $url = (string) ($p['url'] ?? '');
            $key = strtolower(rtrim(preg_replace('/[?#].*$/', '', $url), '/'));
            if ($url === '' || isset($seen[$key])) continue;
            $seen[$key] = true;
            $title = self::clean((string) (($p['h1_text'] ?? '') ?: ($p['title'] ?? '')));
            if ($title === '') continue;
            $row = ['url' => $url, 'title' => $title, 'tokens' => self::tokens($title . ' ' . ($p['title'] ?? ''))];
            if (self::isTripUrl($url)) $trips[] = $row;
            elseif (self::isArticleUrl($url)) $articles[] = $row;
        }
        if (!$trips || !$articles) return [];
        $df = [];
        foreach (array_merge($trips, $articles) as $r) foreach ($r['tokens'] as $t) $df[$t] = ($df[$t] ?? 0) + 1;
        $docs = count($trips) + count($articles);
        $score = function (array $a, array $b) use ($df, $docs): array {
            $shared = array_values(array_intersect($a['tokens'], $b['tokens']));
            $s = 0.0;
            foreach ($shared as $t) $s += 1 + log(($docs + 1) / ($df[$t] ?? 1));
            $rare = false;
            foreach ($shared as $t) if (mb_strlen($t) >= 4 && ($df[$t] ?? 0) <= max(2, (int) floor($docs / 4))) $rare = true;
            $ok = count($shared) >= 2 || ($shared && $rare);
            return [$ok ? $s : 0.0, $shared];
        };
        $out = [];
        // مقال ← رحلة (الأهم): المقال بيدّي الزائر طريق للحجز
        foreach ($articles as $a) {
            $cands = [];
            foreach ($trips as $t) { [$s, $shared] = $score($a, $t); if ($s > 0) $cands[] = [$s, $t, $shared]; }
            usort($cands, fn($x, $y) => $y[0] <=> $x[0]);
            foreach (array_slice($cands, 0, self::MAX_PER_SOURCE) as [$s, $t, $shared])
                $out[] = ['from_url' => $a['url'], 'from_title' => $a['title'], 'to_url' => $t['url'], 'to_title' => $t['title'],
                    'anchor_text' => mb_substr($t['title'], 0, 80), 'reason' => 'المقال والرحلة بيتشاركوا في: ' . implode('، ', array_slice($shared, 0, 4)), 'score' => round($s, 2)];
        }
        // رحلة ← مقال: معلومات تفيد المسافر قبل الحجز (أقل عدد)
        foreach ($trips as $t) {
            $cands = [];
            foreach ($articles as $a) { [$s, $shared] = $score($t, $a); if ($s > 0) $cands[] = [$s, $a, $shared]; }
            usort($cands, fn($x, $y) => $y[0] <=> $x[0]);
            foreach (array_slice($cands, 0, 1) as [$s, $a, $shared])
                $out[] = ['from_url' => $t['url'], 'from_title' => $t['title'], 'to_url' => $a['url'], 'to_title' => $a['title'],
                    'anchor_text' => mb_substr($a['title'], 0, 80), 'reason' => 'مقال يكمّل معلومات الرحلة، وبيتشاركوا في: ' . implode('، ', array_slice($shared, 0, 4)), 'score' => round($s, 2)];
        }
        usort($out, fn($x, $y) => $y['score'] <=> $x['score']);
        return array_slice($out, 0, self::MAX_TOTAL);
    }

    /** اقتراحات الموقع الحالية (غير المتجاهَلة)، وحفظها عشان حالة "تم/تجاهل" تفضل. @return list<array> */
    public static function forSite(Database $db, int $userId, int $websiteId): array
    {
        SeoGrowthSchema::ensureSchema($db);
        $crawl = $db->query('SELECT crawl_id FROM seo_crawl_pages WHERE website_id = ? AND user_id = ? ORDER BY checked_at DESC, id DESC LIMIT 1', [$websiteId, $userId])[0]['crawl_id'] ?? null;
        if (!$crawl) return [];
        $pages = $db->query('SELECT url, title, h1_text FROM seo_crawl_pages WHERE website_id = ? AND user_id = ? AND crawl_id = ? AND status_code = 200 LIMIT 1000', [$websiteId, $userId, $crawl]);
        $found = self::match($pages);
        $out = [];
        foreach ($found as $s) {
            $hash = hash('sha256', $s['from_url'] . '>' . $s['to_url']);
            $db->exec('INSERT INTO seo_link_suggestions (website_id,user_id,suggestion_hash,from_url,from_title,to_url,to_title,anchor_text,reason,status,created_at) VALUES (?,?,?,?,?,?,?,?,?,\'new\',UTC_TIMESTAMP())
                ON DUPLICATE KEY UPDATE from_title = VALUES(from_title), to_title = VALUES(to_title), anchor_text = VALUES(anchor_text), reason = VALUES(reason)',
                [$websiteId, $userId, $hash, mb_substr($s['from_url'], 0, 1000), mb_substr($s['from_title'], 0, 300), mb_substr($s['to_url'], 0, 1000), mb_substr($s['to_title'], 0, 300), mb_substr($s['anchor_text'], 0, 200), mb_substr($s['reason'], 0, 300)]);
            $st = $db->query('SELECT id, status FROM seo_link_suggestions WHERE website_id = ? AND suggestion_hash = ?', [$websiteId, $hash])[0] ?? null;
            if (!$st || $st['status'] === 'dismissed') continue;
            $out[] = ['id' => (int) $st['id'], 'status' => $st['status']] + $s;
        }
        return $out;
    }

    public static function setStatus(Database $db, int $userId, int $websiteId, int $id, string $status): bool
    {
        if (!in_array($status, ['new', 'done', 'dismissed'], true)) return false;
        $db->exec('UPDATE seo_link_suggestions SET status = ? WHERE id = ? AND website_id = ? AND user_id = ?', [$status, $id, $websiteId, $userId]);
        return (bool) $db->query('SELECT 1 FROM seo_link_suggestions WHERE id = ? AND website_id = ? AND user_id = ? AND status = ?', [$id, $websiteId, $userId, $status]);
    }
}
