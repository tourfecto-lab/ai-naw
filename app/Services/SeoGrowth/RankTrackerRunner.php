<?php
/**
 * مُشغّل متابعة الترتيب المجدول: يحترم حد الكلمات وتكرار الباقة وميزانية DataForSEO الشهرية.
 * لو الميزانية خلصت بنسجّل budget_exhausted ونتخطى (من غير أي طلب مدفوع)، والتسجيل مرة واحدة في اليوم للموقع.
 */
final class RankTrackerRunner
{
    public const BUDGET_REASONS = ['seo_monthly_budget_reached', 'seo_daily_budget_reached', 'seo_quota_and_wallet_exhausted', 'seo_wallet_limit_reached', 'seo_auto_wallet_limit_reached'];

    private Database $db;
    private ?KeywordRankingSourceInterface $source;
    private ?DataForSeoClient $client;

    public function __construct(?Database $db = null, ?KeywordRankingSourceInterface $source = null, ?DataForSeoClient $client = null)
    {
        $this->db = $db ?? Database::getInstance();
        $this->source = $source;
        $this->client = $client;
    }

    /** @return array{sites:int,ok:int,keywords_checked:int,budget_exhausted:int,skipped:int,errors:int} */
    public function run(int $limit = 50): array
    {
        SeoGrowthSchema::ensureSchema($this->db);
        $out = ['sites' => 0, 'ok' => 0, 'keywords_checked' => 0, 'budget_exhausted' => 0, 'skipped' => 0, 'errors' => 0];
        $due = (new RankTrackingService($this->source))->dueWebsites($this->db, $limit);
        if (count($due) >= $limit && class_exists('Logger')) {
            // الباقي بيتلف عليه في التشغيلات الجاية (الأقدم محاولةً الأول)، بس لازم يبان إن الحد اتملى
            Logger::warning('Rank tracker: due websites reached the per-run limit; the rest rotate into later runs', ['limit' => $limit]);
        }
        foreach ($due as $site) {
            $out['sites']++;
            try {
                $r = $this->runSite((int) $site['id'], (int) $site['user_id']);
            } catch (Throwable $e) {
                $out['errors']++;
                error_log('[RankTrackerRunner] website ' . $site['id'] . ': ' . $e->getMessage());
                continue;
            }
            match ($r['status']) {
                'ok' => [$out['ok']++, $out['keywords_checked'] += $r['checked']],
                'budget_exhausted' => [$out['budget_exhausted']++, $out['keywords_checked'] += $r['checked']],
                'error' => $out['errors']++,
                default => $out['skipped']++,
            };
        }
        return $out;
    }

    /** @return array{status:string,checked:int} status: ok|budget_exhausted|not_configured|not_due|no_keywords|error */
    public function runSite(int $websiteId, int $userId): array
    {
        $plan = RankTrackerPlan::forUser($userId, $this->db);
        if ($plan['frequency'] === 'weekly') {
            $last = WebsiteSchema::has('last_rank_tracked_at')
                ? ($this->db->query('SELECT last_rank_tracked_at t FROM websites WHERE id = ? AND user_id = ?', [$websiteId, $userId])[0]['t'] ?? null) : null;
            if ($last && strtotime($last . ' UTC') > time() - 6 * 86400) return ['status' => 'not_due', 'checked' => 0];
        }
        $words = $this->db->query("SELECT keyword FROM tracked_keywords WHERE website_id = ? AND user_id = ? AND keyword <> '' ORDER BY id", [$websiteId, $userId]);
        if (!$words) return ['status' => 'no_keywords', 'checked' => 0];
        $only = [];
        if (count($words) > $plan['keywords']) {
            $only = array_slice(array_column($words, 'keyword'), 0, $plan['keywords']);
            $this->log($websiteId, $userId, 'plan_limit', 0, count($words) . ' > ' . $plan['keywords']);
        }
        $client = $this->client ?? new DataForSeoClient();
        $avail = $client->budgetAvailability($this->db);
        if (empty($avail['available'])) {
            $reason = (string) ($avail['reason'] ?? '');
            if ($reason === 'not_measured') return ['status' => 'not_configured', 'checked' => 0];
            $this->log($websiteId, $userId, 'budget_exhausted', 0, $reason);
            return ['status' => 'budget_exhausted', 'checked' => 0];
        }
        $res = (new RankTrackingService($this->source))->checkWebsite($this->db, $websiteId, $userId, 0, $only);
        $checked = (int) ($res['checked'] ?? 0);
        if (!empty($res['available'])) {
            $this->log($websiteId, $userId, 'ok', $checked, null);
            return ['status' => 'ok', 'checked' => $checked];
        }
        $reason = (string) ($res['reason'] ?? 'unknown');
        if (in_array($reason, self::BUDGET_REASONS, true)) {
            $this->log($websiteId, $userId, 'budget_exhausted', $checked, $reason);
            return ['status' => 'budget_exhausted', 'checked' => $checked];
        }
        if ($reason === 'not_measured') return ['status' => 'not_configured', 'checked' => 0];
        if ($reason === 'rank_check_busy') return ['status' => 'not_due', 'checked' => 0];
        $this->log($websiteId, $userId, 'error', $checked, $reason);
        return ['status' => 'error', 'checked' => $checked];
    }

    private function log(int $websiteId, int $userId, string $status, int $checked, ?string $note): void
    {
        $this->db->exec('INSERT INTO seo_rank_check_log (website_id,user_id,run_date,status,keywords_checked,note,created_at) VALUES (?,?,UTC_DATE(),?,?,?,UTC_TIMESTAMP())
            ON DUPLICATE KEY UPDATE keywords_checked = GREATEST(keywords_checked, VALUES(keywords_checked)), note = VALUES(note), created_at = UTC_TIMESTAMP()',
            [$websiteId, $userId, $status, $checked, $note === null ? null : mb_substr($note, 0, 190)]);
    }

    /** سطر صحة للكرون/الأدمن: آخر 24 ساعة */
    public static function healthLine(Database $db): string
    {
        try {
            SeoGrowthSchema::ensureSchema($db);
            $rows = $db->query("SELECT status, COUNT(DISTINCT website_id) n FROM seo_rank_check_log WHERE created_at >= DATE_SUB(UTC_TIMESTAMP(), INTERVAL 24 HOUR) GROUP BY status");
            $m = array_column($rows, 'n', 'status');
            return sprintf('rank_tracker: ok=%d budget_exhausted=%d error=%d plan_limit=%d (24h)', $m['ok'] ?? 0, $m['budget_exhausted'] ?? 0, $m['error'] ?? 0, $m['plan_limit'] ?? 0);
        } catch (Throwable $e) {
            return 'rank_tracker: unavailable';
        }
    }
}
