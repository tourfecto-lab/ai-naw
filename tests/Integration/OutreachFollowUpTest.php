<?php

/**
 * زرار «رسالة المتابعة» لكل شركة فتحت التقرير: رسالة جاهزة بأهم نقطة في فحصها + لينك واتساب (لو ليها رقم) أو إيميل (لو ملهاش).
 */

use PHPUnit\Framework\TestCase;

final class OutreachFollowUpTest extends TestCase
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
        $this->db->query("DELETE FROM platform_leads WHERE source = 'phpunit-followup'");
    }

    private function lead(string $name, ?string $phone, ?string $email, array $data = []): int
    {
        $slug = strtolower(str_replace(' ', '', $name));
        $this->db->query("INSERT INTO platform_leads (source, company, email, phone, domain, website, country, city, category, language, status, approved, step, track, score, token, report_viewed_at, report_views, data_json)
            VALUES ('phpunit-followup', ?, ?, ?, ?, ?, 'EG', 'Cairo', 'Tour agency', 'ar', 'contacted', 1, 1, 'seo', 60, ?, NOW(), 2, ?)",
            [$name, $email, $phone, $slug . '.followup.test', 'https://' . $slug . '.followup.test', bin2hex(random_bytes(16)), json_encode($data)]);
        return (int) ($this->db->query("SELECT MAX(id) AS id FROM platform_leads WHERE source = 'phpunit-followup'")[0]['id'] ?? 0);
    }

    public function testMessageIsReadyWithWhatsappLinkAndTopFinding(): void
    {
        $data = ['audit' => ['gaps' => [
            ['id' => 'no_https', 'pillar' => 'website', 'track' => 'seo', 'sev' => 4, 'vars' => ['domain' => 'low.test']],
            ['id' => 'site_down', 'pillar' => 'website', 'track' => 'website', 'sev' => 9, 'vars' => ['domain' => 'main.followup.test']],
        ]]];
        $id = $this->lead('Main Tours', '01001234567', 'info@main.followup.test', $data);
        $f = $this->svc->followUp($id, 'Hassna');
        $this->assertNotNull($f);
        $this->assertTrue($f['viewed']);
        $this->assertSame(2, $f['views']);
        $this->assertStringContainsString('Hassna', $f['message']);
        $this->assertStringContainsString('Main Tours', $f['message']);
        $this->assertStringContainsString('main.followup.test', $f['message'], 'the most severe finding is quoted');
        $this->assertStringNotContainsString('low.test', $f['message']);
        $this->assertStringStartsWith('https://wa.me/20', $f['wa_url']);
        $this->assertStringContainsString(rawurlencode('Main Tours'), $f['wa_url']);
        $this->assertStringStartsWith('mailto:', $f['mailto']);
    }

    public function testEmailOnlyCompanyGetsMailtoAndNoWhatsapp(): void
    {
        $id = $this->lead('Mail Only', null, 'hello@mailonly.followup.test');
        $f = $this->svc->followUp($id);
        $this->assertSame('', $f['wa_url']);
        $this->assertSame('', $f['phone']);
        $this->assertStringContainsString('mailto:hello%40mailonly.followup.test', $f['mailto']);
        $this->assertStringContainsString('Mail Only', $f['message']);
        $this->assertNull($this->svc->followUp(999999999));
    }

    public function testViewersListIncludesEmailOnlyCompaniesWithAMessage(): void
    {
        $id = $this->lead('Viewer Mail', null, 'v@viewermail.followup.test');
        $rows = array_values(array_filter($this->svc->reportViewers(['all' => true], 200), static fn ($r) => $r['id'] === $id));
        $this->assertCount(1, $rows);
        $this->assertSame('', $rows[0]['wa_url']);
        $this->assertStringStartsWith('mailto:', $rows[0]['mailto']);
        $this->assertStringContainsString('Viewer Mail', $rows[0]['message']);
    }
}
