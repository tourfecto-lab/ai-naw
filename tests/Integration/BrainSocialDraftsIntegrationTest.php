<?php

/**
 * العقل الاستراتيجي: مسودات بوستات لرحلة محتاجة حجوزات
 *   1) بيكتب مسودات بحالة draft بس، من غير هدف نشر ومن غير جدولة.
 *   2) نفس الرحلة مابيتكتبلهاش مسودات تانية خلال 14 يوم.
 *   3) رحلة شركة تانية أو مفتاح مش بتاع رحلة: مفيش كتابة.
 *   4) النص مافيهوش أرقام (أسعار/مواعيد).
 */

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../../app/Services/Brain/BrainActions.php';

final class BrainSocialDraftsIntegrationTest extends TestCase
{
    private const USER_ID = 999870;
    private const OTHER_USER_ID = 999871;

    private ?Database $db = null;
    private int $wid = 0;
    private int $otherWid = 0;

    protected function setUp(): void
    {
        try {
            $app = dirname(__DIR__, 2) . '/app';
            if (!defined('APP_ENV')) foreach (['app.php', 'database.php', 'encryption.php'] as $cfg) if (file_exists($app . '/Config/' . $cfg)) require_once $app . '/Config/' . $cfg;
            if (!class_exists('Database')) require_once $app . '/Core/Database.php';
            $this->db = Database::getInstance();
            foreach ([self::USER_ID, self::OTHER_USER_ID] as $uid) {
                $this->db->query("INSERT INTO users (id, email, password, company_name, created_at) VALUES (?, ?, 'x', 'Social Test', NOW()) ON DUPLICATE KEY UPDATE email = email", [$uid, 'brain-soc-' . $uid . '@example.test']);
            }
            $this->db->query('SELECT 1 FROM social_posts LIMIT 1');
            $this->db->query('SELECT 1 FROM crm_products LIMIT 1');
        } catch (Throwable $e) {
            $this->markTestSkipped('DB غير متاحة: ' . $e->getMessage());
        }
        $this->clean();
        $this->db->query("INSERT INTO websites (user_id, main_url, company_name) VALUES (?, 'https://brain-social.test', 'Brain Social')", [self::USER_ID]);
        $this->wid = (int) $this->db->getConnection()->lastInsertId();
        $this->db->query("INSERT INTO websites (user_id, main_url, company_name) VALUES (?, 'https://brain-social2.test', 'Brain Social 2')", [self::OTHER_USER_ID]);
        $this->otherWid = (int) $this->db->getConnection()->lastInsertId();
    }

    protected function tearDown(): void
    {
        if ($this->db) $this->clean();
    }

    private function clean(): void
    {
        $in = [self::USER_ID, self::OTHER_USER_ID];
        $this->db->query('DELETE FROM social_posts WHERE user_id IN (?, ?)', $in);
        $this->db->query('DELETE FROM crm_products WHERE user_id IN (?, ?)', $in);
        $this->db->query('DELETE FROM websites WHERE user_id IN (?, ?)', $in);
    }

    private function trip(int $uid, string $name): int
    {
        $this->db->query('INSERT INTO crm_products (user_id, name, price, currency, is_active) VALUES (?, ?, 1500, \'USD\', 1)', [$uid, $name]);
        return (int) $this->db->getConnection()->lastInsertId();
    }

    private function posts(int $uid): array
    {
        return $this->db->query('SELECT * FROM social_posts WHERE user_id = ?', [$uid]) ?: [];
    }

    public function testWritesDraftsOnlyWithNoTargetsAndNoNumbers(): void
    {
        $id = $this->trip(self::USER_ID, 'رحلة الأقصر وأسوان');
        $r = (new BrainActions($this->db))->run(self::USER_ID, 'social_drafts', 3, $this->wid, 'promote_peak_' . $id);
        $this->assertSame(BrainSocialDrafts::MAX_DRAFTS, $r['drafted']);
        $rows = $this->posts(self::USER_ID);
        $this->assertCount(BrainSocialDrafts::MAX_DRAFTS, $rows);
        foreach ($rows as $row) {
            $this->assertSame('draft', $row['status']);
            $this->assertStringContainsString('رحلة الأقصر وأسوان', $row['content']);
            $this->assertSame(0, preg_match('/\d/', str_replace('رحلة الأقصر وأسوان', '', $row['content'])), 'no prices or dates in the text');
            $this->assertSame(0, (int) $this->db->query('SELECT COUNT(*) AS c FROM social_post_targets WHERE social_post_id = ?', [(int) $row['id']])[0]['c']);
        }
    }

    public function testSameTripIsNotDraftedTwice(): void
    {
        $id = $this->trip(self::USER_ID, 'Nile Cruise');
        $svc = new BrainActions($this->db);
        $svc->run(self::USER_ID, 'social_drafts', 3, $this->wid, 'promote_peak_' . $id);
        $again = $svc->run(self::USER_ID, 'social_drafts', 3, $this->wid, 'promote_peak_' . $id);
        $this->assertSame(0, $again['drafted']);
        $this->assertSame(0, $again['will_draft']);
        $this->assertSame(BrainSocialDrafts::MAX_DRAFTS, $again['ready_drafts']);
        $this->assertCount(BrainSocialDrafts::MAX_DRAFTS, $this->posts(self::USER_ID));
    }

    public function testAnotherCompanysTripIsRefused(): void
    {
        $other = $this->trip(self::OTHER_USER_ID, 'Their Trip');
        try {
            (new BrainActions($this->db))->run(self::USER_ID, 'social_drafts', 3, $this->wid, 'promote_peak_' . $other);
            $this->fail('should refuse');
        } catch (InvalidArgumentException $e) {
            $this->assertSame([], $this->posts(self::USER_ID));
            $this->assertSame([], $this->posts(self::OTHER_USER_ID));
        }
        $this->assertSame(0, (new BrainActions($this->db))->preview(self::USER_ID, 'social_drafts', $this->wid, 'promote_peak_' . $other)['will_draft']);
    }

    public function testDecisionKeyMapping(): void
    {
        $this->assertSame('social_drafts', BrainActions::forDecision('promote_peak_12'));
        $this->assertNull(BrainActions::forDecision('promote_peak_x'));
        $this->assertNull(BrainActions::forDecision('scale_rising_12'));
        $this->assertSame('review_drafts', BrainActions::forDecision('reply_negative_reviews'));
    }
}
