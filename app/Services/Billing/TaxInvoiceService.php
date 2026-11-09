<?php

/**
 * Tax invoice document: sequential number (invoices.invoice_number, see InvoiceNumberer), company details from
 * admin settings, VAT line from tax_rules (default: none), printable HTML (Save as PDF from the browser),
 * and the "invoice paid" email. All amounts are integer cents; VAT is included in the price already charged.
 */
final class TaxInvoiceService
{
    public const COMPANY_KEYS = ['company_name', 'company_address', 'company_tax_id', 'company_email', 'company_phone'];

    public static function companyDetails(?Database $db = null): array
    {
        $db = $db ?: Database::getInstance();
        $out = array_fill_keys(self::COMPANY_KEYS, '');
        try {
            $rows = $db->query('SELECT setting_key, setting_value FROM wallet_payment_settings WHERE setting_key LIKE ?', ['company\\_%']);
            foreach ($rows as $r) {
                if (array_key_exists($r['setting_key'], $out)) {
                    $out[$r['setting_key']] = (string) $r['setting_value'];
                }
            }
        } catch (Throwable $e) {
            // settings table unavailable: fall through to defaults
        }
        if ($out['company_name'] === '') {
            $out['company_name'] = defined('APP_NAME') ? (string) APP_NAME : 'Tourfecto';
        }
        return $out;
    }

    /** @return array<string,mixed> document model, amounts in cents */
    public static function document(array $inv, ?array $buyerProfile = null): array
    {
        $gross = BillingMoney::toCents($inv['amount'] ?? 0);
        $taxType = trim((string) ($inv['tax_type'] ?? ''));
        $tax = $taxType !== '' ? max(0, min($gross, BillingMoney::toCents($inv['tax_amount'] ?? 0))) : 0;
        $net = $gross - $tax;
        $rate = ($tax > 0 && $net > 0) ? round($tax / $net * 100, 2) : 0.0;

        $items = [];
        if (!empty($inv['items'])) {
            $d = is_string($inv['items']) ? json_decode($inv['items'], true) : $inv['items'];
            if (is_array($d)) {
                $items = $d;
            }
        }
        if (!$items) {
            $items = [['description' => trim((string) ($inv['plan_name'] ?? '') . ' - ' . (($inv['plan_type'] ?? '') === 'yearly' ? 'سنوي' : 'شهري')), 'amount' => $inv['amount'] ?? 0]];
        }
        return [
            'number' => (string) ($inv['invoice_number'] ?? ''),
            'status' => (string) ($inv['status'] ?? ''),
            'currency' => (string) ($inv['currency'] ?? 'USD'),
            'issued' => !empty($inv['created_at']) ? date('Y-m-d', strtotime((string) $inv['created_at'])) : '',
            'paid_at' => !empty($inv['paid_at']) ? date('Y-m-d', strtotime((string) $inv['paid_at'])) : '',
            'items' => $items,
            'net_cents' => $net, 'tax_cents' => $tax, 'gross_cents' => $gross,
            'tax_type' => $taxType, 'tax_rate' => $rate,
            'tax_country' => (string) ($inv['tax_country'] ?? ''),
            'buyer' => $buyerProfile ?? [],
        ];
    }

    private static function e($v): string
    {
        return htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8');
    }

    public static function renderHtml(array $doc, array $company): string
    {
        $cur = self::e($doc['currency']);
        $rows = '';
        foreach ($doc['items'] as $it) {
            $rows .= '<tr><td>' . self::e($it['description'] ?? '-') . '</td><td class="n">' . self::e(BillingMoney::format(BillingMoney::toCents($it['amount'] ?? 0))) . ' ' . $cur . '</td></tr>';
        }
        $vatRow = '';
        if ($doc['tax_cents'] > 0) {
            $vatRow = '<tr><td>' . self::e($doc['tax_type']) . ' (' . self::e(rtrim(rtrim(number_format($doc['tax_rate'], 2, '.', ''), '0'), '.')) . '%)</td><td class="n">' . self::e(BillingMoney::format($doc['tax_cents'])) . ' ' . $cur . '</td></tr>';
        }
        $b = $doc['buyer'];
        $buyer = '';
        foreach (['legal_name' => 'الاسم', 'tax_id' => 'الرقم الضريبي', 'address_line1' => 'العنوان', 'city' => 'المدينة', 'country' => 'الدولة', 'billing_email' => 'البريد'] as $k => $label) {
            if (!empty($b[$k])) {
                $buyer .= '<div>' . $label . ': ' . self::e($b[$k]) . '</div>';
            }
        }
        $co = '<b>' . self::e($company['company_name']) . '</b>';
        foreach (['company_address' => '', 'company_tax_id' => 'الرقم الضريبي: ', 'company_email' => '', 'company_phone' => ''] as $k => $prefix) {
            if (!empty($company[$k])) {
                $co .= '<div>' . $prefix . self::e($company[$k]) . '</div>';
            }
        }
        $title = $doc['tax_cents'] > 0 ? 'فاتورة ضريبية' : 'فاتورة';
        return '<!doctype html><html lang="ar" dir="rtl"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>'
            . self::e($title . ' ' . $doc['number']) . '</title><style>body{font-family:Tahoma,Arial,sans-serif;margin:0;background:#f4f5f7;color:#111}'
            . '.sheet{max-width:780px;margin:24px auto;background:#fff;padding:32px;border-radius:8px}h1{margin:0 0 4px;font-size:22px}'
            . '.row{display:flex;justify-content:space-between;gap:20px;flex-wrap:wrap;margin:16px 0;font-size:14px;line-height:1.8}'
            . 'table{width:100%;border-collapse:collapse;margin-top:12px}td,th{padding:10px;border-bottom:1px solid #e3e3e3;text-align:right}.n{text-align:left;direction:ltr}'
            . '.total td{font-weight:700;border-top:2px solid #111}.bar{margin:16px auto;max-width:780px;text-align:center}button{padding:8px 16px;cursor:pointer}'
            . '@media print{body{background:#fff}.bar{display:none}.sheet{margin:0;padding:0}}</style></head><body>'
            . '<div class="bar"><button onclick="window.print()">طباعة / حفظ كـ PDF</button></div><div class="sheet"><h1>' . self::e($title) . '</h1>'
            . '<div>رقم: <b dir="ltr">' . self::e($doc['number']) . '</b></div>'
            . '<div class="row"><div>' . $co . '</div><div><div>تاريخ الإصدار: ' . self::e($doc['issued']) . '</div>'
            . ($doc['paid_at'] !== '' ? '<div>تاريخ الدفع: ' . self::e($doc['paid_at']) . '</div>' : '') . $buyer . '</div></div>'
            . '<table><thead><tr><th>البند</th><th class="n">المبلغ</th></tr></thead><tbody>' . $rows . '</tbody><tfoot>'
            . ($doc['tax_cents'] > 0 ? '<tr><td>الإجمالي قبل الضريبة</td><td class="n">' . self::e(BillingMoney::format($doc['net_cents'])) . ' ' . $cur . '</td></tr>' . $vatRow : '')
            . '<tr class="total"><td>الإجمالي</td><td class="n">' . self::e(BillingMoney::format($doc['gross_cents'])) . ' ' . $cur . '</td></tr></tfoot></table></div></body></html>';
    }

    /** The invoice row the user may see, or null. Team members see their billing owner's invoices; admins see all. */
    public static function findForUser(int $invoiceId, array $user, ?Database $db = null): ?array
    {
        $db = $db ?: Database::getInstance();
        $isAdmin = in_array($user['role'] ?? '', ['admin', 'super_admin'], true);
        if ($isAdmin) {
            $r = $db->query('SELECT * FROM invoices WHERE id = ? LIMIT 1', [$invoiceId]);
        } else {
            $owner = !empty($user['owner_user_id']) ? (int) $user['owner_user_id'] : (int) ($user['id'] ?? 0);
            $r = $db->query('SELECT * FROM invoices WHERE id = ? AND user_id = ? LIMIT 1', [$invoiceId, $owner]);
        }
        return $r[0] ?? null;
    }

    public static function buyerProfile(int $userId): array
    {
        try {
            $p = class_exists('BillingProfile') ? BillingProfile::forUser($userId) : null;
            return $p ? $p->toArray() : [];
        } catch (Throwable $e) {
            return [];
        }
    }

    /** "invoice paid" email for the most recent paid invoice of this user. Never throws. */
    public static function emailLatestPaid(int $userId): bool
    {
        if (defined('TOURFECTO_TEST_ENV')) {
            return false;
        }
        try {
            $db = Database::getInstance();
            $inv = $db->query("SELECT * FROM invoices WHERE user_id = ? AND status = 'paid' ORDER BY id DESC LIMIT 1", [$userId])[0] ?? null;
            $u = $db->query('SELECT email, company_name FROM users WHERE id = ? LIMIT 1', [$userId])[0] ?? null;
            if (!$inv || !$u || empty($u['email']) || !class_exists('Mailer')) {
                return false;
            }
            $mailer = new Mailer();
            if (!$mailer->isConfigured()) {
                return false;
            }
            $doc = self::document($inv);
            $base = rtrim(defined('APP_URL') ? (string) APP_URL : '', '/');
            $html = '<div dir="rtl" style="font-family:Tahoma,Arial,sans-serif;line-height:1.8"><p>تم استلام دفعتك، شكرًا لك.</p><p>فاتورة رقم <b dir="ltr">'
                . self::e($doc['number']) . '</b> بقيمة <b dir="ltr">' . self::e(BillingMoney::format($doc['gross_cents'])) . ' ' . self::e($doc['currency'])
                . '</b></p><p><a href="' . self::e($base . '/invoice/' . (int) $inv['id'] . '/tax') . '">عرض وتحميل الفاتورة</a></p></div>';
            $r = $mailer->send((string) $u['email'], (string) ($u['company_name'] ?? ''), 'فاتورتك ' . $doc['number'], $html);
            return !empty($r['success']);
        } catch (Throwable $e) {
            return false;
        }
    }
}
