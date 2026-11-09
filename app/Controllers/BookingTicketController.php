<?php

/**
 * Tourfecto - صفحة تأكيد الحجز المطبوعة + تذكرة QR للتحقق عند الباب
 *
 *   GET  /ticket/{token}            عام: تأكيد الحجز (طباعة) + حالة التذكرة valid / used / invalid.
 *                                   لو الزائر مسجل دخول وهو صاحب الحجز: بيانات الدفع + زرار تسجيل الحضور
 *   POST /ticket/{token}/check-in   صاحب الحجز بس (CSRF): تسجيل الحضور، idempotent (الاستخدام التاني بيرجّع used)
 * التوكن 128 bit عشوائي + توقيع HMAC (?s=) في الـ QR. توكن غلط = 404 من غير تسريب أي بيانات.
 */
class BookingTicketController extends Controller
{
    private function ownerOfViewer(): int
    {
        if (!$this->isAuthenticated()) { return 0; }
        $id = (int) ($this->getUser()['id'] ?? 0);
        if ($id <= 0) { return 0; }
        try {
            $o = (int) ($this->db->query('SELECT owner_user_id FROM users WHERE id = ? LIMIT 1', [$id])[0]['owner_user_id'] ?? 0);
            return $o > 0 ? $o : $id;
        } catch (Throwable $e) { return 0; }
    }

    private function load(string $token): ?array
    {
        if (!preg_match('/^[a-f0-9]{32}$/D', $token)) { return null; }
        return $this->db->query(
            'SELECT b.*, p.name AS product_name, p.website_id, u.company_name FROM bookings b JOIN crm_products p ON p.id = b.product_id AND p.user_id = b.user_id LEFT JOIN users u ON u.id = b.user_id WHERE b.ticket_token = ? LIMIT 1',
            [$token]
        )[0] ?? null;
    }

    /** @return 'valid'|'used'|'invalid' */
    public static function ticketState(array $b, bool $signatureOk): string
    {
        if (!$signatureOk) { return 'invalid'; }
        if (!in_array($b['status'], ['confirmed', 'completed'], true)) { return 'invalid'; }
        return !empty($b['checked_in_at']) ? 'used' : 'valid';
    }

    private function lang(array $b): string
    {
        $q = strtolower(substr((string) ($_GET['lang'] ?? ''), 0, 2));
        if (in_array($q, ['ar', 'en'], true)) { return $q; }
        return (new BookingMoneyService($this->db))->languageFor($b);
    }

    public function show(array $params = []): array
    {
        $token = (string) ($params['token'] ?? '');
        header('Content-Type: text/html; charset=utf-8');
        header('Cache-Control: no-store, private');
        header('Referrer-Policy: no-referrer');
        header('X-Robots-Tag: noindex, nofollow');
        $b = $this->load($token);
        if (!$b) { http_response_code(404); echo '<!doctype html><meta charset="utf-8"><h1>Ticket unavailable</h1>'; exit; }
        $sig = (string) ($_GET['s'] ?? '');
        $signed = $sig !== '';
        $sigOk = !$signed || TicketService::verifySignature($token, $sig);
        $state = self::ticketState($b, $sigOk);
        $operator = $this->ownerOfViewer() === (int) $b['user_id'];
        echo self::render($b, $state, $signed, $sigOk, $operator, $this->lang($b), $operator ? Csrf::token() : '', $sig);
        exit;
    }

    public function checkIn(array $params = []): array
    {
        if (!$this->isAuthenticated()) { return $this->error('سجّل دخول بحساب الشركة الأول', 401); }
        if ($csrf = $this->verifyCsrf()) { return $csrf; }
        $b = $this->load((string) ($params['token'] ?? ''));
        // نفس الرد للتوكن الغلط وللحجز بتاع شركة تانية: ما نكشفش وجوده
        if (!$b || $this->ownerOfViewer() !== (int) $b['user_id']) { return $this->error('التذكرة غير موجودة', 404); }
        $sig = (string) $this->get('s', '');
        if ($sig !== '' && !TicketService::verifySignature((string) $params['token'], $sig)) { return $this->error('توقيع التذكرة غير صالح', 422); }
        try {
            $r = (new TicketService($this->db))->checkIn((int) $b['user_id'], (int) $b['id']);
        } catch (Throwable $e) {
            return $this->error('التذكرة مش صالحة للاستخدام (الحجز ملغي أو لسه مش مؤكد)', 422);
        }
        return $this->success($r, !empty($r['already_checked_in']) ? 'التذكرة اتستخدمت قبل كده' : 'تم تسجيل الحضور ✓');
    }

    /** HTML نقي (بدون DB) عشان يتختبر */
    public static function render(array $b, string $state, bool $signed, bool $sigOk, bool $operator, string $lang, string $csrf, string $sig = ''): string
    {
        $ar = $lang === 'ar';
        $e = fn ($v) => htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8');
        $T = $ar
            ? ['title' => 'تأكيد الحجز', 'valid' => 'تذكرة صالحة', 'used' => 'اتستخدمت (تم تسجيل الحضور)', 'invalid' => 'تذكرة غير صالحة', 'ref' => 'رقم الحجز', 'date' => 'التاريخ', 'people' => 'عدد الأفراد',
               'total' => 'الإجمالي', 'paid' => 'المدفوع', 'st_unpaid' => 'غير مدفوع', 'st_partially_paid' => 'مدفوع جزئيًا', 'st_paid' => 'مدفوع بالكامل', 'print' => 'طباعة', 'checkin' => 'تسجيل الحضور',
               'warnbal' => 'تنبيه: في مبلغ متبقي لازم يتحصّل', 'unsigned' => 'الرابط من غير توقيع - اتأكد من الحجز يدويًا', 'badsig' => 'التوقيع غير صحيح - ممكن تكون التذكرة مزورة', 'dir' => 'rtl']
            : ['title' => 'Booking confirmation', 'valid' => 'Valid ticket', 'used' => 'Already used (checked in)', 'invalid' => 'Invalid ticket', 'ref' => 'Booking', 'date' => 'Date', 'people' => 'Travelers',
               'total' => 'Total', 'paid' => 'Paid', 'st_unpaid' => 'Unpaid', 'st_partially_paid' => 'Partially paid', 'st_paid' => 'Paid in full', 'print' => 'Print', 'checkin' => 'Check in',
               'warnbal' => 'Warning: a balance is still due and must be collected', 'unsigned' => 'Link has no signature - verify the booking manually', 'badsig' => 'Signature mismatch - this ticket may be forged', 'dir' => 'ltr'];
        $cur = (string) $b['currency'];
        $total = BookingMoneyService::toMinor($b['total_amount'], $cur);
        $paid = BookingMoneyService::toMinor($b['amount_paid'] ?? 0, $cur);
        $ps = BookingMoneyService::paymentStatus($total, $paid);
        $color = $state === 'valid' ? '#0a7d33' : ($state === 'used' ? '#b45309' : '#b91c1c');
        $h = '<!doctype html><html lang="' . $e($lang) . '" dir="' . $T['dir'] . '"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><meta name="robots" content="noindex,nofollow"><title>' . $e($T['title']) . ' ' . $e($b['booking_reference']) . '</title>'
            . '<style>body{font-family:system-ui,Tahoma,Arial,sans-serif;background:#f3f6fa;margin:0;padding:20px}main{max-width:560px;margin:auto;background:#fff;padding:24px;border-radius:16px}.badge{display:inline-block;padding:6px 14px;border-radius:999px;color:#fff;font-weight:700}.row{display:flex;justify-content:space-between;gap:12px;border-bottom:1px solid #e5e7eb;padding:8px 0}.warn{background:#fef3c7;border:1px solid #f59e0b;padding:10px;border-radius:8px;margin:10px 0}.qr{text-align:center;margin:16px 0}button{padding:10px 18px;border-radius:8px;border:0;background:#111827;color:#fff;cursor:pointer;margin:4px}@media print{body{background:#fff;padding:0}button,.noprint{display:none}}</style></head><body><main>'
            . '<h1>' . $e($b['company_name'] ?: 'Tourfecto') . '</h1><h2>' . $e($T['title']) . '</h2>'
            . '<p><span class="badge" style="background:' . $color . '">' . $e($T[$state]) . '</span></p>';
        if ($signed && !$sigOk) { $h .= '<div class="warn">' . $e($T['badsig']) . '</div>'; }
        if ($sigOk && $state !== 'invalid') {
            $h .= '<div class="row"><b>' . $e($T['ref']) . '</b><span dir="ltr">' . $e($b['booking_reference']) . '</span></div>'
                . '<div class="row"><b>' . $e($b['product_name']) . '</b></div>'
                . '<div class="row"><b>' . $e($T['date']) . '</b><span dir="ltr">' . $e(trim($b['start_date'] . ' ' . ($b['start_time'] ?? ''))) . '</span></div>'
                . '<div class="row"><b>' . $e($T['people']) . '</b><span>' . ((int) $b['adults_count'] + (int) $b['children_count']) . '</span></div>'
                . '<div class="row"><b>' . $e($b['customer_name']) . '</b></div>';
            if ($operator) {
                $h .= '<div class="row"><b>' . $e($T['total']) . '</b><span dir="ltr">' . $e(BookingMoneyService::formatMinor($total, $cur)) . '</span></div>'
                    . '<div class="row"><b>' . $e($T['paid']) . '</b><span dir="ltr">' . $e(BookingMoneyService::formatMinor($paid, $cur)) . ' · ' . $e($T['st_' . $ps]) . '</span></div>';
                if ($ps !== 'paid') {
                    $h .= '<div class="warn">' . $e($T['warnbal']) . ': <b dir="ltr">' . $e(BookingMoneyService::formatMinor(max(0, $total - $paid), $cur)) . '</b></div>';
                }
                if (!$signed) { $h .= '<div class="warn">' . $e($T['unsigned']) . '</div>'; }
            }
            $token = (string) $b['ticket_token'];
            try { $h .= '<div class="qr">' . QrCodeService::svg(TicketService::signedUrl($token)) . '</div>'; } catch (Throwable $ignored) {}
            if ($operator && $state === 'valid') {
                $h .= '<div class="noprint"><button id="ci" data-t="' . $e($token) . '" data-c="' . $e($csrf) . '" data-s="' . $e($sig) . '">' . $e($T['checkin']) . '</button><div id="ci-msg" role="status"></div></div>'
                    . '<script>document.getElementById("ci").addEventListener("click",async function(){var b=this;b.disabled=true;try{var r=await fetch("/ticket/"+b.dataset.t+"/check-in",{method:"POST",headers:{"Content-Type":"application/json","X-CSRF-Token":b.dataset.c},body:JSON.stringify({s:b.dataset.s})});var j=await r.json();document.getElementById("ci-msg").textContent=j.message||j.error||"";if(r.ok){setTimeout(function(){location.reload()},900)}else{b.disabled=false}}catch(e){b.disabled=false;document.getElementById("ci-msg").textContent="network error"}});</script>';
            }
        }
        $h .= '<div class="noprint"><button onclick="window.print()">' . $e($T['print']) . '</button></div></main></body></html>';
        return $h;
    }
}
