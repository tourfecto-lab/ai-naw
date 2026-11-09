<?php
require_once __DIR__ . '/../Brain/BrainSchema.php';

/**
 * TOURFECTO AI CEO — قياس أثر القرارات قبل وبعد.
 *
 * لما صاحب المنصة يعلّم قرار "اتنفّذ" بنحفظ قيمة المؤشر المرتبط بالقرار من صورة المنصة (baseline).
 * بعد WINDOW_DAYS أيام بنقرا نفس المؤشر ونحكم: improved / worse / unchanged. مفيش حكم قبل المدة.
 * لو المؤشر مش متاح وقت القياس (قسم الصورة null) القياس بيستنى، ومابنخترعش رقم.
 * التغيير الصغير (أقل من عتبة الضوضاء) = unchanged عشان مانقرا الصدفة كتحسن.
 * ده ارتباط مش إثبات: ممكن يكون فيه سبب تاني للتغيير، والواجهة بتقول كده.
 * منطق الحكم نقي (value/judge)؛ الباقي بيكتب في aiceo_measurements بس.
 */
final class AiCeoMeasure
{
    public const WINDOW_DAYS = 7;
    /** مؤشر لكل نوع قرار: [اسم المؤشر، الاتجاه الكويس، وصف] */
    public const METRICS = [
        'mrr_down' => ['mrr', 'up', 'MRR'],
        'churn_up' => ['logo_churn_pct', 'down', 'Logo churn %'],
        'save_at_risk_customers' => ['paying_at_risk', 'down', 'Paying customers at risk'],
        'no_signups' => ['signups_7d', 'up', 'Sign-ups (7 days)'],
        'signups_down' => ['signups_7d', 'up', 'Sign-ups (7 days)'],
        'error_spike' => ['errors_24h', 'down', 'Errors (24h)'],
        'platform_failures' => ['failing_checks', 'down', 'Failing platform checks'],
        'platform_warnings' => ['warning_checks', 'down', 'Platform warnings'],
        'ai_cost_spike' => ['ai_avg_day_usd', 'down', 'AI cost per day (7d avg, USD)'],
        'ai_failures' => ['ai_failed_today', 'down', 'Failed AI requests today'],
        'cs_onboarding_stuck' => ['stuck_onboarding', 'down', 'Customers stuck in onboarding'],
        'cs_payment_problems' => ['payments_failed', 'down', 'Failed payments'],
        'cs_support_unanswered' => ['support_unanswered', 'down', 'Unanswered support'],
        'cs_renewals_cancelling' => ['renewals_cancelling', 'down', 'Renewals set to cancel'],
    ];

    /** قيمة المؤشر من صورة المنصة، أو null لو القسم مش متاح (مش صفر!) */
    public static function value(string $metric, array $snap): ?float
    {
        $num = static fn ($v) => $v === null ? null : (float) $v;
        switch ($metric) {
            case 'mrr': return $num($snap['revenue']['mrr']['now'] ?? null);
            case 'logo_churn_pct': return $num($snap['revenue']['logo_churn']['now'] ?? null);
            case 'paying_at_risk': return $num($snap['customers']['paying_at_risk'] ?? null);
            case 'signups_7d': return $num($snap['signups']['last_7d'] ?? null);
            case 'errors_24h': return $num($snap['errors']['errors_24h'] ?? null);
            case 'failing_checks':
            case 'warning_checks':
                if (!isset($snap['platform']) || !is_array($snap['platform'])) return null;
                $want = $metric === 'failing_checks' ? 'fail' : 'warn';
                return (float) count(array_filter($snap['platform']['problems'] ?? [], static fn ($p) => ($p['status'] ?? '') === $want));
            case 'ai_avg_day_usd': return $num($snap['ai_cost']['avg_day_7d_usd'] ?? null);
            case 'ai_failed_today': return $num($snap['ai_cost']['failed_today'] ?? null);
            case 'stuck_onboarding': return $num($snap['success']['stuck_onboarding'] ?? null);
            case 'payments_failed': return $num($snap['success']['payments_failed'] ?? null);
            case 'support_unanswered': return $num($snap['success']['support_unanswered'] ?? null);
            case 'renewals_cancelling': return $num($snap['success']['renewals_cancelling'] ?? null);
        }
        return null;
    }

    /** عتبة الضوضاء: 10% من الأساس، وبحد أدنى 1 للأعداد الصغيرة (0.5 للتكلفة بالدولار والنسب) */
    public static function noise(float $baseline, string $metric): float
    {
        $floor = in_array($metric, ['logo_churn_pct', 'ai_avg_day_usd', 'mrr'], true) ? 0.5 : 1.0;
        return max($floor, abs($baseline) * 0.10);
    }

    public static function judge(float $baseline, float $after, string $direction, string $metric): string
    {
        $delta = $after - $baseline;
        if (abs($delta) < self::noise($baseline, $metric)) return 'unchanged';
        $good = $direction === 'down' ? $delta < 0 : $delta > 0;
        return $good ? 'improved' : 'worse';
    }

    // ------------------------------------------------------------------ التخزين

    private Database $db;

    public function __construct(?Database $db = null)
    {
        $this->db = $db ?? Database::getInstance();
    }

    public const MIN_JUDGED = 2;

    /** وزن التعلّم من نتايج القياس: 1 + 0.2 × (نفع − ساء) / عدد الأحكام، بين 0.8 و1.2. أقل من حكمين = من غير أثر. */
    public static function weight(int $improved, int $worse, int $unchanged): float
    {
        $judged = $improved + $worse + $unchanged;
        if ($judged < self::MIN_JUDGED) return 1.0;
        return round(max(0.8, min(1.2, 1 + 0.2 * ($improved - $worse) / $judged)), 3);
    }

    /** @return array<string,array{weight:float,improved:int,worse:int,unchanged:int}> حسب نوع القرار */
    public function learning(): array
    {
        if (!$this->ready()) return [];
        $out = [];
        foreach ($this->db->query("SELECT decision_key, SUM(outcome = 'improved') i, SUM(outcome = 'worse') w, SUM(outcome = 'unchanged') u FROM aiceo_measurements WHERE outcome IS NOT NULL GROUP BY decision_key") ?: [] as $r) {
            $i = (int) $r['i']; $w = (int) $r['w']; $u = (int) $r['u'];
            $wt = self::weight($i, $w, $u);
            if ($wt !== 1.0) $out[$r['decision_key']] = ['weight' => $wt, 'improved' => $i, 'worse' => $w, 'unchanged' => $u];
        }
        return $out;
    }

    /** لازم الأول. لو السيرفر مارضيش DDL، القياس بيتعطل بس والقرارات تفضل شغالة. */
    public function ready(): bool
    {
        return BrainSchema::ensureAiCeoMeasurements($this->db);
    }

    /** بيتسجل وقت "اتنفّذ". مرة واحدة لكل قرار مفتوح قياسه. بيرجع true لو اتسجل. */
    public function recordBaseline(int $decisionId, string $key, string $area, array $snap): bool
    {
        $m = self::METRICS[$key] ?? null;
        if (!$m || !$this->ready()) return false;
        $value = self::value($m[0], $snap);
        if ($value === null) return false;
        if ($this->db->query('SELECT 1 FROM aiceo_measurements WHERE decision_id = ? AND outcome IS NULL LIMIT 1', [$decisionId])) return false;
        $now = gmdate('Y-m-d H:i:s');
        $this->db->query('INSERT INTO aiceo_measurements (decision_id, decision_key, area, metric, direction, baseline_value, baseline_at, due_at) VALUES (?, ?, ?, ?, ?, ?, ?, ?)',
            [$decisionId, $key, $area, $m[0], $m[1], round($value, 2), $now, gmdate('Y-m-d H:i:s', time() + self::WINDOW_DAYS * 86400)]);
        return true;
    }

    /** يحكم على اللي استحق قياسه. اللي مؤشره مش متاح دلوقتي بيستنى. بيرجع عدد اللي اتحكم عليه. */
    public function measureDue(array $snap, ?AiCeoStore $store = null): int
    {
        if (!$this->ready()) return 0;
        $now = gmdate('Y-m-d H:i:s');
        $n = 0;
        foreach ($this->db->query('SELECT * FROM aiceo_measurements WHERE outcome IS NULL AND due_at <= ?', [$now]) ?: [] as $r) {
            $after = self::value((string) $r['metric'], $snap);
            if ($after === null) continue;
            $outcome = self::judge((float) $r['baseline_value'], $after, (string) $r['direction'], (string) $r['metric']);
            $this->db->query('UPDATE aiceo_measurements SET after_value = ?, outcome = ?, measured_at = ? WHERE id = ? AND outcome IS NULL', [round($after, 2), $outcome, $now, (int) $r['id']]);
            $n++;
            if ($store) {
                $label = self::METRICS[$r['decision_key']][2] ?? $r['metric'];
                $store->remember('result', 'Measured: ' . $r['decision_key'] . ' → ' . $outcome, $label . ': ' . $r['baseline_value'] . ' → ' . round($after, 2) . ' after ' . self::WINDOW_DAYS . ' days (correlation, not proof).', (int) $r['decision_id'], null);
                $store->log(null, 'decision_measured', ['key' => $r['decision_key'], 'outcome' => $outcome, 'before' => (float) $r['baseline_value'], 'after' => round($after, 2)]);
            }
        }
        return $n;
    }

    /** لعرضه في الصفحة: آخر القياسات + ملخص حسب المجال. فاضي لو الجدول مش متاح. */
    public function report(int $limit = 50): array
    {
        if (!$this->ready()) return ['available' => false, 'items' => [], 'by_area' => []];
        $items = array_map(static function (array $r): array {
            return ['decision_id' => (int) $r['decision_id'], 'key' => $r['decision_key'], 'area' => $r['area'], 'label' => self::METRICS[$r['decision_key']][2] ?? $r['metric'],
                'direction' => $r['direction'], 'before' => (float) $r['baseline_value'], 'after' => $r['after_value'] !== null ? (float) $r['after_value'] : null,
                'outcome' => $r['outcome'], 'baseline_at' => $r['baseline_at'], 'due_at' => $r['due_at'], 'measured_at' => $r['measured_at']];
        }, $this->db->query('SELECT * FROM aiceo_measurements ORDER BY id DESC LIMIT ' . max(1, min(200, $limit))) ?: []);
        $by = [];
        foreach ($this->db->query("SELECT area, COUNT(*) AS total, SUM(outcome = 'improved') AS improved, SUM(outcome = 'worse') AS worse, SUM(outcome = 'unchanged') AS unchanged, SUM(outcome IS NULL) AS pending FROM aiceo_measurements GROUP BY area") ?: [] as $r) {
            $by[] = ['area' => $r['area'], 'total' => (int) $r['total'], 'improved' => (int) $r['improved'], 'worse' => (int) $r['worse'], 'unchanged' => (int) $r['unchanged'], 'pending' => (int) $r['pending']];
        }
        return ['available' => true, 'window_days' => self::WINDOW_DAYS, 'items' => $items, 'by_area' => $by];
    }
}
