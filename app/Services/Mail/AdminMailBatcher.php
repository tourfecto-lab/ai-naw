<?php

/**
 * Tourfecto - تجميع تنبيهات الأدمن في إيميل واحد
 *
 * بدل إيميل لكل حدث (تسجيل جديد، دخول، تنبيه صحة...) كل ده بيتحط في admin_mail_batch وبيتبعت ملخص واحد
 * كل N دقيقة (admin_mail_batch_minutes، الافتراضي 30). الأحداث المتكررة بنفس المفتاح بتتجمّع (occurrences).
 * العاجل بس بيتبعت فورًا (فشل صحة حرج، دفع فشل) بحد أقصى مرة كل 6 ساعات لكل مفتاح،
 * والباقي بيوصل كإشعار داخل اللوحة + الملخص. لو الجدول مش موجود available() = false والمُستدعي يرجع للسلوك القديم.
 */
class AdminMailBatcher
{
    public const URGENT_REPEAT_HOURS = 6;
    public const MAX_RECIPIENTS = 5;
    private const LAST_FLUSH_KEY = 'admin_mail_last_digest_at';

    /** @var callable|null مصنع Mailer للاختبارات */
    public static $mailerFactory = null;

    /** @var bool|null */
    private static $available = null;

    private static function mailer(): Mailer
    {
        return self::$mailerFactory ? (self::$mailerFactory)() : new Mailer();
    }

    public static function resetCache(): void
    {
        self::$available = null;
    }

    public static function available(): bool
    {
        if (self::$available !== null) {
            return self::$available;
        }
        try {
            self::$available = !empty(Database::getInstance()->query("SHOW TABLES LIKE 'admin_mail_batch'"));
        } catch (Throwable $e) {
            self::$available = false;
        }
        return self::$available;
    }

    /**
     * العاجل بس (القايمة القصيرة): فشل فحص صحة حرج، ودفعات فشلت. فحوصات البريد نفسها مش عاجلة (الإيميل ممكن يكون هو الواقع).
     */
    public static function isUrgent(string $alertKey, string $severity): bool
    {
        if (strpos($alertKey, 'health.mail_') === 0) {
            return false;
        }
        if ($alertKey === 'health.payments_failed' || strpos($alertKey, 'event.payment_failed') === 0) {
            return true;
        }
        return $severity === 'critical' && strpos($alertKey, 'health.') === 0;
    }

    /**
     * يضيف حدث للملخص (أو يدمجه في حدث مطابق لسه ماتبعتش).
     * @param array{severity?:string,link?:string,payload?:array} $opt
     */
    public static function add(string $kind, string $dedupeKey, string $title, string $body = '', array $opt = []): bool
    {
        if (!self::available()) {
            return false;
        }
        try {
            $db = Database::getInstance();
            $key = mb_substr($dedupeKey, 0, 190);
            $payload = isset($opt['payload']) ? json_encode($opt['payload'], JSON_UNESCAPED_UNICODE) : null;
            $upd = $db->query(
                'UPDATE admin_mail_batch SET occurrences = occurrences + 1, last_at = NOW(), title = ?, body = ?, payload = COALESCE(?, payload)
                  WHERE kind = ? AND dedupe_key = ? AND sent_at IS NULL',
                [mb_substr($title, 0, 255), $body, $payload, $kind, $key]
            );
            if ($upd) {
                return true;
            }
            $db->query(
                'INSERT INTO admin_mail_batch (kind, dedupe_key, severity, title, body, link, payload) VALUES (?, ?, ?, ?, ?, ?, ?)',
                [$kind, $key, $opt['severity'] ?? 'info', mb_substr($title, 0, 255), $body, $opt['link'] ?? null, $payload]
            );
            return true;
        } catch (Throwable $e) {
            error_log('[AdminMailBatcher] add: ' . $e->getMessage());
            return false;
        }
    }

    /** عدد الأحداث المنتظرة في الملخص القادم */
    public static function pendingCount(): int
    {
        if (!self::available()) {
            return 0;
        }
        try {
            return (int) (Database::getInstance()->query("SELECT COALESCE(SUM(occurrences),0) n FROM admin_mail_batch WHERE sent_at IS NULL AND kind <> 'urgent'")[0]['n'] ?? 0);
        } catch (Throwable $e) {
            return 0;
        }
    }

    // ------------------------------------------------------------------ عاجل

    /**
     * إيميل فوري لحدث عاجل، مرة كل 6 ساعات لكل مفتاح (الباقي بيتدمج).
     * @return bool اتبعت فعلًا (أو اتأجل في طابور البريد)
     */
    public static function sendUrgent(string $key, string $subject, string $html): bool
    {
        if (!self::available()) {
            return false;
        }
        try {
            $db = Database::getInstance();
            $recent = $db->query(
                "SELECT id FROM admin_mail_batch WHERE kind = 'urgent' AND dedupe_key = ? AND sent_at >= DATE_SUB(NOW(), INTERVAL " . self::URGENT_REPEAT_HOURS . ' HOUR) LIMIT 1',
                [mb_substr($key, 0, 190)]
            );
            if ($recent) {
                $db->query('UPDATE admin_mail_batch SET occurrences = occurrences + 1, last_at = NOW() WHERE id = ?', [(int) $recent[0]['id']]);
                return false;
            }
            $db->query("INSERT INTO admin_mail_batch (kind, dedupe_key, severity, title, sent_at) VALUES ('urgent', ?, 'critical', ?, NOW())", [mb_substr($key, 0, 190), mb_substr($subject, 0, 255)]);
        } catch (Throwable $e) {
            return false;
        }
        $ok = false;
        foreach (self::recipients() as $to) {
            // عاجل لكن مش حرج للعملاء: فئة normal عشان مايزاحمش رسايل العملاء ولا يتحسب على ميزانية bulk
            $r = self::mailer()->context('admin_alert')->priority(MailPolicy::NORMAL)->send($to, 'Tourfecto Admin', $subject, $html);
            $ok = $ok || !empty($r['success']);
        }
        return $ok;
    }

    // ------------------------------------------------------------------ الملخص

    /**
     * يبعت الملخص لو فيه أحداث منتظرة وعدّى الوقت المسموح من آخر ملخص.
     * @return array{sent:int,events:int,waiting:bool}
     */
    public static function flush(bool $force = false): array
    {
        $out = ['sent' => 0, 'events' => 0, 'waiting' => false];
        if (!self::available()) {
            return $out;
        }
        $db = Database::getInstance();
        $rows = $db->query("SELECT * FROM admin_mail_batch WHERE sent_at IS NULL AND kind <> 'urgent' ORDER BY id LIMIT 500") ?: [];
        if (!$rows) {
            return $out;
        }
        $settings = new SystemSettingsService();
        $last = (int) $settings->get(self::LAST_FLUSH_KEY, '0');
        if (!$force && $last > time() - MailPolicy::batchMinutes() * 60) {
            $out['waiting'] = true;
            return $out;
        }
        // claim: كل صف يتعلّم مرة واحدة بس
        $ids = array_map(fn ($r) => (int) $r['id'], $rows);
        $db->query('UPDATE admin_mail_batch SET sent_at = NOW() WHERE sent_at IS NULL AND id IN (' . implode(',', $ids) . ')');
        $settings->set(self::LAST_FLUSH_KEY, (string) time());

        [$subject, $html, $summary] = self::compose($rows);
        $out['events'] = array_sum(array_map(fn ($r) => (int) $r['occurrences'], $rows));
        foreach (self::recipients(self::hasKind($rows, ['signup', 'login'])) as $to) {
            $r = self::mailer()->context('admin_alert')->send($to, 'Tourfecto Admin', $subject, $html);
            if (!empty($r['success'])) {
                $out['sent']++;
            }
        }
        // إشعار داخل اللوحة للأحداث غير التنبيهات (التنبيهات ليها إشعارها الخاص من AdminAlertService)
        if (self::hasKind($rows, ['signup', 'login', 'outreach', 'other'])) {
            self::notifyInApp($subject, $summary);
        }
        return $out;
    }

    private static function hasKind(array $rows, array $kinds): bool
    {
        foreach ($rows as $r) {
            if (in_array($r['kind'], $kinds, true)) {
                return true;
            }
        }
        return false;
    }

    /** @return array{0:string,1:string,2:string} subject, html, plain summary */
    public static function compose(array $rows): array
    {
        $e = static fn ($v) => htmlspecialchars((string) $v, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        $labels = ['signup' => 'حساب جديد', 'login' => 'تسجيل دخول', 'alert' => 'تنبيه', 'outreach' => 'تواصل مبيعات', 'office' => 'المكتب', 'other' => 'حدث'];
        $groups = [];
        foreach ($rows as $r) {
            $groups[$r['kind']][] = $r;
        }
        $parts = [];
        foreach ($groups as $kind => $items) {
            $n = array_sum(array_map(fn ($r) => (int) $r['occurrences'], $items));
            $label = $labels[$kind] ?? $kind;
            if ($kind === 'login') {
                $ips = [];
                foreach ($items as $r) {
                    $p = json_decode((string) $r['payload'], true);
                    if (!empty($p['ip'])) {
                        $ips[$p['ip']] = 1;
                    }
                }
                $parts[] = "{$n} {$label}" . ($ips ? ' من ' . count($ips) . ' IP' : '');
            } else {
                $parts[] = "{$n} {$label}";
            }
        }
        $summary = implode(' · ', $parts);
        $crit = count(array_filter($rows, fn ($r) => $r['severity'] === 'critical'));
        $subject = ($crit ? '🔴 ' : '') . 'ملخص تنبيهات Tourfecto: ' . $summary;

        $base = rtrim(defined('APP_URL') ? (string) APP_URL : 'https://tourfecto.pro', '/');
        $html = '<div dir="rtl" style="font-family:Tahoma,Arial;max-width:640px"><h2 style="font-size:18px">' . $e($summary) . '</h2>';
        foreach ($groups as $kind => $items) {
            $html .= '<h3 style="font-size:15px;margin:18px 0 6px">' . $e($labels[$kind] ?? $kind) . '</h3><table style="width:100%;border-collapse:collapse">';
            foreach (array_slice($items, 0, 15) as $r) {
                $p = json_decode((string) $r['payload'], true) ?: [];
                $line = $e($r['title']);
                if ($kind === 'login' && $p) {
                    $line = $e(($p['name'] ?? '') . ' (' . ($p['email'] ?? '') . ')') . ' · ' . $e(($p['country'] ?? '') . ' ' . ($p['city'] ?? '') . ' · IP ' . ($p['ip'] ?? '-'));
                } elseif ($kind === 'signup' && $p) {
                    $line = $e(($p['name'] ?? '') . ' (' . ($p['email'] ?? '') . ')' . (!empty($p['company']) ? ' - ' . $p['company'] : '')) . ' · ' . $e(($p['country'] ?? '') . ' · IP ' . ($p['ip'] ?? '-'));
                }
                $times = (int) $r['occurrences'] > 1 ? ' <b>×' . (int) $r['occurrences'] . '</b>' : '';
                $color = ['critical' => '#dc2626', 'warning' => '#d97706'][$r['severity']] ?? '#2563eb';
                $html .= '<tr><td style="padding:7px 0;border-bottom:1px solid #eee"><b style="color:' . $color . '">●</b> ' . $line . $times
                    . ($kind === 'alert' && $r['body'] ? '<br><span style="color:#555;font-size:13px">' . nl2br($e($r['body'])) . '</span>' : '')
                    . (!empty($r['link']) ? ' <a href="' . $e($base . $r['link']) . '" style="font-size:13px">افتح</a>' : '') . '</td></tr>';
            }
            if (count($items) > 15) {
                $html .= '<tr><td style="padding:7px 0;color:#888">وغيرها ' . (count($items) - 15) . '…</td></tr>';
            }
            $html .= '</table>';
        }
        $html .= '<p style="color:#888;font-size:12px">ملخص واحد كل ' . MailPolicy::batchMinutes() . ' دقيقة بدل إيميل لكل حدث. الإعدادات: لوحة الأدمن ← التنبيهات.</p></div>';
        return [$subject, $html, $summary];
    }

    /** @return string[] */
    public static function recipients(bool $includeOwner = false): array
    {
        $list = [];
        try {
            $cfg = trim((new SystemSettingsService())->get('admin_alert_emails', ''));
            if ($cfg !== '') {
                $list = array_map('trim', explode(',', $cfg));
            } else {
                $rows = Database::getInstance()->query("SELECT email FROM users WHERE role IN ('admin','super_admin') AND deleted_at IS NULL") ?: [];
                $list = array_column($rows, 'email');
            }
        } catch (Throwable $e) {
        }
        $list = array_values(array_unique(array_filter($list, fn ($x) => filter_var($x, FILTER_VALIDATE_EMAIL))));
        // تنبيهات التسجيل/الدخول كانت للمالك بس: لو مفيش مستلم متظبط ولا أدمن، يروح له
        if (!$list && $includeOwner && class_exists('RegistrationAdminAlert')) {
            $list[] = RegistrationAdminAlert::RECIPIENT;
        }
        return array_slice($list, 0, self::MAX_RECIPIENTS);
    }

    private static function notifyInApp(string $title, string $body): void
    {
        try {
            $db = Database::getInstance();
            foreach ($db->query("SELECT id FROM users WHERE role IN ('admin','super_admin') AND deleted_at IS NULL LIMIT 20") ?: [] as $a) {
                $db->query('INSERT INTO notifications (user_id, type, title, body, link) VALUES (?, ?, ?, ?, ?)', [(int) $a['id'], 'admin_alert', mb_substr($title, 0, 250), mb_substr($body, 0, 500), '/admin/alerts']);
            }
        } catch (Throwable $e) {
        }
    }
}
