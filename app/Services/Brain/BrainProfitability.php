<?php

/**
 * Tourfecto - العقل الاستراتيجي: ربحية الرحلات (قراءة من ذكاء الإيرادات، من غير ما نخترع تكلفة)
 *
 * التكاليف بتتسجل في صفحة ذكاء الإيرادات (revai_product_costs: لكل حجز، لكل مسافر، أو نسبة من الإيراد)،
 * والحساب بيعمله RevenueProfitabilityService (نفس الأرقام اللي العميل شايفها هناك). الرحلة اللي مالهاش تكاليف
 * مسجلة هامشها null: العقل مايفترضش إن تكلفتها صفر. آخر 90 يوم، والحجوزات المؤكدة والمكتملة بس.
 * أي مصدر مش متاح بيرجّع null.
 */
final class BrainProfitability
{
    public const PERIOD = 'quarterly';

    private static function load(): void
    {
        $dir = dirname(__DIR__) . '/RevenueIntelligence/';
        foreach (['RevenueDataGateway', 'FxRateService', 'RevenueSettingsService', 'TourismKpiService', 'RevenueOverviewService', 'RevenueProfitabilityService'] as $c) {
            if (!class_exists($c, false) && is_file($dir . $c . '.php')) require_once $dir . $c . '.php';
        }
    }

    /** تلخيص نتيجة getProfitability (دالة نقية، للاختبار) */
    public static function summarize(array $r): ?array
    {
        if (empty($r['has_data'])) return null;
        $trips = [];
        $missing = [];
        foreach ((array) ($r['products'] ?? []) as $p) {
            $id = (int) ($p['product_id'] ?? 0);
            if ($id <= 0 || (int) ($p['bookings'] ?? 0) < 1) continue;
            $row = ['id' => $id, 'name' => (string) ($p['product_name'] ?? ''), 'bookings' => (int) $p['bookings'], 'revenue' => (float) $p['revenue'],
                'direct_costs' => (float) $p['direct_costs'], 'commission' => (float) $p['commission'],
                'net_profit' => $p['net_profit'] === null ? null : (float) $p['net_profit'], 'margin_percent' => $p['margin_percent'] === null ? null : (float) $p['margin_percent']];
            $trips[] = $row;
            if ($row['net_profit'] === null) $missing[] = $row;
        }
        if (!$trips) return null;
        return ['currency' => (string) ($r['currency'] ?? ''), 'coverage_percent' => $r['coverage_percent'] ?? null, 'trips' => $trips, 'missing_costs' => $missing, 'missing_costs_count' => count($missing)];
    }

    /** @param int[] $excludeProducts رحلات مربوطة بموقع تاني (BrainTripSites) */
    public function forCompany(int $uid, array $excludeProducts = []): ?array
    {
        try {
            self::load();
            if (!class_exists('RevenueProfitabilityService')) return null;
            $r = (new RevenueProfitabilityService())->getProfitability($uid, self::PERIOD);
            if ($excludeProducts) $r['products'] = array_values(array_filter((array) ($r['products'] ?? []), static fn ($p) => !in_array((int) ($p['product_id'] ?? 0), $excludeProducts, true)));
            return self::summarize($r);
        } catch (Throwable $e) {
            return null;
        }
    }
}
