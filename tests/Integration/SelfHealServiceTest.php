<?php

use PHPUnit\Framework\TestCase;

final class SelfHealServiceTest extends TestCase
{
    private Database $db;
    private string $cronDir;

    protected function setUp(): void
    {
        $this->db = Database::getInstance();
        $this->db->query('DELETE FROM jobs');
        $this->db->query("DELETE FROM system_settings WHERE setting_key IN ('autopilot_journal','autopilot_heal_counts')");
        $this->cronDir = sys_get_temp_dir() . '/tf_cron_' . bin2hex(random_bytes(4));
        mkdir($this->cronDir . '/locks', 0777, true);
    }

    protected function tearDown(): void
    {
        $this->db->query('DELETE FROM jobs');
        foreach (array_merge(glob($this->cronDir . '/locks/*') ?: [], glob($this->cronDir . '/*') ?: []) as $f) {
            @unlink($f);
        }
        @rmdir($this->cronDir . '/locks');
        @rmdir($this->cronDir);
    }

    private function failedJob(string $class, string $error, int $failedMinutesAgo = 20, int $attempts = 3): int
    {
        return (int) $this->db->query(
            "INSERT INTO jobs (queue, job_class, payload, status, attempts, last_error, available_at, created_at) VALUES ('default', ?, '{}', 'failed', ?, ?, DATE_SUB(NOW(), INTERVAL ? MINUTE), NOW())",
            [$class, $attempts, $error, $failedMinutesAgo]
        );
    }

    private function row(int $id): array
    {
        return $this->db->query('SELECT * FROM jobs WHERE id = ?', [$id])[0];
    }

    private function svc(): SelfHealService
    {
        return new SelfHealService($this->db, null, $this->cronDir);
    }

    public function testTransientFailureOfSafeJobIsRetriedAfterBackoffWithOnlyOneAttemptLeft(): void
    {
        $id = $this->failedJob('RebuildSitemapJob', 'cURL error: Connection timed out');
        $r = $this->svc()->healQueue();
        $this->assertSame(1, $r['retried']);
        $row = $this->row($id);
        $this->assertSame('pending', $row['status']);
        $this->assertSame(2, (int) $row['attempts']); // محاولة واحدة بس قبل ما ترجع failed
    }

    public function testBackoffIsRespected(): void
    {
        $id = $this->failedJob('RebuildSitemapJob', 'Connection timed out', 2);
        $this->assertSame(0, $this->svc()->healQueue()['retried']);
        $this->assertSame('failed', $this->row($id)['status']);
    }

    public function testJobsThatCouldSendMessagesOrTouchMoneyAreParkedNeverRetried(): void
    {
        $ids = [];
        foreach (['SendWhatsAppJob', 'ChargeSubscriptionJob', 'PublishSocialPostJob', 'RefundBookingJob', 'AdCampaignSpendJob'] as $cls) {
            $ids[$cls] = $this->failedJob($cls, 'Connection timed out');
        }
        $r = $this->svc()->healQueue();
        $this->assertSame(0, $r['retried']);
        $this->assertSame(5, $r['parked']);
        foreach ($ids as $id) {
            $row = $this->row($id);
            $this->assertSame('failed', $row['status']);
            $this->assertStringStartsWith('[parked] ', $row['last_error']);
        }
        $this->assertSame(5, $this->svc()->parkedCount());
    }

    public function testPermanentErrorIsParkedWithReason(): void
    {
        $id = $this->failedJob('RebuildSitemapJob', 'Call to undefined method Foo::bar()');
        $this->svc()->healQueue();
        $row = $this->row($id);
        $this->assertSame('failed', $row['status']);
        $this->assertStringContainsString('محتاج مبرمج', $row['last_error']);
    }

    public function testParkedAfterTwoHealRounds(): void
    {
        $id = $this->failedJob('RebuildSitemapJob', 'Connection timed out');
        $this->svc()->healQueue();                       // جولة 1
        $this->db->query("UPDATE jobs SET status='failed', attempts=3, available_at = DATE_SUB(NOW(), INTERVAL 90 MINUTE) WHERE id = ?", [$id]);
        $this->svc()->healQueue();                       // جولة 2
        $this->assertSame('pending', $this->row($id)['status']);
        $this->db->query("UPDATE jobs SET status='failed', attempts=3, available_at = DATE_SUB(NOW(), INTERVAL 90 MINUTE) WHERE id = ?", [$id]);
        $r = $this->svc()->healQueue();                  // خلاص: ركن
        $this->assertSame(0, $r['retried']);
        $this->assertSame(1, $r['parked']);
        $this->assertStringContainsString('2 إعادة', $this->row($id)['last_error']);
        // ومايتعادش تاني
        $this->assertSame(['retried' => 0, 'parked' => 0, 'released' => 0], $this->svc()->healQueue());
    }

    public function testStaleProcessingSafeJobGoesBackUnsafeIsParked(): void
    {
        $mk = fn (string $cls) => (int) $this->db->query("INSERT INTO jobs (queue, job_class, payload, status, attempts, reserved_at, available_at, created_at) VALUES ('default', ?, '{}', 'processing', 1, DATE_SUB(NOW(), INTERVAL 2 HOUR), NOW(), NOW())", [$cls]);
        $safe = $mk('RebuildSitemapJob');
        $unsafe = $mk('SendEmailJob');
        $fresh = (int) $this->db->query("INSERT INTO jobs (queue, job_class, payload, status, attempts, reserved_at, available_at, created_at) VALUES ('default', 'RebuildSitemapJob', '{}', 'processing', 1, NOW(), NOW(), NOW())");
        $r = $this->svc()->healQueue();
        $this->assertSame(1, $r['released']);
        $this->assertSame('pending', $this->row($safe)['status']);
        $this->assertSame('failed', $this->row($unsafe)['status']);
        $this->assertStringStartsWith('[parked] ', $this->row($unsafe)['last_error']);
        $this->assertSame('processing', $this->row($fresh)['status']);
    }

    public function testActionsAreWrittenToTheJournal(): void
    {
        $this->failedJob('RebuildSitemapJob', 'Connection timed out');
        $this->failedJob('SendEmailJob', 'x');
        $this->svc()->healQueue();
        $kinds = array_column((new AutopilotJournal())->recent(1), 'kind');
        $this->assertContains('queue_retry', $kinds);
        $this->assertContains('queue_park', $kinds);
    }

    public function testStaleCronRunningFlagIsClearedButHeldLockIsRespected(): void
    {
        $old = date('Y-m-d H:i:s', time() - 3600);
        file_put_contents($this->cronDir . '/state.json', json_encode([
            'dead_job' => ['running' => true, 'pid' => 1, 'last_start' => $old, 'last_exit' => 0],
            'live_job' => ['running' => true, 'pid' => 2, 'last_start' => $old],
            'fresh_job' => ['running' => true, 'pid' => 3, 'last_start' => date('Y-m-d H:i:s')],
        ]));
        touch($this->cronDir . '/locks/dead_job.lock');
        $held = fopen($this->cronDir . '/locks/live_job.lock', 'c');
        $this->assertTrue(flock($held, LOCK_EX | LOCK_NB));
        $n = $this->svc()->healCronState();
        flock($held, LOCK_UN);
        fclose($held);
        $this->assertSame(1, $n);
        $state = json_decode(file_get_contents($this->cronDir . '/state.json'), true);
        $this->assertFalse($state['dead_job']['running']);
        $this->assertTrue($state['live_job']['running']);
        $this->assertTrue($state['fresh_job']['running']);
    }

    public function testSafetyClassifier(): void
    {
        $this->assertTrue(SelfHealService::isSafeClass('RebuildSitemapJob'));
        foreach (['SendWhatsAppJob', 'ProcessRefundJob', 'BillingRenewalJob', 'ReplyToReviewJob', 'CampaignJob'] as $c) {
            $this->assertFalse(SelfHealService::isSafeClass($c), $c);
        }
    }
}
