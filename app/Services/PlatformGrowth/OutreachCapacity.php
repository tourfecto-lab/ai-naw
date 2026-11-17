<?php

/**
 * قواعد نقية (من غير قاعدة بيانات) لسعة إرسال التسويق بالإيميل:
 * - تصنيف ردود SMTP: تأجيل مؤقت من المزوّد (421/450/451/452 أو Ratelimit) مقابل رفض نهائي أو مشكلة مرسل.
 * - مهلة إعادة المحاولة الأُسّية.
 * - خطوة التسخين التدريجي اليومي (ramp).
 * محمية الارتداد (8% بعد 30 إرسال) مش هنا ومش بتتعدّى أبدًا: التسخين بيوقف عندها.
 */
final class OutreachCapacity
{
    public const DEFERRAL = 'deferral';
    public const PERMANENT = 'permanent';
    public const SENDER = 'sender';
    public const OTHER = 'other';

    public const BOUNCE_LIMIT = 0.08;
    public const BOUNCE_MIN_SENT = 30;

    /** رد المزوّد مؤقت (حد سرعة/ازدحام): نعيد المحاولة بعدين، مش فشل ومش ارتداد */
    public static function classify(string $error): string
    {
        if ($error === '') {
            return self::OTHER;
        }
        if (preg_match('/(?<![0-9])(421|450|451|452)(?![0-9])|rate\s?-?limit|ratelimit|too many (messages|connections|recipients|emails)|try again later|temporar(y|ily) (deferred|unavailable|rejected)|throttl|greylist/i', $error)) {
            return self::DEFERRAL;
        }
        if (preg_match('/authenticat|sender|from address|relay|credentials|login|535\b/i', $error)) {
            return self::SENDER;
        }
        if (preg_match('/\b(550|551|553|554)\b|user unknown|does not exist|no such user|mailbox unavailable|invalid recipient/i', $error)) {
            return self::PERMANENT;
        }
        return self::OTHER;
    }

    /** دقايق الانتظار قبل إعادة محاولة نفس الرسالة: base × 2^(attempt-1) بحد أقصى */
    public static function backoffMinutes(int $attempt, int $baseMinutes = 15, int $maxMinutes = 360): int
    {
        $attempt = max(1, min(12, $attempt));
        return (int) min($maxMinutes, $baseMinutes * (2 ** ($attempt - 1)));
    }

    /**
     * خطوة التسخين: الحد الجديد بعد قرار اليوم.
     * @return array{limit:int,changed:bool,reason:string}
     */
    public static function rampStep(int $current, int $pct, int $ceiling, bool $bounceOk, bool $deferralsYesterday): array
    {
        $ceiling = max(1, $ceiling);
        $current = max(1, min($current, $ceiling));
        if (!$bounceOk) {
            return ['limit' => $current, 'changed' => false, 'reason' => 'نسبة الإيميلات الراجعة (آخر 7 أيام) قريبة أو فوق الحد: التسخين واقف'];
        }
        if ($deferralsYesterday) {
            return ['limit' => $current, 'changed' => false, 'reason' => 'المزوّد أجّل رسائل إمبارح (Rate limit): التسخين واقف يوم'];
        }
        if ($current >= $ceiling) {
            return ['limit' => $current, 'changed' => false, 'reason' => 'وصلنا للحد الأقصى المسموح (حد الصناديق أو الحد اللي حطّه الأدمن)'];
        }
        $next = (int) max($current + 1, ceil($current * (1 + max(1, min(100, $pct)) / 100)));
        $next = min($next, $ceiling);
        return ['limit' => $next, 'changed' => true, 'reason' => 'زيادة تدريجية ' . $pct . '% لأن الراجع تحت الحد ومفيش تأجيل من المزوّد'];
    }
}
