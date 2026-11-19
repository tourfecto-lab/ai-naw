<?php

use PHPUnit\Framework\TestCase;

if (!defined('APP_DEBUG')) define('APP_DEBUG', false);

require_once __DIR__ . '/../../app/Core/Database.php';
require_once __DIR__ . '/../../app/Services/Seo/SeoAbTestService.php';
require_once __DIR__ . '/../../app/Services/Seo/SeoProxyService.php';

/** In-memory SQLite for the SEO A/B tables; MySQL time functions mapped to SQLite. */
final class SeoAbProxySqliteDb extends Database
{
    public PDO $testPdo;

    public function __construct()
    {
        $this->testPdo = new PDO('sqlite::memory:');
        $this->testPdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $this->testPdo->exec("CREATE TABLE websites(id INTEGER PRIMARY KEY,user_id INTEGER,main_url TEXT,is_connected INTEGER,is_verified INTEGER);
            CREATE TABLE seo_ab_tests(id INTEGER PRIMARY KEY AUTOINCREMENT,website_id INTEGER,user_id INTEGER,name TEXT,target_field TEXT,target_path TEXT,status TEXT,winner_variant_id INTEGER,started_at TEXT,ended_at TEXT,created_at TEXT DEFAULT CURRENT_TIMESTAMP);
            CREATE TABLE seo_ab_variants(id INTEGER PRIMARY KEY AUTOINCREMENT,test_id INTEGER,name TEXT,value TEXT,is_control INTEGER,traffic_weight INTEGER,served_count INTEGER DEFAULT 0);
            CREATE TABLE seo_ab_servings(id INTEGER PRIMARY KEY AUTOINCREMENT,test_id INTEGER,variant_id INTEGER,page_url TEXT,user_agent TEXT,is_bot INTEGER);
            CREATE TABLE auto_seo_applied_fixes(id INTEGER PRIMARY KEY AUTOINCREMENT,website_id INTEGER,field_name TEXT,injected_code TEXT,is_active INTEGER);");
    }

    public function query(string $sql, array $params = [], int $fetchMode = PDO::FETCH_ASSOC)
    {
        $sql = str_replace(['UTC_TIMESTAMP()', 'NOW()'], ["datetime('now')", "datetime('now')"], $sql);
        $stmt = $this->testPdo->prepare($sql);
        $stmt->execute($params);
        $head = strtoupper(substr(ltrim($sql), 0, 6));
        return $head === 'SELECT' ? $stmt->fetchAll($fetchMode) : ($head === 'INSERT' ? (int) $this->testPdo->lastInsertId() : $stmt->rowCount());
    }

    public function exec(string $sql, array $params = []): bool
    {
        $this->query($sql, $params);
        return true;
    }
}

final class SeoAbProxyServingTest extends TestCase
{
    protected function setUp(): void
    {
        if (!in_array('sqlite', PDO::getAvailableDrivers(), true)) {
            $this->markTestSkipped('SQLite is required for isolated A/B tests.');
        }
    }

    private function draftTest(SeoAbProxySqliteDb $db, int $verified, ?string $path = '/tours/nile'): int
    {
        $db->testPdo->exec("INSERT INTO websites VALUES(1,9,'https://nile.example',1,{$verified})");
        $svc = new SeoAbTestService($db);
        $id = $svc->createTest(9, 1, 'Title test', 'seo_title', $path)['test_id'];
        $svc->addVariant($id, 'control', 'Nile cruise | Nile', true);
        $svc->addVariant($id, 'variant', 'Nile cruise from Luxor | Nile', false);
        return $id;
    }

    public function testStartIsRefusedWhenThePageIsNotServedThroughTheProxy(): void
    {
        $db = new SeoAbProxySqliteDb();
        $id = $this->draftTest($db, 1);
        $read = [];
        $svc = new SeoAbTestService($db, static function (string $url) use (&$read): string {
            $read[] = $url;
            return '<html><head><title>Nile</title></head></html>';
        });

        $r = $svc->startTest($id);

        $this->assertFalse($r['success']);
        $this->assertSame(SeoAbTestService::PROXY_REQUIRED, $r['error']);
        $this->assertSame('page_not_served_by_proxy', $r['reason']);
        $this->assertSame(['https://nile.example/tours/nile'], $read, 'The live target page itself is checked');
        $this->assertSame('draft', $db->query('SELECT status FROM seo_ab_tests WHERE id=?', [$id])[0]['status']);
    }

    public function testUnverifiedSiteCannotStartWithoutAnyNetworkRead(): void
    {
        $db = new SeoAbProxySqliteDb();
        $id = $this->draftTest($db, 0);
        $svc = new SeoAbTestService($db, function (string $url): string {
            $this->fail('An unverified site is never served by the proxy; no page read is needed');
        });
        $this->assertSame('site_not_verified_or_connected', $svc->startTest($id)['reason']);
    }

    public function testStartSucceedsWhenTheLivePageCarriesTheProxyMarker(): void
    {
        $db = new SeoAbProxySqliteDb();
        $id = $this->draftTest($db, 1);
        $svc = new SeoAbTestService($db, static fn (string $url): string => "<html><head><!-- tourfecto-seo-proxy: optimized server-side -->\n</head></html>");
        $this->assertSame(['success' => true], $svc->startTest($id));
        $this->assertSame('running', $db->query('SELECT status FROM seo_ab_tests WHERE id=?', [$id])[0]['status']);
    }

    public function testVariantIsPickedOnlyForTheExactTargetPageOrTheHomepage(): void
    {
        $db = new SeoAbProxySqliteDb();
        $db->testPdo->exec("INSERT INTO websites VALUES(1,9,'https://nile.example',1,1)");
        $db->testPdo->exec("INSERT INTO seo_ab_tests(website_id,user_id,name,target_field,target_path,status,started_at) VALUES(1,9,'page','seo_title','/tours/nile','running',datetime('now')),(1,9,'home','seo_description',NULL,'running',datetime('now'))");
        $db->testPdo->exec("INSERT INTO seo_ab_variants(test_id,name,value,is_control,traffic_weight) VALUES(1,'c','A',1,50),(1,'v','B',0,50),(2,'c','D1',1,50),(2,'v','D2',0,50)");
        $svc = new SeoAbTestService($db);

        $this->assertNotNull($svc->pickVariant(1, 'seo_title', 'https://nile.example/tours/nile/'));
        $this->assertNull($svc->pickVariant(1, 'seo_title', 'https://nile.example/tours/nile-cruise'), 'A longer path containing the target is another page');
        $this->assertNull($svc->pickVariant(1, 'seo_title', 'https://nile.example/de/tours/nile'));
        $this->assertNotNull($svc->pickVariant(1, 'seo_description', 'https://nile.example/', null, true));
        $this->assertNull($svc->pickVariant(1, 'seo_description', 'https://nile.example/tours/nile', null, false), 'A test without a path is a homepage test');
    }

    public function testProxyAppliesARunningTitleTestOnAPageThatHasNoSavedFix(): void
    {
        $db = new SeoAbProxySqliteDb();
        $db->testPdo->exec("INSERT INTO websites VALUES(1,9,'https://nile.example',1,1)");
        $db->testPdo->exec("INSERT INTO seo_ab_tests(website_id,user_id,name,target_field,target_path,status,started_at) VALUES(1,9,'page','seo_title','/tours/nile','running',datetime('now'))");
        $db->testPdo->exec("INSERT INTO seo_ab_variants(test_id,name,value,is_control,traffic_weight) VALUES(1,'c','Nile cruise A',1,50),(1,'v','Nile cruise B',0,50)");
        $proxy = new SeoProxyService($db);

        $page = $proxy->rewrite(1, '<html><head><title>Old</title></head><body></body></html>', 'https://nile.example/tours/nile', 'Googlebot');
        $this->assertMatchesRegularExpression('#<title>Nile cruise [AB]</title>#', $page);
        $this->assertSame(1, (int) $db->query('SELECT COUNT(*) n FROM seo_ab_servings')[0]['n'], 'One serving per page view');

        $other = $proxy->rewrite(1, '<html><head><title>Old</title></head></html>', 'https://nile.example/tours/aswan', 'Googlebot');
        $this->assertStringContainsString('<title>Old</title>', $other);
    }
}
