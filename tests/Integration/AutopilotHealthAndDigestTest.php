<?php

use PHPUnit\Framework\TestCase;

/**
 * الطيار الآلي: صدق شدة الصحة (تكامل اختياري ناقص = warn، حماية تلقائية = protected)،
 * تنبيه حلقة الأخطاء (واحد، وبيتقفل لوحده)، وإرسال ملخص المالك (مرة في اليوم، بره ساعات الهدوء، صمت لو كله تمام).
 */
final class AutopilotHealthAndDigestTest extends TestCase
{
    private Database $db;
    private array $logBackup = [];
    private array $envBackup = [];
    private array $settingsBackup = [];

    protected function setUp(): void
    {
        $this->db = Database::getInstance();
        // قيم الإعدادات اللي هنغيّرها: نرجّعها زي ما كانت (اختبارات تانية بتشارك نفس القاعدة)
        $this->settingsBackup = $this->db->query("SELECT * FROM system_settings WHERE setting_key IN ('outreach_enabled','outreach_paused_reason','owner_digest_enabled','owner_digest_last_sent','admin_alerts_enabled')");
        $this->db->query("DELETE FROM system_settings WHERE setting_key IN ('outreach_enabled','outreach_paused_reason','owner_digest_enabled','owner_digest_last_sent','admin_alerts_enabled')");
        $this->db->query("DELETE FROM admin_alerts WHERE alert_key LIKE 'autopilot.%'");
        (new SystemSettingsService())->set('admin_alerts_enabled', '0'); // مفيش إرسال حقيقي في الاختبار
    }

    protected function tearDown(): void
    {
        $this->db->query("DELETE FROM system_settings WHERE setting_key IN ('outreach_enabled','outreach_paused_reason','owner_digest_enabled','owner_digest_last_sent','admin_alerts_enabled')");
        $this->db->query("DELETE FROM admin_alerts WHERE alert_key LIKE 'autopilot.%'");
        foreach ($this->settingsBackup as $r) {
            $this->db->query('INSERT INTO system_settings (setting_key, setting_value, is_secret, category) VALUES (?, ?, ?, ?)', [$r['setting_key'], $r['setting_value'], $r['is_secret'], $r['category']]);
        }
        foreach ($this->envBackup as $k => [$env, $e, $srv]) {
            $env === false ? putenv($k) : putenv($k . '=' . $env);
            $e === null ? null : $_ENV[$k] = $e;
            $srv === null ? null : $_SERVER[$k] = $srv;
        }
        $this->envBackup = [];
        foreach ($this->logBackup as $file => $content) {
            $content === null ? @unlink($file) : file_put_contents($file, $content);
        }
    }

    private function checkMap(array $section): array
    {
        $m = [];
        foreach ($section['checks'] as $c) {
            $m[$c['key']] = $c;
        }
        return $m;
    }

    public function testUnconfiguredOwnerChoiceIntegrationIsWarnNotFail(): void
    {
        foreach (['PAYMOB_API_KEY', 'PAYMOB_INTEGRATION_ID', 'PAYMOB_IFRAME_ID', 'PAYMOB_HMAC_SECRET'] as $k) {
            // نحفظ القيم الأصلية ونرجّعها في tearDown (اختبارات Paymob التانية محتاجاها)
            $this->envBackup[$k] = [getenv($k), $_ENV[$k] ?? null, $_SERVER[$k] ?? null];
            putenv($k);
            unset($_ENV[$k], $_SERVER[$k]);
        }
        if (IntegrationManager::isConfigured('paymob')) {
            $this->markTestSkipped('Paymob is configured in this environment');
        }
        $sec = (new PlatformHealthService($this->db, dirname(__DIR__, 2)))->integrations();
        $m = $this->checkMap($sec);
        $this->assertArrayHasKey('integrations_owner_choice', $m);
        $this->assertSame('warn', $m['integrations_owner_choice']['status']);
        $this->assertStringContainsString('Paymob', $m['integrations_owner_choice']['message']);
        $this->assertNotEmpty($m['integrations_owner_choice']['action']);
        // Paymob لوحده مايبقاش سبب fail في "التكاملات الأساسية"
        $this->assertStringNotContainsString('Paymob', $m['integrations_required']['message']);
    }

    public function testBounceAutoPauseShowsAsProtectedNotAProblem(): void
    {
        new PlatformOutreachService(); // بيجهّز جداول الحملة في قاعدة الاختبار فقط
        $s = new SystemSettingsService();
        $s->set('outreach_enabled', '0');
        $s->set('outreach_paused_reason', 'bounces');
        $cron = ['jobs' => [['key' => 'platform_outreach', 'status' => 'ok', 'message' => '']], 'checks' => [['status' => 'ok']]];
        $sec = (new PlatformHealthService($this->db, dirname(__DIR__, 2)))->outreach($cron);
        $m = $this->checkMap($sec);
        $this->assertSame('protected', $m['outreach_enabled']['status']);
        $this->assertSame('protected', $m['outreach_bounces']['status']);
        $this->assertNotSame('warn', $m['outreach_approval']['status']); // مفيش «مستنية موافقتك» وهي موقوفة حماية
        $this->assertNotSame('fail', $m['outreach_enabled']['status']);
    }

    public function testReportCountsKeepProtectedSeparateAndOverallIgnoresIt(): void
    {
        $r = (new PlatformHealthService($this->db, dirname(__DIR__, 2)))->report();
        $this->assertArrayHasKey('protected', $r['counts']);
        $expected = $r['counts']['fail'] > 0 ? 'fail' : ($r['counts']['warn'] > 0 ? 'warn' : 'ok');
        $this->assertSame($expected, $r['overall']);
    }

    private function useLogWithLoop(int $n, int $ageSeconds): void
    {
        $root = defined('ROOT_PATH') ? ROOT_PATH : dirname(__DIR__, 2);
        $dir = $root . '/storage/logs';
        @mkdir($dir, 0777, true);
        $file = $dir . '/app.log';
        if (!array_key_exists($file, $this->logBackup)) {
            $this->logBackup[$file] = is_file($file) ? file_get_contents($file) : null;
        }
        $lines = '';
        for ($i = 0; $i < $n; $i++) {
            $lines .= '[' . date('Y-m-d H:i:s', time() - $ageSeconds - $i % 20) . '] [error] Query Error {"message":"Duplicate entry \'5\' for key \'u\' in INSERT INTO google_reviews"}' . "\n";
        }
        file_put_contents($file, $lines);
    }

    public function testErrorLoopRaisesOneDeduplicatedAlertThatClearsWhenLoopStops(): void
    {
        $this->useLogWithLoop(96, 30);
        $svc = new AdminAlertService($this->db);
        $svc->run();
        $svc->run();
        $open = $this->db->query("SELECT * FROM admin_alerts WHERE alert_key LIKE 'autopilot.errorloop.%' AND status = 'open'");
        $this->assertCount(1, $open);
        $this->assertStringContainsString('96', $open[0]['title']);
        $this->assertStringContainsString('google_reviews', $open[0]['body']);
        $this->assertSame(2, (int) $open[0]['occurrences']);
        // الخام (app_errors) مايفتحش تنبيه تاني
        $this->assertSame([], $this->db->query("SELECT id FROM admin_alerts WHERE alert_key = 'health.app_errors' AND status = 'open'"));

        $this->useLogWithLoop(96, 3600); // الغلط وقف من ساعة
        $svc->run();
        $this->assertSame([], $this->db->query("SELECT id FROM admin_alerts WHERE alert_key LIKE 'autopilot.errorloop.%' AND status = 'open'"));
        $this->assertCount(1, $this->db->query("SELECT id FROM admin_alerts WHERE alert_key LIKE 'autopilot.errorloop.%' AND status = 'resolved'"));
    }

    private function sentinelHealth(array $checks): array
    {
        return ['sections' => ['x' => ['title' => 'T', 'checks' => $checks]]];
    }

    public function testDigestSilentWhenNothingNeedsOwnerAndSendsOncePerDayOutsideQuietHours(): void
    {
        $calls = 0;
        $sender = function ($subject, $html, $text) use (&$calls) {
            $calls++;
            return ['sent' => true];
        };
        $noon = (int) (new DateTimeImmutable('2026-11-09 12:00', new DateTimeZone('Africa/Cairo')))->getTimestamp();

        // 1) كله تمام: صمت
        $svc = new OwnerDigestService($this->db, $sender, $noon);
        $r = $svc->runDaily($this->sentinelHealth([['key' => 'a', 'label' => 'A', 'status' => 'ok', 'message' => '', 'action' => null]]));
        $this->assertFalse($r['sent']);
        $this->assertSame('nothing_needs_owner', $r['reason']);
        $this->assertSame(0, $calls);

        $bad = $this->sentinelHealth([['key' => 'integrations_required', 'label' => 'التكاملات', 'status' => 'fail', 'message' => 'ناقص', 'action' => 'حط المفاتيح']]);

        // 2) ساعات الهدوء (23:00 بتوقيت القاهرة)
        $night = (int) (new DateTimeImmutable('2026-11-09 23:00', new DateTimeZone('Africa/Cairo')))->getTimestamp();
        $r = (new OwnerDigestService($this->db, $sender, $night))->runDaily($bad);
        $this->assertSame('quiet_hours', $r['reason']);
        $this->assertSame(0, $calls);

        // 3) بالنهار: يتبعت مرة، وبعدها لأ
        $r = $svc->runDaily($bad);
        $this->assertTrue($r['sent']);
        $this->assertSame(1, $r['items']);
        $this->assertSame(1, $calls);
        $r = $svc->runDaily($bad);
        $this->assertSame('already_sent_today', $r['reason']);
        $this->assertSame(1, $calls);
    }

    public function testDigestCanBeDisabled(): void
    {
        (new SystemSettingsService())->set('owner_digest_enabled', '0');
        $r = (new OwnerDigestService($this->db, fn () => ['sent' => true], time()))->runDaily($this->sentinelHealth([]));
        $this->assertSame('disabled', $r['reason']);
    }
}
