<?php

/**
 * Tourfecto - API مسار فلوس الحجز (عربون / باقي / سياسة إلغاء / استرداد)
 *
 *   GET  /api/bookings/{id}/money                  ملخص (حالة الدفع partially_paid ..., ميعاد الباقي, معاينة الإلغاء)
 *   POST /api/bookings/{id}/money/deposit-link     لينك العربون حسب نسبة الرحلة (بيرجّع نفس اللينك لو لسه شغّال)
 *   POST /api/bookings/{id}/money/balance-link     لينك الباقي {due_date?}
 *   POST /api/bookings/{id}/money/cancel           إلغاء بسياسة الإلغاء {reason, refund_receipt?}
 *   POST /api/bookings/{id}/money/refund-manual    تسجيل استرداد يدوي {receipt}
 *   GET|POST /api/booking-money/products/{id}/settings   نسبة العربون + أيام الباقي + شرايح الإلغاء
 * كل الطلبات المغيّرة: تسجيل دخول + صلاحية تعديل (مش مشاهدة) + CSRF + فلترة بصاحب الحساب.
 */
class BookingMoneyController extends Controller
{
    private function ownerId(): int
    {
        $id = (int) ($this->getUser()['id'] ?? 0);
        if ($id <= 0) { return 0; }
        try {
            $o = (int) ($this->db->query('SELECT owner_user_id FROM users WHERE id = ? LIMIT 1', [$id])[0]['owner_user_id'] ?? 0);
            return $o > 0 ? $o : $id;
        } catch (Throwable $e) {
            return $id;
        }
    }

    /** null لو مسموح له يعدّل؛ غير كده رد الخطأ */
    private function writeGuard(): ?array
    {
        if (!$this->isAuthenticated()) { return $this->error('غير مسجل دخول', 401); }
        if ($csrf = $this->verifyCsrf()) { return $csrf; }
        $id = (int) ($this->getUser()['id'] ?? 0);
        try {
            $r = $this->db->query('SELECT owner_user_id, workspace_role FROM users WHERE id = ? LIMIT 1', [$id]);
            if (!$r || ((int) $r[0]['owner_user_id'] > 0 && !in_array(($r[0]['workspace_role'] ?? ''), ['admin', 'manager', 'sales', 'support'], true))) {
                return $this->error('صلاحيتك مشاهدة بس - اطلب من صاحب الحساب يغيّر دورك', 403);
            }
        } catch (Throwable $e) {
            return $this->error('تعذر التحقق من الصلاحية؛ حاول لاحقًا', 503);
        }
        return $this->rateLimitGuard('user', 'booking_money_write', 40, 600);
    }

    public function show(array $params = []): array
    {
        if (!$this->isAuthenticated()) { return $this->error('غير مسجل دخول', 401); }
        $svc = new BookingMoneyService();
        $id = (int) ($params['id'] ?? 0);
        $s = $svc->summary($this->ownerId(), $id);
        if (!$s) { return $this->error('الحجز غير موجود', 404); }
        $s['cancellation_preview'] = $svc->previewCancellation($this->ownerId(), $id)['plan'] ?? null;
        return $this->success($s);
    }

    public function depositLink(array $params = []): array
    {
        if ($g = $this->writeGuard()) { return $g; }
        $r = (new BookingMoneyService())->createDepositLink($this->ownerId(), (int) $this->user['id'], (int) ($params['id'] ?? 0));
        return $r['ok'] ? $this->success(['link' => $r['link'], 'reused' => !empty($r['reused'])], 'جاهز لينك العربون', 201) : $this->error($r['error'], 422, !empty($r['needs_stripe']) ? ['needs_stripe' => true] : []);
    }

    public function balanceLink(array $params = []): array
    {
        if ($g = $this->writeGuard()) { return $g; }
        $due = $this->get('due_date', null);
        $r = (new BookingMoneyService())->createBalanceLink($this->ownerId(), (int) $this->user['id'], (int) ($params['id'] ?? 0), is_string($due) ? $due : null);
        return $r['ok'] ? $this->success(['link' => $r['link'], 'reused' => !empty($r['reused']), 'balance_due_date' => $r['balance_due_date'] ?? null], 'جاهز لينك الباقي', 201) : $this->error($r['error'], 422, !empty($r['needs_stripe']) ? ['needs_stripe' => true] : []);
    }

    public function cancel(array $params = []): array
    {
        if ($g = $this->writeGuard()) { return $g; }
        $r = (new BookingMoneyService())->cancel($this->ownerId(), (int) $this->user['id'], (int) ($params['id'] ?? 0), (string) $this->get('reason', ''), (string) $this->get('refund_receipt', ''));
        if (!$r['ok']) { return $this->error($r['error'], 422); }
        return $this->success(['already' => !empty($r['already']), 'cancellation' => $r['cancellation']], !empty($r['already']) ? 'الحجز كان اتلغى قبل كده' : 'تم إلغاء الحجز وتطبيق سياسة الإلغاء');
    }

    public function refundManual(array $params = []): array
    {
        if ($g = $this->writeGuard()) { return $g; }
        $r = (new BookingMoneyService())->recordManualRefund($this->ownerId(), (int) $this->user['id'], (int) ($params['id'] ?? 0), (string) $this->get('receipt', ''));
        return $r['ok'] ? $this->success(['already' => !empty($r['already'])], 'اتسجّل الاسترداد') : $this->error($r['error'], 422);
    }

    public function settings(array $params = []): array
    {
        if (!$this->isAuthenticated()) { return $this->error('غير مسجل دخول', 401); }
        $pid = (int) ($params['id'] ?? 0);
        if (!$this->db->query('SELECT id FROM crm_products WHERE id = ? AND user_id = ? LIMIT 1', [$pid, $this->ownerId()])) { return $this->error('الرحلة غير موجودة', 404); }
        return $this->success((new BookingMoneyService())->settings($this->ownerId(), $pid));
    }

    public function saveSettings(array $params = []): array
    {
        if ($g = $this->writeGuard()) { return $g; }
        $r = (new BookingMoneyService())->saveSettings($this->ownerId(), (int) ($params['id'] ?? 0), [
            'deposit_percent' => $this->get('deposit_percent', 0), 'balance_due_days' => $this->get('balance_due_days', 7), 'tiers' => $this->get('tiers', []),
        ]);
        return $r['ok'] ? $this->success($r['settings'], 'اتحفظت إعدادات العربون والإلغاء') : $this->error($r['error'], 422);
    }
}
