<?php

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../../app/Core/Database.php';
require_once __DIR__ . '/../../app/Services/Seo/SeoAbTestService.php';
require_once __DIR__ . '/../../app/Services/Seo/SeoContentService.php';
require_once __DIR__ . '/../../app/Services/Seo/SeoPerformanceService.php';
require_once __DIR__ . '/../../app/Services/SearchConsole/GoogleSearchConsoleAPI.php';

/** Runs the actual membership SQL against an isolated in-memory database. */
final class SeoAbRegressionDatabase extends Database
{
    public PDO $pdo;

    public function __construct()
    {
        $this->pdo = new PDO('sqlite::memory:');
        $this->pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $this->pdo->sqliteCreateFunction('UTC_TIMESTAMP', static fn (): string => '2026-10-20 12:00:00');
        $this->pdo->sqliteCreateFunction('NOW', static fn (): string => '2026-10-20 12:00:00');
        $this->pdo->exec("CREATE TABLE websites(id INTEGER PRIMARY KEY,user_id INTEGER);
            CREATE TABLE seo_ab_tests(id INTEGER PRIMARY KEY,website_id INTEGER,user_id INTEGER,status TEXT,winner_variant_id INTEGER,started_at TEXT,ended_at TEXT);
            CREATE TABLE seo_ab_variants(id INTEGER PRIMARY KEY,test_id INTEGER,value TEXT,is_control INTEGER,traffic_weight INTEGER,name TEXT,served_count INTEGER DEFAULT 0);
            CREATE TABLE seo_content_campaigns(id INTEGER PRIMARY KEY,user_id INTEGER,website_id INTEGER);
            CREATE TABLE seo_content_items(id INTEGER PRIMARY KEY,campaign_id INTEGER,article_id INTEGER,ab_test_id INTEGER,title TEXT,status TEXT,updated_at TEXT);
            CREATE TABLE ai_articles(id INTEGER PRIMARY KEY,user_id INTEGER,website_id INTEGER,title TEXT);
            INSERT INTO websites VALUES(10,1),(20,2);
            INSERT INTO seo_ab_tests VALUES(100,10,1,'running',NULL,'2026-10-01 12:00:00',NULL),(200,20,2,'running',NULL,'2026-10-01 12:00:00',NULL);
            INSERT INTO seo_ab_variants VALUES(1,100,'Own control',1,50,'Control',0),(2,100,'Own alternative',0,50,'Alternative',0),(3,200,'Other tenant secret',0,50,'Other',0);");
    }

    public function query(string $sql, array $params = [], int $fetchMode = PDO::FETCH_ASSOC)
    {
        $statement = $this->pdo->prepare($sql);
        $statement->execute($params);
        return str_starts_with(strtoupper(ltrim($sql)), 'SELECT') ? $statement->fetchAll($fetchMode) : $statement->rowCount();
    }

    public function exec(string $sql, array $params = []): bool
    {
        return $this->pdo->prepare($sql)->execute($params);
    }
}

final class SeoAbExperimentSafetyTest extends TestCase
{
    private function variants(): array
    {
        return [['id' => 1, 'name' => 'Control', 'is_control' => 1, 'served_count' => 10000],
            ['id' => 2, 'name' => 'Alternative', 'is_control' => 0, 'served_count' => 20000]];
    }

    private function servings(): array
    {
        $rows = [];
        for ($day = 1; $day <= 14; $day++) {
            $rows[] = ['page_url' => 'https://example.test/tour', 'variant_id' => $day <= 7 ? 1 : 2,
                'served_at' => sprintf('2026-10-%02d 18:00:00', $day)];
        }
        return $rows;
    }

    private function rows(int $controlClicks = 80, int $variantClicks = 150, int $controlImpressions = 1000, int $variantImpressions = 1000): array
    {
        return [['page' => 'https://example.test/tour', 'date' => '2026-10-04', 'clicks' => $controlClicks, 'impressions' => $controlImpressions, 'position' => 4],
            ['page' => 'https://example.test/tour', 'date' => '2026-10-11', 'clicks' => $variantClicks, 'impressions' => $variantImpressions, 'position' => 3]];
    }

    private function aggregate(array $rows, ?array $servings = null, ?array $variants = null): array
    {
        return SeoAbTestService::aggregateDatedMetrics($variants ?? $this->variants(), $servings ?? $this->servings(), $rows,
            ['started_at' => '2026-10-01 12:00:00', 'ended_at' => null], new DateTimeImmutable('2026-10-20 12:00:00 UTC'));
    }

    public function testWeeklyVariantsReceiveOnlyTheirOwnDatedPageTraffic(): void
    {
        $result = $this->aggregate($this->rows());
        $this->assertSame([80, 150], array_column($result['variants'], 'clicks'));
        $this->assertSame(2000, array_sum(array_column($result['variants'], 'impressions')), 'each page/day is counted once');
        $this->assertSame(2, $result['suggested_winner_variant_id']);
        $this->assertFalse($result['causality_proven']);
        $this->assertSame('America/Los_Angeles', $result['timezone']);
    }

    public function testSignificantlyLowerCtrNeverWins(): void
    {
        $result = $this->aggregate($this->rows(100, 10));
        $this->assertSame([10.0, 1.0], array_column($result['variants'], 'ctr'));
        $this->assertNull($result['suggested_winner_variant_id']);
    }

    public function testNoWinnerWithoutOneAdequatelyMeasuredControl(): void
    {
        $this->assertNull($this->aggregate($this->rows(1, 150, 10, 1000))['suggested_winner_variant_id']);
        $variants = $this->variants();
        $variants[0]['is_control'] = 0;
        $this->assertNull($this->aggregate($this->rows(), null, $variants)['suggested_winner_variant_id']);
        $variants[0]['is_control'] = $variants[1]['is_control'] = 1;
        $this->assertNull($this->aggregate($this->rows(), null, $variants)['suggested_winner_variant_id']);
        $this->assertNull($this->aggregate([$this->rows()[0]])['suggested_winner_variant_id'], 'a measured control alone is not a winning experiment');
    }

    public function testSparseExpectedCellsDoNotJustifyAWinner(): void
    {
        // Pearson/Yates can cross 3.841 here, but expected clicks are only four per arm.
        $this->assertNull($this->aggregate($this->rows(0, 8))['suggested_winner_variant_id']);
    }

    public function testTransitionsPreExperimentOtherHostsAndUndatedTotalsAreExcluded(): void
    {
        $rows = $this->rows();
        $rows[] = ['page' => 'https://example.test/tour', 'date' => '2026-09-30', 'clicks' => 999, 'impressions' => 999];
        $rows[] = ['page' => 'https://example.test/tour', 'date' => '2026-10-08', 'clicks' => 999, 'impressions' => 999];
        $rows[] = ['page' => 'https://other.example/tour', 'date' => '2026-10-04', 'clicks' => 999, 'impressions' => 999];
        $rows[] = ['page' => 'https://example.test/tour', 'clicks' => 999, 'impressions' => 999];
        $rows[] = $rows[0];
        $result = $this->aggregate($rows);
        $this->assertSame([80, 150], array_column($result['variants'], 'clicks'));
        $this->assertSame(5, $result['excluded_page_days']);

        $servings = $this->servings();
        $servings[] = ['page_url' => 'https://example.test/tour', 'variant_id' => 2, 'served_at' => '2026-10-04 22:00:00'];
        $mixed = $this->aggregate($this->rows(), $servings);
        $this->assertSame(0, $mixed['variants'][0]['impressions'], 'mixed provider day is never credited to both variants');
        unset($servings[2]);
        $this->assertSame(0, $this->aggregate($this->rows(), $servings)['variants'][0]['impressions'], 'gaps restart the stable-day requirement');
    }

    public function testRangeUsesPacificDatesAndStopsAtCompletion(): void
    {
        $range = SeoAbTestService::measurementRange(['started_at' => '2026-10-01 02:00:00', 'ended_at' => '2026-10-09 02:00:00'], new DateTimeImmutable('2026-10-20 12:00:00 UTC'));
        $this->assertSame('2026-09-30', $range['start']);
        $this->assertSame('2026-10-07', $range['end']);
        $this->assertSame('2026-10-08 07:00:00', $range['utc_end']);
        $this->assertNull(SeoAbTestService::measurementRange(['started_at' => null]));
    }

    private function database(): SeoAbRegressionDatabase
    {
        if (!in_array('sqlite', PDO::getAvailableDrivers(), true)) $this->markTestSkipped('PDO SQLite is required for the isolated SQL regression');
        return new SeoAbRegressionDatabase();
    }

    public function testCompletionRejectsForeignVariantsWrongOwnersAndFinishedTests(): void
    {
        $db = $this->database();
        $service = new SeoAbTestService($db);
        $this->assertFalse($service->completeTest(100, 3, 1)['success']);
        $this->assertFalse($service->completeTest(100, 2, 2)['success']);
        $this->assertNull($db->pdo->query('SELECT winner_variant_id FROM seo_ab_tests WHERE id=100')->fetchColumn());
        $this->assertTrue($service->completeTest(100, 2, 1)['success']);
        $this->assertFalse($service->completeTest(100, 1, 1)['success']);
        $this->assertSame('2', (string) $db->pdo->query('SELECT winner_variant_id FROM seo_ab_tests WHERE id=100')->fetchColumn());
    }

    public function testContentConsumerRejectsHistoricCrossTestWinnerBeforeWriting(): void
    {
        $db = $this->database();
        $db->pdo->exec("UPDATE seo_ab_tests SET status='completed',winner_variant_id=3 WHERE id=100;
            INSERT INTO seo_content_campaigns VALUES(10,1,10);
            INSERT INTO ai_articles VALUES(10,1,10,'Original');
            INSERT INTO seo_content_items VALUES(10,10,10,100,'Original','testing',NULL);");
        $result = (new SeoContentService($db))->applyWinningTitleToItem(10);
        $this->assertFalse($result['success']);
        $this->assertSame('Original', $db->pdo->query('SELECT title FROM ai_articles WHERE id=10')->fetchColumn());
        $this->assertSame('Original', $db->pdo->query('SELECT title FROM seo_content_items WHERE id=10')->fetchColumn());
        $db->pdo->exec('UPDATE seo_content_items SET ab_test_id=200 WHERE id=10');
        $this->assertFalse((new SeoContentService($db))->applyWinningTitleToItem(10)['success'], 'foreign test cannot be consumed either');
    }

    public function testProviderRequestUsesTheExperimentRangeAndDailyDimensions(): void
    {
        $request = null;
        $api = new GoogleSearchConsoleAPI('offline-token', static function (array $r) use (&$request): array {
            $request = json_decode($r['body'], true);
            return ['http_code' => 200, 'body' => json_encode(['rows' => [['keys' => ['https://example.test/tour', '2026-10-04'], 'clicks' => 80, 'impressions' => 1000, 'position' => 4]]])];
        });
        $result = (new SeoPerformanceService($this->database()))->experimentPageMetrics(10, 'sc-domain:example.test', 'offline-token', '2026-10-01', '2026-10-14', $api);
        $this->assertTrue($result['success']);
        $this->assertSame(['page', 'date'], $request['dimensions']);
        $this->assertSame('2026-10-01', $request['startDate']);
        $this->assertSame('2026-10-14', $request['endDate']);
        $this->assertSame('2026-10-04', $result['rows'][0]['date']);
    }

    public function testTruncatedProviderDataCannotProduceAResult(): void
    {
        $api = new GoogleSearchConsoleAPI('offline-token', static fn (array $r): array => ['http_code' => 200,
            'body' => json_encode(['rows' => array_fill(0, 25000, ['keys' => ['https://example.test/tour', '2026-10-04'], 'clicks' => 1, 'impressions' => 10])])]);
        $result = (new SeoPerformanceService($this->database()))->experimentPageMetrics(10, 'sc-domain:example.test', 'offline-token', '2026-10-01', '2026-10-14', $api);
        $this->assertFalse($result['success']);
        $this->assertArrayNotHasKey('rows', $result);
    }
}
