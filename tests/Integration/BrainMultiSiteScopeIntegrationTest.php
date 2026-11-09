<?php

/**
 * العقل الاستراتيجي: حساب فيه أكتر من موقع، كل موقع بيشوف أرقامه بس
 *   1) التقييمات والبوستات والحملات: مربوطة بموقعها. الحجوزات والرحلات على مستوى الحساب.
 *   2) الصفوف من غير موقع محدد بتتحسب للمواقع كلها.
 *   3) حساب بموقع واحد: كل أرقامه زي ما كانت (من غير فلترة).
 */

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../../app/Services/Brain/CompanyBrainService.php';

final class BrainMultiSiteScopeIntegrationTest extends TestCase
{
    private const USER_ID = 999910;

    private ?Database $db = null;
    private int $a = 0;
    private int $b = 0;

    protected function setUp(): void
    {
        try {
            $app = dirname(__DIR__, 2) . '/app';
            if (!defined('APP_ENV')) foreach (['app.php', 'database.php', 'encryption.php'] as $cfg) if (file_exists($app . '/Config/' . $cfg)) require_once $app . '/Config/' . $cfg;
            if (!class_exists('Database')) require_once $app . '/Core/Database.php';
            $this->db = Database::getInstance();
            $this->db->query("INSERT INTO users (id, email, password, company_name, created_at) VALUES (?, 'brain-multi@example.test', 'x', 'Brain Multi', NOW()) ON DUPLICATE KEY UPDATE email = email", [self::USER_ID]);
            $this->db->query('SELECT 1 FROM ad_campaigns LIMIT 1');
        } catch (Throwable $e) {
            $this->markTestSkipped('DB غير متاحة: ' . $e->getMessage());
        }
        $this->clean();
        $this->db->query("INSERT INTO websites (user_id, main_url, company_name) VALUES (?, 'https://multi-a.test', 'Site A')", [self::USER_ID]);
        $this->a = (int) $this->db->getConnection()->lastInsertId();
        $this->db->query("INSERT INTO websites (user_id, main_url, company_name) VALUES (?, 'https://multi-b.test', 'Site B')", [self::USER_ID]);
        $this->b = (int) $this->db->getConnection()->lastInsertId();
    }

    protected function tearDown(): void
    {
        if ($this->db) $this->clean();
    }

    private function clean(): void
    {
        $u = [self::USER_ID];
        foreach (['reviews', 'social_posts', 'ad_campaigns', 'revai_product_costs', 'bookings', 'crm_products', 'websites'] as $t) {
            $this->db->query("DELETE FROM $t WHERE user_id = ?", $u);
        }
    }

    private function snap(int $wid): array
    {
        return (new CompanyBrainService($this->db))->snapshot(self::USER_ID, $wid, false);
    }

    private function negativeReview(?int $wid): void
    {
        $this->db->query("INSERT INTO reviews (website_id, user_id, source_platform, external_review_id, reviewer_name, review_text, rating, review_date) VALUES (?, ?, 'google_business', ?, 'Anna', 'Bad', 1, NOW())", [$wid, self::USER_ID, uniqid('m', true)]);
    }

    private function post(?int $wid, string $status): void
    {
        $this->db->query('INSERT INTO social_posts (user_id, website_id, content, status) VALUES (?, ?, ?, ?)', [self::USER_ID, $wid, 'x', $status]);
    }

    private function campaign(?int $wid): void
    {
        $this->db->query("INSERT INTO ad_campaigns (user_id, website_id, name, status, spend) VALUES (?, ?, 'C', 'active', 10)", [self::USER_ID, $wid]);
    }

    public function testEachSiteSeesOnlyItsOwnNumbers(): void
    {
        $this->negativeReview($this->a);
        $this->negativeReview($this->a);
        $this->negativeReview($this->b);
        $this->post($this->a, 'scheduled');
        $this->campaign($this->b);
        $this->campaign($this->b);

        $a = $this->snap($this->a);
        $b = $this->snap($this->b);
        $this->assertSame(2, $a['reputation']['unanswered_negative']);
        $this->assertSame(1, $b['reputation']['unanswered_negative']);
        $this->assertSame(1, $a['social']['scheduled']);
        $this->assertSame(0, $b['social']['scheduled']);
        $this->assertSame(0, $a['ads']['active']);
        $this->assertSame(2, $b['ads']['active']);
    }

    public function testRowsWithoutASiteCountForEverySite(): void
    {
        $this->post(null, 'scheduled');
        $this->assertSame(1, $this->snap($this->a)['social']['scheduled']);
        $this->assertSame(1, $this->snap($this->b)['social']['scheduled']);
    }

    public function testTripsAndBookingsStayAccountLevel(): void
    {
        // crm_products.website_id بيشاور على generated_websites مش websites، فالرحلات مش بتتفلتر بالموقع
        $this->db->query("INSERT INTO crm_products (user_id, name, price, currency, is_active) VALUES (?, 'Trip', 100, 'USD', 1)", [self::USER_ID]);
        $pid = (int) $this->db->getConnection()->lastInsertId();
        for ($i = 0; $i < 3; $i++) {
            $this->db->query("INSERT INTO bookings (booking_reference, user_id, product_id, customer_name, customer_phone, start_date, adults_count, children_count, total_amount, currency, status, source)
                VALUES (?, ?, ?, 'Guest', '+201000000000', DATE_ADD(CURDATE(), INTERVAL 20 DAY), 2, 0, 300, 'USD', 'confirmed', 'direct')", [uniqid('M', true), self::USER_ID, $pid]);
        }
        $this->assertSame(3, $this->snap($this->a)['bookings']['last_30']);
        $this->assertSame(3, $this->snap($this->b)['bookings']['last_30']);
    }

    public function testSingleSiteAccountIsNotFiltered(): void
    {
        $this->db->query('DELETE FROM websites WHERE id = ?', [$this->b]);
        $this->negativeReview($this->a);
        $this->post(null, 'scheduled');
        $this->campaign(null);
        $s = $this->snap($this->a);
        $this->assertSame(1, $s['reputation']['unanswered_negative']);
        $this->assertSame(1, $s['social']['scheduled']);
        $this->assertSame(1, $s['ads']['active']);
    }
}
