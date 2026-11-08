<?php

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../../app/Controllers/EdgeFixController.php';

/** The download is a read-only owner action. No package builder, token or bytes are reached for another tenant. */
final class DjangoConnectorDownloadTest extends TestCase
{
    public function testUnauthenticatedRequestCannotQueryOrPackageAWebsite(): void
    {
        $db = new DjangoConnectorDownloadDatabase();
        $controller = new DjangoConnectorDownloadController($db, 0, 17);
        $this->assertSame(401, $controller->djangoConnector()['code']);
        $this->assertSame([], $db->queries);
        $this->assertSame([], $controller->builds);
    }

    public function testAnotherUsersWebsiteReturnsNotFoundBeforeTheTokenIsGenerated(): void
    {
        $db = new DjangoConnectorDownloadDatabase();
        $controller = new DjangoConnectorDownloadController($db, 22, 17);
        $this->assertSame(404, $controller->djangoConnector()['code']);
        $this->assertSame([[17, 22]], $db->queries);
        $this->assertSame([], $controller->builds);
    }

    public function testOwnedWebsiteDownloadUsesItsStoredUrlAndNeverAcceptsARequestOverride(): void
    {
        $db = new DjangoConnectorDownloadDatabase();
        $controller = new DjangoConnectorDownloadController($db, 11, 17, ['main_url' => 'https://attacker.example']);
        $this->assertSame(['success' => true, 'download' => 'reviewed-zip'], $controller->djangoConnector());
        $this->assertSame([[17, 'https://owned.example']], $controller->builds);
        $this->assertSame([[17, 11]], $db->queries);
    }

    public function testMalformedWebsiteIdCannotReachTheDatabase(): void
    {
        foreach ([0, -1, '17 OR 1=1', '17/../../secret', ['17']] as $id) {
            $db = new DjangoConnectorDownloadDatabase();
            $controller = new DjangoConnectorDownloadController($db, 11, $id);
            $this->assertSame(404, $controller->djangoConnector()['code']);
            $this->assertSame([], $db->queries);
            $this->assertSame([], $controller->builds);
        }
    }

    public function testBareOwnedDomainIsNormalizedToAnHttpsOriginBeforePackaging(): void
    {
        $db = new DjangoConnectorDownloadDatabase();
        $db->url = 'www.owned.example/en/';
        $controller = new DjangoConnectorDownloadController($db, 11, 17);
        $this->assertTrue($controller->djangoConnector()['success']);
        $this->assertSame([[17, 'https://www.owned.example']], $controller->builds);
    }

    public function testInvalidStoredUrlsAreRejectedBeforePackagingAndAreNotSilentlyUpgraded(): void
    {
        foreach (['http://owned.example', 'ftp://owned.example', '//owned.example', 'user:secret@owned.example', 'owned.example:8443', 'owned.local', "https://owned.example/\nInjected"] as $url) {
            $db = new DjangoConnectorDownloadDatabase();
            $db->url = $url;
            $controller = new DjangoConnectorDownloadController($db, 11, 17);
            $this->assertSame(422, $controller->djangoConnector()['code']);
            $this->assertSame([], $controller->builds);
        }
    }

    public function testPackagingErrorContainsNoConfigurationOrSourceDetails(): void
    {
        $controller = new DjangoConnectorDownloadController(new DjangoConnectorDownloadDatabase(), 11, 17);
        $controller->failure = new RuntimeException('/private/secret TOKEN=do-not-disclose');
        $response = $controller->djangoConnector();
        $this->assertSame(503, $response['code']);
        $this->assertStringNotContainsString('do-not-disclose', json_encode($response));
        $this->assertStringNotContainsString('/private/secret', json_encode($response));
    }

    public function testInvalidHttpsConfigurationIsActionableAndDoesNotReturnArchiveBytes(): void
    {
        $controller = new DjangoConnectorDownloadController(new DjangoConnectorDownloadDatabase(), 11, 17);
        $controller->failure = new InvalidArgumentException('not a safe HTTPS site');
        $response = $controller->djangoConnector();
        $this->assertSame(422, $response['code']);
        $this->assertArrayNotHasKey('download', $response);
    }
}

final class DjangoConnectorDownloadDatabase
{
    public array $queries = [];
    public string $url = 'https://owned.example';

    public function query(string $sql, array $arguments): array
    {
        if ($sql !== 'SELECT id, main_url FROM websites WHERE id = ? AND user_id = ? LIMIT 1') throw new RuntimeException('Download must only read its owner-scoped website row.');
        $this->queries[] = $arguments;
        return $arguments === [17, 11] ? [['id' => 17, 'main_url' => $this->url]] : [];
    }
}

final class DjangoConnectorDownloadController extends EdgeFixController
{
    public array $builds = [];
    public ?Throwable $failure = null;

    public function __construct(DjangoConnectorDownloadDatabase $db, int $userId, $websiteId, array $extra = [])
    {
        $this->db = $db;
        $this->authenticated = $userId > 0;
        $this->user = ['id' => $userId];
        $this->data = array_merge($extra, ['website_id' => $websiteId]);
    }

    protected function djangoConnectorArchive(int $websiteId, string $siteUrl): string
    {
        $this->builds[] = [$websiteId, $siteUrl];
        if ($this->failure) throw $this->failure;
        return 'reviewed-zip';
    }

    protected function sendDjangoArchive(string $archive): array
    {
        return ['success' => true, 'download' => $archive];
    }
}
