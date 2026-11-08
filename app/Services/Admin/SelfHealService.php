<?php

/**
 * Tourfecto - إصلاح ذاتي للحالات الآمنة فقط
 *
 * بيشتغل من cron/admin_watchdog.php (كل 10 دقايق):
 *  1) مهام الطابور اللي فشلت بسبب مؤقت (timeout/اتصال/deadlock...) بتتعاد مرتين بتأخير (15 دقيقة ثم ساعة)،
 *     وبعدها بتتركن (status يفضل failed + سبب مكتوب في last_error بادئته [parked]) وبتظهر للأدمن.
 *  2) مهام عالقة "processing" من أكتر من 30 دقيقة: الآمنة ترجع للطابور، غير الآمنة بتتركن بدون إعادة.
 *  3) حالة مهمة مجدولة فاضلة "شغّالة" في state.json وهي مش شغالة فعلًا (القفل متحرر): بتتصفّر.
 *
 * ممنوع تمامًا إعادة أي مهمة ممكن تبعت رسالة لعميل، أو تصرف فلوس، أو تلمس مبالغ الفوترة، أو تنشر، أو تشغّل حملات/إعلانات
 * (راجع isSafeClass). المهمة غير الآمنة بتتركن فورًا مع سبب واضح بدل ما تتعاد تلقائيًا.
 * مفيش اتصالات خارجية، ومفيش تطبيق migrations.
 */
class SelfHealService
{
    public const MAX_HEAL_ROUNDS = 2;
    /** تأخير قبل كل جولة إعادة (بالدقايق) حسب رقم الجولة */
    public const BACKOFF_MINUTES = [1 => 15, 2 => 60];
    public const STALE_PROCESSING_MINUTES = 30;
    public const PARKED_PREFIX = '[parked] ';

    /** أي مهمة اسمها فيه واحدة من دول مش آمنة للإعادة التلقائية */
    private const UNSAFE_CLASS = '/(Send|Mail|Email|Whatsapp|WA|Message|Msg|Sms|Notify|Notification|Reply|Respond|Publish|Post|Tweet|Broadcast|Dispatch|Webhook|Charge|Pay|Bill|Invoice|Refund|Wallet|Subscription|Payout|Transfer|Credit|Debit|Ads?|Campaign|Outreach|Sequence|Social|Booking|Reminder|Review)/i';
    private const TRANSIENT_ERROR = '/(timed? ?out|timeout|connection (reset|refused|closed|aborted)|could not resolve|temporar|try again|deadlock|lock wait|gone away|rate.?limit|too many requests|\b429\b|\b50[0234]\b|service unavailable|bad gateway|network)/i';

    private Database $db;
    private AutopilotJournal $journal;
    private string $cronDir;

    public function __construct(?Database $db = null, ?AutopilotJournal $journal = null, ?string $cronDir = null)
    {
        $this->db = $db ?: Database::getInstance();
        $this->journal = $journal ?: new AutopilotJournal();
        $root = defined('ROOT_PATH') ? ROOT_PATH : dirname(__DIR__, 3);
        $this->cronDir = rtrim($cronDir ?: $root . '/storage/cron', '/\\');
    }

    public static function isSafeClass(string $jobClass): bool
    {
        return $jobClass !== '' && !preg_match(self::UNSAFE_CLASS, $jobClass);
    }

    public static function isTransientError(string $error): bool
    {
        return (bool) preg_match(self::TRANSIENT_ERROR, $error);
    }

    public function run(): array
    {
        $out = ['queue' => ['retried' => 0, 'parked' => 0, 'released' => 0], 'cron_state_released' => 0];
        try {
            $out['queue'] = $this->healQueue();
        } catch (Throwable $e) {
            error_log('[SelfHealService] queue: ' . $e->getMessage());
        }
        try {
            $out['cron_state_released'] = $this->healCronState();
        } catch (Throwable $e) {
            error_log('[SelfHealService] cron: ' . $e->getMessage());
        }
        return $out;
    }

    // ------------------------------------------------------------------ الطابور

    public function healQueue(): array
    {
        $res = ['retried' => 0, 'parked' => 0, 'released' => 0];
        $counts = $this->healCounts();
        $parkedReasons = [];

        $failed = $this->db->query(
            "SELECT id, job_class, last_error, UNIX_TIMESTAMP(available_at) AS avail_ts, UNIX_TIMESTAMP(NOW()) AS now_ts
               FROM jobs WHERE status = 'failed' AND created_at >= DATE_SUB(NOW(), INTERVAL 7 DAY)
                AND (last_error IS NULL OR last_error NOT LIKE '[parked]%') ORDER BY id LIMIT 200"
        ) ?: [];
        foreach ($failed as $j) {
            $id = (int) $j['id'];
            $err = (string) ($j['last_error'] ?? '');
            $round = (int) ($counts[$id]['n'] ?? 0);
            if (!self::isSafeClass((string) $j['job_class'])) {
                $this->park($id, $err, 'ممكن تبعت رسالة أو تلمس فلوس فمش بنعيدها تلقائيًا، راجعها بنفسك');
                $parkedReasons['unsafe'] = ($parkedReasons['unsafe'] ?? 0) + 1;
                $res['parked']++;
                continue;
            }
            if (!self::isTransientError($err)) {
                $this->park($id, $err, 'الغلط مش مؤقت (محتاج مبرمج) فمش هتنفع الإعادة');
                $parkedReasons['permanent'] = ($parkedReasons['permanent'] ?? 0) + 1;
                $res['parked']++;
                continue;
            }
            if ($round >= self::MAX_HEAL_ROUNDS) {
                $this->park($id, $err, 'فشلت بعد ' . self::MAX_HEAL_ROUNDS . ' إعادة تلقائية');
                $parkedReasons['exhausted'] = ($parkedReasons['exhausted'] ?? 0) + 1;
                $res['parked']++;
                unset($counts[$id]);
                continue;
            }
            $wait = self::BACKOFF_MINUTES[$round + 1] * 60;
            if ((int) $j['now_ts'] - (int) $j['avail_ts'] < $wait) {
                continue; // لسه بدري، نستنى الـ backoff
            }
            // attempts=2 عشان QueueManager (حد أقصى 3) يدّيها محاولة واحدة بس
            $n = (int) $this->db->query("UPDATE jobs SET status = 'pending', attempts = 2, available_at = NOW() WHERE id = ? AND status = 'failed'", [$id]);
            if ($n > 0) {
                $counts[$id] = ['n' => $round + 1, 't' => time()];
                $res['retried']++;
            }
        }

        // مهام عالقة processing
        $stale = $this->db->query(
            "SELECT id, job_class, attempts, last_error FROM jobs WHERE status = 'processing'
              AND reserved_at < DATE_SUB(NOW(), INTERVAL " . (int) self::STALE_PROCESSING_MINUTES . " MINUTE) LIMIT 100"
        ) ?: [];
        foreach ($stale as $j) {
            $id = (int) $j['id'];
            if (self::isSafeClass((string) $j['job_class']) && (int) $j['attempts'] < 3) {
                if ((int) $this->db->query("UPDATE jobs SET status = 'pending', available_at = NOW() WHERE id = ? AND status = 'processing'", [$id]) > 0) {
                    $res['released']++;
                }
            } else {
                $this->db->query("UPDATE jobs SET status = 'failed' WHERE id = ? AND status = 'processing'", [$id]);
                $this->park($id, (string) ($j['last_error'] ?? ''), 'علقت أثناء التنفيذ وممكن تكون اتنفذت جزئيًا، راجعها قبل أي إعادة');
                $res['parked']++;
            }
        }

        $this->saveHealCounts($counts);
        if ($res['retried']) {
            $this->journal->record('queue_retry', 'أعدت ' . $res['retried'] . ' مهمة خلفية فشلت بسبب عطل مؤقت (بتأخير تدريجي)', $res['retried']);
        }
        if ($res['released']) {
            $this->journal->record('lock_release', 'فكيت ' . $res['released'] . ' مهمة خلفية كانت عالقة وأرجعتها للطابور', $res['released']);
        }
        if ($res['parked']) {
            $this->journal->record('queue_park', 'ركنت ' . $res['parked'] . ' مهمة خلفية ما ينفعش تتعاد تلقائيًا (السبب مكتوب جنب كل واحدة)', $res['parked']);
        }
        return $res;
    }

    private function park(int $id, string $error, string $reason): void
    {
        $this->db->query('UPDATE jobs SET last_error = ? WHERE id = ?', [mb_substr(self::PARKED_PREFIX . $reason . ' | ' . $error, 0, 1000), $id]);
    }

    /** المهام المركونة (لصفحة الأدمن والملخص) */
    public function parkedJobs(int $limit = 20): array
    {
        return $this->db->query(
            "SELECT id, queue, job_class, attempts, last_error, created_at FROM jobs
              WHERE status = 'failed' AND last_error LIKE '[parked]%' AND created_at >= DATE_SUB(NOW(), INTERVAL 7 DAY)
              ORDER BY id DESC LIMIT " . max(1, (int) $limit)
        ) ?: [];
    }

    public function parkedCount(): int
    {
        return (int) ($this->db->query("SELECT COUNT(*) v FROM jobs WHERE status = 'failed' AND last_error LIKE '[parked]%' AND created_at >= DATE_SUB(NOW(), INTERVAL 7 DAY)")[0]['v'] ?? 0);
    }

    private function healCounts(): array
    {
        $c = json_decode((new SystemSettingsService())->get('autopilot_heal_counts', ''), true);
        return is_array($c) ? $c : [];
    }

    private function saveHealCounts(array $c): void
    {
        $cut = time() - 7 * 86400;
        $c = array_filter($c, fn ($x) => (int) ($x['t'] ?? 0) >= $cut);
        (new SystemSettingsService())->set('autopilot_heal_counts', $c ? json_encode($c) : '');
    }

    // ------------------------------------------------------------------ حالة الكرون

    /**
     * مهمة state.json بتقول running=true بس القفل متحرر (السكربت مات من غير ما يكتب النهاية):
     * بنرجّعها running=false عشان صفحة الصحة والمنظّم يشوفوا الحقيقة. مابنشغّلش المهمة نفسها.
     */
    public function healCronState(?int $now = null): int
    {
        $file = $this->cronDir . '/state.json';
        if (!is_file($file)) {
            return 0;
        }
        $now = $now ?? time();
        $h = @fopen($file, 'c+');
        if (!$h) {
            return 0;
        }
        $released = [];
        flock($h, LOCK_EX);
        $all = json_decode((string) stream_get_contents($h), true);
        if (is_array($all)) {
            foreach ($all as $key => $s) {
                if (empty($s['running'])) {
                    continue;
                }
                $start = !empty($s['last_start']) ? strtotime((string) $s['last_start']) : false;
                if ($start && $now - $start < 300) {
                    continue; // لسه بادية، ممكن القفل ما اتاخدش
                }
                if ($this->lockIsHeld($this->cronDir . '/locks/' . preg_replace('/[^A-Za-z0-9_\-]/', '', (string) $key) . '.lock')) {
                    continue; // شغّالة فعلًا (ممكن طويلة)
                }
                $all[$key]['running'] = false;
                $all[$key]['pid'] = null;
                $all[$key]['last_result'] = 'الحالة كانت عالقة وتم تحريرها تلقائيًا (الطيار الآلي)';
                $released[] = (string) $key;
            }
            if ($released) {
                ftruncate($h, 0);
                rewind($h);
                fwrite($h, json_encode($all, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE));
                fflush($h);
            }
        }
        flock($h, LOCK_UN);
        fclose($h);
        if ($released) {
            $this->journal->record('cron_state', 'حررت حالة ' . count($released) . ' مهمة مجدولة كانت عالقة: ' . implode('، ', array_slice($released, 0, 5)), count($released));
        }
        return count($released);
    }

    private function lockIsHeld(string $lockFile): bool
    {
        if (!is_file($lockFile)) {
            return false;
        }
        $l = @fopen($lockFile, 'c');
        if (!$l) {
            return true; // مش قادرين نتأكد: نعتبرها شغّالة
        }
        $free = flock($l, LOCK_EX | LOCK_NB);
        if ($free) {
            flock($l, LOCK_UN);
        }
        fclose($l);
        return !$free;
    }
}
