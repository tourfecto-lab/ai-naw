<?php

/**
 * Tourfecto - ملخص المالك اليومي (رسالة واحدة قصيرة بالمصري)
 *
 *  - إيه اللي اشتغل لوحده، إيه اللي اتصلّح، إيه اللي اتحمى تلقائيًا.
 *  - قايمة مرقمة بس باللي محتاج قرارك أنت، ومعاها الصفحة/الإجراء بالظبط.
 *  - لو مفيش حاجة محتاجاك: مفيش رسالة خالص (صمت). الصفحة الرئيسية للأدمن بتعرض نفس المحتوى دايمًا.
 *  - القنوات: نفس قنوات تنبيهات الأدمن (إيميل + واتساب المالك) عن طريق AdminAlertService::deliver.
 *  - ساعات الهدوء (الافتراضي 22→8 بتوقيت القاهرة): مفيش إرسال، والملخص بيتبعت أول دورة بعدها، ومرة واحدة في اليوم.
 *  - مبيبعتش أي رسالة لعملاء ومبيعملش أي تغيير: قراءة وتجميع بس.
 */
class OwnerDigestService
{
    /** فحوصات warn بتتحسب "محتاجة المالك". الباقي (معلومات) مابيتعرضش في الملخص */
    private const OWNER_WARN = [
        'integrations_required', 'integrations_broken', 'mail_config', 'mail_delivery', 'payments_failed', 'past_due',
        'migrations', 'enums', 'outreach_approval', 'outreach_smtp', 'customer_messages', 'queue_failures', 'queue_lag',
        'cron_jobs', 'scheduler', 'scheduler_runtime', 'disk', 'integrations_owner_choice', 'admin_2fa', 'automation_recipes', 'platform_cost',
    ];
    /** قرارات مالك مش مشكلة: بتتذكّر مرة في الأسبوع بس في الرسالة (لكن دايمًا ظاهرة في الصفحة الرئيسية) */
    private const WEEKLY = ['integrations_owner_choice'];
    private const LINKS = [
        'platform_cost' => '/admin/platform-cost',
        'integrations_required' => '/admin/integrations', 'integrations_broken' => '/admin/integrations', 'integrations_owner_choice' => '/admin/integrations',
        'mail_config' => '/admin/integrations', 'mail_delivery' => '/admin/emails', 'payments_failed' => '/admin/billing-ops', 'past_due' => '/admin/billing-ops',
        'migrations' => '/admin/health', 'enums' => '/admin/health', 'outreach_approval' => '/admin/growth', 'outreach_smtp' => '/admin/growth',
        'queue_failures' => '/admin/system', 'queue_lag' => '/admin/health', 'cron_jobs' => '/admin/health', 'scheduler' => '/admin/health',
        'scheduler_runtime' => '/admin/health', 'disk' => '/admin/health', 'customer_messages' => '/admin/health', 'admin_2fa' => '/admin/role-review', 'automation_recipes' => '/admin/health',
    ];

    private Database $db;
    private $sender;
    private ?int $now;

    /** @param callable|null $sender function(string $subject, string $html, string $text): array  (للاختبار بدل الإرسال الحقيقي) */
    public function __construct(?Database $db = null, ?callable $sender = null, ?int $now = null)
    {
        $this->db = $db ?: Database::getInstance();
        $this->sender = $sender;
        $this->now = $now;
    }

    private function now(): int
    {
        return $this->now ?? time();
    }

    // ------------------------------------------------------------------ التجميع

    public function collect(?array $health = null): array
    {
        $health = $health ?? (new PlatformHealthService($this->db))->report();
        $heal = new SelfHealService($this->db);
        $loops = [];
        try {
            $loops = (new ErrorLoopDetector())->loops($this->now());
        } catch (Throwable $e) {
            error_log('[OwnerDigest] loops: ' . $e->getMessage());
        }
        $journal = [];
        try {
            $journal = (new AutopilotJournal())->recent(24);
        } catch (Throwable $e) {
            error_log('[OwnerDigest] journal: ' . $e->getMessage());
        }
        $q = $this->db->query("SELECT COALESCE(SUM(status='completed' AND completed_at >= DATE_SUB(NOW(), INTERVAL 1 DAY)),0) done FROM jobs")[0] ?? [];
        $auto = $this->db->query("SELECT COUNT(*) v FROM admin_alerts WHERE status = 'resolved' AND resolved_by IS NULL AND resolved_at >= DATE_SUB(NOW(), INTERVAL 1 DAY)")[0] ?? [];
        $outreach = null;
        try {
            $outreach = (new PlatformOutreachService($this->db->getConnection()))->dailySummary();
        } catch (Throwable $e) {
            error_log('[OwnerDigest] outreach: ' . $e->getMessage());
        }
        $automation = null;
        try {
            $automation = (new AutomationRecipeEngine($this->db))->platformSummary();
        } catch (Throwable $e) {
            error_log('[OwnerDigest] automation: ' . $e->getMessage());
        }
        $costLine = '';
        try {
            $costLine = (string) CostReport::summaryLine();
        } catch (Throwable $e) {
            error_log('[OwnerDigest] cost: ' . $e->getMessage());
        }
        return self::compose([
            'cost_line' => $costLine,
            'automation' => $automation,
            'outreach' => $outreach,
            'health' => $health,
            'loops' => $loops,
            'journal' => $journal,
            'parked' => $heal->parkedCount(),
            'queue_done' => (int) ($q['done'] ?? 0),
            'alerts_auto_resolved' => (int) ($auto['v'] ?? 0),
        ], $this->now());
    }

    /** دالة نقية (للاختبار): مدخلات جاهزة → محتوى الملخص */
    public static function compose(array $in, ?int $now = null): array
    {
        $now = $now ?? time();
        $isWeeklyDay = (int) date('w', $now) === 0; // الأحد
        $health = $in['health'] ?? ['sections' => []];
        $items = [];
        $protected = [];
        $cronOk = 0;
        $cronTotal = 0;

        foreach ($health['sections'] ?? [] as $sec) {
            foreach ($sec['jobs'] ?? [] as $j) {
                if (!empty($j['enabled'])) {
                    $cronTotal++;
                    $cronOk += $j['status'] === 'ok' ? 1 : 0;
                }
            }
            foreach ($sec['checks'] ?? [] as $c) {
                $key = (string) $c['key'];
                if ($c['status'] === 'protected') {
                    $protected[] = $c['label'] . ': ' . $c['message'];
                    continue;
                }
                if (!empty($c['loop'])) {
                    continue; // الحلقات بتتعرض لوحدها بشكل أوضح تحت
                }
                $owner = $c['status'] === 'fail' || ($c['status'] === 'warn' && in_array($key, self::OWNER_WARN, true));
                if (!$owner) {
                    continue;
                }
                $items[] = [
                    'key' => $key,
                    'severity' => $c['status'] === 'fail' ? 'critical' : 'warning',
                    'title' => $c['label'] . ': ' . $c['message'],
                    'action' => (string) ($c['action'] ?? ''),
                    'link' => self::LINKS[$key] ?? '/admin/health',
                    'weekly' => in_array($key, self::WEEKLY, true),
                ];
            }
        }
        foreach ($in['loops'] ?? [] as $l) {
            $items[] = [
                'key' => 'errorloop.' . $l['key'],
                'severity' => 'critical',
                'title' => 'غلط واحد بيتكرر ' . $l['count'] . ' مرة في الساعة (' . mb_substr($l['message'] !== '' ? $l['message'] : $l['sample'], 0, 90) . ') في ' . $l['area'],
                'action' => 'ابعت لمبرمجك اسم المكان ده؛ مش هيتصلّح لوحده.',
                'link' => '/admin/errors',
                'weekly' => false,
            ];
        }
        if (($in['parked'] ?? 0) > 0) {
            $items[] = [
                'key' => 'parked_jobs', 'severity' => 'warning',
                'title' => (int) $in['parked'] . ' مهمة خلفية اتركنت ومش هتتعاد تلقائيًا (ممكن تبعت رسالة أو تلمس فلوس أو الغلط دائم)',
                'action' => 'افتح الصفحة وشوف السبب جنب كل مهمة.', 'link' => '/admin/system', 'weekly' => false,
            ];
        }

        // الأخطر الأول
        usort($items, fn ($a, $b) => ($a['severity'] === 'critical' ? 0 : 1) <=> ($b['severity'] === 'critical' ? 0 : 1));
        $all = $items;
        $send = array_values(array_filter($items, fn ($i) => !$i['weekly'] || $isWeeklyDay));
        foreach ($send as $n => &$i) {
            $i['n'] = $n + 1;
        }
        unset($i);

        $ran = [];
        if ($cronTotal) {
            $ran[] = "المنظّم شغّل {$cronOk} من {$cronTotal} مهمة مجدولة بنجاح";
        }
        if (($in['queue_done'] ?? 0) > 0) {
            $ran[] = (int) $in['queue_done'] . ' مهمة خلفية خلصت آخر 24 ساعة';
        }
        $fixed = [];
        foreach ($in['journal'] ?? [] as $r) {
            $fixed[] = (string) $r['text'];
        }
        if (($in['alerts_auto_resolved'] ?? 0) > 0) {
            $fixed[] = (int) $in['alerts_auto_resolved'] . ' تنبيه اتقفل لوحده بعد ما المشكلة اتحلت';
        }

        $o = $in['outreach'] ?? null;
        $outreachLine = is_array($o)
            ? '📧 التسويق بالإيميل (آخر 24 ساعة): اتبعت ' . (int) $o['sent'] . ' · اتأجّل من المزوّد ' . (int) $o['deferred'] . ' · راجع ' . (int) $o['bounced'] . ' · الحد الحالي ' . (int) $o['limit'] . ' · حد بكرة ' . (int) $o['tomorrow_limit']
            : '';
        $a = $in['automation'] ?? null;
        $automationLine = is_array($a) && !empty($a['ready']) && ($a['sent_24h'] + $a['skipped_24h'] + $a['failed_24h'] + count($a['paused'])) > 0
            ? '⚙️ وصفات الأتمتة (آخر 24 ساعة): اتنفّذ ' . (int) $a['sent_24h'] . ' · اتخطى ' . (int) $a['skipped_24h'] . ' · فشل ' . (int) $a['failed_24h'] . ' · موقوفة بقاطع الأمان ' . count($a['paused']) . ' · فيها أخطاء ' . (int) $a['with_errors']
            : '';
        $text = self::render($ran, $fixed, array_values(array_unique($protected)), $send, trim($outreachLine . ($outreachLine !== '' && $automationLine !== '' ? "\n" : '') . $automationLine . ((string) ($in['cost_line'] ?? '') !== '' ? "\n" . $in['cost_line'] : '')));
        return [
            'generated_at' => gmdate('Y-m-d H:i:s', $now),
            'ran' => $ran,
            'fixed' => $fixed,
            'protected' => array_values(array_unique($protected)),
            'outreach_line' => $outreachLine,
            'automation_line' => $automationLine,
            'cost_line' => (string) ($in['cost_line'] ?? ''),
            'needs_owner' => $send,          // اللي هيتبعت
            'needs_owner_all' => $all,       // اللي ظاهر في الصفحة الرئيسية (شامل التذكيرات الأسبوعية)
            'has_items' => count($send) > 0, // false = صمت
            'text' => $text,
        ];
    }

    private static function render(array $ran, array $fixed, array $protected, array $items, string $outreachLine = ''): string
    {
        $o = ["صباح الخير 👋 ملخص Tourfecto"];
        if ($outreachLine !== '') {
            $o[] = $outreachLine;
        }
        if ($ran) {
            $o[] = "✅ اشتغل لوحده: " . implode(' · ', $ran);
        }
        if ($fixed) {
            $o[] = "🔧 اتصلّح: " . implode(' · ', array_slice($fixed, 0, 4));
        }
        if ($protected) {
            $o[] = "🛡 اتحمى تلقائيًا (مش مشكلة): " . implode(' · ', array_slice($protected, 0, 3));
        }
        $o[] = $items ? "🙋 محتاج قرارك (" . count($items) . "):" : "مفيش حاجة محتاجاك النهارده.";
        $base = rtrim(defined('APP_URL') ? APP_URL : '', '/');
        foreach ($items as $i) {
            $o[] = $i['n'] . ') ' . $i['title'] . ($i['action'] !== '' ? "\n   ← " . $i['action'] : '') . "\n   " . $base . $i['link'];
        }
        return implode("\n", $o);
    }

    // ------------------------------------------------------------------ الإرسال

    /** ساعات الهدوء (دالة نقية): from→to، ممكن تلف نص الليل */
    public static function isQuietHour(int $hour, int $from, int $to): bool
    {
        if ($from === $to) {
            return false;
        }
        return $from < $to ? ($hour >= $from && $hour < $to) : ($hour >= $from || $hour < $to);
    }

    private function setting(string $k, string $d): string
    {
        try {
            return (new SystemSettingsService())->get($k, $d);
        } catch (Throwable $e) {
            return $d;
        }
    }

    /**
     * الكرون (كل نص ساعة بالنهار). بيبعت مرة واحدة في اليوم، وبس لو فيه حاجة محتاجاك، وبره ساعات الهدوء.
     * @return array{sent:bool,reason:string,items:int}
     */
    public function runDaily(?array $health = null): array
    {
        if ($this->setting('owner_digest_enabled', '1') === '0') {
            return ['sent' => false, 'reason' => 'disabled', 'items' => 0];
        }
        try {
            $tz = new DateTimeZone($this->setting('owner_digest_timezone', 'Africa/Cairo') ?: 'Africa/Cairo');
        } catch (Throwable $e) {
            $tz = new DateTimeZone('Africa/Cairo');
        }
        $local = (new DateTimeImmutable('@' . $this->now()))->setTimezone($tz);
        $quietFrom = (int) $this->setting('owner_quiet_from', '22');
        $quietTo = (int) $this->setting('owner_quiet_to', '8');
        if (self::isQuietHour((int) $local->format('G'), $quietFrom, $quietTo)) {
            return ['sent' => false, 'reason' => 'quiet_hours', 'items' => 0];
        }
        $today = $local->format('Y-m-d');
        if ($this->setting('owner_digest_last_sent', '') === $today) {
            return ['sent' => false, 'reason' => 'already_sent_today', 'items' => 0];
        }
        $d = $this->collect($health);
        if (!$d['has_items']) {
            return ['sent' => false, 'reason' => 'nothing_needs_owner', 'items' => 0];
        }
        $html = '<div dir="rtl" style="font-family:Tahoma,Arial;max-width:600px;white-space:pre-line;line-height:1.8">' . htmlspecialchars($d['text']) . '</div>';
        $subject = '🙋 ' . count($d['needs_owner']) . ' حاجة محتاجة قرارك - Tourfecto';
        $r = $this->sender
            ? ($this->sender)($subject, $html, $d['text'])
            : (new AdminAlertService($this->db))->deliver($subject, $html, $d['text']);
        $ok = !empty($r['sent']);
        if ($ok) {
            (new SystemSettingsService())->set('owner_digest_last_sent', $today);
        }
        return ['sent' => $ok, 'reason' => $ok ? 'sent' : 'delivery_failed', 'items' => count($d['needs_owner'])];
    }
}
