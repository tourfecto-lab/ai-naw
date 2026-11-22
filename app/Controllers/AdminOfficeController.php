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
        return $this->verifyCsrf() ?: $this->rateLimitGuard('user', 'office_admin', 120, 60);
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
        return $this->success([
            'available' => true,
            'floor' => OfficeReport::floor(),
            'morning' => OfficeReport::morning(),
            'scores' => OfficeReport::weeklyScores(),
            'autonomy' => OfficeStaff::AUTONOMY,
            'statuses' => OfficeTaskEngine::STATUSES,
            'actions' => OfficeActions::catalog(),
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
        $res = OfficeTaskEngine::run(['force' => true, 'only' => OfficeStaff::exists($only) ? $only : '', 'digest' => false]);
        $created = array_sum(array_column($res['employees'] ?? [], 'created'));
        return $this->success(['result' => $res], 'اتشغّل المكتب: ' . $created . ' مهمة جديدة');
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
