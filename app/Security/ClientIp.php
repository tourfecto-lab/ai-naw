<?php

require_once __DIR__ . '/HttpsDetector.php';

/**
 * Tourfecto - IP الزائر الحقيقي (مصدر واحد لحدود الطلبات واللوج وسجلات الأمان).
 *
 * الموقع شغال مباشرة على السيرفر (nginx -> PHP)، فـ REMOTE_ADDR هو IP الزائر. هيدرز زي X-Forwarded-For
 * و CF-Connecting-IP بيكتبها أي زائر بإيده، فبنصدّقها بس لو الطلب جاي من بروكسي موثوق (loopback أو شبكة خاصة)
 * زي nginx قدام PHP على نفس الجهاز. قبل كده التلات نسخ المكرّرة (functions.php والـ middlewares) كانت بتصدّق
 * الهيدرز من أي حد، فكان ممكن تخطّي حدود تسجيل الدخول وOTP بهيدر مزوّر، وتزوير IP في سجل الأمان.
 *
 * لو اتحطّ CDN قدام السيرفر بعدين: نضيف نطاقاته كبروكسي موثوق هنا (مش نرجع نصدّق أي هيدر).
 */
final class ClientIp
{
    /** @param array $server عادةً $_SERVER */
    public static function resolve(array $server): string
    {
        $remote = trim((string) ($server['REMOTE_ADDR'] ?? ''));
        if ($remote === '' || !filter_var($remote, FILTER_VALIDATE_IP)) {
            return '0.0.0.0';
        }
        if (!HttpsDetector::isTrustedProxy($remote)) {
            return $remote;
        }
        // X-Real-IP أول (nginx بيكتبه بـ $remote_addr)، وبعده آخر عنصر في X-Forwarded-For (اللي ضافه بروكسينا)
        $candidates = [trim((string) ($server['HTTP_X_REAL_IP'] ?? ''))];
        $forwarded = array_map('trim', explode(',', (string) ($server['HTTP_X_FORWARDED_FOR'] ?? '')));
        $candidates[] = (string) end($forwarded);
        foreach ($candidates as $candidate) {
            if ($candidate !== '' && filter_var($candidate, FILTER_VALIDATE_IP)) {
                return $candidate;
            }
        }
        return $remote;
    }
}
