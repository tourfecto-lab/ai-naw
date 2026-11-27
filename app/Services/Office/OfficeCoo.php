<?php

/**
 * المكتب - المدير التنفيذي (COO): أهداف الشركة (OKRs) ← مبادرات أسبوعية لكل قسم ← مهام موزّعة على الموظفين حسب المهارة والحمل الحالي.
 * قواعد بس (صفر AI)؛ لو ذكاء المكتب مفعّل بيضيف تحليل نصي للتقرير الشهري عبر OfficeAi (CostGuard) وبيتخطى لو اتمنع.
 * الحوكمة: بيعمل مهام/إسنادات ومقترحات بس. أي إجراء خارجي أو بتكلفة بيفضل في مسار الموافقة، وكل قرار توزيع في office_assignments مع تراجع (undo).
 * قبل تطبيق migration 2026_11_27_000001_office_coo.sql: available() = false وكل حاجة بتتخطى بهدوء.
 */
class OfficeOkr
{
    /** @var array<string,array{label:string,dir:string}> */
    public const METRICS = [
        'new_trials' => ['label' => 'تجارب جديدة', 'dir' => 'up'],
        'paid_subs' => ['label' => 'مشتركين مدفوعين جداد', 'dir' => 'up'],
        'mrr' => ['label' => 'الإيراد الشهري المتكرر (MRR)', 'dir' => 'up'],
        'activation_rate' => ['label' => 'نسبة تفعيل العملاء الجداد %', 'dir' => 'up'],
        'churn' => ['label' => 'إلغاءات الاشتراكات', 'dir' => 'down'],
        'support_sla' => ['label' => 'تذاكر الدعم المتردّ عليها في 24 ساعة %', 'dir' => 'up'],
        'seo_score' => ['label' => 'درجة جودة السيو', 'dir' => 'up'],
        'cost_cap' => ['label' => 'تكلفة ذكاء المكتب ($)', 'dir' => 'down'],
    ];

    public static function available(): bool
    {
        return OfficeStore::available() && OfficeStore::tableExists('office_okrs') && OfficeStore::tableExists('office_initiatives')
            && OfficeStore::tableExists('office_assignments') && OfficeStore::tableExists('office_risks') && OfficeStore::tableExists('office_coo_reports');
    }

    public static function period(?int $ts = null): string
    {
        return date('Y-m', $ts ?? OfficeStore::now());
    }

    /** @return array{0:int,1:int} بداية ونهاية الفترة (month 'YYYY-MM' أو quarter 'YYYY-Qn') */
    public static function range(string $period): array
    {
        if (preg_match('/^(\d{4})-Q([1-4])$/', $period, $m)) {
            $from = strtotime($m[1] . '-' . sprintf('%02d', ($m[2] - 1) * 3 + 1) . '-01 00:00:00');
            return [$from, strtotime('+3 months', $from)];
        }
        $from = strtotime($period . '-01 00:00:00') ?: strtotime(date('Y-m-01 00:00:00', OfficeStore::now()));
        return [$from, strtotime('+1 month', $from)];
    }

    public static function validPeriod(string $p): bool
    {
        return (bool) preg_match('/^\d{4}-(0[1-9]|1[0-2])$|^\d{4}-Q[1-4]$/', $p);
    }

    public static function actual(string $metric, string $period): float
    {
        [$f, $t] = self::range($period);
        $from = date('Y-m-d H:i:s', $f);
        $to = date('Y-m-d H:i:s', $t);
        switch ($metric) {
            case 'new_trials':
                return (float) OfficeStore::value('SELECT COUNT(*) FROM subscriptions WHERE trial_ends_at IS NOT NULL AND created_at >= ? AND created_at < ?', [$from, $to]);
            case 'paid_subs':
                return (float) OfficeStore::value("SELECT COUNT(*) FROM subscriptions WHERE status = 'active' AND COALESCE(price,0) > 0 AND created_at >= ? AND created_at < ?", [$from, $to]);
            case 'mrr':
                return round((float) OfficeStore::value("SELECT COALESCE(SUM(CASE WHEN plan_type = 'yearly' THEN price / 12 ELSE price END),0) FROM subscriptions WHERE status = 'active' AND COALESCE(price,0) > 0"), 2);
            case 'activation_rate':
                $n = (int) OfficeStore::value("SELECT COUNT(*) FROM users WHERE role NOT IN ('admin','super_admin') AND deleted_at IS NULL AND created_at >= ? AND created_at < ?", [$from, $to]);
                $a = (int) OfficeStore::value("SELECT COUNT(*) FROM users u WHERE u.role NOT IN ('admin','super_admin') AND u.deleted_at IS NULL AND u.created_at >= ? AND u.created_at < ? AND EXISTS (SELECT 1 FROM websites w WHERE w.user_id = u.id)", [$from, $to]);
                return $n > 0 ? round(100 * $a / $n, 1) : 0.0;
            case 'churn':
                return (float) OfficeStore::value("SELECT COUNT(*) FROM subscriptions WHERE status = 'cancelled' AND cancelled_at >= ? AND cancelled_at < ?", [$from, $to]);
            case 'support_sla':
                $n = (int) OfficeStore::value('SELECT COUNT(*) FROM support_tickets WHERE created_at >= ? AND created_at < ?', [$from, $to]);
                $late = (int) OfficeStore::value("SELECT COUNT(*) FROM support_tickets WHERE created_at >= ? AND created_at < ? AND status = 'open' AND last_reply_by = 'customer' AND last_activity_at < ?", [$from, $to, date('Y-m-d H:i:s', OfficeStore::now() - 86400)]);
                return $n > 0 ? round(100 * ($n - $late) / $n, 1) : 100.0;
            case 'seo_score':
                return (float) OfficeStore::value("SELECT COALESCE(score,0) FROM office_qa_runs WHERE service = 'seo' ORDER BY id DESC LIMIT 1");
            case 'cost_cap':
                return round(OfficeCost::spendMonth(), 2);
        }
        return 0.0;
    }

    public static function set(string $period, string $metric, float $target, string $source = 'owner'): bool
    {
        if (!self::available() || !isset(self::METRICS[$metric]) || !self::validPeriod($period) || $target < 0 || !is_finite($target)) {
            return false;
        }
        Database::getInstance()->query(
            'INSERT INTO office_okrs (period, metric, target, source, status, created_at, updated_at) VALUES (?,?,?,?,?,NOW(),NOW()) ON DUPLICATE KEY UPDATE target = VALUES(target), source = VALUES(source), status = \'active\', updated_at = NOW()',
            [$period, $metric, round($target, 2), $source === 'coo' ? 'coo' : 'owner', 'active']
        );
        return true;
    }

    /** @return array<int,array{metric:string,label:string,target:float,reason:string}> أهداف مقترحة من المدير التنفيذي بناءً على الفترة اللي فاتت */
    public static function suggest(string $period): array
    {
        [$f] = self::range($period);
        $prev = preg_match('/Q/', $period) ? date('Y', $f - 86400) . '-Q' . (int) ceil(date('n', $f - 86400) / 3) : self::period($f - 86400);
        $out = [];
        $fixed = ['activation_rate' => 60.0, 'support_sla' => 90.0, 'seo_score' => 80.0];
        foreach (self::METRICS as $m => $info) {
            $base = self::actual($m, $prev);
            if (isset($fixed[$m])) {
                $t = max($fixed[$m], min(100.0, round($base * 1.1, 1)));
                $why = 'هدف معياري ' . $fixed[$m] . ' أو +10% عن الفترة اللي فاتت (' . $base . ')';
            } elseif ($m === 'cost_cap') {
                $t = (float) CostGuard::budget(OfficeCost::PROVIDER);
                $why = 'سقف ميزانية ذكاء المكتب الشهرية';
            } elseif ($info['dir'] === 'down') {
                $t = $base > 0 ? max(0.0, floor($base * 0.9)) : 0.0;
                $why = 'تقليل 10% عن الفترة اللي فاتت (' . $base . ')';
            } else {
                $t = max(1.0, ceil($base * 1.2));
                $why = 'زيادة 20% عن الفترة اللي فاتت (' . $base . ')';
            }
            $out[] = ['metric' => $m, 'label' => $info['label'], 'target' => $t, 'reason' => $why];
        }
        return $out;
    }

    /** يقبل المقترحات للأهداف اللي المالك ما حدّدهاش. @return int عدد الأهداف الجديدة */
    public static function acceptSuggestions(string $period): int
    {
        $have = array_column(OfficeStore::rows('SELECT metric FROM office_okrs WHERE period = ?', [$period]), 'metric');
        $n = 0;
        foreach (self::suggest($period) as $s) {
            if (!in_array($s['metric'], $have, true) && self::set($period, $s['metric'], $s['target'], 'coo')) {
                $n++;
            }
        }
        return $n;
    }

    /** @return float نسبة الوقت اللي عدّى من الفترة (0-1) */
    public static function elapsed(string $period): float
    {
        [$f, $t] = self::range($period);
        return max(0.0, min(1.0, (OfficeStore::now() - $f) / max(1, $t - $f)));
    }

    /** @return array<int,array<string,mixed>> */
    public static function progress(?string $period = null): array
    {
        $period = $period ?: self::period();
        $el = self::elapsed($period);
        $out = [];
        foreach (OfficeStore::rows('SELECT id, metric, target, source FROM office_okrs WHERE period = ? AND status = \'active\' ORDER BY id', [$period]) as $o) {
            $info = self::METRICS[$o['metric']] ?? null;
            if (!$info) {
                continue;
            }
            $t = (float) $o['target'];
            $a = self::actual($o['metric'], $period);
            $down = $info['dir'] === 'down';
            $pct = $t > 0 ? (int) round($a / $t * 100) : ($down ? 0 : null);
            $onTrack = $down ? ($a <= $t * max($el, 0.1)) : ($t <= 0 || $a >= $t * $el * 0.9);
            $met = $down ? ($a <= $t) : ($t > 0 && $a >= $t);
            $out[] = ['id' => (int) $o['id'], 'period' => $period, 'metric' => $o['metric'], 'label' => $info['label'], 'dir' => $info['dir'], 'target' => $t, 'actual' => $a,
                'pct' => $pct, 'elapsed_pct' => (int) round($el * 100), 'on_track' => $onTrack, 'met' => $met, 'gap' => round($down ? $t - $a : $t - $a, 2), 'source' => $o['source']];
        }
        return $out;
    }
}

class OfficeCoo
{
    public const OVERLOAD = 15;
    public const MAX_PER_DAY = 2;
    public const MAX_REASSIGN = 3;

    /** المهارات: اللي بيحدد مين يستلم أنهي مبادرة */
    public const SKILLS = [
        'growth_head' => ['growth', 'plan', 'sales'], 'sales' => ['sales', 'growth'], 'seo' => ['seo', 'content'], 'content' => ['content', 'seo'], 'social' => ['social', 'content'],
        'conversion' => ['conversion', 'activation', 'growth'], 'mailer' => ['email', 'growth'], 'crm' => ['sales', 'followup'], 'success' => ['activation', 'churn', 'success'],
        'support' => ['support', 'sla'], 'help' => ['support', 'sla'], 'chat' => ['support', 'sla'], 'accountant' => ['finance', 'cost', 'churn'], 'billing' => ['finance', 'churn'],
        'perf' => ['cost', 'reliability'], 'engineer' => ['reliability'], 'qa_lead' => ['quality', 'seo'], 'analyst' => ['analytics'], 'infra' => ['reliability', 'cost'], 'reputation' => ['reputation', 'churn'],
    ];

    /** قوالب المبادرات لكل هدف: [skill, preferred employee, title, impact 1-5, effort 1-5] */
    public const PLAYBOOK = [
        'new_trials' => [['growth', 'growth_head', 'اعتمد دفعة تواصل أسبوعية ضمن الحدود والبوابة القانونية', 5, 2], ['sales', 'sales', 'تابع الشركات اللي فتحت التقرير وحوّلها لتجربة', 4, 2], ['seo', 'seo', 'انشر محتوى سيو بكلمات بتجيب تجارب', 3, 3], ['social', 'social', 'جهّز منشورات الأسبوع (قراءة فقط، من غير ربط)', 2, 2]],
        'paid_subs' => [['activation', 'success', 'كلّم التجارب اللي بتخلص خلال يومين وحوّلها لاشتراك', 5, 2], ['conversion', 'conversion', 'تابع التسجيلات والدفعات المتروكة', 4, 2], ['finance', 'billing', 'راجع الاشتراكات المتأخرة في الدفع قبل ما تتوقف', 3, 2]],
        'mrr' => [['growth', 'growth_head', 'ركّز على الباقات الأعلى في التواصل والتجارب', 4, 3], ['churn', 'success', 'راجع العملاء الدافعين الساكتين', 4, 2], ['finance', 'accountant', 'راجع الفواتير المعلقة والفاشلة', 3, 2]],
        'activation_rate' => [['activation', 'success', 'ابعت إيميلات التفعيل المستحقة وتابع اللي ماضافوش موقع', 5, 2], ['support', 'support', 'كلّم العملاء الجداد اللي اتعطلوا في الإعداد', 3, 2]],
        'churn' => [['churn', 'success', 'كلّم العملاء الدافعين اللي بطلوا يدخلوا', 5, 2], ['support', 'support', 'خلّص التذاكر المفتوحة للعملاء الدافعين', 3, 2], ['reputation', 'reputation', 'ردّ على التقييمات السلبية', 2, 2]],
        'support_sla' => [['support', 'support', 'ردّ على التذاكر الأقدم من 24 ساعة', 5, 2], ['sla', 'help', 'حوّل الأسئلة المتكررة لمقالات مساعدة', 3, 3]],
        'seo_score' => [['seo', 'seo', 'أعد توليد المقالات الفاشلة وانشر المولّد', 4, 3], ['quality', 'qa_lead', 'اشتغل على بنود جودة السيو الفاشلة', 4, 3], ['content', 'content', 'راجع مسودات المدونة', 2, 2]],
        'cost_cap' => [['cost', 'accountant', 'راجع تكلفة ذكاء المكتب والمزوّدين', 4, 2], ['reliability', 'perf', 'قلّل المهام الخلفية الفاشلة اللي بتصرف من غير نتيجة', 2, 3]],
    ];

    /** مجال كل هدف: الأقسام اللي بتتحاسب عليه (للمراجعة الأسبوعية) */
    public const METRIC_DEPTS = ['new_trials' => ['growth'], 'paid_subs' => ['growth', 'service', 'finance'], 'mrr' => ['growth', 'finance'], 'activation_rate' => ['service'], 'churn' => ['service', 'product'], 'support_sla' => ['service'], 'seo_score' => ['growth', 'qa'], 'cost_cap' => ['finance', 'eng']];

    public static function available(): bool
    {
        return OfficeOkr::available();
    }

    // ------------------------------------------------------------------ التوزيع حسب المهارة والحمل

    /** @return array<string,array{open:int,state:string}> */
    public static function load(): array
    {
        $o = [];
        foreach (OfficeHrManager::workload() as $w) {
            $o[$w['key']] = ['open' => $w['open'], 'state' => $w['state']];
        }
        return $o;
    }

    public static function cooToday(string $emp): int
    {
        return (int) OfficeStore::value("SELECT COUNT(*) FROM office_assignments WHERE kind = 'assign' AND undone = 0 AND to_employee = ? AND created_at >= ?", [$emp, date('Y-m-d 00:00:00', OfficeStore::now())]);
    }

    /**
     * أنسب موظف لمهارة: مفعّل (مش في إجازة) ومش مضغوط ومامعدّيش حد اليوم، والأقل حملًا أولًا، مع أفضلية بسيطة للمفضّل.
     * @param string[] $exclude
     * @return array{key:string,score:float,rationale:string}|null
     */
    public static function assignee(string $skill, string $preferred = '', array $exclude = [], ?array $load = null): ?array
    {
        $load = $load ?? self::load();
        $cands = [];
        foreach (OfficeStaff::all() as $k => $e) {
            if (!$e['enabled'] || in_array($k, $exclude, true) || !in_array($skill, self::SKILLS[$k] ?? [], true)) {
                continue;
            }
            $open = (int) ($load[$k]['open'] ?? 0);
            if ($open >= self::OVERLOAD || self::cooToday($k) >= self::MAX_PER_DAY) {
                continue;
            }
            $score = 100 - $open * 5 - self::cooToday($k) * 10 + ($k === $preferred ? 6 : 0) + (OfficeStaff::onDuty($e) ? 3 : 0);
            $cands[$k] = [$score, $open, $e];
        }
        if (!$cands) {
            return null;
        }
        uasort($cands, static fn ($a, $b) => $b[0] <=> $a[0]);
        $key = (string) array_key_first($cands);
        [$score, $open, $e] = $cands[$key];
        $others = array_slice(array_keys($cands), 1, 3);
        $why = 'اتعيّنت لـ ' . $e['name'] . ' (' . $e['title'] . ') لأن تخصصه "' . $skill . '"، وحمله ' . $open . ' من ' . self::OVERLOAD . ' مهمة'
            . ($key === $preferred ? ' وهو صاحب الاختصاص الأساسي' : '')
            . ($others ? '، وده أقل حمل بين المرشحين (' . implode('، ', array_map(static fn ($k) => OfficeStaff::get($k)['name'] . ' ' . ($load[$k]['open'] ?? 0), $others)) . ')' : ' (المرشح الوحيد المتاح)') . '.';
        return ['key' => $key, 'score' => (float) $score, 'rationale' => $why];
    }

    /** أولوية = الأثر × الإلحاح ÷ المجهود، وبتتضاعف 1.5 للتركيز اللي طلبه المالك */
    public static function priorityScore(int $impact, float $urgency, int $effort, bool $focus): float
    {
        return round($impact * $urgency / max(1, $effort) * ($focus ? 1.5 : 1.0), 2);
    }

    public static function priorityOf(float $score): int
    {
        return $score >= 6 ? 1 : ($score >= 3 ? 2 : 3);
    }

    /** @return string[] */
    public static function focusMetrics(): array
    {
        $o = [];
        foreach (OfficeAgentMemory::recent('coo', 20, 'policy') as $p) {
            if (preg_match('/^focus:([a-z_]+)(:off)?$/', $p, $m)) {
                if (!empty($m[2])) {
                    unset($o[$m[1]]);
                } else {
                    $o[$m[1]] = true;
                }
            }
        }
        return array_keys($o);
    }

    public static function setFocus(string $metric, bool $on): bool
    {
        return isset(OfficeOkr::METRICS[$metric]) && OfficeAgentMemory::add('coo', 'policy', 'focus:' . $metric . ($on ? '' : ':off'));
    }

    private static function logAssignment(?int $taskId, string $kind, ?string $from, ?string $to, float $score, string $why): int
    {
        return (int) Database::getInstance()->query(
            'INSERT INTO office_assignments (task_id, kind, from_employee, to_employee, score, rationale, created_at) VALUES (?,?,?,?,?,?,?)',
            [$taskId, $kind, $from, $to, $score, mb_substr($why, 0, 1500), date('Y-m-d H:i:s', OfficeStore::now())]
        );
    }

    // ------------------------------------------------------------------ دورة المدير التنفيذي

    /** @return array<string,mixed> */
    public static function cycle(?string $period = null): array
    {
        $out = ['available' => self::available(), 'initiatives' => 0, 'tasks' => 0, 'deferred' => 0, 'deduped' => 0, 'escalated' => 0, 'reassigned' => 0, 'risks' => 0, 'reports' => []];
        if (!$out['available']) {
            return $out;
        }
        $period = $period ?: OfficeOkr::period();
        $week = date('o-\WW', OfficeStore::now());
        $load = self::load();
        $focus = self::focusMetrics();
        foreach (OfficeOkr::progress($period) as $okr) {
            if ($okr['met']) {
                continue;
            }
            $behind = max(0.0, $okr['elapsed_pct'] - ($okr['pct'] ?? 0)) / 25;
            $urgency = max(1.0, min(5.0, 1 + $behind + ($okr['on_track'] ? 0 : 1)));
            foreach (self::PLAYBOOK[$okr['metric']] ?? [] as $tpl) {
                [$skill, $pref, $title, $impact, $effort] = $tpl;
                $sig = mb_substr($okr['id'] . ':' . $week . ':' . $skill . ':' . md5($title), 0, 190);
                $row = OfficeStore::one('SELECT id, task_id, status FROM office_initiatives WHERE signature = ?', [$sig]);
                if ($row && ($row['task_id'] || $row['status'] === 'canceled')) {
                    continue;
                }
                $score = self::priorityScore($impact, $urgency, $effort, in_array($okr['metric'], $focus, true));
                $a = self::assignee($skill, $pref, [], $load);
                $emp = $a ? OfficeStaff::get($a['key']) : null;
                $due = date('Y-m-d', strtotime('sunday this week', OfficeStore::now()));
                $why = $a ? $a['rationale'] : 'مؤجّلة: كل المرشحين للمهارة "' . $skill . '" مضغوطين أو وصلوا حد اليوم.';
                $impactTxt = 'يقرّب هدف "' . $okr['label'] . '" (الفجوة ' . $okr['gap'] . ')، أثر ' . $impact . '/5 ومجهود ' . $effort . '/5';
                if (!$row) {
                    Database::getInstance()->query(
                        'INSERT IGNORE INTO office_initiatives (okr_id, dept, owner_employee, title, expected_impact, due_date, week, score, priority, rationale, status, signature, created_at, updated_at) VALUES (?,?,?,?,?,?,?,?,?,?,?,?,NOW(),NOW())',
                        [$okr['id'], $emp['dept'] ?? 'mgmt', $a['key'] ?? $pref, mb_substr($title, 0, 255), mb_substr($impactTxt, 0, 255), $due, $week, $score, self::priorityOf($score), $why, 'planned', $sig]
                    );
                    $out['initiatives']++;
                    $row = OfficeStore::one('SELECT id, task_id, status FROM office_initiatives WHERE signature = ?', [$sig]);
                }
                if (!$a || !$row) {
                    $out['deferred']++;
                    continue;
                }
                $tid = self::createTask($a['key'], 'مبادرة: ' . $title, 'هدف "' . $okr['label'] . '": ' . $okr['actual'] . ' من ' . $okr['target'] . '. ليه الشغل ده لـ ' . $emp['name'] . '؟ ' . $a['rationale'], self::priorityOf($score), $due . ' 23:59:59', 'init:' . $row['id'], ['الهدف' => $okr['label'], 'الأولوية (أثر×إلحاح÷مجهود)' => $score, 'ليه لفلان' => $a['rationale']]);
                if ($tid > 0) {
                    Database::getInstance()->query("UPDATE office_initiatives SET task_id = ?, owner_employee = ?, dept = ?, score = ?, priority = ?, rationale = ?, status = 'active', updated_at = NOW() WHERE id = ?", [$tid, $a['key'], $emp['dept'], $score, self::priorityOf($score), $a['rationale'], $row['id']]);
                    self::logAssignment($tid, 'assign', null, $a['key'], $score, $a['rationale']);
                    OfficeTaskEngine::log($tid, null, 'created', 'المدير التنفيذي: ' . $a['rationale']);
                    $load[$a['key']]['open'] = ($load[$a['key']]['open'] ?? 0) + 1;
                    $out['tasks']++;
                }
            }
        }
        $out['deduped'] = self::resolveDuplicates();
        $esc = self::escalate($load);
        $out['escalated'] = $esc['escalated'];
        $out['reassigned'] = $esc['reassigned'];
        $out['risks'] = OfficeRisks::refresh($period);
        $out['reports'] = OfficeCooReports::ensure();
        OfficeDashboard::forget();
        return $out;
    }

    /** @param array<string,mixed> $ev */
    private static function createTask(string $emp, string $title, string $why, int $prio, string $due, string $key, array $ev): int
    {
        $now = date('Y-m-d H:i:s', OfficeStore::now());
        return (int) Database::getInstance()->query(
            'INSERT IGNORE INTO office_tasks (employee_key, dedupe_key, title, why, evidence, status, priority, due_at, link, created_at, updated_at) VALUES (?,?,?,?,?,?,?,?,?,?,?)',
            [$emp, mb_substr('coo|' . $emp . '|' . $key, 0, 190), mb_substr($title, 0, 255), mb_substr($why, 0, 1500), json_encode(['items' => $ev], JSON_UNESCAPED_UNICODE), 'new', max(1, min(3, $prio)), $due, '/admin/office#plan', $now, $now]
        );
    }

    /** مهام مفتوحة بنفس العنوان عند أكتر من موظف: يتساب الأقل حملًا. وتعارض موافقات نفس الإجراء: تفضل الأعلى أولوية. @return int */
    public static function resolveDuplicates(): int
    {
        $n = 0;
        $load = self::load();
        $groups = [];
        foreach (OfficeStore::rows("SELECT id, employee_key, title, status, priority, action_type FROM office_tasks WHERE status IN ('new','in_progress','waiting_approval') ORDER BY id") as $t) {
            $k = mb_substr(OfficeText::normalize((string) $t['title']), 0, 70);
            $groups['t:' . $k][] = $t;
            if ($t['status'] === 'waiting_approval' && $t['action_type']) {
                $groups['a:' . $t['action_type']][] = $t;
            }
        }
        $gone = [];
        foreach ($groups as $g => $list) {
            $list = array_values(array_filter($list, static fn ($t) => !isset($gone[$t['id']])));
            if (count($list) < 2 || count(array_unique(array_column($list, 'employee_key'))) < 2) {
                continue;
            }
            usort($list, static function ($a, $b) use ($load, $g) {
                return $g[0] === 'a' ? [$a['priority'], $load[$a['employee_key']]['open'] ?? 0, $a['id']] <=> [$b['priority'], $load[$b['employee_key']]['open'] ?? 0, $b['id']]
                    : [($a['status'] === 'in_progress' ? 0 : 1), $load[$a['employee_key']]['open'] ?? 0, $a['id']] <=> [($b['status'] === 'in_progress' ? 0 : 1), $load[$b['employee_key']]['open'] ?? 0, $b['id']];
            });
            $keep = array_shift($list);
            foreach ($list as $t) {
                if ($t['employee_key'] === $keep['employee_key']) {
                    continue;
                }
                $why = ($g[0] === 'a' ? 'تعارض: أكتر من موظف طالب موافقة على نفس الإجراء' : 'تكرار: نفس المهمة عند أكتر من موظف') . '. فضلت مهمة #' . $keep['id'] . ' (' . OfficeStaff::get($keep['employee_key'])['name'] . ') لأن حمله أقل/أولويتها أعلى.';
                Database::getInstance()->query("UPDATE office_tasks SET status = 'dismissed', result = ?, updated_at = NOW(), completed_at = NOW() WHERE id = ?", [mb_substr('المدير التنفيذي: ' . $why, 0, 1000), $t['id']]);
                OfficeTaskEngine::log((int) $t['id'], null, 'dedupe', $why);
                self::logAssignment((int) $t['id'], 'dedupe', $t['employee_key'], $keep['employee_key'], (float) $t['priority'], $why);
                $gone[$t['id']] = true;
                $n++;
            }
        }
        return $n;
    }

    /** تصعيد المتأخر والمتعطّل، وإعادة إسناد المتأخر من موظف مضغوط/في إجازة. @return array{escalated:int,reassigned:int} */
    public static function escalate(array $load): array
    {
        $res = ['escalated' => 0, 'reassigned' => 0];
        $now = OfficeStore::now();
        $late = OfficeStore::rows("SELECT id, employee_key, priority, status, title, dedupe_key, due_at, updated_at FROM office_tasks WHERE status IN ('new','in_progress') AND ((due_at IS NOT NULL AND due_at < ?) OR (status = 'in_progress' AND updated_at < ?)) ORDER BY due_at LIMIT 60", [date('Y-m-d H:i:s', $now - 86400), date('Y-m-d H:i:s', $now - 5 * 86400)]);
        foreach ($late as $t) {
            $emp = OfficeStaff::get($t['employee_key']);
            $overdueH = $t['due_at'] ? ($now - strtotime((string) $t['due_at'])) / 3600 : 0;
            $blocked = $t['status'] === 'in_progress' && strtotime((string) $t['updated_at']) < $now - 5 * 86400;
            if ((int) $t['priority'] > 1) {
                $why = $blocked ? 'متعطّلة من 5 أيام من غير تحديث' : 'متأخرة عن مهلتها بـ ' . round($overdueH) . ' ساعة';
                Database::getInstance()->query('UPDATE office_tasks SET priority = 1, updated_at = NOW() WHERE id = ?', [$t['id']]);
                OfficeTaskEngine::log((int) $t['id'], null, 'escalated', 'المدير التنفيذي رفع الأولوية: ' . $why);
                self::logAssignment((int) $t['id'], 'escalate', $t['employee_key'], null, (float) $t['priority'], $why);
                $res['escalated']++;
            }
            $ownerBad = !$emp || !$emp['enabled'] || (($load[$t['employee_key']]['open'] ?? 0) >= self::OVERLOAD);
            if ($res['reassigned'] < self::MAX_REASSIGN && $t['status'] === 'new' && strpos((string) $t['dedupe_key'], 'coo|') === 0 && $overdueH >= 48 && $ownerBad) {
                $skill = (self::SKILLS[$t['employee_key']][0] ?? '');
                $alt = $skill !== '' ? self::assignee($skill, '', [$t['employee_key']], $load) : null;
                if ($alt) {
                    Database::getInstance()->query("UPDATE office_tasks SET employee_key = ?, dedupe_key = CONCAT('moved|', id, '|', ?), updated_at = NOW() WHERE id = ?", [$alt['key'], date('YmdHis', $now), $t['id']]);
                    OfficeTaskEngine::log((int) $t['id'], null, 'reassigned', 'من ' . $t['employee_key'] . ' إلى ' . $alt['key'] . ': ' . $alt['rationale']);
                    self::logAssignment((int) $t['id'], 'reassign', $t['employee_key'], $alt['key'], $alt['score'], 'الموظف الأصلي ' . ($emp && $emp['enabled'] ? 'مضغوط' : 'في إجازة') . '. ' . $alt['rationale']);
                    $res['reassigned']++;
                }
            }
        }
        return $res;
    }

    /** تراجع عن قرار توزيع (assign/reassign/dedupe/escalate). @return array{ok:bool,message:string} */
    public static function undo(int $id, int $actorId): array
    {
        $a = OfficeStore::one('SELECT * FROM office_assignments WHERE id = ?', [$id]);
        if (!$a || (int) $a['undone'] === 1) {
            return ['ok' => false, 'message' => 'القرار مش موجود أو اتراجع عنه قبل كده'];
        }
        $tid = (int) $a['task_id'];
        $db = Database::getInstance();
        switch ($a['kind']) {
            case 'assign':
                $db->query("UPDATE office_tasks SET status = 'dismissed', result = 'اتلغت بقرار المالك (تراجع عن توزيع المدير التنفيذي)', completed_at = NOW(), updated_at = NOW() WHERE id = ? AND status IN ('new','in_progress')", [$tid]);
                $db->query("UPDATE office_initiatives SET status = 'canceled', updated_at = NOW() WHERE task_id = ?", [$tid]);
                break;
            case 'reassign':
                $db->query("UPDATE office_tasks SET employee_key = ?, dedupe_key = CONCAT('undone|', id, '|', ?), updated_at = NOW() WHERE id = ?", [$a['from_employee'], date('YmdHis', OfficeStore::now()), $tid]);
                break;
            case 'dedupe':
                $db->query("UPDATE office_tasks SET status = 'new', result = NULL, completed_at = NULL, updated_at = NOW() WHERE id = ? AND status = 'dismissed'", [$tid]);
                break;
            case 'escalate':
                $db->query('UPDATE office_tasks SET priority = ?, updated_at = NOW() WHERE id = ?', [max(1, min(3, (int) $a['score'])), $tid]);
                break;
            default:
                return ['ok' => false, 'message' => 'نوع قرار غير معروف'];
        }
        $db->query('UPDATE office_assignments SET undone = 1 WHERE id = ?', [$id]);
        OfficeTaskEngine::log($tid, $actorId, 'undo', 'المالك تراجع عن قرار المدير التنفيذي: ' . $a['kind']);
        OfficeDashboard::forget();
        return ['ok' => true, 'message' => 'تم التراجع'];
    }

    // ------------------------------------------------------------------ أفضل 5 حاجات الشركة تعملها

    /** @return array<int,array{title:string,roi:float,why:string,owner:?string}> */
    public static function top5(?string $period = null): array
    {
        $out = [];
        $focus = self::focusMetrics();
        foreach (OfficeOkr::progress($period) as $okr) {
            if ($okr['met']) {
                continue;
            }
            $gapRatio = $okr['target'] > 0 ? min(1.5, abs($okr['gap']) / $okr['target']) : 0.5;
            foreach (self::PLAYBOOK[$okr['metric']] ?? [] as [$skill, $pref, $title, $impact, $effort]) {
                $roi = round($impact * (0.5 + $gapRatio) / max(1, $effort) * (in_array($okr['metric'], $focus, true) ? 1.5 : 1.0), 2);
                $out[] = ['title' => $title, 'roi' => $roi, 'owner' => $pref, 'why' => 'هدف "' . $okr['label'] . '": ' . $okr['actual'] . ' من ' . $okr['target'] . '، أثر ' . $impact . '/5 ومجهود ' . $effort . '/5'];
            }
        }
        usort($out, static fn ($a, $b) => $b['roi'] <=> $a['roi']);
        return array_slice($out, 0, 5);
    }

    /** @return array<string,mixed> حالة تبويب «خطة الشركة» */
    public static function planState(?string $period = null): array
    {
        $period = $period && OfficeOkr::validPeriod($period) ? $period : OfficeOkr::period();
        if (!self::available()) {
            return ['available' => false];
        }
        $inits = OfficeStore::rows('SELECT i.*, t.status AS task_status FROM office_initiatives i LEFT JOIN office_tasks t ON t.id = i.task_id WHERE i.week = ? ORDER BY i.priority, i.score DESC LIMIT 120', [date('o-\WW', OfficeStore::now())]);
        $byDept = [];
        foreach ($inits as $i) {
            $e = OfficeStaff::get((string) $i['owner_employee']);
            $i['owner_name'] = $e['name'] ?? $i['owner_employee'];
            $i['dept_label'] = OfficeStaff::DEPTS[$i['dept']] ?? $i['dept'];
            $i['progress'] = $i['task_status'] === 'done' ? 100 : ($i['task_status'] === 'in_progress' ? 50 : 0);
            $byDept[$i['dept_label']][] = $i;
        }
        $reports = [];
        foreach (OfficeStore::rows('SELECT kind, period, body, created_at FROM office_coo_reports ORDER BY id DESC LIMIT 12') as $r) {
            if (!isset($reports[$r['kind']])) {
                $reports[$r['kind']] = $r;
            }
        }
        return [
            'available' => true, 'period' => $period, 'okrs' => OfficeOkr::progress($period), 'suggestions' => OfficeOkr::suggest($period), 'metrics' => OfficeOkr::METRICS,
            'initiatives' => $byDept, 'risks' => OfficeStore::rows("SELECT id, area, title, level, evidence, updated_at FROM office_risks WHERE status = 'open' ORDER BY FIELD(level,'high','medium','low'), id DESC LIMIT 30"),
            'top5' => self::top5($period), 'reports' => $reports, 'focus' => self::focusMetrics(),
            'decisions' => OfficeStore::rows('SELECT a.id, a.task_id, a.kind, a.from_employee, a.to_employee, a.rationale, a.undone, a.created_at, t.title FROM office_assignments a LEFT JOIN office_tasks t ON t.id = a.task_id ORDER BY a.id DESC LIMIT 30'),
        ];
    }
}

/** سجل المخاطر (إيراد، استقرار، أمان، تكلفة، امتثال): بيتحدّث من إشارات حقيقية، وبيتقفل لوحده لما الإشارة تروح. */
class OfficeRisks
{
    /** @return int عدد المخاطر المفتوحة بعد التحديث */
    public static function refresh(string $period): int
    {
        if (!OfficeOkr::available()) {
            return 0;
        }
        $found = [];
        foreach (OfficeOkr::progress($period) as $o) {
            if (in_array($o['metric'], ['paid_subs', 'mrr', 'new_trials'], true) && !$o['met'] && !$o['on_track'] && $o['elapsed_pct'] >= 30) {
                $found['auto:revenue:' . $o['metric']] = ['revenue', 'الإيراد: "' . $o['label'] . '" متأخر (' . $o['actual'] . ' من ' . $o['target'] . ' بعد ' . $o['elapsed_pct'] . '% من الفترة)', 'high', ''];
            }
        }
        $pd = (int) OfficeStore::value("SELECT COUNT(*) FROM subscriptions WHERE status = 'past_due'");
        if ($pd >= 3) {
            $found['auto:revenue:pastdue'] = ['revenue', $pd . ' اشتراك متأخر في الدفع', 'medium', ''];
        }
        $dev = (int) OfficeStore::value("SELECT COUNT(*) FROM office_dev_tickets WHERE status IN ('new','triaged','in_progress','in_review') AND severity IN ('critical','high')");
        if ($dev > 0) {
            $found['auto:reliability:dev'] = ['reliability', $dev . ' تذكرة هندسة عالية الخطورة مفتوحة', $dev >= 3 ? 'high' : 'medium', ''];
        }
        try {
            $no2fa = class_exists('AdminRoleReview') ? count(AdminRoleReview::without2fa()) : 0;
        } catch (Throwable $e) {
            $no2fa = 0;
        }
        if ($no2fa > 0) {
            $found['auto:security:2fa'] = ['security', $no2fa . ' حساب أدمن من غير تحقق بخطوتين', 'high', ''];
        }
        $b = (float) CostGuard::budget(OfficeCost::PROVIDER);
        $sp = OfficeCost::spendMonth();
        if ($b > 0 && $sp >= $b * 0.8) {
            $found['auto:cost:ai'] = ['cost', 'تكلفة ذكاء المكتب ' . round($sp / $b * 100) . '% من ميزانية الشهر', $sp >= $b ? 'high' : 'medium', ''];
        }
        $unsub = (int) OfficeStore::value("SELECT COUNT(*) FROM office_tasks WHERE employee_key = 'compliance' AND status IN ('new','in_progress','waiting_approval') AND title LIKE '%إلغاء الاشتراك%'");
        if ($unsub > 0) {
            $found['auto:compliance:unsub'] = ['compliance', 'شركات ألغت الاشتراك ولسه مجدولة للإرسال', 'high', ''];
        }
        $db = Database::getInstance();
        foreach ($found as $sig => [$area, $title, $level, $ev]) {
            $db->query("INSERT INTO office_risks (area, title, level, evidence, status, signature, created_at, updated_at) VALUES (?,?,?,?, 'open', ?, NOW(), NOW()) ON DUPLICATE KEY UPDATE title = VALUES(title), level = VALUES(level), status = 'open', updated_at = NOW()", [$area, mb_substr($title, 0, 255), $level, $ev, $sig]);
        }
        $open = OfficeStore::rows("SELECT id, signature FROM office_risks WHERE status = 'open' AND signature LIKE 'auto:%'");
        foreach ($open as $r) {
            if (!isset($found[$r['signature']])) {
                $db->query("UPDATE office_risks SET status = 'resolved', updated_at = NOW() WHERE id = ?", [$r['id']]);
            }
        }
        return count($found);
    }
}

/** تقارير الإدارة: stand-up يومي، مراجعة أسبوعية لكل قسم، وتقرير شهري للشركة (مرة لكل فترة). */
class OfficeCooReports
{
    /** @return string[] أنواع التقارير اللي اتولّدت دلوقتي */
    public static function ensure(): array
    {
        $made = [];
        $now = OfficeStore::now();
        foreach ([['standup', date('Y-m-d', $now), 'standup'], ['weekly', date('o-\WW', $now), 'weekly'], ['monthly', date('Y-m', $now), 'monthly']] as [$kind, $period, $fn]) {
            if (OfficeStore::one('SELECT id FROM office_coo_reports WHERE kind = ? AND period = ?', [$kind, $period])) {
                continue;
            }
            $body = self::$fn();
            if ($kind === 'monthly' && OfficeCost::aiEnabled()) {
                $c = OfficeAi::call('اكتب تحليل مختصر (5 جمل) بالمصري لتقرير الشركة الشهري ده، بدون اختراع أرقام، مع 3 توصيات: ' . mb_substr($body, 0, 2500), 'office_coo');
                if (!$c['skipped'] && $c['text'] !== '') {
                    $body .= "\n\nتحليل إضافي (AI):\n" . mb_substr($c['text'], 0, 1500);
                }
            }
            Database::getInstance()->query('INSERT IGNORE INTO office_coo_reports (kind, period, body, created_at) VALUES (?,?,?,?)', [$kind, $period, $body, date('Y-m-d H:i:s', $now)]);
            $made[] = $kind;
        }
        return $made;
    }

    public static function standup(): string
    {
        $since = date('Y-m-d H:i:s', OfficeStore::now() - 86400);
        $byDept = [];
        foreach (OfficeStaff::all() as $k => $e) {
            $done = (int) OfficeStore::value("SELECT COUNT(*) FROM office_tasks WHERE employee_key = ? AND status = 'done' AND completed_at >= ?", [$k, $since]);
            $open = (int) OfficeStore::value("SELECT COUNT(*) FROM office_tasks WHERE employee_key = ? AND status IN ('new','in_progress','waiting_approval')", [$k]);
            $over = (int) OfficeStore::value("SELECT COUNT(*) FROM office_tasks WHERE employee_key = ? AND status IN ('new','in_progress') AND due_at < NOW()", [$k]);
            $next = OfficeStore::value("SELECT title FROM office_tasks WHERE employee_key = ? AND status IN ('new','in_progress') ORDER BY priority, due_at LIMIT 1", [$k], '');
            if ($done + $open + $over === 0) {
                continue;
            }
            $byDept[$e['dept_label']][] = '  - ' . $e['name'] . ': اتقفل ' . $done . '، مفتوح ' . $open . ($over ? '، متأخر ' . $over . ' (عائق)' : '') . ($next ? '، الجاي: ' . mb_substr((string) $next, 0, 60) : '');
        }
        $lines = ['اجتماع الصباح السريع (stand-up) - ' . date('Y-m-d', OfficeStore::now())];
        foreach ($byDept as $d => $l) {
            $lines[] = '• ' . $d . ':';
            array_push($lines, ...$l);
        }
        return implode("\n", count($lines) > 1 ? $lines : array_merge($lines, ['مفيش نشاط لسه.']));
    }

    public static function weekly(): string
    {
        $lines = ['المراجعة الأسبوعية لكل قسم - ' . date('o-\WW', OfficeStore::now())];
        $okrs = OfficeOkr::progress();
        foreach (OfficeStaff::DEPTS as $dk => $dl) {
            $mine = array_filter($okrs, static fn ($o) => in_array($dk, OfficeCoo::METRIC_DEPTS[$o['metric']] ?? [], true));
            $done = (int) OfficeStore::value("SELECT COUNT(*) FROM office_initiatives WHERE dept = ? AND week = ? AND status IN ('active','done') AND task_id IN (SELECT id FROM office_tasks WHERE status = 'done')", [$dk, date('o-\WW', OfficeStore::now())]);
            $all = (int) OfficeStore::value('SELECT COUNT(*) FROM office_initiatives WHERE dept = ? AND week = ?', [$dk, date('o-\WW', OfficeStore::now())]);
            if (!$mine && !$all) {
                continue;
            }
            $lines[] = '• ' . $dl . ': مبادرات ' . $done . '/' . $all . ' اتنفّذت.';
            foreach ($mine as $o) {
                $lines[] = '   - ' . $o['label'] . ': ' . $o['actual'] . ' من ' . $o['target'] . ' (' . ($o['met'] ? 'تحقق' : ($o['on_track'] ? 'ماشي صح' : 'متأخر')) . ')';
            }
        }
        return implode("\n", $lines);
    }

    public static function monthly(): string
    {
        $lines = ['تقرير الشركة الشهري - ' . OfficeOkr::period(), '', 'الأهداف:'];
        foreach (OfficeOkr::progress() as $o) {
            $lines[] = '• ' . $o['label'] . ': ' . $o['actual'] . ' من ' . $o['target'] . ' (' . ($o['pct'] ?? '-') . '%) - ' . ($o['met'] ? 'تحقق' : ($o['on_track'] ? 'ماشي صح' : 'متأخر'));
        }
        $c = OfficeCost::overview();
        $lines[] = '';
        $lines[] = 'التكلفة: ذكاء المكتب $' . $c['ai_month'] . ' من $' . $c['ai_month_budget'] . '، مدفوعات تانية: ' . $c['other_paid_calls'] . '.';
        $lines[] = '';
        $lines[] = 'المخاطر المفتوحة:';
        foreach (OfficeStore::rows("SELECT area, title, level FROM office_risks WHERE status = 'open' ORDER BY FIELD(level,'high','medium','low') LIMIT 10") as $r) {
            $lines[] = '• [' . $r['level'] . '] ' . $r['title'];
        }
        $lines[] = '';
        $lines[] = 'أهم 5 حاجات نعملها بعد كده:';
        foreach (OfficeCoo::top5() as $i => $t) {
            $lines[] = ($i + 1) . '. ' . $t['title'] . ' (عائد متوقع ' . $t['roi'] . ') - ' . $t['why'];
        }
        return implode("\n", $lines);
    }
}

/** موظف المدير التنفيذي نفسه: مهام للمالك لو الخطة ناقصة أو فيه مخاطر عالية. */
class OfficeCooEmployee extends OfficeEmployee
{
    public function generate(): array
    {
        if (!OfficeOkr::available()) {
            return [];
        }
        $out = [];
        $p = OfficeOkr::period();
        if (!OfficeStore::one("SELECT id FROM office_okrs WHERE period = ? AND status = 'active'", [$p])) {
            $out[] = ['key' => 'no-okrs:' . $p, 'title' => 'محتاج أهداف شهر ' . $p . ': حدّدها أو اقبل اقتراحاتي', 'why' => 'من غير أهداف مقدرش أوزّع مبادرات أسبوعية على الأقسام. فيه ' . count(OfficeOkr::suggest($p)) . ' هدف مقترح جاهز في «خطة الشركة».', 'evidence' => ['الفترة' => $p], 'action' => null, 'link' => '/admin/office#plan', 'priority' => 1, 'due_hours' => 24];
        }
        $high = (int) OfficeStore::value("SELECT COUNT(*) FROM office_risks WHERE status = 'open' AND level = 'high'");
        if ($high > 0) {
            $out[] = ['key' => 'high-risks:' . $this->bucket('week'), 'title' => $high . ' مخاطرة عالية في سجل المخاطر', 'why' => 'راجع سجل المخاطر في «خطة الشركة» وقرّر.', 'evidence' => ['عالية' => $high], 'action' => null, 'link' => '/admin/office#plan', 'priority' => 1, 'due_hours' => 48];
        }
        return $out;
    }
}

/** شات المالك مع المدير التنفيذي بالعامية المصرية: «إيه أولويات الأسبوع؟»، «ليه السيو متأخر؟»، «زوّد تركيزك على المشتركين». */
class OfficeCooChat
{
    private const KEYWORDS = ['new_trials' => ['تجارب', 'تجربه', 'تجريبي'], 'paid_subs' => ['مشتركين', 'مشترك', 'اشتراكات', 'دافعين', 'مدفوع'], 'mrr' => ['mrr', 'ايراد', 'دخل'], 'activation_rate' => ['تفعيل'], 'churn' => ['الغاء', 'الغاءات', 'churn'], 'support_sla' => ['دعم', 'تذاكر'], 'seo_score' => ['سيو', 'seo'], 'cost_cap' => ['تكلفه', 'تكلفة', 'مصاريف']];

    /** @return array{reply:string,intent:string,ai:bool}|null */
    public static function answer(string $n, string $msg, int $actorId): ?array
    {
        if (!OfficeOkr::available()) {
            return null;
        }
        $metric = null;
        foreach (self::KEYWORDS as $m => $words) {
            foreach ($words as $w) {
                if (mb_strpos($n, OfficeText::normalize($w)) !== false) {
                    $metric = $m;
                    break 2;
                }
            }
        }
        if (preg_match('/(زود|ركز|زوّد)\s*(تركيزك)?\s*(علي|على)?/u', $n) && preg_match('/زود|ركز/u', $n) && $metric) {
            OfficeCoo::setFocus($metric, true);
            return ['reply' => 'تمام، هركّز على "' . OfficeOkr::METRICS[$metric]['label'] . '" وهرفع أولوية مبادراته في التوزيع الجاي (×1.5).', 'intent' => 'coo_focus', 'ai' => false];
        }
        if (preg_match('/(الغي|شيل|ارجع)\s.*(تركيز)/u', $n) && $metric) {
            OfficeCoo::setFocus($metric, false);
            return ['reply' => 'تمام، شلت التركيز الإضافي عن "' . OfficeOkr::METRICS[$metric]['label'] . '".', 'intent' => 'coo_focus', 'ai' => false];
        }
        if (preg_match('/(^|\s)ليه\s/u', $n) && $metric) {
            return ['reply' => self::why($metric), 'intent' => 'coo_why', 'ai' => false];
        }
        if (preg_match('/اولويات|الاولويات|ايه اللي نعمله|نعمل ايه/u', $n)) {
            $t = OfficeCoo::top5();
            $lines = $t ? array_map(static fn ($x, $i) => ($i + 1) . '. ' . $x['title'] . ' (' . $x['why'] . ')', $t, array_keys($t)) : ['مفيش أهداف متحدّدة لسه: اقبل اقتراحاتي من «خطة الشركة».'];
            return ['reply' => "أولويات الأسبوع حسب العائد المتوقع:\n" . implode("\n", $lines), 'intent' => 'coo_priorities', 'ai' => false];
        }
        if (preg_match('/المخاطر|مخاطر/u', $n)) {
            $r = OfficeStore::rows("SELECT level, title FROM office_risks WHERE status = 'open' ORDER BY FIELD(level,'high','medium','low') LIMIT 6");
            return ['reply' => $r ? "المخاطر المفتوحة:\n" . implode("\n", array_map(static fn ($x) => '• [' . $x['level'] . '] ' . $x['title'], $r)) : 'مفيش مخاطر مفتوحة دلوقتي.', 'intent' => 'coo_risks', 'ai' => false];
        }
        if (preg_match('/الخطه|خطه الشركه|الاهداف|اهداف/u', $n)) {
            $o = OfficeOkr::progress();
            return ['reply' => $o ? "أهداف الشهر:\n" . implode("\n", array_map(static fn ($x) => '• ' . $x['label'] . ': ' . $x['actual'] . ' من ' . $x['target'] . ' (' . ($x['met'] ? 'تحقق' : ($x['on_track'] ? 'ماشي صح' : 'متأخر')) . ')', $o)) : 'لسه مفيش أهداف للشهر. اقبل اقتراحاتي من «خطة الشركة».', 'intent' => 'coo_plan', 'ai' => false];
        }
        return null;
    }

    private static function why(string $metric): string
    {
        $o = null;
        foreach (OfficeOkr::progress() as $x) {
            if ($x['metric'] === $metric) {
                $o = $x;
            }
        }
        if (!$o) {
            return 'مفيش هدف محدد لـ "' . OfficeOkr::METRICS[$metric]['label'] . '" الشهر ده، فمقدرش أقيّم التأخير. حدّده أو اقبل اقتراحي.';
        }
        $owners = [];
        foreach (OfficeStore::rows('SELECT DISTINCT owner_employee FROM office_initiatives WHERE okr_id = ? AND week = ?', [$o['id'], date('o-\WW', OfficeStore::now())]) as $r) {
            $e = OfficeStaff::get((string) $r['owner_employee']);
            $open = (int) OfficeStore::value("SELECT COUNT(*) FROM office_tasks WHERE employee_key = ? AND status IN ('new','in_progress','waiting_approval')", [$r['owner_employee']]);
            $over = (int) OfficeStore::value("SELECT COUNT(*) FROM office_tasks WHERE employee_key = ? AND status IN ('new','in_progress') AND due_at < NOW()", [$r['owner_employee']]);
            $owners[] = ($e['name'] ?? $r['owner_employee']) . ' (' . $open . ' مفتوح، ' . $over . ' متأخر)';
        }
        $status = $o['met'] ? 'متحقق' : ($o['on_track'] ? 'ماشي صح' : 'متأخر عن المعدل');
        return '"' . $o['label'] . '": ' . $o['actual'] . ' من ' . $o['target'] . ' بعد ' . $o['elapsed_pct'] . '% من الفترة، يعني ' . $status . '. المبادرات عند: ' . ($owners ? implode('، ', $owners) : 'لسه مفيش مبادرات متوزعة (شغّلني من «خطة الشركة»)') . '. قولّي "زوّد تركيزك على ..." لو عايزني أرفع أولويتها.';
    }
}
