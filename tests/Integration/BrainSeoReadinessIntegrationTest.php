<?php

/**
 * العقل الاستراتيجي: جاهزية الطيار الآلي للسيو (قراءة بس)
 *   1) بيقول واقف عند أنهي خطوة: ملف الشركة ← إعداد السيو ← التفعيل ← شغال.
 *   2) مفيش أي كتابة في جداول السيو، والتنفيذ (run) مرفوض.
 *   3) موقع شركة تانية مرفوض.
 */

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../../app/Services/Brain/BrainActions.php';

final class BrainSeoReadinessIntegrationTest extends TestCase
{
    private const USER_ID = 999880;
    private const OTHER_USER_ID = 999881;

    private ?Database $db = null;
    private int $wid = 0;
    private int $otherWid = 0;

    protected function setUp(): void
    {
        try {
            $app = dirname(__DIR__, 2) . '/app';
            if (!defined('APP_ENV')) foreach (['app.php', 'database.php', 'encryption.php'] as $cfg) if (file_exists($app . '/Config/' . $cfg)) require_once $app . '/Config/' . $cfg;
            if (!class_exists('Database')) require_once $app . '/Core/Database.php';
            $this->db = Database::getInstance();
            foreach ([self::USER_ID, self::OTHER_USER_ID] as $uid) {
                $this->db->query("INSERT INTO users (id, email, password, company_name, created_at) VALUES (?, ?, 'x', 'Seo Ready', NOW()) ON DUPLICATE KEY UPDATE email = email", [$uid, 'brain-seo-' . $uid . '@example.test']);
            }
            $this->db->query('SELECT 1 FROM seo_expert_sites LIMIT 1');
        } catch (Throwable $e) {
            $this->markTestSkipped('DB غير متاحة: ' . $e->getMessage());
        }
        $this->clean();
        $this->db->query("INSERT INTO websites (user_id, main_url, company_name) VALUES (?, 'https://brain-seo.test', 'Brain Seo')", [self::USER_ID]);
        $this->wid = (int) $this->db->getConnection()->lastInsertId();
        $this->db->query("INSERT INTO websites (user_id, main_url, company_name) VALUES (?, 'https://brain-seo2.test', 'Brain Seo 2')", [self::OTHER_USER_ID]);
        $this->otherWid = (int) $this->db->getConnection()->lastInsertId();
    }

    protected function tearDown(): void
    {
        if ($this->db) $this->clean();
    }

    private function clean(): void
    {
        $in = [self::USER_ID, self::OTHER_USER_ID];
        $this->db->query('DELETE FROM seo_expert_sites WHERE user_id IN (?, ?)', $in);
        $this->db->query('DELETE FROM websites WHERE user_id IN (?, ?)', $in);
    }

    private function svc(bool $confirmed, bool $worker = true): BrainSeoReadiness
    {
        return new BrainSeoReadiness($this->db, fn () => $worker, fn () => $confirmed ? ['facts' => ['business_name' => 'X'], 'needs_reconfirmation' => false] : null, fn () => ['cycles' => 2, 'pages' => 300]);
    }

    private function site(string $status, array $policy): void
    {
        $this->db->query("INSERT INTO seo_expert_sites (website_id, user_id, brief_json, policy_json, status, budget_month, created_at, updated_at) VALUES (?, ?, '{}', ?, ?, ?, UTC_TIMESTAMP(), UTC_TIMESTAMP())",
            [$this->wid, self::USER_ID, json_encode($policy), $status, gmdate('Y-m')]);
    }

    public function testNextStepFollowsTheOrder(): void
    {
        $r = $this->svc(false)->check(self::USER_ID, $this->wid);
        $this->assertSame('profile', $r['next_step']);
        $this->assertSame('/business-hub', $r['review_url']);

        $r = $this->svc(true)->check(self::USER_ID, $this->wid);
        $this->assertSame('configure', $r['next_step']);
        $this->assertSame(2, $r['plan_cycles_per_month']);
        $this->assertSame(300, $r['plan_pages_per_check']);

        $this->site('draft', ['autopilot' => true]);
        $this->assertSame('activate', $this->svc(true)->check(self::USER_ID, $this->wid)['next_step']);

        $this->db->query("UPDATE seo_expert_sites SET status = 'active' WHERE website_id = ?", [$this->wid]);
        $r = $this->svc(true)->check(self::USER_ID, $this->wid);
        $this->assertSame('on', $r['next_step']);
        $this->assertTrue($r['autopilot_on']);
    }

    public function testActiveWithoutAutopilotFlagIsNotOn(): void
    {
        $this->site('active', ['autopilot' => false]);
        $this->assertFalse($this->svc(true)->check(self::USER_ID, $this->wid)['autopilot_on']);
    }

    public function testReadOnlyAndMappedToTheDecision(): void
    {
        $this->assertSame('seo_readiness', BrainActions::forDecision('seo_autopilot'));
        $before = (int) $this->db->query('SELECT COUNT(*) AS c FROM seo_expert_sites')[0]['c'];
        $this->svc(true)->check(self::USER_ID, $this->wid);
        $this->assertSame($before, (int) $this->db->query('SELECT COUNT(*) AS c FROM seo_expert_sites')[0]['c']);
        $this->expectException(InvalidArgumentException::class);
        (new BrainActions($this->db))->run(self::USER_ID, 'seo_readiness', 3, $this->wid, 'seo_autopilot');
    }

    public function testAnotherCompanysSiteIsRefused(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->svc(true)->check(self::USER_ID, $this->otherWid);
    }
}
