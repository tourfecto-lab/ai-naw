<?php

/**
 * فحص موقع ← شركة في المكتب: الموقع بيتحفظ كشركة ويتفحص، الرسالة الرسمية بتتبني بلينك التقرير، والإيميل بيتبعت فورًا مرة واحدة بس.
 */

use PHPUnit\Framework\TestCase;

final class SiteScanLeadTest extends TestCase
{
    private ?Database $db = null;
    private const DOMAIN = 'phpunit-scanlead.test';

    protected function setUp(): void
    {
        try {
            $app = dirname(__DIR__, 2) . '/app';
            if (!defined('APP_ENV')) foreach (['app.php', 'database.php', 'encryption.php'] as $cfg) if (file_exists($app . '/Config/' . $cfg)) require_once $app . '/Config/' . $cfg;
            if (!class_exists('Database')) require_once $app . '/Core/Database.php';
            $this->db = Database::getInstance();
        } catch (Throwable $e) {
            $this->markTestSkipped('DB غير متاحة: ' . $e->getMessage());
        }
        // الخدمة بتنشئ جداولها أول ما تتبني؛ من غير كده clean() بيفشل لو الاختبار ده أول واحد يلمس platform_leads
        $this->svc();
        $this->clean();
    }

    protected function tearDown(): void
    {
        if ($this->db) $this->clean();
    }

    private function clean(): void
    {
        $ids = array_map('intval', array_column($this->db->query('SELECT id FROM platform_leads WHERE domain = ?', [self::DOMAIN]) ?: [], 'id'));
        if ($ids) {
            $in = implode(',', $ids);
            $this->db->query("DELETE FROM platform_lead_messages WHERE lead_id IN ($in)");
            $this->db->query("DELETE FROM platform_desk_actions WHERE lead_id IN ($in)");
        }
        $this->db->query('DELETE FROM platform_leads WHERE domain = ?', [self::DOMAIN]);
    }

    private function svc(): PlatformOutreachService
    {
        $html = '<html><head><title>Scan Lead Tours</title></head><body>Day tours. <a href="https://wa.me/201000000999">wa</a></body></html>';
        $svc = new PlatformOutreachService(null, null, fn (string $u) => ['body' => $html, 'url' => $u]);
        $svc->places = fn () => ['candidates' => []];
        $svc->probe = fn () => 'error';
        $svc->checkMx = false;
        return $svc;
    }

    public function testPrepareSavesTheSiteAsACompanyAndBuildsBothMessages(): void
    {
        $svc = $this->svc();
        $r = $svc->scanLeadPrepare(['url' => self::DOMAIN, 'name' => 'Scan Lead Tours', 'email' => 'info@' . self::DOMAIN, 'phone' => '+20 100 000 0999'], ['name' => 'Sara']);
        $this->assertGreaterThan(0, $r['lead_id']);
        $row = $this->db->query('SELECT * FROM platform_leads WHERE id = ?', [$r['lead_id']])[0];
        $this->assertSame('site_scan', $row['source']);
        $this->assertSame('info@' . self::DOMAIN, $row['email']);
        $this->assertSame(0, (int) $row['step']);
        $this->assertSame(0, (int) $row['approved'], 'a scanned company is never picked up by the automatic sender');
        $this->assertNotEmpty($row['scanned_at'], 'audited with the same audit as the desk');
        $this->assertStringContainsString('/p/r/' . $row['token'], $r['message'], 'the official message carries the free report link');
        $this->assertStringContainsString('Sara', $r['message']);
        $this->assertNotSame('', $r['message2']);
        $this->assertSame('201000000999', $r['wa']['digits']);
        $this->assertSame('info@' . self::DOMAIN, $r['email']['to']);
        $this->assertNotSame('', $r['email']['subject']);
        $this->assertStringContainsString('/p/u/' . $row['token'], $r['email']['html'], 'the designed email has the unsubscribe link');

        $again = $svc->scanLeadPrepare(['url' => 'https://www.' . self::DOMAIN . '/', 'name' => 'Scan Lead Tours']);
        $this->assertSame($r['lead_id'], $again['lead_id'], 'scanning the same site twice is one company');
    }

    public function testPrepareRejectsBadInput(): void
    {
        $svc = $this->svc();
        foreach ([['url' => 'not a url'], ['url' => self::DOMAIN, 'email' => 'nope'], ['url' => self::DOMAIN, 'phone' => 'abc']] as $in) {
            try {
                $svc->scanLeadPrepare($in);
                $this->fail('bad input must be rejected: ' . json_encode($in));
            } catch (InvalidArgumentException $e) {
                $this->assertNotSame('', $e->getMessage());
            }
        }
    }

    public function testEmailIsSentOnceAndNoFollowUpsAreQueued(): void
    {
        $svc = $this->svc();
        $r = $svc->scanLeadPrepare(['url' => self::DOMAIN, 'name' => 'Scan Lead Tours', 'email' => 'info@' . self::DOMAIN]);
        $sent = [];
        $send = function ($to, $name, $subject, $html, $headers) use (&$sent) {
            $sent[] = compact('to', 'subject', 'html', 'headers');
            return ['success' => true];
        };
        $out = $svc->sendLeadEmailNow($r['lead_id'], 'عنوان مخصّص', $send);
        $this->assertTrue($out['sent']);
        $this->assertCount(1, $sent);
        $this->assertSame('info@' . self::DOMAIN, $sent[0]['to']);
        $this->assertSame('عنوان مخصّص', $sent[0]['subject']);
        $this->assertArrayHasKey('List-Unsubscribe', $sent[0]['headers']);
        $row = $this->db->query('SELECT step, status, next_send_at FROM platform_leads WHERE id = ?', [$r['lead_id']])[0];
        $this->assertSame(1, (int) $row['step']);
        $this->assertSame('contacted', $row['status']);
        $this->assertNull($row['next_send_at'], 'no automatic follow-up emails after a manual send');
        $this->assertSame(1, (int) $this->db->query("SELECT COUNT(*) AS c FROM platform_lead_messages WHERE lead_id = ? AND status = 'sent'", [$r['lead_id']])[0]['c']);

        try {
            $svc->sendLeadEmailNow($r['lead_id'], '', $send);
            $this->fail('a second email to the same company must be refused');
        } catch (InvalidArgumentException $e) {
            $this->assertCount(1, $sent);
        }
    }

    public function testAFailedSendIsLoggedAndNotCountedAsSent(): void
    {
        $svc = $this->svc();
        $r = $svc->scanLeadPrepare(['url' => self::DOMAIN, 'name' => 'Scan Lead Tours', 'email' => 'info@' . self::DOMAIN]);
        try {
            $svc->sendLeadEmailNow($r['lead_id'], '', fn () => ['success' => false, 'error' => 'smtp down']);
            $this->fail('a failed send must be reported');
        } catch (InvalidArgumentException $e) {
            $this->assertStringContainsString('smtp down', $e->getMessage());
        }
        $row = $this->db->query('SELECT step FROM platform_leads WHERE id = ?', [$r['lead_id']])[0];
        $this->assertSame(0, (int) $row['step'], 'still not contacted, can be retried');
        $this->assertSame(1, (int) $this->db->query("SELECT COUNT(*) AS c FROM platform_lead_messages WHERE lead_id = ? AND status = 'failed'", [$r['lead_id']])[0]['c']);
    }

    public function testPlatformCustomerSiteNeedsExplicitConfirmation(): void
    {
        $uid = (int) ($this->db->query('SELECT MIN(id) AS id FROM users')[0]['id'] ?? 0);
        if ($uid === 0) {
            $this->markTestSkipped('no users in the test DB');
        }
        $this->db->query('INSERT INTO websites (user_id, main_url) VALUES (?, ?)', [$uid, 'https://' . self::DOMAIN]);
        try {
            $svc = $this->svc();
            try {
                $svc->scanLeadPrepare(['url' => self::DOMAIN, 'name' => 'Scan Lead Tours']);
                $this->fail('a platform customer site must be refused without confirmation');
            } catch (InvalidArgumentException $e) {
                $this->assertStringContainsString('ابعتي برضو', $e->getMessage());
            }
            $this->assertSame(0, (int) $this->db->query('SELECT COUNT(*) AS c FROM platform_leads WHERE domain = ?', [self::DOMAIN])[0]['c']);
            $r = $svc->scanLeadPrepare(['url' => self::DOMAIN, 'name' => 'Scan Lead Tours', 'force_customer' => true]);
            $this->assertGreaterThan(0, $r['lead_id']);
            $this->assertStringContainsString('/p/r/', $r['message']);
        } finally {
            $this->db->query('DELETE FROM websites WHERE user_id = ? AND main_url = ?', [$uid, 'https://' . self::DOMAIN]);
        }
    }

    public function testUnsubscribedCompanyIsNeverContacted(): void
    {
        $svc = $this->svc();
        $r = $svc->scanLeadPrepare(['url' => self::DOMAIN, 'name' => 'Scan Lead Tours', 'email' => 'info@' . self::DOMAIN]);
        $this->db->query("UPDATE platform_leads SET status = 'unsubscribed' WHERE id = ?", [$r['lead_id']]);
        foreach ([fn () => $svc->scanLeadPrepare(['url' => self::DOMAIN]), fn () => $svc->sendLeadEmailNow($r['lead_id'], '', fn () => ['success' => true])] as $call) {
            try {
                $call();
                $this->fail('an unsubscribed company must be refused');
            } catch (InvalidArgumentException $e) {
                $this->assertNotSame('', $e->getMessage());
            }
        }
    }
}
