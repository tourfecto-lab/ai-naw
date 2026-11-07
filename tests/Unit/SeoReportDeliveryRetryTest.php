<?php

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../../app/Services/Seo/SeoScheduledReportService.php';

/** Executes actual report delivery orchestration without SMTP or a database server. */
final class SeoReportDeliveryRetryTest extends TestCase
{
    private ?ReflectionProperty $singleton = null;
    private $originalDatabase;

    protected function tearDown(): void
    {
        if ($this->singleton) $this->singleton->setValue(null, $this->originalDatabase);
    }

    private function service(object $mailer, bool $failScheduleUpdate = false): array
    {
        $state = (object)['claimed'=>false, 'sentAt'=>null];
        $pdo = $this->getMockBuilder(PDO::class)->disableOriginalConstructor()->onlyMethods(['prepare'])->getMock();
        $pdo->method('prepare')->willReturnCallback(function (string $sql) use ($state): PDOStatement {
            $rows = 0;
            $statement = $this->getMockBuilder(PDOStatement::class)->disableOriginalConstructor()->onlyMethods(['execute', 'rowCount', 'fetchColumn'])->getMock();
            $statement->method('execute')->willReturnCallback(static function () use ($sql, $state, &$rows): bool {
                if (str_contains($sql, 'INSERT IGNORE')) {
                    $rows = $state->claimed ? 0 : 1;
                    $state->claimed = true;
                }
                return true;
            });
            $statement->method('rowCount')->willReturnCallback(static function () use (&$rows): int { return $rows; });
            $statement->method('fetchColumn')->willReturn(1); // locks are held for each complete attempt
            return $statement;
        });
        $db = $this->getMockBuilder(Database::class)->disableOriginalConstructor()->onlyMethods(['query', 'exec', 'getConnection'])->getMock();
        $db->method('getConnection')->willReturn($pdo);
        $db->method('query')->willReturnCallback(static function (string $sql) use ($state): array {
            if (str_contains($sql, 'FROM seo_report_schedules s')) {
                return $state->sentAt === null ? [['id'=>1, 'website_id'=>1, 'user_id'=>1, 'frequency'=>'monthly', 'weekday'=>null, 'hour'=>0, 'recipient_email'=>'owner@example.test', 'last_sent_at'=>null, 'main_url'=>'https://example.test']] : [];
            }
            if (str_contains($sql, 'SELECT last_sent_at')) return [['last_sent_at'=>$state->sentAt]];
            throw new RuntimeException('Unexpected database read');
        });
        $db->method('exec')->willReturnCallback(static function (string $sql) use ($state, $failScheduleUpdate): bool {
            if (str_contains($sql, 'DELETE FROM seo_phase5_claims')) { $state->claimed = false; return true; }
            if (str_contains($sql, 'UPDATE seo_report_schedules')) {
                if ($failScheduleUpdate) throw new RuntimeException('Database temporarily unavailable');
                $state->sentAt = gmdate('Y-m-d H:i:s');
                return true;
            }
            throw new RuntimeException('Unexpected database write');
        });
        $this->singleton = new ReflectionProperty(Database::class, 'instance');
        $this->singleton->setAccessible(true);
        $this->originalDatabase = $this->singleton->getValue();
        $this->singleton->setValue(null, $db);
        return [new SeoOfflineMonthlyReportService($db, $mailer), $state];
    }

    public function testDefiniteDeliveryFailureCanRetryAndSuccessfulMonthCannotRepeat(): void
    {
        $mailer = new SeoRetryMailer();
        [$service, $state] = $this->service($mailer);
        $first = $service->sendDue();
        $this->assertSame(0, $first['sent']);
        $this->assertFalse($state->claimed);
        $second = $service->sendDue();
        $this->assertSame(1, $second['sent']);
        $this->assertTrue($state->claimed);
        $this->assertSame(2, $mailer->calls);
        $this->assertSame(0, $service->sendDue()['attempted']);
    }

    public function testDeliveryExceptionDoesNotConsumeTheWholeMonth(): void
    {
        $mailer = new SeoRetryMailer(true);
        [$service, $state] = $this->service($mailer);
        $this->assertSame(0, $service->sendDue()['sent']);
        $this->assertFalse($state->claimed);
        $this->assertSame(1, $service->sendDue()['sent']);
        $this->assertSame(2, $mailer->calls);
    }

    public function testAcceptedDeliveryIsNotReplayedIfScheduleUpdateFails(): void
    {
        $mailer = new SeoRetryMailer(false, true);
        [$service, $state] = $this->service($mailer, true);
        $service->sendDue();
        $this->assertTrue($state->claimed);
        $this->assertNull($state->sentAt);
        $service->sendDue();
        $this->assertSame(1, $mailer->calls);
    }
}

final class SeoOfflineMonthlyReportService extends SeoScheduledReportService
{
    protected function buildMonthlyReportHtml(array $schedule): string { return '<html>Offline monthly report</html>'; }
}

final class SeoRetryMailer
{
    public int $calls = 0;
    public function __construct(private bool $throwFirst = false, private bool $alwaysSucceed = false) {}
    public function isConfigured(): bool { return true; }
    public function send(...$args): array
    {
        $this->calls++;
        if ($this->throwFirst && $this->calls === 1) throw new RuntimeException('Temporary SMTP outage');
        return ['success'=>$this->alwaysSucceed || $this->calls > 1, 'error'=>'Temporary SMTP outage'];
    }
}
