<?php

/**
 * Tourfecto - Vonage SMS API (إحنا اللي بنولّد الكود ونبعته كنص).
 * الإعدادات (مشفّرة) أو .env: otp_vonage_api_key / otp_vonage_api_secret / otp_vonage_from
 */
class VonageProvider implements OtpProviderInterface
{
    private const URL = 'https://rest.nexmo.com/sms/json';

    public function name(): string
    {
        return 'vonage';
    }

    private function cred(string $k): string
    {
        return trim(OtpPolicy::setting('otp_vonage_' . $k, ''));
    }

    public function isConfigured(): bool
    {
        return $this->cred('api_key') !== '' && $this->cred('api_secret') !== '' && $this->cred('from') !== '';
    }

    public function managesCodes(): bool
    {
        return false;
    }

    public function send(string $phoneE164, string $code, string $lang = 'ar'): array
    {
        if (!$this->isConfigured()) {
            return ['ok' => false, 'error' => 'not_configured'];
        }
        $text = $lang === 'ar' ? "كود التحقق من Tourfecto: {$code}. صالح 10 دقايق." : "Your Tourfecto verification code: {$code}. Valid for 10 minutes.";
        $body = http_build_query([
            'api_key' => $this->cred('api_key'),
            'api_secret' => $this->cred('api_secret'),
            'from' => $this->cred('from'),
            'to' => ltrim($phoneE164, '+'),
            'text' => $text,
            'type' => 'unicode',
        ]);
        $r = OtpHttp::request('POST', self::URL, ['Content-Type: application/x-www-form-urlencoded'], $body);
        if ($r['code'] < 200 || $r['code'] >= 300) {
            return ['ok' => false, 'error' => 'vonage_http_' . $r['code']];
        }
        $j = json_decode($r['body'], true);
        $m = is_array($j) ? ($j['messages'][0] ?? null) : null;
        if (is_array($m) && (string) ($m['status'] ?? '') === '0') {
            return ['ok' => true];
        }
        return ['ok' => false, 'error' => 'vonage_status_' . (is_array($m) ? (string) ($m['status'] ?? '?') : '?')];
    }

    public function check(string $phoneE164, string $code): array
    {
        return ['ok' => false, 'error' => 'not_managed'];
    }
}
