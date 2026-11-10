<?php

use PHPUnit\Framework\TestCase;

/**
 * اقتراحات الأسعار: مفيش اقتراح على بيانات قليلة، مفيش سعر صفر، التطبيق بتأكيد + سجل مراجعة + ملكية؛
 * الملخص الأسبوعي: تحركات/رحلات جديدة، مرة في الأسبوع، يتخطى من غير تغيير ومن غير إيميل مؤكد.
 */
final class PricingIntelTest extends TestCase
{
    private Database $db;
    /** @var int[] */
    private array $users = [];

    protected function setUp(): void
    {
        $this->db = Database::getInstance();
    }

    protected function tearDown(): void
    {
        foreach ($this->users as $uid) {
            $this->db->query('DELETE FROM ci_product_prices WHERE competitor_id IN (SELECT id FROM competitors WHERE user_id = ?)', [$uid]);
            $this->db->query('DELETE FROM competitors WHERE user_id = ?', [$uid]);
            $this->db->query('DELETE FROM price_suggestion_log WHERE user_id = ?', [$uid]);
            $this->db->query('DELETE FROM competitor_digest_log WHERE user_id = ?', [$uid]);
            $this->db->query('DELETE FROM competitor_digest_settings WHERE user_id = ?', [$uid]);
            $this->db->query('DELETE FROM bookings WHERE user_id = ?', [$uid]);
            $this->db->query('DELETE FROM crm_products WHERE user_id = ?', [$uid]);
            $this->db->query('DELETE FROM users WHERE id = ?', [$uid]);
        }
        $this->users = [];
    }

    private function user(int $verified = 1): int
    {
        $id = (int) $this->db->query(
            "INSERT INTO users (email, password_hash, company_name, role, status, email_verified, language, created_at)
             VALUES (?, 'x', 'PI Test', 'user', 'active', ?, 'ar', '2026-01-01 00:00:00')",
            ['pi-' . uniqid('', true) . '@test.local', $verified]
        );
        $this->users[] = $id;
        return $id;
    }

    private function product(int $uid, string $name, float $price, string $createdAt = '2026-06-01 00:00:00'): int
    {
        return (int) $this->db->query("INSERT INTO crm_products (user_id, name, price, currency, is_active, created_at) VALUES (?, ?, ?, 'USD', 1, ?)", [$uid, $name, $price, $createdAt]);
    }

    private function competitor(int $uid, string $name): int
    {
        return (int) $this->db->query("INSERT INTO competitors (user_id, competitor_domain, competitor_name, is_active) VALUES (?, ?, ?, 1)", [$uid, strtolower($name) . '.example', $name]);
    }

    private function price(int $cid, string $product, float $price, string $at): void
    {
        $this->db->query("INSERT INTO ci_product_prices (competitor_id, product_name, price, currency, detected_at) VALUES (?, ?, ?, 'USD', ?)", [$cid, $product, $price, $at]);
    }

    private function ago(int $days): string
    {
        return date('Y-m-d H:i:s', time() - $days * 86400);
    }

    private function market(array $o = []): array
    {
        return $o + ['n' => 3, 'median' => 110.0, 'min' => 100.0, 'max' => 120.0, 'fresh_days' => 2, 'currency' => 'USD'];
    }

    private function own(array $o = []): array
    {
        return $o + ['b30' => 0, 'bPrev' => 0, 'age_days' => 100, 'fill' => null, 'seats_left' => null];
    }

    // ---------------------------------------------------------------- منطق القرار

    public function testThinDataGivesNoSuggestion(): void
    {
        $r = PricingIntelService::decide(200, $this->market(['n' => 1]), $this->own(), null);
        $this->assertSame('insufficient', $r['status']);
        $this->assertNull($r['suggested']);
        $this->assertStringContainsString('مفيش بيانات كفاية', $r['reason']);

        // منافسين 2 ومفيش أي بيانات حجز/مقاعد: برضه مش كفاية
        $r = PricingIntelService::decide(200, $this->market(['n' => 2]), $this->own(['age_days' => 5]), null);
        $this->assertSame('insufficient', $r['status']);
        $this->assertNull($r['suggested']);
    }

    public function testLowerSuggestionHasRealNumbersAndConfidence(): void
    {
        $r = PricingIntelService::decide(200, $this->market(), $this->own(), null);
        $this->assertSame('ok', $r['status']);
        $this->assertSame('lower', $r['direction']);
        $this->assertSame(170.0, $r['suggested']); // أقصى تخفيض 15%
        $this->assertSame('high', $r['confidence']);
        foreach (['3 منافسين', '110', '200', '170', '81.8%'] as $needle) {
            $this->assertStringContainsString($needle, $r['reason']);
        }
    }

    public function testRaiseOnlyWhenDemandIsStrong(): void
    {
        $noDemand = PricingIntelService::decide(80, $this->market(), $this->own(['b30' => 1, 'bPrev' => 1, 'age_days' => 20]), null);
        $this->assertSame('hold', $noDemand['direction']);
        $this->assertNull($noDemand['suggested']);

        $strong = PricingIntelService::decide(80, $this->market(), $this->own(['b30' => 6, 'bPrev' => 2, 'fill' => 0.8, 'seats_left' => 4]), ['peak' => true, 'name' => 'الأقصر']);
        $this->assertSame('raise', $strong['direction']);
        $this->assertSame(92.0, $strong['suggested']); // 80 * 1.15 = 92 (أقل من 95% من الوسيط 104.5)
        $this->assertStringContainsString('فاضل 4 مقعد', $strong['reason']);
    }

    public function testWithinBandHolds(): void
    {
        $r = PricingIntelService::decide(112, $this->market(), $this->own(), null);
        $this->assertSame('hold', $r['direction']);
        $this->assertNull($r['suggested']);
    }

    public function testNeverSuggestsZeroOrNegative(): void
    {
        foreach ([0.0, -5.0] as $p) {
            $r = PricingIntelService::decide($p, $this->market(), $this->own(), null);
            $this->assertNull($r['suggested']);
        }
        $r = PricingIntelService::decide(0.4, $this->market(['median' => 0.0, 'min' => 0, 'max' => 0]), $this->own(), null);
        $this->assertNull($r['suggested']);
        $this->assertGreaterThan(0, PricingIntelService::roundPrice(0.04) + 1);
    }

    public function testSimilarityIsHonest(): void
    {
        $same = PricingIntelService::similarity('Luxor Karnak Temple Tour 1 day', 'Karnak Temple Luxor Tour 1 day');
        $this->assertSame('high', $same['label']);
        $diffDest = PricingIntelService::similarity('Luxor Karnak Temple Tour', 'Hurghada Snorkeling Temple Tour');
        $this->assertSame('low', $diffDest['label']);
        $diffLen = PricingIntelService::similarity('Cairo pyramids tour 1 day', 'Cairo pyramids tour 5 days');
        $this->assertFalse($diffLen['duration_match']);
        $this->assertNotSame('high', $diffLen['label']);
        $this->assertSame(3, PricingIntelService::duration('Nile cruise 2 nights'));
    }

    // ---------------------------------------------------------------- من قاعدة البيانات

    private function seedLuxor(int $uid, float $myPrice = 200.0): int
    {
        $pid = $this->product($uid, 'Luxor Karnak Temple Day Tour', $myPrice);
        foreach ([['A', 100], ['B', 110], ['C', 120]] as [$n, $p]) {
            $cid = $this->competitor($uid, 'Rival' . $n);
            $this->price($cid, 'Luxor Karnak Temple Tour', $p, $this->ago(3));
        }
        return $pid;
    }

    public function testSuggestForUsesCompetitorPrices(): void
    {
        $uid = $this->user();
        $pid = $this->seedLuxor($uid);
        $svc = new PricingIntelService();
        $s = $svc->suggestFor($uid, $svc->ownsProduct($uid, $pid));
        $this->assertSame('ok', $s['status']);
        $this->assertSame(170.0, $s['suggested']);
        $this->assertCount(3, $s['matches']);
    }

    public function testNoSuggestionWithOnlyOneCompetitor(): void
    {
        $uid = $this->user();
        $pid = $this->product($uid, 'Luxor Karnak Temple Day Tour', 200);
        $this->price($this->competitor($uid, 'Solo'), 'Luxor Karnak Temple Tour', 100, $this->ago(2));
        $svc = new PricingIntelService();
        $s = $svc->suggestFor($uid, $svc->ownsProduct($uid, $pid));
        $this->assertSame('insufficient', $s['status']);
        $this->assertNull($s['suggested']);
    }

    public function testStalePricesAreIgnored(): void
    {
        $uid = $this->user();
        $pid = $this->product($uid, 'Luxor Karnak Temple Day Tour', 200);
        foreach (['A', 'B', 'C'] as $n) $this->price($this->competitor($uid, 'Old' . $n), 'Luxor Karnak Temple Tour', 100, $this->ago(100));
        $svc = new PricingIntelService();
        $this->assertSame('insufficient', $svc->suggestFor($uid, $svc->ownsProduct($uid, $pid))['status']);
    }

    public function testApplyRequiresConfirmationOwnershipAndWritesAudit(): void
    {
        $uid = $this->user();
        $other = $this->user();
        $pid = $this->seedLuxor($uid);
        $svc = new PricingIntelService();

        $this->assertFalse($svc->apply($uid, $uid, $pid, 170.0, false)['ok'], 'بدون تأكيد');
        $this->assertFalse($svc->apply($other, $other, $pid, 170.0, true)['ok'], 'رحلة حد تاني');
        $this->assertFalse($svc->apply($uid, $uid, $pid, 0.0, true)['ok'], 'سعر صفر');
        $this->assertFalse($svc->apply($uid, $uid, $pid, -10.0, true)['ok'], 'سعر سالب');
        $this->assertFalse($svc->apply($uid, $uid, $pid, 50.0, true)['ok'], 'سعر مش هو المقترح');
        $this->assertEquals(200.0, (float) $this->db->query('SELECT price FROM crm_products WHERE id = ?', [$pid])[0]['price']);

        $r = $svc->apply($uid, $uid, $pid, 170.0, true);
        $this->assertTrue($r['ok'], json_encode($r));
        $this->assertEquals(170.0, (float) $this->db->query('SELECT price FROM crm_products WHERE id = ?', [$pid])[0]['price']);
        $log = $this->db->query('SELECT * FROM price_suggestion_log WHERE product_id = ?', [$pid]);
        $this->assertCount(1, $log);
        $this->assertEquals(200.0, (float) $log[0]['old_price']);
        $this->assertEquals(170.0, (float) $log[0]['new_price']);
        $this->assertSame($uid, (int) $log[0]['actor_user_id']);
    }

    public function testCompareShowsSimilarityAndSkipsCrossCurrencyDiff(): void
    {
        $uid = $this->user();
        $pid = $this->product($uid, 'Luxor Karnak Temple Day Tour', 200);
        $cid = $this->competitor($uid, 'EuroRival');
        $this->db->query("INSERT INTO ci_product_prices (competitor_id, product_name, price, currency, detected_at) VALUES (?, 'Luxor Karnak Temple Tour', 90, 'EUR', ?)", [$cid, $this->ago(1)]);
        $svc = new PricingIntelService();
        $c = $svc->compare($uid, $svc->ownsProduct($uid, $pid));
        $this->assertCount(1, $c['matches']);
        $this->assertFalse($c['matches'][0]['same_currency']);
        $this->assertNull($c['matches'][0]['diff_pct']);
        $this->assertContains($c['matches'][0]['sim']['label'], ['high', 'medium', 'low']);
        $this->assertNull($svc->ownsProduct($uid + 999999, $pid));
    }

    // ---------------------------------------------------------------- الملخص الأسبوعي

    private function digestFixture(int $uid): void
    {
        $cid = $this->competitor($uid, 'DigestRival');
        $this->price($cid, 'old trip', 100, $this->ago(30));
        $this->price($cid, 'old trip', 130, $this->ago(2));        // +30%
        $this->price($cid, 'steady trip', 50, $this->ago(30));
        $this->price($cid, 'steady trip', 51, $this->ago(2));      // +2% تحت الحد
        $this->price($cid, 'brand new trip', 75, $this->ago(1));   // رحلة جديدة
    }

    public function testDigestBuildFindsMovesAndNewTrips(): void
    {
        $uid = $this->user();
        $this->digestFixture($uid);
        $d = (new CompetitorDigestService())->build($uid);
        $this->assertTrue($d['has_changes']);
        $this->assertCount(1, $d['moves']);
        $this->assertSame(30.0, $d['moves'][0]['pct']);
        $this->assertCount(1, $d['new_trips']);
        $this->assertSame('brand new trip', $d['new_trips'][0]['name']);
    }

    public function testFirstEverSnapshotIsNotReportedAsNewTrips(): void
    {
        $uid = $this->user();
        $cid = $this->competitor($uid, 'Fresh');
        $this->price($cid, 'a', 10, $this->ago(1));
        $this->price($cid, 'b', 20, $this->ago(1));
        $this->assertFalse((new CompetitorDigestService())->build($uid)['has_changes']);
    }

    public function testDigestSendsOncePerWeekAndSkipsUnverifiedAndEmpty(): void
    {
        $sent = [];
        $svc = new CompetitorDigestService(null, function ($to, $subject, $html) use (&$sent) {
            $sent[] = $to;
            return ['success' => true];
        });
        $ok = $this->user(1);
        $unverified = $this->user(0);
        $quiet = $this->user(1);
        $this->db->query('UPDATE users SET email_verified_at = NULL WHERE id IN (?, ?, ?)', [$ok, $unverified, $quiet]);
        $this->digestFixture($ok);
        $this->digestFixture($unverified);
        $this->price($this->competitor($quiet, 'QuietRival'), 'same', 10, $this->ago(40));
        $emails = fn (int $uid) => (string) $this->db->query('SELECT email FROM users WHERE id = ?', [$uid])[0]['email'];

        $r1 = $svc->runDue();
        $this->assertTrue($r1['tables']);
        $this->assertContains($emails($ok), $sent);
        $this->assertNotContains($emails($unverified), $sent);
        $this->assertNotContains($emails($quiet), $sent);
        $this->assertSame('skipped_no_changes', $this->db->query('SELECT status FROM competitor_digest_log WHERE user_id = ?', [$quiet])[0]['status']);

        $before = count($sent);
        $svc->runDue();
        $this->assertCount($before, $sent, 'مرة واحدة في الأسبوع');

        // إيقاف الملخص
        $off = $this->user(1);
        $this->digestFixture($off);
        $svc->setEnabled($off, false);
        $svc->runDue();
        $this->assertNotContains($emails($off), $sent);
    }

    public function testWeekKeyIsIsoWeek(): void
    {
        $this->assertSame('2026-W46', CompetitorDigestService::weekKey(new DateTimeImmutable('2026-11-10 12:00:00')));
    }
}
