<?php

/**
 * Tourfecto - Post-booking drip (رسائل ما بعد الحجز)
 * @version 1.0.0
 *
 * أربع خطوات يقدر صاحب الحساب يشغّلها/يقفلها ويعدّل نصها (عربي/إنجليزي):
 *   thank_you       شكر بعد تأكيد الحجز
 *   pre_trip        نصايح قبل الرحلة بيوم
 *   review_request  طلب تقييم بعد الرحلة بيوم
 *   next_trip       عرض الرحلة الجاية بعد 30 يوم من الرحلة
 *
 * قواعد ثابتة:
 *   - مقفول افتراضيًا (email_drip_settings.enabled = 0) ويشتغل بس بعد تفعيل صاحب الحساب.
 *   - حجز واحد × خطوة واحدة = صف واحد في email_drip_log (UNIQUE) → مفيش إرسال مكرر
 *     حتى لو الـ cron اتشغّل مرتين أو بالتوازي. الفشل المؤقت بيتعاد (3 محاولات).
 *   - بيقف تلقائيًا: حجز ملغي/no_show، مشترك unsubscribed/bounced، عنوان في
 *     email_suppressions أو القائمة العامة، حساب البريد موقوف. عمره ما يتخطى القوائم دي.
 *   - مفيش بكسل تتبع ولا إعادة كتابة روابط: رابط إلغاء الاشتراك بس.
 *   - الجداول: database/migrations/2026_11_10_000001_email_post_booking_drip.sql.
 *     قبل تشغيلها كل حاجة بترجع "غير جاهز" من غير ما ترمي.
 */
class EmailPostBookingDripService
{
    public const STEP_THANK_YOU = 'thank_you';
    public const STEP_PRE_TRIP = 'pre_trip';
    public const STEP_REVIEW = 'review_request';
    public const STEP_NEXT_TRIP = 'next_trip';

    public const MAX_ATTEMPTS = 3;
    private const PER_USER_LIMIT = 200;

    /** @var object */
    private $db;
    /** @var callable|null fn(int $userId, string $email, string $name, string $subject, string $html): array{success:bool,error?:string} */
    private $sender;
    /** @var callable|null fn(): int */
    private $clock;

    public function __construct($db = null, ?callable $sender = null, ?callable $clock = null)
    {
        $this->db = $db ?? Database::getInstance();
        $this->sender = $sender;
        $this->clock = $clock;
    }

    private function now(): int
    {
        return $this->clock ? (int) call_user_func($this->clock) : time();
    }

    // ============================ Metadata ============================

    public static function stepKeys(): array
    {
        return [self::STEP_THANK_YOU, self::STEP_PRE_TRIP, self::STEP_REVIEW, self::STEP_NEXT_TRIP];
    }

    public static function stepLabels(): array
    {
        return [
            self::STEP_THANK_YOU => 'شكر بعد الحجز',
            self::STEP_PRE_TRIP => 'نصايح قبل الرحلة (قبلها بيوم)',
            self::STEP_REVIEW => 'طلب تقييم (بعد الرحلة بيوم)',
            self::STEP_NEXT_TRIP => 'عرض الرحلة الجاية (بعد 30 يوم)',
        ];
    }

    /** متغيرات متاحة في النصوص */
    public static function variables(): array
    {
        return [
            '{{first_name}}' => 'الاسم الأول', '{{trip_name}}' => 'اسم الرحلة', '{{trip_date}}' => 'تاريخ الرحلة',
            '{{booking_reference}}' => 'مرجع الحجز', '{{company_name}}' => 'اسم شركتك',
            '{{review_url}}' => 'رابط التقييم', '{{next_trip_url}}' => 'رابط الرحلة الجاية',
        ];
    }

    /** القوالب الافتراضية (Arabic/English) — قابلة للتعديل من صاحب الحساب. */
    public static function defaultSteps(): array
    {
        $btn = static fn(string $url, string $label) => '<p style="text-align:center;margin:24px 0;"><a href="' . $url . '" style="display:inline-block;padding:12px 28px;background:#2563eb;color:#ffffff;text-decoration:none;border-radius:8px;font-weight:bold;">' . $label . '</a></p>';
        return [
            self::STEP_THANK_YOU => [
                'enabled' => 1,
                'ar' => ['subject' => 'شكرًا {{first_name}}! حجزك مع {{company_name}} اتأكد',
                    'body' => '<p>أهلًا {{first_name}}،</p><p>شكرًا إنك اخترت {{company_name}}. حجزك لرحلة <strong>{{trip_name}}</strong> يوم {{trip_date}} (مرجع: {{booking_reference}}) اتأكد.</p><p>لو عندك أي سؤال، ردّ على الرسالة دي وهنساعدك.</p>'],
                'en' => ['subject' => 'Thank you {{first_name}}! Your booking with {{company_name}} is confirmed',
                    'body' => '<p>Hi {{first_name}},</p><p>Thank you for choosing {{company_name}}. Your booking for <strong>{{trip_name}}</strong> on {{trip_date}} (ref: {{booking_reference}}) is confirmed.</p><p>If you have any questions, just reply to this email.</p>'],
            ],
            self::STEP_PRE_TRIP => [
                'enabled' => 1,
                'ar' => ['subject' => 'بكرة رحلتك: {{trip_name}} 🌴',
                    'body' => '<p>أهلًا {{first_name}}،</p><p>رحلتك <strong>{{trip_name}}</strong> بكرة ({{trip_date}}). نصايح سريعة:</p><ul><li>خد معاك بطاقتك/جواز السفر وتأكيد الحجز (مرجع {{booking_reference}}).</li><li>البس لبس مريح وخد مياه وواقي شمس.</li><li>وصّل في الميعاد المتفق عليه.</li></ul><p>نتمنالك رحلة جميلة!</p>'],
                'en' => ['subject' => 'Tomorrow: {{trip_name}} 🌴',
                    'body' => '<p>Hi {{first_name}},</p><p>Your trip <strong>{{trip_name}}</strong> is tomorrow ({{trip_date}}). Quick tips:</p><ul><li>Bring your ID/passport and your booking confirmation (ref {{booking_reference}}).</li><li>Wear comfortable clothes and bring water and sunscreen.</li><li>Arrive at the agreed meeting time.</li></ul><p>Have a wonderful trip!</p>'],
            ],
            self::STEP_REVIEW => [
                'enabled' => 1,
                'ar' => ['subject' => 'إزاي كانت رحلتك يا {{first_name}}؟',
                    'body' => '<p>أهلًا {{first_name}}،</p><p>نتمنى رحلة <strong>{{trip_name}}</strong> تكون عجبتك. رأيك مهم جدًا لينا ولغيرك من المسافرين، ويخدك دقيقة واحدة بس.</p>' . $btn('{{review_url}}', 'اكتب تقييمك')],
                'en' => ['subject' => 'How was your trip, {{first_name}}?',
                    'body' => '<p>Hi {{first_name}},</p><p>We hope you enjoyed <strong>{{trip_name}}</strong>. Your feedback means a lot to us and to other travelers, and it takes just a minute.</p>' . $btn('{{review_url}}', 'Leave a review')],
            ],
            self::STEP_NEXT_TRIP => [
                'enabled' => 1,
                'ar' => ['subject' => '{{first_name}}، جاهز لرحلتك الجاية؟',
                    'body' => '<p>أهلًا {{first_name}}،</p><p>عدّى شهر على رحلتك معانا، وعندنا رحلات جديدة ممكن تعجبك. شوف الجديد واحجز بدري عشان تلاقي أحسن مواعيد.</p>' . $btn('{{next_trip_url}}', 'شوف الرحلات')],
                'en' => ['subject' => '{{first_name}}, ready for your next trip?',
                    'body' => '<p>Hi {{first_name}},</p><p>It has been a month since your trip with us, and we have new trips you might love. Take a look and book early to get the best dates.</p>' . $btn('{{next_trip_url}}', 'See trips')],
            ],
        ];
    }

    // ============================ Settings ============================

    /** @return array{enabled:int,review_url:string,next_trip_url:string,steps:array,ready:bool} */
    public function settings(int $userId): array
    {
        $defaults = self::defaultSteps();
        $row = null;
        $ready = true;
        try {
            $row = $this->db->query("SELECT * FROM email_drip_settings WHERE user_id = ? LIMIT 1", [$userId])[0] ?? null;
        } catch (\Throwable $e) {
            $ready = false;
        }
        $saved = $row ? (json_decode((string) ($row['steps_json'] ?? ''), true) ?: []) : [];
        $steps = [];
        foreach ($defaults as $key => $def) {
            $s = is_array($saved[$key] ?? null) ? $saved[$key] : [];
            $steps[$key] = [
                'enabled' => array_key_exists('enabled', $s) ? (int) !empty($s['enabled']) : (int) $def['enabled'],
                'ar' => [
                    'subject' => $this->textOr($s['ar']['subject'] ?? null, $def['ar']['subject']),
                    'body' => $this->textOr($s['ar']['body'] ?? null, $def['ar']['body']),
                ],
                'en' => [
                    'subject' => $this->textOr($s['en']['subject'] ?? null, $def['en']['subject']),
                    'body' => $this->textOr($s['en']['body'] ?? null, $def['en']['body']),
                ],
            ];
        }
        return [
            'enabled' => $row ? (int) $row['enabled'] : 0,
            'review_url' => (string) ($row['review_url'] ?? ''),
            'next_trip_url' => (string) ($row['next_trip_url'] ?? ''),
            'steps' => $steps,
            'ready' => $ready,
        ];
    }

    private function textOr($value, string $fallback): string
    {
        return is_string($value) && trim($value) !== '' ? $value : $fallback;
    }

    /**
     * حفظ الإعدادات. $in: enabled, review_url, next_trip_url, steps{key:{enabled,ar{subject,body},en{...}}}
     * @return array{success:bool,error?:string,settings?:array}
     */
    public function saveSettings(int $userId, array $in): array
    {
        $current = $this->settings($userId);
        if (!$current['ready']) {
            return ['success' => false, 'error' => 'شغّل migration 2026_11_10_000001_email_post_booking_drip.sql الأول'];
        }
        $enabled = array_key_exists('enabled', $in) ? (int) !empty($in['enabled']) : $current['enabled'];
        $urls = [];
        foreach (['review_url', 'next_trip_url'] as $k) {
            $v = array_key_exists($k, $in) ? trim((string) $in[$k]) : $current[$k];
            if ($v !== '' && (!preg_match('#^https?://#i', $v) || !filter_var($v, FILTER_VALIDATE_URL) || strlen($v) > 500)) {
                return ['success' => false, 'error' => 'الرابط لازم يبدأ بـ http:// أو https://'];
            }
            $urls[$k] = $v;
        }
        $steps = $current['steps'];
        foreach ((array) ($in['steps'] ?? []) as $key => $s) {
            if (!in_array($key, self::stepKeys(), true) || !is_array($s)) {
                continue;
            }
            if (array_key_exists('enabled', $s)) {
                $steps[$key]['enabled'] = (int) !empty($s['enabled']);
            }
            foreach (['ar', 'en'] as $lang) {
                foreach (['subject', 'body'] as $field) {
                    if (isset($s[$lang][$field]) && is_string($s[$lang][$field])) {
                        $value = $field === 'body' ? self::sanitizeBody($s[$lang][$field]) : trim(strip_tags($s[$lang][$field]));
                        if ($value === '') {
                            return ['success' => false, 'error' => 'الموضوع والنص مينفعش يبقوا فاضيين'];
                        }
                        if (mb_strlen($value) > ($field === 'body' ? 20000 : 200)) {
                            return ['success' => false, 'error' => 'النص أطول من المسموح'];
                        }
                        $steps[$key][$lang][$field] = $value;
                    }
                }
            }
        }
        try {
            $this->db->query(
                "INSERT INTO email_drip_settings (user_id, enabled, review_url, next_trip_url, steps_json)
                 VALUES (?, ?, ?, ?, ?)
                 ON DUPLICATE KEY UPDATE enabled = VALUES(enabled), review_url = VALUES(review_url),
                    next_trip_url = VALUES(next_trip_url), steps_json = VALUES(steps_json)",
                [$userId, $enabled, $urls['review_url'] ?: null, $urls['next_trip_url'] ?: null, json_encode($steps, JSON_UNESCAPED_UNICODE)]
            );
        } catch (\Throwable $e) {
            return ['success' => false, 'error' => 'تعذر الحفظ'];
        }
        return ['success' => true, 'settings' => $this->settings($userId)];
    }

    /** يسمح بوسوم بسيطة بس، ويشيل أي javascript:/data: من الروابط. */
    public static function sanitizeBody(string $html): string
    {
        $html = strip_tags($html, '<p><br><b><strong><i><em><u><a><ul><ol><li><h1><h2><h3><div><span>');
        $html = preg_replace('/\s+on[a-z]+\s*=\s*("[^"]*"|\'[^\']*\'|[^\s>]+)/i', '', $html) ?? $html;
        $html = preg_replace_callback('/href\s*=\s*(["\'])(.*?)\1/is', static function ($m) {
            $url = trim(html_entity_decode($m[2], ENT_QUOTES | ENT_HTML5, 'UTF-8'));
            $ok = preg_match('#^(https?://|mailto:|\{\{[a-z_]+\}\})#i', $url) === 1;
            return $ok ? $m[0] : 'href="#"';
        }, $html) ?? $html;
        return trim($html);
    }

    // ============================ Rendering ============================

    /** @return array{subject:string,html:string} */
    public function render(int $userId, string $stepKey, string $lang, array $vars, string $unsubscribeUrl, ?array $settings = null): array
    {
        $settings = $settings ?? $this->settings($userId);
        $lang = $lang === 'en' ? 'en' : 'ar';
        $tpl = $settings['steps'][$stepKey][$lang] ?? self::defaultSteps()[$stepKey][$lang];
        $vars['review_url'] = $settings['review_url'] ?? '';
        $vars['next_trip_url'] = $settings['next_trip_url'] ?? '';
        $renderer = new EmailRenderer();
        $data = [
            'name' => $vars['name'] ?? '',
            'first_name' => $vars['first_name'] ?? '',
            'email' => $vars['email'] ?? '',
            'company_name' => $vars['company_name'] ?? '',
            'lang' => $lang,
            'unsubscribe_url' => $unsubscribeUrl,
            'attributes' => [
                'trip_name' => $vars['trip_name'] ?? '', 'trip_date' => $vars['trip_date'] ?? '',
                'booking_reference' => $vars['booking_reference'] ?? '',
                'review_url' => $vars['review_url'], 'next_trip_url' => $vars['next_trip_url'],
            ],
        ];
        $subject = trim(html_entity_decode($renderer->personalize($tpl['subject'], $data), ENT_QUOTES | ENT_HTML5, 'UTF-8'));
        $body = $renderer->personalize($tpl['body'], $data);
        $dir = $lang === 'en' ? 'ltr' : 'rtl';
        $footer = '<div style="text-align:center;font-size:11px;color:#9ca3af;padding:16px 0;">'
            . ($lang === 'en' ? 'No longer want to receive these emails? ' : 'لم تعد ترغب في استلام هذه الرسائل؟ ')
            . '<a href="' . htmlspecialchars($unsubscribeUrl, ENT_QUOTES, 'UTF-8') . '" style="color:#6b7280;">'
            . ($lang === 'en' ? 'Unsubscribe' : 'إلغاء الاشتراك') . '</a></div>';
        $html = '<!DOCTYPE html><html lang="' . $lang . '" dir="' . $dir . '"><head><meta charset="UTF-8">'
            . '<meta name="viewport" content="width=device-width, initial-scale=1.0"></head>'
            . '<body style="margin:0;padding:0;background-color:#f3f4f6;">'
            . '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="background-color:#f3f4f6;padding:24px 0;"><tr><td align="center">'
            . '<table role="presentation" width="600" cellpadding="0" cellspacing="0" style="max-width:600px;width:100%;background-color:#ffffff;border-radius:12px;">'
            . '<tr><td dir="' . $dir . '" style="padding:28px 32px;font-family:Arial,Helvetica,sans-serif;font-size:15px;line-height:1.8;color:#111827;text-align:' . ($lang === 'en' ? 'left' : 'right') . ';">'
            . $body . '</td></tr></table>' . $footer . '</td></tr></table></body></html>';
        return ['subject' => $subject, 'html' => $html];
    }

    /** معاينة بقيم تجريبية (لا تلمس أي عميل حقيقي). */
    public function preview(int $userId, string $stepKey, string $lang): ?array
    {
        if (!in_array($stepKey, self::stepKeys(), true)) {
            return null;
        }
        return $this->render($userId, $stepKey, $lang, [
            'name' => 'Sara Ahmed', 'first_name' => 'Sara', 'email' => 'sara@example.test', 'company_name' => 'Your Company',
            'trip_name' => $lang === 'en' ? 'Red Sea snorkeling day' : 'رحلة سنوركلينج البحر الأحمر',
            'trip_date' => date('Y-m-d', $this->now() + 86400), 'booking_reference' => 'TF-DEMO01',
        ], 'https://example.test/unsubscribe/preview');
    }

    // ============================ Processing (cron) ============================

    /**
     * @return array{users:int,sent:int,skipped:int,failed:int,ready:bool}
     */
    public function processDue(): array
    {
        $out = ['users' => 0, 'sent' => 0, 'skipped' => 0, 'failed' => 0, 'ready' => true];
        try {
            $users = $this->db->query("SELECT user_id FROM email_drip_settings WHERE enabled = 1");
        } catch (\Throwable $e) {
            $out['ready'] = false;
            return $out;
        }
        foreach ($users as $u) {
            $out['users']++;
            $r = $this->processUser((int) $u['user_id']);
            foreach (['sent', 'skipped', 'failed'] as $k) {
                $out[$k] += $r[$k];
            }
        }
        return $out;
    }

    /** @return array{sent:int,skipped:int,failed:int} */
    public function processUser(int $userId): array
    {
        $out = ['sent' => 0, 'skipped' => 0, 'failed' => 0];
        $settings = $this->settings($userId);
        if (!$settings['enabled'] || !$settings['ready'] || $this->accountPaused($userId)) {
            return $out;
        }
        foreach (self::stepKeys() as $step) {
            if (empty($settings['steps'][$step]['enabled'])) {
                continue;
            }
            if ($step === self::STEP_REVIEW && $settings['review_url'] === '') {
                continue; // مفيش رابط تقييم: ما نبعتش رسالة بزر مكسور (من غير ما نحرق الحجز)
            }
            if ($step === self::STEP_NEXT_TRIP && $settings['next_trip_url'] === '') {
                continue;
            }
            try {
                $bookings = $this->dueBookings($userId, $step);
            } catch (\Throwable $e) {
                continue;
            }
            foreach ($bookings as $booking) {
                $r = $this->deliver($userId, $step, $booking, $settings);
                if (isset($out[$r])) {
                    $out[$r]++;
                }
            }
        }
        return $out;
    }

    /** الحجوزات المستحقة للخطوة (قبل استبعاد اللي اتبعتلهم — ده بيتم بالـ UNIQUE log). */
    public function dueBookings(int $userId, string $step): array
    {
        $today = strtotime(date('Y-m-d', $this->now()) . ' 00:00:00');
        $d = static fn(int $days) => date('Y-m-d', $today + $days * 86400);
        $endExpr = $this->hasEndDate() ? 'COALESCE(b.end_date, b.start_date)' : 'b.start_date';
        $base = "SELECT b.*, p.name AS product_name FROM bookings b
                 LEFT JOIN crm_products p ON p.id = b.product_id AND p.user_id = b.user_id
                 WHERE b.user_id = ? AND b.customer_email IS NOT NULL AND b.customer_email != ''
                   AND NOT EXISTS (SELECT 1 FROM email_drip_log l WHERE l.booking_id = b.id AND l.step_key = ? AND l.status IN ('sent','skipped','sending')
                                   OR l.booking_id = b.id AND l.step_key = ? AND l.status = 'failed' AND l.attempts >= " . self::MAX_ATTEMPTS . ")";
        $args = [$userId, $step, $step];
        switch ($step) {
            case self::STEP_THANK_YOU:
                $sql = $base . " AND b.status IN ('confirmed','completed') AND b.created_at >= ?";
                $args[] = date('Y-m-d H:i:s', $this->now() - 5 * 86400);
                break;
            case self::STEP_PRE_TRIP:
                $sql = $base . " AND b.status = 'confirmed' AND b.start_date = ?";
                $args[] = $d(1);
                break;
            case self::STEP_REVIEW:
                $sql = $base . " AND b.status IN ('confirmed','completed') AND {$endExpr} BETWEEN ? AND ?";
                array_push($args, $d(-3), $d(-1));
                break;
            case self::STEP_NEXT_TRIP:
                $sql = $base . " AND b.status IN ('confirmed','completed') AND {$endExpr} BETWEEN ? AND ?";
                array_push($args, $d(-37), $d(-30));
                break;
            default:
                return [];
        }
        return $this->db->query($sql . " ORDER BY b.id ASC LIMIT " . self::PER_USER_LIMIT, $args);
    }

    private function hasEndDate(): bool
    {
        static $cache = null;
        if ($cache === null) {
            try {
                $cache = !empty($this->db->query("SHOW COLUMNS FROM bookings LIKE 'end_date'"));
            } catch (\Throwable $e) {
                $cache = false;
            }
        }
        return $cache;
    }

    private function accountPaused(int $userId): bool
    {
        try {
            $row = $this->db->query("SELECT status FROM email_account_limits WHERE user_id = ? LIMIT 1", [$userId])[0] ?? null;
            return $row && (string) $row['status'] !== 'active';
        } catch (\Throwable $e) {
            return false;
        }
    }

    /**
     * يعالج حجز واحد لخطوة واحدة. بيرجّع sent | skipped | failed | duplicate.
     */
    public function deliver(int $userId, string $step, array $booking, array $settings): string
    {
        $bookingId = (int) $booking['id'];
        $email = strtolower(trim((string) ($booking['customer_email'] ?? '')));
        if ((int) ($booking['user_id'] ?? 0) !== $userId) {
            return 'skipped'; // دفاع: حجز مش بتاع الحساب ده
        }
        // حد التكرار العام (إيميل تلقائي واحد لكل شخص كل 24 ساعة عبر الوصفات + الرسائل دي + الحملات): نأجّل من غير ما نحرق الخطوة
        if (class_exists('AutomationRecipeGuard') && $email !== '') {
            try {
                if ((new AutomationRecipeGuard($this->db))->capBlockedUntil($userId, $email) !== null) {
                    return 'deferred';
                }
            } catch (\Throwable $e) {
                // الفحص ماينفعش يوقف الرسالة لو فشل
            }
        }
        $logId = $this->claim($userId, $bookingId, $step, $email);
        if ($logId <= 0) {
            return 'duplicate';
        }

        // حالة الحجز دلوقتي (ممكن اتلغى بعد ما اتجاب)
        $fresh = $this->db->query("SELECT status FROM bookings WHERE id = ? AND user_id = ? LIMIT 1", [$bookingId, $userId])[0] ?? null;
        $allowed = $step === self::STEP_PRE_TRIP ? ['confirmed'] : ['confirmed', 'completed'];
        if (!$fresh || !in_array((string) $fresh['status'], $allowed, true)) {
            return $this->finish($logId, 'skipped', 'booking_not_active');
        }
        if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
            return $this->finish($logId, 'skipped', 'invalid_email');
        }
        if ($this->isBlocked($userId, $email)) {
            return $this->finish($logId, 'skipped', 'suppressed');
        }
        if ($step === self::STEP_NEXT_TRIP && $this->hasUpcomingBooking($userId, $email, $bookingId)) {
            return $this->finish($logId, 'skipped', 'has_upcoming_booking');
        }

        $sub = $this->subscriber($userId, $email);
        if ($sub === null) {
            if ($step === self::STEP_NEXT_TRIP) {
                return $this->finish($logId, 'skipped', 'not_a_subscriber'); // عرض تسويقي: لازم مشترك فعلي
            }
            $sub = $this->createSubscriber($userId, $email, (string) ($booking['customer_name'] ?? ''));
            if ($sub === null) {
                return $this->finish($logId, 'failed', 'subscriber_create_failed');
            }
        }
        if ((string) $sub['status'] !== 'subscribed') {
            return $this->finish($logId, 'skipped', 'subscriber_' . $sub['status']);
        }

        $name = trim((string) ($sub['name'] ?? '')) !== '' ? (string) $sub['name'] : (string) ($booking['customer_name'] ?? '');
        $first = $name !== '' ? mb_substr($name, 0, mb_strpos($name . ' ', ' ')) : '';
        $company = (string) ($this->db->query("SELECT company_name FROM users WHERE id = ? LIMIT 1", [$userId])[0]['company_name'] ?? '');
        $base = rtrim(defined('APP_URL') ? APP_URL : 'https://tourfecto.pro', '/');
        $rendered = $this->render($userId, $step, ($sub['language'] ?? '') === 'en' ? 'en' : 'ar', [
            'name' => $name, 'first_name' => $first, 'email' => $email, 'company_name' => $company,
            'trip_name' => (string) ($booking['product_name'] ?? ''), 'trip_date' => (string) ($booking['start_date'] ?? ''),
            'booking_reference' => (string) ($booking['booking_reference'] ?? ''),
        ], $base . '/api/email-marketing/unsubscribe/' . rawurlencode((string) $sub['unsubscribe_token']), $settings);

        try {
            $res = $this->send($userId, $email, $name, $rendered['subject'], $rendered['html']);
        } catch (\Throwable $e) {
            $res = ['success' => false, 'error' => $e->getMessage()];
        }
        if (!empty($res['success'])) {
            return $this->finish($logId, 'sent', null);
        }
        $error = substr((string) ($res['error'] ?? 'send_failed'), 0, 500);
        $class = EmailReputationGuard::classifyError($error);
        if (EmailReputationGuard::isHardBounce($class)) {
            try {
                (new ContactManagementService())->recordDeliveryIssue($userId, $email, 'bounce', $error);
            } catch (\Throwable $e) {
                // التسجيل ما يكسرش الدورة
            }
            return $this->finish($logId, 'failed', 'hard_bounce', true);
        }
        return $this->finish($logId, 'failed', $error, $class !== EmailReputationGuard::CLASS_TEMPORARY && $class !== EmailReputationGuard::CLASS_UNKNOWN);
    }

    /** @return array{success:bool,error?:string} */
    private function send(int $userId, string $email, string $name, string $subject, string $html): array
    {
        if ($this->sender) {
            return (array) call_user_func($this->sender, $userId, $email, $name, $subject, $html);
        }
        $mailer = (new SmtpSettingsService())->mailerForUser($userId);
        return (array) $mailer->send($email, $name, $subject, $html);
    }

    /** يحجز (حجز، خطوة). صفر = اتبعت/بيتبعت قبل كده أو استنفد المحاولات. */
    private function claim(int $userId, int $bookingId, string $step, string $email): int
    {
        $pdo = $this->db->getConnection();
        $ins = $pdo->prepare("INSERT IGNORE INTO email_drip_log (user_id, booking_id, step_key, email, status) VALUES (?, ?, ?, ?, 'sending')");
        $ins->execute([$userId, $bookingId, $step, $email]);
        if ($ins->rowCount() === 1) {
            return (int) $pdo->lastInsertId();
        }
        // إعادة محاولة فشل مؤقت (ذرّي: مين ياخد الصف أول بس هو اللي يكمّل)
        $up = $pdo->prepare("UPDATE email_drip_log SET status = 'sending', attempts = attempts + 1
                             WHERE booking_id = ? AND step_key = ? AND status = 'failed' AND attempts < " . self::MAX_ATTEMPTS . " AND reason != 'hard_bounce'");
        $up->execute([$bookingId, $step]);
        if ($up->rowCount() === 1) {
            $row = $this->db->query("SELECT id FROM email_drip_log WHERE booking_id = ? AND step_key = ? LIMIT 1", [$bookingId, $step])[0] ?? null;
            return $row ? (int) $row['id'] : 0;
        }
        return 0;
    }

    private function finish(int $logId, string $status, ?string $reason, bool $final = false): string
    {
        $attemptsSql = $final ? ', attempts = ' . self::MAX_ATTEMPTS : '';
        $this->db->query(
            "UPDATE email_drip_log SET status = ?, reason = ?, sent_at = " . ($status === 'sent' ? 'NOW()' : 'NULL') . "{$attemptsSql} WHERE id = ?",
            [$status, $reason, $logId]
        );
        return $status;
    }

    /** ممنوع: suppression الحساب أو القائمة العامة. */
    public function isBlocked(int $userId, string $email): bool
    {
        $email = strtolower(trim($email));
        try {
            if (!empty($this->db->query("SELECT id FROM email_suppressions WHERE user_id = ? AND email = ? LIMIT 1", [$userId, $email]))) {
                return true;
            }
        } catch (\Throwable $e) {
            // الجدول ناقص: نكمل على حالة المشترك
        }
        try {
            if (!empty($this->db->query(
                "SELECT 1 AS x FROM email_global_suppressions gs WHERE (gs.kind = 'email' AND gs.value = ?) OR (gs.kind = 'domain' AND gs.value = SUBSTRING_INDEX(?, '@', -1)) LIMIT 1",
                [$email, $email]
            ))) {
                return true;
            }
        } catch (\Throwable $e) {
        }
        return false;
    }

    private function hasUpcomingBooking(int $userId, string $email, int $exceptBookingId): bool
    {
        $row = $this->db->query(
            "SELECT id FROM bookings WHERE user_id = ? AND customer_email = ? AND id != ? AND status IN ('pending','confirmed') AND start_date >= ? LIMIT 1",
            [$userId, $email, $exceptBookingId, date('Y-m-d', $this->now())]
        );
        return !empty($row);
    }

    private function subscriber(int $userId, string $email): ?array
    {
        return $this->db->query("SELECT * FROM email_subscribers WHERE user_id = ? AND email = ? LIMIT 1", [$userId, $email])[0] ?? null;
    }

    private function createSubscriber(int $userId, string $email, string $name): ?array
    {
        try {
            $this->db->query(
                "INSERT IGNORE INTO email_subscribers (user_id, email, name, status, unsubscribe_token, source) VALUES (?, ?, ?, 'subscribed', ?, 'booking_drip')",
                [$userId, $email, $name !== '' ? $name : null, bin2hex(random_bytes(24))]
            );
        } catch (\Throwable $e) {
            return null;
        }
        return $this->subscriber($userId, $email);
    }

    /** ملخص للوحة التحكم: عدد المرسل/المتخطى لكل خطوة (آخر 30 يوم). */
    public function stats(int $userId): array
    {
        try {
            return $this->db->query(
                "SELECT step_key, status, COUNT(*) AS n FROM email_drip_log WHERE user_id = ? AND created_at >= ? GROUP BY step_key, status",
                [$userId, date('Y-m-d H:i:s', $this->now() - 30 * 86400)]
            );
        } catch (\Throwable $e) {
            return [];
        }
    }
}
