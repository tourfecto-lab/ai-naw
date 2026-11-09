<?php

/**
 * Tourfecto - Web Push (VAPID + aes128gcm, RFC 8030/8291/8292) من غير مكتبات خارجية.
 *
 * مقفول افتراضيًا: لازم WEBPUSH_ENABLED=true + VAPID_PUBLIC_KEY + VAPID_PRIVATE_KEY في env السيرفر.
 * أي حاجة ناقصة = isReady() false وكل الإرسال بيتجاهل بهدوء (مفيش استثناءات ولا أخطاء للعميل).
 * المفاتيح مش متولدة ولا متخزنة في الريبو: انظر docs/ops/OWNER_APP_PUSH_AR.md.
 * الإرسال بيروح لخدمات الدفع بتاعة المتصفحات بس (allowlist) - مش Meta ولا Google Business.
 */
class WebPushService
{
    /** @var string[] نهايات دومينات خدمات الـ push المعروفة */
    private const ALLOWED_HOST_SUFFIXES = [
        'fcm.googleapis.com', 'push.services.mozilla.com', 'push.apple.com',
        'notify.windows.com', 'push.microsoft.com',
    ];

    private string $enabled;
    private string $publicKey;
    private string $privateKey;
    private string $subject;

    public function __construct(?array $config = null)
    {
        $get = static fn (string $k, string $d = ''): string => (string) (function_exists('env') ? env($k, $d) : (getenv($k) !== false ? getenv($k) : $d));
        $c = $config ?? [];
        $this->enabled = (string) ($c['enabled'] ?? $get('WEBPUSH_ENABLED', 'false'));
        $this->publicKey = (string) ($c['public_key'] ?? $get('VAPID_PUBLIC_KEY'));
        $this->privateKey = (string) ($c['private_key'] ?? $get('VAPID_PRIVATE_KEY'));
        $this->subject = (string) ($c['subject'] ?? $get('VAPID_SUBJECT', 'mailto:support@tourfecto.pro'));
    }

    public function isEnabled(): bool
    {
        return in_array(strtolower(trim($this->enabled)), ['1', 'true', 'yes', 'on'], true);
    }

    public function keysValid(): bool
    {
        $pub = self::b64uDecode($this->publicKey);
        $priv = self::b64uDecode($this->privateKey);
        return strlen($pub) === 65 && $pub[0] === "\x04" && strlen($priv) === 32 && function_exists('openssl_pkey_derive');
    }

    public function isReady(): bool
    {
        return $this->isEnabled() && $this->keysValid();
    }

    /** المفتاح العام للمتصفح (مش سر). فاضي لو الخدمة مش جاهزة */
    public function publicKey(): string
    {
        return $this->isReady() ? $this->publicKey : '';
    }

    /** @return array{status:string,line:string} سطر للـ health check من غير أي قيمة سرية */
    public function healthLine(): array
    {
        if (!$this->isEnabled()) {
            return ['status' => 'disabled', 'line' => 'web push: off (WEBPUSH_ENABLED not true)'];
        }
        if (!$this->keysValid()) {
            return ['status' => 'misconfigured', 'line' => 'web push: enabled but VAPID keys missing or invalid'];
        }
        return ['status' => 'ready', 'line' => 'web push: ready'];
    }

    public static function isAllowedEndpoint(string $endpoint): bool
    {
        if (strlen($endpoint) > 600) {
            return false;
        }
        $p = parse_url($endpoint);
        if (!is_array($p) || strtolower((string) ($p['scheme'] ?? '')) !== 'https' || !empty($p['user']) || !empty($p['pass'])) {
            return false;
        }
        if (isset($p['port']) && (int) $p['port'] !== 443) {
            return false;
        }
        $host = strtolower((string) ($p['host'] ?? ''));
        foreach (self::ALLOWED_HOST_SUFFIXES as $suffix) {
            if ($host === $suffix || str_ends_with($host, '.' . $suffix)) {
                return true;
            }
        }
        return false;
    }

    /**
     * @param array{endpoint:string,p256dh:string,auth:string} $sub
     * @param array $payload  نص عام قصير بس (title/body/tag) - ممنوع أي بيانات شخصية
     * @return array{ok:bool,status:int,gone:bool,error:string}
     */
    public function send(array $sub, array $payload, int $ttl = 3600): array
    {
        $fail = static fn (string $e, int $s = 0, bool $g = false): array => ['ok' => false, 'status' => $s, 'gone' => $g, 'error' => $e];
        if (!$this->isReady()) {
            return $fail('not_ready');
        }
        $endpoint = (string) ($sub['endpoint'] ?? '');
        if (!self::isAllowedEndpoint($endpoint)) {
            return $fail('endpoint_not_allowed', 0, true);
        }
        try {
            $body = self::encrypt(json_encode($payload, JSON_UNESCAPED_UNICODE), (string) $sub['p256dh'], (string) $sub['auth']);
            $jwt = $this->vapidJwt($endpoint);
        } catch (Throwable $e) {
            return $fail('crypto_failed');
        }
        $headers = [
            'Authorization: vapid t=' . $jwt . ', k=' . $this->publicKey,
            'Content-Encoding: aes128gcm',
            'Content-Type: application/octet-stream',
            'TTL: ' . max(0, $ttl),
            'Urgency: normal',
        ];
        $opts = [
            CURLOPT_POST => true, CURLOPT_POSTFIELDS => $body, CURLOPT_HTTPHEADER => $headers,
            CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 8, CURLOPT_CONNECTTIMEOUT => 4,
        ];
        $r = class_exists('SafeHttp') ? SafeHttp::exec($endpoint, $opts, 0) : ['response' => false, 'code' => 0, 'error' => 'no_http'];
        $code = (int) $r['code'];
        if ($code >= 200 && $code < 300) {
            return ['ok' => true, 'status' => $code, 'gone' => false, 'error' => ''];
        }
        return $fail($r['error'] !== '' ? 'http_error' : 'http_' . $code, $code, in_array($code, [404, 410], true));
    }

    // ------------------------------------------------------------------ VAPID

    private function vapidJwt(string $endpoint): string
    {
        $p = parse_url($endpoint);
        $aud = $p['scheme'] . '://' . $p['host'];
        $head = self::b64uEncode(json_encode(['typ' => 'JWT', 'alg' => 'ES256']));
        $claims = self::b64uEncode(json_encode(['aud' => $aud, 'exp' => time() + 12 * 3600, 'sub' => $this->subject]));
        $pem = self::privatePem(self::b64uDecode($this->privateKey), self::b64uDecode($this->publicKey));
        $key = openssl_pkey_get_private($pem);
        if ($key === false || !openssl_sign($head . '.' . $claims, $der, $key, OPENSSL_ALGO_SHA256)) {
            throw new RuntimeException('vapid sign failed');
        }
        return $head . '.' . $claims . '.' . self::b64uEncode(self::derToRaw($der));
    }

    /** ECDSA DER -> raw R||S (64 bytes) */
    public static function derToRaw(string $der): string
    {
        $o = 3; // 30 len 02
        if (ord($der[1]) & 0x80) {
            $o += ord($der[1]) & 0x7f;
        }
        $rl = ord($der[$o]);
        $r = substr($der, $o + 1, $rl);
        $o2 = $o + 1 + $rl + 1;
        $sl = ord($der[$o2]);
        $s = substr($der, $o2 + 1, $sl);
        return str_pad(ltrim($r, "\x00"), 32, "\x00", STR_PAD_LEFT) . str_pad(ltrim($s, "\x00"), 32, "\x00", STR_PAD_LEFT);
    }

    public static function privatePem(string $priv, string $pub): string
    {
        $der = hex2bin('30770201010420') . $priv . hex2bin('a00a06082a8648ce3d030107a14403420004') . substr($pub, 1);
        return "-----BEGIN EC PRIVATE KEY-----\n" . chunk_split(base64_encode($der), 64, "\n") . "-----END EC PRIVATE KEY-----\n";
    }

    public static function publicPem(string $pub): string
    {
        $der = hex2bin('3059301306072a8648ce3d020106082a8648ce3d030107034200') . $pub;
        return "-----BEGIN PUBLIC KEY-----\n" . chunk_split(base64_encode($der), 64, "\n") . "-----END PUBLIC KEY-----\n";
    }

    // ------------------------------------------------------------------ تشفير aes128gcm (RFC 8291)

    /** @return string جسم الطلب الكامل (header + ciphertext) */
    public static function encrypt(string $plaintext, string $p256dhB64u, string $authB64u, ?string $fixedSalt = null): string
    {
        $uaPub = self::b64uDecode($p256dhB64u);
        $auth = self::b64uDecode($authB64u);
        if (strlen($uaPub) !== 65 || $uaPub[0] !== "\x04" || strlen($auth) !== 16) {
            throw new InvalidArgumentException('bad subscription keys');
        }
        $eph = openssl_pkey_new(['curve_name' => 'prime256v1', 'private_key_type' => OPENSSL_KEYTYPE_EC]);
        if ($eph === false) {
            throw new RuntimeException('key gen failed');
        }
        $ec = openssl_pkey_get_details($eph)['ec'];
        $asPub = "\x04" . str_pad($ec['x'], 32, "\x00", STR_PAD_LEFT) . str_pad($ec['y'], 32, "\x00", STR_PAD_LEFT);
        $peer = openssl_pkey_get_public(self::publicPem($uaPub));
        $secret = $peer === false ? false : openssl_pkey_derive($peer, $eph, 32);
        if ($secret === false) {
            throw new RuntimeException('ecdh failed');
        }
        $salt = $fixedSalt ?? random_bytes(16);
        $ikm = hash_hkdf('sha256', $secret, 32, "WebPush: info\x00" . $uaPub . $asPub, $auth);
        $cek = hash_hkdf('sha256', $ikm, 16, "Content-Encoding: aes128gcm\x00", $salt);
        $nonce = hash_hkdf('sha256', $ikm, 12, "Content-Encoding: nonce\x00", $salt);
        $tag = '';
        $cipher = openssl_encrypt($plaintext . "\x02", 'aes-128-gcm', $cek, OPENSSL_RAW_DATA, $nonce, $tag, '', 16);
        if ($cipher === false) {
            throw new RuntimeException('encrypt failed');
        }
        return $salt . pack('N', 4096) . chr(65) . $asPub . $cipher . $tag;
    }

    public static function b64uEncode(string $s): string
    {
        return rtrim(strtr(base64_encode($s), '+/', '-_'), '=');
    }

    public static function b64uDecode(string $s): string
    {
        $s = strtr(trim($s), '-_', '+/');
        $d = base64_decode($s . str_repeat('=', (4 - strlen($s) % 4) % 4), true);
        return $d === false ? '' : $d;
    }
}
