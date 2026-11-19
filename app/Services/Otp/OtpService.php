<?php

/**
 * Tourfecto - خدمة التحقق برقم الموبايل (OTP) المستقلة عن المزوّد.
 *
 *  issue():  كود 6 أرقام مخزّن مُهَشّ (hash_hmac) / صلاحية 10 دقايق / تبريد 60 ثانية بين الرسايل لنفس الرقم /
 *            حد ساعة لكل رقم ولكل IP / فحص CostGuard بمزوّد 'sms' قبل أي إرسال مدفوع.
 *  verify(): 5 محاولات كحد أقصى لكل كود، مقارنة ثابتة الزمن (hash_equals)، الكود بيتحرق بعد النجاح.
 * كل النتايج مصفوفات {ok, code, message,...} ومابترميش استثناءات للمتصل.
 * مقفولة افتراضيًا (otp_enabled=0) وبتفشل بأمان لو جداول الـ migration مش موجودة.
 */
class OtpService
{
    public const TTL = 600;
    public const MAX_ATTEMPTS = 5;
    public const COOLDOWN = 60;
    public const HOUR = 3600;

    /** @var int|null للاختبارات */
    private static $nowOverride = null;

    public static function now(): int
    {
        return self::$nowOverride ?? time();
    }

    public static function setNow(?int $ts): void
    {
        self::$nowOverride = $ts;
    }

    private static function ts(int $t): string
    {
        return gmdate('Y-m-d H:i:s', $t);
    }

    private static function fail(string $code, string $message, array $extra = []): array
    {
        return ['ok' => false, 'code' => $code, 'message' => $message] + $extra;
    }

    private static function secret(): string
    {
        $base = defined('JWT_SECRET') && JWT_SECRET !== '' ? JWT_SECRET : (defined('ENCRYPTION_KEY') ? (string) ENCRYPTION_KEY : 'tourfecto-otp-fallback');
        return hash_hmac('sha256', 'tourfecto-phone-otp-v1', (string) $base);
    }

    public static function hashCode(string $phoneE164, string $code): string
    {
        return hash_hmac('sha256', $phoneE164 . '|' . $code, self::secret());
    }

    public static function generateCode(): string
    {
        return str_pad((string) random_int(0, 999999), 6, '0', STR_PAD_LEFT);
    }

    /**
     * @return array{ok:bool,code:string,message:string,phone?:string,expires_in?:int,retry_after?:int}
     */
    public static function issue(string $rawPhone, ?int $userId = null, string $ip = '', string $lang = 'ar', ?OtpProviderInterface $provider = null): array
    {
        try {
            if (!OtpPolicy::enabled()) {
                return self::fail('disabled', 'التحقق برقم الموبايل مش مفعّل.');
            }
            if (!OtpPolicy::available()) {
                return self::fail('unavailable', 'الخدمة لسه مش جاهزة.');
            }
            $phone = PhoneNumber::normalize($rawPhone, OtpPolicy::setting('otp_default_country'));
            if ($phone === null) {
                return self::fail('invalid_phone', 'رقم الموبايل مش صحيح. اكتبه بالشكل 01012345678 أو بكود الدولة.');
            }
            $provider = $provider ?? OtpPolicy::provider();
            if (!$provider->isConfigured()) {
                return self::fail('provider_not_configured', 'مزوّد الرسائل لسه مش مضبوط.');
            }
            $db = Database::getInstance();
            $now = self::now();
            $ip = substr($ip, 0, 45);

            $last = $db->query('SELECT created_at FROM phone_otp_codes WHERE phone = ? ORDER BY id DESC LIMIT 1', [$phone]);
            if (!empty($last)) {
                $wait = self::COOLDOWN - ($now - (int) strtotime($last[0]['created_at'] . ' UTC'));
                if ($wait > 0) {
                    return self::fail('cooldown', "استنى {$wait} ثانية قبل ما تطلب كود جديد.", ['retry_after' => $wait]);
                }
            }
            $since = self::ts($now - self::HOUR);
            $byPhone = $db->query('SELECT COUNT(*) AS c FROM phone_otp_codes WHERE phone = ? AND created_at >= ?', [$phone, $since]);
            if ((int) ($byPhone[0]['c'] ?? 0) >= OtpPolicy::limit('otp_max_per_phone_hour')) {
                return self::fail('rate_limited_phone', 'طلبت أكواد كتير للرقم ده. جرّب بعد ساعة.', ['retry_after' => self::HOUR]);
            }
            if ($ip !== '') {
                $byIp = $db->query('SELECT COUNT(*) AS c FROM phone_otp_codes WHERE ip = ? AND created_at >= ?', [$ip, $since]);
                if ((int) ($byIp[0]['c'] ?? 0) >= OtpPolicy::limit('otp_max_per_ip_hour')) {
                    return self::fail('rate_limited_ip', 'طلبات كتير من نفس الجهاز. جرّب بعد ساعة.', ['retry_after' => self::HOUR]);
                }
            }
            $cost = OtpPolicy::costPerSms();
            $paid = $provider->name() !== 'log';
            if ($paid && !CostGuard::allow('sms', $cost)) {
                return self::fail('cost_blocked', 'إرسال الرسائل متوقف مؤقتًا. جرّب بعد شوية.');
            }

            $code = $provider->managesCodes() ? '' : self::generateCode();
            $hash = self::hashCode($phone, $code !== '' ? $code : bin2hex(random_bytes(8)));
            $db->exec(
                "INSERT INTO phone_otp_codes (user_id, phone, code_hash, provider, ip, attempts, status, expires_at, created_at) VALUES (?,?,?,?,?,0,'pending',?,?)",
                [$userId && $userId > 0 ? $userId : null, $phone, $hash, $provider->name(), $ip !== '' ? $ip : null, self::ts($now + self::TTL), self::ts($now)]
            );
            $id = (int) $db->getConnection()->lastInsertId();
            // الكود السابق المعلّق بيتبطل: كود واحد صالح لكل رقم
            $db->exec("UPDATE phone_otp_codes SET status = 'expired' WHERE phone = ? AND status = 'pending' AND id < ?", [$phone, $id]);

            $res = $provider->send($phone, $code, $lang);
            if (empty($res['ok'])) {
                $db->exec("UPDATE phone_otp_codes SET status = 'failed' WHERE id = ?", [$id]);
                Logger::warning('OTP send failed', ['provider' => $provider->name(), 'error' => $res['error'] ?? '']);
                return self::fail('send_failed', 'معرفناش نبعت الرسالة. جرّب تاني بعد شوية.');
            }
            if ($paid) {
                CostLedger::record('sms', 'otp', isset($res['cost_usd']) && $res['cost_usd'] !== null ? (float) $res['cost_usd'] : $cost, 1, $userId && $userId > 0 ? $userId : null);
            }
            return ['ok' => true, 'code' => 'sent', 'message' => 'بعتنالك كود التحقق.', 'phone' => $phone, 'expires_in' => self::TTL];
        } catch (Throwable $e) {
            Logger::error('OTP issue error', ['error' => $e->getMessage()]);
            return self::fail('error', 'حصلت مشكلة. جرّب تاني.');
        }
    }

    /** @return array{ok:bool,code:string,message:string,phone?:string,attempts_left?:int} */
    public static function verify(string $rawPhone, string $code, ?int $userId = null, ?OtpProviderInterface $provider = null): array
    {
        try {
            if (!OtpPolicy::enabled()) {
                return self::fail('disabled', 'التحقق برقم الموبايل مش مفعّل.');
            }
            if (!OtpPolicy::available()) {
                return self::fail('unavailable', 'الخدمة لسه مش جاهزة.');
            }
            $phone = PhoneNumber::normalize($rawPhone, OtpPolicy::setting('otp_default_country'));
            $code = trim($code);
            if ($phone === null || !preg_match('/^\d{4,8}$/', $code)) {
                return self::fail('invalid_code', 'الكود مش صحيح.');
            }
            $db = Database::getInstance();
            $now = self::now();
            $rows = $db->query("SELECT * FROM phone_otp_codes WHERE phone = ? AND status = 'pending' ORDER BY id DESC LIMIT 1", [$phone]);
            if (empty($rows)) {
                return self::fail('no_code', 'مفيش كود شغّال للرقم ده. اطلب كود جديد.');
            }
            $row = $rows[0];
            $id = (int) $row['id'];
            if ((int) strtotime($row['expires_at'] . ' UTC') <= $now) {
                $db->exec("UPDATE phone_otp_codes SET status = 'expired' WHERE id = ?", [$id]);
                return self::fail('expired', 'الكود انتهت صلاحيته. اطلب كود جديد.');
            }
            if ($userId && $row['user_id'] !== null && (int) $row['user_id'] !== $userId) {
                return self::fail('no_code', 'مفيش كود شغّال للرقم ده. اطلب كود جديد.');
            }
            // زيادة المحاولات ذريًا قبل المقارنة: الطلبات المتوازية مش هتعدّي الحد
            $db->exec('UPDATE phone_otp_codes SET attempts = attempts + 1 WHERE id = ? AND attempts < ?', [$id, self::MAX_ATTEMPTS]);
            $fresh = $db->query('SELECT attempts FROM phone_otp_codes WHERE id = ?', [$id]);
            $attempts = (int) ($fresh[0]['attempts'] ?? self::MAX_ATTEMPTS);
            if ($attempts >= self::MAX_ATTEMPTS && (int) $row['attempts'] >= self::MAX_ATTEMPTS) {
                $db->exec("UPDATE phone_otp_codes SET status = 'locked' WHERE id = ?", [$id]);
                return self::fail('locked', 'جرّبت محاولات كتير. اطلب كود جديد.', ['attempts_left' => 0]);
            }
            $provider = $provider ?? OtpPolicy::provider((string) $row['provider']);
            if ($provider->managesCodes()) {
                $r = $provider->check($phone, $code);
                if (empty($r['ok'])) {
                    return self::fail('provider_error', 'معرفناش نتحقق دلوقتي. جرّب تاني.');
                }
                $match = !empty($r['approved']);
            } else {
                $match = hash_equals((string) $row['code_hash'], self::hashCode($phone, $code));
            }
            if (!$match) {
                $left = max(0, self::MAX_ATTEMPTS - $attempts);
                if ($left === 0) {
                    $db->exec("UPDATE phone_otp_codes SET status = 'locked' WHERE id = ?", [$id]);
                }
                return self::fail($left === 0 ? 'locked' : 'wrong_code', $left === 0 ? 'جرّبت محاولات كتير. اطلب كود جديد.' : 'الكود غلط.', ['attempts_left' => $left]);
            }
            $db->exec("UPDATE phone_otp_codes SET status = 'verified', verified_at = ? WHERE id = ? AND status = 'pending'", [self::ts($now), $id]);
            if ($userId && $userId > 0) {
                $db->exec(
                    'INSERT INTO phone_verifications (user_id, phone, provider, verified_at) VALUES (?,?,?,?) ON DUPLICATE KEY UPDATE phone = VALUES(phone), provider = VALUES(provider), verified_at = VALUES(verified_at)',
                    [$userId, $phone, $provider->name(), self::ts($now)]
                );
            }
            return ['ok' => true, 'code' => 'verified', 'message' => 'تم التحقق من رقمك.', 'phone' => $phone];
        } catch (Throwable $e) {
            Logger::error('OTP verify error', ['error' => $e->getMessage()]);
            return self::fail('error', 'حصلت مشكلة. جرّب تاني.');
        }
    }
}
