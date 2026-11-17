<?php

/**
 * Tourfecto - التقرير الشهري التلقائي لكل عميل
 *
 * الشهر اللي فات مقابل اللي قبله: حجوزات، إيراد، زيارات الموقع، عملاء مهتمين، تقييمات، درجة السيو وترتيب الكلمات، واستخدام الذكاء الاصطناعي.
 * كل الأرقام من قاعدة البيانات مباشرة. الشرح بالعربي البسيط بيتكتب بس لما الأرقام تدعمه (مفيش أسباب مخترعة):
 * أي ربط بين رقمين بيتقال "بالتزامن مع" مش "بسبب"، ولو العينة صغيرة بنقول الأرقام من غير نسبة مئوية.
 *
 * الإرسال (الكرون، يوم 1-3 من الشهر) بيتتبع في monthly_report_log (فريد: عميل + شهر) فإعادة التشغيل مش بتبعت مرتين.
 * قبل ما الـ migration يتطبق: المعاينة والطباعة شغالين بالإعدادات الافتراضية، والإرسال التلقائي واقف (مفيش تتبع = مفيش إرسال).
 */
class MonthlyReportService
{
    public const MAX_ATTEMPTS = 3;
    public const SEND_WINDOW_LAST_DAY = 3;

    private Database $db;
    /** @var callable|null function(string $to, string $subject, string $html): array{success:bool,error?:string} */
    private $sender;

    public function __construct(?Database $db = null, ?callable $sender = null)
    {
        $this->db = $db ?: Database::getInstance();
        $this->sender = $sender;
    }

    // ------------------------------------------------------------------ الفترة

    private static function tz(): DateTimeZone
    {
        $name = function_exists('env') ? (string) (env('CRON_TIMEZONE') ?: 'Africa/Cairo') : 'Africa/Cairo';
        try {
            return new DateTimeZone($name);
        } catch (Throwable $e) {
            return new DateTimeZone('Africa/Cairo');
        }
    }

    /**
     * الشهر اللي اتقفل (بالنسبة لـ $now) والشهر اللي قبله.
     * @return array{key:string, prev_key:string, from:string, to:string, prev_from:string, prev_to:string, day_from:string, day_to:string, prev_day_from:string, prev_day_to:string}
     *  from/to بتوقيت UTC (للأعمدة اللي فيها وقت)، day_* تواريخ محلية (للأعمدة اللي فيها تاريخ بس)، to حصري.
     */
    public static function period(?DateTimeInterface $now = null): array
    {
        $tz = self::tz();
        $utc = new DateTimeZone('UTC');
        $now = $now ? (new DateTimeImmutable('@' . $now->getTimestamp()))->setTimezone($tz) : new DateTimeImmutable('now', $tz);
        $thisStart = $now->modify('first day of this month')->setTime(0, 0, 0);
        $prevStart = $thisStart->modify('-1 month');
        $prev2Start = $prevStart->modify('-1 month');
        $u = fn (DateTimeImmutable $d) => $d->setTimezone($utc)->format('Y-m-d H:i:s');
        return [
            'key' => $prevStart->format('Y-m'),
            'prev_key' => $prev2Start->format('Y-m'),
            'from' => $u($prevStart), 'to' => $u($thisStart),
            'prev_from' => $u($prev2Start), 'prev_to' => $u($prevStart),
            'day_from' => $prevStart->format('Y-m-d'), 'day_to' => $thisStart->format('Y-m-d'),
            'prev_day_from' => $prev2Start->format('Y-m-d'), 'prev_day_to' => $prevStart->format('Y-m-d'),
        ];
    }

    private static function monthName(string $key, string $lang): string
    {
        [$y, $m] = array_map('intval', explode('-', $key) + [1 => 1]);
        $ar = ['', 'يناير', 'فبراير', 'مارس', 'أبريل', 'مايو', 'يونيو', 'يوليو', 'أغسطس', 'سبتمبر', 'أكتوبر', 'نوفمبر', 'ديسمبر'];
        $en = ['', 'January', 'February', 'March', 'April', 'May', 'June', 'July', 'August', 'September', 'October', 'November', 'December'];
        $m = max(1, min(12, $m));
        return ($lang === 'en' ? $en[$m] : $ar[$m]) . ' ' . $y;
    }

    // ------------------------------------------------------------------ الإعدادات

    private function scopeOf(int $userId): int
    {
        try {
            $owner = (int) ($this->db->query('SELECT owner_user_id FROM users WHERE id = ? LIMIT 1', [$userId])[0]['owner_user_id'] ?? 0);
            return $owner > 0 ? $owner : $userId;
        } catch (Throwable $e) {
            return $userId;
        }
    }

    public function tablesReady(): bool
    {
        try {
            return !empty($this->db->query("SHOW TABLES LIKE 'monthly_report_log'")) && !empty($this->db->query("SHOW TABLES LIKE 'monthly_report_settings'"));
        } catch (Throwable $e) {
            return false;
        }
    }

    /** @return array{enabled:int, language:string, saved:bool} */
    public function settings(int $userId): array
    {
        $row = null;
        try {
            $row = $this->db->query('SELECT enabled, language FROM monthly_report_settings WHERE user_id = ? LIMIT 1', [$userId])[0] ?? null;
        } catch (Throwable $e) {
            $row = null;
        }
        $lang = in_array($row['language'] ?? '', ['ar', 'en'], true) ? (string) $row['language'] : $this->userLang($userId);
        return ['enabled' => $row ? (int) $row['enabled'] : 1, 'language' => $lang, 'saved' => $row !== null];
    }

    private function userLang(int $userId): string
    {
        try {
            return (string) ($this->db->query('SELECT language FROM users WHERE id = ? LIMIT 1', [$userId])[0]['language'] ?? 'ar') === 'en' ? 'en' : 'ar';
        } catch (Throwable $e) {
            return 'ar';
        }
    }

    /** @return array{ok:bool, error?:string} */
    public function save(int $userId, array $in): array
    {
        if (!$this->tablesReady()) {
            return ['ok' => false, 'error' => 'الميزة لسه مش متفعّلة على السيرفر (محتاجة تحديث قاعدة البيانات)'];
        }
        $ok = $this->db->exec(
            'INSERT INTO monthly_report_settings (user_id, enabled, language) VALUES (?, ?, ?)
             ON DUPLICATE KEY UPDATE enabled = VALUES(enabled), language = VALUES(language)',
            [$userId, !empty($in['enabled']) ? 1 : 0, (($in['language'] ?? 'ar') === 'en') ? 'en' : 'ar']
        );
        return $ok ? ['ok' => true] : ['ok' => false, 'error' => 'تعذر الحفظ - جرّب تاني'];
    }

    // ------------------------------------------------------------------ الأرقام

    private function n(string $sql, array $p): float
    {
        try {
            return (float) ($this->db->query($sql, $p)[0]['v'] ?? 0);
        } catch (Throwable $e) {
            return 0.0;
        }
    }

    /** @return array<string, mixed> أرقام شهر واحد */
    private function month(int $o, string $from, string $to, string $dayFrom, string $dayTo, ?string $currency): array
    {
        $m = [];
        $m['bookings'] = (int) $this->n("SELECT COUNT(*) v FROM bookings WHERE user_id = ? AND created_at >= ? AND created_at < ? AND status <> 'cancelled'", [$o, $from, $to]);
        $m['cancelled'] = (int) $this->n("SELECT COUNT(*) v FROM bookings WHERE user_id = ? AND created_at >= ? AND created_at < ? AND status = 'cancelled'", [$o, $from, $to]);
        $m['revenue'] = $currency === null ? 0.0 : round($this->n(
            "SELECT COALESCE(SUM(total_amount),0) v FROM bookings WHERE user_id = ? AND created_at >= ? AND created_at < ? AND status IN ('confirmed','completed') AND currency = ?",
            [$o, $from, $to, $currency]
        ), 2);

        $sites = "SELECT id FROM generated_websites WHERE user_id = ?";
        $m['visitors'] = (int) $this->n("SELECT COALESCE(SUM(visitors),0) v FROM site_daily_stats WHERE day >= ? AND day < ? AND website_id IN ($sites)", [$dayFrom, $dayTo, $o]);
        $m['views'] = (int) $this->n("SELECT COALESCE(SUM(views),0) v FROM site_daily_stats WHERE day >= ? AND day < ? AND website_id IN ($sites)", [$dayFrom, $dayTo, $o]);
        $m['leads'] = (int) $this->n("SELECT COUNT(*) v FROM website_leads WHERE created_at >= ? AND created_at < ? AND website_id IN ($sites)", [$from, $to, $o])
            + (int) $this->n("SELECT COUNT(*) v FROM ai_leads l JOIN websites w ON w.id = l.website_id WHERE w.user_id = ? AND l.created_at >= ? AND l.created_at < ?", [$o, $from, $to]);
        $m['reviews'] = (int) $this->n('SELECT COUNT(*) v FROM reviews WHERE user_id = ? AND created_at >= ? AND created_at < ?', [$o, $from, $to]);
        $m['avg_rating'] = $m['reviews'] > 0 ? round($this->n('SELECT AVG(rating) v FROM reviews WHERE user_id = ? AND created_at >= ? AND created_at < ? AND rating > 0', [$o, $from, $to]), 2) : null;
        $m['ai_calls'] = (int) $this->n("SELECT COUNT(*) v FROM ai_usage_logs WHERE user_id = ? AND created_at >= ? AND created_at < ? AND status <> 'failed'", [$o, $from, $to]);

        $m['seo_score'] = null;
        try {
            $r = $this->db->query(
                "SELECT overall_score FROM wo_audits WHERE user_id = ? AND status = 'completed' AND overall_score IS NOT NULL AND completed_at < ? ORDER BY completed_at DESC LIMIT 1",
                [$o, $to]
            );
            $m['seo_score'] = isset($r[0]) ? round((float) $r[0]['overall_score'], 1) : null;
        } catch (Throwable $e) {
            $m['seo_score'] = null;
        }
        return $m;
    }

    /** @return array<string,int> source => views */
    private function sources(int $o, string $dayFrom, string $dayTo): array
    {
        try {
            $rows = $this->db->query(
                'SELECT source, SUM(views) v FROM site_daily_sources WHERE day >= ? AND day < ? AND website_id IN (SELECT id FROM generated_websites WHERE user_id = ?) GROUP BY source',
                [$dayFrom, $dayTo, $o]
            ) ?: [];
        } catch (Throwable $e) {
            return [];
        }
        $out = [];
        foreach ($rows as $r) {
            $out[(string) $r['source']] = (int) $r['v'];
        }
        return $out;
    }

    /** متوسط ترتيب الكلمات اللي اتقاست في الشهرين (نفس الكلمات بس) */
    private function rankDelta(int $o, array $p): ?array
    {
        $latest = function (string $from, string $to) use ($o): array {
            try {
                $rows = $this->db->query(
                    'SELECT h.keyword, h.position FROM seo_rank_tracking_history h
                       JOIN (SELECT keyword, MAX(checked_at) c FROM seo_rank_tracking_history WHERE user_id = ? AND checked_at >= ? AND checked_at < ? AND position IS NOT NULL GROUP BY keyword) x
                         ON x.keyword = h.keyword AND x.c = h.checked_at
                      WHERE h.user_id = ? AND h.position IS NOT NULL',
                    [$o, $from, $to, $o]
                ) ?: [];
            } catch (Throwable $e) {
                return [];
            }
            $out = [];
            foreach ($rows as $r) {
                $out[(string) $r['keyword']] = (int) $r['position'];
            }
            return $out;
        };
        $cur = $latest($p['from'], $p['to']);
        $prev = $latest($p['prev_from'], $p['prev_to']);
        $common = array_keys(array_intersect_key($cur, $prev));
        if (count($common) < 3) {
            return null;
        }
        $c = $pr = 0;
        foreach ($common as $k) {
            $c += $cur[$k];
            $pr += $prev[$k];
        }
        $n = count($common);
        return ['keywords' => $n, 'cur' => round($c / $n, 1), 'prev' => round($pr / $n, 1)];
    }

    private function currencyOf(int $o, array $p): ?string
    {
        try {
            $c = (string) ($this->db->query(
                "SELECT currency FROM bookings WHERE user_id = ? AND created_at >= ? AND created_at < ? AND status IN ('confirmed','completed') GROUP BY currency ORDER BY SUM(total_amount) DESC LIMIT 1",
                [$o, $p['prev_from'], $p['to']]
            )[0]['currency'] ?? '');
            return $c !== '' ? $c : null;
        } catch (Throwable $e) {
            return null;
        }
    }

    /**
     * @return array{pct:?float, diff:float}
     * pct بيتحسب بس لو الأساس كفاية ($minBase) عشان مانقولش "زاد 300%" من 1 لـ 4.
     */
    public static function delta(float $cur, float $prev, float $minBase): array
    {
        $diff = round($cur - $prev, 2);
        $pct = ($prev >= $minBase && $prev > 0) ? round(($cur - $prev) / $prev * 100, 1) : null;
        return ['pct' => $pct, 'diff' => $diff];
    }

    // ------------------------------------------------------------------ التقرير

    /**
     * @return array{period:array, lang:string, has_data:bool, currency:?string, cur:array, prev:array, rows:array, insights:array<int,string>, rank:?array}
     */
    public function build(int $userId, ?string $lang = null, ?DateTimeInterface $now = null): array
    {
        $lang = $lang ?: $this->settings($userId)['language'];
        $lang = $lang === 'en' ? 'en' : 'ar';
        $o = $this->scopeOf($userId);
        $p = self::period($now);
        $currency = $this->currencyOf($o, $p);
        $cur = $this->month($o, $p['from'], $p['to'], $p['day_from'], $p['day_to'], $currency);
        $prev = $this->month($o, $p['prev_from'], $p['prev_to'], $p['prev_day_from'], $p['prev_day_to'], $currency);
        $rank = $this->rankDelta($o, $p);
        $srcCur = $this->sources($o, $p['day_from'], $p['day_to']);
        $srcPrev = $this->sources($o, $p['prev_day_from'], $p['prev_day_to']);

        $activity = fn (array $m) => $m['bookings'] + $m['cancelled'] + $m['views'] + $m['leads'] + $m['reviews'] + $m['ai_calls'];
        $hasData = ($activity($cur) + $activity($prev)) > 0;

        $report = [
            'period' => $p + ['label' => self::monthName($p['key'], $lang), 'prev_label' => self::monthName($p['prev_key'], $lang)],
            'lang' => $lang, 'has_data' => $hasData, 'has_current_activity' => $activity($cur) > 0, 'currency' => $currency,
            'cur' => $cur, 'prev' => $prev, 'rank' => $rank, 'rows' => [], 'insights' => [],
        ];
        if (!$hasData) {
            return $report;
        }
        $report['rows'] = $this->rows($cur, $prev, $currency, $lang);
        $report['insights'] = $this->insights($cur, $prev, $currency, $rank, $srcCur, $srcPrev, $lang);
        return $report;
    }

    private function rows(array $c, array $p, ?string $currency, string $lang): array
    {
        $T = fn (string $ar, string $en) => $lang === 'en' ? $en : $ar;
        $rows = [];
        $add = function (string $key, string $label, $cur, $prev, float $minBase, string $fmt = 'int') use (&$rows) {
            if ($cur === null && $prev === null) {
                return;
            }
            $d = ($cur !== null && $prev !== null) ? self::delta((float) $cur, (float) $prev, $minBase) : ['pct' => null, 'diff' => 0.0];
            $rows[] = ['key' => $key, 'label' => $label, 'cur' => $cur, 'prev' => $prev, 'pct' => $d['pct'], 'diff' => $d['diff'], 'fmt' => $fmt];
        };
        $add('bookings', $T('حجوزات جديدة', 'New bookings'), $c['bookings'], $p['bookings'], 3);
        if ($currency !== null) {
            $add('revenue', $T('إيراد الحجوزات المؤكدة', 'Confirmed revenue') . ' (' . $currency . ')', $c['revenue'], $p['revenue'], 1, 'money');
        }
        $add('visitors', $T('زوار الموقع', 'Website visitors'), $c['visitors'], $p['visitors'], 30);
        $add('leads', $T('عملاء مهتمين جداد', 'New leads'), $c['leads'], $p['leads'], 3);
        $add('reviews', $T('تقييمات جديدة', 'New reviews'), $c['reviews'], $p['reviews'], 3);
        if ($c['avg_rating'] !== null || $p['avg_rating'] !== null) {
            $add('avg_rating', $T('متوسط التقييم', 'Average rating'), $c['avg_rating'], $p['avg_rating'], 9999, 'rating');
        }
        if ($c['seo_score'] !== null || $p['seo_score'] !== null) {
            $add('seo_score', $T('درجة السيو', 'SEO score'), $c['seo_score'], $p['seo_score'], 9999, 'score');
        }
        $add('ai_calls', $T('عمليات الذكاء الاصطناعي', 'AI actions'), $c['ai_calls'], $p['ai_calls'], 10);
        return $rows;
    }

    private function insights(array $c, array $p, ?string $currency, ?array $rank, array $srcCur, array $srcPrev, string $lang): array
    {
        $T = fn (string $ar, string $en) => $lang === 'en' ? $en : $ar;
        $pct = fn (float $v) => rtrim(rtrim(number_format(abs($v), 1, '.', ''), '0'), '.') . '%';
        $out = [];

        $b = self::delta($c['bookings'], $p['bookings'], 3);
        $v = self::delta($c['visitors'], $p['visitors'], 30);
        $bUp = $b['pct'] !== null && $b['pct'] >= 10;
        $bDown = $b['pct'] !== null && $b['pct'] <= -10;
        $vUp = $v['pct'] !== null && $v['pct'] >= 10;
        $vDown = $v['pct'] !== null && $v['pct'] <= -10;

        if ($p['bookings'] == 0 && $c['bookings'] > 0) {
            $out[] = $T("اتسجّل {$c['bookings']} حجز الشهر ده، ومكانش فيه حجوزات الشهر اللي قبله.", "{$c['bookings']} bookings this month, none the month before.");
        } elseif ($c['bookings'] == 0 && $p['bookings'] > 0) {
            $out[] = $T("مفيش حجوزات جديدة الشهر ده، بعد {$p['bookings']} حجز الشهر اللي قبله.", "No new bookings this month, after {$p['bookings']} the month before.");
        } elseif ($bUp || $bDown) {
            $line = $bUp
                ? $T("زادت الحجوزات " . $pct($b['pct']) . " (من {$p['bookings']} لـ {$c['bookings']}).", "Bookings rose " . $pct($b['pct']) . " (from {$p['bookings']} to {$c['bookings']}).")
                : $T("قلّت الحجوزات " . $pct($b['pct']) . " (من {$p['bookings']} لـ {$c['bookings']}).", "Bookings fell " . $pct($b['pct']) . " (from {$p['bookings']} to {$c['bookings']}).");
            // ربط بالزيارات: بالتزامن بس، ومن غير ما نقول "بسبب"
            if (($bUp && $vUp) || ($bDown && $vDown)) {
                $line .= ' ' . ($bUp
                    ? $T("ده جه بالتزامن مع زيادة زيارات موقعك " . $pct($v['pct']) . ".", "This came alongside a " . $pct($v['pct']) . " rise in website visitors.")
                    : $T("ده جه بالتزامن مع نزول زيارات موقعك " . $pct($v['pct']) . ".", "This came alongside a " . $pct($v['pct']) . " drop in website visitors."));
            } elseif ($bDown && $vUp) {
                $line .= ' ' . $T("الزيارات زادت " . $pct($v['pct']) . " بس الحجوزات قلّت، فراجع صفحات الحجز وسرعة ردك على الاستفسارات.", "Visitors rose " . $pct($v['pct']) . " but bookings fell, so review your booking pages and reply speed.");
            }
            $out[] = $line;
        } elseif ($b['pct'] === null && $c['bookings'] != $p['bookings']) {
            // أرقام صغيرة: نقول الأرقام من غير نسبة مئوية ومن غير تفسير
            $out[] = $T("الحجوزات {$p['bookings']} الشهر اللي فات و{$c['bookings']} الشهر ده (أرقام صغيرة، فمن غير نسبة).", "Bookings were {$p['bookings']} last month and {$c['bookings']} this month (small numbers, so no percentage).");
        } elseif ($c['bookings'] > 0 || $p['bookings'] > 0) {
            $out[] = $T("الحجوزات تقريبًا زي الشهر اللي فات ({$c['bookings']} مقابل {$p['bookings']}).", "Bookings are about the same as last month ({$c['bookings']} vs {$p['bookings']}).");
        }

        // الإيراد: لو الحجوزات ثابتة والإيراد اتغير يبقى التغيير في قيمة الحجز
        if ($currency !== null) {
            $r = self::delta($c['revenue'], $p['revenue'], 1);
            if ($r['pct'] !== null && $p['bookings'] >= 3 && abs($r['pct']) >= 10) {
                $word = $r['pct'] > 0 ? $T('زاد', 'rose') : $T('قلّ', 'fell');
                $line = $T("إيراد الحجوزات المؤكدة {$word} " . $pct($r['pct']) . " (من " . self::money($p['revenue']) . " لـ " . self::money($c['revenue']) . " $currency).",
                    "Confirmed revenue {$word} " . $pct($r['pct']) . " (from " . self::money($p['revenue']) . " to " . self::money($c['revenue']) . " $currency).");
                if ($p['bookings'] >= 3 && $c['bookings'] >= 3 && $b['pct'] !== null && abs($b['pct']) < 10 && $c['bookings'] > 0 && $p['bookings'] > 0) {
                    $line .= ' ' . $T("عدد الحجوزات ثابت تقريبًا، فالفرق جاي من قيمة الحجز الواحد.", "Booking count is about flat, so the difference comes from the value per booking.");
                }
                $out[] = $line;
            } elseif ($p['bookings'] < 3 && $c['revenue'] != $p['revenue'] && $p['revenue'] > 0) {
                $out[] = $T("إيراد الحجوزات المؤكدة " . self::money($c['revenue']) . " $currency مقابل " . self::money($p['revenue']) . " الشهر اللي فات (أرقام صغيرة، فمن غير نسبة).",
                    "Confirmed revenue " . self::money($c['revenue']) . " $currency vs " . self::money($p['revenue']) . " last month (small numbers, so no percentage).");
            } elseif ($p['revenue'] == 0 && $c['revenue'] > 0) {
                $out[] = $T("أول إيراد مؤكد: " . self::money($c['revenue']) . " $currency.", "First confirmed revenue: " . self::money($c['revenue']) . " $currency.");
            }
        }

        // الزيارات + أكتر مصدر زاد (لو الأرقام تدعم)
        if ($vUp || $vDown) {
            $line = $vUp
                ? $T("زيارات موقعك زادت " . $pct($v['pct']) . " (من {$p['visitors']} لـ {$c['visitors']}).", "Website visitors rose " . $pct($v['pct']) . " (from {$p['visitors']} to {$c['visitors']}).")
                : $T("زيارات موقعك قلّت " . $pct($v['pct']) . " (من {$p['visitors']} لـ {$c['visitors']}).", "Website visitors fell " . $pct($v['pct']) . " (from {$p['visitors']} to {$c['visitors']}).");
            $best = null;
            $bestGain = 0;
            foreach ($srcCur as $s => $views) {
                $gain = $views - ($srcPrev[$s] ?? 0);
                if ($vUp && $gain > $bestGain && $gain >= 30 && $views >= 50) {
                    $best = $s;
                    $bestGain = $gain;
                }
            }
            if ($best !== null) {
                $names = ['direct' => ['زيارة مباشرة', 'direct visits'], 'search' => ['محركات البحث', 'search engines'], 'social' => ['السوشيال ميديا', 'social media'], 'ads' => ['الإعلانات', 'ads'], 'other' => ['مصادر تانية', 'other sources']];
                $nm = $names[$best][$lang === 'en' ? 1 : 0] ?? $best;
                $line .= ' ' . $T("أكبر زيادة جت من $nm (+$bestGain مشاهدة).", "The biggest gain came from $nm (+$bestGain views).");
            }
            $out[] = $line;
        }

        // التقييمات
        if ($c['reviews'] >= 3 && $p['reviews'] >= 3 && $c['avg_rating'] !== null && $p['avg_rating'] !== null && abs($c['avg_rating'] - $p['avg_rating']) >= 0.2) {
            $up = $c['avg_rating'] > $p['avg_rating'];
            $out[] = $T("متوسط تقييماتك " . ($up ? 'اتحسّن' : 'نزل') . " من {$p['avg_rating']} لـ {$c['avg_rating']}.", "Your average rating " . ($up ? 'improved' : 'dropped') . " from {$p['avg_rating']} to {$c['avg_rating']}.");
        } elseif ($c['reviews'] > 0) {
            $out[] = $T("وصلك {$c['reviews']} تقييم جديد" . ($c['avg_rating'] !== null ? " بمتوسط {$c['avg_rating']}" : '') . '.', "You received {$c['reviews']} new reviews" . ($c['avg_rating'] !== null ? " averaging {$c['avg_rating']}" : '') . '.');
        }

        // السيو
        if ($c['seo_score'] !== null && $p['seo_score'] !== null && abs($c['seo_score'] - $p['seo_score']) >= 3) {
            $up = $c['seo_score'] > $p['seo_score'];
            $out[] = $T("درجة السيو " . ($up ? 'زادت' : 'نزلت') . " من {$p['seo_score']} لـ {$c['seo_score']}.", "SEO score " . ($up ? 'rose' : 'fell') . " from {$p['seo_score']} to {$c['seo_score']}.");
        }
        if ($rank !== null && abs($rank['cur'] - $rank['prev']) >= 1) {
            $better = $rank['cur'] < $rank['prev'];
            $out[] = $T(
                "متوسط ترتيب {$rank['keywords']} كلمة بتتابعها في جوجل " . ($better ? 'اتحسّن' : 'نزل') . " من {$rank['prev']} لـ {$rank['cur']}.",
                "Average Google position of the {$rank['keywords']} keywords you track " . ($better ? 'improved' : 'dropped') . " from {$rank['prev']} to {$rank['cur']}."
            );
        }

        if ($c['ai_calls'] > 0) {
            $out[] = $T("الذكاء الاصطناعي نفّذ {$c['ai_calls']} عملية لحسابك الشهر ده (ردود، كتابة، تحليل).", "AI handled {$c['ai_calls']} actions for your account this month (replies, writing, analysis).");
        }
        return $out;
    }

    private static function money(float $v): string
    {
        return rtrim(rtrim(number_format($v, 2, '.', ','), '0'), '.');
    }

    // ------------------------------------------------------------------ العرض (إيميل + صفحة طباعة)

    private static function fmtValue($v, string $fmt): string
    {
        if ($v === null) {
            return '-';
        }
        switch ($fmt) {
            case 'money':
                return self::money((float) $v);
            case 'rating':
            case 'score':
                return rtrim(rtrim(number_format((float) $v, 1, '.', ''), '0'), '.');
            default:
                return number_format((float) $v, 0, '.', ',');
        }
    }

    /**
     * HTML كامل بستايل inline (يشتغل في الإيميل وفي صفحة الطباعة). $print = زرار طباعة + قواعد @media print.
     */
    public function renderHtml(array $r, bool $print = false, string $baseUrl = '', ?array $brand = null): string
    {
        $lang = $r['lang'] === 'en' ? 'en' : 'ar';
        $T = fn (string $ar, string $en) => $lang === 'en' ? $en : $ar;
        $e = fn ($s) => htmlspecialchars((string) $s, ENT_QUOTES, 'UTF-8');
        $dir = $lang === 'en' ? 'ltr' : 'rtl';
        $align = $lang === 'en' ? 'left' : 'right';
        $title = $T('تقريرك الشهري - ', 'Your monthly report - ') . $r['period']['label'];
        // Agency white-label: ['name'=>string,'logo_url'=>?string(https),'color'=>?string(#rrggbb),'title'=>?string]
        $brandName = $brand ? trim((string) ($brand['name'] ?? '')) : '';
        $brandLogo = ($brand && preg_match('#^https://[^\s"\'<>]{1,480}$#',(string) ($brand['logo_url'] ?? ''))) ? (string) $brand['logo_url'] : '';
        $brandColor = ($brand && preg_match('/^#[0-9a-fA-F]{6}$/', (string) ($brand['color'] ?? ''))) ? (string) $brand['color'] : '#1d4ed8';
        $heading = ($brand && !empty($brand['title'])) ? (string) $brand['title'] : $T('📊 تقريرك الشهري', '📊 Your monthly report');
        if ($brand && !empty($brand['title'])) {
            $title = $heading . ' - ' . $r['period']['label'];
        }
        $brandBlock = $brand
            ? ($brandLogo !== '' ? '<img src="' . $e($brandLogo) . '" alt="' . $e($brandName) . '" style="max-height:48px;max-width:220px;display:block;margin-bottom:6px;">' : '')
                . '<div style="font-size:13px;font-weight:700;color:' . $brandColor . ';">' . $e($brandName) . '</div>'
            : '<div style="font-size:12px;color:#667085;">Tourfecto</div>';

        $body = '';
        if (!$r['has_data']) {
            $body = '<div style="background:#f5f7fb;border-radius:12px;padding:22px;text-align:center;font-size:15px;line-height:1.9;">'
                . $e($T('لسه مفيش نشاط كفاية في حسابك عشان نعمل تقرير مفيد (حجوزات، زيارات، تقييمات). أول ما الأرقام تبدأ تتجمع هيوصلك تقرير شهري بالمقارنة والشرح.',
                    'There is not enough activity in your account yet to build a useful report (bookings, visits, reviews). As soon as numbers start to build up you will get a monthly report with comparisons and explanations.'))
                . '</div>';
        } else {
            $body .= '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="border-collapse:collapse;font-size:14px;">'
                . '<tr style="background:#f0f3f8;"><th style="padding:9px 10px;text-align:' . $align . ';">' . $e($T('المؤشر', 'Metric')) . '</th>'
                . '<th style="padding:9px 10px;">' . $e($r['period']['label']) . '</th>'
                . '<th style="padding:9px 10px;">' . $e($r['period']['prev_label']) . '</th>'
                . '<th style="padding:9px 10px;">' . $e($T('التغيير', 'Change')) . '</th></tr>';
            foreach ($r['rows'] as $row) {
                $chg = '-';
                $color = '#667085';
                if ($row['cur'] !== null && $row['prev'] !== null) {
                    if ($row['pct'] !== null) {
                        $chg = ($row['pct'] > 0 ? '+' : '') . rtrim(rtrim(number_format($row['pct'], 1, '.', ''), '0'), '.') . '%';
                    } elseif ($row['diff'] != 0) {
                        $chg = ($row['diff'] > 0 ? '+' : '') . self::fmtValue($row['diff'], $row['fmt'] === 'int' ? 'int' : $row['fmt']);
                    } else {
                        $chg = '=';
                    }
                    $color = $row['diff'] > 0 ? '#0a7a3d' : ($row['diff'] < 0 ? '#b42318' : '#667085');
                }
                $body .= '<tr style="border-top:1px solid #e5e9f0;"><td style="padding:9px 10px;text-align:' . $align . ';">' . $e($row['label']) . '</td>'
                    . '<td style="padding:9px 10px;text-align:center;font-weight:700;">' . $e(self::fmtValue($row['cur'], $row['fmt'])) . '</td>'
                    . '<td style="padding:9px 10px;text-align:center;color:#667085;">' . $e(self::fmtValue($row['prev'], $row['fmt'])) . '</td>'
                    . '<td style="padding:9px 10px;text-align:center;font-weight:700;color:' . $color . ';" dir="ltr">' . $e($chg) . '</td></tr>';
            }
            $body .= '</table>';
            if ($r['insights']) {
                $body .= '<h3 style="margin:22px 0 8px;font-size:16px;">' . $e($T('إيه اللي حصل؟', 'What happened?')) . '</h3><ul style="margin:0;padding-' . ($lang === 'en' ? 'left' : 'right') . ':20px;font-size:14.5px;line-height:2;">';
                foreach ($r['insights'] as $line) {
                    $body .= '<li>' . $e($line) . '</li>';
                }
                $body .= '</ul>';
            }
            $body .= '<p style="margin:18px 0 0;font-size:12px;color:#667085;line-height:1.7;">'
                . $e($T('الأرقام من بيانات حسابك على Tourfecto. لما بنقول "بالتزامن مع" فده ربط بين رقمين حصلوا في نفس الفترة، مش إثبات إن واحد سبّب التاني.',
                    'Numbers come from your Tourfecto account data. "Alongside" links two figures that moved in the same period; it does not prove one caused the other.'))
                . '</p>';
        }
        $btn = $baseUrl !== '' ? '<p style="text-align:center;margin:22px 0 0;"><a href="' . $e(rtrim($baseUrl, '/') . '/monthly-report') . '" style="display:inline-block;background:' . ($brand ? $brandColor : '#1d4ed8') . ';color:#fff;text-decoration:none;padding:11px 22px;border-radius:10px;font-weight:700;">'
            . $e($T('افتح التقرير في لوحتك', 'Open the report in your dashboard')) . '</a></p>' : '';

        $printBar = $print
            ? '<div class="noprint" style="text-align:center;margin-bottom:14px;"><button onclick="window.print()" style="padding:10px 22px;border-radius:10px;border:0;background:#1d4ed8;color:#fff;font-weight:700;cursor:pointer;font-size:14px;">'
                . $e($T('🖨️ طباعة / حفظ PDF', '🖨️ Print / Save as PDF')) . '</button></div>'
            : '';
        $css = $print ? '<style>@media print{.noprint{display:none!important}body{background:#fff!important}}body{margin:0;background:#eef1f6}</style>' : '';

        return '<!doctype html><html lang="' . $lang . '" dir="' . $dir . '"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>' . $e($title) . '</title>' . $css . '</head>'
            . '<body style="font-family:Tahoma,Arial,sans-serif;color:#1d2433;">'
            . '<div dir="' . $dir . '" style="max-width:680px;margin:0 auto;padding:18px;">' . $printBar
            . '<div style="background:#fff;border-radius:16px;padding:26px;border:1px solid #e5e9f0;">'
            . $brandBlock
            . '<h2 style="margin:4px 0 4px;font-size:22px;">' . $e($heading) . '</h2>'
            . '<div style="color:#667085;margin-bottom:18px;font-size:14px;">' . $e($r['period']['label']) . ' ' . $e($T('مقارنة بـ', 'vs')) . ' ' . $e($r['period']['prev_label']) . '</div>'
            . $body . $btn
            . '</div></div></body></html>';
    }

    // ------------------------------------------------------------------ الإرسال

    private function mailSend(string $to, string $subject, string $html): array
    {
        if ($this->sender) {
            return (array) call_user_func($this->sender, $to, $subject, $html);
        }
        $mailer = new Mailer();
        if (!$mailer->isConfigured()) {
            return ['success' => false, 'error' => 'mail_not_configured'];
        }
        return $mailer->context('monthly_report')->send($to, '', $subject, $html);
    }

    private function subject(array $r): string
    {
        return ($r['lang'] === 'en' ? '📊 Your monthly report - ' : '📊 تقريرك الشهري - ') . $r['period']['label'];
    }

    /** إرسال تجريبي فوري لصاحب الحساب (من صفحة المعاينة)؛ مش بيتسجل في اللوج. */
    public function sendPreview(int $userId): array
    {
        $email = (string) ($this->db->query('SELECT email FROM users WHERE id = ? LIMIT 1', [$userId])[0]['email'] ?? '');
        if ($email === '') {
            return ['ok' => false, 'error' => 'مفيش إيميل مسجّل للحساب'];
        }
        $r = $this->build($userId);
        $base = defined('APP_URL') ? (string) APP_URL : '';
        $res = $this->mailSend($email, $this->subject($r), $this->renderHtml($r, false, $base));
        return !empty($res['success']) ? ['ok' => true] : ['ok' => false, 'error' => 'الإيميل ماوصلش'];
    }

    /** يحجز (عميل + شهر). true = أنت اللي هتبعت؛ false = اتبعت قبل كده أو حد تاني شغال عليه أو استنفدنا المحاولات. */
    private function claim(int $userId, string $period): bool
    {
        try {
            // INSERT IGNORE + rowCount: الصف الموجود (اتبعت قبل كده أو حد شغال عليه) بيتخطى بصمت من غير Query Error في اللوج.
            $ins = $this->db->getConnection()->prepare('INSERT IGNORE INTO monthly_report_log (user_id, period, status, attempts) VALUES (?, ?, ?, 1)');
            $ins->execute([$userId, $period, 'sending']);
            if ($ins->rowCount() === 1) {
                return true;
            }
        } catch (Throwable $e) {
            // موجود: ممكن نعيد المحاولة بس لو فشل قبل كده (أو علّق في "sending" أكتر من ساعة)
        }
        try {
            $n = $this->db->query(
                "UPDATE monthly_report_log SET status = 'sending', attempts = attempts + 1
                  WHERE user_id = ? AND period = ? AND attempts < ? AND (status = 'failed' OR (status = 'sending' AND updated_at < (NOW() - INTERVAL 1 HOUR)))",
                [$userId, $period, self::MAX_ATTEMPTS]
            );
            return (int) $n > 0;
        } catch (Throwable $e) {
            return false;
        }
    }

    private function finish(int $userId, string $period, string $status, ?string $error = null): void
    {
        try {
            $this->db->query('UPDATE monthly_report_log SET status = ?, error = ? WHERE user_id = ? AND period = ?', [$status, $error !== null ? mb_substr($error, 0, 250) : null, $userId, $period]);
        } catch (Throwable $e) {
            error_log('[MonthlyReportService] finish failed: ' . $e->getMessage());
        }
    }

    /**
     * الكرون: بيشتغل بس في أول 1-3 يوم من الشهر. لكل صاحب حساب مفعّل + إيميله متأكد + عنده نشاط: تقرير واحد للشهر.
     * @return array{window:bool, tables:bool, sent:int, skipped:int, failed:int, period:string}
     */
    public function runDue(?DateTimeInterface $now = null): array
    {
        $p = self::period($now);
        $out = ['window' => true, 'tables' => true, 'sent' => 0, 'skipped' => 0, 'failed' => 0, 'period' => $p['key']];
        $local = $now ? (new DateTimeImmutable('@' . $now->getTimestamp()))->setTimezone(self::tz()) : new DateTimeImmutable('now', self::tz());
        if ((int) $local->format('j') > self::SEND_WINDOW_LAST_DAY) {
            $out['window'] = false;
            return $out;
        }
        if (!$this->tablesReady()) {
            $out['tables'] = false; // مفيش تتبع = مفيش إرسال
            return $out;
        }
        $rows = $this->db->query(
            "SELECT u.id, u.email FROM users u
               LEFT JOIN monthly_report_settings s ON s.user_id = u.id
              WHERE u.status = 'active' AND (u.owner_user_id IS NULL OR u.owner_user_id = 0)
                AND (u.email_verified = 1 OR u.email_verified_at IS NOT NULL)
                AND u.email IS NOT NULL AND u.email <> ''
                AND u.created_at < ?
                AND COALESCE(s.enabled, 1) = 1
                AND NOT EXISTS (SELECT 1 FROM monthly_report_log l WHERE l.user_id = u.id AND l.period = ?
                                 AND (l.status IN ('sent','skipped_no_activity') OR l.attempts >= ?))
              ORDER BY u.id LIMIT 300",
            [$p['to'], $p['key'], self::MAX_ATTEMPTS]
        ) ?: [];
        $base = defined('APP_URL') ? (string) APP_URL : '';
        foreach ($rows as $row) {
            $uid = (int) $row['id'];
            if (!$this->claim($uid, $p['key'])) {
                continue;
            }
            try {
                $s = $this->settings($uid);
                $r = $this->build($uid, $s['language'], $now);
                if (!$r['has_data']) {
                    $this->finish($uid, $p['key'], 'skipped_no_activity');
                    $out['skipped']++;
                    continue;
                }
                $res = $this->mailSend((string) $row['email'], $this->subject($r), $this->renderHtml($r, false, $base));
                if (!empty($res['success'])) {
                    $this->finish($uid, $p['key'], 'sent');
                    $out['sent']++;
                } else {
                    $this->finish($uid, $p['key'], 'failed', (string) ($res['error'] ?? 'send_failed'));
                    $out['failed']++;
                }
            } catch (Throwable $e) {
                $this->finish($uid, $p['key'], 'failed', $e->getMessage());
                $out['failed']++;
            }
        }
        return $out;
    }
}
