<?php

use PHPUnit\Framework\TestCase;

/** متابعة الترتيب (حد الباقة + الميزانية)، اختبار ظهور AI الشهري، واقتراحات الروابط الداخلية. كله بمزودين وهميين: مفيش HTTP ولا AI حقيقي. */
final class SeoGrowthTest extends TestCase
{
    private const USER = 999981;
    private const PLAN = 999981;
    private Database $db;
    private PDO $pdo;
    private int $website;
    private int $market;
    private string $budget = '';

    protected function setUp(): void
    {
        $this->db = Database::getInstance();
        $this->pdo = $this->db->getConnection();
        $this->assertSame(TOURFECTO_TEST_DB, (string) $this->pdo->query('SELECT DATABASE()')->fetchColumn());
        SeoDataSchema::ensureSchema($this->db);
        AiVisibilitySchema::ensureSchema($this->db);
        SeoGrowthSchema::ensureSchema($this->db);
        $this->clean();
        $this->budget = (string) (new SystemSettingsService())->get('geo_monthly_budget_usd', '');
        (new SystemSettingsService())->set('geo_monthly_budget_usd', '10000');
        $this->pdo->exec("INSERT INTO users(id,email,password,company_name,created_at) VALUES (" . self::USER . ",'seo-growth@tourfecto.test','x','Nile Gems',NOW())");
        $this->pdo->exec("INSERT INTO websites(user_id,main_url,company_name,brand_name) VALUES (" . self::USER . ",'https://nilegems.example','Nile Gems','Nile Gems')");
        $this->website = (int) $this->pdo->lastInsertId();
        if (WebsiteSchema::has('is_connected')) $this->pdo->exec('UPDATE websites SET is_connected=1 WHERE id=' . $this->website);
        $this->pdo->exec("DELETE FROM seo_markets WHERE website_id={$this->website}"); // leftovers of other tests that reused this id
        $this->pdo->exec("INSERT INTO seo_markets(website_id,location_code,language_code,label,is_primary) VALUES ({$this->website},2840,'en','US English',1)");
        $this->market = (int) $this->pdo->lastInsertId();
        $this->plan('{"ai_visibility":10,"seo_rank_keywords":2,"seo_rank_frequency":"daily"}');
    }

    protected function tearDown(): void
    {
        if (!isset($this->pdo)) return;
        $this->clean();
        (new SystemSettingsService())->set('geo_monthly_budget_usd', $this->budget);
    }

    private function plan(string $featuresJson): void
    {
        $this->pdo->exec('DELETE FROM subscriptions WHERE user_id=' . self::USER);
        $this->pdo->exec('DELETE FROM subscription_plans WHERE id=' . self::PLAN);
        $s = $this->pdo->prepare("INSERT INTO subscription_plans(id,plan_code,name,price,currency,billing_cycle,ai_analysis_limit,ai_message_limit,review_auto_reply_limit,features_json,is_active,sort_order)
            VALUES (" . self::PLAN . ",'zz-seo-growth_monthly','Seo growth',10,'USD','monthly',0,0,0,?,1,999)");
        $s->execute([$featuresJson]);
        $this->pdo->exec("INSERT INTO subscriptions(user_id,plan_id,status,price,currency,current_period_start,current_period_end,start_date,expiry_date)
            VALUES (" . self::USER . ',' . self::PLAN . ",'active',10,'USD',DATE_SUB(NOW(),INTERVAL 1 DAY),DATE_ADD(NOW(),INTERVAL 30 DAY),DATE_SUB(NOW(),INTERVAL 1 DAY),DATE_ADD(NOW(),INTERVAL 30 DAY))");
    }

    private function clean(): void
    {
        $ids = '(SELECT id FROM websites WHERE user_id=' . self::USER . ')';
        foreach (['seo_rank_check_log', 'seo_ai_answer_checks', 'seo_link_suggestions', 'seo_rank_tracking_history', 'tracked_keywords', 'seo_crawl_pages', 'plan_usage_events', 'subscriptions', 'competitors'] as $table) {
            try { $this->pdo->exec("DELETE FROM $table WHERE user_id=" . self::USER); } catch (Throwable $e) { /* table may be absent in minimal schemas */ }
        }
        $this->pdo->exec("DELETE FROM dataforseo_calls WHERE website_id IN $ids");
        $this->pdo->exec("DELETE FROM seo_markets WHERE website_id IN $ids");
        $this->pdo->exec('DELETE FROM websites WHERE user_id=' . self::USER);
        $this->pdo->exec('DELETE FROM subscription_plans WHERE id=' . self::PLAN);
        $this->pdo->exec('DELETE FROM users WHERE id=' . self::USER);
    }

    private function keywords(array $words): void
    {
        $s = $this->pdo->prepare('INSERT INTO tracked_keywords(website_id,user_id,market_id,keyword) VALUES (?,?,?,?)');
        foreach ($words as $w) $s->execute([$this->website, self::USER, $this->market, $w]);
    }

    private function fakeSource(array &$seen): KeywordRankingSourceInterface
    {
        return new class($seen) implements KeywordRankingSourceInterface {
            public function __construct(private array &$seen) {}
            public function isConfigured(): bool { return true; }
            public function sourceName(): string { return 'fake'; }
            public function check(string $domain, array $keywords): array
            {
                $r = [];
                foreach ($keywords as $k) { $this->seen[] = $k; $r[] = ['keyword' => $k, 'position' => 7, 'url' => 'https://nilegems.example/x']; }
                return ['available' => true, 'reason' => null, 'rankings' => $r];
            }
        };
    }

    private function client(float $budget): DataForSeoClient
    {
        return new DataForSeoClient(['enabled' => '1', 'login' => 'x', 'password' => 'y', 'monthly_budget_usd' => $budget]);
    }

    // ---------- Rank tracker ----------

    public function testReportComputesWeeklyChangeAndMovers(): void
    {
        $now = time();
        $at = fn(int $daysAgo) => gmdate('Y-m-d H:i:s', $now - $daysAgo * 86400);
        $kw = [['keyword' => 'luxor tour', 'market_id' => 1, 'last_checked_at' => null], ['keyword' => 'cairo tour', 'market_id' => 1, 'last_checked_at' => null], ['keyword' => 'new one', 'market_id' => 1, 'last_checked_at' => null], ['keyword' => 'unmeasured', 'market_id' => 1, 'last_checked_at' => null]];
        $h = [
            ['keyword' => 'luxor tour', 'market_id' => 1, 'position' => 20, 'checked_at' => $at(8)], ['keyword' => 'luxor tour', 'market_id' => 1, 'position' => 9, 'checked_at' => $at(0)],
            ['keyword' => 'cairo tour', 'market_id' => 1, 'position' => 3, 'checked_at' => $at(8)], ['keyword' => 'cairo tour', 'market_id' => 1, 'position' => 11, 'checked_at' => $at(0)],
            ['keyword' => 'new one', 'market_id' => 1, 'position' => 5, 'checked_at' => $at(1)],
        ];
        $r = RankTrackerReport::compute($kw, $h);
        $by = array_column($r['keywords'], null, 'keyword');
        $this->assertSame(11, $by['luxor tour']['change']);
        $this->assertSame('up', $by['luxor tour']['state']);
        $this->assertSame(-8, $by['cairo tour']['change']);
        $this->assertSame('new', $by['new one']['state']);
        $this->assertNull($by['new one']['change']);
        $this->assertSame('not_measured', $by['unmeasured']['state']);
        $this->assertSame('luxor tour', $r['best_movers'][0]['keyword']);
        $this->assertSame('cairo tour', $r['worst_movers'][0]['keyword']);
        $this->assertSame(3, $r['measured']);
    }

    public function testPlanLimitsComeFromFeaturesAndFallBackToDefaults(): void
    {
        $p = RankTrackerPlan::forUser(self::USER, $this->db);
        $this->assertSame(2, $p['keywords']);
        $this->assertSame('daily', $p['frequency']);
        $this->plan('{"ai_visibility":10}');
        $p = RankTrackerPlan::forUser(self::USER, $this->db);
        $this->assertSame(RankTrackerPlan::FALLBACK['keywords'], $p['keywords']);
        $this->assertSame('weekly', $p['frequency']);
        $this->keywords(['a one', 'b two']);
        $this->assertSame(RankTrackerPlan::FALLBACK['keywords'] - 2, RankTrackerPlan::remaining($this->db, self::USER, $this->website));
    }

    public function testRunnerSkipsAndRecordsBudgetExhaustedWithoutAnyPaidCall(): void
    {
        $this->keywords(['luxor day tour']);
        $seen = [];
        $runner = new RankTrackerRunner($this->db, $this->fakeSource($seen), $this->client(0.05));
        $this->assertSame('budget_exhausted', $runner->runSite($this->website, self::USER)['status']);
        $this->assertSame('budget_exhausted', $runner->runSite($this->website, self::USER)['status']);
        $this->assertSame([], $seen, 'no rank request may be made when the budget is exhausted');
        $this->assertSame(1, (int) $this->pdo->query("SELECT COUNT(*) FROM seo_rank_check_log WHERE website_id={$this->website} AND status='budget_exhausted'")->fetchColumn(), 'one row per site per day');
        $this->assertSame(0, (int) $this->pdo->query("SELECT COUNT(*) FROM seo_rank_tracking_history WHERE website_id={$this->website}")->fetchColumn());
        $rep = RankTrackerReport::forSite($this->db, self::USER, $this->website);
        $this->assertTrue($rep['budget_notice']);
    }

    public function testRunnerChecksOnlyKeywordsAllowedByPlanAndStoresHistory(): void
    {
        $this->keywords(['kw one', 'kw two', 'kw three', 'kw four']);
        $seen = [];
        $runner = new RankTrackerRunner($this->db, $this->fakeSource($seen), $this->client(50));
        $res = $runner->runSite($this->website, self::USER);
        $this->assertSame('ok', $res['status']);
        sort($seen);
        $this->assertSame(['kw one', 'kw two'], $seen, 'plan allows 2 keywords: the rest must not be checked');
        $this->assertSame(2, (int) $this->pdo->query("SELECT COUNT(*) FROM seo_rank_tracking_history WHERE website_id={$this->website}")->fetchColumn());
        $this->assertSame(1, (int) $this->pdo->query("SELECT COUNT(*) FROM seo_rank_check_log WHERE website_id={$this->website} AND status='plan_limit'")->fetchColumn());
        $this->assertStringContainsString('ok=', RankTrackerRunner::healthLine($this->db));
    }

    public function testScheduledTrackingIncludesSitesWithoutTheConnector(): void
    {
        if (WebsiteSchema::has('is_connected')) $this->pdo->exec('UPDATE websites SET is_connected=0 WHERE id=' . $this->website);
        $this->keywords(['aswan felucca']);
        $seen = [];
        $due = array_map('intval', array_column((new RankTrackingService($this->fakeSource($seen)))->dueWebsites($this->db, 200), 'id'));
        $this->assertContains($this->website, $due, 'Ranks come from Google, not from the site: no connector needed');
    }

    public function testBudgetExhaustedSiteWaitsForTomorrowAndNeverAttemptedSitesComeFirst(): void
    {
        $this->keywords(['luxor balloon']);
        $this->pdo->exec("INSERT INTO websites(user_id,main_url,company_name,brand_name) VALUES (" . self::USER . ",'https://second-gems.example','Second','Second')");
        $second = (int) $this->pdo->lastInsertId();
        $this->pdo->prepare('INSERT INTO tracked_keywords(website_id,user_id,market_id,keyword) VALUES (?,?,?,?)')->execute([$second, self::USER, $this->market, 'cairo night tour']);
        $seen = [];
        $service = new RankTrackingService($this->fakeSource($seen));
        $ids = fn () => array_map('intval', array_column($service->dueWebsites($this->db, 200), 'id'));

        // Attempted yesterday (any status) goes behind a site that was never attempted
        $this->pdo->exec("INSERT INTO seo_rank_check_log(website_id,user_id,run_date,status,keywords_checked,created_at) VALUES ({$this->website}," . self::USER . ",DATE_SUB(UTC_DATE(),INTERVAL 1 DAY),'ok',1,DATE_SUB(UTC_TIMESTAMP(),INTERVAL 1 DAY))");
        $order = $ids();
        $this->assertLessThan(array_search($this->website, $order, true), array_search($second, $order, true));

        $runner = new RankTrackerRunner($this->db, $this->fakeSource($seen), $this->client(0.05));
        $this->assertSame('budget_exhausted', $runner->runSite($second, self::USER)['status']);
        $this->assertNotContains($second, $ids(), 'No second attempt today once the budget said no');
        $this->assertContains($this->website, $ids());

        $this->pdo->exec("UPDATE seo_rank_check_log SET run_date=DATE_SUB(UTC_DATE(),INTERVAL 1 DAY), created_at=DATE_SUB(UTC_TIMESTAMP(),INTERVAL 1 DAY) WHERE website_id={$second}");
        $this->assertContains($second, $ids(), 'Tried again the next day');
    }

    public function testWeeklyPlanDoesNotRecheckWithinAWeek(): void
    {
        $this->plan('{"seo_rank_keywords":5,"seo_rank_frequency":"weekly"}');
        $this->keywords(['kw one']);
        if (!WebsiteSchema::has('last_rank_tracked_at')) $this->markTestSkipped('websites.last_rank_tracked_at missing');
        $this->pdo->exec('UPDATE websites SET last_rank_tracked_at=UTC_TIMESTAMP() WHERE id=' . $this->website);
        $seen = [];
        $runner = new RankTrackerRunner($this->db, $this->fakeSource($seen), $this->client(50));
        $this->assertSame('not_due', $runner->runSite($this->website, self::USER)['status']);
        $this->assertSame([], $seen);
    }

    // ---------- AI answers ----------

    private function provider(array &$asked, bool $mention = true, bool $available = true): AiVisibilityProvider
    {
        return new class($asked, $mention, $available) extends AiVisibilityProvider {
            public function __construct(private array &$asked, private bool $mention, private bool $available) { $this->config = []; }
            public function name(): string { return 'openai'; }
            public function model(): string { return 'fake'; }
            protected function request(string $question, array $market): array { return ['', [], []]; }
            public function parse(array $response): array { return []; }
            public function configured(): bool { return true; }
            public function ask(string $question, array $market): array
            {
                $this->asked[] = $question;
                if (!$this->available) return ['available' => false, 'reason' => 'provider_request_failed', 'cost' => null];
                return ['available' => true, 'answer' => $this->mention ? 'Try Nile Gems or Rival Co for this.' : 'Try Rival Co for this.', 'cited_urls' => $this->mention ? ['https://nilegems.example/luxor'] : ['https://rival.example/'], 'cost' => 0.02, 'model' => 'fake'];
            }
        };
    }

    private function fakeEvidence(): object
    {
        return new class { public function resolveCitations(array $urls): array { return [$urls, true]; } };
    }

    public function testMonthlyAiCheckRecordsMentionOnceAndSummarisesPlainly(): void
    {
        $this->keywords(['Luxor day tour', 'Nile Gems special', 'Aswan felucca']);
        $this->pdo->exec("INSERT INTO competitors(website_id,user_id,competitor_name,competitor_domain,is_active) VALUES ({$this->website}," . self::USER . ",'Rival Co','rival.example',1)");
        $asked = [];
        $svc = new AiAnswerMonthlyCheck($this->db, [$this->provider($asked)], $this->fakeEvidence());
        $r = $svc->run(self::USER, $this->website);
        $this->assertSame('measured_sample', $r['state']);
        $this->assertSame(2, $r['checked'], 'brand-named topic is excluded, two real topics remain');
        foreach ($asked as $q) $this->assertStringNotContainsStringIgnoringCase('Nile Gems', $q);
        $again = $svc->run(self::USER, $this->website);
        $this->assertSame(2, count($asked), 'same month: no second paid call');
        $this->assertSame(0, $again['checked']);
        $sum = AiAnswerMonthlyCheck::summary($this->db, self::USER, $this->website);
        $this->assertSame(2, $sum['answers']);
        $this->assertSame(2, $sum['mentioned']);
        $this->assertSame(2, $sum['cited']);
        $this->assertStringContainsString('ظهر في 2 من 2', $sum['summary_ar']);
        $this->assertSame(['Rival Co'], $sum['questions'][0]['results'][0]['competitors']);
        $this->assertSame(2, (int) $this->pdo->query("SELECT COUNT(*) FROM plan_usage_events WHERE user_id=" . self::USER . " AND feature='ai_visibility'")->fetchColumn());
    }

    public function testMonthlyAiCheckNotMentionedIsReportedHonestly(): void
    {
        $this->keywords(['Luxor day tour']);
        $asked = [];
        (new AiAnswerMonthlyCheck($this->db, [$this->provider($asked, false)], $this->fakeEvidence()))->run(self::USER, $this->website);
        $sum = AiAnswerMonthlyCheck::summary($this->db, self::USER, $this->website);
        $this->assertSame(0, $sum['mentioned']);
        $this->assertStringContainsString('ماظهرش', $sum['summary_ar']);
        $this->assertStringContainsString('مش تقييم نهائي', $sum['summary_ar']);
    }

    public function testMonthlyAiCheckStopsAtBudgetCapAndResumesWhenRaised(): void
    {
        $this->keywords(['Luxor day tour']);
        (new SystemSettingsService())->set('geo_monthly_budget_usd', '0.01');
        $asked = [];
        $svc = new AiAnswerMonthlyCheck($this->db, [$this->provider($asked)], $this->fakeEvidence());
        $r = $svc->run(self::USER, $this->website);
        $this->assertSame('budget_exhausted', $r['state']);
        $this->assertSame([], $asked, 'budget gate comes before any provider call');
        $this->assertSame(0, (int) $this->pdo->query("SELECT COUNT(*) FROM plan_usage_events WHERE user_id=" . self::USER)->fetchColumn(), 'no plan usage consumed');
        $this->assertStringContainsString('ميزانية', AiAnswerMonthlyCheck::summary($this->db, self::USER, $this->website)['summary_ar']);
        (new SystemSettingsService())->set('geo_monthly_budget_usd', '10000');
        $this->assertSame('measured_sample', $svc->run(self::USER, $this->website)['state']);
    }

    public function testMonthlyAiCheckNeverChargesWalletWhenPlanQuotaIsGone(): void
    {
        $this->plan('{"ai_visibility":0}');
        $this->keywords(['Luxor day tour']);
        $asked = [];
        $r = (new AiAnswerMonthlyCheck($this->db, [$this->provider($asked)], $this->fakeEvidence()))->run(self::USER, $this->website);
        $this->assertSame('quota_reached', $r['state']);
        $this->assertSame([], $asked);
    }

    public function testFailedProviderReleasesPlanUsage(): void
    {
        $this->keywords(['Luxor day tour']);
        $asked = [];
        $r = (new AiAnswerMonthlyCheck($this->db, [$this->provider($asked, true, false)], $this->fakeEvidence()))->run(self::USER, $this->website);
        $this->assertSame('unavailable', $r['state']);
        $this->assertSame(0, (int) $this->pdo->query("SELECT COUNT(*) FROM plan_usage_events WHERE user_id=" . self::USER)->fetchColumn());
    }

    public function testNoProviderOrNoTopicsMeansNotMeasured(): void
    {
        $this->assertSame('no_provider_configured', (new AiAnswerMonthlyCheck($this->db, [], $this->fakeEvidence()))->run(self::USER, $this->website)['reason']);
        $asked = [];
        $this->assertSame('no_topics', (new AiAnswerMonthlyCheck($this->db, [$this->provider($asked)], $this->fakeEvidence()))->run(self::USER, $this->website)['reason']);
        $this->assertSame('not_measured', AiAnswerMonthlyCheck::summary($this->db, self::USER, $this->website)['state']);
    }

    // ---------- Internal links ----------

    private function pages(): array
    {
        return [
            ['url' => 'https://nilegems.example/blog/luxor-temples-guide', 'title' => 'Luxor temples guide | Nile Gems', 'h1_text' => 'Luxor temples guide'],
            ['url' => 'https://nilegems.example/blog/packing-for-egypt', 'title' => 'Packing list for Egypt', 'h1_text' => 'Packing list'],
            ['url' => 'https://nilegems.example/tours/luxor-temples-day-tour', 'title' => 'Luxor temples day tour - Nile Gems', 'h1_text' => 'Luxor temples day tour'],
            ['url' => 'https://nilegems.example/tours/aswan-felucca-sunset', 'title' => 'Aswan felucca sunset', 'h1_text' => 'Aswan felucca sunset'],
            ['url' => 'https://nilegems.example/contact', 'title' => 'Contact', 'h1_text' => 'Contact'],
        ];
    }

    public function testLinkMatchingSuggestsRelatedArticleAndTripOnly(): void
    {
        $s = InternalLinkSuggester::match($this->pages());
        $this->assertNotEmpty($s);
        $pairs = array_map(fn($x) => $x['from_url'] . ' > ' . $x['to_url'], $s);
        $this->assertContains('https://nilegems.example/blog/luxor-temples-guide > https://nilegems.example/tours/luxor-temples-day-tour', $pairs);
        foreach ($s as $x) $this->assertStringNotContainsString('packing-for-egypt', $x['from_url'] . $x['to_url'], 'unrelated article must not be suggested');
        $this->assertSame([], InternalLinkSuggester::match([$this->pages()[2]]), 'trips only: nothing to link');
    }

    public function testLinkSuggestionsArePersistedAndDismissible(): void
    {
        $s = $this->pdo->prepare("INSERT INTO seo_crawl_pages(website_id,user_id,crawl_id,url,status_code,depth,title,h1_text,checked_at) VALUES (?,?,'c1',?,200,1,?,?,NOW())");
        foreach ($this->pages() as $p) $s->execute([$this->website, self::USER, $p['url'], $p['title'], $p['h1_text']]);
        $list = InternalLinkSuggester::forSite($this->db, self::USER, $this->website);
        $this->assertNotEmpty($list);
        $this->assertTrue(InternalLinkSuggester::setStatus($this->db, self::USER, $this->website, $list[0]['id'], 'dismissed'));
        $this->assertFalse(InternalLinkSuggester::setStatus($this->db, self::USER + 1, $this->website, $list[0]['id'], 'done'), 'other tenants cannot change it');
        $after = InternalLinkSuggester::forSite($this->db, self::USER, $this->website);
        $this->assertNotContains($list[0]['id'], array_column($after, 'id'));
        $this->assertSame([], InternalLinkSuggester::forSite($this->db, self::USER + 5, $this->website + 99999));
    }
}
