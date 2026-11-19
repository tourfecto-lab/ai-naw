<?php

/**
 * Tourfecto - أرقام صفحة "تكلفة المنصة": صرف الشهر لكل مزوّد/ميزة، التوقع لآخر الشهر، أعلى العملاء تكلفة، الرسم اليومي،
 * التكلفة لكل عميل بيدفع، وفحص القيمة لميزات تسويق المنصة (تكلفة لكل عميل محتمل / رد / تسجيل).
 * قراءة فقط. لو جداول التكلفة مش موجودة بيرجّع المجاميع الشهرية من الاحتياطي (بدون تفاصيل الميزات/العملاء).
 */
class CostReport
{
    /** مجموعات ميزات تسويق المنصة => [الاسم، شرط الميزة] */
    public const MARKETING_GROUPS = [
        'discovery' => ['اكتشاف العملاء المحتملين (Places)', ['outreach_discovery']],
        'outreach_ai' => ['رسائل وتحليل الـ Outreach بالذكاء الاصطناعي', ['platform_outreach*', 'outreach_assistant', 'outreach_custom_message']],
        'free_seo_report' => ['تقرير السيو المجاني للمحتملين (DataForSEO)', ['seo_platform', 'seo_signup']],
        'platform_ai' => ['تحليل المنصة بالذكاء الاصطناعي (AI CEO)', ['ai_ceo*']],
    ];

    private PDO $pdo;

    public function __construct(?PDO $pdo = null)
    {
        $this->pdo = $pdo ?? Database::getInstance()->getConnection();
    }

    // ------------------------------------------------------------------ توقع

    /**
     * توقع آخر الشهر: اللي اتصرف + متوسط آخر 7 أيام (أو أقل لو الشهر لسه في أوله) × الأيام الباقية.
     * @param array<string,float> $daily تاريخ Y-m-d => صرف اليوم
     */
    public static function project(float $spendToDate, array $daily, int $dayOfMonth, int $daysInMonth): float
    {
        $dayOfMonth = max(1, min($dayOfMonth, $daysInMonth));
        $remaining = max(0, $daysInMonth - $dayOfMonth);
        if ($remaining === 0) {
            return round($spendToDate, 2);
        }
        $window = min(7, $dayOfMonth);
        $sum = 0.0;
        $keys = array_keys($daily);
        sort($keys);
        // آخر $window يوم من أيام الشهر لحد النهارده (الأيام الفاضية = صفر)
        $monthPrefix = $keys ? substr((string) end($keys), 0, 8) : '';
        for ($i = 0; $i < $window; $i++) {
            $d = $dayOfMonth - $i;
            $sum += (float) ($daily[$monthPrefix . str_pad((string) $d, 2, '0', STR_PAD_LEFT)] ?? 0.0);
        }
        $avg = $window > 0 ? $sum / $window : 0.0;
        return round($spendToDate + $avg * $remaining, 2);
    }

    public static function trendLine(float $spend, float $projected, ?float $globalBudget): string
    {
        $line = 'لو الاتجاه كمل زي ما هو، هتصرف حوالي ' . number_format($projected, 2) . '$ لحد آخر الشهر (اتصرف ' . number_format($spend, 2) . '$ لحد دلوقتي)';
        if ($globalBudget !== null && $globalBudget > 0) {
            $line .= $projected > $globalBudget
                ? '، وده أعلى من الميزانية العامة (' . number_format($globalBudget, 2) . '$) فالحارس هيوقف الخدمات المدفوعة قبل ما توصل.'
                : '، وده جوه الميزانية العامة (' . number_format($globalBudget, 2) . '$).';
        } else {
            $line .= '.';
        }
        return $line;
    }

    // ------------------------------------------------------------------ الصفحة

    public function overview(?string $month = null): array
    {
        $month = $month ?? CostLedger::month();
        $ts = strtotime($month . '-01 00:00:00 UTC');
        $daysInMonth = (int) gmdate('t', $ts);
        $isCurrent = $month === CostLedger::month();
        $day = $isCurrent ? (int) gmdate('j', CostLedger::now()) : $daysInMonth;

        $byProvider = CostLedger::monthByProvider($month);
        $providers = [];
        $names = array_unique(array_merge(array_keys(CostLedger::PROVIDERS), array_keys($byProvider)));
        foreach ($names as $p) {
            $spend = (float) ($byProvider[$p] ?? 0.0);
            $budget = CostGuard::budget($p);
            $providers[] = [
                'provider' => $p,
                'label' => CostGuard::label($p),
                'spend' => round($spend, 4),
                'budget' => $budget,
                'pct' => $budget ? round($spend / $budget * 100, 1) : null,
                'paused' => CostGuard::isPaused($p),
                'stopped' => $budget !== null && $spend >= $budget,
                'calls' => $this->calls($month, $p),
            ];
        }
        usort($providers, fn ($a, $b) => $b['spend'] <=> $a['spend']);
        $total = round(array_sum($byProvider), 4);
        $gBudget = (float) CostGuard::budget('global');
        $daily = $this->daily($month);
        $projected = self::project($total, $daily, $day, $daysInMonth);
        $paying = $this->payingCustomers();
        return [
            'month' => $month,
            'tables_ready' => CostLedger::tablesReady(),
            'total' => $total,
            'global' => ['budget' => $gBudget, 'pct' => $gBudget > 0 ? round($total / $gBudget * 100, 1) : null, 'paused' => CostGuard::isPaused('global')],
            'providers' => $providers,
            'features' => $this->byFeature($month),
            'daily' => $daily,
            'projected' => $projected,
            'trend_line' => self::trendLine($total, $projected, $gBudget),
            'top_tenants' => $this->topTenants($month),
            'paying_customers' => $paying,
            'cost_per_paying' => $paying > 0 ? round($total / $paying, 4) : null,
            'events' => CostGuard::events(40),
            'stopped_providers' => array_values(array_map(fn ($p) => $p['label'], array_filter($providers, fn ($p) => $p['paused'] || $p['stopped']))),
        ];
    }

    private function calls(string $month, string $provider): int
    {
        try {
            if (CostLedger::tablesReady()) {
                $st = $this->pdo->prepare('SELECT calls FROM cost_monthly WHERE month = ? AND provider = ?');
                $st->execute([$month, $provider]);
                return (int) $st->fetchColumn();
            }
        } catch (Throwable $e) {
        }
        return 0;
    }

    /** @return array<string,float> */
    public function daily(string $month): array
    {
        $out = [];
        try {
            if (CostLedger::tablesReady()) {
                $st = $this->pdo->prepare('SELECT DATE(created_at) d, SUM(cost_usd) c FROM cost_ledger WHERE month = ? GROUP BY DATE(created_at) ORDER BY d');
                $st->execute([$month]);
                foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
                    $out[$r['d']] = round((float) $r['c'], 4);
                }
            }
        } catch (Throwable $e) {
        }
        return $out;
    }

    /** @return array<int,array{provider:string,feature:string,spend:float,calls:int}> */
    public function byFeature(string $month, int $limit = 30): array
    {
        try {
            if (CostLedger::tablesReady()) {
                $st = $this->pdo->prepare('SELECT provider, feature, SUM(cost_usd) c, COUNT(*) n FROM cost_ledger WHERE month = ? GROUP BY provider, feature ORDER BY c DESC LIMIT ' . (int) $limit);
                $st->execute([$month]);
                return array_map(fn ($r) => ['provider' => $r['provider'], 'feature' => $r['feature'] !== '' ? $r['feature'] : '(بدون اسم)', 'spend' => round((float) $r['c'], 4), 'calls' => (int) $r['n']], $st->fetchAll(PDO::FETCH_ASSOC));
            }
        } catch (Throwable $e) {
        }
        return [];
    }

    public function topTenants(string $month, int $limit = 10): array
    {
        try {
            if (CostLedger::tablesReady()) {
                $st = $this->pdo->prepare('SELECT l.tenant_id, SUM(l.cost_usd) c, COUNT(*) n, u.email FROM cost_ledger l LEFT JOIN users u ON u.id = l.tenant_id WHERE l.month = ? AND l.tenant_id IS NOT NULL GROUP BY l.tenant_id, u.email ORDER BY c DESC LIMIT ' . (int) $limit);
                $st->execute([$month]);
                return array_map(fn ($r) => ['tenant_id' => (int) $r['tenant_id'], 'email' => (string) ($r['email'] ?? ''), 'spend' => round((float) $r['c'], 4), 'calls' => (int) $r['n']], $st->fetchAll(PDO::FETCH_ASSOC));
            }
        } catch (Throwable $e) {
        }
        return [];
    }

    public function payingCustomers(): int
    {
        try {
            return (new SaasMetricsService())->payingAt(gmdate('Y-m-d H:i:s', CostLedger::now()));
        } catch (Throwable $e) {
            return 0;
        }
    }

    // ------------------------------------------------------------------ فحص القيمة (تسويق المنصة)

    private function featureSql(array $patterns): array
    {
        $parts = [];
        $args = [];
        foreach ($patterns as $p) {
            if (substr($p, -1) === '*') {
                $parts[] = 'feature LIKE ?';
                $args[] = rtrim($p, '*') . '%';
            } else {
                $parts[] = 'feature = ?';
                $args[] = $p;
            }
        }
        return ['(' . implode(' OR ', $parts) . ')', $args];
    }

    private function scalar(string $sql, array $args = []): ?int
    {
        try {
            $st = $this->pdo->prepare($sql);
            $st->execute($args);
            return (int) $st->fetchColumn();
        } catch (Throwable $e) {
            return null;
        }
    }

    /**
     * تكلفة الشهر لكل مجموعة ميزات تسويق، مقسومة على العملاء المحتملين والرسايل والردود والتسجيلات.
     * التسجيل المنسوب بيتقرا من platform_leads.status = signed_up؛ لو العمود/الجدول مش موجود التحويل "غير معروف".
     */
    public function valueCheck(?string $month = null): array
    {
        $month = $month ?? CostLedger::month();
        $from = $month . '-01 00:00:00';
        $to = gmdate('Y-m-d H:i:s', strtotime($from . ' UTC +1 month'));
        $leads = $this->scalar('SELECT COUNT(*) FROM platform_leads WHERE created_at >= ? AND created_at < ?', [$from, $to]);
        $sent = $this->scalar("SELECT COUNT(*) FROM platform_lead_messages WHERE status = 'sent' AND sent_at >= ? AND sent_at < ?", [$from, $to]);
        $views = $this->scalar('SELECT COUNT(*) FROM platform_report_views WHERE counted = 1 AND created_at >= ? AND created_at < ?', [$from, $to]);
        $replies = $this->scalar("SELECT COUNT(*) FROM platform_leads WHERE status IN ('replied','interested','signed_up') AND updated_at >= ? AND updated_at < ?", [$from, $to]);
        $signups = $this->scalar("SELECT COUNT(*) FROM platform_leads WHERE status = 'signed_up' AND updated_at >= ? AND updated_at < ?", [$from, $to]);
        $signupKnown = $signups !== null;
        $groups = [];
        $totalCost = 0.0;
        foreach (self::MARKETING_GROUPS as $key => [$label, $patterns]) {
            $cost = 0.0;
            try {
                if (CostLedger::tablesReady()) {
                    [$w, $a] = $this->featureSql($patterns);
                    $st = $this->pdo->prepare("SELECT COALESCE(SUM(cost_usd),0) FROM cost_ledger WHERE month = ? AND $w");
                    $st->execute(array_merge([$month], $a));
                    $cost = (float) $st->fetchColumn();
                }
            } catch (Throwable $e) {
            }
            $totalCost += $cost;
            $groups[] = ['key' => $key, 'label' => $label, 'cost' => round($cost, 4)] + self::ratios($cost, $leads, $sent, $replies, $signupKnown ? $signups : null);
        }
        return [
            'month' => $month,
            'counts' => ['leads' => $leads, 'sent' => $sent, 'report_views' => $views, 'replies' => $replies, 'signups' => $signupKnown ? $signups : null],
            'conversion_known' => $signupKnown && $signups > 0,
            'total_cost' => round($totalCost, 4),
            'total' => self::ratios($totalCost, $leads, $sent, $replies, $signupKnown ? $signups : null),
            'groups' => $groups,
        ];
    }

    /** @return array{per_lead:?float,per_message:?float,per_reply:?float,per_signup:?float} null = مفيش مقام (مجهول) */
    public static function ratios(float $cost, ?int $leads, ?int $sent, ?int $replies, ?int $signups): array
    {
        $r = static fn (?int $n) => $n !== null && $n > 0 ? round($cost / $n, 4) : null;
        return ['per_lead' => $r($leads), 'per_message' => $r($sent), 'per_reply' => $r($replies), 'per_signup' => $r($signups)];
    }

    // ------------------------------------------------------------------ سطور الصحة والملخص

    /** سطر واحد قصير: الصرف، التوقع، وأي مزوّد واقف */
    public static function summaryLine(): ?string
    {
        try {
            $by = CostLedger::monthByProvider();
            $spend = round(array_sum($by), 2);
            $ts = CostLedger::now();
            $o = (new self())->overview();
            $stopped = $o['stopped_providers'];
            $line = '💲 تكلفة المنصة الشهر ده: ' . number_format($spend, 2) . '$ · التوقع لآخر الشهر ' . number_format($o['projected'], 2) . '$ · الميزانية ' . number_format($o['global']['budget'], 2) . '$';
            $line .= $stopped ? ' · ⛔ موقوف: ' . implode('، ', $stopped) : ' · مفيش مزوّد واقف';
            unset($ts);
            return $line;
        } catch (Throwable $e) {
            return null;
        }
    }
}
