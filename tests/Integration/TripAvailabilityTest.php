<?php

/**
 * Tourfecto - trip availability: weekly schedule, cut-off, no overselling under concurrency, seat release on cancel / unpaid hold,
 * today's trips + CSV, ownership + CSRF, widget origin restriction. Skips if DB or the 2026_11_09_000011 tables are missing.
 */

use PHPUnit\Framework\TestCase;

final class TripAvailabilityTest extends TestCase
{
    private const OWNER = 999830;
    private const OTHER = 999831;
    private const PRODUCT = 999832;
    private const OTHER_PRODUCT = 999833;

    private ?Database $db = null;
    private array $savedSession = [];
    private array $savedServer = [];
    private array $savedPost = [];
    private array $savedGet = [];

    protected function setUp(): void
    {
        try {
            $this->db = Database::getInstance();
            TripAvailabilityService::resetCache();
            $need = $this->db->query("SELECT COUNT(*) c FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name IN ('bookings','inventory','trip_availability_settings','trip_availability_weekly','booking_widget_settings','payment_transactions','booking_payment_links')")[0]['c'] ?? 0;
        } catch (Throwable $e) {
            $this->markTestSkipped('DB unavailable');
        }
        if ((int) $need < 7) {
            $this->markTestSkipped('trip availability migration not applied');
        }
        $this->savedSession = $_SESSION ?? [];
        $this->savedServer = $_SERVER;
        $this->savedPost = $_POST;
        $this->savedGet = $_GET;
        $this->cleanup();
        $this->db->exec("INSERT INTO users (id, email, password, company_name, created_at) VALUES (?, 'av-owner@tourfecto.test', 'x', 'Av Co', NOW()), (?, 'av-other@tourfecto.test', 'x', 'Other Co', NOW())", [self::OWNER, self::OTHER]);
        $this->db->exec("INSERT INTO crm_products (id, user_id, name, sku, price, currency, is_active) VALUES (?, ?, 'Trip A', 'AV-A', 100.00, 'USD', 1), (?, ?, 'Trip B', 'AV-B', 100.00, 'USD', 1)", [self::PRODUCT, self::OWNER, self::OTHER_PRODUCT, self::OTHER]);
    }

    protected function tearDown(): void
    {
        if ($this->db === null) {
            return;
        }
        $this->cleanup();
        $_SESSION = $this->savedSession;
        $_SERVER = $this->savedServer;
        $_POST = $this->savedPost;
        $_GET = $this->savedGet;
    }

    private function cleanup(): void
    {
        $users = self::OWNER . ',' . self::OTHER;
        $this->db->exec("DELETE FROM booking_status_history WHERE booking_id IN (SELECT id FROM bookings WHERE user_id IN ($users))");
        $this->db->exec("DELETE FROM booking_payment_links WHERE booking_id IN (SELECT id FROM bookings WHERE user_id IN ($users))");
        $this->db->exec("DELETE FROM bookings WHERE user_id IN ($users)");
        foreach (['inventory', 'trip_availability_settings', 'trip_availability_weekly'] as $t) {
            $this->db->exec("DELETE FROM $t WHERE product_id IN (" . self::PRODUCT . ',' . self::OTHER_PRODUCT . ')');
        }
        $this->db->exec("DELETE FROM booking_widget_settings WHERE user_id IN ($users)");
        $this->db->exec("DELETE FROM crm_products WHERE id IN (" . self::PRODUCT . ',' . self::OTHER_PRODUCT . ')');
        $this->db->exec("DELETE FROM users WHERE id IN ($users)");
    }

    private function svc(): TripAvailabilityService
    {
        return new TripAvailabilityService($this->db);
    }

    private function open(string $date, int $capacity = 5): void
    {
        (new InventoryService($this->db))->setDay(self::OWNER, self::PRODUCT, $date, $capacity);
    }

    private function book(string $date, string $source = 'website', int $adults = 1, string $name = 'Ali'): array
    {
        return (new BookingEngine($this->db))->createBooking(self::OWNER, [
            'product_id' => self::PRODUCT, 'start_date' => $date, 'customer_name' => $name, 'customer_phone' => '0100',
            'adults_count' => $adults, 'children_count' => 0, 'source' => $source,
        ]);
    }

    private function booked(string $date): int
    {
        return (int) $this->db->query('SELECT booked_count FROM inventory WHERE product_id = ? AND date = ?', [self::PRODUCT, $date])[0]['booked_count'];
    }

    private function future(int $days = 10): string
    {
        return date('Y-m-d', strtotime("+$days days"));
    }

    public function testWeeklyScheduleOpensMatchingDatesAndPublicListShowsSeatsAndSoldOut(): void
    {
        $r = $this->svc()->saveWeekly(self::OWNER, self::PRODUCT, [1 => 4, 4 => 2]); // Monday, Thursday
        $this->assertTrue($r['ok'], json_encode($r));
        $this->assertGreaterThan(0, $r['created']);
        $rows = $this->db->query('SELECT date, capacity FROM inventory WHERE product_id = ? AND date >= CURDATE()', [self::PRODUCT]);
        foreach ($rows as $row) {
            $w = (int) date('w', strtotime($row['date']));
            $this->assertContains($w, [1, 4]);
            $this->assertSame($w === 1 ? 4 : 2, (int) $row['capacity']);
        }
        $date = $rows[0]['date'];
        $cap = (int) $rows[0]['capacity'];
        for ($i = 0; $i < $cap; $i++) {
            $this->book($date);
        }
        $pub = $this->svc()->publicDates(self::OWNER, self::PRODUCT, $date, $date);
        $this->assertTrue($pub[0]['sold_out']);
        $this->assertSame(0, $pub[0]['remaining']);
        $this->assertArrayNotHasKey('capacity', $pub[0], 'public list leaks no internal data');
        $this->assertArrayNotHasKey('booked', $pub[0]);
        // another date still shows remaining seats
        $other = $this->db->query('SELECT date, capacity FROM inventory WHERE product_id = ? AND date > ? ORDER BY date LIMIT 1', [self::PRODUCT, $date])[0];
        $p2 = $this->svc()->publicDates(self::OWNER, self::PRODUCT, $other['date'], $other['date']);
        $this->assertFalse($p2[0]['sold_out']);
        $this->assertSame((int) $other['capacity'], $p2[0]['remaining']);
    }

    public function testClosedDateIsHiddenFromPublicListAndRejectsBooking(): void
    {
        $d = $this->future();
        $this->open($d);
        $this->assertTrue($this->svc()->setDay(self::OWNER, self::PRODUCT, $d, 5, true)['ok']);
        $this->assertSame([], $this->svc()->publicDates(self::OWNER, self::PRODUCT, $d, $d));
        $this->expectException(Exception::class);
        $this->book($d);
    }

    public function testCutoffBlocksPublicBookingsButNotManualOnes(): void
    {
        $d = date('Y-m-d', strtotime('+1 day'));
        $this->open($d);
        $this->assertTrue($this->svc()->saveSettings(self::OWNER, self::PRODUCT, ['cutoff_hours' => 72, 'departure_time' => '09:00', 'hold_minutes' => 0])['ok']);
        $cal = $this->svc()->calendar(self::PRODUCT, $d, $d);
        $this->assertSame('cutoff', $cal[0]['state']);
        $this->assertSame([], $this->svc()->publicDates(self::OWNER, self::PRODUCT, $d, $d));
        try {
            $this->book($d, 'website');
            $this->fail('website booking after cut-off must be rejected');
        } catch (Exception $e) {
            $this->assertStringContainsString('آخر ميعاد', $e->getMessage());
        }
        $this->assertSame(0, $this->booked($d));
        $this->book($d, 'direct'); // operator booking is not subject to the public cut-off
        $this->assertSame(1, $this->booked($d));
    }

    public function testConcurrentBookingsNeverOversell(): void
    {
        $d = $this->future();
        $this->open($d, 1);
        $script = dirname(__DIR__) . '/Support/avail_book_child.php';
        $barrier = microtime(true) + 3.0;
        $env = array_merge(getenv(), ['DB_HOST' => getenv('DB_HOST') ?: '127.0.0.1', 'DB_NAME' => TOURFECTO_TEST_DB, 'DB_USER' => getenv('DB_USER') ?: 'root', 'DB_PASS' => getenv('DB_PASS') !== false ? getenv('DB_PASS') : '']);
        $procs = [];
        for ($i = 0; $i < 4; $i++) {
            $p = proc_open([PHP_BINARY, $script, (string) self::OWNER, (string) self::PRODUCT, $d, (string) $barrier], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, null, $env);
            $this->assertIsResource($p);
            $procs[] = [$p, $pipes];
        }
        $out = [];
        foreach ($procs as [$p, $pipes]) {
            $out[] = trim((string) stream_get_contents($pipes[1])) . '|' . trim((string) stream_get_contents($pipes[2]));
            fclose($pipes[1]);
            fclose($pipes[2]);
            proc_close($p);
        }
        $ok = count(array_filter($out, fn ($o) => str_starts_with($o, 'OK')));
        $this->assertSame(1, $ok, 'exactly one of 4 simultaneous requests gets the last seat: ' . json_encode($out));
        $this->assertSame(1, $this->booked($d));
        $this->assertSame(1, (int) $this->db->query("SELECT COUNT(*) c FROM bookings WHERE product_id = ? AND start_date = ? AND status <> 'cancelled'", [self::PRODUCT, $d])[0]['c']);
    }

    public function testCancellationReleasesSeats(): void
    {
        $d = $this->future();
        $this->open($d, 2);
        $b = $this->book($d, "website", 2);
        $this->assertSame(1, $this->booked($d));
        (new BookingEngine($this->db))->cancelBooking(self::OWNER, (int) $b['id'], 'test');
        $this->assertSame(0, $this->booked($d));
    }

    public function testUnpaidHoldIsReleasedOnlyWhenExpiredAndUnpaid(): void
    {
        $d = $this->future();
        $this->open($d, 10);
        $this->assertTrue($this->svc()->saveSettings(self::OWNER, self::PRODUCT, ['hold_minutes' => 30])['ok']);
        $expired = $this->book($d, 'website', 2, 'Expired');
        $fresh = $this->book($d, 'website', 1, 'Fresh');
        $manual = $this->book($d, 'direct', 1, 'Manual');
        $linked = $this->book($d, 'website', 1, 'Linked');
        $paid = $this->book($d, 'website', 1, 'Paid');
        $this->assertSame(5, $this->booked($d));
        foreach ([$expired, $manual, $linked, $paid] as $b) {
            $this->db->exec('UPDATE bookings SET created_at = (NOW() - INTERVAL 2 HOUR) WHERE id = ?', [$b['id']]);
        }
        $this->db->exec('UPDATE bookings SET amount_paid = 10 WHERE id = ?', [$paid['id']]);
        $this->db->exec("INSERT INTO booking_payment_links (booking_id, user_id, token, amount, currency, status, expires_at) VALUES (?, ?, ?, 10, 'USD', 'active', (NOW() + INTERVAL 1 DAY))", [$linked['id'], self::OWNER, bin2hex(random_bytes(16))]);

        $r = $this->svc()->releaseExpiredHolds();
        $this->assertSame(1, $r['released'], json_encode($r));
        $status = fn ($b) => $this->db->query('SELECT status FROM bookings WHERE id = ?', [$b['id']])[0]['status'];
        $this->assertSame('cancelled', $status($expired));
        foreach ([$fresh, $manual, $linked, $paid] as $b) {
            $this->assertSame('pending', $status($b));
        }
        $this->assertSame(4, $this->booked($d), 'only the expired booking unit came back');
        $again = $this->svc()->releaseExpiredHolds();
        $this->assertSame(0, $again['released'], 'idempotent');
        $this->assertSame(4, $this->booked($d));
    }

    public function testTodayTripsPassengersPaymentStateAndCsvSafety(): void
    {
        $d = $this->future(2);
        $this->open($d, 10);
        $a = $this->book($d, 'direct', 2, '=HYPERLINK("x")');
        $b = $this->book($d, 'direct', 1, 'Mona');
        $this->db->exec('UPDATE bookings SET total_amount = 200, amount_paid = 200 WHERE id = ?', [$a['id']]);
        $this->db->exec('UPDATE bookings SET total_amount = 100, amount_paid = 0 WHERE id = ?', [$b['id']]);
        $trips = $this->svc()->tripsForDate(self::OWNER, $d);
        $this->assertCount(1, $trips);
        $this->assertSame(3, $trips[0]['pax_total']);
        $this->assertSame(1, $trips[0]['paid_count']);
        $this->assertSame(1, $trips[0]['unpaid_count']);
        $this->assertSame([], $this->svc()->tripsForDate(self::OTHER, $d), 'other account sees nothing');
        $csv = $this->svc()->tripsCsv(self::OWNER, $d);
        $this->assertStringContainsString("'=HYPERLINK", $csv);
        $this->assertStringContainsString('Mona', $csv);
        $this->assertSame('partial', TripAvailabilityService::paidState(100, 40));
        (new BookingEngine($this->db))->cancelBooking(self::OWNER, (int) $b['id']);
        $this->assertSame(2, $this->svc()->tripsForDate(self::OWNER, $d)[0]['pax_total'], 'cancelled bookings are not listed');
    }

    public function testControllerWritesRequireOwnershipAndCsrf(): void
    {
        $call = function (?int $userId, ?string $csrf, string $method, array $params, array $body) {
            $_SESSION = $userId ? ['user' => ['id' => $userId], 'csrf_token' => 'tok123'] : ['csrf_token' => 'tok123'];
            $_SERVER['HTTP_X_CSRF_TOKEN'] = $csrf ?? '';
            unset($_SERVER['HTTP_AUTHORIZATION']);
            $_SERVER['CONTENT_TYPE'] = 'application/x-www-form-urlencoded';
            $_POST = $body;
            return (new TripAvailabilityController())->$method($params);
        };
        $w = ['seats' => [1 => 3]];
        $p = ['productId' => self::PRODUCT];
        $this->assertFalse($call(null, 'tok123', 'saveWeekly', $p, $w)['success'], 'anonymous');
        $this->assertFalse($call(self::OWNER, 'wrong', 'saveWeekly', $p, $w)['success'], 'CSRF');
        $this->assertFalse($call(self::OTHER, 'tok123', 'saveWeekly', $p, $w)['success'], "other account cannot edit owner's trip");
        $this->assertFalse($call(self::OTHER, 'tok123', 'saveSettings', $p, ['cutoff_hours' => 5])['success']);
        $this->assertFalse($call(self::OTHER, 'tok123', 'saveDay', $p, ['date' => $this->future(), 'capacity' => 3])['success']);
        $this->assertFalse($call(self::OTHER, null, 'show', $p, [])['success'], 'other account cannot read it either');
        $this->assertSame([], $this->db->query('SELECT id FROM trip_availability_weekly WHERE product_id = ?', [self::PRODUCT]));
        $ok = $call(self::OWNER, 'tok123', 'saveWeekly', $p, $w);
        $this->assertTrue($ok['success'], json_encode($ok));
        $this->assertSame(3, (int) $this->db->query('SELECT seats FROM trip_availability_weekly WHERE product_id = ? AND weekday = 1', [self::PRODUCT])[0]['seats']);
        $this->assertTrue($call(self::OWNER, 'tok123', 'saveDay', $p, ['date' => $this->future(), 'capacity' => 4])['success']);
        $this->assertFalse($call(self::OWNER, 'tok123', 'saveDay', $p, ['date' => 'nope', 'capacity' => 4])['success']);
    }

    public function testWidgetIsDenyByDefaultAndOriginRestricted(): void
    {
        $s = $this->svc();
        $this->assertSame("'none'", TripAvailabilityService::frameAncestors($s->widgetSettings(self::OWNER)), 'deny by default');
        $this->assertFalse($s->saveWidgetSettings(self::OWNER, true, 'not a domain; javascript:alert(1); *')['ok'], 'cannot enable without a valid domain');
        $r = $s->saveWidgetSettings(self::OWNER, true, "Example.com\nhttps://www.shop.example.org/page\n*.partner.net\nevil;script-src *");
        $this->assertTrue($r['ok']);
        $this->assertSame(['https://example.com', 'https://www.shop.example.org', 'https://*.partner.net'], $r['settings']['domains']);
        $this->assertSame('https://example.com https://www.shop.example.org https://*.partner.net', TripAvailabilityService::frameAncestors($r['settings']));
        $this->assertSame("'none'", TripAvailabilityService::frameAncestors($s->saveWidgetSettings(self::OWNER, false, 'example.com')['settings']), 'disabled means nobody may frame it');
        $this->assertSame([], $s->widgetSettings(self::OTHER)['domains'], 'settings are per account');
    }
}
