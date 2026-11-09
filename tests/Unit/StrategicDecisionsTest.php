<?php

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../../app/Services/Brain/StrategicDecisions.php';
require_once __DIR__ . '/../../app/Services/Brain/BrainProfitability.php';

/** قرارات العقل: مبنية على أرقام مقاسة بس، ومرتبة حسب الأثر والهدف ونتايج الشركة */
class StrategicDecisionsTest extends TestCase
{
    private function snapshot(array $over = []): array
    {
        return array_replace_recursive([
            'understanding' => ['profile_confirmed' => true, 'goal' => 'Grow visibility on Google', 'audience' => 'UK couples', 'offers' => 'Nile cruise from $410', 'markets' => ['countries' => ['UK']]],
            'scores' => ['seo_score' => 90.0],
            'reputation' => ['reviews_30' => 8, 'avg_rating' => 4.8, 'unanswered_negative' => 0],
            'chat' => ['messages_30' => 60, 'pending_approval' => 0],
            'bookings' => ['last_30' => 4, 'last_90' => 12],
            'seo' => ['autopilot' => true, 'client_tasks' => 0, 'ai_questions_approved' => 20],
            'competitors' => ['tracked' => 2],
            'social' => ['published_30' => 6, 'scheduled' => 3],
            'growth' => ['focus_trips' => []],
        ], $over);
    }

    private function keys(array $decisions): array
    {
        return array_column($decisions, 'key');
    }

    public function testHealthyCompanyGetsNoDecisions(): void
    {
        $this->assertSame([], StrategicDecisions::decide($this->snapshot()));
    }

    public function testUnconfirmedProfileComesFirst(): void
    {
        $d = StrategicDecisions::decide($this->snapshot(['understanding' => ['profile_confirmed' => false], 'chat' => ['pending_approval' => 3]]));
        $this->assertSame('confirm_profile', $d[0]['key']);
        $this->assertContains('approve_chat_replies', $this->keys($d));
    }

    public function testUnavailableSourcesProduceNoDecisions(): void
    {
        // مصدر مش متاح = null: مفيش قرار مبني على رقم مش مقاس
        $d = StrategicDecisions::decide($this->snapshot(['reputation' => null, 'chat' => null, 'social' => null]));
        $this->assertSame([], $d);
    }

    public function testEvidenceAndMetricAreRecorded(): void
    {
        $d = StrategicDecisions::decide($this->snapshot(['reputation' => ['unanswered_negative' => 2]]));
        $this->assertSame('reply_negative_reviews', $d[0]['key']);
        $this->assertStringContainsString('2', $d[0]['evidence'][0]['en']);
        $this->assertSame(['key' => 'reputation.unanswered_negative', 'value' => 2.0, 'direction' => 'down'], $d[0]['metric']);
    }

    public function testGoalChangesPriority(): void
    {
        $over = ['seo' => ['autopilot' => false], 'social' => ['published_30' => 0, 'scheduled' => 0]];
        $visibility = StrategicDecisions::decide($this->snapshot($over + ['understanding' => ['goal' => 'Rank higher on Google']]));
        $bookings = StrategicDecisions::decide($this->snapshot($over + ['understanding' => ['goal' => 'More bookings and sales']]));
        $this->assertSame('seo_autopilot', $visibility[0]['key']);
        $this->assertSame('social_activity', $bookings[0]['key']);
    }

    public function testLearnedWeightsAreBounded(): void
    {
        $over = ['seo' => ['autopilot' => false], 'social' => ['published_30' => 0, 'scheduled' => 0], 'understanding' => ['goal' => '']];
        $d = StrategicDecisions::decide($this->snapshot($over), ['social' => 9.0, 'seo' => 0.1]);
        $by = array_column($d, 'priority', 'key');
        $this->assertSame(30.0, $by['social_activity']);   // 2 × 10 × 1.5 (الحد الأعلى)
        $this->assertSame(10.0, $by['seo_autopilot']);     // 2 × 10 × 0.5 (الحد الأدنى)
    }

    public function testTripSignalsBecomeDecisions(): void
    {
        $d = StrategicDecisions::decide($this->snapshot(['growth' => ['focus_trips' => [
            ['id' => 7, 'name' => 'Abu Simbel', 'reason' => 'needs_bookings_in_peak', 'recent' => 1, 'previous' => 0, 'upcoming' => 1],
            ['id' => 8, 'name' => 'Nile cruise', 'reason' => 'rising_demand', 'recent' => 9, 'previous' => 4, 'upcoming' => 5],
        ]]]));
        $this->assertSame(['promote_peak_7', 'scale_rising_8'], $this->keys($d));
        $this->assertSame(1.0, StrategicDecisions::metricValue($this->snapshot(['growth' => ['focus_trips' => [['id' => 7, 'recent' => 1, 'upcoming' => 1]]]]), 'trip.7.upcoming'));
    }

    public function testMetricValueAndOutcome(): void
    {
        $s = $this->snapshot();
        $this->assertSame(90.0, StrategicDecisions::metricValue($s, 'scores.seo_score'));
        $this->assertSame(1.0, StrategicDecisions::metricValue($s, 'understanding.profile_confirmed'));
        $this->assertNull(StrategicDecisions::metricValue($s, 'scores.missing'));
        $this->assertSame('improved', StrategicDecisions::outcome(3.0, 0.0, 'down'));
        $this->assertSame('worse', StrategicDecisions::outcome(80.0, 70.0, 'up'));
        $this->assertSame('unchanged', StrategicDecisions::outcome(5.0, 5.0, 'up'));
        $this->assertNull(StrategicDecisions::outcome(null, 5.0, 'up'));
    }

    public function testSmallChangeIsNoiseNotAVerdict(): void
    {
        // درجة 97.3 بقت 97.5: ضوضاء مش تحسّن
        $this->assertSame('unchanged', StrategicDecisions::outcome(97.3, 97.5, 'up'));
        // تغيّر وحدة كاملة أو أكتر دايمًا حكم
        $this->assertSame('improved', StrategicDecisions::outcome(2.0, 1.0, 'down'));
        $this->assertSame('worse', StrategicDecisions::outcome(70.0, 68.0, 'up'));
        // من صفر: أي زيادة حقيقية (وحدة) تتحسب
        $this->assertSame('improved', StrategicDecisions::outcome(0.0, 1.0, 'up'));
    }

    public function testMeasureWindowDependsOnArea(): void
    {
        $this->assertSame(21, StrategicDecisions::measureAfterDays('seo'));
        $this->assertSame(3, StrategicDecisions::measureAfterDays('whatsapp'));
        $this->assertSame(7, StrategicDecisions::measureAfterDays('unknown_area'));
    }

    private function profit(array $trips): array
    {
        $missing = array_values(array_filter($trips, static fn ($t) => $t['net_profit'] === null));
        return ['currency' => 'USD', 'coverage_percent' => 50.0, 'trips' => $trips, 'missing_costs' => $missing, 'missing_costs_count' => count($missing)];
    }

    private function trip(int $id, string $name, int $bookings, ?float $net, ?float $margin): array
    {
        return ['id' => $id, 'name' => $name, 'bookings' => $bookings, 'revenue' => 1000.0, 'direct_costs' => 900.0, 'commission' => 150.0, 'net_profit' => $net, 'margin_percent' => $margin];
    }

    public function testMissingCostsAskTheOwnerToRecordThem(): void
    {
        $d = StrategicDecisions::decide($this->snapshot(['profitability' => $this->profit([$this->trip(5, 'Nile', 4, null, null)])]));
        $this->assertContains('record_trip_costs', $this->keys($d));
        $this->assertNotContains('loss_trip_5', $this->keys($d), 'no cost recorded is not a loss');
    }

    public function testLossMakingTripGetsADecisionAndIsNotPromoted(): void
    {
        $s = $this->snapshot([
            'profitability' => $this->profit([$this->trip(5, 'Nile', 4, -50.0, -5.0), $this->trip(6, 'Siwa', 4, 300.0, 30.0)]),
            'growth' => ['focus_trips' => [['id' => 5, 'name' => 'Nile', 'reason' => 'needs_bookings_in_peak', 'upcoming' => 1], ['id' => 6, 'name' => 'Siwa', 'reason' => 'needs_bookings_in_peak', 'upcoming' => 1]]],
        ]);
        $keys = $this->keys(StrategicDecisions::decide($s));
        $this->assertContains('loss_trip_5', $keys);
        $this->assertNotContains('promote_peak_5', $keys, 'never promote a trip that loses money');
        $this->assertContains('promote_peak_6', $keys);
        $this->assertNotContains('loss_trip_6', $keys);
        $this->assertSame(-5.0, StrategicDecisions::metricValue($s, 'profitability.trip.5.margin'));
        $this->assertNull(StrategicDecisions::metricValue($s, 'profitability.trip.99.margin'));
    }

    public function testThinMarginAndSmallSamples(): void
    {
        $keys = $this->keys(StrategicDecisions::decide($this->snapshot(['profitability' => $this->profit([
            $this->trip(1, 'Thin', 5, 40.0, 4.0), $this->trip(2, 'Healthy', 5, 300.0, 30.0), $this->trip(3, 'Too few bookings', 2, -100.0, -10.0),
        ])])));
        $this->assertContains('low_margin_trip_1', $keys);
        $this->assertNotContains('low_margin_trip_2', $keys);
        $this->assertNotContains('loss_trip_3', $keys, 'two bookings are not enough to call a loss');
    }

    public function testProfitabilitySummaryKeepsNullMarginsAndSkipsManualProducts(): void
    {
        $r = BrainProfitability::summarize(['has_data' => true, 'currency' => 'USD', 'coverage_percent' => 50.0, 'products' => [
            ['product_id' => 5, 'product_name' => 'A', 'bookings' => 3, 'revenue' => 100, 'direct_costs' => 0, 'commission' => 0, 'net_profit' => null, 'margin_percent' => null],
            ['product_id' => null, 'product_name' => 'Manual', 'bookings' => 3, 'revenue' => 100, 'direct_costs' => 0, 'commission' => 0, 'net_profit' => 10, 'margin_percent' => 10],
        ]]);
        $this->assertSame(1, $r['missing_costs_count']);
        $this->assertCount(1, $r['trips']);
        $this->assertNull($r['trips'][0]['margin_percent']);
        $this->assertNull(BrainProfitability::summarize(['has_data' => false]));
    }

    private function adRec(int $id, string $action, ?float $roas = 0.3): array
    {
        return ['campaign_id' => $id, 'name' => 'Camp ' . $id, 'currency' => 'USD', 'action' => $action, 'confidence' => 'high', 'reason' => 'سبب بأرقام', 'roas' => $roas, 'recent_spend' => 120.5];
    }

    public function testAdsRecommendationsBecomeDecisions(): void
    {
        $s = $this->snapshot(['ads' => ['active' => 3, 'spend_total' => 900.0, 'recommendations' => [
            $this->adRec(1, 'decrease_budget'), $this->adRec(2, 'increase_budget', 2.4), $this->adRec(3, 'rotate_creative', null),
        ]]]);
        $by = array_column(StrategicDecisions::decide($s), null, 'key');
        $this->assertArrayHasKey('ads_cut_1', $by);
        $this->assertFalse($by['ads_cut_1']['requires_spend']);
        $this->assertTrue($by['ads_raise_2']['requires_spend'], 'raising a budget spends money, so it needs explicit approval');
        $this->assertArrayHasKey('ads_fix_3', $by);
        $this->assertSame(1.0, StrategicDecisions::metricValue($s, 'ads.cut_count'));
        $this->assertNull(StrategicDecisions::metricValue($this->snapshot(['ads' => ['active' => 1]]), 'ads.cut_count'));
    }

    public function testNoAdsRecommendationsNoAdsDecisions(): void
    {
        $this->assertSame([], StrategicDecisions::adsDecisions(null));
        $this->assertSame([], StrategicDecisions::adsDecisions([]));
    }
}
