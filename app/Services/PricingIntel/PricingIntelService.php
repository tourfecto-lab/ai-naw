<?php
/**
 * اقتراحات أسعار الرحلات (قسم 15 في الخريطة). الاقتراح مجرد اقتراح: مفيش سعر بيتغير من غير تأكيد صريح من صاحب الحساب.
 *
 * بيعتمد على بيانات موجودة فعلًا (مفيش جداول موازية):
 *  - أسعار المنافسين المتابَعين: ci_product_prices (آخر 60 يوم، نفس العملة)
 *  - حجوزات الرحلة نفسها: bookings (آخر 30 يوم مقابل الـ30 اللي قبلهم)
 *  - المقاعد: inventory (30 يوم جاية) لو الجدول والبيانات موجودين
 *  - الموسم: SeasonMarketSignals::DESTINATIONS
 * لو البيانات قليلة: status = insufficient ومفيش رقم مقترح. مفيش تخمين.
 */
final class PricingIntelService
{
    public const MAX_STEP = 0.15;      // أقصى تغيير مقترح في مرة واحدة
    public const BAND = 0.10;          // ±10% عن وسيط السوق = سعر مناسب
    public const PRICE_WINDOW_DAYS = 60;

    private Database $db;

    public function __construct(?Database $db = null)
    {
        $this->db = $db ?? Database::getInstance();
    }

    // ------------------------------------------------------------ مطابقة الأسماء

    /** مدة الرحلة بالأيام من الاسم لو مكتوبة صراحة (يوم/أيام/ليلة/day/night) */
    public static function duration(string $text): ?int
    {
        if (preg_match('/(\d{1,2})\s*[- ]?\s*(?:days?|day|يوم|أيام|ايام)\b/iu', $text, $m)) return (int) $m[1];
        if (preg_match('/(\d{1,2})\s*[- ]?\s*(?:nights?|ليلة|ليالي|ليال)\b/iu', $text, $m)) return (int) $m[1] + 1;
        if (preg_match('/\b(half[- ]day|نصف يوم)\b/iu', $text)) return 1;
        return null;
    }

    /**
     * تشابه رحلتين: كلمات الاسم المميزة + الوجهة + المدة (لو الاتنين مكتوبة). مش بيدّعي إن البرنامج متطابق.
     * @return array{score:float,label:string,shared:string[],same_destination:bool,duration_mine:?int,duration_theirs:?int,duration_match:?bool}
     */
    public static function similarity(string $mine, string $theirs): array
    {
        $a = GrowthAdvisor::tokens($mine);
        $b = GrowthAdvisor::tokens($theirs);
        $shared = array_values(array_intersect($a, $b));
        $union = count(array_unique(array_merge($a, $b)));
        $jac = $union ? count($shared) / $union : 0.0;
        $da = SeasonMarketSignals::destinations($mine);
        $db = SeasonMarketSignals::destinations($theirs);
        $sameDest = (bool) array_intersect($da, $db);
        $dm = self::duration($mine);
        $dt = self::duration($theirs);
        $durMatch = ($dm !== null && $dt !== null) ? ($dm === $dt) : null;
        $score = 0.55 * $jac + ($sameDest ? 0.25 : 0.0) + ($durMatch === true ? 0.2 : 0.0);
        if ($durMatch === false) $score = min($score - 0.15, 0.5); // مدة مختلفة = مش ممكن "عالي"
        $score = max(0.0, min(1.0, $score));
        // لو الوجهة مش متطابقة (واحد منهم له وجهة معروفة والتاني مختلف) مش ممكن نقول "عالي"
        if ($da && $db && !$sameDest) $score = min($score, 0.3);
        $label = $score >= 0.6 ? 'high' : ($score >= 0.35 ? 'medium' : 'low');
        return ['score' => round($score, 2), 'label' => $label, 'shared' => $shared, 'same_destination' => $sameDest,
            'duration_mine' => $dm, 'duration_theirs' => $dt, 'duration_match' => $durMatch];
    }

    public static function similarityLabel(string $label, bool $ar): string
    {
        $ar_ = ['high' => 'تشابه عالي (الاسم والوجهة قريبين)', 'medium' => 'تشابه متوسط', 'low' => 'تشابه ضعيف - ممكن يكون برنامج مختلف'];
        $en = ['high' => 'High similarity (name and destination close)', 'medium' => 'Medium similarity', 'low' => 'Weak similarity - may be a different program'];
        return ($ar ? $ar_ : $en)[$label] ?? $label;
    }

    // ------------------------------------------------------------ منطق القرار (نقي، بيتختبر لوحده)

    /**
     * @param array $own ['b30'=>int,'bPrev'=>int,'age_days'=>int,'fill'=>?float,'seats_left'=>?int,'capacity'=>?int]
     * @param array $market ['n'=>int,'median'=>float,'min'=>float,'max'=>float,'fresh_days'=>int,'currency'=>string]
     * @param array|null $season ['peak'=>bool,'name'=>string]
     * @return array{status:string,direction:string,suggested:?float,confidence:string,reason:string,facts:array}
     */
    public static function decide(float $myPrice, array $market, array $own, ?array $season, bool $ar = true): array
    {
        $cur = (string) ($market['currency'] ?? '');
        $n = (int) ($market['n'] ?? 0);
        $median = (float) ($market['median'] ?? 0);
        $b30 = (int) ($own['b30'] ?? 0);
        $bPrev = (int) ($own['bPrev'] ?? 0);
        $fill = $own['fill'] ?? null;
        $age = (int) ($own['age_days'] ?? 0);
        $peak = !empty($season['peak']);
        $facts = ['competitors' => $n, 'median' => $median, 'my_price' => $myPrice, 'bookings_30d' => $b30, 'bookings_prev_30d' => $bPrev, 'fill' => $fill, 'seats_left' => $own['seats_left'] ?? null, 'peak' => $peak];

        $strong = ($fill !== null && $fill >= 0.6) || ($b30 >= 3 && $b30 >= (int) ceil($bPrev * 1.25));
        $weak = ($age >= 45 && $b30 === 0) || ($fill !== null && $fill < 0.15 && $b30 <= 1);
        $ownSignal = $strong || $weak || $b30 > 0 || $fill !== null;

        if ($myPrice <= 0 || $n < 2 || $median <= 0 || !($n >= 3 || $ownSignal)) {
            $why = $n < 2
                ? ($ar ? 'مفيش غير ' . $n . ' منافس متابَع بيبيع رحلة شبه دي (محتاجين 2 على الأقل بأسعار آخر ' . self::PRICE_WINDOW_DAYS . ' يوم)' : 'Only ' . $n . ' tracked competitor(s) sell a similar trip (need at least 2 with prices from the last ' . self::PRICE_WINDOW_DAYS . ' days)')
                : ($ar ? 'منافسين شبهك ' . $n . ' بس ومفيش بيانات حجز أو مقاعد كفاية عندك تأكد الصورة' : 'Only ' . $n . ' similar competitors and not enough bookings/seat data of your own to confirm');
            return ['status' => 'insufficient', 'direction' => 'none', 'suggested' => null, 'confidence' => 'none',
                'reason' => ($ar ? 'مفيش بيانات كفاية لاقتراح سعر: ' : 'Not enough data to suggest a price: ') . $why, 'facts' => $facts];
        }

        $gap = $myPrice / $median - 1;
        $gapPct = round($gap * 100, 1);
        $fresh = (int) ($market['fresh_days'] ?? 999);
        $score = ($n >= 4 ? 2 : ($n >= 3 ? 1 : 0)) + ($ownSignal ? 1 : 0) + ($fresh <= 14 ? 1 : 0);
        $confidence = $score >= 3 ? 'high' : ($score === 2 ? 'medium' : 'low');

        $num = static fn (float $v): string => rtrim(rtrim(number_format($v, 2), '0'), '.');
        $head = $ar
            ? $n . ' منافسين متابَعين بيبيعوا رحلات شبهها بوسيط ' . $num($median) . ' ' . $cur . ' (من ' . $num((float) $market['min']) . ' لـ ' . $num((float) $market['max']) . ') وسعرك ' . $num($myPrice) . ' ' . $cur . ' (' . ($gapPct >= 0 ? 'أعلى' : 'أقل') . ' بـ ' . abs($gapPct) . '%).'
            : $n . ' tracked competitors sell similar trips at a median of ' . $num($median) . ' ' . $cur . ' (range ' . $num((float) $market['min']) . '-' . $num((float) $market['max']) . ') and yours is ' . $num($myPrice) . ' ' . $cur . ' (' . abs($gapPct) . '% ' . ($gapPct >= 0 ? 'above' : 'below') . ').';
        $demand = [];
        $demand[] = $ar ? 'حجوزات آخر 30 يوم: ' . $b30 . ' (مقابل ' . $bPrev . ' قبلها)' : 'Bookings last 30 days: ' . $b30 . ' (vs ' . $bPrev . ' before)';
        if ($fill !== null) {
            $demand[] = $ar ? 'المقاعد المحجوزة في الـ30 يوم الجاية: ' . round($fill * 100) . '%' . (isset($own['seats_left']) ? ' (فاضل ' . (int) $own['seats_left'] . ' مقعد)' : '') : 'Seats booked in the next 30 days: ' . round($fill * 100) . '%' . (isset($own['seats_left']) ? ' (' . (int) $own['seats_left'] . ' left)' : '');
        }
        if ($peak) $demand[] = $ar ? ($season['name'] ?? '') . ' في موسمها العالي' : ($season['name'] ?? '') . ' is in high season';
        $tail = ' ' . implode(' · ', $demand) . '.';

        $target = null;
        $dir = 'hold';
        $msg = '';
        if ($gap > self::BAND && ($weak || $b30 < 3) && !$strong) {
            $target = max($median * ($weak ? 1.0 : 1.05), $myPrice * (1 - self::MAX_STEP));
            $dir = 'lower';
            $msg = $ar ? ' نقترح تخفيض لـ ' : ' We suggest lowering to ';
        } elseif ($gap < -self::BAND && ($strong || ($peak && $b30 >= 1))) {
            $target = min($median * 0.95, $myPrice * (1 + self::MAX_STEP));
            $dir = 'raise';
            $msg = $ar ? ' الطلب قوي، نقترح رفع لـ ' : ' Demand is strong, we suggest raising to ';
        }
        if ($target !== null) {
            $target = self::roundPrice($target);
            if ($target <= 0 || abs($target - $myPrice) < 0.005 || ($dir === 'lower' && $target > $myPrice) || ($dir === 'raise' && $target < $myPrice)) {
                $target = null;
            }
        }
        if ($target === null) {
            $dir = 'hold';
            if ($gap > self::BAND) $msg = $ar ? ' أعلى من السوق بس الرحلة بتتحجز، فمفيش سبب نخفّض.' : ' Above market but still booking, no reason to cut.';
            elseif ($gap < -self::BAND) $msg = $ar ? ' أرخص من السوق، بس مفيش طلب قوي يثبت إن الرفع هيمشي. ابقى راجع الحجوزات.' : ' Below market but no strong demand proving a raise would work.';
            else $msg = $ar ? ' سعرك في نطاق السوق (±10%)، مفيش تغيير مقترح.' : ' Your price is within the market band (±10%), no change suggested.';
            return ['status' => 'ok', 'direction' => 'hold', 'suggested' => null, 'confidence' => $confidence, 'reason' => $head . $tail . $msg, 'facts' => $facts];
        }
        return ['status' => 'ok', 'direction' => $dir, 'suggested' => $target, 'confidence' => $confidence,
            'reason' => $head . $tail . $msg . $num($target) . ' ' . $cur . ' (' . ($target > $myPrice ? '+' : '') . round(($target / $myPrice - 1) * 100, 1) . '%).', 'facts' => $facts];
    }

    public static function roundPrice(float $p): float
    {
        if ($p >= 100) return (float) (round($p / 5) * 5);
        if ($p >= 10) return (float) round($p);
        return round($p, 1);
    }

    public static function confidenceLabel(string $c, bool $ar): string
    {
        $m = ['high' => ['ثقة عالية', 'High confidence'], 'medium' => ['ثقة متوسطة', 'Medium confidence'], 'low' => ['ثقة منخفضة', 'Low confidence'], 'none' => ['مفيش بيانات كفاية', 'Not enough data']];
        return ($m[$c] ?? $m['none'])[$ar ? 0 : 1];
    }

    // ------------------------------------------------------------ تحميل البيانات

    /** @return array<int,array> أسعار آخر قراءة لكل (منافس، منتج) خلال $days */
    public function competitorPrices(int $owner, int $days = 120): array
    {
        try {
            $rows = $this->db->query(
                "SELECT p.competitor_id, p.product_name, p.price, p.currency, p.detected_at, COALESCE(NULLIF(c.competitor_name,''), c.competitor_domain) AS competitor
                   FROM ci_product_prices p JOIN competitors c ON c.id = p.competitor_id
                  WHERE c.user_id = ? AND c.is_active = 1 AND p.price IS NOT NULL AND p.price > 0 AND p.detected_at > DATE_SUB(NOW(), INTERVAL " . (int) $days . " DAY)
                  ORDER BY p.detected_at DESC, p.id DESC LIMIT 3000",
                [$owner]
            ) ?: [];
        } catch (Throwable $e) {
            return [];
        }
        $seen = [];
        foreach ($rows as $r) {
            $k = $r['competitor_id'] . '|' . $r['product_name'];
            $seen[$k] ??= $r;
        }
        return array_values($seen);
    }

    /** أفضل منتج لكل منافس يشبه الرحلة (بحد أدنى كلمتين مميزتين مشتركتين أو وجهة + كلمة) */
    public static function matchRivals(array $trip, array $prices, int $minScore = 0): array
    {
        $best = [];
        foreach ($prices as $p) {
            $sim = self::similarity((string) $trip['name'], (string) $p['product_name']);
            $okTokens = count($sim['shared']) >= 2 || ($sim['same_destination'] && count($sim['shared']) >= 1);
            if (!$okTokens || $sim['score'] < 0.25) continue;
            $cid = (int) $p['competitor_id'];
            if (!isset($best[$cid]) || $sim['score'] > $best[$cid]['sim']['score']) {
                $best[$cid] = ['competitor' => (string) $p['competitor'], 'name' => (string) $p['product_name'], 'price' => (float) $p['price'], 'currency' => strtoupper((string) $p['currency']),
                    'date' => substr((string) $p['detected_at'], 0, 10), 'sim' => $sim];
            }
        }
        uasort($best, static fn ($a, $b) => $b['sim']['score'] <=> $a['sim']['score']);
        return array_values($best);
    }

    public function trips(int $owner): array
    {
        try {
            return $this->db->query('SELECT id, name, description, price, currency, created_at FROM crm_products WHERE user_id = ? AND is_active = 1 ORDER BY name LIMIT 200', [$owner]) ?: [];
        } catch (Throwable $e) {
            return [];
        }
    }

    public function ownsProduct(int $owner, int $productId): ?array
    {
        if ($productId <= 0) return null;
        try {
            $r = $this->db->query('SELECT id, name, description, price, currency, created_at FROM crm_products WHERE id = ? AND user_id = ? LIMIT 1', [$productId, $owner]);
            return $r[0] ?? null;
        } catch (Throwable $e) {
            return null;
        }
    }

    private function ownStats(int $owner, array $trip): array
    {
        $pid = (int) $trip['id'];
        $b30 = $bPrev = 0;
        try {
            $r = $this->db->query(
                "SELECT SUM(created_at >= DATE_SUB(NOW(), INTERVAL 30 DAY)) AS a, SUM(created_at < DATE_SUB(NOW(), INTERVAL 30 DAY)) AS b
                   FROM bookings WHERE user_id = ? AND product_id = ? AND status IN ('confirmed','completed') AND created_at >= DATE_SUB(NOW(), INTERVAL 60 DAY)",
                [$owner, $pid]
            )[0] ?? [];
            $b30 = (int) ($r['a'] ?? 0);
            $bPrev = (int) ($r['b'] ?? 0);
        } catch (Throwable $e) {
        }
        $fill = null;
        $left = null;
        $cap = null;
        try {
            $r = $this->db->query(
                "SELECT SUM(capacity) AS cap, SUM(booked_count) AS bk, SUM(GREATEST(capacity - booked_count, 0)) AS seats FROM inventory
                  WHERE user_id = ? AND product_id = ? AND is_blocked = 0 AND capacity > 0 AND date BETWEEN CURDATE() AND DATE_ADD(CURDATE(), INTERVAL 30 DAY)",
                [$owner, $pid]
            )[0] ?? [];
            if ((int) ($r['cap'] ?? 0) > 0) {
                $cap = (int) $r['cap'];
                $fill = min(1.0, (int) $r['bk'] / $cap);
                $left = (int) $r['seats'];
            }
        } catch (Throwable $e) {
        }
        $age = max(0, (int) floor((time() - (strtotime((string) ($trip['created_at'] ?? '')) ?: time())) / 86400));
        return ['b30' => $b30, 'bPrev' => $bPrev, 'age_days' => $age, 'fill' => $fill, 'seats_left' => $left, 'capacity' => $cap];
    }

    private static function season(array $trip): ?array
    {
        $dest = SeasonMarketSignals::destinations((string) $trip['name']) ?: SeasonMarketSignals::destinations((string) $trip['name'] . ' ' . (string) ($trip['description'] ?? ''));
        if (!$dest) return null;
        $m = (int) date('n');
        $months = [$m, $m % 12 + 1];
        foreach ($dest as $d) {
            if (array_intersect($months, SeasonMarketSignals::DESTINATIONS[$d][1])) return ['peak' => true, 'name' => SeasonMarketSignals::DESTINATIONS[$d][2]];
        }
        return ['peak' => false, 'name' => SeasonMarketSignals::DESTINATIONS[$dest[0]][2]];
    }

    /** اقتراح لرحلة واحدة */
    public function suggestFor(int $owner, array $trip, ?array $prices = null, bool $ar = true): array
    {
        $prices ??= $this->competitorPrices($owner);
        $cur = strtoupper((string) $trip['currency']);
        $cut = date('Y-m-d H:i:s', time() - self::PRICE_WINDOW_DAYS * 86400);
        $recent = array_values(array_filter($prices, static fn ($p) => strtoupper((string) $p['currency']) === $cur && (string) $p['detected_at'] >= $cut));
        $m = self::matchRivals($trip, $recent);
        $list = array_column($m, 'price');
        sort($list);
        $n = count($list);
        $market = ['n' => $n, 'currency' => $cur, 'median' => 0.0, 'min' => 0.0, 'max' => 0.0, 'fresh_days' => 999];
        if ($n) {
            $market['median'] = $n % 2 ? $list[intdiv($n, 2)] : ($list[$n / 2 - 1] + $list[$n / 2]) / 2;
            $market['min'] = $list[0];
            $market['max'] = $list[$n - 1];
            $newest = max(array_map(static fn ($x) => strtotime($x['date']) ?: 0, $m));
            $market['fresh_days'] = (int) floor((time() - $newest) / 86400);
        }
        $res = self::decide((float) $trip['price'], $market, $this->ownStats($owner, $trip), self::season($trip), $ar);
        $res['product_id'] = (int) $trip['id'];
        $res['name'] = (string) $trip['name'];
        $res['currency'] = $cur;
        $res['matches'] = array_slice($m, 0, 5);
        return $res;
    }

    public function suggestAll(int $owner, bool $ar = true): array
    {
        $prices = $this->competitorPrices($owner);
        $out = [];
        foreach ($this->trips($owner) as $t) $out[] = $this->suggestFor($owner, $t, $prices, $ar);
        return $out;
    }

    /** مقارنة جنب بجنب: رحلتي مقابل أقرب رحلات منافسين (من غير شرط العملة؛ لو العملة مختلفة مابنقارنش السعر) */
    public function compare(int $owner, array $trip): array
    {
        $prices = $this->competitorPrices($owner);
        $rows = [];
        foreach (self::matchRivals($trip, $prices) as $m) {
            $same = $m['currency'] === strtoupper((string) $trip['currency']);
            $rows[] = $m + ['same_currency' => $same, 'diff_pct' => ($same && (float) $trip['price'] > 0) ? round(((float) $trip['price'] / $m['price'] - 1) * 100, 1) : null];
        }
        return ['trip' => ['id' => (int) $trip['id'], 'name' => (string) $trip['name'], 'price' => (float) $trip['price'], 'currency' => strtoupper((string) $trip['currency']), 'duration' => self::duration((string) $trip['name'])], 'matches' => array_slice($rows, 0, 6)];
    }

    // ------------------------------------------------------------ تطبيق الاقتراح (بتأكيد صريح + سجل مراجعة)

    public function auditReady(): bool
    {
        try {
            return !empty($this->db->query("SHOW TABLES LIKE 'price_suggestion_log'"));
        } catch (Throwable $e) {
            return false;
        }
    }

    /**
     * @return array{ok:bool,error?:string,old?:float,new?:float}
     */
    public function apply(int $owner, int $actor, int $productId, float $postedPrice, bool $confirmed): array
    {
        if (!$confirmed) return ['ok' => false, 'error' => 'لازم تأكيد صريح قبل تغيير السعر'];
        $trip = $this->ownsProduct($owner, $productId);
        if (!$trip) return ['ok' => false, 'error' => 'الرحلة مش موجودة'];
        if (!is_finite($postedPrice) || $postedPrice <= 0) return ['ok' => false, 'error' => 'السعر لازم يكون أكبر من صفر'];
        if (!$this->auditReady()) return ['ok' => false, 'error' => 'سجل المراجعة لسه مش متفعّل على السيرفر، فمش هنغيّر السعر من غير سجل'];
        $s = $this->suggestFor($owner, $trip);
        if ($s['status'] !== 'ok' || $s['suggested'] === null || $s['suggested'] <= 0) return ['ok' => false, 'error' => 'مفيش اقتراح سعر حاليًا لهذه الرحلة'];
        if (abs($s['suggested'] - $postedPrice) > 0.009) return ['ok' => false, 'error' => 'الاقتراح اتغيّر من ساعة ما فتحت الصفحة. حدّث الصفحة وراجعه تاني'];
        $old = (float) $trip['price'];
        $new = round($s['suggested'], 2);
        try {
            $this->db->beginTransaction();
            $this->db->query(
                'INSERT INTO price_suggestion_log (user_id, product_id, actor_user_id, old_price, new_price, currency, direction, confidence, reason) VALUES (?,?,?,?,?,?,?,?,?)',
                [$owner, $productId, $actor, $old, $new, $s['currency'], $s['direction'], $s['confidence'], mb_substr($s['reason'], 0, 1000)]
            );
            $this->db->query('UPDATE crm_products SET price = ? WHERE id = ? AND user_id = ? AND ? > 0', [$new, $productId, $owner, $new]);
            $this->db->commit();
        } catch (Throwable $e) {
            try { $this->db->rollback(); } catch (Throwable $e2) {}
            error_log('[PricingIntel] apply failed: ' . $e->getMessage());
            return ['ok' => false, 'error' => 'تعذر تغيير السعر'];
        }
        return ['ok' => true, 'old' => $old, 'new' => $new];
    }
}
