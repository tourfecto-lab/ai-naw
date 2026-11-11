<?php

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../../app/Services/Subscription/BillingPlanCatalog.php';
require_once __DIR__ . '/../../app/Services/Subscription/PlanUsage.php';

/**
 * حصص الاستخدام اللي الأدمن يقدر يضبطها للباقة (بما فيها -1 = غير محدود)، وإن الباقة المسعّرة بصفر
 * ما بتظهر في الكتالوج العام (فما تتباعش) لكنها لسه قابلة للمنح من الأدمن.
 */
final class BillingPlanCatalogUsageQuotasTest extends TestCase
{
    private function rows(string $key, float $price, array $features = []): array
    {
        $rows = [];
        foreach (['monthly', 'yearly'] as $cycle) {
            $rows[] = [
                'id' => $cycle === 'monthly' ? 1 : 2,
                'plan_code' => $key . '_' . $cycle,
                'billing_cycle' => $cycle,
                'name' => ucfirst($key),
                'price' => $price,
                'currency' => 'USD',
                'is_active' => 1,
                'ai_analysis_limit' => 10,
                'ai_message_limit' => 100,
                'review_auto_reply_limit' => 10,
                'websites_limit' => 1,
                'features_json' => json_encode($features),
            ];
        }
        return $rows;
    }

    public function testEveryPlanUsageFeatureCanBeSetFromTheAdminPlanEditor(): void
    {
        // أي مفتاح بتقرأه PlanUsage لازم الأدمن يقدر يضبطه (وإلا الباقة المخصصة بتطلع "غير مشمولة" بصمت)
        $features = (new ReflectionClassConstant(PlanUsage::class, 'FEATURES'))->getValue();
        $settable = array_merge(BillingPlanCatalog::USAGE_QUOTAS, array_keys(BillingPlanCatalog::SEO_LIMITS));

        foreach (array_values($features) as $jsonKey) {
            $this->assertContains($jsonKey, $settable, $jsonKey);
        }
    }

    public function testUsageQuotasAcceptMinusOneAsUnlimited(): void
    {
        foreach (BillingPlanCatalog::USAGE_QUOTAS as $field) {
            $this->assertSame(-1, BillingPlanCatalog::featureQuota(-1), $field);
            $this->assertSame(-1, BillingPlanCatalog::featureQuota('-1'), $field);
        }
        $this->assertSame(0, BillingPlanCatalog::featureQuota(0));
        $this->assertSame(250, BillingPlanCatalog::featureQuota('250'));
    }

    public function testUsageQuotasRejectGarbage(): void
    {
        $this->expectException(InvalidArgumentException::class);
        BillingPlanCatalog::featureQuota('lots');
    }

    public function testUnlimitedValuesSurviveInTheResolvedFeatures(): void
    {
        $features = ['media_images' => -1, 'media_videos' => -1, 'ai_tools' => -1, 'marketing_tools' => -1, 'ai_assistant_messages' => -1];
        $plans = BillingPlanCatalog::fromRows($this->rows('clothing', 99, $features));

        $this->assertArrayHasKey('clothing', $plans);
        foreach ($features as $key => $value) {
            $this->assertSame($value, $plans['clothing']['features'][$key], $key);
        }
    }

    public function testAPlanPricedAtZeroIsNotListedOrSellable(): void
    {
        $rows = array_merge($this->rows('public', 49), $this->rows('private', 0));
        // الصفوف التانية ليها ids مختلفة
        foreach ($rows as $i => &$r) {
            $r['id'] = $i + 1;
        }
        unset($r);

        $plans = BillingPlanCatalog::fromRows($rows);

        $this->assertArrayHasKey('public', $plans);
        $this->assertArrayNotHasKey('private', $plans, 'باقة بسعر صفر ما تظهرش في الكتالوج اللي الأسعار والشراء بيقروا منه');
    }
}
