<?php

/**
 * Tourfecto - توفر الرحلات: جدول أسبوعي متكرر، آخر ميعاد للحجز (cut-off)، مهلة الحجز المؤقت بدون دفع،
 * عرض التواريخ المتاحة للعميل، شاشة رحلات النهارده، ودومينات الويدجت.
 *
 * المقاعد لكل تاريخ والتواريخ المقفولة بتفضل في جدول `inventory` الموجود (BookingEngine بيقفل الصف FOR UPDATE
 * وبيزوّد booked_count في نفس الـ transaction، والإلغاء بيرجّعها). الجداول الجديدة (migration 2026_11_09_000011)
 * اختيارية: لو لسه مااتطبقتش الكود بيشتغل بالإعدادات الافتراضية بدون أي خطأ.
 */
class TripAvailabilityService
{
    private const MAX_SEATS = 10000;
    private const MAX_DOMAINS = 10;
    private static array $tableCache = [];

    private Database $db;

    public function __construct(?Database $db = null)
    {
        $this->db = $db ?? Database::getInstance();
    }

    public static function resetCache(): void
    {
        self::$tableCache = [];
    }

    private static function hasTable(Database $db, string $table): bool
    {
        $key = spl_object_id($db) . ':' . $table;
        if (!isset(self::$tableCache[$key])) {
            try {
                self::$tableCache[$key] = (int) ($db->query('SELECT COUNT(*) c FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name = ?', [$table])[0]['c'] ?? 0) > 0;
            } catch (Throwable $e) {
                return false;
            }
        }
        return self::$tableCache[$key];
    }

    public static function isPublicSource(string $source): bool
    {
        return $source === 'website' || $source === 'widget' || $source === 'ad' || str_starts_with($source, 'ad:');
    }

    public function ownsProduct(int $userId, int $productId): bool
    {
        return $userId > 0 && $productId > 0
            && !empty($this->db->query('SELECT id FROM crm_products WHERE id = ? AND user_id = ? LIMIT 1', [$productId, $userId]));
    }

    // ------------------------------------------------------------------ settings

    public function settings(int $productId): array
    {
        $d = ['cutoff_hours' => 0, 'departure_time' => null, 'hold_minutes' => 0, 'horizon_days' => 120];
        if (!self::hasTable($this->db, 'trip_availability_settings')) {
            return $d;
        }
        $r = $this->db->query('SELECT cutoff_hours, departure_time, hold_minutes, horizon_days FROM trip_availability_settings WHERE product_id = ? LIMIT 1', [$productId])[0] ?? null;
        if (!$r) {
            return $d;
        }
        return [
            'cutoff_hours' => (int) $r['cutoff_hours'],
            'departure_time' => $r['departure_time'] !== null ? substr((string) $r['departure_time'], 0, 5) : null,
            'hold_minutes' => (int) $r['hold_minutes'],
            'horizon_days' => max(1, (int) $r['horizon_days']),
        ];
    }

    /** @return array{ok:bool,error?:string,settings?:array} */
    public function saveSettings(int $userId, int $productId, array $in): array
    {
        if (!$this->ownsProduct($userId, $productId)) {
            return ['ok' => false, 'error' => 'الرحلة غير موجودة'];
        }
        if (!self::hasTable($this->db, 'trip_availability_settings')) {
            return ['ok' => false, 'error' => 'إعدادات التوفر محتاجة تحديث قاعدة البيانات الأول'];
        }
        $cut = filter_var($in['cutoff_hours'] ?? 0, FILTER_VALIDATE_INT);
        $hold = filter_var($in['hold_minutes'] ?? 0, FILTER_VALIDATE_INT);
        if ($cut === false || $cut < 0 || $cut > 720) {
            return ['ok' => false, 'error' => 'آخر ميعاد للحجز لازم يكون من 0 لـ 720 ساعة'];
        }
        if ($hold === false || $hold < 0 || $hold > 10080) {
            return ['ok' => false, 'error' => 'مهلة الحجز المؤقت لازم تكون من 0 لـ 10080 دقيقة'];
        }
        $time = trim((string) ($in['departure_time'] ?? ''));
        if ($time !== '' && !preg_match('/^(?:[01]\d|2[0-3]):[0-5]\d$/D', $time)) {
            return ['ok' => false, 'error' => 'وقت التحرك غير صالح (HH:MM)'];
        }
        $this->db->query(
            'INSERT INTO trip_availability_settings (product_id, user_id, cutoff_hours, departure_time, hold_minutes) VALUES (?, ?, ?, ?, ?)
             ON DUPLICATE KEY UPDATE cutoff_hours = VALUES(cutoff_hours), departure_time = VALUES(departure_time), hold_minutes = VALUES(hold_minutes)',
            [$productId, $userId, $cut, $time !== '' ? $time . ':00' : null, $hold]
        );
        return ['ok' => true, 'settings' => $this->settings($productId)];
    }

    /** true لو ميعاد الحجز لتاريخ ده اتقفل (cut-off). من غير وقت تحرك ومن غير ساعات = مفيش قفل. */
    public static function cutoffPassed(array $settings, string $date, ?DateTimeImmutable $now = null): bool
    {
        $now ??= new DateTimeImmutable('now');
        $hours = (int) ($settings['cutoff_hours'] ?? 0);
        $time = (string) ($settings['departure_time'] ?? '');
        if ($hours <= 0 && $time === '') {
            return false;
        }
        $dep = DateTimeImmutable::createFromFormat('!Y-m-d H:i', $date . ' ' . ($time !== '' ? substr($time, 0, 5) : '00:00'));
        if ($dep === false) {
            return false;
        }
        return $now >= $dep->modify('-' . max(0, $hours) . ' hours');
    }

    /** بيتنادى جوه transaction الحجز: الحجوزات العامة (موقع/ويدجت/إعلان) بس هي اللي بتلتزم بآخر ميعاد. */
    public static function assertBookable(Database $db, int $productId, string $date, string $source, ?DateTimeImmutable $now = null): void
    {
        if (!self::isPublicSource($source) || !self::hasTable($db, 'trip_availability_settings')) {
            return;
        }
        $svc = new self($db);
        if (self::cutoffPassed($svc->settings($productId), $date, $now)) {
            throw new Exception('الحجز لهذا الموعد اتقفل (فات آخر ميعاد للحجز)');
        }
    }

    // ------------------------------------------------------------------ weekly schedule

    /** @return array<int,int|null> weekday 0..6 => seats or null (no trip that day) */
    public function weekly(int $productId): array
    {
        $out = array_fill(0, 7, null);
        if (!self::hasTable($this->db, 'trip_availability_weekly')) {
            return $out;
        }
        foreach ($this->db->query('SELECT weekday, seats FROM trip_availability_weekly WHERE product_id = ?', [$productId]) as $r) {
            $out[(int) $r['weekday']] = (int) $r['seats'];
        }
        return $out;
    }

    public function hasSchedule(int $productId): bool
    {
        return count(array_filter($this->weekly($productId), fn ($v) => $v !== null && $v > 0)) > 0;
    }

    /**
     * @param array $seats weekday(0..6) => seats ('' / null / 0 = مفيش رحلة اليوم ده)
     * @return array{ok:bool,error?:string,created?:int,updated?:int,weekly?:array}
     */
    public function saveWeekly(int $userId, int $productId, array $seats, bool $applyExisting = true): array
    {
        if (!$this->ownsProduct($userId, $productId)) {
            return ['ok' => false, 'error' => 'الرحلة غير موجودة'];
        }
        if (!self::hasTable($this->db, 'trip_availability_weekly')) {
            return ['ok' => false, 'error' => 'الجدول الأسبوعي محتاج تحديث قاعدة البيانات الأول'];
        }
        $clean = [];
        for ($w = 0; $w <= 6; $w++) {
            $v = $seats[$w] ?? $seats[(string) $w] ?? null;
            if ($v === null || $v === '' || $v === false) {
                continue;
            }
            $n = filter_var($v, FILTER_VALIDATE_INT);
            if ($n === false || $n < 0 || $n > self::MAX_SEATS) {
                return ['ok' => false, 'error' => 'عدد المقاعد لازم يكون رقم صحيح من 0 لـ ' . self::MAX_SEATS];
            }
            if ($n > 0) {
                $clean[$w] = $n;
            }
        }
        $updated = 0;
        $this->db->transaction(function (Database $db) use ($productId, $userId, $clean, $applyExisting, &$updated) {
            $db->query('SELECT id FROM crm_products WHERE id = ? AND user_id = ? FOR UPDATE', [$productId, $userId]);
            $db->query('DELETE FROM trip_availability_weekly WHERE product_id = ?', [$productId]);
            foreach ($clean as $w => $n) {
                $db->query('INSERT INTO trip_availability_weekly (product_id, user_id, weekday, seats) VALUES (?, ?, ?, ?)', [$productId, $userId, $w, $n]);
            }
            if ($applyExisting) {
                // التواريخ الجاية اللي ماحدش لمسها (من غير سعر مخصص) تمشي على الجدول الجديد. MySQL: DAYOFWEEK 1=Sunday.
                $rows = $db->query(
                    'SELECT id, capacity, booked_count, DAYOFWEEK(date) - 1 AS wd FROM inventory WHERE product_id = ? AND date >= CURDATE() AND price_override IS NULL FOR UPDATE',
                    [$productId]
                );
                foreach ($rows as $r) {
                    $wd = (int) $r['wd'];
                    if (isset($clean[$wd])) {
                        if ((int) $r['capacity'] !== $clean[$wd] && (int) $r['booked_count'] <= $clean[$wd]) {
                            $db->query('UPDATE inventory SET capacity = ? WHERE id = ?', [$clean[$wd], $r['id']]);
                            $updated++;
                        }
                    } elseif ((int) $r['booked_count'] === 0) {
                        $db->query('DELETE FROM inventory WHERE id = ?', [$r['id']]);
                        $updated++;
                    }
                }
            }
        });
        $created = $this->materialize($userId, $productId);
        return ['ok' => true, 'created' => $created, 'updated' => $updated, 'weekly' => $this->weekly($productId)];
    }

    /** بيفتح صفوف `inventory` الناقصة للتواريخ الجاية حسب الجدول الأسبوعي (مابيلمسش صف موجود). */
    public function materialize(int $userId, int $productId, ?DateTimeImmutable $from = null): int
    {
        $weekly = array_filter($this->weekly($productId), fn ($v) => $v !== null && $v > 0);
        if (!$weekly) {
            return 0;
        }
        $from ??= new DateTimeImmutable('today');
        $to = $from->modify('+' . $this->settings($productId)['horizon_days'] . ' days');
        $existing = [];
        foreach ($this->db->query('SELECT date FROM inventory WHERE product_id = ? AND date BETWEEN ? AND ?', [$productId, $from->format('Y-m-d'), $to->format('Y-m-d')]) as $r) {
            $existing[(string) $r['date']] = true;
        }
        $created = 0;
        for ($d = $from; $d <= $to; $d = $d->modify('+1 day')) {
            $key = $d->format('Y-m-d');
            $seats = $weekly[(int) $d->format('w')] ?? null;
            if ($seats === null || isset($existing[$key])) {
                continue;
            }
            $this->db->query('INSERT IGNORE INTO inventory (user_id, product_id, date, capacity, booked_count, price_override, is_blocked) VALUES (?, ?, ?, ?, 0, NULL, 0)', [$userId, $productId, $key, $seats]);
            $created++;
        }
        return $created;
    }

    // ------------------------------------------------------------------ calendar

    /**
     * تقويم رحلة واحدة. state: open | sold_out | closed | cutoff | past
     * @return list<array{date:string,capacity:int,booked:int,remaining:int,state:string,price_override:?float}>
     */
    public function calendar(int $productId, string $from, string $to, ?DateTimeImmutable $now = null): array
    {
        if (!InventoryService::isValidDate($from) || !InventoryService::isValidDate($to) || $to < $from) {
            throw new InvalidArgumentException('فترة غير صالحة');
        }
        $now ??= new DateTimeImmutable('now');
        $settings = $this->settings($productId);
        $today = $now->format('Y-m-d');
        $out = [];
        foreach ($this->db->query('SELECT date, capacity, booked_count, price_override, is_blocked FROM inventory WHERE product_id = ? AND date BETWEEN ? AND ? ORDER BY date', [$productId, $from, $to]) as $r) {
            $date = (string) $r['date'];
            $cap = (int) $r['capacity'];
            $booked = (int) $r['booked_count'];
            $remaining = max(0, $cap - $booked);
            if ($date < $today) {
                $state = 'past';
            } elseif ((int) $r['is_blocked'] === 1 || $cap <= 0) {
                $state = 'closed';
            } elseif (self::cutoffPassed($settings, $date, $now)) {
                $state = 'cutoff';
            } elseif ($remaining <= 0) {
                $state = 'sold_out';
            } else {
                $state = 'open';
            }
            $out[] = ['date' => $date, 'capacity' => $cap, 'booked' => $booked, 'remaining' => $remaining, 'state' => $state, 'price_override' => $r['price_override'] !== null ? (float) $r['price_override'] : null];
        }
        return $out;
    }

    /** للعميل: التواريخ المتاحة (واللي خلصت كـ sold_out للعرض) بدون أي بيانات داخلية. */
    public function publicDates(int $userId, int $productId, string $from, string $to, ?DateTimeImmutable $now = null): array
    {
        $this->materialize($userId, $productId, $now ? $now->setTime(0, 0) : null);
        $dates = [];
        foreach ($this->calendar($productId, $from, $to, $now) as $d) {
            if ($d['state'] === 'open' || $d['state'] === 'sold_out') {
                $dates[] = ['date' => $d['date'], 'remaining' => $d['remaining'], 'sold_out' => $d['state'] === 'sold_out'];
            }
        }
        return $dates;
    }

    /** قفل/فتح يوم أو تغيير مقاعده (InventoryService::setDay بيمنع تقليل المقاعد عن المحجوز فعلًا). */
    public function setDay(int $userId, int $productId, string $date, int $capacity, bool $closed): array
    {
        try {
            $current = $this->db->query('SELECT price_override FROM inventory WHERE product_id = ? AND date = ? LIMIT 1', [$productId, $date])[0] ?? null;
            (new InventoryService($this->db))->setDay($userId, $productId, $date, $capacity, $current && $current['price_override'] !== null ? (float) $current['price_override'] : null, $closed);
            return ['ok' => true];
        } catch (Throwable $e) {
            return ['ok' => false, 'error' => $e->getMessage()];
        }
    }

    // ------------------------------------------------------------------ unpaid hold

    /**
     * حجوزات عامة pending من غير أي محاولة دفع ولا لينك دفع شغّال، عدّت مهلة الحجز المؤقت للرحلة (hold_minutes > 0):
     * بتتلغي عن طريق BookingEngine::cancelBooking اللي بيرجّع المقاعد.
     * محاولات الدفع الأونلاين الفاشلة/المعلّقة بيتعامل معاها cron/expire_unpaid_bookings.php.
     */
    public function releaseExpiredHolds(int $limit = 200, ?BookingEngine $engine = null): array
    {
        $out = ['released' => 0, 'errors' => 0];
        if (!self::hasTable($this->db, 'trip_availability_settings')) {
            return $out;
        }
        $rows = $this->db->query(
            "SELECT b.id, b.user_id, b.booking_reference
               FROM bookings b
               JOIN trip_availability_settings s ON s.product_id = b.product_id AND s.hold_minutes > 0
              WHERE b.status = 'pending' AND b.amount_paid <= 0
                AND (b.source IN ('website','widget','ad') OR b.source LIKE 'ad:%')
                AND b.created_at < (NOW() - INTERVAL s.hold_minutes MINUTE)
                AND NOT EXISTS (SELECT 1 FROM payment_transactions t WHERE t.booking_id = b.id AND t.status IN ('pending','processing','succeeded'))
                AND NOT EXISTS (SELECT 1 FROM booking_payment_links l WHERE l.booking_id = b.id AND l.status = 'active' AND l.expires_at > NOW())
              ORDER BY b.id LIMIT " . max(1, $limit)
        );
        $engine ??= new BookingEngine($this->db);
        foreach ($rows as $b) {
            try {
                $engine->cancelBooking((int) $b['user_id'], (int) $b['id'], 'إلغاء تلقائي: انتهت مهلة الحجز المؤقت من غير دفع');
                $out['released']++;
            } catch (Throwable $e) {
                $out['errors']++;
                if (class_exists('Logger')) {
                    Logger::warning('hold release failed', ['booking_id' => $b['id'], 'error' => $e->getMessage()]);
                }
            }
        }
        return $out;
    }

    // ------------------------------------------------------------------ today's trips

    public static function paidState(float $total, float $paid): string
    {
        if ($total <= 0.004 || $paid + 0.005 >= $total) {
            return 'paid';
        }
        return $paid > 0.004 ? 'partial' : 'unpaid';
    }

    /** رحلات يوم معين مع قايمة الركاب (حجوزات غير ملغية). */
    public function tripsForDate(int $userId, string $date): array
    {
        if (!InventoryService::isValidDate($date)) {
            throw new InvalidArgumentException('تاريخ غير صالح');
        }
        $rows = $this->db->query(
            "SELECT b.id, b.booking_reference, b.product_id, p.name AS product_name, b.customer_name, b.customer_phone,
                    b.adults_count, b.children_count, b.inventory_units, b.total_amount, b.amount_paid, b.currency, b.status, b.start_time
               FROM bookings b JOIN crm_products p ON p.id = b.product_id AND p.user_id = b.user_id
              WHERE b.user_id = ? AND b.start_date = ? AND b.status <> 'cancelled'
              ORDER BY p.name, b.start_time, b.id",
            [$userId, $date]
        );
        $inv = [];
        foreach ($this->db->query('SELECT product_id, capacity, booked_count FROM inventory WHERE user_id = ? AND date = ?', [$userId, $date]) as $r) {
            $inv[(int) $r['product_id']] = $r;
        }
        $trips = [];
        foreach ($rows as $r) {
            $pid = (int) $r['product_id'];
            $trips[$pid] ??= [
                'product_id' => $pid, 'name' => $r['product_name'], 'capacity' => (int) ($inv[$pid]['capacity'] ?? 0),
                'booked' => (int) ($inv[$pid]['booked_count'] ?? 0), 'passengers' => [], 'pax_total' => 0, 'paid_count' => 0, 'unpaid_count' => 0,
            ];
            $pax = (int) $r['adults_count'] + (int) $r['children_count'];
            $state = self::paidState((float) $r['total_amount'], (float) $r['amount_paid']);
            $trips[$pid]['passengers'][] = [
                'booking_id' => (int) $r['id'], 'reference' => $r['booking_reference'], 'name' => (string) $r['customer_name'],
                'phone' => (string) ($r['customer_phone'] ?? ''), 'seats' => $pax, 'status' => $r['status'], 'payment' => $state,
                'total' => (float) $r['total_amount'], 'paid' => (float) $r['amount_paid'], 'currency' => $r['currency'],
                'time' => $r['start_time'] ? substr((string) $r['start_time'], 0, 5) : '',
            ];
            $trips[$pid]['pax_total'] += $pax;
            $trips[$pid][$state === 'paid' ? 'paid_count' : 'unpaid_count']++;
        }
        return array_values($trips);
    }

    private static function csvCell($v): string
    {
        $s = (string) $v;
        return $s !== '' && strpbrk($s[0], "=+-@\t\r") !== false ? "'" . $s : $s;
    }

    public function tripsCsv(int $userId, string $date): string
    {
        $fh = fopen('php://memory', 'w+');
        fwrite($fh, "\xEF\xBB\xBF");
        fputcsv($fh, ['trip', 'date', 'reference', 'name', 'phone', 'seats', 'status', 'payment', 'total', 'paid', 'currency']);
        foreach ($this->tripsForDate($userId, $date) as $t) {
            foreach ($t['passengers'] as $p) {
                fputcsv($fh, array_map([self::class, 'csvCell'], [$t['name'], $date, $p['reference'], $p['name'], $p['phone'], $p['seats'], $p['status'], $p['payment'], $p['total'], $p['paid'], $p['currency']]));
            }
        }
        rewind($fh);
        $csv = (string) stream_get_contents($fh);
        fclose($fh);
        return $csv;
    }

    // ------------------------------------------------------------------ widget domains

    /** @return list<string> origins مطبّعة مثل https://example.com أو https://*.example.com */
    public static function normalizeDomains(string $raw): array
    {
        $out = [];
        foreach (preg_split('/[\s,;]+/', trim($raw)) ?: [] as $item) {
            $item = strtolower(trim($item));
            if ($item === '') {
                continue;
            }
            $scheme = 'https';
            if (preg_match('#^(https?)://#', $item, $m)) {
                $scheme = $m[1];
                $item = substr($item, strlen($m[0]));
            }
            $item = preg_split('#[/?\#]#', $item, 2)[0];
            if (!preg_match('/^(\*\.)?(?:[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z]{2,24}(?::\d{1,5})?$/D', $item)) {
                continue;
            }
            $out[$scheme . '://' . $item] = true;
        }
        return array_slice(array_keys($out), 0, self::MAX_DOMAINS);
    }

    public function widgetSettings(int $userId): array
    {
        $d = ['enabled' => false, 'domains' => []];
        if (!self::hasTable($this->db, 'booking_widget_settings')) {
            return $d;
        }
        $r = $this->db->query('SELECT enabled, allowed_domains FROM booking_widget_settings WHERE user_id = ? LIMIT 1', [$userId])[0] ?? null;
        return $r ? ['enabled' => (int) $r['enabled'] === 1, 'domains' => self::normalizeDomains((string) $r['allowed_domains'])] : $d;
    }

    public function saveWidgetSettings(int $userId, bool $enabled, string $rawDomains): array
    {
        if (!self::hasTable($this->db, 'booking_widget_settings')) {
            return ['ok' => false, 'error' => 'الويدجت محتاج تحديث قاعدة البيانات الأول'];
        }
        $domains = self::normalizeDomains($rawDomains);
        if ($enabled && !$domains) {
            return ['ok' => false, 'error' => 'اكتب دومين واحد على الأقل (مثال: example.com) قبل التفعيل'];
        }
        $this->db->query(
            'INSERT INTO booking_widget_settings (user_id, enabled, allowed_domains) VALUES (?, ?, ?) ON DUPLICATE KEY UPDATE enabled = VALUES(enabled), allowed_domains = VALUES(allowed_domains)',
            [$userId, $enabled ? 1 : 0, implode("\n", $domains)]
        );
        return ['ok' => true, 'settings' => $this->widgetSettings($userId)];
    }

    /** قيمة frame-ancestors؛ 'none' لو الويدجت مقفول أو مفيش دومينات (deny by default). */
    public static function frameAncestors(array $widget): string
    {
        return ($widget['enabled'] ?? false) && !empty($widget['domains']) ? implode(' ', $widget['domains']) : "'none'";
    }
}
