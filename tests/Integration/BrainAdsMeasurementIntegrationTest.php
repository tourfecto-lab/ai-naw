<?php

/**
 * العقل الاستراتيجي: قياس قرارات الإعلانات قبل وبعد
 *   1) قرار زيادة الميزانية بيتقاس بـ ROAS الحملة: لو نزل بعد التنفيذ بنقول "اتراجع" مش "نفع".
 *   2) قرار تحسين الإعلان بيتقاس بـ CTR، وتحسين الاستهداف باستغلال الميزانية.
 *   3) توصية اختفت من غير ما حد يعلّم القرار "اتنفّذ": مفيش حكم (ممكن تكون عدّت مدتها بس).
 *   4) قراءة الحملة بتيجي من آخر 7 أيام، وحملة شركة تانية ماتظهرش.
 */

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../../app/Services/Brain/BrainDecisionStore.php';
require_once __DIR__ . '/../../app/Services/Brain/BrainAds.php';

final class BrainAdsMeasurementIntegrationTest extends TestCase
{
    private const USER_ID = 999920;
    private const OTHER_USER_ID = 999921;
    private const WEBSITE_ID = 999930;

    private ?Database $db = null;

    private function store(): BrainDecisionStore
    {
        return new BrainDecisionStore($this->db, new BrainExecutor($this->db, function () {}, function () {}));
    }

    protected function setUp(): void
    {
        try {
            $app = dirname(__DIR__, 2) . '/app';
            if (!defined('APP_ENV')) foreach (['app.php', 'database.php', 'encryption.php'] as $cfg) if (file_exists($app . '/Config/' . $cfg)) require_once $app . '/Config/' . $cfg;
            if (!class_exists('Database')) require_once $app . '/Core/Database.php';
            if (!class_exists('Logger') && file_exists($app . '/Core/Logger.php')) require_once $app . '/Core/Logger.php';
            $this->db = Database::getInstance();
            BrainSchema::ensure($this->db);
            foreach ([self::USER_ID, self::OTHER_USER_ID] as $uid) {
                $this->db->query("INSERT INTO users (id, email, password, company_name, created_at) VALUES (?, ?, 'x', 'Brain Ads Measure', NOW()) ON DUPLICATE KEY UPDATE email = email", [$uid, 'brain-adsm-' . $uid . '@example.test']);
            }
            $this->db->query('SELECT 1 FROM ad_recommendations LIMIT 1');
        } catch (Throwable $e) {
            $this->markTestSkipped('DB غير متاحة: ' . $e->getMessage());
        }
        $this->clean();
    }

    protected function tearDown(): void
    {
        if ($this->db) $this->clean();
    }

    private function clean(): void
    {
        $in = [self::USER_ID, self::OTHER_USER_ID];
        $this->db->query('DELETE FROM brain_decisions WHERE user_id IN (?, ?)', $in);
        $this->db->query("DELETE FROM action_executions WHERE user_id IN (?, ?) AND source_type = 'brain'", $in);
        $this->db->query('DELETE FROM ad_recommendations WHERE user_id IN (?, ?)', $in);
        $this->db->query('DELETE FROM ad_campaigns WHERE user_id IN (?, ?)', $in);
    }

    private function snapshot(array $recs, array $metrics): array
    {
        return [
            'understanding' => ['profile_confirmed' => true, 'goal' => 'More bookings', 'audience' => 'x', 'offers' => 'y', 'markets' => ['countries' => ['UK']]],
            'scores' => ['seo_score' => 90.0], 'reputation' => ['reviews_30' => 9, 'unanswered_negative' => 0],
            'chat' => ['pending_approval' => 0], 'bookings' => ['last_90' => 10],
            'seo' => ['autopilot' => true, 'client_tasks' => 0, 'ai_questions_approved' => 5],
            'competitors' => ['tracked' => 1], 'social' => ['published_30' => 3, 'scheduled' => 1], 'growth' => ['focus_trips' => []],
            'ads' => ['active' => 1, 'spend_total' => 100.0, 'recommendations' => $recs, 'metrics' => $metrics],
        ];
    }

    private function rec(int $cid, string $action, array $over = []): array
    {
        return $over + ['campaign_id' => $cid, 'name' => 'C', 'currency' => 'USD', 'action' => $action, 'confidence' => 'high', 'reason' => 'r', 'roas' => 2.4, 'ctr' => 0.6, 'utilization' => 20.0, 'recent_spend' => 10.0];
    }

    private function find(array $list, string $key): ?array
    {
        foreach ($list as $d) if ($d['key'] === $key) return $d;
        return null;
    }

    private function markDone(BrainDecisionStore $store, int $id, array $snap): void
    {
        $store->setStatus(self::USER_ID, self::WEBSITE_ID, $id, 'done', $snap);
        // الإعلانات بتتقاس بعد 7 أيام
        $this->db->query('UPDATE brain_decisions SET done_at = DATE_SUB(UTC_TIMESTAMP(), INTERVAL 8 DAY) WHERE id = ?', [$id]);
    }

    public function testRaisedBudgetIsMeasuredByRoas(): void
    {
        $store = $this->store();
        $before = $this->snapshot([$this->rec(7, 'increase_budget')], ['roas' => [7 => 2.4], 'ctr' => [], 'utilization' => []]);
        $d = $this->find($store->sync(self::USER_ID, self::WEBSITE_ID, $before), 'ads_raise_7');
        $this->assertNotNull($d);
        $this->assertSame(2.4, $d['baseline']);
        $this->markDone($store, $d['id'], $before);

        $after = $this->snapshot([], ['roas' => [7 => 1.1], 'ctr' => [], 'utilization' => []]);
        $d = $this->find($store->sync(self::USER_ID, self::WEBSITE_ID, $after), 'ads_raise_7');
        $this->assertSame('worse', $d['outcome'], 'ROAS fell after the budget was raised');
        $this->assertSame(1.1, $d['result']);
    }

    public function testCreativeFixIsMeasuredByCtrAndTargetingByUtilization(): void
    {
        $store = $this->store();
        $snap = $this->snapshot([$this->rec(8, 'rotate_creative'), $this->rec(9, 'review_targeting')], ['roas' => [], 'ctr' => [8 => 0.6], 'utilization' => [9 => 20.0]]);
        $list = $store->sync(self::USER_ID, self::WEBSITE_ID, $snap);
        $ctr = $this->find($list, 'ads_fix_8');
        $util = $this->find($list, 'ads_fix_9');
        $this->assertSame(0.6, $ctr['baseline']);
        $this->assertSame(20.0, $util['baseline']);
        $this->markDone($store, $ctr['id'], $snap);
        $this->markDone($store, $util['id'], $snap);

        $after = $this->snapshot([], ['roas' => [], 'ctr' => [8 => 1.4], 'utilization' => [9 => 70.0]]);
        $list = $store->sync(self::USER_ID, self::WEBSITE_ID, $after);
        $this->assertSame('improved', $this->find($list, 'ads_fix_8')['outcome']);
        $this->assertSame('improved', $this->find($list, 'ads_fix_9')['outcome']);
    }

    public function testRecommendationThatJustExpiredIsNotAVerdict(): void
    {
        $store = $this->store();
        $before = $this->snapshot([$this->rec(7, 'increase_budget')], ['roas' => [7 => 2.4], 'ctr' => [], 'utilization' => []]);
        $store->sync(self::USER_ID, self::WEBSITE_ID, $before);
        // التوصية اختفت (عدّت 3 أيام) والـ ROAS اتغيّر من نفسه، ومحدش علّم القرار "اتنفّذ"
        $after = $this->snapshot([], ['roas' => [7 => 5.0], 'ctr' => [], 'utilization' => []]);
        $d = $this->find($store->sync(self::USER_ID, self::WEBSITE_ID, $after), 'ads_raise_7');
        $this->assertSame('resolved', $d['status']);
        $this->assertNull($d['outcome']);
    }

    public function testDoneAdsDecisionIsNotMeasuredBeforeTheWaitingPeriod(): void
    {
        $store = $this->store();
        $before = $this->snapshot([$this->rec(7, 'increase_budget')], ['roas' => [7 => 2.4], 'ctr' => [], 'utilization' => []]);
        $d = $this->find($store->sync(self::USER_ID, self::WEBSITE_ID, $before), 'ads_raise_7');
        $store->setStatus(self::USER_ID, self::WEBSITE_ID, $d['id'], 'done', $before);
        // تاني يوم التوصية اختفت بعد ما العميل غيّر الميزانية: لسه بدري نحكم
        $next = $this->snapshot([], ['roas' => [7 => 1.0], 'ctr' => [], 'utilization' => []]);
        $d = $this->find($store->sync(self::USER_ID, self::WEBSITE_ID, $next), 'ads_raise_7');
        $this->assertSame('done', $d['status']);
        $this->assertNull($d['outcome']);
        $this->assertNull($d['measured_at']);
    }

    public function testMetricsComeFromTheLastSevenDaysAndOwnCampaignsOnly(): void
    {
        $mk = function (int $uid, string $name) {
            $this->db->query("INSERT INTO ad_campaigns (user_id, name, status) VALUES (?, ?, 'active')", [$uid, $name]);
            return (int) $this->db->getConnection()->lastInsertId();
        };
        $ins = function (int $uid, int $cid, int $daysAgo, array $sig, string $action = 'wait') {
            $this->db->query("INSERT INTO ad_recommendations (user_id, campaign_id, action, confidence, reason, signals, status, recommendation_date) VALUES (?, ?, ?, 'low', 'r', ?, 'pending', DATE_SUB(CURDATE(), INTERVAL ? DAY))", [$uid, $cid, $action, json_encode($sig), $daysAgo]);
        };
        $mine = $mk(self::USER_ID, 'Mine');
        $old = $mk(self::USER_ID, 'Old');
        $theirs = $mk(self::OTHER_USER_ID, 'Theirs');
        $ins(self::USER_ID, $mine, 1, ['roas' => 1.5, 'recent_ctr' => 0.9, 'budget_utilization_pct' => 55]);
        $ins(self::USER_ID, $mine, 5, ['roas' => 9.9]);
        $ins(self::USER_ID, $old, 20, ['roas' => 3.0]);
        $ins(self::OTHER_USER_ID, $theirs, 0, ['roas' => 4.0]);
        $m = (new BrainAds($this->db))->metrics(self::USER_ID);
        $this->assertSame([$mine => 1.5], $m['roas'], 'latest reading only; old and foreign campaigns excluded');
        $this->assertSame([$mine => 0.9], $m['ctr']);
        $this->assertSame([$mine => 55.0], $m['utilization']);
    }
}
