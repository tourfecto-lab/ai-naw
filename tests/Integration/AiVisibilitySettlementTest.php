<?php

use PHPUnit\Framework\TestCase;

/** Real database regressions: customer charges settle once and provider failures stay isolated. */
final class AiVisibilitySettlementTest extends TestCase
{
    private const USER = 999965;
    private const PLAN = 999965;
    private Database $db;
    private PDO $pdo;
    private int $website;
    private int $market;
    private array $set;
    private array $price = [];
    private string $budget = '';

    protected function setUp(): void
    {
        $this->db = Database::getInstance();
        $this->pdo = $this->db->getConnection();
        $this->assertSame(TOURFECTO_TEST_DB, (string) $this->pdo->query('SELECT DATABASE()')->fetchColumn());
        AiVisibilitySchema::ensureSchema($this->db);
        SeoDataSchema::ensureSchema($this->db);
        $this->clean();
        $this->price = $this->pdo->query("SELECT * FROM pay_per_use_pricing WHERE feature_key='ai_visibility'")->fetch(PDO::FETCH_ASSOC) ?: [];
        $this->pdo->exec("UPDATE pay_per_use_pricing SET price=0.15,currency='USD',is_active=1 WHERE feature_key='ai_visibility'");
        $this->budget = (string) (new SystemSettingsService())->get('geo_monthly_budget_usd', '');
        (new SystemSettingsService())->set('geo_monthly_budget_usd', '10000');
        $this->pdo->exec("INSERT INTO users(id,email,password,company_name,created_at) VALUES (" . self::USER . ",'geo-settlement@tourfecto.test','x','Unique Tours',NOW())");
        $this->pdo->exec("INSERT INTO websites(user_id,main_url,company_name,brand_name) VALUES (" . self::USER . ",'https://unique.example','Unique Tours','Unique Tours')");
        $this->website = (int) $this->pdo->lastInsertId();
        $this->pdo->exec("INSERT INTO subscription_plans(id,plan_code,name,price,currency,billing_cycle,ai_analysis_limit,ai_message_limit,review_auto_reply_limit,features_json,is_active,sort_order)
            VALUES (" . self::PLAN . ",'zz-geo-settlement_monthly','Geo settlement',10,'USD','monthly',0,0,0,'{\"ai_visibility\":10,\"seo_markets\":1}',1,999)");
        $this->pdo->exec("INSERT INTO subscriptions(user_id,plan_id,status,price,currency,current_period_start,current_period_end,start_date,expiry_date)
            VALUES (" . self::USER . ',' . self::PLAN . ",'active',10,'USD',DATE_SUB(NOW(),INTERVAL 1 DAY),DATE_ADD(NOW(),INTERVAL 30 DAY),DATE_SUB(NOW(),INTERVAL 1 DAY),DATE_ADD(NOW(),INTERVAL 30 DAY))");
        // الـ bootstrap بيعيد AUTO_INCREMENT للمواقع، فالـ id الجديد ممكن يطابق موقع قديم سابه اختبار تاني بصف seo_markets يتيم (مفتاح market فريد)
        $this->pdo->exec('DELETE FROM seo_markets WHERE website_id=' . $this->website);
        $this->pdo->exec("INSERT INTO seo_markets(website_id,location_code,language_code,label,is_primary) VALUES ({$this->website},2840,'en','US English',1)");
        $this->market = (int) $this->pdo->lastInsertId();
        $facts = json_encode(['business_name' => 'Unique Tours', 'source_site_url' => 'https://unique.example'], JSON_THROW_ON_ERROR);
        $s = $this->pdo->prepare('INSERT INTO business_hub_profiles(website_id,user_id,version,facts_json,confirmed_at,created_at,updated_at) VALUES (?,?,1,?,NOW(),NOW(),NOW())');
        $s->execute([$this->website, self::USER, $facts]);
        $questions = array_map(static fn ($i) => "What should I compare before booking excursion number $i?", range(1, 10));
        $s = $this->pdo->prepare('INSERT INTO seo_ai_prompt_sets(website_id,user_id,market_id,version,profile_version,facts_hash,questions_json,approved_at,created_at,updated_at) VALUES (?,?,?,1,1,?,?,NOW(),NOW(),NOW())');
        $s->execute([$this->website, self::USER, $this->market, hash('sha256', $facts), json_encode($questions)]);
        $this->set = (new AiVisibilityService($this->db))->set(self::USER, $this->website, $this->market);
    }

    protected function tearDown(): void
    {
        if (!isset($this->pdo)) return;
        $this->clean();
        if ($this->price) {
            $s = $this->pdo->prepare("UPDATE pay_per_use_pricing SET price=?,currency=?,is_active=? WHERE feature_key='ai_visibility'");
            $s->execute([$this->price['price'], $this->price['currency'], $this->price['is_active']]);
        }
        (new SystemSettingsService())->set('geo_monthly_budget_usd', $this->budget);
    }

    private function clean(): void
    {
        foreach (['seo_ai_answers', 'seo_ai_calls', 'seo_ai_tasks', 'seo_ai_prompt_sets', 'seo_ai_entities', 'business_hub_profiles', 'seo_expert_sites', 'plan_usage_events', 'wallet_transactions', 'subscriptions'] as $table) {
            $this->pdo->exec("DELETE FROM $table WHERE user_id=" . self::USER);
        }
        $this->pdo->exec('DELETE FROM seo_markets WHERE website_id IN (SELECT id FROM websites WHERE user_id=' . self::USER . ')');
        $this->pdo->exec('DELETE FROM websites WHERE user_id=' . self::USER);
        $this->pdo->exec('DELETE FROM subscription_plans WHERE id=' . self::PLAN);
        $this->pdo->exec('DELETE FROM users WHERE id=' . self::USER);
    }

    private function reserve(string $question): int
    {
        $week = (new DateTimeImmutable('now', new DateTimeZone('UTC')))->modify('monday this week')->format('Y-m-d');
        $id = (new AiVisibilityLedger($this->db))->reserve($this->set, 'openai', $question, $week, 10000);
        $this->assertNotNull($id);
        return $id;
    }

    private function usage(): int
    {
        return (int) $this->pdo->query("SELECT COUNT(*) FROM plan_usage_events WHERE user_id=" . self::USER . " AND feature='ai_visibility'")->fetchColumn();
    }

    private function failCall(int $id): void
    {
        (new AiVisibilityLedger($this->db))->finish($id, ['available' => false, 'reason' => 'provider_request_failed', 'http' => 401, 'cost' => null], null, 10000);
    }

    private function succeedCall(int $id): void
    {
        $result = ['available' => true, 'answer' => 'Unique Tours provides excursions.', 'cited_urls' => [], 'model' => 'offline', 'cost' => 0.01];
        (new AiVisibilityLedger($this->db))->finish($id, $result, AiVisibilityDetector::analyze($result['answer'], [], ['name' => 'Unique Tours', 'domain' => 'unique.example'], []), 10000);
    }

    public function testFailedCallReleasesOnlyItsOwnPlanUsageAndCannotBeSettledTwice(): void
    {
        $failed = $this->reserve('First excursion comparison?');
        $success = $this->reserve('Second excursion comparison?');
        $this->assertSame(2, $this->usage());
        $this->failCall($failed);
        $this->assertSame(1, $this->usage());
        $this->failCall($failed);
        $this->succeedCall($failed);
        $this->assertSame(1, $this->usage());
        $this->succeedCall($success);
        $this->failCall($success);
        $this->assertSame(1, $this->usage(), 'A completed measurement remains charged after a late failed retry.');
        $this->assertSame(1, (int) $this->pdo->query('SELECT COUNT(*) FROM seo_ai_answers WHERE user_id=' . self::USER)->fetchColumn());
    }

    public function testRejectedWalletCallIsRefundedOnceAndDoesNotConsumeMonthlyAllowance(): void
    {
        $this->pdo->exec('DELETE FROM subscriptions WHERE user_id=' . self::USER);
        $this->pdo->exec("INSERT INTO wallet_transactions(user_id,type,amount,currency,status,reference_note,approved_at) VALUES (" . self::USER . ",'deposit',10,'USD','completed','fixture',NOW())");
        $s = $this->pdo->prepare("INSERT INTO seo_expert_sites(website_id,user_id,brief_json,policy_json,status,budget_month,created_at,updated_at) VALUES (?,?,'{}','{\"max_ai_wallet_monthly\":0.15}','active',?,NOW(),NOW())");
        $s->execute([$this->website, self::USER, gmdate('Y-m')]);
        $failed = $this->reserve('First paid excursion comparison?');
        $this->assertEqualsWithDelta(9.85, (new WalletService())->getBalance(self::USER), 0.001);
        $this->failCall($failed);
        $this->failCall($failed);
        $this->assertSame(10.0, (new WalletService())->getBalance(self::USER));
        $this->assertSame(1, (int) $this->pdo->query("SELECT COUNT(*) FROM wallet_transactions WHERE user_id=" . self::USER . " AND type='refund'")->fetchColumn());
        $success = $this->reserve('Second paid excursion comparison?');
        $this->succeedCall($success);
        $this->failCall($success);
        $this->assertEqualsWithDelta(9.85, (new WalletService())->getBalance(self::USER), 0.001);
    }

    public function testRejectedProviderDoesNotBlockAnotherProviderInResumedBatches(): void
    {
        $make = static function (string $name, bool $reject): AiVisibilityProvider {
            return new class($name, $reject) extends AiVisibilityProvider {
                public int $calls = 0;
                public function __construct(private string $providerName, private bool $reject) { parent::__construct([]); }
                public function name(): string { return $this->providerName; }
                public function model(): string { return 'offline'; }
                public function configured(): bool { return true; }
                protected function request(string $question, array $market): array { throw new LogicException('No network permitted'); }
                public function parse(array $response): array { return $response; }
                public function ask(string $question, array $market): array {
                    $this->calls++;
                    return $this->reject ? ['available' => false, 'reason' => 'provider_request_failed', 'http' => 401, 'cost' => null]
                        : ['available' => true, 'answer' => 'Unique Tours provides excursions.', 'cited_urls' => [], 'model' => 'offline', 'cost' => 0.01];
                }
            };
        };
        $bad = $make('openai', true);
        $good = $make('gemini', false);
        $evidence = new class extends AiVisibilityEvidence {
            public function resolveCitations(array $urls): array { return [$urls, true]; }
            public function tasks(array $context, array $answers, array $competitors): array { return []; }
        };
        $service = new AiVisibilityService($this->db, [$bad, $good], $evidence);
        $first = $service->run(self::USER, $this->website, $this->market, 1);
        $this->assertTrue($first['more']);
        $this->assertSame(0, $this->usage(), 'Rejected platform credentials must not consume a customer measurement.');
        $second = $service->run(self::USER, $this->website, $this->market, 1);
        $this->assertSame(1, $second['checked']);
        $this->assertSame(1, $bad->calls, 'The rejected provider is skipped by durable state on continuation.');
        $this->assertSame(1, $good->calls);
        $this->assertSame(1, $this->usage());
    }
}
