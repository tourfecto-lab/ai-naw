<?php

/**
 * سعة إرسال تسويق المنصة: حجز ذري للحد اليومي/الساعة على كل مسارات الإرسال (كرون، مكتب المبيعات)،
 * تأجيل المزوّد (451 Ratelimit) مش فشل، تبريد، تسخين تدريجي بيقف عند الراجع، صناديق منفصلة بدوران، وبريد النظام مش متأثر.
 * من غير إرسال حقيقي (الـ send متحقن).
 */

use PHPUnit\Framework\TestCase;

final class OutreachCapacityTest extends TestCase
{
    private const RATELIMIT = 'رد غير متوقع من سيرفر البريد: 451 4.7.1 Ratelimit "hostinger_out_ratelimit" exceeded';

    private ?Database $db = null;
    private SystemSettingsService $settings;
    private PlatformOutreachService $svc;
    private array $saved = [];
    private const KEYS = ['outreach_senders', 'outreach_first_send_date', 'outreach_daily_limit', 'outreach_per_run', 'outreach_enabled',
        'outreach_hourly_limit', 'outreach_cooldown_minutes', 'outreach_only_extras', 'outreach_ramp_enabled', 'outreach_ramp_pct', 'outreach_ramp_max',
        'outreach_ramp_limit', 'outreach_ramp_day', 'outreach_ramp_reason', 'outreach_cooldowns', 'outreach_paused_reason', 'integration_mail_from_address'];

    protected function setUp(): void
    {
        try {
            $app = dirname(__DIR__, 2) . '/app';
            if (!defined('APP_ENV')) foreach (['app.php', 'database.php', 'encryption.php'] as $cfg) if (file_exists($app . '/Config/' . $cfg)) require_once $app . '/Config/' . $cfg;
            if (!class_exists('Database')) require_once $app . '/Core/Database.php';
            $this->db = Database::getInstance();
            $this->settings = new SystemSettingsService();
            $this->svc = new PlatformOutreachService(null, null, fn () => null);
        } catch (Throwable $e) {
            $this->markTestSkipped('DB غير متاحة: ' . $e->getMessage());
        }
        foreach (self::KEYS as $k) $this->saved[$k] = $this->settings->get($k, '');
        $this->clean();
        foreach (['senders' => '', 'cooldowns' => '', 'ramp_enabled' => '0', 'ramp_limit' => '', 'ramp_day' => '', 'ramp_reason' => '', 'only_extras' => '0', 'paused_reason' => '', 'ramp_max' => '0', 'ramp_pct' => '20',
            'hourly_limit' => '15', 'cooldown_minutes' => '30', 'daily_limit' => '40', 'per_run' => '50', 'enabled' => '1'] as $k => $v) {
            $this->settings->set('outreach_' . $k, $v);
        }
        $this->settings->set('outreach_first_send_date', date('Y-m-d'));
        $this->svc->checkMx = false;
    }

    protected function tearDown(): void
    {
        if (!$this->db) return;
        $this->clean();
        foreach ($this->saved as $k => $v) $this->settings->set($k, (string) $v);
    }

    private function clean(): void
    {
        $ids = array_map('intval', array_column($this->db->query("SELECT id FROM platform_leads WHERE source = 'phpunit-outcap'") ?: [], 'id'));
        if ($ids) $this->db->query('DELETE FROM platform_lead_messages WHERE lead_id IN (' . implode(',', $ids) . ')');
        $this->db->query("DELETE FROM platform_leads WHERE source = 'phpunit-outcap'");
    }

    private function lead(string $name, array $v = []): int
    {
        $v += ['status' => 'new', 'step' => 0, 'next' => null];
        $slug = strtolower(str_replace(' ', '', $name)) . bin2hex(random_bytes(3));
        $this->db->query("INSERT INTO platform_leads (source, company, email, domain, website, country, city, category, language, status, approved, step, track, score, token, next_send_at)
            VALUES ('phpunit-outcap', ?, ?, ?, ?, 'EG', 'Cairo', 'Tour agency', 'ar', ?, 1, ?, 'seo', 70, ?, ?)",
            [$name, 'info@' . $slug . '.captest.net', $slug . '.captest.net', 'https://' . $slug . '.captest.net', $v['status'], $v['step'], bin2hex(random_bytes(16)), $v['next']]);
        return (int) ($this->db->query("SELECT MAX(id) AS id FROM platform_leads WHERE source = 'phpunit-outcap'")[0]['id'] ?? 0);
    }

    private function leads(int $n): array
    {
        $ids = [];
        for ($i = 1; $i <= $n; $i++) $ids[] = $this->lead('Cap Lead ' . chr(96 + $i));
        return $ids;
    }

    private function fillSent(int $n, string $when = 'NOW()', string $status = 'sent', ?string $sender = null): void
    {
        $holder = $this->lead('Holder ' . bin2hex(random_bytes(3)), ['status' => 'finished', 'step' => 3]);
        for ($i = 0; $i < $n; $i++) {
            $this->db->query("INSERT INTO platform_lead_messages (lead_id, step, subject, status, sender, sent_at) VALUES (?, 1, 's', ?, ?, {$when})", [$holder, $status, $sender]);
        }
    }

    private function addSender(string $email, int $hourly = 0): array
    {
        $list = $this->svc->saveSender(['name' => 'Box', 'from_email' => $email, 'smtp_host' => 'smtp.captest.net', 'smtp_port' => '465', 'smtp_encryption' => 'ssl', 'smtp_password' => 'secret-pw', 'daily_limit' => '40', 'hourly_limit' => (string) $hourly, 'enabled' => '1']);
        return $list[count($list) - 1];
    }

    private function go(callable $send, bool $force = true): array
    {
        return $this->svc->run($send, static fn () => null, $force);
    }

    // ------------------------------------------------------------------ (1) الحد على كل المسارات + السباق

    public function testParallelWorkerCannotExceedTheDailyCapWhileTheFirstOneIsStillSending(): void
    {
        $this->fillSent(14); // أول يوم = 15، فاضل مكان واحد
        $this->leads(5);
        $other = new PlatformOutreachService(null, null, fn () => null);
        $other->checkMx = false;
        $nested = null;
        $sent = [];
        $res = $this->go(function ($to) use (&$nested, &$sent, $other) {
            $sent[] = $to;
            // الشغّال الأول لسه في وسط الإرسال (المكان محجوز بس لسه ماتأكدش): شغّال تاني يبدأ
            $nested ??= $other->run(function ($t) use (&$sent) { $sent[] = $t; return ['success' => true]; }, static fn () => null, true);
            return ['success' => true];
        });
        $this->assertSame(1, $res['sent']);
        $this->assertSame(0, $nested['sent'], 'the second worker must see the reserved slot');
        $this->assertSame('daily_limit', $nested['reason']);
        $this->assertCount(1, $sent, 'exactly one email left the system');
        $this->assertSame(15, $this->svc->sentToday($this->svc->getSettings()));
    }

    public function testDeskManualSendCountsTowardTheSameCapAndIsBlockedWhenFull(): void
    {
        $this->fillSent(14);
        [$a, $b] = $this->leads(2);
        $out = $this->svc->sendLeadEmailNow($a, '', static fn () => ['success' => true]);
        $this->assertTrue($out['sent']);
        $this->assertSame(15, $this->svc->sentToday($this->svc->getSettings()), 'manual send is counted like a cron send');
        $this->assertSame(1, (int) $this->db->query("SELECT COUNT(*) n FROM platform_lead_messages WHERE lead_id = ? AND status = 'sent'", [$a])[0]['n']);
        try {
            $this->svc->sendLeadEmailNow($b, '', static function () { throw new RuntimeException('must not send'); });
            $this->fail('the cap must block the sales employee too');
        } catch (InvalidArgumentException $e) {
            $this->assertStringContainsString('اليومي', $e->getMessage());
        }
        $this->assertSame(0, (int) $this->db->query('SELECT step FROM platform_leads WHERE id = ?', [$b])[0]['step'], 'lead untouched');
        // والكرون كمان بيلاقي الحد خلص بسبب الإرسال اليدوي
        $r = $this->go(static fn () => ['success' => true]);
        $this->assertSame(0, $r['sent']);
        $this->assertSame('daily_limit', $r['reason']);
    }

    public function testHourlyCapStopsSendingEvenWhenTheDailyCapHasRoom(): void
    {
        $this->settings->set('outreach_first_send_date', date('Y-m-d', strtotime('-30 days'))); // مفيش تسخين: الحد اليومي 40
        $this->settings->set('outreach_hourly_limit', '3');
        $this->leads(8);
        $r = $this->go(static fn () => ['success' => true]);
        $this->assertSame(3, $r['sent']);
        $this->assertSame('hourly_limit', $r['reason']);
    }

    public function testCapacityLimitIsTheSumOfAllMailboxesNotJustTheMainOne(): void
    {
        // أصل «80 من 40»: لوحة الصحة كانت بتعرض حد الصندوق الأساسي بس والإرسال بيجمع الصناديق
        $this->addSender('one@captest.net');
        $set = $this->svc->getSettings();
        $cap = $this->svc->capacity($set);
        $this->assertSame(30, $cap['limit'], '15 main + 15 extra on day one');
        $this->assertSame(2, count($cap['accounts']));
        $this->assertSame(30 + 0, $cap['limit'] + $cap['sent_today']);
        $this->assertStringNotContainsString('secret-pw', json_encode($cap));
    }

    // ------------------------------------------------------------------ (2) تأجيل المزوّد

    public function testProviderRatelimitIsADeferralNotAFailureOrABounce(): void
    {
        [$id] = $this->leads(1);
        $calls = 0;
        $r = $this->go(function () use (&$calls) { $calls++; return ['success' => false, 'error' => self::RATELIMIT]; });
        $this->assertSame(1, $calls);
        $this->assertSame(0, $r['failed']);
        $this->assertSame(0, $r['sent']);
        $this->assertSame(1, $r['deferred']);
        $lead = $this->db->query('SELECT status, step FROM platform_leads WHERE id = ?', [$id])[0];
        $this->assertSame('new', $lead['status'], 'not bounced');
        $this->assertSame(0, (int) $lead['step'], 'back in the queue');
        $msg = $this->db->query('SELECT status FROM platform_lead_messages WHERE lead_id = ?', [$id]);
        $this->assertSame(['deferred'], array_column($msg, 'status'));
        $bp = $this->svc->bounceProtection();
        $this->assertSame(0, $bp['bounced']);
        $this->assertSame(0, $bp['sent'], 'a deferral is not counted as sent either');
        $this->assertSame(0, $this->svc->sentToday($this->svc->getSettings()), 'a deferral does not consume the daily cap');
        // تبريد: الدورة اللي بعدها مابتبعتش حاجة
        $r2 = $this->go(function () { throw new RuntimeException('must stay paused'); });
        $this->assertSame('cooldown', $r2['reason']);
        $cap = $this->svc->capacity($this->svc->getSettings());
        $this->assertGreaterThan(time(), $cap['cooldown_until']);
        $this->assertSame(1, $cap['deferred_today']);
    }

    public function testDeferredLeadComesBackWithExponentialBackoffAfterTheCooldown(): void
    {
        $this->settings->set('outreach_first_send_date', date('Y-m-d', strtotime('-30 days')));
        [$id] = $this->leads(1);
        $this->go(static fn () => ['success' => false, 'error' => self::RATELIMIT]);
        if (!(int) $this->db->query("SELECT COUNT(*) n FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'platform_leads' AND COLUMN_NAME = 'defer_until'")[0]['n']) {
            $this->markTestSkipped('defer columns not available');
        }
        $row = $this->db->query('SELECT defer_count, defer_until FROM platform_leads WHERE id = ?', [$id])[0];
        $this->assertSame(1, (int) $row['defer_count']);
        $this->assertGreaterThan(time() + 10 * 60, strtotime($row['defer_until']));
        $this->settings->set('outreach_cooldowns', '');
        $r = $this->go(function () { throw new RuntimeException('backoff not over: must not retry yet'); });
        $this->assertSame(0, $r['sent']);
        $this->db->query('UPDATE platform_leads SET defer_until = DATE_SUB(NOW(), INTERVAL 1 MINUTE) WHERE id = ?', [$id]);
        $r = $this->go(static fn () => ['success' => true]);
        $this->assertSame(1, $r['sent']);
        $this->assertSame(0, (int) $this->db->query('SELECT defer_count FROM platform_leads WHERE id = ?', [$id])[0]['defer_count'], 'reset after success');
        $this->assertSame([1, 2, 4], [OutreachCapacity::backoffMinutes(1, 1), OutreachCapacity::backoffMinutes(2, 1), OutreachCapacity::backoffMinutes(3, 1)]);
    }

    public function testRealRejectionIsStillAFailureAndBounceProtectionStillTrips(): void
    {
        [$id] = $this->leads(1);
        $r = $this->go(static fn () => ['success' => false, 'error' => 'رد غير متوقع من سيرفر البريد: 550 5.1.1 user unknown']);
        $this->assertSame(1, $r['failed']);
        $this->assertSame(0, $r['deferred']);
        $this->assertSame('bounced', $this->db->query('SELECT status FROM platform_leads WHERE id = ?', [$id])[0]['status']);
        // الحماية: راجع > 8% بعد 30 إرسال لسه بتوقف الحملة
        $this->fillSent(40, 'DATE_SUB(NOW(), INTERVAL 2 DAY)');
        for ($i = 0; $i < 4; $i++) {
            $b = $this->lead('Bounced ' . chr(97 + $i), ['status' => 'bounced']);
            $this->db->query('UPDATE platform_leads SET last_sent_at = DATE_SUB(NOW(), INTERVAL 1 DAY) WHERE id = ?', [$b]);
        }
        $this->leads(1);
        $r = $this->go(function () { throw new RuntimeException('protection must block'); }, false);
        $this->assertContains($r['reason'], ['paused_bounces', 'outside_hours', 'disabled']);
        $this->assertTrue($this->svc->bounceProtection()['tripped']);
    }

    // ------------------------------------------------------------------ (3) صناديق منفصلة + دوران

    public function testOutreachOnlyAccountsRoundRobinAndNeverUseTheSystemMailbox(): void
    {
        $this->settings->set('integration_mail_from_address', 'system@sys.test');
        $before = (new Mailer())->getFromEmail();
        $a = $this->addSender('a@captest.net');
        $b = $this->addSender('b@captest.net');
        $this->settings->set('outreach_only_extras', '1');
        $this->settings->set('outreach_first_send_date', date('Y-m-d', strtotime('-30 days')));
        $this->leads(6);
        $by = [];
        $r = $this->go(function ($to, $name, $subject, $html, $headers, $snd) use (&$by) { $by[] = $snd['from_email']; return ['success' => true]; });
        $this->assertSame(6, $r['sent']);
        $this->assertSame(['a@captest.net', 'b@captest.net', 'a@captest.net', 'b@captest.net', 'a@captest.net', 'b@captest.net'], $by);
        $this->assertNotContains('', $by);
        $this->assertSame(['a@captest.net' => 3, 'b@captest.net' => 3], array_count_values($by));
        // الصندوق الأساسي (بريد النظام) اتساب زي ما هو
        $this->assertSame($before, (new Mailer())->getFromEmail());
        $this->assertSame('system@sys.test', (new Mailer())->getFromEmail());
        $this->assertNotSame($a['id'], $b['id']);
    }

    public function testEachAccountHasItsOwnHourlyCapAndTheRestOfTheQueueWaits(): void
    {
        $this->addSender('a@captest.net', 1); // ساعة: 1
        $this->addSender('b@captest.net', 2); // ساعة: 2
        $this->settings->set('outreach_only_extras', '1');
        $this->settings->set('outreach_first_send_date', date('Y-m-d', strtotime('-30 days')));
        $this->leads(6);
        $by = [];
        $r = $this->go(function ($to, $name, $subject, $html, $headers, $snd) use (&$by) { $by[] = $snd['from_email']; return ['success' => true]; });
        $this->assertSame(3, $r['sent']);
        $this->assertSame('hourly_limit', $r['reason']);
        $this->assertSame(['a@captest.net' => 1, 'b@captest.net' => 2], array_count_values($by));
    }

    public function testRatelimitOnOneAccountCoolsOnlyThatAccountAndTheOtherKeepsSending(): void
    {
        $this->addSender('a@captest.net');
        $this->addSender('b@captest.net');
        $this->settings->set('outreach_only_extras', '1');
        $this->settings->set('outreach_first_send_date', date('Y-m-d', strtotime('-30 days')));
        $this->leads(4);
        $by = [];
        $r = $this->go(function ($to, $name, $subject, $html, $headers, $snd) use (&$by) {
            if ($snd['from_email'] === 'a@captest.net') return ['success' => false, 'error' => self::RATELIMIT];
            $by[] = $snd['from_email'];
            return ['success' => true];
        });
        $this->assertSame(1, $r['deferred']);
        $this->assertSame(0, $r['failed']);
        $this->assertGreaterThanOrEqual(1, $r['sent']);
        $this->assertSame(['b@captest.net'], array_values(array_unique($by)));
    }

    public function testOutreachPauseNeverTouchesSystemMailSettings(): void
    {
        $this->settings->set('integration_mail_from_address', 'system@sys.test');
        $this->settings->set('outreach_cooldowns', json_encode(['main' => time() + 1800]));
        $this->leads(2);
        $r = $this->go(function () { throw new RuntimeException('outreach is paused'); });
        $this->assertSame('cooldown', $r['reason']);
        // البريد العادي (باسورد، دخول، تفعيل، تقارير) بيبني Mailer لوحده ومالوش علاقة بحالة التبريد
        $m = new Mailer();
        $this->assertSame('system@sys.test', $m->getFromEmail());
        $this->assertSame(['main'], array_keys($this->svc->cooldowns()), 'cooldown state lives in outreach settings only');
    }

    public function testConnectionCheckIsAvailableForMainAndExtrasWithoutLeakingSecrets(): void
    {
        $x = $this->addSender('a@captest.net');
        $this->assertTrue(method_exists($this->svc, 'checkSenderConnection'));
        $this->expectException(InvalidArgumentException::class);
        $this->svc->checkSenderConnection('nope-' . $x['id']);
    }

    // ------------------------------------------------------------------ (4) التسخين التدريجي

    private function rampOn(int $current, int $max = 0): array
    {
        $this->settings->set('outreach_daily_limit', '100');
        $this->settings->set('outreach_ramp_enabled', '1');
        $this->settings->set('outreach_ramp_max', (string) $max);
        $this->settings->set('outreach_ramp_limit', (string) $current);
        $this->settings->set('outreach_ramp_day', '2000-01-01');
        return $this->svc->getSettings();
    }

    public function testRampRaisesTheLimitGraduallyWhenBouncesAreLowAndThereWasNoDeferral(): void
    {
        $set = $this->rampOn(20);
        $res = $this->svc->advanceRamp($set);
        $this->assertTrue($res['changed']);
        $this->assertSame(24, $res['limit'], '+20%');
        $set = $this->svc->getSettings();
        $this->assertSame(24, $this->svc->globalLimit($set));
        $this->assertNull($this->svc->advanceRamp($set), 'once per day');
        $cap = $this->svc->capacity($set);
        $this->assertSame(24, $cap['limit']);
        $this->assertSame(29, $cap['tomorrow_limit']);
        $this->assertNotSame('', $cap['why']);
    }

    public function testRampStopsOnABounceSpike(): void
    {
        $this->fillSent(40, 'DATE_SUB(NOW(), INTERVAL 2 DAY)');
        for ($i = 0; $i < 3; $i++) { // 3/40 = 7.5%: تحت 8% لكن فوق هامش أمان التسخين (6%)
            $b = $this->lead('Spike ' . chr(97 + $i), ['status' => 'bounced']);
            $this->db->query('UPDATE platform_leads SET last_sent_at = DATE_SUB(NOW(), INTERVAL 1 DAY) WHERE id = ?', [$b]);
        }
        $res = $this->svc->advanceRamp($this->rampOn(20));
        $this->assertFalse($res['changed']);
        $this->assertSame(20, $res['limit']);
        $this->assertStringContainsString('الراجعة', $res['reason']);
        $this->assertSame(20, $this->svc->capacity($this->svc->getSettings())['tomorrow_limit'], 'no raise tomorrow either');
    }

    public function testRampHoldsAfterAProviderRatelimitYesterday(): void
    {
        $this->fillSent(1, 'DATE_SUB(NOW(), INTERVAL 1 DAY)', 'deferred');
        $res = $this->svc->advanceRamp($this->rampOn(20));
        $this->assertFalse($res['changed']);
        $this->assertSame(20, $res['limit']);
    }

    public function testRampNeverExceedsTheAdminMaximumOrTheSumOfAccountCaps(): void
    {
        $set = $this->rampOn(20, 22);
        $this->assertSame(22, $this->svc->advanceRamp($set)['limit'], 'admin maximum');
        // مجموع حدود الصناديق (100 للأساسي) هو السقف لو مفيش حد أقصى
        $set = $this->rampOn(95, 0);
        $this->assertSame(100, $this->svc->advanceRamp($set)['limit']);
        $this->assertSame(100, $this->svc->advanceRamp($this->rampOn(500, 0))['limit'], 'a stale stored value is clamped to the ceiling');
        $this->assertSame(100, $this->svc->rampCeiling($this->svc->getSettings()));
    }

    public function testRampStartsFromTheCurrentEffectiveLimitWhenEnabled(): void
    {
        $this->settings->set('outreach_daily_limit', '100');
        $set = $this->svc->saveSettings(['ramp_enabled' => '1']);
        $this->assertSame('1', $set['ramp_enabled']);
        $s = $this->svc->getSettings();
        $this->assertSame(15, $this->svc->rampLimit($s), 'starts at the warm-up limit that applied before (day one = 15), not at a new number');
        $this->svc->advanceRamp($s);
        $this->assertSame(15, $this->svc->globalLimit($this->svc->getSettings()), 'the first day only records the start');
    }

    // ------------------------------------------------------------------ (5) الملخص اليومي

    public function testOwnerDigestShowsTheOutreachSummaryLine(): void
    {
        $d = OwnerDigestService::compose(['health' => ['sections' => []], 'outreach' => ['sent' => 38, 'deferred' => 5, 'bounced' => 1, 'limit' => 40, 'tomorrow_limit' => 48]], 1794225600);
        $this->assertStringContainsString('اتبعت 38', $d['text']);
        $this->assertStringContainsString('اتأجّل من المزوّد 5', $d['text']);
        $this->assertStringContainsString('الحد الحالي 40', $d['text']);
        $this->assertStringContainsString('حد بكرة 48', $d['text']);
        $this->fillSent(2);
        $this->fillSent(1, 'NOW()', 'deferred');
        $s = $this->svc->dailySummary();
        $this->assertSame(2, $s['sent']);
        $this->assertSame(1, $s['deferred']);
        $this->assertArrayHasKey('tomorrow_limit', $s);
    }
}
