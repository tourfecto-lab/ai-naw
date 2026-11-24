<?php

use PHPUnit\Framework\TestCase;

/**
 * المكتب - التوسعة: ضوابط تكلفة الذكاء الاصطناعي (مقفول افتراضيًا)، موظفين القواعد والمتخصصين، قمع النمو والتجارب،
 * طابور تذاكر الهندسة ودورة حياتها وتصديرها، جولات جودة الخدمات والتحقق بعد الشحن، الشات (intents)، الاجتماعات، الداشبورد، وحماية الـ endpoints.
 */
final class OfficeExpansionTest extends TestCase
{
    private Database $db;
    private array $userIds = [];
    private array $cleanup = [];
    private array $serverBackup = [];
    private string $tag;
    private const TABLES = ['office_tasks', 'office_task_log', 'office_employees', 'office_chat', 'office_meetings', 'office_dev_tickets', 'office_qa_runs', 'office_experiments'];

    protected function setUp(): void
    {
        $this->db = Database::getInstance();
        $this->tag = 'office-x-' . bin2hex(random_bytes(4));
        $this->serverBackup = $_SERVER;
        new PlatformOutreachService();
        $this->wipe();
        // Rule-based behavior stays testable although conversational AI chat is on by default.
        (new SystemSettingsService())->set('office_chat_ai_enabled', '0');
        OfficeStore::resetCache();
        OfficeStaff::resetCache();
        OfficeStore::setNow(null);
        OfficeQaEngineer::$healthProvider = null;
        OfficeDevQueue::$healthProvider = null;
        OfficeAi::$generator = null;
    }

    protected function tearDown(): void
    {
        $this->wipe();
        foreach ($this->cleanup as [$sql, $args]) {
            $this->db->query($sql, $args);
        }
        foreach ($this->userIds as $id) {
            $this->db->query('DELETE FROM users WHERE id = ?', [$id]);
        }
        OfficeStore::resetCache();
        OfficeStaff::resetCache();
        OfficeStore::setNow(null);
        OfficeQaEngineer::$healthProvider = null;
        OfficeDevQueue::$healthProvider = null;
        OfficeAi::$generator = null;
        $_SERVER = $this->serverBackup;
    }

    private function wipe(): void
    {
        foreach (self::TABLES as $t) {
            $this->db->query("DELETE FROM {$t}");
        }
        $this->db->query("DELETE FROM system_settings WHERE setting_key IN ('office_ai_enabled','office_ai_daily_cap')");
        $this->db->query("DELETE FROM cost_ledger WHERE provider = 'office_ai'");
        OfficeDashboard::forget();
    }

    private function user(string $role = 'user'): array
    {
        $email = $this->tag . '-' . bin2hex(random_bytes(3)) . '@tourfecto.test';
        $this->db->query("INSERT INTO users (email, password, company_name, role, status, created_at) VALUES (?, 'x', 'X Co', ?, 'active', NOW())", [$email, $role]);
        $id = (int) $this->db->query('SELECT id FROM users WHERE email = ?', [$email])[0]['id'];
        $this->userIds[] = $id;
        return ['id' => $id, 'email' => $email, 'role' => $role];
    }

    private function task(string $emp, string $status = 'new', int $prio = 2, ?string $due = null, ?string $completed = null, ?string $action = null): int
    {
        $now = date('Y-m-d H:i:s');
        return (int) $this->db->query(
            'INSERT INTO office_tasks (employee_key, dedupe_key, title, why, evidence, action_type, action_payload, status, priority, due_at, created_at, updated_at, completed_at) VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?)',
            [$emp, $emp . '|' . bin2hex(random_bytes(6)), 'مهمة ' . $this->tag, 'سبب', '{"items":{}}', $action, $action ? '{}' : null, $status, $prio, $due, $now, $now, $completed]
        );
    }

    private function like(array $c, string $prefix): ?array
    {
        foreach ($c as $x) {
            if (strpos((string) $x['key'], $prefix) === 0) {
                return $x;
            }
        }
        return null;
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

    private function noCsrf(): void
    {
        unset($_SERVER['HTTP_X_CSRF_TOKEN'], $_POST['csrf_token'], $_GET['csrf_token'], $_REQUEST['csrf_token']);
    }

    // ------------------------------------------------------------------ التكلفة

    public function testWholeEngineMakesZeroAiCallsWhileOfficeAiIsOff(): void
    {
        $calls = 0;
        OfficeAi::$generator = static function (string $p) use (&$calls): string {
            $calls++;
            return 'x';
        };
        $this->assertFalse(OfficeCost::aiEnabled(), 'مقفول افتراضيًا');
        OfficeQaEngineer::$healthProvider = static fn () => ['sections' => []];
        OfficeDevQueue::$healthProvider = static fn () => ['sections' => []];
        $res = OfficeTaskEngine::run(['force' => true, 'digest' => false]);
        $this->assertTrue($res['available']);
        $this->assertCount(count(OfficeStaff::roster()), $res['employees']);
        $this->assertSame(0, $calls);
        $this->assertSame(0, (int) $this->db->query("SELECT COUNT(*) c FROM cost_ledger WHERE provider = 'office_ai'")[0]['c']);
        $this->assertSame('unknown', OfficeChat::answer('seo', 'سؤال حر مش في القواعد؟', 1)['intent']);
        $this->assertTrue(OfficeAi::call('hello', 'office_chat')['skipped']);
        $meeting = OfficeMeeting::hold('اجتماع', ['seo'], 'كلموني عن حاجة غريبة؟', [], 1);
        $this->assertTrue($meeting['ok']);
        $this->assertSame(0, $calls, 'الشات والاجتماع كمان من غير AI');
    }

    public function testAiGateRespectsDailyCapBudgetAndSwitch(): void
    {
        OfficeCost::setAiEnabled(true);
        $this->assertTrue(OfficeCost::gate(0.01)['allowed']);
        $this->assertFalse(OfficeCost::gate(0.51)['allowed'], 'سقف يومي افتراضي 0.50');
        $this->assertSame(15.0, CostGuard::budget('office_ai'));
        $this->assertArrayHasKey('office_ai', CostLedger::PROVIDERS);
        $this->db->query("INSERT INTO system_settings (setting_key, setting_value, is_secret, category) VALUES ('office_ai_daily_cap', '0.02', 0, 'office') ON DUPLICATE KEY UPDATE setting_value = '0.02'");
        $this->assertFalse(OfficeCost::gate(0.03)['allowed']);
        // لما يتفعّل ويتسمح، النداء بيتسجّل تحت office_ai
        $this->db->query("UPDATE system_settings SET setting_value = '0.50' WHERE setting_key = 'office_ai_daily_cap'");
        OfficeCost::setChatEnabled(true);
        OfficeAi::$generator = static fn (string $p) => 'رد جاهز';
        $r = OfficeAi::call('سؤال', 'office_chat');
        $this->assertFalse($r['skipped']);
        $this->assertSame('رد جاهز', $r['text']);
        $this->assertSame(1, (int) $this->db->query("SELECT COUNT(*) c FROM cost_ledger WHERE provider = 'office_ai'")[0]['c']);
        OfficeCost::setChatEnabled(false);
        $this->assertTrue(OfficeAi::call('سؤال', 'office_chat')['skipped']);
        OfficeCost::setAiEnabled(false);
        $ov = OfficeCost::overview();
        $this->assertSame(0, $ov['other_paid_calls']);
        $this->assertFalse($ov['ai_enabled']);
    }

    // ------------------------------------------------------------------ الموظفين

    public function testRosterIsLargeWithDepartmentsHrAndReadOnlyServiceOwners(): void
    {
        $all = OfficeStaff::all();
        $this->assertGreaterThanOrEqual(30, count($all));
        foreach (['hr', 'secretary', 'growth_head', 'conversion', 'eng_manager', 'backend_dev', 'frontend_dev', 'qa_test', 'sre', 'dba', 'qa_lead', 'social', 'ads', 'reputation', 'bookings', 'pricing', 'chat', 'studio', 'agencies', 'billing', 'mailer', 'infra', 'perf', 'crm', 'analyst', 'i18n', 'compliance', 'help'] as $k) {
            $this->assertArrayHasKey($k, $all, $k);
        }
        foreach ($all as $k => $e) {
            $this->assertArrayHasKey($e['dept'], OfficeStaff::DEPTS, $k);
            $this->assertTrue(class_exists($e['class']), $k);
        }
        foreach (['social', 'ads', 'reputation', 'chat'] as $k) {
            $this->assertSame(OfficeStaff::SUGGEST, OfficeStaff::get($k)['autonomy'], $k);
            foreach (OfficeRules::rules($k) as $r) {
                $this->assertEmpty($r['action'] ?? null, $k . ' read-only');
                $this->assertMatchesRegularExpression('/^SELECT /', $r['sql']);
            }
        }
    }

    public function testRuleEmployeesBuildTasksFromRealData(): void
    {
        $u = $this->user();
        $this->db->query("INSERT INTO social_posts (user_id, website_id, content, status, created_at, updated_at) VALUES (?, 1, 'x', 'failed', NOW(), NOW())", [$u['id']]);
        $this->cleanup[] = ['DELETE FROM social_posts WHERE user_id = ?', [$u['id']]];
        $this->db->query("INSERT INTO media_items (user_id, type, prompt, status, created_at, updated_at) VALUES (?, 'social_image', 'p', 'failed', NOW(), NOW())", [$u['id']]);
        $this->cleanup[] = ['DELETE FROM media_items WHERE user_id = ?', [$u['id']]];
        $q = 'سؤال ' . $this->tag;
        $this->db->query("INSERT INTO help_assistant_log (lang, matched, question) VALUES ('ar', 0, ?)", [$q]);
        $this->cleanup[] = ['DELETE FROM help_assistant_log WHERE question = ?', [$q]];
        $this->assertNotNull($this->like((new OfficeRuleEmployee('social'))->generate(), 'failed:'));
        $this->assertNotNull($this->like((new OfficeRuleEmployee('studio'))->generate(), 'failed:'));
        $g = $this->like((new OfficeRuleEmployee('help'))->generate(), 'gaps:');
        $this->assertNotNull($g);
        $this->assertStringContainsString($this->tag, $g['evidence']['أمثلة']);
    }

    public function testSecretaryHrAnalystGrowthHeadAndFunnel(): void
    {
        $this->task('support', 'waiting_approval', 2, null, null, 'ticket_escalate');
        $sec = (new OfficeSecretary('secretary'))->generate();
        $this->assertCount(1, $sec);
        $this->assertSame(1, $sec[0]['priority']);
        for ($i = 0; $i < OfficeHrManager::OVERLOAD; $i++) {
            $this->task('seo');
        }
        $hr = (new OfficeHrManager('hr'))->generate();
        $this->assertNotNull($this->like($hr, 'workload:'));
        $this->assertNotNull($this->like($hr, 'weekly-review:'));
        $this->assertSame('overloaded', array_column(OfficeHrManager::workload(), 'state', 'key')['seo']);
        $this->assertNotNull($this->like((new OfficeAnalyst('analyst'))->generate(), 'weekly-kpi:'));
        foreach (['a', 'b', 'c', 'd', 'e'] as $i => $s) {
            $token = md5($this->tag . $s);
            $this->db->query("INSERT INTO platform_leads (source, company, email, status, step, token, created_at) VALUES ('import', ?, ?, ?, ?, ?, NOW())", ['F' . $s, $this->tag . $s . '@example.test', $i === 4 ? 'replied' : 'contacted', 1, $token]);
            $this->cleanup[] = ['DELETE FROM platform_leads WHERE token = ?', [$token]];
        }
        $f = OfficeFunnel::weekly();
        $this->assertGreaterThanOrEqual(5, $f['leads']);
        $this->assertGreaterThanOrEqual(5, $f['contacted']);
        $this->assertGreaterThanOrEqual(1, $f['replied']);
        $this->assertArrayHasKey('contacted', $f['rates']);
        $this->assertNotNull($f['weakest']);
        $this->assertNotNull($this->like((new OfficeGrowthHead('growth_head'))->generate(), 'funnel-weekly:'));
    }

    public function testExperimentsConcludeOnlyWithEnoughSample(): void
    {
        $id = OfficeExperiments::create('growth_head', 'عنوان A/B', 'قصير أحسن', 'A', 'B');
        $this->assertGreaterThan(0, $id);
        $this->assertFalse(OfficeExperiments::record($id, 'c', 10, 1));
        $this->assertFalse(OfficeExperiments::record($id, 'a', 10, 11));
        $this->assertTrue(OfficeExperiments::record($id, 'a', 50, 5));
        $this->assertTrue(OfficeExperiments::record($id, 'b', 50, 20));
        $this->assertNull(OfficeExperiments::conclude($id)['winner'], 'عيّنة صغيرة');
        OfficeExperiments::record($id, 'a', 500, 40);
        OfficeExperiments::record($id, 'b', 500, 150);
        $this->assertSame('b', OfficeExperiments::conclude($id)['winner']);
        $this->assertFalse(OfficeExperiments::record($id, 'a', 1, 0), 'اتقفلت');
    }

    // ------------------------------------------------------------------ الهندسة والجودة

    public function testDevTicketLifecycleCollectAndExport(): void
    {
        $a = OfficeDevQueue::add('t:one', 'تذكرة 1', ['k' => 1], 'high', 'seo', 'manual', 'صلّح', 'backend_dev');
        $this->assertGreaterThan(0, $a);
        $this->assertNull(OfficeDevQueue::add('t:one', 'تكرار', [], 'low', null, 'manual'), 'نفس الـ signature');
        $this->assertFalse(OfficeDevQueue::setStatus($a, 'weird')['ok']);
        $this->assertFalse(OfficeDevQueue::setStatus($a, 'shipped')['ok'], 'shipped من غير commit');
        $this->assertTrue(OfficeDevQueue::setStatus($a, 'in_progress', null, 'fix/one')['ok']);
        $this->assertTrue(OfficeDevQueue::setStatus($a, 'shipped', 'abc123; rm -rf')['ok']);
        $t = OfficeDevQueue::get($a);
        $this->assertSame('shipped', $t['status']);
        $this->assertSame('abc123rm-rf', $t['commit_ref'], 'commit متنضّف');
        $this->assertSame('fix/one', $t['branch']);
        OfficeDevQueue::$healthProvider = static fn () => ['sections' => ['cron' => ['title' => 'x', 'checks' => [['key' => 'scheduler', 'label' => 'المنظّم', 'status' => 'fail', 'message' => 'واقف', 'action' => 'شغّله']]]]];
        $this->assertGreaterThanOrEqual(1, OfficeDevQueue::collect());
        $open = count(OfficeDevQueue::list('open'));
        OfficeDevQueue::collect();
        $this->assertSame($open, count(OfficeDevQueue::list('open')), 'collect آمن للتكرار');
        $this->assertNotNull(OfficeDevQueue::top());
        $dir = sys_get_temp_dir() . '/office_export_' . bin2hex(random_bytes(3));
        $ex = OfficeDevQueue::export($dir);
        $j = json_decode((string) file_get_contents($ex['json']), true);
        $this->assertSame($ex['count'], count($j['tickets']));
        $this->assertNotEmpty($j['guardrails']);
        $this->assertStringContainsString('طابور تذاكر التطوير', (string) file_get_contents($ex['md']));
        @unlink($ex['json']);
        @unlink($ex['md']);
        @rmdir($dir);
        $this->assertFalse(OfficeDevQueue::setStatus(999999, 'triaged')['ok']);
        $owner = new OfficeDevOwner('sre');
        $this->assertNotNull($this->like($owner->generate(), 'ticket:'), 'مهندس SRE بيستلم تذاكر التشغيل');
    }

    public function testServiceQaScoresChecklistOpensTicketAndVerifiesAfterFix(): void
    {
        $this->assertGreaterThanOrEqual(8, count(OfficeQaRunner::checklists()));
        for ($i = 0; $i < 6; $i++) {
            $this->db->query("INSERT INTO seo_content_items (campaign_id, topic, keyword, status, title, slug, created_at, updated_at) VALUES (888001, ?, 'k', ?, ?, ?, NOW(), NOW())", ['t' . $i, $i < 3 ? 'failed' : 'published', str_repeat('عنوان ', 6), 's' . $i]);
        }
        $this->cleanup[] = ['DELETE FROM seo_content_items WHERE campaign_id = 888001', []];
        $r = OfficeQaRunner::evaluate('seo');
        $by = array_column($r['items'], null, 'id');
        $this->assertSame('fail', $by['gen-failure']['status']);
        $this->assertSame('pass', $by['title-length']['status']);
        $this->assertNotNull($r['score']);
        $run = OfficeQaRunner::run('seo');
        $this->assertNotNull(OfficeQaRunner::latest('seo'));
        $this->assertLessThan(OfficeQaRunner::TARGET, $run['score'], 'بند فاشل على الأقل من 5 مش هيوصل للهدف');
        $tk = $this->db->query("SELECT * FROM office_dev_tickets WHERE source = 'qa' AND qa_service = 'seo'");
        $this->assertCount(1, $tk);
        $this->assertSame((int) $run['score'], (int) $tk[0]['qa_score_before']);
        // نصلّح (الفاشل يتحل) ونشحن: لازم تتحقق
        $this->db->query("UPDATE seo_content_items SET status = 'published', published_url = 'https://x.test/a' WHERE campaign_id = 888001");
        $this->assertTrue(OfficeDevQueue::setStatus((int) $tk[0]['id'], 'shipped', 'deadbeef')['ok']);
        $this->assertSame('verified', OfficeDevQueue::get((int) $tk[0]['id'])['status']);
        // من غير تحسّن مابتتحققش
        $b = OfficeDevQueue::add('t:nofix', 'x', [], 'low', 'seo', 'qa', '', null, 'studio', 10);
        $this->assertTrue(OfficeDevQueue::setStatus($b, 'shipped', 'c0ffee')['ok'] ?? false);
        $this->assertSame('shipped', OfficeDevQueue::get($b)['status'], 'studio من غير بيانات: مفيش تحسّن مؤكد');
        $this->assertNull(OfficeQaRunner::evaluate('nope')['score']);
        $this->assertArrayHasKey('chatbot', array_column(OfficeQaRunner::scorecard(), null, 'service'));
        $this->assertNotContains('seo', OfficeQaRunner::runDue(), 'جولة أسبوعية واحدة');
    }

    // ------------------------------------------------------------------ الشات والاجتماعات

    public function testChatIntentsAreRuleBasedPersistedAndSafe(): void
    {
        $u = $this->user();
        $tid = (int) $this->db->query("INSERT INTO support_tickets (user_id, subject, category, priority, status, last_reply_by, created_at, last_activity_at) VALUES (?, ?, 'question', 'normal', 'open', 'customer', DATE_SUB(NOW(), INTERVAL 30 HOUR), DATE_SUB(NOW(), INTERVAL 30 HOUR))", [$u['id'], 'م ' . $this->tag]);
        $this->cleanup[] = ['DELETE FROM support_tickets WHERE id = ?', [$tid]];
        OfficeTaskEngine::runEmployee(OfficeStaff::get('support'), true);
        $id = (int) $this->db->query('SELECT id FROM office_tasks WHERE dedupe_key LIKE ?', ['support|ticket:' . $tid . ':%'])[0]['id'];
        $r = OfficeChat::chat('support', 'بتشتغل على إيه دلوقتي؟', 1);
        $this->assertSame('status', $r['intent']);
        $this->assertStringContainsString('#' . $id, $r['reply']);
        $r = OfficeChat::chat('support', "ليه نبّهت على #{$id}؟", 1);
        $this->assertSame('why', $r['intent']);
        $this->assertStringContainsString('الأدلة', $r['reply']);
        $this->assertSame('prioritize', OfficeChat::chat('support', "اديه أولوية #{$id}", 1)['intent']);
        $this->assertSame(1, OfficeTaskEngine::get($id)['priority']);
        $this->assertContains('prioritized', array_column(OfficeTaskEngine::logFor($id), 'event'));
        $this->assertSame('approve_safe', OfficeChat::chat('support', 'وافق على المهام الآمنة', 1)['intent']);
        $this->assertSame('high', $this->db->query('SELECT priority FROM support_tickets WHERE id = ?', [$tid])[0]['priority']);
        $oid = $this->task('success', 'waiting_approval', 2, null, null, 'activation_run');
        $r = OfficeChat::chat('success', 'وافق على كل المهام الآمنة', 1);
        $this->assertSame('waiting_approval', OfficeTaskEngine::get($oid)['status'], 'الإجراء الخارجي مابيتنفذش من الشات');
        $this->assertStringContainsString('موافقتك الصريحة', $r['reply']);
        $this->assertSame('profile', OfficeChat::answer('seo', 'انت مين؟', 1)['intent']);
        $this->assertSame('empty', OfficeChat::answer('seo', '  ', 1)['intent']);
        $other = $this->task('seo');
        $this->assertStringContainsString('مش عندي', OfficeChat::answer('support', "أولوية #{$other}", 1)['reply']);
        OfficeStaff::save('seo', ['enabled' => 0]);
        $this->assertSame('paused', OfficeChat::answer('seo', 'اهلا', 1)['intent']);
        $h = OfficeChat::history('support', 40, 1);
        $this->assertGreaterThanOrEqual(8, count($h));
        $this->assertSame('owner', $h[0]['role']);
    }

    public function testMeetingSavesMinutesAndTurnsActionItemsIntoTasks(): void
    {
        $this->task('support', 'waiting_approval', 2, null, null, 'ticket_escalate');
        $this->assertNotEmpty(OfficeMeeting::agenda()['decisions']);
        $r = OfficeMeeting::hold('اجتماع اختبار', ['seo', 'support', 'ghost'], 'بتشتغل على إيه؟', ['seo: راجع المقالات الفاشلة', 'بند من غير موظف', '  '], 7);
        $this->assertTrue($r['ok']);
        $this->assertSame(2, $r['tasks']);
        $this->assertStringContainsString('سلمى', $r['minutes']);
        $this->assertStringContainsString('مريم', $r['minutes']);
        $this->assertStringNotContainsString('ghost', $r['minutes']);
        $this->assertSame(7, (int) $this->db->query('SELECT created_by FROM office_meetings WHERE id = ?', [$r['id']])[0]['created_by']);
        $t = $this->db->query('SELECT employee_key FROM office_tasks WHERE dedupe_key LIKE ? ORDER BY id', ['meeting:' . $r['id'] . ':%']);
        $this->assertSame(['seo', 'secretary'], array_column($t, 'employee_key'));
        $all = OfficeMeeting::hold('اجتماع عام', [], '', [], 7);
        $att = json_decode((string) $this->db->query('SELECT attendees FROM office_meetings WHERE id = ?', [$all['id']])[0]['attendees'], true);
        // الاجتماع العام بيتجمّع على مديري الأقسام بس (مش كل الموظفين) عشان يفضل سريع ومفهوم.
        $this->assertGreaterThan(0, count($att));
        $this->assertLessThanOrEqual(count(OfficeStaff::DEPTS), count($att));
    }

    // ------------------------------------------------------------------ الداشبورد والـ endpoints

    public function testDashboardIsOneAggregatedPayloadAndCached(): void
    {
        $this->task('seo', 'waiting_approval', 1, date('Y-m-d H:i:s', time() - 3600), null, 'ticket_escalate');
        $this->task('seo', 'done', 2, null, date('Y-m-d H:i:s'));
        $d = OfficeDashboard::data(true);
        foreach (['tiles', 'cost', 'floor', 'trend', 'leaderboard', 'alerts', 'morning', 'scores', 'qa', 'funnel', 'hr', 'depts'] as $k) {
            $this->assertArrayHasKey($k, $d, $k);
        }
        $this->assertSame(1, $d['tiles']['waiting']);
        $this->assertSame(1, $d['tiles']['done_today']);
        $this->assertSame(1, $d['tiles']['overdue']);
        $this->assertCount(14, $d['trend']);
        $this->assertSame(1, $d['trend'][date('Y-m-d')]['done']);
        $this->assertSame(1, array_column($d['floor'], 'load', 'key')['seo']['waiting']);
        $this->assertSame('seo', $d['leaderboard'][0]['key']);
        $this->assertFalse($d['cached']);
        $this->task('seo');
        $c = OfficeDashboard::data();
        $this->assertTrue($c['cached']);
        $this->assertSame($d['tiles']['open'], $c['tiles']['open']);
        OfficeDashboard::forget();
        $this->assertSame($d['tiles']['open'] + 1, OfficeDashboard::data()['tiles']['open']);
    }

    public function testNewEndpointsNeedAdminAndCsrf(): void
    {
        $user = $this->user('user');
        $admin = $this->user('super_admin');
        $this->noCsrf();
        foreach (['chatHistory' => ['key' => 'seo'], 'agenda' => [], 'dev' => [], 'experiments' => []] as $m => $p) {
            $this->assertSame(403, $this->controller($user)->$m($p)['code'], $m);
        }
        foreach (['chat' => ['key' => 'seo'], 'meeting' => [], 'devStatus' => ['id' => 1], 'qaRun' => [], 'aiSwitch' => [], 'experimentCreate' => [], 'experimentRecord' => ['id' => 1]] as $m => $p) {
            $this->assertSame(419, $this->controller($admin, ['message' => 'x'])->$m($p)['code'], $m . ' بدون CSRF');
            $this->assertSame(403, $this->controller($user, ['message' => 'x', 'csrf_token' => Csrf::token()])->$m($p)['code'], $m . ' غير أدمن');
        }
        $this->assertTrue($this->controller($admin, ['message' => 'بتشتغل على إيه؟', 'csrf_token' => Csrf::token()])->chat(['key' => 'seo'])['success'] ?? false);
        $this->controller($admin, ['enabled' => 1, 'csrf_token' => Csrf::token()])->aiSwitch();
        $this->assertTrue(OfficeCost::aiEnabled());
        $this->controller($admin, ['enabled' => 0, 'csrf_token' => Csrf::token()])->aiSwitch();
        $this->assertFalse(OfficeCost::aiEnabled());
        $this->assertSame(422, $this->controller($admin, ['message' => '', 'csrf_token' => Csrf::token()])->chat(['key' => 'seo'])['code']);
        $this->assertSame(404, $this->controller($admin, ['message' => 'hi', 'csrf_token' => Csrf::token()])->chat(['key' => 'nobody'])['code']);
        $res = $this->controller($admin, ['title' => 'م', 'attendees' => ['seo'], 'question' => 'ازيك', 'action_items' => ['x'], 'csrf_token' => Csrf::token()])->meeting();
        $this->assertTrue($res['success'] ?? false);
        $state = $this->controller($admin)->state();
        $this->assertTrue($state['data']['available']);
        $this->assertArrayHasKey('dev_statuses', $state['data']);
    }
}
