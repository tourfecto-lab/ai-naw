<?php

/**
 * فحص الإيميل قبل الإرسال، منع العناوين اللي ارتدت، والموافقة التلقائية الاختيارية (مقفولة افتراضيًا).
 * من غير إرسال حقيقي ولا DNS حقيقي (الـ resolver متحقن).
 */

use PHPUnit\Framework\TestCase;

final class OutreachEmailValidationTest extends TestCase
{
    private ?Database $db = null;
    private SystemSettingsService $settings;
    private array $saved = [];
    private const KEYS = ['sales_basis_other', 'sales_basis_eu', 'outreach_company_address', 'outreach_auto_approve_low_risk'];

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
        $boot = new PlatformOutreachService();
        $boot->validator()->suppressedCount(); // بيعمل جداول الفحص
        (new OutreachEmailValidator($this->db->getConnection()))->domainAccepts('boot.evtest.example');
        $this->settings = new SystemSettingsService();
        foreach (self::KEYS as $k) $this->saved[$k] = $this->settings->get($k, '');
        $this->clean();
    }

    protected function tearDown(): void
    {
        if (!$this->db) return;
        $this->clean();
        foreach ($this->saved as $k => $v) $this->settings->set($k, (string) $v);
    }

    private function clean(): void
    {
        $this->db->query("DELETE FROM platform_lead_messages WHERE lead_id IN (SELECT id FROM platform_leads WHERE domain LIKE '%.evtest.example')");
        $this->db->query("DELETE FROM platform_leads WHERE domain LIKE '%.evtest.example'");
        $this->db->query("DELETE FROM platform_email_suppression WHERE email LIKE '%@%.evtest.example'");
        $this->db->query("DELETE FROM platform_mx_cache WHERE domain LIKE '%.evtest.example'");
        $this->db->query("DELETE FROM platform_rcpt_cache WHERE email LIKE '%@%.evtest.example'");
    }

    /** $rcpt: بديل فحص RCPT الحقيقي. لو اتسيب فاضي بيرجع null (مش قادرين نتأكد) عشان الاختبارات ماتعملش اتصال شبكة حقيقي */
    private function svc(?callable $mx = null, ?callable $rcpt = null): PlatformOutreachService
    {
        $svc = new PlatformOutreachService(null, null, fn () => null);
        $svc->mxResolver = $mx ?? fn () => true;
        $svc->rcptResolver = $rcpt ?? fn () => null;
        $svc->checkMx = true;
        return $svc;
    }

    private function lead(string $name, string $country, string $email, string $status = 'new'): int
    {
        $host = substr(strrchr($email, '@'), 1);
        $this->db->query("INSERT INTO platform_leads(source,company,email,domain,country,status,track,token,language) VALUES('t',?,?,?,?,?,'seo',?,'en')", [$name, $email, $host, $country, $status, bin2hex(random_bytes(16))]);
        return (int) $this->db->query('SELECT id FROM platform_leads WHERE email=? ORDER BY id DESC LIMIT 1', [$email])[0]['id'];
    }

    public function testValidatorRejectsBadSyntaxDisposableAndSystemAddresses(): void
    {
        $v = new OutreachEmailValidator(null, fn () => true);
        $this->assertSame('syntax', $v->validate('not-an-email')['reason']);
        $this->assertSame('syntax', $v->validate('a..b@x.com')['reason']);
        $this->assertSame('syntax', $v->validate('a@localhost')['reason']);
        $this->assertSame('disposable', $v->validate('x@mailinator.com')['reason']);
        $this->assertSame('disposable', $v->validate('x@sub.yopmail.com')['reason']);
        $this->assertSame('system_address', $v->validate('postmaster@tours.com')['reason']);
        $this->assertSame('system_address', $v->validate('no-reply@tours.com')['reason']);
        $ok = $v->validate('Info@Nile-Tours.com');
        $this->assertTrue($ok['ok']);
        $this->assertTrue($ok['role'], 'info@ is a company role address: allowed and flagged low-risk');
        $this->assertFalse($v->validate('sara.ahmed@nile-tours.com')['role']);
    }

    public function testNoMxIsRejectedButDnsOutageIsNotHeldAgainstTheCompany(): void
    {
        $this->assertSame('no_mx', (new OutreachEmailValidator(null, fn () => false))->validate('a@dead-domain.com')['reason']);
        $this->assertTrue((new OutreachEmailValidator(null, fn () => null))->validate('a@maybe.com')['ok'], 'unknown DNS result must not reject');
        $this->assertTrue((new OutreachEmailValidator(null, fn () => false))->validate('a@dead-domain.com', false)['ok'], 'DNS check can be skipped');
    }

    public function testMxLookupIsCachedInTheDatabase(): void
    {
        $pdo = $this->db->getConnection();
        $calls = 0;
        $r = function () use (&$calls) { $calls++; return true; };
        $this->assertTrue((new OutreachEmailValidator($pdo, $r))->domainAccepts('cached.evtest.example'));
        $this->assertTrue((new OutreachEmailValidator($pdo, $r))->domainAccepts('cached.evtest.example'));
        $this->assertSame(1, $calls, 'second validator instance reads the DB cache, no new DNS query');
    }

    public function testMailboxCheckIsSkippedByDefaultEvenWhenDnsPasses(): void
    {
        $probed = 0;
        $v = new OutreachEmailValidator(null, fn () => true, function () use (&$probed) { $probed++; return false; });
        $this->assertTrue($v->validate('info@real-tours.evtest.example')['ok'], 'checkMailbox defaults to false: RCPT must not be probed');
        $this->assertSame(0, $probed);
    }

    public function testMailboxCheckRejectsAnExplicitRcptRefusalButAcceptsIndeterminate(): void
    {
        $gone = new OutreachEmailValidator(null, fn () => true, fn () => false);
        $r = $gone->validate('ghost@real-tours.evtest.example', true, true);
        $this->assertFalse($r['ok']);
        $this->assertSame('no_mailbox', $r['reason']);

        $unknown = new OutreachEmailValidator(null, fn () => true, fn () => null);
        $this->assertTrue($unknown->validate('a@real-tours.evtest.example', true, true)['ok'], 'timeout/blocked port 25 must not reject the company');
    }

    public function testMailboxCheckIsCachedInTheDatabase(): void
    {
        $pdo = $this->db->getConnection();
        $calls = 0;
        $probe = function () use (&$calls) { $calls++; return false; };
        $this->assertFalse((new OutreachEmailValidator($pdo, fn () => true, $probe))->mailboxAccepts('cached@rcpt.evtest.example'));
        $this->assertFalse((new OutreachEmailValidator($pdo, fn () => true, $probe))->mailboxAccepts('cached@rcpt.evtest.example'));
        $this->assertSame(1, $calls, 'second validator instance reads the DB cache, no new RCPT probe');
    }

    public function testPreSendCheckOnlyProbesMailboxWhenCallerOptsIn(): void
    {
        $probed = 0;
        $svc = $this->svc(fn () => true, function () use (&$probed) { $probed++; return false; });
        $this->assertNull($svc->preSendCheck('info@real-tours.evtest.example'), 'default call: no RCPT probe, so it passes');
        $this->assertSame(0, $probed);
        $this->assertSame('no_mailbox', $svc->preSendCheck('info@real-tours.evtest.example', true));
        $this->assertSame(1, $probed);
    }

    public function testProactiveCleanQueueMarksRcptRejectedAddressesInvalidWithoutTouchingGoodOnes(): void
    {
        $rcpt = fn (string $email) => str_contains($email, 'bad.') ? false : true;
        $svc = $this->svc(fn () => true, $rcpt);
        $good = $this->lead('Good Co', 'EG', 'info@good.evtest.example');
        $bad = $this->lead('Bad Co', 'EG', 'info@bad.evtest.example');
        $this->db->query('UPDATE platform_leads SET approved=1 WHERE id=?', [$good]);
        $this->db->query('UPDATE platform_leads SET approved=1 WHERE id=?', [$bad]);
        $r = $svc->proactiveCleanQueue(10);
        $this->assertSame('new', $this->db->query('SELECT status FROM platform_leads WHERE id=?', [$good])[0]['status']);
        $badRow = $this->db->query('SELECT status,notes FROM platform_leads WHERE id=?', [$bad])[0];
        $this->assertSame('invalid', $badRow['status']);
        $this->assertStringContainsString('no_mailbox', $badRow['notes']);
        $this->assertSame(1, $r['rejected']);
        $this->assertGreaterThanOrEqual(2, $r['checked']);
    }

    public function testHardBounceSuppressesTheAddressForGood(): void
    {
        $svc = $this->svc();
        $id = $this->lead('Gone Tours', 'EG', 'info@gone.evtest.example', 'contacted');
        $raw = "From: Mail Delivery System <Mailer-Daemon@x.test>\nSubject: Undelivered Mail Returned to Sender\n\nX-Failed-Recipients: info@gone.evtest.example\n550 5.1.1 user unknown";
        $r = $svc->checkBounces(static fn () => [$raw]);
        $this->assertSame(1, $r['bounced']);
        $this->assertTrue($svc->validator()->isSuppressed('info@gone.evtest.example'));
        $this->assertSame('known_bounced', $svc->preSendCheck('INFO@gone.evtest.example'));
        // الشركة اتمسحت وانضافت تاني بنفس العنوان: لسه ممنوع
        $this->db->query('DELETE FROM platform_leads WHERE id=?', [$id]);
        $id2 = $this->lead('Gone Tours Again', 'EG', 'info@gone.evtest.example');
        try {
            $svc->sendLeadEmailNow($id2, '', fn () => ['success' => true]);
            $this->fail('a hard-bounced address must never be emailed again');
        } catch (InvalidArgumentException $e) {
            $this->assertStringContainsString('ارتد', $e->getMessage());
        }
    }

    public function testInstantSendRefusesDisposableAndNoMxWithoutSending(): void
    {
        $sent = 0;
        $send = function () use (&$sent) { $sent++; return ['success' => true]; };
        $a = $this->lead('Temp', 'EG', 'info@mailinator.com');
        $this->db->query("UPDATE platform_leads SET domain='tmp.evtest.example' WHERE id=?", [$a]);
        $b = $this->lead('Dead', 'EG', 'info@dead.evtest.example');
        foreach ([[$a, $this->svc()], [$b, $this->svc(fn () => false)]] as [$id, $svc]) {
            try {
                $svc->sendLeadEmailNow($id, '', $send);
                $this->fail('must be refused');
            } catch (InvalidArgumentException $e) {
                $this->assertNotSame('', $e->getMessage());
            }
        }
        $this->assertSame(0, $sent);
    }

    public function testAutoApproveIsOffByDefaultAndSavedAsBoolean(): void
    {
        $this->assertSame('0', PlatformOutreachService::defaults()['auto_approve_low_risk']);
        $s = $this->svc()->saveSettings(['auto_approve_low_risk' => 'on']);
        $this->assertSame('1', $s['auto_approve_low_risk']);
        $s = $this->svc()->saveSettings(['auto_approve_low_risk' => 'garbage']);
        $this->assertSame('0', $s['auto_approve_low_risk']);
    }

    public function testAutoApproveOnlyLowRiskConfirmedRegionsAndNeverDeAtCa(): void
    {
        $this->settings->set('sales_basis_other', '1');
        $this->settings->set('sales_basis_eu', '1');
        $this->settings->set('outreach_company_address', 'Tourfecto Ltd, 12 Example Street, Cairo, Egypt');
        $ok = $this->lead('Ok Tours', 'EG', 'info@ok.evtest.example');
        $personal = $this->lead('Personal Tours', 'EG', 'sara.ahmed@personal.evtest.example');
        $de = $this->lead('DE Tours', 'DE', 'info@de.evtest.example');
        $at = $this->lead('AT Tours', 'AT', 'info@at.evtest.example');
        $ca = $this->lead('CA Tours', 'CA', 'info@ca.evtest.example');
        $disp = $this->lead('Disposable', 'EG', 'info@dead.evtest.example');
        $svc = $this->svc(fn (string $d) => $d !== 'dead.evtest.example');
        $r = $svc->autoApproveLowRisk($svc->getSettings());
        $appr = fn (int $id) => (int) $this->db->query('SELECT approved FROM platform_leads WHERE id=?', [$id])[0]['approved'];
        $this->assertSame(1, $appr($ok));
        $this->assertSame(0, $appr($personal), 'personal addresses stay for manual approval');
        $this->assertSame(0, $appr($de));
        $this->assertSame(0, $appr($at));
        $this->assertSame(0, $appr($ca));
        $this->assertSame(0, $appr($disp));
        $this->assertSame('invalid', $this->db->query('SELECT status FROM platform_leads WHERE id=?', [$disp])[0]['status'], 'failed validation is parked as invalid');
        $this->assertGreaterThanOrEqual(1, $r['approved']);
    }

    public function testAutoApproveDoesNothingWhenRegionBasisIsNotConfirmed(): void
    {
        $this->settings->set('sales_basis_other', '0');
        $this->settings->set('outreach_company_address', 'Tourfecto Ltd, 12 Example Street, Cairo, Egypt');
        $id = $this->lead('Unconfirmed', 'EG', 'info@unconfirmed.evtest.example');
        $svc = $this->svc();
        $svc->autoApproveLowRisk($svc->getSettings());
        $this->assertSame(0, (int) $this->db->query('SELECT approved FROM platform_leads WHERE id=?', [$id])[0]['approved']);
    }

    public function testTemplateAddressesFromWebsitesAreRejected(): void
    {
        $v = $this->svc()->validator();
        foreach (['contact@yoursite.com', 'name@domain.com', 'info@example.com', 'logo@2x.png', 'user@sentry-next.wixpress.com', 'your@real-tours.evtest.example', 'a1b2c3d4e5f6a1b2c3d4e5f6a1b2@o123.ingest.evtest.example'] as $bad) {
            $r = $v->validate($bad, false);
            $this->assertFalse($r['ok'], $bad);
            $this->assertContains($r['reason'], ['placeholder', 'syntax'], $bad);
        }
        $this->assertTrue($v->validate('info@real-tours.evtest.example', false)['ok'], 'a normal role address is still fine');
    }

    public function testApprovalParksTemplateAddressesInsteadOfSendingThem(): void
    {
        $this->settings->set('sales_basis_other', '1');
        $this->settings->set('outreach_company_address', 'Tourfecto Ltd, 12 Example Street, Cairo, Egypt');
        $good = $this->lead('Good', 'EG', 'info@good.evtest.example');
        $bad = $this->lead('Bad', 'EG', 'contact@yoursite.com');
        $this->db->query("UPDATE platform_leads SET domain='bad.evtest.example' WHERE id=?", [$bad]);
        $n = $this->svc()->approve([$good, $bad]);
        $this->assertSame(1, $n);
        $row = $this->db->query('SELECT approved,status FROM platform_leads WHERE id=?', [$bad])[0];
        $this->assertSame(0, (int) $row['approved']);
        $this->assertSame('invalid', $row['status']);
    }

    public function testBounceGuardIgnoresOldBouncesThatWereOnlyEditedRecently(): void
    {
        $svc = $this->svc();
        $before = $svc->bounceProtection();
        // شركة ارتدت من 10 أيام، وlast_sent_at قديم، لكن اتعدّلت النهارده (زي إيقاف يدوي): مايتحسبش ارتداد الأسبوع ده
        $id = $this->lead('Old Bounce', 'EG', 'info@oldbounce.evtest.example', 'bounced');
        $this->db->query('UPDATE platform_leads SET last_sent_at=DATE_SUB(NOW(),INTERVAL 10 DAY), updated_at=NOW() WHERE id=?', [$id]);
        $this->assertSame($before['bounced'], $svc->bounceProtection()['bounced']);
        // وبعدين ارتداد حقيقي لرسالة اتبعتت النهارده بيتحسب
        $this->db->query('UPDATE platform_leads SET last_sent_at=NOW() WHERE id=?', [$id]);
        $this->assertSame($before['bounced'] + 1, $svc->bounceProtection()['bounced']);
    }

    public function testBounceProtectionReportsNumbersForTheHealthPage(): void
    {
        $bp = $this->svc()->bounceProtection();
        foreach (['sent', 'bounced', 'rate', 'limit', 'tripped', 'suppressed'] as $k) $this->assertArrayHasKey($k, $bp);
        $this->assertSame(8.0, $bp['limit']);
    }

    /**
     * قبل الإصلاح: لما وقاطع الارتداد يوقف الإرسال، run() كانت بترجع 'disabled' من أول سطر من غير ما تتأكد تاني
     * إن النسبة بقت آمنة، فالإرسال يفضل واقف لحد ما مشرف يدوس "شغّل الإرسال" بإيده - وده اللي كان بيحصل فعليًا
     * في الإنتاج بعد ما القائمة بتتنضف. دلوقتي run() لازم ترجّعه لوحدها لو النسبة بقت آمنة.
     */
    public function testRunAutoResumesAfterBouncePauseOnceTheRateIsSafeAgain(): void
    {
        $this->settings->set('outreach_enabled', '0');
        $this->settings->set('outreach_paused_reason', 'bounces');
        $svc = $this->svc();
        // جدول الاختبار فاضي من ارتدادات حقيقية فالنسبة آمنة أصلًا (sent < 30 يعني tooManyBounces() ترجع false دايمًا)
        $svc->run();
        $this->assertSame('1', $this->settings->get('outreach_enabled'));
        $this->assertSame('', $this->settings->get('outreach_paused_reason'));
    }

    public function testRunStaysPausedWhenBounceRateIsStillUnsafe(): void
    {
        $this->settings->set('outreach_enabled', '0');
        $this->settings->set('outreach_paused_reason', 'bounces');
        $id = $this->lead('Bulk Sender', 'EG', 'info@bulksender.evtest.example');
        for ($i = 0; $i < 30; $i++) {
            $this->db->query("INSERT INTO platform_lead_messages(lead_id,step,subject,status,sent_at) VALUES(?,1,'t','sent',NOW())", [$id]);
        }
        for ($i = 0; $i < 3; $i++) {
            $this->lead('Bounced ' . $i, 'EG', 'info@bounced' . $i . '.evtest.example', 'bounced');
        }
        $svc = $this->svc();
        $res = $svc->run();
        $this->assertSame('0', $this->settings->get('outreach_enabled'));
        $this->assertSame('disabled', $res['reason']);
    }
}
