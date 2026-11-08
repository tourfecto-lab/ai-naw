<?php

use PHPUnit\Framework\TestCase;

/**
 * «افحص موقعك مجانًا» في متابعة التجارب: الشركة اللي سجّلت موقعها لازم تظهر «مسجلة».
 * الاستعلام كان بيقرأ websites.url (مش موجود، الصح main_url) فكان بيفشل بصمت (288 خطأ/يوم على الموقع الحي)
 * وكل شركة بتظهر «مش مسجلة» حتى لو مسجلة فعلًا.
 */
final class TrialFollowUpFreeChecksRegisteredTest extends TestCase
{
    private const USER_ID = 999801;
    private const HOST = 'registered-free-check.test';

    private Database $db;
    private string $oldSetting = '[]';

    protected function setUp(): void
    {
        $this->db = Database::getInstance();
        $settings = new SystemSettingsService();
        $this->oldSetting = (string) $settings->get('free_checks_recent', '[]');
        $this->cleanup();
        $this->db->query(
            "INSERT INTO users (id, email, password, company_name, created_at) VALUES (?, ?, 'x', 'Free Check Co', NOW())",
            [self::USER_ID, 'owner@someone-else.test']
        );
        $this->db->query(
            "INSERT INTO websites (user_id, main_url, company_name) VALUES (?, ?, 'Free Check Co')",
            [self::USER_ID, 'https://www.' . self::HOST . '/tours']
        );
        $settings->set('free_checks_recent', json_encode([
            ['host' => 'www.' . self::HOST, 'score' => 61, 'lang' => 'en', 'at' => date('Y-m-d H:i:s')],
            ['host' => 'never-registered-free-check.test', 'score' => 40, 'lang' => 'en', 'at' => date('Y-m-d H:i:s')],
        ]));
    }

    protected function tearDown(): void
    {
        (new SystemSettingsService())->set('free_checks_recent', $this->oldSetting);
        $this->cleanup();
    }

    private function cleanup(): void
    {
        $this->db->query('DELETE FROM websites WHERE user_id = ?', [self::USER_ID]);
        $this->db->query('DELETE FROM users WHERE id = ?', [self::USER_ID]);
    }

    public function testCompanyThatRegisteredItsSiteIsMarkedRegistered(): void
    {
        $m = new ReflectionMethod(TrialFollowUpService::class, 'freeChecks');
        $m->setAccessible(true);
        $rows = $m->invoke(new TrialFollowUpService($this->db));

        $byHost = [];
        foreach ($rows as $r) {
            $byHost[$r['host']] = $r;
        }
        $this->assertArrayHasKey(self::HOST, $byHost);
        $this->assertTrue($byHost[self::HOST]['registered'], 'موقع مضاف بنفس الدومين = مسجلة');
        $this->assertSame(self::USER_ID, $byHost[self::HOST]['user_id']);
        $this->assertFalse($byHost['never-registered-free-check.test']['registered']);
    }
}
