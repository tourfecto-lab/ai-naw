<?php

/**
 * صناديق إرسال إضافية: إضافة وتعديل من غير ما الباسورد يظهر، وتوزيع الإرسال بينها بحد يومي وتسخين لكل صندوق،
 * ومتابعة الشركة من نفس الصندوق اللي بعتلها أول رسالة. من غير إرسال حقيقي (الـ send متحقن).
 */

use PHPUnit\Framework\TestCase;

final class OutreachSendersTest extends TestCase
{
    private ?Database $db = null;
    private SystemSettingsService $settings;
    private PlatformOutreachService $svc;
    private array $saved = [];
    private const KEYS = ['outreach_senders', 'outreach_first_send_date', 'outreach_daily_limit', 'outreach_per_run', 'outreach_enabled'];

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
        $this->settings->set('outreach_senders', '');
        $this->settings->set('outreach_first_send_date', date('Y-m-d'));
        $this->settings->set('outreach_daily_limit', '40');
        $this->settings->set('outreach_per_run', '50');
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
        $ids = array_map('intval', array_column($this->db->query("SELECT id FROM platform_leads WHERE source = 'phpunit-senders'") ?: [], 'id'));
        if ($ids) $this->db->query('DELETE FROM platform_lead_messages WHERE lead_id IN (' . implode(',', $ids) . ')');
        $this->db->query("DELETE FROM platform_leads WHERE source = 'phpunit-senders'");
    }

    private function lead(string $name, array $v = []): int
    {
        $v += ['status' => 'new', 'step' => 0, 'next' => null];
        $slug = strtolower(str_replace(' ', '', $name));
        $this->db->query("INSERT INTO platform_leads (source, company, email, domain, website, country, city, category, language, status, approved, step, track, score, token, next_send_at)
            VALUES ('phpunit-senders', ?, ?, ?, ?, 'EG', 'Cairo', 'Tour agency', 'ar', ?, 1, ?, 'seo', 70, ?, ?)",
            [$name, 'info@' . $slug . '.sendtest.net', $slug . '.sendtest.net', 'https://' . $slug . '.sendtest.net', $v['status'], $v['step'], bin2hex(random_bytes(16)), $v['next']]);
        return (int) ($this->db->query("SELECT MAX(id) AS id FROM platform_leads WHERE source = 'phpunit-senders'")[0]['id'] ?? 0);
    }

    private function fillMainToday(int $n): void
    {
        $holder = $this->lead('Holder Tours', ['status' => 'finished', 'step' => 3]);
        for ($i = 0; $i < $n; $i++) {
            $this->db->query("INSERT INTO platform_lead_messages (lead_id, step, subject, status, sent_at) VALUES (?, 1, 's', 'sent', NOW())", [$holder]);
        }
    }

    private function addSender(string $email = 'sara@sendtest.net'): array
    {
        $list = $this->svc->saveSender(['name' => 'Sara', 'from_email' => $email, 'smtp_host' => 'smtp.sendtest.net', 'smtp_port' => '465', 'smtp_encryption' => 'ssl', 'smtp_password' => 'secret-pw', 'daily_limit' => '40', 'enabled' => '1']);
        return $list[count($list) - 1];
    }

    /** @return array{0:array,1:array} [res, [leadId => senderEmail]] */
    private function runAndCollect(): array
    {
        $by = [];
        $res = $this->svc->run(function ($to, $name, $subject, $html, $headers, $snd = null) use (&$by) {
            $by[$to] = $snd['from_email'] ?? '';
            return ['success' => true];
        }, static fn () => null, true);
        return [$res, $by];
    }

    public function testSenderIsStoredEncryptedAndNeverListedWithItsPassword(): void
    {
        $s = $this->addSender();
        $this->assertTrue($s['password_set']);
        $this->assertArrayNotHasKey('smtp_password', $s);
        $this->assertStringNotContainsString('secret-pw', (string) $this->settings->get('outreach_senders', ''), 'stored encrypted, not in clear text');
        $this->assertStringNotContainsString('secret-pw', json_encode($this->svc->listSenders()));
        // تعديل من غير باسورد: القديم يفضل
        $edited = $this->svc->saveSender(['id' => $s['id'], 'name' => 'Sara M', 'from_email' => 'sara@sendtest.net', 'smtp_host' => 'smtp.sendtest.net', 'smtp_password' => '']);
        $this->assertTrue($edited[0]['password_set']);
        $this->assertSame('Sara M', $edited[0]['name']);
    }

    public function testBadSendersAreRejected(): void
    {
        $this->addSender();
        foreach ([
            ['from_email' => 'not-an-email', 'smtp_host' => 'smtp.x.net', 'smtp_password' => 'p'],
            ['from_email' => 'a@x.net', 'smtp_host' => '', 'smtp_password' => 'p'],
            ['from_email' => 'a@x.net', 'smtp_host' => 'bad host!', 'smtp_password' => 'p'],
            ['from_email' => 'a@x.net', 'smtp_host' => 'smtp.x.net', 'smtp_password' => ''],
            ['from_email' => 'SARA@sendtest.net', 'smtp_host' => 'smtp.x.net', 'smtp_password' => 'p'],
        ] as $in) {
            try {
                $this->svc->saveSender($in);
                $this->fail('should reject ' . json_encode($in));
            } catch (InvalidArgumentException $e) {
                $this->assertNotSame('', $e->getMessage());
            }
        }
        $this->assertCount(1, $this->svc->listSenders());
    }

    public function testExtraMailboxTakesOverWhenMainIsFullAndStopsAtItsOwnWarmUpCap(): void
    {
        $extra = $this->addSender();
        $this->fillMainToday(15); // الأساسي: أول يوم = 15 وخلصت
        $ids = [];
        for ($i = 1; $i <= 20; $i++) $ids[] = $this->lead('Lead Number ' . chr(96 + $i));
        [$res, $by] = $this->runAndCollect();
        $this->assertSame(15, $res['sent'], 'the extra mailbox is on its first day: 15 only');
        $this->assertSame(['sara@sendtest.net'], array_values(array_unique($by)));
        $row = $this->db->query('SELECT sender FROM platform_lead_messages WHERE lead_id = ? ORDER BY id DESC LIMIT 1', [$ids[0]])[0] ?? null;
        $this->assertSame('sara@sendtest.net', $row['sender'] ?? null);
        $this->assertSame(15, $this->svc->listSenders()[0]['sent_today']);
        [$res2] = $this->runAndCollect();
        $this->assertSame('daily_limit', $res2['reason'], 'everything is used up for today');
        $this->assertSame($extra['id'], $this->svc->listSenders()[0]['id']);
    }

    public function testWorkIsSplitAcrossMailboxesAndFollowUpsStayWithTheirSender(): void
    {
        $this->addSender();
        $first = $this->lead('Followed Tours', ['status' => 'contacted', 'step' => 1, 'next' => date('Y-m-d H:i:s', time() - 60)]);
        $this->db->query("INSERT INTO platform_lead_messages (lead_id, step, subject, status, sent_at, sender) VALUES (?, 1, 's', 'sent', DATE_SUB(NOW(), INTERVAL 1 MINUTE), 'sara@sendtest.net')", [$first]);
        for ($i = 1; $i <= 10; $i++) $this->lead('Fresh Lead ' . chr(96 + $i));
        [$res, $by] = $this->runAndCollect();
        $this->assertSame(11, $res['sent']);
        $this->assertSame('sara@sendtest.net', $by['info@followedtours.sendtest.net'], 'the follow-up comes from the same mailbox as message 1');
        $this->assertContains('sara@sendtest.net', $by);
        $this->assertGreaterThan(1, count(array_unique($by)), 'new companies are spread over more than one mailbox');
    }

    public function testDisabledMailboxIsNeverUsed(): void
    {
        $s = $this->addSender();
        $this->svc->saveSender(['id' => $s['id'], 'from_email' => 'sara@sendtest.net', 'smtp_host' => 'smtp.sendtest.net', 'enabled' => '0']);
        $this->fillMainToday(15);
        $this->lead('Only Lead');
        [$res] = $this->runAndCollect();
        $this->assertSame('daily_limit', $res['reason']);
        $this->assertTrue($this->svc->deleteSender($s['id']));
        $this->assertFalse($this->svc->deleteSender($s['id']));
    }

    public function testTotalDailyLimitIsTheSumOfMailboxes(): void
    {
        $before = $this->svc->stats()['today']['limit'];
        $this->addSender();
        $this->assertSame($before + 15, $this->svc->stats()['today']['limit']);
    }
}
