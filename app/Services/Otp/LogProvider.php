<?php

/**
 * Tourfecto - مزوّد تطوير/اختبار: مابيبعتش حاجة، بيكتب في اللوج بس.
 * في الإنتاج (APP_ENV=production) الرقم والكود بيتخفّوا في اللوج.
 */
class LogProvider implements OtpProviderInterface
{
    /** @var array<int,array{phone:string,code:string}> آخر الرسايل في الذاكرة (للاختبارات) */
    public static array $sent = [];

    public function name(): string
    {
        return 'log';
    }

    public function isConfigured(): bool
    {
        return true;
    }

    public function managesCodes(): bool
    {
        return false;
    }

    public function send(string $phoneE164, string $code, string $lang = 'ar'): array
    {
        self::$sent[] = ['phone' => $phoneE164, 'code' => $code];
        if (count(self::$sent) > 50) {
            array_shift(self::$sent);
        }
        $prod = function_exists('env') && strtolower((string) env('APP_ENV', 'production')) === 'production';
        $masked = substr($phoneE164, 0, 4) . '****' . substr($phoneE164, -2);
        try {
            Logger::info('OTP (log provider)', ['phone' => $prod ? $masked : $phoneE164, 'code' => $prod ? '******' : $code]);
        } catch (Throwable $e) {
        }
        return ['ok' => true, 'cost_usd' => 0.0];
    }

    public function check(string $phoneE164, string $code): array
    {
        return ['ok' => false, 'error' => 'not_managed'];
    }
}
