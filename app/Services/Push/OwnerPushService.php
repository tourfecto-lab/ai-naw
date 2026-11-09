<?php

/**
 * Tourfecto - اشتراكات Web Push وتفضيلات إشعارات تطبيق المالك.
 *
 * - كل اشتراك مربوط بالمستخدم اللي سجّله (user_id)، والإلغاء بيمسح اشتراك المستخدم ده بس.
 * - الأحداث المدعومة: حجز جديد (booking) وعميل محتمل جديد (lead). النص عام وقصير: مفيش أسماء ولا أرقام ولا مبالغ.
 * - شغّال "بهدوء": لو الجداول مش موجودة (الـ migration لسه) أو الخدمة مقفولة، كل دالة بترجّع قيمة آمنة من غير استثناء.
 */
class OwnerPushService
{
    public const MAX_SUBS_PER_USER = 10;
    public const EVENTS = ['booking', 'lead'];
    /** نوع إشعار الجرس -> حدث push */
    private const TYPE_TO_EVENT = ['booking_new' => 'booking', 'site_lead_new' => 'lead'];

    private const TEXT = [
        'booking' => ['title' => 'حجز جديد', 'body' => 'وصلك حجز جديد. افتح التطبيق للتفاصيل.'],
        'lead' => ['title' => 'عميل محتمل جديد', 'body' => 'وصلك طلب تواصل جديد. افتح التطبيق للتفاصيل.'],
    ];

    private Database $db;
    private WebPushService $push;

    public function __construct(?Database $db = null, ?WebPushService $push = null)
    {
        $this->db = $db ?: Database::getInstance();
        $this->push = $push ?: new WebPushService();
    }

    public function webPush(): WebPushService
    {
        return $this->push;
    }

    // ------------------------------------------------------------------ hook من Notification::notify

    /** بيتنادى بعد حفظ إشعار الجرس. أي فشل بيتبلع. */
    public static function fromNotification(int $userId, string $type): void
    {
        $event = self::TYPE_TO_EVENT[$type] ?? null;
        if ($event === null || $userId <= 0) {
            return;
        }
        try {
            (new self())->notifyEvent($userId, $event);
        } catch (Throwable $e) {
            error_log('[OwnerPush] ' . $e->getMessage());
        }
    }

    /** @return int عدد الأجهزة اللي اتبعتلها فعلًا */
    public function notifyEvent(int $userId, string $event, ?int $now = null): int
    {
        if (!isset(self::TEXT[$event]) || !$this->push->isReady()) {
            return 0;
        }
        $prefs = $this->prefs($userId);
        if (empty($prefs['push_' . $event]) || self::inQuietHours($prefs, $now ?? time())) {
            return 0;
        }
        $sent = 0;
        foreach ($this->subscriptions($userId) as $sub) {
            $t = self::TEXT[$event];
            $r = $this->push->send($sub, ['tf' => 1, 'event' => $event, 'title' => $t['title'], 'body' => $t['body'], 'tag' => 'tf-' . $event]);
            if ($r['ok']) {
                $sent++;
                $this->exec('UPDATE owner_push_subscriptions SET failures = 0, last_success_at = NOW() WHERE id = ?', [(int) $sub['id']]);
            } elseif ($r['gone'] || (int) $sub['failures'] >= 4) {
                $this->exec('DELETE FROM owner_push_subscriptions WHERE id = ?', [(int) $sub['id']]);
            } else {
                $this->exec('UPDATE owner_push_subscriptions SET failures = failures + 1 WHERE id = ?', [(int) $sub['id']]);
            }
        }
        return $sent;
    }

    // ------------------------------------------------------------------ الاشتراكات

    /** @return array{ok:bool,error?:string} */
    public function subscribe(int $userId, string $endpoint, string $p256dh, string $auth, string $userAgent = ''): array
    {
        if ($userId <= 0) {
            return ['ok' => false, 'error' => 'unauthorized'];
        }
        if (!$this->push->isReady()) {
            return ['ok' => false, 'error' => 'push_disabled'];
        }
        $pub = WebPushService::b64uDecode($p256dh);
        $secret = WebPushService::b64uDecode($auth);
        if (!WebPushService::isAllowedEndpoint($endpoint) || strlen($pub) !== 65 || $pub[0] !== "\x04" || strlen($secret) !== 16) {
            return ['ok' => false, 'error' => 'invalid_subscription'];
        }
        $hash = hash('sha256', $endpoint);
        try {
            $existing = $this->db->query('SELECT user_id FROM owner_push_subscriptions WHERE endpoint_hash = ? LIMIT 1', [$hash])[0] ?? null;
            if (!$existing) {
                $count = (int) ($this->db->query('SELECT COUNT(*) c FROM owner_push_subscriptions WHERE user_id = ?', [$userId])[0]['c'] ?? 0);
                if ($count >= self::MAX_SUBS_PER_USER) {
                    return ['ok' => false, 'error' => 'too_many_devices'];
                }
            }
            // نفس المتصفح لو اتسجّل بحساب تاني: الاشتراك بيتنقل للمستخدم الحالي (endpoint واحد = جهاز واحد)
            $this->db->exec(
                'INSERT INTO owner_push_subscriptions (user_id, endpoint_hash, endpoint, p256dh, auth, user_agent) VALUES (?, ?, ?, ?, ?, ?)
                 ON DUPLICATE KEY UPDATE user_id = VALUES(user_id), endpoint = VALUES(endpoint), p256dh = VALUES(p256dh), auth = VALUES(auth), user_agent = VALUES(user_agent), failures = 0',
                [$userId, $hash, $endpoint, $p256dh, $auth, mb_substr($userAgent, 0, 200)]
            );
            return ['ok' => true];
        } catch (Throwable $e) {
            return ['ok' => false, 'error' => 'storage_unavailable'];
        }
    }

    public function unsubscribe(int $userId, string $endpoint): bool
    {
        if ($userId <= 0 || $endpoint === '') {
            return false;
        }
        return $this->exec('DELETE FROM owner_push_subscriptions WHERE user_id = ? AND endpoint_hash = ?', [$userId, hash('sha256', $endpoint)]);
    }

    /** @return array<int,array> */
    public function subscriptions(int $userId): array
    {
        try {
            return $this->db->query('SELECT id, endpoint, p256dh, auth, failures FROM owner_push_subscriptions WHERE user_id = ? ORDER BY id DESC LIMIT ' . self::MAX_SUBS_PER_USER, [$userId]);
        } catch (Throwable $e) {
            return [];
        }
    }

    public function hasSubscription(int $userId, string $endpoint): bool
    {
        try {
            return (bool) ($this->db->query('SELECT 1 FROM owner_push_subscriptions WHERE user_id = ? AND endpoint_hash = ? LIMIT 1', [$userId, hash('sha256', $endpoint)])[0] ?? false);
        } catch (Throwable $e) {
            return false;
        }
    }

    // ------------------------------------------------------------------ التفضيلات

    public static function defaultPrefs(): array
    {
        return ['push_booking' => 1, 'push_lead' => 1, 'quiet_enabled' => 0, 'quiet_start' => '22:00', 'quiet_end' => '08:00', 'tz_offset' => 0];
    }

    public function prefs(int $userId): array
    {
        $out = self::defaultPrefs();
        try {
            $row = $this->db->query('SELECT push_booking, push_lead, quiet_enabled, quiet_start, quiet_end, tz_offset FROM owner_notification_prefs WHERE user_id = ? LIMIT 1', [$userId])[0] ?? null;
            if ($row) {
                $out = array_merge($out, array_intersect_key($row, $out));
            }
        } catch (Throwable $e) {
            // الجدول لسه مش موجود: الافتراضي
        }
        return $out;
    }

    /** @return array{ok:bool,error?:string,prefs?:array} */
    public function savePrefs(int $userId, array $in): array
    {
        $clean = self::sanitizePrefs($in);
        if ($clean === null) {
            return ['ok' => false, 'error' => 'invalid_prefs'];
        }
        $ok = $this->exec(
            'INSERT INTO owner_notification_prefs (user_id, push_booking, push_lead, quiet_enabled, quiet_start, quiet_end, tz_offset) VALUES (?, ?, ?, ?, ?, ?, ?)
             ON DUPLICATE KEY UPDATE push_booking = VALUES(push_booking), push_lead = VALUES(push_lead), quiet_enabled = VALUES(quiet_enabled),
                quiet_start = VALUES(quiet_start), quiet_end = VALUES(quiet_end), tz_offset = VALUES(tz_offset)',
            [$userId, $clean['push_booking'], $clean['push_lead'], $clean['quiet_enabled'], $clean['quiet_start'], $clean['quiet_end'], $clean['tz_offset']]
        );
        return $ok ? ['ok' => true, 'prefs' => $clean] : ['ok' => false, 'error' => 'storage_unavailable'];
    }

    /** @return array|null null لو القيمة غلط (وقت مش HH:MM مثلًا) */
    public static function sanitizePrefs(array $in): ?array
    {
        $d = self::defaultPrefs();
        $flag = static fn ($v, int $def): int => $v === null ? $def : (filter_var($v, FILTER_VALIDATE_BOOLEAN) ? 1 : 0);
        $time = static fn ($v, string $def): ?string => $v === null || $v === '' ? $def : (preg_match('/^([01]\d|2[0-3]):[0-5]\d$/', (string) $v) ? (string) $v : null);
        $start = $time($in['quiet_start'] ?? null, $d['quiet_start']);
        $end = $time($in['quiet_end'] ?? null, $d['quiet_end']);
        $tz = $in['tz_offset'] ?? 0;
        if ($start === null || $end === null || !is_numeric($tz) || (int) $tz < -840 || (int) $tz > 840) {
            return null;
        }
        return [
            'push_booking' => $flag($in['push_booking'] ?? null, 1),
            'push_lead' => $flag($in['push_lead'] ?? null, 1),
            'quiet_enabled' => $flag($in['quiet_enabled'] ?? null, 0),
            'quiet_start' => $start, 'quiet_end' => $end, 'tz_offset' => (int) $tz,
        ];
    }

    /** دالة نقية: هل الوقت (UTC timestamp) جوه ساعات الهدوء بتوقيت المستخدم؟ بتدعم الفترة اللي بتعدّي منتصف الليل. */
    public static function inQuietHours(array $prefs, int $utcNow): bool
    {
        if (empty($prefs['quiet_enabled'])) {
            return false;
        }
        $toMin = static fn (string $t): int => (int) substr($t, 0, 2) * 60 + (int) substr($t, 3, 2);
        $start = $toMin((string) $prefs['quiet_start']);
        $end = $toMin((string) $prefs['quiet_end']);
        if ($start === $end) {
            return false;
        }
        $local = ((int) floor($utcNow / 60) + (int) ($prefs['tz_offset'] ?? 0)) % 1440;
        $local = ($local + 1440) % 1440;
        return $start < $end ? ($local >= $start && $local < $end) : ($local >= $start || $local < $end);
    }

    private function exec(string $sql, array $params): bool
    {
        try {
            return (bool) $this->db->exec($sql, $params);
        } catch (Throwable $e) {
            return false;
        }
    }
}
