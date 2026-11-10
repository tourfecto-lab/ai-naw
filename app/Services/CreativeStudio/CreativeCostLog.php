<?php
/**
 * Cost log of every Creative Studio generation + the hard monthly cap.
 * Reuses existing data only: media_items (+ generation_meta billing / routing snapshot), PlanUsage quota counters
 * and the pay-per-use price list. No new table.
 */
class CreativeCostLog
{
    /** extra wallet-paid generations allowed on top of the plan quotas per calendar month (env CREATIVE_WALLET_OVERAGE_CAP) */
    public const DEFAULT_OVERAGE = 50;
    public const UNLIMITED_PLAN_CAP = 1000;
    public const MESSAGE_CAP = 'Creative monthly cap reached';

    public static function monthStart(?string $month = null): string
    {
        if ($month !== null && preg_match('/^(\d{4})-(0[1-9]|1[0-2])$/D', $month)) {
            return $month . '-01 00:00:00';
        }
        return date('Y-m-01 00:00:00');
    }

    private static function nextMonth(string $start): string
    {
        return date('Y-m-01 00:00:00', strtotime($start . ' +1 month'));
    }

    /** generations of this month that count against the cap (failed ones were never charged) */
    public static function monthlyUsed(int $userId, ?string $month = null): int
    {
        try {
            $start = self::monthStart($month);
            $s = Database::getInstance()->getConnection()->prepare("SELECT COUNT(*) FROM media_items WHERE user_id=? AND created_at>=? AND created_at<? AND status IN ('generating','completed')");
            $s->execute([$userId, $start, self::nextMonth($start)]);
            return (int) $s->fetchColumn();
        } catch (Throwable $e) {
            return 0;
        }
    }

    /** hard cap: env CREATIVE_MONTHLY_CAP wins; otherwise plan quotas (image+video) + wallet overage allowance */
    public static function monthlyCap(int $userId): int
    {
        $fixed = function_exists('env') ? (int) env('CREATIVE_MONTHLY_CAP', 0) : 0;
        if ($fixed > 0) {
            return $fixed;
        }
        $overage = function_exists('env') ? (int) env('CREATIVE_WALLET_OVERAGE_CAP', self::DEFAULT_OVERAGE) : self::DEFAULT_OVERAGE;
        $overage = max(0, $overage);
        $total = 0;
        try {
            foreach (['media_image', 'media_video'] as $feature) {
                $q = class_exists('PlanUsage') ? PlanUsage::quota($userId, $feature) : ['limit' => 0];
                $limit = (int) ($q['limit'] ?? 0);
                if ($limit < 0) {
                    return self::UNLIMITED_PLAN_CAP;
                }
                $total += $limit;
            }
        } catch (Throwable $e) {
            return self::UNLIMITED_PLAN_CAP;
        }
        return $total + $overage;
    }

    /** @throws InvalidArgumentException when $adding more generations would pass the monthly cap */
    public static function assertWithinCap(int $userId, int $adding = 1): void
    {
        $cap = self::monthlyCap($userId);
        if ($cap > 0 && self::monthlyUsed($userId) + $adding > $cap) {
            throw new InvalidArgumentException(self::MESSAGE_CAP);
        }
    }

    /** price of one unit by pay-per-use key (USD) */
    private static function unitPrices(): array
    {
        $out = [];
        try {
            foreach ((new WalletService())->getUsagePricing() as $k => $row) {
                if (is_numeric($row['price'] ?? null) && ($row['currency'] ?? 'USD') === 'USD') {
                    $out[$k] = (float) $row['price'];
                }
            }
        } catch (Throwable $e) {
            // prices are display-only
        }
        return $out;
    }

    /** @return array{items:array<int,array>,total_estimated:float,total_charged:float} */
    public static function entries(int $userId, ?string $month = null, int $limit = 200): array
    {
        $start = self::monthStart($month);
        $prices = self::unitPrices();
        $items = [];
        $est = 0.0;
        $charged = 0.0;
        try {
            $s = Database::getInstance()->getConnection()->prepare('SELECT id,type,status,prompt,provider,generation_meta,usage_charged,created_at,deleted_at FROM media_items WHERE user_id=? AND created_at>=? AND created_at<? ORDER BY id DESC LIMIT ' . (int) max(1, min(500, $limit)));
            $s->execute([$userId, $start, self::nextMonth($start)]);
            foreach ($s->fetchAll(PDO::FETCH_ASSOC) as $r) {
                $meta = json_decode((string) $r['generation_meta'], true);
                $meta = is_array($meta) ? $meta : [];
                $billing = is_array($meta['billing'] ?? null) ? $meta['billing'] : [];
                $key = (string) ($billing['key'] ?? ($r['type'] === 'short_video' ? 'media_video' : 'media_image'));
                $isFailed = $r['status'] === 'failed';
                $source = (string) ($billing['source'] ?? '');
                $unit = (float) ($prices[$key] ?? 0);
                $estimated = $isFailed ? 0.0 : $unit;
                $chargedNow = ($r['status'] === 'completed' && $source === 'wallet' && is_numeric($billing['amount'] ?? null)) ? round((float) $billing['amount'], 2) : 0.0;
                $provider = (string) ($r['provider'] ?: ($meta['routing_snapshot']['chain'][0] ?? ''));
                $model = '';
                if (isset($meta['routing_snapshot']['models']) && is_array($meta['routing_snapshot']['models'])) {
                    $model = (string) ($meta['routing_snapshot']['models'][$provider] ?? reset($meta['routing_snapshot']['models']) ?: '');
                }
                $est += $estimated;
                $charged += $chargedNow;
                $items[] = [
                    'id' => (int) $r['id'],
                    'type' => $r['type'] === 'short_video' ? 'video' : 'image',
                    'media_type' => $r['type'],
                    'status' => $r['status'],
                    'model' => $model !== '' ? $model : ($provider !== '' ? $provider : '—'),
                    'covered_by' => $source === 'plan' ? 'plan' : ($source === 'wallet' ? 'wallet' : 'none'),
                    'estimated_cost' => round($estimated, 2),
                    'charged' => $chargedNow,
                    'prompt' => mb_substr((string) $r['prompt'], 0, 80),
                    'created_at' => $r['created_at'],
                ];
            }
        } catch (Throwable $e) {
            Logger::warning('Creative cost log read failed', ['message' => substr($e->getMessage(), 0, 200)]);
        }
        return ['items' => $items, 'total_estimated' => round($est, 2), 'total_charged' => round($charged, 2)];
    }

    /** monthly total vs plan limit + hard cap */
    public static function summary(int $userId, ?string $month = null): array
    {
        $log = self::entries($userId, $month, 500);
        $plan = [];
        foreach (['image' => 'media_image', 'video' => 'media_video'] as $label => $feature) {
            try {
                $q = class_exists('PlanUsage') ? PlanUsage::quota($userId, $feature) : [];
            } catch (Throwable $e) {
                $q = [];
            }
            $plan[$label] = ['limit' => (int) ($q['limit'] ?? 0), 'used' => (int) ($q['used'] ?? 0), 'remaining' => $q['remaining'] ?? null];
        }
        $cap = self::monthlyCap($userId);
        $used = self::monthlyUsed($userId, $month);
        return [
            'month' => $month && preg_match('/^\d{4}-(0[1-9]|1[0-2])$/D', $month) ? $month : date('Y-m'),
            'count' => count($log['items']),
            'total_estimated' => $log['total_estimated'],
            'total_charged' => $log['total_charged'],
            'plan' => $plan,
            'cap' => $cap,
            'cap_used' => $used,
            'cap_remaining' => max(0, $cap - $used),
        ];
    }
}
