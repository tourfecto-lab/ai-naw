<?php

/**
 * Tourfecto - Twilio Verify (المزوّد هو اللي بيولّد الكود ويتحقق منه).
 * الإعدادات (مشفّرة) أو .env: otp_twilio_account_sid / otp_twilio_auth_token / otp_twilio_verify_sid
 * (في .env بحروف كبيرة: OTP_TWILIO_ACCOUNT_SID ...)
 */
class TwilioVerifyProvider implements OtpProviderInterface
{
    private const BASE = 'https://verify.twilio.com/v2/Services/';

    public function name(): string
    {
        return 'twilio_verify';
    }

    private function cred(string $k): string
    {
        return trim(OtpPolicy::setting('otp_twilio_' . $k, ''));
    }

    public function isConfigured(): bool
    {
        return $this->cred('account_sid') !== '' && $this->cred('auth_token') !== '' && preg_match('/^VA[0-9a-f]{32}$/i', $this->cred('verify_sid')) === 1;
    }

    public function managesCodes(): bool
    {
        return true;
    }

    public function send(string $phoneE164, string $code, string $lang = 'ar'): array
    {
        if (!$this->isConfigured()) {
            return ['ok' => false, 'error' => 'not_configured'];
        }
        $body = http_build_query(['To' => $phoneE164, 'Channel' => 'sms', 'Locale' => $lang === 'ar' ? 'ar' : 'en']);
        $r = OtpHttp::request('POST', self::BASE . rawurlencode($this->cred('verify_sid')) . '/Verifications', ['Content-Type: application/x-www-form-urlencoded'], $body, $this->cred('account_sid') . ':' . $this->cred('auth_token'));
        if ($r['code'] >= 200 && $r['code'] < 300) {
            return ['ok' => true];
        }
        return ['ok' => false, 'error' => 'twilio_http_' . $r['code']];
    }

    public function check(string $phoneE164, string $code): array
    {
        if (!$this->isConfigured()) {
            return ['ok' => false, 'error' => 'not_configured'];
        }
        $body = http_build_query(['To' => $phoneE164, 'Code' => $code]);
        $r = OtpHttp::request('POST', self::BASE . rawurlencode($this->cred('verify_sid')) . '/VerificationCheck', ['Content-Type: application/x-www-form-urlencoded'], $body, $this->cred('account_sid') . ':' . $this->cred('auth_token'));
        if ($r['code'] >= 200 && $r['code'] < 300) {
            $j = json_decode($r['body'], true);
            return ['ok' => true, 'approved' => is_array($j) && ($j['status'] ?? '') === 'approved'];
        }
        // 404 = انتهى/اتلغى عند المزوّد: مش موافقة
        return $r['code'] === 404 ? ['ok' => true, 'approved' => false] : ['ok' => false, 'error' => 'twilio_http_' . $r['code']];
    }
}
