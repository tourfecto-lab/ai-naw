<?php

/**
 * العقل الاستراتيجي: من البيانات الحقيقية للقرار (من غير بيانات مصطنعة في طبقة الصورة)
 *   حجوزات + تكاليف مسجلة في ذكاء الإيرادات + توصيات إعلانات محفوظة ← CompanyBrainService::snapshot ← StrategicDecisions::decide
 *   1) رحلة خسرانة بعد التكاليف بتطلع قرار، والرحلة الرابحة لأ، والرحلة من غير تكاليف بتطلب تسجيلها.
 *   2) توصية خفض الصرف بتتحول لقرار، وزيادة الميزانية معلّمة صرف.
 *   3) بيانات شركة تانية ماتدخلش.
 */

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../../app/Services/Brain/CompanyBrainService.php';
require_once __DIR__ . '/../../app/Services/Brain/StrategicDecisions.php';

final class BrainProfitAdsEndToEndIntegrationTest extends TestCase
{
    private const USER_ID = 999900;
    private const OTHER_USER_ID = 999901;

    private ?Database $db = null;
    private int $wid = 0;

    protected function setUp(): void
    {
        try {
            $app = dirname(__DIR__, 2) . '/app';
            if (!defined('APP_ENV')) foreach (['app.php', 'database.php', 'encryption.php'] as $cfg) if (file_exists($app . '/Config/' . $cfg)) require_once $app . '/Config/' . $cfg;
            if (!class_exists('Database')) require_once $app . '/Core/Database.php';
            $this->db = Database::getInstance();
            foreach ([self::USER_ID, self::OTHER_USER_ID] as $uid) {
                $this->db->query("INSERT INTO users (id, email, password, company_name, created_at) VALUES (?, ?, 'x', 'Brain E2E', NOW()) ON DUPLICATE KEY UPDATE email = email", [$uid, 'brain-e2e-' . $uid . '@example.test']);
            }
            $this->db->query('SELECT 1 FROM revai_product_costs LIMIT 1');
            $this->db->query('SELECT 1 FROM ad_recommendations LIMIT 1');
        } catch (Throwable $e) {
            $this->markTestSkipped('DB غير متاحة: ' . $e->getMessage());
        }
        $this->clean();
        $this->db->query("INSERT INTO websites (user_id, main_url, company_name) VALUES (?, 'https://brain-e2e.test', 'Brain E2E')", [self::USER_ID]);
        $this->wid = (int) $this->db->getConnection()->lastInsertId();
    }

    protected function tearDown(): void
    {
        if ($this->db) $this->clean();
    }

    private function clean(): void
    {
        $in = [self::USER_ID, self::OTHER_USER_ID];
        $this->db->query('DELETE FROM ad_recommendations WHERE user_id IN (?, ?)', $in);
        $this->db->query('DELETE FROM ad_campaigns WHERE user_id IN (?, ?)', $in);
        $this->db->query('DELETE FROM revai_product_costs WHERE user_id IN (?, ?)', $in);
        $this->db->query('DELETE FROM bookings WHERE user_id IN (?, ?)', $in);
        $this->db->query('DELETE FROM crm_products WHERE user_id IN (?, ?)', $in);
        $this->db->query('DELETE FROM websites WHERE user_id IN (?, ?)', $in);
    }

    private function trip(int $uid, string $name): int
    {
        $this->db->query("INSERT INTO crm_products (user_id, name, price, currency, is_active) VALUES (?, ?, 100, 'USD', 1)", [$uid, $name]);
        return (int) $this->db->getConnection()->lastInsertId();
    }

    private function bookings(int $uid, int $productId, int $count, float $amount, int $pax = 2): void
    {
        for ($i = 0; $i < $count; $i++) {
            $this->db->query("INSERT INTO bookings (booking_reference, user_id, product_id, customer_name, customer_phone, start_date, adults_count, children_count, total_amount, currency, status, source)
                VALUES (?, ?, ?, 'Guest', '+201000000000', DATE_ADD(CURDATE(), INTERVAL 20 DAY), ?, 0, ?, 'USD', 'confirmed', 'direct')", [uniqid('E2E', true), $uid, $productId, $pax, $amount]);
        }
    }

    private function cost(int $uid, int $productId, float $perTraveler): void
    {
        $this->db->query("INSERT INTO revai_product_costs (user_id, product_id, label, cost_type, amount, currency) VALUES (?, ?, 'hotel', 'per_traveler', ?, 'USD')", [$uid, $productId, $perTraveler]);
    }

    private function decisions(): array
    {
        $snap = (new CompanyBrainService($this->db))->snapshot(self::USER_ID, $this->wid, false);
        return [$snap, array_column(StrategicDecisions::decide($snap), null, 'key')];
    }

    public function testProfitabilityFromRealBookingsAndCosts(): void
    {
        $loss = $this->trip(self::USER_ID, 'Losing Trip');
        $this->bookings(self::USER_ID, $loss, 3, 200.0);   // إيراد 600
        $this->cost(self::USER_ID, $loss, 150.0);          // 3 حجوزات × 2 مسافر × 150 = 900 تكلفة
        $good = $this->trip(self::USER_ID, 'Good Trip');
        $this->bookings(self::USER_ID, $good, 3, 400.0);   // إيراد 1200
        $this->cost(self::USER_ID, $good, 50.0);           // تكلفة 300
        $nocost = $this->trip(self::USER_ID, 'No Cost Trip');
        $this->bookings(self::USER_ID, $nocost, 3, 300.0);

        [$snap, $d] = $this->decisions();
        $this->assertNotNull($snap['profitability'], 'profitability must be computed from the real revenue service');
        $byId = array_column($snap['profitability']['trips'], null, 'id');
        $this->assertSame(-300.0, $byId[$loss]['net_profit']);
        $this->assertSame(900.0, $byId[$good]['net_profit']);
        $this->assertNull($byId[$nocost]['net_profit'], 'no recorded cost is unknown, never zero');

        $this->assertArrayHasKey('loss_trip_' . $loss, $d);
        $this->assertArrayNotHasKey('loss_trip_' . $good, $d);
        $this->assertArrayNotHasKey('loss_trip_' . $nocost, $d);
        $this->assertArrayHasKey('record_trip_costs', $d);
        $this->assertSame(-50.0, StrategicDecisions::metricValue($snap, 'profitability.trip.' . $loss . '.margin'));
    }

    public function testAnotherCompanysBookingsAndCostsAreIgnored(): void
    {
        $theirs = $this->trip(self::OTHER_USER_ID, 'Their Losing Trip');
        $this->bookings(self::OTHER_USER_ID, $theirs, 5, 100.0);
        $this->cost(self::OTHER_USER_ID, $theirs, 500.0);
        [$snap, $d] = $this->decisions();
        $this->assertNull($snap['profitability']);
        $this->assertArrayNotHasKey('loss_trip_' . $theirs, $d);
        $this->assertArrayNotHasKey('record_trip_costs', $d);
    }

    public function testAdsRecommendationsBecomeDecisionsThroughTheSnapshot(): void
    {
        foreach (['Cut Me' => 'decrease_budget', 'Raise Me' => 'increase_budget'] as $name => $action) {
            $this->db->query("INSERT INTO ad_campaigns (user_id, name, status, spend) VALUES (?, ?, 'active', 100)", [self::USER_ID, $name]);
            $cid = (int) $this->db->getConnection()->lastInsertId();
            $this->db->query("INSERT INTO ad_recommendations (user_id, campaign_id, action, confidence, reason, signals, status, recommendation_date)
                VALUES (?, ?, ?, 'high', 'reason', ?, 'pending', CURDATE())", [self::USER_ID, $cid, $action, json_encode(['roas' => 0.3, 'recent_spend' => 40])]);
            $ids[$action] = $cid;
        }
        [$snap, $d] = $this->decisions();
        $this->assertCount(2, $snap['ads']['recommendations']);
        $this->assertArrayHasKey('ads_cut_' . $ids['decrease_budget'], $d);
        $this->assertFalse($d['ads_cut_' . $ids['decrease_budget']]['requires_spend']);
        $this->assertTrue($d['ads_raise_' . $ids['increase_budget']]['requires_spend']);
        $this->assertSame(1.0, StrategicDecisions::metricValue($snap, 'ads.cut_count'));
    }
}
