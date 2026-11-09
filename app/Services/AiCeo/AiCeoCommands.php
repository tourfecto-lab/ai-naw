<?php
require_once __DIR__ . '/../Brain/BrainSchema.php';
require_once __DIR__ . '/OpsAdvisor.php';

/**
 * TOURFECTO AI CEO — أوامر صاحب المنصة من الشات (تعديلات على عميل أو المنصة، وحل الشكاوى).
 *
 * الفكرة: الشات بيحوّل الطلب لإجراءات من قايمة ثابتة (ACTIONS). مفيش أي حاجة برّه القايمة بتتنفّذ.
 *   read  = قراءة وتشخيص: بتتنفّذ فورًا وبترجّع نتيجة.
 *   write = بتغيّر حاجة: بتتحفظ "مقترحة" في aiceo_commands بمعاينة بالعربي، وما بتتنفّذ غير لما صاحب المنصة يدوس تنفيذ.
 * كل تنفيذ بيتسجل في سجل الأنشطة. تعديل كود المنصة نفسه مش من هنا: بيتسجل بند في قايمة التطوير (aiceo_dev_backlog) ويتنفّذ في مسار التطوير العادي.
 * الحماية: ماينفعش إيقاف حسابات الأدمن، ولا مراسلة من غير عنوان إيميل، ولا قيم برّه الحدود (أيام التجربة 1–90، المنحة 1–90).
 */
final class AiCeoCommands
{
    /** اسم الإجراء => [النوع، المعاملات المطلوبة] */
    public const ACTIONS = [
        'find_customer' => ['read', ['q']],
        'list_customers' => ['read', ['segment']],
        'customer_overview' => ['read', ['customer']],
        'diagnose_complaint' => ['read', ['customer']],
        'extend_trial' => ['write', ['customer', 'days']],
        'grant_plan' => ['write', ['customer', 'plan', 'days']],
        'suspend_user' => ['write', ['customer']],
        'activate_user' => ['write', ['customer']],
        'email_customer' => ['write', ['customer', 'subject', 'body']],
        'add_backlog' => ['write', ['service', 'problem']],
    ];

    public const SEGMENTS = ['at_risk', 'past_due', 'unprofitable', 'paying', 'watch'];

    // ------------------------------------------------------------------ منطق نقي

    /** @throws InvalidArgumentException لو الإجراء مش في القايمة أو معاملاته ناقصة/برّه الحدود */
    public static function normalize(array $raw): array
    {
        $name = (string) ($raw['name'] ?? $raw['action'] ?? '');
        if (!isset(self::ACTIONS[$name])) throw new InvalidArgumentException('إجراء غير معروف: ' . mb_substr($name, 0, 40));
        $p = is_array($raw['params'] ?? null) ? $raw['params'] : [];
        $clean = [];
        foreach (self::ACTIONS[$name][1] as $f) {
            $v = $p[$f] ?? null;
            if ($v === null || trim((string) $v) === '') throw new InvalidArgumentException("المعامل ناقص: {$f}");
            $clean[$f] = in_array($f, ['days'], true) ? (int) $v : trim((string) $v);
        }
        if (isset($clean['days']) && ($clean['days'] < 1 || $clean['days'] > 90)) throw new InvalidArgumentException('عدد الأيام لازم يكون من 1 لـ 90');
        if ($name === 'email_customer') {
            $clean['subject'] = mb_substr($clean['subject'], 0, 150);
            $clean['body'] = mb_substr($clean['body'], 0, 5000);
        }
        if ($name === 'add_backlog') {
            foreach (['improvement', 'severity'] as $opt) if (isset($p[$opt])) $clean[$opt] = mb_substr(trim((string) $p[$opt]), 0, 1000);
            $clean['service'] = mb_substr($clean['service'], 0, 80);
            $clean['problem'] = mb_substr($clean['problem'], 0, 500);
        }
        if ($name === 'list_customers' && !in_array($clean['segment'], self::SEGMENTS, true)) throw new InvalidArgumentException('الشريحة لازم تكون وحدة من: ' . implode(', ', self::SEGMENTS));
        if ($name === 'diagnose_complaint' && isset($p['complaint'])) $clean['complaint'] = mb_substr(trim((string) $p['complaint']), 0, 1000);
        return ['name' => $name, 'params' => $clean];
    }

    /** يطلّع JSON {reply, actions[]} من رد الذكاء الاصطناعي (ممكن يكون جوه ```json). مفيش JSON = رد نصي بس. */
    public static function parsePlan(string $text): array
    {
        $t = trim($text);
        if (preg_match('/```(?:json)?\s*(.*?)```/s', $t, $m)) $t = trim($m[1]);
        $j = json_decode($t, true);
        if (!is_array($j) && ($a = strpos($t, '{')) !== false && ($b = strrpos($t, '}')) !== false) $j = json_decode(substr($t, $a, $b - $a + 1), true);
        if (!is_array($j)) return ['reply' => $text, 'actions' => [], 'errors' => []];
        $actions = [];
        $errors = [];
        foreach (array_slice((array) ($j['actions'] ?? []), 0, 5) as $a) {
            try { $actions[] = self::normalize((array) $a); } catch (InvalidArgumentException $e) { $errors[] = $e->getMessage(); }
        }
        return ['reply' => (string) ($j['reply'] ?? ''), 'actions' => $actions, 'errors' => $errors];
    }

    /** وصف الإجراء بالعربي قبل التنفيذ (المعاينة) */
    public static function describe(string $name, array $p, string $who = ''): string
    {
        $c = $who !== '' ? $who : (string) ($p['customer'] ?? '');
        switch ($name) {
            case 'extend_trial': return "مدّ تجربة {$c} {$p['days']} يوم";
            case 'grant_plan': return "منح {$c} باقة {$p['plan']} مجانًا {$p['days']} يوم";
            case 'suspend_user': return "إيقاف حساب {$c} (مش بيتمسح، وممكن يتفعّل تاني)";
            case 'activate_user': return "تفعيل حساب {$c}";
            case 'email_customer': return "إرسال إيميل لـ {$c} بعنوان: {$p['subject']}";
            case 'add_backlog': return "إضافة بند لقايمة التطوير: [{$p['service']}] {$p['problem']}";
        }
        return $name;
    }

    /**
     * تشخيص شكوى من حقائق جاهزة (من غير ذكاء اصطناعي): بيرجّع نتايج مكتوبة وإجراءات مقترحة.
     * @param array $f user{status,role}, sub{status,trial_ends_at,cancel_at_period_end}, sites, connections, ai_failed_7d, ai_calls_7d, days_since_seen, score, now
     */
    public static function diagnose(array $f): array
    {
        $findings = [];
        $suggest = [];
        $now = (int) ($f['now'] ?? time());
        $u = (array) ($f['user'] ?? []);
        $s = (array) ($f['sub'] ?? []);
        $st = (string) ($s['status'] ?? '');
        if (($u['status'] ?? 'active') !== 'active') {
            $findings[] = 'الحساب مش مفعّل (الحالة: ' . ($u['status'] ?? '?') . ').';
            $suggest[] = ['name' => 'activate_user', 'params' => []];
        }
        if ($st === 'past_due') $findings[] = 'الدفع متأخر، وده غالبًا بيوقّف خدمات عنده.';
        if (in_array($st, ['expired', 'cancelled', 'canceled'], true)) $findings[] = 'الاشتراك ' . ($st === 'expired' ? 'خلص' : 'اتلغى') . '.';
        if ($st === 'trialing' && !empty($s['trial_ends_at'])) {
            $left = (int) floor((strtotime($s['trial_ends_at'] . ' UTC') - $now) / 86400);
            if ($left < 0) { $findings[] = 'التجربة خلصت من ' . abs($left) . ' يوم.'; $suggest[] = ['name' => 'extend_trial', 'params' => ['days' => 7]]; }
            elseif ($left <= 2) { $findings[] = "التجربة بتخلص خلال {$left} يوم."; }
        }
        if (!empty($s['cancel_at_period_end'])) $findings[] = 'طالب يلغي الاشتراك آخر الفترة.';
        if ((int) ($f['sites'] ?? 0) === 0) $findings[] = 'لسه ماضافش موقعه، فأغلب الخدمات مش هتشتغل له.';
        if ((int) ($f['connections'] ?? 0) === 0) $findings[] = 'مفيش حاجة مربوطة (جوجل/واتساب/سوشيال).';
        $failed = (int) ($f['ai_failed_7d'] ?? 0);
        $calls = (int) ($f['ai_calls_7d'] ?? 0);
        if ($failed >= 3 && $calls > 0 && $failed / $calls >= 0.3) {
            $findings[] = "طلبات الذكاء الاصطناعي بتفشل عنده: {$failed} من {$calls} آخر 7 أيام.";
            $suggest[] = ['name' => 'add_backlog', 'params' => ['service' => 'AI', 'problem' => "نسبة فشل عالية لعميل ({$failed}/{$calls} آخر 7 أيام)"]];
        }
        $d = $f['days_since_seen'] ?? null;
        if ($d !== null && $d >= 14) $findings[] = "مادخلش من {$d} يوم.";
        if (!$findings) $findings[] = 'مالقيتش سبب واضح في بيانات الحساب. اسأله عن تفاصيل المشكلة (الصفحة، الرسالة اللي ظهرتله).';
        return ['findings' => $findings, 'suggested' => $suggest];
    }

    public static function plannerPrompt(string $question, array $summary): string
    {
        $names = implode(', ', array_keys(self::ACTIONS));
        return "You are the command planner of TOURFECTO AI CEO, the assistant of the platform owner. Turn the owner's request into actions from this fixed list ONLY: {$names}.\n"
            . "Params: find_customer{q}; list_customers{segment: at_risk|past_due|unprofitable|paying|watch}; customer_overview{customer}; diagnose_complaint{customer,complaint}; extend_trial{customer,days 1-90}; grant_plan{customer,plan,days 1-90}; suspend_user{customer}; activate_user{customer}; "
            . "email_customer{customer,subject,body}; add_backlog{service,problem,improvement,severity}. 'customer' is an email, a company name or a numeric id exactly as the owner wrote it.\n"
            . "A complaint from a customer -> diagnose_complaint first. A change to the platform itself (a feature, a fix, a page) -> add_backlog. If the owner only asks a question or wants an analysis (why, how many, what should we do), return an EMPTY reply and no actions: another module answers from the platform data. If the request is an action that is not in the list, say so in reply and return no actions. Never invent customers, emails or ids.\n"
            . "Return ONLY JSON: {\"reply\": \"one or two short sentences in the owner's language (Egyptian Arabic if they wrote Arabic)\", \"actions\": [{\"name\": \"...\", \"params\": {...}}]}\n\n"
            . 'PLATFORM SUMMARY: ' . json_encode($summary, JSON_UNESCAPED_UNICODE) . "\n\nOWNER REQUEST:\n" . mb_substr($question, 0, 1500);
    }

    // ------------------------------------------------------------------ قاعدة البيانات

    private Database $db;
    /** @var callable|null للاختبارات: fn(string $prompt): ?string */
    private $ai;

    public function __construct(?Database $db = null, ?callable $ai = null)
    {
        $this->db = $db ?? Database::getInstance();
        $this->ai = $ai;
    }

    public function ready(): bool
    {
        return BrainSchema::ensureAiCeoCommands($this->db);
    }

    /** الطلب ← خطة (ذكاء اصطناعي) ← قراءة فورًا + مقترحات للكتابة. */
    public function handle(string $question, array $summary, int $actor, ?int $aiUserId = null): array
    {
        $text = null;
        try {
            $prompt = self::plannerPrompt($question, $summary);
            if ($this->ai) $text = call_user_func($this->ai, $prompt);
            else {
                $r = (new AIOrchestrator())->generateContent($prompt, ['task' => 'ai_ceo_command', 'user_id' => $aiUserId, 'maxOutputTokens' => 900, 'temperature' => 0.1, 'responseMimeType' => 'application/json']);
                $text = !empty($r['success']) ? trim((string) ($r['data'] ?? '')) : null;
            }
        } catch (Throwable $e) {
            $text = null;
        }
        if (!$text) return ['reply' => 'مش قادر أوصل للذكاء الاصطناعي دلوقتي، فمقدرش أفهم الطلب. جرّب تاني بعد شوية.', 'results' => [], 'proposals' => [], 'errors' => []];
        $plan = self::parsePlan($text);
        $results = [];
        $proposals = [];
        $errors = $plan['errors'];
        $diagSuggested = [];
        foreach ($plan['actions'] as $a) {
            try {
                if (self::ACTIONS[$a['name']][0] === 'read') {
                    $res = $this->runRead($a['name'], $a['params']);
                    $results[] = ['action' => $a['name']] + $res;
                    foreach ($res['suggested'] ?? [] as $s) $diagSuggested[] = [$s, $res['customer_id'] ?? null];
                } else {
                    $proposals[] = $this->propose($a['name'], $a['params'], $actor);
                }
            } catch (InvalidArgumentException $e) {
                $errors[] = $e->getMessage();
            }
        }
        // الإجراءات اللي التشخيص اقترحها بتتحوّل مقترحات (بتستنى تنفيذك)
        foreach ($diagSuggested as [$s, $cid]) {
            if (!$cid) continue;
            try {
                $s['params']['customer'] = (string) $cid;
                $n = self::normalize($s);
                $proposals[] = $this->propose($n['name'], $n['params'], $actor);
            } catch (InvalidArgumentException $e) {
                $errors[] = $e->getMessage();
            }
        }
        return ['reply' => $plan['reply'], 'results' => $results, 'proposals' => $proposals, 'errors' => $errors];
    }

    /** يحل «العميل» (id أو إيميل أو اسم شركة) لعميل واحد. غير كده بيرمي استثناء بسبب واضح. */
    public function resolveCustomer(string $c): array
    {
        $c = trim($c);
        $base = "SELECT id, email, company_name, status, role, owner_user_id FROM users WHERE deleted_at IS NULL AND role NOT IN ('admin','super_admin')";
        if (ctype_digit($c)) $rows = $this->db->query($base . ' AND id = ? LIMIT 1', [(int) $c]) ?: [];
        else {
            $rows = $this->db->query($base . ' AND email = ? LIMIT 2', [$c]) ?: [];
            if (!$rows) $rows = $this->db->query($base . ' AND (company_name LIKE ? OR email LIKE ?) LIMIT 6', ['%' . $c . '%', '%' . $c . '%']) ?: [];
        }
        if (!$rows) throw new InvalidArgumentException("مالقيتش عميل بـ «{$c}»");
        if (count($rows) > 1) throw new InvalidArgumentException('أكتر من عميل بالاسم ده: ' . implode(' · ', array_map(fn ($r) => '#' . $r['id'] . ' ' . ($r['company_name'] ?: $r['email']) . ' (' . $r['email'] . ')', $rows)) . '. حدد بالإيميل أو الرقم.');
        return $rows[0];
    }

    private function label(array $u): string
    {
        return ($u['company_name'] ?: $u['email']) . ' (#' . $u['id'] . ')';
    }

    private function runRead(string $name, array $p): array
    {
        if ($name === 'find_customer') {
            $q = $p['q'];
            $rows = $this->db->query("SELECT id, email, company_name, status FROM users WHERE deleted_at IS NULL AND role NOT IN ('admin','super_admin') AND (email LIKE ? OR company_name LIKE ?) ORDER BY id DESC LIMIT 8", ['%' . $q . '%', '%' . $q . '%']) ?: [];
            return ['title' => 'نتيجة البحث عن «' . $q . '»', 'lines' => $rows ? array_map(fn ($r) => '#' . $r['id'] . ' ' . ($r['company_name'] ?: '-') . ' · ' . $r['email'] . ' · ' . $r['status'], $rows) : ['مفيش نتايج.']];
        }
        if ($name === 'list_customers') {
            $seg = $p['segment'] === 'past_due' ? 'all' : $p['segment'];
            $items = (new CustomerHealthService($this->db))->list($seg, '', 200)['items'] ?? [];
            if ($p['segment'] === 'past_due') $items = array_values(array_filter($items, static fn ($i) => ($i['status'] ?? '') === 'past_due'));
            $lines = array_map(static fn ($i) => '#' . $i['id'] . ' ' . $i['name'] . ' · ' . ($i['plan'] ?: '-') . ' · MRR ' . $i['mrr'] . ' · صحة ' . $i['score'] . ($i['reasons'] ? ' · ' . implode('، ', array_slice($i['reasons'], 0, 2)) : ''), array_slice($items, 0, 10));
            return ['title' => 'عملاء: ' . $p['segment'] . ' (' . count($items) . ')', 'lines' => $lines ?: ['مفيش عملاء في الشريحة دي.']];
        }
        $u = $this->resolveCustomer($p['customer']);
        $f = $this->facts($u);
        if ($name === 'customer_overview') {
            return ['title' => 'ملف ' . $this->label($u), 'customer_id' => (int) $u['id'], 'lines' => [
                'الحالة: ' . $u['status'] . ' · الاشتراك: ' . ($f['sub']['status'] ?? 'مفيش') . ' · الباقة: ' . ($f['plan'] ?? '-'),
                'مواقع: ' . $f['sites'] . ' · روابط: ' . $f['connections'] . ' · درجة الصحة: ' . ($f['score'] ?? '-'),
                'طلبات ذكاء اصطناعي آخر 7 أيام: ' . $f['ai_calls_7d'] . ' (فشل ' . $f['ai_failed_7d'] . ')',
                'آخر دخول: ' . ($f['days_since_seen'] === null ? 'مادخلش' : 'من ' . $f['days_since_seen'] . ' يوم')]];
        }
        $d = self::diagnose($f);
        return ['title' => 'تشخيص شكوى ' . $this->label($u), 'customer_id' => (int) $u['id'], 'lines' => $d['findings'], 'suggested' => $d['suggested']];
    }

    private function facts(array $u): array
    {
        $id = (int) $u['id'];
        $owner = (int) ($u['owner_user_id'] ?: $id);
        $sub = $this->db->query("SELECT s.status, s.trial_ends_at, s.cancel_at_period_end, COALESCE(sp.name, s.plan_name) AS plan FROM subscriptions s LEFT JOIN subscription_plans sp ON sp.id = s.plan_id WHERE s.user_id = ? ORDER BY FIELD(s.status,'active','past_due','trialing') DESC, s.id DESC LIMIT 1", [$owner])[0] ?? [];
        $q = fn (string $sql, array $b) => (int) (($this->db->query($sql, $b)[0]['c'] ?? 0));
        $h = null;
        try { $h = (new CustomerHealthService($this->db))->forUser($id); } catch (Throwable $e) { $h = null; }
        return ['user' => $u, 'sub' => $sub, 'plan' => $sub['plan'] ?? null,
            'sites' => $q('SELECT COUNT(*) c FROM websites WHERE user_id = ?', [$owner]),
            'connections' => $q("SELECT COUNT(*) c FROM platform_connections WHERE user_id = ? AND status = 'connected'", [$owner]),
            'ai_calls_7d' => $q('SELECT COUNT(*) c FROM api_usage_logs WHERE user_id = ? AND created_at >= DATE_SUB(NOW(), INTERVAL 7 DAY)', [$id]),
            'ai_failed_7d' => $q('SELECT COUNT(*) c FROM api_usage_logs WHERE user_id = ? AND status_code >= 400 AND created_at >= DATE_SUB(NOW(), INTERVAL 7 DAY)', [$id]),
            'days_since_seen' => $h['days_since_seen'] ?? null, 'score' => $h['score'] ?? null, 'now' => time()];
    }

    /** يحفظ إجراء كتابة "مقترح" بمعاينة. بيتحقق من العميل فورًا عشان المعاينة تبقى حقيقية. */
    public function propose(string $name, array $params, int $actor): array
    {
        if (!$this->ready()) throw new InvalidArgumentException('جدول الأوامر مش متاح على السيرفر، طبّق الهجرة 2026_11_09_000003.');
        $who = '';
        if (isset($params['customer'])) {
            $u = $this->resolveCustomer($params['customer']);
            $params['customer'] = (string) $u['id'];
            $who = $this->label($u);
            if ($name === 'email_customer' && !filter_var($u['email'], FILTER_VALIDATE_EMAIL)) throw new InvalidArgumentException('العميل ده معندوش إيميل صالح');
        }
        $summary = mb_substr(self::describe($name, $params, $who), 0, 500);
        $this->db->query('INSERT INTO aiceo_commands (action, params_json, summary, status, created_by, created_at) VALUES (?, ?, ?, ?, ?, ?)', [$name, json_encode($params, JSON_UNESCAPED_UNICODE), $summary, 'pending', $actor, gmdate('Y-m-d H:i:s')]);
        $id = (int) ($this->db->query('SELECT MAX(id) AS id FROM aiceo_commands')[0]['id'] ?? 0);
        return ['id' => $id, 'action' => $name, 'summary' => $summary, 'status' => 'pending'];
    }

    public function pending(int $limit = 20): array
    {
        if (!$this->ready()) return [];
        return array_map(fn ($r) => ['id' => (int) $r['id'], 'action' => $r['action'], 'summary' => $r['summary'], 'status' => $r['status'], 'created_at' => $r['created_at'], 'result' => $r['result_json'] ? json_decode($r['result_json'], true) : null],
            $this->db->query('SELECT * FROM aiceo_commands ORDER BY id DESC LIMIT ' . max(1, min(100, $limit))) ?: []);
    }

    public function cancel(int $id, int $actor): bool
    {
        if (!$this->ready()) return false;
        $this->db->query("UPDATE aiceo_commands SET status = 'cancelled', executed_by = ?, executed_at = ? WHERE id = ? AND status = 'pending'", [$actor, gmdate('Y-m-d H:i:s'), $id]);
        return (bool) $this->db->query("SELECT 1 FROM aiceo_commands WHERE id = ? AND status = 'cancelled'", [$id]);
    }

    /** تنفيذ مقترح بعد موافقة صاحب المنصة. مرة واحدة بس. */
    public function execute(int $id, int $actor, ?AiCeoStore $store = null): array
    {
        if (!$this->ready()) throw new InvalidArgumentException('جدول الأوامر مش متاح');
        // نحجز المقترح الأول (pending → running) عشان ضغطتين ماينفّذوش مرتين
        $this->db->query("UPDATE aiceo_commands SET status = 'running' WHERE id = ? AND status = 'pending'", [$id]);
        $row = $this->db->query("SELECT * FROM aiceo_commands WHERE id = ? AND status = 'running' LIMIT 1", [$id])[0] ?? null;
        if (!$row) throw new InvalidArgumentException('الأمر ده مش مستني تنفيذ');
        $p = json_decode((string) $row['params_json'], true) ?: [];
        try {
            $result = $this->doWrite((string) $row['action'], $p, $actor);
            $status = 'executed';
        } catch (Throwable $e) {
            $result = ['error' => $e->getMessage()];
            $status = 'failed';
        }
        $this->db->query('UPDATE aiceo_commands SET status = ?, result_json = ?, executed_by = ?, executed_at = ? WHERE id = ?', [$status, json_encode($result, JSON_UNESCAPED_UNICODE), $actor, gmdate('Y-m-d H:i:s'), $id]);
        if ($store) $store->log($actor, 'command_' . $status, ['action' => $row['action'], 'summary' => $row['summary'], 'result' => $result]);
        return ['status' => $status, 'result' => $result, 'summary' => $row['summary']];
    }

    private function doWrite(string $name, array $p, int $actor): array
    {
        if ($name === 'add_backlog') {
            $bid = (new OpsAdvisor($this->db))->addBacklog(['source' => 'owner_chat', 'service' => $p['service'], 'problem' => $p['problem'], 'improvement' => $p['improvement'] ?? '', 'severity' => $p['severity'] ?? 'medium', 'needs_approval' => 1]);
            return ['message' => 'اتضاف بند #' . $bid . ' في قايمة التطوير (Platform & Dev Advisor).'];
        }
        $u = $this->resolveCustomer((string) $p['customer']);
        $uid = (int) $u['id'];
        switch ($name) {
            case 'extend_trial':
                $sub = $this->db->query("SELECT id, trial_ends_at FROM subscriptions WHERE user_id = ? AND status = 'trialing' ORDER BY id DESC LIMIT 1", [(int) ($u['owner_user_id'] ?: $uid)])[0] ?? null;
                if (!$sub) throw new InvalidArgumentException('العميل ده مش في تجربة شغالة. استخدم «منح باقة» بدل المدّ.');
                $from = max(time(), strtotime(($sub['trial_ends_at'] ?: 'now') . ' UTC'));
                $to = gmdate('Y-m-d H:i:s', $from + (int) $p['days'] * 86400);
                $this->db->query('UPDATE subscriptions SET trial_ends_at = ? WHERE id = ?', [$to, (int) $sub['id']]);
                return ['message' => 'التجربة اتمدّت لحد ' . substr($to, 0, 10) . '.'];
            case 'grant_plan':
                $r = (new ComplimentaryGrant($this->db))->grant($uid, (string) $p['plan'], (int) $p['days'], $actor);
                return ['message' => 'اتفعّلت الباقة مجانًا لحد ' . substr((string) ($r['ends_at'] ?? ''), 0, 10) . '.'];
            case 'suspend_user':
            case 'activate_user':
                if ($uid === $actor) throw new InvalidArgumentException('مينفعش تغيّر حالة حسابك');
                if (class_exists('AdminAccess') && AdminAccess::isPrimaryOwner(['id' => $uid])) throw new InvalidArgumentException('ده حساب المالك الأساسي');
                $this->db->query('UPDATE users SET status = ? WHERE id = ?', [$name === 'suspend_user' ? 'suspended' : 'active', $uid]);
                return ['message' => $name === 'suspend_user' ? 'الحساب اتوقف.' : 'الحساب اتفعّل.'];
            case 'email_customer':
                $res = (new Mailer())->context('ai_ceo_owner', $uid)->send($u['email'], (string) ($u['company_name'] ?: $u['email']), (string) $p['subject'], nl2br(htmlspecialchars((string) $p['body'], ENT_QUOTES, 'UTF-8')));
                if (empty($res['success'])) throw new RuntimeException('الإيميل ماتبعتش: ' . ($res['error'] ?? 'خطأ في الإرسال'));
                return ['message' => 'الإيميل اتبعت لـ ' . $u['email'] . '.'];
        }
        throw new InvalidArgumentException('إجراء غير مدعوم');
    }
}
