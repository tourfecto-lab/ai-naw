<?php

use PHPUnit\Framework\TestCase;

/** Platform cost guard: ledger never throws, hard cap blocks (and charges nobody), alerts fire once per threshold, kill switch, projection. */
class CostGuardTest extends TestCase
{
    private const NOW = '2031-03-10 12:00:00';
    private array $mails = [];
    private SystemSettingsService $settings;

    protected function setUp(): void
    {
        $this->settings = new SystemSettingsService();
        CostLedger::resetState();
        CostLedger::setNow(strtotime(self::NOW . ' UTC'));
        $this->wipe();
        $this->mails = [];
        CostGuard::$mailSender = function (array $to, string $subject, string $html): bool {
            $this->mails[] = $subject;
            return true;
        };
        CostGuard::$notifyInApp = false;
        CostGuard::resetCache();
    }

    protected function tearDown(): void
    {
        $this->wipe();
        CostGuard::$mailSender = null;
        CostGuard::$notifyInApp = true;
        CostLedger::resetState();
    }

    private function wipe(): void
    {
        $pdo = Database::getInstance()->getConnection();
        CostLedger::tablesReady();
        foreach (['cost_ledger', 'cost_monthly', 'cost_guard_events'] as $t) {
            try {
                $pdo->exec("DELETE FROM $t WHERE " . ($t === 'cost_monthly' || $t === 'cost_guard_events' || $t === 'cost_ledger' ? "month = '2031-03' OR month = '2031-04'" : '1=0'));
            } catch (Throwable $e) {
            }
        }
        $pdo->exec("DELETE FROM system_settings WHERE setting_key LIKE 'cost\\_%'");
        CostGuard::resetCache();
    }

    public function testRecordNeverThrowsEvenOnGarbage(): void
    {
        $this->assertFalse(CostLedger::record('', 'x', 1.0));
        $this->assertTrue(CostLedger::record('Gemini!!', "bad feature \0 ✓", NAN, INF, -5, ['a' => str_repeat('x', 900)]));
        $this->assertTrue(CostLedger::record('gemini', 'ok', -3.0));
        $this->assertEquals(0.0, CostLedger::monthSpend('gemini'), 'NaN/negative costs count as zero');
    }

    public function testRecordWorksBeforeTheMigrationUsingSettingsFallback(): void
    {
        CostLedger::forceFallback(true);
        $this->assertTrue(CostLedger::record('gemini', 'chat', 1.25));
        $this->assertTrue(CostLedger::record('gemini', 'chat', 0.75));
        $this->assertEqualsWithDelta(2.0, CostLedger::monthSpend('gemini'), 1e-9);
        $this->assertEqualsWithDelta(2.0, CostLedger::monthTotal(), 1e-9);
        // الحارس شغال على الاحتياطي
        $this->settings->set('cost_budget_gemini', '2');
        CostGuard::resetCache();
        $this->assertFalse(CostGuard::allow('gemini', 0.01));
        CostLedger::forceFallback(false);
    }

    public function testCapReachedBlocksFurtherCallsAndGivesArabicReason(): void
    {
        $this->settings->set('cost_budget_google_places', '1');
        CostGuard::resetCache();
        $this->assertTrue(CostGuard::allow('google_places', 0.035));
        CostLedger::record('google_places', 'places', 0.99);
        $this->assertFalse(CostGuard::allow('google_places', 0.035), 'the next call would pass the cap');
        $this->assertStringContainsString('الشهري', (string) CostGuard::lastReason());
        $this->assertStringContainsString('محسبناش عليك', (string) CostGuard::lastReason());
        // مزوّد تاني مش متأثر
        $this->assertTrue(CostGuard::allow('deepseek', 0.01));
        // الإيقاف اتسجّل في السجل مرة واحدة
        CostGuard::allow('google_places', 0.035);
        $stops = array_filter(CostGuard::events(), fn ($e) => $e['kind'] === 'auto_stop' && $e['provider'] === 'google_places');
        $this->assertCount(1, $stops);
        // أول الشهر الجاي بيفتح تاني
        CostLedger::setNow(strtotime('2031-04-01 00:05:00 UTC'));
        CostGuard::resetCache();
        $this->assertTrue(CostGuard::allow('google_places', 0.035));
    }

    public function testBlockedLlmCallDoesNotReachProviderOrLogUsage(): void
    {
        $this->settings->set('cost_budget_gemini', '1');
        CostLedger::record('gemini', 'seed', 1.0);
        CostGuard::resetCache();
        $client = new class extends GeminiClient {
            public int $http = 0;
            protected function httpPost(string $url, array $payload): array
            {
                $this->http++;
                return ['http_code' => 200, 'body' => '{}', 'error' => ''];
            }
        };
        $before = (int) (Database::getInstance()->getConnection()->query('SELECT COUNT(*) FROM api_usage_logs')->fetchColumn());
        $r = $client->generateContent('hello', ['user_id' => 1, 'govern' => true]);
        $this->assertFalse($r['success']);
        $this->assertSame('platform_budget', $r['error_kind']);
        $this->assertFalse($r['quota_charged']);
        $this->assertStringContainsString('محسبناش عليك', $r['error']);
        $this->assertSame(0, $client->http, 'no HTTP call to the provider');
        $after = (int) (Database::getInstance()->getConnection()->query('SELECT COUNT(*) FROM api_usage_logs')->fetchColumn());
        $this->assertSame($before, $after, 'nothing is logged as customer usage');
        $img = $client->generateImage('a hotel', '1:1', ['user_id' => 1]);
        $this->assertSame('platform_budget', $img['error_kind']);
        $this->assertSame(0, $client->http);
    }

    public function testAlertsFireOncePerThresholdPerMonth(): void
    {
        $this->settings->set('cost_budget_voice', '100');
        $this->settings->set('cost_budget_global', '100000');
        CostGuard::resetCache();
        CostLedger::record('voice', 'v', 40);   // 40%
        $this->assertCount(0, $this->mails);
        CostLedger::record('voice', 'v', 11);   // 51%
        $this->assertCount(1, $this->mails);
        CostLedger::record('voice', 'v', 1);    // still only 50
        $this->assertCount(1, $this->mails);
        CostLedger::record('voice', 'v', 30);   // 82%
        $this->assertCount(2, $this->mails);
        CostLedger::record('voice', 'v', 25);   // 107%
        $this->assertCount(3, $this->mails);
        CostLedger::record('voice', 'v', 10);   // nothing new
        // مرة تانية من "طلب جديد" (كاش فاضي): نفس العتبات ماتتبعتش تاني
        CostGuard::resetCache();
        CostLedger::record('voice', 'v', 1);
        $this->assertCount(3, $this->mails);
        $this->assertStringContainsString('100', implode(' ', $this->mails));
        // شهر جديد = تنبيهات جديدة
        CostLedger::setNow(strtotime('2031-04-02 10:00:00 UTC'));
        CostGuard::resetCache();
        CostLedger::record('voice', 'v', 60);
        $this->assertCount(4, $this->mails);
    }

    public function testGlobalBudgetStopsEveryProvider(): void
    {
        $this->settings->set('cost_budget_global', '10');
        CostGuard::resetCache();
        CostLedger::record('gemini', 'x', 6);
        CostLedger::record('openai', 'x', 3.9);
        $this->assertTrue(CostGuard::allow('deepseek', 0.05));
        $this->assertFalse(CostGuard::allow('deepseek', 0.5));
        $this->assertStringContainsString('الإجمالي', (string) CostGuard::lastReason());
    }

    public function testKillSwitchPausesAndResumesAndIsLogged(): void
    {
        $this->assertTrue(CostGuard::allow('dataforseo', 0.1));
        $this->assertTrue(CostGuard::setPaused('dataforseo', true, 1));
        $this->assertFalse(CostGuard::allow('dataforseo', 0.0));
        $this->assertStringContainsString('متوقفة مؤقتًا', (string) CostGuard::lastReason());
        $this->assertTrue(CostGuard::allow('gemini', 0.01), 'other providers keep working');
        $this->assertTrue(CostGuard::setPaused('dataforseo', false, 1));
        $this->assertTrue(CostGuard::allow('dataforseo', 0.1));
        $this->assertFalse(CostGuard::setPaused('not_a_provider', true));
        $kinds = array_column(CostGuard::events(), 'kind');
        $this->assertContains('manual_pause', $kinds);
        $this->assertContains('manual_resume', $kinds);
        // global kill switch
        CostGuard::setPaused('global', true, 1);
        $this->assertFalse(CostGuard::allow('gemini', 0.0));
        CostGuard::setPaused('global', false, 1);
    }

    public function testBudgetsValidationAndDefaults(): void
    {
        $this->assertSame(150.0, CostGuard::budget('gemini'));
        $this->assertSame(500.0, CostGuard::budget('global'));
        $this->assertNull(CostGuard::budget('something_new'));
        $saved = CostGuard::saveBudgets(['gemini' => 40, 'openai' => -5, 'bogus' => 10, 'global' => 'abc', 'voice' => '12.5']);
        $this->assertEqualsCanonicalizing(['gemini', 'voice'], $saved);
        $this->assertSame(40.0, CostGuard::budget('gemini'));
        $this->assertSame(12.5, CostGuard::budget('voice'));
        $this->assertSame(100.0, CostGuard::budget('openai'), 'invalid value keeps the default');
    }

    public function testProjectionMath(): void
    {
        // 10 days at $3/day in a 30-day month -> 30 + 3*20
        $daily = [];
        for ($d = 1; $d <= 10; $d++) {
            $daily['2031-03-' . str_pad((string) $d, 2, '0', STR_PAD_LEFT)] = 3.0;
        }
        $this->assertSame(90.0, CostReport::project(30.0, $daily, 10, 31 - 1));
        // trend is the last 7 days, not the month average
        $daily2 = $daily;
        for ($d = 4; $d <= 10; $d++) {
            $daily2['2031-03-' . str_pad((string) $d, 2, '0', STR_PAD_LEFT)] = 10.0;
        }
        $this->assertSame(round(79.0 + 10.0 * 20, 2), CostReport::project(79.0, $daily2, 10, 30));
        // last day: nothing left to project
        $this->assertSame(55.5, CostReport::project(55.5, $daily, 30, 30));
        // empty month
        $this->assertSame(0.0, CostReport::project(0.0, [], 1, 30));
        $line = CostReport::trendLine(30, 90, 50);
        $this->assertStringContainsString('90.00', $line);
        $this->assertStringContainsString('هيوقف', $line);
    }

    public function testRatiosAndOverview(): void
    {
        $r = CostReport::ratios(10.0, 100, 50, 0, null);
        $this->assertSame(0.1, $r['per_lead']);
        $this->assertSame(0.2, $r['per_message']);
        $this->assertNull($r['per_reply'], 'no replies -> unknown, not a division by zero');
        $this->assertNull($r['per_signup']);
        CostLedger::record('gemini', 'platform_outreach', 2.0, 10, null);
        CostLedger::record('google_places', 'outreach_discovery', 1.0, 1);
        CostLedger::record('gemini', 'chat', 1.5, 1, 7);
        $o = (new CostReport())->overview('2031-03');
        $this->assertEqualsWithDelta(4.5, $o['total'], 1e-9);
        $this->assertSame(7, $o['top_tenants'][0]['tenant_id']);
        $this->assertArrayHasKey('2031-03-10', $o['daily']);
        $v = (new CostReport())->valueCheck('2031-03');
        $byKey = array_column($v['groups'], null, 'key');
        $this->assertEqualsWithDelta(1.0, $byKey['discovery']['cost'], 1e-9);
        $this->assertEqualsWithDelta(2.0, $byKey['outreach_ai']['cost'], 1e-9);
        $this->assertEqualsWithDelta(3.0, $v['total_cost'], 1e-9);
    }

    public function testSummaryLineAndHealthSection(): void
    {
        CostLedger::record('gemini', 'x', 3);
        CostGuard::setPaused('kimi', true, 1);
        $line = CostReport::summaryLine();
        $this->assertStringContainsString('تكلفة المنصة', (string) $line);
        $this->assertStringContainsString('Kimi', (string) $line);
        $sec = (new PlatformHealthService())->platformCost();
        $this->assertSame('platform_cost', $sec['checks'][0]['key']);
        $this->assertSame('warn', $sec['checks'][0]['status']);
    }
}
