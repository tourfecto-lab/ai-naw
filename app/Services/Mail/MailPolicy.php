<?php

/**
 * Tourfecto - سياسة بريد النظام (الصندوق الأساسي)
 *
 * المشكلة اللي بتحلها: صندوق النظام (info@) عند المزوّد ليه حد إرسال، وتنبيهات الأدمن الداخلية كانت بتاكل الحد
 * فرسايل العملاء الحرجة (تأكيد البريد، استعادة الباسورد، رابط الدخول) كانت بتفشل.
 *
 *  - ثلاث فئات: critical (دايمًا مسموح) / normal / bulk، ولكل فئة ميزانية ساعة ويوم (rolling) على الصندوق الأساسي بس.
 *  - رد المزوّد المؤقت (421/450/451/452/Ratelimit) = تأجيل مش فشل، مع تبريد قصير للصندوق.
 *  - الميزانية بتتحسب من mail_log نفسه (من غير أعمدة جديدة)، فشغالة حتى قبل ما الـ migration يتطبّق.
 *  - لو جداول التأجيل مش موجودة: available() = false والمرسل يشتغل زي الأول بالظبط.
 */
class MailPolicy
{
    public const CRITICAL = 'critical';
    public const NORMAL = 'normal';
    public const BULK = 'bulk';
    public const CLASSES = [self::CRITICAL, self::NORMAL, self::BULK];

    public const MAX_TRIES = 5;
    /** دقايق الانتظار بعد المحاولة رقم 1..4 */
    public const BACKOFF_MINUTES = [5, 15, 45, 120];

    public const DEFAULTS = [
        'mail_budget_critical_hour' => '0',   // 0 = مفيش حد (حرج مش بيتمنع أبدًا)
        'mail_budget_critical_day' => '0',
        'mail_budget_normal_hour' => '30',
        'mail_budget_normal_day' => '200',
        'mail_budget_bulk_hour' => '15',
        'mail_budget_bulk_day' => '100',
        'mail_cooldown_seconds' => '120',
        'admin_mail_batch_minutes' => '30',
    ];

    /** @var bool|null */
    private static $available = null;
    /** @var array{t:int,v:array}|null */
    private static $settingsCache = null;

    public static function resetCache(): void
    {
        self::$available = null;
        self::$settingsCache = null;
    }

    /** هل جداول التأجيل جاهزة (mail_retry_queue + حالة deferred في mail_log)؟ */
    public static function available(): bool
    {
        if (self::$available !== null) {
            return self::$available;
        }
        try {
            $db = Database::getInstance();
            $t = $db->query("SHOW TABLES LIKE 'mail_retry_queue'");
            $c = $db->query("SHOW COLUMNS FROM mail_log LIKE 'status'");
            self::$available = !empty($t) && !empty($c) && stripos((string) ($c[0]['Type'] ?? ''), 'deferred') !== false;
        } catch (Throwable $e) {
            self::$available = false;
        }
        return self::$available;
    }

    // ------------------------------------------------------------------ التصنيف

    /** @param array<string,string> $headers */
    public static function classify(?string $context, array $headers = [], ?string $override = null): string
    {
        if ($override !== null && in_array($override, self::CLASSES, true)) {
            return $override;
        }
        $c = strtolower((string) $context);
        // رسايل العميل الحرجة: لازم توصل دايمًا
        if ($c !== '' && preg_match('/^(email_verification|password_reset|auth|smtp_test|billing|booking_confirmation|magic|twofactor|two_factor|2fa)|verification|magic_?link|two_?factor|2fa|otp|invoice|receipt|bookingconfirmation|subscriptionlifecycle/', $c)) {
            return self::CRITICAL;
        }
        foreach (array_keys($headers) as $h) {
            if (stripos((string) $h, 'List-Unsubscribe') === 0) {
                return self::BULK;
            }
        }
        // داخلي/جماعي: تنبيهات، ملخصات، تقارير، حملات
        if ($c !== '' && preg_match('/^(admin_alert|loginadminalert|registrationadminalert|owner_digest|platform_outreach|campaign|morning_brief|monthly_report|seo_report|seo_cycle_report|agency_report|ai_ceo_owner|competitor_digest|competitor_alert|revenue_digest|revenue_alert)|digest|adminalert/', $c)) {
            return self::BULK;
        }
        return self::NORMAL;
    }

    // ------------------------------------------------------------------ الإعدادات

    public static function setting(string $key): string
    {
        $all = self::settings();
        return $all[$key] ?? (self::DEFAULTS[$key] ?? '');
    }

    /** @return array<string,string> */
    public static function settings(): array
    {
        if (self::$settingsCache && self::$settingsCache['t'] > time() - 30) {
            return self::$settingsCache['v'];
        }
        $out = self::DEFAULTS;
        try {
            $s = new SystemSettingsService();
            foreach (self::DEFAULTS as $k => $d) {
                $v = trim($s->get($k, ''));
                if ($v !== '' && ctype_digit($v)) {
                    $out[$k] = $v;
                }
            }
        } catch (Throwable $e) {
        }
        self::$settingsCache = ['t' => time(), 'v' => $out];
        return $out;
    }

    /** @return array<string,array{hour:int,day:int}> */
    public static function budgets(): array
    {
        $o = [];
        foreach (self::CLASSES as $c) {
            $o[$c] = ['hour' => (int) self::setting("mail_budget_{$c}_hour"), 'day' => (int) self::setting("mail_budget_{$c}_day")];
        }
        return $o;
    }

    public static function batchMinutes(): int
    {
        return max(5, min(1440, (int) self::setting('admin_mail_batch_minutes')));
    }

    /** يحفظ الإعدادات بعد تنقية (أرقام فقط) ويرجّع الحالية */
    public static function saveSettings(array $in): array
    {
        $s = new SystemSettingsService();
        $limits = ['mail_cooldown_seconds' => [30, 3600], 'admin_mail_batch_minutes' => [5, 1440]];
        foreach (self::DEFAULTS as $k => $d) {
            if (!array_key_exists($k, $in)) {
                continue;
            }
            $v = (int) $in[$k];
            [$lo, $hi] = $limits[$k] ?? [0, 100000];
            $s->set($k, (string) max($lo, min($hi, $v)));
        }
        self::resetCache();
        return self::settings();
    }

    // ------------------------------------------------------------------ الاستهلاك والبوابة

    /** عدد الرسايل المبعوتة فعلًا على الصندوق ده في آخر N ساعة، لكل فئة */
    public static function usage(int $hours, string $smtpHost): array
    {
        $out = [self::CRITICAL => 0, self::NORMAL => 0, self::BULK => 0];
        try {
            $rows = Database::getInstance()->query(
                "SELECT context, COUNT(*) n FROM mail_log WHERE status = 'sent' AND smtp_host = ? AND created_at >= DATE_SUB(NOW(), INTERVAL ? HOUR) GROUP BY context",
                [$smtpHost, $hours]
            ) ?: [];
            foreach ($rows as $r) {
                $out[self::classify($r['context'] ?? null)] += (int) $r['n'];
            }
        } catch (Throwable $e) {
        }
        return $out;
    }

    /**
     * هل الرسالة دي تتأجل بدل ما تتبعت دلوقتي؟ null = ابعت. الحرج مابيتمنعش أبدًا.
     * @return string|null budget_hour | budget_day | cooldown
     */
    public static function gate(string $class, string $smtpHost, string $accountKey): ?string
    {
        if ($class === self::CRITICAL) {
            return null;
        }
        if (self::cooldownUntil($accountKey) > time()) {
            return 'cooldown';
        }
        $b = self::budgets()[$class];
        if ($b['hour'] > 0 && self::usage(1, $smtpHost)[$class] >= $b['hour']) {
            return 'budget_hour';
        }
        if ($b['day'] > 0 && self::usage(24, $smtpHost)[$class] >= $b['day']) {
            return 'budget_day';
        }
        return null;
    }

    /** للوحة الأدمن: الاستهلاك الحالي مقابل الميزانية، وعدد المنتظر، والتبريد */
    public static function overview(): array
    {
        $host = '';
        $key = '';
        try {
            $m = new Mailer();
            $host = $m->smtpHost();
            $key = $m->accountKey();
        } catch (Throwable $e) {
        }
        $h = self::usage(1, $host);
        $d = self::usage(24, $host);
        $b = self::budgets();
        $rows = [];
        foreach (self::CLASSES as $c) {
            $rows[$c] = ['hour_used' => $h[$c], 'hour_limit' => $b[$c]['hour'], 'day_used' => $d[$c], 'day_limit' => $b[$c]['day']];
        }
        $until = $key !== '' ? self::cooldownUntil($key) : 0;
        return [
            'classes' => $rows,
            'ready' => self::available(),
            'pending' => class_exists('MailRetryQueue') ? MailRetryQueue::pendingSummary() : [],
            'batch_pending_events' => class_exists('AdminMailBatcher') ? AdminMailBatcher::pendingCount() : 0,
            'cooldown_seconds_left' => max(0, $until - time()),
        ];
    }

    // ------------------------------------------------------------------ رد المزوّد والتبريد

    /** رد مؤقت من المزوّد (يتأجل ويتعاد) مش رفض نهائي */
    public static function isTransient(?string $error): bool
    {
        if ($error === null || $error === '') {
            return false;
        }
        return class_exists('OutreachCapacity')
            ? OutreachCapacity::classify($error) === OutreachCapacity::DEFERRAL
            : (bool) preg_match('/(?<![0-9])(421|450|451|452)(?![0-9])|ratelimit/i', $error);
    }

    public static function backoffMinutes(int $attemptsDone): int
    {
        $i = max(1, min(count(self::BACKOFF_MINUTES), $attemptsDone)) - 1;
        return self::BACKOFF_MINUTES[$i];
    }

    private static function cooldownKey(string $accountKey): string
    {
        return 'mail_cooldown_until_' . substr($accountKey, 0, 12);
    }

    public static function cooldownUntil(string $accountKey): int
    {
        try {
            return (int) (new SystemSettingsService())->get(self::cooldownKey($accountKey), '0');
        } catch (Throwable $e) {
            return 0;
        }
    }

    public static function openCooldown(string $accountKey, ?int $seconds = null): void
    {
        try {
            $sec = $seconds ?? (int) self::setting('mail_cooldown_seconds');
            (new SystemSettingsService())->set(self::cooldownKey($accountKey), (string) (time() + max(30, $sec)));
        } catch (Throwable $e) {
        }
    }

    public static function clearCooldown(string $accountKey): void
    {
        try {
            (new SystemSettingsService())->set(self::cooldownKey($accountKey), '0');
        } catch (Throwable $e) {
        }
    }
}
