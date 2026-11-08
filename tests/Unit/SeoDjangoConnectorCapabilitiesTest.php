<?php

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../../app/Services/SeoExpert/SeoConnectorCapabilities.php';
require_once __DIR__ . '/../../app/Services/SeoExpert/SeoExpertPageContext.php';

final class SeoDjangoConnectorCapabilitiesTest extends TestCase
{
    private function page(string $platform = 'django', string $features = 'body links'): array
    {
        $reader = new class($platform, $features) extends PageContext {
            public function __construct(private string $platform, private string $features) {}
            protected function isSafe(string $url): bool { return true; }
            protected function isImage(string $url): bool { return false; }
            protected function get(string $url, bool $withBody, string $method = 'GET'): array
            {
                return ['http' => 200, 'error' => null, 'headers' => [], 'final_url' => $url,
                    'body' => '<html lang="en"><head><title>Real diving trips</title>'
                        . '<meta name="tourfecto-connector" content="4">'
                        . '<meta name="tourfecto-connector-platform" content="' . htmlspecialchars($this->platform, ENT_QUOTES) . '">'
                        . '<meta name="tourfecto-connector-features" content="' . htmlspecialchars($this->features, ENT_QUOTES) . '">'
                        . '</head><body><main>Real diving holidays.</main></body></html>'];
            }
        };
        return $reader->fetch('https://diving.example/');
    }

    public function testMetadataOnlyDjangoIsObservedWithoutClaimingArticlePublicationOrAuthentication(): void
    {
        $page = $this->page();
        $this->assertTrue(SeoConnectorCapabilities::observed($page));
        $this->assertSame('django', SeoConnectorCapabilities::platform($page));
        $this->assertSame(['body', 'links'], SeoConnectorCapabilities::features($page));
        $this->assertFalse(SeoConnectorCapabilities::canPublishGuides($page));
        $publishing = SeoConnectorCapabilities::publishingObservation($page);
        $this->assertSame('needs_configuration', $publishing['state']);
        $this->assertFalse($publishing['authenticated']);
        $this->assertStringContainsString('/guides/', $publishing['note']);
    }

    public function testDjangoNeedsBothThemedTemplatesAndGuidesCapability(): void
    {
        $page = $this->page('django', 'body links guides');
        $this->assertFalse(SeoConnectorCapabilities::canPublishGuides($page));
        $page['guide_layout'] = 'configured';
        $this->assertTrue(SeoConnectorCapabilities::canPublishGuides($page));
        $state = SeoConnectorCapabilities::publishingObservation($page);
        $this->assertSame('publicly_observed', $state['state']);
        $this->assertFalse($state['authenticated']);
        $this->assertStringContainsString('not authentication', $state['note']);
        $page['connector_features'] = 'body links';
        $this->assertFalse(SeoConnectorCapabilities::canPublishGuides($page));
    }

    public function testUnsupportedPlatformAndFeatureStringsCannotEnableGuidePublishing(): void
    {
        foreach (['django arbitrary', '<script>alert(1)</script>', 'unsupported', 'Django'] as $marker) {
            $page = $this->page($marker, 'body links guides');
            $page['guide_layout'] = 'configured';
            $this->assertSame('unknown', $page['connector_platform']);
            $this->assertFalse(SeoConnectorCapabilities::canPublishGuides($page));
        }
        $page = $this->page('django', 'body links guides-admin authenticate guides-admin');
        $page['guide_layout'] = 'configured';
        $this->assertSame(['body', 'links'], SeoConnectorCapabilities::features($page));
        $this->assertFalse(SeoConnectorCapabilities::canPublishGuides($page));
    }

    public function testLegacyPhpPublishingAndWordpressOwnershipArePreserved(): void
    {
        $legacy = ['ok' => true, 'connector_version' => '4', 'connector_features' => 'body links'];
        $this->assertSame('php', SeoConnectorCapabilities::platform($legacy));
        $this->assertTrue(SeoConnectorCapabilities::canPublishGuides($legacy));
        $this->assertFalse(SeoConnectorCapabilities::canPublishGuides($legacy + ['wordpress' => true]));
        $this->assertSame('wordpress', SeoConnectorCapabilities::platform($legacy + ['wordpress' => true]));
        $this->assertFalse(SeoConnectorCapabilities::canPublishGuides(array_replace($legacy, ['ok' => false])));
        $this->assertFalse(SeoConnectorCapabilities::canPublishGuides(array_replace($legacy, ['connector_version' => '3'])));
    }

    public function testExplicitDjangoAdapterWinsOverImportedWordpressAssetHints(): void
    {
        $page = $this->page('django', 'body links guides');
        $page['wordpress'] = true;
        $page['image'] = 'https://old.example/wp-content/uploads/reef.jpg';
        $page['guide_layout'] = 'configured';
        $this->assertSame('django', SeoConnectorCapabilities::platform($page));
        $this->assertTrue(SeoConnectorCapabilities::canPublishGuides($page));
        $page['connector_platform'] = 'unknown';
        $this->assertSame('unknown', SeoConnectorCapabilities::platform($page));
        $this->assertFalse(SeoConnectorCapabilities::canPublishGuides($page));
    }

    public function testDjangoSitemapIsCheckedWithoutTakingOverTheHomepageQuery(): void
    {
        $reader = new class extends SeoExpertPageContext {
            public array $requested = [];
            protected function get(string $url, bool $withBody, string $method = 'GET'): array
            {
                $this->requested[] = $url;
                return ['http' => 200, 'error' => null, 'headers' => [], 'final_url' => $url,
                    'body' => '<?xml version="1.0"?><urlset xmlns="http://www.sitemaps.org/schemas/sitemap/0.9"><url><loc>https://diving.example/guides/diving-guide</loc></url></urlset>'];
            }
        };
        $result = $reader->publicationSitemap('https://diving.example', 'https://diving.example/guides/diving-guide', true, 'django');
        $this->assertSame('passed', $result['state']);
        $this->assertSame(['https://diving.example/guides/sitemap.xml'], $reader->requested);
    }
}
