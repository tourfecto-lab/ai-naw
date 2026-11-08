<?php

use PHPUnit\Framework\TestCase;

/** باقة سعرها صفر مش بتتعرض ولا بتتباع (كانت بتتفعّل من المحفظة من غير خصم). */
final class BillingPlanCatalogZeroPriceTest extends TestCase
{
    private function row(string $code, string $cycle, float $price, int $id): array
    {
        return ['id' => $id, 'plan_code' => $code, 'billing_cycle' => $cycle, 'price' => $price, 'currency' => 'USD', 'name' => $code,
            'features_json' => '{}', 'ai_analysis_limit' => 5, 'ai_message_limit' => 0, 'review_auto_reply_limit' => 0, 'websites_limit' => 1];
    }

    public function testZeroPricedCycleHidesThePlan(): void
    {
        $plans = BillingPlanCatalog::fromRows([
            $this->row('content-pro_monthly', 'monthly', 0.0, 1), $this->row('content-pro_yearly', 'yearly', 190.0, 2),
            $this->row('content-lite_monthly', 'monthly', 19.0, 3), $this->row('content-lite_yearly', 'yearly', 190.0, 4),
        ]);
        $this->assertArrayNotHasKey('content-pro', $plans);
        $this->assertSame(19.0, $plans['content-lite']['price_monthly']);
    }
}
