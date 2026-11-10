<?php

/**
 * "Content decay": published articles whose Google ranking or clicks fell, with a suggested refresh. Suggestion only -
 * nothing is rewritten or republished here.
 *
 * Signals, strongest first (all existing data, no new tracking):
 *   rank   seo_rank_tracking_history: average position of the article's keywords, last 14 days vs the 15-60 days before
 *   clicks seo_content_refresh_tasks (weekly Search Console comparison already produced by ContentDecayService)
 *   age    no measurement at all and published 12+ months ago -> a gentle "review it" (clearly labelled as age, not traffic)
 */
class ContentRefreshAdvisor
{
    private Database $db;

    public function __construct(?Database $db = null)
    {
        $this->db = $db ?? Database::getInstance();
    }

    private static function L(string $ar, string $en, bool $isAr): string
    {
        return $isAr ? $ar : $en;
    }

    /** Average position with "not in the top 100" counted as 101. @param array<int|null> $positions */
    public static function avgPosition(array $positions): ?float
    {
        if (!$positions) return null;
        $n = array_map(fn ($p) => $p === null ? 101 : (int) $p, $positions);
        return array_sum($n) / count($n);
    }

    /**
     * Pure decision: returns the strongest decay signal or null.
     * @param array $s ['recent'=>?float,'baseline'=>?float,'click_loss'=>?float,'age_days'=>?int,'has_measure'=>bool]
     */
    public static function assess(array $s): ?array
    {
        $recent = $s['recent'] ?? null;
        $base = $s['baseline'] ?? null;
        if ($recent !== null && $base !== null && ($recent - $base) >= 3.0) {
            $drop = round($recent - $base, 1);
            return ['reason' => 'rank', 'severity' => min(100, 50 + (int) round($drop * 4)), 'detail' => ['from' => round($base, 1), 'to' => round($recent, 1), 'drop' => $drop]];
        }
        $loss = $s['click_loss'] ?? null;
        if ($loss !== null && $loss > 0.25) {
            return ['reason' => 'clicks', 'severity' => min(100, 40 + (int) round($loss * 60)), 'detail' => ['click_loss_pct' => (int) round($loss * 100)]];
        }
        if (empty($s['has_measure']) && ($s['age_days'] ?? 0) >= 365) {
            return ['reason' => 'age', 'severity' => 10, 'detail' => ['age_days' => (int) $s['age_days']]];
        }
        return null;
    }

    public static function suggestion(array $a, bool $isAr): string
    {
        $d = $a['detail'];
        return match ($a['reason']) {
            'rank' => sprintf(self::L('ترتيبه نزل من %s لـ %s. راجع الأسعار والسنين، ضيف أسئلة جديدة (FAQ) وقسم «آخر تحديث»، وقوّي العنوان والمقدمة.', 'Its position fell from %s to %s. Check prices and years, add new FAQs and an “updated on” note, and tighten the title and intro.', $isAr), $d['from'], $d['to']),
            'clicks' => sprintf(self::L('الزيارات من جوجل قلّت %d%%. جدّد المعلومات وأعد صياغة العنوان والوصف وضيف روابط داخلية للرحلات الحالية.', 'Google clicks dropped %d%%. Refresh the facts, rewrite the title and meta description, and add internal links to current trips.', $isAr), $d['click_loss_pct']),
            default => self::L('عدّى أكتر من سنة من غير ما نقدر نقيس أداءه (مفيش بيانات ترتيب). افتحه وراجع الأسعار والتواريخ لو لسه صحيحة.', 'It is over a year old and we have no ranking data for it. Open it and check that prices and dates are still right.', $isAr),
        };
    }

    /** @return array{items:array,has_data:bool,total_published:int} */
    public function forWebsite(int $ownerId, int $websiteId, bool $isAr = true): array
    {
        $arts = $this->db->query(
            "SELECT id, title, topic, suggested_keywords, published_url, published_at FROM ai_articles
              WHERE user_id = ? AND website_id = ? AND status = 'published' ORDER BY published_at DESC LIMIT 200",
            [$ownerId, $websiteId]
        );
        if (!$arts) return ['items' => [], 'has_data' => false, 'total_published' => 0];

        $rank = $this->rankByKeyword($websiteId);
        $loss = $this->clickLossByUrl($websiteId);
        $items = [];
        foreach ($arts as $a) {
            $kws = [mb_strtolower(trim((string) $a['topic']))];
            foreach ((json_decode((string) $a['suggested_keywords'], true) ?: []) as $k) {
                if (is_string($k)) $kws[] = mb_strtolower(trim($k));
            }
            $recent = [];
            $base = [];
            foreach (array_unique(array_filter($kws)) as $k) {
                if (isset($rank[$k])) {
                    if ($rank[$k]['recent'] !== null) $recent[] = $rank[$k]['recent'];
                    if ($rank[$k]['baseline'] !== null) $base[] = $rank[$k]['baseline'];
                }
            }
            $url = (string) $a['published_url'];
            $signal = self::assess([
                'recent' => $recent && $base ? array_sum($recent) / count($recent) : null,
                'baseline' => $recent && $base ? array_sum($base) / count($base) : null,
                'click_loss' => $loss[$url] ?? null,
                'has_measure' => $recent || $base || isset($loss[$url]),
                'age_days' => $a['published_at'] ? (int) floor((time() - strtotime((string) $a['published_at'])) / 86400) : 0,
            ]);
            if ($signal === null) continue;
            $items[] = ['article_id' => (int) $a['id'], 'title' => (string) $a['title'], 'url' => $url ?: null,
                'reason' => $signal['reason'], 'severity' => $signal['severity'], 'detail' => $signal['detail'], 'suggestion' => self::suggestion($signal, $isAr)];
        }
        usort($items, fn ($x, $y) => $y['severity'] <=> $x['severity']);
        return ['items' => array_slice($items, 0, 50), 'has_data' => $rank !== [] || $loss !== [], 'total_published' => count($arts)];
    }

    /** @return array<string,array{recent:?float,baseline:?float}> keyed by lower-case keyword */
    private function rankByKeyword(int $websiteId): array
    {
        try {
            $rows = $this->db->query(
                "SELECT keyword, position, checked_at FROM seo_rank_tracking_history
                  WHERE website_id = ? AND checked_at >= DATE_SUB(NOW(), INTERVAL 60 DAY) ORDER BY checked_at ASC LIMIT 20000",
                [$websiteId]
            );
        } catch (Throwable $e) {
            return [];
        }
        $cut = strtotime('-14 days');
        $by = [];
        foreach ($rows as $r) {
            $k = mb_strtolower(trim((string) $r['keyword']));
            $by[$k][strtotime((string) $r['checked_at']) >= $cut ? 'recent' : 'baseline'][] = $r['position'] === null ? null : (int) $r['position'];
        }
        $out = [];
        foreach ($by as $k => $g) {
            $out[$k] = ['recent' => self::avgPosition($g['recent'] ?? []), 'baseline' => self::avgPosition($g['baseline'] ?? [])];
        }
        return $out;
    }

    /** @return array<string,float> click loss ratio by page URL from the weekly Search Console refresh tasks */
    private function clickLossByUrl(int $websiteId): array
    {
        try {
            $rows = $this->db->query('SELECT page_url, brief_json FROM seo_content_refresh_tasks WHERE website_id = ? ORDER BY id DESC LIMIT 300', [$websiteId]);
        } catch (Throwable $e) {
            return [];
        }
        $out = [];
        foreach ($rows as $r) {
            $b = json_decode((string) $r['brief_json'], true);
            $l = $b['comparison']['click_loss_ratio'] ?? null;
            if ($l !== null && !isset($out[$r['page_url']])) $out[$r['page_url']] = (float) $l;
        }
        return $out;
    }
}
