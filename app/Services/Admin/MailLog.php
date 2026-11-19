<?php

/**
 * Tourfecto - سجل البريد
 *
 * كل إيميل المنصة بتبعته (أو بتفشل تبعته) بيتسجّل هنا من Mailer::send().
 * لوحة الأدمن ← سجل البريد بتعرضه، ومنه تقدر تعيد الإرسال.
 *
 * - التسجيل عمره ما يوقّف الإرسال: أي خطأ هنا بيتبلع.
 * - جسم الرسالة بيتمسح بعد BODY_DAYS، والسجل كله بعد KEEP_DAYS (cleanup()).
 *
 * @version 1.0.0
 */
class MailLog
{
    public const BODY_DAYS = 14;
    public const KEEP_DAYS = 90;

    /** @var bool لو الجدول مش موجود (الـ migration ماتشغّلش) نبطّل نحاول في نفس الطلب */
    private static $disabled = false;

    /** @return int|null id الصف المسجّل */
    public static function record(array $row): ?int
    {
        if (self::$disabled) {
            return null;
        }
        try {
            $db = Database::getInstance();
            $userId = $row['user_id'] ?? null;
            if (!$userId && !empty($row['to_email'])) {
                $u = $db->query('SELECT id FROM users WHERE email = ? LIMIT 1', [(string) $row['to_email']]);
                $userId = $u[0]['id'] ?? null;
            }
            $body = $row['body_html'] ?? null;
            if (is_string($body) && strlen($body) > 400000) {
                $body = null; // رسالة ضخمة: مانخزنهاش
            }
            $id = $db->query(
                'INSERT INTO mail_log (to_email, to_name, subject, body_html, status, error, context, smtp_host, from_email, user_id, resent_from_id, duration_ms)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)',
                [
                    mb_substr((string) $row['to_email'], 0, 255),
                    $row['to_name'] !== null ? mb_substr((string) $row['to_name'], 0, 255) : null,
                    mb_substr((string) $row['subject'], 0, 500),
                    $body,
                    in_array($row['status'], ['sent', 'deferred'], true) ? $row['status'] : 'failed',
                    isset($row['error']) && $row['error'] !== null ? mb_substr((string) $row['error'], 0, 1000) : null,
                    $row['context'] ?? null,
                    $row['smtp_host'] ?? null,
                    $row['from_email'] ?? null,
                    $userId ? (int) $userId : null,
                    $row['resent_from_id'] ?? null,
                    $row['duration_ms'] ?? null,
                ]
            );
            return $id ? (int) $id : null;
        } catch (Throwable $e) {
            if (stripos($e->getMessage(), 'mail_log') !== false) {
                self::$disabled = true;
            }
            return null;
        }
    }

    /** آخر حالة لرسالة كانت deferred: sent أو failed بعد آخر محاولة (الوقت بيتحدّث عشان تتحسب في ميزانية الساعة الحالية) */
    public static function finalize(int $id, string $status, ?string $error, ?int $ms = null): void
    {
        try {
            Database::getInstance()->query(
                'UPDATE mail_log SET status = ?, error = ?, duration_ms = COALESCE(?, duration_ms), created_at = NOW() WHERE id = ?',
                [$status === 'sent' ? 'sent' : 'failed', $error !== null ? mb_substr($error, 0, 1000) : null, $ms, $id]
            );
        } catch (Throwable $e) {
            error_log('[MailLog] finalize: ' . $e->getMessage());
        }
    }

    /** عدد الرسايل لكل فئة (critical/normal/bulk) وحالتها في آخر N ساعة */
    public static function statsByClass(int $hours = 24): array
    {
        $out = [];
        foreach (MailPolicy::CLASSES as $c) {
            $out[$c] = ['sent' => 0, 'deferred' => 0, 'failed' => 0];
        }
        try {
            $rows = Database::getInstance()->query(
                'SELECT context, status, COUNT(*) n FROM mail_log WHERE created_at >= DATE_SUB(NOW(), INTERVAL ? HOUR) GROUP BY context, status',
                [$hours]
            ) ?: [];
            foreach ($rows as $r) {
                $c = MailPolicy::classify($r['context'] ?? null);
                if (isset($out[$c][$r['status']])) {
                    $out[$c][$r['status']] += (int) $r['n'];
                }
            }
        } catch (Throwable $e) {
        }
        return $out;
    }

    /** أكتر أنواع الرسايل حجمًا في آخر N ساعة (عشان الفيضان يبان) */
    public static function topContexts(int $hours = 24, int $limit = 3): array
    {
        try {
            $rows = Database::getInstance()->query(
                "SELECT COALESCE(NULLIF(context,''),'(غير معروف)') context, COUNT(*) n, SUM(status = 'failed') failed FROM mail_log
                  WHERE created_at >= DATE_SUB(NOW(), INTERVAL ? HOUR) GROUP BY 1 ORDER BY n DESC LIMIT " . max(1, (int) $limit),
                [$hours]
            ) ?: [];
            return array_map(fn ($r) => ['context' => $r['context'], 'count' => (int) $r['n'], 'failed' => (int) $r['failed']], $rows);
        } catch (Throwable $e) {
            return [];
        }
    }

    /** إحصائيات سريعة لصفحة صحة المنصة والتنبيهات */
    public static function stats(int $hours = 24): array
    {
        try {
            $r = Database::getInstance()->query(
                "SELECT COUNT(*) total, SUM(status = 'sent') sent, SUM(status = 'failed') failed, SUM(status = 'deferred') deferred,
                        MAX(CASE WHEN status = 'sent' THEN created_at END) last_sent_at,
                        MAX(CASE WHEN status = 'failed' THEN created_at END) last_failed_at
                   FROM mail_log WHERE created_at >= DATE_SUB(NOW(), INTERVAL ? HOUR)",
                [$hours]
            );
            $r = $r[0] ?? [];
            $lastErr = Database::getInstance()->query("SELECT error FROM mail_log WHERE status = 'failed' ORDER BY id DESC LIMIT 1");
            return [
                'total' => (int) ($r['total'] ?? 0),
                'sent' => (int) ($r['sent'] ?? 0),
                'failed' => (int) ($r['failed'] ?? 0),
                'deferred' => (int) ($r['deferred'] ?? 0),
                'last_sent_at' => $r['last_sent_at'] ?? null,
                'last_failed_at' => $r['last_failed_at'] ?? null,
                'last_error' => $lastErr[0]['error'] ?? null,
            ];
        } catch (Throwable $e) {
            return ['total' => 0, 'sent' => 0, 'failed' => 0, 'deferred' => 0, 'last_sent_at' => null, 'last_failed_at' => null, 'last_error' => null, 'unavailable' => true];
        }
    }

    public static function cleanup(): void
    {
        try {
            $db = Database::getInstance();
            $db->exec('UPDATE mail_log SET body_html = NULL WHERE body_html IS NOT NULL AND created_at < DATE_SUB(NOW(), INTERVAL ' . self::BODY_DAYS . ' DAY)');
            $db->exec('DELETE FROM mail_log WHERE created_at < DATE_SUB(NOW(), INTERVAL ' . self::KEEP_DAYS . ' DAY)');
            if (class_exists('MailRetryQueue')) {
                MailRetryQueue::cleanup();
            }
        } catch (Throwable $e) {
        error_log('[MailLog] ignored error: ' . $e->getMessage());
        }
    }
}
