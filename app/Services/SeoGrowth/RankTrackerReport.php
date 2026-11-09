<?php
/** بيانات لوحة متابعة الترتيب: خط لكل كلمة، التغير عن أسبوع فات، وأفضل/أسوأ الحركات. قراءة فقط، ولا طلبات مدفوعة. */
final class RankTrackerReport
{
    public const DAYS = 90;
    public const COMPARE_DAYS = 7;

    public static function forSite(Database $db, int $userId, int $websiteId, int $marketId = 0): array
    {
        SeoGrowthSchema::ensureSchema($db);
        $where = $marketId > 0 ? ' AND market_id = ?' : '';
        $args = $marketId > 0 ? [$websiteId, $userId, $marketId] : [$websiteId, $userId];
        $kw = $db->query("SELECT keyword, market_id, last_checked_at FROM tracked_keywords WHERE website_id = ? AND user_id = ? AND keyword <> ''" . $where . ' ORDER BY id', $args);
        $hist = $db->query('SELECT keyword, market_id, position, checked_at FROM seo_rank_tracking_history WHERE website_id = ? AND user_id = ?' . $where . ' AND checked_at >= DATE_SUB(UTC_TIMESTAMP(), INTERVAL ' . self::DAYS . ' DAY) ORDER BY checked_at, id', $args);
        $report = self::compute($kw, $hist);
        $plan = RankTrackerPlan::forUser($userId, $db);
        $report['plan'] = ['max_keywords' => $plan['keywords'], 'frequency' => $plan['frequency'], 'used' => count($kw), 'over_limit' => max(0, count($kw) - $plan['keywords'])];
        $log = $db->query('SELECT status, run_date, keywords_checked, note FROM seo_rank_check_log WHERE website_id = ? AND user_id = ? ORDER BY created_at DESC, id DESC LIMIT 5', [$websiteId, $userId]);
        $report['last_runs'] = $log;
        $report['budget_notice'] = ($log[0]['status'] ?? '') === 'budget_exhausted';
        $report['summary_ar'] = self::summaryAr($report);
        return $report;
    }

    /** دالة نقية للاختبار: $keywords صفوف tracked_keywords، $history صفوف التاريخ (مرتبة بالوقت). */
    public static function compute(array $keywords, array $history): array
    {
        $by = [];
        foreach ($history as $h) {
            $k = ((int) $h['market_id']) . '|' . mb_strtolower(trim((string) $h['keyword']));
            $by[$k][] = ['t' => strtotime($h['checked_at'] . ' UTC'), 'date' => substr((string) $h['checked_at'], 0, 10), 'position' => $h['position'] === null ? null : (int) $h['position']];
        }
        $rows = [];
        foreach ($keywords as $w) {
            $k = ((int) $w['market_id']) . '|' . mb_strtolower(trim((string) $w['keyword']));
            $pts = $by[$k] ?? [];
            $perDay = [];
            foreach ($pts as $p) $perDay[$p['date']] = $p['position']; // آخر قياس في اليوم
            $series = [];
            foreach ($perDay as $d => $pos) $series[] = ['date' => $d, 'position' => $pos];
            $row = ['keyword' => $w['keyword'], 'market_id' => (int) $w['market_id'], 'series' => $series, 'current' => null, 'previous' => null, 'change' => null, 'state' => 'not_measured', 'last_checked_at' => $w['last_checked_at'] ?? null];
            if ($pts) {
                $last = $pts[count($pts) - 1];
                $row['current'] = $last['position'];
                $cut = $last['t'] - self::COMPARE_DAYS * 86400;
                $prev = null; $found = false;
                foreach ($pts as $p) if ($p['t'] <= $cut + 43200) { $prev = $p['position']; $found = true; }
                $row['previous'] = $found ? $prev : null;
                if (!$found) $row['state'] = $last['position'] === null ? 'out_of_top' : 'new';
                elseif ($row['current'] !== null && $prev !== null) { $row['change'] = $prev - $row['current']; $row['state'] = $row['change'] > 0 ? 'up' : ($row['change'] < 0 ? 'down' : 'same'); }
                elseif ($row['current'] !== null) $row['state'] = 'entered';
                elseif ($prev !== null) $row['state'] = 'dropped';
                else $row['state'] = 'out_of_top';
            }
            $rows[] = $row;
        }
        $up = array_values(array_filter($rows, fn($r) => $r['change'] !== null && $r['change'] > 0));
        $down = array_values(array_filter($rows, fn($r) => $r['change'] !== null && $r['change'] < 0));
        usort($up, fn($a, $b) => $b['change'] <=> $a['change']);
        usort($down, fn($a, $b) => $a['change'] <=> $b['change']);
        $strip = fn($r) => ['keyword' => $r['keyword'], 'market_id' => $r['market_id'], 'current' => $r['current'], 'previous' => $r['previous'], 'change' => $r['change']];
        return ['keywords' => $rows, 'best_movers' => array_map($strip, array_slice($up, 0, 3)), 'worst_movers' => array_map($strip, array_slice($down, 0, 3)),
            'measured' => count(array_filter($rows, fn($r) => $r['state'] !== 'not_measured'))];
    }

    private static function summaryAr(array $r): string
    {
        if (!$r['keywords']) return 'لسه مضفتش كلمات للمتابعة. ضيف الكلمات اللي عايز عملاءك يلاقوك بيها.';
        if (!$r['measured']) return 'الكلمات اتسجلت ولسه ماتقاسش ترتيبها؛ أول قياس بيظهر هنا أول ما الفحص المجدول يشتغل.';
        $s = 'اتقاس ترتيب ' . $r['measured'] . ' كلمة من ' . count($r['keywords']) . '.';
        if ($r['best_movers']) $s .= ' أكتر كلمة اتحسنت: «' . $r['best_movers'][0]['keyword'] . '» (+' . $r['best_movers'][0]['change'] . ' مركز).';
        if ($r['worst_movers']) $s .= ' أكتر كلمة تراجعت: «' . $r['worst_movers'][0]['keyword'] . '» (' . $r['worst_movers'][0]['change'] . ' مركز).';
        if (!$r['best_movers'] && !$r['worst_movers']) $s .= ' مفيش تغيير واضح عن الأسبوع اللي فات (أو لسه مفيش قياس أقدم من أسبوع للمقارنة).';
        if (!empty($r['budget_notice'])) $s .= ' آخر فحص اتأجل لأن ميزانية القياس الشهرية خلصت؛ هيكمّل في الشهر الجاي.';
        return $s;
    }
}
