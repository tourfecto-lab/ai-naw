<?php

/**
 * المكتب: الأرضية (كارت لكل موظف)، اجتماع الصباح (ملخص + أقصى 5 قرارات للمالك)، ودرجة الأداء الأسبوعية، وسطر الملخص اليومي لإيميل الأدمن.
 */
class OfficeReport
{
    public const MAX_DECISIONS = 5;
    private const WEIGHT = [1 => 3, 2 => 2, 3 => 1];

    /** @return array<int,array<string,mixed>> */
    public static function floor(): array
    {
        $out = [];
        $day = date('Y-m-d 00:00:00', OfficeStore::now());
        $scores = self::weeklyScores();
        foreach (OfficeStaff::all() as $key => $e) {
            $created = (int) OfficeStore::value('SELECT COUNT(*) FROM office_tasks WHERE employee_key = ? AND created_at >= ?', [$key, $day]);
            $done = (int) OfficeStore::value("SELECT COUNT(*) FROM office_tasks WHERE employee_key = ? AND status = 'done' AND completed_at >= ?", [$key, $day]);
            $open = (int) OfficeStore::value("SELECT COUNT(*) FROM office_tasks WHERE employee_key = ? AND status IN ('new','in_progress','waiting_approval')", [$key]);
            $waiting = (int) OfficeStore::value("SELECT COUNT(*) FROM office_tasks WHERE employee_key = ? AND status = 'waiting_approval'", [$key]);
            $last = OfficeStore::value('SELECT MAX(l.created_at) FROM office_task_log l JOIN office_tasks t ON t.id = l.task_id WHERE t.employee_key = ?', [$key], null);
            $status = !$e['enabled'] ? 'paused' : (OfficeStaff::onDuty($e) ? 'working' : 'off');
            $out[] = $e + [
                'status' => $status,
                'status_label' => ['paused' => 'موقوف', 'working' => 'شغّال', 'off' => 'خارج ساعات الشغل'][$status],
                'autonomy_label' => OfficeStaff::AUTONOMY[$e['autonomy']] ?? $e['autonomy'],
                'today_created' => $created, 'today_done' => $done, 'open' => $open, 'waiting' => $waiting,
                'last_activity' => $last,
                'score' => $scores[$key]['score'] ?? null,
            ];
        }
        return $out;
    }

    /**
     * درجة الأسبوع (آخر 7 أيام) من المهام المنجزة مقابل المتأخر: وزن المهمة حسب أولويتها (عاجل 3، عادي 2، يستنى 1).
     * score = المنجز / (المنجز + المتأخر) × 100، و null لو مفيش ولا مهمة منجزة ولا متأخرة.
     * @return array<string,array{score:?int,done:int,done_weight:int,overdue:int,overdue_weight:int,created:int,dismissed:int,avg_hours:?float}>
     */
    public static function weeklyScores(): array
    {
        $now = OfficeStore::now();
        $since = date('Y-m-d H:i:s', $now - 7 * 86400);
        $nowS = date('Y-m-d H:i:s', $now);
        $res = [];
        foreach (array_keys(OfficeStaff::roster()) as $key) {
            $dw = 0;
            $dn = 0;
            $hrs = [];
            foreach (OfficeStore::rows("SELECT priority, created_at, completed_at FROM office_tasks WHERE employee_key = ? AND status = 'done' AND completed_at >= ?", [$key, $since]) as $r) {
                $dw += self::WEIGHT[(int) $r['priority']] ?? 2;
                $dn++;
                $hrs[] = max(0, (strtotime((string) $r['completed_at']) - strtotime((string) $r['created_at'])) / 3600);
            }
            $ow = 0;
            $on = 0;
            foreach (OfficeStore::rows("SELECT priority FROM office_tasks WHERE employee_key = ? AND status IN ('new','in_progress','waiting_approval') AND due_at IS NOT NULL AND due_at < ?", [$key, $nowS]) as $r) {
                $ow += self::WEIGHT[(int) $r['priority']] ?? 2;
                $on++;
            }
            $res[$key] = [
                'score' => ($dw + $ow) > 0 ? (int) round(100 * $dw / ($dw + $ow)) : null,
                'done' => $dn, 'done_weight' => $dw, 'overdue' => $on, 'overdue_weight' => $ow,
                'created' => (int) OfficeStore::value('SELECT COUNT(*) FROM office_tasks WHERE employee_key = ? AND created_at >= ?', [$key, $since]),
                'dismissed' => (int) OfficeStore::value("SELECT COUNT(*) FROM office_tasks WHERE employee_key = ? AND status = 'dismissed' AND completed_at >= ?", [$key, $since]),
                'avg_hours' => $hrs ? round(array_sum($hrs) / count($hrs), 1) : null,
            ];
        }
        return $res;
    }

    /**
     * اجتماع الصباح: إيه اللي كل موظف عمله آخر 24 ساعة، وإيه اللي محتاج قرارك (أقصى 5).
     * @return array{generated_at:string,employees:array<int,array<string,mixed>>,decisions:array<int,array<string,mixed>>,decisions_total:int,summary:string}
     */
    public static function morning(): array
    {
        $since = date('Y-m-d H:i:s', OfficeStore::now() - 86400);
        $emps = [];
        $createdTotal = 0;
        $doneTotal = 0;
        foreach (OfficeStaff::all() as $key => $e) {
            $created = OfficeStore::rows('SELECT id, title, priority FROM office_tasks WHERE employee_key = ? AND created_at >= ? ORDER BY priority ASC, id DESC LIMIT 3', [$key, $since]);
            $createdN = (int) OfficeStore::value('SELECT COUNT(*) FROM office_tasks WHERE employee_key = ? AND created_at >= ?', [$key, $since]);
            $done = OfficeStore::rows("SELECT id, title, result FROM office_tasks WHERE employee_key = ? AND status = 'done' AND completed_at >= ? ORDER BY completed_at DESC LIMIT 3", [$key, $since]);
            $doneN = (int) OfficeStore::value("SELECT COUNT(*) FROM office_tasks WHERE employee_key = ? AND status = 'done' AND completed_at >= ?", [$key, $since]);
            $auto = (int) OfficeStore::value("SELECT COUNT(*) FROM office_task_log l JOIN office_tasks t ON t.id = l.task_id WHERE t.employee_key = ? AND l.event = 'auto_executed' AND l.created_at >= ?", [$key, $since]);
            $createdTotal += $createdN;
            $doneTotal += $doneN;
            $emps[] = [
                'key' => $key, 'name' => $e['name'], 'title' => $e['title'], 'avatar' => $e['avatar'], 'enabled' => $e['enabled'],
                'created' => $createdN, 'done' => $doneN, 'auto_executed' => $auto,
                'highlights' => array_map(static fn ($r) => ['id' => (int) $r['id'], 'title' => (string) $r['title']], $created),
                'finished' => array_map(static fn ($r) => ['id' => (int) $r['id'], 'title' => (string) $r['title'], 'result' => (string) $r['result']], $done),
            ];
        }
        $decisionRows = OfficeStore::rows(
            "SELECT id FROM office_tasks WHERE status IN ('waiting_approval','new','in_progress') AND (status = 'waiting_approval' OR priority = 1)
              ORDER BY (status = 'waiting_approval') DESC, priority ASC, COALESCE(due_at,'9999-12-31') ASC, id ASC LIMIT 60"
        );
        $decisions = [];
        foreach (array_slice($decisionRows, 0, self::MAX_DECISIONS) as $r) {
            $t = OfficeTaskEngine::get((int) $r['id']);
            if ($t) {
                $emp = OfficeStaff::get((string) $t['employee_key']);
                $decisions[] = [
                    'id' => $t['id'], 'title' => $t['title'], 'why' => $t['why'], 'employee' => $emp ? $emp['name'] : $t['employee_key'],
                    'avatar' => $emp['avatar'] ?? '', 'status' => $t['status'], 'priority' => $t['priority'], 'action_label' => $t['action_label'], 'link' => $t['link'],
                ];
            }
        }
        $total = count($decisionRows);
        return [
            'generated_at' => date('Y-m-d H:i:s', OfficeStore::now()),
            'employees' => $emps,
            'decisions' => $decisions,
            'decisions_total' => $total,
            'summary' => 'آخر 24 ساعة: ' . $createdTotal . ' مهمة جديدة، ' . $doneTotal . ' اتقفلت، و' . $total . ' محتاجة قرارك' . ($total > self::MAX_DECISIONS ? ' (بنعرض أهم ' . self::MAX_DECISIONS . ')' : '') . '.',
        ];
    }

    /** سطر واحد للملخص اليومي (إيميل الأدمن المجمّع). null لو مفيش جديد. */
    public static function digestLine(): ?string
    {
        if (!OfficeStore::available()) {
            return null;
        }
        $m = self::morning();
        $created = array_sum(array_column($m['employees'], 'created'));
        $done = array_sum(array_column($m['employees'], 'done'));
        if ($created === 0 && $done === 0 && $m['decisions_total'] === 0) {
            return null;
        }
        return '🏢 المكتب: ' . $created . ' مهمة جديدة · ' . $done . ' اتقفلت · ' . $m['decisions_total'] . ' محتاجة قرارك';
    }

    /** يضيف السطر لملخص الأدمن الموجود (AdminMailBatcher) مرة واحدة في اليوم (بيتدمج لو اتنادى تاني) */
    public static function pushDigestLine(): bool
    {
        $line = self::digestLine();
        if ($line === null || !class_exists('AdminMailBatcher')) {
            return false;
        }
        return AdminMailBatcher::add('office', 'office-' . date('Y-m-d', OfficeStore::now()), $line, '', ['severity' => 'info', 'link' => '/admin/office']);
    }
}
