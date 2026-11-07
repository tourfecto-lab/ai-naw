<?php

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../../app/Services/Seo/GoogleIndexingService.php';

final class SeoIndexingEligibilityTest extends TestCase
{
    private function html(array $schema): string
    {
        return '<html><head><script type="application/ld+json">' . json_encode($schema) . '</script></head><body>Public content</body></html>';
    }

    public function testOrdinaryTourismAndStandaloneBroadcastPagesAreIneligible(): void
    {
        foreach (['Article', 'TouristTrip', 'Organization', 'WebPage', 'BroadcastEvent'] as $type) {
            $this->assertNull(GoogleIndexingService::eligibleContentType($this->html(['@context'=>'https://schema.org', '@type'=>$type])));
        }
        $this->assertNull(GoogleIndexingService::eligibleContentType('<script type="application/ld+json">{bad JSON</script>'));
    }

    public function testSupportedContentIncludesGraphReferencesAndTypeArrays(): void
    {
        $this->assertSame('JobPosting', GoogleIndexingService::eligibleContentType($this->html(['@graph'=>[['@type'=>['Thing', 'https://schema.org/JobPosting']]]])));
        $this->assertSame('VideoObject/BroadcastEvent', GoogleIndexingService::eligibleContentType($this->html([
            '@graph'=>[
                ['@type'=>'VideoObject', 'publication'=>['@id'=>'#broadcast']],
                ['@id'=>'#broadcast', '@type'=>'BroadcastEvent'],
            ],
        ])));
        $this->assertSame('VideoObject/BroadcastEvent', GoogleIndexingService::eligibleContentType($this->html([
            '@type'=>'VideoObject', 'publication'=>[['@type'=>'BroadcastEvent']],
        ])));
    }

    public function testGenericPageIsRejectedBeforeTokenAndNotificationCalls(): void
    {
        $service = new SeoOfflineConfiguredIndexingService(new SeoPublicPageReader(fn($url)=>[
            'success'=>true, 'http_status'=>200, 'url'=>$url, 'html'=>$this->html(['@type'=>'TouristTrip']),
        ]), static function (): array { throw new RuntimeException('Must not notify Google'); });
        $result = $service->notify('https://example.test/tour');
        $this->assertFalse($result['success']);
        $this->assertSame('unsupported_indexing_content', $result['reason']);
        $this->assertSame(0, $service->tokenCalls);
    }

    public function testFailedOrRedirectedEligibilityFetchDoesNotSend(): void
    {
        foreach ([['success'=>false, 'http_status'=>503], ['success'=>true, 'http_status'=>200, 'url'=>'https://other.test/job']] as $page) {
            $service = new SeoOfflineConfiguredIndexingService(new SeoPublicPageReader(fn($url)=>$page + ['html'=>$this->html(['@type'=>'JobPosting'])]));
            $this->assertSame('indexing_eligibility_unverified', $service->notify('https://example.test/job')['reason']);
            $this->assertSame(0, $service->tokenCalls);
        }
    }

    public function testEligibleNotificationAcceptanceDoesNotClaimIndexing(): void
    {
        $calls = 0;
        $service = new SeoOfflineConfiguredIndexingService(new SeoPublicPageReader(fn($url)=>[
            'success'=>true, 'http_status'=>200, 'url'=>$url, 'html'=>$this->html(['@type'=>'JobPosting']),
        ]), static function ($endpoint, $payload, $token) use (&$calls): array {
            $calls++;
            TestCase::assertSame('URL_UPDATED', $payload['type']);
            return ['status'=>200, 'body'=>json_encode(['urlNotificationMetadata'=>['url'=>$payload['url']]])];
        });
        $result = $service->notify('https://example.test/job');
        $this->assertTrue($result['success']);
        $this->assertNull($result['indexed']);
        $this->assertSame('JobPosting', $result['content_type']);
        $this->assertSame(1, $calls);
    }

    public function testUnverifiedDeletionAndMalformedAcceptanceFailClosed(): void
    {
        $service = new SeoOfflineConfiguredIndexingService(new SeoPublicPageReader(fn($url)=>[
            'success'=>true, 'http_status'=>200, 'url'=>$url, 'html'=>$this->html(['@type'=>'JobPosting']),
        ]), static fn()=>['status'=>200, 'body'=>'not-json']);
        $this->assertSame('indexing_deletion_requires_verified_history', $service->notify('https://example.test/job', 'URL_DELETED')['reason']);
        $this->assertSame('invalid_provider_response', $service->notify('https://example.test/job')['reason']);
    }

    public function testGenericSiteAndForeignUrlsCannotConsumeTheSpecializedQuota(): void
    {
        $db = $this->getMockBuilder(Database::class)->disableOriginalConstructor()->onlyMethods(['query', 'exec'])->getMock();
        $db->method('query')->willReturn([['id'=>1, 'user_id'=>1, 'main_url'=>'https://example.test', 'google_indexing_enabled'=>1]]);
        $db->expects($this->never())->method('exec');
        $service = new SeoOfflineConfiguredIndexingService(new SeoPublicPageReader(static function (): array { throw new RuntimeException('No page requests expected'); }));
        $empty = $service->submitSite($db, 1, 1);
        $this->assertSame('google_indexing_requires_eligible_urls', $empty['reason']);
        $this->assertSame(0, $empty['submitted']);
        $foreign = $service->submitSite($db, 1, 1, ['https://foreign.test/job']);
        $this->assertSame('indexing_url_outside_website', $foreign['reason']);
        $this->assertSame(0, $foreign['submitted']);
    }
}

final class SeoOfflineConfiguredIndexingService extends GoogleIndexingService
{
    public int $tokenCalls = 0;
    public function isConfigured(): bool { return true; }
    public function fetchAccessToken(): ?string { $this->tokenCalls++; return 'offline-token'; }
}
