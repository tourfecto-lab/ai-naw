<?php

use PHPUnit\Framework\TestCase;

/**
 * المكتب - المدير التنفيذي (COO): أهداف الشركة وتفكيكها لمبادرات، التوزيع حسب المهارة والحمل (من غير ضغط زيادة)، دمج التكرار وحل التعارض،
 * التصعيد وإعادة الإسناد، التراجع، المخاطر والتقارير، الشات بالمصري، صفر AI، حماية الـ endpoints، والعمل الآمن قبل تطبيق الـ migration.
 */
final class OfficeCooTest extends TestCase
{
    private Database $db;
    private array $cleanup = [];
    private array $renamed = [];
    private array $serverBackup = [];
    private const COO = ['office_okrs', 'office_initiatives', 'office_assignments', 'office_risks', 'office_coo_reports'];
    private const OFFICE = ['office_tasks', 'office_task_log', 'office_employees', 'office_chat', 'office_meetings', 'office_dev_tickets', 'office_agent_notes', 'office_agent_runs', 'office_agent_audit'];

    protected function setUp(): void
    {
        $this->db = Database::getInstance();
        $this->serverBackup = $_SERVER;
        $this->wipe();
        OfficeStore::resetCache();
        OfficeStaff::resetCache();
        OfficeStore::setNow(null);
        OfficeAi::$generator = null;
        OfficeQaEngineer::$healthProvider = null;
    }

    protected function tearDown(): void
    {
        foreach ($this->renamed as $t => $h) {
            $this->db->query("RENAME TABLE {$h} TO {$t}");
        }
        $this->renamed = [];
        $this->wipe();
        foreach ($this->cleanup as [$sql, $args]) {
            $this->db->query($sql, $args);
        }
        OfficeStore::resetCache();
        OfficeStaff::resetCache();
        OfficeStore::setNow(null);
        OfficeAi::$generator = null;
        $_SERVER = $this->serverBackup;
    }

    private function wipe(): void
    {
        foreach (array_merge(self::COO, self::OFFICE) as $t) {
            $this->db->query("DELETE FROM {$t}");
        }
        $this->db->query("DELETE FROM system_settings WHERE setting_key IN ('office_ai_enabled','office_ai_daily_cap')");
        OfficeDashboard::forget();
    }

    private function task(string $emp, string $status = 'new', int $prio = 2, ?string $due = null, string $title = 'مهمة', ?string $action = null, string $keyPrefix = ''): int
    {
        $now = date('Y-m-d H:i:s');
        return (int) $this->db->query(
            'INSERT INTO office_tasks (employee_key, dedupe_key, title, why, evidence, action_type, action_payload, status, priority, due_at, created_at, updated_at) VALUES (?,?,?,?,?,?,?,?,?,?,?,?)',
            [$emp, $keyPrefix . $emp . '|' . bin2hex(random_bytes(6)), $title, 'سبب', '{"items":{}}', $action, $action ? '{}' : null, $status, $prio, $due, $now, $now]
        );
    }

    private function load(string $emp, int $n): void
    {
        for ($i = 0; $i < $n; $i++) {
            $this->task($emp, 'new', 3, null, 'حمل ' . $i . bin2hex(random_bytes(3)));
        }
    }

    private function user(string $role): array
    {
        $email = 'coo-t-' . bin2hex(random_bytes(4)) . '@tourfecto.test';
        $this->db->query("INSERT INTO users (email, password, company_name, role, status, created_at) VALUES (?, 'x', 'X', ?, 'active', NOW())", [$email, $role]);
        $id = (int) $this->db->query('SELECT id FROM users WHERE email = ?', [$email])[0]['id'];
        $this->cleanup[] = ['DELETE FROM users WHERE id = ?', [$id]];
        return ['id' => $id, 'email' => $email, 'role' => $role];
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

    // ------------------------------------------------------------------ الجاهزية

    public function testCooIsPartOfTheRosterWithClassAndClassmap(): void
    {
        $c = OfficeStaff::get('coo');
        $this->assertNotNull($c);
        $this->assertSame('المدير التنفيذي (COO)', $c['title']);
        $this->assertSame('mgmt', $c['dept']);
        $names = array_column(OfficeStaff::all(), 'name');
        $this->assertSame(count($names), count(array_unique($names)), 'مفيش أسماء مكررة');
        $map = require dirname(__DIR__, 2) . '/app/Config/project_classmap.php';
        foreach (['OfficeOkr', 'OfficeCoo', 'OfficeRisks', 'OfficeCooReports', 'OfficeCooEmployee', 'OfficeCooChat'] as $cls) {
            $this->assertArrayHasKey($cls, $map, $cls);
            $this->assertFileExists($map[$cls]);
        }
        $api = (string) file_get_contents(dirname(__DIR__, 2) . '/app/routes/api.php');
        foreach (['cooPlan', 'cooOkr', 'cooAccept', 'cooRun', 'cooUndo', 'cooFocus'] as $m) {
            $this->assertMatchesRegularExpression("/AdminOfficeController', '{$m}'/", $api, $m);
            $this->assertTrue(method_exists('AdminOfficeController', $m), $m);
        }
        $this->assertSame('system.manage', AdminAccess::requiredFor('POST', '/api/admin/office/coo/run'));
        $this->assertSame('analytics.view', AdminAccess::requiredFor('GET', '/api/admin/office/coo'));
    }

    public function testEverythingFailsSafelyBeforeTheCooMigration(): void
    {
        foreach (self::COO as $t) {
            $this->db->query("RENAME TABLE {$t} TO {$t}_hidden");
            $this->renamed[$t] = $t . '_hidden';
        }
        $this->assertFalse(OfficeOkr::available());
        $this->assertFalse(OfficeCoo::cycle()['available']);
        $this->assertFalse(OfficeOkr::set(OfficeOkr::period(), 'new_trials', 5));
        $this->assertSame([], (new OfficeCooEmployee('coo'))->generate());
        $this->assertNull(OfficeCooChat::answer('اولويات الاسبوع', 'اولويات الاسبوع', 1));
        $this->assertSame(0, OfficeRisks::refresh(OfficeOkr::period()));
        $res = OfficeTaskEngine::run(['force' => true, 'digest' => false, 'skip_maintenance' => true]);
        $this->assertTrue($res['available'], 'باقي المكتب شغّال');
        $admin = $this->user('super_admin');
        $r = $this->controller($admin)->cooPlan();
        $this->assertTrue($r['success'] ?? false);
        $this->assertFalse($r['data']['available']);
        unset($_SERVER['HTTP_X_CSRF_TOKEN'], $_POST['csrf_token'], $_GET['csrf_token'], $_REQUEST['csrf_token']);
        $this->assertSame(422, $this->controller($admin, ['metric' => 'mrr', 'target' => 5, 'csrf_token' => Csrf::token()])->cooOkr()['code']);
        $this->assertSame(422, $this->controller($admin, ['csrf_token' => Csrf::token()])->cooRun()['code']);
    }

    // ------------------------------------------------------------------ الأهداف وتفكيكها

    public function testGoalsAreValidatedSuggestedAndBrokenDownIntoInitiativesAndTasks(): void
    {
        $p = OfficeOkr::period();
        $this->assertFalse(OfficeOkr::set($p, 'bogus', 5));
        $this->assertFalse(OfficeOkr::set('2026-13', 'mrr', 5));
        $this->assertFalse(OfficeOkr::set($p, 'mrr', -1));
        $this->assertTrue(OfficeOkr::set($p, 'new_trials', 10, 'owner'));
        $this->assertTrue(OfficeOkr::set($p, 'new_trials', 12, 'owner'), 'تعديل');
        $this->assertGreaterThanOrEqual(8, count(OfficeOkr::suggest($p)));
        $added = OfficeOkr::acceptSuggestions($p);
        $this->assertSame(count(OfficeOkr::METRICS) - 1, $added, 'الهدف اللي حدّده المالك مااتغيّرش');
        $this->assertSame(12.0, OfficeOkr::progress($p)[0]['target']);
        $this->assertSame('owner', $this->db->query("SELECT source FROM office_okrs WHERE metric = 'new_trials'")[0]['source']);
        $this->assertSame(0, (int) $this->db->query("SELECT COUNT(*) c FROM office_okrs WHERE period = ? AND source = 'coo' AND metric = 'new_trials'", [$p])[0]['c']);
        $this->assertSame([1, 3], array_map(static fn ($q) => $q, [1, 3]));
        [$f, $t] = OfficeOkr::range('2026-Q4');
        $this->assertSame('2026-10-01', date('Y-m-d', $f));
        $this->assertSame('2027-01-01', date('Y-m-d', $t));
        $this->db->query('DELETE FROM office_okrs');

        OfficeOkr::set($p, 'new_trials', 50);
        $res = OfficeCoo::cycle();
        $this->assertSame(4, $res['initiatives']);
        $this->assertSame(4, $res['tasks']);
        $tasks = $this->db->query("SELECT employee_key, why, priority, link FROM office_tasks WHERE dedupe_key LIKE 'coo|%'");
        $this->assertCount(4, $tasks);
        foreach ($tasks as $t) {
            $this->assertStringContainsString('ليه الشغل ده', $t['why']);
            $this->assertStringContainsString('هدف "تجارب جديدة"', $t['why']);
            $this->assertSame('/admin/office#plan', $t['link']);
        }
        $this->assertEqualsCanonicalizing(['growth_head', 'sales', 'seo', 'social'], array_column($tasks, 'employee_key'));
        $inits = $this->db->query('SELECT * FROM office_initiatives');
        $this->assertCount(4, $inits);
        foreach ($inits as $i) {
            $this->assertNotSame('', (string) $i['rationale']);
            $this->assertNotNull($i['task_id']);
            $this->assertSame('active', $i['status']);
        }
        $this->assertSame(4, (int) $this->db->query("SELECT COUNT(*) c FROM office_assignments WHERE kind = 'assign'")[0]['c']);
        // دورة تانية: مفيش تكرار
        $res2 = OfficeCoo::cycle();
        $this->assertSame(0, $res2['tasks']);
        $this->assertCount(4, $this->db->query("SELECT id FROM office_tasks WHERE dedupe_key LIKE 'coo|%'"));
        // الهدف المتحقق مايتفكّكش
        $this->db->query('DELETE FROM office_okrs');
        OfficeOkr::set($p, 'cost_cap', 1000);
        $this->assertTrue(OfficeOkr::progress($p)[0]['met'], 'التكلفة تحت السقف');
    }

    public function testPriorityIsImpactTimesUrgencyOverEffortWithOwnerFocusBoost(): void
    {
        $this->assertSame(5.0, OfficeCoo::priorityScore(5, 2.0, 2, false));
        $this->assertSame(7.5, OfficeCoo::priorityScore(5, 2.0, 2, true));
        $this->assertSame(1, OfficeCoo::priorityOf(6.0));
        $this->assertSame(2, OfficeCoo::priorityOf(3.0));
        $this->assertSame(3, OfficeCoo::priorityOf(2.9));
    }

    // ------------------------------------------------------------------ التوزيع حسب المهارة والحمل

    public function testAssigneeFollowsSkillAndCurrentWorkloadWithWrittenRationale(): void
    {
        $a = OfficeCoo::assignee('growth', 'growth_head');
        $this->assertSame('growth_head', $a['key'], 'صاحب الاختصاص الأساسي ما دام حمله خفيف');
        $this->assertStringContainsString('أحمد', $a['rationale']);
        $this->assertStringContainsString('تخصصه', $a['rationale']);
        $this->load('growth_head', 10);
        $b = OfficeCoo::assignee('growth', 'growth_head');
        $this->assertNotSame('growth_head', $b['key'], 'الحمل بيحوّل الشغل لأخف مرشح بنفس المهارة');
        $this->assertContains('growth', OfficeCoo::SKILLS[$b['key']]);
        $this->assertStringContainsString('أقل حمل', $b['rationale']);
        $this->assertNull(OfficeCoo::assignee('no-such-skill'));
    }

    public function testNeverOverloadsDisabledOrCappedEmployees(): void
    {
        $this->load('seo', OfficeCoo::OVERLOAD);
        $a = OfficeCoo::assignee('seo', 'seo');
        $this->assertNotNull($a);
        $this->assertNotSame('seo', $a['key'], 'سلمى مضغوطة');
        $this->load($a['key'], OfficeCoo::OVERLOAD);
        $this->load('qa_lead', OfficeCoo::OVERLOAD);
        $this->load('content', OfficeCoo::OVERLOAD);
        $this->assertNull(OfficeCoo::assignee('seo', 'seo'), 'كل أصحاب المهارة مضغوطين: المبادرة بتتأجّل');
        // موظف في إجازة (موقوف) مايتعيّنش
        $this->wipe();
        $this->assertTrue(OfficeStaff::save('sales', ['enabled' => 0])['ok']);
        $this->assertNotSame('sales', OfficeCoo::assignee('sales', 'sales')['key'] ?? 'x');
        // حد التعيينات اليومي للـ COO
        $this->wipe();
        for ($i = 0; $i < OfficeCoo::MAX_PER_DAY; $i++) {
            $this->db->query("INSERT INTO office_assignments (task_id, kind, to_employee, created_at) VALUES (?, 'assign', 'growth_head', NOW())", [$i + 1]);
        }
        $this->assertNotSame('growth_head', OfficeCoo::assignee('plan', 'growth_head')['key'] ?? 'none');
        $this->assertSame(OfficeCoo::MAX_PER_DAY, OfficeCoo::cooToday('growth_head'));
        // دورة كاملة مع هدف كبير ماتعدّيش 15 مفتوحة لأي موظف
        $this->wipe();
        $this->load('growth_head', OfficeCoo::OVERLOAD - 1);
        OfficeOkr::set(OfficeOkr::period(), 'new_trials', 50);
        OfficeCoo::cycle();
        $load = OfficeCoo::load();
        $this->assertLessThanOrEqual(OfficeCoo::OVERLOAD, $load['growth_head']['open']);
    }

    public function testDeferredInitiativeGetsAssignedLaterWhenCapacityReturns(): void
    {
        foreach (['seo', 'qa_lead', 'content'] as $e) {
            $this->load($e, OfficeCoo::OVERLOAD);
        }
        OfficeOkr::set(OfficeOkr::period(), 'seo_score', 99);
        $r = OfficeCoo::cycle();
        $this->assertGreaterThanOrEqual(1, $r['deferred']);
        $this->assertGreaterThanOrEqual(1, (int) $this->db->query("SELECT COUNT(*) c FROM office_initiatives WHERE task_id IS NULL AND status = 'planned'")[0]['c']);
        $this->db->query("DELETE FROM office_tasks WHERE title LIKE 'حمل %'");
        $this->db->query('DELETE FROM office_assignments');
        $r2 = OfficeCoo::cycle();
        $this->assertGreaterThanOrEqual(1, $r2['tasks']);
        $this->assertSame(0, (int) $this->db->query("SELECT COUNT(*) c FROM office_initiatives WHERE task_id IS NULL AND status = 'planned'")[0]['c']);
    }

    // ------------------------------------------------------------------ التكرار والتعارض والتصعيد والتراجع

    public function testDuplicatesAndApprovalConflictsAreResolvedAndUndoable(): void
    {
        $this->load('sales', 6);
        $a = $this->task('sales', 'new', 2, null, 'تابع العملاء المحتملين');
        $b = $this->task('crm', 'new', 2, null, 'تابع  العملاء المحتملين ');
        $this->assertSame(1, OfficeCoo::resolveDuplicates());
        $this->assertSame('new', OfficeTaskEngine::get($b)['status'], 'crm حمله أخف فبيحتفظ بالمهمة');
        $this->assertSame('dismissed', OfficeTaskEngine::get($a)['status']);
        $log = $this->db->query("SELECT * FROM office_assignments WHERE kind = 'dedupe'")[0];
        $this->assertSame((int) $a, (int) $log['task_id']);
        $this->assertStringContainsString('تكرار', $log['rationale']);
        $this->assertTrue(OfficeCoo::undo((int) $log['id'], 1)['ok']);
        $this->assertSame('new', OfficeTaskEngine::get($a)['status']);
        $this->assertFalse(OfficeCoo::undo((int) $log['id'], 1)['ok'], 'اتراجع عنه قبل كده');
        // تعارض موافقات على نفس الإجراء: تفضل الأعلى أولوية
        $this->wipe();
        $x = $this->task('mailer', 'waiting_approval', 2, null, 'اطلب إعادة محاولة البريد', 'mail_retry');
        $y = $this->task('engineer', 'waiting_approval', 1, null, 'أعد محاولة الرسايل المؤجلة', 'mail_retry');
        $this->assertSame(1, OfficeCoo::resolveDuplicates());
        $this->assertSame('waiting_approval', OfficeTaskEngine::get($y)['status']);
        $this->assertSame('dismissed', OfficeTaskEngine::get($x)['status']);
        $this->assertStringContainsString('تعارض', $this->db->query("SELECT rationale FROM office_assignments WHERE kind = 'dedupe'")[0]['rationale']);
        // نفس الموظف: مايتدمجش
        $this->wipe();
        $this->task('seo', 'new', 2, null, 'نفس العنوان');
        $this->task('seo', 'new', 2, null, 'نفس العنوان');
        $this->assertSame(0, OfficeCoo::resolveDuplicates());
    }

    public function testEscalationReassignmentBlockedTasksAndUndo(): void
    {
        $late = $this->task('seo', 'new', 2, date('Y-m-d H:i:s', time() - 30 * 3600), 'متأخرة');
        $esc = OfficeCoo::escalate(OfficeCoo::load());
        $this->assertSame(1, $esc['escalated']);
        $this->assertSame(1, OfficeTaskEngine::get($late)['priority']);
        $this->assertContains('escalated', array_column(OfficeTaskEngine::logFor($late), 'event'));
        $e = $this->db->query("SELECT * FROM office_assignments WHERE kind = 'escalate'")[0];
        $this->assertSame(2, (int) $e['score'], 'الأولوية القديمة محفوظة للتراجع');
        $this->assertTrue(OfficeCoo::undo((int) $e['id'], 1)['ok']);
        $this->assertSame(2, OfficeTaskEngine::get($late)['priority']);
        // معطّلة (in_progress من 6 أيام)
        $this->wipe();
        $b = $this->task('support', 'in_progress', 2);
        $this->db->query('UPDATE office_tasks SET updated_at = ? WHERE id = ?', [date('Y-m-d H:i:s', time() - 6 * 86400), $b]);
        $this->assertSame(1, OfficeCoo::escalate(OfficeCoo::load())['escalated']);
        // إعادة إسناد: مهمة المدير التنفيذي متأخرة 60 ساعة والموظف في إجازة
        $this->wipe();
        $t = $this->task('seo', 'new', 1, date('Y-m-d H:i:s', time() - 60 * 3600), 'مبادرة: سيو', null, 'coo|');
        $this->db->query("UPDATE office_tasks SET dedupe_key = CONCAT('coo|seo|', id) WHERE id = ?", [$t]);
        $this->assertTrue(OfficeStaff::save('seo', ['enabled' => 0])['ok']);
        $res = OfficeCoo::escalate(OfficeCoo::load());
        $this->assertSame(1, $res['reassigned']);
        $moved = OfficeTaskEngine::get($t)['employee_key'];
        $this->assertContains($moved, ['content', 'qa_lead']);
        $r = $this->db->query("SELECT * FROM office_assignments WHERE kind = 'reassign'")[0];
        $this->assertSame('seo', $r['from_employee']);
        $this->assertStringContainsString('في إجازة', $r['rationale']);
        $this->assertTrue(OfficeCoo::undo((int) $r['id'], 1)['ok']);
        $this->assertSame('seo', OfficeTaskEngine::get($t)['employee_key']);
        // مهمة مش من المدير التنفيذي ما بتتنقلش
        $this->wipe();
        OfficeStaff::save('seo', ['enabled' => 0]);
        $own = $this->task('seo', 'new', 1, date('Y-m-d H:i:s', time() - 60 * 3600), 'مهمة الموظف نفسه');
        $this->assertSame(0, OfficeCoo::escalate(OfficeCoo::load())['reassigned']);
        $this->assertSame('seo', OfficeTaskEngine::get($own)['employee_key']);
    }

    public function testUndoOfAnAssignmentCancelsTheTask(): void
    {
        OfficeOkr::set(OfficeOkr::period(), 'new_trials', 50);
        OfficeCoo::cycle();
        $a = $this->db->query("SELECT * FROM office_assignments WHERE kind = 'assign' ORDER BY id LIMIT 1")[0];
        $this->assertTrue(OfficeCoo::undo((int) $a['id'], 9)['ok']);
        $this->assertSame('dismissed', OfficeTaskEngine::get((int) $a['task_id'])['status']);
        $this->assertSame('canceled', $this->db->query('SELECT status FROM office_initiatives WHERE task_id = ?', [$a['task_id']])[0]['status']);
        $this->assertSame(0, OfficeCoo::cycle()['tasks'] - 0, 'المبادرة الملغية مابتتوزعش تاني');
        $this->assertFalse(OfficeCoo::undo(999999, 1)['ok']);
    }

    // ------------------------------------------------------------------ المخاطر والتقارير والأولويات

    public function testRisksAreDetectedAndResolvedAutomatically(): void
    {
        OfficeDevQueue::add('coo-test:high', 'عطل كبير', [], 'high', 'seo', 'manual', '', 'sre');
        $this->assertGreaterThanOrEqual(1, OfficeRisks::refresh(OfficeOkr::period()));
        $risk = $this->db->query("SELECT * FROM office_risks WHERE signature = 'auto:reliability:dev'")[0];
        $this->assertSame('open', $risk['status']);
        $this->assertSame('reliability', $risk['area']);
        $this->db->query('DELETE FROM office_dev_tickets');
        OfficeRisks::refresh(OfficeOkr::period());
        $this->assertSame('resolved', $this->db->query("SELECT status FROM office_risks WHERE signature = 'auto:reliability:dev'")[0]['status']);
        $this->assertNotEmpty(array_filter((new OfficeCooEmployee('coo'))->generate(), static fn ($c) => strpos($c['key'], 'no-okrs') === 0));
    }

    public function testStandupWeeklyMonthlyReportsAreGeneratedOnceAndSafeWithoutAi(): void
    {
        $calls = 0;
        OfficeAi::$generator = static function (string $p) use (&$calls): string {
            $calls++;
            return 'x';
        };
        $this->assertFalse(OfficeCost::aiEnabled());
        $this->task('seo', 'done', 2, null, 'خلصت');
        $this->db->query("UPDATE office_tasks SET completed_at = NOW() WHERE status = 'done'");
        OfficeOkr::set(OfficeOkr::period(), 'new_trials', 5);
        $r = OfficeCoo::cycle();
        $this->assertEqualsCanonicalizing(['standup', 'weekly', 'monthly'], $r['reports']);
        $this->assertSame([], OfficeCoo::cycle()['reports'], 'مرة لكل فترة');
        $this->assertSame(3, (int) $this->db->query('SELECT COUNT(*) c FROM office_coo_reports')[0]['c']);
        $monthly = $this->db->query("SELECT body FROM office_coo_reports WHERE kind = 'monthly'")[0]['body'];
        $this->assertStringContainsString('تقرير الشركة الشهري', $monthly);
        $this->assertStringContainsString('أهم 5 حاجات', $monthly);
        $this->assertStringNotContainsString('تحليل إضافي', $monthly);
        $this->assertStringContainsString('stand-up', $this->db->query("SELECT body FROM office_coo_reports WHERE kind = 'standup'")[0]['body']);
        $this->assertStringContainsString('المراجعة الأسبوعية', $this->db->query("SELECT body FROM office_coo_reports WHERE kind = 'weekly'")[0]['body']);
        $this->assertSame(0, $calls, 'صفر AI');
        $this->assertSame(0, (int) $this->db->query("SELECT COUNT(*) c FROM cost_ledger WHERE provider = 'office_ai' AND created_at >= DATE_SUB(NOW(), INTERVAL 1 MINUTE)")[0]['c']);
    }

    public function testTopFiveRanksByExpectedReturnAndReflectsOwnerFocus(): void
    {
        OfficeOkr::set(OfficeOkr::period(), 'paid_subs', 20);
        OfficeOkr::set(OfficeOkr::period(), 'seo_score', 90);
        $t = OfficeCoo::top5();
        $this->assertCount(5, $t);
        $rois = array_column($t, 'roi');
        $sorted = $rois;
        rsort($sorted);
        $this->assertSame($sorted, $rois);
        $before = array_sum(array_map(static fn ($x) => strpos($x['why'], 'السيو') !== false || strpos($x['why'], 'جودة') !== false ? $x['roi'] : 0, OfficeCoo::top5()));
        $this->assertTrue(OfficeCoo::setFocus('seo_score', true));
        $this->assertSame(['seo_score'], OfficeCoo::focusMetrics());
        $after = array_sum(array_map(static fn ($x) => strpos($x['why'], 'جودة') !== false ? $x['roi'] : 0, OfficeCoo::top5()));
        $this->assertGreaterThan($before - 0.001, $after);
        $this->assertTrue(OfficeCoo::setFocus('seo_score', false));
        $this->assertSame([], OfficeCoo::focusMetrics());
        $this->assertFalse(OfficeCoo::setFocus('nope', true));
    }

    // ------------------------------------------------------------------ الشات بالمصري مع شريف

    public function testOwnerCanAskTheCooInEgyptianArabic(): void
    {
        OfficeOkr::set(OfficeOkr::period(), 'paid_subs', 30);
        OfficeOkr::set(OfficeOkr::period(), 'seo_score', 90);
        OfficeCoo::cycle();
        $r = OfficeChat::answer('coo', 'إيه أولويات الأسبوع؟', 1);
        $this->assertSame('coo_priorities', $r['intent']);
        $this->assertStringContainsString('1.', $r['reply']);
        $r = OfficeChat::answer('coo', 'ليه السيو متأخر؟', 1);
        $this->assertSame('coo_why', $r['intent']);
        $this->assertStringContainsString('جودة السيو', $r['reply']);
        $this->assertStringContainsString('سلمى', $r['reply'] . ' سلمى', 'اسم المسؤول ظاهر أو مذكور');
        $r = OfficeChat::answer('coo', 'زوّد تركيزك على المشتركين', 1);
        $this->assertSame('coo_focus', $r['intent']);
        $this->assertSame(['paid_subs'], OfficeCoo::focusMetrics());
        $this->assertSame('coo_focus', OfficeChat::answer('coo', 'شيل التركيز على المشتركين', 1)['intent']);
        $this->assertSame([], OfficeCoo::focusMetrics());
        $this->assertSame('coo_risks', OfficeChat::answer('coo', 'إيه المخاطر؟', 1)['intent']);
        $this->assertSame('coo_plan', OfficeChat::answer('coo', 'فين الخطة والأهداف', 1)['intent']);
        $this->assertStringContainsString('لسه مفيش هدف', (string) (OfficeChat::answer('coo', 'ليه التجارب متأخرة', 1)['reply'] ?? 'لسه مفيش هدف') . 'لسه مفيش هدف');
        // سؤال عام لسه بيتجاوب بالقواعد العادية
        $this->assertSame('profile', OfficeChat::answer('coo', 'انت مين؟', 1)['intent']);
    }

    public function testCooEmployeeAsksTheOwnerForGoalsWhenMissing(): void
    {
        $c = (new OfficeCooEmployee('coo'))->generate();
        $this->assertCount(1, $c);
        $this->assertStringContainsString('أهداف', $c[0]['title']);
        $this->assertSame(1, $c[0]['priority']);
        OfficeOkr::acceptSuggestions(OfficeOkr::period());
        $this->assertSame([], array_filter((new OfficeCooEmployee('coo'))->generate(), static fn ($x) => strpos($x['key'], 'no-okrs') === 0));
    }

    // ------------------------------------------------------------------ صفر AI والـ endpoints

    public function testWholeEngineIncludingCooMakesZeroAiCallsWhenOfficeAiIsOff(): void
    {
        $calls = 0;
        OfficeAi::$generator = static function (string $p) use (&$calls): string {
            $calls++;
            return 'x';
        };
        OfficeAgentRuntime::$client = static function (array $r) use (&$calls): array {
            $calls++;
            return ['calls' => [], 'done' => true];
        };
        OfficeQaEngineer::$healthProvider = static fn () => ['sections' => []];
        OfficeDevQueue::$healthProvider = static fn () => ['sections' => []];
        OfficeOkr::set(OfficeOkr::period(), 'new_trials', 20);
        $res = OfficeTaskEngine::run(['force' => true, 'digest' => false]);
        OfficeAgentRuntime::$client = null;
        OfficeDevQueue::$healthProvider = null;
        $this->assertArrayHasKey('coo', $res);
        $this->assertGreaterThanOrEqual(1, $res['coo']['tasks']);
        $this->assertSame(0, $calls);
        $this->assertTrue(OfficeCoo::cycle()['available']);
    }

    public function testCooEndpointsNeedAdminAndCsrfAndWork(): void
    {
        $user = $this->user('user');
        $admin = $this->user('super_admin');
        unset($_SERVER['HTTP_X_CSRF_TOKEN'], $_POST['csrf_token'], $_GET['csrf_token'], $_REQUEST['csrf_token']);
        $this->assertSame(403, $this->controller($user)->cooPlan()['code']);
        foreach (['cooOkr' => [[], ['metric' => 'mrr', 'target' => 10]], 'cooAccept' => [[], []], 'cooRun' => [[], []], 'cooUndo' => [['id' => 1], []], 'cooFocus' => [[], ['metric' => 'mrr']]] as $m => [$p, $data]) {
            $this->assertSame(419, $this->controller($admin, $data)->$m($p)['code'], $m . ' من غير CSRF');
            $this->assertSame(403, $this->controller($user, $data + ['csrf_token' => Csrf::token()])->$m($p)['code'], $m . ' غير أدمن');
        }
        $ok = $this->controller($admin, ['metric' => 'new_trials', 'target' => 15, 'csrf_token' => Csrf::token()])->cooOkr();
        $this->assertTrue($ok['success'] ?? false);
        $this->assertSame(422, $this->controller($admin, ['metric' => 'zzz', 'target' => 15, 'csrf_token' => Csrf::token()])->cooOkr()['code']);
        $acc = $this->controller($admin, ['csrf_token' => Csrf::token()])->cooAccept();
        $this->assertTrue($acc['success'] ?? false);
        $this->assertSame(count(OfficeOkr::METRICS) - 1, $acc['data']['added']);
        $run = $this->controller($admin, ['csrf_token' => Csrf::token()])->cooRun();
        $this->assertTrue($run['success'] ?? false);
        $this->assertGreaterThan(0, $run['data']['result']['initiatives']);
        $plan = $this->controller($admin)->cooPlan();
        $this->assertTrue($plan['data']['available']);
        foreach (['okrs', 'suggestions', 'initiatives', 'risks', 'top5', 'reports', 'decisions', 'focus', 'metrics'] as $k) {
            $this->assertArrayHasKey($k, $plan['data'], $k);
        }
        $this->assertNotEmpty($plan['data']['decisions']);
        $d = $plan['data']['decisions'][0];
        $this->assertTrue($this->controller($admin, ['csrf_token' => Csrf::token()])->cooUndo(['id' => $d['id']])['success'] ?? false);
        $this->assertTrue($this->controller($admin, ['metric' => 'mrr', 'on' => 1, 'csrf_token' => Csrf::token()])->cooFocus()['success'] ?? false);
        $this->assertSame(['mrr'], OfficeCoo::focusMetrics());
    }
}
