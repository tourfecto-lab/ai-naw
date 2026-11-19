<?php

/**
 * Tourfecto - حارس تكلفة المنصة (Cost Guard).
 *
 * قبل أي نداء مدفوع: if (!CostGuard::allow('gemini', 0.01)) { return failure(CostGuard::lastReason()); }
 *  - kill switch يدوي لكل مزوّد (system_settings cost_paused_<provider> = 1)
 *  - ميزانية شهرية لكل مزوّد (cost_budget_<provider>) وميزانية عامة (cost_budget_global): لو الصرف + التكلفة المتوقعة هيعدّيها بنوقف المزوّد لباقي الشهر
 *  - تنبيهات 50% / 80% / 100% مرة واحدة لكل عتبة في الشهر (إيميل critical + إشعار جوه اللوحة)
 * النداء المحجوب مابيتحسبش على رصيد أي عميل، لأن المتصل بيرجع قبل ما يستهلك أي حصة.
 * قيمة الميزانية لازم تكون > 0؛ القيمة الفاضية/صفر/غلط بترجع للافتراضي (وقف المزوّد بيتم بالـ kill switch).
 * أي عطل داخلي في الحارس = السماح (fail-open) عشان ما نوقفش الخدمة بسبب عطل في العدّاد.
 */
class CostGuard
{
    public const THRESHOLDS = [50, 80, 100];
    private const CACHE_TTL = 15;

    /** @var array<string,array{t:int,v:mixed}> */
    private static array $cache = [];
    /** @var array<string,bool> عتبات اتبعتت في الطلب ده (عشان ماننديش على الـ DB كل مرة) */
    private static array $fired = [];
    private static ?string $lastReason = null;
    /** @var callable|null (string[] $to, string $subject, string $html): bool */
    public static $mailSender = null;
    public static bool $notifyInApp = true;

    public static function resetCache(): void
    {
        self::$cache = [];
        self::$fired = [];
        self::$lastReason = null;
    }

    public static function lastReason(): ?string
    {
        return self::$lastReason;
    }

    // ------------------------------------------------------------------ الإعدادات

    private static function setting(string $key, string $default = ''): string
    {
        $c = self::$cache['s:' . $key] ?? null;
        if ($c && $c['t'] >= CostLedger::now() - self::CACHE_TTL) {
            return (string) $c['v'];
        }
        try {
            $v = (new SystemSettingsService())->get($key, $default);
        } catch (Throwable $e) {
            $v = $default;
        }
        self::$cache['s:' . $key] = ['t' => CostLedger::now(), 'v' => $v];
        return $v;
    }

    public static function label(string $provider): string
    {
        return $provider === 'global' ? 'المنصة كلها' : (CostLedger::PROVIDERS[$provider][0] ?? $provider);
    }

    /** الميزانية الشهرية الفعلية لمزوّد (أو 'global') بالدولار: null = مزوّد غير معروف وملوش ميزانية خاصة */
    public static function budget(string $provider): ?float
    {
        if ($provider === 'global') {
            $default = CostLedger::DEFAULT_GLOBAL_BUDGET;
        } elseif (isset(CostLedger::PROVIDERS[$provider])) {
            $default = (float) CostLedger::PROVIDERS[$provider][1];
        } else {
            return null;
        }
        $raw = self::setting('cost_budget_' . $provider, '');
        $v = is_numeric($raw) ? (float) $raw : 0.0;
        return is_finite($v) && $v > 0 ? round($v, 2) : $default;
    }

    public static function isPaused(string $provider): bool
    {
        return self::setting('cost_paused_' . $provider, '0') === '1';
    }

    private static function spend(string $provider): float
    {
        $month = CostLedger::month();
        $k = 'sp:' . $month . ':' . $provider;
        $c = self::$cache[$k] ?? null;
        if ($c && $c['t'] >= CostLedger::now() - self::CACHE_TTL) {
            return (float) $c['v'];
        }
        $v = $provider === 'global' ? CostLedger::monthTotal($month) : CostLedger::monthSpend($provider, $month);
        self::$cache[$k] = ['t' => CostLedger::now(), 'v' => $v];
        return $v;
    }

    /** CostLedger::record بيزوّد الكاش المحلي فالفحص اللي بعده في نفس الطلب يشوف الصرف الجديد */
    public static function noteSpend(string $provider, float $cost): void
    {
        $month = CostLedger::month();
        foreach ([$provider, 'global'] as $p) {
            $k = 'sp:' . $month . ':' . $p;
            if (isset(self::$cache[$k])) {
                self::$cache[$k]['v'] = (float) self::$cache[$k]['v'] + $cost;
            }
        }
    }

    // ------------------------------------------------------------------ القرار

    /**
     * @return array{allowed:bool,code:string,message:?string,provider:string,spend:float,budget:?float}
     */
    public static function check(string $provider, float $estimatedCost = 0.0, array $ctx = []): array
    {
        $provider = CostLedger::slug($provider, 32);
        $ok = ['allowed' => true, 'code' => 'ok', 'message' => null, 'provider' => $provider, 'spend' => 0.0, 'budget' => null];
        try {
            if (!is_finite($estimatedCost) || $estimatedCost < 0) {
                $estimatedCost = 0.0;
            }
            $label = self::label($provider);
            if (self::isPaused($provider)) {
                return self::deny($provider, 'paused', "خدمة {$label} متوقفة مؤقتًا من إدارة المنصة. جرّب بعد شوية. ومحسبناش عليك أي رصيد.", 0.0, null);
            }
            $spend = self::spend($provider);
            $budget = self::budget($provider);
            $ok['spend'] = $spend;
            $ok['budget'] = $budget;
            if ($budget !== null && round($spend + $estimatedCost, 6) > $budget) {
                return self::deny($provider, 'provider_cap', "وصلنا للحد الشهري لخدمة {$label} على مستوى المنصة، والخدمة هترجع مع بداية الشهر الجاي أو أول ما الإدارة ترفع الحد. ومحسبناش عليك أي رصيد.", $spend, $budget);
            }
            if (self::isPaused('global')) {
                return self::deny('global', 'paused', 'كل الخدمات المدفوعة متوقفة مؤقتًا من إدارة المنصة. جرّب بعد شوية. ومحسبناش عليك أي رصيد.', 0.0, null);
            }
            $gSpend = self::spend('global');
            $gBudget = (float) self::budget('global');
            if (round($gSpend + $estimatedCost, 6) > $gBudget) {
                return self::deny('global', 'global_cap', 'وصلنا للحد الشهري الإجمالي لتكلفة الخدمات المدفوعة على المنصة، والخدمات هترجع مع بداية الشهر الجاي أو أول ما الإدارة ترفع الحد. ومحسبناش عليك أي رصيد.', $gSpend, $gBudget);
            }
            self::$lastReason = null;
            return $ok;
        } catch (Throwable $e) {
            return $ok; // fail-open
        }
    }

    public static function allow(string $provider, float $estimatedCost = 0.0, array $ctx = []): bool
    {
        return self::check($provider, $estimatedCost, $ctx)['allowed'];
    }

    /** رد جاهز بشكل ردود الـ AI لما النداء يتحجب (من غير ما يلمس أي حصة) */
    public static function blockedResponse(string $provider, float $estimatedCost = 0.0): ?array
    {
        $d = self::check($provider, $estimatedCost);
        if ($d['allowed']) {
            return null;
        }
        return [
            'success' => false,
            'error' => $d['message'],
            'customer_message' => $d['message'],
            'error_kind' => 'platform_budget',
            'diag_code' => 'COST-' . strtoupper($d['code']),
            'http_code' => 503,
            'quota_charged' => false,
        ];
    }

    private static function deny(string $provider, string $code, string $message, float $spend, ?float $budget): array
    {
        self::$lastReason = $message;
        if ($code !== 'paused') {
            self::logEvent($provider, 'auto_stop', 'stop:' . CostLedger::month() . ':' . $provider, "اتوقف تلقائيًا لباقي الشهر: الصرف {$spend}$ من حد " . ($budget ?? '?') . '$', $spend, $budget);
        }
        return ['allowed' => false, 'code' => $code, 'message' => $message, 'provider' => $provider, 'spend' => $spend, 'budget' => $budget];
    }

    // ------------------------------------------------------------------ تنبيهات العتبات

    /** بيتنده بعد كل record(): لو الصرف عدّى 50/80/100% من ميزانية المزوّد أو العامة، بيبعت تنبيه مرة واحدة للعتبة في الشهر */
    public static function afterRecord(string $provider, string $month): void
    {
        try {
            foreach ([$provider, 'global'] as $p) {
                $budget = self::budget($p);
                if ($budget === null || $budget <= 0) {
                    continue;
                }
                $spend = self::spend($p);
                $pct = $spend / $budget * 100;
                foreach (self::THRESHOLDS as $t) {
                    if ($pct + 1e-9 < $t) {
                        continue;
                    }
                    $mk = $month . ':' . $p . ':' . $t;
                    if (isset(self::$fired[$mk])) {
                        continue;
                    }
                    self::$fired[$mk] = true;
                    self::fireAlert($p, $t, $month, $spend, $budget);
                }
            }
        } catch (Throwable $e) {
            // التنبيه مش لازم يكسر التسجيل
        }
    }

    private static function fireAlert(string $provider, int $threshold, string $month, float $spend, float $budget): void
    {
        $key = 'alert:' . $month . ':' . $provider . ':' . $threshold;
        $label = self::label($provider);
        $detail = "وصل {$threshold}% من ميزانية {$label}";
        if (!self::claimEvent($provider, 'alert', $key, $detail, $spend, $budget)) {
            return;
        }
        $sp = number_format($spend, 2);
        $bd = number_format($budget, 2);
        $title = $threshold >= 100
            ? "تكلفة {$label} وصلت للحد الشهري ({$bd}$): الخدمة اتوقفت لباقي الشهر"
            : "تكلفة {$label} وصلت {$threshold}% من الميزانية الشهرية";
        $body = "الصرف الشهري لحد دلوقتي {$sp}$ من ميزانية {$bd}$." . ($threshold >= 100 ? ' الطلبات المدفوعة لـ' . $label . ' متوقفة لحد أول الشهر الجاي أو لحد ما ترفع الحد من صفحة تكلفة المنصة.' : ' راجع صفحة تكلفة المنصة.');
        if ($threshold >= 100) {
            self::logEvent($provider, 'auto_stop', 'stop:' . $month . ':' . $provider, $detail, $spend, $budget);
        }
        if (self::$notifyInApp) {
            try {
                foreach (Database::getInstance()->query("SELECT id FROM users WHERE role IN ('admin','super_admin')") ?: [] as $u) {
                    Notification::notify((int) $u['id'], 'cost_guard', $title, $body, '/admin/platform-cost');
                }
            } catch (Throwable $e) {
            }
        }
        self::sendMail($title, $body);
    }

    private static function sendMail(string $subject, string $body): void
    {
        try {
            $to = class_exists('AdminMailBatcher') ? AdminMailBatcher::recipients() : [];
            if (!$to) {
                return;
            }
            $html = '<div dir="rtl" style="font-family:Tahoma,Arial,sans-serif;font-size:15px;line-height:1.7"><h3>' . htmlspecialchars($subject, ENT_QUOTES, 'UTF-8') . '</h3><p>'
                . htmlspecialchars($body, ENT_QUOTES, 'UTF-8') . '</p><p><a href="' . htmlspecialchars(rtrim(defined('APP_URL') ? (string) APP_URL : '', '/') . '/admin/platform-cost', ENT_QUOTES, 'UTF-8') . '">افتح صفحة تكلفة المنصة</a></p></div>';
            if (self::$mailSender) {
                (self::$mailSender)($to, $subject, $html);
                return;
            }
            foreach ($to as $addr) {
                (new Mailer())->context('cost_guard')->priority(MailPolicy::CRITICAL)->send($addr, 'Tourfecto Admin', $subject, $html);
            }
        } catch (Throwable $e) {
            error_log('[CostGuard] mail failed: ' . $e->getMessage());
        }
    }

    // ------------------------------------------------------------------ سجل الأحداث

    /** @return bool true لو الحدث جديد (اتسجّل دلوقتي) */
    private static function claimEvent(string $provider, string $kind, string $key, string $detail, ?float $spend, ?float $budget, ?int $actor = null): bool
    {
        try {
            if (CostLedger::tablesReady()) {
                $st = Database::getInstance()->getConnection()->prepare('INSERT IGNORE INTO cost_guard_events (created_at, month, provider, kind, detail, spend_usd, budget_usd, actor_id, event_key) VALUES (?,?,?,?,?,?,?,?,?)');
                $st->execute([gmdate('Y-m-d H:i:s', CostLedger::now()), CostLedger::month(), $provider, $kind, mb_substr($detail, 0, 255), $spend, $budget, $actor, $key]);
                return $st->rowCount() > 0;
            }
        } catch (Throwable $e) {
        }
        // احتياطي: علامة في system_settings (مش ذرّية، بس كفاية قبل الـ migration)
        try {
            $s = new SystemSettingsService();
            $k = 'cost_evt_' . substr(md5($key), 0, 20);
            if ($s->get($k, '') !== '') {
                return false;
            }
            $s->set($k, CostLedger::month());
            return true;
        } catch (Throwable $e) {
            return false;
        }
    }

    private static function logEvent(string $provider, string $kind, string $key, string $detail, ?float $spend, ?float $budget, ?int $actor = null): void
    {
        self::claimEvent($provider, $kind, $key, $detail, $spend, $budget, $actor);
    }

    /** @return array<int,array<string,mixed>> آخر الأحداث (إيقاف تلقائي/يدوي، استئناف، تنبيهات) */
    public static function events(int $limit = 50): array
    {
        try {
            if (CostLedger::tablesReady()) {
                $st = Database::getInstance()->getConnection()->prepare('SELECT created_at, month, provider, kind, detail, spend_usd, budget_usd, actor_id FROM cost_guard_events ORDER BY id DESC LIMIT ' . max(1, min(500, $limit)));
                $st->execute();
                return $st->fetchAll(PDO::FETCH_ASSOC);
            }
        } catch (Throwable $e) {
        }
        return [];
    }

    // ------------------------------------------------------------------ تحكم الأدمن

    /** @return bool true لو اتغيّرت الحالة */
    public static function setPaused(string $provider, bool $paused, ?int $actorId = null): bool
    {
        $provider = CostLedger::slug($provider, 32);
        if ($provider !== 'global' && !isset(CostLedger::PROVIDERS[$provider])) {
            return false;
        }
        (new SystemSettingsService())->set('cost_paused_' . $provider, $paused ? '1' : '0');
        self::resetCache();
        self::logEvent($provider, $paused ? 'manual_pause' : 'manual_resume', 'man:' . bin2hex(random_bytes(6)), $paused ? 'وقف يدوي من الأدمن (kill switch)' : 'استئناف يدوي من الأدمن', ($provider === 'global' ? CostLedger::monthTotal() : CostLedger::monthSpend($provider)), self::budget($provider), $actorId);
        return true;
    }

    /** @param array<string,mixed> $in provider => مبلغ (أو 'global') @return string[] المفاتيح اللي اتحفظت */
    public static function saveBudgets(array $in): array
    {
        $s = new SystemSettingsService();
        $saved = [];
        foreach ($in as $p => $v) {
            $p = CostLedger::slug((string) $p, 32);
            if ($p !== 'global' && !isset(CostLedger::PROVIDERS[$p])) {
                continue;
            }
            if (!is_numeric($v) || !is_finite((float) $v) || (float) $v <= 0 || (float) $v > 1000000) {
                continue;
            }
            $s->set('cost_budget_' . $p, (string) round((float) $v, 2));
            $saved[] = $p;
        }
        self::resetCache();
        return $saved;
    }
}
