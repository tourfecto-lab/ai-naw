<?php

/**
 * Plan change proration in integer cents, with an explicit breakdown for the preview shown BEFORE paying.
 *
 *  new subscription / trial / past_due / admin grant : full price, no credit
 *  same plan + same cycle                            : nothing to pay
 *  same cycle, other plan                            : (new - old) share of the remaining time, never negative
 *  other cycle                                       : unused value of the old period is credited against the new full price
 *
 * The result extends the legacy WalletService::subscriptionQuote() array (charge/credit are floats there).
 */
final class ProrationCalculator
{
    /**
     * @param array|null $current active subscription row (price, plan_name, plan_type, current_period_*, status...)
     * @param array      $plan    legacy plan array (id, price_monthly, price_yearly)
     */
    public static function compute(?array $current, array $plan, string $cycle, ?int $now = null): array
    {
        $now = $now ?? time();
        $priceCents = BillingMoney::toCents($plan['price_' . $cycle] ?? 0);
        $end = SubscriptionPeriod::nextPeriodEnd(date('Y-m-d H:i:s', $now), $cycle);

        $status = $current['lifecycle_status'] ?? $current['status'] ?? '';
        if (!$current || in_array($status, ['trialing', 'past_due'], true) || (string) ($current['payment_gateway'] ?? '') === 'admin_grant') {
            return self::legacy(['kind' => 'new', 'change' => false, 'end' => $end, 'preserve' => false,
                'new_price_cents' => $priceCents, 'credit_cents' => 0, 'new_cost_cents' => $priceCents, 'charge_cents' => $priceCents, 'remaining_days' => 0]);
        }

        $oldCycle = (string) $current['plan_type'];
        if ((string) $current['plan_name'] === (string) $plan['id'] && $oldCycle === $cycle) {
            return self::legacy(['kind' => 'same', 'change' => true, 'end' => $current['current_period_end'], 'preserve' => true, 'same' => true,
                'new_price_cents' => $priceCents, 'credit_cents' => 0, 'new_cost_cents' => 0, 'charge_cents' => 0, 'remaining_days' => 0]);
        }

        $start = (int) strtotime((string) $current['current_period_start']);
        $finish = (int) strtotime((string) $current['current_period_end']);
        $total = $finish - $start;
        $remaining = $total > 0 ? max(0, min($total, $finish - $now)) : 0;
        $oldCents = BillingMoney::toCents($current['price'] ?? 0);
        $days = (int) ceil($remaining / 86400);
        $credit = BillingMoney::mulDiv($oldCents, $remaining, max(1, $total));

        if ($oldCycle === $cycle) {
            $newCost = BillingMoney::mulDiv($priceCents, $remaining, max(1, $total));
            $charge = max(0, $newCost - $credit);
            return self::legacy(['kind' => $charge > 0 ? 'upgrade' : 'downgrade', 'change' => true, 'end' => $current['current_period_end'], 'preserve' => true,
                'new_price_cents' => $priceCents, 'credit_cents' => $credit, 'new_cost_cents' => $newCost, 'charge_cents' => $charge, 'remaining_days' => $days]);
        }

        return self::legacy(['kind' => 'cycle_change', 'change' => true, 'end' => $end, 'preserve' => false,
            'new_price_cents' => $priceCents, 'credit_cents' => $credit, 'new_cost_cents' => $priceCents, 'charge_cents' => max(0, $priceCents - $credit), 'remaining_days' => $days]);
    }

    /** the explicit, customer-facing preview (cents plus formatted strings) */
    public static function preview(array $quote): array
    {
        $c = (int) ($quote['credit_cents'] ?? 0);
        $n = (int) ($quote['new_cost_cents'] ?? 0);
        $p = (int) ($quote['charge_cents'] ?? 0);
        return [
            'kind' => $quote['kind'] ?? 'new',
            'remaining_days' => (int) ($quote['remaining_days'] ?? 0),
            'unused_credit_cents' => $c,
            'new_cost_cents' => $n,
            'charge_cents' => $p,
            'unused_credit' => BillingMoney::format($c),
            'new_cost' => BillingMoney::format($n),
            'charge' => BillingMoney::format($p),
        ];
    }

    private static function legacy(array $q): array
    {
        $q['charge'] = BillingMoney::fromCents((int) $q['charge_cents']);
        $q['credit'] = BillingMoney::fromCents((int) $q['credit_cents']);
        return $q;
    }
}
