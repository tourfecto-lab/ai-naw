<?php

/**
 * Tourfecto - دخول بالرابط السحري (من غير باسورد)
 *
 * - التوكن عشوائي 256 بت، بيتخزن مهشّر (sha256) بس، صالح 15 دقيقة، وبيتستخدم مرة واحدة (UPDATE ذرّي).
 * - الطلب دايمًا بيرجّع نفس الرد سواء الإيميل موجود أو لأ (مفيش كشف إيميلات).
 * - حد طلبات: 3 لكل إيميل كل 15 دقيقة (طلب جديد بيلغي القديم) + حد لكل IP.
 * - الحسابات اللي مفعّلة عليها 2FA مابتدخلش بالرابط (لازم الباسورد + الكود).
 */
class MagicLinkService
{
    public const TTL_SECONDS = 900;
    public const MAX_PER_EMAIL = 3;

    private Database $db;
    private static bool $schemaChecked = false;

    public function __construct(?Database $db = null)
    {
        $this->db = $db ?: Database::getInstance();
        if (!self::$schemaChecked) {
            try {
                $this->db->exec('CREATE TABLE IF NOT EXISTS magic_login_tokens (
                    id INT(11) NOT NULL AUTO_INCREMENT, user_id INT(11) NOT NULL, token_hash CHAR(64) NOT NULL,
                    expires_at DATETIME NOT NULL, used_at DATETIME NULL DEFAULT NULL, request_ip VARCHAR(45) NULL DEFAULT NULL,
                    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP, PRIMARY KEY (id),
                    UNIQUE KEY uniq_token_hash (token_hash), KEY idx_user_created (user_id, created_at)
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4');
            } catch (Throwable $e) {
                error_log('[MagicLinkService] ensureSchema: ' . $e->getMessage());
            }
            self::$schemaChecked = true;
        }
    }

    public static function hash(string $raw): string
    {
        return hash('sha256', $raw);
    }

    /**
     * يعمل توكن للإيميل لو الحساب مؤهل. بيرجّع الرابط الخام (للإرسال/للاختبار) أو null.
     * المتصل لازم يرجّع رد عام في كل الحالات.
     */
    public function issue(string $email, string $ip = ''): ?string
    {
        $email = trim($email);
        if ($email === '' || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
            return null;
        }
        $u = $this->db->query('SELECT id, status, two_factor_enabled FROM users WHERE email = ? LIMIT 1', [$email])[0] ?? null;
        if (!$u || ($u['status'] ?? '') !== 'active' || !empty($u['two_factor_enabled'])) {
            return null;
        }
        $uid = (int) $u['id'];
        $recent = (int) ($this->db->query('SELECT COUNT(*) AS c FROM magic_login_tokens WHERE user_id = ? AND created_at > (NOW() - INTERVAL 15 MINUTE)', [$uid])[0]['c'] ?? 0);
        if ($recent >= self::MAX_PER_EMAIL) {
            return null;
        }
        // طلب جديد بيلغي أي رابط قديم لسه ماتستخدمش
        $this->db->query('UPDATE magic_login_tokens SET used_at = NOW() WHERE user_id = ? AND used_at IS NULL', [$uid]);
        $raw = bin2hex(random_bytes(32));
        $this->db->query(
            'INSERT INTO magic_login_tokens (user_id, token_hash, expires_at, request_ip) VALUES (?, ?, ?, ?)',
            [$uid, self::hash($raw), date('Y-m-d H:i:s', time() + self::TTL_SECONDS), mb_substr($ip, 0, 45)]
        );
        return $raw;
    }

    /** بيبعت الإيميل. false لو الميلر مش متظبط. */
    public function sendLink(string $email, string $raw, string $lang = 'ar'): bool
    {
        $mailer = class_exists('Mailer') ? new Mailer() : null;
        if (!$mailer || !$mailer->isConfigured()) {
            return false;
        }
        $ar = $lang === 'ar';
        $url = rtrim(defined('APP_URL') ? APP_URL : 'https://tourfecto.pro', '/') . '/login/magic/' . $raw;
        $app = defined('APP_NAME') ? APP_NAME : 'Tourfecto';
        $e = static fn ($v) => htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8');
        $subject = $ar ? 'رابط الدخول إلى ' . $app : 'Your ' . $app . ' sign-in link';
        $html = '<div dir="' . ($ar ? 'rtl' : 'ltr') . '" style="font-family:Segoe UI,Tahoma,Arial,sans-serif;max-width:520px;margin:auto;line-height:1.7;color:#0f172a;">'
            . '<p>' . ($ar ? 'دوس على الزرار عشان تدخل حسابك. الرابط صالح 15 دقيقة ولمرة واحدة بس.' : 'Click the button to sign in. The link works once and expires in 15 minutes.') . '</p>'
            . '<p><a href="' . $e($url) . '" style="background:#2563eb;color:#fff;padding:11px 20px;border-radius:10px;text-decoration:none;font-weight:700;">' . ($ar ? 'ادخل حسابي' : 'Sign in') . '</a></p>'
            . '<p style="color:#64748b;font-size:13px;">' . ($ar ? 'لو ماطلبتش الرابط ده تجاهل الرسالة، محدش هيقدر يدخل من غيره.' : 'If you did not request this, ignore this email - nobody can sign in without it.') . '</p></div>';
        $res = $mailer->send($email, '', $subject, $html);
        return !empty($res['success']);
    }

    /** فحص صلاحية الرابط من غير استهلاكه (صفحة التأكيد) */
    public function isValid(string $raw): bool
    {
        if (!preg_match('/^[a-f0-9]{64}$/', $raw)) {
            return false;
        }
        return (bool) $this->db->query('SELECT id FROM magic_login_tokens WHERE token_hash = ? AND used_at IS NULL AND expires_at > NOW() LIMIT 1', [self::hash($raw)]);
    }

    /** استهلاك ذرّي: بيرجّع user_id مرة واحدة بس، وبعدها null */
    public function consume(string $raw): ?int
    {
        if (!preg_match('/^[a-f0-9]{64}$/', $raw)) {
            return null;
        }
        $hash = self::hash($raw);
        $claimed = $this->db->query('UPDATE magic_login_tokens SET used_at = NOW() WHERE token_hash = ? AND used_at IS NULL AND expires_at > NOW()', [$hash]);
        if ((int) $claimed !== 1) {
            return null;
        }
        $uid = (int) ($this->db->query('SELECT user_id FROM magic_login_tokens WHERE token_hash = ? LIMIT 1', [$hash])[0]['user_id'] ?? 0);
        if ($uid <= 0) {
            return null;
        }
        $u = $this->db->query('SELECT status, two_factor_enabled FROM users WHERE id = ? LIMIT 1', [$uid])[0] ?? null;
        if (!$u || ($u['status'] ?? '') !== 'active' || !empty($u['two_factor_enabled'])) {
            return null;
        }
        // الضغط على الرابط من الإيميل بيثبت ملكية الإيميل
        try {
            $this->db->query('UPDATE users SET email_verified_at = COALESCE(email_verified_at, NOW()) WHERE id = ?', [$uid]);
        } catch (Throwable $e) {
        }
        return $uid;
    }
}
