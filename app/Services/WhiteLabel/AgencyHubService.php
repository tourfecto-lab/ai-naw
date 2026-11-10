<?php

/**
 * Tourfecto - Agency hub (roadmap section 16)
 *
 *  1) clientHealth(): كل عملاء الوكالة بحالة أخضر/أصفر/أحمر (اشتراك، آخر نشاط، شكاوى مفتوحة، استهلاك الباقة).
 *  2) branding / sender name / preview: الهوية على التقارير والإيميلات اللي بتتبعت باسم العملاء.
 *  3) billing: ماركب فوق سعر الباقة + فاتورة الوكالة للعميل + ملخص العمولات.
 *  4) bulk: تقرير شهري / ملخص سيو لكل العملاء مرة واحدة، في الطابور، ومتكرر بدون ازدواج (فريد: وكالة + نوع + شهر + عميل).
 *
 * كل دالة بتتأكد إن الـ agency_id هو اللي بتشتغل عليه، والعميل لازم يكون في agency_clients بتاعها.
 * قبل ما migration 2026_11_09_000040_agency_hub.sql يتطبق: اللوحة والهوية والعمولات شغالة، والإعدادات/الفواتير/التقارير الجماعية بتقول "محتاجة تحديث".
 */
class AgencyHubService
{
    public const KINDS = ['monthly_report', 'seo_summary'];
    public const MAX_ATTEMPTS = 3;

    private Database $db;
    /** @var callable|null function(string $to, string $subject, string $html, array $brand): array{success:bool,error?:string} */
    private $sender;
    /** @var callable|null function(string $jobClass, array $payload): mixed */
    private $pusher;

    public function __construct(?Database $db = null, ?callable $sender = null, ?callable $pusher = null)
    {
        $this->db = $db ?: Database::getInstance();
        $this->sender = $sender;
        $this->pusher = $pusher;
    }

    // ------------------------------------------------------------------ helpers

    private function has(string $table): bool
    {
        try {
            return !empty($this->db->query('SHOW TABLES LIKE ' . $this->db->getConnection()->quote($table)));
        } catch (Throwable $e) {
            return false;
        }
    }

    /** @return array{settings:bool, invoices:bool, bulk:bool} */
    public function ready(): array
    {
        return ['settings' => $this->has('agency_settings'), 'invoices' => $this->has('agency_invoices'), 'bulk' => $this->has('agency_bulk_items')];
    }

    public function ownsAgency(int $userId, int $agencyId): bool
    {
        if ($userId <= 0 || $agencyId <= 0) {
            return false;
        }
        $r = $this->db->query('SELECT 1 FROM agencies WHERE id = ? AND owner_user_id = ? LIMIT 1', [$agencyId, $userId]);
        return !empty($r);
    }

    /** @return array<string,mixed>|null صف agency_clients لو العميل ده تبع الوكالة دي بس */
    public function clientLink(int $agencyId, int $agencyClientId): ?array
    {
        $r = $this->db->query(
            'SELECT ac.id, ac.agency_id, ac.client_user_id, ac.status, ac.commission_rate, u.email, u.company_name
               FROM agency_clients ac JOIN users u ON u.id = ac.client_user_id
              WHERE ac.id = ? AND ac.agency_id = ? LIMIT 1',
            [$agencyClientId, $agencyId]
        );
        return $r[0] ?? null;
    }

    private function agencyName(int $agencyId): string
    {
        return (string) ($this->db->query('SELECT name FROM agencies WHERE id = ? LIMIT 1', [$agencyId])[0]['name'] ?? '');
    }

    // ------------------------------------------------------------------ 1) health

    /**
     * @return array{clients:array<int,array<string,mixed>>, counts:array{green:int,yellow:int,red:int,total:int}}
     */
    public function clientHealth(int $agencyId, ?\DateTimeInterface $now = null): array
    {
        $nowTs = $now ? $now->getTimestamp() : time();
        $links = $this->db->query(
            'SELECT ac.id AS agency_client_id, ac.client_user_id, ac.status AS link_status, ac.added_at, u.email, u.company_name, u.last_login
               FROM agency_clients ac JOIN users u ON u.id = ac.client_user_id
              WHERE ac.agency_id = ? ORDER BY ac.id',
            [$agencyId]
        ) ?: [];
        $counts = ['green' => 0, 'yellow' => 0, 'red' => 0, 'total' => 0];
        if (!$links) {
            return ['clients' => [], 'counts' => $counts];
        }
        $ids = array_map(fn ($l) => (int) $l['client_user_id'], $links);
        $in = implode(',', array_fill(0, count($ids), '?'));

        $subs = [];
        try {
            $rows = $this->db->query(
                "SELECT user_id, status, price, currency, plan_type, trial_ends_at, current_period_end, expiry_date, cancel_at_period_end,
                        ai_credits, ai_credits_used, chat_credits, chat_credits_used, review_credits, review_credits_used
                   FROM subscriptions WHERE user_id IN ($in) ORDER BY id DESC",
                $ids
            ) ?: [];
            foreach ($rows as $s) {
                $subs[(int) $s['user_id']] ??= $s;
            }
        } catch (Throwable $e) {
            $subs = [];
        }
        $tickets = [];
        try {
            foreach ($this->db->query("SELECT user_id, COUNT(*) c FROM support_tickets WHERE user_id IN ($in) AND status NOT IN ('closed','resolved') GROUP BY user_id", $ids) ?: [] as $t) {
                $tickets[(int) $t['user_id']] = (int) $t['c'];
            }
        } catch (Throwable $e) {
            $tickets = [];
        }
        $aiLast = [];
        try {
            foreach ($this->db->query("SELECT user_id, MAX(created_at) m FROM ai_usage_logs WHERE user_id IN ($in) GROUP BY user_id", $ids) ?: [] as $t) {
                $aiLast[(int) $t['user_id']] = (string) $t['m'];
            }
        } catch (Throwable $e) {
            $aiLast = [];
        }

        $out = [];
        foreach ($links as $l) {
            $uid = (int) $l['client_user_id'];
            $reasons = [];
            $add = function (string $level, string $code) use (&$reasons) {
                $reasons[] = ['level' => $level, 'code' => $code];
            };
            if ($l['link_status'] === 'suspended') {
                $add('red', 'client_suspended');
            }
            // subscription
            $s = $subs[$uid] ?? null;
            if (!$s) {
                $add('red', 'no_subscription');
            } else {
                if (in_array($s['status'], ['expired', 'cancelled', 'pending'], true)) {
                    $add('red', 'sub_' . $s['status']);
                } elseif ($s['status'] === 'past_due') {
                    $add('red', 'sub_past_due');
                }
                if ($s['status'] === 'trialing' && !empty($s['trial_ends_at']) && strtotime((string) $s['trial_ends_at']) - $nowTs < 3 * 86400) {
                    $add('yellow', 'trial_ending');
                }
                if (!empty($s['cancel_at_period_end'])) {
                    $add('yellow', 'cancel_scheduled');
                }
            }
            // last activity
            $stamps = array_filter([strtotime((string) ($l['last_login'] ?? '')) ?: 0, strtotime($aiLast[$uid] ?? '') ?: 0]);
            $last = $stamps ? max($stamps) : 0;
            $addedTs = strtotime((string) $l['added_at']) ?: $nowTs;
            if ($last > 0) {
                $idle = (int) floor(($nowTs - $last) / 86400);
                if ($idle >= 30) {
                    $add('red', 'inactive_30d');
                } elseif ($idle >= 14) {
                    $add('yellow', 'inactive_14d');
                }
            } else {
                $age = (int) floor(($nowTs - $addedTs) / 86400);
                if ($age >= 14) {
                    $add('red', 'never_active');
                } elseif ($age >= 3) {
                    $add('yellow', 'never_active');
                }
            }
            // open issues
            $open = $tickets[$uid] ?? 0;
            if ($open >= 3) {
                $add('red', 'open_tickets');
            } elseif ($open >= 1) {
                $add('yellow', 'open_tickets');
            }
            // usage vs plan
            $usage = null;
            if ($s) {
                foreach ([['ai_credits', 'ai_credits_used'], ['chat_credits', 'chat_credits_used'], ['review_credits', 'review_credits_used']] as [$lim, $used]) {
                    if ((int) $s[$lim] > 0) {
                        $p = (int) round(100 * (int) $s[$used] / (int) $s[$lim]);
                        $usage = $usage === null ? $p : max($usage, $p);
                    }
                }
                if ($usage !== null && $usage >= 100) {
                    $add('red', 'usage_full');
                } elseif ($usage !== null && $usage >= 80) {
                    $add('yellow', 'usage_high');
                }
            }
            $health = 'green';
            foreach ($reasons as $r) {
                if ($r['level'] === 'red') {
                    $health = 'red';
                    break;
                }
                $health = 'yellow';
            }
            $counts[$health]++;
            $counts['total']++;
            $out[] = [
                'agency_client_id' => (int) $l['agency_client_id'],
                'client_user_id' => $uid,
                'email' => $l['email'],
                'company_name' => $l['company_name'],
                'link_status' => $l['link_status'],
                'health' => $health,
                'needs_attention' => $health !== 'green',
                'reasons' => $reasons,
                'subscription_status' => $s['status'] ?? null,
                'usage_percent' => $usage,
                'last_activity' => $last > 0 ? gmdate('Y-m-d H:i:s', $last) : null,
                'open_tickets' => $open,
            ];
        }
        $rank = ['red' => 0, 'yellow' => 1, 'green' => 2];
        usort($out, fn ($a, $b) => $rank[$a['health']] <=> $rank[$b['health']] ?: $a['agency_client_id'] <=> $b['agency_client_id']);
        return ['clients' => $out, 'counts' => $counts];
    }

    // ------------------------------------------------------------------ 2) branding

    public function settings(int $agencyId): array
    {
        $row = null;
        try {
            $row = $this->db->query('SELECT sender_name, markup_percent FROM agency_settings WHERE agency_id = ? LIMIT 1', [$agencyId])[0] ?? null;
        } catch (Throwable $e) {
            $row = null;
        }
        return ['sender_name' => (string) ($row['sender_name'] ?? ''), 'markup_percent' => (float) ($row['markup_percent'] ?? 0)];
    }

    /** @return array{name:string,logo_url:?string,color:?string,support_email:?string,sender_name:string} */
    public function brand(int $agencyId): array
    {
        $b = $this->db->query('SELECT logo_path, primary_color, support_email FROM agency_branding WHERE agency_id = ? LIMIT 1', [$agencyId])[0] ?? [];
        $s = $this->settings($agencyId);
        $name = $this->agencyName($agencyId);
        return [
            'name' => $name,
            'logo_url' => ($b['logo_path'] ?? '') !== '' ? (string) $b['logo_path'] : null,
            'color' => ($b['primary_color'] ?? '') !== '' ? (string) $b['primary_color'] : null,
            'support_email' => ($b['support_email'] ?? '') !== '' ? (string) $b['support_email'] : null,
            'sender_name' => $s['sender_name'] !== '' ? $s['sender_name'] : $name,
        ];
    }

    /**
     * يفحص مدخلات الهوية من غير ما يحفظ. logo لازم https، اللون #rrggbb، اسم المُرسل نص عادي.
     * @return array{ok:bool, errors:array<string,string>, value:array<string,string>}
     */
    public static function validateBranding(array $in): array
    {
        $errors = [];
        $v = [];
        $logo = trim((string) ($in['logo_url'] ?? ''));
        if ($logo !== '' && !preg_match('#^https://[^\s"\'<>]{4,480}$#', $logo)) {
            $errors['logo_url'] = 'رابط الشعار لازم يبدأ بـ https://';
        }
        $v['logo_url'] = $logo;
        $color = trim((string) ($in['color'] ?? ''));
        if ($color !== '' && !preg_match('/^#[0-9a-fA-F]{6}$/', $color)) {
            $errors['color'] = 'اللون لازم بصيغة #RRGGBB';
        }
        $v['color'] = $color;
        $sender = trim(preg_replace('/[\x00-\x1F\x7F<>"]+/u', ' ', (string) ($in['sender_name'] ?? '')));
        if ($sender !== '' && (mb_strlen($sender) < 2 || mb_strlen($sender) > 60)) {
            $errors['sender_name'] = 'اسم المُرسل بين 2 و60 حرف';
        }
        $v['sender_name'] = $sender;
        $support = trim((string) ($in['support_email'] ?? ''));
        if ($support !== '' && !filter_var($support, FILTER_VALIDATE_EMAIL)) {
            $errors['support_email'] = 'إيميل الدعم غير صحيح';
        }
        $v['support_email'] = $support;
        return ['ok' => !$errors, 'errors' => $errors, 'value' => $v];
    }

    /** @return array{ok:bool, errors?:array<string,string>, error?:string} */
    public function saveBranding(int $agencyId, array $in): array
    {
        $chk = self::validateBranding($in);
        if (!$chk['ok']) {
            return ['ok' => false, 'errors' => $chk['errors']];
        }
        $v = $chk['value'];
        $this->db->query(
            'INSERT INTO agency_branding (agency_id, logo_path, primary_color, support_email) VALUES (?, ?, ?, ?)
             ON DUPLICATE KEY UPDATE logo_path = VALUES(logo_path), primary_color = VALUES(primary_color), support_email = VALUES(support_email)',
            [$agencyId, $v['logo_url'] !== '' ? $v['logo_url'] : null, $v['color'] !== '' ? $v['color'] : '#4F46E5', $v['support_email'] !== '' ? $v['support_email'] : null]
        );
        if (!$this->ready()['settings']) {
            return ['ok' => true, 'warning' => 'اسم المُرسل مش هيتحفظ قبل تحديث قاعدة البيانات'];
        }
        $this->db->query(
            'INSERT INTO agency_settings (agency_id, sender_name) VALUES (?, ?) ON DUPLICATE KEY UPDATE sender_name = VALUES(sender_name)',
            [$agencyId, $v['sender_name'] !== '' ? $v['sender_name'] : null]
        );
        return ['ok' => true];
    }

    /** HTML معاينة بالمدخلات الحالية (من غير حفظ) على تقرير تجريبي. */
    public function previewHtml(int $agencyId, array $in, string $lang = 'ar'): array
    {
        $chk = self::validateBranding($in);
        if (!$chk['ok']) {
            return ['ok' => false, 'errors' => $chk['errors']];
        }
        $v = $chk['value'];
        $svc = new MonthlyReportService($this->db);
        $p = MonthlyReportService::period();
        $lang = $lang === 'en' ? 'en' : 'ar';
        $sample = [
            'period' => $p + ['label' => $p['key'], 'prev_label' => $p['prev_key']], 'lang' => $lang, 'has_data' => true, 'has_current_activity' => true, 'currency' => null,
            'cur' => [], 'prev' => [], 'rank' => null, 'insights' => [],
            'rows' => [
                ['key' => 'bookings', 'label' => $lang === 'en' ? 'New bookings' : 'حجوزات جديدة', 'cur' => 24, 'prev' => 18, 'pct' => 33.3, 'diff' => 6.0, 'fmt' => 'int'],
                ['key' => 'visitors', 'label' => $lang === 'en' ? 'Website visitors' : 'زوار الموقع', 'cur' => 1280, 'prev' => 1100, 'pct' => 16.4, 'diff' => 180.0, 'fmt' => 'int'],
            ],
        ];
        $name = $this->agencyName($agencyId);
        $html = $svc->renderHtml($sample, false, '', ['name' => $name, 'logo_url' => $v['logo_url'], 'color' => $v['color'] ?: null]);
        return ['ok' => true, 'html' => $html, 'sender_name' => $v['sender_name'] !== '' ? $v['sender_name'] : $name];
    }

    // ------------------------------------------------------------------ 3) billing

    public function saveMarkup(int $agencyId, $percent): array
    {
        if (!is_numeric($percent) || (float) $percent < 0 || (float) $percent > 500) {
            return ['ok' => false, 'error' => 'نسبة الماركب بين 0 و500'];
        }
        if (!$this->ready()['settings']) {
            return ['ok' => false, 'error' => 'الميزة محتاجة تحديث قاعدة البيانات'];
        }
        $this->db->query(
            'INSERT INTO agency_settings (agency_id, markup_percent) VALUES (?, ?) ON DUPLICATE KEY UPDATE markup_percent = VALUES(markup_percent)',
            [$agencyId, round((float) $percent, 2)]
        );
        return ['ok' => true];
    }

    /** سعر الباقة الشهري المكافئ للعميل (من اشتراكه الأحدث)، أو null لو مفيش اشتراك بسعر. */
    public function planBase(int $clientUserId): ?array
    {
        $s = $this->db->query(
            "SELECT price, currency, plan_type, status FROM subscriptions WHERE user_id = ? AND status IN ('active','trialing','past_due') ORDER BY id DESC LIMIT 1",
            [$clientUserId]
        )[0] ?? null;
        if (!$s || (float) $s['price'] <= 0) {
            return null;
        }
        $monthly = $s['plan_type'] === 'yearly' ? (float) $s['price'] / 12 : (float) $s['price'];
        return ['amount' => round($monthly, 2), 'currency' => strtoupper((string) ($s['currency'] ?: 'USD'))];
    }

    public static function applyMarkup(float $base, float $percent): float
    {
        return round($base * (1 + $percent / 100), 2);
    }

    /** مسودة الشهر لكل عميل: السعر الأساسي + الماركب + الإجمالي + فاتورة موجودة (لو فيه). */
    public function billingOverview(int $agencyId, ?string $period = null): array
    {
        $period = $this->normalizePeriod($period);
        $ready = $this->ready();
        $markup = $this->settings($agencyId)['markup_percent'];
        $links = $this->db->query('SELECT ac.id, ac.client_user_id, ac.status, u.email, u.company_name FROM agency_clients ac JOIN users u ON u.id = ac.client_user_id WHERE ac.agency_id = ? ORDER BY ac.id', [$agencyId]) ?: [];
        $invoices = [];
        if ($ready['invoices']) {
            foreach ($this->db->query('SELECT * FROM agency_invoices WHERE agency_id = ? AND period = ?', [$agencyId, $period]) ?: [] as $i) {
                $invoices[(int) $i['agency_client_id']] = $i;
            }
        }
        $rows = [];
        foreach ($links as $l) {
            $base = $this->planBase((int) $l['client_user_id']);
            $inv = $invoices[(int) $l['id']] ?? null;
            $rows[] = [
                'agency_client_id' => (int) $l['id'], 'email' => $l['email'], 'company_name' => $l['company_name'],
                'base_amount' => $base['amount'] ?? null, 'currency' => $base['currency'] ?? null,
                'total_amount' => $base ? self::applyMarkup($base['amount'], $markup) : null,
                'invoice' => $inv ? ['id' => (int) $inv['id'], 'number' => $inv['number'], 'status' => $inv['status'], 'total_amount' => (float) $inv['total_amount']] : null,
            ];
        }
        return ['period' => $period, 'markup_percent' => $markup, 'rows' => $rows, 'ready' => $ready, 'commissions' => $this->commissionOverview($agencyId), 'invoice_totals' => $this->invoiceTotals($agencyId)];
    }

    private function normalizePeriod(?string $period): string
    {
        if ($period !== null && preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', $period)) {
            return $period;
        }
        return (new DateTimeImmutable('now', new DateTimeZone('UTC')))->format('Y-m');
    }

    /**
     * يصدر فاتورة للعميل عن شهر. متكرر بدون ازدواج: نفس (وكالة + عميل + شهر) بيرجّع الفاتورة الأولى.
     * @return array{ok:bool, error?:string, already?:bool, invoice?:array}
     */
    public function issueInvoice(int $agencyId, int $agencyClientId, ?string $period = null, $markupOverride = null, string $note = ''): array
    {
        if (!$this->ready()['invoices']) {
            return ['ok' => false, 'error' => 'الفواتير محتاجة تحديث قاعدة البيانات'];
        }
        $link = $this->clientLink($agencyId, $agencyClientId);
        if (!$link) {
            return ['ok' => false, 'error' => 'العميل غير موجود'];
        }
        $period = $this->normalizePeriod($period);
        $existing = $this->db->query('SELECT * FROM agency_invoices WHERE agency_id = ? AND agency_client_id = ? AND period = ? LIMIT 1', [$agencyId, $agencyClientId, $period]);
        if ($existing) {
            return ['ok' => true, 'already' => true, 'invoice' => $existing[0]];
        }
        $base = $this->planBase((int) $link['client_user_id']);
        if (!$base) {
            return ['ok' => false, 'error' => 'العميل ده ملوش اشتراك بسعر عشان نحسب الفاتورة'];
        }
        $markup = $markupOverride !== null && $markupOverride !== '' ? $markupOverride : $this->settings($agencyId)['markup_percent'];
        if (!is_numeric($markup) || (float) $markup < 0 || (float) $markup > 500) {
            return ['ok' => false, 'error' => 'نسبة الماركب بين 0 و500'];
        }
        $markup = round((float) $markup, 2);
        $total = self::applyMarkup($base['amount'], $markup);
        try {
            $id = (int) $this->db->query(
                "INSERT INTO agency_invoices (agency_id, agency_client_id, client_user_id, period, base_amount, markup_percent, total_amount, currency, status, note)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?, 'issued', ?)",
                [$agencyId, $agencyClientId, (int) $link['client_user_id'], $period, $base['amount'], $markup, $total, $base['currency'], $note !== '' ? mb_substr($note, 0, 255) : null]
            );
        } catch (Throwable $e) {
            // سباق: واحد تاني أصدرها في نفس اللحظة
            $existing = $this->db->query('SELECT * FROM agency_invoices WHERE agency_id = ? AND agency_client_id = ? AND period = ? LIMIT 1', [$agencyId, $agencyClientId, $period]);
            return $existing ? ['ok' => true, 'already' => true, 'invoice' => $existing[0]] : ['ok' => false, 'error' => 'تعذر إصدار الفاتورة'];
        }
        $number = sprintf('AG%d-%s-%05d', $agencyId, str_replace('-', '', $period), $id);
        $this->db->query('UPDATE agency_invoices SET number = ? WHERE id = ? AND agency_id = ?', [$number, $id, $agencyId]);
        $row = $this->db->query('SELECT * FROM agency_invoices WHERE id = ? AND agency_id = ?', [$id, $agencyId])[0] ?? null;
        return ['ok' => true, 'invoice' => $row];
    }

    public function invoice(int $agencyId, int $invoiceId): ?array
    {
        if (!$this->ready()['invoices']) {
            return null;
        }
        return $this->db->query('SELECT * FROM agency_invoices WHERE id = ? AND agency_id = ? LIMIT 1', [$invoiceId, $agencyId])[0] ?? null;
    }

    /** @return array{ok:bool,error?:string} */
    public function setInvoiceStatus(int $agencyId, int $invoiceId, string $status): array
    {
        $inv = $this->invoice($agencyId, $invoiceId);
        if (!$inv) {
            return ['ok' => false, 'error' => 'الفاتورة غير موجودة'];
        }
        if (!in_array($status, ['paid', 'void'], true) || $inv['status'] !== 'issued') {
            return ['ok' => false, 'error' => 'مينفعش تغيّر حالة الفاتورة دي'];
        }
        $this->db->query('UPDATE agency_invoices SET status = ?, paid_at = ? WHERE id = ? AND agency_id = ? AND status = ?', [$status, $status === 'paid' ? date('Y-m-d H:i:s') : null, $invoiceId, $agencyId, 'issued']);
        return ['ok' => true];
    }

    public function invoiceHtml(array $inv, array $client): string
    {
        $e = fn ($s) => htmlspecialchars((string) $s, ENT_QUOTES, 'UTF-8');
        $brand = $this->brand((int) $inv['agency_id']);
        $color = preg_match('/^#[0-9a-fA-F]{6}$/', (string) $brand['color']) ? $brand['color'] : '#1d4ed8';
        $logo = ($brand['logo_url'] && preg_match('#^https://[^\s"\'<>]+$#', $brand['logo_url'])) ? '<img src="' . $e($brand['logo_url']) . '" alt="" style="max-height:52px;display:block;margin-bottom:8px;">' : '';
        $money = fn ($v) => number_format((float) $v, 2) . ' ' . $e($inv['currency']);
        return '<!doctype html><html lang="ar" dir="rtl"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>' . $e($inv['number']) . '</title>'
            . '<style>@media print{.noprint{display:none!important}}body{font-family:Tahoma,Arial,sans-serif;margin:0;background:#eef1f6;color:#1d2433}</style></head><body>'
            . '<div style="max-width:680px;margin:0 auto;padding:18px"><div class="noprint" style="text-align:center;margin-bottom:12px"><button onclick="window.print()" style="padding:10px 22px;border:0;border-radius:10px;background:' . $color . ';color:#fff;font-weight:700;cursor:pointer">🖨️ طباعة / PDF</button></div>'
            . '<div style="background:#fff;border:1px solid #e5e9f0;border-radius:16px;padding:26px">' . $logo
            . '<div style="font-weight:700;color:' . $color . '">' . $e($brand['name']) . '</div>'
            . '<h2 style="margin:8px 0">فاتورة ' . $e($inv['number']) . '</h2>'
            . '<div style="color:#667085;font-size:14px">الشهر: ' . $e($inv['period']) . ' · تاريخ الإصدار: ' . $e(substr((string) $inv['issued_at'], 0, 10)) . ' · الحالة: ' . $e($inv['status'] === 'paid' ? 'مدفوعة' : ($inv['status'] === 'void' ? 'ملغاة' : 'مستحقة')) . '</div>'
            . '<p style="margin:16px 0 4px;font-weight:700">إلى: ' . $e($client['company_name'] ?: $client['email']) . '</p>'
            . '<table style="width:100%;border-collapse:collapse;font-size:14px;margin-top:12px"><tr style="background:#f0f3f8"><th style="padding:9px;text-align:right">البند</th><th style="padding:9px">المبلغ</th></tr>'
            . '<tr><td style="padding:9px;border-top:1px solid #e5e9f0">اشتراك المنصة (خدمات التسويق والحجوزات) عن شهر ' . $e($inv['period']) . '</td><td style="padding:9px;text-align:center;border-top:1px solid #e5e9f0">' . $money($inv['total_amount']) . '</td></tr>'
            . '<tr><td style="padding:9px;border-top:2px solid #1d2433;font-weight:700">الإجمالي</td><td style="padding:9px;text-align:center;border-top:2px solid #1d2433;font-weight:700">' . $money($inv['total_amount']) . '</td></tr></table>'
            . ($inv['note'] ? '<p style="color:#667085;font-size:13px">' . $e($inv['note']) . '</p>' : '')
            . ($brand['support_email'] ? '<p style="color:#667085;font-size:13px">للاستفسار: ' . $e($brand['support_email']) . '</p>' : '')
            . '</div></div></body></html>';
    }

    /** @return array<string,mixed> */
    public function commissionOverview(int $agencyId): array
    {
        $byCurrency = [];
        foreach ($this->db->query(
            'SELECT b.currency, c.status, COALESCE(SUM(c.commission_amount),0) total, COUNT(*) cnt
               FROM agency_commissions c JOIN bookings b ON b.id = c.booking_id
              WHERE c.agency_id = ? GROUP BY b.currency, c.status',
            [$agencyId]
        ) ?: [] as $r) {
            $cur = (string) ($r['currency'] ?: '-');
            $byCurrency[$cur][$r['status']] = ['total' => round((float) $r['total'], 2), 'count' => (int) $r['cnt']];
        }
        $months = $this->db->query(
            "SELECT DATE_FORMAT(c.created_at,'%Y-%m') m, c.status, b.currency, COALESCE(SUM(c.commission_amount),0) total
               FROM agency_commissions c JOIN bookings b ON b.id = c.booking_id
              WHERE c.agency_id = ? AND c.status IN ('pending','paid') AND c.created_at >= DATE_SUB(NOW(), INTERVAL 6 MONTH)
              GROUP BY m, c.status, b.currency ORDER BY m DESC",
            [$agencyId]
        ) ?: [];
        return ['by_currency' => $byCurrency, 'by_month' => $months];
    }

    private function invoiceTotals(int $agencyId): array
    {
        if (!$this->ready()['invoices']) {
            return [];
        }
        $out = [];
        foreach ($this->db->query('SELECT status, currency, COUNT(*) cnt, COALESCE(SUM(total_amount),0) total FROM agency_invoices WHERE agency_id = ? GROUP BY status, currency', [$agencyId]) ?: [] as $r) {
            $out[$r['currency']][$r['status']] = ['count' => (int) $r['cnt'], 'total' => round((float) $r['total'], 2)];
        }
        return $out;
    }

    // ------------------------------------------------------------------ 4) bulk reports

    /**
     * يحط تقرير لكل عميل نشط في الطابور. تكرار الضغط على الزرار لنفس الشهر ما بيزودش حاجة.
     * @return array{ok:bool, error?:string, period?:string, queued?:int, existing?:int, requeued?:int}
     */
    public function enqueueBulk(int $agencyId, string $kind, ?string $period = null, bool $send = false): array
    {
        if (!in_array($kind, self::KINDS, true)) {
            return ['ok' => false, 'error' => 'نوع التقرير غير معروف'];
        }
        if (!$this->ready()['bulk']) {
            return ['ok' => false, 'error' => 'الميزة محتاجة تحديث قاعدة البيانات'];
        }
        $period = $period !== null && preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', $period) ? $period : MonthlyReportService::period()['key'];
        $clients = $this->db->query("SELECT client_user_id FROM agency_clients WHERE agency_id = ? AND status = 'active'", [$agencyId]) ?: [];
        if (!$clients) {
            return ['ok' => false, 'error' => 'مفيش عملاء نشطين'];
        }
        $queued = $existing = $requeued = 0;
        foreach ($clients as $c) {
            $uid = (int) $c['client_user_id'];
            $row = $this->db->query('SELECT id, status, attempts FROM agency_bulk_items WHERE agency_id = ? AND kind = ? AND period = ? AND client_user_id = ?', [$agencyId, $kind, $period, $uid])[0] ?? null;
            if ($row) {
                if ($row['status'] === 'failed' && (int) $row['attempts'] < self::MAX_ATTEMPTS) {
                    $requeued++;
                } else {
                    $existing++;
                    continue; // queued / processing / done / skipped / out of attempts
                }
            } else {
                try {
                    $this->db->query('INSERT INTO agency_bulk_items (agency_id, kind, period, client_user_id, send_to_client, status) VALUES (?, ?, ?, ?, ?, ?)', [$agencyId, $kind, $period, $uid, $send ? 1 : 0, 'queued']);
                    $queued++;
                } catch (Throwable $e) {
                    $existing++; // سباق: اتضاف في نفس اللحظة
                    continue;
                }
            }
            $this->push(['agency_id' => $agencyId, 'client_user_id' => $uid, 'kind' => $kind, 'period' => $period]);
        }
        return ['ok' => true, 'period' => $period, 'queued' => $queued, 'existing' => $existing, 'requeued' => $requeued];
    }

    private function push(array $payload): void
    {
        if ($this->pusher) {
            call_user_func($this->pusher, 'AgencyBulkReportJob', $payload);
            return;
        }
        (new QueueManager())->push('AgencyBulkReportJob', $payload, 'low');
    }

    /** @return array{status:string, error?:string} */
    public function processItem(int $agencyId, int $clientUserId, string $kind, string $period): array
    {
        if (!in_array($kind, self::KINDS, true)) {
            return ['status' => 'skipped', 'error' => 'kind'];
        }
        $claimed = (int) $this->db->query(
            "UPDATE agency_bulk_items SET status = 'processing', attempts = attempts + 1, error = NULL
              WHERE agency_id = ? AND kind = ? AND period = ? AND client_user_id = ? AND attempts < ?
                AND (status IN ('queued','failed') OR (status = 'processing' AND updated_at < (NOW() - INTERVAL 1 HOUR)))",
            [$agencyId, $kind, $period, $clientUserId, self::MAX_ATTEMPTS]
        );
        if ($claimed < 1) {
            return ['status' => 'skipped', 'error' => 'not_claimable'];
        }
        $finish = function (string $status, ?string $err = null, ?string $html = null) use ($agencyId, $kind, $period, $clientUserId) {
            $this->db->query(
                'UPDATE agency_bulk_items SET status = ?, error = ?, result_html = COALESCE(?, result_html) WHERE agency_id = ? AND kind = ? AND period = ? AND client_user_id = ?',
                [$status, $err !== null ? mb_substr($err, 0, 250) : null, $html, $agencyId, $kind, $period, $clientUserId]
            );
        };
        try {
            // الملكية وقت التنفيذ: العميل لازم لسه نشط تحت الوكالة دي
            $link = $this->db->query(
                "SELECT ac.id, u.email FROM agency_clients ac JOIN users u ON u.id = ac.client_user_id WHERE ac.agency_id = ? AND ac.client_user_id = ? AND ac.status = 'active' LIMIT 1",
                [$agencyId, $clientUserId]
            )[0] ?? null;
            if (!$link) {
                $finish('skipped', 'not_an_active_client');
                return ['status' => 'skipped', 'error' => 'not_an_active_client'];
            }
            $html = $this->renderForClient($agencyId, $clientUserId, $kind, $period);
            $finish('done', null, $html);
            $item = $this->db->query('SELECT send_to_client, emailed_at FROM agency_bulk_items WHERE agency_id = ? AND kind = ? AND period = ? AND client_user_id = ?', [$agencyId, $kind, $period, $clientUserId])[0] ?? [];
            if (!empty($item['send_to_client']) && empty($item['emailed_at']) && filter_var($link['email'], FILTER_VALIDATE_EMAIL)) {
                $res = $this->mail((string) $link['email'], $this->subjectFor($agencyId, $kind, $period), $html, $this->brand($agencyId));
                if (!empty($res['success'])) {
                    $this->db->query('UPDATE agency_bulk_items SET emailed_at = NOW() WHERE agency_id = ? AND kind = ? AND period = ? AND client_user_id = ?', [$agencyId, $kind, $period, $clientUserId]);
                } else {
                    $this->db->query('UPDATE agency_bulk_items SET error = ? WHERE agency_id = ? AND kind = ? AND period = ? AND client_user_id = ?', ['email_failed', $agencyId, $kind, $period, $clientUserId]);
                }
            }
            return ['status' => 'done'];
        } catch (Throwable $e) {
            $finish('failed', $e->getMessage());
            return ['status' => 'failed', 'error' => $e->getMessage()];
        }
    }

    private function subjectFor(int $agencyId, string $kind, string $period): string
    {
        $name = $this->brand($agencyId)['sender_name'];
        return ($kind === 'seo_summary' ? '🔎 ملخص السيو - ' : '📊 تقريرك الشهري - ') . $period . ' · ' . $name;
    }

    /** تقرير العميل بهوية الوكالة. بيستخدم نفس حسابات MonthlyReportService (بدون أرقام مخترعة). */
    public function renderForClient(int $agencyId, int $clientUserId, string $kind, string $period): string
    {
        $svc = new MonthlyReportService($this->db);
        $report = $svc->build($clientUserId);
        if ($kind === 'seo_summary') {
            $keep = ['seo_score', 'visitors', 'leads'];
            $report['rows'] = array_values(array_filter($report['rows'], fn ($r) => in_array($r['key'], $keep, true)));
            $report['insights'] = [];
            $report['has_data'] = !empty($report['rows']);
        }
        $b = $this->brand($agencyId);
        return $svc->renderHtml($report, false, '', [
            'name' => $b['name'], 'logo_url' => $b['logo_url'], 'color' => $b['color'],
            'title' => $kind === 'seo_summary' ? ($report['lang'] === 'en' ? '🔎 SEO summary' : '🔎 ملخص السيو') : null,
        ]);
    }

    private function mail(string $to, string $subject, string $html, array $brand): array
    {
        if ($this->sender) {
            return (array) call_user_func($this->sender, $to, $subject, $html, $brand);
        }
        $mailer = new Mailer();
        if (!$mailer->isConfigured()) {
            return ['success' => false, 'error' => 'mail_not_configured'];
        }
        $mailer->configure(['from_name' => $brand['sender_name']]);
        $headers = $brand['support_email'] ? ['Reply-To' => $brand['support_email']] : [];
        return $mailer->context('agency_report')->send($to, '', $subject, $html, $headers);
    }

    /** @return array{items:array<int,array<string,mixed>>, totals:array<string,int>} حالة الدفعة بدون الـ HTML */
    public function bulkStatus(int $agencyId, string $kind, ?string $period = null): array
    {
        $period = $period !== null && preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', $period) ? $period : MonthlyReportService::period()['key'];
        if (!$this->ready()['bulk'] || !in_array($kind, self::KINDS, true)) {
            return ['period' => $period, 'items' => [], 'totals' => []];
        }
        $items = $this->db->query(
            'SELECT i.client_user_id, i.status, i.attempts, i.error, i.emailed_at, i.updated_at, u.company_name, u.email
               FROM agency_bulk_items i JOIN users u ON u.id = i.client_user_id
              WHERE i.agency_id = ? AND i.kind = ? AND i.period = ? ORDER BY i.id',
            [$agencyId, $kind, $period]
        ) ?: [];
        $totals = [];
        foreach ($items as $i) {
            $totals[$i['status']] = ($totals[$i['status']] ?? 0) + 1;
        }
        return ['period' => $period, 'items' => $items, 'totals' => $totals];
    }

    public function bulkResultHtml(int $agencyId, int $clientUserId, string $kind, string $period): ?string
    {
        if (!$this->ready()['bulk']) {
            return null;
        }
        $r = $this->db->query(
            "SELECT result_html FROM agency_bulk_items WHERE agency_id = ? AND client_user_id = ? AND kind = ? AND period = ? AND status = 'done' LIMIT 1",
            [$agencyId, $clientUserId, $kind, $period]
        )[0]['result_html'] ?? null;
        return $r !== null && $r !== '' ? (string) $r : null;
    }
}
