<?php

use PHPUnit\Framework\TestCase;

/**
 * التقرير الشهري: الفترة، الأرقام، الشرح (بس لما الأرقام تدعمه)، حالة "مفيش بيانات"،
 * والإرسال من الكرون (مرة واحدة لكل عميل في الشهر، لا إيميل غير مؤكد، لا حساب من غير نشاط، لا فريق).
 */
final class MonthlyReportServiceTest extends TestCase
{
    private Database $db;
    /** @var int[] */
    private array $users = [];
    private int $siteSeq = 0;

    protected function setUp(): void
    {
        $this->db = Database::getInstance();
    }

    protected function tearDown(): void
    {
        foreach ($this->users as $uid) {
            $this->db->query('DELETE FROM site_daily_stats WHERE website_id IN (SELECT id FROM generated_websites WHERE user_id = ?)', [$uid]);
            $this->db->query('DELETE FROM site_daily_sources WHERE website_id IN (SELECT id FROM generated_websites WHERE user_id = ?)', [$uid]);
            $this->db->query('DELETE FROM generated_websites WHERE user_id = ?', [$uid]);
            $this->db->query('DELETE FROM bookings WHERE user_id = ?', [$uid]);
            $this->db->query('DELETE FROM crm_products WHERE user_id = ?', [$uid]);
            $this->db->query('DELETE FROM reviews WHERE user_id = ?', [$uid]);
            $this->db->query('DELETE FROM monthly_report_log WHERE user_id = ?', [$uid]);
            $this->db->query('DELETE FROM monthly_report_settings WHERE user_id = ?', [$uid]);
            $this->db->query('DELETE FROM users WHERE id = ? OR owner_user_id = ?', [$uid, $uid]);
        }
        $this->users = [];
    }

    private function user(array $o = []): int
    {
        $email = 'mr-' . uniqid('', true) . '@test.local';
        $id = (int) $this->db->query(
            "INSERT INTO users (email, password_hash, company_name, role, status, email_verified, language, owner_user_id, created_at)
             VALUES (?, 'x', 'MR Test', 'manager', 'active', ?, ?, ?, '2026-01-01 00:00:00')",
            [$email, $o['verified'] ?? 1, $o['lang'] ?? 'ar', $o['owner'] ?? null]
        );
        $this->users[] = $id;
        return $id;
    }

    private function product(int $uid): int
    {
        return (int) $this->db->query("INSERT INTO crm_products (user_id, name, price, currency, is_active) VALUES (?, 'Trip', 100, 'USD', 1)", [$uid]);
    }

    private function bookings(int $uid, int $n, string $at, float $amount = 100, string $status = 'confirmed'): void
    {
        $pid = (int) ($this->db->query('SELECT id FROM crm_products WHERE user_id = ? LIMIT 1', [$uid])[0]['id'] ?? 0) ?: $this->product($uid);
        for ($i = 0; $i < $n; $i++) {
            $this->db->query(
                "INSERT INTO bookings (booking_reference, user_id, product_id, customer_name, customer_phone, start_date, adults_count, children_count, total_amount, currency, status, source, created_at)
                 VALUES (?, ?, ?, 'Guest', '+201000000000', '2026-12-20', 2, 0, ?, 'USD', ?, 'direct', ?)",
                [uniqid('MR', true), $uid, $pid, $amount, $status, $at]
            );
        }
    }

    private function site(int $uid): int
    {
        return (int) $this->db->query("INSERT INTO generated_websites (user_id, slug, content_json) VALUES (?, ?, '{}')", [$uid, 'mr-' . uniqid() . (++$this->siteSeq)]);
    }

    private function visitors(int $siteId, string $day, int $visitors, string $source = 'search'): void
    {
        $this->db->query('INSERT INTO site_daily_stats (website_id, day, views, visitors) VALUES (?, ?, ?, ?)', [$siteId, $day, $visitors * 2, $visitors]);
        $this->db->query('INSERT INTO site_daily_sources (website_id, day, source, views) VALUES (?, ?, ?, ?)', [$siteId, $day, $source, $visitors * 2]);
    }

    private function now(string $date): DateTimeImmutable
    {
        return new DateTimeImmutable($date . ' 12:00:00', new DateTimeZone('Africa/Cairo'));
    }

    public function testPeriodIsLastClosedMonthAndHandlesYearEdge(): void
    {
        $p = MonthlyReportService::period($this->now('2026-11-02'));
        $this->assertSame('2026-10', $p['key']);
        $this->assertSame('2026-09', $p['prev_key']);
        $this->assertSame('2026-10-01', $p['day_from']);
        $this->assertSame('2026-11-01', $p['day_to']);
        $j = MonthlyReportService::period($this->now('2026-01-03'));
        $this->assertSame('2025-12', $j['key']);
        $this->assertSame('2025-11', $j['prev_key']);
    }

    public function testDeltaGivesNoPercentOnTinyBase(): void
    {
        $this->assertNull(MonthlyReportService::delta(4, 1, 3)['pct']);
        $this->assertSame(100.0, MonthlyReportService::delta(6, 3, 3)['pct']);
        $this->assertNull(MonthlyReportService::delta(5, 0, 3)['pct']);
    }

    public function testNewAccountShowsFriendlyMessageNotEmptyTable(): void
    {
        $uid = $this->user();
        $svc = new MonthlyReportService();
        $r = $svc->build($uid, 'ar', $this->now('2026-11-02'));
        $this->assertFalse($r['has_data']);
        $this->assertSame([], $r['rows']);
        $html = $svc->renderHtml($r);
        $this->assertStringContainsString('لسه مفيش نشاط كفاية', $html);
        $this->assertStringNotContainsString('<table', $html);
    }

    public function testBookingsGrowthIsExplainedOnlyWithSupportingData(): void
    {
        $uid = $this->user();
        $this->bookings($uid, 3, '2026-09-10 10:00:00');
        $this->bookings($uid, 6, '2026-10-10 10:00:00');
        $site = $this->site($uid);
        $this->visitors($site, '2026-09-10', 100, 'search');
        $this->visitors($site, '2026-10-10', 160, 'search');
        $r = (new MonthlyReportService())->build($uid, 'ar', $this->now('2026-11-02'));
        $text = implode(' | ', $r['insights']);
        $this->assertStringContainsString('زادت الحجوزات 100%', $text);
        $this->assertStringContainsString('بالتزامن مع زيادة زيارات موقعك 60%', $text);
        $this->assertStringContainsString('محركات البحث', $text);
        $this->assertStringNotContainsString('بسبب', $text, 'never claim a cause');
    }

    public function testNoVisitorLinkWhenVisitorsDidNotMove(): void
    {
        $uid = $this->user();
        $this->bookings($uid, 3, '2026-09-10 10:00:00');
        $this->bookings($uid, 6, '2026-10-10 10:00:00');
        $site = $this->site($uid);
        $this->visitors($site, '2026-09-10', 100);
        $this->visitors($site, '2026-10-10', 102);
        $text = implode(' | ', (new MonthlyReportService())->build($uid, 'ar', $this->now('2026-11-02'))['insights']);
        $this->assertStringContainsString('زادت الحجوزات', $text);
        $this->assertStringNotContainsString('بالتزامن', $text);
    }

    public function testSmallNumbersHaveNoPercentage(): void
    {
        $uid = $this->user();
        $this->bookings($uid, 1, '2026-09-10 10:00:00');
        $this->bookings($uid, 4, '2026-10-10 10:00:00');
        $text = implode(' | ', (new MonthlyReportService())->build($uid, 'ar', $this->now('2026-11-02'))['insights']);
        $this->assertStringContainsString('أرقام صغيرة', $text);
        $this->assertStringNotContainsString('300', $text);
    }

    public function testRevenueDifferenceFromBookingValueWhenCountFlat(): void
    {
        $uid = $this->user();
        $this->bookings($uid, 4, '2026-09-10 10:00:00', 100);
        $this->bookings($uid, 4, '2026-10-10 10:00:00', 150);
        $text = implode(' | ', (new MonthlyReportService())->build($uid, 'ar', $this->now('2026-11-02'))['insights']);
        $this->assertStringContainsString('إيراد الحجوزات المؤكدة زاد 50%', $text);
        $this->assertStringContainsString('قيمة الحجز الواحد', $text);
    }

    public function testEnglishReportIsLtrAndEscaped(): void
    {
        $uid = $this->user(['lang' => 'en']);
        $this->bookings($uid, 3, '2026-10-10 10:00:00');
        $svc = new MonthlyReportService();
        $r = $svc->build($uid, null, $this->now('2026-11-02'));
        $this->assertSame('en', $r['lang']);
        $html = $svc->renderHtml($r);
        $this->assertStringContainsString('dir="ltr"', $html);
        $this->assertStringContainsString('October 2026', $html);
        $this->assertStringNotContainsString('<script', $html);
    }

    public function testSettingsRoundTripAndDefaults(): void
    {
        $uid = $this->user();
        $svc = new MonthlyReportService();
        $d = $svc->settings($uid);
        $this->assertSame(1, $d['enabled']);
        $this->assertFalse($d['saved']);
        $this->assertTrue($svc->save($uid, ['enabled' => 0, 'language' => 'en'])['ok']);
        $s = $svc->settings($uid);
        $this->assertSame(0, $s['enabled']);
        $this->assertSame('en', $s['language']);
    }

    public function testCronSendsOnceAndRespectsEligibility(): void
    {
        $sent = [];
        $svc = new MonthlyReportService(null, function ($to, $subject, $html) use (&$sent) {
            $sent[] = $to;
            return ['success' => true];
        });
        $good = $this->user();
        $this->bookings($good, 3, '2026-10-10 10:00:00');
        $unverified = $this->user(['verified' => 0]);
        $this->bookings($unverified, 3, '2026-10-10 10:00:00');
        $disabled = $this->user();
        $this->bookings($disabled, 3, '2026-10-10 10:00:00');
        $svc->save($disabled, ['enabled' => 0, 'language' => 'ar']);
        $team = $this->user(['owner' => $good]);
        $quiet = $this->user();

        $emailOf = fn (int $id) => (string) $this->db->query('SELECT email FROM users WHERE id = ?', [$id])[0]['email'];
        $r1 = $svc->runDue($this->now('2026-11-02'));
        $mine = array_values(array_intersect($sent, array_map($emailOf, [$good, $unverified, $disabled, $team, $quiet])));
        $this->assertSame([$emailOf($good)], $mine, 'only the verified, enabled, active owner is mailed');
        $this->assertGreaterThanOrEqual(1, $r1['sent']);
        $this->assertSame('skipped_no_activity', $this->db->query('SELECT status FROM monthly_report_log WHERE user_id = ? AND period = ?', [$quiet, '2026-10'])[0]['status']);
        $this->assertSame([], $this->db->query('SELECT 1 FROM monthly_report_log WHERE user_id = ?', [$unverified]));

        $before = count($sent);
        $svc->runDue($this->now('2026-11-02'));
        $svc->runDue($this->now('2026-11-03'));
        $this->assertCount($before, $sent, 'reruns never double-send');
    }

    public function testCronDoesNothingOutsideWindow(): void
    {
        $sent = 0;
        $svc = new MonthlyReportService(null, function () use (&$sent) {
            $sent++;
            return ['success' => true];
        });
        $uid = $this->user();
        $this->bookings($uid, 3, '2026-10-10 10:00:00');
        $r = $svc->runDue($this->now('2026-11-04'));
        $this->assertFalse($r['window']);
        $this->assertSame(0, $sent);
        $this->assertSame([], $this->db->query('SELECT 1 FROM monthly_report_log WHERE user_id = ?', [$uid]));
    }

    public function testFailedSendIsRetriedUpToThreeAttempts(): void
    {
        $calls = 0;
        $svc = new MonthlyReportService(null, function () use (&$calls) {
            $calls++;
            return ['success' => false, 'error' => 'smtp down'];
        });
        $uid = $this->user();
        $this->bookings($uid, 3, '2026-10-10 10:00:00');
        $svc->runDue($this->now('2026-11-01'));
        $svc->runDue($this->now('2026-11-02'));
        $svc->runDue($this->now('2026-11-03'));
        $svc->runDue($this->now('2026-11-03'));
        $row = $this->db->query('SELECT status, attempts FROM monthly_report_log WHERE user_id = ? AND period = ?', [$uid, '2026-10'])[0];
        $this->assertSame('failed', $row['status']);
        $this->assertSame(3, (int) $row['attempts']);
        $callsForUser = $calls; // other test users may exist in shared DB, so only check our row stopped growing
        $svc->runDue($this->now('2026-11-03'));
        $this->assertSame(3, (int) $this->db->query('SELECT attempts FROM monthly_report_log WHERE user_id = ? AND period = ?', [$uid, '2026-10'])[0]['attempts']);
        $this->assertSame($callsForUser, $calls);
    }

    public function testHealthCheckLineAndCronEntryExist(): void
    {
        $checks = (new PlatformHealthService())->errors()['checks'];
        $keys = array_column($checks, 'key');
        $this->assertContains('monthly_report', $keys);

        $schedule = require dirname(__DIR__, 2) . '/cron/schedule.php';
        $this->assertArrayHasKey('monthly_report', $schedule);
        $this->assertFileExists(dirname(__DIR__, 2) . '/cron/' . $schedule['monthly_report']['file']);
        $this->assertSame('1-3', explode(' ', $schedule['monthly_report']['when'])[2]);
    }
}
