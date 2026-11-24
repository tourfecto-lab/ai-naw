<?php

use PHPUnit\Framework\TestCase;

/**
 * المكتب (Office): المحرّك (منع التكرار + الحصة اليومية + ساعات الشغل)، كل موظف على بيانات تجريبية (قواعد بس من غير AI)،
 * دورة الموافقة والتنفيذ، اجتماع الصباح (أقصى 5 قرارات)، درجة الأسبوع، وسطر الملخص، وحماية الكنترولر (أدمن + CSRF)،
 * وإن كل حاجة بتفشل بأمان قبل تطبيق الـ migration.
 */
final class OfficeTest extends TestCase
{
    private Database $db;
    private array $userIds = [];
    private array $ticketIds = [];
    private array $cleanup = [];
    private array $serverBackup = [];
    private array $postBackup = [];
    private string $tag;

    protected function setUp(): void
    {
        $this->db = Database::getInstance();
        $this->db->query("DELETE FROM system_settings WHERE setting_key IN ('office_ai_enabled','office_ai_daily_cap')");
        $this->tag = 'office-test-' . bin2hex(random_bytes(4));
        $this->serverBackup = $_SERVER;
        $this->postBackup = $_POST;
        new PlatformOutreachService(); // بيعمل جداول platform_leads لو مش موجودة
        foreach (['office_tasks', 'office_task_log', 'office_employees', 'office_chat', 'office_meetings', 'office_dev_tickets', 'office_qa_runs', 'office_experiments'] as $t) {
            $this->db->query("DELETE FROM {$t}");
        }
        OfficeStore::resetCache();
        OfficeStaff::resetCache();
        OfficeStore::setNow(null);
        OfficeQaEngineer::$healthProvider = null;
        OfficeAccountant::$costProvider = null;
        OfficeAi::$generator = null;
        // أي استدعاء AI أثناء توليد المهام = فشل (الموظفين لازم يشتغلوا من غير AI)
        OfficeAi::$generator = static function (string $p): ?string {
            throw new RuntimeException('AI must not be called while generating tasks');
        };
    }

    protected function tearDown(): void
    {
        $this->db->query("DELETE FROM system_settings WHERE setting_key IN ('office_ai_enabled','office_ai_daily_cap')");
        foreach (['office_tasks', 'office_task_log', 'office_employees', 'office_chat', 'office_meetings', 'office_dev_tickets', 'office_qa_runs', 'office_experiments'] as $t) {
            try {
                $this->db->query("DELETE FROM {$t}");
            } catch (Throwable $e) {
            }
        }
        foreach ($this->cleanup as [$sql, $args]) {
            $this->db->query($sql, $args);
        }
        foreach ($this->ticketIds as $id) {
            $this->db->query('DELETE FROM support_tickets WHERE id = ?', [$id]);
        }
        foreach ($this->userIds as $id) {
            $this->db->query('DELETE FROM subscriptions WHERE user_id = ?', [$id]);
            $this->db->query('DELETE FROM invoices WHERE user_id = ?', [$id]);
            $this->db->query('DELETE FROM users WHERE id = ?', [$id]);
        }
        $this->restoreTables();
        OfficeStore::resetCache();
        OfficeStaff::resetCache();
        OfficeStore::setNow(null);
        OfficeQaEngineer::$healthProvider = null;
        OfficeAccountant::$costProvider = null;
        OfficeAi::$generator = null;
        $_SERVER = $this->serverBackup;
        $_POST = $this->postBackup;
        Csrf::token();
    }

    // ------------------------------------------------------------------ أدوات

    private function user(string $role = 'user', array $extra = []): array
    {
        $email = $this->tag . '-' . bin2hex(random_bytes(3)) . '@tourfecto.test';
        $cols = array_merge(['email' => $email, 'password' => 'x', 'company_name' => 'Office Co ' . $this->tag, 'role' => $role, 'status' => 'active', 'created_at' => date('Y-m-d H:i:s')], $extra);
        $this->db->query(
            'INSERT INTO users (' . implode(',', array_keys($cols)) . ') VALUES (' . implode(',', array_fill(0, count($cols), '?')) . ')',
            array_values($cols)
        );
        $id = (int) $this->db->query('SELECT id FROM users WHERE email = ?', [$email])[0]['id'];
        $this->userIds[] = $id;
        return ['id' => $id, 'email' => $email, 'role' => $role];
    }

    private function generate(string $class): array
    {
        return (new $class())->generate();
    }

    private function keys(array $cands): array
    {
        return array_column($cands, 'key');
    }

    private function hasKeyLike(array $cands, string $prefix): ?array
    {
        foreach ($cands as $c) {
            if (strpos((string) $c['key'], $prefix) === 0) {
                return $c;
            }
        }
        return null;
    }

    private function ticket(int $uid, string $priority = 'normal', int $ago = 30): int
    {
        $id = (int) $this->db->query(
            "INSERT INTO support_tickets (user_id, subject, category, priority, status, last_reply_by, created_at, last_activity_at)
             VALUES (?, ?, 'question', ?, 'open', 'customer', DATE_SUB(NOW(), INTERVAL {$ago} HOUR), DATE_SUB(NOW(), INTERVAL {$ago} HOUR))",
            [$uid, 'مشكلة ' . $this->tag, $priority]
        );
        $this->ticketIds[] = $id;
        return $id;
    }

    private function task(string $emp, string $status = 'new', int $prio = 2, ?string $due = null, ?string $completed = null, ?string $created = null, ?string $action = null): int
    {
        $now = $created ?? date('Y-m-d H:i:s');
        return (int) $this->db->query(
            'INSERT INTO office_tasks (employee_key, dedupe_key, title, why, evidence, action_type, action_payload, status, priority, due_at, created_at, updated_at, completed_at)
             VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?)',
            [$emp, $emp . '|' . bin2hex(random_bytes(6)), 'مهمة ' . $this->tag, 'سبب', '{"items":{}}', $action, $action ? '{}' : null, $status, $prio, $due, $now, $now, $completed]
        );
    }

    /** @var array<string,string> */
    private $renamed = [];

    private function hideTables(): void
    {
        foreach (['office_tasks', 'office_task_log', 'office_employees', 'office_chat', 'office_meetings', 'office_dev_tickets', 'office_qa_runs', 'office_experiments'] as $t) {
            $this->db->query("RENAME TABLE {$t} TO {$t}_hidden");
            $this->renamed[$t] = $t . '_hidden';
        }
        OfficeStore::resetCache();
        OfficeStaff::resetCache();
    }

    private function restoreTables(): void
    {
        foreach ($this->renamed as $t => $h) {
            $this->db->query("RENAME TABLE {$h} TO {$t}");
        }
        $this->renamed = [];
    }

    private function controller(?array $user, array $data = []): AdminOfficeController
    {
        $c = new AdminOfficeController();
        foreach (['authenticated' => $user !== null, 'user' => $user ?? [], 'data' => $data] as $prop => $value) {
            $r = new ReflectionProperty(Controller::class, $prop);
            $r->setAccessible(true);
            $r->setValue($c, $value);
        }
        return $c;
    }

    // ------------------------------------------------------------------ الجاهزية والـ fail-safe

    public function testRosterHasAtLeastEightEmployeesWithClassesAndDefaults(): void
    {
        $all = OfficeStaff::all();
        $this->assertGreaterThanOrEqual(30, count($all));
        foreach (['hr','secretary','growth_head','eng_manager','backend_dev','frontend_dev','qa_test','sre','dba','qa_lead','social','ads','reputation','bookings','pricing','chat','studio','agencies','billing','mailer','infra','perf','crm','analyst','i18n','compliance','help'] as $k) {
            $this->assertArrayHasKey($k, $all, $k);
        }
        foreach ($all as $k => $e) {
            $this->assertTrue(class_exists($e['class']), "$k class");
            $this->assertNotSame('', $e['name']);
            $this->assertArrayHasKey($e['autonomy'], OfficeStaff::AUTONOMY);
            $this->assertTrue(is_subclass_of($e['class'], 'OfficeEmployee'));
        }
    }

    public function testEverythingFailsSafelyBeforeTheMigrationIsApplied(): void
    {
        $this->hideTables();
        $this->assertFalse(OfficeStore::available());
        $res = OfficeTaskEngine::run(['force' => true]);
        $this->assertFalse($res['available']);
        $this->assertSame([], OfficeTaskEngine::tasks());
        $this->assertNull(OfficeReport::digestLine());
        $this->assertFalse(OfficeReport::pushDigestLine());
        $this->assertFalse(OfficeStaff::save('seo', ['name' => 'X'])['ok']);
        $this->assertSame('سلمى', OfficeStaff::get('seo')['name']); // الافتراضي من الكود

        $admin = ['id' => 1, 'email' => 'a@b.c', 'role' => 'super_admin'];
        $res = $this->controller($admin)->state();
        $this->assertTrue($res['success'] ?? false);
        $this->assertFalse($res['data']['available']);
        $this->assertFalse($this->controller($admin)->tasks()['data']['available']);
    }

    // ------------------------------------------------------------------ المحرّك

    public function testEngineIsIdempotentAndRespectsDailyQuota(): void
    {
        $u = $this->user();
        $this->ticket($u['id']);
        $this->ticket($u['id'], 'high', 10);
        $this->ticket($u['id'], 'normal', 50);

        $first = OfficeTaskEngine::runEmployee(OfficeStaff::get('support'), true);
        $this->assertGreaterThanOrEqual(3, $first['created']);
        $count = (int) $this->db->query("SELECT COUNT(*) c FROM office_tasks WHERE employee_key = 'support'")[0]['c'];

        $second = OfficeTaskEngine::runEmployee(OfficeStaff::get('support'), true);
        $this->assertSame(0, $second['created']);
        $this->assertGreaterThanOrEqual(3, $second['duplicates']);
        $this->assertSame($count, (int) $this->db->query("SELECT COUNT(*) c FROM office_tasks WHERE employee_key = 'support'")[0]['c']);

        // حصة = 1 في اليوم
        $this->db->query("DELETE FROM office_tasks");
        $this->assertTrue(OfficeStaff::save('support', ['quota' => 1])['ok']);
        $r = OfficeTaskEngine::runEmployee(OfficeStaff::get('support'), true);
        $this->assertSame(1, $r['created']);
        $this->assertGreaterThanOrEqual(2, $r['over_quota']);
        $again = OfficeTaskEngine::runEmployee(OfficeStaff::get('support'), true);
        $this->assertSame(0, $again['created'], 'الحصة اتستهلكت النهارده');
    }

    public function testUrgentTasksComeFirstWhenQuotaIsTight(): void
    {
        $u = $this->user();
        $this->ticket($u['id'], 'normal', 30);
        $hot = $this->ticket($u['id'], 'urgent', 30);
        OfficeStaff::save('support', ['quota' => 1]);
        OfficeTaskEngine::runEmployee(OfficeStaff::get('support'), true);
        $t = $this->db->query("SELECT * FROM office_tasks WHERE employee_key = 'support' AND dedupe_key LIKE 'support|ticket:%'");
        $this->assertCount(1, $t);
        $this->assertStringContainsString('ticket:' . $hot . ':', $t[0]['dedupe_key']);
        $this->assertSame(1, (int) $t[0]['priority']);
    }

    public function testWorkingHoursAndSwitchAreRespected(): void
    {
        $u = $this->user();
        $this->ticket($u['id']);
        OfficeStore::setNow(strtotime(date('Y-m-d') . ' 03:00:00'));
        $this->assertSame('off_duty', OfficeTaskEngine::runEmployee(OfficeStaff::get('support'))['status']);
        OfficeStore::setNow(strtotime(date('Y-m-d') . ' 12:00:00'));
        $this->assertGreaterThanOrEqual(1, OfficeTaskEngine::runEmployee(OfficeStaff::get('support'))['created']);
        OfficeStaff::save('support', ['enabled' => 0]);
        $this->assertSame('disabled', OfficeTaskEngine::runEmployee(OfficeStaff::get('support'), true)['status']);
        $this->assertFalse(OfficeStaff::get('support')['enabled']);
    }

    public function testStaffSaveValidatesInput(): void
    {
        $this->assertFalse(OfficeStaff::save('nobody', ['name' => 'X'])['ok']);
        $this->assertFalse(OfficeStaff::save('seo', ['autonomy' => 'god-mode'])['ok']);
        $this->assertFalse(OfficeStaff::save('seo', ['from' => 20, 'to' => 10])['ok']);
        $this->assertFalse(OfficeStaff::save('seo', ['quota' => 0])['ok']);
        $this->assertFalse(OfficeStaff::save('seo', ['name' => ' '])['ok']);
        $this->assertTrue(OfficeStaff::save('seo', ['name' => 'ليلى', 'autonomy' => OfficeStaff::LIMITS, 'from' => 6, 'to' => 20])['ok']);
        $e = OfficeStaff::get('seo');
        $this->assertSame(['ليلى', OfficeStaff::LIMITS, 6, 20], [$e['name'], $e['autonomy'], $e['from'], $e['to']]);
    }

    // ------------------------------------------------------------------ كل موظف على بيانات تجريبية

    public function testSeoSpecialistFlagsFailedAndUnpublishedArticles(): void
    {
        $this->db->query("INSERT INTO seo_content_items (campaign_id, topic, keyword, status, error_message, created_at, updated_at) VALUES (777001, ?, 'k', 'failed', 'quota exceeded', NOW(), NOW())", ['موضوع ' . $this->tag]);
        $this->db->query("INSERT INTO seo_content_items (campaign_id, topic, keyword, status, created_at, updated_at) VALUES (777002, ?, 'k', 'generated', NOW() - INTERVAL 10 DAY, NOW() - INTERVAL 5 DAY)", ['مقال ' . $this->tag]);
        $this->cleanup[] = ['DELETE FROM seo_content_items WHERE campaign_id IN (777001, 777002)', []];
        $c = $this->generate('OfficeSeoSpecialist');
        $failed = $this->hasKeyLike($c, 'seo-failed:777001:');
        $this->assertNotNull($failed);
        $this->assertSame('seo_requeue', $failed['action']['type']);
        $this->assertSame('quota exceeded', $failed['evidence']['سبب آخر فشل']);
        $this->assertNotNull($this->hasKeyLike($c, 'seo-unpublished:'));
        $this->assertSame(OfficeActions::COST, OfficeActions::risk('seo_requeue'));
    }

    public function testSeoSpecialistIgnoresArticlesThatAreAlreadyPublished(): void
    {
        $aid = (int) $this->db->query("INSERT INTO ai_articles (user_id, website_id, topic, status) VALUES (999801, 999851, ?, 'published')", ['منشور ' . $this->tag]);
        $this->cleanup[] = ['DELETE FROM ai_articles WHERE id = ?', [$aid]];
        // العنصر لسه "اتولّد" في seo_content_items (مابيتحدّثش) بس المقال نفسه منشور: مايتحسبش "مانشرش"
        $this->db->query("INSERT INTO seo_content_items (campaign_id, article_id, topic, keyword, status, created_at, updated_at) VALUES (777003, ?, ?, 'k', 'generated', NOW() - INTERVAL 10 DAY, NOW() - INTERVAL 5 DAY)", [$aid, 'مقال ' . $this->tag]);
        $this->cleanup[] = ['DELETE FROM seo_content_items WHERE campaign_id = 777003', []];
        $c = $this->generate('OfficeSeoSpecialist');
        $unpub = $this->hasKeyLike($c, 'seo-unpublished:');
        $this->assertTrue($unpub === null || strpos(json_encode($unpub['evidence'], JSON_UNESCAPED_UNICODE), $this->tag) === false, 'المقال المنشور مايظهرش في "مانشرش"');
    }

    public function testSupportAgentFindsWaitingTicketsAndStuckOnboarding(): void
    {
        $u = $this->user('user', ['created_at' => date('Y-m-d H:i:s', time() - 5 * 86400)]);
        $t = $this->ticket($u['id'], 'normal', 30);
        $c = $this->generate('OfficeSupportAgent');
        $tk = $this->hasKeyLike($c, 'ticket:' . $t . ':');
        $this->assertNotNull($tk);
        $this->assertSame('ticket_escalate', $tk['action']['type']);
        $this->assertSame('ticket_reply', $tk['ai']['kind']);
        $stuck = $this->hasKeyLike($c, 'onboarding-stuck:');
        $this->assertNotNull($stuck, 'عميل من 5 أيام من غير موقع');
        $this->assertStringContainsString('Office Co', $stuck['evidence']['العملاء']);
        // تذكرة جديدة (أقل من SLA) مش مستحقة
        $fresh = $this->ticket($u['id'], 'normal', 1);
        $this->assertNull($this->hasKeyLike($this->generate('OfficeSupportAgent'), 'ticket:' . $fresh . ':'));
    }

    public function testSalesManagerBuildsApprovalBatchRepliesAndFollowUps(): void
    {
        $mk = function (string $suffix, array $o) {
            $row = array_merge(['source' => 'import', 'company' => 'Co ' . $suffix, 'email' => $this->tag . $suffix . '@example.test', 'status' => 'new', 'step' => 0, 'approved' => 0, 'track' => 'seo', 'token' => md5($this->tag . $suffix), 'language' => 'ar'], $o);
            $this->db->query('INSERT INTO platform_leads (' . implode(',', array_keys($row)) . ') VALUES (' . implode(',', array_fill(0, count($row), '?')) . ')', array_values($row));
            $id = (int) $this->db->query('SELECT id FROM platform_leads WHERE token = ?', [$row['token']])[0]['id'];
            $this->cleanup[] = ['DELETE FROM platform_leads WHERE id = ?', [$id]];
            return $id;
        };
        $mk('a', []);
        $reply = $mk('b', ['status' => 'replied']);
        $mk('c', ['status' => 'contacted', 'approved' => 1, 'step' => 1, 'next_send_at' => date('Y-m-d H:i:s', time() - 5 * 86400)]);
        $mk('d', ['status' => 'contacted', 'step' => 1, 'report_viewed_at' => date('Y-m-d H:i:s', time() - 3600)]);
        $c = $this->generate('OfficeSalesManager');
        $ap = $this->hasKeyLike($c, 'approve:');
        $this->assertNotNull($ap);
        $this->assertSame('outreach_approve', $ap['action']['type']);
        $this->assertGreaterThanOrEqual(1, $ap['evidence']['مستنية موافقة']);
        $rp = $this->hasKeyLike($c, 'reply:' . $reply . ':');
        $this->assertNotNull($rp);
        $this->assertSame('lead_reply', $rp['ai']['kind']);
        $this->assertNotNull($this->hasKeyLike($c, 'late-followups:'));
        $this->assertNotNull($this->hasKeyLike($c, 'viewed:'));
        $this->assertSame(OfficeActions::OUTBOUND, OfficeActions::risk('outreach_approve'));
    }

    public function testSuccessManagerFindsEndingTrialsInactivePayersAndDueActivation(): void
    {
        $t = $this->user('user', ['created_at' => date('Y-m-d H:i:s', time() - 3 * 86400)]);
        $this->db->query("INSERT INTO subscriptions (user_id, plan_name, plan_type, status, price, trial_ends_at) VALUES (?, 'starter', 'monthly', 'trialing', 0, DATE_ADD(NOW(), INTERVAL 20 HOUR))", [$t['id']]);
        $sid = (int) $this->db->query('SELECT id FROM subscriptions WHERE user_id = ?', [$t['id']])[0]['id'];
        $p = $this->user('user', ['last_login' => date('Y-m-d H:i:s', time() - 30 * 86400)]);
        $this->db->query("INSERT INTO subscriptions (user_id, plan_name, plan_type, status, price) VALUES (?, 'starter', 'monthly', 'active', 29)", [$p['id']]);
        $c = $this->generate('OfficeSuccessManager');
        $tr = $this->hasKeyLike($c, 'trial-ending:' . $sid);
        $this->assertNotNull($tr);
        $this->assertSame(1, $tr['priority'], 'أقل من 24 ساعة = عاجل');
        $this->assertNotNull($this->hasKeyLike($c, 'inactive-paying:'));
        $act = $this->hasKeyLike($c, 'activation-due:');
        $this->assertNotNull($act, 'عميل عمره 3 أيام ومعاهوش إيميل يوم 3');
        $this->assertSame('activation_run', $act['action']['type']);
        $this->assertSame(OfficeActions::OUTBOUND, OfficeActions::risk('activation_run'));
    }

    public function testAccountantFindsPastDueUnpaidInvoicesFailedPaymentsAndCostOverrun(): void
    {
        $u = $this->user();
        $this->db->query("INSERT INTO subscriptions (user_id, plan_name, plan_type, status, price, currency, current_period_end) VALUES (?, 'starter', 'monthly', 'past_due', 49, 'USD', NOW())", [$u['id']]);
        $sid = (int) $this->db->query('SELECT id FROM subscriptions WHERE user_id = ?', [$u['id']])[0]['id'];
        $this->db->query("INSERT INTO invoices (user_id, invoice_number, plan_name, plan_type, amount, currency, status, due_date) VALUES (?, ?, 'starter', 'monthly', 49, 'USD', 'pending', DATE_SUB(CURDATE(), INTERVAL 10 DAY))", [$u['id'], 'OFT-' . substr($this->tag, -8)]);
        $this->db->query("INSERT INTO invoices (user_id, invoice_number, plan_name, plan_type, amount, currency, status, due_date) VALUES (?, ?, 'starter', 'monthly', 49, 'USD', 'failed', CURDATE())", [$u['id'], 'OFF-' . substr($this->tag, -8)]);
        OfficeAccountant::$costProvider = static fn () => ['global' => ['budget' => 500.0, 'pct' => 92.5], 'projected' => 620.0, 'total' => 462.5, 'stopped_providers' => ['OpenAI']];
        $c = $this->generate('OfficeAccountant');
        $this->assertNotNull($this->hasKeyLike($c, 'past-due:' . $sid . ':'));
        $this->assertNotNull($this->hasKeyLike($c, 'unpaid-invoices:'));
        $this->assertNotNull($this->hasKeyLike($c, 'failed-invoices:'));
        $cost = $this->hasKeyLike($c, 'cost-vs-budget:');
        $this->assertNotNull($cost);
        $this->assertSame(1, $cost['priority'], 'موقوف مزوّد = عاجل');
        // الأرقام العادية (تحت 80% ومن غير توقف) مفيهاش مهمة تكلفة
        OfficeAccountant::$costProvider = static fn () => ['global' => ['budget' => 500.0, 'pct' => 10.0], 'projected' => 100.0, 'total' => 50.0, 'stopped_providers' => []];
        $this->assertNull($this->hasKeyLike($this->generate('OfficeAccountant'), 'cost-vs-budget:'));
    }

    public function testQaEngineerTurnsFailingHealthChecksIntoTasks(): void
    {
        OfficeQaEngineer::$healthProvider = static fn () => ['sections' => [
            'cron' => ['title' => 'الكرون', 'checks' => [['key' => 'scheduler', 'label' => 'المنظّم', 'status' => 'fail', 'message' => 'ولا مرة اشتغل', 'action' => 'شغّل الـ cron'], ['key' => 'other', 'label' => 'تمام', 'status' => 'ok', 'message' => 'ok', 'action' => null]]],
            'mail' => ['title' => 'البريد', 'checks' => [['key' => 'mail_failed', 'label' => 'فشل بريد', 'status' => 'warn', 'message' => '7 رسايل فشلت', 'action' => null]]],
        ]];
        $c = $this->generate('OfficeQaEngineer');
        $this->assertCount(2, $c, 'الفاشل والمحذّر بس');
        $cron = $this->hasKeyLike($c, 'health:cron:scheduler:');
        $this->assertSame(1, $cron['priority']);
        $this->assertSame('health_recheck', $cron['action']['type']);
        $mail = $this->hasKeyLike($c, 'health:mail:mail_failed:');
        $this->assertSame('mail_retry', $mail['action']['type']);
        $this->assertSame(2, $mail['priority']);
    }

    public function testContentManagerFindsStaleDraftsBlogGapAndFailedSocialPosts(): void
    {
        $slug = $this->tag;
        $this->db->query("INSERT INTO blog_posts (slug, lang, title, status, updated_at, created_at) VALUES (?, 'ar', ?, 'draft', DATE_SUB(NOW(), INTERVAL 6 DAY), NOW())", [$slug, 'مسودة ' . $this->tag]);
        $pid = (int) $this->db->query('SELECT id FROM blog_posts WHERE slug = ?', [$slug])[0]['id'];
        $this->cleanup[] = ['DELETE FROM blog_posts WHERE id = ?', [$pid]];
        $c = $this->generate('OfficeContentManager');
        $this->assertNotNull($this->hasKeyLike($c, 'draft:' . $pid));
        // فجوة النشر بتظهر لما مفيش منشور آخر 14 يوم (قاعدة الاختبار فاضية من منشورات حديثة)
        $recent = (int) $this->db->query("SELECT COUNT(*) c FROM blog_posts WHERE status='published' AND published_at >= DATE_SUB(NOW(), INTERVAL 14 DAY)")[0]['c'];
        $this->assertSame($recent === 0, $this->hasKeyLike($c, 'blog-gap:') !== null);
    }

    public function testSecurityOfficerFlagsAdminsWithout2faSuspiciousIpsAndMonthlyReview(): void
    {
        $a = $this->user('admin');
        for ($i = 0; $i < 11; $i++) {
            $this->db->query("INSERT INTO login_history (user_id, email_attempted, status, ip_address, created_at) VALUES (NULL, ?, 'failed', '198.51.100.77', NOW())", ['x' . $i . '@t.test']);
        }
        $this->cleanup[] = ["DELETE FROM login_history WHERE ip_address = '198.51.100.77'", []];
        $c = $this->generate('OfficeSecurityOfficer');
        $no2fa = $this->hasKeyLike($c, 'admin-no-2fa:');
        $this->assertNotNull($no2fa);
        $this->assertStringContainsString($a['email'], $no2fa['evidence']['الحسابات'] . '');
        $ip = $this->hasKeyLike($c, 'suspicious-ip:' . md5('198.51.100.77'));
        $this->assertNotNull($ip);
        $this->assertSame(11, $ip['evidence']['محاولات فاشلة']);
        $this->assertNotNull($this->hasKeyLike($c, 'role-review:'));
    }

    // ------------------------------------------------------------------ الموافقة والتنفيذ

    public function testApprovalFlowExecutesExistingServiceAndLogsEverything(): void
    {
        $u = $this->user();
        $tid = $this->ticket($u['id'], 'normal', 30);
        OfficeTaskEngine::runEmployee(OfficeStaff::get('support'), true);
        $task = $this->db->query("SELECT id, status, action_type FROM office_tasks WHERE dedupe_key LIKE ?", ['support|ticket:' . $tid . ':%'])[0];
        $this->assertSame('waiting_approval', $task['status']);
        $this->assertSame('ticket_escalate', $task['action_type']);

        // مستوى "اقتراح فقط": ممنوع التنفيذ
        OfficeStaff::save('support', ['autonomy' => OfficeStaff::SUGGEST]);
        $denied = OfficeTaskEngine::execute((int) $task['id'], 1);
        $this->assertFalse($denied['ok']);
        $this->assertSame('normal', $this->db->query('SELECT priority FROM support_tickets WHERE id = ?', [$tid])[0]['priority']);

        OfficeStaff::save('support', ['autonomy' => OfficeStaff::APPROVAL]);
        $ok = OfficeTaskEngine::execute((int) $task['id'], 1);
        $this->assertTrue($ok['ok'], $ok['message']);
        $this->assertSame('high', $this->db->query('SELECT priority FROM support_tickets WHERE id = ?', [$tid])[0]['priority']);
        $events = array_column(OfficeTaskEngine::logFor((int) $task['id']), 'event');
        $this->assertContains('executed', $events);
        $this->assertContains('created', $events);
        $this->assertSame('in_progress', OfficeTaskEngine::get((int) $task['id'])['status']);

        $this->assertTrue(OfficeTaskEngine::setStatus((int) $task['id'], 'done', 1, 'رديت على العميل')['ok']);
        $this->assertFalse(OfficeTaskEngine::execute((int) $task['id'], 1)['ok'], 'المهمة اتقفلت');
        $this->assertFalse(OfficeTaskEngine::setStatus((int) $task['id'], 'dismissed', 1)['ok']);
        $this->assertFalse(OfficeTaskEngine::setStatus(999999, 'done', 1)['ok']);
        $this->assertFalse(OfficeTaskEngine::setStatus((int) $task['id'], 'waiting_approval', 1)['ok']);
    }

    public function testTaskListSupportsOverdueAndDoneTodayShortcuts(): void
    {
        $past = date('Y-m-d H:i:s', time() - 7200);
        $late = $this->task('seo', 'new', 2, $past);
        $ontime = $this->task('seo', 'new', 2, date('Y-m-d H:i:s', time() + 86400));
        $doneNow = $this->task('seo', 'done', 2, null, date('Y-m-d H:i:s'));
        $doneOld = $this->task('seo', 'done', 2, null, date('Y-m-d H:i:s', time() - 5 * 86400));
        $ids = static fn (array $rows): array => array_map('intval', array_column($rows, 'id'));
        $over = $ids(OfficeTaskEngine::tasks(['overdue' => 1, 'status' => 'open', 'employee' => 'seo']));
        $this->assertContains($late, $over);
        $this->assertNotContains($ontime, $over);
        $today = $ids(OfficeTaskEngine::tasks(['done_today' => 1, 'status' => 'done', 'employee' => 'seo']));
        $this->assertContains($doneNow, $today);
        $this->assertNotContains($doneOld, $today);
        $js = (string) file_get_contents(dirname(__DIR__, 2) . '/public_html/assets/js/office-admin.js');
        foreach (['data-go="tasks|open"', 'data-go="tasks|overdue"', 'data-go="tasks|waiting_approval"', 'data-go="tasks|done_today"'] as $needle) {
            $this->assertStringContainsString($needle, $js, 'كل مربع فيه عدد لازم يفتح مكانه: ' . $needle);
        }
    }

    public function testTasksForRecoveredHealthChecksAreClosedAutomatically(): void
    {
        OfficeQaEngineer::$healthProvider = static fn () => ['sections' => [
            'cron' => ['title' => 'الكرون', 'checks' => [['key' => 'scheduler', 'label' => 'المنظّم', 'status' => 'fail', 'message' => 'واقف', 'action' => null]]],
            'mail' => ['title' => 'البريد', 'checks' => [['key' => 'mail_failed', 'label' => 'بريد', 'status' => 'warn', 'message' => 'فشل', 'action' => null]]],
        ]];
        // موظف على "اقتراح فقط": مفيش تنفيذ تلقائي، فالمهمتين بيفضلوا مفتوحين
        OfficeStaff::save('engineer', ['autonomy' => OfficeStaff::SUGGEST]);
        $emp = OfficeStaff::get('engineer');
        $r = OfficeTaskEngine::runEmployee($emp, true);
        $this->assertSame(2, $r['created']);
        $this->assertSame(0, $r['resolved']);
        // البريد رجع سليم والكرون لسه فاشل: مهمة البريد بس هي اللي تتقفل
        OfficeQaEngineer::$healthProvider = static fn () => ['sections' => [
            'cron' => ['title' => 'الكرون', 'checks' => [['key' => 'scheduler', 'label' => 'المنظّم', 'status' => 'fail', 'message' => 'واقف', 'action' => null]]],
            'mail' => ['title' => 'البريد', 'checks' => [['key' => 'mail_failed', 'label' => 'بريد', 'status' => 'ok', 'message' => 'تمام', 'action' => null]]],
        ]];
        $r = OfficeTaskEngine::runEmployee($emp, true);
        $this->assertSame(1, $r['resolved']);
        $mail = $this->db->query("SELECT id, status, result FROM office_tasks WHERE dedupe_key LIKE 'engineer|health:mail:%'")[0];
        $this->assertSame('done', $mail['status']);
        $this->assertStringContainsString('سليمة', $mail['result']);
        $cron = $this->db->query("SELECT status FROM office_tasks WHERE dedupe_key LIKE 'engineer|health:cron:%'")[0];
        $this->assertContains($cron['status'], ['new', 'waiting_approval']);
        $this->assertContains('auto_resolved', array_column(OfficeTaskEngine::logFor((int) $mail['id']), 'event'));
        // نفس الشرط بمفتاح يوم أحدث: مهمة امبارح بتتقفل (متجددة، من غير ما تتحسب إنجاز) وتتفتح مهمة النهارده
        OfficeStore::setNow(strtotime('+1 day'));
        $r = OfficeTaskEngine::runEmployee($emp, true);
        $old = $this->db->query("SELECT status, result FROM office_tasks WHERE dedupe_key LIKE 'engineer|health:cron:%' ORDER BY id ASC")[0];
        $this->assertSame('dismissed', $old['status']);
        $this->assertStringContainsString('اتجددت', $old['result']);
        $this->assertSame(2, (int) $this->db->query("SELECT COUNT(*) c FROM office_tasks WHERE dedupe_key LIKE 'engineer|health:cron:%'")[0]['c']);
        OfficeStore::setNow(null);
    }

    public function testWithinLimitsAutoRunsOnlySafeActionsAndKeepsOutboundForApproval(): void
    {
        OfficeQaEngineer::$healthProvider = static fn () => ['sections' => [
            'cron' => ['title' => 'الكرون', 'checks' => [['key' => 'scheduler', 'label' => 'المنظّم', 'status' => 'fail', 'message' => 'واقف', 'action' => null]]],
            'mail' => ['title' => 'البريد', 'checks' => [['key' => 'mail_failed', 'label' => 'بريد', 'status' => 'fail', 'message' => 'فشل', 'action' => null]]],
        ]];
        $this->assertSame(OfficeStaff::LIMITS, OfficeStaff::get('engineer')['autonomy']);
        $r = OfficeTaskEngine::runEmployee(OfficeStaff::get('engineer'), true);
        $this->assertSame(2, $r['created']);
        $this->assertSame(1, $r['auto_executed']);
        $mail = $this->db->query("SELECT status FROM office_tasks WHERE dedupe_key LIKE 'engineer|health:mail:%'")[0];
        $this->assertSame('waiting_approval', $mail['status']);
        $cron = $this->db->query("SELECT id FROM office_tasks WHERE dedupe_key LIKE 'engineer|health:cron:%'")[0];
        $this->assertContains('auto_executed', array_column(OfficeTaskEngine::logFor((int) $cron['id']), 'event'));
        // الإجراء الخارجي مايتنفذش تلقائيًا حتى لو اتطلب
        $mailId = (int) $this->db->query("SELECT id FROM office_tasks WHERE dedupe_key LIKE 'engineer|health:mail:%'")[0]['id'];
        $this->assertFalse(OfficeTaskEngine::execute($mailId, 0, true)['ok']);
    }

    public function testHealthRecheckClosesTheTaskWhenTheProblemIsGone(): void
    {
        $state = ['status' => 'fail'];
        OfficeQaEngineer::$healthProvider = function () use (&$state) {
            return ['sections' => ['cron' => ['title' => 'x', 'checks' => [['key' => 'scheduler', 'label' => 'المنظّم', 'status' => $state['status'], 'message' => 'm', 'action' => null]]]]];
        };
        OfficeStaff::save('engineer', ['autonomy' => OfficeStaff::APPROVAL]);
        OfficeTaskEngine::runEmployee(OfficeStaff::get('engineer'), true);
        $id = (int) $this->db->query("SELECT id FROM office_tasks WHERE employee_key = 'engineer'")[0]['id'];
        $state['status'] = 'ok';
        $this->assertTrue(OfficeTaskEngine::execute($id, 5)['ok']);
        $this->assertSame('done', OfficeTaskEngine::get($id)['status']);
    }

    public function testExpireStaleClosesVeryOldOpenTasks(): void
    {
        $old = $this->task('seo', 'new', 2, null, null, date('Y-m-d H:i:s', time() - 40 * 86400));
        $fresh = $this->task('seo');
        $this->assertSame(1, OfficeTaskEngine::expireStale());
        $this->assertSame('dismissed', OfficeTaskEngine::get($old)['status']);
        $this->assertSame('new', OfficeTaskEngine::get($fresh)['status']);
    }

    // ------------------------------------------------------------------ التقارير

    public function testMorningMeetingShowsAtMostFiveDecisions(): void
    {
        for ($i = 0; $i < 8; $i++) {
            $this->task('support', 'waiting_approval', 2, null, null, null, 'ticket_escalate');
        }
        $this->task('seo', 'new', 1);
        $this->task('seo', 'new', 3);
        $m = OfficeReport::morning();
        $this->assertCount(OfficeReport::MAX_DECISIONS, $m['decisions']);
        $this->assertSame(9, $m['decisions_total'], '8 مستنية موافقة + مهمة عاجلة واحدة');
        $this->assertCount(count(OfficeStaff::roster()), $m['employees']);
        $this->assertStringContainsString('9', $m['summary']);
    }

    public function testWeeklyScoreComesFromCompletedVersusOverdueWork(): void
    {
        $now = date('Y-m-d H:i:s');
        $this->task('seo', 'done', 1, null, $now);                       // وزن 3
        $this->task('seo', 'new', 2, date('Y-m-d H:i:s', time() - 3600)); // متأخرة وزن 2
        $this->task('seo', 'dismissed', 1, null, $now);                  // مابتأثرش
        $s = OfficeReport::weeklyScores();
        $this->assertSame(60, $s['seo']['score']);
        $this->assertSame(1, $s['seo']['done']);
        $this->assertSame(1, $s['seo']['overdue']);
        $this->assertNull($s['content']['score'], 'مفيش شغل = من غير درجة');
        $floor = array_column(OfficeReport::floor(), null, 'key');
        $this->assertSame(60, $floor['seo']['score']);
        $this->assertSame(1, $floor['seo']['today_done']);
    }

    public function testDigestLineIsOneLineAndGoesToTheExistingAdminBatcher(): void
    {
        $this->assertNull(OfficeReport::digestLine(), 'مفيش حاجة = مفيش سطر');
        $this->task('support', 'waiting_approval', 2, null, null, null, 'ticket_escalate');
        $line = OfficeReport::digestLine();
        $this->assertNotNull($line);
        $this->assertStringNotContainsString("\n", $line);
        $this->assertStringContainsString('محتاجة قرارك', $line);
        if (AdminMailBatcher::available()) {
            $this->db->query("DELETE FROM admin_mail_batch WHERE kind = 'office'");
            $this->assertTrue(OfficeReport::pushDigestLine());
            $this->assertTrue(OfficeReport::pushDigestLine());
            $rows = $this->db->query("SELECT occurrences, title FROM admin_mail_batch WHERE kind = 'office' AND sent_at IS NULL");
            $this->assertCount(1, $rows, 'سطر واحد في اليوم بيتدمج');
            $this->assertSame($line, $rows[0]['title']);
            $this->db->query("DELETE FROM admin_mail_batch WHERE kind = 'office'");
        }
    }

    // ------------------------------------------------------------------ AI اختياري

    public function testAiDraftIsOptionalBudgetGatedAndNeverSent(): void
    {
        $u = $this->user();
        $tid = $this->ticket($u['id']);
        $this->db->query("INSERT INTO support_ticket_messages (ticket_id, author_id, author_type, body) VALUES (?, ?, 'customer', 'الموقع مش بيفتح')", [$tid, $u['id']]);
        $this->cleanup[] = ['DELETE FROM support_ticket_messages WHERE ticket_id = ?', [$tid]];
        OfficeTaskEngine::runEmployee(OfficeStaff::get('support'), true);
        $id = (int) $this->db->query("SELECT id FROM office_tasks WHERE dedupe_key LIKE ?", ['support|ticket:' . $tid . ':%'])[0]['id'];

        $dr = OfficeAi::draft($id, 1);
        $this->assertTrue($dr['skipped'] ?? false, json_encode($dr, JSON_UNESCAPED_UNICODE));
        OfficeCost::setAiEnabled(true);
        $calls = 0;
        OfficeAi::$generator = static function (string $p) use (&$calls): string {
            $calls++;
            return 'أهلا بيك، شغالين على المشكلة.';
        };
        $res = OfficeAi::draft($id, 1);
        $this->assertTrue($res['ok'], $res['message']);
        $this->assertSame(1, $calls);
        $this->assertSame('أهلا بيك، شغالين على المشكلة.', OfficeTaskEngine::get($id)['ai_draft']);

        // ميزانية AI موقوفة: بيتخطى من غير ما ينادي المزوّد
        $was = CostGuard::isPaused('gemini');
        CostGuard::setPaused('gemini', true);
        try {
            $calls = 0;
            $res = OfficeAi::draft($id, 1);
            $this->assertFalse($res['ok']);
            $this->assertTrue($res['skipped']);
            $this->assertSame(0, $calls);
            $this->assertContains('ai_skipped', array_column(OfficeTaskEngine::logFor($id), 'event'));
        } finally {
            CostGuard::setPaused('gemini', $was);
        }
        // مهمة من غير مسودة AI
        $plain = $this->task('seo');
        $this->assertFalse(OfficeAi::draft($plain, 1)['ok']);
    }

    // ------------------------------------------------------------------ الكنترولر: أدمن + CSRF

    private function clearCsrf(): void
    {
        unset($_SERVER['HTTP_X_CSRF_TOKEN'], $_POST['csrf_token'], $_GET['csrf_token'], $_REQUEST['csrf_token']);
    }

    public function testControllerRejectsNonAdminsOnReadAndWrite(): void
    {
        $user = $this->user('user');
        $this->clearCsrf();
        $this->assertSame(403, $this->controller($user)->state()['code']);
        $this->assertSame(403, $this->controller($user)->tasks()['code']);
        $id = $this->task('seo');
        $res = $this->controller($user, ['status' => 'done', 'csrf_token' => Csrf::token()])->status(['id' => $id]);
        $this->assertSame(403, $res['code']);
        $this->assertSame('new', OfficeTaskEngine::get($id)['status']);
    }

    public function testControllerWritesNeedCsrfAndAdminThenWork(): void
    {
        $admin = $this->user('super_admin');
        $id = $this->task('support', 'waiting_approval', 2, null, null, null, 'ticket_escalate');
        $this->clearCsrf();
        foreach (['status' => ['status' => 'done'], 'execute' => [], 'draft' => []] as $m => $data) {
            $res = $this->controller($admin, $data)->$m(['id' => $id]);
            $this->assertSame(419, $res['code'], $m);
        }
        $this->assertSame(419, $this->controller($admin, ['name' => 'X'])->employee(['key' => 'seo'])['code']);
        $this->assertSame(419, $this->controller($admin, [])->run()['code']);
        $this->assertSame('waiting_approval', OfficeTaskEngine::get($id)['status']);

        $res = $this->controller($admin, ['status' => 'dismissed', 'csrf_token' => Csrf::token()])->status(['id' => $id]);
        $this->assertTrue($res['success'] ?? false, json_encode($res, JSON_UNESCAPED_UNICODE));
        $this->assertSame('dismissed', OfficeTaskEngine::get($id)['status']);

        $res = $this->controller($admin, ['name' => 'سلمى 2', 'autonomy' => 'suggest', 'csrf_token' => Csrf::token()])->employee(['key' => 'seo']);
        $this->assertTrue($res['success'] ?? false);
        $this->assertSame('suggest', OfficeStaff::get('seo')['autonomy']);

        $state = $this->controller($admin)->state();
        $this->assertTrue($state['data']['available']);
        $this->assertCount(count(OfficeStaff::roster()), $state['data']['floor']);
        $this->assertArrayHasKey('csrf_token', $state['data']);
        $listed = $this->controller($admin)->tasks()['data']['tasks'];
        $this->assertIsArray($listed);
    }

    public function testRoutesAndPermissionsAreRegistered(): void
    {
        $this->assertSame('analytics.view', AdminAccess::requiredFor('GET', '/admin/office'));
        $this->assertSame('analytics.view', AdminAccess::requiredFor('GET', '/api/admin/office/tasks'));
        $this->assertSame('system.manage', AdminAccess::requiredFor('POST', '/api/admin/office/tasks/5/execute'));
        $this->assertSame('system.manage', AdminAccess::requiredFor('POST', '/api/admin/office/employees/seo'));
        $web = (string) file_get_contents(dirname(__DIR__, 2) . '/app/routes/web.php');
        $api = (string) file_get_contents(dirname(__DIR__, 2) . '/app/routes/api.php');
        $this->assertStringContainsString("'/office', 'AdminOfficeController', 'page'", $web);
        foreach (['state', 'tasks', 'task', 'status', 'execute', 'draft', 'employee', 'run', 'chat', 'chatHistory', 'agenda', 'meeting', 'dev', 'devStatus', 'qaRun', 'aiSwitch', 'experiments', 'experimentCreate', 'experimentRecord'] as $m) {
            $this->assertMatchesRegularExpression("/AdminOfficeController', '{$m}'/", $api, $m);
            $this->assertTrue(method_exists('AdminOfficeController', $m), $m);
        }
        $map = require dirname(__DIR__, 2) . '/app/Config/project_classmap.php';
        foreach (OfficeStaff::roster() as $r) {
            $this->assertArrayHasKey($r['class'], $map);
            $this->assertFileExists($map[$r['class']]);
        }
        foreach (['OfficeStore', 'OfficeStaff', 'OfficeEmployee', 'OfficeTaskEngine', 'OfficeActions', 'OfficeReport', 'OfficeAi', 'AdminOfficeController', 'OfficeCost', 'OfficeQaRunner', 'OfficeDevQueue', 'OfficeDashboard', 'OfficeChat', 'OfficeMeeting', 'OfficeFunnel', 'OfficeExperiments', 'OfficeRules'] as $c) {
            $this->assertArrayHasKey($c, $map);
            $this->assertFileExists($map[$c]);
        }
    }

    public function testEveryActionTypeInTheCatalogIsKnownAndEmployeesOnlyUseCatalogActions(): void
    {
        foreach (OfficeActions::catalog() as $type => $a) {
            $this->assertContains($a['risk'], [OfficeActions::SAFE, OfficeActions::OUTBOUND, OfficeActions::COST]);
            $this->assertNotSame('', $a['label']);
        }
        $this->assertFalse(OfficeActions::run('delete_everything', [], 1)['ok']);
        $src = '';
        foreach (glob(dirname(__DIR__, 2) . '/app/Services/Office/{*.php,Employees/*.php}', GLOB_BRACE) as $f) {
            $src .= file_get_contents($f);
        }
        // المكتب مابيلمسش ربط/نشر/رد ميتا وواتساب وجوجل
        $this->assertDoesNotMatchRegularExpression('/(graph\.facebook|WhatsAppCloud|OAuth\w*::|GoogleBusiness\w*::|MetaPublisher|connect\/callback)/i', $src);
    }
}
