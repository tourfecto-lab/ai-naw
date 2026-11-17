<?php

/**
 * Tourfecto - حواجز الأمان المشتركة لأي إيميل تلقائي:
 *  - مفتاح الإيقاف الطارئ للحساب + ساعات الهدوء (توقيت صاحب الحساب) + حد التكرار لكل شخص.
 *  - حد التكرار بيعدّ كل اللي اتبعت للشخص ده: الوصفات + رسائل ما بعد الحجز + الحملات.
 *  - القائمة المحظورة / إلغاء الاشتراك.
 * كله بيشتغل حتى لو migration 2026_11_18_000001_automation_recipes.sql ماتشغّلش (الجداول بتتعمل لوحدها).
 */
class AutomationRecipeGuard
{
    public const DEFAULT_QUIET_START = 21;
    public const DEFAULT_QUIET_END = 8;
    public const DEFAULT_CAP_HOURS = 24;

    /** @var object */
    private $db;
    /** @var callable|null fn(): int */
    private $clock;
    private static array $schemaDone = [];

    public function __construct($db = null, ?callable $clock = null)
    {
        $this->db = $db ?? Database::getInstance();
        $this->clock = $clock;
        self::ensureSchema($this->db);
    }

    public function now(): int
    {
        return $this->clock ? (int) call_user_func($this->clock) : time();
    }

    public static function ensureSchema($db): void
    {
        $id = spl_object_id($db);
        if (isset(self::$schemaDone[$id])) {
            return;
        }
        self::$schemaDone[$id] = true;
        try {
            $file = dirname(__DIR__, 3) . '/database/migrations/2026_11_18_000001_automation_recipes.sql';
            $sql = is_file($file) ? (string) file_get_contents($file) : '';
            $sql = preg_replace('/^\s*--.*$/m', '', $sql) ?? '';
            foreach (array_filter(array_map('trim', explode(';', $sql))) as $stmt) {
                if (stripos($stmt, 'CREATE TABLE') === 0) {
                    $db->exec($stmt);
                }
            }
        } catch (\Throwable $e) {
            error_log('[AutomationRecipeGuard] ensureSchema: ' . $e->getMessage());
        }
    }

    // ------------------------------------------------------------ إعدادات الحساب

    public function settings(int $userId): array
    {
        $row = null;
        try {
            $row = $this->db->query('SELECT * FROM automation_account_settings WHERE user_id = ? LIMIT 1', [$userId])[0] ?? null;
        } catch (\Throwable $e) {
        }
        return [
            'kill_switch' => $row ? (int) $row['kill_switch'] : 0,
            'quiet_enabled' => $row ? (int) $row['quiet_enabled'] : 1,
            'quiet_start' => $row ? (int) $row['quiet_start'] : self::DEFAULT_QUIET_START,
            'quiet_end' => $row ? (int) $row['quiet_end'] : self::DEFAULT_QUIET_END,
            'freq_cap_hours' => $row ? (int) $row['freq_cap_hours'] : self::DEFAULT_CAP_HOURS,
        ];
    }

    public function saveSettings(int $userId, array $in): array
    {
        $cur = $this->settings($userId);
        $new = $cur;
        foreach (['kill_switch', 'quiet_enabled'] as $k) {
            if (array_key_exists($k, $in)) {
                $new[$k] = !empty($in[$k]) && $in[$k] !== 'false' && $in[$k] !== '0' ? 1 : 0;
            }
        }
        foreach (['quiet_start' => [0, 23], 'quiet_end' => [0, 23], 'freq_cap_hours' => [0, 168]] as $k => [$lo, $hi]) {
            if (array_key_exists($k, $in) && $in[$k] !== '') {
                $v = (int) $in[$k];
                if ($v < $lo || $v > $hi) {
                    return ['success' => false, 'error' => 'invalid_' . $k];
                }
                $new[$k] = $v;
            }
        }
        $this->db->query(
            'INSERT INTO automation_account_settings (user_id, kill_switch, quiet_enabled, quiet_start, quiet_end, freq_cap_hours)
             VALUES (?, ?, ?, ?, ?, ?)
             ON DUPLICATE KEY UPDATE kill_switch = VALUES(kill_switch), quiet_enabled = VALUES(quiet_enabled),
                quiet_start = VALUES(quiet_start), quiet_end = VALUES(quiet_end), freq_cap_hours = VALUES(freq_cap_hours)',
            [$userId, $new['kill_switch'], $new['quiet_enabled'], $new['quiet_start'], $new['quiet_end'], $new['freq_cap_hours']]
        );
        return ['success' => true, 'settings' => $this->settings($userId)];
    }

    public function killSwitchOn(int $userId): bool
    {
        return !empty($this->settings($userId)['kill_switch']);
    }

    // ------------------------------------------------------------ ساعات الهدوء

    public function ownerTimezone(int $userId): DateTimeZone
    {
        $tz = 'Africa/Cairo';
        try {
            $r = $this->db->query('SELECT timezone FROM users WHERE id = ? LIMIT 1', [$userId])[0] ?? null;
            if ($r && !empty($r['timezone'])) {
                $tz = (string) $r['timezone'];
            }
        } catch (\Throwable $e) {
        }
        try {
            return new DateTimeZone($tz);
        } catch (\Throwable $e) {
            return new DateTimeZone('Africa/Cairo');
        }
    }

    /** ساعة صاحب الحساب دلوقتي (0-23) */
    public function ownerHour(int $userId): int
    {
        return (int) (new DateTimeImmutable('@' . $this->now()))->setTimezone($this->ownerTimezone($userId))->format('G');
    }

    public static function hourInQuiet(int $hour, int $start, int $end): bool
    {
        if ($start === $end) {
            return false;
        }
        return $start < $end ? ($hour >= $start && $hour < $end) : ($hour >= $start || $hour < $end);
    }

    public function inQuietHours(int $userId, ?array $settings = null): bool
    {
        $s = $settings ?? $this->settings($userId);
        if (empty($s['quiet_enabled'])) {
            return false;
        }
        return self::hourInQuiet($this->ownerHour($userId), (int) $s['quiet_start'], (int) $s['quiet_end']);
    }

    // ------------------------------------------------------------ حد التكرار

    /** آخر مرة اتبعت فيها إيميل تلقائي للشخص ده (timestamp) أو null — من كل المصادر */
    public function lastAutomatedEmailAt(int $userId, string $email): ?int
    {
        $email = strtolower(trim($email));
        if ($email === '') {
            return null;
        }
        $queries = [
            "SELECT UNIX_TIMESTAMP(MAX(updated_at)) t FROM automation_runs WHERE user_id = ? AND contact_email = ? AND action = 'email' AND result = 'sent'",
            "SELECT UNIX_TIMESTAMP(MAX(sent_at)) t FROM email_drip_log WHERE user_id = ? AND email = ? AND status = 'sent'",
            "SELECT UNIX_TIMESTAMP(MAX(COALESCE(c.sent_at, r.created_at))) t FROM email_campaign_recipients r
               JOIN email_campaigns c ON c.id = r.campaign_id
              WHERE c.user_id = ? AND r.email = ? AND r.status IN ('sent','opened','clicked')",
        ];
        $max = null;
        foreach ($queries as $q) {
            try {
                $t = $this->db->query($q, [$userId, $email])[0]['t'] ?? null;
                if ($t !== null && (int) $t > 0 && ($max === null || (int) $t > $max)) {
                    $max = (int) $t;
                }
            } catch (\Throwable $e) {
                // جدول مش موجود: نتخطاه
            }
        }
        return $max;
    }

    /** لو الشخص محتاج يستنى: بيرجّع timestamp اللي هيتفتح فيه، وإلا null */
    public function capBlockedUntil(int $userId, string $email, ?array $settings = null): ?int
    {
        $s = $settings ?? $this->settings($userId);
        $hours = (int) $s['freq_cap_hours'];
        if ($hours <= 0) {
            return null;
        }
        $last = $this->lastAutomatedEmailAt($userId, $email);
        if ($last === null) {
            return null;
        }
        $until = $last + $hours * 3600;
        return $until > $this->now() ? $until : null;
    }

    // ------------------------------------------------------------ القوائم المحظورة

    /** @return string|null كود السبب (suppressed) لو ممنوع */
    public function suppressionReason(int $userId, string $email): ?string
    {
        $email = strtolower(trim($email));
        try {
            if (!empty($this->db->query('SELECT id FROM email_suppressions WHERE user_id = ? AND email = ? LIMIT 1', [$userId, $email]))) {
                return 'suppressed';
            }
        } catch (\Throwable $e) {
        }
        try {
            if (!empty($this->db->query(
                "SELECT 1 AS x FROM email_global_suppressions gs WHERE (gs.kind = 'email' AND gs.value = ?) OR (gs.kind = 'domain' AND gs.value = SUBSTRING_INDEX(?, '@', -1)) LIMIT 1",
                [$email, $email]
            ))) {
                return 'suppressed';
            }
        } catch (\Throwable $e) {
        }
        return null;
    }

    public function subscriber(int $userId, string $email): ?array
    {
        try {
            return $this->db->query('SELECT * FROM email_subscribers WHERE user_id = ? AND email = ? LIMIT 1', [$userId, strtolower(trim($email))])[0] ?? null;
        } catch (\Throwable $e) {
            return null;
        }
    }

    /** يضمن وجود صف مشترك (عشان رابط إلغاء الاشتراك) للإيميلات غير التسويقية */
    public function ensureSubscriber(int $userId, string $email, string $name): ?array
    {
        $email = strtolower(trim($email));
        $sub = $this->subscriber($userId, $email);
        if ($sub) {
            return $sub;
        }
        try {
            $this->db->query(
                "INSERT IGNORE INTO email_subscribers (user_id, email, name, status, unsubscribe_token, source) VALUES (?, ?, ?, 'subscribed', ?, 'automation_recipe')",
                [$userId, $email, $name !== '' ? $name : null, bin2hex(random_bytes(24))]
            );
        } catch (\Throwable $e) {
            return null;
        }
        return $this->subscriber($userId, $email);
    }

    /** كل فحوصات "ينفع نبعت؟" ما عدا الهدوء والتكرار. null = ينفع */
    public function emailBlockReason(int $userId, string $email, bool $marketing): ?string
    {
        $email = strtolower(trim($email));
        if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
            return 'no_email';
        }
        if ($r = $this->suppressionReason($userId, $email)) {
            return $r;
        }
        $sub = $this->subscriber($userId, $email);
        if ($sub && (string) $sub['status'] !== 'subscribed') {
            return 'unsubscribed';
        }
        if ($marketing && !$sub) {
            return 'not_subscribed';
        }
        return null;
    }
}
