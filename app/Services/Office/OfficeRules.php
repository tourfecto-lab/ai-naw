<?php

/**
 * المكتب: تعريف الموظفين الإضافيين اللي شغلهم قواعد على جداول موجودة (قراءة بس). كل قاعدة = استعلام عدّ + حد أدنى + نص مهمة.
 * أي جدول/عمود ناقص = القاعدة بتتخطى بهدوء (OfficeStore::rows بترجّع فاضي). موظفين محتاجين منطق خاص (HR، السكرتير، المحلل، الهندسة…) ليهم دوال static هنا.
 *
 * ممنوع هنا أي كتابة أو ربط/نشر/رد على ميتا وواتساب وجوجل: موظفين الإعلانات والسمعة والشات "قراءة فقط" بالتصميم.
 */
class OfficeRules
{
    /** @return array<string,array<string,mixed>> */
    public static function roster(): array
    {
        $e = static function (string $dept, string $name, string $title, string $avatar, string $resp, int $from = 9, int $to = 21, string $aut = 'suggest', int $quota = 6, string $class = 'OfficeRuleEmployee'): array {
            return ['dept' => $dept, 'class' => $class, 'name' => $name, 'title' => $title, 'avatar' => $avatar, 'responsibilities' => $resp, 'from' => $from, 'to' => $to, 'autonomy' => $aut, 'quota' => $quota];
        };
        return [
            'coo' => $e('mgmt', 'شريف', 'المدير التنفيذي (COO)', '🧭', "بيوزّع أهداف الشركة على الأقسام كمبادرات أسبوعية ومهام للموظفين حسب المهارة والحمل، ويصعّد المتأخر، ويكتب stand-up يومي ومراجعة أسبوعية وتقرير شهري وسجل مخاطر، ويقترح أهم 5 حاجات تعملها الشركة.\nمصدره: office_okrs, office_initiatives, office_tasks.", 7, 23, 'approval', 3, 'OfficeCooEmployee'),
            'secretary' => $e('mgmt', 'هالة', 'سكرتيرة المالك', '🗂️', "تجمّع قرارات اليوم من كل الأقسام في مهمة واحدة للمالك.\nمصدرها: مهام المكتب نفسها.", 7, 23, 'suggest', 2, 'OfficeSecretary'),
            'hr' => $e('people', 'منى', 'مدير الموارد البشرية', '🧑‍💼', "تراجع حمل الموظفين (مين مضغوط ومين فاضي)، وتعمل مراجعة أداء أسبوعية للأقسام (تذاكر الهندسة اللي اتقفلت وخدمات اتحسنت).\nمصدرها: office_tasks, office_dev_tickets, office_qa_runs.", 8, 20, 'suggest', 4, 'OfficeHrManager'),
            'growth_head' => $e('growth', 'أحمد', 'رئيس النمو', '🚀', "يتابع قمع النمو (شركات ← تواصل ← رد ← تجربة ← مدفوع) ويحدد أضعف مرحلة وإيه اللي يتغيّر.\nمصدره: platform_leads, subscriptions.", 8, 22, 'approval', 4, 'OfficeGrowthHead'),
            'conversion' => $e('growth', 'دينا', 'محسّن التحويل', '🎯', "تلاقي التسجيلات والدفعات المتروكة وتقترح تذكير.\nمصدرها: users, invoices, subscriptions.", 9, 21, 'suggest', 6, 'OfficeConversionOptimizer'),
            'social' => $e('growth', 'ياسر', 'مدير السوشيال', '📱', "يتابع منشورات العملاء الفاشلة والمنتظرة اعتماد (قراءة فقط، من غير أي نشر أو ربط).\nمصدره: social_posts.", 9, 21, 'suggest', 5),
            'ads' => $e('product', 'تامر', 'مدير الإعلانات', '📊', "يراقب حملات الإعلانات اللي بتصرف من غير نتيجة (قراءة فقط، مفيش أي تعديل على الحملات).\nمصدره: ad_campaigns.", 9, 21, 'suggest', 5),
            'reputation' => $e('product', 'سارة', 'مسؤول السمعة والتقييمات', '⭐', "تتابع التقييمات السلبية اللي لسه من غير رد (قراءة فقط على بيانات جوجل/ميتا).\nمصدرها: reviews.", 9, 21, 'suggest', 5),
            'bookings' => $e('product', 'هشام', 'مدير الحجوزات', '🗓️', "يتابع الحجوزات المعلقة وغير المدفوعة القريبة.\nمصدره: bookings.", 8, 22, 'suggest', 6),
            'pricing' => $e('product', 'رنا', 'مدير الأسعار والمنافسين', '💹', "تتابع توصيات المنافسين المنتظرة قرار.\nمصدرها: competitor_recommendations.", 9, 20, 'suggest', 4),
            'chat' => $e('service', 'علا', 'مسؤول واتساب والشات', '💬', "تتابع محادثات الشات اللي من غير رد وردود البوت المنتظرة اعتماد (قراءة فقط على صندوق الوارد الرسمي، من غير أي أتمتة).\nمصدرها: chat_messages.", 8, 23, 'suggest', 6),
            'studio' => $e('product', 'مازن', 'مصمم الاستوديو', '🎨', "يتابع مهام الصور والفيديو اللي فشلت.\nمصدره: media_items.", 9, 21, 'suggest', 5),
            'agencies' => $e('product', 'سلوى', 'مدير الوكالات', '🏢', "تتابع دعوات الوكالات المعلقة أو المنتهية والوكالات الموقوفة.\nمصدرها: agencies, agency_invitations.", 9, 20, 'suggest', 4),
            'billing' => $e('finance', 'وليد', 'مسؤول الفواتير والاشتراكات', '💳', "يتابع الاشتراكات اللي هتتجدد قريب والمعلقة.\nمصدره: subscriptions.", 9, 18, 'suggest', 5),
            'mailer' => $e('growth', 'جميلة', 'مدير البريد والإيميل ماركتنج', '✉️', "تتابع طابور البريد المؤجّل والفاشل.\nمصدرها: mail_retry_queue, mail_log.", 0, 24, 'approval', 5),
            'infra' => $e('eng', 'حسن', 'مسؤول النسخ الاحتياطي والبنية', '💾', "يتأكد إن النسخة الاحتياطية بتتعمل وطابور المهام مش متراكم.\nمصدره: storage/backups, jobs.", 0, 24, 'suggest', 4, 'OfficeInfraOfficer'),
            'perf' => $e('eng', 'كمال', 'مسؤول الأداء والسرعة', '⚡', "يتابع مهام الخلفية الفاشلة والبطيئة.\nمصدره: jobs.", 0, 24, 'suggest', 4),
            'crm' => $e('growth', 'نادين', 'مدير الشراكات والـ CRM', '🤝', "تتابع العملاء المحتملين في الـ CRM اللي ميعاد متابعتهم عدّى.\nمصدرها: crm_leads.", 9, 20, 'suggest', 5),
            'analyst' => $e('mgmt', 'طارق', 'محلل البيانات', '📈', "ملخص KPIs أسبوعي: تسجيلات، تجارب، مدفوع، وتغيّرها عن الأسبوع اللي قبله.\nمصدره: users, subscriptions.", 8, 20, 'suggest', 2, 'OfficeAnalyst'),
            'i18n' => $e('product', 'ريم', 'مسؤول الترجمة', '🌐', "تقارن مفاتيح الترجمة بين العربي والإنجليزي وتنبّه للناقص.\nمصدرها: app/Lang.", 9, 20, 'suggest', 2, 'OfficeI18nOfficer'),
            'compliance' => $e('eng', 'نبيل', 'مسؤول الامتثال والخصوصية', '⚖️', "يتابع إلغاءات الاشتراك والمطالبات: شركات طلبت الإيقاف ولسه نشطة، وحسابات بإيميل غير مؤكد.\nمصدره: platform_leads, users.", 9, 18, 'suggest', 3),
            'help' => $e('service', 'إيمان', 'مسؤول التوعية والمساعدة', '📚', "تلاقي الأسئلة اللي مركز المساعدة مارد عليهاش وتحوّلها لمقالات أو تذاكر تطوير.\nمصدرها: help_assistant_log.", 9, 20, 'suggest', 4),
            // الهندسة: تذاكر التطوير
            'eng_manager' => $e('eng', 'مصطفى', 'مدير الهندسة', '🧭', "يفرز تذاكر التطوير الجديدة ويوزعها.\nمصدره: office_dev_tickets.", 8, 22, 'suggest', 4, 'OfficeDevOwner'),
            'backend_dev' => $e('eng', 'خالد', 'مطوّر الباك إند', '🧩', "يملك تذاكر الأخطاء في الخدمات والمهام.\nمصدره: office_dev_tickets (area=backend).", 8, 22, 'suggest', 4, 'OfficeDevOwner'),
            'frontend_dev' => $e('eng', 'بسمة', 'مطوّرة الفرونت إند', '🖥️', "تملك تذاكر الواجهة.\nمصدرها: office_dev_tickets (area=frontend).", 8, 22, 'suggest', 4, 'OfficeDevOwner'),
            'qa_test' => $e('eng', 'هبة', 'مهندسة الاختبار', '🧪', "تفتح تذاكر لما جودة خدمة تقع وتتحقق بعد الإصلاح.\nمصدرها: office_qa_runs.", 8, 22, 'suggest', 4, 'OfficeDevOwner'),
            'sre' => $e('eng', 'إسلام', 'مهندس DevOps/SRE', '🛰️', "يملك تذاكر الكرونات والصحة والتشغيل.\nمصدره: office_dev_tickets (area=ops).", 0, 24, 'suggest', 4, 'OfficeDevOwner'),
            'dba' => $e('eng', 'ماجد', 'مسؤول قاعدة البيانات', '🗄️', "يملك تذاكر التحديثات المعلقة والاستعلامات.\nمصدره: office_dev_tickets (area=db).", 8, 20, 'suggest', 3, 'OfficeDevOwner'),
            // جودة الخدمات
            'qa_lead' => $e('qa', 'جيهان', 'رئيس جودة الخدمات', '✅', "تشغّل جولات التحقق الأسبوعية لكل خدمة، وتفتح تذاكر لما الدرجة تقع تحت الهدف.\nمصدرها: OfficeQaRunner.", 8, 22, 'suggest', 5, 'OfficeQaLead'),
        ];
    }

    /**
     * قواعد الموظفين البسيطة.
     * @return array<int,array<string,mixed>>
     */
    public static function rules(string $key): array
    {
        $rules = [
            'social' => [
                ['sql' => "SELECT COUNT(*) FROM social_posts WHERE status = 'failed' AND updated_at >= DATE_SUB(NOW(), INTERVAL 3 DAY)", 'key' => 'failed', 'bucket' => 'day', 'title' => '%d منشور سوشيال فشل نشره آخر 3 أيام', 'why' => 'منشورات عملاء فشلت. (قراءة فقط: المكتب مابيلمسش الربط ولا النشر.)', 'link' => '/admin/errors', 'priority' => 2, 'due' => 48],
                ['sql' => "SELECT COUNT(*) FROM social_posts WHERE approval_state = 'pending' AND created_at < DATE_SUB(NOW(), INTERVAL 2 DAY)", 'key' => 'pending', 'bucket' => 'week', 'title' => '%d منشور منتظر اعتماد من أكتر من يومين', 'why' => 'منشورات واقفة في الاعتماد وممكن تفوّت ميعاد النشر.', 'link' => '/admin/errors', 'priority' => 3, 'due' => 72],
            ],
            'ads' => [
                ['sql' => "SELECT COUNT(*) FROM ad_campaigns WHERE status = 'active' AND deleted_at IS NULL AND spend >= 20 AND clicks = 0", 'key' => 'spend-no-clicks', 'bucket' => 'day', 'title' => '%d حملة بتصرف من غير ولا نقرة', 'why' => 'حملات نشطة صرفت 20+ من غير أي نقرات: على الأغلب في مشكلة استهداف أو إعلان مرفوض. (قراءة فقط)', 'link' => '/admin/errors', 'priority' => 1, 'due' => 24],
                ['sql' => "SELECT COUNT(*) FROM ad_campaigns WHERE status = 'active' AND deleted_at IS NULL AND impressions = 0 AND started_at IS NOT NULL AND started_at < DATE_SUB(NOW(), INTERVAL 3 DAY)", 'key' => 'no-impressions', 'bucket' => 'week', 'title' => '%d حملة نشطة بقالها 3 أيام من غير ظهور', 'why' => 'حملات اتنشرت ومفيش ظهور: ممكن تكون متوقفة عند المنصة. (قراءة فقط)', 'link' => '/admin/errors', 'priority' => 2, 'due' => 48],
            ],
            'reputation' => [
                ['sql' => "SELECT COUNT(*) FROM reviews WHERE rating <= 2 AND reply_sent = 0 AND review_date >= DATE_SUB(NOW(), INTERVAL 14 DAY)", 'key' => 'negative-unanswered', 'bucket' => 'day', 'title' => '%d تقييم سلبي من غير رد', 'why' => 'تقييمات 1-2 نجمة آخر أسبوعين لسه من غير رد. الرد السريع بيحسّن الصورة. (قراءة فقط)', 'link' => '/admin/errors', 'priority' => 1, 'due' => 24],
                ['sql' => "SELECT COUNT(*) FROM reviews WHERE needs_attention = 1 AND reply_sent = 0", 'needs' => ['reviews', 'needs_attention'], 'key' => 'attention', 'bucket' => 'week', 'title' => '%d تقييم معلّم "محتاج انتباه"', 'why' => 'تقييمات اتعلّمت محتاجة متابعة بشرية.', 'link' => '/admin/errors', 'priority' => 2, 'due' => 48],
            ],
            'bookings' => [
                ['sql' => "SELECT COUNT(*) FROM bookings WHERE status = 'pending' AND created_at < DATE_SUB(NOW(), INTERVAL 1 DAY)", 'key' => 'pending', 'bucket' => 'day', 'title' => '%d حجز معلق من أكتر من يوم', 'why' => 'حجوزات مستنية تأكيد أو دفع. كل ما تأخرت قلّ احتمال إتمامها.', 'link' => '/admin/errors', 'priority' => 2, 'due' => 24],
                ['sql' => "SELECT COUNT(*) FROM bookings WHERE status = 'confirmed' AND COALESCE(amount_paid,0) = 0 AND total_amount > 0 AND start_date BETWEEN CURDATE() AND DATE_ADD(CURDATE(), INTERVAL 3 DAY)", 'key' => 'unpaid-soon', 'bucket' => 'day', 'title' => '%d حجز مؤكد من غير أي دفع وميعاده خلال 3 أيام', 'why' => 'حجوزات قريبة من غير عربون أو دفع.', 'link' => '/admin/errors', 'priority' => 1, 'due' => 12],
            ],
            'pricing' => [
                ['sql' => "SELECT COUNT(*) FROM competitor_recommendations WHERE status IN ('new','pending') AND created_at < DATE_SUB(NOW(), INTERVAL 3 DAY)", 'key' => 'recs', 'bucket' => 'week', 'title' => '%d توصية منافسين منتظرة قرار', 'why' => 'توصيات تسعير/منافسة عدّى عليها 3 أيام من غير قرار.', 'link' => '/admin/errors', 'priority' => 3, 'due' => 72],
            ],
            'chat' => [
                ['sql' => "SELECT COUNT(*) FROM chat_messages WHERE message_direction = 'inbound' AND COALESCE(agent_responded,0) = 0 AND ai_reply_generated IS NULL AND created_at BETWEEN DATE_SUB(NOW(), INTERVAL 3 DAY) AND DATE_SUB(NOW(), INTERVAL 1 HOUR)", 'key' => 'unanswered', 'bucket' => 'day', 'title' => '%d رسالة شات واردة من غير رد', 'why' => 'رسائل عملاء آخر 3 أيام ماتردّش عليها لا بوت ولا موظف. (قراءة فقط)', 'link' => '/admin/errors', 'priority' => 1, 'due' => 12],
                ['sql' => "SELECT COUNT(*) FROM chat_messages WHERE bot_status = 'pending_approval' AND created_at < DATE_SUB(NOW(), INTERVAL 6 HOUR)", 'key' => 'pending-approval', 'bucket' => 'day', 'title' => '%d رد بوت منتظر اعتماد من أكتر من 6 ساعات', 'why' => 'ردود جاهزة واقفة لحد ما صاحب الشركة يعتمدها.', 'link' => '/admin/errors', 'priority' => 2, 'due' => 24],
            ],
            'studio' => [
                ['sql' => "SELECT COUNT(*) FROM media_items WHERE status = 'failed' AND deleted_at IS NULL AND created_at >= DATE_SUB(NOW(), INTERVAL 3 DAY)", 'key' => 'failed', 'bucket' => 'day', 'title' => '%d مهمة صور/فيديو فشلت آخر 3 أيام', 'why' => 'مهام الاستوديو الفاشلة بتضيّع رصيد العميل أو وقته.', 'link' => '/admin/errors', 'priority' => 2, 'due' => 24],
                ['sql' => "SELECT COUNT(*) FROM media_items WHERE status = 'completed' AND (file_path IS NULL OR file_path = '') AND deleted_at IS NULL AND created_at >= DATE_SUB(NOW(), INTERVAL 7 DAY)", 'key' => 'missing-file', 'bucket' => 'week', 'title' => '%d ملف مكتمل من غير ملف فعلي', 'why' => 'مهام اتعلّمت مكتملة ومفيهاش ملف: صورة ناقصة عند العميل.', 'link' => '/admin/errors', 'priority' => 1, 'due' => 24],
            ],
            'agencies' => [
                ['sql' => "SELECT COUNT(*) FROM agency_invitations WHERE status = 'pending' AND expires_at < DATE_ADD(NOW(), INTERVAL 2 DAY)", 'key' => 'invites-expiring', 'bucket' => 'week', 'title' => '%d دعوة وكالة هتنتهي خلال يومين أو انتهت', 'why' => 'دعوات معلقة لسه ماتقبلتش.', 'link' => '/admin/errors', 'priority' => 3, 'due' => 48],
                ['sql' => "SELECT COUNT(*) FROM agencies WHERE status <> 'active'", 'key' => 'inactive', 'bucket' => 'week', 'title' => '%d وكالة غير نشطة', 'why' => 'وكالات حالتها مش active: راجع السبب (دفع، إيقاف).', 'link' => '/admin/errors', 'priority' => 3, 'due' => 72],
            ],
            'billing' => [
                ['sql' => "SELECT COUNT(*) FROM subscriptions WHERE status = 'active' AND COALESCE(price,0) > 0 AND cancel_at_period_end = 0 AND current_period_end BETWEEN NOW() AND DATE_ADD(NOW(), INTERVAL 3 DAY)", 'key' => 'renewing', 'bucket' => 'day', 'title' => '%d اشتراك هيتجدد خلال 3 أيام', 'why' => 'تجديدات قريبة: تأكد إن بوابة الدفع شغالة والعملاء مش هيتفاجأوا.', 'link' => '/admin/billing-ops', 'priority' => 3, 'due' => 48],
                ['sql' => "SELECT COUNT(*) FROM subscriptions WHERE status = 'pending' AND created_at < DATE_SUB(NOW(), INTERVAL 1 DAY)", 'key' => 'pending', 'bucket' => 'day', 'title' => '%d اشتراك معلق من أكتر من يوم', 'why' => 'اشتراكات بدأت ومادفعتش: غالبًا مشكلة دفع.', 'link' => '/admin/billing-ops', 'priority' => 2, 'due' => 24],
            ],
            'mailer' => [
                ['sql' => "SELECT COUNT(*) FROM mail_retry_queue WHERE status = 'pending'", 'min' => 20, 'key' => 'queue', 'bucket' => 'day', 'title' => '%d رسالة بريد في طابور التأجيل', 'why' => 'طابور كبير = المزوّد بيرفض أو الميزانية خلصت.', 'link' => '/admin/emails', 'priority' => 2, 'due' => 12, 'action' => ['type' => 'mail_retry', 'payload' => ['limit' => 40]]],
                ['sql' => "SELECT COUNT(*) FROM mail_log WHERE status = 'failed' AND created_at >= DATE_SUB(NOW(), INTERVAL 24 HOUR)", 'min' => 5, 'key' => 'failed', 'bucket' => 'day', 'title' => '%d رسالة بريد فشلت آخر 24 ساعة', 'why' => 'فشل إرسال متكرر: راجع إعدادات SMTP وسمعة المرسل.', 'link' => '/admin/emails', 'priority' => 1, 'due' => 12],
            ],
            'perf' => [
                ['sql' => "SELECT COUNT(*) FROM jobs WHERE status = 'failed' AND created_at >= DATE_SUB(NOW(), INTERVAL 24 HOUR)", 'key' => 'failed-jobs', 'bucket' => 'day', 'title' => '%d مهمة خلفية فشلت آخر 24 ساعة', 'why' => 'مهام خلفية فشلت: راجع آخر خطأ في الصفحة.', 'link' => '/admin/jobs', 'priority' => 2, 'due' => 24],
                ['sql' => "SELECT COUNT(*) FROM jobs WHERE status = 'pending' AND available_at < DATE_SUB(NOW(), INTERVAL 1 HOUR)", 'min' => 10, 'key' => 'backlog', 'bucket' => 'day', 'title' => '%d مهمة متأخرة في الطابور أكتر من ساعة', 'why' => 'الطابور متراكم: الـ worker ممكن يكون واقف.', 'link' => '/admin/jobs', 'priority' => 1, 'due' => 4],
            ],
            'crm' => [
                ['sql' => "SELECT COUNT(*) FROM crm_leads WHERE next_follow_up_at IS NOT NULL AND next_follow_up_at < DATE_SUB(NOW(), INTERVAL 1 DAY) AND status NOT IN ('won','lost','closed','converted')", 'key' => 'overdue-followups', 'bucket' => 'day', 'title' => '%d متابعة CRM عدّى ميعادها', 'why' => 'عملاء محتملين ميعاد متابعتهم فات من أكتر من يوم.', 'link' => '/admin/errors', 'priority' => 2, 'due' => 24],
            ],
            'compliance' => [
                ['sql' => "SELECT COUNT(*) FROM platform_leads WHERE status = 'unsubscribed' AND approved = 1 AND next_send_at IS NOT NULL AND next_send_at < NOW()", 'key' => 'unsub-queued', 'bucket' => 'day', 'title' => '%d شركة طلبت إلغاء الاشتراك ولسه مجدولة', 'why' => 'خطر امتثال: أي رسالة لشركة ألغت الاشتراك مخالفة. راجع الجدولة فورًا.', 'link' => '/admin/growth', 'priority' => 1, 'due' => 4],
                ['sql' => "SELECT COUNT(*) FROM users u WHERE u.deleted_at IS NULL AND u.email_verified_at IS NULL AND u.created_at < DATE_SUB(NOW(), INTERVAL 14 DAY) AND u.role NOT IN ('admin','super_admin')", 'min' => 5, 'key' => 'unverified', 'bucket' => 'month', 'title' => '%d حساب إيميله لسه غير مؤكد من أكتر من أسبوعين', 'why' => 'تنظيف بيانات: حسابات من غير تأكيد بتشيل بيانات شخصية من غير سبب.', 'link' => '/admin/users', 'priority' => 3, 'due' => 168],
            ],
            'help' => [
                ['sql' => "SELECT COUNT(*) FROM help_assistant_log WHERE matched = 0 AND created_at >= DATE_SUB(NOW(), INTERVAL 7 DAY)", 'key' => 'gaps', 'bucket' => 'week', 'title' => '%d سؤال مركز المساعدة مارد عليهوش آخر أسبوع', 'why' => 'أسئلة حقيقية من عملاء ماتلقتش إجابة: فرص لمقالات جديدة أو ميزات ناقصة.', 'link' => '/admin/support', 'priority' => 2, 'due' => 72, 'ev_sql' => "SELECT question FROM help_assistant_log WHERE matched = 0 AND created_at >= DATE_SUB(NOW(), INTERVAL 7 DAY) GROUP BY question ORDER BY COUNT(*) DESC LIMIT 5"],
            ],
        ];
        return $rules[$key] ?? [];
    }
}

/** موظف قواعد عام: بيشغّل OfficeRules::rules($key) */
class OfficeRuleEmployee extends OfficeEmployee
{
    public function resolvesStale(): bool
    {
        return true;
    }

    public function generate(): array
    {
        $out = [];
        foreach (OfficeRules::rules($this->key) as $r) {
            // أعمدة اختيارية: لو العمود مش موجود على السيرفر (فرق في الـ schema) نتخطى القاعدة من غير ما نعمل خطأ SQL في كل دورة
            if (!empty($r['needs']) && !OfficeStore::hasColumn((string) $r['needs'][0], (string) $r['needs'][1])) {
                continue;
            }
            $n = (int) OfficeStore::value($r['sql']);
            if ($n < (int) ($r['min'] ?? 1)) {
                continue;
            }
            $ev = ['العدد' => $n];
            if (!empty($r['ev_sql'])) {
                $ev['أمثلة'] = implode(' | ', array_map(static fn ($x) => mb_substr((string) array_values($x)[0], 0, 80), OfficeStore::rows($r['ev_sql'])));
            }
            $out[] = [
                'key' => $r['key'] . ':' . $this->bucket($r['bucket'] ?? 'day'),
                'title' => sprintf($r['title'], $n), 'why' => $r['why'], 'evidence' => $ev,
                'action' => $r['action'] ?? null, 'link' => $r['link'] ?? null,
                'priority' => $r['priority'] ?? 2, 'due_hours' => $r['due'] ?? 48,
            ];
        }
        return $out;
    }
}
