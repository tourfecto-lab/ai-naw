<?php

/**
 * Tourfecto - مسار فلوس الحجز: عربون ثم باقي لاحقًا، سياسة إلغاء تلقائية، تذكير بالباقي.
 *
 * - كل الحسابات الداخلية بالـ minor units (أعداد صحيحة)؛ الأعمدة القديمة DECIMAL بتتحوّل بس عند الحدود.
 * - كل انتقال حالة idempotent: الجدول booking_money_events فيه UNIQUE(booking_id, event_key) وبيشتغل كحارس
 *   (تذكيرات، إشعارات، وكل جزء من الاسترداد). الإلغاء نفسه محروس بـ PRIMARY KEY(booking_id) في booking_cancellations.
 * - لو الـ migration 2026_11_09_000010 لسه ما اتطبقتش: القراءة والمعاينة شغالة بإعدادات قديمة، والتنفيذ بيرجّع رسالة واضحة.
 * - حالة الدفع partially_paid بتتحسب من المبالغ (مش عمود) عشان ما تتفرقش عن bookings.amount_paid.
 */
class BookingMoneyService
{
    public const TABLES = ['booking_product_money_settings', 'booking_money_plans', 'booking_money_events', 'booking_cancellations'];

    private Database $db;
    private ?RefundService $refunds;
    /** @var callable|null fn(int $ownerId, array $booking, string $subject, string $text): array{ok:bool,channel:?string,error:?string} */
    private $sender;
    private ?bool $ready = null;

    public function __construct(?Database $db = null, ?RefundService $refunds = null, ?callable $sender = null)
    {
        $this->db = $db ?: Database::getInstance();
        $this->refunds = $refunds;
        $this->sender = $sender;
    }

    // ------------------------------------------------------------------ minor units

    public static function factor(string $currency): int
    {
        return in_array(strtoupper($currency), ['BIF','CLP','DJF','GNF','JPY','KMF','KRW','MGA','PYG','RWF','VND','VUV','XAF','XOF','XPF'], true) ? 1 : 100;
    }

    /** @param string|int|float $amount مبلغ عشري من الـ DB (مثلًا "1250.50") */
    public static function toMinor($amount, string $currency): int
    {
        $f = self::factor($currency);
        return (int) round(((float) $amount) * $f);
    }

    public static function fromMinor(int $minor, string $currency): float
    {
        $f = self::factor($currency);
        return round($minor / $f, $f === 1 ? 0 : 2);
    }

    public static function formatMinor(int $minor, string $currency): string
    {
        $f = self::factor($currency);
        $n = number_format($minor / $f, $f === 1 ? 0 : 2, '.', ',');
        return ($f === 1 ? $n : rtrim(rtrim($n, '0'), '.')) . ' ' . strtoupper($currency);
    }

    /** @return 'unpaid'|'partially_paid'|'paid' */
    public static function paymentStatus(int $totalMinor, int $paidMinor): string
    {
        if ($paidMinor <= 0) { return 'unpaid'; }
        return $paidMinor >= $totalMinor ? 'paid' : 'partially_paid';
    }

    // ------------------------------------------------------------------ readiness

    public function ready(): bool
    {
        if ($this->ready !== null) { return $this->ready; }
        try {
            $n = (int) ($this->db->query(
                "SELECT COUNT(*) c FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name IN ('booking_money_plans','booking_money_events','booking_cancellations')"
            )[0]['c'] ?? 0);
            return $this->ready = ($n === 3);
        } catch (Throwable $e) {
            return $this->ready = false;
        }
    }

    private function settingsTableExists(): bool
    {
        try {
            return (int) ($this->db->query("SELECT COUNT(*) c FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name = 'booking_product_money_settings'")[0]['c'] ?? 0) === 1;
        } catch (Throwable $e) { return false; }
    }

    private const NOT_READY = 'ميزة العربون وسياسة الإلغاء محتاجة تحديث قاعدة البيانات الأول (migration 2026_11_09_000010)';

    // ------------------------------------------------------------------ settings

    /** @return array{deposit_percent:int,balance_due_days:int,tiers:array<int,array{days:int,percent:int}>} */
    public function settings(int $ownerId, int $productId): array
    {
        $out = ['deposit_percent' => 0, 'balance_due_days' => 7, 'tiers' => []];
        if ($this->settingsTableExists()) {
            $row = $this->db->query('SELECT * FROM booking_product_money_settings WHERE product_id = ? AND user_id = ? LIMIT 1', [$productId, $ownerId])[0] ?? null;
            if ($row) {
                $out['deposit_percent'] = (int) $row['deposit_percent'];
                $out['balance_due_days'] = (int) $row['balance_due_days'];
                $out['tiers'] = self::normalizeTiers(json_decode((string) ($row['cancellation_tiers'] ?? ''), true) ?: []);
                if ($out['tiers']) { return $out; }
            }
        }
        // سياسة قديمة (ساعات + نسبة واحدة) كاحتياطي
        try {
            $legacy = $this->db->query('SELECT cancellation_hours, refund_percent FROM booking_product_settings WHERE product_id = ? AND user_id = ? LIMIT 1', [$productId, $ownerId])[0] ?? null;
            if ($legacy && (float) $legacy['refund_percent'] > 0) {
                $out['tiers'] = self::normalizeTiers([['days' => (int) ceil(((int) $legacy['cancellation_hours']) / 24), 'percent' => (int) round((float) $legacy['refund_percent'])]]);
            }
        } catch (Throwable $e) {
        }
        return $out;
    }

    /** @param array<int,mixed> $tiers */
    public static function normalizeTiers(array $tiers): array
    {
        $byDays = [];
        foreach ($tiers as $t) {
            if (!is_array($t) || !isset($t['days'], $t['percent']) || !is_numeric($t['days']) || !is_numeric($t['percent'])) { continue; }
            $d = (int) $t['days'];
            $p = (int) $t['percent'];
            if ($d < 0 || $d > 365 || $p < 0 || $p > 100) { continue; }
            $byDays[$d] = max($byDays[$d] ?? 0, $p);
        }
        krsort($byDays);
        $out = [];
        foreach ($byDays as $d => $p) { $out[] = ['days' => (int) $d, 'percent' => (int) $p]; }
        return $out;
    }

    /** أكبر شريحة يتحقق شرطها: الإلغاء قبل الرحلة بـ days أو أكتر → percent */
    public static function refundPercentFor(array $tiers, int $daysBefore): int
    {
        foreach (self::normalizeTiers($tiers) as $t) {
            if ($daysBefore >= $t['days']) { return $t['percent']; }
        }
        return 0;
    }

    /** @return array{ok:bool,error?:string,settings?:array} */
    public function saveSettings(int $ownerId, int $productId, array $in): array
    {
        if (!$this->ready() || !$this->settingsTableExists()) { return ['ok' => false, 'error' => self::NOT_READY]; }
        $dep = $in['deposit_percent'] ?? 0;
        $due = $in['balance_due_days'] ?? 7;
        if (!is_numeric($dep) || (int) $dep != $dep || ((int) $dep !== 0 && ((int) $dep < 5 || (int) $dep > 95))) {
            return ['ok' => false, 'error' => 'نسبة العربون لازم تكون 0 (من غير عربون) أو من 5% لـ 95%'];
        }
        if (!is_numeric($due) || (int) $due != $due || (int) $due < 0 || (int) $due > 365) {
            return ['ok' => false, 'error' => 'عدد أيام استحقاق الباقي قبل الرحلة لازم يكون من 0 لـ 365'];
        }
        $tiersIn = $in['tiers'] ?? [];
        if (!is_array($tiersIn)) { return ['ok' => false, 'error' => 'سياسة الإلغاء غير صالحة']; }
        $tiers = self::normalizeTiers($tiersIn);
        if (count($tiers) !== count($tiersIn) || count($tiers) > 6) {
            return ['ok' => false, 'error' => 'شرايح الإلغاء غير صالحة: أيام 0-365 ونسبة 0-100، ومن غير تكرار الأيام (6 شرايح بحد أقصى)'];
        }
        $row = $this->db->query('SELECT id FROM crm_products WHERE id = ? AND user_id = ? LIMIT 1', [$productId, $ownerId])[0] ?? null;
        if (!$row) { return ['ok' => false, 'error' => 'الرحلة غير موجودة']; }
        $this->db->exec(
            'INSERT INTO booking_product_money_settings (product_id, user_id, deposit_percent, balance_due_days, cancellation_tiers) VALUES (?, ?, ?, ?, ?)
             ON DUPLICATE KEY UPDATE deposit_percent = VALUES(deposit_percent), balance_due_days = VALUES(balance_due_days), cancellation_tiers = VALUES(cancellation_tiers)',
            [$productId, $ownerId, (int) $dep, (int) $due, json_encode($tiers)]
        );
        return ['ok' => true, 'settings' => $this->settings($ownerId, $productId)];
    }

    // ------------------------------------------------------------------ helpers

    private function booking(int $ownerId, int $bookingId, bool $lock = false): ?array
    {
        return $this->db->query(
            'SELECT b.*, p.name AS product_name, p.website_id AS website_id FROM bookings b LEFT JOIN crm_products p ON p.id = b.product_id WHERE b.id = ? AND b.user_id = ? LIMIT 1' . ($lock ? ' FOR UPDATE' : ''),
            [$bookingId, $ownerId]
        )[0] ?? null;
    }

    private function today(int $ownerId): DateTimeImmutable
    {
        $tz = 'Africa/Cairo';
        try { $tz = (new BookingOperationsService($this->db))->timezone($ownerId); } catch (Throwable $e) {}
        return new DateTimeImmutable('today', new DateTimeZone($tz));
    }

    public function daysBefore(int $ownerId, array $booking, ?DateTimeImmutable $today = null): int
    {
        $today = $today ?: $this->today($ownerId);
        $start = new DateTimeImmutable((string) $booking['start_date'], $today->getTimezone());
        return (int) $today->diff($start->setTime(0, 0))->format('%r%a');
    }

    /** يحجز مفتاح حدث مرة واحدة. true = إنت اللي حجزته (كمّل)، false = اتعمل قبل كده */
    private function claim(int $bookingId, string $key, int $amountMinor = 0): bool
    {
        if (!$this->ready()) { return false; }
        // Database::exec بيرجّع false (من غير exception) لو الـ UNIQUE رفض الصف، فنعتمد عليه ونتفادى الضوضاء بفحص سريع قبله
        if ($this->db->query('SELECT 1 FROM booking_money_events WHERE booking_id = ? AND event_key = ? LIMIT 1', [$bookingId, $key])) { return false; }
        return (bool) $this->db->exec('INSERT INTO booking_money_events (booking_id, event_key, amount_minor, status) VALUES (?, ?, ?, \'claimed\')', [$bookingId, $key, $amountMinor]);
    }

    private function finishEvent(int $bookingId, string $key, string $status, string $detail = ''): void
    {
        $this->db->exec('UPDATE booking_money_events SET status = ?, detail = ? WHERE booking_id = ? AND event_key = ?', [$status, mb_substr($detail, 0, 1000), $bookingId, $key]);
    }

    // ------------------------------------------------------------------ summary

    public function summary(int $ownerId, int $bookingId): ?array
    {
        $b = $this->booking($ownerId, $bookingId);
        if (!$b) { return null; }
        $cur = (string) $b['currency'];
        $total = self::toMinor($b['total_amount'], $cur);
        $paid = self::toMinor($b['amount_paid'] ?? 0, $cur);
        $st = $this->settings($ownerId, (int) $b['product_id']);
        $plan = $this->ready() ? ($this->db->query('SELECT * FROM booking_money_plans WHERE booking_id = ? LIMIT 1', [$bookingId])[0] ?? null) : null;
        $canc = $this->ready() ? ($this->db->query('SELECT * FROM booking_cancellations WHERE booking_id = ? LIMIT 1', [$bookingId])[0] ?? null) : null;
        return [
            'booking_id' => $bookingId, 'currency' => $cur,
            'total_minor' => $total, 'paid_minor' => $paid, 'remaining_minor' => max(0, $total - $paid),
            'payment_status' => self::paymentStatus($total, $paid),
            'deposit_percent' => $st['deposit_percent'], 'balance_due_days' => $st['balance_due_days'], 'cancellation_tiers' => $st['tiers'],
            'deposit_minor' => $plan ? (int) $plan['deposit_minor'] : null,
            'balance_due_date' => $plan['balance_due_date'] ?? null,
            'cancellation' => $canc ?: null,
            'migration_applied' => $this->ready(),
        ];
    }

    // ------------------------------------------------------------------ deposit / balance

    private function ensurePlan(array $b, int $depositMinor = 0): ?string
    {
        if (!$this->ready()) { return null; }
        $owner = (int) $b['user_id'];
        $existing = $this->db->query('SELECT balance_due_date FROM booking_money_plans WHERE booking_id = ? LIMIT 1', [(int) $b['id']])[0] ?? null;
        if ($existing) { return $existing['balance_due_date']; }
        $st = $this->settings($owner, (int) $b['product_id']);
        $today = $this->today($owner);
        $start = new DateTimeImmutable((string) $b['start_date'], $today->getTimezone());
        $due = $start->modify('-' . $st['balance_due_days'] . ' days');
        if ($due < $today) { $due = $today; }
        if ($due > $start) { $due = $start; }
        $this->db->exec(
            'INSERT IGNORE INTO booking_money_plans (booking_id, user_id, currency, deposit_minor, balance_due_date) VALUES (?, ?, ?, ?, ?)',
            [(int) $b['id'], $owner, (string) $b['currency'], $depositMinor, $due->format('Y-m-d')]
        );
        return $due->format('Y-m-d');
    }

    /** @return array{ok:bool,error?:string,link?:array,reused?:bool,needs_stripe?:bool} */
    public function createDepositLink(int $ownerId, int $actorId, int $bookingId): array
    {
        if (!$this->ready()) { return ['ok' => false, 'error' => self::NOT_READY]; }
        return $this->db->transaction(function () use ($ownerId, $actorId, $bookingId) {
            $b = $this->booking($ownerId, $bookingId, true);
            if (!$b) { return ['ok' => false, 'error' => 'الحجز غير موجود']; }
            $cur = (string) $b['currency'];
            $total = self::toMinor($b['total_amount'], $cur);
            $paid = self::toMinor($b['amount_paid'], $cur);
            $st = $this->settings($ownerId, (int) $b['product_id']);
            if ($st['deposit_percent'] <= 0) { return ['ok' => false, 'error' => 'الرحلة دي مفيهاش عربون — حدد نسبة العربون من إعدادات الرحلة']; }
            $deposit = intdiv($total * $st['deposit_percent'] + 99, 100);
            $remaining = max(0, $total - $paid);
            if ($remaining <= 0) { return ['ok' => false, 'error' => 'الحجز ده متدفع بالكامل']; }
            if ($paid >= $deposit) { return ['ok' => false, 'error' => 'العربون اتدفع خلاص — ابعت لينك الباقي']; }
            $amount = min($deposit - $paid, $remaining);
            return $this->linkFor($b, $actorId, $amount, 'deposit_fixed', $deposit);
        });
    }

    /** @return array{ok:bool,error?:string,link?:array,reused?:bool,balance_due_date?:?string} */
    public function createBalanceLink(int $ownerId, int $actorId, int $bookingId, ?string $dueDate = null): array
    {
        if (!$this->ready()) { return ['ok' => false, 'error' => self::NOT_READY]; }
        if ($dueDate !== null && $dueDate !== '' && !preg_match('/^\d{4}-\d{2}-\d{2}$/D', $dueDate)) { return ['ok' => false, 'error' => 'تاريخ الاستحقاق غير صالح']; }
        return $this->db->transaction(function () use ($ownerId, $actorId, $bookingId, $dueDate) {
            $b = $this->booking($ownerId, $bookingId, true);
            if (!$b) { return ['ok' => false, 'error' => 'الحجز غير موجود']; }
            $cur = (string) $b['currency'];
            $remaining = max(0, self::toMinor($b['total_amount'], $cur) - self::toMinor($b['amount_paid'], $cur));
            if ($remaining <= 0) { return ['ok' => false, 'error' => 'الحجز ده متدفع بالكامل']; }
            $due = $this->ensurePlan($b);
            if ($dueDate) {
                $d = DateTimeImmutable::createFromFormat('!Y-m-d', $dueDate);
                if (!$d || $d->format('Y-m-d') !== $dueDate || $dueDate > substr((string) $b['start_date'], 0, 10)) { return ['ok' => false, 'error' => 'تاريخ الاستحقاق لازم يكون قبل أو يوم الرحلة']; }
                $this->db->exec('UPDATE booking_money_plans SET balance_due_date = ? WHERE booking_id = ?', [$dueDate, $bookingId]);
                $due = $dueDate;
            }
            $r = $this->linkFor($b, $actorId, $remaining, 'balance', 0);
            $r['balance_due_date'] = $due;
            return $r;
        });
    }

    /** يرجّع لينك شغّال بنفس المبلغ لو موجود (ضغطة مزدوجة ما تبوّظش لينك اتبعت للعميل) أو يعمل واحد */
    private function linkFor(array $b, int $actorId, int $amountMinor, string $kind, int $depositMinor): array
    {
        $cur = (string) $b['currency'];
        $svc = new PaymentLinkService($this->db);
        $active = $this->db->query("SELECT * FROM booking_payment_links WHERE booking_id = ? AND status = 'active' AND expires_at > NOW() ORDER BY id DESC", [(int) $b['id']]);
        foreach ($active as $l) {
            if (self::toMinor($l['amount'], $cur) === $amountMinor) {
                $this->ensurePlan($b, $depositMinor);
                return ['ok' => true, 'reused' => true, 'link' => $svc->present($l, $b)];
            }
        }
        $r = $svc->create((int) $b['user_id'], $actorId, (int) $b['id'], $kind === 'balance' ? 'balance' : 'deposit_fixed', self::fromMinor($amountMinor, $cur), $kind === 'balance' ? 168 : 72);
        if (!$r['ok']) { return $r; }
        $this->ensurePlan($b, $depositMinor);
        return ['ok' => true, 'reused' => false, 'link' => $r['link']];
    }

    // ------------------------------------------------------------------ cancellation

    /** @return array{ok:bool,error?:string,plan?:array} */
    public function previewCancellation(int $ownerId, int $bookingId): array
    {
        $b = $this->booking($ownerId, $bookingId);
        if (!$b) { return ['ok' => false, 'error' => 'الحجز غير موجود']; }
        return ['ok' => true, 'plan' => $this->computeCancellation($ownerId, $b)];
    }

    private function computeCancellation(int $ownerId, array $b): array
    {
        $cur = (string) $b['currency'];
        $paid = self::toMinor($b['amount_paid'] ?? 0, $cur);
        $st = $this->settings($ownerId, (int) $b['product_id']);
        $days = $this->daysBefore($ownerId, $b);
        $pct = self::refundPercentFor($st['tiers'], $days);
        $refund = intdiv($paid * $pct, 100);
        $legs = $this->legs((int) $b['id'], $cur, $refund);
        $allocated = array_sum(array_column($legs, 'amount_minor'));
        return [
            'currency' => $cur, 'days_before' => $days, 'refund_percent' => $pct,
            'paid_minor' => $paid, 'refund_minor' => $refund, 'retained_minor' => $paid - $refund,
            'legs' => $legs, 'unallocated_minor' => max(0, $refund - $allocated),
        ];
    }

    /** يوزّع مبلغ الاسترداد على معاملات الدفع (الأحدث الأول) في حدود المتاح لكل واحدة */
    private function legs(int $bookingId, string $cur, int $refundMinor): array
    {
        if ($refundMinor <= 0) { return []; }
        $txs = $this->db->query(
            "SELECT t.id, t.amount, t.gateway, t.currency,
                    COALESCE((SELECT SUM(r.amount) FROM refunds r WHERE r.payment_transaction_id = t.id AND r.status IN ('processing','succeeded')), 0) AS refunded
               FROM payment_transactions t WHERE t.booking_id = ? AND t.status IN ('succeeded','partially_refunded') ORDER BY t.id DESC",
            [$bookingId]
        );
        $left = $refundMinor;
        $legs = [];
        foreach ($txs as $t) {
            if ($left <= 0) { break; }
            if (strtoupper((string) $t['currency']) !== strtoupper($cur)) { continue; }
            $avail = self::toMinor($t['amount'], $cur) - self::toMinor($t['refunded'], $cur);
            if ($avail <= 0) { continue; }
            $take = min($left, $avail);
            $legs[] = ['transaction_id' => (int) $t['id'], 'gateway' => (string) $t['gateway'], 'amount_minor' => $take];
            $left -= $take;
        }
        return $legs;
    }

    private function refundService(): RefundService
    {
        return $this->refunds ?: ($this->refunds = new RefundService($this->db));
    }

    /**
     * يلغي الحجز ويطبّق سياسة الإلغاء. idempotent: التكرار يرجّع نفس النتيجة (already=true) ويكمّل بس الأجزاء اللي لسه ما خلصتش.
     * @return array{ok:bool,error?:string,already?:bool,cancellation?:array}
     */
    public function cancel(int $ownerId, int $actorId, int $bookingId, string $reason = '', string $refundReceipt = '', ?BookingEngine $engine = null): array
    {
        if (!$this->ready()) { return ['ok' => false, 'error' => self::NOT_READY]; }
        $reason = mb_substr(trim($reason), 0, 255);
        $refundReceipt = mb_substr(trim($refundReceipt), 0, 150);
        $engine = $engine ?: new BookingEngine($this->db);
        try {
            $already = $this->db->transaction(function () use ($ownerId, $actorId, $bookingId, $reason, $engine) {
                $b = $this->booking($ownerId, $bookingId, true);
                if (!$b) { throw new RuntimeException('الحجز غير موجود'); }
                $have = $this->db->query('SELECT booking_id FROM booking_cancellations WHERE booking_id = ? LIMIT 1', [$bookingId])[0] ?? null;
                if ($have) { return true; }
                if (!in_array($b['status'], ['pending', 'confirmed'], true)) { throw new RuntimeException('الحجز ده ملغي أو خلص ومينفعش يتلغى بسياسة'); }
                $p = $this->computeCancellation($ownerId, $b);
                $refund = intdiv($p['paid_minor'] * $p['refund_percent'], 100);
                $this->db->exec(
                    'INSERT INTO booking_cancellations (booking_id, user_id, currency, days_before, refund_percent, paid_minor, refund_minor, refund_status, reason, created_by)
                     VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)',
                    [$bookingId, $ownerId, $p['currency'], $p['days_before'], $p['refund_percent'], $p['paid_minor'], $refund, $refund > 0 ? 'pending' : 'none', $reason, $actorId]
                );
                $engine->cancelBooking($ownerId, $bookingId, $reason !== '' ? $reason : 'إلغاء بسياسة الإلغاء');
                return false;
            });
        } catch (Throwable $e) {
            return ['ok' => false, 'error' => $e->getMessage()];
        }
        $this->executeRefund($ownerId, $actorId, $bookingId, $refundReceipt);
        $row = $this->db->query('SELECT * FROM booking_cancellations WHERE booking_id = ? LIMIT 1', [$bookingId])[0] ?? null;
        if ($row && !$already) { $this->notifyCancellation($ownerId, $bookingId, $row); }
        return ['ok' => true, 'already' => $already, 'cancellation' => $row];
    }

    /** ينفّذ أجزاء الاسترداد اللي لسه ما اتنفّذتش؛ كل جزء محروس بحدث unique فمفيش استرداد مزدوج */
    private function executeRefund(int $ownerId, int $actorId, int $bookingId, string $receipt): void
    {
        $c = $this->db->query('SELECT * FROM booking_cancellations WHERE booking_id = ? LIMIT 1', [$bookingId])[0] ?? null;
        if (!$c || (int) $c['refund_minor'] <= 0 || in_array($c['refund_status'], ['refunded', 'manual_recorded'], true)) { return; }
        $cur = (string) $c['currency'];
        $reasonTxt = 'سياسة الإلغاء - ' . ($this->booking($ownerId, $bookingId)['booking_reference'] ?? '');

        // الأجزاء المحجوزة قبل كده بتتحسب؛ الجديدة بتتوزّع على الباقي
        $doneMinor = (int) ($this->db->query("SELECT COALESCE(SUM(amount_minor),0) s FROM booking_money_events WHERE booking_id = ? AND event_key LIKE 'refund:tx%' AND status IN ('done','processing','manual','failed')", [$bookingId])[0]['s'] ?? 0);
        $needMinor = (int) $c['refund_minor'] - $doneMinor;
        $legs = $this->legs($bookingId, $cur, max(0, $needMinor));

        // أجزاء فشلت قبل كده تتعاد (claim بالتحويل failed → claimed)
        foreach ($this->db->query("SELECT event_key, amount_minor FROM booking_money_events WHERE booking_id = ? AND event_key LIKE 'refund:tx%' AND status = 'failed'", [$bookingId]) as $f) {
            $txId = (int) substr($f['event_key'], 9);
            $legs[] = ['transaction_id' => $txId, 'gateway' => '', 'amount_minor' => (int) $f['amount_minor'], 'retry' => true];
        }
        foreach ($legs as $leg) {
            $key = 'refund:tx' . $leg['transaction_id'];
            if (!empty($leg['retry'])) {
                if ((int) $this->db->query("UPDATE booking_money_events SET status = 'claimed' WHERE booking_id = ? AND event_key = ? AND status = 'failed'", [$bookingId, $key]) < 1) { continue; }
            } elseif (!$this->claim($bookingId, $key, $leg['amount_minor'])) {
                continue;
            }
            $tx = $this->db->query('SELECT id, gateway FROM payment_transactions WHERE id = ? AND booking_id = ? LIMIT 1', [$leg['transaction_id'], $bookingId])[0] ?? null;
            if (!$tx) { $this->finishEvent($bookingId, $key, 'failed', 'tx missing'); continue; }
            $amount = self::fromMinor($leg['amount_minor'], $cur);
            if ($tx['gateway'] === 'manual') {
                if ($receipt !== '') {
                    $r = $this->refundService()->recordManualRefund((int) $tx['id'], $amount, $reasonTxt, $actorId, $receipt);
                    $this->finishEvent($bookingId, $key, !empty($r['success']) ? 'done' : 'failed', (string) ($r['error'] ?? ''));
                } else {
                    $this->finishEvent($bookingId, $key, 'manual', 'ارجع المبلغ للعميل بنفسك (كاش/تحويل) وسجّل رقم الإيصال');
                }
                continue;
            }
            $r = $this->refundService()->createRefund((int) $tx['id'], $amount, $reasonTxt, $actorId);
            if (!empty($r['success'])) {
                $this->finishEvent($bookingId, $key, 'done', 'refund ' . (int) ($r['refund']['id'] ?? 0));
            } elseif (!empty($r['pending'])) {
                $this->finishEvent($bookingId, $key, 'processing', (string) ($r['error'] ?? 'عند البوابة'));
            } else {
                // البوابة مش مفعّلة أو رفضت: استرداد يدوي مسجّل
                $this->finishEvent($bookingId, $key, 'manual', (string) ($r['error'] ?? 'تعذر الاسترداد من البوابة'));
            }
        }

        $ev = $this->db->query("SELECT status, SUM(amount_minor) s FROM booking_money_events WHERE booking_id = ? AND event_key LIKE 'refund:tx%' GROUP BY status", [$bookingId]);
        $by = [];
        foreach ($ev as $e) { $by[$e['status']] = (int) $e['s']; }
        $done = $by['done'] ?? 0;
        $status = 'pending';
        if ($done >= (int) $c['refund_minor']) { $status = 'refunded'; }
        elseif (!empty($by['manual']) || !empty($by['failed']) || ($done + ($by['processing'] ?? 0) < (int) $c['refund_minor'])) { $status = 'manual_pending'; }
        elseif (!empty($by['processing'])) { $status = 'processing'; }
        $this->db->exec('UPDATE booking_cancellations SET refunded_minor = ?, refund_status = ? WHERE booking_id = ?', [$done, $status, $bookingId]);
    }

    /** الشركة رجّعت الفلوس بنفسها: بنسجّل الإيصال (idempotent بنفس الإيصال) */
    public function recordManualRefund(int $ownerId, int $actorId, int $bookingId, string $receipt): array
    {
        if (!$this->ready()) { return ['ok' => false, 'error' => self::NOT_READY]; }
        $receipt = mb_substr(trim($receipt), 0, 150);
        if ($receipt === '') { return ['ok' => false, 'error' => 'اكتب رقم الإيصال أو مرجع التحويل'];  }
        try {
            return $this->db->transaction(function () use ($ownerId, $actorId, $bookingId, $receipt) {
                if (!$this->booking($ownerId, $bookingId, true)) { return ['ok' => false, 'error' => 'الحجز غير موجود']; }
                $c = $this->db->query('SELECT * FROM booking_cancellations WHERE booking_id = ? FOR UPDATE', [$bookingId])[0] ?? null;
                if (!$c) { return ['ok' => false, 'error' => 'الحجز ده ما اتلغاش بسياسة إلغاء']; }
                if ($c['refund_status'] === 'manual_recorded') {
                    return $c['manual_receipt'] === $receipt ? ['ok' => true, 'already' => true, 'cancellation' => $c] : ['ok' => false, 'error' => 'الاسترداد اتسجل قبل كده بإيصال تاني'];
                }
                if ($c['refund_status'] !== 'manual_pending') { return ['ok' => false, 'error' => 'مفيش استرداد يدوي مستني على الحجز ده']; }
                $remaining = (int) $c['refund_minor'] - (int) $c['refunded_minor'];
                $this->db->exec(
                    "UPDATE booking_cancellations SET refund_status = 'manual_recorded', manual_receipt = ?, refunded_minor = refund_minor WHERE booking_id = ?",
                    [$receipt, $bookingId]
                );
                $pendingLegs = $this->db->query("SELECT e.event_key, e.amount_minor, t.id AS tx_id, t.gateway, t.currency FROM booking_money_events e JOIN payment_transactions t ON t.id = CAST(SUBSTRING(e.event_key, 10) AS UNSIGNED) WHERE e.booking_id = ? AND e.event_key LIKE 'refund:tx%' AND e.status IN ('manual','failed')", [$bookingId]);
                foreach ($pendingLegs as $leg) {
                    if ($leg['gateway'] !== 'manual') { continue; }
                    $r = $this->refundService()->recordManualRefund((int) $leg['tx_id'], self::fromMinor((int) $leg['amount_minor'], (string) $leg['currency']), 'سياسة الإلغاء', $actorId, $receipt);
                    if (empty($r['success'])) { throw new RuntimeException((string) ($r['error'] ?? 'تعذر تسجيل الاسترداد')); }
                }
                $this->db->exec("UPDATE booking_money_events SET status = 'done', detail = ? WHERE booking_id = ? AND event_key LIKE 'refund:tx%' AND status IN ('manual','failed')", ['manual receipt ' . $receipt, $bookingId]);
                if (class_exists('ActivityLog')) {
                    ActivityLog::record('bookings', 'booking.refund_manual_recorded', ['user_id' => $actorId, 'subject_type' => 'bookings', 'subject_id' => $bookingId, 'meta' => ['receipt' => $receipt, 'remaining_minor' => $remaining]]);
                }
                $c['refund_status'] = 'manual_recorded';
                return ['ok' => true, 'already' => false, 'cancellation' => $c];
            });
        } catch (Throwable $e) {
            return ['ok' => false, 'error' => $e->getMessage()];
        }
    }

    // ------------------------------------------------------------------ messages

    public function languageFor(array $b): string
    {
        if (preg_match('/\p{Arabic}/u', (string) ($b['customer_name'] ?? ''))) { return 'ar'; }
        try {
            if (!empty($b['website_id']) && class_exists('ContentLanguageService') && strtolower(substr((string) ContentLanguageService::forWebsite((int) $b['website_id']), 0, 2)) === 'ar') { return 'ar'; }
        } catch (Throwable $e) {}
        return 'en';
    }

    private function send(int $ownerId, array $b, string $subject, string $text): array
    {
        if ($this->sender) { return ($this->sender)($ownerId, $b, $subject, $text); }
        return (new TripReminderService($this->db))->deliver($ownerId, 'email', null, $b['customer_email'] ?? null, $text, $subject, $b);
    }

    /** يبعت رسالة للعميل مرة واحدة لكل $eventKey. لو مفيش إيميل، الشركة بتتنبّه بالنص عشان تبعته واتساب */
    private function notifyCustomer(int $ownerId, array $b, string $eventKey, string $type, array $ctx): void
    {
        if (!$this->claim((int) $b['id'], $eventKey)) { return; }
        $lang = $this->languageFor($b);
        $m = BookingMoneyMessages::customer($type, $ctx + ['name' => $b['customer_name'], 'reference' => $b['booking_reference'], 'trip' => $b['product_name'] ?? '', 'date' => $b['start_date']], $lang);
        $r = ['ok' => false, 'channel' => null, 'error' => 'no email'];
        try { $r = $this->send($ownerId, $b, $m['subject'], $m['text']); } catch (Throwable $e) { $r = ['ok' => false, 'error' => $e->getMessage()]; }
        $this->finishEvent((int) $b['id'], $eventKey, !empty($r['ok']) ? 'sent' : (!empty($r['uncertain']) ? 'uncertain' : 'not_sent'), (string) ($r['channel'] ?? '') . ' ' . (string) ($r['error'] ?? ''));
        if (empty($r['ok']) && class_exists('Notification')) {
            Notification::notify($ownerId, 'booking_money_manual_message', BookingMoneyMessages::operator('manual_send_title', [], 'ar'),
                BookingMoneyMessages::operator('manual_send_body', ['reference' => $b['booking_reference'], 'name' => $b['customer_name'], 'text' => $m['text']], 'ar'), '/bookings');
        }
    }

    private function notifyCancellation(int $ownerId, int $bookingId, array $c): void
    {
        $b = $this->booking($ownerId, $bookingId);
        if (!$b) { return; }
        $cur = (string) $c['currency'];
        $this->notifyCustomer($ownerId, $b, 'cancel_notice', 'cancelled', [
            'refund' => self::formatMinor((int) $c['refund_minor'], $cur), 'refund_minor' => (int) $c['refund_minor'],
            'percent' => (int) $c['refund_percent'], 'paid' => self::formatMinor((int) $c['paid_minor'], $cur),
            'manual' => in_array($c['refund_status'], ['manual_pending'], true),
        ]);
        if (class_exists('Notification') && $c['refund_status'] === 'manual_pending') {
            Notification::notify($ownerId, 'booking_refund_manual', BookingMoneyMessages::operator('refund_manual_title', [], 'ar'),
                BookingMoneyMessages::operator('refund_manual_body', ['reference' => $b['booking_reference'], 'amount' => self::formatMinor((int) $c['refund_minor'] - (int) $c['refunded_minor'], $cur)], 'ar'), '/bookings');
        }
    }

    // ------------------------------------------------------------------ payment hook + reminders

    /** بيتنادى بعد تسجيل دفعة أونلاين على الحجز. idempotent على مستوى المعاملة. */
    public static function onPaymentRecorded(int $txId): void
    {
        $svc = new self();
        if (!$svc->ready()) { return; }
        $tx = $svc->db->query("SELECT id, booking_id, amount, currency FROM payment_transactions WHERE id = ? AND status IN ('succeeded','partially_refunded','refunded') LIMIT 1", [$txId])[0] ?? null;
        if (!$tx || empty($tx['booking_id'])) { return; }
        $b = $svc->db->query('SELECT b.*, p.name AS product_name, p.website_id FROM bookings b LEFT JOIN crm_products p ON p.id = b.product_id WHERE b.id = ? LIMIT 1', [(int) $tx['booking_id']])[0] ?? null;
        if (!$b || !in_array($b['status'], ['pending', 'confirmed'], true)) { return; }
        $cur = (string) $b['currency'];
        $total = self::toMinor($b['total_amount'], $cur);
        $paid = self::toMinor($b['amount_paid'], $cur);
        $full = $paid >= $total;
        $due = $full ? null : $svc->ensurePlan($b);
        $ticket = null;
        if ($b['status'] === 'confirmed') {
            try {
                $t = (new TicketService($svc->db))->issue((int) $b['user_id'], (int) $b['id']);
                $ticket = TicketService::signedUrl((string) basename((string) $t['url']));
            } catch (Throwable $e) {}
        }
        $svc->notifyCustomer((int) $b['user_id'], $b, 'paid_notice:tx' . $txId, $full ? 'paid_in_full' : 'deposit_received', [
            'paid_now' => self::formatMinor(self::toMinor($tx['amount'], $cur), $cur),
            'remaining' => self::formatMinor(max(0, $total - $paid), $cur), 'due' => $due, 'ticket_url' => $ticket,
        ]);
    }

    /**
     * Cron: تذكير الباقي. مراحل: d3 (قبل الاستحقاق بـ 1..3 أيام)، d0 (يوم الاستحقاق)، overdue (فات الموعد والرحلة لسه). مرة لكل مرحلة.
     * @return array{checked:int,sent:int,skipped:int}
     */
    public function runBalanceReminders(?DateTimeImmutable $now = null): array
    {
        $out = ['checked' => 0, 'sent' => 0, 'skipped' => 0];
        if (!$this->ready()) { return $out; }
        $rows = $this->db->query(
            "SELECT p.booking_id, p.user_id, p.balance_due_date FROM booking_money_plans p JOIN bookings b ON b.id = p.booking_id
              WHERE b.status IN ('pending','confirmed') AND p.balance_due_date IS NOT NULL AND b.start_date >= (CURDATE() - INTERVAL 1 DAY)
                AND p.balance_due_date <= (CURDATE() + INTERVAL 4 DAY) AND b.amount_paid < b.total_amount LIMIT 500"
        );
        foreach ($rows as $row) {
            $owner = (int) $row['user_id'];
            $b = $this->booking($owner, (int) $row['booking_id']);
            if (!$b) { continue; }
            $out['checked']++;
            $today = $now ?: $this->today($owner);
            $due = new DateTimeImmutable((string) $row['balance_due_date'], $today->getTimezone());
            $days = (int) $today->setTime(0, 0)->diff($due)->format('%r%a');
            if ($days > 3) { $out['skipped']++; continue; }
            $stage = $days >= 1 ? 'd3' : ($days === 0 ? 'd0' : 'overdue');
            $cur = (string) $b['currency'];
            $remaining = max(0, self::toMinor($b['total_amount'], $cur) - self::toMinor($b['amount_paid'], $cur));
            if ($remaining <= 0 || $this->daysBefore($owner, $b, $today) < 0) { $out['skipped']++; continue; }
            $key = 'balance_reminder:' . $stage;
            if (!$this->claim((int) $b['id'], $key, $remaining)) { $out['skipped']++; continue; }
            $link = null;
            try {
                $r = $this->db->transaction(function () use ($b) { return $this->linkFor($b, 0, self::toMinor($b['total_amount'], (string) $b['currency']) - self::toMinor($b['amount_paid'], (string) $b['currency']), 'balance', 0); });
                $link = !empty($r['ok']) ? $r['link']['url'] : null;
            } catch (Throwable $e) {
            }
            $lang = $this->languageFor($b);
            $m = BookingMoneyMessages::customer('balance_reminder', [
                'name' => $b['customer_name'], 'reference' => $b['booking_reference'], 'trip' => $b['product_name'] ?? '', 'date' => $b['start_date'],
                'remaining' => self::formatMinor($remaining, $cur), 'due' => $row['balance_due_date'], 'days' => $days, 'pay_url' => $link,
            ], $lang);
            $res = ['ok' => false, 'error' => 'no email'];
            try { $res = $this->send($owner, $b, $m['subject'], $m['text']); } catch (Throwable $e) { $res = ['ok' => false, 'error' => $e->getMessage()]; }
            $this->finishEvent((int) $b['id'], $key, !empty($res['ok']) ? 'sent' : (!empty($res['uncertain']) ? 'uncertain' : 'not_sent'), (string) ($res['error'] ?? ''));
            if (!empty($res['ok'])) { $out['sent']++; }
            elseif (class_exists('Notification')) {
                Notification::notify($owner, 'booking_balance_due', BookingMoneyMessages::operator('balance_due_title', [], 'ar'),
                    BookingMoneyMessages::operator('balance_due_body', ['reference' => $b['booking_reference'], 'name' => $b['customer_name'], 'amount' => self::formatMinor($remaining, $cur), 'text' => $m['text']], 'ar'), '/bookings');
            }
        }
        return $out;
    }
}
