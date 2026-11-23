<?php

/**
 * المكتب: دليل الموظفين الافتراضيين. التعريف الأساسي (اسم، وظيفة، مسؤوليات، مواعيد، مستوى الاستقلال) في الكود،
 * وتعديلات الأدمن (اسم/وظيفة/إيموجي/مسؤوليات/مواعيد/تشغيل-إيقاف/مستوى الاستقلال/الحصة اليومية) في جدول office_employees.
 *
 * مستويات الاستقلال:
 *   suggest   اقتراح فقط: المهمة بتظهر برابط لصفحة الشغل، من غير زرار تنفيذ.
 *   approval  تنفيذ بموافقة: المهمة اللي ليها إجراء بتستنى موافقتك (زرار واحد).
 *   limits    تنفيذ ضمن حدود: الإجراءات الداخلية الآمنة بس (من غير رسايل ولا تكلفة) بتتنفذ تلقائيًا بحد يومي؛ باقي الإجراءات بتفضل بموافقتك.
 */
class OfficeStaff
{
    public const SUGGEST = 'suggest';
    public const APPROVAL = 'approval';
    public const LIMITS = 'limits';
    public const AUTONOMY = [self::SUGGEST => 'اقتراح فقط', self::APPROVAL => 'تنفيذ بموافقة', self::LIMITS => 'تنفيذ ضمن حدود'];

    /** @var array<string,array>|null */
    private static $overrides = null;

    /** مظهر الشخصية في مشهد المكتب (3D): الجنس والحجاب. الباقي (لون البشرة/الشعر/الملابس) بيتحدد من مفتاح الموظف. */
    public const FEMALE = ['seo', 'support', 'success', 'accountant', 'content', 'secretary', 'hr', 'conversion', 'reputation', 'pricing', 'chat', 'agencies', 'mailer', 'crm', 'i18n', 'help', 'frontend_dev', 'qa_test', 'qa_lead'];
    public const HIJAB = ['support', 'content', 'hr', 'agencies', 'help', 'i18n'];

    public const DEPTS = [
        'mgmt' => 'الإدارة', 'growth' => 'النمو والتسويق', 'service' => 'خدمة العملاء والنجاح', 'product' => 'المنتج والخدمات',
        'finance' => 'المالية والفواتير', 'eng' => 'الهندسة والتشغيل', 'qa' => 'جودة الخدمات', 'people' => 'الموارد البشرية',
    ];

    /** @return array<string,array<string,mixed>> */
    public static function roster(): array
    {
        return self::core() + OfficeRules::roster();
    }

    /** @return array<string,array<string,mixed>> */
    private static function core(): array
    {
        return [
            'seo' => ['dept' => 'growth', 'class' => 'OfficeSeoSpecialist', 'name' => 'سلمى', 'title' => 'أخصائي السيو', 'avatar' => '🔎',
                'responsibilities' => "تتابع مقالات السيو اللي فشل توليدها أو واقفة من غير نشر، وتقترح إعادة المحاولة.\nمصدر بياناتها: seo_content_items.",
                'from' => 8, 'to' => 22, 'autonomy' => self::APPROVAL, 'quota' => 8],
            'support' => ['dept' => 'service', 'class' => 'OfficeSupportAgent', 'name' => 'مريم', 'title' => 'مسؤول خدمة العملاء', 'avatar' => '🎧',
                'responsibilities' => "تلاقي تذاكر الدعم اللي العميل منتظر ردها، والعملاء اللي اتعطلوا في الانضمام وماعملوش أي موقع.\nمصدر بياناتها: support_tickets, users, websites.",
                'from' => 8, 'to' => 23, 'autonomy' => self::APPROVAL, 'quota' => 12],
            'sales' => ['dept' => 'growth', 'class' => 'OfficeSalesManager', 'name' => 'كريم', 'title' => 'مدير المبيعات والتواصل', 'avatar' => '📣',
                'responsibilities' => "يجهّز دفعات الشركات اللي مستنية موافقة التواصل، ويفكّرك بالمتابعات المتأخرة والردود والشركات اللي فتحت التقرير.\nمصدر بياناته: platform_leads (مكتب التواصل).",
                'from' => 9, 'to' => 21, 'autonomy' => self::APPROVAL, 'quota' => 10],
            'success' => ['dept' => 'service', 'class' => 'OfficeSuccessManager', 'name' => 'نور', 'title' => 'مدير النجاح والتفعيل', 'avatar' => '🌱',
                'responsibilities' => "تتابع التجارب اللي بتخلص، والعملاء اللي بطلوا يدخلوا، وإيميلات التفعيل المستحقة.\nمصدر بياناتها: subscriptions, users, activation_emails.",
                'from' => 9, 'to' => 21, 'autonomy' => self::APPROVAL, 'quota' => 10],
            'accountant' => ['dept' => 'finance', 'class' => 'OfficeAccountant', 'name' => 'سهير', 'title' => 'المحاسب', 'avatar' => '🧾',
                'responsibilities' => "تراجع الاشتراكات المتأخرة في الدفع، الفواتير المعلقة والفاشلة، وتكلفة المنصة مقابل الميزانية.\nمصدر بياناتها: subscriptions, invoices, تقرير التكلفة (CostReport).",
                'from' => 9, 'to' => 18, 'autonomy' => self::SUGGEST, 'quota' => 8],
            'engineer' => ['dept' => 'eng', 'class' => 'OfficeQaEngineer', 'name' => 'يوسف', 'title' => 'مهندس الجودة والمراقبة', 'avatar' => '🛠️',
                'responsibilities' => "يراقب صحة المنصة: أخطاء جديدة، كرونات واقفة، فشل البريد، وتحديثات قاعدة بيانات معلّقة.\nمصدره: تقرير صحة المنصة (PlatformHealthService).",
                'from' => 0, 'to' => 24, 'autonomy' => self::LIMITS, 'quota' => 15],
            'content' => ['dept' => 'growth', 'class' => 'OfficeContentManager', 'name' => 'ياسمين', 'title' => 'مدير المحتوى', 'avatar' => '✍️',
                'responsibilities' => "تتابع المدونة (مسودات محتاجة مراجعة، فجوات النشر) ومنشورات السوشيال اللي فشلت.\nمصدرها: blog_posts, social_posts (قراءة فقط).",
                'from' => 9, 'to' => 20, 'autonomy' => self::APPROVAL, 'quota' => 6],
            'security' => ['dept' => 'eng', 'class' => 'OfficeSecurityOfficer', 'name' => 'عمر', 'title' => 'مسؤول الأمان', 'avatar' => '🛡️',
                'responsibilities' => "يراجع حسابات الأدمن من غير تحقق بخطوتين، محاولات الدخول المشبوهة، ومراجعة الأدوار الدورية.\nمصدره: users, login_history, AdminRoleReview.",
                'from' => 0, 'to' => 24, 'autonomy' => self::SUGGEST, 'quota' => 8],
        ];
    }

    public static function resetCache(): void
    {
        self::$overrides = null;
    }

    /** @return array<string,array> */
    private static function overrides(): array
    {
        if (self::$overrides !== null) {
            return self::$overrides;
        }
        self::$overrides = [];
        if (OfficeStore::available()) {
            foreach (OfficeStore::rows('SELECT * FROM office_employees') as $r) {
                self::$overrides[(string) $r['employee_key']] = $r;
            }
        }
        return self::$overrides;
    }

    /** @return array<string,mixed>|null الموظف بعد دمج تعديلات الأدمن */
    public static function get(string $key): ?array
    {
        $r = self::roster()[$key] ?? null;
        if ($r === null) {
            return null;
        }
        $o = self::overrides()[$key] ?? [];
        $pick = static function (string $col, $default) use ($o) {
            return isset($o[$col]) && $o[$col] !== '' ? $o[$col] : $default;
        };
        $autonomy = (string) $pick('autonomy', $r['autonomy']);
        return [
            'key' => $key,
            'class' => $r['class'],
            'dept' => (string) ($r['dept'] ?? 'mgmt'),
            'gender' => in_array($key, self::FEMALE, true) ? 'f' : 'm',
            'hijab' => in_array($key, self::HIJAB, true),
            'dept_label' => self::DEPTS[$r['dept'] ?? 'mgmt'] ?? '',
            'name' => (string) $pick('display_name', $r['name']),
            'title' => (string) $pick('job_title', $r['title']),
            'avatar' => (string) $pick('avatar', $r['avatar']),
            'responsibilities' => (string) $pick('responsibilities', $r['responsibilities']),
            'from' => (int) $pick('work_from', $r['from']),
            'to' => (int) $pick('work_to', $r['to']),
            'enabled' => isset($o['enabled']) ? (int) $o['enabled'] === 1 : true,
            'autonomy' => isset(self::AUTONOMY[$autonomy]) ? $autonomy : $r['autonomy'],
            'quota' => (int) $pick('daily_quota', $r['quota']),
        ];
    }

    /** @return array<string,array<string,mixed>> */
    public static function all(): array
    {
        $out = [];
        foreach (array_keys(self::roster()) as $k) {
            $out[$k] = self::get($k);
        }
        return $out;
    }

    public static function exists(string $key): bool
    {
        return isset(self::roster()[$key]);
    }

    /** الموظف شغّال دلوقتي؟ (مفعّل + جوه ساعات الشغل) */
    public static function onDuty(array $e, ?int $now = null): bool
    {
        if (empty($e['enabled'])) {
            return false;
        }
        $h = (int) date('G', $now ?? OfficeStore::now());
        return $h >= (int) $e['from'] && $h < (int) $e['to'];
    }

    /**
     * يحفظ تعديلات الأدمن. بيتجاهل أي مفتاح مش مسموح ويرفض القيم الغلط.
     * @return array{ok:bool,error?:string}
     */
    public static function save(string $key, array $in, ?int $actorId = null): array
    {
        if (!self::exists($key)) {
            return ['ok' => false, 'error' => 'الموظف مش موجود'];
        }
        if (!OfficeStore::available()) {
            return ['ok' => false, 'error' => 'تحديث قاعدة البيانات الخاص بالمكتب لسه ماتطبقش'];
        }
        $cur = self::get($key);
        $name = isset($in['name']) ? trim(mb_substr((string) $in['name'], 0, 80)) : $cur['name'];
        $title = isset($in['title']) ? trim(mb_substr((string) $in['title'], 0, 120)) : $cur['title'];
        $avatar = isset($in['avatar']) ? trim(mb_substr((string) $in['avatar'], 0, 8)) : $cur['avatar'];
        $resp = isset($in['responsibilities']) ? trim(mb_substr((string) $in['responsibilities'], 0, 2000)) : $cur['responsibilities'];
        $from = isset($in['from']) ? (int) $in['from'] : $cur['from'];
        $to = isset($in['to']) ? (int) $in['to'] : $cur['to'];
        $autonomy = isset($in['autonomy']) ? (string) $in['autonomy'] : $cur['autonomy'];
        $quota = isset($in['quota']) ? (int) $in['quota'] : $cur['quota'];
        $enabled = array_key_exists('enabled', $in) ? ((int) (bool) $in['enabled']) : (int) $cur['enabled'];
        if ($name === '' || $title === '') {
            return ['ok' => false, 'error' => 'الاسم والوظيفة مطلوبين'];
        }
        if ($from < 0 || $from > 23 || $to < 1 || $to > 24 || $to <= $from) {
            return ['ok' => false, 'error' => 'ساعات الشغل غلط (من 0-23 إلى 1-24 وإلى أكبر من من)'];
        }
        if (!isset(self::AUTONOMY[$autonomy])) {
            return ['ok' => false, 'error' => 'مستوى الاستقلال غلط'];
        }
        if ($quota < 1 || $quota > 100) {
            return ['ok' => false, 'error' => 'الحصة اليومية من 1 إلى 100'];
        }
        Database::getInstance()->query(
            'INSERT INTO office_employees (employee_key, display_name, job_title, avatar, responsibilities, work_from, work_to, enabled, autonomy, daily_quota, updated_by, updated_at)
             VALUES (?,?,?,?,?,?,?,?,?,?,?,NOW())
             ON DUPLICATE KEY UPDATE display_name=VALUES(display_name), job_title=VALUES(job_title), avatar=VALUES(avatar), responsibilities=VALUES(responsibilities),
               work_from=VALUES(work_from), work_to=VALUES(work_to), enabled=VALUES(enabled), autonomy=VALUES(autonomy), daily_quota=VALUES(daily_quota),
               updated_by=VALUES(updated_by), updated_at=NOW()',
            [$key, $name, $title, $avatar, $resp, $from, $to, $enabled, $autonomy, $quota, $actorId]
        );
        self::resetCache();
        return ['ok' => true];
    }
}
