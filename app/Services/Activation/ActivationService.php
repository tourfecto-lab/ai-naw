<?php

/**
 * Tourfecto - تفعيل العميل الجديد
 *
 * 1) نوع النشاط (مشغّل رحلات / فندق / مطعم / وكالة / غير ذلك) بيتخزن على الحساب ويحدد الخطوات والافتراضيات.
 * 2) قايمة التفعيل: 5 خطوات (موقع، أول مقال، أول حجز/عميل، قناة تواصل، الملف الشخصي)
 *    وكل خطوة بتتعلّم «خلصت» لوحدها من بيانات الحساب الحقيقية - مفيش حالة منفصلة بتتخزن.
 * 3) إيميلات التفعيل (يوم 1 و3 و7 و14): مرة واحدة لكل عميل لكل مرحلة، للإيميلات المؤكدة بس،
 *    وبتذكر الخطوات الناقصة بس، وبتقف لما العميل يتفعّل أو يلغي الاشتراك.
 *
 * الجداول بتتعمل لوحدها (CREATE TABLE IF NOT EXISTS) لو الـ migration لسه ماتطبّقتش على السيرفر.
 */
class ActivationService
{
    public const TYPES = ['tour_operator', 'hotel', 'restaurant', 'agency', 'other'];
    public const MILESTONES = [1, 3, 7, 14];
    /** أقصى تأخير مسموح بعد ميعاد المرحلة (أيام) قبل ما نعتبرها فاتت ومنبعتش إيميل قديم */
    private const GRACE_DAYS = 2;

    private Database $db;
    private static bool $schemaChecked = false;

    public function __construct(?Database $db = null)
    {
        $this->db = $db ?: Database::getInstance();
        $this->ensureSchema();
    }

    // ------------------------------------------------------------------ الجداول

    private function ensureSchema(): void
    {
        if (self::$schemaChecked) {
            return;
        }
        try {
            $this->db->exec('CREATE TABLE IF NOT EXISTS user_activation (
                user_id INT(11) NOT NULL, business_type VARCHAR(30) NULL DEFAULT NULL, unsub_token CHAR(40) NOT NULL,
                emails_unsubscribed_at DATETIME NULL DEFAULT NULL, activated_at DATETIME NULL DEFAULT NULL,
                created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP, PRIMARY KEY (user_id), UNIQUE KEY uniq_unsub_token (unsub_token)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4');
            $this->db->exec("CREATE TABLE IF NOT EXISTS activation_emails (
                id INT(11) NOT NULL AUTO_INCREMENT, user_id INT(11) NOT NULL, milestone SMALLINT NOT NULL,
                status VARCHAR(12) NOT NULL DEFAULT 'sending', sent_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
                PRIMARY KEY (id), UNIQUE KEY uniq_user_milestone (user_id, milestone)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
        } catch (Throwable $e) {
            error_log('[ActivationService] ensureSchema: ' . $e->getMessage());
        }
        self::$schemaChecked = true;
    }

    private function ownerId(int $userId): int
    {
        try {
            return (int) ($this->db->query('SELECT COALESCE(NULLIF(owner_user_id, 0), id) AS o FROM users WHERE id = ? LIMIT 1', [$userId])[0]['o'] ?? $userId);
        } catch (Throwable $e) {
            return $userId;
        }
    }

    private function row(int $ownerId): array
    {
        $r = $this->db->query('SELECT * FROM user_activation WHERE user_id = ? LIMIT 1', [$ownerId]);
        if ($r) {
            return $r[0];
        }
        try {
            $this->db->query('INSERT INTO user_activation (user_id, unsub_token) VALUES (?, ?)', [$ownerId, bin2hex(random_bytes(20))]);
        } catch (Throwable $e) {
            // سباق مع طلب تاني: هنقرا اللي اتسجّل
        }
        return $this->db->query('SELECT * FROM user_activation WHERE user_id = ? LIMIT 1', [$ownerId])[0] ?? [];
    }

    // ------------------------------------------------------------------ نوع النشاط

    public static function isValidType(string $type): bool
    {
        return in_array($type, self::TYPES, true);
    }

    public function businessType(int $userId): ?string
    {
        try {
            $t = $this->row($this->ownerId($userId))['business_type'] ?? null;
            return $t && self::isValidType((string) $t) ? (string) $t : null;
        } catch (Throwable $e) {
            return null;
        }
    }

    public function setBusinessType(int $userId, string $type): bool
    {
        if (!self::isValidType($type)) {
            return false;
        }
        $owner = $this->ownerId($userId);
        $this->row($owner);
        $this->db->query('UPDATE user_activation SET business_type = ? WHERE user_id = ?', [$type, $owner]);
        // الافتراضي: مجال النشاط في إعدادات الـ Workspace لو لسه فاضي
        try {
            $this->db->query("UPDATE users SET industry = ? WHERE id = ? AND (industry IS NULL OR industry = '')", [self::defaults($type)['industry'], $owner]);
        } catch (Throwable $e) {
        }
        return true;
    }

    /** افتراضيات كل نوع نشاط: مجال المعالج، ومثال لأول مقال */
    public static function defaults(string $type): array
    {
        $map = [
            'tour_operator' => ['industry' => 'tours', 'wizard_industry' => 'tours', 'article_idea' => ['أفضل وقت لزيارة وجهتك السياحية', 'Best time to visit your destination']],
            'hotel' => ['industry' => 'hotel', 'wizard_industry' => 'hotel', 'article_idea' => ['أحسن الحاجات تعملها حوالين فندقك', 'Best things to do around your hotel']],
            'restaurant' => ['industry' => 'restaurant', 'wizard_industry' => 'other', 'article_idea' => ['إزاي تحجز ترابيزة وإيه الأطباق اللي لازم تجربها', 'How to book a table and the dishes you must try']],
            'agency' => ['industry' => 'travel_agency', 'wizard_industry' => 'travel_agency', 'article_idea' => ['دليل التخطيط لرحلتك الأولى مع وكالتنا', 'Your guide to planning a first trip with our agency']],
            'other' => ['industry' => 'other', 'wizard_industry' => 'other', 'article_idea' => ['أهم أسئلة عملائنا وإجاباتها', 'Our customers most common questions answered']],
        ];
        return $map[$type] ?? $map['other'];
    }

    public static function typeLabels(string $lang): array
    {
        $ar = $lang === 'ar';
        return [
            'tour_operator' => ['icon' => '🧳', 'label' => $ar ? 'مشغّل رحلات / شركة سياحة' : 'Tour operator', 'hint' => $ar ? 'رحلات وجولات وحجز أونلاين' : 'Trips, tours and online booking'],
            'hotel' => ['icon' => '🏨', 'label' => $ar ? 'فندق / إقامة' : 'Hotel / stay', 'hint' => $ar ? 'غرف وإقامة وحجوزات' : 'Rooms, stays and reservations'],
            'restaurant' => ['icon' => '🍽️', 'label' => $ar ? 'مطعم / كافيه' : 'Restaurant / café', 'hint' => $ar ? 'حجز ترابيز وقائمة وتقييمات' : 'Table bookings, menu and reviews'],
            'agency' => ['icon' => '🏢', 'label' => $ar ? 'وكالة تسويق / سفر' : 'Agency', 'hint' => $ar ? 'بتدير أكتر من عميل' : 'You manage several clients'],
            'other' => ['icon' => '✨', 'label' => $ar ? 'نشاط تاني' : 'Other business', 'hint' => $ar ? 'أي نشاط محلي' : 'Any local business'],
        ];
    }

    // ------------------------------------------------------------------ قايمة التفعيل

    private function count(string $sql, array $args): int
    {
        try {
            return (int) ($this->db->query($sql, $args)[0]['c'] ?? 0);
        } catch (Throwable $e) {
            return 0;
        }
    }

    /**
     * @return array{type:?string,steps:array<int,array>,done:int,total:int,percent:int,activated:bool,next:?array}
     */
    public function checklist(int $userId, string $lang = 'ar'): array
    {
        $owner = $this->ownerId($userId);
        $type = $this->businessType($userId);
        $ar = $lang === 'ar';
        $t = static fn (string $a, string $e) => $ar ? $a : $e;

        $has = [
            'site' => $this->count('SELECT COUNT(*) AS c FROM websites WHERE user_id = ?', [$owner]) + $this->count('SELECT COUNT(*) AS c FROM generated_websites WHERE user_id = ?', [$owner]) > 0,
            'article' => $this->count('SELECT COUNT(*) AS c FROM ai_articles WHERE user_id = ?', [$owner]) > 0,
            'booking' => $this->count('SELECT COUNT(*) AS c FROM bookings WHERE user_id = ?', [$owner]) > 0,
            'lead' => $this->count('SELECT COUNT(*) AS c FROM crm_leads l JOIN crm_contacts ct ON ct.id = l.contact_id WHERE ct.user_id = ?', [$owner]) > 0,
            'channel' => $this->count("SELECT COUNT(*) AS c FROM platform_connections WHERE user_id = ? AND status = 'connected' AND platform IN ('whatsapp_cloud','ultramsg','whatsapp_qr','whatsapp','facebook','instagram','messenger','telegram')", [$owner]) > 0,
        ];
        $profile = false;
        try {
            $u = $this->db->query('SELECT first_name, company_name, phone FROM users WHERE id = ? LIMIT 1', [$userId])[0] ?? [];
            $profile = trim((string) ($u['first_name'] ?? '')) !== '' && trim((string) ($u['company_name'] ?? '')) !== '' && trim((string) ($u['phone'] ?? '')) !== '';
        } catch (Throwable $e) {
        }

        $kind = $type ?? 'other';
        $firstLabel = [
            'hotel' => [$t('استقبل أول حجز أو استفسار حجز', 'Get your first reservation or enquiry'), $t('حجز أو استفسار بيتسجل في ثانية ويوصله متابعة.', 'A reservation or enquiry is recorded in seconds and followed up.'), '/bookings'],
            'restaurant' => [$t('استقبل أول حجز ترابيزة أو عميل', 'Get your first table booking or lead'), $t('حجز ترابيزة بيتسجل ويوصل تذكير للضيف.', 'A table booking is recorded and the guest gets a reminder.'), '/bookings'],
            'agency' => [$t('سجّل أول عميل محتمل', 'Record your first lead'), $t('كل استفسار بيدخل الـ CRM ويتتابع لوحده.', 'Every enquiry lands in the CRM and gets followed up.'), '/crm'],
        ][$kind] ?? [$t('سجّل أو استقبل أول حجز أو عميل', 'Record or receive your first booking or lead'), $t('حجز تليفون أو واتساب بيتسجل في ثانية.', 'A phone or WhatsApp booking is recorded in seconds.'), '/bookings'];

        $steps = [
            ['key' => 'site', 'done' => $has['site'], 'icon' => '🌐', 'label' => $t('ضيف موقعك', 'Add your website'), 'hint' => $t('عشان السيو والحجز الأونلاين يشتغلوا عليه.', 'So SEO and online booking can work on it.'), 'link' => '/website-builder', 'button' => $t('ضيف الموقع', 'Add website')],
            ['key' => 'article', 'done' => $has['article'], 'icon' => '✍️', 'label' => $t('ولّد أول مقال', 'Create your first article'), 'hint' => $t('فكرة مقترحة: ', 'Suggested idea: ') . self::defaults($kind)['article_idea'][$ar ? 0 : 1], 'link' => '/articles', 'button' => $t('اكتب المقال', 'Write article')],
            ['key' => 'first_booking_or_lead', 'done' => $has['booking'] || $has['lead'], 'icon' => '📅', 'label' => $firstLabel[0], 'hint' => $firstLabel[1], 'link' => $firstLabel[2], 'button' => $t('ابدأ', 'Start')],
            ['key' => 'channel', 'done' => $has['channel'], 'icon' => '💬', 'label' => $t('اربط قناة تواصل (واتساب أو ماسنجر)', 'Connect a chat channel (WhatsApp or Messenger)'), 'hint' => $t('الشات الذكي يرد على عملائك 24 ساعة.', 'The AI chat answers your customers 24/7.'), 'link' => '/integrations', 'button' => $t('اربط القناة', 'Connect')],
            ['key' => 'profile', 'done' => $profile, 'icon' => '👤', 'label' => $t('كمّل ملفك الشخصي', 'Complete your profile'), 'hint' => $t('الاسم واسم الشركة والتليفون.', 'Name, company name and phone.'), 'link' => '/profile/edit', 'button' => $t('كمّل الملف', 'Complete')],
        ];
        // ترتيب حسب النشاط: الوكالة تبدأ بالـ CRM، الفندق والمطعم بالملف ثم الموقع
        if ($kind === 'agency') {
            $steps = [$steps[2], $steps[3], $steps[0], $steps[1], $steps[4]];
        } elseif ($kind === 'restaurant' || $kind === 'hotel') {
            $steps = [$steps[4], $steps[0], $steps[2], $steps[3], $steps[1]];
        }
        $done = count(array_filter($steps, fn ($s) => $s['done']));
        $total = count($steps);
        $next = null;
        foreach ($steps as $s) {
            if (!$s['done']) {
                $next = $s;
                break;
            }
        }
        $activated = $done === $total;
        if ($activated) {
            try {
                $this->row($owner);
                $this->db->query('UPDATE user_activation SET activated_at = COALESCE(activated_at, NOW()) WHERE user_id = ?', [$owner]);
            } catch (Throwable $e) {
            }
        }
        return ['type' => $type, 'steps' => $steps, 'done' => $done, 'total' => $total, 'percent' => (int) round($done / $total * 100), 'activated' => $activated, 'next' => $next];
    }

    // ------------------------------------------------------------------ إلغاء الاشتراك

    public function unsubscribeUrl(int $userId): string
    {
        $row = $this->row($this->ownerId($userId));
        return rtrim(defined('APP_URL') ? APP_URL : 'https://tourfecto.pro', '/') . '/activation/unsubscribe/' . ($row['unsub_token'] ?? '');
    }

    /** @return array|null صف user_activation حسب التوكن */
    public function findByToken(string $token): ?array
    {
        if (!preg_match('/^[a-f0-9]{40}$/', $token)) {
            return null;
        }
        return $this->db->query('SELECT * FROM user_activation WHERE unsub_token = ? LIMIT 1', [$token])[0] ?? null;
    }

    public function unsubscribe(string $token): bool
    {
        $row = $this->findByToken($token);
        if (!$row) {
            return false;
        }
        $this->db->query('UPDATE user_activation SET emails_unsubscribed_at = COALESCE(emails_unsubscribed_at, NOW()) WHERE user_id = ?', [(int) $row['user_id']]);
        return true;
    }

    // ------------------------------------------------------------------ الإيميلات

    /** المرحلة المستحقة لعمر حساب بالأيام: أكبر مرحلة <= العمر، أو null لو لسه أو فاتت بزيادة */
    public static function dueMilestone(float $ageDays): ?int
    {
        $due = null;
        foreach (self::MILESTONES as $m) {
            if ($ageDays >= $m) {
                $due = $m;
            }
        }
        if ($due === null || $ageDays - $due > self::GRACE_DAYS) {
            return null;
        }
        return $due;
    }

    public function runEmails(?Mailer $mailer = null, int $limit = 100): array
    {
        $out = ['checked' => 0, 'sent' => 0, 'skipped' => 0, 'failed' => 0];
        $mailer = $mailer ?: (class_exists('Mailer') ? new Mailer() : null);
        if (!$mailer || !$mailer->isConfigured()) {
            return $out + ['error' => 'mailer not configured'];
        }
        $maxAge = max(self::MILESTONES) + self::GRACE_DAYS;
        try {
            $users = $this->db->query(
                "SELECT u.id, u.email, u.first_name, u.company_name, u.language, u.created_at,
                        TIMESTAMPDIFF(MINUTE, u.created_at, NOW()) / 1440 AS age_days
                 FROM users u
                 WHERE u.status = 'active' AND u.email_verified_at IS NOT NULL AND u.email <> ''
                   AND (u.owner_user_id IS NULL OR u.owner_user_id = 0)
                   AND u.created_at >= (NOW() - INTERVAL {$maxAge} DAY) AND u.created_at <= (NOW() - INTERVAL 1 DAY)
                 ORDER BY u.id LIMIT 1000"
            );
        } catch (Throwable $e) {
            return $out + ['error' => 'query failed'];
        }
        foreach ($users as $u) {
            if ($out['sent'] >= $limit) {
                break;
            }
            $out['checked']++;
            $uid = (int) $u['id'];
            $milestone = self::dueMilestone((float) $u['age_days']);
            if ($milestone === null) {
                $out['skipped']++;
                continue;
            }
            $row = $this->row($uid);
            if (!empty($row['emails_unsubscribed_at']) || !empty($row['activated_at'])) {
                $out['skipped']++;
                continue;
            }
            $lang = in_array($u['language'] ?? '', ['ar', 'en'], true) ? $u['language'] : 'ar';
            $list = $this->checklist($uid, $lang);
            if ($list['activated']) {
                $out['skipped']++;
                continue;
            }
            // حجز المرحلة قبل الإرسال: تشغيلين ورا بعض مايبعتوش مرتين (UNIQUE user_id+milestone)
            if (!$this->claim($uid, $milestone)) {
                $out['skipped']++;
                continue;
            }
            // المراحل الأقدم اللي ماتبعتتش (الكرون كان واقف) تتعلّم فايتة عشان مانبعتش إيميلين قديمين
            foreach (self::MILESTONES as $m) {
                if ($m < $milestone) {
                    $this->claim($uid, $m, 'skipped');
                }
            }
            $name = trim((string) ($u['first_name'] ?: $u['company_name'] ?: ''));
            $unsub = $this->unsubscribeUrl($uid);
            [$subject, $html] = $this->email($list, $milestone, $name, $lang, $unsub);
            $res = $mailer->send((string) $u['email'], $name, $subject, $html, [
                'List-Unsubscribe' => '<' . $unsub . '>',
                'List-Unsubscribe-Post' => 'List-Unsubscribe=One-Click',
            ]);
            if (!empty($res['success'])) {
                $this->db->query("UPDATE activation_emails SET status = 'sent', sent_at = NOW() WHERE user_id = ? AND milestone = ?", [$uid, $milestone]);
                $out['sent']++;
            } else {
                // فشل الإرسال: نشيل الحجز عشان يتحاول في التشغيلة الجاية (لحد ما تعدّي مهلة المرحلة)
                $this->db->query("DELETE FROM activation_emails WHERE user_id = ? AND milestone = ? AND status = 'sending'", [$uid, $milestone]);
                $out['failed']++;
            }
        }
        return $out;
    }

    private function claim(int $userId, int $milestone, string $status = 'sending'): bool
    {
        try {
            // INSERT IGNORE + UNIQUE(user_id, milestone): الفايز بس بياخد id > 0
            return (int) $this->db->query('INSERT IGNORE INTO activation_emails (user_id, milestone, status) VALUES (?, ?, ?)', [$userId, $milestone, $status]) > 0;
        } catch (Throwable $e) {
            return false;
        }
    }

    /** @return array{0:string,1:string} [subject, html] - بيذكر الخطوات الناقصة بس */
    public function email(array $list, int $milestone, string $name, string $lang, string $unsubUrl): array
    {
        $ar = $lang === 'ar';
        $e = static fn ($v) => htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8');
        $base = rtrim(defined('APP_URL') ? APP_URL : 'https://tourfecto.pro', '/');
        $app = defined('APP_NAME') ? APP_NAME : 'Tourfecto';
        $left = $list['total'] - $list['done'];
        $subjects = [
            1 => [$app . ': أول خطوة بتفرق معاك', $app . ': your first step'],
            3 => ['باقي لك ' . $left . ' خطوات بس على أول نتيجة', $left . ' steps left to your first result'],
            7 => ['أسبوع على ' . $app . ': وصلت لـ ' . $list['percent'] . '%', 'One week on ' . $app . ': you are at ' . $list['percent'] . '%'],
            14 => ['آخر تذكير: كمّل إعداد حسابك', 'Last reminder: finish setting up your account'],
        ];
        $subject = $subjects[$milestone][$ar ? 0 : 1] ?? $subjects[1][$ar ? 0 : 1];
        $rows = '';
        foreach ($list['steps'] as $s) {
            if ($s['done']) {
                continue; // بنذكر اللي ماتعملش بس
            }
            $rows .= '<tr><td style="padding:8px 0;font-size:15px;">⬜ <a href="' . $e($base . $s['link']) . '" style="color:#1d4ed8;text-decoration:none;font-weight:600;">' . $e($s['label']) . '</a>'
                . '<div style="color:#64748b;font-size:13px;">' . $e($s['hint']) . '</div></td></tr>';
        }
        $hi = $ar ? 'أهلًا' . ($name !== '' ? ' ' . $e($name) : '') : 'Hi' . ($name !== '' ? ' ' . $e($name) : '');
        $intro = $ar
            ? 'حسابك مكتمل <b>' . $list['percent'] . '%</b>. الخطوات اللي لسه باقية:'
            : 'Your account is <b>' . $list['percent'] . '%</b> set up. Steps still to do:';
        $html = '<div dir="' . ($ar ? 'rtl' : 'ltr') . '" style="font-family:Segoe UI,Tahoma,Arial,sans-serif;max-width:560px;margin:auto;color:#0f172a;line-height:1.7;">'
            . '<p style="font-size:16px;">' . $hi . ' 👋</p><p>' . $intro . '</p>'
            . '<table style="width:100%;border-collapse:collapse;">' . $rows . '</table>'
            . '<p style="margin-top:22px;"><a href="' . $e($base . '/dashboard') . '" style="background:#2563eb;color:#fff;padding:11px 20px;border-radius:10px;text-decoration:none;font-weight:700;">' . ($ar ? 'كمّل من لوحتك' : 'Continue in your dashboard') . '</a></p>'
            . '<p style="color:#94a3b8;font-size:12px;margin-top:28px;">' . ($ar ? 'مش عايز تستلم الرسايل دي؟ ' : 'Do not want these emails? ')
            . '<a href="' . $e($unsubUrl) . '" style="color:#94a3b8;">' . ($ar ? 'إلغاء الاشتراك' : 'Unsubscribe') . '</a></p></div>';
        return [$subject, $html];
    }
}
