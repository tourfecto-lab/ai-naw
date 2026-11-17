<?php

use PHPUnit\Framework\TestCase;

/** Cron re-runs must be silent (no Query Error), deadlocks are retried, Gemini blocks never cost the customer. */
final class ReliabilityRerunTest extends TestCase
{
    private function errorLines(): int
    {
        return substr_count(Logger::getLog(2000), 'Query Error');
    }

    private function claim(object $svc, int $uid, string $period): bool
    {
        $m = new ReflectionMethod($svc, 'claim');
        $m->setAccessible(true);
        return (bool) $m->invoke($svc, $uid, $period);
    }

    public function testCompetitorDigestClaimIsIdempotentAndSilent(): void
    {
        $db = Database::getInstance();
        $uid = 98100001;
        $db->query('DELETE FROM competitor_digest_log WHERE user_id = ?', [$uid]);
        $svc = new CompetitorDigestService();
        $before = $this->errorLines();
        $this->assertTrue($this->claim($svc, $uid, '2026-W47'));
        $this->assertFalse($this->claim($svc, $uid, '2026-W47'), 'second run for the same week is skipped');
        $this->assertFalse($this->claim($svc, $uid, '2026-W47'));
        $this->assertSame($before, $this->errorLines(), 'no Query Error on re-run');
        $this->assertSame(1, (int) $db->query('SELECT attempts FROM competitor_digest_log WHERE user_id = ?', [$uid])[0]['attempts']);

        // a crashed "sending" row older than an hour can be retried
        $db->query('UPDATE competitor_digest_log SET updated_at = (NOW() - INTERVAL 2 HOUR) WHERE user_id = ?', [$uid]);
        $this->assertTrue($this->claim($svc, $uid, '2026-W47'));
        $this->assertFalse($this->claim($svc, $uid, '2026-W47'));
        $this->assertSame($before, $this->errorLines());
        $db->query('DELETE FROM competitor_digest_log WHERE user_id = ?', [$uid]);
    }

    public function testMonthlyReportClaimIsIdempotentAndSilent(): void
    {
        $db = Database::getInstance();
        $uid = 98100002;
        $db->query('DELETE FROM monthly_report_log WHERE user_id = ?', [$uid]);
        $svc = new MonthlyReportService();
        $before = $this->errorLines();
        $this->assertTrue($this->claim($svc, $uid, '2026-10'));
        $this->assertFalse($this->claim($svc, $uid, '2026-10'));
        $this->assertSame($before, $this->errorLines());
        $db->query('DELETE FROM monthly_report_log WHERE user_id = ?', [$uid]);
    }

    // ---------------------------------------------------------------- deadlock retry

    private function fakeDb(callable $onExecute): Database
    {
        $pdo = (new ReflectionClass(ReliabilityFakePdo::class))->newInstanceWithoutConstructor();
        $pdo->onExecute = $onExecute;
        $db = (new ReflectionClass(Database::class))->newInstanceWithoutConstructor();
        $p = new ReflectionProperty(Database::class, 'connection');
        $p->setAccessible(true);
        $p->setValue($db, $pdo);
        return $db;
    }

    private static function deadlock(): PDOException
    {
        $e = new PDOException('SQLSTATE[40001]: Serialization failure: 1213 Deadlock found when trying to get lock');
        $e->errorInfo = ['40001', 1213, 'Deadlock found'];
        return $e;
    }

    public function testDatabaseRetriesDeadlockOnceThenSucceeds(): void
    {
        $calls = 0;
        $db = $this->fakeDb(function () use (&$calls) {
            if (++$calls === 1) {
                throw self::deadlock();
            }
            return 3;
        });
        $this->assertSame(3, $db->query('UPDATE jobs SET status = 1 WHERE id = 1'));
        $this->assertSame(2, $calls);
    }

    public function testDatabaseGivesUpAfterThreeTries(): void
    {
        $calls = 0;
        $db = $this->fakeDb(function () use (&$calls) {
            $calls++;
            throw self::deadlock();
        });
        try {
            $db->query('UPDATE jobs SET status = 1 WHERE id = 1');
            $this->fail('should throw');
        } catch (Exception $e) {
            $this->assertSame(3, $calls);
        }
    }

    public function testQueueRecoveryIsBatchedAndSurvivesDeadlock(): void
    {
        $recoverCalls = 0;
        $sqls = [];
        $db = $this->fakeDb(function (string $sql) use (&$recoverCalls, &$sqls) {
            if (stripos($sql, 'INFORMATION_SCHEMA') !== false) {
                return [[1]];
            }
            if (stripos($sql, "status = 'processing' AND reserved_at") !== false) {
                $sqls[] = $sql;
                if (++$recoverCalls === 1) {
                    throw self::deadlock();
                }
                return 0;
            }
            return [];
        });
        $r = (new QueueManager($db))->processDue(5);
        $this->assertSame(['processed' => 0, 'failed' => 0, 'total' => 0], $r, 'cron run does not fail on a retried deadlock');
        $this->assertSame(2, $recoverCalls);
        $this->assertStringContainsString('ORDER BY id LIMIT', $sqls[0]);
    }

    public function testQueueRecoveryFailureNeverKillsTheRun(): void
    {
        $db = $this->fakeDb(function (string $sql) {
            if (stripos($sql, 'INFORMATION_SCHEMA') !== false) {
                return [[1]];
            }
            if (stripos($sql, "status = 'processing' AND reserved_at") !== false) {
                throw self::deadlock();
            }
            return [];
        });
        $r = (new QueueManager($db))->processDue(5);
        $this->assertSame(0, $r['failed']);
        $this->assertArrayNotHasKey('error', $r);
    }

    // ---------------------------------------------------------------- Gemini NO_IMAGE

    private function gemini(array $answers, array &$prompts): GeminiClient
    {
        $c = (new ReflectionClass(ReliabilityFakeGemini::class))->newInstanceWithoutConstructor();
        $c->answers = $answers;
        $c->prompts = &$prompts;
        return $c;
    }

    public function testNoImageRetriesOnceWithSimplifiedPromptThenFailsGracefully(): void
    {
        $noImage = ['success' => false, 'http' => 200, 'status' => 'NO_IMAGE', 'error' => 'No image in Gemini response (NO_IMAGE)'];
        $prompts = [];
        $usage = fn () => (int) Database::getInstance()->query('SELECT COUNT(*) c FROM api_usage_logs')[0]['c'];
        $before = $usage();
        $c = $this->gemini([$noImage, $noImage, $noImage], $prompts);
        $r = $c->generateImage('A sexy dramatic hyper-realistic hotel pool at sunset', '1:1', ['model' => 'm', 'task' => 'x']);
        $this->assertFalse($r['success']);
        $this->assertCount(2, $prompts, 'exactly one retry');
        $this->assertStringNotContainsStringIgnoringCase('sexy', $prompts[1]);
        $this->assertStringContainsString('hotel pool', $prompts[1]);
        $this->assertNotEmpty($r['customer_message']);
        $this->assertStringContainsString('الوصف', $r['customer_message']);
        $this->assertSame($before, $usage(), 'a failed image is never billed');
    }

    public function testSimplifiedRetryCanSucceed(): void
    {
        $noImage = ['success' => false, 'http' => 200, 'status' => 'IMAGE_SAFETY', 'error' => 'blocked'];
        $ok = ['success' => true, 'http' => 200, 'status' => '', 'error' => '', 'image_base64' => 'AAAA', 'mime_type' => 'image/png', 'tokens' => 1];
        $prompts = [];
        $r = $this->gemini([$noImage, $ok], $prompts)->generateImage('dramatic beach hotel', '1:1', ['model' => 'm']);
        $this->assertTrue($r['success']);
        $this->assertCount(2, $prompts);
    }

    public function testRealErrorsAreNotRetriedAsBlocks(): void
    {
        $quota = ['success' => false, 'http' => 429, 'status' => 'RESOURCE_EXHAUSTED', 'error' => 'quota'];
        $prompts = [];
        $r = $this->gemini([$quota], $prompts)->generateImage('hotel', '1:1', ['model' => 'm']);
        $this->assertFalse($r['success']);
        $this->assertCount(1, $prompts);
        $this->assertArrayNotHasKey('customer_message', $r);
    }
}

class ReliabilityFakeStmt extends PDOStatement
{
    public $sql = '';
    public $cb;
    private $res = [];

    public function bindValue($param, $value, $type = PDO::PARAM_STR): bool
    {
        return true;
    }

    public function execute(?array $params = null): bool
    {
        $this->res = ($this->cb)($this->sql);
        return true;
    }

    public function fetchAll($mode = PDO::FETCH_DEFAULT, ...$args): array
    {
        return is_array($this->res) ? $this->res : [];
    }

    public function rowCount(): int
    {
        return is_int($this->res) ? $this->res : 0;
    }
}

class ReliabilityFakePdo extends PDO
{
    public $onExecute;

    #[\ReturnTypeWillChange]
    public function prepare($query, $options = [])
    {
        $s = new ReliabilityFakeStmt();
        $s->sql = $query;
        $s->cb = $this->onExecute;
        return $s;
    }

    #[\ReturnTypeWillChange]
    public function lastInsertId($name = null)
    {
        return '0';
    }
}

class ReliabilityFakeGemini extends GeminiClient
{
    public $answers = [];
    public $prompts = [];

    protected function imageRequest(string $model, array $payload): array
    {
        $this->prompts[] = $payload['contents'][0]['parts'][0]['text'];
        return array_shift($this->answers);
    }
}
