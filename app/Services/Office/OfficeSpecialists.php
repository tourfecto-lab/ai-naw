<?php

/**
 * المكتب: موظفين محتاجين منطق خاص (مش مجرد عدّ). كلهم قواعد بس وقراءة بس، ومفيش أي نداء AI أو API خارجي.
 */

/** سكرتير المالك: بيجمّع قرارات اليوم في مهمة واحدة */
class OfficeSecretary extends OfficeEmployee
{
    public function generate(): array
    {
        $wait = (int) OfficeStore::value("SELECT COUNT(*) FROM office_tasks WHERE status = 'waiting_approval'");
        $urgent = (int) OfficeStore::value("SELECT COUNT(*) FROM office_tasks WHERE status IN ('new','in_progress') AND priority = 1");
        $tickets = (int) OfficeStore::value("SELECT COUNT(*) FROM office_dev_tickets WHERE status IN ('new','triaged') AND severity IN ('critical','high')");
        $shipped = count(OfficeDevQueue::shippedSince());
        if ($wait + $urgent + $tickets + $shipped === 0) {
            return [];
        }
        return [[
            'key' => 'daily-decisions:' . $this->bucket('day'),
            'title' => 'قرارات النهارده: ' . $wait . ' مستنية موافقتك، ' . $urgent . ' عاجلة',
            'why' => 'تجميع من كل الأقسام: مهام مستنية موافقتك (' . $wait . ')، مهام عاجلة مفتوحة (' . $urgent . ')، تذاكر هندسة عالية الخطورة (' . $tickets . ')، وتغييرات اتشحنت آخر 24 ساعة (' . $shipped . ').',
            'evidence' => ['مستنية موافقة' => $wait, 'عاجلة' => $urgent, 'تذاكر هندسة عالية' => $tickets, 'اتشحن' => $shipped],
            'action' => null, 'link' => '/admin/office', 'priority' => $wait + $urgent > 0 ? 1 : 2, 'due_hours' => 12,
        ]];
    }
}

/** الموارد البشرية: توازن الحمل + مراجعة أسبوعية للأقسام */
class OfficeHrManager extends OfficeEmployee
{
    public const OVERLOAD = 15;

    /** @return array<int,array{key:string,name:string,open:int,done7:int,state:string}> */
    public static function workload(): array
    {
        $out = [];
        $since = date('Y-m-d H:i:s', OfficeStore::now() - 7 * 86400);
        foreach (OfficeStaff::all() as $k => $e) {
            if (!$e['enabled']) {
                continue;
            }
            $open = (int) OfficeStore::value("SELECT COUNT(*) FROM office_tasks WHERE employee_key = ? AND status IN ('new','in_progress','waiting_approval')", [$k]);
            $done = (int) OfficeStore::value("SELECT COUNT(*) FROM office_tasks WHERE employee_key = ? AND status = 'done' AND completed_at >= ?", [$k, $since]);
            $created = (int) OfficeStore::value('SELECT COUNT(*) FROM office_tasks WHERE employee_key = ? AND created_at >= ?', [$k, $since]);
            $state = $open >= self::OVERLOAD ? 'overloaded' : ($open > 0 && $done === 0 ? 'stuck' : ($created === 0 && $open === 0 ? 'idle' : 'ok'));
            $out[] = ['key' => $k, 'name' => $e['name'], 'open' => $open, 'done7' => $done, 'state' => $state];
        }
        return $out;
    }

    public function generate(): array
    {
        $out = [];
        $w = self::workload();
        $over = array_filter($w, static fn ($x) => $x['state'] === 'overloaded');
        $stuck = array_filter($w, static fn ($x) => $x['state'] === 'stuck');
        $idle = array_filter($w, static fn ($x) => $x['state'] === 'idle');
        if ($over || $stuck) {
            $out[] = [
                'key' => 'workload:' . $this->bucket('week'),
                'title' => 'توازن الحمل: ' . count($over) . ' مضغوط، ' . count($stuck) . ' واقف',
                'why' => 'مضغوطين (' . self::OVERLOAD . '+ مهمة مفتوحة): ' . implode('، ', array_column($over, 'name')) . '. مفتوح من غير ولا إنجاز آخر أسبوع: ' . implode('، ', array_column($stuck, 'name')) . '. قلّل حصتهم اليومية أو اقفل المهام القديمة.',
                'evidence' => ['مضغوطين' => implode('، ', array_column($over, 'name')), 'واقفين' => implode('، ', array_column($stuck, 'name')), 'فاضيين' => implode('، ', array_column($idle, 'name'))],
                'action' => null, 'link' => '/admin/office', 'priority' => 2, 'due_hours' => 72,
            ];
        }
        // مراجعة أسبوعية للأقسام
        $since = date('Y-m-d H:i:s', OfficeStore::now() - 7 * 86400);
        $shipped = (int) OfficeStore::value("SELECT COUNT(*) FROM office_dev_tickets WHERE status IN ('shipped','verified') AND updated_at >= ?", [$since]);
        $verified = (int) OfficeStore::value("SELECT COUNT(*) FROM office_dev_tickets WHERE status = 'verified' AND updated_at >= ?", [$since]);
        $openTickets = (int) OfficeStore::value("SELECT COUNT(*) FROM office_dev_tickets WHERE status IN ('new','triaged','in_progress','in_review')");
        $improved = [];
        foreach (OfficeQaRunner::scorecard() as $c) {
            if ($c['score'] !== null && $c['previous'] !== null && $c['score'] > $c['previous']) {
                $improved[] = $c['label'] . ' (' . $c['previous'] . '→' . $c['score'] . ')';
            }
        }
        $out[] = [
            'key' => 'weekly-review:' . $this->bucket('week'),
            'title' => 'المراجعة الأسبوعية للأقسام',
            'why' => 'الهندسة: اتشحن ' . $shipped . ' (اتحقق منه ' . $verified . ') ومفتوح ' . $openTickets . '. خدمات اتحسّنت: ' . ($improved ? implode('، ', $improved) : 'لا يوجد') . '.',
            'evidence' => ['تذاكر اتشحنت' => $shipped, 'اتحقق منها' => $verified, 'تذاكر مفتوحة' => $openTickets, 'خدمات اتحسّنت' => $improved ? implode('، ', $improved) : '-'],
            'action' => null, 'link' => '/admin/office', 'priority' => 3, 'due_hours' => 96,
        ];
        return $out;
    }
}

/** رئيس النمو: قمع الأسبوع وأضعف مرحلة */
class OfficeGrowthHead extends OfficeEmployee
{
    public function generate(): array
    {
        $f = OfficeFunnel::weekly();
        $out = [];
        if ($f['leads'] > 0 && $f['weakest']) {
            $w = $f['weakest'];
            $out[] = [
                'key' => 'funnel-weekly:' . $this->bucket('week'),
                'title' => 'قمع النمو: أضعف مرحلة "' . $w['label'] . '" (' . $w['rate'] . '% مقابل ' . $w['benchmark'] . '%)',
                'why' => 'الأسبوع ده: ' . $f['leads'] . ' شركة ← ' . $f['contacted'] . ' اتواصل معاها ← ' . $f['replied'] . ' ردّت ← ' . $f['trials'] . ' تجربة ← ' . $f['paid'] . ' مدفوع. اللي يتغيّر: ' . $w['advice'],
                'evidence' => ['شركات' => $f['leads'], 'تواصل' => $f['contacted'], 'ردود' => $f['replied'], 'تجارب' => $f['trials'], 'مدفوع' => $f['paid']],
                'action' => null, 'link' => '/admin/growth', 'priority' => 2, 'due_hours' => 72,
            ];
        }
        $pending = (int) OfficeStore::value("SELECT COUNT(*) FROM platform_leads WHERE approved = 0 AND step = 0 AND status = 'new' AND track IS NOT NULL AND email IS NOT NULL");
        if ($pending > 0) {
            $cap = class_exists('OutreachCapacity') ? 'ضمن حدود OutreachCapacity والبوابة القانونية' : 'ضمن حدود الإرسال';
            $out[] = [
                'key' => 'daily-plan:' . $this->bucket('day'),
                'title' => 'خطة النمو اليومية: دفعة تواصل آمنة (' . min($pending, OfficeSalesManager::APPROVE_BATCH) . ' شركة)',
                'why' => 'عشان نزوّد المشتركين: اعتمد دفعة صغيرة النهارده (' . $cap . ')، وتابع التجارب، وذكّر المتروكين. المتاح للموافقة: ' . $pending . '.',
                'evidence' => ['مستنية موافقة' => $pending],
                'action' => ['type' => 'outreach_approve', 'payload' => ['limit' => OfficeSalesManager::APPROVE_BATCH]],
                'link' => '/admin/growth', 'priority' => 2, 'due_hours' => 24,
            ];
        }
        return $out;
    }
}

/** محسّن التحويل: تسجيلات ودفعات متروكة */
class OfficeConversionOptimizer extends OfficeEmployee
{
    public function generate(): array
    {
        $out = [];
        $unverified = OfficeStore::rows("SELECT u.id, u.email FROM users u WHERE " . self::CUSTOMER . " AND u.email_verified_at IS NULL AND u.created_at BETWEEN DATE_SUB(NOW(), INTERVAL 3 DAY) AND DATE_SUB(NOW(), INTERVAL 2 HOUR) LIMIT 30");
        if ($unverified) {
            $out[] = ['key' => 'abandoned-signups:' . $this->bucket('day'), 'title' => count($unverified) . ' تسجيل ماكملش تأكيد الإيميل',
                'why' => 'سجّلوا آخر 3 أيام وماأكّدوش الإيميل: أول نقطة فقد في الرحلة. راجع إن رسالة التأكيد بتوصل (مجلد السبام) وفكّر في تذكير.',
                'evidence' => ['العدد' => count($unverified)], 'action' => null, 'link' => '/admin/onboarding-funnel', 'priority' => 2, 'due_hours' => 24];
        }
        $checkout = (int) OfficeStore::value("SELECT COUNT(*) FROM invoices WHERE status = 'pending' AND created_at BETWEEN DATE_SUB(NOW(), INTERVAL 3 DAY) AND DATE_SUB(NOW(), INTERVAL 2 HOUR)");
        if ($checkout > 0) {
            $out[] = ['key' => 'abandoned-checkout:' . $this->bucket('day'), 'title' => $checkout . ' عملية دفع بدأت وماكملتش',
                'why' => 'فواتير معلقة من آخر 3 أيام: عملاء قريبين من الدفع. رسالة تذكير شخصية بترفع التحويل.',
                'evidence' => ['فواتير معلقة' => $checkout], 'action' => null, 'link' => '/admin/billing-ops', 'priority' => 2, 'due_hours' => 24];
        }
        $referrals = (int) OfficeStore::value("SELECT COUNT(*) FROM referrals WHERE status = 'pending' AND created_at < DATE_SUB(NOW(), INTERVAL 7 DAY)");
        if ($referrals > 0) {
            $out[] = ['key' => 'referrals-stuck:' . $this->bucket('week'), 'title' => $referrals . ' إحالة معلقة من أسبوع',
                'why' => 'عملاء جابوا عملاء ومكافأتهم لسه معلقة: متابعتها بتحفّز الإحالات الجاية.',
                'evidence' => ['إحالات' => $referrals], 'action' => null, 'link' => '/admin/billing-ops', 'priority' => 3, 'due_hours' => 72];
        }
        return $out;
    }
}

/** مسؤول النسخ الاحتياطي والبنية */
class OfficeInfraOfficer extends OfficeEmployee
{
    public function generate(): array
    {
        $dir = dirname(__DIR__, 3) . '/storage/backups';
        $files = glob($dir . '/db-*.sql.gz') ?: [];
        $latest = 0;
        foreach ($files as $f) {
            $latest = max($latest, (int) @filemtime($f));
        }
        $out = [];
        $age = $latest ? (OfficeStore::now() - $latest) / 3600 : null;
        if ($age === null || $age > 36) {
            $out[] = ['key' => 'backup-stale:' . $this->bucket('day'), 'title' => $age === null ? 'مفيش نسخة احتياطية للقاعدة' : 'آخر نسخة احتياطية من ' . round($age) . ' ساعة',
                'why' => 'النسخة الاحتياطية اليومية متأخرة أكتر من 36 ساعة: أي مشكلة دلوقتي ممكن تضيّع بيانات.',
                'evidence' => ['آخر نسخة' => $latest ? date('Y-m-d H:i', $latest) : 'لا يوجد', 'عدد النسخ' => count($files)],
                'action' => null, 'link' => '/admin/health', 'priority' => 1, 'due_hours' => 6];
        }
        return $out;
    }
}

/** محلل البيانات: KPIs أسبوعية */
class OfficeAnalyst extends OfficeEmployee
{
    public function generate(): array
    {
        $now = OfficeStore::now();
        $w = static function (string $sql, int $fromDays, int $toDays) use ($now): int {
            return (int) OfficeStore::value($sql, [date('Y-m-d H:i:s', $now - $fromDays * 86400), date('Y-m-d H:i:s', $now - $toDays * 86400)]);
        };
        $signups = "SELECT COUNT(*) FROM users WHERE role NOT IN ('admin','super_admin') AND created_at >= ? AND created_at < ?";
        $trials = "SELECT COUNT(*) FROM subscriptions WHERE trial_ends_at IS NOT NULL AND created_at >= ? AND created_at < ?";
        $paid = "SELECT COUNT(*) FROM subscriptions WHERE status = 'active' AND COALESCE(price,0) > 0 AND created_at >= ? AND created_at < ?";
        $s1 = $w($signups, 7, 0); $s0 = $w($signups, 14, 7);
        $t1 = $w($trials, 7, 0); $t0 = $w($trials, 14, 7);
        $p1 = $w($paid, 7, 0); $p0 = $w($paid, 14, 7);
        $d = static fn (int $a, int $b): string => $b === 0 ? ($a > 0 ? '+جديد' : '0%') : sprintf('%+d%%', (int) round(($a - $b) / $b * 100));
        return [[
            'key' => 'weekly-kpi:' . $this->bucket('week'),
            'title' => 'KPIs الأسبوع: ' . $s1 . ' تسجيل، ' . $t1 . ' تجربة، ' . $p1 . ' مدفوع',
            'why' => 'مقارنة بالأسبوع اللي قبله: تسجيلات ' . $d($s1, $s0) . '، تجارب ' . $d($t1, $t0) . '، مدفوع ' . $d($p1, $p0) . '.',
            'evidence' => ['تسجيلات' => $s1 . ' (قبلها ' . $s0 . ')', 'تجارب' => $t1 . ' (قبلها ' . $t0 . ')', 'مدفوع' => $p1 . ' (قبله ' . $p0 . ')'],
            'action' => null, 'link' => '/admin/metrics', 'priority' => 3, 'due_hours' => 96,
        ]];
    }
}

/** مسؤول الترجمة: مفاتيح ناقصة بين العربي والإنجليزي */
class OfficeI18nOfficer extends OfficeEmployee
{
    public function generate(): array
    {
        $dir = dirname(__DIR__, 2) . '/Lang';
        $ar = is_file($dir . '/ar.php') ? (array) (include $dir . '/ar.php') : [];
        $en = is_file($dir . '/en.php') ? (array) (include $dir . '/en.php') : [];
        if (!$ar || !$en) {
            return [];
        }
        $missingAr = array_diff_key($en, $ar);
        $missingEn = array_diff_key($ar, $en);
        $n = count($missingAr) + count($missingEn);
        if ($n === 0) {
            return [];
        }
        return [[
            'key' => 'i18n-gap:' . $this->bucket('week'),
            'title' => $n . ' مفتاح ترجمة ناقص بين العربي والإنجليزي',
            'why' => 'ناقص في العربي: ' . count($missingAr) . '، ناقص في الإنجليزي: ' . count($missingEn) . '. المفتاح الناقص بيظهر للعميل كنص إنجليزي/مفتاح خام.',
            'evidence' => ['أمثلة ناقصة عربي' => implode(', ', array_slice(array_keys($missingAr), 0, 5)), 'أمثلة ناقصة إنجليزي' => implode(', ', array_slice(array_keys($missingEn), 0, 5))],
            'action' => null, 'link' => null, 'priority' => 3, 'due_hours' => 168,
        ]];
    }
}

/** مالك تذاكر هندسة (مدير/باك/فرونت/QA/SRE/DBA): بيطلّع مهمة بالتذاكر الجديدة المملوكة له */
class OfficeDevOwner extends OfficeEmployee
{
    public function generate(): array
    {
        if (!OfficeDevQueue::available()) {
            return [];
        }
        $out = [];
        $rows = $this->key === 'eng_manager'
            ? OfficeStore::rows("SELECT id, title, severity FROM office_dev_tickets WHERE status = 'new' ORDER BY FIELD(severity,'critical','high','medium','low'), id LIMIT 10")
            : OfficeStore::rows("SELECT id, title, severity FROM office_dev_tickets WHERE owner_employee = ? AND status IN ('new','triaged','in_progress') ORDER BY FIELD(severity,'critical','high','medium','low'), id LIMIT 10", [$this->key]);
        foreach ($rows as $t) {
            $hot = in_array($t['severity'], ['critical', 'high'], true);
            $out[] = [
                'key' => 'ticket:' . (int) $t['id'], 'title' => 'تذكرة هندسة #' . (int) $t['id'] . ' [' . $t['severity'] . ']: ' . mb_substr((string) $t['title'], 0, 100),
                'why' => $this->key === 'eng_manager' ? 'تذكرة جديدة محتاجة فرز وتوزيع.' : 'تذكرة على مجالك: اشتغل عليها في branch وبالاختبار ثم حدّث حالتها (cron/office_dev_queue.php --mark).',
                'evidence' => ['تذكرة' => (int) $t['id'], 'الخطورة' => $t['severity']], 'action' => null, 'link' => '/admin/office#dev',
                'priority' => $hot ? 1 : 2, 'due_hours' => $hot ? 24 : 96,
            ];
        }
        return $out;
    }
}

/** رئيس جودة الخدمات: جولات أسبوعية + بطاقة الدرجات */
class OfficeQaLead extends OfficeEmployee
{
    public function generate(): array
    {
        $out = [];
        foreach (OfficeQaRunner::scorecard() as $c) {
            if ($c['score'] !== null && $c['score'] < $c['target']) {
                $out[] = [
                    'key' => 'qa-low:' . $c['service'] . ':' . $this->bucket('week'),
                    'title' => 'جودة ' . $c['label'] . ' ' . $c['score'] . '/100 (الهدف ' . $c['target'] . ')',
                    'why' => 'آخر جولة تحقق نزّلت الخدمة تحت الهدف، واتفتحت تذكرة هندسة تلقائيًا. بعد الشحن بنعيد الفحص ونحوّلها verified لو اتحسنت.',
                    'evidence' => ['الدرجة' => $c['score'], 'السابقة' => $c['previous'] ?? '-', 'آخر جولة' => $c['last_run']],
                    'action' => null, 'link' => '/admin/office#qa', 'priority' => $c['score'] < 40 ? 1 : 2, 'due_hours' => 96,
                ];
            }
        }
        return $out;
    }
}

/** قمع النمو الأسبوعي من بيانات حقيقية */
class OfficeFunnel
{
    private const STAGES = [
        'contacted' => ['label' => 'تواصل', 'benchmark' => 40, 'advice' => 'وافق على دفعات أكتر ضمن حد الإرسال، أو راجع إن الشركات عندها إيميل صالح (no_email).'],
        'replied' => ['label' => 'رد', 'benchmark' => 3, 'advice' => 'جرّب عنوان إيميل مختلف (A/B) وافتتاحية أقصر وأكتر تخصيصًا، وسجّل النتيجة في التجارب.'],
        'trials' => ['label' => 'تجربة', 'benchmark' => 15, 'advice' => 'بسّط رابط البدء وفعّل التجربة بدون كارت، وكلّم اللي ردّوا فورًا.'],
        'paid' => ['label' => 'مدفوع', 'benchmark' => 15, 'advice' => 'ركّز على تفعيل أول قيمة في أول 3 أيام، وتابع التجارب اللي بتخلص (مدير النجاح).'],
    ];

    /** @return array<string,mixed> */
    public static function weekly(): array
    {
        $since = date('Y-m-d H:i:s', OfficeStore::now() - 7 * 86400);
        $leads = (int) OfficeStore::value("SELECT COUNT(*) FROM platform_leads WHERE created_at >= ? AND status NOT IN ('invalid')", [$since]);
        $contacted = (int) OfficeStore::value("SELECT COUNT(*) FROM platform_leads WHERE created_at >= ? AND (step >= 1 OR status IN ('contacted','finished','replied','interested','signed_up'))", [$since]);
        $replied = (int) OfficeStore::value("SELECT COUNT(*) FROM platform_leads WHERE created_at >= ? AND status IN ('replied','interested','signed_up')", [$since]);
        $trials = (int) OfficeStore::value('SELECT COUNT(*) FROM subscriptions WHERE trial_ends_at IS NOT NULL AND created_at >= ?', [$since]);
        $paid = (int) OfficeStore::value("SELECT COUNT(*) FROM subscriptions WHERE status = 'active' AND COALESCE(price,0) > 0 AND created_at >= ?", [$since]);
        $chain = ['contacted' => [$contacted, $leads], 'replied' => [$replied, $contacted], 'trials' => [$trials, $replied], 'paid' => [$paid, $trials]];
        $rates = [];
        $weakest = null;
        $gap = 0.0;
        foreach ($chain as $k => [$num, $den]) {
            if ($den < 1) {
                continue;
            }
            $rate = round(100 * $num / $den, 1);
            $s = self::STAGES[$k];
            $rates[$k] = ['label' => $s['label'], 'rate' => $rate, 'benchmark' => $s['benchmark'], 'advice' => $s['advice']];
            $shortfall = ($s['benchmark'] - $rate) / max(1, $s['benchmark']);
            if ($rate < $s['benchmark'] && $shortfall > $gap) {
                $gap = $shortfall;
                $weakest = $rates[$k] + ['stage' => $k];
            }
        }
        return ['leads' => $leads, 'contacted' => $contacted, 'replied' => $replied, 'trials' => $trials, 'paid' => $paid, 'rates' => $rates, 'weakest' => $weakest];
    }
}

/** تجارب النمو (A/B): تسجيل ونتايج بسيطة (نسبة مقارنة، من غير ادّعاء دلالة إحصائية قبل عيّنة كفاية) */
class OfficeExperiments
{
    public const MIN_SAMPLE = 100;

    public static function create(string $employee, string $name, string $hypothesis, string $a, string $b): ?int
    {
        if (!OfficeStore::tableExists('office_experiments') || trim($name) === '') {
            return null;
        }
        return (int) Database::getInstance()->query(
            'INSERT INTO office_experiments (employee_key, name, hypothesis, variant_a, variant_b) VALUES (?,?,?,?,?)',
            [$employee, mb_substr($name, 0, 200), mb_substr($hypothesis, 0, 1000), mb_substr($a, 0, 255), mb_substr($b, 0, 255)]
        ) ?: null;
    }

    public static function record(int $id, string $variant, int $sent, int $wins): bool
    {
        if (!in_array($variant, ['a', 'b'], true) || $sent < 0 || $wins < 0 || $wins > $sent) {
            return false;
        }
        $col = $variant === 'a' ? ['a_sent', 'a_wins'] : ['b_sent', 'b_wins'];
        return Database::getInstance()->query("UPDATE office_experiments SET {$col[0]} = {$col[0]} + ?, {$col[1]} = {$col[1]} + ?, updated_at = NOW() WHERE id = ? AND status = 'running'", [$sent, $wins, $id]) > 0;
    }

    /** @return array{winner:?string,message:string} */
    public static function evaluate(array $e): array
    {
        $as = (int) $e['a_sent']; $bs = (int) $e['b_sent'];
        if ($as < self::MIN_SAMPLE || $bs < self::MIN_SAMPLE) {
            return ['winner' => null, 'message' => 'العيّنة لسه صغيرة (' . $as . ' / ' . $bs . ' من ' . self::MIN_SAMPLE . ').'];
        }
        $ra = $e['a_wins'] / $as; $rb = $e['b_wins'] / $bs;
        $p = ($e['a_wins'] + $e['b_wins']) / ($as + $bs);
        $se = sqrt(max(1e-9, $p * (1 - $p) * (1 / $as + 1 / $bs)));
        $z = abs($ra - $rb) / $se;
        if ($z < 1.96) {
            return ['winner' => null, 'message' => 'مفيش فرق مؤكد بعد (A ' . round($ra * 100, 1) . '% مقابل B ' . round($rb * 100, 1) . '%).'];
        }
        return ['winner' => $ra > $rb ? 'a' : 'b', 'message' => 'الفائز ' . strtoupper($ra > $rb ? 'a' : 'b') . ' (A ' . round($ra * 100, 1) . '% مقابل B ' . round($rb * 100, 1) . '%).'];
    }

    public static function conclude(int $id): array
    {
        $e = OfficeStore::one('SELECT * FROM office_experiments WHERE id = ?', [$id]);
        if (!$e) {
            return ['winner' => null, 'message' => 'التجربة مش موجودة'];
        }
        $r = self::evaluate($e);
        if ($r['winner'] !== null) {
            Database::getInstance()->query("UPDATE office_experiments SET status = 'done', conclusion = ?, updated_at = NOW() WHERE id = ?", [$r['message'], $id]);
        }
        return $r;
    }

    public static function all(): array
    {
        return OfficeStore::rows('SELECT * FROM office_experiments ORDER BY id DESC LIMIT 50');
    }
}
