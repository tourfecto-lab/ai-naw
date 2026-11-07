<?php

use PHPUnit\Framework\TestCase;

/** كل فتح للتقرير بيتسجّل بنوع الجهاز، وفتح أول 90 ثانية بعد الإرسال مش محسوب، والسجل بيظهر في تايم لاين الشركة. */
final class OutreachReportViewLogTest extends TestCase
{
    private ?Database $db = null;
    private PlatformOutreachService $svc;

    protected function setUp(): void
    {
        try {
            $app = dirname(__DIR__, 2) . '/app';
            if (!defined('APP_ENV')) foreach (['app.php', 'database.php', 'encryption.php'] as $cfg) if (file_exists($app . '/Config/' . $cfg)) require_once $app . '/Config/' . $cfg;
            if (!class_exists('Database')) require_once $app . '/Core/Database.php';
            $this->db = Database::getInstance();
            $this->svc = new PlatformOutreachService();
            $this->svc->deskLeads(['country' => 'EG', 'view' => 'all']);
        } catch (Throwable $e) {
            $this->markTestSkipped('DB غير متاحة: ' . $e->getMessage());
        }
        $this->clean();
    }

    protected function tearDown(): void
    {
        if ($this->db) $this->clean();
    }

    private function clean(): void
    {
        $this->db->query("DELETE FROM platform_report_views WHERE lead_id IN (SELECT id FROM platform_leads WHERE source = 'phpunit-rv')");
        $this->db->query("DELETE FROM platform_leads WHERE source = 'phpunit-rv'");
        $this->db->query("DELETE FROM visitor_logs WHERE visitor_id LIKE 'phpunit-rv%'");
    }

    private function lead(string $deskAt): array
    {
        $token = bin2hex(random_bytes(16));
        $this->db->query("INSERT INTO platform_leads (source, company, email, domain, phone, country, language, status, step, token, desk_action, desk_at) VALUES ('phpunit-rv', 'RV Co', ?, ?, '01011112222', 'EG', 'ar', 'contacted', 0, ?, 'contacted', ?)", ['info@' . substr($token, 0, 8) . '.test', substr($token, 0, 8) . '.test', $token, $deskAt]);
        return [$token, (int) ($this->db->query('SELECT id FROM platform_leads WHERE token = ?', [$token])[0]['id'] ?? 0)];
    }

    public function testDeviceLabel(): void
    {
        $this->assertSame('iPhone/iPad · Safari', PlatformOutreachService::deviceLabel('Mozilla/5.0 (iPhone; CPU iPhone OS 17_0 like Mac OS X) AppleWebKit/605.1.15 Version/17.0 Mobile/15E148 Safari/604.1'));
        $this->assertSame('Android · Chrome', PlatformOutreachService::deviceLabel('Mozilla/5.0 (Linux; Android 14; SM-S918B) AppleWebKit/537.36 Chrome/120.0 Mobile Safari/537.36'));
        $this->assertSame('Windows · Edge', PlatformOutreachService::deviceLabel('Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 Chrome/120.0 Safari/537.36 Edg/120.0'));
    }

    public function testDeviceDetailShowsModelAndVersions(): void
    {
        $this->assertSame('iPhone · iOS 17.0 · Safari 17.0', PlatformOutreachService::deviceDetail('Mozilla/5.0 (iPhone; CPU iPhone OS 17_0 like Mac OS X) AppleWebKit/605.1.15 (KHTML, like Gecko) Version/17.0 Mobile/15E148 Safari/604.1'));
        $this->assertSame('Android 14 · SM-S918B · Chrome 120', PlatformOutreachService::deviceDetail('Mozilla/5.0 (Linux; Android 14; SM-S918B) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/120.0.0.0 Mobile Safari/537.36'));
        $this->assertSame('Android 10 · Chrome 120', PlatformOutreachService::deviceDetail('Mozilla/5.0 (Linux; Android 10; K) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/120.0.0.0 Mobile Safari/537.36'));
        $this->assertSame('Windows 10/11 · Edge 120', PlatformOutreachService::deviceDetail('Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/120.0.0.0 Safari/537.36 Edg/120.0.0.0'));
    }

    public function testRealOpenIsCountedAndLogged(): void
    {
        [$token, $id] = $this->lead(gmdate('Y-m-d H:i:s', time() - 7200));
        $_SERVER['HTTP_USER_AGENT'] = 'Mozilla/5.0 (Linux; Android 14; SM-S918B) AppleWebKit/537.36 Chrome/120.0 Mobile Safari/537.36';
        $_SERVER['REMOTE_ADDR'] = '203.0.113.9';
        $this->svc->report($token, true);
        $row = $this->db->query('SELECT report_views, report_viewed_at FROM platform_leads WHERE id = ?', [$id])[0];
        $this->assertSame(1, (int) $row['report_views']);
        $log = $this->db->query('SELECT device, counted FROM platform_report_views WHERE lead_id = ?', [$id]);
        $this->assertCount(1, $log);
        $this->assertSame('Android · Chrome', $log[0]['device']);
        $this->assertSame(1, (int) $log[0]['counted']);
        $texts = implode(' | ', array_column($this->svc->leadTimeline($id), 'text'));
        $this->assertStringContainsString('Android 14 · SM-S918B · Chrome 120', $texts);
        $this->assertStringContainsString('IP 203.0.113.9', $texts);
    }

    public function testOpenRightAfterSendIsLoggedButNotCounted(): void
    {
        [$token, $id] = $this->lead(date('Y-m-d H:i:s'));
        $this->db->query('UPDATE platform_leads SET desk_at = NOW() WHERE id = ?', [$id]);
        $_SERVER['HTTP_USER_AGENT'] = 'Mozilla/5.0 (iPhone; CPU iPhone OS 17_0 like Mac OS X) AppleWebKit/605.1.15 Version/17.0 Mobile/15E148 Safari/604.1';
        $this->svc->report($token, true);
        $row = $this->db->query('SELECT report_views, report_viewed_at FROM platform_leads WHERE id = ?', [$id])[0];
        $this->assertSame(0, (int) $row['report_views']);
        $this->assertNull($row['report_viewed_at']);
        $this->assertSame(0, (int) $this->db->query('SELECT counted FROM platform_report_views WHERE lead_id = ?', [$id])[0]['counted']);
    }

    public function testViewersListIsSortedByOpensWithFollowUpMessage(): void
    {
        [$t1, $a] = $this->lead(gmdate('Y-m-d H:i:s', time() - 7200));
        [$t2, $b] = $this->lead(gmdate('Y-m-d H:i:s', time() - 7200));
        $this->db->query("UPDATE platform_leads SET company = 'RV Many' WHERE id = ?", [$a]);
        $this->db->query("UPDATE platform_leads SET company = 'RV Once' WHERE id = ?", [$b]);
        $_SERVER['HTTP_USER_AGENT'] = 'Mozilla/5.0 (Linux; Android 14; SM-S918B) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/120.0.0.0 Mobile Safari/537.36';
        $_SERVER['REMOTE_ADDR'] = '203.0.113.9';
        foreach ([$t1, $t1, $t1, $t2] as $t) $this->svc->report($t, true);

        $rows = array_values(array_filter($this->svc->reportViewers(['name' => 'Salma']), fn ($r) => in_array($r['company'], ['RV Many', 'RV Once'], true)));
        $this->assertCount(2, $rows);
        $this->assertSame('RV Many', $rows[0]['company']);
        $this->assertSame(3, $rows[0]['views']);
        $this->assertSame(1, $rows[1]['views']);
        $this->assertStringContainsString('Salma', $rows[0]['message']);
        $this->assertStringNotContainsString('http', $rows[0]['message'], 'رسالة المتابعة من غير لينك');
        $this->assertStringStartsWith('https://wa.me/', $rows[0]['wa_url']);
        $this->assertStringContainsString('Android 14', $rows[0]['device']);
    }

    private function visit(string $token, string $ip, string $ua = 'Mozilla/5.0 (Linux; Android 14; SM-S918B) AppleWebKit/537.36 Chrome/120.0 Mobile Safari/537.36'): void
    {
        $this->db->query("INSERT INTO visitor_logs (visitor_id, page_url, ip_address, user_agent, country, city, is_authenticated) VALUES ('phpunit-rv', ?, ?, ?, 'Egypt', 'Cairo', 0)", ['/p/r/' . $token, $ip, $ua]);
    }

    public function testStaffDeviceAndGoogleScannerAreNotCountedAsCompanyOpens(): void
    {
        $this->assertSame('bot', PlatformOutreachService::classifyOpen('66.249.81.36', false, []));
        $this->assertSame('staff', PlatformOutreachService::classifyOpen('1.2.3.4', true, []));
        $this->assertSame('staff', PlatformOutreachService::classifyOpen('9.9.9.9', false, ['9.9.9.9' => true]));
        $this->assertSame('real', PlatformOutreachService::classifyOpen('8.8.4.4', false, ['9.9.9.9' => true]));

        [$ta, $a] = $this->lead(gmdate('Y-m-d H:i:s', time() - 7200));
        [$tb, $b] = $this->lead(gmdate('Y-m-d H:i:s', time() - 7200));
        $this->db->query("UPDATE platform_leads SET company = 'RV Real', report_views = 3, report_viewed_at = NOW(), report_last_at = NOW() WHERE id = ?", [$a]);
        $this->db->query("UPDATE platform_leads SET company = 'RV TeamOnly', report_views = 1, report_viewed_at = NOW(), report_last_at = NOW() WHERE id = ?", [$b]);
        // نفس الـ IP (جهاز فريقنا) فتح تقرير الشركتين، وفحص جوجل فتح الأولى، وجهاز تاني حقيقي فتح الأولى
        $this->visit($ta, '198.51.100.7');
        $this->visit($tb, '198.51.100.7');
        $this->visit($ta, '66.249.81.36');
        $this->visit($ta, '102.45.193.144');

        $svc = $this->svc;
        $rows = array_values(array_filter($svc->reportViewers(['name' => 'Salma']), fn ($r) => in_array($r['company'], ['RV Real', 'RV TeamOnly'], true)));
        $this->assertCount(1, $rows, 'الشركة اللي فتحاتها كلها من فريقنا مش بتظهر');
        $this->assertSame('RV Real', $rows[0]['company']);
        $this->assertSame(1, $rows[0]['views'], 'فتح حقيقي واحد بس');
        $this->assertSame(2, $rows[0]['team_opens']);

        // المنصة بتعيد حساب العدّاد من سجل الزوار مرة واحدة
        $this->db->query("DELETE FROM system_settings WHERE setting_key = 'outreach_views_v3'");
        $this->svc->recomputeReportViews();
        $ra = $this->db->query('SELECT report_views FROM platform_leads WHERE id = ?', [$a])[0];
        $rb = $this->db->query('SELECT report_views, report_viewed_at FROM platform_leads WHERE id = ?', [$b])[0];
        $this->assertSame(1, (int) $ra['report_views']);
        $this->assertSame(0, (int) $rb['report_views']);
        $this->assertNull($rb['report_viewed_at']);
    }

    public function testStaffSeesOnlyOwnOpenersAndAdminSeesAll(): void
    {
        [$ta, $a] = $this->lead(gmdate('Y-m-d H:i:s', time() - 7200));
        [$tb, $b] = $this->lead(gmdate('Y-m-d H:i:s', time() - 7200));
        $this->db->query("UPDATE platform_leads SET company = 'RV Mine', desk_user_id = 880011, desk_by = 'Mine', report_views = 1, report_viewed_at = NOW(), report_last_at = NOW() WHERE id = ?", [$a]);
        $this->db->query("UPDATE platform_leads SET company = 'RV Theirs', desk_user_id = 880022, desk_by = 'Other', report_views = 1, report_viewed_at = NOW(), report_last_at = NOW() WHERE id = ?", [$b]);
        $names = fn (array $rows) => array_column(array_filter($rows, fn ($r) => in_array($r['company'], ['RV Mine', 'RV Theirs'], true)), 'company');
        $this->assertSame(['RV Mine'], array_values($names($this->svc->reportViewers(['name' => 'Mine', 'user_id' => 880011, 'all' => false]))));
        $this->assertEqualsCanonicalizing(['RV Mine', 'RV Theirs'], array_values($names($this->svc->reportViewers(['name' => 'Admin', 'user_id' => 1, 'all' => true]))));
    }

    public function testFunnelCountsWhatsappSignupAsWhatsappNotEmail(): void
    {
        [$t, $id] = $this->lead(gmdate('Y-m-d H:i:s', time() - 7200));
        $this->db->query("UPDATE platform_leads SET status = 'signed_up', step = 0, desk_action = 'contacted' WHERE id = ?", [$id]);
        $before = $this->svc->deskFunnel('EG');
        $this->db->query("UPDATE platform_leads SET step = 0 WHERE id = ?", [$id]);
        $this->assertGreaterThanOrEqual(1, $before['whatsapp']['signed_up']);
        // نفس الشركة مش بتتحسب اشتراك إيميل
        $emailBefore = $before['email']['signed_up'];
        $this->db->query("UPDATE platform_leads SET desk_action = NULL, step = 1 WHERE id = ?", [$id]);
        $after = $this->svc->deskFunnel('EG');
        $this->assertSame($emailBefore + 1, $after['email']['signed_up'], 'من غير موظف وبإيميل بيتحسب إيميل');
    }
}
