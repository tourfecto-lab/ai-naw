<?php

/**
 * Tourfecto - دفتر تكلفة المنصة (Cost Ledger).
 *
 * كل نداء مدفوع (LLM، DataForSEO، Places، صور/فيديو، صوت، SMS) بيبلّغ هنا بـ record().
 * record() رخيصة ومابترميش أي استثناء أبدًا: لو الجداول لسه ما اتطبقتش بتحاول تنشئها، ولو مقدرتش
 * بتحفظ المجموع الشهري في system_settings (cost_spend_YYYY-MM_provider) فالحماية والتقارير تفضل شغالة قبل الـ migration.
 *
 * الجداول: cost_ledger (كل نداء)، cost_monthly (مجموع شهري لكل مزوّد: قراءة O(1) للحارس)، cost_guard_events (تنبيهات/إيقاف/استئناف).
 * الشهر بتوقيت UTC (زي ميزانية DataForSEO).
 */
class CostLedger
{
    /** مزوّد => [الاسم بالعربي، الميزانية الشهرية الافتراضية بالدولار] */
    public const PROVIDERS = [
        'gemini' => ['Google Gemini (نصوص وصور)', 150.0],
        'openai' => ['OpenAI', 100.0],
        'anthropic' => ['Anthropic Claude', 100.0],
        'deepseek' => ['DeepSeek', 30.0],
        'kimi' => ['Kimi', 30.0],
        'dataforseo' => ['DataForSEO (بيانات السيو)', 100.0],
        'google_places' => ['Google Places / Maps', 20.0],
        'video' => ['توليد الفيديو (Veo / Gemini Omni)', 100.0],
        'voice' => ['مساعد الصوت (مكالمات)', 150.0],
        'sms' => ['رسائل SMS (Twilio)', 30.0],
        'office_ai' => ['مكتب الذكاء الاصطناعي (موظفين المكتب)', 15.0],
        'office_voice' => ['صوت المكتب المتقدّم (اختياري)', 5.0],
    ];
    public const DEFAULT_GLOBAL_BUDGET = 500.0;

    private static ?int $nowOverride = null;
    private static ?bool $tables = null;
    private static bool $forceFallback = false;
    /** @var array{feature?:string,tenant?:int} سياق اختياري بيحطه الكود اللي بينده (مثلاً مهمة توليد الفيديو أو اكتشاف العملاء) */
    private static array $context = [];

    // ------------------------------------------------------------------ وقت (للاختبار)

    public static function now(): int
    {
        return self::$nowOverride ?? time();
    }

    public static function setNow(?int $ts): void
    {
        self::$nowOverride = $ts;
    }

    public static function month(?int $ts = null): string
    {
        return gmdate('Y-m', $ts ?? self::now());
    }

    /** للاختبار: يمنع استخدام الجداول فيشتغل مسار الاحتياطي (system_settings) */
    public static function forceFallback(bool $on): void
    {
        self::$forceFallback = $on;
        self::$tables = $on ? false : null;
        CostGuard::resetCache();
    }

    public static function resetState(): void
    {
        self::$nowOverride = null;
        self::$tables = null;
        self::$forceFallback = false;
        self::$context = [];
        CostGuard::resetCache();
    }

    /** تكلفة مقدّرة لثواني فيديو: موديلات fast أرخص. الأسعار قابلة للتعديل: video_cost_per_second_usd / video_fast_cost_per_second_usd */
    public static function videoCost(string $model, int $seconds): float
    {
        $fast = stripos($model, 'fast') !== false;
        $default = $fast ? 0.15 : 0.40;
        try {
            $v = (float) (new SystemSettingsService())->get($fast ? 'video_fast_cost_per_second_usd' : 'video_cost_per_second_usd', (string) $default);
        } catch (Throwable $e) {
            $v = $default;
        }
        return round(max(0, $seconds) * ($v > 0 && is_finite($v) ? $v : $default), 4);
    }

    // ------------------------------------------------------------------ سياق

    public static function setContext(array $ctx): void
    {
        self::$context = $ctx;
    }

    public static function clearContext(): void
    {
        self::$context = [];
    }

    /** نفّذ $fn بسياق (feature/tenant) وبعدين رجّع السياق القديم */
    public static function withContext(array $ctx, callable $fn)
    {
        $prev = self::$context;
        self::$context = $ctx + $prev;
        try {
            return $fn();
        } finally {
            self::$context = $prev;
        }
    }

    public static function context(): array
    {
        return self::$context;
    }

    // ------------------------------------------------------------------ الجداول

    public static function slug(string $v, int $max = 60): string
    {
        return substr(preg_replace('/[^a-z0-9_\-:.]/', '', strtolower($v)) ?? '', 0, $max);
    }

    /** هل جداول التكلفة موجودة (أو اتعملت دلوقتي)؟ بتتخزّن النتيجة طول الطلب. */
    public static function tablesReady(): bool
    {
        if (self::$forceFallback) {
            return false;
        }
        if (self::$tables !== null) {
            return self::$tables;
        }
        try {
            $pdo = Database::getInstance()->getConnection();
            try {
                $pdo->query('SELECT 1 FROM cost_monthly LIMIT 1');
                $pdo->query('SELECT 1 FROM cost_ledger LIMIT 1');
                $pdo->query('SELECT 1 FROM cost_guard_events LIMIT 1');
                return self::$tables = true;
            } catch (Throwable $e) {
                // مش موجودة: نعملها (CREATE TABLE بيعمل commit ضمني، فمش جوه transaction مفتوحة)
                if ($pdo->inTransaction()) {
                    return false;
                }
                foreach (self::ddl() as $sql) {
                    $pdo->exec($sql);
                }
                return self::$tables = true;
            }
        } catch (Throwable $e) {
            return self::$tables = false;
        }
    }

    /** @return string[] */
    public static function ddl(): array
    {
        $opt = 'ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci';
        return [
            "CREATE TABLE IF NOT EXISTS cost_ledger (
                id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
                created_at DATETIME NOT NULL,
                month CHAR(7) NOT NULL,
                provider VARCHAR(32) NOT NULL,
                feature VARCHAR(60) NOT NULL DEFAULT '',
                cost_usd DECIMAL(12,6) NOT NULL DEFAULT 0,
                units DECIMAL(14,3) NOT NULL DEFAULT 1,
                tenant_id BIGINT NULL,
                meta VARCHAR(500) NULL,
                KEY idx_cl_month (month, provider),
                KEY idx_cl_day (created_at),
                KEY idx_cl_tenant (tenant_id, month),
                KEY idx_cl_feature (month, feature)
            ) $opt",
            "CREATE TABLE IF NOT EXISTS cost_monthly (
                month CHAR(7) NOT NULL,
                provider VARCHAR(32) NOT NULL,
                spend_usd DECIMAL(14,6) NOT NULL DEFAULT 0,
                calls INT UNSIGNED NOT NULL DEFAULT 0,
                updated_at DATETIME NOT NULL,
                PRIMARY KEY (month, provider)
            ) $opt",
            "CREATE TABLE IF NOT EXISTS cost_guard_events (
                id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
                created_at DATETIME NOT NULL,
                month CHAR(7) NOT NULL,
                provider VARCHAR(32) NOT NULL,
                kind VARCHAR(20) NOT NULL,
                detail VARCHAR(255) NOT NULL DEFAULT '',
                spend_usd DECIMAL(14,6) NULL,
                budget_usd DECIMAL(14,2) NULL,
                actor_id BIGINT NULL,
                event_key VARCHAR(120) NULL,
                UNIQUE KEY uq_cge_key (event_key),
                KEY idx_cge_month (month, provider)
            ) $opt",
        ];
    }

    // ------------------------------------------------------------------ التسجيل

    /**
     * يسجّل نداء مدفوع. مابترميش أبدًا. @return bool اتسجّل فعلًا (في الجدول أو في الاحتياطي)
     */
    public static function record(string $provider, string $feature, float $costUsd, float $units = 1, ?int $tenantId = null, array $meta = []): bool
    {
        try {
            $provider = self::slug($provider, 32);
            if ($provider === '') {
                return false;
            }
            $ctx = self::$context;
            $feature = self::slug($feature !== '' ? $feature : (string) ($ctx['feature'] ?? ''));
            if ($tenantId === null && !empty($ctx['tenant'])) {
                $tenantId = (int) $ctx['tenant'];
            }
            if ($tenantId !== null && $tenantId <= 0) {
                $tenantId = null;
            }
            if (!is_finite($costUsd) || $costUsd < 0) {
                $costUsd = 0.0;
            }
            $costUsd = round($costUsd, 6);
            $units = is_finite($units) && $units >= 0 ? $units : 0.0;
            $ts = self::now();
            $month = self::month($ts);
            $saved = false;
            if (self::tablesReady()) {
                try {
                    $pdo = Database::getInstance()->getConnection();
                    $st = $pdo->prepare('INSERT INTO cost_ledger (created_at, month, provider, feature, cost_usd, units, tenant_id, meta) VALUES (?,?,?,?,?,?,?,?)');
                    $st->execute([gmdate('Y-m-d H:i:s', $ts), $month, $provider, $feature, $costUsd, $units, $tenantId, $meta ? mb_substr((string) json_encode($meta, JSON_UNESCAPED_UNICODE), 0, 500) : null]);
                    $st = $pdo->prepare('INSERT INTO cost_monthly (month, provider, spend_usd, calls, updated_at) VALUES (?,?,?,1,?)
                        ON DUPLICATE KEY UPDATE spend_usd = spend_usd + VALUES(spend_usd), calls = calls + 1, updated_at = VALUES(updated_at)');
                    $st->execute([$month, $provider, $costUsd, gmdate('Y-m-d H:i:s', $ts)]);
                    $saved = true;
                } catch (Throwable $e) {
                    self::$tables = false; // الجدول وقع: كمّل بالاحتياطي
                }
            }
            if (!$saved) {
                $s = new SystemSettingsService();
                $k = self::fallbackKey($month, $provider);
                $s->set($k, (string) round((float) $s->get($k, '0') + $costUsd, 6));
                $saved = true;
            }
            CostGuard::noteSpend($provider, $costUsd);
            CostGuard::afterRecord($provider, $month);
            return $saved;
        } catch (Throwable $e) {
            return false;
        }
    }

    public static function fallbackKey(string $month, string $provider): string
    {
        return 'cost_spend_' . $month . '_' . $provider;
    }

    // ------------------------------------------------------------------ قراءة

    /** مجموع الصرف الشهري لمزوّد (جدول + احتياطي) */
    public static function monthSpend(string $provider, ?string $month = null): float
    {
        $month = $month ?? self::month();
        $provider = self::slug($provider, 32);
        $total = 0.0;
        try {
            if (self::tablesReady()) {
                $st = Database::getInstance()->getConnection()->prepare('SELECT spend_usd FROM cost_monthly WHERE month = ? AND provider = ?');
                $st->execute([$month, $provider]);
                $total += (float) $st->fetchColumn();
            }
        } catch (Throwable $e) {
        }
        try {
            $total += (float) (new SystemSettingsService())->get(self::fallbackKey($month, $provider), '0');
        } catch (Throwable $e) {
        }
        return round($total, 6);
    }

    /** @return array<string,float> مزوّد => صرف الشهر */
    public static function monthByProvider(?string $month = null): array
    {
        $month = $month ?? self::month();
        $out = [];
        try {
            if (self::tablesReady()) {
                $st = Database::getInstance()->getConnection()->prepare('SELECT provider, spend_usd FROM cost_monthly WHERE month = ?');
                $st->execute([$month]);
                foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
                    $out[$r['provider']] = (float) $r['spend_usd'];
                }
            }
        } catch (Throwable $e) {
        }
        try {
            $rows = Database::getInstance()->getConnection()->prepare('SELECT setting_key, setting_value FROM system_settings WHERE setting_key LIKE ?');
            $rows->execute(['cost\_spend\_' . $month . '\_%']);
            $prefix = 'cost_spend_' . $month . '_';
            foreach ($rows->fetchAll(PDO::FETCH_ASSOC) as $r) {
                $p = substr((string) $r['setting_key'], strlen($prefix));
                $out[$p] = ($out[$p] ?? 0.0) + (float) $r['setting_value'];
            }
        } catch (Throwable $e) {
        }
        foreach ($out as $k => $v) {
            $out[$k] = round($v, 6);
        }
        return $out;
    }

    public static function monthTotal(?string $month = null): float
    {
        return round(array_sum(self::monthByProvider($month)), 6);
    }
}
