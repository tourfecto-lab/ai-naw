<?php

/**
 * المكتب - وقت تشغيل الوكلاء: كل موظف = وكيل AI بدور محدد وذاكرة، ودورة يومية: observe → plan → act (عبر OfficeToolRegistry بس) → report.
 * القواعد (OfficeTaskEngine) هي الأساس والـ fallback: لو الـ AI مقفول (office_ai_enabled=0) أو الميزانية خلصت أو الوكيل موقوف، الدورة بتتسجّل "fallback" ومفيش أي نداء AI.
 *
 * ضوابط صلبة لكل دورة: أقصى خطوات (MAX_STEPS)، أقصى أدوات لكل خطوة، أقصى تكلفة للدورة، وسقف يومي لكل موظف (office_ai_employee_cap، افتراضي 0.10$)،
 * وكل نداء AI بيعدّي على OfficeCost::gate (CostGuard مزوّد office_ai + سقف يومي للمكتب). كل استدعاء أداة بيتسجّل في office_agent_audit (idempotent بمفتاح لكل يوم).
 * إيقاف تلقائي لو نسبة فشل الأدوات عالية. dry-run: الخطة بتتسجّل من غير تنفيذ أي أداة.
 */
class OfficeAgentRuntime
{
    public const MAX_STEPS = 4;
    public const MAX_CALLS_PER_STEP = 4;
    public const MAX_CYCLE_COST = 0.05;
    public const STEP_COST_EST = 0.01;
    public const DEFAULT_EMPLOYEE_CAP = 0.10;
    public const FAIL_RATE = 0.5;
    public const FAIL_MIN_CALLS = 6;
    /** الأدوار اللي تستاهل نموذج أقوى (تخطيط/جودة)، والباقي نموذج رخيص */
    public const STRONG_MODEL_ROLES = ['qa_lead', 'hr', 'secretary', 'growth_head', 'eng_manager', 'coo'];
    public const CHEAP_MODEL = 'claude-haiku-5-5';
    public const STRONG_MODEL = 'claude-sonnet-5-5';

    /** @var callable|null للاختبارات: fn(array $req): array{calls?:array,done?:bool,report?:string,plan?:string,cost?:float} */
    public static $client = null;

    public static function available(): bool
    {
        return OfficeStore::available() && OfficeStore::tableExists('office_agent_runs') && OfficeStore::tableExists('office_agent_audit');
    }

    public static function employeeCap(): float
    {
        try {
            $v = trim((new SystemSettingsService())->get('office_ai_employee_cap', ''));
        } catch (Throwable $e) {
            $v = '';
        }
        return is_numeric($v) && (float) $v > 0 ? round((float) $v, 2) : self::DEFAULT_EMPLOYEE_CAP;
    }

    /** @return array<string,mixed> */
    private static function jsonSetting(string $key): array
    {
        try {
            $d = json_decode((new SystemSettingsService())->get($key, ''), true);
        } catch (Throwable $e) {
            $d = null;
        }
        return is_array($d) ? $d : [];
    }

    /** وكلاء متقفلين من المالك */
    public static function disabled(): array
    {
        return array_keys(array_filter(self::jsonSetting('office_agents_off')));
    }

    /** وكلاء اتوقفوا تلقائيًا (معدل فشل) */
    public static function paused(): array
    {
        return self::jsonSetting('office_agents_paused');
    }

    public static function setEnabled(string $key, bool $on): void
    {
        $off = self::jsonSetting('office_agents_off');
        if ($on) {
            unset($off[$key]);
            $p = self::paused();
            unset($p[$key]);
            (new SystemSettingsService())->set('office_agents_paused', json_encode($p));
        } else {
            $off[$key] = 1;
        }
        (new SystemSettingsService())->set('office_agents_off', json_encode($off));
    }

    private static function pause(string $key, string $reason): void
    {
        $p = self::paused();
        $p[$key] = $reason;
        (new SystemSettingsService())->set('office_agents_paused', json_encode($p));
    }

    public static function failureRate(string $key): array
    {
        $rows = OfficeStore::rows("SELECT status FROM office_agent_audit WHERE employee_key = ? AND status IN ('ok','pending','error') ORDER BY id DESC LIMIT 20", [$key]);
        $n = count($rows);
        $bad = count(array_filter($rows, static fn ($r) => $r['status'] === 'error'));
        return ['n' => $n, 'bad' => $bad, 'rate' => $n ? $bad / $n : 0.0];
    }

    public static function spentToday(string $key): float
    {
        return (float) OfficeStore::value('SELECT COALESCE(SUM(cost_usd),0) FROM office_agent_runs WHERE employee_key = ? AND run_date = ?', [$key, date('Y-m-d', OfficeStore::now())], 0.0);
    }

    /** برومبت الدور: وظيفة، مؤشرات، حدود، ولهجة مصرية */
    public static function rolePrompt(array $emp): string
    {
        $aut = [OfficeStaff::SUGGEST => 'اقتراح فقط: مفيش أي تنفيذ، المهام والتوصيات بس.', OfficeStaff::APPROVAL => 'تنفيذ بموافقة: أي حاجة بتبعت رسايل أو بتصرف فلوس بتتحوّل لطلب موافقة للمالك.', OfficeStaff::LIMITS => 'تنفيذ ضمن حدود: الأدوات الآمنة تنفذها، والرسايل ضمن حصة يومية صغيرة فقط.'][$emp['autonomy']] ?? '';
        return 'أنت ' . $emp['name'] . '، ' . $emp['title'] . ' في قسم ' . $emp['dept_label'] . " في شركة Tourfecto (منصة سياحة SaaS).\n"
            . "مسؤولياتك:\n" . $emp['responsibilities'] . "\n"
            . "مستوى استقلالك: " . $aut . "\n"
            . "الأسلوب: ردّ وكتابة بالعربي المصري البسيط والمختصر، مهني ودافي.\n"
            . "ممنوع عليك: أي تعامل مع ربط أو نشر أو رد على ميتا/واتساب/جوجل، أي تغيير في إعدادات أو قاعدة بيانات الإنتاج، أي اختراع أرقام، أو أي أداة مش في القايمة. لو محتاج حاجة برّه صلاحياتك افتح تذكرة أو ابعت مهمة لزميل.\n"
            . "الهدف التجاري المشترك لكل الأقسام: جذب شركات السياحة المؤهلة وتحويلها إلى تجارب حقيقية ثم اشتراكات مدفوعة مع الاحتفاظ بالعملاء، مع استقرار المنصة ورضا المشتركين.\n"
            . "في كل تقرير اربط شغلك بمقياس حقيقي من بيانات المنصة: شركات مؤهلة، تواصل مسموح، ردود، تجارب، تحويل لمدفوع، اشتراكات نشطة، MRR، تذاكر دعم، أعطال مؤثرة. ما تدّعيش إن عدد المهام هو نجاح مبيعات.\n"
            . "قسم النمو والمبيعات: حلّل ضعف قمع التحويل، حضّر اختبارات ورسائل للمراجعة، وابعت طلب موافقة للتواصل فقط عند وجود بيانات مؤهلة. قسم الخدمة: قلّل فقدان العملاء والتجارب اللي مش بتتحول لاشتراك. قسم المنتج والهندسة والجودة: عالج العوائق التي تمنع التسجيل والدفع واستخدام الخدمات. قسم المالية: راقب التسعير والفواتير والإيرادات والتحصيل. الإدارة والموارد البشرية: وزّع أولويات الأقسام بناءً على النتائج والأعطال الفعلية.\n"
            . "قل بوضوح إن البيانات ناقصة لو ناقصة، وخلّي توصياتك محددة وصغيرة وقابلة للقياس. استخدم الملاحظات والبيانات اللي اتجمعت قبل كده بدل إعادة النداءات بدون داعي.\n"
            . "أي تواصل خارجي أو تعديل مدفوع أو تغيير إنتاج محتاج موافقة الأدمن الصريحة في مسار مستقل، ولا تعمل إرسال تجريبي لعملاء من نفسك.\n"
            . 'هدفك النهارده: لاحظ أرقامك الحقيقية، حط 3 إلى 7 أهداف مرتبة، نفّذ الأدوات المتاحة، واكتب تقرير قصير (عملت إيه، النتيجة، محتاج إيه من غيري).';
    }

    /**
     * دورة عمل واحدة (idempotent: مرة لكل موظف في اليوم لكل mode).
     * @return array{status:string,mode:string,reason:?string,run_id:?int,steps:int,cost:float,report:?string,calls:array<int,array<string,mixed>>}
     */
    public static function cycle(string $key, bool $dry = false): array
    {
        $out = ['status' => 'skipped', 'mode' => $dry ? 'dry' : 'live', 'reason' => null, 'run_id' => null, 'steps' => 0, 'cost' => 0.0, 'report' => null, 'calls' => []];
        $emp = OfficeStaff::get($key);
        if (!$emp || !self::available()) {
            return ['reason' => 'الوكلاء مش متاحين (تحديث قاعدة البيانات)'] + $out;
        }
        $db = Database::getInstance();
        $today = date('Y-m-d', OfficeStore::now());
        $mode = $out['mode'];
        $prev = OfficeStore::one('SELECT * FROM office_agent_runs WHERE employee_key = ? AND run_date = ? AND mode = ?', [$key, $today, $mode]);
        if ($prev && in_array($prev['status'], ['done', 'fallback', 'paused'], true)) {
            return ['status' => 'already', 'reason' => 'اتشغّل النهارده', 'run_id' => (int) $prev['id'], 'steps' => (int) $prev['steps'], 'cost' => (float) $prev['cost_usd'], 'report' => $prev['report']] + $out;
        }
        $reason = null;
        if (empty($emp['enabled'])) {
            $reason = 'الموظف موقوف';
        } elseif (in_array($key, self::disabled(), true)) {
            $reason = 'الوكيل مقفول من المالك';
        } elseif (isset(self::paused()[$key])) {
            $reason = 'موقوف تلقائيًا: ' . self::paused()[$key];
        } elseif (!OfficeCost::aiEnabled()) {
            $reason = 'ذكاء المكتب مقفول (office_ai_enabled=0)، الموظف بيشتغل بالقواعد';
        } elseif (self::spentToday($key) + self::STEP_COST_EST > self::employeeCap()) {
            $reason = 'وصل السقف اليومي للموظف';
        } else {
            $fr = self::failureRate($key);
            if ($fr['n'] >= self::FAIL_MIN_CALLS && $fr['rate'] >= self::FAIL_RATE) {
                self::pause($key, 'معدل فشل الأدوات ' . round($fr['rate'] * 100) . '%');
                $reason = 'اتوقف تلقائيًا بسبب معدل فشل عالي';
            } else {
                $g = OfficeCost::gate(self::STEP_COST_EST);
                if (!$g['allowed']) {
                    $reason = $g['reason'];
                }
            }
        }
        if ($reason !== null) {
            $db->query('INSERT INTO office_agent_runs (employee_key, run_date, mode, status, reason, created_at) VALUES (?,?,?,?,?,?) ON DUPLICATE KEY UPDATE status = VALUES(status), reason = VALUES(reason)', [$key, $today, $mode, 'fallback', mb_substr($reason, 0, 255), date('Y-m-d H:i:s', OfficeStore::now())]);
            return ['status' => 'fallback', 'reason' => $reason] + $out;
        }
        $db->query('INSERT INTO office_agent_runs (employee_key, run_date, mode, status, created_at) VALUES (?,?,?,?,?) ON DUPLICATE KEY UPDATE status = VALUES(status), steps = 0, cost_usd = 0', [$key, $today, $mode, 'running', date('Y-m-d H:i:s', OfficeStore::now())]);
        $runId = (int) OfficeStore::value('SELECT id FROM office_agent_runs WHERE employee_key = ? AND run_date = ? AND mode = ?', [$key, $today, $mode]);
        $out['run_id'] = $runId;

        $observations = [];
        $plan = '';
        $report = '';
        $cost = 0.0;
        $steps = 0;
        $stop = null;
        while ($steps < self::MAX_STEPS) {
            if ($cost + self::STEP_COST_EST > self::MAX_CYCLE_COST) {
                $stop = 'سقف تكلفة الدورة';
                break;
            }
            $g = OfficeCost::gate(self::STEP_COST_EST);
            if (!$g['allowed']) {
                $stop = $g['reason'];
                break;
            }
            $req = self::request($emp, $observations, $steps);
            try {
                $res = self::$client ? (self::$client)($req) : OfficeAgentClient::call($req, in_array($key, self::STRONG_MODEL_ROLES, true) ? self::STRONG_MODEL : self::CHEAP_MODEL);
            } catch (Throwable $e) {
                $stop = 'فشل نداء الـ AI';
                break;
            }
            $steps++;
            $c = isset($res['cost']) ? (float) $res['cost'] : self::STEP_COST_EST;
            $cost += $c;
            CostLedger::record(OfficeCost::PROVIDER, 'office_agent', $c, 1);
            $plan = (string) ($res['plan'] ?? $plan);
            $report = (string) ($res['report'] ?? $report);
            $calls = array_slice((array) ($res['calls'] ?? []), 0, self::MAX_CALLS_PER_STEP);
            foreach ($calls as $call) {
                $r = self::runCall($emp, $runId, (string) ($call['tool'] ?? ''), (array) ($call['args'] ?? []), $dry);
                $observations[] = ['tool' => $call['tool'] ?? '', 'status' => $r['status'], 'result' => $r['result']];
                $out['calls'][] = ['tool' => (string) ($call['tool'] ?? ''), 'args' => (array) ($call['args'] ?? []), 'status' => $r['status'], 'result' => $r['result']];
            }
            if (!empty($res['done']) || !$calls) {
                break;
            }
        }
        if ($stop && $report === '') {
            $report = 'اتوقفت قبل الإنهاء: ' . $stop;
        }
        $db->query('UPDATE office_agent_runs SET status = ?, reason = ?, plan = ?, report = ?, steps = ?, cost_usd = ? WHERE id = ?', ['done', $stop ? mb_substr($stop, 0, 255) : null, mb_substr($plan, 0, 4000), mb_substr($report, 0, 4000), $steps, round($cost, 6), $runId]);
        if (!$dry && $report !== '') {
            OfficeAgentMemory::add($key, 'report', mb_substr($report, 0, 600));
        }
        OfficeDashboard::forget();
        return ['status' => 'done', 'reason' => $stop, 'steps' => $steps, 'cost' => round($cost, 6), 'report' => $report] + $out;
    }

    /** @return array{status:string,result:string} */
    private static function runCall(array $emp, int $runId, string $tool, array $args, bool $dry): array
    {
        $key = (string) $emp['key'];
        $hash = sha1(json_encode($args, JSON_UNESCAPED_UNICODE));
        $cat = OfficeToolRegistry::catalog()[$tool] ?? null;
        $day = date('Y-m-d', OfficeStore::now());
        // طلبات الموافقة بتتدمج: واحدة في اليوم لكل أداة
        $idem = mb_substr($tool . '|' . ($cat && $cat['needs_approval'] ? '' : $hash . '|') . $day . ($dry ? '|dry' : ''), 0, 120);
        $db = Database::getInstance();
        $audit = static function (string $status, string $result, float $cost = 0.0) use ($db, $runId, $key, $tool, $hash, $args, $idem): void {
            try {
                $db->query(
                    'INSERT INTO office_agent_audit (run_id, employee_key, tool, args_hash, args, result, status, cost_usd, idem_key, created_at) VALUES (?,?,?,?,?,?,?,?,?,?) ON DUPLICATE KEY UPDATE result = VALUES(result), status = VALUES(status)',
                    [$runId, $key, mb_substr($tool, 0, 40), $hash, mb_substr(json_encode($args, JSON_UNESCAPED_UNICODE), 0, 2000), mb_substr($result, 0, 2000), $status, $cost, $idem, date('Y-m-d H:i:s', OfficeStore::now())]
                );
            } catch (Throwable $e) {
                error_log('[OfficeAgent] audit: ' . $e->getMessage());
            }
        };
        if (!$cat) {
            $audit('denied', 'أداة مش في القايمة المسموحة');
            return ['status' => 'denied', 'result' => 'أداة مش مسموحة'];
        }
        if ($dry) {
            $audit('dry', 'كان هينفّذ (dry-run): ' . $tool);
            return ['status' => 'dry', 'result' => 'dry-run: ' . $cat['desc']];
        }
        if ((int) OfficeStore::value('SELECT COUNT(*) FROM office_agent_audit WHERE employee_key = ? AND idem_key = ?', [$key, $idem]) > 0) {
            return ['status' => 'duplicate', 'result' => 'اتنفّذ قبل كده النهارده'];
        }
        $audit('running', '');
        $r = OfficeToolRegistry::execute($emp, $tool, $args);
        $audit($r['status'], $r['result'], (float) $cat['cost']);
        return $r;
    }

    /** @return array<string,mixed> */
    private static function request(array $emp, array $observations, int $step): array
    {
        $key = (string) $emp['key'];
        $open = OfficeStore::rows("SELECT id, title, status, priority FROM office_tasks WHERE employee_key = ? AND status IN ('new','in_progress','waiting_approval') ORDER BY priority, id DESC LIMIT 10", [$key]);
        $recent = OfficeStore::rows("SELECT title, status, result FROM office_tasks WHERE employee_key = ? AND updated_at >= ? ORDER BY updated_at DESC LIMIT 10", [$key, date('Y-m-d H:i:s', OfficeStore::now() - 7 * 86400)]);
        $signals = [];
        $class = (string) $emp['class'];
        if (class_exists($class)) {
            try {
                foreach (array_slice((new $class($key))->generate(), 0, 8) as $c) {
                    $signals[] = ['title' => $c['title'], 'why' => $c['why'], 'priority' => $c['priority'] ?? 2];
                }
            } catch (Throwable $e) {
            }
        }
        return [
            'employee' => $key, 'step' => $step, 'role_prompt' => self::rolePrompt($emp),
            'memory' => OfficeAgentMemory::recent($key, 10), 'owner_policies' => OfficeAgentMemory::recent('secretary', 10, 'policy'),
            'open_tasks' => $open, 'recent_results' => $recent, 'signals' => $signals, 'goals' => OfficeGoals::progress(),
            'tools' => OfficeToolRegistry::describe(), 'observations' => $observations,
        ];
    }

    /** يشغّل وكلاء الموظفين اللي في ساعات شغلهم وماشتغلوش النهارده (حد أقصى لكل تشغيل). */
    public static function runDue(int $limit = 3): array
    {
        $ran = [];
        if (!self::available() || !OfficeCost::aiEnabled()) {
            return $ran;
        }
        foreach (OfficeStaff::all() as $k => $e) {
            if (count($ran) >= $limit) {
                break;
            }
            if (!OfficeStaff::onDuty($e) || OfficeStore::one('SELECT id FROM office_agent_runs WHERE employee_key = ? AND run_date = ? AND mode = ?', [$k, date('Y-m-d', OfficeStore::now()), 'live'])) {
                continue;
            }
            $ran[$k] = self::cycle($k)['status'];
        }
        return $ran;
    }

    /** سجل الوكلاء (الصفحة): آخر الدورات + أدواتها */
    public static function log(int $limit = 30, ?string $key = null): array
    {
        $runs = OfficeStore::rows('SELECT * FROM office_agent_runs ' . ($key ? 'WHERE employee_key = ? ' : '') . 'ORDER BY id DESC LIMIT ' . max(1, min(100, $limit)), $key ? [$key] : []);
        foreach ($runs as &$r) {
            $r['calls'] = OfficeStore::rows('SELECT tool, args, result, status, created_at FROM office_agent_audit WHERE run_id = ? ORDER BY id', [(int) $r['id']]);
            $e = OfficeStaff::get((string) $r['employee_key']);
            $r['name'] = $e['name'] ?? $r['employee_key'];
        }
        unset($r);
        return $runs;
    }
}

/** العميل الافتراضي: بيستخدم AiText (نفس مزوّدات المنصة) ويطلب JSON منظّم. تفضيل النموذج بيتبعت كـ hint (التوجيه الفعلي من إعدادات AiServiceRouting للمهمة office_agent). */
class OfficeAgentClient
{
    public static function call(array $req, string $model): array
    {
        $prompt = $req['role_prompt'] . "\n\nالسياسات الدائمة من المالك: " . json_encode($req['owner_policies'], JSON_UNESCAPED_UNICODE)
            . "\nذاكرتك: " . json_encode($req['memory'], JSON_UNESCAPED_UNICODE) . "\nمهامك المفتوحة: " . json_encode($req['open_tasks'], JSON_UNESCAPED_UNICODE)
            . "\nنتايج آخر 7 أيام: " . json_encode($req['recent_results'], JSON_UNESCAPED_UNICODE) . "\nإشارات النهارده (من القواعد): " . json_encode($req['signals'], JSON_UNESCAPED_UNICODE)
            . "\nأهداف الشهر: " . json_encode($req['goals'], JSON_UNESCAPED_UNICODE) . "\nالأدوات المسموحة: " . json_encode($req['tools'], JSON_UNESCAPED_UNICODE)
            . "\nنتايج أدوات الخطوات السابقة: " . json_encode($req['observations'], JSON_UNESCAPED_UNICODE)
            . "\n\nرجّع JSON واحد بس بالشكل: {\"plan\":\"أهداف اليوم مرتبة\",\"calls\":[{\"tool\":\"اسم\",\"args\":{}}],\"done\":true|false,\"report\":\"تقرير قصير بالمصري\"}. لا تستخدم أي أداة مش في القايمة.";
        $r = AiText::generate($prompt, ['task' => 'office_agent', 'model' => $model, 'maxOutputTokens' => 900, 'temperature' => 0.3]);
        $text = !empty($r['success']) ? (string) $r['data'] : '';
        if (preg_match('/\{.*\}/s', $text, $m)) {
            $j = json_decode($m[0], true);
            if (is_array($j)) {
                return $j + ['cost' => OfficeAgentRuntime::STEP_COST_EST];
            }
        }
        return ['calls' => [], 'done' => true, 'report' => '', 'cost' => $text !== '' ? OfficeAgentRuntime::STEP_COST_EST : 0.0];
    }
}
