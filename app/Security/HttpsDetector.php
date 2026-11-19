<?php

/**
 * Tourfecto - اكتشاف HTTPS خلف بروكسي (nginx / aaPanel / Cloudflare)
 *
 * لو PHP بيستقبل الطلب من بروكسي بالـ HTTP العادي، $_SERVER['HTTPS'] بيبقى فاضي: كوكي الجلسة بتتبعت من غير
 * علامة Secure وهيدر HSTS مابيتبعتش، رغم إن الزائر على https. هنا بنقرأ X-Forwarded-Proto لكن بس لو الطلب
 * جاي من بروكسي موثوق (loopback أو شبكة خاصة) عشان زائر من برّه مايقدرش يزوّر الهيدر.
 */
class HttpsDetector
{
    /** @param array $server نسخة من $_SERVER بتتعدّل بالمرجع */
    public static function normalize(array &$server): void
    {
        if (!empty($server['HTTPS']) && strtolower((string) $server['HTTPS']) !== 'off') {
            return;
        }
        $remote = (string) ($server['REMOTE_ADDR'] ?? '');
        if ($remote === '' || !self::isTrustedProxy($remote)) {
            return;
        }
        $proto = strtolower(trim(explode(',', (string) ($server['HTTP_X_FORWARDED_PROTO'] ?? ''))[0]));
        if ($proto === 'https') {
            $server['HTTPS'] = 'on';
        }
    }

    private static function isTrustedProxy(string $ip): bool
    {
        if (!filter_var($ip, FILTER_VALIDATE_IP)) {
            return false;
        }
        return filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) === false
            || $ip === '::1';
    }
}
