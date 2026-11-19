<?php

/**
 * Tourfecto - طبقة HTTP لمزوّدي OTP: كل الطلبات بتعدّي على SafeHttp::exec.
 * $transport بتتبدّل في الاختبارات: callable(string $method, string $url, array $headers, string $body): array{code:int,body:string,error:string}
 */
class OtpHttp
{
    /** @var callable|null */
    public static $transport = null;

    /** @return array{code:int,body:string,error:string} */
    public static function request(string $method, string $url, array $headers = [], string $body = '', ?string $basicAuth = null): array
    {
        if (self::$transport !== null) {
            return (self::$transport)($method, $url, $headers, $body);
        }
        $opts = [
            CURLOPT_CUSTOMREQUEST => $method,
            CURLOPT_HTTPHEADER => $headers,
            CURLOPT_TIMEOUT => 15,
            CURLOPT_CONNECTTIMEOUT => 8,
            CURLOPT_SSL_VERIFYPEER => true,
        ];
        if ($body !== '') {
            $opts[CURLOPT_POSTFIELDS] = $body;
        }
        if ($basicAuth !== null) {
            $opts[CURLOPT_USERPWD] = $basicAuth;
        }
        $r = SafeHttp::exec($url, $opts, 0);
        return [
            'code' => (int) ($r['code'] ?? 0),
            'body' => is_string($r['response'] ?? null) ? $r['response'] : '',
            'error' => (string) ($r['error'] ?? ''),
        ];
    }
}
