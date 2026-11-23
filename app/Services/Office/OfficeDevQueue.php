<?php

/**
 * المكتب - الهندسة: طابور تذاكر التطوير. بيتملي من إشارات حقيقية (أخطاء متكررة، فحوصات صحة فاشلة، مهام فاشلة، مشاكل مبلّغ عنها في الدعم،
 * أسئلة مركز المساعدة اللي ملهاش إجابة، فجوات خارطة الطريق، وقوع جودة خدمة) وبيتصدّر JSON + brief ماركداون لـ coding agent.
 * دورة الحياة: new → triaged → in_progress → in_review → shipped → verified | wontfix. أي fix لازم يتحدّد فيه commit/branch ويتحقق منه بإعادة فحص الجودة.
 *
 * ضوابط (docs/ops/OFFICE_DEV_LOOP_AR.md): ما بنلمسش شاشات/صلاحيات Meta وGoogle، ولا إعدادات/قاعدة الإنتاج، وكل إصلاح لازم له اختبار.
 */
class OfficeDevQueue
{
    public const STATUSES = ['new' => 'جديدة', 'triaged' => 'اتفرزت', 'in_progress' => 'شغّالة', 'in_review' => 'في المراجعة', 'shipped' => 'اتشحنت', 'verified' => 'اتحقق منها', 'wontfix' => 'مش هتتصلّح'];
    public const OPEN = ['new', 'triaged', 'in_progress', 'in_review'];
    public const SEVERITY_ORDER = ['critical' => 0, 'high' => 1, 'medium' => 2, 'low' => 3];
    /** @var callable|null للاختبارات: يرجّع تقرير الصحة */
    public static $healthProvider = null;

    /** المالك المقترح لكل مجال */
    private const OWNER = ['ops' => 'sre', 'db' => 'dba', 'frontend' => 'frontend_dev', 'qa' => 'qa_test', 'backend' => 'backend_dev'];

    public static function available(): bool
    {
        return OfficeStore::available() && OfficeStore::tableExists('office_dev_tickets');
    }

    /**
     * يضيف تذكرة (مرة واحدة لكل signature). @return int|null id لو اتعملت جديدة
     */
    public static function add(string $signature, string $title, array $evidence, string $severity, ?string $service, string $source, string $fix = '', ?string $owner = null, ?string $qaService = null, ?int $qaBefore = null): ?int
    {
        if (!self::available()) {
            return null;
        }
        $severity = isset(self::SEVERITY_ORDER[$severity]) ? $severity : 'medium';
        $now = date('Y-m-d H:i:s', OfficeStore::now());
        try {
            $id = (int) Database::getInstance()->query(
                'INSERT IGNORE INTO office_dev_tickets (signature, title, evidence, severity, service, source, suggested_fix, status, owner_employee, qa_service, qa_score_before, created_at, updated_at)
                 VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?)',
                [mb_substr($signature, 0, 190), mb_substr($title, 0, 255), json_encode($evidence, JSON_UNESCAPED_UNICODE), $severity, $service, $source, mb_substr($fix, 0, 2000), 'new', $owner, $qaService, $qaBefore, $now, $now]
            );
            return $id > 0 ? $id : null;
        } catch (Throwable $e) {
            error_log('[OfficeDevQueue] add: ' . $e->getMessage());
            return null;
        }
    }

    public static function ownerFor(string $area): string
    {
        return self::OWNER[$area] ?? 'backend_dev';
    }

    /**
     * يجمّع الإشارات الحقيقية ويفتح تذاكر جديدة. @return int عدد التذاكر الجديدة
     */
    public static function collect(): int
    {
        if (!self::available()) {
            return 0;
        }
        $n = 0;
        $week = date('o-\WW', OfficeStore::now());
        $day = date('Y-m-d', OfficeStore::now());
        // 1) فحوصات الصحة الفاشلة
        try {
            $rep = self::$healthProvider ? (self::$healthProvider)() : (class_exists('PlatformHealthService') ? (new PlatformHealthService())->report() : null);
            foreach ((array) ($rep['sections'] ?? []) as $sec => $s) {
                foreach ((array) ($s['checks'] ?? []) as $c) {
                    if (($c['status'] ?? '') !== 'fail') {
                        continue;
                    }
                    $area = in_array($sec, ['database'], true) ? 'db' : 'ops';
                    $n += self::add('health:' . $sec . ':' . ($c['key'] ?? 'x') . ':' . $week, 'فحص صحة فاشل: ' . ($c['label'] ?? $sec), ['message' => $c['message'] ?? '', 'section' => $sec], 'high', (string) $sec, 'health', (string) ($c['action'] ?? ''), self::ownerFor($area)) ? 1 : 0;
                }
            }
        } catch (Throwable $e) {
        }
        // 2) حلقات الأخطاء
        try {
            if (class_exists('ErrorLoopDetector') && class_exists('ErrorLogService')) {
                foreach ((new ErrorLoopDetector(new ErrorLogService(dirname(__DIR__, 3) . '/storage/logs')))->loops() as $l) {
                    $n += self::add('errloop:' . md5((string) ($l['message'] ?? '')) . ':' . $day, 'خطأ بيتكرر ' . (int) ($l['count'] ?? 0) . ' مرة: ' . mb_substr((string) ($l['message'] ?? ''), 0, 100), ['area' => $l['area'] ?? '', 'count' => $l['count'] ?? 0], 'high', (string) ($l['area'] ?? 'app'), 'errors', 'افتح سجل الأخطاء ولاقي مصدر الخطأ وصلّحه مع اختبار.', 'backend_dev') ? 1 : 0;
                }
            }
        } catch (Throwable $e) {
        }
        // 3) مهام خلفية فاشلة (مجمّعة بالـ class)
        foreach (OfficeStore::rows("SELECT job_class, COUNT(*) c, MAX(last_error) e FROM jobs WHERE status = 'failed' AND created_at >= DATE_SUB(NOW(), INTERVAL 24 HOUR) GROUP BY job_class HAVING COUNT(*) >= 3 LIMIT 10") as $j) {
            $n += self::add('job:' . $j['job_class'] . ':' . $day, 'مهمة ' . $j['job_class'] . ' فشلت ' . (int) $j['c'] . ' مرة آخر 24 ساعة', ['last_error' => mb_substr((string) $j['e'], 0, 300)], 'medium', 'jobs', 'jobs', 'راجع last_error وصلّح سبب الفشل.', 'backend_dev') ? 1 : 0;
        }
        // 4) مشاكل تقنية مبلّغ عنها من العملاء
        foreach (OfficeStore::rows("SELECT id, subject FROM support_tickets WHERE category = 'problem' AND status = 'open' AND created_at >= DATE_SUB(NOW(), INTERVAL 7 DAY) ORDER BY id DESC LIMIT 10") as $t) {
            $n += self::add('support:' . (int) $t['id'], 'مشكلة من عميل (تذكرة #' . (int) $t['id'] . '): ' . mb_substr((string) $t['subject'], 0, 120), ['support_ticket' => (int) $t['id']], 'medium', 'support', 'support', 'اقرا التذكرة وكرّر المشكلة واكتب لها اختبار.', 'backend_dev') ? 1 : 0;
        }
        // 5) ميزات ناقصة: أسئلة المساعدة اللي ملهاش إجابة
        $gaps = OfficeStore::rows("SELECT question, COUNT(*) c FROM help_assistant_log WHERE matched = 0 AND created_at >= DATE_SUB(NOW(), INTERVAL 14 DAY) GROUP BY question HAVING COUNT(*) >= 3 ORDER BY c DESC LIMIT 5");
        foreach ($gaps as $g) {
            $n += self::add('helpgap:' . md5((string) $g['question']), 'سؤال متكرر ملوش إجابة: ' . mb_substr((string) $g['question'], 0, 120), ['asked' => (int) $g['c']], 'low', 'help', 'help', 'أضف مقالًا في مركز المساعدة أو ميزة لو السؤال بيدل على نقص.', 'frontend_dev') ? 1 : 0;
        }
        // 6) خارطة الطريق (أقسام مش مقفولة بـ 🔒)، أقصى 3 تذاكر
        $road = dirname(__DIR__, 3) . '/docs/product/FEATURE_ROADMAP_AR.md';
        $openRoad = (int) OfficeStore::value("SELECT COUNT(*) FROM office_dev_tickets WHERE source = 'roadmap' AND status IN ('new','triaged','in_progress','in_review')");
        if (is_file($road) && $openRoad < 3) {
            $made = $openRoad;
            foreach (preg_split('/\R/u', (string) file_get_contents($road)) as $line) {
                if ($made >= 3) {
                    break;
                }
                if (preg_match('/^##\s+\d+\.\s+(.+)$/u', $line, $m) && mb_strpos($m[1], '🔒') === false) {
                    if (self::add('roadmap:' . md5($m[1]), 'فجوات خارطة الطريق: ' . trim($m[1]), ['doc' => 'docs/product/FEATURE_ROADMAP_AR.md'], 'low', 'roadmap', 'roadmap', 'افتح القسم في الملف وخد أول بند "ناقص/مقترح" غير مقفول.', 'eng_manager')) {
                        $n++;
                        $made++;
                    }
                }
            }
        }
        return $n;
    }

    /** @return array{ok:bool,error?:string,verified?:bool,message?:string} */
    public static function setStatus(int $id, string $status, ?string $commit = null, ?string $branch = null): array
    {
        if (!isset(self::STATUSES[$status])) {
            return ['ok' => false, 'error' => 'حالة غير معروفة'];
        }
        $t = self::get($id);
        if (!$t) {
            return ['ok' => false, 'error' => 'التذكرة مش موجودة'];
        }
        if ($status === 'shipped' && !$commit && !$t['commit_ref']) {
            return ['ok' => false, 'error' => 'لازم تحدد commit للتذكرة اللي اتشحنت'];
        }
        $commit = $commit !== null ? preg_replace('/[^A-Za-z0-9._\-\/]/', '', $commit) : null;
        $branch = $branch !== null ? preg_replace('/[^A-Za-z0-9._\-\/]/', '', $branch) : null;
        Database::getInstance()->query(
            'UPDATE office_dev_tickets SET status = ?, commit_ref = COALESCE(NULLIF(?, \'\'), commit_ref), branch = COALESCE(NULLIF(?, \'\'), branch), updated_at = ? WHERE id = ?',
            [$status, $commit, $branch, date('Y-m-d H:i:s', OfficeStore::now()), $id]
        );
        if ($status === 'shipped' && !empty($t['qa_service'])) {
            return self::verify($id);
        }
        return ['ok' => true];
    }

    /** بعد shipped: يعيد فحص الجودة، ولو الدرجة بقت ≥ الهدف أو اتحسّنت يحوّلها verified */
    public static function verify(int $id): array
    {
        $t = self::get($id);
        if (!$t || empty($t['qa_service'])) {
            return ['ok' => false, 'error' => 'مفيش خدمة جودة مربوطة'];
        }
        $r = OfficeQaRunner::evaluate((string) $t['qa_service']);
        $before = $t['qa_score_before'] === null ? null : (int) $t['qa_score_before'];
        $better = $r['score'] !== null && ($r['score'] >= OfficeQaRunner::TARGET || ($before !== null && $r['score'] > $before));
        if ($better) {
            Database::getInstance()->query("UPDATE office_dev_tickets SET status = 'verified', updated_at = NOW() WHERE id = ?", [$id]);
            OfficeQaRunner::run((string) $t['qa_service']);
        }
        return ['ok' => true, 'verified' => $better, 'message' => 'الدرجة بعد الإصلاح: ' . ($r['score'] ?? '—') . ' (قبل: ' . ($before ?? '—') . ')'];
    }

    public static function get(int $id): ?array
    {
        $r = OfficeStore::one('SELECT * FROM office_dev_tickets WHERE id = ?', [$id]);
        return $r ? self::shape($r) : null;
    }

    private static function shape(array $r): array
    {
        $r['id'] = (int) $r['id'];
        $r['evidence'] = json_decode((string) $r['evidence'], true) ?: [];
        $r['status_label'] = self::STATUSES[$r['status']] ?? $r['status'];
        return $r;
    }

    /** @return array<int,array<string,mixed>> */
    public static function list(string $status = 'open', int $limit = 100): array
    {
        $where = $status === 'open' ? "status IN ('new','triaged','in_progress','in_review')" : (isset(self::STATUSES[$status]) ? 'status = ' . Database::getInstance()->getConnection()->quote($status) : '1=1');
        $rows = OfficeStore::rows("SELECT * FROM office_dev_tickets WHERE {$where} ORDER BY FIELD(severity,'critical','high','medium','low'), id ASC LIMIT " . max(1, min(300, $limit)));
        return array_map([self::class, 'shape'], $rows);
    }

    public static function top(): ?array
    {
        $r = OfficeStore::one("SELECT * FROM office_dev_tickets WHERE status IN ('new','triaged') ORDER BY FIELD(severity,'critical','high','medium','low'), id ASC LIMIT 1");
        return $r ? self::shape($r) : null;
    }

    /** يكتب storage/office/dev_queue.json + dev_brief.md للـ coding agent. @return array{json:string,md:string,count:int} */
    public static function export(?string $dir = null): array
    {
        $dir = $dir ?: dirname(__DIR__, 3) . '/storage/office';
        if (!is_dir($dir)) {
            @mkdir($dir, 0755, true);
        }
        $open = self::list('open', 200);
        $payload = [
            'generated_at' => date('c', OfficeStore::now()),
            'guardrails' => ['لا تلمس شاشات/صلاحيات/webhooks Meta وGoogle ولا الخصوصية والشروط', 'لا تغيّر إعدادات أو قاعدة بيانات الإنتاج', 'كل إصلاح لازم له اختبار PHPUnit', 'اشتغل على branch جديد وماتعملش push/merge لـ main'],
            'tickets' => array_map(static fn ($t) => array_intersect_key($t, array_flip(['id', 'title', 'severity', 'service', 'source', 'status', 'owner_employee', 'suggested_fix', 'evidence', 'branch', 'commit_ref'])), $open),
        ];
        $json = $dir . '/dev_queue.json';
        file_put_contents($json, json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT));
        $md = "# طابور تذاكر التطوير\n\nتاريخ: " . $payload['generated_at'] . "\n\n## ضوابط\n";
        foreach ($payload['guardrails'] as $g) {
            $md .= '- ' . $g . "\n";
        }
        $md .= "\n## التذاكر المفتوحة (" . count($open) . ")\n";
        foreach ($open as $t) {
            $md .= "\n### #{$t['id']} [{$t['severity']}] {$t['title']}\n- الخدمة: " . ($t['service'] ?: '-') . ' | المصدر: ' . $t['source'] . ' | الحالة: ' . $t['status'] . "\n- الإصلاح المقترح: " . ($t['suggested_fix'] ?: '-') . "\n- أدلة: " . json_encode($t['evidence'], JSON_UNESCAPED_UNICODE) . "\n";
        }
        $mdFile = $dir . '/dev_brief.md';
        file_put_contents($mdFile, $md);
        return ['json' => $json, 'md' => $mdFile, 'count' => count($open)];
    }

    /** لقطة للصباح: التذاكر اللي اتشحنت/اتحقق منها آخر 24 ساعة */
    public static function shippedSince(int $seconds = 86400): array
    {
        return OfficeStore::rows("SELECT id, title, status, commit_ref FROM office_dev_tickets WHERE status IN ('shipped','verified') AND updated_at >= ? ORDER BY updated_at DESC LIMIT 20", [date('Y-m-d H:i:s', OfficeStore::now() - $seconds)]);
    }
}
