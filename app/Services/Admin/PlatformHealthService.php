<?php

/**
 * Tourfecto - صحة المنصة (مكان واحد لكل حاجة ممكن توقف المنصة من غير ما حد ياخد باله)
 *
 * الأقسام: الكرونات (المنظّم + كل مهمة)، التكاملات، البريد، طابور المهام،
 * المدفوعات، والسيرفر. كل فحص: ok / warn / fail + رسالة + الخطوة المطلوبة.
 * بيستخدمها: صفحة الأدمن ← صحة المنصة، و AdminAlertService، وصفحة الحالة العامة.
 *
 * @version 1.0.0
 */
class PlatformHealthService
{
    /** تكاملات "required" في الريجستري بس اختيارها قرار المالك (مش عطل): لو ناقصة تبقى warn مش fail */
    private const OWNER_CHOICE_INTEGRATIONS = ['paymob'];

    /** @var Database */
    private $db;
    /** @var string */
    private $root;

    public function __construct(?Database $db = null, ?string $root = null)
    {
        $this->db = $db ?: Database::getInstance();
        $this->root = $root ?: (defined('ROOT_PATH') ? ROOT_PATH : dirname(__DIR__, 3));
    }

    public function report(): array
    {
        $cron = $this->cron();
        $sections = [
            'cron' => $cron,
            'outreach' => $this->outreach($cron),
            'operations_delivery' => $this->operationsDelivery(),
            'integrations' => $this->integrations(),
            'platform_cost' => $this->platformCost(),
            'mail' => $this->mail(),
            'queue' => $this->queue(),
            'payments' => $this->payments(),
            'errors' => $this->errors(),
            'server' => $this->server(),
            'database' => $this->schema(),
            'admin_security' => $this->adminSecurity(),
        ];
        // protected = حماية تلقائية شغالة (زي إيقاف الحملة بسبب الراجع): مش مشكلة ومش بتأثر على الحالة العامة
        $counts = ['ok' => 0, 'warn' => 0, 'fail' => 0, 'protected' => 0, 'info' => 0];
        foreach ($sections as $s) {
            foreach ($s['checks'] as $c) {
                $counts[$c['status']] = ($counts[$c['status']] ?? 0) + 1;
            }
        }
        $overall = $counts['fail'] > 0 ? 'fail' : ($counts['warn'] > 0 ? 'warn' : 'ok');
        return ['overall' => $overall, 'counts' => $counts, 'sections' => $sections, 'generated_at' => date('Y-m-d H:i:s')];
    }

    public function operationsDelivery(): array
    {
        $out=RuntimeHealthService::operationalChecks($this->db);$checks=[];
        $scheduler=$out['scheduler']['status'];
        $checks[]=$this->c('scheduler_runtime','تشغيل المنظّم',$scheduler==='ok'?'ok':'fail',$scheduler==='ok'?'آخر نبضة تشغيل حديثة':'المنظّم يحتاج مراجعة تشغيل خارجية','راجع إعداد Cron؛ إذا توقف المنظّم وحارس الأدمن معًا يلزم مراقب خارجي لاكتشاف ذلك.');
        foreach ($out['scheduled_tasks'] as $key=>$task) {
            $checks[]=$this->c($key==='cleanup_exports'?'export_retention':'trip_reminder_worker',$key==='cleanup_exports'?'تنظيف التصديرات':'عامل تذكير الرحلات',$task['status']==='ok'?'ok':($task['status']==='failed'?'fail':'warn'),'الحالة: '.$task['status'],'راجع تشغيل المهمة وسجلها الخاص؛ لا تعِد إرسال تذكير غامض قبل التأكد.');
        }
        $delivery=$out['reminder_delivery'];
        $status=$delivery['status']==='unavailable'?'warn':(((int)$delivery['needs_review']+(int)$delivery['exhausted'])>0?'warn':'ok');
        $message=$delivery['status']==='unavailable'?'تعذر قراءة حالات التسليم':('تسليم غير مؤكد: '.$delivery['needs_review'].'؛ محاولات انتهت: '.$delivery['exhausted']);
        $checks[]=$this->c('reminder_delivery','تسليم تذكيرات الرحلات',$status,$message,'راجع مركز العمليات وحالة التسليم لدى المزوّد.');
        return ['title'=>'تشغيل العمليات والتسليم','checks'=>$checks];
    }

    // ------------------------------------------------------------------ الكرونات

    public function cron(): array
    {
        $dir = $this->root . '/storage/cron';
        $checks = [];
        $hb = @file_get_contents($dir . '/heartbeat');
        $hbTs = $hb ? strtotime(trim($hb)) : false;
        $age = $hbTs ? time() - $hbTs : null;
        if ($age === null) {
            $checks[] = $this->c('scheduler', 'المنظّم (سطر الـ Cron)', 'fail', 'ولا مرة اشتغل',
                'ضيف Task في aaPanel ← Cron كل دقيقة تشغّل cron/scheduler.php (الخطوات في دليل الكرون).');
        } elseif ($age > 300) {
            $checks[] = $this->c('scheduler', 'المنظّم (سطر الـ Cron)', 'fail', 'آخر تشغيل من ' . self::ago($age),
                'الـ Task في aaPanel ← Cron وقفت. افتحها ودوس Execute وشوف الـ Log.');
        } else {
            $checks[] = $this->c('scheduler', 'المنظّم (سطر الـ Cron)', 'ok', 'شغّال - آخر دورة من ' . self::ago($age));
        }

        $jobs = [];
        $schedule = is_file($this->root . '/cron/schedule.php') ? (array) (require $this->root . '/cron/schedule.php') : [];
        $state = json_decode((string) @file_get_contents($dir . '/state.json'), true) ?: [];
        $overrides = json_decode((string) @file_get_contents($dir . '/overrides.json'), true) ?: [];
        foreach ($schedule as $key => $job) {
            $enabled = array_key_exists($key, $overrides) ? (bool) $overrides[$key] : (bool) ($job['enabled'] ?? true);
            $s = $state[$key] ?? [];
            $interval = self::intervalMinutes((string) $job['when']);
            $lastStart = $this->cronTs($s['last_start'] ?? null);
            $status = 'ok';
            $msg = '';
            if (!$enabled) {
                $status = 'off';
                $msg = 'موقوف';
            } elseif (!isset($s['last_exit'])) {
                $status = 'pending';
                $msg = 'لسه ماجاش ميعاده';
            } elseif ((int) $s['last_exit'] !== 0) {
                $fails = (int) ($s['fails_in_row'] ?? 1);
                $status = $fails >= 3 ? 'fail' : 'warn';
                $msg = ($s['last_result'] ?? 'فشل') . ($fails > 1 ? " ({$fails} مرات ورا بعض)" : '');
            } elseif ($lastStart && (time() - $lastStart) > ($interval * 60 * 3 + 900)) {
                $status = 'warn';
                $msg = 'ماشتغلش من ' . self::ago(time() - $lastStart) . ' (المفروض كل ' . self::every($interval) . ')';
            } else {
                $msg = 'تمام - ' . ($s['last_seconds'] ?? '?') . ' ثانية';
            }
            $jobs[] = [
                'key' => $key,
                'title' => $job['title'] ?? $key,
                'group' => $job['group'] ?? '',
                'when' => $job['when'],
                'every' => self::every($interval),
                'enabled' => $enabled,
                'status' => $status,
                'message' => $msg,
                // المنظّم بيكتب بتوقيت CRON_TIMEZONE؛ الواجهة بتتوقع UTC زي باقي التواريخ
                'last_start' => $this->cronTs($s['last_start'] ?? null) ? gmdate('Y-m-d H:i:s', $this->cronTs($s['last_start'])) : null,
                'last_ok' => $this->cronTs($s['last_ok'] ?? null) ? gmdate('Y-m-d H:i:s', $this->cronTs($s['last_ok'])) : null,
                'runs' => (int) ($s['runs'] ?? 0),
                'fails_in_row' => (int) ($s['fails_in_row'] ?? 0),
            ];
        }
        $failing = array_values(array_filter($jobs, fn ($j) => $j['status'] === 'fail'));
        $warn = array_values(array_filter($jobs, fn ($j) => $j['status'] === 'warn'));
        if ($schedule) {
            if ($failing) {
                $checks[] = $this->c('cron_jobs', 'المهام المجدولة', 'fail', count($failing) . ' مهمة بتفشل: ' . implode('، ', array_column($failing, 'title')),
                    'افتح storage/logs/cron/<اسم المهمة>.log وشوف آخر الغلط.');
            } elseif ($warn) {
                $checks[] = $this->c('cron_jobs', 'المهام المجدولة', 'warn', count($warn) . ' مهمة محتاجة نظرة: ' . implode('، ', array_column($warn, 'title')));
            } else {
                $checks[] = $this->c('cron_jobs', 'المهام المجدولة', 'ok', count(array_filter($jobs, fn ($j) => $j['enabled'])) . ' مهمة شغالة');
            }
        }
        return ['title' => 'الكرونات', 'checks' => $checks, 'jobs' => $jobs];
    }

    /** Read-only diagnostics: never construct PlatformOutreachService (its constructor migrates tables). */
    public function outreach(array $cron): array
    {
        $checks = [];
        // Database::query swallows SELECT errors as []; diagnostics must distinguish failure from zero.
        $read = function (string $sql, array $args = []): array {
            $stmt = $this->db->getConnection()->prepare($sql);
            $stmt->execute($args);
            return $stmt->fetchAll(PDO::FETCH_ASSOC);
        };
        $add = function ($key, $label, $status, $message, $action = null) use (&$checks) {
            $checks[] = $this->c('outreach_' . $key, $label, $status, $message, $action);
        };
        $section = static function () use (&$checks) {
            return ['title' => 'تسويق المنصة: ليه الإرسال واقف؟', 'checks' => $checks];
        };
        $job = null;
        foreach ($cron['jobs'] ?? [] as $item) {
            if ($item['key'] === 'platform_outreach') {
                $job = $item;
                break;
            }
        }
        $scheduler = $cron['checks'][0]['status'] ?? 'fail';
        if (!$job) {
            $add('cron', 'كرون تسويق المنصة', 'fail', 'platform_outreach مش موجود في جدول المهام.', 'ارفع cron/schedule.php وcron/platform_outreach.php من نفس نسخة الموقع.');
        } elseif (!is_file($this->root . '/cron/platform_outreach.php')) {
            $add('cron', 'كرون تسويق المنصة', 'fail', 'ملف cron/platform_outreach.php ناقص.', 'ارفع ملف المهمة من نفس نسخة الموقع.');
        } else {
            $status = $job['status'];
            $ok = $scheduler === 'ok' && $status === 'ok';
            $add('cron', 'كرون تسويق المنصة', $ok ? 'ok' : ($status === 'pending' ? 'warn' : 'fail'),
                $ok ? 'آخر تنفيذ نجح؛ ده مش معناه إن رسالة اتبعتت.' : ($scheduler !== 'ok' ? 'المنظّم نفسه مش شغّال بانتظام.' : ($status === 'off' ? 'المهمة موقوفة من المنظّم.' : $job['message'])),
                'راجع صف platform_outreach وسجله storage/logs/cron/platform_outreach.log؛ المنظّم مطلوب كل دقيقة والمهمة كل ٥ دقايق.');
        }

        try {
            // A missing/unreadable settings table must not silently look like default configuration.
            $read('SELECT setting_key, setting_value, is_secret FROM system_settings LIMIT 1');
            require_once $this->root . '/app/Services/PlatformGrowth/PlatformOutreachService.php';
            $store = new SystemSettingsService();
            $set = [];
            foreach (PlatformOutreachService::defaults() as $key => $default) {
                $set[$key] = $store->get('outreach_' . $key, $default);
            }
        } catch (Throwable $e) {
            $add('settings', 'قراءة إعدادات الحملة', 'fail', 'تعذر قراءة إعدادات تسويق المنصة.', 'راجع جدول system_settings وملفات خدمات التسويق؛ الفحص لم يغيّر قاعدة البيانات.');
            return $section();
        }
        $enabled = $set['enabled'] === '1';
        $missing = $enabled ? 'fail' : 'warn';
        $paused = $store->get('outreach_paused_reason', '') === 'bounces';
        $add('enabled', 'تفعيل الحملة', $enabled ? 'ok' : ($paused ? 'protected' : 'warn'), $enabled ? 'الإرسال التلقائي مفعّل؛ باقي الشروط لازم تتحقق.' : ($paused ? 'الحملة متوقفة تلقائيًا كحماية (مش عطل): الإيميلات الراجعة عدّت الحد المسموح. اتبعتت ' . $store->get('outreach_paused_sent', '؟') . ' والراجع ' . $store->get('outreach_paused_bounced', '؟') . ' آخر أسبوع وقت الإيقاف.' : 'الإرسال التلقائي مقفول.'),
            $paused ? 'نضّف الإيميلات الراجعة وراجع سمعة المرسل قبل إعادة التفعيل من تسويق المنصة.' : 'راجع زر تشغيل الإرسال في /admin/growth.');

        $tz = null;
        try {
            $tz = new DateTimeZone($set['timezone'] ?: 'Africa/Cairo');
            $now = new DateTimeImmutable('now', $tz);
            $from = filter_var($set['hour_from'], FILTER_VALIDATE_INT);
            $to = filter_var($set['hour_to'], FILTER_VALIDATE_INT);
            $days = array_filter(array_map('trim', explode(',', $set['skip_days'])), 'strlen');
            if ($from === false || $to === false || $from < 0 || $to > 24 || $from >= $to || array_diff($days, ['0', '1', '2', '3', '4', '5', '6']) || count(array_unique($days)) === 7) {
                throw new RuntimeException('Invalid sending window');
            }
            $inWindow = (int) $now->format('G') >= $from && (int) $now->format('G') < $to && !in_array($now->format('w'), $days, true);
            $add('window', 'مواعيد الإرسال', $inWindow ? 'ok' : 'warn',
                ($inWindow ? 'داخل المواعيد' : 'انتظار طبيعي: خارج مواعيد الإرسال') . '؛ الوقت الآن ' . $now->format('Y-m-d H:i') . ' (' . $tz->getName() . ')، المسموح ' . $from . ':00–' . $to . ':00. أيام الاستثناء (٠=الأحد): ' . ($set['skip_days'] ?: 'لا يوجد'),
                'راجع الساعات والمنطقة الزمنية وأيام الاستثناء في إعدادات تسويق المنصة.');
        } catch (Throwable $e) {
            $add('window', 'مواعيد الإرسال', $missing, 'ساعات الإرسال أو المنطقة الزمنية أو أيام الاستثناء غير صالحة.', 'صحّح إعدادات المواعيد في تسويق المنصة؛ ساعة البداية لازم تكون أقل من النهاية.');
        }

        try {
            $mailer = new Mailer();
            if ($set['smtp_host'] !== '') {
                $password = '';
                if ($set['smtp_password'] !== '') {
                    $password = (new Encryption())->decrypt($set['smtp_password'], 'platform-outreach');
                }
                $mailer->configure(['host' => $set['smtp_host'], 'port' => (int) $set['smtp_port'], 'username' => $set['smtp_username'], 'password' => $password, 'encryption' => $set['smtp_encryption']]);
            }
            $configured = $mailer->isConfigured();
            $add('smtp', 'بريد الحملة', $configured ? 'ok' : $missing,
                $configured ? 'إعداد البريد موجود' . ($set['smtp_host'] !== '' ? ' (إعداد الحملة الخاص).' : ' (البريد العام للمنصة).') . ' ده فحص إعداد فقط، مش اختبار تسليم.' : 'إعداد SMTP الفعلي للحملة ناقص.',
                'راجع بريد الحملة في /admin/growth أو البريد العام في التكاملات؛ نجاح البريد العام وحده لا يثبت نجاح إعداد الحملة الخاص.');
        } catch (Throwable $e) {
            $add('smtp', 'بريد الحملة', $missing, 'تعذر قراءة إعداد البريد أو فك تشفير كلمة مرور الحملة.', 'أعد حفظ بيانات SMTP الخاصة بالحملة؛ مفيش كلمة مرور بتظهر في تقرير الفحص.');
        }
        $identity = filter_var($set['from_email'], FILTER_VALIDATE_EMAIL) && filter_var($set['signup_url'], FILTER_VALIDATE_URL) && in_array(strtolower((string) parse_url($set['signup_url'], PHP_URL_SCHEME)), ['http', 'https'], true);
        $add('identity', 'هوية المرسل ورابط التسجيل', $identity ? 'ok' : $missing, $identity ? 'عنوان المرسل ورابط التسجيل صالحين من حيث الصيغة.' : 'عنوان المرسل أو رابط التسجيل ناقص أو غير صالح.', 'راجع from_email وsignup_url في إعدادات تسويق المنصة.');

        try {
            $approval = $set['require_approval'] !== '0' ? ' AND approved=1' : '';
            $rows = $read("SELECT COUNT(*) total,
                COALESCE(SUM(status='new' AND step=0 AND email IS NOT NULL AND track IS NOT NULL{$approval}),0) ready_new,
                COALESCE(SUM(status='new' AND step=0 AND email IS NOT NULL AND track IS NOT NULL AND approved=0),0) awaiting_approval,
                COALESCE(SUM(status='contacted' AND step BETWEEN 1 AND 4 AND email IS NOT NULL AND next_send_at<=NOW()),0) due_followups,
                COALESCE(SUM(status='contacted' AND step BETWEEN 1 AND 4 AND email IS NOT NULL AND next_send_at>NOW()),0) future_followups,
                COALESCE(SUM(status IN ('new','no_email') AND step=0 AND scanned_at IS NULL),0) unscanned,
                COALESCE(SUM(status IN ('new','no_email') AND email IS NULL),0) missing_email
                FROM platform_leads");
            $n = $rows[0];
            $ready = (int) $n['ready_new'] + (int) $n['due_followups'];
            $add('leads', 'الشركات الجاهزة للإرسال', $ready ? 'ok' : ($paused ? 'protected' : 'warn'),
                'جاهزة مبدئيًا الآن: ' . $ready . ' (جديدة: ' . $n['ready_new'] . '، متابعات مستحقة: ' . $n['due_followups'] . '). متابعات لسه ميعادها مجاش: ' . $n['future_followups'] . '، بدون إيميل: ' . $n['missing_email'] . '، لسه ما اتفحصتش: ' . $n['unscanned'] . ' من إجمالي ' . $n['total'] . '. فحص الدومين وحالة الشركة ممكن يمنع الإرسال لاحقًا.',
                'افتح تسويق المنصة وراجع تشخيص الشركات والإيميلات؛ وجود إيميل لوحده مش كفاية للإرسال.');
            $waiting = $set['require_approval'] !== '0' ? (int) $n['awaiting_approval'] : 0;
            // الحملة موقوفة حماية: الموافقة على شركات جديدة مالهاش لازمة دلوقتي (مش مشكلة)
            $add('approval', 'موافقات الإرسال', $waiting ? ($paused ? 'protected' : 'warn') : 'ok',
                $set['require_approval'] === '0' ? 'الموافقة اليدوية غير مطلوبة.' : 'شركات متشخّصة وعندها إيميل ومستنية موافقتك: ' . $waiting . '.',
                'افتح فلتر «مستنية موافقتي» في تسويق المنصة وراجع الشركات قبل الموافقة.');
        } catch (Throwable $e) {
            $add('leads', 'جداول الشركات وجاهزية الإرسال', 'fail', 'تعذر فحص بيانات الشركات؛ جدول أو عمود مطلوب ناقص، أو قراءة قاعدة البيانات فشلت.', 'راجع جداول platform_leads وأعمدة track وapproved وscanned_at وnext_send_at مع تحديثات قاعدة البيانات.');
        }
        try {
            $start = (new DateTimeImmutable('today', $tz ?: new DateTimeZone('Africa/Cairo')))->setTimezone(new DateTimeZone(date_default_timezone_get()))->format('Y-m-d H:i:s');
            $rows = $read("SELECT COALESCE(SUM(status='sent' AND sent_at>=?),0) today_sent,
                COALESCE(SUM(status='failed' AND sent_at>=DATE_SUB(NOW(), INTERVAL 1 DAY)),0) failed_day,
                COALESCE(SUM(status='sent' AND sent_at>=DATE_SUB(NOW(), INTERVAL 7 DAY)),0) sent_week
                FROM platform_lead_messages", [$start]);
            $m = $rows[0];
            $first = $set['first_send_date'];
            $days = $first !== '' ? max(0, (int) floor((time() - strtotime($first)) / 86400)) : 0;
            $limit = min(max(1, (int) $set['daily_limit']), 15 + 10 * $days);
            $sentToday = (int) $m['today_sent'];
            $why = 'الحد بيزيد تدريجيًا لحماية سمعة البريد.';
            $cooling = 0;
            $deferred = 0;
            try {
                // نفس الحساب اللي بيطبّقه الإرسال فعلًا (كل الصناديق + التسخين التلقائي + حد الساعة)، مش حد الصندوق الأساسي بس
                $cap = (new PlatformOutreachService($this->db->getConnection()))->capacity($set + ['timezone' => 'Africa/Cairo']);
                $limit = (int) $cap['limit'];
                $sentToday = (int) $cap['sent_today'];
                $why = $cap['why'] . '؛ حد بكرة المتوقع: ' . $cap['tomorrow_limit'] . '.';
                $cooling = (int) $cap['cooldown_until'];
                $deferred = (int) $cap['deferred_today'];
            } catch (Throwable $e) {
                error_log('[PlatformHealthService] capacity fallback: ' . $e->getMessage());
            }
            $add('limit', 'الحد اليومي والتسخين', $sentToday >= $limit ? 'warn' : 'ok', 'اتبعت النهارده: ' . $sentToday . ' من ' . $limit . '؛ المتبقي: ' . max(0, $limit - $sentToday) . '. ' . $why, 'لو الحد خلص، انتظر اليوم الجاي؛ الحد بيزيد تدريجيًا لحماية سمعة البريد.');
            if ($cooling > time()) {
                // مزوّد الإيميل حدّ السرعة (Rate limit): حماية مؤقتة مش عطل. إيميلات النظام والعملاء مش متأثرة
                $add('cooldown', 'تبريد الإرسال التسويقي', 'protected', 'مزوّد الإيميل رد بـ Rate limit (' . $deferred . ' رسالة اتأجلت النهارده) فالإرسال التسويقي واقف لحد ' . date('H:i', $cooling) . ' وبيرجع لوحده. الرسائل المؤجلة مش بتتحسب فشل ولا راجع، وإيميلات النظام والعملاء (باسورد، دخول، تفعيل) ماتتأخرش.', 'مفيش مطلوب منك. لو بيتكرر: زوّد صناديق الإرسال الإضافية أو قلّل حد الساعة من إعدادات تسويق المنصة.');
            }
            $add('delivery', 'محاولات الإرسال الفاشلة', (int) $m['failed_day'] > 0 ? 'warn' : 'ok', 'محاولات فاشلة خلال آخر ٢٤ ساعة: ' . $m['failed_day'] . '. قبول SMTP لا يثبت الوصول لصندوق الوارد.', 'راجع سجل البريد وسجل platform_outreach لمعرفة سبب الفشل؛ الفحص لا يرسل رسائل تجربة.');
            $bounces = $read("SELECT COUNT(*) n FROM platform_leads WHERE status='bounced' AND updated_at>=DATE_SUB(NOW(), INTERVAL 7 DAY)")[0]['n'];
            $blocked = (int) $m['sent_week'] >= 30 && (int) $bounces / max(1, (int) $m['sent_week']) > 0.08;
            $add('bounces', 'حماية الإيميلات الراجعة', ($blocked || $paused) ? 'protected' : 'ok', ($blocked || $paused ? 'الإيقاف ده حماية لسمعة الدومين مش عطل: ' : 'مفيش منع حالي. ') . 'آخر ٧ أيام: اتبعت ' . $m['sent_week'] . '، راجع ' . $bounces . ' (' . ((int) $m['sent_week'] > 0 ? round((int) $bounces / (int) $m['sent_week'] * 100, 1) : 0) . '٪)؛ الحد ٨٪ بعد ٣٠ إرسال على الأقل.', 'راجع ونضّف الإيميلات الراجعة؛ لا تتجاوز الحماية لزيادة الإرسال.');
        } catch (Throwable $e) {
            $add('messages', 'سجل الإرسال والحد اليومي', 'fail', 'تعذر قراءة سجل الرسائل أو بيانات الراجع.', 'راجع جداول platform_lead_messages وplatform_leads وصلاحيات القراءة.');
        }
        return $section();
    }

    // ------------------------------------------------------------------ التكاملات

    /** تكلفة الخدمات المدفوعة: الصرف، التوقع لآخر الشهر، وأي مزوّد واقف (ميزانية خلصت أو kill switch) */
    public function platformCost(): array
    {
        $checks = [];
        try {
            $o = (new CostReport($this->db->getConnection()))->overview();
            $stopped = $o['stopped_providers'];
            $g = $o['global'];
            $spend = number_format($o['total'], 2);
            $proj = number_format($o['projected'], 2);
            $budget = number_format($g['budget'], 0);
            $msg = "اتصرف {$spend}\$ الشهر ده، والتوقع لآخره {$proj}\$ من ميزانية {$budget}\$" . ($stopped ? '. موقوف: ' . implode('، ', $stopped) : '. مفيش مزوّد واقف.');
            if ($stopped) {
                $status = 'warn';
            } elseif ($g['pct'] !== null && $g['pct'] >= 80 || $o['projected'] > $g['budget']) {
                $status = 'warn';
            } else {
                $status = 'ok';
            }
            $checks[] = $this->c('platform_cost', 'تكلفة الخدمات المدفوعة', $status, $msg, $status === 'ok' ? null : 'افتح صفحة «تكلفة المنصة» وراجع الميزانيات أو ارفع حد المزوّد لو الصرف مقصود.');
        } catch (Throwable $e) {
            $checks[] = $this->c('platform_cost', 'تكلفة الخدمات المدفوعة', 'info', 'تعذر حساب التكلفة دلوقتي.');
        }
        return ['title' => 'تكلفة المنصة', 'checks' => $checks];
    }

    public function integrations(): array
    {
        $checks = [];
        $items = [];
        $registryFile = $this->root . '/app/Config/integrations.php';
        $registry = is_file($registryFile) ? (array) (require $registryFile) : [];
        $last = [];
        try {
            foreach ($this->db->query('SELECT * FROM integration_checks') as $r) {
                $last[$r['integration_key']] = $r;
            }
        } catch (Throwable $e) {
        error_log('[PlatformHealthService] ignored error: ' . $e->getMessage());
        }
        $lastRows = [];
        try {
            foreach ($this->db->query("SELECT setting_key, setting_value FROM system_settings WHERE setting_key LIKE 'integration\_last\_check\_%'") as $r) {
                $j = json_decode((string) $r['setting_value'], true);
                if (is_array($j)) {
                    $lastRows[substr((string) $r['setting_key'], strlen('integration_last_check_'))] = $j;
                }
            }
        } catch (Throwable $e) {
            error_log('[PlatformHealthService] ignored error: ' . $e->getMessage());
        }
        foreach ($registry as $key => $meta) {
            $configured = false;
            try {
                $configured = class_exists('IntegrationManager') && IntegrationManager::isConfigured($key);
            } catch (Throwable $e) {
            error_log('[PlatformHealthService] ignored error: ' . $e->getMessage());
            }
            $chk = $last[$key] ?? null;
            $items[] = [
                'key' => $key,
                'label' => $meta['label'] ?? $key,
                'importance' => $meta['importance'] ?? 'optional',
                'configured' => $configured,
                'last_check_ok' => $chk ? (bool) $chk['ok'] : null,
                'last_check_message' => $chk['message'] ?? null,
                'last_checked_at' => $chk['checked_at'] ?? null,
                'fails_in_row' => (int) ($chk['fails_in_row'] ?? 0),
                'last_check_http' => $lastRows[$key]['http'] ?? null,
                'last_check_code' => $lastRows[$key]['code'] ?? null,
                'last_check_hint' => $lastRows[$key]['hint'] ?? null,
            ];
        }
        $missingAll = array_values(array_filter($items, fn ($i) => $i['importance'] === 'required' && !$i['configured']));
        $missingRequired = array_values(array_filter($missingAll, fn ($i) => !in_array($i['key'], self::OWNER_CHOICE_INTEGRATIONS, true)));
        $ownerChoice = array_values(array_filter($missingAll, fn ($i) => in_array($i['key'], self::OWNER_CHOICE_INTEGRATIONS, true)));
        $broken = array_values(array_filter($items, fn ($i) => $i['configured'] && $i['last_check_ok'] === false));
        if ($missingRequired) {
            $checks[] = $this->c('integrations_required', 'التكاملات الأساسية', 'fail', 'ناقص: ' . implode('، ', array_column($missingRequired, 'label')),
                'الأدمن ← التكاملات: حط مفاتيحهم ودوس اختبار.');
        } else {
            $checks[] = $this->c('integrations_required', 'التكاملات الأساسية', 'ok', 'كلها متظبطة');
        }
        if ($ownerChoice) {
            // مش عطل: المنصة شغالة من غيره، بس قرار ناقص منك
            $checks[] = $this->c('integrations_owner_choice', 'تكامل لسه ما اخترتوش', 'warn',
                'لسه متفعلش: ' . implode('، ', array_column($ownerChoice, 'label')) . ' (المنصة شغالة من غيره، بس الميزة دي مقفولة لحد ما تقرر)',
                'قرار منك: لو عايز العملاء في مصر يدفعوا أونلاين حط مفاتيح Paymob في الأدمن ← التكاملات. لو مش عايزه دلوقتي سيبه وماتعملش حاجة.');
        }
        if ($broken) {
            $lines = [];
            $steps = [];
            foreach ($broken as $b) {
                $lines[] = self::brokenLine($b);
                if (!empty($b['last_check_hint'])) {
                    $steps[] = $b['label'] . ': ' . $b['last_check_hint'];
                }
            }
            $checks[] = $this->c('integrations_broken', 'اختبار التكاملات', 'fail', 'بيفشل: ' . implode(' | ', $lines),
                $steps ? implode(' ', $steps) : 'افتح التكامل ودوس "اختبار الاتصال" عشان تشوف السبب.');
        } elseif ($last) {
            $checks[] = $this->c('integrations_broken', 'اختبار التكاملات', 'ok', 'آخر اختبار تلقائي نجح لكل التكاملات المتظبطة');
        } else {
            $checks[] = $this->c('integrations_broken', 'اختبار التكاملات', 'warn', 'لسه مفيش اختبار تلقائي اتعمل',
                'بيتعمل كل 6 ساعات من مهمة admin_watchdog (لازم المنظّم يكون شغّال).');
        }
        return ['title' => 'التكاملات', 'checks' => $checks, 'items' => $items];
    }

    /** سطر العطل: الاسم + السبب (من غير مفاتيح) + من امتى اتختبر */
    public static function brokenLine(array $item): string
    {
        $msg = trim(IntegrationsController::sanitizeCheckMessage((string) ($item['last_check_message'] ?? '')));
        if (!empty($item['last_check_hint']) && $msg !== '') {
            $msg = trim(str_replace((string) $item['last_check_hint'], '', $msg), " -	");
        }
        $line = (string) $item['label'];
        if ($msg !== '') {
            $line .= ': ' . mb_substr($msg, 0, 220);
        }
        $ago = self::agoAr((string) ($item['last_checked_at'] ?? ''));
        return $ago !== '' ? $line . ' (آخر اختبار ' . $ago . ')' : $line;
    }

    /** "منذ 3 ساعات" */
    public static function agoAr(string $datetime, ?int $now = null): string
    {
        $t = $datetime !== '' ? strtotime($datetime) : false;
        if (!$t) {
            return '';
        }
        $d = max(0, ($now ?? time()) - $t);
        if ($d < 90) {
            return 'منذ لحظات';
        }
        if ($d < 3600) {
            return 'منذ ' . (int) round($d / 60) . ' دقيقة';
        }
        if ($d < 86400) {
            return 'منذ ' . (int) round($d / 3600) . ' ساعة';
        }
        return 'منذ ' . (int) round($d / 86400) . ' يوم';
    }

    // ------------------------------------------------------------------ البريد

    public function mail(): array
    {
        $checks = [];
        $configured = false;
        try {
            $configured = class_exists('Mailer') && (new Mailer())->isConfigured();
        } catch (Throwable $e) {
        error_log('[PlatformHealthService] ignored error: ' . $e->getMessage());
        }
        if (!$configured) {
            $checks[] = $this->c('mail_config', 'إعداد البريد', 'fail', 'البريد مش متظبط - مفيش أي إيميل بيطلع من المنصة',
                'الأدمن ← التكاملات ← البريد (SMTP).');
        } else {
            $checks[] = $this->c('mail_config', 'إعداد البريد', 'ok', 'متظبط');
        }
        $s = MailLog::stats(24);
        if (!empty($s['unavailable'])) {
            $checks[] = $this->c('mail_delivery', 'الإرسال (آخر 24 ساعة)', 'warn', 'سجل البريد مش متاح', 'شغّل ملف قاعدة البيانات 2026_10_08_000003_admin_insights.sql');
        } elseif ($s['total'] === 0) {
            $checks[] = $this->c('mail_delivery', 'الإرسال (آخر 24 ساعة)', 'ok', 'مفيش رسايل اتبعتت');
        } else {
            $rate = $s['failed'] / max(1, $s['total']);
            $status = $s['failed'] === 0 ? 'ok' : ($rate >= 0.2 || $s['failed'] >= 5 ? 'fail' : 'warn');
            $checks[] = $this->c('mail_delivery', 'الإرسال (آخر 24 ساعة)', $status,
                "{$s['sent']} اتبعتت · {$s['failed']} فشلت" . ($s['failed'] && $s['last_error'] ? ' - آخر غلط: ' . mb_substr($s['last_error'], 0, 140) : ''),
                $s['failed'] ? 'افتح سجل البريد وشوف الرسايل اللي فشلت، ودوس اختبار في البريد (SMTP).' : null);
        }
        foreach ($this->mailClassChecks() as $check) {
            $checks[] = $check;
        }
        foreach ($this->listBounceChecks() as $check) {
            $checks[] = $check;
        }
        foreach ($this->automationRecipeChecks() as $check) {
            $checks[] = $check;
        }
        return ['title' => 'البريد', 'checks' => $checks, 'stats' => $s];
    }

    /** البريد حسب الفئة (حرج/عادي/جماعي): مرسل/مؤجّل/فاشل، تحذير لو الحرج اتأجل أكتر من 30 دقيقة، وأكتر 3 أنواع حجمًا (عشان الفيضان يبان) */
    private function mailClassChecks(): array
    {
        $checks = [];
        if (!class_exists('MailPolicy')) {
            return $checks;
        }
        $by = MailLog::statsByClass(24);
        $names = ['critical' => 'حرج', 'normal' => 'عادي', 'bulk' => 'جماعي/تنبيهات'];
        $lines = [];
        foreach ($by as $c => $v) {
            $lines[] = "{$names[$c]}: {$v['sent']} اتبعتت · {$v['deferred']} مؤجّلة · {$v['failed']} فشلت";
        }
        $pending = MailRetryQueue::pendingSummary();
        $failedCritical = $by['critical']['failed'];
        $status = $failedCritical >= 3 ? 'fail' : ($failedCritical > 0 ? 'warn' : 'ok');
        $checks[] = $this->c('mail_classes', 'البريد حسب الأولوية (24 ساعة)', $status,
            implode(' | ', $lines) . ($pending['pending'] ? " — منتظر إعادة محاولة: {$pending['pending']} (حرج {$pending['pending_critical']})" : ''),
            $failedCritical ? 'رسايل حرجة (تأكيد/استعادة/دخول) فشلت: راجع سجل البريد.' : null);

        $delay = MailRetryQueue::criticalDelays(30, 7);
        if ($delay['count'] > 0) {
            $checks[] = $this->c('mail_critical_delay', 'تأخير بريد العملاء الحرج', 'warn',
                "{$delay['count']} رسالة حرجة اتأخرت أكتر من 30 دقيقة في آخر 7 أيام (أقصاها {$delay['max_minutes']} دقيقة)",
                'المزوّد بيحدّ الإرسال: قلّل التنبيهات الجماعية أو اتصل بالمزوّد لرفع الحد.');
        }

        $top = MailLog::topContexts(24, 3);
        if ($top) {
            $checks[] = $this->c('mail_top_contexts', 'أكتر أنواع الرسايل حجمًا (24 ساعة)', 'ok',
                implode(' · ', array_map(fn ($t) => "{$t['context']}: {$t['count']}" . ($t['failed'] ? " ({$t['failed']} فشلت)" : ''), $top)));
        }
        return $checks;
    }
    /** سطر وصفات الأتمتة: كام وصفة وقفها قاطع الأمان وكام وصفة فيها أخطاء (من غير أي تغيير) */
    private function automationRecipeChecks(): array
    {
        if (!class_exists('AutomationRecipeEngine')) {
            return [];
        }
        try {
            $s = (new AutomationRecipeEngine($this->db))->platformSummary();
        } catch (Throwable $e) {
            return [];
        }
        if (empty($s['ready'])) {
            return [];
        }
        $paused = count($s['paused']);
        $errs = (int) $s['with_errors'];
        if ($paused === 0 && $errs === 0) {
            return [$this->c('automation_recipes', 'وصفات الأتمتة', 'ok',
                'اشتغلت آخر 24 ساعة: ' . $s['sent_24h'] . ' اتنفّذ · ' . $s['skipped_24h'] . ' اتخطى · ' . $s['failed_24h'] . ' فشل · مفيش وصفة موقوفة')];
        }
        $names = [];
        foreach (array_slice($s['paused'], 0, 5) as $p) {
            $def = AutomationRecipeCatalog::get((string) $p['recipe_key']);
            $names[] = ($def ? $def['name']['ar'] : $p['recipe_key']) . ' (حساب ' . (int) $p['user_id'] . ')';
        }
        return [$this->c('automation_recipes', 'وصفات الأتمتة', 'warn',
            $paused . ' وصفة موقوفة بقاطع الأمان' . ($names ? ': ' . implode('، ', $names) : '') . ' · ' . $errs . ' وصفة فيها أخطاء متتالية',
            'العميل اتبلّغ (إشعار + إيميل). لو الوقف متكرر راجع سجل التشغيل لحسابه واتأكد من إعدادات البريد.')];
    }

    /** تحذير نسبة الارتداد لكل قائمة بريد (فوق 2% تحذير، فوق 5% خطر؛ القوائم الصغيرة بتتجاهل). */
    private function listBounceChecks(): array
    {
        if (!class_exists('EmailListBounceService')) {
            return [];
        }
        try {
            $bad = array_values(array_filter((new EmailListBounceService($this->db))->rates(), static fn($r) => $r['severity'] !== 'ok'));
        } catch (Throwable $e) {
            return [];
        }
        if (!$bad) {
            return [$this->c('email_list_bounce', 'ارتداد قوائم البريد', 'ok', 'كل القوائم تحت حد التحذير (2%)')];
        }
        $worst = 'warn';
        $parts = [];
        foreach (array_slice($bad, 0, 5) as $r) {
            if ($r['severity'] === 'fail') {
                $worst = 'fail';
            }
            $parts[] = '«' . $r['name'] . '» (حساب ' . $r['user_id'] . ') ' . round($r['rate'] * 100, 1) . '% (' . $r['bounced'] . ' من ' . $r['total'] . ')';
        }
        return [$this->c('email_list_bounce', 'ارتداد قوائم البريد', $worst,
            count($bad) . ' قائمة نسبة الارتداد فيها عالية: ' . implode('، ', $parts),
            'نضّف القائمة (استبعد العناوين المرتدة) وراجع مصدر الاستيراد قبل أي حملة جديدة.')];
    }

    // ------------------------------------------------------------------ الطابور

    public function queue(): array
    {
        $checks = [];
        try {
            $q = $this->db->query("SELECT COUNT(*) pending, TIMESTAMPDIFF(MINUTE, MIN(available_at), NOW()) AS queue_delay_minutes FROM jobs WHERE status = 'pending' AND available_at <= NOW()")[0] ?? [];
            $pending = (int) ($q['pending'] ?? 0);
            $lag = (int) ($q['queue_delay_minutes'] ?? 0);
            $checks[] = $this->c('queue_lag', 'طابور المهام', $pending === 0 || $lag < 10 ? 'ok' : ($lag > 30 ? 'fail' : 'warn'),
                $pending === 0 ? 'فاضي' : "{$pending} مهمة مستنية - أقدمها من {$lag} دقيقة",
                $lag > 10 ? 'اتأكد إن مهمة queue شغالة في الكرونات.' : null);
            $f = $this->db->query("SELECT SUM(status = 'failed') failed, SUM(status = 'completed') done FROM jobs WHERE created_at >= DATE_SUB(NOW(), INTERVAL 1 DAY)")[0] ?? [];
            $failed = (int) ($f['failed'] ?? 0);
            $done = (int) ($f['done'] ?? 0);
            $rate = ($failed + $done) > 0 ? $failed / ($failed + $done) : 0;
            $checks[] = $this->c('queue_failures', 'مهام فشلت (24 ساعة)', $failed === 0 ? 'ok' : ($rate >= 0.2 ? 'fail' : 'warn'),
                $failed === 0 ? 'مفيش' : "{$failed} من " . ($failed + $done), $failed ? 'الأدمن ← المهام الخلفية.' : null);
        } catch (Throwable $e) {
            $checks[] = $this->c('queue_lag', 'طابور المهام', 'warn', 'تعذر القراءة');
        }
        if (($seo = $this->seoGenerationFailure()) !== null) {
            $checks[] = $seo;
        }
        return ['title' => 'طابور المهام', 'checks' => $checks];
    }

    /**
     * آخر فشل توليد مقالات السيو (آخر 3 أيام) بأكتر سبب تكرارًا. info لو الرفض مقصود من حارس الجودة
     * (سعر/مدة غير مؤكدة...) و warn لأي سبب تاني. null لو مفيش فشل.
     */
    public function seoGenerationFailure(): ?array
    {
        try {
            $rows = $this->db->query("SELECT error_message FROM seo_content_items WHERE status = 'failed' AND updated_at >= DATE_SUB(NOW(), INTERVAL 3 DAY)") ?: [];
        } catch (Throwable $e) {
            return null;
        }
        if (!$rows || !class_exists('SeoFailureReasons')) {
            return null;
        }
        $top = SeoFailureReasons::summarize(array_column($rows, 'error_message'), 1, 120)[0];
        $guard = $top['guard'];
        return $this->c('seo_generate_failure', 'فشل توليد مقالات السيو', $guard ? 'info' : 'warn',
            'آخر فشل توليد مقالات السيو: ' . $top['reason'] . ' (' . $top['count'] . ' عنصر)',
            $guard ? 'رفض مقصود من حارس الجودة (مش عطل): العميل يؤكد السعر/المدة في بيانات شركته.' : 'راجع الأدمن ← المهام الخلفية وسجل الأخطاء.');
    }

    // ------------------------------------------------------------------ المدفوعات

    public function payments(): array
    {
        $checks = [];
        try {
            $failed = (int) ($this->db->query("SELECT COUNT(*) v FROM payment_transactions WHERE status IN ('failed','declined','error') AND created_at >= DATE_SUB(NOW(), INTERVAL 1 DAY)")[0]['v'] ?? 0);
            $checks[] = $this->c('payments_failed', 'مدفوعات فشلت (24 ساعة)', $failed === 0 ? 'ok' : ($failed >= 5 ? 'fail' : 'warn'),
                $failed === 0 ? 'مفيش' : "{$failed} عملية", $failed ? 'الأدمن ← الدفع والكوبونات.' : null);
            $pastDue = (int) ($this->db->query("SELECT COUNT(*) v FROM subscriptions WHERE status = 'past_due'")[0]['v'] ?? 0);
            $checks[] = $this->c('past_due', 'اشتراكات متأخرة الدفع', $pastDue === 0 ? 'ok' : 'warn',
                $pastDue === 0 ? 'مفيش' : "{$pastDue} اشتراك في فترة السماح", $pastDue ? 'الأدمن ← الدفع والكوبونات: كلّمهم قبل ما الاشتراك يتلغي.' : null);
        } catch (Throwable $e) {
        error_log('[PlatformHealthService] ignored error: ' . $e->getMessage());
        }
        return ['title' => 'المدفوعات', 'checks' => $checks];
    }

    // ------------------------------------------------------------------ الأخطاء ورسايل العملاء

    /**
     * 1) أخطاء ملف اللوج آخر ساعة (عشان الأعطال اللي بتحصل بصمت - زي حفظ بيفشل من غير ما حد يعرف).
     * 2) رسايل العملاء اللي فشلت (تذكير الرحلة + ملخص الصبح): السكربت بيخلص "بنجاح" حتى لو
     *    كل الرسايل فشلت، فلازم نعدّ الفشل نفسه.
     */
    public function errors(): array
    {
        $checks = [];
        try {
            $log = new ErrorLogService($this->root . '/storage/logs');
            $n = $log->errorCount(60);
            $loops = (new ErrorLoopDetector($log))->loops();
            // غلط واحد بيتكرر مش 96 مشكلة: بنعدّه لوحده (وليه تنبيه واحد للمالك) ونحكم على الباقي بحجمه الحقيقي
            $inLoops = array_sum(array_column($loops, 'count'));
            $rest = max(0, $n - $inLoops);
            $status = $rest >= 100 ? 'fail' : ($rest >= 20 || $loops ? 'warn' : 'ok');
            if ($loops) {
                $top = $loops[0];
                $msg = 'غلط واحد بيتكرر ' . $top['count'] . ' مرة في ' . $top['area'] . ' (' . mb_substr($top['message'], 0, 80) . ')' . ($rest ? "، وباقي الأخطاء {$rest}" : '');
                $chk = $this->c('app_errors', 'أخطاء النظام (آخر ساعة)', $status, $msg, 'تنبيه واحد اتبعتلك؛ ابعت اسم المكان ده لمبرمجك. ده مش بيوقف المنصة.');
                $chk['loop'] = true;
                $checks[] = $chk;
            } else {
                $checks[] = $this->c('app_errors', 'أخطاء النظام (آخر ساعة)', $status,
                    $n === 0 ? 'مفيش' : "{$n} خطأ", $status !== 'ok' ? 'الأدمن ← أخطاء النظام: شوف إيه اللي بيتكرر.' : null);
            }
        } catch (Throwable $e) {
        error_log('[PlatformHealthService] ignored error: ' . $e->getMessage());
        }

        $failed = 0;
        $sent = 0;
        try {
            $r = $this->db->query(
                "SELECT SUM(reminder_status = 'failed') f, SUM(reminder_status LIKE 'sent%') s
                   FROM bookings WHERE reminder_sent_at >= DATE_SUB(NOW(), INTERVAL 1 DAY)"
            )[0] ?? [];
            $failed += (int) ($r['f'] ?? 0);
            $sent += (int) ($r['s'] ?? 0);
        } catch (Throwable $e) {
        error_log('[PlatformHealthService] ignored error: ' . $e->getMessage());
        }
        try {
            $r = $this->db->query(
                "SELECT SUM(last_status LIKE 'failed%') f, SUM(last_status LIKE 'sent%') s
                   FROM morning_brief_settings WHERE last_sent_on >= DATE_SUB(CURDATE(), INTERVAL 1 DAY)"
            )[0] ?? [];
            $failed += (int) ($r['f'] ?? 0);
            $sent += (int) ($r['s'] ?? 0);
        } catch (Throwable $e) {
        error_log('[PlatformHealthService] ignored error: ' . $e->getMessage());
        }
        if ($failed === 0) {
            $checks[] = $this->c('customer_messages', 'رسايل العملاء (تذكير/ملخص الصبح)', 'ok', $sent ? "{$sent} رسالة اتبعتت آخر 24 ساعة" : 'مفيش رسايل آخر 24 ساعة');
        } elseif ($sent === 0 && $failed >= 3) {
            $checks[] = $this->c('customer_messages', 'رسايل العملاء (تذكير/ملخص الصبح)', 'fail', "كل الرسايل فشلت ({$failed})",
                'غالبًا الواتساب (UltraMsg) أو الإيميل واقع - شوف التكاملات وصفحة الإيميلات.');
        } else {
            $checks[] = $this->c('customer_messages', 'رسايل العملاء (تذكير/ملخص الصبح)', $failed >= 5 ? 'warn' : 'ok',
                "{$failed} فشلت من " . ($failed + $sent) . ' آخر 24 ساعة', $failed >= 5 ? 'غالبًا أرقام غلط أو الواتساب مش متظبط عند بعض العملاء.' : null);
        }
        $checks[] = $this->monthlyReportCheck();
        $checks[] = $this->supportCheck();
        return ['title' => 'الأخطاء ورسايل العملاء', 'checks' => $checks];
    }

    /** تذكرة دعم أولوية عالية مستنية أول رد أكتر من 4 ساعات */
    private function supportCheck(): array
    {
        try {
            $h = SupportTicketService::HIGH_PRIORITY_SLA_HOURS;
            $r = SupportTicketService::staleHighPriority($h);
            if ($r['count'] > 0) {
                return $this->c('support_high_priority', 'تذاكر الدعم العاجلة', 'warn',
                    $r['count'] . " تذكرة أولوية عالية مستنية رد من أكتر من {$h} ساعات (الأقدم من " . substr((string) $r['oldest'], 0, 16) . ')',
                    'الأدمن ← تذاكر الدعم: فلتر «أولوية عالية» وردّ عليها الأول (دفع فاشل أو عميل مش قادر يدخل).');
            }
            return $this->c('support_high_priority', 'تذاكر الدعم العاجلة', 'ok', 'مفيش تذكرة عاجلة متأخرة');
        } catch (Throwable $e) {
            return $this->c('support_high_priority', 'تذاكر الدعم العاجلة', 'ok', 'مقدرناش نفحص');
        }
    }

    /** التقرير الشهري للعملاء: الجدول موجود؟ وإرسال الشهر اللي فات (خصوصًا في أول أيام الشهر) */
    private function monthlyReportCheck(): array
    {
        $label = 'التقرير الشهري للعملاء';
        try {
            $svc = new MonthlyReportService($this->db);
            if (!$svc->tablesReady()) {
                return $this->c('monthly_report', $label, 'warn', 'جداول التقرير الشهري لسه ماتطبقتش (الإرسال التلقائي واقف)',
                    'طبّق database/migrations/2026_11_09_000010_monthly_report.sql من phpMyAdmin.');
            }
            $period = MonthlyReportService::period()['key'];
            $rows = $this->db->query('SELECT status, COUNT(*) n FROM monthly_report_log WHERE period = ? GROUP BY status', [$period]) ?: [];
            $by = [];
            foreach ($rows as $r) {
                $by[(string) $r['status']] = (int) $r['n'];
            }
            $sent = $by['sent'] ?? 0;
            $failed = $by['failed'] ?? 0;
            $msg = "شهر {$period}: اتبعت {$sent}" . (!empty($by['skipped_no_activity']) ? '، من غير نشاط ' . $by['skipped_no_activity'] : '') . ($failed ? "، فشل {$failed}" : '');
            if ($failed > 0 && $failed >= max(3, $sent)) {
                return $this->c('monthly_report', $label, 'warn', $msg, 'غالبًا إعدادات الإيميل (SMTP). شوف صفحة الإيميلات؛ الكرون بيحاول لحد 3 مرات.');
            }
            return $this->c('monthly_report', $label, 'ok', $rows ? $msg : "شهر {$period}: لسه ماتبعتش حاجة (بيشتغل يوم 1-3 من الشهر)");
        } catch (Throwable $e) {
            return $this->c('monthly_report', $label, 'warn', 'مقدرناش نفحص: ' . mb_substr($e->getMessage(), 0, 100));
        }
    }

    // ------------------------------------------------------------------ السيرفر

    public function server(): array
    {
        $checks = [];
        $t = microtime(true);
        try {
            $this->db->query('SELECT 1');
            $ms = (int) round((microtime(true) - $t) * 1000);
            $checks[] = $this->c('database', 'قاعدة البيانات', $ms < 150 ? 'ok' : 'warn', $ms . ' ms');
        } catch (Throwable $e) {
            $checks[] = $this->c('database', 'قاعدة البيانات', 'fail', 'مش بترد');
        }
        $storage = $this->root . '/storage';
        $free = @disk_free_space($storage);
        $total = @disk_total_space($storage);
        if ($free !== false && $total) {
            $pct = (int) round(100 * $free / $total);
            $checks[] = $this->c('disk', 'المساحة', $pct > 15 ? 'ok' : ($pct > 7 ? 'warn' : 'fail'), $pct . '% فاضي (' . round($free / 1073741824, 1) . ' GB)',
                $pct <= 15 ? 'امسح اللوجات القديمة والنسخ الاحتياطية من storage.' : null);
        }
        try {
            $bk = (new DatabaseBackupService($this->root))->health();
            $checks[] = $this->c('db_backup', 'النسخ الاحتياطي لقاعدة البيانات', $bk['status'], $bk['message'], $bk['status'] === 'ok' ? null : 'تأكد إن الكرون شغّال، أو شغّل: php cron/scheduler.php --run=backup_database');
        } catch (Throwable $e) {
            $checks[] = $this->c('db_backup', 'النسخ الاحتياطي لقاعدة البيانات', 'warn', 'مقدرناش نفحص');
        }
        $writable = is_writable($storage);
        $checks[] = $this->c('storage', 'فولدر storage', $writable ? 'ok' : 'fail', $writable ? 'قابل للكتابة' : 'مش قابل للكتابة',
            $writable ? null : 'من Terminal: chown -R www:www storage');
        $checks[] = $this->c('php', 'PHP', version_compare(PHP_VERSION, '8.1', '>=') ? 'ok' : 'warn', PHP_VERSION);
        $envExposed = is_file($this->root . '/public_html/.env');
        if ($envExposed) {
            $checks[] = $this->c('env_exposed', 'ملف .env', 'fail', 'فيه نسخة من .env جوه public_html', 'امسحها فورًا - أي حد يقدر يقراها.');
        }
        return ['title' => 'السيرفر', 'checks' => $checks];
    }

    // ------------------------------------------------------------------ أمان حسابات الأدمن

    /** تحذير لو فيه أدمن/Super Admin من غير تحقق بخطوتين (2FA) */
    public function adminSecurity(): array
    {
        $checks = [];
        try {
            $bad = AdminRoleReview::without2fa($this->db);
            $total = (int) ($this->db->query("SELECT COUNT(*) c FROM users WHERE role IN ('admin','super_admin') AND deleted_at IS NULL AND status = 'active'")[0]['c'] ?? 0);
            if ($bad) {
                $names = implode('، ', array_map(static fn ($b) => $b['email'], array_slice($bad, 0, 5)));
                $checks[] = $this->c('admin_2fa', 'التحقق بخطوتين للأدمن', 'warn',
                    count($bad) . ' من ' . $total . ' حساب أدمن من غير 2FA: ' . $names . (count($bad) > 5 ? ' …' : ''),
                    'فعّل 2FA لكل حساب أدمن أو نزّل اللي مش محتاج صلاحيات من «مراجعة الأدوار» (/admin/role-review).');
            } else {
                $checks[] = $this->c('admin_2fa', 'التحقق بخطوتين للأدمن', 'ok', 'كل حسابات الأدمن (' . $total . ') مفعّل عليها 2FA');
            }
        } catch (Throwable $e) {
            $checks[] = $this->c('admin_2fa', 'التحقق بخطوتين للأدمن', 'warn', 'مقدرناش نفحص: ' . mb_substr($e->getMessage(), 0, 120));
        }
        return ['title' => 'أمان حسابات الأدمن', 'checks' => $checks];
    }

    // ------------------------------------------------------------------ تحديثات قاعدة البيانات

    public function schema(): array
    {
        $checks = [];
        $detail = null;
        try {
            $detail = (new SchemaUpdater())->status();
            $pending = $detail['pending_files'];
            $checks[] = $this->c('migrations', 'ملفات التحديث', $pending ? 'warn' : 'ok',
                $pending ? $pending . ' ملف لسه ماتطبقش' : 'كله متطبق',
                $pending ? 'دوس "طبّق تحديثات قاعدة البيانات" تحت.' : null);
            $en = count($detail['enums']);
            $checks[] = $this->c('enums', 'قيم الأعمدة (ENUM)', $en ? 'warn' : 'ok',
                $en ? $en . ' عمود ناقصه قيم الكود محتاجها (الحفظ ممكن يفشل بـ Data truncated)' : 'متوافقة مع الكود',
                $en ? 'دوس "طبّق تحديثات قاعدة البيانات" تحت.' : null);
        } catch (Throwable $e) {
            $checks[] = $this->c('migrations', 'ملفات التحديث', 'warn', 'مقدرناش نفحص: ' . mb_substr($e->getMessage(), 0, 120));
        }
        return ['title' => 'تحديثات قاعدة البيانات', 'checks' => $checks, 'detail' => $detail];
    }

    // ------------------------------------------------------------------ أدوات

    /** وقت من state.json (مكتوب بتوقيت المنظّم) → timestamp */
    private function cronTs(?string $v): ?int
    {
        if (!$v) {
            return null;
        }
        static $tz = null;
        if ($tz === null) {
            $name = getenv('CRON_TIMEZONE') ?: ($_ENV['CRON_TIMEZONE'] ?? '');
            if ($name === '' && is_file($this->root . '/.env') && preg_match('/^\s*CRON_TIMEZONE\s*=\s*"?([^"\s#]+)/m', (string) @file_get_contents($this->root . '/.env'), $m)) {
                $name = $m[1];
            }
            try {
                $tz = new DateTimeZone($name ?: 'Africa/Cairo');
            } catch (Throwable $e) {
                $tz = new DateTimeZone('Africa/Cairo');
            }
        }
        try {
            return (new DateTimeImmutable($v, $tz))->getTimestamp();
        } catch (Throwable $e) {
            return null;
        }
    }

    private function c(string $key, string $label, string $status, string $message, ?string $action = null): array
    {
        return ['key' => $key, 'label' => $label, 'status' => $status, 'message' => $message, 'action' => $action];
    }

    /** تقدير كل قد إيه بتشتغل المهمة بالدقايق من الـ cron expression */
    public static function intervalMinutes(string $expr): int
    {
        $f = preg_split('/\s+/', trim($expr));
        if (count($f) !== 5) {
            return 60;
        }
        [$m, $h, $dom, , $dow] = $f;
        if ($dow !== '*') {
            return 10080;
        }
        if ($dom !== '*') {
            return 43200;
        }
        if ($h !== '*' && strpos($h, '*/') !== 0) {
            return 1440 / max(1, count(explode(',', $h)));
        }
        if (strpos($h, '*/') === 0) {
            return 60 * max(1, (int) substr($h, 2));
        }
        if ($m === '*') {
            return 1;
        }
        if (strpos($m, '*/') === 0) {
            return max(1, (int) substr($m, 2));
        }
        return (int) max(1, 60 / max(1, count(explode(',', $m))));
    }

    public static function every(int $min): string
    {
        if ($min <= 1) {
            return 'دقيقة';
        }
        if ($min < 60) {
            return $min . ' دقيقة';
        }
        if ($min < 1440) {
            return ($min / 60) . ' ساعة';
        }
        if ($min < 10080) {
            return 'يوم';
        }
        return $min >= 43200 ? 'شهر' : 'أسبوع';
    }

    public static function ago(int $sec): string
    {
        if ($sec < 90) {
            return $sec . ' ثانية';
        }
        if ($sec < 5400) {
            return round($sec / 60) . ' دقيقة';
        }
        if ($sec < 172800) {
            return round($sec / 3600) . ' ساعة';
        }
        return round($sec / 86400) . ' يوم';
    }
}
