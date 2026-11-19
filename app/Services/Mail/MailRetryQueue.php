<?php

/**
 * Tourfecto - طابور إعادة محاولة بريد النظام
 *
 * - رسالة اتأجلت (رد مؤقت من المزوّد، ميزانية الفئة خلصت، أو تبريد) بتتخزّن هنا ويتعاد إرسالها بـ backoff 5/15/45/120 دقيقة
 *   بحد أقصى 5 محاولات (الحرج الأول). صف mail_log بيتحوّل deferred ← sent أو failed بعد آخر محاولة.
 * - مفتاح idempotent لكل رسالة نشطة (idem_key فريد؛ بيتفرّغ لما الرسالة تخلص) + claim ذري، فمستحيل تتبعت مرتين.
 * - رسالة فضلت "sending" أكتر من 15 دقيقة (السكربت وقع في نص الإرسال) بتتعلّم failed (نتيجتها مش مؤكدة) ومش بتتعاد عمياني.
 */
class MailRetryQueue
{
    /** @var callable|null مصنع Mailer للاختبارات: fn(): Mailer */
    public static $mailerFactory = null;

    /**
     * @param array{to_email:string,to_name:?string,subject:string,body_html:?string,headers?:array,context:?string,from_email:?string,from_name:?string,user_id:?int,priority:string} $m
     * @param string $reason provider | budget_hour | budget_day | cooldown
     * @return int|null id الصف (الموجود لو نفس الرسالة بالفعل في الطابور)، أو null لو التخزين فشل
     */
    public static function enqueue(array $m, string $reason, int $attempts, ?string $error, ?int $logId, ?string $accountKey = null): ?int
    {
        try {
            $db = Database::getInstance();
            $key = sha1(implode("\n", [(string) $m['to_email'], (string) $m['subject'], (string) ($m['context'] ?? ''), (string) ($m['from_email'] ?? ''), (string) ($m['body_html'] ?? '')]));
            $exists = $db->query("SELECT id FROM mail_retry_queue WHERE idem_key = ? LIMIT 1", [$key]);
            if ($exists) {
                return (int) $exists[0]['id'];
            }
            $delay = self::delaySeconds($reason, $attempts, $accountKey);
            return (int) $db->query(
                'INSERT INTO mail_retry_queue (idem_key, log_id, priority, to_email, to_name, subject, body_html, headers_json, context, from_email, from_name, user_id, attempts, reason, status, next_try_at, last_error)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, \'pending\', DATE_ADD(NOW(), INTERVAL ? SECOND), ?)',
                [
                    $key, $logId, $m['priority'], mb_substr((string) $m['to_email'], 0, 255), $m['to_name'] !== null ? mb_substr((string) $m['to_name'], 0, 255) : null,
                    mb_substr((string) $m['subject'], 0, 500), $m['body_html'] ?? null, json_encode($m['headers'] ?? [], JSON_UNESCAPED_UNICODE),
                    $m['context'] ?? null, $m['from_email'] ?? null, $m['from_name'] ?? null, !empty($m['user_id']) ? (int) $m['user_id'] : null,
                    $attempts, $reason, $delay, $error !== null ? mb_substr($error, 0, 1000) : null,
                ]
            );
        } catch (Throwable $e) {
            // سباق على نفس المفتاح: الرسالة موجودة بالفعل
            try {
                $r = Database::getInstance()->query('SELECT id FROM mail_retry_queue WHERE idem_key = ? LIMIT 1', [sha1(implode("\n", [(string) $m['to_email'], (string) $m['subject'], (string) ($m['context'] ?? ''), (string) ($m['from_email'] ?? ''), (string) ($m['body_html'] ?? '')]))]);
                if ($r) {
                    return (int) $r[0]['id'];
                }
            } catch (Throwable $e2) {
            }
            return null;
        }
    }

    private static function delaySeconds(string $reason, int $attempts, ?string $accountKey): int
    {
        if ($reason === 'provider') {
            return MailPolicy::backoffMinutes(max(1, $attempts)) * 60;
        }
        if ($reason === 'cooldown') {
            $left = $accountKey ? MailPolicy::cooldownUntil($accountKey) - time() : 0;
            return max(60, $left + 30);
        }
        // ميزانية: بعد بداية الساعة الجاية (أو بعد ساعة لو الحد يومي، والبوابة هتفحص تاني)
        return $reason === 'budget_day' ? 3600 : max(120, 3600 - (time() % 3600) + 60);
    }

    /**
     * بيشغّل الرسايل المستحقة. الحرج الأول. أي رد مؤقت جديد من المزوّد بيفتح تبريد ويوقف الباقي غير الحرج.
     * @return array{checked:int,sent:int,deferred:int,failed:int,held:int}
     */
    public static function processDue(int $limit = 40): array
    {
        $out = ['checked' => 0, 'sent' => 0, 'deferred' => 0, 'failed' => 0, 'held' => 0];
        if (!MailPolicy::available()) {
            return $out;
        }
        $db = Database::getInstance();
        self::failStale($db);

        $rows = $db->query(
            "SELECT * FROM mail_retry_queue WHERE status = 'pending' AND next_try_at <= NOW()
              ORDER BY FIELD(priority,'critical','normal','bulk'), id LIMIT " . max(1, (int) $limit)
        ) ?: [];
        $providerLimited = false;
        foreach ($rows as $row) {
            $out['checked']++;
            $critical = $row['priority'] === MailPolicy::CRITICAL;
            if ($providerLimited && !$critical) {
                $out['held']++;
                continue;
            }
            $mailer = self::mailer();
            $host = $mailer->smtpHost();
            $acct = $mailer->accountKey();
            if (!$critical) {
                $gate = MailPolicy::gate($row['priority'], $host, $acct);
                if ($gate !== null) {
                    $db->query("UPDATE mail_retry_queue SET next_try_at = DATE_ADD(NOW(), INTERVAL ? SECOND), reason = ? WHERE id = ? AND status = 'pending'",
                        [self::delaySeconds($gate, 0, $acct), $gate, (int) $row['id']]);
                    $out['held']++;
                    continue;
                }
            }
            // claim ذري: مين يكسب الـ UPDATE هو اللي يبعت
            $claimed = $db->query("UPDATE mail_retry_queue SET status = 'sending', locked_at = NOW() WHERE id = ? AND status = 'pending'", [(int) $row['id']]);
            if (!$claimed) {
                continue;
            }
            $t = microtime(true);
            try {
                $res = $mailer->deliverQueued($row);
            } catch (Throwable $e) {
                $res = ['success' => false, 'error' => $e->getMessage()];
            }
            $ms = (int) round((microtime(true) - $t) * 1000);
            $attempts = (int) $row['attempts'];

            if (!empty($res['success'])) {
                self::finish($db, $row, 'sent', null, $ms);
                MailPolicy::clearCooldown($acct);
                $out['sent']++;
                continue;
            }
            $err = (string) ($res['error'] ?? 'unknown');
            if (MailPolicy::isTransient($err)) {
                $attempts++;
                MailPolicy::openCooldown($acct);
                $providerLimited = true;
                if ($attempts >= MailPolicy::MAX_TRIES) {
                    self::finish($db, $row, 'failed', "فشل بعد {$attempts} محاولات: " . $err, $ms, $attempts);
                    $out['failed']++;
                } else {
                    $db->query("UPDATE mail_retry_queue SET status = 'pending', attempts = ?, reason = 'provider', last_error = ?, locked_at = NULL, next_try_at = DATE_ADD(NOW(), INTERVAL ? MINUTE) WHERE id = ?",
                        [$attempts, mb_substr($err, 0, 1000), MailPolicy::backoffMinutes($attempts), (int) $row['id']]);
                    if (!empty($row['log_id'])) {
                        $db->query("UPDATE mail_log SET error = ? WHERE id = ?", [mb_substr("محاولة {$attempts}: " . $err, 0, 1000), (int) $row['log_id']]);
                    }
                    $out['deferred']++;
                }
                if ($critical) {
                    break; // حتى الحرج اترفض: المزوّد لسه مقفول، كفاية ضرب عليه
                }
                continue;
            }
            // رفض نهائي (5xx، باسورد، إلخ): فشل فعلي
            self::finish($db, $row, 'failed', $err, $ms, $attempts + 1);
            $out['failed']++;
        }
        return $out;
    }

    private static function mailer(): Mailer
    {
        return self::$mailerFactory ? (self::$mailerFactory)() : new Mailer();
    }

    private static function finish(Database $db, array $row, string $status, ?string $error, int $ms, ?int $attempts = null): void
    {
        $db->query("UPDATE mail_retry_queue SET status = ?, idem_key = NULL, done_at = NOW(), locked_at = NULL, attempts = ?, last_error = ? WHERE id = ?",
            [$status, $attempts ?? ((int) $row['attempts'] + 1), $error !== null ? mb_substr($error, 0, 1000) : null, (int) $row['id']]);
        if (!empty($row['log_id'])) {
            MailLog::finalize((int) $row['log_id'], $status, $error, $ms);
        }
    }

    private static function failStale(Database $db): void
    {
        $stale = $db->query("SELECT * FROM mail_retry_queue WHERE status = 'sending' AND locked_at < DATE_SUB(NOW(), INTERVAL 15 MINUTE) LIMIT 50") ?: [];
        foreach ($stale as $row) {
            self::finish($db, $row, 'failed', 'الإرسال وقف في النص ونتيجته مش مؤكدة - راجع صندوق المستلم قبل إعادة الإرسال يدويًا', 0);
        }
    }

    // ------------------------------------------------------------------ للصحة واللوحة

    /** @return array{pending:int,pending_critical:int,oldest_minutes:int} */
    public static function pendingSummary(): array
    {
        $o = ['pending' => 0, 'pending_critical' => 0, 'oldest_minutes' => 0];
        if (!MailPolicy::available()) {
            return $o;
        }
        try {
            $r = Database::getInstance()->query(
                "SELECT COUNT(*) n, SUM(priority = 'critical') c, MAX(TIMESTAMPDIFF(MINUTE, created_at, NOW())) m FROM mail_retry_queue WHERE status IN ('pending','sending')"
            )[0] ?? [];
            $o = ['pending' => (int) ($r['n'] ?? 0), 'pending_critical' => (int) ($r['c'] ?? 0), 'oldest_minutes' => (int) ($r['m'] ?? 0)];
        } catch (Throwable $e) {
        }
        return $o;
    }

    /**
     * رسايل حرجة اتأجلت أكتر من N دقيقة (خلصت أو لسه واقفة) في آخر أيام.
     * @return array{count:int,max_minutes:int}
     */
    public static function criticalDelays(int $minutes = 30, int $days = 7): array
    {
        $o = ['count' => 0, 'max_minutes' => 0];
        if (!MailPolicy::available()) {
            return $o;
        }
        try {
            $r = Database::getInstance()->query(
                "SELECT COUNT(*) n, MAX(TIMESTAMPDIFF(MINUTE, created_at, COALESCE(done_at, NOW()))) m FROM mail_retry_queue
                  WHERE priority = 'critical' AND created_at >= DATE_SUB(NOW(), INTERVAL ? DAY)
                    AND TIMESTAMPDIFF(MINUTE, created_at, COALESCE(done_at, NOW())) > ?",
                [$days, $minutes]
            )[0] ?? [];
            $o = ['count' => (int) ($r['n'] ?? 0), 'max_minutes' => (int) ($r['m'] ?? 0)];
        } catch (Throwable $e) {
        }
        return $o;
    }

    public static function cleanup(): void
    {
        // قبل تطبيق الـ migration الجدول مش موجود: DELETE كان بيسجّل خطأ كل 4 ساعات على الموقع الحي
        if (!MailPolicy::available()) {
            return;
        }
        try {
            Database::getInstance()->exec("DELETE FROM mail_retry_queue WHERE status IN ('sent','failed') AND done_at < DATE_SUB(NOW(), INTERVAL 14 DAY)");
        } catch (Throwable $e) {
        }
    }
}
