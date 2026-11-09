<?php

/**
 * العقل الاستراتيجي: توصيات الإعلانات (قراءة بس)
 *   1) بيقرا آخر توصية معلّقة لكل حملة نشطة، بثقة متوسطة أو عالية، وحديثة.
 *   2) حملة شركة تانية، أو موقوفة، أو توصية قديمة/مرفوضة/ثقتها قليلة: مش بتظهر.
 */

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../../app/Services/Brain/BrainAds.php';

final class BrainAdsIntegrationTest extends TestCase
{
    private const USER_ID = 999890;
    private const OTHER_USER_ID = 999891;

    private ?Database $db = null;

    protected function setUp(): void
    {
        try {
            $app = dirname(__DIR__, 2) . '/app';
            if (!defined('APP_ENV')) foreach (['app.php', 'database.php', 'encryption.php'] as $cfg) if (file_exists($app . '/Config/' . $cfg)) require_once $app . '/Config/' . $cfg;
            if (!class_exists('Database')) require_once $app . '/Core/Database.php';
            $this->db = Database::getInstance();
            foreach ([self::USER_ID, self::OTHER_USER_ID] as $uid) {
                $this->db->query("INSERT INTO users (id, email, password, company_name, created_at) VALUES (?, ?, 'x', 'Ads Test', NOW()) ON DUPLICATE KEY UPDATE email = email", [$uid, 'brain-ads-' . $uid . '@example.test']);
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
        $this->db->query('DELETE FROM ad_recommendations WHERE user_id IN (?, ?)', $in);
        $this->db->query('DELETE FROM ad_campaigns WHERE user_id IN (?, ?)', $in);
    }

    private function campaign(int $uid, string $name, string $status = 'active'): int
    {
        $this->db->query('INSERT INTO ad_campaigns (user_id, name, status) VALUES (?, ?, ?)', [$uid, $name, $status]);
        return (int) $this->db->getConnection()->lastInsertId();
    }

    private function rec(int $uid, int $cid, string $action, string $conf = 'high', string $status = 'pending', int $daysAgo = 0): void
    {
        $this->db->query('INSERT INTO ad_recommendations (user_id, campaign_id, action, confidence, reason, signals, status, recommendation_date) VALUES (?, ?, ?, ?, ?, ?, ?, DATE_SUB(CURDATE(), INTERVAL ? DAY))',
            [$uid, $cid, $action, $conf, 'reason', json_encode(['roas' => 0.31, 'recent_spend' => 55.5]), $status, $daysAgo]);
    }

    public function testReadsOnlyFreshPendingConfidentRecommendationsOfActiveCampaigns(): void
    {
        $good = $this->campaign(self::USER_ID, 'Good');
        $this->rec(self::USER_ID, $good, 'decrease_budget');
        $paused = $this->campaign(self::USER_ID, 'Paused', 'paused');
        $this->rec(self::USER_ID, $paused, 'decrease_budget');
        $old = $this->campaign(self::USER_ID, 'Old');
        $this->rec(self::USER_ID, $old, 'decrease_budget', 'high', 'pending', 10);
        $low = $this->campaign(self::USER_ID, 'Low');
        $this->rec(self::USER_ID, $low, 'decrease_budget', 'low');
        $dismissed = $this->campaign(self::USER_ID, 'Dismissed');
        $this->rec(self::USER_ID, $dismissed, 'decrease_budget', 'high', 'dismissed');
        $wait = $this->campaign(self::USER_ID, 'Wait');
        $this->rec(self::USER_ID, $wait, 'wait');
        $theirs = $this->campaign(self::OTHER_USER_ID, 'Theirs');
        $this->rec(self::OTHER_USER_ID, $theirs, 'decrease_budget');

        $r = (new BrainAds($this->db))->forCompany(self::USER_ID);
        $this->assertCount(1, $r);
        $this->assertSame($good, $r[0]['campaign_id']);
        $this->assertSame(0.31, $r[0]['roas']);
        $this->assertSame(55.5, $r[0]['recent_spend']);
    }

    public function testLatestRecommendationPerCampaignWins(): void
    {
        $c = $this->campaign(self::USER_ID, 'Camp');
        $this->rec(self::USER_ID, $c, 'increase_budget', 'high', 'pending', 1);
        $this->rec(self::USER_ID, $c, 'decrease_budget', 'high', 'pending', 0);
        $r = (new BrainAds($this->db))->forCompany(self::USER_ID);
        $this->assertCount(1, $r);
        $this->assertSame('decrease_budget', $r[0]['action']);
    }
}
