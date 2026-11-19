<?php

/**
 * أولويات بريد النظام: الحرج مايتمنعش لما ميزانية الـ bulk تخلص، تجميع تنبيهات الأدمن في إيميل واحد،
 * رد 451 = تأجيل ثم إرسال عند الإعادة، مفيش إرسال مزدوج، فشل نهائي بعد 5 محاولات، والصحة بتعدّ المؤجّل لوحده.
 * من غير SMTP حقيقي: Mailer بيتبدّل بنسخة بتنفّذ سيناريو ردود جاهز.
 */

use PHPUnit\Framework\TestCase;

final class FakeSmtpMailer extends Mailer
{
    /** @var array<int,array> ردود جاهزة بالترتيب؛ لو فاضية = نجاح */
    public static array $script = [];
    /** @var array<int,string> كل رسالة اتحاولت فعلًا (subject) */
    public static array $attempts = [];

    protected function deliver(string $toEmail, string $toName, string $subject, string $htmlBody, array $extraHeaders = []): array
    {
        self::$attempts[] = $subject;
        return array_shift(self::$script) ?? ['success' => true];
    }
}

final class SystemMailPriorityTest extends TestCase
{
    private const RATELIMIT = 'رد غير متوقع من سيرفر البريد: 451 4.7.1 Ratelimit "hostinger_out_ratelimit" exceeded';
    private const KEYS = ['mail_budget_normal_hour', 'mail_budget_normal_day', 'mail_budget_bulk_hour', 'mail_budget_bulk_day', 'mail_cooldown_seconds',
        'admin_mail_batch_minutes', 'admin_mail_last_digest_at', 'admin_alert_emails'];

    private Database $db;
    private SystemSettingsService $settings;
    private array $saved = [];

    protected function setUp(): void
    {
        try {
            $this->db = Database::getInstance();
            $this->settings = new SystemSettingsService();
            $this->db->query('SELECT 1 FROM mail_retry_queue LIMIT 1');
            $this->db->query('SELECT 1 FROM admin_mail_batch LIMIT 1');
        } catch (Throwable $e) {
            $this->markTestSkipped('الـ migration مش متطبّق: ' . $e->getMessage());
        }
        foreach (self::KEYS as $k) {
            $this->saved[$k] = $this->settings->get($k, '');
        }
        $accountKey = (new Mailer())->accountKey();
        $this->settings->set('mail_cooldown_until_' . substr($accountKey, 0, 12), '0');
        $this->clean();
        foreach (['mail_budget_normal_hour' => '30', 'mail_budget_normal_day' => '200', 'mail_budget_bulk_hour' => '15', 'mail_budget_bulk_day' => '100',
            'mail_cooldown_seconds' => '120', 'admin_mail_batch_minutes' => '30', 'admin_mail_last_digest_at' => '0', 'admin_alert_emails' => 'owner@example.com'] as $k => $v) {
            $this->settings->set($k, $v);
        }
        FakeSmtpMailer::$script = [];
        FakeSmtpMailer::$attempts = [];
        MailRetryQueue::$mailerFactory = static fn () => new FakeSmtpMailer();
        AdminMailBatcher::$mailerFactory = static fn () => new FakeSmtpMailer();
        MailPolicy::resetCache();
        AdminMailBatcher::resetCache();
    }

    protected function tearDown(): void
    {
        if (!isset($this->db)) {
            return;
        }
        $this->clean();
        $accountKey = (new Mailer())->accountKey();
        $this->settings->set('mail_cooldown_until_' . substr($accountKey, 0, 12), '0');
        foreach ($this->saved as $k => $v) {
            $this->settings->set($k, (string) $v);
        }
        MailRetryQueue::$mailerFactory = null;
        AdminMailBatcher::$mailerFactory = null;
        MailPolicy::resetCache();
    }

    private function clean(): void
    {
        $this->db->query("DELETE FROM mail_log WHERE to_email LIKE '%@sysmail-test.example' OR to_email = 'owner@example.com'");
        $this->db->query("DELETE FROM mail_retry_queue WHERE to_email LIKE '%@sysmail-test.example' OR to_email = 'owner@example.com'");
        $this->db->query('DELETE FROM admin_mail_batch');
    }

    private function mailer(string $context): FakeSmtpMailer
    {
        $m = new FakeSmtpMailer();
        $m->context($context);
        return $m;
    }

    private function send(string $context, string $subject, string $to = 'u1@sysmail-test.example'): array
    {
        return $this->mailer($context)->send($to, 'T', $subject, '<p>' . $subject . '</p>');
    }

    private function fillSent(string $context, int $n): void
    {
        $host = (new Mailer())->smtpHost();
        for ($i = 0; $i < $n; $i++) {
            $this->db->query("INSERT INTO mail_log (to_email, subject, status, context, smtp_host) VALUES ('fill{$i}@sysmail-test.example', 'fill', 'sent', ?, ?)", [$context, $host]);
        }
    }

    private function logStatus(string $subject): ?string
    {
        $r = $this->db->query('SELECT status FROM mail_log WHERE subject = ? ORDER BY id DESC LIMIT 1', [$subject]);
        return $r[0]['status'] ?? null;
    }

    private function makeDue(): void
    {
        MailPolicy::clearCooldown((new Mailer())->accountKey());
        $this->db->query("UPDATE mail_retry_queue SET next_try_at = DATE_SUB(NOW(), INTERVAL 1 MINUTE) WHERE status = 'pending' AND to_email LIKE '%@sysmail-test.example'");
    }

    public function testClassification(): void
    {
        $this->assertSame('critical', MailPolicy::classify('email_verification'));
        $this->assertSame('critical', MailPolicy::classify('password_reset'));
        $this->assertSame('critical', MailPolicy::classify('MagicLinkService'));
        $this->assertSame('critical', MailPolicy::classify('booking_confirmation'));
        $this->assertSame('critical', MailPolicy::classify('TaxInvoiceService'));
        $this->assertSame('normal', MailPolicy::classify('TrialPlanService'));
        $this->assertSame('bulk', MailPolicy::classify('admin_alert'));
        $this->assertSame('bulk', MailPolicy::classify('LoginAdminAlert'));
        $this->assertSame('bulk', MailPolicy::classify('RegistrationAdminAlert'));
        $this->assertSame('bulk', MailPolicy::classify('owner_digest'));
        $this->assertSame('bulk', MailPolicy::classify(null, ['List-Unsubscribe' => '<x>']));
        $this->assertSame('critical', MailPolicy::classify('admin_alert', [], 'critical'));
    }

    public function testCriticalPassesWhileBulkAndNormalBudgetsAreExhausted(): void
    {
        $this->settings->set('mail_budget_bulk_hour', '2');
        $this->settings->set('mail_budget_normal_hour', '1');
        MailPolicy::resetCache();
        $this->fillSent('admin_alert', 2);
        $this->fillSent('TrialPlanService', 1);

        $bulk = $this->send('admin_alert', 'bulk-over');
        $normal = $this->send('TrialPlanService', 'normal-over');
        $crit = $this->send('email_verification', 'verify-me');

        $this->assertTrue($bulk['deferred'] ?? false, 'bulk فوق الميزانية يتأجّل');
        $this->assertTrue($normal['deferred'] ?? false, 'normal فوق الميزانية يتأجّل');
        $this->assertArrayNotHasKey('deferred', $crit);
        $this->assertTrue($crit['success']);
        $this->assertSame(['verify-me'], FakeSmtpMailer::$attempts, 'الحرج بس اتبعت فعلًا');
        $this->assertSame('sent', $this->logStatus('verify-me'));
        $this->assertSame('deferred', $this->logStatus('bulk-over'));
    }

    public function testCriticalBypassesCooldownButBulkWaitsForIt(): void
    {
        MailPolicy::openCooldown((new Mailer())->accountKey(), 300);
        $this->assertTrue($this->send('admin_alert', 'cool-bulk')['deferred'] ?? false);
        $this->assertTrue($this->send('password_reset', 'cool-critical')['success']);
        $this->assertSame(['cool-critical'], FakeSmtpMailer::$attempts);
    }

    public function testProvider451BecomesDeferredThenSentOnRetry(): void
    {
        FakeSmtpMailer::$script = [['success' => false, 'error' => self::RATELIMIT]];
        $r = $this->send('email_verification', 'v451');
        $this->assertTrue($r['success']);
        $this->assertTrue($r['deferred']);
        $this->assertSame('deferred', $this->logStatus('v451'));
        $q = $this->db->query("SELECT * FROM mail_retry_queue WHERE subject = 'v451'")[0];
        $this->assertSame('pending', $q['status']);
        $this->assertSame(1, (int) $q['attempts']);
        $this->assertSame('critical', $q['priority']);
        $this->assertGreaterThan(MailPolicy::cooldownUntil((new Mailer())->accountKey()), time() + 3601, 'التبريد اتفتح');

        // مش مستحق لسه: ماينفعش يتبعت
        $this->assertSame(0, MailRetryQueue::processDue()['sent']);
        $this->makeDue();
        $run = MailRetryQueue::processDue();
        $this->assertSame(1, $run['sent']);
        $this->assertSame('sent', $this->logStatus('v451'));
        $done = $this->db->query("SELECT status, idem_key FROM mail_retry_queue WHERE subject = 'v451'")[0];
        $this->assertSame('sent', $done['status']);
        $this->assertNull($done['idem_key']);
        // نجاح الإعادة بيقفل التبريد
        $this->assertLessThanOrEqual(time(), MailPolicy::cooldownUntil((new Mailer())->accountKey()));
    }

    public function testRetryIsIdempotent(): void
    {
        FakeSmtpMailer::$script = [['success' => false, 'error' => self::RATELIMIT]];
        $this->send('email_verification', 'idem');
        // نفس الرسالة بالظبط تتبعت تاني (مثلًا ضغطة مكررة) ما تعملش صف تاني
        FakeSmtpMailer::$script = [['success' => false, 'error' => self::RATELIMIT]];
        $this->send('email_verification', 'idem');
        $this->assertSame(1, (int) $this->db->query("SELECT COUNT(*) n FROM mail_retry_queue WHERE subject = 'idem'")[0]['n']);

        $this->makeDue();
        FakeSmtpMailer::$attempts = [];
        MailRetryQueue::processDue();
        MailRetryQueue::processDue(); // تشغيل تاني: مفيش حاجة مستحقة
        $this->assertSame(['idem'], FakeSmtpMailer::$attempts, 'اتبعتت مرة واحدة بس');

        // صف محجوز (sending) من عملية تانية ما يتبعتش
        $this->db->query("INSERT INTO mail_retry_queue (idem_key, priority, to_email, subject, body_html, status, next_try_at, locked_at, attempts) VALUES (?, 'critical', 'x@sysmail-test.example', 'locked', 'b', 'sending', NOW(), NOW(), 1)", [sha1('locked')]);
        FakeSmtpMailer::$attempts = [];
        MailRetryQueue::processDue();
        $this->assertSame([], FakeSmtpMailer::$attempts);
    }

    public function testUltimateFailureAfterMaxTriesIsLoggedFailedWithBackoff(): void
    {
        $rate = ['success' => false, 'error' => self::RATELIMIT];
        FakeSmtpMailer::$script = array_fill(0, 10, $rate);
        $this->send('TrialPlanService', 'giveup');
        $expected = [2 => 15, 3 => 45, 4 => 120];
        for ($try = 2; $try <= 4; $try++) {
            $this->makeDue();
            $run = MailRetryQueue::processDue();
            $this->assertSame(1, $run['deferred'], "محاولة {$try}");
            $q = $this->db->query("SELECT attempts, TIMESTAMPDIFF(MINUTE, NOW(), next_try_at) m FROM mail_retry_queue WHERE subject = 'giveup'")[0];
            $this->assertSame($try, (int) $q['attempts']);
            $this->assertEqualsWithDelta($expected[$try], (int) $q['m'], 1, 'backoff');
            $this->assertSame('deferred', $this->logStatus('giveup'));
        }
        $this->makeDue();
        $run = MailRetryQueue::processDue();
        $this->assertSame(1, $run['failed']);
        $this->assertSame('failed', $this->logStatus('giveup'));
        $q = $this->db->query("SELECT status, attempts, idem_key FROM mail_retry_queue WHERE subject = 'giveup'")[0];
        $this->assertSame('failed', $q['status']);
        $this->assertSame(5, (int) $q['attempts']);
        $this->assertNull($q['idem_key']);
        $this->assertSame(5, count(FakeSmtpMailer::$attempts));
        $this->assertStringContainsString('5', (string) $this->db->query("SELECT error FROM mail_log WHERE subject = 'giveup'")[0]['error']);
    }

    public function testPermanentRejectionAndCustomAccountsStayFailedNotDeferred(): void
    {
        FakeSmtpMailer::$script = [['success' => false, 'error' => 'رد غير متوقع من سيرفر البريد: 550 5.1.1 user unknown']];
        $r = $this->send('email_verification', 'perm');
        $this->assertFalse($r['success']);
        $this->assertSame('failed', $this->logStatus('perm'));
        $this->assertSame(0, (int) $this->db->query("SELECT COUNT(*) n FROM mail_retry_queue WHERE subject = 'perm'")[0]['n']);

        // حساب SMTP تاني (عميل/صندوق تسويق): السلوك القديم، مفيش تأجيل
        FakeSmtpMailer::$script = [['success' => false, 'error' => self::RATELIMIT]];
        $m = $this->mailer('campaign');
        $m->configure(['host' => 'smtp.customer-box.test', 'username' => 'cust@customer-box.test', 'password' => 'x']);
        $r = $m->send('u2@sysmail-test.example', 'T', 'customer-451', '<p>x</p>');
        $this->assertFalse($r['success']);
        $this->assertSame('failed', $this->logStatus('customer-451'));
    }

    public function testAdminAlertBatchingCollapsesManyEventsIntoOneEmail(): void
    {
        for ($i = 1; $i <= 5; $i++) {
            $this->assertTrue(AdminMailBatcher::add('signup', 'signup:' . $i, 'حساب جديد: u' . $i . '@x.test', '', ['payload' => ['name' => "User $i", 'email' => "u$i@x.test", 'ip' => '1.1.1.' . $i, 'country' => 'EG']]));
        }
        // نفس الدخول من نفس الـ IP 3 مرات = صف واحد ×3
        for ($i = 0; $i < 3; $i++) {
            AdminMailBatcher::add('login', 'login:9:5.5.5.5', 'تسجيل دخول: a@x.test', '', ['payload' => ['name' => 'Ali', 'email' => 'a@x.test', 'ip' => '5.5.5.5']]);
        }
        AdminMailBatcher::add('login', 'login:10:6.6.6.6', 'تسجيل دخول: b@x.test', '', ['payload' => ['name' => 'Bo', 'email' => 'b@x.test', 'ip' => '6.6.6.6']]);
        AdminMailBatcher::add('login', 'login:11:7.7.7.7', 'تسجيل دخول: c@x.test', '', ['payload' => ['name' => 'Cy', 'email' => 'c@x.test', 'ip' => '7.7.7.7']]);
        AdminMailBatcher::add('alert', 'health.disk', 'القرص قرب يمتلي', 'x', ['severity' => 'warning']);
        AdminMailBatcher::add('alert', 'health.disk', 'القرص قرب يمتلي', 'x', ['severity' => 'warning']);

        $this->assertSame(3, (int) $this->db->query("SELECT occurrences FROM admin_mail_batch WHERE dedupe_key = 'login:9:5.5.5.5'")[0]['occurrences']);
        $this->assertSame(5 + 5 + 2, AdminMailBatcher::pendingCount());

        FakeSmtpMailer::$attempts = [];
        // flush بيستخدم Mailer الحقيقي: نبدّله بالمصنع المؤقت عن طريق الطابور (الإرسال العادي بيروح للـ Fake عبر deliver)
        $res = $this->flushWithFake();
        $this->assertSame(1, $res['sent'], 'إيميل واحد للملخص كله');
        $this->assertCount(1, FakeSmtpMailer::$attempts);
        $this->assertStringContainsString('5 حساب جديد', FakeSmtpMailer::$attempts[0]);
        $this->assertStringContainsString('5 تسجيل دخول من 3 IP', FakeSmtpMailer::$attempts[0]);
        $this->assertSame(0, AdminMailBatcher::pendingCount(), 'كل الأحداث اتعلّمت متبعتة');

        // أحداث جديدة جوه النافذة (30 دقيقة) = مستنية، مفيش إيميل تاني
        AdminMailBatcher::add('signup', 'signup:99', 'حساب جديد', '', ['payload' => ['email' => 'z@x.test']]);
        FakeSmtpMailer::$attempts = [];
        $again = $this->flushWithFake();
        $this->assertTrue($again['waiting']);
        $this->assertSame([], FakeSmtpMailer::$attempts);
        $this->assertSame(1, AdminMailBatcher::pendingCount());
    }

    private function flushWithFake(): array
    {
        return AdminMailBatcher::flush(false);
    }

    public function testUrgentIsImmediateAndDeduped(): void
    {
        $this->assertTrue(AdminMailBatcher::isUrgent('health.payments_failed', 'warning'));
        $this->assertTrue(AdminMailBatcher::isUrgent('health.database', 'critical'));
        $this->assertFalse(AdminMailBatcher::isUrgent('health.disk', 'warning'));
        $this->assertFalse(AdminMailBatcher::isUrgent('event.churn.5', 'warning'));
        $this->assertFalse(AdminMailBatcher::isUrgent('health.mail_delivery', 'critical'), 'البريد نفسه مش عاجل بالإيميل');
    }

    public function testHealthCountsDeferredSeparatelyFromFailed(): void
    {
        // أول 451 بيفتح التبريد، فالـ normal بيتأجّل بسببه من غير ما يحاول، والحرج التاني بيعدّي ويتبعت
        FakeSmtpMailer::$script = [['success' => false, 'error' => self::RATELIMIT]];
        $this->send('email_verification', 'h-crit');
        $this->send('TrialPlanService', 'h-norm');
        $this->send('email_verification', 'h-ok');
        $s = MailLog::stats(1);
        $this->assertSame(2, $s['deferred']);
        $this->assertSame(0, $s['failed'] - $this->baselineFailed(), 'التأجيل مش فشل');

        $by = MailLog::statsByClass(1);
        $this->assertGreaterThanOrEqual(1, $by['critical']['deferred']);
        $this->assertGreaterThanOrEqual(1, $by['normal']['deferred']);

        // بعد ما الإعادة تنجح: مبقاش deferred ومبقاش failed
        $this->makeDue();
        FakeSmtpMailer::$script = [];
        MailRetryQueue::processDue();
        $s2 = MailLog::stats(1);
        $this->assertSame(0, $s2['deferred']);
        $this->assertSame($s['failed'], $s2['failed']);

        // رسالة حرجة اتأخرت أكتر من 30 دقيقة
        $this->db->query("UPDATE mail_retry_queue SET created_at = DATE_SUB(NOW(), INTERVAL 45 MINUTE) WHERE subject = 'h-crit'");
        $d = MailRetryQueue::criticalDelays(30, 7);
        $this->assertGreaterThanOrEqual(1, $d['count']);
        $this->assertGreaterThanOrEqual(44, $d['max_minutes']);

        $top = MailLog::topContexts(1, 3);
        $this->assertNotEmpty($top);
        $this->assertLessThanOrEqual(3, count($top));

        $report = (new PlatformHealthService())->report();
        $keys = [];
        foreach ($report['sections'] as $sec) {
            foreach ($sec['checks'] as $c) {
                $keys[$c['key']] = $c;
            }
        }
        $this->assertArrayHasKey('mail_classes', $keys);
        $this->assertArrayHasKey('mail_critical_delay', $keys);
        $this->assertSame('warn', $keys['mail_critical_delay']['status']);
        $this->assertArrayHasKey('mail_top_contexts', $keys);
    }

    private function baselineFailed(): int
    {
        return (int) $this->db->query("SELECT COUNT(*) n FROM mail_log WHERE status = 'failed' AND created_at >= DATE_SUB(NOW(), INTERVAL 1 HOUR) AND to_email NOT LIKE '%@sysmail-test.example'")[0]['n'];
    }
}
