<?php

/**
 * أحداث قمع التحويل بعد التقرير المجاني: report_view → cta_click → signup_started → signup_done → first_value
 * (+ stuck_email_sent لإيميل «واقفين في حاجة؟»). بتجاوب على سؤال واحد: الناس بتقع فين بين «فتحوا التقرير» و«وصلوا لأول قيمة».
 *
 * - الجدول بيتعمل لوحده (CREATE TABLE IF NOT EXISTS) زي باقي جداول التسويق، فشغال حتى قبل ما الـ migration اليدوي يتطبّق.
 * - كل حدث مرة واحدة لكل (حدث + شخص) بـ INSERT IGNORE: «شخص» = شركة (lead) أو حساب (user) أو جلسة.
 * - أي فشل (الجدول مش موجود، مفيش صلاحية) بيتبلع ومابيوقفش صفحة التقرير ولا التسجيل.
 */
final class FunnelEvents
{
    public const REPORT_VIEW = 'report_view';
    public const CTA_CLICK = 'cta_click';
    public const SIGNUP_STARTED = 'signup_started';
    public const SIGNUP_DONE = 'signup_done';
    public const FIRST_VALUE = 'first_value';
    public const STUCK_EMAIL = 'stuck_email_sent';

    /** ترتيب القمع زي ما بيظهر في /admin/growth */
    public const STEPS = [self::REPORT_VIEW, self::CTA_CLICK, self::SIGNUP_STARTED, self::SIGNUP_DONE, self::FIRST_VALUE];

    private static ?bool $ready = null;

    public static function resetCache(): void
    {
        self::$ready = null;
    }

    public static function ensureTable(): bool
    {
        if (self::$ready !== null) {
            return self::$ready;
        }
        try {
            $pdo = Database::getInstance()->getConnection();
            $pdo->exec("CREATE TABLE IF NOT EXISTS platform_funnel_events (
                id BIGINT AUTO_INCREMENT PRIMARY KEY,
                event VARCHAR(30) NOT NULL,
                subject VARCHAR(40) NOT NULL,
                lead_id INT NULL,
                user_id BIGINT NULL,
                device VARCHAR(12) NULL,
                meta VARCHAR(255) NULL,
                created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
                UNIQUE KEY uq_pfe_event_subject (event, subject),
                KEY idx_pfe_created (created_at),
                KEY idx_pfe_lead (lead_id)
            ) DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
            self::$ready = true;
        } catch (Throwable $e) {
            self::$ready = false;
        }
        return self::$ready;
    }

    public static function deviceFromUa(string $ua): string
    {
        return preg_match('/Mobi|Android|iPhone|iPad|Windows Phone/i', $ua) ? 'mobile' : 'desktop';
    }

    /**
     * يسجّل حدث (مرة واحدة لكل شخص). بيرجع true لو اتسجّل فعلًا لأول مرة.
     * @param array<string,scalar> $meta
     */
    public static function record(string $event, ?int $leadId = null, ?int $userId = null, array $meta = [], ?string $device = null): bool
    {
        if (!in_array($event, array_merge(self::STEPS, [self::STUCK_EMAIL]), true)) {
            return false;
        }
        $subject = $leadId ? 'l' . $leadId : ($userId ? 'u' . $userId : '');
        if ($subject === '' || !self::ensureTable()) {
            return false;
        }
        try {
            $ua = (string) ($_SERVER['HTTP_USER_AGENT'] ?? '');
            $device = $device ?? ($ua !== '' ? self::deviceFromUa($ua) : null);
            $m = $meta ? mb_substr(http_build_query($meta, '', '&'), 0, 255) : null;
            $st = Database::getInstance()->getConnection()->prepare('INSERT IGNORE INTO platform_funnel_events (event, subject, lead_id, user_id, device, meta) VALUES (?,?,?,?,?,?)');
            $st->execute([$event, $subject, $leadId ?: null, $userId ?: null, $device, $m]);
            return $st->rowCount() > 0;
        } catch (Throwable $e) {
            return false;
        }
    }

    /** الشركة (lead) المرتبطة بحساب: signup_user_id أو نفس الإيميل. null لو مش جاي من التسويق. */
    public static function leadIdForUser(int $userId, ?string $email = null): ?int
    {
        try {
            $pdo = Database::getInstance()->getConnection();
            $st = $pdo->prepare('SELECT id FROM platform_leads WHERE signup_user_id=? LIMIT 1');
            $st->execute([$userId]);
            $id = $st->fetchColumn();
            if (!$id && $email !== null && $email !== '') {
                $st = $pdo->prepare('SELECT id FROM platform_leads WHERE email=? LIMIT 1');
                $st->execute([$email]);
                $id = $st->fetchColumn();
            }
            return $id ? (int) $id : null;
        } catch (Throwable $e) {
            return null;
        }
    }

    /**
     * أرقام القمع لآخر N يوم: عدد الأشخاص في كل مرحلة، النسبة من المرحلة اللي قبلها، وتقسيمة موبايل/كمبيوتر.
     * @return array{enabled:bool,days:int,steps:array<int,array<string,mixed>>,stuck_sent:int}
     */
    public static function summary(int $days = 30): array
    {
        $days = max(1, min(365, $days));
        $out = ['enabled' => false, 'days' => $days, 'steps' => [], 'stuck_sent' => 0];
        if (!self::ensureTable()) {
            return $out;
        }
        try {
            $pdo = Database::getInstance()->getConnection();
            $st = $pdo->prepare('SELECT event, COUNT(*) n, SUM(lead_id IS NOT NULL) outreach, SUM(device=\'mobile\') mobile FROM platform_funnel_events WHERE created_at >= DATE_SUB(NOW(), INTERVAL ' . $days . ' DAY) GROUP BY event');
            $st->execute();
            $rows = [];
            foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
                $rows[$r['event']] = ['n' => (int) $r['n'], 'outreach' => (int) $r['outreach'], 'mobile' => (int) $r['mobile']];
            }
            $prev = null;
            $first = null;
            foreach (self::STEPS as $ev) {
                // النسب على الشركات اللي جت من التسويق بس (التسجيل العضوي ماعندوش «فتح تقرير» يتقارن بيه)
                $n = $rows[$ev]['outreach'] ?? 0;
                $first ??= $n;
                $out['steps'][] = [
                    'event' => $ev,
                    'count' => $n,
                    'all' => $rows[$ev]['n'] ?? 0,
                    'mobile' => $rows[$ev]['mobile'] ?? 0,
                    'pct_prev' => $prev !== null && $prev > 0 ? (int) round($n / $prev * 100) : null,
                    'pct_first' => $first > 0 ? (int) round($n / $first * 100) : null,
                ];
                $prev = $n;
            }
            $out['stuck_sent'] = $rows[self::STUCK_EMAIL]['n'] ?? 0;
            $out['enabled'] = true;
        } catch (Throwable $e) {
            // الجدول مش جاهز: اللوحة بتعرض «لسه مفيش بيانات»
        }
        return $out;
    }
}
