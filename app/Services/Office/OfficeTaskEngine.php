<?php

/**
 * المكتب: محرّك المهام. بيشغّل كل موظف (جوه ساعات شغله وحصته اليومية)، يسجّل المهام الجديدة من غير تكرار (UNIQUE على dedupe_key)،
 * وبيدير دورة حياة المهمة والإجراءات (بموافقة الأدمن، أو تلقائيًا للإجراءات الآمنة على مستوى "ضمن حدود").
 *
 * الحالات: new → in_progress → waiting_approval → done | dismissed
 * الـ cron: cron/process_office.php (كل 30 دقيقة). آمن للتشغيل المتكرر (idempotent) وبيتخطى بهدوء قبل تطبيق migration.
 */
class OfficeTaskEngine
{
    public const OPEN = ['new', 'in_progress', 'waiting_approval'];
    public const STATUSES = ['new' => 'جديدة', 'in_progress' => 'شغّالة', 'waiting_approval' => 'مستنية موافقتك', 'done' => 'تمت', 'dismissed' => 'متجاهلة'];
    /** أقصى عدد إجراءات تلقائية في اليوم لكل موظف على مستوى "ضمن حدود" */
    public const AUTO_DAILY_MAX = 5;
    /** مهمة مفتوحة أقدم من كده بتتقفل تلقائيًا كمنتهية (عشان اللوحة ماتتراكمش) */
    public const EXPIRE_DAYS = 21;

    /**
     * @param array{force?:bool,only?:string,digest?:bool} $opt
     * @return array<string,mixed>
     */
    public static function run(array $opt = []): array
    {
        if (!OfficeStore::available()) {
            return ['available' => false, 'employees' => []];
        }
        $out = ['available' => true, 'employees' => [], 'expired' => self::expireStale()];
        if (empty($opt['only']) && empty($opt['skip_maintenance'])) {
            // QA and developer ticket collection are scheduled maintenance tasks.
            // Skip them for an interactive manual scan to avoid long HTTP requests.
            try {
                $out['qa_ran'] = OfficeQaRunner::runDue();
                $out['dev_tickets_new'] = OfficeDevQueue::collect();
            } catch (Throwable $e) {
                error_log('[Office] qa/dev: ' . $e->getMessage());
            }
        }
        if (empty($opt['only']) && empty($opt['skip_maintenance'])) {
            try {
                $out['coo'] = OfficeCoo::cycle();
            } catch (Throwable $e) {
                error_log('[Office] coo: ' . $e->getMessage());
            }
        }
        foreach (OfficeStaff::all() as $key => $emp) {
            if (!empty($opt['only']) && $opt['only'] !== $key) {
                continue;
            }
            $out['employees'][$key] = self::runEmployee($emp, !empty($opt['force']));
        }
        if (empty($opt['only']) && empty($opt['no_agents'])) {
            try {
                $out['agents'] = OfficeAgentRuntime::runDue();
            } catch (Throwable $e) {
                error_log('[Office] agents: ' . $e->getMessage());
            }
        }
        OfficeDashboard::forget();
        if (($opt['digest'] ?? true) && class_exists('OfficeReport')) {
            $out['digest'] = OfficeReport::pushDigestLine();
        }
        return $out;
    }

    /** @return array<string,mixed> */
    public static function runEmployee(array $emp, bool $force = false): array
    {
        $r = ['created' => 0, 'duplicates' => 0, 'over_quota' => 0, 'auto_executed' => 0, 'status' => 'ok'];
        if (empty($emp['enabled'])) {
            return ['status' => 'disabled'] + $r;
        }
        if (!$force && !OfficeStaff::onDuty($emp)) {
            return ['status' => 'off_duty'] + $r;
        }
        $class = (string) $emp['class'];
        if (!class_exists($class)) {
            return ['status' => 'missing_class'] + $r;
        }
        try {
            $worker = new $class((string) $emp['key']);
            $cands = $worker->generate();
        } catch (Throwable $e) {
            error_log('[Office] ' . $emp['key'] . ' failed: ' . $e->getMessage());
            return ['status' => 'error'] + $r;
        }
        $r['resolved'] = $worker->resolvesStale() ? self::resolveStale((string) $emp['key'], $cands) : 0;
        usort($cands, static function ($a, $b) {
            return ((int) ($a['priority'] ?? 2)) <=> ((int) ($b['priority'] ?? 2));
        });
        $left = max(0, (int) $emp['quota'] - self::createdToday($emp['key']));
        foreach ($cands as $c) {
            if (empty($c['key']) || empty($c['title'])) {
                continue;
            }
            if (self::exists($emp['key'], (string) $c['key'])) {
                $r['duplicates']++;
                continue;
            }
            if ($left <= 0) {
                $r['over_quota']++;
                continue;
            }
            $id = self::insert($emp, $c);
            if ($id <= 0) {
                $r['duplicates']++;
                continue;
            }
            $left--;
            $r['created']++;
            if (self::tryAutoExecute($emp, $id)) {
                $r['auto_executed']++;
            }
        }
        return $r;
    }

    /** الشرط بتاع المهمة = مفتاحها من غير آخر جزء (التاريخ/الأسبوع/الشهر). null لو المفتاح مش بالشكل ده (مانقفلهوش). */
    private static function condition(string $key): ?string
    {
        if (preg_match('/^(.+):(\d{4}-\d{2}(?:-\d{2})?|\d{4}-W\d{2})$/', $key, $m)) {
            return $m[1];
        }
        return null;
    }

    /**
     * يقفل المهام المفتوحة (جديدة/مستنية موافقة) اللي شرطها مابقاش موجود في الدورة الحالية، عشان اللوحة ماتتراكمش بمشاكل اتحلت.
     * مابيقفلش اللي "شغّالة" (حد بيشتغل عليها) ولا اللي مالهاش مفتاح بصيغة تاريخ.
     *
     * @param array<int,array<string,mixed>> $cands
     */
    private static function resolveStale(string $empKey, array $cands): int
    {
        $active = [];
        $activeKeys = [];
        foreach ($cands as $c) {
            if (isset($c['key'])) {
                $activeKeys[(string) $c['key']] = true;
            }
            $cond = isset($c['key']) ? self::condition((string) $c['key']) : null;
            if ($cond !== null) {
                $active[$cond] = true;
            }
        }
        $closed = 0;
        $rows = OfficeStore::rows("SELECT id, dedupe_key FROM office_tasks WHERE employee_key = ? AND status IN ('new','waiting_approval') ORDER BY id LIMIT 500", [$empKey]);
        $prefix = $empKey . '|';
        foreach ($rows as $row) {
            $dk = (string) $row['dedupe_key'];
            if (strpos($dk, $prefix) !== 0) {
                continue;
            }
            $full = substr($dk, strlen($prefix));
            $cond = self::condition($full);
            if ($cond === null || isset($activeKeys[$full])) {
                continue; // مش بصيغة تاريخ، أو لسه هي نفس المهمة الحالية
            }
            // الشرط اختفى = اتحل. الشرط لسه موجود بس بمفتاح فترة أحدث = المهمة القديمة اتجددت فنقفلها بدل ما تتكرر في اللوحة.
            $superseded = isset($active[$cond]);
            $msg = $superseded ? 'اتقفلت تلقائيًا: اتجددت بنسخة أحدث' : 'اتقفلت تلقائيًا: الحالة رجعت سليمة';
            try {
                Database::getInstance()->query("UPDATE office_tasks SET status = ?, result = ?, updated_at = NOW(), completed_at = NOW() WHERE id = ? AND status IN ('new','waiting_approval')", [$superseded ? 'dismissed' : 'done', $msg, (int) $row['id']]);
                self::log((int) $row['id'], null, 'auto_resolved', $superseded ? 'اتجددت بنسخة أحدث فاتقفلت القديمة' : 'الفحص بقى سليم، فاتقفلت المهمة تلقائيًا');
                $closed++;
            } catch (Throwable $e) {
                error_log('[Office] resolveStale: ' . $e->getMessage());
            }
        }
        return $closed;
    }

    private static function dedupe(string $emp, string $key): string
    {
        return mb_substr($emp . '|' . $key, 0, 190);
    }

    private static function exists(string $emp, string $key): bool
    {
        return (int) OfficeStore::value('SELECT COUNT(*) FROM office_tasks WHERE dedupe_key = ?', [self::dedupe($emp, $key)]) > 0;
    }

    public static function createdToday(string $emp): int
    {
        return (int) OfficeStore::value('SELECT COUNT(*) FROM office_tasks WHERE employee_key = ? AND created_at >= ?', [$emp, date('Y-m-d 00:00:00', OfficeStore::now())]);
    }

    /** @param array<string,mixed> $emp @param array<string,mixed> $c */
    private static function insert(array $emp, array $c): int
    {
        $action = $c['action'] ?? null;
        $type = is_array($action) ? (string) ($action['type'] ?? '') : '';
        if ($type !== '' && !OfficeActions::exists($type)) {
            $type = '';
        }
        $status = ($type !== '' && $emp['autonomy'] !== OfficeStaff::SUGGEST) ? 'waiting_approval' : 'new';
        $evidence = ['items' => (array) ($c['evidence'] ?? [])];
        if (!empty($c['ai'])) {
            $evidence['ai'] = $c['ai'];
        }
        $due = !empty($c['due_hours']) ? date('Y-m-d H:i:s', OfficeStore::now() + (int) $c['due_hours'] * 3600) : null;
        $now = date('Y-m-d H:i:s', OfficeStore::now());
        try {
            $id = Database::getInstance()->query(
                'INSERT IGNORE INTO office_tasks (employee_key, dedupe_key, title, why, evidence, action_type, action_payload, link, status, priority, due_at, created_at, updated_at)
                 VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?)',
                [
                    $emp['key'], self::dedupe($emp['key'], (string) $c['key']), mb_substr((string) $c['title'], 0, 255), (string) ($c['why'] ?? ''),
                    json_encode($evidence, JSON_UNESCAPED_UNICODE), $type !== '' ? $type : null,
                    $type !== '' ? json_encode($action['payload'] ?? [], JSON_UNESCAPED_UNICODE) : null,
                    isset($c['link']) ? mb_substr((string) $c['link'], 0, 255) : null, $status, max(1, min(3, (int) ($c['priority'] ?? 2))), $due, $now, $now,
                ]
            );
        } catch (Throwable $e) {
            error_log('[Office] insert failed: ' . $e->getMessage());
            return 0;
        }
        $id = (int) $id;
        if ($id > 0) {
            self::log($id, null, 'created', $status === 'waiting_approval' ? 'مستنية موافقتك على: ' . OfficeActions::catalog()[$type]['label'] : 'مهمة جديدة');
        }
        return $id;
    }

    private static function tryAutoExecute(array $emp, int $taskId): bool
    {
        if ($emp['autonomy'] !== OfficeStaff::LIMITS) {
            return false;
        }
        $t = self::get($taskId);
        if (!$t || empty($t['action_type']) || OfficeActions::risk((string) $t['action_type']) !== OfficeActions::SAFE) {
            return false;
        }
        $today = (int) OfficeStore::value(
            "SELECT COUNT(*) FROM office_task_log l JOIN office_tasks t ON t.id = l.task_id WHERE l.event = 'auto_executed' AND t.employee_key = ? AND l.created_at >= ?",
            [$emp['key'], date('Y-m-d 00:00:00', OfficeStore::now())]
        );
        if ($today >= self::AUTO_DAILY_MAX) {
            return false;
        }
        $res = self::execute($taskId, 0, true);
        return !empty($res['ok']);
    }

    // ------------------------------------------------------------------ قراءة

    public static function get(int $id): ?array
    {
        $r = OfficeStore::one('SELECT * FROM office_tasks WHERE id = ?', [$id]);
        return $r ? self::shape($r) : null;
    }

    /** @param array<string,mixed> $r */
    private static function shape(array $r): array
    {
        $ev = json_decode((string) ($r['evidence'] ?? ''), true);
        $r['evidence_items'] = is_array($ev['items'] ?? null) ? $ev['items'] : [];
        $r['ai_hint'] = is_array($ev['ai'] ?? null) ? $ev['ai'] : null;
        $r['action_payload_data'] = json_decode((string) ($r['action_payload'] ?? ''), true) ?: [];
        $r['id'] = (int) $r['id'];
        $r['priority'] = (int) $r['priority'];
        $r['action_label'] = !empty($r['action_type']) ? (OfficeActions::catalog()[$r['action_type']]['label'] ?? null) : null;
        $r['action_risk'] = !empty($r['action_type']) ? OfficeActions::risk((string) $r['action_type']) : null;
        $r['overdue'] = !empty($r['due_at']) && in_array($r['status'], self::OPEN, true) && strtotime((string) $r['due_at']) < OfficeStore::now();
        unset($r['evidence'], $r['action_payload']);
        return $r;
    }

    /**
     * @param array{employee?:string,status?:string,priority?:int,q?:string,open?:bool} $f
     * @return array<int,array<string,mixed>>
     */
    public static function tasks(array $f = [], int $limit = 100, int $offset = 0): array
    {
        if (!OfficeStore::available()) {
            return [];
        }
        $where = ['1=1'];
        $args = [];
        if (!empty($f['employee']) && OfficeStaff::exists((string) $f['employee'])) {
            $where[] = 'employee_key = ?';
            $args[] = $f['employee'];
        }
        if (!empty($f['status']) && $f['status'] === 'open') {
            $where[] = "status IN ('new','in_progress','waiting_approval')";
        } elseif (!empty($f['status']) && isset(self::STATUSES[$f['status']])) {
            $where[] = 'status = ?';
            $args[] = $f['status'];
        }
        if (!empty($f['overdue'])) {
            $where[] = "status IN ('new','in_progress','waiting_approval') AND due_at IS NOT NULL AND due_at < ?";
            $args[] = date('Y-m-d H:i:s', OfficeStore::now());
        }
        if (!empty($f['done_today'])) {
            $where[] = "status = 'done' AND completed_at >= ?";
            $args[] = date('Y-m-d 00:00:00', OfficeStore::now());
        }
        if (!empty($f['priority'])) {
            $where[] = 'priority = ?';
            $args[] = (int) $f['priority'];
        }
        if (!empty($f['q'])) {
            $where[] = '(title LIKE ? OR why LIKE ?)';
            $like = '%' . str_replace(['%', '_'], ['\\%', '\\_'], (string) $f['q']) . '%';
            $args[] = $like;
            $args[] = $like;
        }
        $limit = max(1, min(300, $limit));
        $offset = max(0, $offset);
        $rows = OfficeStore::rows(
            'SELECT * FROM office_tasks WHERE ' . implode(' AND ', $where) . " ORDER BY FIELD(status,'waiting_approval','new','in_progress','done','dismissed'), priority ASC, COALESCE(due_at,'9999-12-31') ASC, id DESC LIMIT {$limit} OFFSET {$offset}",
            $args
        );
        return array_map([self::class, 'shape'], $rows);
    }

    /** @return array<int,array<string,mixed>> */
    public static function logFor(int $taskId): array
    {
        return OfficeStore::rows('SELECT id, actor_id, event, detail, created_at FROM office_task_log WHERE task_id = ? ORDER BY id DESC LIMIT 50', [$taskId]);
    }

    // ------------------------------------------------------------------ دورة الحياة

    public static function log(int $taskId, ?int $actor, string $event, string $detail = ''): void
    {
        try {
            Database::getInstance()->query(
                'INSERT INTO office_task_log (task_id, actor_id, event, detail, created_at) VALUES (?,?,?,?,?)',
                [$taskId, $actor ?: null, mb_substr($event, 0, 30), mb_substr($detail, 0, 2000), date('Y-m-d H:i:s', OfficeStore::now())]
            );
        } catch (Throwable $e) {
            error_log('[Office] log failed: ' . $e->getMessage());
        }
    }

    /**
     * تغيير حالة يدوي (بدء، تمت، تجاهل). "waiting_approval" مايتحطش يدويًا.
     * @return array{ok:bool,error?:string}
     */
    public static function setStatus(int $id, string $status, int $actorId, string $note = ''): array
    {
        if (!in_array($status, ['in_progress', 'done', 'dismissed', 'new'], true)) {
            return ['ok' => false, 'error' => 'حالة غير مسموحة'];
        }
        $t = self::get($id);
        if (!$t) {
            return ['ok' => false, 'error' => 'المهمة مش موجودة'];
        }
        if (!in_array($t['status'], self::OPEN, true) && $status !== 'new') {
            return ['ok' => false, 'error' => 'المهمة اتقفلت قبل كده'];
        }
        $closing = in_array($status, ['done', 'dismissed'], true);
        $now = date('Y-m-d H:i:s', OfficeStore::now());
        Database::getInstance()->query(
            'UPDATE office_tasks SET status = ?, updated_at = ?, completed_at = ?, completed_by = ?, result = COALESCE(NULLIF(?, \'\'), result) WHERE id = ?',
            [$status, $now, $closing ? $now : null, $closing ? $actorId : null, mb_substr($note, 0, 1000), $id]
        );
        self::log($id, $actorId, $status, $note);
        return ['ok' => true];
    }

    /**
     * ينفّذ إجراء المهمة. الموافقة = ضغطة الأدمن (الكنترولر بيفحص CSRF + أدمن قبل ما يوصل هنا).
     * @return array{ok:bool,message:string}
     */
    public static function execute(int $id, int $actorId, bool $auto = false): array
    {
        $t = self::get($id);
        if (!$t) {
            return ['ok' => false, 'message' => 'المهمة مش موجودة'];
        }
        if (!in_array($t['status'], self::OPEN, true)) {
            return ['ok' => false, 'message' => 'المهمة اتقفلت قبل كده'];
        }
        $type = (string) ($t['action_type'] ?? '');
        if ($type === '' || !OfficeActions::exists($type)) {
            return ['ok' => false, 'message' => 'المهمة دي ملهاش إجراء تنفيذ'];
        }
        $emp = OfficeStaff::get((string) $t['employee_key']);
        if (!$emp || empty($emp['enabled'])) {
            return ['ok' => false, 'message' => 'الموظف ده موقوف'];
        }
        if ($emp['autonomy'] === OfficeStaff::SUGGEST) {
            return ['ok' => false, 'message' => 'الموظف ده على "اقتراح فقط": نفّذ الشغل بنفسك من الرابط، أو غيّر مستوى استقلاله.'];
        }
        if ($auto && OfficeActions::risk($type) !== OfficeActions::SAFE) {
            return ['ok' => false, 'message' => 'الإجراء ده محتاج موافقتك'];
        }
        $res = OfficeActions::run($type, (array) $t['action_payload_data'], $actorId);
        $now = date('Y-m-d H:i:s', OfficeStore::now());
        if ($res['ok'] && $res['close']) {
            Database::getInstance()->query(
                "UPDATE office_tasks SET status = 'done', result = ?, updated_at = ?, completed_at = ?, completed_by = ? WHERE id = ?",
                [mb_substr($res['message'], 0, 1000), $now, $now, $actorId ?: null, $id]
            );
        } else {
            Database::getInstance()->query(
                "UPDATE office_tasks SET result = ?, updated_at = ?, status = CASE WHEN status = 'waiting_approval' AND ? = 1 THEN 'in_progress' ELSE status END WHERE id = ?",
                [mb_substr($res['message'], 0, 1000), $now, $res['ok'] ? 1 : 0, $id]
            );
        }
        self::log($id, $actorId, $auto ? 'auto_executed' : ($res['ok'] ? 'executed' : 'failed'), $res['message']);
        if (class_exists('AdminActivityLog') && !$auto) {
            try {
                AdminActivityLog::record(['id' => $actorId], 'office.task_executed', 'office_task', $id, [], ['action' => $type, 'ok' => $res['ok']], ['message' => mb_substr($res['message'], 0, 200)]);
            } catch (Throwable $e) {
            }
        }
        return ['ok' => $res['ok'], 'message' => $res['message']];
    }

    /** يقفل المهام المفتوحة القديمة */
    public static function expireStale(): int
    {
        try {
            $cut = date('Y-m-d H:i:s', OfficeStore::now() - self::EXPIRE_DAYS * 86400);
            $ids = array_column(OfficeStore::rows("SELECT id FROM office_tasks WHERE status IN ('new','in_progress','waiting_approval') AND created_at < ? LIMIT 200", [$cut]), 'id');
            foreach ($ids as $id) {
                Database::getInstance()->query("UPDATE office_tasks SET status = 'dismissed', result = 'اتقفلت تلقائيًا: أقدم من " . self::EXPIRE_DAYS . " يوم', updated_at = NOW(), completed_at = NOW() WHERE id = ?", [(int) $id]);
                self::log((int) $id, null, 'expired', 'اتقفلت تلقائيًا بعد ' . self::EXPIRE_DAYS . ' يوم');
            }
            return count($ids);
        } catch (Throwable $e) {
            return 0;
        }
    }
}
