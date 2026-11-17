<?php
/**
 * ملخص المنافسين الأسبوعي: تحركات أسعار + رحلات جديدة للمنافسين المتابَعين (ci_product_prices).
 * مفيش جدول تقييمات للمنافسين في المنصة، فالتقييمات مش جزء من الملخص ومابنقولش عنها حاجة.
 * الإرسال مرة واحدة لكل صاحب حساب في الأسبوع (competitor_digest_log فريد: عميل + أسبوع)، وبيتخطى لو مفيش تغيير.
 */
final class CompetitorDigestService
{
    public const MAX_ATTEMPTS = 3;
    public const MIN_MOVE_PCT = 5.0;

    private Database $db;
    /** @var callable|null function(string $to, string $subject, string $html): array */
    private $sender;

    public function __construct(?Database $db = null, ?callable $sender = null)
    {
        $this->db = $db ?? Database::getInstance();
        $this->sender = $sender;
    }

    public static function weekKey(?DateTimeInterface $now = null): string
    {
        $tz = new DateTimeZone('Africa/Cairo');
        $d = $now ? (new DateTimeImmutable('@' . $now->getTimestamp()))->setTimezone($tz) : new DateTimeImmutable('now', $tz);
        return $d->format('o-\WW');
    }

    public function tablesReady(): bool
    {
        try {
            return !empty($this->db->query("SHOW TABLES LIKE 'competitor_digest_log'"));
        } catch (Throwable $e) {
            return false;
        }
    }

    public function enabled(int $owner): bool
    {
        try {
            $r = $this->db->query('SELECT enabled FROM competitor_digest_settings WHERE user_id = ? LIMIT 1', [$owner]);
            return $r ? (int) $r[0]['enabled'] === 1 : true;
        } catch (Throwable $e) {
            return true;
        }
    }

    public function setEnabled(int $owner, bool $on): bool
    {
        try {
            $this->db->query('INSERT INTO competitor_digest_settings (user_id, enabled) VALUES (?, ?) ON DUPLICATE KEY UPDATE enabled = VALUES(enabled)', [$owner, $on ? 1 : 0]);
            return true;
        } catch (Throwable $e) {
            return false;
        }
    }

    /**
     * @return array{since:string,competitors:int,moves:array,new_trips:array,has_changes:bool}
     */
    public function build(int $owner, int $days = 7, ?DateTimeInterface $now = null): array
    {
        $ts = $now ? $now->getTimestamp() : time();
        $since = date('Y-m-d H:i:s', $ts - $days * 86400);
        $until = date('Y-m-d H:i:s', $ts);
        $limit = defined('SYSTEM_LIMITS') ? (int) (SYSTEM_LIMITS['max_competitors'] ?? 5) : 5;
        $out = ['since' => $since, 'competitors' => 0, 'moves' => [], 'new_trips' => [], 'has_changes' => false];
        try {
            $comps = $this->db->query('SELECT id, COALESCE(NULLIF(competitor_name,\'\'), competitor_domain) AS name FROM competitors WHERE user_id = ? AND is_active = 1 ORDER BY id LIMIT ' . max(1, $limit), [$owner]) ?: [];
            $out['competitors'] = count($comps);
            foreach ($comps as $c) {
                $rows = $this->db->query(
                    'SELECT product_name, price, currency, detected_at FROM ci_product_prices WHERE competitor_id = ? AND price > 0 AND detected_at <= ? ORDER BY detected_at ASC, id ASC LIMIT 5000',
                    [(int) $c['id'], $until]
                ) ?: [];
                $by = [];
                $firstSeenAny = null;
                foreach ($rows as $r) {
                    $by[(string) $r['product_name']][] = $r;
                    $firstSeenAny ??= (string) $r['detected_at'];
                }
                // أول مراقبة للمنافس دي: كل منتجاته كانت "جديدة" بالتعريف، فمنعتبرهاش رحلات جديدة
                $baselineBefore = $firstSeenAny !== null && $firstSeenAny < $since;
                foreach ($by as $name => $list) {
                    $last = end($list);
                    $first = $list[0];
                    if ((string) $first['detected_at'] >= $since && $baselineBefore) {
                        $out['new_trips'][] = ['competitor' => (string) $c['name'], 'name' => $name, 'price' => (float) $last['price'], 'currency' => strtoupper((string) $last['currency'])];
                        continue;
                    }
                    if ((string) $last['detected_at'] < $since) continue;
                    $prev = null;
                    foreach ($list as $r) { if ((string) $r['detected_at'] < $since) $prev = $r; }
                    if (!$prev || strtoupper((string) $prev['currency']) !== strtoupper((string) $last['currency']) || (float) $prev['price'] <= 0) continue;
                    $pct = ((float) $last['price'] / (float) $prev['price'] - 1) * 100;
                    if (abs($pct) < self::MIN_MOVE_PCT) continue;
                    $out['moves'][] = ['competitor' => (string) $c['name'], 'name' => $name, 'old' => (float) $prev['price'], 'new' => (float) $last['price'], 'currency' => strtoupper((string) $last['currency']), 'pct' => round($pct, 1)];
                }
            }
        } catch (Throwable $e) {
            error_log('[CompetitorDigest] build failed: ' . $e->getMessage());
        }
        usort($out['moves'], static fn ($a, $b) => abs($b['pct']) <=> abs($a['pct']));
        $out['moves'] = array_slice($out['moves'], 0, 15);
        $out['new_trips'] = array_slice($out['new_trips'], 0, 15);
        $out['has_changes'] = $out['moves'] || $out['new_trips'];
        return $out;
    }

    /** HTML للكارت (جوه الصفحة) أو للإيميل */
    public function renderHtml(array $d, bool $ar = true, string $baseUrl = '', bool $email = false): string
    {
        $e = static fn ($s) => htmlspecialchars((string) $s, ENT_QUOTES, 'UTF-8');
        $num = static fn (float $v): string => rtrim(rtrim(number_format($v, 2), '0'), '.');
        $dir = $ar ? 'rtl' : 'ltr';
        if (!$d['has_changes']) {
            $msg = $d['competitors'] === 0
                ? ($ar ? 'لسه مفيش منافسين متابَعين. ضيف منافسين من صفحة المراقبة الأول.' : 'No tracked competitors yet. Add some in the monitoring page first.')
                : ($ar ? 'مفيش تحركات أسعار ولا رحلات جديدة عند منافسينك الأسبوع ده.' : 'No price moves or new trips from your competitors this week.');
            $h = '<div dir="' . $dir . '" style="font-family:Tahoma,Arial,sans-serif;padding:8px 0;color:#475569">' . $e($msg) . '</div>';
        } else {
            $h = '<div dir="' . $dir . '" style="font-family:Tahoma,Arial,sans-serif;color:#0f172a;line-height:1.7">';
            if ($d['moves']) {
                $h .= '<h3 style="margin:8px 0">' . ($ar ? '💱 تحركات الأسعار' : '💱 Price moves') . '</h3><ul style="padding-' . ($ar ? 'right' : 'left') . ':18px;margin:0">';
                foreach ($d['moves'] as $m) {
                    $h .= '<li><b>' . $e($m['competitor']) . '</b> - ' . $e($m['name']) . ': ' . $num($m['old']) . ' → ' . $num($m['new']) . ' ' . $e($m['currency']) . ' (' . ($m['pct'] > 0 ? '+' : '') . $m['pct'] . '%)</li>';
                }
                $h .= '</ul>';
            }
            if ($d['new_trips']) {
                $h .= '<h3 style="margin:12px 0 8px">' . ($ar ? '🆕 رحلات جديدة عندهم' : '🆕 New trips') . '</h3><ul style="padding-' . ($ar ? 'right' : 'left') . ':18px;margin:0">';
                foreach ($d['new_trips'] as $t) {
                    $h .= '<li><b>' . $e($t['competitor']) . '</b> - ' . $e($t['name']) . ' (' . $num($t['price']) . ' ' . $e($t['currency']) . ')</li>';
                }
                $h .= '</ul>';
            }
            $h .= '<p style="color:#64748b;font-size:12px;margin-top:12px">' . ($ar ? 'التقييمات مش داخلة في الملخص لأن المنصة مش بتتابع تقييمات المنافسين.' : 'Reviews are not part of this digest because the platform does not track competitor reviews.') . '</p></div>';
        }
        if ($email) {
            $link = rtrim($baseUrl, '/') . '/pricing-intel';
            $h = '<div style="max-width:620px;margin:auto;padding:16px">' . $h
                . '<p dir="' . $dir . '" style="font-family:Tahoma,Arial,sans-serif"><a href="' . $e($link) . '" style="background:#4f46e5;color:#fff;padding:10px 18px;border-radius:8px;text-decoration:none;display:inline-block">' . ($ar ? 'افتح مقارنة الأسعار' : 'Open price comparison') . '</a></p>'
                . '<p dir="' . $dir . '" style="font-family:Tahoma,Arial,sans-serif;color:#94a3b8;font-size:12px">' . ($ar ? 'تقدر توقف الملخص ده من نفس الصفحة.' : 'You can turn this digest off from the same page.') . '</p></div>';
        }
        return $h;
    }

    // ------------------------------------------------------------ الإرسال

    private function mailSend(string $to, string $subject, string $html): array
    {
        if ($this->sender) return (array) call_user_func($this->sender, $to, $subject, $html);
        $mailer = new Mailer();
        if (!$mailer->isConfigured()) return ['success' => false, 'error' => 'mail_not_configured'];
        return $mailer->context('competitor_digest')->send($to, '', $subject, $html);
    }

    private function claim(int $uid, string $period): bool
    {
        try {
            // INSERT IGNORE + rowCount: الصف الموجود (اتبعت قبل كده أو حد شغال عليه) بيتخطى بصمت من غير Query Error في اللوج.
            $ins = $this->db->getConnection()->prepare('INSERT IGNORE INTO competitor_digest_log (user_id, period, status, attempts) VALUES (?, ?, ?, 1)');
            $ins->execute([$uid, $period, 'sending']);
            if ($ins->rowCount() === 1) {
                return true;
            }
        } catch (Throwable $e) {
        }
        try {
            return (int) $this->db->query(
                "UPDATE competitor_digest_log SET status = 'sending', attempts = attempts + 1
                  WHERE user_id = ? AND period = ? AND attempts < ? AND (status = 'failed' OR (status = 'sending' AND updated_at < (NOW() - INTERVAL 1 HOUR)))",
                [$uid, $period, self::MAX_ATTEMPTS]
            ) > 0;
        } catch (Throwable $e) {
            return false;
        }
    }

    private function finish(int $uid, string $period, string $status, ?string $err = null): void
    {
        try {
            $this->db->query('UPDATE competitor_digest_log SET status = ?, error = ? WHERE user_id = ? AND period = ?', [$status, $err !== null ? mb_substr($err, 0, 250) : null, $uid, $period]);
        } catch (Throwable $e) {
            error_log('[CompetitorDigest] finish failed: ' . $e->getMessage());
        }
    }

    /** @return array{tables:bool,period:string,sent:int,skipped:int,failed:int} */
    public function runDue(?DateTimeInterface $now = null): array
    {
        $period = self::weekKey($now);
        $out = ['tables' => true, 'period' => $period, 'sent' => 0, 'skipped' => 0, 'failed' => 0];
        if (!$this->tablesReady()) {
            $out['tables'] = false;
            return $out;
        }
        $rows = $this->db->query(
            "SELECT u.id, u.email, u.language FROM users u
              WHERE u.status = 'active' AND (u.owner_user_id IS NULL OR u.owner_user_id = 0)
                AND (u.email_verified = 1 OR u.email_verified_at IS NOT NULL)
                AND u.email IS NOT NULL AND u.email <> ''
                AND EXISTS (SELECT 1 FROM competitors c WHERE c.user_id = u.id AND c.is_active = 1)
                AND NOT EXISTS (SELECT 1 FROM competitor_digest_log l WHERE l.user_id = u.id AND l.period = ?
                                 AND (l.status IN ('sent','skipped_no_changes') OR l.attempts >= ?))
              ORDER BY u.id LIMIT 300",
            [$period, self::MAX_ATTEMPTS]
        ) ?: [];
        $base = defined('APP_URL') ? (string) APP_URL : '';
        foreach ($rows as $row) {
            $uid = (int) $row['id'];
            if (!$this->enabled($uid) || !$this->planAllows($uid)) {
                continue;
            }
            if (!$this->claim($uid, $period)) continue;
            try {
                $d = $this->build($uid, 7, $now);
                if (!$d['has_changes']) {
                    $this->finish($uid, $period, 'skipped_no_changes');
                    $out['skipped']++;
                    continue;
                }
                $ar = (string) ($row['language'] ?? 'ar') !== 'en';
                $res = $this->mailSend((string) $row['email'], ($ar ? '🛰 ملخص المنافسين الأسبوعي' : '🛰 Your weekly competitor digest'), $this->renderHtml($d, $ar, $base, true));
                if (!empty($res['success'])) {
                    $this->finish($uid, $period, 'sent');
                    $out['sent']++;
                } else {
                    $this->finish($uid, $period, 'failed', (string) ($res['error'] ?? 'send_failed'));
                    $out['failed']++;
                }
            } catch (Throwable $e) {
                $this->finish($uid, $period, 'failed', $e->getMessage());
                $out['failed']++;
            }
        }
        return $out;
    }

    /** حساب باشتراك منتهي/ملغي مايوصلوش ملخص. مفيش اشتراك مسجّل (تجربة) = مسموح. */
    private function planAllows(int $uid): bool
    {
        try {
            $r = $this->db->query('SELECT status FROM subscriptions WHERE user_id = ? ORDER BY id DESC LIMIT 1', [$uid]);
            if (!$r) return true;
            return !in_array((string) $r[0]['status'], ['expired', 'cancelled'], true);
        } catch (Throwable $e) {
            return true;
        }
    }
}
