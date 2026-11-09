<?php

/**
 * العقل الاستراتيجي: ربط الرحلات بالمواقع
 *   1) رحلة مربوطة بموقع A بتتحسب لـ A بس (حجوزاتها وربحيتها)، ورحلة من غير ربط بتتحسب للكل.
 *   2) رحلة مربوطة بالموقعين بتتحسب للاتنين.
 *   3) مفيش ربط لرحلة أو موقع شركة تانية. وحساب بموقع واحد مابيتفلترش.
 */

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../../app/Services/Brain/CompanyBrainService.php';

final class BrainTripSitesIntegrationTest extends TestCase
{
    private const USER_ID = 999940;
    private const OTHER_USER_ID = 999941;

    private ?Database $db = null;
    private int $a = 0;
    private int $b = 0;
    private int $otherSite = 0;

    protected function setUp(): void
    {
        try {
            $app = dirname(__DIR__, 2) . '/app';
            if (!defined('APP_ENV')) foreach (['app.php', 'database.php', 'encryption.php'] as $cfg) if (file_exists($app . '/Config/' . $cfg)) require_once $app . '/Config/' . $cfg;
            if (!class_exists('Database')) require_once $app . '/Core/Database.php';
            $this->db = Database::getInstance();
            foreach ([self::USER_ID, self::OTHER_USER_ID] as $uid) {
                $this->db->query("INSERT INTO users (id, email, password, company_name, created_at) VALUES (?, ?, 'x', 'Trip Sites', NOW()) ON DUPLICATE KEY UPDATE email = email", [$uid, 'brain-ts-' . $uid . '@example.test']);
            }
            if (!(new BrainTripSites($this->db))->available()) $this->markTestSkipped('brain_trip_sites unavailable');
        } catch (Throwable $e) {
            $this->markTestSkipped('DB غير متاحة: ' . $e->getMessage());
        }
        $this->clean();
        $this->db->query("INSERT INTO websites (user_id, main_url, company_name) VALUES (?, 'https://ts-a.test', 'A')", [self::USER_ID]);
        $this->a = (int) $this->db->getConnection()->lastInsertId();
        $this->db->query("INSERT INTO websites (user_id, main_url, company_name) VALUES (?, 'https://ts-b.test', 'B')", [self::USER_ID]);
        $this->b = (int) $this->db->getConnection()->lastInsertId();
        $this->db->query("INSERT INTO websites (user_id, main_url, company_name) VALUES (?, 'https://ts-o.test', 'O')", [self::OTHER_USER_ID]);
        $this->otherSite = (int) $this->db->getConnection()->lastInsertId();
    }

    protected function tearDown(): void
    {
        if ($this->db) $this->clean();
    }

    private function clean(): void
    {
        $in = [self::USER_ID, self::OTHER_USER_ID];
        foreach (['brain_trip_sites', 'revai_product_costs', 'bookings', 'crm_products', 'websites'] as $t) $this->db->query("DELETE FROM $t WHERE user_id IN (?, ?)", $in);
    }

    private function trip(int $uid, string $name, int $bookings = 3): int
    {
        $this->db->query("INSERT INTO crm_products (user_id, name, price, currency, is_active) VALUES (?, ?, 100, 'USD', 1)", [$uid, $name]);
        $pid = (int) $this->db->getConnection()->lastInsertId();
        for ($i = 0; $i < $bookings; $i++) {
            $this->db->query("INSERT INTO bookings (booking_reference, user_id, product_id, customer_name, customer_phone, start_date, adults_count, children_count, total_amount, currency, status, source)
                VALUES (?, ?, ?, 'Guest', '+201000000000', DATE_ADD(CURDATE(), INTERVAL 20 DAY), 2, 0, 300, 'USD', 'confirmed', 'direct')", [uniqid('T', true), $uid, $pid]);
        }
        return $pid;
    }

    private function names(int $wid): array
    {
        $s = (new CompanyBrainService($this->db))->snapshot(self::USER_ID, $wid, false);
        $n = array_column($s['profitability']['trips'] ?? [], 'name');
        sort($n);
        return [$n, $s['bookings']['last_30']];
    }

    public function testLinkedTripCountsOnlyForItsSite(): void
    {
        $tripA = $this->trip(self::USER_ID, 'Only A');
        $this->trip(self::USER_ID, 'Everywhere');
        (new BrainTripSites($this->db))->set(self::USER_ID, $tripA, [$this->a]);

        [$namesA, $bookA] = $this->names($this->a);
        [$namesB, $bookB] = $this->names($this->b);
        $this->assertSame(['Everywhere', 'Only A'], $namesA);
        $this->assertSame(6, $bookA);
        $this->assertSame(['Everywhere'], $namesB, 'a trip linked to A is out of B');
        $this->assertSame(3, $bookB);
    }

    public function testTripLinkedToBothSitesCountsForBoth(): void
    {
        $t = $this->trip(self::USER_ID, 'Both');
        (new BrainTripSites($this->db))->set(self::USER_ID, $t, [$this->a, $this->b]);
        $this->assertSame(['Both'], $this->names($this->a)[0]);
        $this->assertSame(['Both'], $this->names($this->b)[0]);
    }

    public function testEmptySelectionMeansEveryWebsiteAgain(): void
    {
        $t = $this->trip(self::USER_ID, 'Reset');
        $svc = new BrainTripSites($this->db);
        $svc->set(self::USER_ID, $t, [$this->a]);
        $this->assertSame([], $this->names($this->b)[0]);
        $svc->set(self::USER_ID, $t, []);
        $this->assertSame(['Reset'], $this->names($this->b)[0]);
        $this->assertSame([], $svc->mapping(self::USER_ID));
    }

    public function testCannotLinkAnotherCompanysTripOrSite(): void
    {
        $mine = $this->trip(self::USER_ID, 'Mine', 0);
        $theirs = $this->trip(self::OTHER_USER_ID, 'Theirs', 0);
        $svc = new BrainTripSites($this->db);
        foreach ([[$theirs, [$this->a]], [$mine, [$this->otherSite]]] as [$pid, $sites]) {
            try {
                $svc->set(self::USER_ID, $pid, $sites);
                $this->fail('should refuse');
            } catch (InvalidArgumentException $e) {
                $this->assertSame([], $svc->mapping(self::USER_ID));
            }
        }
    }

    public function testSingleSiteAccountIsNeverFiltered(): void
    {
        $t = $this->trip(self::USER_ID, 'Linked elsewhere');
        (new BrainTripSites($this->db))->set(self::USER_ID, $t, [$this->b]);
        $this->db->query('DELETE FROM websites WHERE id = ?', [$this->b]);
        $this->assertSame(['Linked elsewhere'], $this->names($this->a)[0]);
    }

    public function testRuntimeEnsureCreatesTheTableWhenTheMigrationWasNotApplied(): void
    {
        $this->db->query('DROP TABLE brain_trip_sites');
        $p = new ReflectionProperty(BrainSchema::class, 'tripSites');
        $p->setAccessible(true);
        $p->setValue(null, null);
        $this->assertTrue(BrainSchema::ensureTripSites($this->db));
        $this->assertNotEmpty($this->db->query("SELECT 1 FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='brain_trip_sites'"));
        $t = $this->trip(self::USER_ID, 'After ensure', 0);
        (new BrainTripSites($this->db))->set(self::USER_ID, $t, [$this->a]);
        $this->assertSame([$t => [$this->a]], (new BrainTripSites($this->db))->mapping(self::USER_ID));
    }

    public function testTripsListShowsLinks(): void
    {
        $t = $this->trip(self::USER_ID, 'Listed', 0);
        $svc = new BrainTripSites($this->db);
        $svc->set(self::USER_ID, $t, [$this->b]);
        $list = $svc->trips(self::USER_ID);
        $this->assertSame([['id' => $t, 'name' => 'Listed', 'website_ids' => [$this->b]]], $list);
        $this->assertSame([$t], $svc->excludedFor(self::USER_ID, $this->a));
        $this->assertSame([], $svc->excludedFor(self::USER_ID, $this->b));
    }
}
