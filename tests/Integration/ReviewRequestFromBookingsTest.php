<?php

/**
 * طلبات التقييم التلقائية بعد الرحلة (createFromRecentBookings):
 * - (موقع المنتج مرجعه generated_websites مش websites، فمفيش ربط هنا)
 * - الحجز متعدد الأيام (فندق) يتحسب من تاريخ الخروج، مش أول يوم.
 */

use PHPUnit\Framework\TestCase;

final class ReviewRequestFromBookingsTest extends TestCase
{
    private const OWNER = 998620;

    private PDO $pdo;
    private int $siteA = 0;
    private int $siteB = 0;
    private int $productB = 0;

    protected function setUp(): void
    {
        try {
            $this->pdo = Database::getInstance()->getConnection();
            foreach (['review_requests', 'review_request_settings', 'bookings', 'crm_products', 'websites', 'platform_connections'] as $t) {
                if (!$this->pdo->query("SHOW TABLES LIKE '{$t}'")->fetchAll()) {
                    $this->markTestSkipped("جدول {$t} غير متاح");
                }
            }
            if (!$this->pdo->query("SHOW COLUMNS FROM bookings LIKE 'end_date'")->fetchAll()) {
                $this->markTestSkipped('bookings.end_date غير متاح');
            }
        } catch (Throwable $e) {
            $this->markTestSkipped('DB غير متاحة');
        }
        $this->cleanup();
        $this->pdo->exec("INSERT INTO users (id, email, password, company_name, created_at)
                          VALUES (" . self::OWNER . ", 'rr-book@tourfecto.test', 'x', 'RR test', NOW())
                          ON DUPLICATE KEY UPDATE email = email");
        foreach (['siteA', 'siteB'] as $prop) {
            $this->pdo->prepare("INSERT INTO websites (user_id, main_url, company_name) VALUES (?, 'https://example.com', ?)")
                ->execute([self::OWNER, $prop]);
            $this->$prop = (int) $this->pdo->lastInsertId();
            $this->pdo->prepare("INSERT INTO platform_connections (website_id, user_id, platform, status) VALUES (?, ?, 'ultramsg', 'connected')")
                ->execute([$this->$prop, self::OWNER]);
            (new ReviewRequestService())->saveSettings($this->$prop, [
                'is_enabled' => 1, 'auto_from_bookings' => 1, 'default_review_link' => 'https://g.page/r/example/review',
                'message_template' => 'hi {name} {review_link}', 'reminder_template' => 'r {name} {review_link}',
            ]);
        }
        $this->pdo->prepare("INSERT INTO crm_products (user_id, name, price, currency, is_active) VALUES (?, 'Tour B', 10, 'USD', 1)")->execute([self::OWNER]);
        $this->productB = (int) $this->pdo->lastInsertId();
    }

    protected function tearDown(): void
    {
        if (isset($this->pdo)) {
            $this->cleanup();
        }
    }

    private function cleanup(): void
    {
        $o = self::OWNER;
        $this->pdo->exec('SET FOREIGN_KEY_CHECKS=0');
        $this->pdo->exec("DELETE FROM review_requests WHERE user_id = {$o}");
        $this->pdo->exec("DELETE FROM review_request_settings WHERE website_id IN (SELECT id FROM websites WHERE user_id = {$o})");
        $this->pdo->exec("DELETE FROM platform_connections WHERE user_id = {$o}");
        $this->pdo->exec("DELETE FROM bookings WHERE user_id = {$o}");
        $this->pdo->exec("DELETE FROM crm_products WHERE user_id = {$o}");
        $this->pdo->exec("DELETE FROM websites WHERE user_id = {$o}");
        $this->pdo->exec("DELETE FROM users WHERE id = {$o}");
        $this->pdo->exec('SET FOREIGN_KEY_CHECKS=1');
    }

    private function booking(string $ref, string $start, ?string $end): int
    {
        $this->pdo->prepare("INSERT INTO bookings (booking_reference, user_id, product_id, customer_name, customer_phone, start_date, end_date, adults_count, children_count, total_amount, currency, status, source)
                             VALUES (?, ?, ?, 'Sara', ?, ?, ?, 1, 0, 10, 'USD', 'confirmed', 'direct')")
            ->execute([$ref, self::OWNER, $this->productB, '2010012' . substr((string) crc32($ref), 0, 5), $start, $end]);
        return (int) $this->pdo->lastInsertId();
    }

    public function testHotelStayCountsFromCheckoutDate(): void
    {
        $day = fn(string $m) => date('Y-m-d', strtotime($m));
        $done = $this->booking('BK-RR-1', $day('-1 day'), null);
        // إقامة فندق: دخلت من 5 أيام ولسه خارجة امبارح => مستحقة؛ لو اتحسبت من أول يوم كانت اتخطت
        $hotel = $this->booking('BK-RR-2', $day('-5 days'), $day('-1 day'));
        // رحلة خلصت من 10 أيام => برا الفترة
        $this->booking('BK-RR-3', $day('-10 days'), null);

        $made = (new ReviewRequestService())->createFromRecentBookings();

        $this->assertSame(2, $made);
        $q = $this->pdo->prepare('SELECT booking_id, website_id FROM review_requests WHERE user_id = ? ORDER BY booking_id');
        $q->execute([self::OWNER]);
        $rows = $q->fetchAll(PDO::FETCH_ASSOC);
        $this->assertCount(2, $rows);
        foreach ($rows as $r) {
            $this->assertSame($this->siteA, (int) $r['website_id']);
        }
        $this->assertSame([$done, $hotel], array_map(fn($r) => (int) $r['booking_id'], $rows));
    }
}
