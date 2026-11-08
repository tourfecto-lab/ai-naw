<?php

/**
 * Tourfecto - كشف حلقات الأخطاء (نفس الغلط بيتكرر مئات المرات)
 *
 * بدل ما الأدمن يشوف "96 خطأ" خام، بنجمّع الأخطاء المتشابهة (ErrorLogService::report) ولو غلط واحد اتكرر
 * أكتر من الحد (الافتراضي 50 مرة في الساعة) وما زال شغّال دلوقتي: تنبيه واحد بس يسمّي الغلط ومكانه.
 * التنبيه مفتاحه ثابت لكل غلط (مش لكل مرة)، فمفيش تكرار؛ ولما الحلقة توقف (آخر ظهور أقدم من 15 دقيقة)
 * AdminAlertService بيقفله لوحده لأن المفتاح مابقاش في النتيجة.
 *
 * قراءة فقط: مفيش أي تعديل على الكود المسبب للغلط.
 */
class ErrorLoopDetector
{
    public const KEY_PREFIX = 'autopilot.errorloop.';
    public const DEFAULT_THRESHOLD = 50;
    /** الحلقة بتعتبر واقفة لو آخر ظهور للغلط أقدم من كده */
    public const ACTIVE_MINUTES = 15;

    private ErrorLogService $log;
    private int $threshold;

    public function __construct(?ErrorLogService $log = null, ?int $threshold = null)
    {
        $this->log = $log ?: new ErrorLogService();
        if ($threshold === null) {
            $threshold = self::DEFAULT_THRESHOLD;
            try {
                if (class_exists('SystemSettingsService')) {
                    $v = (int) (new SystemSettingsService())->get('error_loop_threshold', '');
                    if ($v >= 10) {
                        $threshold = $v;
                    }
                }
            } catch (Throwable $e) {
                // الحد الافتراضي كفاية
            }
        }
        $this->threshold = max(5, $threshold);
    }

    /** الحلقات الشغالة دلوقتي، الأكتر تكرارًا الأول */
    public function loops(?int $now = null): array
    {
        $report = $this->log->report(1, 'error');
        return self::detect($report['groups'] ?? [], $this->threshold, self::ACTIVE_MINUTES, $now);
    }

    /**
     * دالة نقية (للاختبار): مجموعات ErrorLogService → الحلقات.
     * @param array<int,array> $groups  كل مجموعة: key, level, message, sample, sample_context, count, first_seen, last_seen (UTC نص)
     */
    public static function detect(array $groups, int $threshold, int $activeMinutes = self::ACTIVE_MINUTES, ?int $now = null): array
    {
        $now = $now ?? time();
        $out = [];
        foreach ($groups as $g) {
            if (($g['level'] ?? 'error') !== 'error' || (int) ($g['count'] ?? 0) < $threshold) {
                continue;
            }
            $last = is_numeric($g['last_seen'] ?? null) ? (int) $g['last_seen'] : strtotime((string) ($g['last_seen'] ?? '') . ' UTC');
            if (!$last || $last < $now - $activeMinutes * 60) {
                continue; // الحلقة وقفت
            }
            $out[] = [
                'key' => (string) $g['key'],
                'count' => (int) $g['count'],
                'message' => (string) ($g['message'] ?? ''),
                'sample' => (string) ($g['sample'] ?? ''),
                'area' => self::area($g),
                'first_seen' => $g['first_seen'] ?? null,
                'last_seen' => $g['last_seen'] ?? null,
            ];
        }
        usort($out, fn ($a, $b) => $b['count'] <=> $a['count']);
        return $out;
    }

    /** أحسن تخمين للمكان: ملف PHP:سطر، وإلا اسم كلاس، وإلا جدول، وإلا "غير محدد" */
    public static function area(array $g): string
    {
        $text = ($g['sample'] ?? '') . ' ' . ($g['sample_context'] ?? '') . ' ' . ($g['message'] ?? '');
        $ctx = json_decode((string) ($g['sample_context'] ?? ''), true);
        if (is_array($ctx)) {
            foreach (['file', 'class', 'job_class', 'controller', 'service'] as $k) {
                if (!empty($ctx[$k]) && is_string($ctx[$k])) {
                    return basename(str_replace('\\', '/', $ctx[$k])) . (isset($ctx['line']) ? ':' . (int) $ctx['line'] : '');
                }
            }
        }
        if (preg_match('~([\w.\-/\\\\]+\.php)(?::|\s+on line\s+)(\d+)~', $text, $m)) {
            return basename(str_replace('\\', '/', $m[1])) . ':' . $m[2];
        }
        if (preg_match('/\b([A-Z][A-Za-z0-9]+(?:Service|Controller|Job|Repository|Manager|Sync|Handler|Engine))\b/', $text, $m)) {
            return $m[1];
        }
        if (preg_match('/\b(?:INSERT\s+INTO|UPDATE|FROM)\s+`?([a-z_][a-z0-9_]*)`?/i', $text, $m)) {
            return 'جدول ' . $m[1];
        }
        return 'غير محدد';
    }

    /** تنبيهات AdminAlertService: واحد لكل غلط */
    public function alerts(?int $now = null): array
    {
        $out = [];
        foreach ($this->loops($now) as $l) {
            $short = mb_substr(trim(preg_replace('/\s+/', ' ', $l['message'] !== '' ? $l['message'] : $l['sample'])), 0, 110);
            $out[self::KEY_PREFIX . $l['key']] = [
                'severity' => $l['count'] >= $this->threshold * 6 ? 'critical' : 'warning',
                'title' => "غلط واحد بيتكرر {$l['count']} مرة في الساعة: {$short}",
                'body' => 'المكان: ' . $l['area'] . "\nأول ظهور: {$l['first_seen']} · آخر ظهور: {$l['last_seen']} (UTC)\n"
                    . 'ده تنبيه واحد بدل مئات الأخطاء؛ هيتقفل لوحده لما الغلط يوقف. محتاج مبرمج يفتح الملف/الجزء المذكور.',
                'link' => '/admin/errors',
            ];
        }
        return $out;
    }
}
