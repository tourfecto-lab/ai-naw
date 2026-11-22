<?php

/**
 * الضغط على رقم من القمع (شركات صالحة / وصلنا لها / فتحوا التقرير / ردّوا / سجّلوا) بيعرض نفس الشركات اللي اتعدّت فيه.
 */

use PHPUnit\Framework\TestCase;

final class OutreachStageFilterTest extends TestCase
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
        $this->db->query("DELETE FROM platform_leads WHERE source = 'phpunit-stage'");
    }

    private function lead(string $name, string $status, int $step, bool $viewed): void
    {
        $slug = strtolower(str_replace(' ', '', $name));
        $this->db->query("INSERT INTO platform_leads (source, company, email, domain, country, language, status, step, token, report_viewed_at)
            VALUES ('phpunit-stage', ?, ?, ?, 'EG', 'ar', ?, ?, ?, " . ($viewed ? 'NOW()' : 'NULL') . ')',
            [$name, $slug . '@stage.test', $slug . '.stage.test', $status, $step, bin2hex(random_bytes(16))]);
    }

    private function names(string $stage): array
    {
        $r = $this->svc->leads(['stage' => $stage, 'q' => 'stage.test']);
        return array_column($r['rows'], 'company');
    }

    public function testEachFunnelStageListsExactlyItsCompanies(): void
    {
        $this->lead('Fresh', 'new', 0, false);
        $this->lead('Bad', 'invalid', 0, false);
        $this->lead('Sent', 'contacted', 1, false);
        $this->lead('Opened', 'contacted', 1, true);
        $this->lead('Replied', 'replied', 1, true);
        $this->lead('Signed', 'signed_up', 2, true);

        $this->assertEqualsCanonicalizing(['Fresh', 'Sent', 'Opened', 'Replied', 'Signed'], $this->names('valid'), 'invalid ones are not counted');
        $this->assertEqualsCanonicalizing(['Sent', 'Opened', 'Replied', 'Signed'], $this->names('reached'));
        $this->assertEqualsCanonicalizing(['Opened', 'Replied', 'Signed'], $this->names('viewed'));
        $this->assertEqualsCanonicalizing(['Replied', 'Signed'], $this->names('replied'));
        $this->assertSame(['Signed'], $this->names('signed'));
        $this->assertCount(6, $this->svc->leads(['stage' => 'nonsense', 'q' => 'stage.test'])['rows'], 'unknown stage is ignored');
    }
}
