<?php

require_once __DIR__ . '/SeoUrlResolver.php';

/**
 * Tourfecto - SEO A/B Testing Service
 * @version 1.0.0
 *
 * تجارب A/B على عناصر الـ SEO (title/meta description/canonical/...):
 * بنخدم نسخ مختلفة من نفس الصفحة لمحركات البحث، وبعد فترة بنقيس CTR من
 * Google Search Console ونرقّي الفائز تلقائيًا - نفس فكرة SearchPilot.
 *
 * النسخ تتناوب في فترات أسبوعية، والقياس يطابق أيام GSC بسجل العرض الفعلي.
 * المقارنة رصدية: تأخر إعادة الفهرسة والموسمية قد يؤثران على النتيجة.
 */
class SeoAbTestService
{
    /** النسخ بتتعرض بس من SEO Proxy؛ موقع شغال بالموصّل/ووردبريس محركات البحث بتشوف صفحته الأصلية. */
    public const PROXY_REQUIRED = 'تجارب A/B للسيو بتشتغل بس لما الصفحة بتتخدم عن طريق Tourfecto SEO Proxy (موقع متحقق من ملكيته ومشاور CNAME على المنصة). الصفحة دي بتتخدم من موقعك مباشرة، فالنسخ مش هتظهر لجوجل والتجربة مش هتقيس حاجة.';

    /** @var Database */
    private $db;

    /** @var callable|null قارئ صفحات قابل للحقن (اختبارات): fn(string $url): ?string */
    private $pageReader;

    public function __construct(Database $db, ?callable $pageReader = null)
    {
        $this->db = $db;
        $this->pageReader = $pageReader;
    }

    /**
     * هل الصفحة الحية دي بتتخدم من SEO Proxy فعلًا؟ (الوحيد اللي بيعرض نسخ التجربة)
     * الدليل علامة الـ proxy في HTML الصفحة العامة، مش إعداد محفوظ.
     * @return array{ok:bool,reason:string,url:?string}
     */
    public function proxyServes(int $websiteId, ?string $targetPath = null): array
    {
        $site = $this->db->query('SELECT main_url, is_connected, is_verified FROM websites WHERE id = ? LIMIT 1', [$websiteId])[0] ?? null;
        if (!$site || (int) ($site['is_connected'] ?? 0) !== 1 || (int) ($site['is_verified'] ?? 0) !== 1) {
            return ['ok' => false, 'reason' => 'site_not_verified_or_connected', 'url' => null];
        }
        $main = (string) $site['main_url'];
        $path = trim((string) $targetPath);
        if ($path !== '' && preg_match('#^https?://#i', $path)) {
            $path = self::normalizePagePath($path);
        }
        $url = $path === '' ? $main : (string) (SeoUrlResolver::resolve($main, $path) ?? '');
        if ($url === '' || strtolower((string) parse_url($url, PHP_URL_HOST)) !== strtolower((string) parse_url($main, PHP_URL_HOST))) {
            return ['ok' => false, 'reason' => 'target_not_on_site', 'url' => null];
        }
        $html = $this->pageReader ? ($this->pageReader)($url) : $this->readPage($url);
        if (!is_string($html) || $html === '') {
            return ['ok' => false, 'reason' => 'page_unavailable', 'url' => $url];
        }
        return stripos($html, 'tourfecto-seo-proxy') !== false
            ? ['ok' => true, 'reason' => 'proxy_marker_found', 'url' => $url]
            : ['ok' => false, 'reason' => 'page_not_served_by_proxy', 'url' => $url];
    }

    private function readPage(string $url): ?string
    {
        if (!class_exists('SafeHttp')) {
            require_once __DIR__ . '/../../Security/SafeHttp.php';
        }
        $r = SafeHttp::exec($url, [
            CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 10, CURLOPT_CONNECTTIMEOUT => 5,
            CURLOPT_SSL_VERIFYPEER => true, CURLOPT_USERAGENT => 'TourfectoAbCheck/1.0',
            CURLOPT_HTTPHEADER => ['Cache-Control: no-cache'],
        ], 3);
        return $r['error'] === '' && (int) $r['code'] === 200 && is_string($r['response']) ? $r['response'] : null;
    }

    /** الحقول اللي عليها تجارب شغالة للموقع (عشان الـ proxy يطبقها حتى من غير إصلاح محفوظ للحقل) */
    public function runningFields(int $websiteId): array
    {
        return array_values(array_unique(array_map(
            static fn (array $r): string => (string) $r['target_field'],
            $this->db->query("SELECT DISTINCT target_field FROM seo_ab_tests WHERE website_id = ? AND status = 'running'", [$websiteId])
        )));
    }

    /** مسار الصفحة للمقارنة: / في الآخر مش فرق، والمعاملات جزء من هوية الصفحة. */
    private static function comparablePath(string $pathOrUrl): string
    {
        $value = preg_match('#^https?://#i', $pathOrUrl) ? self::normalizePagePath($pathOrUrl) : $pathOrUrl;
        [$path, $query] = array_pad(explode('?', $value, 2), 2, null);
        $path = '/' . ltrim((string) $path, '/');
        $path = rtrim($path, '/') ?: '/';
        return $query !== null && $query !== '' ? $path . '?' . $query : $path;
    }

    /** إنشاء تجربة جديدة */
    public function createTest(int $userId, int $websiteId, string $name, string $targetField, ?string $targetPath = null): array
    {
        $testId = $this->db->query(
            "INSERT INTO seo_ab_tests (website_id, user_id, name, target_field, target_path, status)
             VALUES (?, ?, ?, ?, ?, 'draft')",
            [$websiteId, $userId, $name, $targetField, $targetPath]
        );
        return ['success' => true, 'test_id' => (int) $testId];
    }

    /** إضافة نسخة (control أو variant) لتجربة */
    public function addVariant(int $testId, string $name, string $value, bool $isControl = false, int $weight = 50): array
    {
        if ($weight < 1 || $weight > 100) {
            return ['success' => false, 'error' => 'وزن النسخة يجب أن يكون بين 1 و100'];
        }
        $test = $this->db->query("SELECT t.id FROM seo_ab_tests t JOIN websites w ON w.id=t.website_id AND w.user_id=t.user_id WHERE t.id=? AND t.status='draft'", [$testId]);
        if (!$test) {
            return ['success' => false, 'error' => 'إضافة النسخ متاحة قبل بدء التجربة فقط'];
        }
        $variantId = $this->db->query(
            "INSERT INTO seo_ab_variants (test_id, name, value, is_control, traffic_weight)
             VALUES (?, ?, ?, ?, ?)",
            [$testId, $name, $value, $isControl ? 1 : 0, $weight]
        );
        return ['success' => true, 'variant_id' => (int) $variantId];
    }

    /** بدء التجربة (نقلها من draft لـ running) */
    public function startTest(int $testId): array
    {
        $variants = $this->variantBreakdown($testId);
        if (count($variants) < 2 || count(array_filter($variants, static fn (array $v): bool => (bool) $v['is_control'])) !== 1) {
            return ['success' => false, 'error' => 'أضف نسخة أصلية واحدة ونسخة بديلة على الأقل قبل البدء'];
        }
        foreach ($variants as $variant) {
            if ((int) $variant['traffic_weight'] < 1 || (int) $variant['traffic_weight'] > 100) {
                return ['success' => false, 'error' => 'أوزان النسخ غير صالحة'];
            }
        }
        $test = $this->db->query("SELECT website_id, target_path FROM seo_ab_tests WHERE id = ? AND status = 'draft' LIMIT 1", [$testId])[0] ?? null;
        if (!$test) {
            return ['success' => false, 'error' => 'التجربة غير متاحة للبدء'];
        }
        $serving = $this->proxyServes((int) $test['website_id'], $test['target_path'] !== null ? (string) $test['target_path'] : null);
        if (!$serving['ok']) {
            return ['success' => false, 'error' => self::PROXY_REQUIRED, 'reason' => $serving['reason']];
        }
        $updated = $this->db->query(
            "UPDATE seo_ab_tests SET status = 'running', started_at = UTC_TIMESTAMP() WHERE id = ? AND status = 'draft'
             AND EXISTS (SELECT 1 FROM websites w WHERE w.id=seo_ab_tests.website_id AND w.user_id=seo_ab_tests.user_id)",
            [$testId]
        );
        return $updated ? ['success' => true] : ['success' => false, 'error' => 'التجربة غير متاحة للبدء'];
    }

    /** إيقاف تجربة مع تحديد النسخة الفائزة */
    public function completeTest(int $testId, int $winnerVariantId, ?int $userId = null): array
    {
        // One atomic update checks state, membership and the website's current owner.
        $args = [$winnerVariantId, $testId, $winnerVariantId];
        if ($userId !== null) $args[] = $userId;
        $updated = $this->db->query(
            "UPDATE seo_ab_tests
              SET status = 'completed', winner_variant_id = ?, ended_at = UTC_TIMESTAMP()
              WHERE id = ? AND status = 'running'
                AND EXISTS (SELECT 1 FROM seo_ab_variants v WHERE v.id=? AND v.test_id=seo_ab_tests.id)
                AND EXISTS (SELECT 1 FROM websites w WHERE w.id=seo_ab_tests.website_id AND w.user_id=seo_ab_tests.user_id)" . ($userId !== null ? ' AND user_id=?' : ''),
            $args
        );
        return $updated ? ['success' => true] : ['success' => false, 'error' => 'النسخة لا تنتمي لتجربة جارية على موقعك'];
    }

    /**
     * اختيار النسخة الحتمية (deterministic) لصفحة معيّنة أثناء تجربة نشطة.
     * @return array|null بيانات النسخة المختارة أو null لو مفيش تجربة نشطة
     */
    public function pickVariant(int $websiteId, string $targetField, string $pageUrl, ?string $userAgent = null, bool $isHomepage = false): ?array
    {
        $tests = $this->db->query(
            "SELECT id, target_path, started_at, created_at FROM seo_ab_tests
              WHERE website_id = ? AND target_field = ? AND status = 'running'
              ORDER BY id DESC",
            [$websiteId, $targetField]
        );
        // التجربة على صفحة واحدة: نفس المسار بالظبط (مش أي رابط فيه النص ده)، ومن غير مسار = الصفحة الرئيسية
        $page = self::comparablePath($pageUrl);
        $test = null;
        foreach ($tests as $candidate) {
            $target = trim((string) ($candidate['target_path'] ?? ''));
            if ($target === '' ? $isHomepage : self::comparablePath($target) === $page) {
                $test = $candidate;
                break;
            }
        }
        if ($test === null) {
            return null;
        }

        $variants = $this->db->query(
            "SELECT id, name, value, is_control, traffic_weight FROM seo_ab_variants WHERE test_id = ? ORDER BY id ASC",
            [$test['id']]
        );
        if (count($variants) < 2) {
            return null;
        }

        // تجربة عنوان على صفحة واحدة: كل نسخة بتاخد أسبوع كامل بالتبادل (A ثم B ثم A...)
        // عشان جوجل يلحق يعرض كل عنوان ونقارن نسبة النقر (CTR) من Search Console أسبوع بأسبوع.
        // (التوزيع القديم حسب رابط الصفحة كان بيدّي نفس النسخة دايمًا فالتجربة ماكانتش بتقارن حاجة)
        $weights = array_map(static fn (array $v): int => max(1, (int) $v['traffic_weight']), $variants);
        $divisor = $weights[0];
        foreach ($weights as $weight) {
            $a = $divisor; $b = $weight;
            while ($b !== 0) { $remainder = $a % $b; $a = $b; $b = $remainder; }
            $divisor = $a;
        }
        $weights = array_map(static fn (int $weight): int => intdiv($weight, $divisor), $weights);
        $start = (new DateTimeImmutable((string) ($test['started_at'] ?: $test['created_at']), new DateTimeZone('UTC')))->getTimestamp();
        $week = intdiv(max(0, time() - $start), 7 * 86400);
        $bucket = $week % array_sum($weights);
        $acc = 0;
        $chosen = $variants[0];
        foreach ($variants as $index => $v) {
            $acc += $weights[$index];
            if ($bucket < $acc) {
                $chosen = $v;
                break;
            }
        }

        $isBot = $this->isBot((string) $userAgent);

        // سجل العرض (من غير ما نثقل الطلب - best effort)
        $this->db->exec(
            "INSERT INTO seo_ab_servings (test_id, variant_id, page_url, user_agent, is_bot)
             VALUES (?, ?, ?, ?, ?)",
            [$test['id'], $chosen['id'], $pageUrl, mb_substr((string) $userAgent, 0, 255), $isBot ? 1 : 0]
        );
        $this->db->exec("UPDATE seo_ab_variants SET served_count = served_count + 1 WHERE id = ?", [$chosen['id']]);

        return [
            'test_id' => $test['id'],
            'variant_id' => (int) $chosen['id'],
            'field' => $targetField,
            'value' => (string) $chosen['value'],
            'is_control' => (bool) $chosen['is_control'],
        ];
    }

    /** قائمة التجارب لموقع (مع نسخها) */
    public function listTests(int $websiteId): array
    {
        $tests = $this->db->query(
            "SELECT * FROM seo_ab_tests WHERE website_id = ? ORDER BY id DESC",
            [$websiteId]
        );
        foreach ($tests as &$t) {
            $t['variants'] = $this->db->query(
                "SELECT id, name, value, is_control, traffic_weight, served_count FROM seo_ab_variants WHERE test_id = ? ORDER BY id ASC",
                [$t['id']]
            );
        }
        return $tests;
    }

    /** ملخص النسخ (بدون قياس GSC) - يستخدم كـ fallback لو الموقع مش متربط */
    public function variantBreakdown(int $testId): array
    {
        return $this->db->query(
            "SELECT id, name, value, is_control, traffic_weight, served_count
               FROM seo_ab_variants WHERE test_id = ? ORDER BY id ASC",
            [$testId]
        );
    }

    /** GSC dates are Pacific calendar dates, while our serving timestamps are UTC. */
    public static function measurementRange(array $test, ?DateTimeImmutable $now = null): ?array
    {
        if (empty($test['started_at'])) return null;
        $utc = new DateTimeZone('UTC');
        $pacific = new DateTimeZone('America/Los_Angeles');
        try {
            $start = new DateTimeImmutable((string) $test['started_at'], $utc);
            $end = ($now ?? new DateTimeImmutable('now', $utc))->setTimezone($pacific)->setTime(0, 0)->modify('-3 days');
            if (!empty($test['ended_at'])) {
                // A partially served completion day is not a full observation day.
                $completed = (new DateTimeImmutable((string) $test['ended_at'], $utc))->setTimezone($pacific)->setTime(0, 0)->modify('-1 day');
                if ($completed < $end) $end = $completed;
            }
            $firstDay = $start->setTimezone($pacific)->setTime(0, 0);
            if ($firstDay > $end) return null;
            return ['start' => $firstDay->format('Y-m-d'), 'end' => $end->format('Y-m-d'),
                'utc_start' => $start->format('Y-m-d H:i:s'),
                'utc_end' => $end->modify('+1 day')->setTimezone($utc)->format('Y-m-d H:i:s')];
        } catch (Exception $e) {
            return null;
        }
    }

    /** Only provider rows with both an absolute page URL and a date can be attributed. */
    public function aggregateMetrics(int $testId, array $dailyPageMetrics): array
    {
        $tests = $this->db->query('SELECT started_at,ended_at FROM seo_ab_tests WHERE id=?', [$testId]);
        $test = $tests[0] ?? [];
        $range = self::measurementRange($test);
        $servings = [];
        if ($range !== null) {
            // Hourly grouping bounds memory without requiring MySQL timezone tables.
            // An hour cannot cross a Pacific date boundary; PHP handles DST conversion.
            $servings = $this->db->query(
                'SELECT page_url,variant_id,MIN(served_at) first_served_at,MAX(served_at) last_served_at
                 FROM seo_ab_servings WHERE test_id=? AND served_at>=? AND served_at<?
                 GROUP BY page_url,variant_id,DATE(served_at),HOUR(served_at)',
                [$testId, $range['utc_start'], $range['utc_end']]
            );
        }
        return self::aggregateDatedMetrics($this->variantBreakdown($testId), $servings, $dailyPageMetrics, $test);
    }

    /**
     * Match each page/day once to recorded serving evidence. Mixed days, unobserved
     * days and the first three days after a change/gap are excluded. This reduces
     * indexing lag bias; it does not prove which snippet Google actually indexed.
     */
    public static function aggregateDatedMetrics(array $variants, array $servings, array $dailyPageMetrics, array $test, ?DateTimeImmutable $now = null): array
    {
        $minImpressions = 100;
        $washoutDays = 3;
        $agg = [];
        foreach ($variants as $v) {
            $agg[(int) $v['id']] = ['id' => (int) $v['id'], 'name' => (string) $v['name'],
                'is_control' => (bool) $v['is_control'], 'served_count' => (int) $v['served_count'],
                'pages' => [], 'days' => 0, 'clicks' => 0, 'impressions' => 0,
                'weighted_position' => 0.0, 'position_impressions' => 0];
        }
        $range = self::measurementRange($test, $now);
        $observed = [];
        $utc = new DateTimeZone('UTC');
        $pacific = new DateTimeZone('America/Los_Angeles');
        foreach ($servings as $serving) {
            $page = self::pageIdentity((string) ($serving['page_url'] ?? ''));
            $vid = (int) ($serving['variant_id'] ?? 0);
            if ($page === null || !isset($agg[$vid])) continue;
            foreach (['first_served_at', 'last_served_at'] as $field) {
                $at = $serving[$field] ?? $serving['served_at'] ?? null;
                if (!$at || $range === null || $at < $range['utc_start'] || $at >= $range['utc_end']) continue;
                try { $day = (new DateTimeImmutable((string) $at, $utc))->setTimezone($pacific)->format('Y-m-d'); }
                catch (Exception $e) { continue; }
                $observed[$page][$day][$vid] = true;
            }
        }
        $seen = [];
        $excluded = 0;
        foreach ($dailyPageMetrics as $row) {
            $page = self::pageIdentity((string) ($row['page'] ?? ''));
            $day = (string) ($row['date'] ?? '');
            $date = DateTimeImmutable::createFromFormat('!Y-m-d', $day, $pacific);
            if ($page === null || !$date || $date->format('Y-m-d') !== $day || $range === null || $day < $range['start'] || $day > $range['end']) { $excluded++; continue; }
            $key = $page . '|' . $day;
            if (isset($seen[$key])) { $excluded++; continue; }
            $seen[$key] = true;
            $ids = array_keys($observed[$page][$day] ?? []);
            $vid = count($ids) === 1 ? (int) $ids[0] : 0;
            $stable = $vid !== 0;
            for ($lag = 1; $stable && $lag <= $washoutDays; $lag++) {
                $previous = array_keys($observed[$page][$date->modify('-' . $lag . ' days')->format('Y-m-d')] ?? []);
                $stable = count($previous) === 1 && (int) $previous[0] === $vid;
            }
            $clicks = $row['clicks'] ?? null;
            $impressions = $row['impressions'] ?? null;
            if (!$stable || !is_numeric($clicks) || !is_numeric($impressions) || $clicks < 0 || $impressions < 0 || $clicks > $impressions) { $excluded++; continue; }
            $clicks = (int) $clicks; $impressions = (int) $impressions;
            $agg[$vid]['pages'][$page] = true;
            $agg[$vid]['days']++;
            $agg[$vid]['clicks'] += $clicks;
            $agg[$vid]['impressions'] += $impressions;
            $position = $row['position'] ?? null;
            if (is_numeric($position) && $position > 0) {
                $agg[$vid]['weighted_position'] += (float) $position * $impressions;
                $agg[$vid]['position_impressions'] += $impressions;
            }
        }
        $result = [];
        foreach ($agg as $vid => $m) {
            $result[$vid] = ['id' => $vid, 'name' => $m['name'], 'is_control' => $m['is_control'],
                'served_count' => $m['served_count'], 'pages' => count($m['pages']), 'days' => $m['days'],
                'clicks' => $m['clicks'], 'impressions' => $m['impressions'],
                'ctr' => $m['impressions'] > 0 ? round($m['clicks'] / $m['impressions'] * 100, 2) : null,
                'avg_position' => $m['position_impressions'] > 0 ? round($m['weighted_position'] / $m['position_impressions'], 1) : null];
        }
        $controls = array_values(array_filter($result, static fn (array $v): bool => $v['is_control']));
        $control = count($controls) === 1 ? $controls[0] : null;
        $suggested = null;
        $bestCtr = $control && $control['impressions'] > 0 ? $control['clicks'] / $control['impressions'] : 0.0;
        if ($control !== null && $control['impressions'] >= $minImpressions) {
            foreach ($result as $vid => $m) {
                if ($m['is_control'] || $m['impressions'] < $minImpressions) continue;
                $ctr = $m['clicks'] / $m['impressions'];
                if ($ctr <= $bestCtr) continue;
                $sig = self::chiSquare2x2($m['clicks'], $m['impressions'], $control['clicks'], $control['impressions']);
                if (!$sig['reliable'] || !$sig['significant']) continue;
                $suggested = $vid; $bestCtr = $ctr;
            }
        }
        return ['variants' => array_values($result), 'suggested_winner_variant_id' => $suggested,
            'min_impressions_threshold' => $minImpressions, 'date_range' => $range === null ? null : ['start' => $range['start'], 'end' => $range['end']],
            'timezone' => 'America/Los_Angeles', 'washout_days' => $washoutDays, 'excluded_page_days' => $excluded,
            'attribution' => 'dated_serving_observation', 'causality_proven' => false,
            'note' => 'Only dated GSC rows with stable recorded serving days are compared. Mixed days and three transition days are excluded. Indexing lag, seasons and other changes can still affect CTR; this is not proof of causal uplift.',
            'significance' => ['method' => 'chi_squared_yates', 'alpha' => 0.05, 'critical_value' => 3.841]];
    }

    private static function pageIdentity(string $url): ?string
    {
        $p = parse_url($url);
        if (!$p || !in_array(strtolower((string) ($p['scheme'] ?? '')), ['http', 'https'], true) || empty($p['host']) || isset($p['user']) || isset($p['pass'])) return null;
        return strtolower($p['scheme']) . '://' . strtolower($p['host']) . (isset($p['port']) ? ':' . $p['port'] : '') . self::normalizePagePath($url);
    }

    /**
     * اختبار chi-squared (2x2) مع تصحيح Yates لمقارنة CTR نسختين.
     * الخلايا: a=نقرات النسخة، b=غير نقراتها، c=نقرات control، d=غير نقراته.
     * @return array ['chi_square'=>float, 'significant'=>bool, 'reliable'=>bool]
     */
    private static function chiSquare2x2(int $aClicks, int $aImp, int $bClicks, int $bImp): array
    {
        $a = $aClicks;
        $b = max(0, $aImp - $aClicks);
        $c = $bClicks;
        $d = max(0, $bImp - $bClicks);

        $n = $a + $b + $c + $d;
        if ($n === 0) {
            return ['chi_square' => 0.0, 'significant' => false, 'reliable' => false];
        }

        $row1 = $a + $b;
        $row2 = $c + $d;
        $col1 = $a + $c;
        $col2 = $b + $d;

        // أي خلية متوقعة أقل من 5 => الاختبار مش موثوق تمامًا (نموذج صغير)
        $expected = [$row1 * $col1 / $n, $row1 * $col2 / $n, $row2 * $col1 / $n, $row2 * $col2 / $n];
        $reliable = min($expected) >= 5;

        if ($row1 === 0 || $row2 === 0 || $col1 === 0 || $col2 === 0) {
            return ['chi_square' => 0.0, 'significant' => false, 'reliable' => false];
        }

        // chi-square مع تصحيح الاستمرارية (Yates)
        $num = max(0.0, abs($a * $d - $b * $c) - ($n / 2));
        $chi = ($n * $num * $num) / ($row1 * $row2 * $col1 * $col2);

        return [
            'chi_square' => round($chi, 3),
            'significant' => $chi > 3.841, // p < 0.05 عند درجة حرية واحدة
            'reliable' => $reliable,
        ];
    }

    /**
     * توحيد صيغة الـ URL لمقارنة صفحة التجربة (ممكن تكون كاملة أو نسبية)
     * مع بُعد "page" في GSC (بيرجع URL كامل). بنحتفظ بالـ path + query فقط.
     */
    public static function normalizePagePath(string $url): string
    {
        $path = parse_url($url, PHP_URL_PATH);
        $path = ($path !== false && $path !== null && $path !== '') ? $path : '/';
        $query = parse_url($url, PHP_URL_QUERY);
        return $query !== null && $query !== false ? $path . '?' . $query : $path;
    }

    private function isBot(string $ua): bool
    {
        if ($ua === '') {
            return false;
        }
        return (bool) preg_match('/(bot|crawler|spider|google|bing|baidu|yandex|gptbot|perplexity|claude|slurp|facebookexternalhit)/i', $ua);
    }
}
