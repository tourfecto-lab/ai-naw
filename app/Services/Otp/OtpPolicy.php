<?php

/**
 * Tourfecto - سياسة/إعدادات التحقق برقم الموبايل.
 *  - مقفول افتراضيًا: otp_enabled = 0. مفيش أي سلوك جديد لحد ما الأدمن يفتحه.
 *  - المزوّد من إعداد otp_provider، وبيانات الاعتماد من الإعدادات المشفّرة أو .env بس (مفيش قيم ثابتة في الكود).
 *  - available() = false لو جداول الـ migration (2026_11_19_000002_phone_otp.sql) لسه ماتطبقتش، والكل بيتجاهل الميزة بأمان.
 */
class OtpPolicy
{
    public const PROVIDERS = [
        'log' => ['LogProvider', 'تسجيل في اللوج (تطوير واختبار، مابيبعتش حاجة)'],
        'twilio_verify' => ['TwilioVerifyProvider', 'Twilio Verify'],
        'vonage' => ['VonageProvider', 'Vonage SMS'],
    ];

    public const DEFAULTS = [
        'otp_enabled' => '0',
        'otp_provider' => 'log',
        'otp_default_country' => '20',
        'otp_cost_per_sms_usd' => '0.05',
        'otp_max_per_phone_hour' => '5',
        'otp_max_per_ip_hour' => '20',
    ];

    /** @var bool|null */
    private static $available = null;

    public static function resetCache(): void
    {
        self::$available = null;
    }

    /** قيمة إعداد: system_settings ثم .env (اسم الإعداد بحروف كبيرة) ثم الافتراضي */
    public static function setting(string $key, ?string $default = null): string
    {
        $default = $default ?? (self::DEFAULTS[$key] ?? '');
        try {
            $v = (new SystemSettingsService())->get($key, '');
            if ($v !== '') {
                return (string) $v;
            }
        } catch (Throwable $e) {
        }
        if (function_exists('env')) {
            $e = env(strtoupper($key), '');
            if (is_string($e) && $e !== '') {
                return $e;
            }
        }
        return $default;
    }

    public static function enabled(): bool
    {
        return self::setting('otp_enabled') === '1';
    }

    public static function available(): bool
    {
        if (self::$available !== null) {
            return self::$available;
        }
        try {
            $db = Database::getInstance();
            $a = $db->query("SHOW TABLES LIKE 'phone_otp_codes'");
            $b = $db->query("SHOW TABLES LIKE 'phone_verifications'");
            self::$available = !empty($a) && !empty($b);
        } catch (Throwable $e) {
            self::$available = false;
        }
        return self::$available;
    }

    /** الميزة شغالة فعليًا (مفتوحة + الجداول جاهزة) */
    public static function active(): bool
    {
        return self::enabled() && self::available();
    }

    public static function providerName(): string
    {
        $n = self::setting('otp_provider');
        return isset(self::PROVIDERS[$n]) ? $n : 'log';
    }

    public static function provider(?string $name = null): OtpProviderInterface
    {
        $name = $name !== null && isset(self::PROVIDERS[$name]) ? $name : self::providerName();
        $cls = self::PROVIDERS[$name][0];
        return new $cls();
    }

    public static function costPerSms(): float
    {
        $v = (float) self::setting('otp_cost_per_sms_usd');
        return is_finite($v) && $v >= 0 ? $v : 0.05;
    }

    public static function limit(string $key): int
    {
        $v = (int) self::setting($key);
        return $v > 0 ? $v : (int) self::DEFAULTS[$key];
    }

    /** حالة التحقق للمستخدم الحالي (رقمه الحالي لازم يطابق الرقم اللي اتأكد، فتغيير الرقم بيلغي التحقق لوحده) */
    public static function userStatus(int $userId, ?string $currentPhone): array
    {
        $out = ['enabled' => self::active(), 'verified' => false, 'phone' => null];
        if (!$out['enabled'] || $userId <= 0) {
            return $out;
        }
        $e164 = PhoneNumber::normalize((string) $currentPhone, self::setting('otp_default_country'));
        $out['phone'] = $e164;
        try {
            $rows = Database::getInstance()->query('SELECT phone FROM phone_verifications WHERE user_id = ? LIMIT 1', [$userId]);
            $out['verified'] = $e164 !== null && !empty($rows) && hash_equals((string) $rows[0]['phone'], $e164);
        } catch (Throwable $e) {
        }
        return $out;
    }
}
