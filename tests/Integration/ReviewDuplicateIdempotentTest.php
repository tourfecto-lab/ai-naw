<?php

/**
 * A review that already exists (same platform + external id, which is the table's unique key regardless of website)
 * must be an idempotent no-op: no exception, no "Query Error"/"Save Review Error" log, nothing overwritten, and the
 * batch continues so new reviews after it are saved. Also covers the repeated-error log throttle.
 */

use PHPUnit\Framework\TestCase;

final class ReviewDuplicateIdempotentTest extends TestCase
{
    private const UID = 999061;
    private const WID = 999061;
    private const WID_OLD = 999062;
    private const PLAN = 999061;

    private ?PDO $pdo = null;

    protected function setUp(): void
    {
        try {
            $db = Database::getInstance();
            $ref = new ReflectionProperty(Database::class, 'connection');
            $ref->setAccessible(true);
            $this->pdo = $ref->getValue($db);
        } catch (\Throwable $e) {
            $this->markTestSkipped('DB not available');
        }
        if (!$this->pdo instanceof PDO) {
            $this->markTestSkipped('DB not available');
        }
        $this->cleanup();
        $this->pdo->exec("INSERT INTO users (id, email, password, company_name, created_at) VALUES (" . self::UID . ", 'rep-dup@tourfecto.test', 'x', 'T', NOW())");
        $this->pdo->exec("INSERT INTO websites (id, user_id, main_url, company_name, industry, is_verified, created_at) VALUES (" . self::WID . ", " . self::UID . ", 'https://rep-dup.test', 'T', 'tourism', 1, NOW())");
        $this->pdo->exec("INSERT INTO subscription_plans (id, plan_code, name, price, currency, billing_cycle, ai_analysis_limit, ai_message_limit, review_auto_reply_limit, features_json, is_active, sort_order) VALUES (" . self::PLAN . ", 'repdup_monthly', 'RepDup', 10, 'USD', 'monthly', 10, 10, 50, '{}', 1, 999)");
        $this->pdo->exec("INSERT INTO subscriptions (user_id, plan_id, status, price, currency, usage_review_reply_count, current_period_start, current_period_end) VALUES (" . self::UID . ", " . self::PLAN . ", 'active', 10, 'USD', 0, NOW(), DATE_ADD(NOW(), INTERVAL 30 DAY))");
    }

    protected function tearDown(): void
    {
        if ($this->pdo) {
            $this->cleanup();
        }
    }

    private function cleanup(): void
    {
        $this->pdo->exec("DELETE FROM reviews WHERE user_id = " . self::UID);
        $this->pdo->exec("DELETE FROM subscriptions WHERE user_id = " . self::UID);
        $this->pdo->exec("DELETE FROM subscription_plans WHERE id = " . self::PLAN);
        $this->pdo->exec("DELETE FROM websites WHERE id IN (" . self::WID . "," . self::WID_OLD . ")");
        $this->pdo->exec("DELETE FROM users WHERE id = " . self::UID);
    }

    private function payload(string $extId, string $text = 'Great trip', int $websiteId = self::WID): array
    {
        return [
            'user_id' => self::UID, 'website_id' => $websiteId, 'platform' => 'google_business',
            'platform_review_id' => $extId, 'reviewer_name' => 'Guest', 'review_text' => $text,
            'rating' => 5, 'review_date' => '2026-10-16T10:00:00Z', 'historical' => true,
        ];
    }

    private function row(string $extId): ?array
    {
        $st = $this->pdo->prepare("SELECT * FROM reviews WHERE source_platform = 'google_business' AND external_review_id = ?");
        $st->execute([$extId]);
        return $st->fetch(PDO::FETCH_ASSOC) ?: null;
    }

    public function testDuplicateIsIdempotentNoOp(): void
    {
        $m = new ReputationManager();
        $first = $m->processWebhook($this->payload('dup-A'));
        $this->assertTrue($first['success']);
        $this->assertArrayNotHasKey('duplicate', $first);

        $second = $m->processWebhook($this->payload('dup-A'));
        $this->assertTrue($second['success']);
        $this->assertTrue($second['duplicate']);
        $this->assertSame($first['review_id'], $second['review_id']);

        $n = $this->pdo->query("SELECT COUNT(*) FROM reviews WHERE external_review_id = 'dup-A'")->fetchColumn();
        $this->assertSame(1, (int) $n);
    }

    public function testBatchContinuesAndNewReviewAfterDuplicateIsSaved(): void
    {
        $m = new ReputationManager();
        $m->processWebhook($this->payload('batch-1'));
        $results = [];
        foreach (['batch-1', 'batch-2', 'batch-3'] as $id) {
            $results[$id] = $m->processWebhook($this->payload($id));
        }
        $this->assertTrue($results['batch-1']['duplicate']);
        $this->assertTrue($results['batch-2']['success']);
        $this->assertArrayNotHasKey('duplicate', $results['batch-2']);
        $this->assertNotNull($this->row('batch-2'));
        $this->assertNotNull($this->row('batch-3'));
    }

    public function testReplyStateAndCustomerEditsArePreserved(): void
    {
        $m = new ReputationManager();
        $r = $m->processWebhook($this->payload('keep-1', 'Original text'));
        $id = (int) $r['review_id'];
        $this->pdo->exec("UPDATE reviews SET ai_generated_reply = 'thanks', reply_status = 'sent', reply_sent = 1, reply_sent_at = '2026-10-17 10:00:00' WHERE id = {$id}");

        $again = $m->processWebhook($this->payload('keep-1', 'Changed text on Google'));
        $this->assertTrue($again['duplicate']);

        $row = $this->row('keep-1');
        $this->assertSame('sent', $row['reply_status']);
        $this->assertSame('thanks', $row['ai_generated_reply']);
        $this->assertSame('2026-10-17 10:00:00', $row['reply_sent_at']);
        $this->assertSame('Original text', $row['review_text']);
    }

    public function testDuplicateOnOtherWebsiteDoesNotLogErrors(): void
    {
        $m = new ReputationManager();
        $this->pdo->exec("INSERT INTO websites (id, user_id, main_url, company_name, industry, is_verified, created_at) VALUES (" . self::WID_OLD . ", " . self::UID . ", 'https://old.test', 'T', 'tourism', 1, NOW())");
        $m->processWebhook($this->payload('move-1', 'x', self::WID_OLD));

        $log = TOURFECTO_STORAGE . '/logs/app.log';
        clearstatcache();
        $before = is_file($log) ? filesize($log) : 0;
        $res = $m->processWebhook($this->payload('move-1', 'x', self::WID));
        clearstatcache();
        $after = is_file($log) ? filesize($log) : 0;

        $this->assertTrue($res['success']);
        $this->assertTrue($res['duplicate']);
        $this->assertSame($before, $after, 'expected duplicate must not write to the log');
        $this->assertSame(self::WID_OLD, (int) $this->row('move-1')['website_id']);

        // old website deleted -> the review moves to the current website so the customer sees it
        $this->pdo->exec("DELETE FROM websites WHERE id = " . self::WID_OLD);
        $m->processWebhook($this->payload('move-1', 'x', self::WID));
        $this->assertSame(self::WID, (int) $this->row('move-1')['website_id']);
    }

    public function testRepeatedIdenticalErrorIsThrottledWithCount(): void
    {
        $state = TOURFECTO_STORAGE . '/logs/.log-repeat-state.json';
        $log = TOURFECTO_STORAGE . '/logs/app.log';
        @unlink($state);
        $msg = 'Throttle Test ' . uniqid();
        $ctx = ['message' => 'same failure'];

        for ($i = 0; $i < 5; $i++) {
            Logger::error($msg, $ctx);
        }
        $content = (string) file_get_contents($log);
        $this->assertSame(1, substr_count($content, $msg), 'only the first of 5 identical errors is written');

        $old = Logger::$repeatWindow;
        Logger::$repeatWindow = 0;
        try {
            Logger::error($msg, $ctx);
        } finally {
            Logger::$repeatWindow = $old;
        }
        $content = (string) file_get_contents($log);
        $this->assertSame(2, substr_count($content, $msg));
        $this->assertStringContainsString('"repeated_suppressed":4', $content);

        Logger::error($msg, ['message' => 'different failure']);
        $this->assertSame(3, substr_count((string) file_get_contents($log), $msg));
    }
}
