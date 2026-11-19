<?php

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../../app/Core/Database.php';
require_once __DIR__ . '/../../app/Services/Seo/SeoSchedulerService.php';

/**
 * فشل الفحص/الفهرسة التلقائية الأسبوعية لازم يبان للعميل (مش بس في اللوج):
 * بيتسجّل على الموقع بعبارة عربية، بيوصل إشعار مرة واحدة لكل سلسلة فشل،
 * ومحاولة الإعادة بتستنى (backoff) بدل الضرب كل ساعة، ونجاح لاحق بيمسح الخطأ.
 */
final class SeoScheduledRunVisibilityTest extends TestCase
{
    private const USER_ID = 987001;
    private Database $db;
    private int $siteId = 0;

    protected function setUp(): void
    {
        try {
            $this->db = Database::getInstance();
            $this->db->query('SELECT 1');
            $cols = $this->db->query("SELECT COUNT(*) AS c FROM information_schema.columns WHERE table_schema = DATABASE() AND table_name = 'websites' AND column_name = 'seo_audit_last_error'");
        } catch (Throwable $e) {
            $this->markTestSkipped('DB unavailable: ' . $e->getMessage());
        }
        if ((int) ($cols[0]['c'] ?? 0) !== 1) {
            $this->markTestSkipped('Migration 2026_11_08_000005_seo_run_health.sql is not applied');
        }
        $this->db->exec("DELETE FROM notifications WHERE user_id = ?", [self::USER_ID]);
        $this->db->exec("DELETE FROM websites WHERE user_id = ?", [self::USER_ID]);
        $this->db->exec("DELETE FROM users WHERE id = ?", [self::USER_ID]);
        $this->db->exec("INSERT INTO users (id, email, password, company_name, created_at) VALUES (?, 'seo-run-vis@tourfecto.test', 'x', 'Vis Travel', NOW())", [self::USER_ID]);
        $this->siteId = (int) $this->db->query(
            "INSERT INTO websites (user_id, main_url, company_name, is_connected, auto_fix_enabled, indexnow_enabled, indexnow_key)
             VALUES (?, 'https://vis-travel.example', 'Vis', 1, 1, 1, 'abcdef1234567890')",
            [self::USER_ID]
        );
    }

    protected function tearDown(): void
    {
        if (isset($this->db) && $this->siteId) {
            $this->db->exec("DELETE FROM notifications WHERE user_id = ?", [self::USER_ID]);
            $this->db->exec("DELETE FROM websites WHERE user_id = ?", [self::USER_ID]);
            $this->db->exec("DELETE FROM users WHERE id = ?", [self::USER_ID]);
        }
    }

    private function scheduler(): SeoSchedulerService
    {
        return new SeoSchedulerService($this->db);
    }

    private function due(array $rows): array
    {
        return array_map('intval', array_column($rows, 'id'));
    }

    public function testAuditFailureIsRecordedInArabicAndCustomerIsNotified(): void
    {
        $this->scheduler()->markAuditFailed($this->siteId, self::USER_ID, 'cURL error 28: Operation timed out');

        $h = $this->scheduler()->healthFor($this->siteId);
        $this->assertNotNull($h['audit_error']);
        $this->assertMatchesRegularExpression('/\p{Arabic}/u', $h['audit_error']);
        $this->assertStringNotContainsString('cURL', $h['audit_error']);
        $this->assertNotNull($h['audit_error_at']);

        $n = $this->db->query("SELECT title, link FROM notifications WHERE user_id = ? AND type = 'seo_auto_failed'", [self::USER_ID]);
        $this->assertCount(1, $n);
        $this->assertSame('/auto-seo', $n[0]['link']);
    }

    public function testRepeatedFailureNotifiesOncePerStreakAndSuccessClearsIt(): void
    {
        $this->scheduler()->markAuditFailed($this->siteId, self::USER_ID, 'boom');
        $this->scheduler()->markAuditFailed($this->siteId, self::USER_ID, 'boom again');
        $count = fn () => (int) $this->db->query("SELECT COUNT(*) AS c FROM notifications WHERE user_id = ? AND type = 'seo_auto_failed'", [self::USER_ID])[0]['c'];
        $this->assertSame(1, $count());

        $this->scheduler()->markReaudited($this->siteId);
        $this->assertNull($this->scheduler()->healthFor($this->siteId)['audit_error']);

        // سلسلة فشل جديدة بعد النجاح = إشعار جديد
        $this->scheduler()->markAuditFailed($this->siteId, self::USER_ID, 'boom 3');
        $this->assertSame(2, $count());
    }

    public function testFailedAuditBacksOffInsteadOfRetryingEveryHour(): void
    {
        $this->assertContains($this->siteId, $this->due($this->scheduler()->reauditDueSites(500)), 'never audited = due');

        $this->scheduler()->markAuditFailed($this->siteId, self::USER_ID, 'boom');
        $this->assertNotContains($this->siteId, $this->due($this->scheduler()->reauditDueSites(500)), 'just failed = wait');

        $this->db->exec("UPDATE websites SET seo_audit_last_error_at = DATE_SUB(NOW(), INTERVAL 7 HOUR) WHERE id = ?", [$this->siteId]);
        $this->assertContains($this->siteId, $this->due($this->scheduler()->reauditDueSites(500)), 'backoff elapsed = due again');
    }

    public function testSiteWithAReauditJobStillQueuedIsNotEnqueuedAgain(): void
    {
        $payload = json_encode(['website_id' => $this->siteId, 'user_id' => self::USER_ID]);
        $similar = json_encode(['website_id' => (int) ($this->siteId . '1'), 'user_id' => self::USER_ID]);
        $jobId = (int) $this->db->query("INSERT INTO jobs (queue, job_class, payload, status, attempts, available_at, created_at) VALUES ('default','AutoSeoReauditJob',?,'pending',0,NOW(),NOW())", [$payload]);
        $otherId = (int) $this->db->query("INSERT INTO jobs (queue, job_class, payload, status, attempts, available_at, created_at) VALUES ('default','AutoSeoReauditJob',?,'pending',0,NOW(),NOW())", [$similar]);
        try {
            $this->assertNotContains($this->siteId, $this->due($this->scheduler()->reauditDueSites(500)), 'pending job = not enqueued again');

            $this->db->exec("UPDATE jobs SET status = 'processing' WHERE id = ?", [$jobId]);
            $this->assertNotContains($this->siteId, $this->due($this->scheduler()->reauditDueSites(500)), 'running job = not enqueued again');

            $this->db->exec("UPDATE jobs SET status = 'failed' WHERE id = ?", [$jobId]);
            $this->assertContains($this->siteId, $this->due($this->scheduler()->reauditDueSites(500)), 'finished job and a different site id = due');
        } finally {
            $this->db->exec('DELETE FROM jobs WHERE id IN (?, ?)', [$jobId, $otherId]);
        }
    }

    public function testPartialFixFailureIsReportedWithCounts(): void
    {
        $this->scheduler()->markFixesFailed($this->siteId, self::USER_ID, 2, 3);
        $msg = $this->scheduler()->healthFor($this->siteId)['audit_error'];
        $this->assertStringContainsString('2', $msg);
        $this->assertStringContainsString('3', $msg);
    }

    public function testIndexNowRejectionIsNotSilent(): void
    {
        // main_url غير صالح = فشل فوري من غير أي طلب شبكة
        $site = ['id' => $this->siteId, 'user_id' => self::USER_ID, 'main_url' => 'not a url', 'indexnow_key' => 'abcdef1234567890'];
        $res = $this->scheduler()->reindexSite($site);
        $this->assertFalse($res['success']);

        $h = $this->scheduler()->healthFor($this->siteId);
        $this->assertNotNull($h['indexnow_error']);
        $this->assertMatchesRegularExpression('/\p{Arabic}/u', $h['indexnow_error']);
        $this->assertNotContains($this->siteId, $this->due($this->scheduler()->reindexDueSites(500)), 'indexnow backs off after failure');

        $this->scheduler()->recordReindexResult($site, ['success' => true]);
        $this->assertNull($this->scheduler()->healthFor($this->siteId)['indexnow_error']);
    }

    public function testCustomerMessagesNeverLeakTechnicalEnglish(): void
    {
        foreach (['audit' => ['', 'x', 'SSRF blocked', 'maintenance page', 'time budget exceeded'],
                  'indexnow' => ['', 'Customer key file is not verified live', 'No verified live indexable URLs', 'IndexNow request failed (403)', 'invalid main_url']] as $kind => $raws) {
            foreach ($raws as $raw) {
                $this->assertMatchesRegularExpression('/\p{Arabic}/u', SeoSchedulerService::customerMessage($kind, $raw), "$kind/$raw");
            }
        }
    }
}
