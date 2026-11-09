<?php

use PHPUnit\Framework\TestCase;

/** «الزوار الحقيقيين» بتعد البشر بس، والأرقام الخام (بشر + بوتات) محفوظة ومنفصلة. */
final class VisitorBotSeparationTest extends TestCase
{
    private ?Database $db = null;
    private const UA = 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/120.0.0.0 Safari/537.36';

    protected function setUp(): void
    {
        try {
            $app = dirname(__DIR__, 2) . '/app';
            if (!defined('APP_ENV')) foreach (['app.php', 'database.php', 'encryption.php'] as $cfg) if (file_exists($app . '/Config/' . $cfg)) require_once $app . '/Config/' . $cfg;
            if (!class_exists('Database')) require_once $app . '/Core/Database.php';
            $this->db = Database::getInstance();
            VisitorQuality::resetColumnCache();
            if (!VisitorQuality::hasBotColumn($this->db)) {
                $this->markTestSkipped('عمود is_bot مش موجود (migration 2026_11_09_000002)');
            }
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
        $this->db->query("DELETE FROM visitor_logs WHERE visitor_id LIKE 'phpunit-vb%'");
    }

    private function hit(string $vid, string $ip, string $ua = self::UA, int $bot = 0, string $country = 'France'): void
    {
        $this->db->query("INSERT INTO visitor_logs (visitor_id, page_url, ip_address, user_agent, country, is_authenticated, is_bot, created_at) VALUES (?, '/', ?, ?, ?, 0, ?, NOW())", [$vid, $ip, $ua, $country, $bot]);
    }

    private function distinct(string $where): int
    {
        return (int) ($this->db->query("SELECT COUNT(DISTINCT visitor_id) c FROM visitor_logs WHERE visitor_id LIKE 'phpunit-vb%' AND " . $where)[0]['c'] ?? 0);
    }

    public function testHumanFilterExcludesFlaggedAndBotAgentsButRawKeepsThem(): void
    {
        $this->hit('phpunit-vb-h1', '198.51.100.1', self::UA, 0, 'Egypt');
        $this->hit('phpunit-vb-b1', '203.0.113.9', self::UA, 1);
        $this->hit('phpunit-vb-b2', '203.0.113.9', 'python-requests/2.31', 0);
        $this->assertSame(1, $this->distinct(VisitorQuality::humanSql($this->db)));
        $this->assertSame(3, $this->distinct(VisitorQuality::rawSql()));
    }

    public function testCookielessFloodFromOneIpIsFlaggedRetroactively(): void
    {
        $ip = '203.0.113.77';
        for ($i = 0; $i < VisitorQuality::IP_FLOOD_THRESHOLD - 1; $i++) $this->hit('phpunit-vb-f' . $i, $ip);
        $this->assertSame(VisitorQuality::IP_FLOOD_THRESHOLD - 1, $this->distinct(VisitorQuality::humanSql($this->db)));
        $this->assertTrue(VisitorQuality::isCookielessFlood($this->db, $ip));
        $this->assertSame(0, $this->distinct(VisitorQuality::humanSql($this->db)));
        $this->assertSame(VisitorQuality::IP_FLOOD_THRESHOLD - 1, $this->distinct(VisitorQuality::rawSql()), 'الخام محفوظ');
    }

    public function testFewVisitorsFromOneIpAreNotFlagged(): void
    {
        $ip = '198.51.100.55';
        for ($i = 0; $i < 3; $i++) $this->hit('phpunit-vb-n' . $i, $ip);
        $this->assertFalse(VisitorQuality::isCookielessFlood($this->db, $ip));
        $this->assertSame(3, $this->distinct(VisitorQuality::humanSql($this->db)));
    }
}
