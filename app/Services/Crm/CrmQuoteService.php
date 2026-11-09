<?php

/**
 * Tourfecto - عروض أسعار CRM برابط عام موقّع (token عشوائي + HMAC) يقدر العميل يقبل/يرفض منه.
 * الرد بيسجل: الوقت، IP، الـUser-Agent، الاسم اللي العميل كتبه. الرد مرة واحدة بس (UPDATE ذري).
 * بيبعت إيميل لصاحب الحساب عند الرد.
 */
class CrmQuoteService
{
    /** للاختبارات: callable(string $to, string $subject, string $html): array يحل محل Mailer */
    public static $mailHook = null;

    public function tableExists(): bool
    {
        try {
            return (bool) Database::getInstance()->query("SHOW TABLES LIKE 'crm_quotes'");
        } catch (Throwable $e) {
            return false;
        }
    }

    private function requireTable(): void
    {
        if (!$this->tableExists()) {
            throw new Exception('عروض الأسعار لسه مش مفعّلة (migration مطلوب)', 503);
        }
    }

    private static function secret(): string
    {
        $k = function_exists('env') ? (string) (env('APP_KEY') ?: '') : '';
        if ($k === '' && defined('APP_KEY')) {
            $k = (string) APP_KEY;
        }
        return $k !== '' ? $k : 'tourfecto-crm-quotes';
    }

    public static function makeToken(): string
    {
        $rand = bin2hex(random_bytes(20));
        return $rand . substr(hash_hmac('sha256', 'crm-quote:' . $rand, self::secret()), 0, 16);
    }

    public static function tokenLooksValid(string $token): bool
    {
        if (!preg_match('/^[0-9a-f]{56}$/', $token)) {
            return false;
        }
        $rand = substr($token, 0, 40);
        return hash_equals(substr(hash_hmac('sha256', 'crm-quote:' . $rand, self::secret()), 0, 16), substr($token, 40));
    }

    public static function publicUrl(string $token): string
    {
        $base = defined('APP_URL') ? rtrim((string) APP_URL, '/') : '';
        return $base . '/q/' . $token;
    }

    /** @return array<int,array{description:string,qty:float,unit_price:float}> */
    public static function cleanItems($items): array
    {
        $out = [];
        foreach (is_array($items) ? $items : [] as $it) {
            if (!is_array($it)) {
                continue;
            }
            $desc = trim(strip_tags((string) ($it['description'] ?? '')));
            $qty = (float) ($it['qty'] ?? 1);
            $price = (float) ($it['unit_price'] ?? 0);
            if ($desc === '' || $qty <= 0 || $qty > 100000 || $price < 0 || $price > 100000000) {
                continue;
            }
            $out[] = ['description' => mb_substr($desc, 0, 300), 'qty' => $qty, 'unit_price' => round($price, 2)];
            if (count($out) >= 50) {
                break;
            }
        }
        return $out;
    }

    public function create(int $userId, int $actorId, int $contactId, array $data): array
    {
        $this->requireTable();
        $contact = (new CrmContact())->find($contactId);
        if (!$contact || (int) $contact->getAttribute('user_id') !== $userId) {
            throw new Exception('جهة الاتصال غير موجودة', 404);
        }
        $title = trim((string) ($data['title'] ?? ''));
        if ($title === '') {
            throw new Exception('عنوان العرض مطلوب', 422);
        }
        $items = self::cleanItems($data['items'] ?? []);
        if (!$items) {
            throw new Exception('أضف بند واحد على الأقل', 422);
        }
        $subtotal = 0.0;
        foreach ($items as $it) {
            $subtotal += $it['qty'] * $it['unit_price'];
        }
        $discount = max(0.0, min($subtotal, (float) ($data['discount'] ?? 0)));
        $validUntil = null;
        if (!empty($data['valid_until'])) {
            $d = DateTime::createFromFormat('Y-m-d', (string) $data['valid_until']);
            if (!$d) {
                throw new Exception('تاريخ الصلاحية غير صحيح', 422);
            }
            $validUntil = $d->format('Y-m-d');
        }
        $currency = strtoupper(preg_replace('/[^A-Za-z]/', '', (string) ($data['currency'] ?? 'USD'))) ?: 'USD';
        $db = Database::getInstance();
        $token = self::makeToken();
        $number = 'Q-' . date('ym') . '-' . strtoupper(bin2hex(random_bytes(3)));
        $id = (int) $db->query(
            "INSERT INTO crm_quotes (user_id, contact_id, created_by_user_id, quote_number, title, items_json, currency, subtotal, discount, total, notes, valid_until, token, status, sent_at)
             VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?, 'sent', NOW())",
            [$userId, $contactId, $actorId ?: null, $number, mb_substr($title, 0, 255), json_encode($items, JSON_UNESCAPED_UNICODE), mb_substr($currency, 0, 10),
                round($subtotal, 2), round($discount, 2), round($subtotal - $discount, 2),
                isset($data['notes']) ? mb_substr(trim((string) $data['notes']), 0, 2000) : null, $validUntil, $token]
        );
        ActivityLog::record('crm', 'quote.created', ['user_id' => $actorId ?: $userId, 'subject_type' => 'crm_contacts', 'subject_id' => $contactId, 'meta' => ['quote_id' => $id]]);
        return $this->findOwned($userId, $id);
    }

    public function findOwned(int $userId, int $quoteId): array
    {
        $this->requireTable();
        $r = Database::getInstance()->query('SELECT * FROM crm_quotes WHERE id = ? AND user_id = ? LIMIT 1', [$quoteId, $userId]);
        if (!$r) {
            throw new Exception('عرض السعر غير موجود', 404);
        }
        return $this->decorate($r[0]);
    }

    public function listForUser(int $userId, ?int $contactId = null, int $limit = 100): array
    {
        $this->requireTable();
        $sql = 'SELECT q.*, c.name AS contact_name FROM crm_quotes q LEFT JOIN crm_contacts c ON c.id = q.contact_id WHERE q.user_id = ?';
        $p = [$userId];
        if ($contactId) {
            $sql .= ' AND q.contact_id = ?';
            $p[] = $contactId;
        }
        $sql .= ' ORDER BY q.id DESC LIMIT ' . max(1, min(500, $limit));
        return array_map([$this, 'decorate'], Database::getInstance()->query($sql, $p));
    }

    private function decorate(array $q): array
    {
        $q['items'] = json_decode((string) ($q['items_json'] ?? '[]'), true) ?: [];
        unset($q['items_json']);
        if ($q['status'] === 'sent' && $this->isExpired($q)) {
            $q['status'] = 'expired';
        }
        $q['public_url'] = self::publicUrl((string) $q['token']);
        return $q;
    }

    private function isExpired(array $q): bool
    {
        return !empty($q['valid_until']) && $q['valid_until'] < date('Y-m-d');
    }

    /** يبعت رابط العرض لإيميل العميل (لو له إيميل). يرجّع true لو الإرسال نجح */
    public function emailToCustomer(int $userId, int $quoteId): bool
    {
        $q = $this->findOwned($userId, $quoteId);
        $c = Database::getInstance()->query('SELECT name, email FROM crm_contacts WHERE id = ? AND user_id = ? LIMIT 1', [(int) $q['contact_id'], $userId]);
        $to = trim((string) ($c[0]['email'] ?? ''));
        if ($to === '' || !filter_var($to, FILTER_VALIDATE_EMAIL)) {
            return false;
        }
        $e = fn ($s) => htmlspecialchars((string) $s, ENT_QUOTES, 'UTF-8');
        $subject = 'عرض سعر ' . $q['quote_number'];
        $html = '<div dir="rtl" style="font-family:Tahoma,Arial,sans-serif;line-height:1.8"><p>أهلاً ' . $e($c[0]['name'] ?? '') . '،</p>'
            . '<p>ده عرض السعر: <b>' . $e($q['title']) . '</b> بإجمالي ' . $e($q['total']) . ' ' . $e($q['currency']) . '.</p>'
            . '<p><a href="' . $e($q['public_url']) . '">افتح العرض وردّ عليه</a></p></div>';
        try {
            if (is_callable(self::$mailHook)) {
                $r = (self::$mailHook)($to, $subject, $html);
                return !is_array($r) || !empty($r['success']);
            }
            $r = (new Mailer())->context('crm_quote')->send($to, (string) ($c[0]['name'] ?? ''), $subject, $html);
            return !empty($r['success']);
        } catch (Throwable $ex) {
            return false;
        }
    }

    /** للصفحة العامة: null لو التوكن غلط/مش موجود (من غير تفريق عشان ما نسرّبش) */
    public function publicView(string $token): ?array
    {
        if (!self::tokenLooksValid($token) || !$this->tableExists()) {
            return null;
        }
        $r = Database::getInstance()->query(
            'SELECT q.*, c.name AS contact_name, u.company_name AS owner_company FROM crm_quotes q
             LEFT JOIN crm_contacts c ON c.id = q.contact_id AND c.user_id = q.user_id
             LEFT JOIN users u ON u.id = q.user_id WHERE q.token = ? LIMIT 1',
            [$token]
        );
        return $r ? $this->decorate($r[0]) : null;
    }

    /**
     * @return array{ok:bool,error?:string,quote?:array}
     */
    public function respond(string $token, string $decision, string $name, string $ip, string $userAgent, string $note = ''): array
    {
        if (!in_array($decision, ['accept', 'decline'], true)) {
            return ['ok' => false, 'error' => 'قرار غير صحيح'];
        }
        $q = $this->publicView($token);
        if (!$q) {
            return ['ok' => false, 'error' => 'الرابط غير صالح'];
        }
        $name = trim(preg_replace('/\s+/u', ' ', strip_tags($name)));
        if ($name === '' || mb_strlen($name) > 190) {
            return ['ok' => false, 'error' => 'اكتب اسمك لتأكيد الرد'];
        }
        if ($q['status'] === 'expired') {
            return ['ok' => false, 'error' => 'العرض انتهت صلاحيته'];
        }
        if ($q['status'] !== 'sent') {
            return ['ok' => false, 'error' => 'تم الرد على هذا العرض بالفعل'];
        }
        $status = $decision === 'accept' ? 'accepted' : 'declined';
        $db = Database::getInstance();
        $affected = (int) $db->query(
            "UPDATE crm_quotes SET status = ?, responded_at = NOW(), response_name = ?, response_ip = ?, response_user_agent = ?, response_note = ?
             WHERE token = ? AND status = 'sent'",
            [$status, $name, mb_substr($ip, 0, 64), mb_substr($userAgent, 0, 255), mb_substr(trim(strip_tags($note)), 0, 1000) ?: null, $token]
        );
        $fresh = $this->publicView($token);
        if ($affected < 1 || !$fresh) {
            return ['ok' => false, 'error' => 'تم الرد على هذا العرض بالفعل'];
        }
        ActivityLog::record('crm', 'quote.' . $status, [
            'user_id' => (int) $fresh['user_id'], 'subject_type' => 'crm_contacts', 'subject_id' => (int) $fresh['contact_id'],
            'meta' => ['quote_id' => (int) $fresh['id']],
        ]);
        $this->notifyOwner($fresh);
        return ['ok' => true, 'quote' => $fresh];
    }

    private function notifyOwner(array $q): void
    {
        $accepted = $q['status'] === 'accepted';
        $subject = ($accepted ? 'العميل وافق على عرض السعر ' : 'العميل رفض عرض السعر ') . $q['quote_number'];
        try {
            if (class_exists('Notification')) {
                Notification::notify((int) $q['user_id'], 'crm_quote', $subject, ($q['response_name'] ?: '') . ' - ' . $q['total'] . ' ' . $q['currency'], '/crm/contacts/' . (int) $q['contact_id']);
            }
        } catch (Throwable $e) {
        }
        try {
            $u = Database::getInstance()->query('SELECT email, company_name FROM users WHERE id = ? LIMIT 1', [(int) $q['user_id']]);
            $to = trim((string) ($u[0]['email'] ?? ''));
            if ($to === '') {
                return;
            }
            $e = fn ($s) => htmlspecialchars((string) $s, ENT_QUOTES, 'UTF-8');
            $html = '<div dir="rtl" style="font-family:Tahoma,Arial,sans-serif;line-height:1.8">'
                . '<h3>' . $e($subject) . '</h3>'
                . '<p>العرض: ' . $e($q['title']) . ' (' . $e($q['total']) . ' ' . $e($q['currency']) . ')</p>'
                . '<p>الاسم اللي كتبه العميل: <b>' . $e($q['response_name']) . '</b><br>الوقت: ' . $e($q['responded_at']) . '</p>'
                . ($q['response_note'] ? '<p>ملاحظة العميل: ' . $e($q['response_note']) . '</p>' : '')
                . '</div>';
            if (is_callable(self::$mailHook)) {
                (self::$mailHook)($to, $subject, $html);
            } elseif (class_exists('Mailer')) {
                (new Mailer())->context('crm_quote')->send($to, (string) ($u[0]['company_name'] ?? ''), $subject, $html);
            }
        } catch (Throwable $e) {
            if (class_exists('Logger')) {
                Logger::warning('CrmQuoteService: owner email failed: ' . $e->getMessage());
            }
        }
    }

    /** صفحة HTML للعميل (قابلة للطباعة/حفظ PDF من المتصفح) */
    public static function renderPublicPage(array $q, ?string $flash = null, ?string $csrf = null): string
    {
        $e = fn ($s) => htmlspecialchars((string) $s, ENT_QUOTES, 'UTF-8');
        $rows = '';
        foreach ($q['items'] as $it) {
            $rows .= '<tr><td>' . $e($it['description']) . '</td><td>' . $e(rtrim(rtrim(number_format((float) $it['qty'], 2, '.', ''), '0'), '.')) . '</td><td>'
                . $e(number_format((float) $it['unit_price'], 2)) . '</td><td>' . $e(number_format($it['qty'] * $it['unit_price'], 2)) . '</td></tr>';
        }
        $labels = ['sent' => 'في انتظار ردك', 'accepted' => 'تمت الموافقة', 'declined' => 'تم الرفض', 'expired' => 'انتهت الصلاحية', 'draft' => 'مسودة'];
        $form = '';
        if ($q['status'] === 'sent') {
            $form = '<form method="post" class="no-print"><input type="hidden" name="csrf_token" value="' . $e($csrf ?? '') . '">'
                . '<label>اكتب اسمك لتأكيد الرد<input name="name" required maxlength="190" autocomplete="name"></label>'
                . '<label>ملاحظة (اختياري)<textarea name="note" maxlength="1000" rows="2"></textarea></label>'
                . '<button name="decision" value="accept" class="ok">أوافق على العرض</button> '
                . '<button name="decision" value="decline" class="no">أرفض</button></form>';
        } elseif (in_array($q['status'], ['accepted', 'declined'], true)) {
            $form = '<p class="done">' . $e($labels[$q['status']]) . ' بواسطة ' . $e($q['response_name']) . ' بتاريخ ' . $e($q['responded_at']) . '</p>';
        }
        return '<!doctype html><html lang="ar" dir="rtl"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">'
            . '<meta name="robots" content="noindex,nofollow"><title>' . $e($q['quote_number']) . ' - عرض سعر</title>'
            . '<style>body{font-family:Tahoma,Arial,sans-serif;background:#f5f6f8;margin:0;color:#1d2433}.w{max-width:760px;margin:24px auto;background:#fff;padding:28px;border-radius:12px}'
            . 'table{width:100%;border-collapse:collapse;margin:16px 0}th,td{padding:8px;border-bottom:1px solid #e3e6ec;text-align:start}'
            . 'input,textarea{display:block;width:100%;padding:8px;margin:6px 0 12px;box-sizing:border-box;border:1px solid #c9ced8;border-radius:6px;font:inherit}'
            . 'button{padding:10px 20px;border:0;border-radius:8px;color:#fff;font:inherit;cursor:pointer}.ok{background:#12805c}.no{background:#b3392f}'
            . '.badge{display:inline-block;padding:2px 10px;border-radius:99px;background:#eef1f6}.flash{background:#fff4d6;padding:10px;border-radius:8px}.done{font-weight:bold}'
            . '@media print{body{background:#fff}.w{margin:0;box-shadow:none}.no-print{display:none}}</style></head><body><div class="w">'
            . ($flash ? '<p class="flash">' . $e($flash) . '</p>' : '')
            . '<h1>' . $e($q['title']) . '</h1><p>' . $e($q['owner_company'] ?? '') . '<br>رقم العرض: ' . $e($q['quote_number'])
            . '<br>العميل: ' . $e($q['contact_name'] ?? '') . ($q['valid_until'] ? '<br>صالح لغاية: ' . $e($q['valid_until']) : '')
            . '</p><p><span class="badge">' . $e($labels[$q['status']] ?? $q['status']) . '</span></p>'
            . '<table><thead><tr><th>البند</th><th>الكمية</th><th>السعر</th><th>الإجمالي</th></tr></thead><tbody>' . $rows . '</tbody></table>'
            . '<p>الإجمالي الفرعي: ' . $e(number_format((float) $q['subtotal'], 2)) . ' ' . $e($q['currency'])
            . ((float) $q['discount'] > 0 ? '<br>الخصم: ' . $e(number_format((float) $q['discount'], 2)) : '')
            . '<br><b>الإجمالي: ' . $e(number_format((float) $q['total'], 2)) . ' ' . $e($q['currency']) . '</b></p>'
            . ($q['notes'] ? '<p>' . nl2br($e($q['notes'])) . '</p>' : '')
            . $form . '<p class="no-print"><button type="button" onclick="window.print()" style="background:#3b4a6b">طباعة / حفظ PDF</button></p>'
            . '</div></body></html>';
    }
}
