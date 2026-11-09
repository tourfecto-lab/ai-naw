<?php

use PHPUnit\Framework\TestCase;

/** «إيه اللي أعمله النهاردة»: الترتيب المشروح، التكرار، التأجيل/التم، وإخفاء القنوات غير المربوطة. */
final class TodayTasksServiceTest extends TestCase
{
    private const USER = 999960;
    private PDO $pdo;

    protected function setUp(): void
    {
        $this->pdo = Database::getInstance()->getConnection();
        $this->cleanup();
        $this->pdo->exec("INSERT INTO users (id, email, password, company_name, created_at) VALUES (" . self::USER . ", 'today-tasks@tourfecto.test', 'x', 'T', NOW()) ON DUPLICATE KEY UPDATE email = email");
    }

    protected function tearDown(): void
    {
        $this->cleanup();
    }

    private function cleanup(): void
    {
        $this->pdo->exec('SET FOREIGN_KEY_CHECKS = 0');
        try {
            foreach (['bookings', 'crm_products', 'activity_logs', 'platform_connections', 'reviews', 'websites'] as $t) {
                try { $this->pdo->exec("DELETE FROM $t WHERE user_id = " . self::USER); } catch (Throwable $e) { /* table may be absent */ }
            }
            $this->pdo->exec('DELETE FROM users WHERE id = ' . self::USER);
        } finally {
            $this->pdo->exec('SET FOREIGN_KEY_CHECKS = 1');
        }
    }

    private function cand(string $key, float $impact, float $urgency, ?string $group = null): array
    {
        return ['key' => $key, 'group' => $group ?? $key, 'impact' => $impact, 'urgency' => $urgency, 'url' => '/x', 'title' => $key, 'reason' => 'r', 'cta' => 'c'];
    }

    public function testScoreIsImpactTimesHalfPlusHalfUrgency(): void
    {
        $this->assertSame(100.0, TodayTasksService::score(['impact' => 100, 'urgency' => 1]));
        $this->assertSame(50.0, TodayTasksService::score(['impact' => 100, 'urgency' => 0]));
        $this->assertSame(60.0, TodayTasksService::score(['impact' => 80, 'urgency' => 0.5]));
        $this->assertSame(100.0, TodayTasksService::score(['impact' => 900, 'urgency' => 9]), 'clamped');
    }

    public function testRanksByScoreAndCapsAtThree(): void
    {
        $r = TodayTasksService::rank([
            $this->cand('a', 50, 0), $this->cand('b', 90, 1), $this->cand('c', 70, 1), $this->cand('d', 60, 1), $this->cand('e', 10, 0),
        ], [], 1000);
        $this->assertSame(['b', 'c', 'd'], array_column($r['tasks'], 'key'));
        $this->assertSame([1, 2, 3], array_column($r['tasks'], 'rank'));
    }

    public function testSameGroupKeepsOnlyTheBestSignal(): void
    {
        $r = TodayTasksService::rank([$this->cand('sub_a', 60, 0, 'sub'), $this->cand('sub_b', 90, 1, 'sub'), $this->cand('x', 10, 0)], [], 1000);
        $this->assertSame(['sub_b', 'x'], array_column($r['tasks'], 'key'));
    }

    public function testSnoozedAndDoneAreHiddenUntilExpiry(): void
    {
        $c = [$this->cand('a', 90, 1), $this->cand('b', 80, 1)];
        $states = ['a' => ['state' => 'snooze', 'until' => 2000]];
        $r = TodayTasksService::rank($c, $states, 1000);
        $this->assertSame(['b'], array_column($r['tasks'], 'key'));
        $this->assertSame(1, $r['hidden']);
        $this->assertSame(['a', 'b'], array_column(TodayTasksService::rank($c, $states, 2001)['tasks'], 'key'));
    }

    public function testEmptyWhenNothingToDo(): void
    {
        $res = (new TodayTasksService())->forUser(self::USER);
        // مستخدم جديد من غير أي بيانات: مفيش إلا خطوة إعداد الموقع، وبعد "تم" عليها الكارت يفضى
        $this->assertSame('setup_site', $res['tasks'][0]['key'] ?? null);
        (new TodayTasksService())->done(self::USER, 'setup_site');
        $after = (new TodayTasksService())->forUser(self::USER);
        $this->assertTrue($after['empty']);
        $this->assertSame([], $after['tasks']);
        $this->assertSame(1, $after['hidden']);
    }

    public function testPendingBookingsReasonCarriesRealNumbers(): void
    {
        $this->pdo->exec("INSERT INTO crm_products (id, user_id, name, sku, price, currency, is_active) VALUES (999960, " . self::USER . ", 'P', 'TT-999960', 100, 'USD', 1) ON DUPLICATE KEY UPDATE user_id = user_id");
        $this->pdo->prepare("INSERT INTO bookings (booking_reference, user_id, product_id, customer_name, customer_phone, start_date, adults_count, children_count, total_amount, currency, status, source)
                             VALUES (?, ?, 999960, 'A', '+201000000000', DATE_ADD(CURDATE(), INTERVAL 5 DAY), 2, 0, 150, 'USD', 'pending', 'website')")
            ->execute(['BK-' . strtoupper(bin2hex(random_bytes(4))), self::USER]);
        $res = (new TodayTasksService())->forUser(self::USER);
        $keys = array_column($res['tasks'], 'key');
        $this->assertSame('pending_bookings', $keys[0]);
        $this->assertStringContainsString('1 حجز', $res['tasks'][0]['reason']);
        $this->assertStringContainsString('150', $res['tasks'][0]['reason']);
        $this->assertSame('/bookings', $res['tasks'][0]['url']);
    }

    public function testSnoozePersistsPerUserAndRejectsBadKeys(): void
    {
        $svc = new TodayTasksService();
        $this->assertFalse($svc->snooze(self::USER, 'bad key!'));
        $this->assertTrue($svc->snooze(self::USER, 'setup_site'));
        $res = $svc->forUser(self::USER);
        $this->assertNotContains('setup_site', array_column($res['tasks'], 'key'));
        // مستخدم تاني (مش موجود) مش متأثر بالتأجيل
        $this->assertContains('setup_site', array_column($svc->forUser(self::USER + 1)['tasks'], 'key'));
    }

    public function testGoogleReviewsHiddenWhenGoogleNotConnected(): void
    {
        try {
            $this->pdo->exec("INSERT INTO websites (id, user_id, main_url) VALUES (999960, " . self::USER . ", 'https://tt.test') ON DUPLICATE KEY UPDATE user_id = user_id");
            $this->pdo->prepare("INSERT INTO reviews (website_id, user_id, source_platform, review_text, rating, reply_sent, created_at) VALUES (999960, ?, 'google_business', 'bad', 1, 0, NOW())")->execute([self::USER]);
        } catch (Throwable $e) {
            $this->markTestSkipped('reviews table not insertable here: ' . $e->getMessage());
        }
        $keys = array_column((new TodayTasksService())->forUser(self::USER)['tasks'], 'key');
        $this->assertNotContains('bad_reviews', $keys, 'Google review reply needs a connected Google account');

        $this->pdo->prepare("INSERT INTO reviews (website_id, user_id, source_platform, review_text, rating, reply_sent, created_at) VALUES (999960, ?, 'tripadvisor', 'bad', 2, 0, NOW())")->execute([self::USER]);
        $keys = array_column((new TodayTasksService())->forUser(self::USER)['tasks'], 'key');
        $this->assertContains('bad_reviews', $keys);
    }
}
