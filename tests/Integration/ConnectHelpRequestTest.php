<?php

/**
 * «ساعدوني أربط موقعي»: العميل بيطلب من صفحة الربط، والموظفة بتشوف التنبيه ومعاه رسالة واتساب جاهزة، وبتقفله لما تاخد الطلب.
 */

use PHPUnit\Framework\TestCase;

final class ConnectHelpRequestTest extends TestCase
{
    private ?Database $db = null;
    private const USER_ID = 999201;
    private PlatformOutreachService $svc;
    private int $websiteId = 0;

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
        $this->db->query("INSERT INTO users (id, email, password, company_name, phone, created_at) VALUES (?, ?, 'x', 'Connect Help Tours', '+20 100 000 7777', NOW())", [self::USER_ID, 'connect-help-' . self::USER_ID . '@tourfecto.test']);
        $this->db->query('INSERT INTO websites (user_id, main_url) VALUES (?, ?)', [self::USER_ID, 'https://www.connect-help.test/']);
        $this->websiteId = (int) ($this->db->query('SELECT MAX(id) AS id FROM websites WHERE user_id = ?', [self::USER_ID])[0]['id'] ?? 0);
    }

    protected function tearDown(): void
    {
        if ($this->db) $this->clean();
    }

    private function clean(): void
    {
        $this->db->query('DELETE FROM platform_connect_requests WHERE user_id = ?', [self::USER_ID]);
        $this->db->query('DELETE FROM websites WHERE user_id = ?', [self::USER_ID]);
        $this->db->query('DELETE FROM users WHERE id = ?', [self::USER_ID]);
    }

    private function mine(array $alerts): ?array
    {
        foreach ($alerts as $a) if ($a['user_id'] === self::USER_ID) return $a;
        return null;
    }

    public function testRequestShowsUpWithAReadyWhatsAppMessageAndIsClosedOnce(): void
    {
        $r = $this->svc->connectHelpRequest(self::USER_ID, $this->websiteId);
        $this->assertSame(['ok' => true, 'already' => false], $r);

        $a = $this->mine($this->svc->connectRequestAlerts(['name' => 'Sara']));
        $this->assertNotNull($a);
        $this->assertSame('connect-help.test', $a['domain']);
        $this->assertSame('Connect Help Tours', $a['name']);
        $this->assertStringContainsString('wa.me/201000007777', $a['wa_url']);
        $this->assertStringContainsString('Sara', $a['message']);
        $this->assertStringContainsString('connect-help.test', $a['message']);

        $this->assertTrue($this->svc->connectRequestHandled($a['id'], 'Sara'));
        $this->assertNull($this->mine($this->svc->connectRequestAlerts()), 'a handled request is gone for everyone');
        $this->assertFalse($this->svc->connectRequestHandled($a['id'], 'Mona'), 'the second employee cannot take it again');
    }

    public function testRepeatedClicksDoNotCreateMoreAlerts(): void
    {
        $this->svc->connectHelpRequest(self::USER_ID, $this->websiteId);
        $again = $this->svc->connectHelpRequest(self::USER_ID, $this->websiteId);
        $this->assertTrue($again['already']);
        $this->assertSame(1, (int) $this->db->query('SELECT COUNT(*) AS c FROM platform_connect_requests WHERE user_id = ?', [self::USER_ID])[0]['c']);
    }

    public function testSomeoneElsesWebsiteIsRejected(): void
    {
        try {
            $this->svc->connectHelpRequest(self::USER_ID + 1, $this->websiteId);
            $this->fail('a user must not request help for a website that is not theirs');
        } catch (InvalidArgumentException $e) {
            $this->assertSame(0, (int) $this->db->query('SELECT COUNT(*) AS c FROM platform_connect_requests WHERE user_id = ?', [self::USER_ID + 1])[0]['c']);
        }
    }
}
