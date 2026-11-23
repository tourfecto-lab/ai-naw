<?php

/**
 * المكتب - الوكلاء: سجل الأدوات (whitelist). الوكيل ما بيعملش أي حاجة برّه الأدوات دي، وكلها wrappers على خدمات موجودة فعلًا.
 * كل أداة: risk (read|internal|outbound|cost)، تكلفة تقديرية، needs_approval، ووصف. أي أداة مش في القايمة = مرفوضة.
 * مفيش هنا أي أداة بتلمس ربط/نشر/رد ميتا أو واتساب أو جوجل (بيانات القراءة بس عبر read_metrics).
 *
 * outbound/cost: مابتتنفذش من الوكيل مباشرة. بتتحوّل لمهمة "مستنية موافقتك" (دمج: واحدة في اليوم لكل أداة عشان قرارات المالك تفضل قليلة)،
 * إلا الموظف على "تنفيذ ضمن حدود" فالـ outbound بيتنفذ عبر OfficeActions (اللي بتحترم حدود OutreachCapacity وMailPolicy وCostGuard) ضمن حصة يومية.
 */
class OfficeToolRegistry
{
    public const READ = 'read';
    public const INTERNAL = 'internal';
    public const OUTBOUND = 'outbound';
    public const COST = 'cost';
    public const DAILY_ACTION_QUOTA = 5;

    /** @return array<string,array{risk:string,cost:float,needs_approval:bool,desc:string,args:string,action?:string}> */
    public static function catalog(): array
    {
        return [
            'read_metrics' => ['risk' => self::READ, 'cost' => 0.0, 'needs_approval' => false, 'desc' => 'أرقام الداشبورد والقمع وأهداف الشهر', 'args' => '{}'],
            'read_my_tasks' => ['risk' => self::READ, 'cost' => 0.0, 'needs_approval' => false, 'desc' => 'مهامي المفتوحة', 'args' => '{}'],
            'add_note' => ['risk' => self::INTERNAL, 'cost' => 0.0, 'needs_approval' => false, 'desc' => 'احفظ ملاحظة في ذاكرتي', 'args' => '{"note":"..."}'],
            'create_task' => ['risk' => self::INTERNAL, 'cost' => 0.0, 'needs_approval' => false, 'desc' => 'اعمل مهمة لنفسي', 'args' => '{"title":"...","why":"...","priority":1-3}'],
            'message_employee' => ['risk' => self::INTERNAL, 'cost' => 0.0, 'needs_approval' => false, 'desc' => 'ابعت مهمة/رسالة لموظف تاني (تسليم شغل)', 'args' => '{"to":"employee_key","title":"...","why":"..."}'],
            'open_dev_ticket' => ['risk' => self::INTERNAL, 'cost' => 0.0, 'needs_approval' => false, 'desc' => 'افتح تذكرة تطوير', 'args' => '{"title":"...","severity":"low|medium|high","service":"...","fix":"..."}'],
            'write_meeting_note' => ['risk' => self::INTERNAL, 'cost' => 0.0, 'needs_approval' => false, 'desc' => 'اكتب ملاحظة اجتماع', 'args' => '{"title":"...","minutes":"..."}'],
            'create_experiment' => ['risk' => self::INTERNAL, 'cost' => 0.0, 'needs_approval' => false, 'desc' => 'سجّل تجربة نمو A/B', 'args' => '{"name":"...","hypothesis":"...","a":"...","b":"..."}'],
            'conclude_experiment' => ['risk' => self::INTERNAL, 'cost' => 0.0, 'needs_approval' => false, 'desc' => 'اقفل تجربة لو العيّنة كفاية', 'args' => '{"id":1}'],
            'escalate_ticket' => ['risk' => self::INTERNAL, 'cost' => 0.0, 'needs_approval' => false, 'desc' => 'ارفع أولوية تذكرة دعم', 'args' => '{"ticket_id":1}', 'action' => 'ticket_escalate'],
            'request_outreach_batch' => ['risk' => self::OUTBOUND, 'cost' => 0.0, 'needs_approval' => true, 'desc' => 'اطلب موافقة على دفعة شركات (ضمن OutreachCapacity والبوابة القانونية)', 'args' => '{"limit":25}', 'action' => 'outreach_approve'],
            'request_activation_emails' => ['risk' => self::OUTBOUND, 'cost' => 0.0, 'needs_approval' => true, 'desc' => 'اطلب إرسال إيميلات التفعيل المستحقة (MailPolicy)', 'args' => '{"limit":50}', 'action' => 'activation_run'],
            'request_mail_retry' => ['risk' => self::OUTBOUND, 'cost' => 0.0, 'needs_approval' => true, 'desc' => 'اطلب إعادة محاولة البريد المؤجّل', 'args' => '{}', 'action' => 'mail_retry'],
            'request_seo_requeue' => ['risk' => self::COST, 'cost' => 0.05, 'needs_approval' => true, 'desc' => 'اطلب إعادة توليد مقالات سيو فاشلة (تكلفة AI)', 'args' => '{"ids":[1]}', 'action' => 'seo_requeue'],
        ];
    }

    public static function exists(string $tool): bool
    {
        return isset(self::catalog()[$tool]);
    }

    /** وصف الأدوات للـ prompt */
    public static function describe(): array
    {
        $o = [];
        foreach (self::catalog() as $n => $t) {
            $o[] = ['tool' => $n, 'risk' => $t['risk'], 'needs_approval' => $t['needs_approval'], 'desc' => $t['desc'], 'args' => $t['args']];
        }
        return $o;
    }

    /**
     * ينفّذ أداة (بعد فحص الـ whitelist من المنادي). @return array{status:string,result:string}
     * status: ok | pending (اتحوّلت لموافقة) | error | denied
     */
    public static function execute(array $emp, string $tool, array $args): array
    {
        $cat = self::catalog()[$tool] ?? null;
        if (!$cat) {
            return ['status' => 'denied', 'result' => 'أداة غير مسموحة'];
        }
        $key = (string) $emp['key'];
        try {
            switch ($tool) {
                case 'read_metrics':
                    $d = OfficeDashboard::data();
                    return ['status' => 'ok', 'result' => json_encode(['tiles' => $d['tiles'], 'funnel' => $d['funnel'], 'goals' => OfficeGoals::progress(), 'qa' => array_map(static fn ($q) => [$q['service'], $q['score']], $d['qa'])], JSON_UNESCAPED_UNICODE)];
                case 'read_my_tasks':
                    return ['status' => 'ok', 'result' => json_encode(OfficeStore::rows("SELECT id, title, status, priority FROM office_tasks WHERE employee_key = ? AND status IN ('new','in_progress','waiting_approval') ORDER BY priority, id DESC LIMIT 15", [$key]), JSON_UNESCAPED_UNICODE)];
                case 'add_note':
                    $n = trim(mb_substr((string) ($args['note'] ?? ''), 0, 1000));
                    return $n === '' ? ['status' => 'error', 'result' => 'ملاحظة فاضية'] : (OfficeAgentMemory::add($key, 'note', $n) ? ['status' => 'ok', 'result' => 'اتحفظت'] : ['status' => 'error', 'result' => 'تعذر الحفظ']);
                case 'create_task':
                    return self::task($key, 'agent', (string) ($args['title'] ?? ''), (string) ($args['why'] ?? ''), (int) ($args['priority'] ?? 2), 'agent:' . $key);
                case 'message_employee':
                    $to = (string) ($args['to'] ?? '');
                    if (!OfficeStaff::exists($to) || $to === $key) {
                        return ['status' => 'error', 'result' => 'موظف غير صالح'];
                    }
                    return self::task($to, 'msg:' . $key, 'من ' . $emp['name'] . ': ' . (string) ($args['title'] ?? ''), (string) ($args['why'] ?? ''), 2, 'handoff:' . $key);
                case 'open_dev_ticket':
                    $id = OfficeDevQueue::add('agent:' . $key . ':' . sha1((string) ($args['title'] ?? '')), mb_substr((string) ($args['title'] ?? ''), 0, 255), ['by' => $key], (string) ($args['severity'] ?? 'medium'), (string) ($args['service'] ?? '') ?: null, 'agent', (string) ($args['fix'] ?? ''), 'eng_manager');
                    return $id ? ['status' => 'ok', 'result' => 'تذكرة #' . $id] : ['status' => 'error', 'result' => 'تذكرة مكررة أو غير صالحة'];
                case 'write_meeting_note':
                    $id = (int) Database::getInstance()->query('INSERT INTO office_meetings (title, attendees, minutes, created_at) VALUES (?,?,?,?)', [mb_substr((string) ($args['title'] ?? 'ملاحظة'), 0, 200), json_encode([$key]), mb_substr((string) ($args['minutes'] ?? ''), 0, 4000), date('Y-m-d H:i:s', OfficeStore::now())]);
                    return ['status' => 'ok', 'result' => 'محضر #' . $id];
                case 'create_experiment':
                    $id = OfficeExperiments::create($key, (string) ($args['name'] ?? ''), (string) ($args['hypothesis'] ?? ''), (string) ($args['a'] ?? ''), (string) ($args['b'] ?? ''));
                    return $id ? ['status' => 'ok', 'result' => 'تجربة #' . $id] : ['status' => 'error', 'result' => 'بيانات ناقصة'];
                case 'conclude_experiment':
                    return ['status' => 'ok', 'result' => OfficeExperiments::conclude((int) ($args['id'] ?? 0))['message']];
            }
            // الإجراءات اللي وراها خدمة موجودة
            $action = $cat['action'] ?? null;
            if (!$action || !OfficeActions::exists($action)) {
                return ['status' => 'error', 'result' => 'أداة غير مفعّلة'];
            }
            $payload = self::payloadFor($tool, $args);
            if (!$cat['needs_approval']) {
                $r = OfficeActions::run($action, $payload, 0);
                return ['status' => $r['ok'] ? 'ok' : 'error', 'result' => $r['message']];
            }
            // موافقة: ضمن حدود + outbound + حصة يومية = تنفيذ، غير كده = مهمة مستنية موافقة (دمج يومي)
            if ($emp['autonomy'] === OfficeStaff::LIMITS && $cat['risk'] === self::OUTBOUND && OfficeAgentMemory::actionsToday($key) < self::DAILY_ACTION_QUOTA) {
                $r = OfficeActions::run($action, $payload, 0);
                return ['status' => $r['ok'] ? 'ok' : 'error', 'result' => 'اتنفّذ ضمن الحدود: ' . $r['message']];
            }
            $now = date('Y-m-d H:i:s', OfficeStore::now());
            $status = $emp['autonomy'] === OfficeStaff::SUGGEST ? 'new' : 'waiting_approval';
            $id = (int) Database::getInstance()->query(
                'INSERT IGNORE INTO office_tasks (employee_key, dedupe_key, title, why, evidence, action_type, action_payload, status, priority, due_at, created_at, updated_at) VALUES (?,?,?,?,?,?,?,?,?,?,?,?)',
                [$key, mb_substr($key . '|agent-req:' . $tool . ':' . date('Y-m-d', OfficeStore::now()), 0, 190), mb_substr($emp['name'] . ' بتطلب: ' . $cat['desc'], 0, 255), 'طلب من وكيل المكتب (' . $cat['risk'] . '). التنفيذ بيعدّي على حدود الخدمة الأصلية.', json_encode(['items' => ['الأداة' => $tool, 'الخطورة' => $cat['risk']]], JSON_UNESCAPED_UNICODE), $action, json_encode($payload), $status, 2, date('Y-m-d H:i:s', OfficeStore::now() + 86400), $now, $now]
            );
            if ($id > 0) {
                OfficeTaskEngine::log($id, null, 'created', 'طلب وكيل: ' . $tool);
            }
            return ['status' => 'pending', 'result' => $id > 0 ? 'اتحوّل لمهمة مستنية موافقتك #' . $id : 'فيه طلب مماثل مستني النهارده'];
        } catch (Throwable $e) {
            return ['status' => 'error', 'result' => mb_substr($e->getMessage(), 0, 200)];
        }
    }

    private static function payloadFor(string $tool, array $a): array
    {
        switch ($tool) {
            case 'request_outreach_batch':
            case 'request_activation_emails':
                return ['limit' => max(1, min(100, (int) ($a['limit'] ?? 25)))];
            case 'request_seo_requeue':
                return ['ids' => array_slice(array_map('intval', (array) ($a['ids'] ?? [])), 0, 20)];
            case 'escalate_ticket':
                return ['ticket_id' => (int) ($a['ticket_id'] ?? 0)];
        }
        return [];
    }

    private static function task(string $emp, string $keyPrefix, string $title, string $why, int $prio, string $by): array
    {
        $title = trim($title);
        if ($title === '' || !OfficeStaff::exists($emp)) {
            return ['status' => 'error', 'result' => 'عنوان فاضي'];
        }
        $now = date('Y-m-d H:i:s', OfficeStore::now());
        $id = (int) Database::getInstance()->query(
            'INSERT IGNORE INTO office_tasks (employee_key, dedupe_key, title, why, evidence, status, priority, due_at, created_at, updated_at) VALUES (?,?,?,?,?,?,?,?,?,?)',
            [$emp, mb_substr($emp . '|' . $keyPrefix . ':' . sha1($title . date('Y-m-d', OfficeStore::now())), 0, 190), mb_substr($title, 0, 255), mb_substr($why, 0, 1000), json_encode(['items' => ['من' => $by]], JSON_UNESCAPED_UNICODE), 'new', max(1, min(3, $prio)), date('Y-m-d H:i:s', OfficeStore::now() + 2 * 86400), $now, $now]
        );
        if ($id > 0) {
            OfficeTaskEngine::log($id, null, 'created', 'من وكيل: ' . $by);
        }
        return ['status' => $id > 0 ? 'ok' : 'error', 'result' => $id > 0 ? 'مهمة #' . $id : 'مهمة مكررة'];
    }
}

class OfficeAgentMemory
{
    public static function add(string $key, string $kind, string $note): bool
    {
        if (!OfficeStore::tableExists('office_agent_notes')) {
            return false;
        }
        Database::getInstance()->query('INSERT INTO office_agent_notes (employee_key, kind, note, created_at) VALUES (?,?,?,?)', [$key, mb_substr($kind, 0, 12), mb_substr($note, 0, 1000), date('Y-m-d H:i:s', OfficeStore::now())]);
        return true;
    }

    /** @return string[] آخر الملاحظات */
    public static function recent(string $key, int $n = 10, ?string $kind = null): array
    {
        $sql = 'SELECT note FROM office_agent_notes WHERE employee_key = ?' . ($kind ? ' AND kind = ?' : '') . ' ORDER BY id DESC LIMIT ' . max(1, min(50, $n));
        return array_reverse(array_column(OfficeStore::rows($sql, $kind ? [$key, $kind] : [$key]), 'note'));
    }

    /** عدد أفعال الوكيل الفعلية النهارده (مش القراءة) */
    public static function actionsToday(string $key): int
    {
        return (int) OfficeStore::value("SELECT COUNT(*) FROM office_agent_audit WHERE employee_key = ? AND status IN ('ok','pending') AND tool LIKE 'request\\_%' AND created_at >= ?", [$key, date('Y-m-d 00:00:00', OfficeStore::now())]);
    }
}

/** أهداف الشهر وتقدّمها من بيانات حقيقية */
class OfficeGoals
{
    public const METRICS = ['new_trials' => 'تجارب جديدة', 'paid_subs' => 'مشتركين مدفوعين جداد', 'mrr' => 'الإيراد الشهري المتكرر (MRR)'];

    public static function set(string $month, string $metric, float $target): bool
    {
        if (!isset(self::METRICS[$metric]) || !preg_match('/^\d{4}-\d{2}$/', $month) || $target < 0 || !OfficeStore::tableExists('office_goals')) {
            return false;
        }
        Database::getInstance()->query('INSERT INTO office_goals (month, metric, target) VALUES (?,?,?) ON DUPLICATE KEY UPDATE target = VALUES(target)', [$month, $metric, $target]);
        return true;
    }

    /** @return array<int,array{metric:string,label:string,target:float,actual:float,pct:?int}> */
    public static function progress(?string $month = null): array
    {
        $month = $month ?: date('Y-m', OfficeStore::now());
        $from = $month . '-01 00:00:00';
        $actual = [
            'new_trials' => (float) OfficeStore::value('SELECT COUNT(*) FROM subscriptions WHERE trial_ends_at IS NOT NULL AND created_at >= ? AND created_at < DATE_ADD(?, INTERVAL 1 MONTH)', [$from, $from]),
            'paid_subs' => (float) OfficeStore::value("SELECT COUNT(*) FROM subscriptions WHERE status = 'active' AND COALESCE(price,0) > 0 AND created_at >= ? AND created_at < DATE_ADD(?, INTERVAL 1 MONTH)", [$from, $from]),
            'mrr' => (float) OfficeStore::value("SELECT COALESCE(SUM(CASE WHEN plan_type = 'yearly' THEN price / 12 ELSE price END),0) FROM subscriptions WHERE status = 'active' AND COALESCE(price,0) > 0"),
        ];
        $out = [];
        foreach (OfficeStore::rows('SELECT metric, target FROM office_goals WHERE month = ?', [$month]) as $g) {
            $t = (float) $g['target'];
            $a = round($actual[$g['metric']] ?? 0.0, 2);
            $out[] = ['metric' => $g['metric'], 'label' => self::METRICS[$g['metric']] ?? $g['metric'], 'target' => $t, 'actual' => $a, 'pct' => $t > 0 ? (int) round($a / $t * 100) : null];
        }
        return $out;
    }
}
