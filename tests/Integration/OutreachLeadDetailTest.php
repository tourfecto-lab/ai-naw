<?php

/**
 * زرار «بيانات» في قايمة الشركات: كل اللي النظام عارفه عن الشركة (السحب، فحص الموقع، جوجل، المقارنة، الرسايل)
 * من غير التوكن بتاع الشركة.
 */

use PHPUnit\Framework\TestCase;

final class OutreachLeadDetailTest extends TestCase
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
        $ids = array_map('intval', array_column($this->db->query("SELECT id FROM platform_leads WHERE source = 'phpunit-detail'") ?: [], 'id'));
        if ($ids) $this->db->query('DELETE FROM platform_lead_messages WHERE lead_id IN (' . implode(',', $ids) . ')');
        $this->db->query("DELETE FROM platform_leads WHERE source = 'phpunit-detail'");
    }

    public function testDetailReturnsCollectedDataAndNeverTheToken(): void
    {
        $data = ['ta' => ['ranking' => '#3 of 40', 'photos' => 12], 'site' => ['ok' => true, 'title' => 'Nile Tours', 'links' => ['https://x.test/a']], 'audit' => ['gaps' => [], 'score' => ['total' => 61]]];
        $needs = [['track' => 'seo', 'score' => 10, 'facts' => ['gaps' => []]]];
        $token = bin2hex(random_bytes(16));
        $this->db->query("INSERT INTO platform_leads (source, company, email, domain, website, country, city, category, language, status, approved, step, track, score, token, data_json, needs_json)
            VALUES ('phpunit-detail', 'Nile Tours', 'info@niletours.detail.test', 'niletours.detail.test', 'https://niletours.detail.test', 'EG', 'Cairo', 'Tour agency', 'ar', 'contacted', 1, 1, 'seo', 61, ?, ?, ?)",
            [$token, json_encode($data), json_encode($needs)]);
        $id = (int) ($this->db->query("SELECT MAX(id) AS id FROM platform_leads WHERE source = 'phpunit-detail'")[0]['id'] ?? 0);
        $this->db->query("INSERT INTO platform_lead_messages (lead_id, step, subject, status, sent_at) VALUES (?, 1, 'Hello', 'sent', NOW())", [$id]);

        $d = $this->svc->leadDetail($id);
        $this->assertNotNull($d);
        $this->assertSame('Nile Tours', $d['lead']['company']);
        $this->assertArrayNotHasKey('token', $d['lead']);
        $this->assertArrayNotHasKey('data_json', $d['lead']);
        $this->assertStringNotContainsString($token, json_encode($d));
        $this->assertSame('#3 of 40', $d['data']['ta']['ranking']);
        $this->assertSame('Nile Tours', $d['data']['site']['title']);
        $this->assertArrayNotHasKey('links', $d['data']['site'], 'crawled link list is noise');
        $this->assertSame('seo', $d['needs'][0]['track']);
        $this->assertCount(1, $d['messages']);
        $this->assertSame('Hello', $d['messages'][0]['subject']);
        $this->assertNull($this->svc->leadDetail(999999999));
    }
}
