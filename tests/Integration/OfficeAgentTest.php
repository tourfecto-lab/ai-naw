<?php

use PHPUnit\Framework\TestCase;

/**
 * المكتب - الوكلاء: دورة العمل بعميل AI وهمي (سكربتات deterministic): idempotency، سقف الميزانية، بوابة الموافقة، whitelist الأدوات،
 * غياب أدوات ميتا/واتساب/جوجل، سجل التدقيق، الـ fallback للقواعد، الإيقاف التلقائي، dry-run، الأهداف، السياسات، السكرتيرة،
 * الشات بالعامية المصرية، النص المنطوق، وبوابة الصوت المتقدّم.
 */
final class OfficeAgentTest extends TestCase
{
    private Database $db;
    private array $cleanup = [];
    private array $serverBackup = [];
    private const TABLES = ['office_tasks', 'office_task_log', 'office_employees', 'office_chat', 'office_meetings', 'office_dev_tickets', 'office_agent_runs', 'office_agent_audit', 'office_agent_notes', 'office_goals', 'office_experiments'];
    private const SETTINGS = "'office_ai_enabled','office_ai_daily_cap','office_ai_employee_cap','office_agents_off','office_agents_paused','office_voice_premium','cost_budget_office_voice','office_chat_ai_enabled'";

    protected function setUp(): void
    {
        $this->db = Database::getInstance();
        $this->serverBackup = $_SERVER;
        $this->wipe();
        // Legacy rule-based behavior stays testable despite chat being on by default for users.
        (new SystemSettingsService())->set('office_chat_ai_enabled', '0');
        OfficeStore::resetCache();
        OfficeStaff::resetCache();
        OfficeStore::setNow(null);
        OfficeAgentRuntime::$client = null;
        OfficeAi::$generator = null;
        OfficeVoice::$premiumProvider = null;
        CostGuard::resetCache();
    }

    protected function tearDown(): void
    {
        $this->wipe();
        foreach ($this->cleanup as [$sql, $args]) {
            $this->db->query($sql, $args);
        }
        OfficeStore::resetCache();
        OfficeStaff::resetCache();
        OfficeStore::setNow(null);
        OfficeAgentRuntime::$client = null;
        OfficeAi::$generator = null;
        OfficeVoice::$premiumProvider = null;
        CostGuard::resetCache();
        $_SERVER = $this->serverBackup;
    }

    private function wipe(): void
    {
        foreach (self::TABLES as $t) {
            $this->db->query("DELETE FROM {$t}");
        }
        $this->db->query('DELETE FROM system_settings WHERE setting_key IN (' . self::SETTINGS . ')');
        $this->db->query("DELETE FROM cost_ledger WHERE provider IN ('office_ai','office_voice')");
        OfficeDashboard::forget();
    }

    private function setting(string $k, string $v): void
    {
        (new SystemSettingsService())->set($k, $v);
        CostGuard::resetCache();
    }

    private function task(string $emp, string $status = 'new', int $prio = 2, ?string $action = null, ?string $due = null): int
    {
        $now = date('Y-m-d H:i:s');
        return (int) $this->db->query(
            'INSERT INTO office_tasks (employee_key, dedupe_key, title, why, evidence, action_type, action_payload, status, priority, due_at, created_at, updated_at) VALUES (?,?,?,?,?,?,?,?,?,?,?,?)',
            [$emp, $emp . '|' . bin2hex(random_bytes(6)), 'مهمة', 'سبب', '{"items":{}}', $action, $action ? '{}' : null, $status, $prio, $due, $now, $now]
        );
    }

    /** عميل وهمي بسكربت: خطوة لكل عنصر، وبيعدّ النداءات */
    private function script(array $steps, ?int &$calls = null, float $cost = 0.01): void
    {
        $calls = 0;
        $i = 0;
        OfficeAgentRuntime::$client = static function (array $req) use ($steps, &$calls, &$i, $cost): array {
            $calls++;
            $s = $steps[min($i, count($steps) - 1)];
            $i++;
            return $s + ['cost' => $cost];
        };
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

    // ------------------------------------------------------------------ الـ fallback والميزانية

    public function testAiOffFallsBackToRulesWithZeroClientCalls(): void
    {
        $this->script([['calls' => [['tool' => 'read_metrics']], 'done' => true]], $calls);
        $r = OfficeAgentRuntime::cycle('seo');
        $this->assertSame('fallback', $r['status']);
        $this->assertStringContainsString('office_ai_enabled=0', $r['reason']);
        $this->assertSame(0, $calls);
        $run = $this->db->query("SELECT status FROM office_agent_runs WHERE employee_key = 'seo'")[0];
        $this->assertSame('fallback', $run['status']);
        // المحرّك والقواعد شغّالين عادي وبيرجّع agents فاضي
        $res = OfficeTaskEngine::run(['force' => true, 'digest' => false]);
        $this->assertSame([], $res['agents']);
        $this->assertSame(0, $calls);
    }

    public function testCycleIsIdempotentAndAudited(): void
    {
        OfficeCost::setAiEnabled(true);
        $this->script([['plan' => 'خطة', 'calls' => [['tool' => 'read_metrics', 'args' => []], ['tool' => 'add_note', 'args' => ['note' => 'مهم']], ['tool' => 'create_task', 'args' => ['title' => 'مهمة من الوكيل', 'why' => 'ليه']]], 'done' => true, 'report' => 'خلصت']], $calls);
        $r = OfficeAgentRuntime::cycle('seo');
        $this->assertSame('done', $r['status']);
        $this->assertSame(1, $calls);
        $this->assertSame('خلصت', $r['report']);
        $this->assertSame(['ok', 'ok', 'ok'], array_column($r['calls'], 'status'));
        $audit = $this->db->query("SELECT * FROM office_agent_audit WHERE employee_key = 'seo' ORDER BY id");
        $this->assertCount(3, $audit);
        $this->assertSame(40, strlen($audit[0]['args_hash']));
        $this->assertSame((int) $r['run_id'], (int) $audit[0]['run_id']);
        $this->assertSame(1, (int) $this->db->query("SELECT COUNT(*) c FROM office_tasks WHERE title = 'مهمة من الوكيل'")[0]['c']);
        $this->assertContains('مهم', OfficeAgentMemory::recent('seo'));
        $this->assertGreaterThan(0, (int) $this->db->query("SELECT COUNT(*) c FROM cost_ledger WHERE provider = 'office_ai'")[0]['c']);
        // تاني مرة في نفس اليوم: مفيش نداء ولا أدوات جديدة
        $again = OfficeAgentRuntime::cycle('seo');
        $this->assertSame('already', $again['status']);
        $this->assertSame(1, $calls);
        $this->assertCount(3, $this->db->query("SELECT id FROM office_agent_audit WHERE employee_key = 'seo'"));
        // نفس الأداة بنفس الوسائط في دورة تانية (مسح الـ run) متتكررش
        $this->db->query('DELETE FROM office_agent_runs');
        $r2 = OfficeAgentRuntime::cycle('seo');
        $this->assertSame(['duplicate', 'duplicate', 'duplicate'], array_column($r2['calls'], 'status'));
        $this->assertSame(1, (int) $this->db->query("SELECT COUNT(*) c FROM office_tasks WHERE title = 'مهمة من الوكيل'")[0]['c']);
    }

    public function testBudgetAndStepCapsStopTheCycle(): void
    {
        OfficeCost::setAiEnabled(true);
        $this->setting('office_ai_daily_cap', '0.01');
        $this->script([['calls' => [['tool' => 'read_my_tasks']], 'done' => false]], $calls);
        $r = OfficeAgentRuntime::cycle('seo');
        $this->assertSame(1, $calls, 'الخطوة التانية اتمنعت بسقف المكتب اليومي');
        $this->assertSame(1, $r['steps']);
        $this->assertNotNull($r['reason']);
        // سقف الخطوات الصلب
        $this->wipe();
        OfficeCost::setAiEnabled(true);
        $this->setting('office_ai_daily_cap', '5');
        $this->setting('office_ai_employee_cap', '5');
        $this->script([['calls' => [['tool' => 'read_my_tasks']], 'done' => false]], $calls, 0.001);
        $r = OfficeAgentRuntime::cycle('support');
        $this->assertSame(OfficeAgentRuntime::MAX_STEPS, $r['steps']);
        $this->assertSame(OfficeAgentRuntime::MAX_STEPS, $calls);
        // سقف الموظف اليومي
        $this->wipe();
        OfficeCost::setAiEnabled(true);
        $this->setting('office_ai_employee_cap', '0.01');
        $this->db->query("INSERT INTO office_agent_runs (employee_key, run_date, mode, status, cost_usd) VALUES ('seo', CURDATE(), 'prev', 'done', 0.01)");
        $this->script([['calls' => [], 'done' => true]], $calls);
        $r = OfficeAgentRuntime::cycle('seo');
        $this->assertSame('fallback', $r['status']);
        $this->assertSame(0, $calls);
    }

    public function testKillSwitchAndPerEmployeeSwitch(): void
    {
        OfficeCost::setAiEnabled(true);
        $this->script([['calls' => [], 'done' => true]], $calls);
        OfficeAgentRuntime::setEnabled('seo', false);
        $this->assertSame('fallback', OfficeAgentRuntime::cycle('seo')['status']);
        $this->assertSame(0, $calls);
        $this->assertSame('done', OfficeAgentRuntime::cycle('support')['status'], 'باقي الوكلاء شغالين');
        OfficeAgentRuntime::setEnabled('seo', true);
        $this->db->query('DELETE FROM office_agent_runs');
        OfficeCost::setAiEnabled(false);
        $this->assertSame('fallback', OfficeAgentRuntime::cycle('support')['status'], 'kill switch');
    }

    public function testAutoPauseOnHighFailureRate(): void
    {
        OfficeCost::setAiEnabled(true);
        for ($i = 0; $i < 7; $i++) {
            $this->db->query("INSERT INTO office_agent_audit (employee_key, tool, args_hash, status, idem_key, created_at) VALUES ('seo', 'create_task', ?, 'error', ?, NOW())", [sha1((string) $i), 'k' . $i]);
        }
        $this->script([['calls' => [], 'done' => true]], $calls);
        $r = OfficeAgentRuntime::cycle('seo');
        $this->assertSame('fallback', $r['status']);
        $this->assertSame(0, $calls);
        $this->assertArrayHasKey('seo', OfficeAgentRuntime::paused());
        OfficeAgentRuntime::setEnabled('seo', true);
        $this->assertArrayNotHasKey('seo', OfficeAgentRuntime::paused());
    }

    public function testDryRunRecordsThePlanWithoutActing(): void
    {
        OfficeCost::setAiEnabled(true);
        $this->script([['calls' => [['tool' => 'create_task', 'args' => ['title' => 'مش هتتعمل']]], 'done' => true, 'report' => 'هعمل كذا']], $calls);
        $r = OfficeAgentRuntime::cycle('seo', true);
        $this->assertSame('done', $r['status']);
        $this->assertSame('dry', $r['mode']);
        $this->assertSame('dry', $r['calls'][0]['status']);
        $this->assertSame(0, (int) $this->db->query("SELECT COUNT(*) c FROM office_tasks WHERE title = 'مش هتتعمل'")[0]['c']);
        $this->assertSame('dry', $this->db->query("SELECT status FROM office_agent_audit WHERE tool = 'create_task'")[0]['status']);
        // الـ live لسه ممكن يشتغل بعدها
        $this->assertSame('done', OfficeAgentRuntime::cycle('seo')['status']);
    }

    // ------------------------------------------------------------------ الأدوات والموافقة

    public function testToolWhitelistAndNoMetaWhatsappGoogleTools(): void
    {
        foreach (array_keys(OfficeToolRegistry::catalog()) as $t) {
            $this->assertDoesNotMatchRegularExpression('/meta|whatsapp|facebook|instagram|google|publish|reply|oauth|connect|webhook|sms|places/i', $t, $t);
        }
        foreach (OfficeToolRegistry::catalog() as $t => $c) {
            $this->assertContains($c['risk'], ['read', 'internal', 'outbound', 'cost']);
            $this->assertArrayHasKey('needs_approval', $c);
            if (in_array($c['risk'], ['outbound', 'cost'], true)) {
                $this->assertTrue($c['needs_approval'], $t);
            }
        }
        OfficeCost::setAiEnabled(true);
        $this->script([['calls' => [['tool' => 'publish_facebook_post', 'args' => ['text' => 'x']], ['tool' => 'whatsapp_send', 'args' => []], ['tool' => 'read_metrics']], 'done' => true]], $calls);
        $r = OfficeAgentRuntime::cycle('social');
        $this->assertSame(['denied', 'denied', 'ok'], array_column($r['calls'], 'status'));
        $this->assertSame(2, (int) $this->db->query("SELECT COUNT(*) c FROM office_agent_audit WHERE status = 'denied'")[0]['c']);
        $this->assertFalse(OfficeToolRegistry::exists('whatsapp_send'));
    }

    public function testApprovalGatingForOutboundAndCostTools(): void
    {
        OfficeCost::setAiEnabled(true);
        $this->script([['calls' => [['tool' => 'request_outreach_batch', 'args' => ['limit' => 25]], ['tool' => 'request_outreach_batch', 'args' => ['limit' => 10]], ['tool' => 'request_seo_requeue', 'args' => ['ids' => [1, 2]]]], 'done' => true]], $calls);
        $r = OfficeAgentRuntime::cycle('sales');
        $this->assertSame(['pending', 'duplicate', 'pending'], array_column($r['calls'], 'status'), 'طلبات الموافقة بتتدمج في طلب واحد في اليوم');
        $t = $this->db->query("SELECT status, action_type FROM office_tasks WHERE employee_key = 'sales' ORDER BY id");
        $this->assertSame(['waiting_approval', 'waiting_approval'], array_column($t, 'status'));
        $this->assertSame(['outreach_approve', 'seo_requeue'], array_column($t, 'action_type'));
        // موظف على "اقتراح فقط": مهمة من غير موافقة تنفيذ
        $this->wipe();
        OfficeCost::setAiEnabled(true);
        $this->script([['calls' => [['tool' => 'request_activation_emails', 'args' => []]], 'done' => true]], $calls);
        OfficeAgentRuntime::cycle('accountant');
        // كل إجراء خارجي بيحتاج موافقة صريحة من المالك حتى على "اقتراح فقط".
        $this->assertSame('waiting_approval', $this->db->query("SELECT status FROM office_tasks WHERE employee_key = 'accountant'")[0]['status']);
        $this->assertFalse(OfficeTaskEngine::execute((int) $this->db->query("SELECT id FROM office_tasks WHERE employee_key = 'accountant'")[0]['id'], 1)['ok']);
        // "ضمن حدود": outbound بيتنفّذ فعلًا عبر الخدمة الأصلية، والتكلفة تفضل بموافقة
        $this->wipe();
        OfficeCost::setAiEnabled(true);
        $this->assertSame(OfficeStaff::LIMITS, OfficeStaff::get('engineer')['autonomy']);
        $this->script([['calls' => [['tool' => 'request_activation_emails', 'args' => ['limit' => 5]], ['tool' => 'request_seo_requeue', 'args' => ['ids' => [1]]]], 'done' => true]], $calls);
        $r = OfficeAgentRuntime::cycle('engineer');
        // الإجراءات الخارجية دايمًا بتتحوّل لمهمة مستنية موافقة المالك (حتى على "ضمن حدود").
        $this->assertStringContainsString('مستنية موافقتك', $r['calls'][0]['result']);
        $this->assertSame('pending', $r['calls'][1]['status']);
    }

    public function testCollaborationHandoffsAndDevTicketsFromAgents(): void
    {
        OfficeCost::setAiEnabled(true);
        $this->script([['calls' => [
            ['tool' => 'message_employee', 'args' => ['to' => 'content', 'title' => 'اكتب مقال عن العمرة', 'why' => 'كلمة مفتاحية بتطلع']],
            ['tool' => 'message_employee', 'args' => ['to' => 'ghost', 'title' => 'x']],
            ['tool' => 'open_dev_ticket', 'args' => ['title' => 'صفحة السيو بطيئة', 'severity' => 'medium', 'service' => 'seo', 'fix' => 'كاش']],
            ['tool' => 'create_experiment', 'args' => ['name' => 'عنوان قصير', 'hypothesis' => 'h', 'a' => 'A', 'b' => 'B']],
        ], 'done' => true]], $calls);
        $r = OfficeAgentRuntime::cycle('seo');
        $this->assertSame(['ok', 'error', 'ok', 'ok'], array_column($r['calls'], 'status'));
        $t = $this->db->query("SELECT employee_key, title FROM office_tasks WHERE employee_key = 'content'");
        $this->assertCount(1, $t);
        $this->assertStringContainsString('من ' . OfficeStaff::get('seo')['name'], $t[0]['title']);
        $this->assertSame(1, (int) $this->db->query("SELECT COUNT(*) c FROM office_dev_tickets WHERE source = 'agent'")[0]['c']);
        $this->assertSame(1, (int) $this->db->query('SELECT COUNT(*) c FROM office_experiments')[0]['c']);
    }

    public function testRolePromptCarriesEgyptianToneAndLimits(): void
    {
        $p = OfficeAgentRuntime::rolePrompt(OfficeStaff::get('seo'));
        $this->assertStringContainsString('العربي المصري', $p);
        $this->assertStringContainsString('ميتا', $p);
        $this->assertStringContainsString('مستوى استقلالك', $p);
        $req = null;
        OfficeCost::setAiEnabled(true);
        OfficeAgentRuntime::$client = static function (array $r) use (&$req): array {
            $req = $r;
            return ['calls' => [], 'done' => true, 'cost' => 0.001];
        };
        OfficeAgentRuntime::cycle('seo');
        foreach (['role_prompt', 'memory', 'open_tasks', 'recent_results', 'signals', 'goals', 'tools', 'owner_policies'] as $k) {
            $this->assertArrayHasKey($k, $req, $k);
        }
        $this->assertSame(array_keys(OfficeToolRegistry::catalog()), array_column($req['tools'], 'tool'));
    }

    // ------------------------------------------------------------------ الأهداف والسياسات والسكرتيرة

    public function testGoalsProgressFromRealData(): void
    {
        $month = date('Y-m');
        $this->assertTrue(OfficeGoals::set($month, 'new_trials', 20));
        $this->assertTrue(OfficeGoals::set($month, 'new_trials', 25), 'تعديل');
        $this->assertFalse(OfficeGoals::set($month, 'bogus', 5));
        $this->assertFalse(OfficeGoals::set('2026-1', 'mrr', 5));
        $g = OfficeGoals::progress();
        $this->assertCount(1, $g);
        $this->assertSame(25.0, $g[0]['target']);
        $this->assertSame('تجارب جديدة', $g[0]['label']);
        $this->assertArrayHasKey('goals', OfficeDashboard::data(true));
    }

    public function testOwnerPoliciesApplyToOutboundActions(): void
    {
        $this->assertTrue(OfficePolicies::add('متبعتش ايميلات يوم الجمعة'));
        $friday = strtotime('2026-11-27 10:00:00');
        $this->assertSame(5, (int) date('w', $friday));
        $this->assertNotNull(OfficePolicies::blocksOutbound($friday));
        $this->assertNull(OfficePolicies::blocksOutbound(strtotime('2026-11-25 10:00:00')));
        OfficeStore::setNow($friday);
        $r = OfficeActions::run('activation_run', ['limit' => 5], 1);
        $this->assertFalse($r['ok']);
        $this->assertStringContainsString('الجمعة', $r['message']);
        $this->assertSame('ok-internal', OfficeActions::risk('ticket_escalate') === 'safe' ? 'ok-internal' : 'bad', 'الإجراءات الداخلية مش متأثرة');
        OfficePolicies::add('الحد اليومي ٢٠ دفعة');
        $this->assertSame(20, OfficePolicies::dailyLimit());
    }

    public function testSecretaryBriefingRemindersRoutingAndPolicies(): void
    {
        $sec = OfficeStaff::get('secretary');
        $this->assertSame('هالة', $sec['name']);
        $this->assertSame('سكرتيرة المالك', $sec['title']);
        $names = array_column(OfficeStaff::all(), 'name');
        $this->assertSame(count($names), count(array_unique($names)), 'مفيش اسمين متشابهين');
        $this->task('support', 'waiting_approval', 2, 'ticket_escalate');
        $r = OfficeChat::chat('secretary', 'صباح الخير', 1);
        $this->assertSame('briefing', $r['intent']);
        $this->assertStringContainsString('ملخص آخر 12 ساعة', $r['reply']);
        $this->assertStringContainsString('قرارات مستنياك', $r['reply']);
        $this->assertNotSame('', $r['spoken_reply']);
        $r = OfficeChat::chat('secretary', 'ذكّرني أكلم المحاسب بكره', 1);
        $this->assertSame('remind', $r['intent']);
        $this->assertSame(1, (int) $this->db->query("SELECT COUNT(*) c FROM office_tasks WHERE employee_key = 'secretary' AND title LIKE 'ذكّرني%'")[0]['c']);
        $r = OfficeChat::chat('secretary', 'خلي السيو يشوف المقالات الفاشلة', 1);
        $this->assertSame('dispatch', $r['intent']);
        $this->assertStringContainsString('سلمى', $r['reply']);
        $t = $this->db->query("SELECT priority, title FROM office_tasks WHERE employee_key = 'seo'")[0];
        $this->assertSame(1, (int) $t['priority']);
        $this->assertStringContainsString('طلب من المالك', $t['title']);
        $r = OfficeChat::chat('secretary', 'متبعتش إيميلات الجمعة', 1);
        $this->assertSame('policy', $r['intent']);
        $this->assertCount(1, OfficePolicies::all());
        $this->assertSame('اطلبلي', explode(' ', OfficeText::normalize('اطلبلي أحمد'))[0]);
        $this->assertSame('أحمد', OfficeStaff::get('growth_head')['name']);
        $this->assertSame('growth_head', OfficeSecretaryDesk::findEmployee('اطلبلي أحمد'));
    }

    // ------------------------------------------------------------------ العامية المصرية والصوت

    public function testNormalizeHandlesTashkeelDigitsAndLetterVariants(): void
    {
        $this->assertSame('اجل #12', OfficeText::normalize('أَجِّل #١٢'));
        $this->assertSame('مهمه 5', OfficeText::normalize('مهمة ۵'));
        $this->assertSame('ايه', OfficeText::normalize('إيـــه'));
        $this->assertSame('علي', OfficeText::normalize('على'));
    }

    public function testChatUnderstandsEgyptianColloquialPhrasings(): void
    {
        $u = $this->task('support', 'new', 3, 'ticket_escalate');
        foreach (['عامل إيه؟', 'إيه اللي شغال عليه دلوقتي؟', 'ايه اللي شغال عليه', 'انت شغال على ايه', 'مهامك ايه؟'] as $q) {
            $this->assertSame('status', OfficeChat::answer('support', $q, 1)['intent'], $q);
        }
        $this->assertSame('approve_safe', OfficeChat::answer('support', 'وافق على الكل', 1)['intent']);
        $this->assertSame('approve_safe', OfficeChat::answer('support', 'وَافِق عَلَى المهام الآمنة', 1)['intent']);
        $id2 = $this->task('support', 'new', 3);
        $r = OfficeChat::answer('support', 'أجّل #' . strtr((string) $id2, ['0' => '٠', '1' => '١', '2' => '٢', '3' => '٣', '4' => '٤', '5' => '٥', '6' => '٦', '7' => '٧', '8' => '٨', '9' => '٩']), 1);
        $this->assertSame('postpone', $r['intent'], 'أرقام هندية');
        $this->assertNotNull(OfficeTaskEngine::get($id2)['due_at']);
        $this->assertSame('postpone', OfficeChat::answer('support', 'أجّل ده', 1)['intent']);
        $r = OfficeChat::answer('support', 'خلّي #' . $id2 . ' عاجلة، اديها أولوية', 1);
        $this->assertSame('prioritize', $r['intent']);
        $this->assertSame(1, OfficeTaskEngine::get($id2)['priority']);
        $this->assertSame('why', OfficeChat::answer('support', 'ليه نبّهت على #' . $id2, 1)['intent']);
        $this->assertSame('profile', OfficeChat::answer('seo', 'إنتِ مين؟', 1)['intent'] === 'profile' ? 'profile' : OfficeChat::answer('seo', 'انت مين', 1)['intent']);
    }

    public function testSpokenReplyStripsMarkdownUrlsAndNumbersAndShortens(): void
    {
        $s = OfficeVoice::spoken("**مهم**: افتح https://tourfecto.pro/admin/office\n• تكلفة 1,250$ و 15% زيادة #5\n`code`");
        $this->assertStringNotContainsString('*', $s);
        $this->assertStringNotContainsString('http', $s);
        $this->assertStringNotContainsString('`', $s);
        $this->assertStringNotContainsString('•', $s);
        $this->assertStringContainsString('الرابط', $s);
        $this->assertStringContainsString('1250 دولار', $s);
        $this->assertStringContainsString('15 في المية', $s);
        $long = OfficeVoice::spoken(str_repeat('جملة طويلة جدًا للاختبار. ', 60));
        $this->assertLessThanOrEqual(OfficeVoice::MAX_SPOKEN + 40, mb_strlen($long));
        $this->assertStringContainsString('والباقي مكتوب', $long);
        $r = OfficeChat::chat('seo', 'بتشتغل على إيه؟', 1);
        $this->assertArrayHasKey('spoken_reply', $r);
        // الواجهة: Web Speech بالعربي المصري، فallback نص، نص فقط، barge-in
        $js = (string) file_get_contents(dirname(__DIR__, 2) . '/public_html/assets/js/office-admin.js');
        foreach (['SpeechRecognition', "'ar-EG'", 'speechSynthesis', 'textOnly', 'data-hands', 'سيرفرنا', 'جوجل'] as $needle) {
            $this->assertStringContainsString($needle, $js, $needle);
        }
        $this->assertStringContainsString('SR ? ', $js, 'fallback للنص لو المتصفح مابيدعمش');
    }

    public function testOpenEndedChatRemembersContextAndDoesNotExecuteFromQuestions(): void
    {
        $this->setting('office_chat_ai_enabled', '1');
        $prompts = [];
        OfficeAi::$generator = static function (string $prompt) use (&$prompts): string {
            $prompts[] = $prompt;
            return count($prompts) === 1 ? 'خلينا نبدأ بفحص أرقام التحويل.' : 'الفايدة إننا هنعرف فين التسريب ونصلحه.';
        };
        $first = OfficeChat::chat('growth_head', 'عاوز خطة عشان نجيب مشتركين جدد', 101);
        $this->assertSame('ai', $first['intent']);
        $second = OfficeChat::chat('growth_head', 'طب ده هيفيدنا إزاي؟', 101);
        $this->assertSame('ai', $second['intent']);
        $this->assertStringContainsString('عاوز خطة عشان نجيب مشتركين جدد', $prompts[1]);
        $this->assertStringContainsString('خلينا نبدأ بفحص أرقام التحويل', $prompts[1]);
        $this->assertCount(4, OfficeChat::history('growth_head', 20, 101));
        $this->assertSame([], OfficeChat::history('growth_head', 20, 202), 'مفيش خلط بين محادثات الأدمن');
        $this->assertSame('ai', OfficeChat::chat('growth_head', 'وبعدين نعمل إيه بعد الخطة دي؟', 101)['intent'],
            'سؤال عادي مش أمر تأجيل');
    }

    public function testChatAiHasOwnToggleIndependentFromAutomaticAgents(): void
    {
        $this->assertFalse(OfficeCost::chatEnabled(), 'اختبار القواعد بيقفل المحادثة مؤقتًا');
        $this->assertFalse(OfficeCost::aiEnabled(), 'الوكلاء مقفولين افتراضيًا');
        $this->setting('office_chat_ai_enabled', '1');
        $this->assertTrue(OfficeCost::chatEnabled());
        $this->assertFalse(OfficeCost::aiEnabled(), 'تفعيل الشات ما بيشغّليش الوكلاء');
        OfficeAi::$generator = static fn (string $prompt): string => 'أنا معاك، احكيلي اللي حصل.';
        $r = OfficeChat::answer('seo', 'ممكن نتكلم عن خطة التسويق بحرية؟', 101);
        $this->assertSame('ai', $r['intent']);
        $this->assertStringContainsString('أنا معاك', $r['reply']);
    }

    public function testManagersMeetingCallsAiOnlyOnceForAllDepartments(): void
    {
        $this->setting('office_chat_ai_enabled', '1');
        $calls = 0;
        OfficeAi::$generator = static function (string $prompt) use (&$calls): string {
            $calls++;
            $thisMeeting = [];
            foreach (OfficeMeeting::departmentManagers() as $e) {
                if ($e['available']) {
                    $thisMeeting[$e['key']] = 'من قسم ' . $e['dept_label'] . '، أقترح خطوة عملية أولًا.';
                }
            }
            return json_encode(['replies' => $thisMeeting], JSON_UNESCAPED_UNICODE);
        };
        $r = OfficeMeeting::hold('اجتماع اختبار', [], 'إزاي نزود الاشتراكات؟', [], 1, true);
        $this->assertTrue($r['ok'], $r['error'] ?? '');
        $this->assertSame('managers', $r['mode']);
        $this->assertSame(1, $calls, 'اجتماع المديرين لازم يستخدم نداء AI واحد مش نداء لكل مدير');
        $this->assertCount(count(array_filter(OfficeMeeting::departmentManagers(), static fn ($m) => $m['available'])), $r['attendees']);
        foreach ($r['attendees'] as $key) {
            $this->assertStringContainsString(OfficeStaff::get($key)['name'], $r['minutes']);
        }
    }

    public function testPremiumVoiceIsOffByDefaultAndGatedByItsOwnCostCap(): void
    {
        $this->assertArrayHasKey('office_voice', CostLedger::PROVIDERS);
        $this->assertSame(5.0, CostGuard::budget('office_voice'));
        $this->assertFalse(OfficeVoice::premiumEnabled());
        $g = OfficeVoice::premiumGate('مرحبا');
        $this->assertFalse($g['allowed']);
        $this->assertGreaterThan(0, $g['estimate']);
        $this->assertFalse(OfficeVoice::premiumSpeak('مرحبا')['ok']);
        $this->setting('office_voice_premium', '1');
        $r = OfficeVoice::premiumSpeak('مرحبا');
        $this->assertFalse($r['ok']);
        $this->assertStringContainsString('مفيش مزوّد', $r['message'], 'مفيش مزوّد TTS متظبّط');
        $calls = 0;
        OfficeVoice::$premiumProvider = static function (string $t, string $v) use (&$calls): string {
            $calls++;
            return '/tmp/a.mp3';
        };
        $r = OfficeVoice::premiumSpeak('مرحبا يا فندم', 'ar-EG');
        $this->assertTrue($r['ok']);
        $this->assertSame(1, $calls);
        $this->assertSame(1, (int) $this->db->query("SELECT COUNT(*) c FROM cost_ledger WHERE provider = 'office_voice'")[0]['c']);
        // سقف شهري صغير: بيتمنع من غير ما ينادي المزوّد
        $this->setting('cost_budget_office_voice', '0.00001');
        $this->db->query("INSERT INTO cost_ledger (created_at, month, provider, feature, cost_usd, units) VALUES (NOW(), ?, 'office_voice', 't', 1.0, 1)", [CostLedger::month()]);
        CostGuard::resetCache();
        CostLedger::resetState();
        $before = $calls;
        $r = OfficeVoice::premiumSpeak('مرحبا يا فندم');
        $this->assertFalse($r['ok']);
        $this->assertSame($before, $calls);
    }

    // ------------------------------------------------------------------ الـ endpoints

    public function testAgentEndpointsNeedAdminAndCsrf(): void
    {
        $this->db->query("INSERT INTO users (email, password, company_name, role, status, created_at) VALUES ('agent-t-u@tourfecto.test', 'x', 'X', 'user', 'active', NOW()), ('agent-t-a@tourfecto.test', 'x', 'X', 'super_admin', 'active', NOW())");
        $this->cleanup[] = ["DELETE FROM users WHERE email IN ('agent-t-u@tourfecto.test','agent-t-a@tourfecto.test')", []];
        $user = ['id' => (int) $this->db->query("SELECT id FROM users WHERE email = 'agent-t-u@tourfecto.test'")[0]['id'], 'role' => 'user'];
        $admin = ['id' => (int) $this->db->query("SELECT id FROM users WHERE email = 'agent-t-a@tourfecto.test'")[0]['id'], 'role' => 'super_admin'];
        unset($_SERVER['HTTP_X_CSRF_TOKEN'], $_POST['csrf_token'], $_GET['csrf_token'], $_REQUEST['csrf_token']);
        foreach (['agents', 'briefing', 'search'] as $m) {
            $this->assertSame(403, $this->controller($user)->$m()['code'], $m);
        }
        foreach (['agentRun' => ['employee' => 'seo'], 'agentToggle' => ['employee' => 'seo'], 'goalSet' => ['metric' => 'mrr', 'target' => 5], 'voiceSpeak' => ['text' => 'x']] as $m => $data) {
            $this->assertSame(419, $this->controller($admin, $data)->$m()['code'], $m . ' بدون CSRF');
            $this->assertSame(403, $this->controller($user, $data + ['csrf_token' => Csrf::token()])->$m()['code'], $m . ' غير أدمن');
        }
        $res = $this->controller($admin, ['employee' => 'seo', 'dry' => 1, 'csrf_token' => Csrf::token()])->agentRun();
        $this->assertTrue($res['success'] ?? false);
        $this->assertSame('fallback', $res['data']['status'], 'الـ AI مقفول');
        $this->assertTrue($this->controller($admin, ['metric' => 'mrr', 'target' => 1000, 'csrf_token' => Csrf::token()])->goalSet()['success'] ?? false);
        $this->assertSame(422, $this->controller($admin, ['metric' => 'zzz', 'target' => 1, 'csrf_token' => Csrf::token()])->goalSet()['code']);
        $this->assertSame(403, $this->controller($admin, ['text' => 'مرحبا', 'csrf_token' => Csrf::token()])->voiceSpeak()['code'], 'الصوت المتقدّم مقفول');
        $this->assertTrue($this->controller($admin)->briefing()['success'] ?? false);
        $this->assertArrayHasKey('log', $this->controller($admin)->agents()['data']);
        $this->assertArrayHasKey('tasks', $this->controller($admin, ['q' => 'مهمة'])->search()['data']);
        $state = $this->controller($admin)->state()['data'];
        $this->assertArrayHasKey('voice', $state);
        $this->assertFalse($state['voice']['premium']);
    }
}
