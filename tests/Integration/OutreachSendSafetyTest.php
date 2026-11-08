<?php

/**
 * أمان الإرسال الفوري والخصوصية: الشركة المحذوفة بطلبها ماتتبعتلهاش، مزوّد الإيميل لو وقع مايسيبش الشركة معلّقة،
 * IP الزائر مخفي عن الموظف العادي، والفحص مابيفتحش عناوين داخلية (SSRF). من غير أي إرسال حقيقي ولا اتصال بره.
 */

use PHPUnit\Framework\TestCase;

final class OutreachSendSafetyTest extends TestCase
{
    private ?Database $db = null;
    private const DOMAIN = 'phpunit-sendsafety.test';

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
        new PlatformOutreachService(); // بيعمل الجداول لو لسه مش موجودة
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
        }
        $this->db->query('DELETE FROM platform_leads WHERE domain = ?', [self::DOMAIN]);
        try {
            $this->db->query('DELETE FROM tbi_suppression WHERE kind = ? AND value_hash = ?', ['domain', TourismBusinessDb::hash('domain', self::DOMAIN)]);
        } catch (Throwable $e) {
        }
    }

    private function svc(): PlatformOutreachService
    {
        $svc = new PlatformOutreachService(null, null, fn (string $u) => ['body' => '<html><head><title>Safety Tours</title></head><body>tours</body></html>', 'url' => $u]);
        $svc->places = fn () => ['candidates' => []];
        $svc->probe = fn () => 'error';
        $svc->checkMx = false;
        return $svc;
    }

    private function lead(): int
    {
        $r = $this->svc()->scanLeadPrepare(['url' => self::DOMAIN, 'name' => 'Safety Tours', 'email' => 'info@' . self::DOMAIN]);
        return (int) $r['lead_id'];
    }

    public function testCompanyRemovedOnRequestIsNeverEmailedEvenIfARowStillExists(): void
    {
        $id = $this->lead();
        $this->db->query('INSERT IGNORE INTO tbi_suppression (kind, value_hash, reason, created_at) VALUES (?, ?, ?, ?)', ['domain', TourismBusinessDb::hash('domain', self::DOMAIN), 'erasure', gmdate('Y-m-d H:i:s')]);
        $sent = [];
        try {
            $this->svc()->sendLeadEmailNow($id, '', function () use (&$sent) { $sent[] = 1; return ['success' => true]; });
            $this->fail('a company removed on request must not be emailed');
        } catch (InvalidArgumentException $e) {
            $this->assertSame([], $sent);
        }
        $this->assertSame(0, (int) $this->db->query('SELECT step FROM platform_leads WHERE id = ?', [$id])[0]['step']);
        try {
            $this->svc()->scanLeadPrepare(['url' => self::DOMAIN, 'name' => 'Safety Tours']);
            $this->fail('preparing a message for a removed company must be refused');
        } catch (InvalidArgumentException $e) {
            $this->assertStringContainsString('ممنوع', $e->getMessage());
        }
    }

    public function testProviderExceptionIsLoggedAsFailedAndLeadCanBeRetried(): void
    {
        $id = $this->lead();
        try {
            $this->svc()->sendLeadEmailNow($id, '', function () { throw new RuntimeException('smtp exploded'); });
            $this->fail('provider failure must be reported');
        } catch (InvalidArgumentException $e) {
            $this->assertStringContainsString('الإيميل ماتبعتش', $e->getMessage());
        }
        $this->assertSame(0, (int) $this->db->query('SELECT step FROM platform_leads WHERE id = ?', [$id])[0]['step']);
        $this->assertSame(1, (int) $this->db->query("SELECT COUNT(*) AS c FROM platform_lead_messages WHERE lead_id = ? AND status = 'failed'", [$id])[0]['c']);
        $ok = $this->svc()->sendLeadEmailNow($id, '', fn () => ['success' => true]);
        $this->assertTrue($ok['sent']);
    }

    public function testSecondSendIsBlockedByTheAtomicClaim(): void
    {
        $id = $this->lead();
        $svc = $this->svc();
        $inner = null;
        $send = function () use (&$inner, $svc, $id) {
            // وسط الإرسال الأول، ضغطة تانية بنفس اللحظة
            try {
                $svc->sendLeadEmailNow($id, '', fn () => ['success' => true]);
                $inner = 'sent';
            } catch (InvalidArgumentException $e) {
                $inner = 'refused';
            }
            return ['success' => true];
        };
        $svc->sendLeadEmailNow($id, '', $send);
        $this->assertSame('refused', $inner, 'a concurrent second send must be refused, not duplicated');
        $this->assertSame(1, (int) $this->db->query("SELECT COUNT(*) AS c FROM platform_lead_messages WHERE lead_id = ? AND status = 'sent'", [$id])[0]['c']);
    }

    public function testVisitorIpIsMaskedForOrdinaryStaff(): void
    {
        $this->assertSame('203.0.113.x', PlatformOutreachService::maskIp('203.0.113.77'));
        $this->assertSame('2001:db8:85a3:…', PlatformOutreachService::maskIp('2001:db8:85a3:8d3:1319:8a2e:370:7348'));
        $this->assertSame('؟', PlatformOutreachService::maskIp(''));
    }

    public function testStaffSeesHistoryOnlyForOwnOrUnclaimedLeads(): void
    {
        $id = $this->lead();
        $svc = $this->svc();
        $this->assertTrue($svc->leadVisibleTo($id, 5, false), 'unclaimed');
        $this->db->query('UPDATE platform_leads SET desk_user_id = 7 WHERE id = ?', [$id]);
        $this->assertFalse($svc->leadVisibleTo($id, 5, false), 'claimed by a colleague');
        $this->assertTrue($svc->leadVisibleTo($id, 7, false), 'own lead');
        $this->assertTrue($svc->leadVisibleTo($id, 5, true), 'team viewers see everything');
    }

    public function testSiteFetchRefusesInternalAddresses(): void
    {
        foreach (['http://127.0.0.1/', 'http://169.254.169.254/latest/meta-data/', 'http://localhost/'] as $u) {
            $this->assertNull(PlatformOutreachService::httpFetch($u, 100000), $u);
        }
    }
}
