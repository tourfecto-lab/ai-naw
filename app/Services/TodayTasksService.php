<?php

/**
 * Tourfecto - «إيه اللي أعمله النهاردة»: أهم 3 مهام للعميل مرتبة بالأثر، كل مهمة بزرار واحد يوديه للصفحة الصح.
 *
 * المبدأ: مفيش تخمين. كل مهمة بتطلع من رقم حقيقي في قاعدة البيانات (حجوزات مستنية، رسايل ماتردش عليها، تقييمات
 * سلبية، اشتراك، خطوات إعداد ناقصة...) وبتتعرض معاها جملة «ليه» فيها الرقم نفسه.
 *
 * قاعدة الترتيب (مشروحة، مش صندوق أسود):
 *   score = impact × (0.5 + 0.5 × urgency)
 *   impact  (0-100): قد إيه المهمة بتأثر على الفلوس أو السمعة (فلوس بتضيع/عميل مستني = أعلى)
 *   urgency (0-1)  : قد إيه الأمر مستعجل (مهلة بتخلص، عميل مستني من ساعات...)
 * التكرار: كذا إشارة على نفس الموضوع (group) بتطلع مهمة واحدة بس، الأعلى درجة.
 * التأجيل/التم: متخزنين لكل مستخدم في activity_logs (module=today_tasks) - من غير جدول جديد.
 * الإشارات المرتبطة بخدمات Meta/Google (قنوات الشات، تقييمات جوجل) مابتظهرش إلا لو القناة مربوطة فعلًا عند العميل.
 */
class TodayTasksService
{
    public const MAX_TASKS = 3;
    public const MODULE = 'today_tasks';
    public const SNOOZE_HOURS = 24;
    public const DONE_HOURS = 168; // أسبوع: لو الإشارة لسه موجودة بعد كده هتظهر تاني

    private Database $db;

    public function __construct(?Database $db = null)
    {
        $this->db = $db ?: Database::getInstance();
    }

    // ------------------------------------------------------------------ الواجهة

    /**
     * @return array{tasks:array<int,array>, hidden:int, empty:bool}
     */
    public function forUser(int $userId, ?int $now = null): array
    {
        $now = $now ?? time();
        $owner = $this->scopeOf($userId);
        $candidates = $this->collect($owner, $now);
        $states = $this->states($userId, $now);
        $ranked = self::rank($candidates, $states, $now);
        return [
            'tasks' => $ranked['tasks'],
            'hidden' => $ranked['hidden'],
            'empty' => count($ranked['tasks']) === 0,
        ];
    }

    public function snooze(int $userId, string $key, ?int $hours = null): bool
    {
        return $this->mark($userId, $key, 'snooze', max(1, min(168, $hours ?? self::SNOOZE_HOURS)));
    }

    public function done(int $userId, string $key): bool
    {
        return $this->mark($userId, $key, 'done', self::DONE_HOURS);
    }

    public static function validKey(string $key): bool
    {
        return (bool) preg_match('/^[a-z0-9_]{1,60}$/', $key);
    }

    // ------------------------------------------------------------------ الترتيب (دالة نقية)

    public static function score(array $c): float
    {
        $impact = max(0.0, min(100.0, (float) ($c['impact'] ?? 0)));
        $urgency = max(0.0, min(1.0, (float) ($c['urgency'] ?? 0)));
        return round($impact * (0.5 + 0.5 * $urgency), 1);
    }

    /**
     * @param array<int,array> $candidates كل واحد: key, group, impact, urgency, + حقول العرض
     * @param array<string,array{state:string,until:int}> $states
     * @return array{tasks:array<int,array>, hidden:int}
     */
    public static function rank(array $candidates, array $states, int $now): array
    {
        $best = [];
        foreach ($candidates as $c) {
            if (empty($c['key']) || empty($c['url'])) {
                continue;
            }
            $c['score'] = self::score($c);
            $group = (string) ($c['group'] ?? $c['key']);
            if (!isset($best[$group]) || $c['score'] > $best[$group]['score']) {
                $best[$group] = $c;
            }
        }
        $visible = [];
        $hidden = 0;
        foreach ($best as $c) {
            $st = $states[$c['key']] ?? null;
            if ($st && (int) $st['until'] > $now) {
                $hidden++;
                continue;
            }
            $visible[] = $c;
        }
        usort($visible, static fn ($a, $b) => [$b['score'], $a['key']] <=> [$a['score'], $b['key']]);
        $tasks = array_slice($visible, 0, self::MAX_TASKS);
        foreach ($tasks as $i => $t) {
            $tasks[$i]['rank'] = $i + 1;
        }
        return ['tasks' => $tasks, 'hidden' => $hidden];
    }

    // ------------------------------------------------------------------ تجميع الإشارات

    /** @return array<int,array> */
    public function collect(int $owner, int $now): array
    {
        $out = [];
        $add = static function (array $t) use (&$out): void {
            $out[] = $t;
        };

        // اشتراك محتاج تفعيل/قرّب يخلص: أعلى أثر لأن الخدمات ممكن تقف
        try {
            $sub = class_exists('Subscription') ? Subscription::activeSubscriptionRow($owner) : null;
            if ($sub && ($sub['status'] ?? '') === 'past_due') {
                $add($this->task('sub_past_due', 'subscription', '⚠️', 'فعّل باقتك عشان الخدمات ماتقفش', 'اشتراكك محتاج تفعيل أو تجديد، وبعد فترة السماح الخدمات بتقف.', '/plans', 'فعّل دلوقتي', 95, 1.0));
            } elseif ($sub && ($sub['status'] ?? '') === 'trialing' && !empty($sub['trial_ends_at'])) {
                $days = (int) ceil((strtotime((string) $sub['trial_ends_at']) - $now) / 86400);
                if ($days <= 3) {
                    $add($this->task('sub_trial_ending', 'subscription', '🎁', 'اختار باقتك قبل ما التجربة تخلص', 'باقي ' . max(0, $days) . ' يوم على نهاية تجربتك المجانية.', '/plans', 'شوف الباقات', 80, $days <= 1 ? 1.0 : 0.7));
                }
            } elseif ($sub && !empty($sub['expiry_date'])) {
                $days = (int) floor((strtotime((string) $sub['expiry_date']) - $now) / 86400);
                if ($days >= 0 && $days <= 7) {
                    $add($this->task('sub_expiring', 'subscription', '⏰', 'جدّد اشتراكك', 'اشتراكك هينتهي خلال ' . $days . ' يوم.', '/subscription', 'جدّد الاشتراك', 75, 1 - $days / 8));
                }
            }
        } catch (Throwable $e) {
            error_log('[TodayTasksService] subscription: ' . $e->getMessage());
        }

        // حجوزات مستنية تأكيد
        $pend = $this->row("SELECT COUNT(*) c, MIN(created_at) oldest, COALESCE(SUM(total_amount),0) amt FROM bookings WHERE user_id = ? AND status = 'pending' AND start_date >= CURDATE()", [$owner]);
        if ((int) ($pend['c'] ?? 0) > 0) {
            $n = (int) $pend['c'];
            $hrs = !empty($pend['oldest']) ? max(0, (int) floor(($now - strtotime((string) $pend['oldest'] . ' UTC')) / 3600)) : 0;
            $amt = (float) ($pend['amt'] ?? 0);
            $reason = $n . ' حجز مستني تأكيدك' . ($hrs >= 1 ? '، أقدمهم من ' . $hrs . ' ساعة' : '')
                . ($amt > 0 ? ' (إجمالي ' . rtrim(rtrim(number_format($amt, 2, '.', ','), '0'), '.') . ')' : '') . '.';
            $add($this->task('pending_bookings', 'bookings', '⏳', 'أكّد الحجوزات المستنية', $reason, '/bookings', 'افتح الحجوزات', min(100, 80 + $n * 2), max(0.5, min(1.0, $hrs / 24))));
        }

        // رسايل عملاء مستنية (القنوات المربوطة بس)
        $chan = $this->availableChannels($owner);
        $in = implode(',', array_fill(0, count($chan), '?'));
        $chat = $this->row(
            "SELECT COUNT(*) c, SUM(CASE WHEN c.ai_status = 'human' THEN 1 ELSE 0 END) h FROM ai_conversations c JOIN websites w ON w.id = c.website_id
              WHERE w.user_id = ? AND c.unread_count > 0 AND c.status IN ('open','pending') AND c.channel IN ($in)",
            array_merge([$owner], $chan)
        );
        if ((int) ($chat['c'] ?? 0) > 0) {
            $n = (int) $chat['c'];
            $h = (int) ($chat['h'] ?? 0);
            $reason = $n . ' محادثة فيها رسايل ماتقرتش' . ($h > 0 ? '، منهم ' . $h . ' البوت حوّلهم لك' : '') . '.';
            $add($this->task('unread_chats', 'chat', '💬', $h > 0 ? 'عملاء مستنيين ردك انت' : 'رُد على رسايل العملاء', $reason, '/chat', 'افتح الشات', min(100, 60 + $h * 10 + $n * 2), $h > 0 ? 0.9 : 0.5));
        }

        // تقييمات سلبية من غير رد (جوجل بس لو مربوط)
        $googleOk = $this->hasConnection($owner, ['google_business']);
        $platCol = $googleOk ? '' : $this->reviewPlatformColumn();
        $bad = [];
        if ($googleOk || $platCol !== '') { // من غير عمود المنصة ومن غير جوجل مربوط مانقدرش نستثني تقييمات جوجل: نسكت أأمن
            $bad = $this->row(
                "SELECT COUNT(*) c, MIN(rating) lowest FROM reviews WHERE user_id = ? AND rating > 0 AND rating <= 3 AND reply_sent_at IS NULL
                    AND created_at >= (NOW() - INTERVAL 14 DAY)" . ($googleOk ? '' : " AND $platCol <> 'google_business'"),
                [$owner]
            );
        }
        if ((int) ($bad['c'] ?? 0) > 0) {
            $n = (int) $bad['c'];
            $add($this->task('bad_reviews', 'reputation', '⭐', 'رُد على التقييمات السلبية', $n . ' تقييم 3 نجوم أو أقل من آخر 14 يوم لسه من غير رد (أقل تقييم ' . rtrim(rtrim(number_format((float) $bad['lowest'], 1), '0'), '.') . ').', '/reputation/reviews', 'شوف التقييمات', min(100, 65 + $n * 5), 0.8));
        }

        // قرارات مستنية موافقتك
        $ap = (int) ($this->row("SELECT COUNT(*) c FROM automation_decisions WHERE user_id = ? AND status = 'pending'", [$owner])['c'] ?? 0);
        if ($ap > 0) {
            $add($this->task('approvals', 'automation', '🤖', 'راجع الحاجات المستنية موافقتك', $ap . ' قرار من الأتمتة مستني موافقتك.', '/automation', 'راجع الموافقات', min(85, 50 + $ap * 4), 0.5));
        }

        // خطة السوشيال جاهزة للمراجعة
        $sp = (int) ($this->row("SELECT COUNT(*) c FROM social_autopilot_settings WHERE user_id = ? AND last_status = 'waiting_review'", [$owner])['c'] ?? 0);
        if ($sp > 0) {
            $add($this->task('social_plan', 'social', '📣', 'اعتمد خطة السوشيال', 'فيه ' . $sp . ' خطة سوشيال جاهزة ومستنية مراجعتك.', '/social', 'راجع الخطة', 45, 0.3));
        }

        // خطوات إعداد ناقصة (من أول موقع لحد الدفع) - واحدة بس: الأقرب لأول حجز
        $setup = $this->nextSetupStep($owner);
        if ($setup) {
            $add($setup);
        }

        return $out;
    }

    /** الخطوة الناقصة الأقرب لأول حجز، أو null لو كله تمام */
    private function nextSetupStep(int $owner): ?array
    {
        $c = fn (string $sql) => (int) ($this->row($sql, [$owner])['c'] ?? 0);
        $published = $c("SELECT COUNT(*) c FROM generated_websites WHERE user_id = ? AND status = 'published'");
        $sites = $c('SELECT COUNT(*) c FROM generated_websites WHERE user_id = ?');
        if ($published === 0) {
            return $this->task('setup_site', 'setup', '🌐', $sites > 0 ? 'انشر موقع الحجز' : 'اعمل موقع الحجز', $sites > 0 ? 'عندك ' . $sites . ' موقع لسه مسوّدة، ومحدش يقدر يحجز منه قبل ما تنشره.' : 'لسه معندكش موقع، ودي أول خطوة لأول حجز.', '/website-builder', $sites > 0 ? 'انشر الموقع' : 'ابدأ الموقع', 70, 0.4);
        }
        if ($c('SELECT COUNT(*) c FROM crm_products WHERE user_id = ? AND is_active = 1 AND website_id IS NOT NULL AND tour_slug IS NOT NULL') === 0) {
            return $this->task('setup_tour', 'setup', '🧳', 'ضيف رحلة قابلة للحجز', 'موقعك منشور بس مفيهوش ولا رحلة تتحجز.', '/website-builder', 'ضيف رحلة', 68, 0.4);
        }
        if ($c('SELECT COUNT(*) c FROM inventory WHERE user_id = ? AND date >= CURDATE() AND capacity > 0') === 0) {
            return $this->task('setup_availability', 'setup', '📅', 'حدد الأماكن المتاحة', 'مفيش أماكن متاحة في أي تاريخ جاي، فالعميل مش هيلاقي ميعاد يحجزه.', '/bookings', 'حدد التواريخ', 66, 0.4);
        }
        $pay = $c("SELECT COUNT(*) c FROM operator_payment_settings WHERE user_id = ? AND mode <> 'request'")
            + (class_exists('OperatorPayments') && OperatorPayments::hasManualMethods($owner) ? 1 : 0);
        if ($pay === 0) {
            return $this->task('setup_payment', 'setup', '💳', 'فعّل طريقة دفع', 'لسه مفيش طريقة دفع متفعّلة، فالحجز بيفضل طلب من غير عربون.', '/bookings?pay=setup', 'فعّل الدفع', 62, 0.3);
        }
        return null;
    }

    // ------------------------------------------------------------------ مساعدات

    private function task(string $key, string $group, string $icon, string $title, string $reason, string $url, string $cta, float $impact, float $urgency): array
    {
        return [
            'key' => $key, 'group' => $group, 'icon' => $icon, 'title' => $title, 'reason' => $reason,
            'url' => $url, 'cta' => $cta, 'impact' => $impact, 'urgency' => round($urgency, 2),
        ];
    }

    private function row(string $sql, array $params): array
    {
        try {
            return $this->db->query($sql, $params)[0] ?? [];
        } catch (Throwable $e) {
            return [];
        }
    }

    private function scopeOf(int $userId): int
    {
        $owner = (int) ($this->row('SELECT owner_user_id c FROM users WHERE id = ? LIMIT 1', [$userId])['c'] ?? 0);
        return $owner > 0 ? $owner : $userId;
    }

    /** اسم عمود منصة التقييم (الإنتاج والاختبار مختلفين: source_platform / platform) أو '' لو مفيش */
    private function reviewPlatformColumn(): string
    {
        foreach (['source_platform', 'platform'] as $col) {
            try {
                if ($this->db->query("SHOW COLUMNS FROM reviews LIKE '$col'")) {
                    return $col;
                }
            } catch (Throwable $e) {
                return '';
            }
        }
        return '';
    }

    /** @param string[] $platforms */
    private function hasConnection(int $owner, array $platforms): bool
    {
        $in = implode(',', array_fill(0, count($platforms), '?'));
        return (int) ($this->row("SELECT COUNT(*) c FROM platform_connections WHERE user_id = ? AND status = 'connected' AND platform IN ($in)", array_merge([$owner], $platforms))['c'] ?? 0) > 0;
    }

    /** قنوات الشات اللي ينفع نرد عليها فعلًا (واتساب/ماسنجر/إنستجرام لازم يكونوا مربوطين) */
    private function availableChannels(int $owner): array
    {
        $ch = ['website_chat', 'email'];
        if ($this->hasConnection($owner, ['whatsapp', 'whatsapp_qr', 'ultramsg'])) {
            $ch[] = 'whatsapp';
        }
        if ($this->hasConnection($owner, ['facebook', 'messenger'])) {
            $ch[] = 'messenger';
        }
        if ($this->hasConnection($owner, ['instagram'])) {
            $ch[] = 'instagram';
        }
        return $ch;
    }

    /** @return array<string,array{state:string,until:int}> آخر حالة لكل مهمة */
    private function states(int $userId, int $now): array
    {
        $out = [];
        try {
            $rows = $this->db->query(
                'SELECT action, meta, UNIX_TIMESTAMP(created_at) ts FROM activity_logs WHERE user_id = ? AND module = ? AND created_at >= (NOW() - INTERVAL 8 DAY) ORDER BY id ASC LIMIT 500',
                [$userId, self::MODULE]
            );
        } catch (Throwable $e) {
            return [];
        }
        foreach ($rows as $r) {
            $m = json_decode((string) ($r['meta'] ?? ''), true);
            $key = is_array($m) ? (string) ($m['key'] ?? '') : '';
            if ($key === '' || !in_array($r['action'], ['snooze', 'done'], true)) {
                continue;
            }
            $until = (int) ($m['until'] ?? 0);
            $out[$key] = ['state' => (string) $r['action'], 'until' => $until]; // الأحدث يكسب
        }
        return $out;
    }

    private function mark(int $userId, string $key, string $action, int $hours): bool
    {
        if (!self::validKey($key)) {
            return false;
        }
        try {
            return $this->db->exec(
                'INSERT INTO activity_logs (user_id, module, action, meta) VALUES (?, ?, ?, ?)',
                [$userId, self::MODULE, $action, json_encode(['key' => $key, 'until' => time() + $hours * 3600], JSON_UNESCAPED_UNICODE)]
            );
        } catch (Throwable $e) {
            return false;
        }
    }
}
