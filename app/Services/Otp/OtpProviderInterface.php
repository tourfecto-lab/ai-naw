<?php

/**
 * Tourfecto - واجهة مزوّد رسائل التحقق (OTP). أي مزوّد جديد يطبّق الواجهة دي ويتسجّل في OtpPolicy::PROVIDERS.
 */
interface OtpProviderInterface
{
    /** اسم المفتاح في إعداد otp_provider (log / twilio_verify / vonage) */
    public function name(): string;

    /** هل بيانات الاعتماد كاملة (من الإعدادات أو .env فقط)؟ */
    public function isConfigured(): bool;

    /** true لو المزوّد هو اللي بيولّد الكود ويتحقق منه (Twilio Verify)، false لو إحنا بنولّده ونبعته نص */
    public function managesCodes(): bool;

    /**
     * @param string $phoneE164 رقم بصيغة E.164
     * @param string $code الكود (فاضي لو managesCodes)
     * @return array{ok:bool,error?:string,cost_usd?:float}
     */
    public function send(string $phoneE164, string $code, string $lang = 'ar'): array;

    /** للمزوّد اللي managesCodes() = true بس. @return array{ok:bool,approved?:bool,error?:string} */
    public function check(string $phoneE164, string $code): array;
}
