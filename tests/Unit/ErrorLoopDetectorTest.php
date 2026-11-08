<?php

use PHPUnit\Framework\TestCase;

final class ErrorLoopDetectorTest extends TestCase
{
    private string $dir;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/tf_errloop_' . bin2hex(random_bytes(4));
        mkdir($this->dir, 0777, true);
    }

    protected function tearDown(): void
    {
        foreach (glob($this->dir . '/*') ?: [] as $f) {
            @unlink($f);
        }
        @rmdir($this->dir);
    }

    private function writeLog(int $n, int $ageSeconds, string $msg = 'Query Error {"message":"SQLSTATE[23000]: Duplicate entry \'12\' for key \'uniq_review\' in INSERT INTO reviews"}'): void
    {
        $lines = '';
        for ($i = 0; $i < $n; $i++) {
            $lines .= '[' . date('Y-m-d H:i:s', time() - $ageSeconds - $i % 30) . '] [error] ' . $msg . "\n";
        }
        file_put_contents($this->dir . '/app.log', $lines, FILE_APPEND);
    }

    public function testNinetySixIdenticalErrorsBecomeOneAlertNamingErrorAndArea(): void
    {
        $this->writeLog(96, 60);
        $det = new ErrorLoopDetector(new ErrorLogService($this->dir), 50);
        $alerts = $det->alerts();
        $this->assertCount(1, $alerts);
        $key = array_key_first($alerts);
        $this->assertStringStartsWith('autopilot.errorloop.', $key);
        $a = $alerts[$key];
        $this->assertStringContainsString('96', $a['title']);
        $this->assertStringContainsString('Duplicate entry', $a['title']);
        $this->assertStringContainsString('المكان: جدول reviews', $a['body']);
        // نفس المفتاح في كل مرة = تنبيه واحد مفتوح بس (dedup)
        $this->assertSame([$key], array_keys($det->alerts()));
    }

    public function testBelowThresholdIsNotALoop(): void
    {
        $this->writeLog(40, 60);
        $this->assertSame([], (new ErrorLoopDetector(new ErrorLogService($this->dir), 50))->alerts());
    }

    public function testLoopThatStoppedClearsItself(): void
    {
        $this->writeLog(120, 40 * 60); // آخر ظهور من 40 دقيقة
        $this->assertSame([], (new ErrorLoopDetector(new ErrorLogService($this->dir), 50))->loops());
    }

    public function testDifferentErrorsAreNotMergedIntoOneLoop(): void
    {
        $this->writeLog(30, 60, 'Thing A failed for user 1');
        $this->writeLog(30, 60, 'Completely different problem in module');
        $this->assertSame([], (new ErrorLoopDetector(new ErrorLogService($this->dir), 50))->loops());
    }

    public function testAreaExtraction(): void
    {
        $this->assertSame('Foo.php:42', ErrorLoopDetector::area(['sample' => 'Boom in /var/www/app/Services/Foo.php on line 42']));
        $this->assertSame('ReviewSyncService', ErrorLoopDetector::area(['sample' => 'ReviewSyncService failed']));
        $this->assertSame('X.php:9', ErrorLoopDetector::area(['sample_context' => '{"file":"/a/b/X.php","line":9}']));
        $this->assertSame('غير محدد', ErrorLoopDetector::area(['sample' => 'something odd']));
    }

    public function testDetectIsPure(): void
    {
        $now = 1800000000;
        $g = [['key' => 'k1', 'level' => 'error', 'count' => 51, 'message' => 'm', 'sample' => 's', 'first_seen' => 'x', 'last_seen' => gmdate('Y-m-d H:i:s', $now - 60)],
            ['key' => 'k2', 'level' => 'warning', 'count' => 500, 'message' => 'w', 'last_seen' => gmdate('Y-m-d H:i:s', $now)]];
        $out = ErrorLoopDetector::detect($g, 50, 15, $now);
        $this->assertSame(['k1'], array_column($out, 'key'));
    }
}
