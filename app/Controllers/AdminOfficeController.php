<?php

/**
 * Admin: المكتب (Office) - موظفين افتراضيين بمهام حقيقية على بيانات المنصة.
 * الصفحة /admin/office (RTL عربي)، والـ API تحت /api/admin/office/*.
 *
 * الأمان: كل القراءة لأي أدمن (AdminMiddleware + AdminAccess: analytics.view)، وكل كتابة (تغيير حالة/تنفيذ/تعديل موظف/تشغيل) أدمن بصلاحية system.manage
 * + verifyCsrf() + حد معدّل، والتنفيذ بيتسجّل في سجل المهمة وسجل نشاط الأدمن. المكتب مابيلمسش ربط/نشر/رد ميتا وواتساب وجوجل.
 */
class AdminOfficeController extends Controller
{
    private function isAdmin(): bool
    {
        return in_array((string) ($this->user['role'] ?? ''), ['admin', 'super_admin'], true);
    }

    private function read(): ?array
    {
        if (!$this->isAdmin()) {
            return $this->error('غير مصرح', 403);
        }
        header('Cache-Control: private, no-store');
        return null;
    }

    private function write(): ?array
    {
        if (!$this->isAdmin() || !AdminAccess::can($this->user, 'system.manage')) {
            return $this->error('ليس لديك صلاحية لتنفيذ هذا الإجراء', 403);
        }
        $r = $this->verifyCsrf() ?: $this->rateLimitGuard('user', 'office_admin', 120, 60);
        if (!$r) {
            OfficeDashboard::forget();
        }
        return $r;
    }

    private function pending(): array
    {
        return $this->success(['available' => false, 'csrf_token' => Csrf::token()], 'تحديث قاعدة البيانات الخاص بالمكتب لسه ماتطبقش');
    }

    /** GET /admin/office */
    public function page(array $params = []): array
    {
        $css = htmlspecialchars(asset_v('/assets/css/office-admin.css'), ENT_QUOTES, 'UTF-8');
        $js = htmlspecialchars(asset_v('/assets/js/office-admin.js'), ENT_QUOTES, 'UTF-8');
        $body = '<link rel="stylesheet" href="' . $css . '"><section id="officeRoot" class="of" dir="rtl"><p>جاري التحميل…</p></section><script src="' . $js . '"></script>';
        echo $this->renderPanelPage('office', 'المكتب', 'موظفينك الافتراضيين: كل واحد على شغله، ومهامه بتتبنى من أرقام المنصة الحقيقية', $body, 'window.OfficeAdmin&&window.OfficeAdmin.init(window.Panel);');
        exit;
    }

    /** GET /api/admin/office - الأرضية + اجتماع الصباح + درجات الأسبوع */
    public function state(array $params = []): array
    {
        if ($e = $this->read()) {
            return $e;
        }
        if (!OfficeStore::available()) {
            return $this->pending();
        }
        return $this->success(OfficeDashboard::data($this->get('fresh', '') === '1') + [
            'autonomy' => OfficeStaff::AUTONOMY,
            'statuses' => OfficeTaskEngine::STATUSES,
            'actions' => OfficeActions::catalog(),
            'dev_statuses' => OfficeDevQueue::STATUSES,
            'voice' => ['premium' => OfficeVoice::premiumEnabled(), 'est_per_100_chars' => round(OfficeVoice::estimate(str_repeat('x', 100)), 4), 'monthly_cap' => (float) CostGuard::budget(OfficeVoice::PROVIDER)],
            'csrf_token' => Csrf::token(),
        ]);
    }

    /** GET /api/admin/office/tasks?employee=&status=&priority=&q=&page= */
    public function tasks(array $params = []): array
    {
        if ($e = $this->read()) {
            return $e;
        }
        if (!OfficeStore::available()) {
            return $this->pending();
        }
        $page = max(1, (int) $this->get('page', 1));
        $per = 50;
        $rows = OfficeTaskEngine::tasks([
            'employee' => (string) $this->get('employee', ''), 'status' => (string) $this->get('status', 'open'),
            'priority' => (int) $this->get('priority', 0), 'q' => trim((string) $this->get('q', '')),
            'overdue' => (int) $this->get('overdue', 0), 'done_today' => (int) $this->get('done_today', 0),
        ], $per, ($page - 1) * $per);
        return $this->success(['available' => true, 'tasks' => $this->decorate($rows), 'page' => $page, 'per' => $per, 'csrf_token' => Csrf::token()]);
    }

    /** GET /api/admin/office/tasks/{id} */
    public function task(array $params = []): array
    {
        if ($e = $this->read()) {
            return $e;
        }
        if (!OfficeStore::available()) {
            return $this->pending();
        }
        $t = OfficeTaskEngine::get((int) ($params['id'] ?? 0));
        if (!$t) {
            return $this->error('المهمة مش موجودة', 404);
        }
        return $this->success(['task' => $this->decorate([$t])[0], 'log' => OfficeTaskEngine::logFor($t['id']), 'csrf_token' => Csrf::token()]);
    }

    /** POST /api/admin/office/tasks/{id}/status {status: in_progress|done|dismissed, note?} */
    public function status(array $params = []): array
    {
        if ($e = $this->write()) {
            return $e;
        }
        if (!OfficeStore::available()) {
            return $this->pending();
        }
        $r = OfficeTaskEngine::setStatus((int) ($params['id'] ?? 0), (string) $this->get('status', ''), (int) $this->user['id'], (string) $this->get('note', ''));
        return $r['ok'] ? $this->success([], 'تم') : $this->error($r['error'] ?? 'تعذر التنفيذ', 422);
    }

    /** POST /api/admin/office/tasks/{id}/execute - موافقة + تنفيذ الإجراء المقترح */
    public function execute(array $params = []): array
    {
        if ($e = $this->write()) {
            return $e;
        }
        if (!OfficeStore::available()) {
            return $this->pending();
        }
        $r = OfficeTaskEngine::execute((int) ($params['id'] ?? 0), (int) $this->user['id']);
        return $r['ok'] ? $this->success(['message' => $r['message']], $r['message']) : $this->error($r['message'], 422);
    }

    /** POST /api/admin/office/tasks/{id}/draft - مسودة AI اختيارية (CostGuard) */
    public function draft(array $params = []): array
    {
        if ($e = $this->write()) {
            return $e;
        }
        if (!OfficeStore::available()) {
            return $this->pending();
        }
        $r = OfficeAi::draft((int) ($params['id'] ?? 0), (int) $this->user['id']);
        return !empty($r['ok']) ? $this->success($r, $r['message']) : $this->error($r['message'], !empty($r['skipped']) ? 429 : 422);
    }

    /** POST /api/admin/office/employees/{key} {name,title,avatar,responsibilities,from,to,enabled,autonomy,quota} */
    public function employee(array $params = []): array
    {
        if ($e = $this->write()) {
            return $e;
        }
        $key = (string) ($params['key'] ?? '');
        $in = [];
        foreach (['name', 'title', 'avatar', 'responsibilities', 'from', 'to', 'enabled', 'autonomy', 'quota'] as $f) {
            if ($this->has($f)) {
                $in[$f] = $this->get($f);
            }
        }
        $r = OfficeStaff::save($key, $in, (int) $this->user['id']);
        if (!$r['ok']) {
            return $this->error($r['error'] ?? 'تعذر الحفظ', 422);
        }
        if (class_exists('AdminActivityLog')) {
            try {
                AdminActivityLog::record($this->user, 'office.employee_saved', 'office_employee', $key, [], array_diff_key($in, ['responsibilities' => 1]));
            } catch (Throwable $e) {
            }
        }
        return $this->success(['employee' => OfficeStaff::get($key)], 'اتحفظ');
    }

    /** POST /api/admin/office/run {employee?} - شغّل المكتب دلوقتي (بيتجاهل ساعات الشغل بس مش الحصة اليومية) */
    public function run(array $params = []): array
    {
        if ($e = $this->write()) {
            return $e;
        }
        if (!OfficeStore::available()) {
            return $this->pending();
        }
        $only = (string) $this->get('employee', '');
        if ($only !== '' && !OfficeStaff::exists($only)) {
            return $this->error('الموظف المطلوب مش موجود', 404);
        }
        // Manual run is a quick, rule-based task scan, NOT an AI agent cycle.
        // Agents have their own explicit controls, budgets and approval paths.
        $res = OfficeTaskEngine::run(['force' => true, 'only' => $only, 'digest' => false, 'no_agents' => true, 'skip_maintenance' => true]);
        if (empty($res['available'])) {
            return $this->error('قاعدة بيانات المكتب مش جاهزة للتشغيل', 503);
        }
        $employees = $res['employees'] ?? [];
        $sum = static fn (string $field): int => array_sum(array_map(static fn ($r) => (int) ($r[$field] ?? 0), $employees));
        $issues = [];
        foreach ($employees as $key => $r) {
            if (in_array($r['status'] ?? '', ['error', 'missing_class'], true)) {
                $issues[] = $key . ': ' . $r['status'];
            }
        }
        $summary = [
            'checked' => count($employees),
            'created' => $sum('created'),
            'duplicates' => $sum('duplicates'),
            'over_quota' => $sum('over_quota'),
            'auto_executed' => $sum('auto_executed'),
            'issues' => $issues,
        ];
        return $this->success(['result' => $res, 'summary' => $summary],
            'اتراجع ' . $summary['checked'] . ' موظف واتعمل ' . $summary['created'] . ' مهمة جديدة');
    }

    /** POST /api/admin/office/chat/{key} {message} */
    public function chat(array $params = []): array
    {
        if ($e = $this->write()) {
            return $e;
        }
        $key = (string) ($params['key'] ?? '');
        if (!OfficeStaff::exists($key)) {
            return $this->error('الموظف مش موجود', 404);
        }
        $msg = trim((string) $this->get('message', ''));
        if ($msg === '' || mb_strlen($msg) > OfficeChat::MAX_LEN) {
            return $this->error('اكتب رسالة (حتى ' . OfficeChat::MAX_LEN . ' حرف)', 422);
        }
        return $this->success(OfficeChat::chat($key, $msg, (int) $this->user['id']) + ['csrf_token' => Csrf::token()]);
    }

    /** POST /api/admin/office/chat-ai {enabled}: chat-only AI, without enabling the autonomous agents. */
    public function chatAiSwitch(array $params = []): array
    {
        if ($e = $this->write()) {
            return $e;
        }
        OfficeCost::setChatEnabled((bool) $this->get('enabled', false));
        return $this->success(['cost' => OfficeCost::overview()],
            OfficeCost::chatEnabled() ? 'المحادثة الذكية اتفعّلت: الأسئلة بتستخدم AI ضمن حدود التكلفة.' : 'المحادثة الذكية اتقفلت: الردود الأساسية لسه شغالة.');
    }

    /** GET /api/admin/office/chat/{key} */
    public function chatHistory(array $params = []): array
    {
        if ($e = $this->read()) {
            return $e;
        }
        $key = (string) ($params['key'] ?? '');
        if (!OfficeStaff::exists($key)) {
            return $this->error('الموظف مش موجود', 404);
        }
        return $this->success(['messages' => OfficeChat::history($key, 40, (int) $this->user['id']), 'csrf_token' => Csrf::token()]);
    }

    /** GET /api/admin/office/agenda */
    public function agenda(array $params = []): array
    {
        if ($e = $this->read()) {
            return $e;
        }
        return $this->success(['agenda' => OfficeMeeting::agenda(), 'managers' => OfficeMeeting::departmentManagers(), 'meetings' => OfficeMeeting::recent(5), 'csrf_token' => Csrf::token()]);
    }

    /** POST /api/admin/office/meetings {title, attendees[], question, action_items[]} */
    public function meeting(array $params = []): array
    {
        if ($e = $this->write()) {
            return $e;
        }
        $att = $this->get('attendees', []);
        $items = $this->get('action_items', []);
        $managers = (string) $this->get('mode', 'team') === 'managers';
        $question = trim((string) $this->get('question', ''));
        if ($managers && $question === '') {
            return $this->error('اكتب موضوع الاجتماع عشان كل مدير يقدر يناقشه.', 422);
        }
        $r = OfficeMeeting::hold((string) $this->get('title', ''), is_array($att) ? array_map('strval', $att) : [], $question, is_array($items) ? array_map('strval', $items) : [], (int) $this->user['id'], $managers);
        return !empty($r['ok']) ? $this->success($r + ['csrf_token' => Csrf::token()], 'اتحفظ محضر الاجتماع') : $this->error($r['error'] ?? 'تعذر', 422);
    }

    /** GET /api/admin/office/dev?status=open */
    public function dev(array $params = []): array
    {
        if ($e = $this->read()) {
            return $e;
        }
        return $this->success(['tickets' => OfficeDevQueue::list((string) $this->get('status', 'open')), 'statuses' => OfficeDevQueue::STATUSES, 'csrf_token' => Csrf::token()]);
    }

    /** POST /api/admin/office/dev/{id}/status {status, commit?, branch?} */
    public function devStatus(array $params = []): array
    {
        if ($e = $this->write()) {
            return $e;
        }
        $r = OfficeDevQueue::setStatus((int) ($params['id'] ?? 0), (string) $this->get('status', ''), $this->has('commit') ? (string) $this->get('commit') : null, $this->has('branch') ? (string) $this->get('branch') : null);
        return !empty($r['ok']) ? $this->success($r, 'تم') : $this->error($r['error'] ?? 'تعذر', 422);
    }

    /** POST /api/admin/office/qa/run {service?} - قواعد SQL بس، من غير AI */
    public function qaRun(array $params = []): array
    {
        if ($e = $this->write()) {
            return $e;
        }
        $svc = (string) $this->get('service', '');
        $res = $svc !== '' && isset(OfficeQaRunner::checklists()[$svc]) ? [$svc => OfficeQaRunner::run($svc)] : OfficeQaRunner::runAll();
        return $this->success(['results' => $res, 'scorecard' => OfficeQaRunner::scorecard()], 'اتشغّلت جولة الجودة');
    }

    /** POST /api/admin/office/ai {enabled} - مفتاح تشغيل/إيقاف ذكاء المكتب (افتراضي مقفول) */
    public function aiSwitch(array $params = []): array
    {
        if ($e = $this->write()) {
            return $e;
        }
        OfficeCost::setAiEnabled((bool) $this->get('enabled', false));
        return $this->success(['cost' => OfficeCost::overview()], OfficeCost::aiEnabled() ? 'اتفعّل ذكاء المكتب (بسقف يومي وميزانية)' : 'اتقفل ذكاء المكتب: الموظفين بيشتغلوا قواعد بس');
    }

    /** GET /api/admin/office/experiments */
    public function experiments(array $params = []): array
    {
        if ($e = $this->read()) {
            return $e;
        }
        $rows = OfficeExperiments::all();
        foreach ($rows as &$r) {
            $r['evaluation'] = OfficeExperiments::evaluate($r);
        }
        unset($r);
        return $this->success(['experiments' => $rows, 'csrf_token' => Csrf::token()]);
    }

    /** POST /api/admin/office/experiments {employee,name,hypothesis,a,b} */
    public function experimentCreate(array $params = []): array
    {
        if ($e = $this->write()) {
            return $e;
        }
        $emp = (string) $this->get('employee', 'growth_head');
        $id = OfficeStaff::exists($emp) ? OfficeExperiments::create($emp, (string) $this->get('name', ''), (string) $this->get('hypothesis', ''), (string) $this->get('a', ''), (string) $this->get('b', '')) : null;
        return $id ? $this->success(['id' => $id], 'اتسجّلت التجربة') : $this->error('بيانات التجربة ناقصة', 422);
    }

    /** POST /api/admin/office/experiments/{id}/record {variant,sent,wins} */
    public function experimentRecord(array $params = []): array
    {
        if ($e = $this->write()) {
            return $e;
        }
        $id = (int) ($params['id'] ?? 0);
        if (!OfficeExperiments::record($id, (string) $this->get('variant', ''), (int) $this->get('sent', 0), (int) $this->get('wins', 0))) {
            return $this->error('أرقام غلط أو التجربة اتقفلت', 422);
        }
        return $this->success(['conclusion' => OfficeExperiments::conclude($id)], 'اتسجّلت النتيجة');
    }

    /** GET /api/admin/office/agents - سجل الوكلاء + حالتهم + أهداف الشهر */
    public function agents(array $params = []): array
    {
        if ($e = $this->read()) {
            return $e;
        }
        return $this->success([
            'log' => OfficeAgentRuntime::available() ? OfficeAgentRuntime::log(40, (string) $this->get('employee', '') ?: null) : [],
            'paused' => OfficeAgentRuntime::paused(), 'disabled' => OfficeAgentRuntime::disabled(), 'ai_enabled' => OfficeCost::aiEnabled(),
            'employee_cap' => OfficeAgentRuntime::employeeCap(), 'goals' => OfficeGoals::progress(), 'metrics' => OfficeGoals::METRICS,
            'tools' => OfficeToolRegistry::describe(), 'csrf_token' => Csrf::token(),
        ]);
    }

    /** POST /api/admin/office/agents/run {employee, dry} - دورة وكيل واحد (dry = يوري هيعمل إيه من غير ما ينفّذ) */
    public function agentRun(array $params = []): array
    {
        if ($e = $this->write()) {
            return $e;
        }
        $key = (string) $this->get('employee', '');
        if (!OfficeStaff::exists($key)) {
            return $this->error('الموظف مش موجود', 404);
        }
        return $this->success(OfficeAgentRuntime::cycle($key, (bool) $this->get('dry', true)), 'خلصت الدورة');
    }

    /** POST /api/admin/office/agents/toggle {employee, enabled} */
    public function agentToggle(array $params = []): array
    {
        if ($e = $this->write()) {
            return $e;
        }
        $key = (string) $this->get('employee', '');
        if (!OfficeStaff::exists($key)) {
            return $this->error('الموظف مش موجود', 404);
        }
        OfficeAgentRuntime::setEnabled($key, (bool) $this->get('enabled', false));
        return $this->success(['disabled' => OfficeAgentRuntime::disabled(), 'paused' => OfficeAgentRuntime::paused()], 'اتحدّث');
    }

    /** POST /api/admin/office/goals {month, metric, target} */
    public function goalSet(array $params = []): array
    {
        if ($e = $this->write()) {
            return $e;
        }
        $ok = OfficeGoals::set((string) $this->get('month', date('Y-m')), (string) $this->get('metric', ''), (float) $this->get('target', -1));
        return $ok ? $this->success(['goals' => OfficeGoals::progress()], 'اتحفظ الهدف') : $this->error('هدف غير صالح', 422);
    }

    /** GET /api/admin/office/briefing - ملخص الصباح من سكرتيرة المالك (مكتوب + منطوق) */
    public function briefing(array $params = []): array
    {
        if ($e = $this->read()) {
            return $e;
        }
        return $this->success(OfficeSecretaryDesk::briefing() + ['policies' => OfficePolicies::all(), 'csrf_token' => Csrf::token()]);
    }

    /** GET /api/admin/office/search?q= - بحث في المهام والمحادثات والمحاضر */
    public function search(array $params = []): array
    {
        if ($e = $this->read()) {
            return $e;
        }
        $q = trim((string) $this->get('q', ''));
        if (mb_strlen($q) < 2) {
            return $this->success(['tasks' => [], 'chat' => [], 'meetings' => []]);
        }
        $like = '%' . str_replace(['%', '_'], ['\\%', '\\_'], $q) . '%';
        return $this->success([
            'tasks' => OfficeStore::rows('SELECT id, employee_key, title, status FROM office_tasks WHERE title LIKE ? OR why LIKE ? ORDER BY id DESC LIMIT 15', [$like, $like]),
            'chat' => OfficeStore::rows('SELECT employee_key, role, body, created_at FROM office_chat WHERE body LIKE ? ORDER BY id DESC LIMIT 15', [$like]),
            'meetings' => OfficeStore::rows('SELECT id, title, created_at FROM office_meetings WHERE title LIKE ? OR minutes LIKE ? ORDER BY id DESC LIMIT 10', [$like, $like]),
        ]);
    }

    /** POST /api/admin/office/voice/speak {text, voice} - الصوت المتقدّم (اختياري ومقفول افتراضيًا، CostGuard مزوّد office_voice) */
    public function voiceSpeak(array $params = []): array
    {
        if ($e = $this->write()) {
            return $e;
        }
        $r = OfficeVoice::premiumSpeak((string) $this->get('text', ''), (string) $this->get('voice', 'ar-EG'));
        return $r['ok'] ? $this->success($r) : $this->error($r['message'], OfficeVoice::premiumEnabled() ? 429 : 403, ['estimate' => $r['estimate']]);
    }

    /** GET /api/admin/office/coo?period= - خطة الشركة: الأهداف، المبادرات، المخاطر، التقارير، سجل قرارات التوزيع */
    public function cooPlan(array $params = []): array
    {
        if ($e = $this->read()) {
            return $e;
        }
        $plan = OfficeCoo::planState((string) $this->get('period', ''));
        return $this->success($plan + ['csrf_token' => Csrf::token()], $plan['available'] ? 'OK' : 'تحديث قاعدة البيانات الخاص بالمدير التنفيذي لسه ماتطبقش');
    }

    /** POST /api/admin/office/coo/okr {period?, metric, target} */
    public function cooOkr(array $params = []): array
    {
        if ($e = $this->write()) {
            return $e;
        }
        $period = (string) $this->get('period', '') ?: OfficeOkr::period();
        return OfficeOkr::set($period, (string) $this->get('metric', ''), (float) $this->get('target', -1), 'owner')
            ? $this->success(['okrs' => OfficeOkr::progress($period)], 'اتحفظ الهدف') : $this->error('هدف غير صالح أو التحديث لسه ماتطبقش', 422);
    }

    /** POST /api/admin/office/coo/accept {period?} - اقبل الأهداف المقترحة من المدير التنفيذي */
    public function cooAccept(array $params = []): array
    {
        if ($e = $this->write()) {
            return $e;
        }
        if (!OfficeOkr::available()) {
            return $this->error('تحديث قاعدة البيانات الخاص بالمدير التنفيذي لسه ماتطبقش', 422);
        }
        $period = (string) $this->get('period', '') ?: OfficeOkr::period();
        return OfficeOkr::validPeriod($period) ? $this->success(['added' => OfficeOkr::acceptSuggestions($period)], 'اتقبلت الأهداف المقترحة') : $this->error('فترة غير صالحة', 422);
    }

    /** POST /api/admin/office/coo/run - شغّل دورة المدير التنفيذي دلوقتي (توزيع + تصعيد + مخاطر + تقارير) */
    public function cooRun(array $params = []): array
    {
        if ($e = $this->write()) {
            return $e;
        }
        return OfficeCoo::available() ? $this->success(['result' => OfficeCoo::cycle()], 'خلّص المدير التنفيذي دورته') : $this->error('تحديث قاعدة البيانات الخاص بالمدير التنفيذي لسه ماتطبقش', 422);
    }

    /** POST /api/admin/office/coo/undo/{id} - تراجع عن قرار توزيع */
    public function cooUndo(array $params = []): array
    {
        if ($e = $this->write()) {
            return $e;
        }
        $r = OfficeCoo::available() ? OfficeCoo::undo((int) ($params['id'] ?? 0), (int) $this->user['id']) : ['ok' => false, 'message' => 'التحديث لسه ماتطبقش'];
        return $r['ok'] ? $this->success([], $r['message']) : $this->error($r['message'], 422);
    }

    /** POST /api/admin/office/coo/focus {metric, on} - تركيز إضافي يطلبه المالك على هدف */
    public function cooFocus(array $params = []): array
    {
        if ($e = $this->write()) {
            return $e;
        }
        return OfficeCoo::setFocus((string) $this->get('metric', ''), (bool) $this->get('on', true)) ? $this->success(['focus' => OfficeCoo::focusMetrics()], 'تمام') : $this->error('هدف غير معروف', 422);
    }

    /** @param array<int,array<string,mixed>> $rows */
    private function decorate(array $rows): array
    {
        foreach ($rows as &$t) {
            $e = OfficeStaff::get((string) $t['employee_key']);
            $t['employee_name'] = $e['name'] ?? $t['employee_key'];
            $t['employee_avatar'] = $e['avatar'] ?? '';
            $t['can_execute'] = !empty($t['action_type']) && $e && $e['enabled'] && $e['autonomy'] !== OfficeStaff::SUGGEST && in_array($t['status'], OfficeTaskEngine::OPEN, true);
            $t['can_draft'] = !empty($t['ai_hint']) && in_array($t['status'], OfficeTaskEngine::OPEN, true);
            $t['status_label'] = OfficeTaskEngine::STATUSES[$t['status']] ?? $t['status'];
        }
        unset($t);
        return $rows;
    }
}
