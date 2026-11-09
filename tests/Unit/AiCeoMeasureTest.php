<?php

/**
 * AI CEO: حكم قياس الأثر (منطق نقي): العتبة، الاتجاه، والمؤشر غير المتاح مش صفر.
 */

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../../app/Services/AiCeo/AiCeoMeasure.php';

final class AiCeoMeasureTest extends TestCase
{
    public function testDownMetricImprovesWhenItDrops(): void
    {
        $this->assertSame('improved', AiCeoMeasure::judge(10, 4, 'down', 'paying_at_risk'));
        $this->assertSame('worse', AiCeoMeasure::judge(10, 15, 'down', 'paying_at_risk'));
    }

    public function testUpMetricImprovesWhenItRises(): void
    {
        $this->assertSame('improved', AiCeoMeasure::judge(100, 130, 'up', 'mrr'));
        $this->assertSame('worse', AiCeoMeasure::judge(100, 80, 'up', 'mrr'));
    }

    public function testSmallChangeIsNotImprovement(): void
    {
        // 10% من 100 = 10: تغيير 5 ضوضاء
        $this->assertSame('unchanged', AiCeoMeasure::judge(100, 105, 'up', 'mrr'));
        // 0 → 0 مفيهوش حاجة، و3 → 0 تحسن
        $this->assertSame('unchanged', AiCeoMeasure::judge(0, 0, 'down', 'payments_failed'));
        $this->assertSame('improved', AiCeoMeasure::judge(3, 0, 'down', 'payments_failed'));
    }

    public function testUnavailableSectionIsNullNotZero(): void
    {
        $this->assertNull(AiCeoMeasure::value('paying_at_risk', ['customers' => null]));
        $this->assertNull(AiCeoMeasure::value('failing_checks', ['platform' => null]));
        $this->assertSame(0.0, AiCeoMeasure::value('failing_checks', ['platform' => ['problems' => []]]));
    }

    public function testValuesComeFromTheSnapshot(): void
    {
        $snap = ['revenue' => ['mrr' => ['now' => 250], 'logo_churn' => ['now' => 4.5]], 'signups' => ['last_7d' => 9],
            'platform' => ['problems' => [['status' => 'fail'], ['status' => 'warn'], ['status' => 'fail']]], 'success' => ['payments_failed' => 2]];
        $this->assertSame(250.0, AiCeoMeasure::value('mrr', $snap));
        $this->assertSame(4.5, AiCeoMeasure::value('logo_churn_pct', $snap));
        $this->assertSame(9.0, AiCeoMeasure::value('signups_7d', $snap));
        $this->assertSame(2.0, AiCeoMeasure::value('failing_checks', $snap));
        $this->assertSame(1.0, AiCeoMeasure::value('warning_checks', $snap));
        $this->assertSame(2.0, AiCeoMeasure::value('payments_failed', $snap));
    }

    public function testEveryMetricMapsToAKnownValue(): void
    {
        foreach (AiCeoMeasure::METRICS as $key => [$metric, $dir]) {
            $this->assertContains($dir, ['up', 'down'], $key);
            // مؤشر معروف: مع صورة فاضية القيمة null
            $this->assertNull(AiCeoMeasure::value($metric, []), $key);
        }
    }

    public function testLearningWeightIsBoundedAndNeedsTwoVerdicts(): void
    {
        $this->assertSame(1.0, AiCeoMeasure::weight(1, 0, 0));
        $this->assertSame(1.2, AiCeoMeasure::weight(4, 0, 0));
        $this->assertSame(0.8, AiCeoMeasure::weight(0, 5, 0));
        $this->assertSame(1.0, AiCeoMeasure::weight(2, 2, 0));
        $this->assertSame(1.1, AiCeoMeasure::weight(1, 0, 1));
    }
}
