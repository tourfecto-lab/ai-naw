<?php

use PHPUnit\Framework\TestCase;

if (!defined('APP_DEBUG')) define('APP_DEBUG', false);

require_once __DIR__ . '/../../app/Core/Database.php';
require_once __DIR__ . '/../../app/Services/Seo/SeoProxyService.php';

/** In-memory SQLite: real SQL for the proxy lookups, no MySQL, network or provider access. */
final class SeoProxyOwnershipSqliteDb extends Database
{
    public PDO $testPdo;

    public function __construct(bool $routedDomainTables = true)
    {
        $this->testPdo = new PDO('sqlite::memory:');
        $this->testPdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $this->testPdo->exec('CREATE TABLE websites(id INTEGER PRIMARY KEY,user_id INTEGER,main_url TEXT,company_name TEXT,auto_pilot_mode TEXT,indexnow_key TEXT,is_connected INTEGER,is_verified INTEGER,embed_token TEXT)');
        if ($routedDomainTables) {
            $this->testPdo->exec('CREATE TABLE site_custom_domains(id INTEGER PRIMARY KEY,user_id INTEGER,domain TEXT,state TEXT)');
            $this->testPdo->exec('CREATE TABLE agency_domain_setups(id INTEGER PRIMARY KEY,user_id INTEGER,domain TEXT,dns_state TEXT)');
        }
    }

    public function site(int $id, int $userId, string $url, int $verified, int $connected = 1, ?string $token = null): void
    {
        $this->testPdo->prepare('INSERT INTO websites VALUES(?,?,?,?,?,?,?,?,?)')
            ->execute([$id, $userId, $url, 'Site ' . $id, 'balanced', null, $connected, $verified, $token]);
    }

    public function query(string $sql, array $params = [], int $fetchMode = PDO::FETCH_ASSOC)
    {
        $stmt = $this->testPdo->prepare($sql);
        $stmt->execute($params);
        return str_starts_with(ltrim($sql), 'SELECT') ? $stmt->fetchAll($fetchMode) : $stmt->rowCount();
    }

    public function exec(string $sql, array $params = []): bool
    {
        $this->query($sql, $params);
        return true;
    }
}

/** Real rewrite needs the fixes/A-B tables; for a page with no fixes it only adds the marker comment. */
final class SeoProxyOwnershipProbe extends SeoProxyService
{
    public function rewrite(int $websiteId, string $html, string $pageUrl, ?string $userAgent = null): string
    {
        return $html . '<!--rewritten-->';
    }
}

final class SeoProxyOwnershipTest extends TestCase
{
    private const TOKEN = 'emb_0123456789abcdef01234567';

    protected function setUp(): void
    {
        if (!in_array('sqlite', PDO::getAvailableDrivers(), true)) {
            $this->markTestSkipped('SQLite is required for isolated proxy ownership tests.');
        }
    }

    private function preview(SeoProxyOwnershipSqliteDb $db, ?array &$requested): SeoProxyOwnershipProbe
    {
        $requested = null;
        return new SeoProxyOwnershipProbe($db, static function ($url, $opts, $redirects) use (&$requested) {
            $requested = $url;
            $header = $opts[CURLOPT_HEADERFUNCTION];
            $header(null, "HTTP/1.1 200 OK\r\n");
            $header(null, "Content-Type: text/html; charset=utf-8\r\n");
            return ['response' => '<html><head></head><body><script>fetch("/api/seo-expert/setup")</script></body></html>', 'code' => 200, 'error' => ''];
        });
    }

    public function testPlatformPathPreviewIsServedOnlyToTheSiteOwner(): void
    {
        $db = new SeoProxyOwnershipSqliteDb();
        $db->site(1, 11, 'https://owner-site-' . bin2hex(random_bytes(4)) . '.example', 0, 1, self::TOKEN);

        foreach ([12, 0, -1] as $viewer) {
            $r = $this->preview($db, $requested)->render(self::TOKEN, '/page.html', $viewer);
            $this->assertSame(404, $r['status'], "viewer {$viewer}");
            $this->assertSame(SeoProxyService::PREVIEW_UNAVAILABLE, $r['body']);
            $this->assertNull($requested, 'The origin must not be fetched for someone who does not own the site');
        }

        $unknown = $this->preview($db, $requested)->render('emb_ffffffffffffffffffffffff', '/page.html', 11);
        $this->assertSame([404, SeoProxyService::PREVIEW_UNAVAILABLE], [$unknown['status'], $unknown['body']], 'Unknown and foreign tokens look the same');

        $owner = $this->preview($db, $requested)->render(self::TOKEN, '/page-' . bin2hex(random_bytes(4)) . '.html', 11);
        $this->assertSame(200, $owner['status']);
        $this->assertNotNull($requested);
        $this->assertStringContainsString('<!--rewritten-->', $owner['body']);
    }

    public function testDisconnectedSiteHasNoPreviewEvenForItsOwner(): void
    {
        $db = new SeoProxyOwnershipSqliteDb();
        $db->site(1, 11, 'https://owner.example', 1, 0, self::TOKEN);
        $r = $this->preview($db, $requested)->render(self::TOKEN, '/', 11);
        $this->assertSame(404, $r['status']);
        $this->assertNull($requested);
    }

    public function testPreviewResponsesAreSandboxedPrivateAndNotIndexed(): void
    {
        $this->assertTrue(class_exists('Controller'), 'Controller base class must be autoloadable in tests');
        require_once __DIR__ . '/../../app/Controllers/SeoProxyController.php';
        $headers = SeoProxyController::previewHeaders();
        $csp = (string) current(array_filter($headers, static fn ($h) => str_starts_with($h, 'Content-Security-Policy:')));

        $this->assertMatchesRegularExpression('/^Content-Security-Policy: sandbox\b/', $csp);
        $this->assertStringNotContainsString('allow-same-origin', $csp, 'Customer scripts must not share the platform origin');
        $this->assertStringNotContainsString('allow-top-navigation', $csp);
        $this->assertContains('X-Robots-Tag: noindex, nofollow, noarchive', $headers);
        $this->assertContains('Cache-Control: private, no-store', $headers);
    }

    public function testCnameModeIgnoresSitesWhoseOwnershipIsNotVerified(): void
    {
        $db = new SeoProxyOwnershipSqliteDb();
        // Someone typed another tenant's domain and a public suffix; neither can be verified by them.
        $db->site(5, 99, 'https://victim-builder-domain.com', 0);
        $db->site(6, 98, 'https://com.eg', 0);
        $svc = new SeoProxyService($db);

        $this->assertNull($svc->findByHost('victim-builder-domain.com'));
        $this->assertNull($svc->findByHost('www.victim-builder-domain.com'));
        $this->assertNull($svc->findByHost('mytravel.com.eg'));
    }

    public function testVerifiedOwnerKeepsHostAndSubdomainMatching(): void
    {
        $db = new SeoProxyOwnershipSqliteDb();
        $db->site(7, 20, 'https://hotel-example.com', 1);
        $db->site(8, 21, 'https://not-connected.example', 1, 0);
        $svc = new SeoProxyService($db);

        foreach (['hotel-example.com', 'HOTEL-EXAMPLE.COM:443', 'www.hotel-example.com', 'blog.hotel-example.com', 'hotel-example.com.'] as $host) {
            $this->assertSame(7, (int) ($svc->findByHost($host)['id'] ?? 0), $host);
        }
        $this->assertNull($svc->findByHost('other-hotel-example.com'), 'Suffix text alone is not a subdomain');
        $this->assertNull($svc->findByHost('not-connected.example'));
    }

    public function testMostSpecificVerifiedClaimWinsAndEqualClaimsFromTwoAccountsAreNotServed(): void
    {
        $db = new SeoProxyOwnershipSqliteDb();
        $db->site(10, 30, 'https://example-group.com', 1);
        $db->site(11, 31, 'https://shop.example-group.com', 1);
        $db->site(12, 40, 'https://shared-claim.com', 1);
        $db->site(13, 41, 'https://shared-claim.com', 1);
        $db->site(14, 50, 'https://same-owner.com', 1);
        $db->site(15, 50, 'https://same-owner.com/en', 1);
        $svc = new SeoProxyService($db);

        $this->assertSame(11, (int) $svc->findByHost('shop.example-group.com')['id']);
        $this->assertSame(11, (int) $svc->findByHost('www.shop.example-group.com')['id']);
        $this->assertSame(10, (int) $svc->findByHost('www.example-group.com')['id']);
        $this->assertNull($svc->findByHost('shared-claim.com'), 'Two accounts verified the same host: serve neither');
        $this->assertSame(14, (int) $svc->findByHost('same-owner.com')['id'], 'One account with two rows keeps the first');
    }

    public function testVerifiedBuilderOrAgencyDomainOfAnotherAccountIsNeverCaptured(): void
    {
        $db = new SeoProxyOwnershipSqliteDb();
        $db->site(20, 60, 'https://brand-builder.example', 1);
        $db->site(21, 62, 'https://agency-brand.example', 1);
        $db->site(22, 70, 'https://own-builder.example', 1);
        $db->testPdo->exec("INSERT INTO site_custom_domains(user_id,domain,state) VALUES(61,'www.brand-builder.example','verified'),(70,'own-builder.example','verified'),(99,'pending-claim.example','pending')");
        $db->testPdo->exec("INSERT INTO agency_domain_setups(user_id,domain,dns_state) VALUES(63,'agency-brand.example','verified')");
        $db->site(23, 80, 'https://pending-claim.example', 1);
        $svc = new SeoProxyService($db);

        $this->assertNull($svc->findByHost('brand-builder.example'));
        $this->assertNull($svc->findByHost('www.brand-builder.example'));
        $this->assertNull($svc->findByHost('agency-brand.example'));
        $this->assertSame(22, (int) $svc->findByHost('own-builder.example')['id'], 'Same account keeps its current routing');
        $this->assertSame(23, (int) $svc->findByHost('pending-claim.example')['id'], 'Only verified routed domains are protected');
    }

    public function testRateLimitIpTrustsForwardHeadersOnlyFromAPrivateProxy(): void
    {
        require_once __DIR__ . '/../../app/Security/HttpsDetector.php';
        require_once __DIR__ . '/../../app/Controllers/SeoProxyController.php';

        // nginx on the same host: its X-Real-IP / last X-Forwarded-For entry is the visitor
        $this->assertSame('203.0.113.9', SeoProxyController::clientIp(['REMOTE_ADDR' => '127.0.0.1', 'HTTP_X_REAL_IP' => '203.0.113.9']));
        $this->assertSame('203.0.113.9', SeoProxyController::clientIp(['REMOTE_ADDR' => '10.0.0.5', 'HTTP_X_FORWARDED_FOR' => '1.1.1.1, 203.0.113.9']), 'The entry our proxy appended, not the spoofable first one');
        $this->assertSame('127.0.0.1', SeoProxyController::clientIp(['REMOTE_ADDR' => '127.0.0.1', 'HTTP_X_REAL_IP' => 'not-an-ip']));

        // a visitor connecting directly cannot choose their own bucket
        $this->assertSame('198.51.100.7', SeoProxyController::clientIp(['REMOTE_ADDR' => '198.51.100.7', 'HTTP_X_REAL_IP' => '9.9.9.9', 'HTTP_X_FORWARDED_FOR' => '8.8.8.8', 'HTTP_CF_CONNECTING_IP' => '7.7.7.7']));
        $this->assertSame('unknown', SeoProxyController::clientIp([]));
    }

    public function testHostLookupStillMatchesWhenOtherVerifiedSitesShareAnotherTld(): void
    {
        $db = new SeoProxyOwnershipSqliteDb();
        $db->site(40, 1, 'https://nile-trips.com', 1);
        $db->site(41, 2, 'https://nile-trips.net', 1);
        $db->site(42, 3, 'https://100%_club.example', 1);
        $svc = new SeoProxyService($db);

        $this->assertSame(40, (int) $svc->findByHost('www.nile-trips.com')['id']);
        $this->assertSame(41, (int) $svc->findByHost('shop.nile-trips.net')['id']);
        $this->assertNull($svc->findByHost('nile-trips.org'));
        $this->assertNull($svc->findByHost('_club.example'), 'LIKE wildcards in the host are literal');
    }

    public function testMissingRoutedDomainTablesDoNotBreakVerifiedMatching(): void
    {
        $db = new SeoProxyOwnershipSqliteDb(false);
        $db->site(30, 90, 'https://verified-only.example', 1);
        $this->assertSame(30, (int) (new SeoProxyService($db))->findByHost('verified-only.example')['id']);
    }
}
