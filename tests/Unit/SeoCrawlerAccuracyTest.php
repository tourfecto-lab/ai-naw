<?php

use PHPUnit\Framework\TestCase;

if (!defined('APP_DEBUG')) define('APP_DEBUG', false);

require_once __DIR__ . '/../../app/Core/Database.php';
require_once __DIR__ . '/../../app/Services/Seo/SeoCrawlerService.php';

/** In-memory SQLite with the two tables the Website Optimizer crawl reads and writes. */
final class SeoCrawlerAccuracySqliteDb extends Database
{
    public PDO $testPdo;
    public bool $failInsert = false;

    public function __construct(string $mainUrl)
    {
        $this->testPdo = new PDO('sqlite::memory:');
        $this->testPdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $this->testPdo->exec('CREATE TABLE websites(id INTEGER PRIMARY KEY,user_id INTEGER,main_url TEXT)');
        $this->testPdo->exec('CREATE TABLE seo_crawl_pages(id INTEGER PRIMARY KEY AUTOINCREMENT,website_id INTEGER,user_id INTEGER,crawl_id TEXT,url TEXT,status_code INTEGER,depth INTEGER,title TEXT,title_length INTEGER,has_meta_description INTEGER,h1_count INTEGER,h1_text TEXT,word_count INTEGER,http_time_ms INTEGER,fetch_error TEXT,checked_at TEXT)');
        $this->testPdo->prepare('INSERT INTO websites VALUES(1,5,?)')->execute([$mainUrl]);
    }

    public function query(string $sql, array $params = [], int $fetchMode = PDO::FETCH_ASSOC)
    {
        if ($this->failInsert && str_starts_with(ltrim($sql), 'INSERT')) {
            throw new RuntimeException('disk full');
        }
        $stmt = $this->testPdo->prepare($sql);
        $stmt->execute($params);
        return str_starts_with(ltrim($sql), 'SELECT') ? $stmt->fetchAll($fetchMode) : $stmt->rowCount();
    }

    public function exec(string $sql, array $params = []): bool
    {
        $this->query($sql, $params);
        return true;
    }

    public function transaction(callable $callback)
    {
        $this->testPdo->beginTransaction();
        try {
            $out = $callback($this);
            $this->testPdo->commit();
            return $out;
        } catch (Throwable $e) {
            $this->testPdo->rollBack();
            throw $e;
        }
    }
}

final class SeoCrawlerAccuracyTest extends TestCase
{
    protected function setUp(): void
    {
        if (!in_array('sqlite', PDO::getAvailableDrivers(), true)) {
            $this->markTestSkipped('SQLite is required for isolated crawler tests.');
        }
    }

    private static function page(string $body, int $code = 200, ?string $finalUrl = null): array
    {
        return ['body' => $body, 'code' => $code, 'error' => null, 'time' => 0.01, 'url' => $finalUrl];
    }

    public function testSiteRegisteredWithoutWwwStillCrawlsItsAbsoluteWwwLinks(): void
    {
        $db = new SeoCrawlerAccuracySqliteDb('https://nile-tours.example');
        $requested = [];
        $crawler = new SeoCrawlerService(static function (string $url) use (&$requested): array {
            $requested[] = $url;
            return match ($url) {
                'https://nile-tours.example/' => self::page('<html><head><title>Home</title><meta content="Nile trips" name="description"></head><body><h1>Home</h1>'
                    . '<a href="https://www.nile-tours.example/tours/">Tours</a><a href="https://www.nile-tours.example/tours">Same</a>'
                    . '<a href="http://nile-tours.example/tour.php?id=7&utm_source=fb">Trip 7</a><a href="/tour.php?id=8">Trip 8</a>'
                    . '<a href="/search?q=luxor&date=2026-12-01">Search</a><a href="https://other.example/">Out</a></body></html>', 200, 'https://www.nile-tours.example/'),
                default => str_starts_with($url, 'https://nile-tours.example/robots.txt') || str_starts_with($url, 'https://www.')
                    || str_contains($url, 'tour.php')
                    ? ($url === 'https://nile-tours.example/robots.txt' ? ['body' => null, 'code' => 404, 'error' => null, 'time' => 0]
                        : self::page('<html><head><title>' . $url . '</title><meta name="description" content="x"></head><body><h1>T</h1></body></html>'))
                    : ['body' => null, 'code' => 0, 'error' => 'unexpected ' . $url, 'time' => 0],
            };
        });

        $r = $crawler->crawl($db, 1, 5, ['max_urls' => 10, 'max_depth' => 1]);

        $urls = array_column($r['pages'], 'url');
        $this->assertSame([
            'https://nile-tours.example/',
            'https://www.nile-tours.example/tours/',
            'http://nile-tours.example/tour.php?id=7',
            'https://www.nile-tours.example/tour.php?id=8',
        ], $urls, 'www links are the same site; trailing-slash twin merged; tracking stripped; ids kept; search and external skipped');
        $this->assertSame(0, $r['summary']['pages_missing_meta_description'], 'content-before-name description is detected');
        $this->assertSame(4, $r['summary']['pages_ok']);
    }

    public function testRobotsDisallowedPagesAreNotFetched(): void
    {
        $db = new SeoCrawlerAccuracySqliteDb('https://robots-site.example');
        $requested = [];
        $crawler = new SeoCrawlerService(static function (string $url) use (&$requested): array {
            $requested[] = $url;
            if ($url === 'https://robots-site.example/robots.txt') {
                return self::page("User-agent: *\nDisallow: /cart\nDisallow: /private/\n");
            }
            if ($url === 'https://robots-site.example/') {
                return self::page('<html><body><h1>H</h1><a href="/cart">Cart</a><a href="/private/x">P</a><a href="/open">Open</a></body></html>');
            }
            return self::page('<html><body><h1>Open</h1></body></html>');
        });

        $r = $crawler->crawl($db, 1, 5, ['max_urls' => 10, 'max_depth' => 2]);

        $this->assertSame(['https://robots-site.example/', 'https://robots-site.example/open'], array_column($r['pages'], 'url'));
        $this->assertNotContains('https://robots-site.example/cart', $requested);
        $this->assertSame(2, $r['summary']['pages_blocked_by_robots']);
    }

    public function testFailedPageCountsOnceAndIsNotReportedAsMissingTags(): void
    {
        $db = new SeoCrawlerAccuracySqliteDb('https://fail-site.example');
        $crawler = new SeoCrawlerService(static function (string $url): array {
            if ($url === 'https://fail-site.example/') {
                return self::page('<html><head><meta name="description" content="d"></head><body><h1>H</h1><a href="/down">Down</a></body></html>');
            }
            return ['body' => null, 'code' => 0, 'error' => 'timeout', 'time' => 0];
        });

        $r = $crawler->crawl($db, 1, 5, ['max_urls' => 5, 'max_depth' => 1]);

        $this->assertSame(2, $r['summary']['pages_checked']);
        $this->assertSame(1, $r['summary']['pages_with_errors']);
        $this->assertSame(0, $r['summary']['pages_missing_meta_description']);
        $this->assertSame(0, $r['summary']['pages_missing_h1']);

        // Values read back from the database arrive as strings; the summary must match.
        $last = $crawler->lastCrawl($db, 1, 5);
        $this->assertSame($r['summary']['pages_with_errors'], $last['summary']['pages_with_errors']);
        $this->assertSame($r['summary']['pages_missing_h1'], $last['summary']['pages_missing_h1']);
    }

    public function testFailedWriteKeepsThePreviousCrawl(): void
    {
        $db = new SeoCrawlerAccuracySqliteDb('https://keep-site.example');
        $crawler = new SeoCrawlerService(static fn (string $url): array => self::page('<html><body><h1>H</h1></body></html>'));
        $first = $crawler->crawl($db, 1, 5, ['max_urls' => 3, 'max_depth' => 1]);

        $db->failInsert = true;
        try {
            $crawler->crawl($db, 1, 5, ['max_urls' => 3, 'max_depth' => 1]);
            $this->fail('The write failure must surface');
        } catch (RuntimeException $e) {
            $this->assertSame('disk full', $e->getMessage());
        }
        $db->failInsert = false;
        $this->assertSame($first['crawl_id'], $crawler->lastCrawl($db, 1, 5)['crawl_id']);
    }

    public function testRelativeReferencesResolveLikeABrowser(): void
    {
        $this->assertSame('https://site.example/blog/index.php?page=2', SeoCrawlerService::resolveUrl('https://site.example/blog/index.php', '?page=2'));
        $this->assertSame('https://site.example/a/d', SeoCrawlerService::resolveUrl('https://site.example/a/b/c', '../d'));
        $this->assertSame('https://site.example/x', SeoCrawlerService::resolveUrl('https://site.example/a/', '/x#top'));
        $this->assertSame(['https://site.example/en/tours'], SeoCrawlerService::extractInternalLinks('<base href="/en/"><a href=tours>T</a>', 'https://site.example/', 'site.example'));
    }
}
