<?php

use PHPUnit\Framework\TestCase;

/**
 * cron/seo_ai_insights.php now runs every day. Each stored answer that names the company is classified
 * at most once; a failed AI reply stores nothing (no guessed tone) and is retried; an answer without a
 * sentence about the company is stored as neutral without calling the AI. Fake generator only.
 */
final class AiSentimentDailyRunTest extends TestCase
{
    private const USER = 999973;
    private Database $db;
    private PDO $pdo;
    private int $website;
    private int $market;

    protected function setUp(): void
    {
        $this->db = Database::getInstance();
        $this->pdo = $this->db->getConnection();
        $this->assertSame(TOURFECTO_TEST_DB, (string) $this->pdo->query('SELECT DATABASE()')->fetchColumn());
        AiVisibilitySchema::ensureSchema($this->db);
        AiInsightsSchema::ensureSchema($this->db);
        SeoDataSchema::ensureSchema($this->db);
        $this->clean();
        $this->pdo->exec("INSERT INTO users(id,email,password,company_name,created_at) VALUES (" . self::USER . ",'ai-tone@tourfecto.test','x','Sun Tours',NOW())");
        $this->pdo->exec("INSERT INTO websites(user_id,main_url,company_name,brand_name) VALUES (" . self::USER . ",'https://sun-tours.example','Sun Tours','Sun Tours')");
        $this->website = (int) $this->pdo->lastInsertId();
        $this->pdo->exec('DELETE FROM seo_markets WHERE website_id=' . $this->website);
        $this->pdo->exec("INSERT INTO seo_markets(website_id,location_code,language_code,label,is_primary) VALUES ({$this->website},2840,'en','US English',1)");
        $this->market = (int) $this->pdo->lastInsertId();
        $facts = json_encode(['business_name' => 'Sun Tours', 'source_site_url' => 'https://sun-tours.example'], JSON_THROW_ON_ERROR);
        $this->pdo->prepare('INSERT INTO business_hub_profiles(website_id,user_id,version,facts_json,confirmed_at,created_at,updated_at) VALUES (?,?,1,?,NOW(),NOW(),NOW())')
            ->execute([$this->website, self::USER, $facts]);
    }

    protected function tearDown(): void
    {
        if (isset($this->pdo)) $this->clean();
    }

    private function clean(): void
    {
        foreach (['seo_ai_sentiment', 'seo_ai_answers', 'business_hub_profiles'] as $table) {
            $this->pdo->exec("DELETE FROM $table WHERE user_id=" . self::USER);
        }
        $this->pdo->exec('DELETE FROM seo_markets WHERE website_id IN (SELECT id FROM websites WHERE user_id=' . self::USER . ')');
        $this->pdo->exec('DELETE FROM websites WHERE user_id=' . self::USER);
        $this->pdo->exec('DELETE FROM users WHERE id=' . self::USER);
    }

    private function answer(int $callId, string $excerpt): void
    {
        $this->pdo->prepare("INSERT INTO seo_ai_answers(call_id,website_id,user_id,market_id,provider,question,question_hash,week_start,set_version,mentioned_brand,cited_urls,competitors_mentioned,answer_excerpt,model,cost_basis,usage_json,checked_at)
            VALUES (?,?,?,?,'openai','q',?,UTC_DATE(),1,1,'[]','[]',?,'fake','test','{}',UTC_TIMESTAMP())")
            ->execute([$callId, $this->website, self::USER, $this->market, hash('sha256', 'q' . $callId), $excerpt]);
    }

    public function testEachAnswerIsClassifiedOnceAndFailuresAreRetriedWithoutGuessing(): void
    {
        $base = random_int(900000000, 990000000);
        $this->answer($base + 1, 'Sun Tours runs friendly small-group trips to Luxor.');
        $this->answer($base + 2, 'Sun Tours was late twice according to reviews.');
        $this->answer($base + 3, 'Several agencies operate here. sun-tours.example has a list.');

        $prompts = [];
        $fail = true;
        $generator = function (string $prompt, array $options) use (&$prompts, &$fail): array {
            $prompts[] = $prompt;
            if (str_contains($prompt, 'late twice') && $fail) return ['success' => false, 'error' => 'provider timeout'];
            return ['success' => true, 'data' => json_encode(['sentiment' => str_contains($prompt, 'late') ? 'negative' : 'positive', 'reason' => 'وصف قصير'])];
        };
        $svc = new AiSentimentService($this->db, $generator);

        $first = $svc->analyzePending(self::USER, $this->website, 25);
        $this->assertSame(2, $first['classified']);
        $this->assertSame(1, $first['failed']);
        $this->assertSame(1, $first['remaining'], 'The failed answer stays unclassified');
        $stored = $this->pdo->query('SELECT sentiment, method FROM seo_ai_sentiment WHERE user_id=' . self::USER . ' ORDER BY answer_id')->fetchAll(PDO::FETCH_ASSOC);
        $this->assertNotContains('negative', array_column($stored, 'sentiment'), 'No tone is guessed for a failed AI reply');
        $calls = count($prompts);

        $fail = false;
        $second = $svc->analyzePending(self::USER, $this->website, 25);
        $this->assertSame(['classified' => 1, 'failed' => 0, 'remaining' => 0], $second);
        $this->assertSame($calls + 1, count($prompts), 'Only the previously failed answer is sent again');

        $third = $svc->analyzePending(self::USER, $this->website, 25);
        $this->assertSame(['classified' => 0, 'failed' => 0, 'remaining' => 0], $third);
        $this->assertSame($calls + 1, count($prompts), 'A daily run with nothing new makes no AI call');
    }
}
