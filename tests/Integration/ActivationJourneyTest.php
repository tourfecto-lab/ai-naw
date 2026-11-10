<?php

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../../app/Services/Mailer.php';

/** Mailer وهمي يسجّل الإرسالات */
final class ActivationRecordingMailer extends Mailer
{
    public array $sent = [];

    public function isConfigured(): bool
    {
        return true;
    }

    public function send(string $toEmail, string $toName, string $subject, string $htmlBody, array $extraHeaders = []): array
    {
        $this->sent[] = ['to' => $toEmail, 'subject' => $subject, 'html' => $htmlBody, 'headers' => $extraHeaders];
        return ['success' => true];
    }

    public function to(string $email): array
    {
        return array_values(array_filter($this->sent, fn ($m) => $m['to'] === $email));
    }
}

/**
 * نوع النشاط + قايمة التفعيل + إيميلات يوم 1/3/7/14 + الرابط السحري.
 */
final class ActivationJourneyTest extends TestCase
{
    private Database $db;
    private const PFX = 'activ-';
    private const DOM = '@phpunit.test';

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
        foreach (['ActivationService' => '/Services/Activation/ActivationService.php', 'MagicLinkService' => '/Services/Activation/MagicLinkService.php', 'ActivationController' => '/Controllers/ActivationController.php'] as $cls => $file) {
            if (!class_exists($cls, false)) require_once dirname(__DIR__, 2) . '/app' . $file;
        }
        $this->purge();
    }

    protected function tearDown(): void
    {
        if (isset($this->db)) $this->purge();
    }

    private function purge(): void
    {
        $ids = array_column($this->db->query("SELECT id FROM users WHERE email LIKE ?", [self::PFX . '%' . self::DOM]), 'id');
        foreach ($ids as $id) {
            foreach (['user_activation', 'activation_emails', 'magic_login_tokens', 'platform_connections', 'crm_leads'] as $t) {
                try { $this->db->query("DELETE FROM {$t} WHERE user_id = ?", [(int) $id]); } catch (Throwable $e) {}
            }
        }
        $this->db->query("DELETE FROM users WHERE email LIKE ?", [self::PFX . '%' . self::DOM]);
    }

    private function makeUser(string $name, array $o = []): int
    {
        $o += ['verified' => true, 'age_days' => 3.5, 'lang' => 'ar', 'status' => 'active', 'first_name' => '', 'phone' => '', 'tfa' => 0];
        $email = self::PFX . $name . self::DOM;
        $created = date('Y-m-d H:i:s', time() - (int) ($o['age_days'] * 86400));
        return (int) $this->db->query(
            'INSERT INTO users (email, password, company_name, first_name, phone, language, status, email_verified_at, two_factor_enabled, created_at) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)',
            [$email, 'x', 'Acme ' . $name, $o['first_name'], $o['phone'], $o['lang'], $o['status'], $o['verified'] ? $created : null, $o['tfa'], $created]
        );
    }

    private function emailOf(int $id): string
    {
        return (string) $this->db->query('SELECT email FROM users WHERE id = ?', [$id])[0]['email'];
    }

    // ---------------------------------------------------------------- نوع النشاط

    public function testBusinessTypeIsStoredValidatedAndShapesChecklist(): void
    {
        $svc = new ActivationService();
        $id = $this->makeUser('type');
        $this->assertNull($svc->businessType($id));
        $this->assertFalse($svc->setBusinessType($id, 'spaceship'));
        $this->assertNull($svc->businessType($id));

        $this->assertTrue($svc->setBusinessType($id, 'agency'));
        $this->assertSame('agency', $svc->businessType($id));
        $agency = $svc->checklist($id, 'en');
        $this->assertSame('first_booking_or_lead', $agency['steps'][0]['key'], 'الوكالة تبدأ بأول عميل');
        $this->assertSame('/crm', $agency['steps'][0]['link']);

        $svc->setBusinessType($id, 'hotel');
        $hotel = $svc->checklist($id, 'en');
        $this->assertSame('profile', $hotel['steps'][0]['key']);
        $this->assertStringContainsString('reservation', $hotel['steps'][2]['label']);
        $this->assertSame(5, $hotel['total']);
        foreach ($hotel['steps'] as $s) {
            $this->assertNotSame('', $s['link']);
            $this->assertNotSame('', $s['button']);
        }
        $this->assertSame('hotel', ActivationService::defaults('hotel')['wizard_industry']);
        $this->assertSame(ActivationService::TYPES, array_keys(ActivationService::typeLabels('ar')));
    }

    public function testChecklistDetectsProgressFromRealData(): void
    {
        $svc = new ActivationService();
        $id = $this->makeUser('prog');
        $l = $svc->checklist($id, 'ar');
        $this->assertSame(0, $l['percent']);
        $this->assertFalse($l['activated']);

        $this->db->query("UPDATE users SET first_name = 'Omar', phone = '+201000000000' WHERE id = ?", [$id]);
        $l = $svc->checklist($id, 'ar');
        $this->assertSame(20, $l['percent']);
        $byKey = array_column($l['steps'], 'done', 'key');
        $this->assertTrue($byKey['profile']);
        $this->assertFalse($byKey['site']);

        $this->db->query("INSERT INTO platform_connections (user_id, platform, status) VALUES (?, 'whatsapp_cloud', 'connected')", [$id]);
        $l = $svc->checklist($id, 'ar');
        $this->assertSame(40, $l['percent']);
        $this->assertTrue(array_column($l['steps'], 'done', 'key')['channel']);
    }

    /** crm_leads مالهاش user_id: الاستعلام القديم كان بيفشل بصمت على الموقع الحي (Unknown column) وأول عميل محتمل ماكانش بيتحسب */
    public function testFirstLeadIsDetectedThroughItsContact(): void
    {
        $svc = new ActivationService();
        $id = $this->makeUser('lead');
        $step = static fn (array $l) => array_column($l['steps'], 'done', 'key')['first_booking_or_lead'] ?? null;
        $this->assertFalse($step($svc->checklist($id, 'ar')));

        $cid = (int) $this->db->query('INSERT INTO crm_contacts (user_id, name, email) VALUES (?, ?, ?)', [$id, 'Lead Person', 'lead-person@phpunit.test']);
        try {
            $this->db->query('INSERT INTO crm_leads (contact_id, owner_user_id) VALUES (?, ?)', [$cid, $id]);
            $this->assertTrue($step($svc->checklist($id, 'ar')));
        } finally {
            $this->db->query('DELETE FROM crm_leads WHERE contact_id = ?', [$cid]);
            $this->db->query('DELETE FROM crm_contacts WHERE id = ?', [$cid]);
        }
    }

    // ---------------------------------------------------------------- الإيميلات

    public function testDueMilestoneWindow(): void
    {
        $this->assertNull(ActivationService::dueMilestone(0.5));
        $this->assertSame(1, ActivationService::dueMilestone(1.2));
        $this->assertSame(1, ActivationService::dueMilestone(2.5));
        $this->assertNull(ActivationService::dueMilestone(5.5), 'يوم 3 فات بأكتر من المهلة ويوم 7 لسه');
        $this->assertSame(3, ActivationService::dueMilestone(3.1));
        $this->assertSame(7, ActivationService::dueMilestone(8.0));
        $this->assertSame(14, ActivationService::dueMilestone(14.5));
        $this->assertNull(ActivationService::dueMilestone(20));
    }

    public function testEmailsAreIdempotentVerifiedOnlyAndMentionOnlyMissingSteps(): void
    {
        $svc = new ActivationService();
        $mailer = new ActivationRecordingMailer();
        $good = $this->makeUser('good', ['first_name' => 'Omar', 'phone' => '+20100', 'age_days' => 3.5]);
        $unver = $this->makeUser('unver', ['verified' => false, 'age_days' => 3.5]);
        $en = $this->makeUser('en', ['lang' => 'en', 'age_days' => 3.5]);

        $svc->runEmails($mailer);
        $mails = $mailer->to($this->emailOf($good));
        $this->assertCount(1, $mails);
        $this->assertCount(0, $mailer->to($this->emailOf($unver)), 'مفيش إيميل لإيميل غير مؤكد');
        // الملف الشخصي مكتمل → مايتذكرش، والباقي بيتذكر
        $this->assertStringNotContainsString('كمّل ملفك الشخصي', $mails[0]['html']);
        $this->assertStringContainsString('ضيف موقعك', $mails[0]['html']);
        $this->assertStringContainsString('dir="rtl"', $mails[0]['html']);
        $enMail = $mailer->to($this->emailOf($en));
        $this->assertCount(1, $enMail);
        $this->assertStringContainsString('Add your website', $enMail[0]['html']);
        $this->assertStringContainsString('dir="ltr"', $enMail[0]['html']);

        // تشغيل تاني: مفيش تكرار
        $svc->runEmails($mailer);
        $this->assertCount(1, $mailer->to($this->emailOf($good)));
        $this->assertSame(1, (int) $this->db->query('SELECT COUNT(*) c FROM activation_emails WHERE user_id = ? AND status = ?', [$good, 'sent'])[0]['c']);
        // يوم 1 اتعلّم فايت (مابيتبعتش متأخر)
        $this->assertSame('skipped', $this->db->query('SELECT status FROM activation_emails WHERE user_id = ? AND milestone = 1', [$good])[0]['status']);

        // رابط الإلغاء موجود في الجسم والهيدر وشغّال
        $this->assertMatchesRegularExpression('~/activation/unsubscribe/([a-f0-9]{40})~', $mails[0]['html']);
        $this->assertArrayHasKey('List-Unsubscribe', $mails[0]['headers']);
        $this->assertSame('List-Unsubscribe=One-Click', $mails[0]['headers']['List-Unsubscribe-Post']);
    }

    public function testUnsubscribeAndActivatedStopEmails(): void
    {
        $svc = new ActivationService();
        $mailer = new ActivationRecordingMailer();
        $unsub = $this->makeUser('unsub', ['age_days' => 7.5]);
        $done = $this->makeUser('done', ['age_days' => 7.5, 'first_name' => 'A', 'phone' => '1']);
        $this->assertSame(0, $svc->checklist($unsub)['percent']);

        preg_match('~/activation/unsubscribe/([a-f0-9]{40})~', $svc->unsubscribeUrl($unsub), $m);
        $this->assertNotEmpty($m[1]);
        $this->assertNotNull($svc->findByToken($m[1]));
        $this->assertNull($svc->findByToken(str_repeat('0', 40)));
        $this->assertNull($svc->findByToken('bad token'));
        $this->assertTrue($svc->unsubscribe($m[1]));

        // العميل «done» خلّص كل الخطوات
        $this->db->query("INSERT INTO platform_connections (user_id, platform, status) VALUES (?, 'facebook', 'connected')", [$done]);
        $this->db->query('INSERT INTO user_activation (user_id, unsub_token, activated_at) VALUES (?, ?, NOW()) ON DUPLICATE KEY UPDATE activated_at = NOW()', [$done, bin2hex(random_bytes(20))]);

        $svc->runEmails($mailer);
        $this->assertCount(0, $mailer->to($this->emailOf($unsub)));
        $this->assertCount(0, $mailer->to($this->emailOf($done)));
    }

    public function testSafeNextBlocksOpenRedirect(): void
    {
        $this->assertSame('/onboarding', ActivationController::safeNext('https://evil.test'));
        $this->assertSame('/onboarding', ActivationController::safeNext('//evil.test'));
        $this->assertSame('/onboarding', ActivationController::safeNext('/\\evil.test'));
        $this->assertSame('/onboarding?site=a.com', ActivationController::safeNext('/onboarding?site=a.com'));
    }

    // ---------------------------------------------------------------- الرابط السحري

    public function testMagicLinkIsHashedSingleUseAndExpires(): void
    {
        $svc = new MagicLinkService();
        $id = $this->makeUser('magic');
        $email = $this->emailOf($id);

        $this->assertNull($svc->issue('nobody-' . self::PFX . self::DOM), 'مفيش حساب → مفيش توكن (والرد العام واحد)');
        $raw = $svc->issue($email, '1.2.3.4');
        $this->assertMatchesRegularExpression('/^[a-f0-9]{64}$/', (string) $raw);

        $stored = $this->db->query('SELECT token_hash, expires_at FROM magic_login_tokens WHERE user_id = ?', [$id])[0];
        $this->assertNotSame($raw, $stored['token_hash']);
        $this->assertSame(hash('sha256', $raw), $stored['token_hash']);
        $ttl = strtotime($stored['expires_at']) - time();
        $this->assertGreaterThan(14 * 60, $ttl);
        $this->assertLessThanOrEqual(15 * 60 + 5, $ttl);

        $this->assertTrue($svc->isValid($raw));
        $this->assertSame($id, $svc->consume($raw));
        $this->assertNull($svc->consume($raw), 'مرة واحدة بس');
        $this->assertFalse($svc->isValid($raw));
        $this->assertNull($svc->consume('zzz'));
    }

    public function testMagicLinkExpiredNewRequestRevokesOldAndRateLimited(): void
    {
        $svc = new MagicLinkService();
        $id = $this->makeUser('magic2');
        $email = $this->emailOf($id);

        $first = $svc->issue($email);
        $second = $svc->issue($email);
        $this->assertFalse($svc->isValid($first), 'الطلب الجديد بيلغي القديم');
        $this->assertTrue($svc->isValid($second));

        $this->db->query('UPDATE magic_login_tokens SET expires_at = NOW() - INTERVAL 1 SECOND WHERE user_id = ?', [$id]);
        $this->assertNull($svc->consume($second), 'منتهي');

        $third = $svc->issue($email);
        $this->assertNotNull($third);
        $this->assertNull($svc->issue($email), 'الحد 3 طلبات لكل 15 دقيقة');
    }

    public function testMagicLinkNotIssuedForTwoFactorOrInactiveAccounts(): void
    {
        $svc = new MagicLinkService();
        $tfa = $this->makeUser('tfa', ['tfa' => 1]);
        $off = $this->makeUser('off', ['status' => 'inactive']);
        $this->assertNull($svc->issue($this->emailOf($tfa)));
        $this->assertNull($svc->issue($this->emailOf($off)));
    }

    public function testRoutesAreRegistered(): void
    {
        $web = file_get_contents(dirname(__DIR__, 2) . '/app/routes/web.php');
        $api = file_get_contents(dirname(__DIR__, 2) . '/app/routes/api.php');
        foreach (["'/login/magic'", "'/login/magic/{token}'", "'/activation/unsubscribe/{token}'", "'/welcome/business-type'"] as $r) {
            $this->assertStringContainsString($r, $web);
        }
        $this->assertStringContainsString("'/api/activation/business-type'", $api);
        $cron = require dirname(__DIR__, 2) . '/cron/schedule.php';
        $this->assertSame('send_activation_emails.php', $cron['activation_emails']['file']);
        $this->assertFileExists(dirname(__DIR__, 2) . '/cron/' . $cron['activation_emails']['file']);
    }
}
