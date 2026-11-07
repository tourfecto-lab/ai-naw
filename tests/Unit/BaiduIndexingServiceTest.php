<?php

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../../app/Services/Seo/BaiduIndexingService.php';

class BaiduIndexingServiceTest extends TestCase
{
    public function testIsChinaTarget()
    {
        $this->assertTrue(BaiduIndexingService::isChinaTarget('[{"code":"zh"}]'));
        $this->assertTrue(BaiduIndexingService::isChinaTarget('[{"code":"zh-cn"}]'));
        $this->assertFalse(BaiduIndexingService::isChinaTarget('[{"code":"ar"}]'));
        $this->assertFalse(BaiduIndexingService::isChinaTarget(null));
    }

    public function testSubmitUrlsWithEmptyToken()
    {
        $service = new BaiduIndexingService();
        $result = $service->submitUrls('https://example.com', '', ['https://example.com/page']);
        $this->assertFalse($result['success']);
        $this->assertSame(0, $result['status']);
    }

    public function testHttpSuccessWithMalformedOrErrorBodyIsNotSubmissionSuccess(): void
    {
        foreach (['not-json', '{}', '{"error":401,"message":"token error"}', '{"success":true}', '{"success":-1}', '{"success":2}'] as $body) {
            $service = new BaiduIndexingService(static fn()=>['status'=>200, 'body'=>$body]);
            $result = $service->submitUrls('https://example.com', 'offline-token', ['https://example.com/tour']);
            $this->assertFalse($result['success'], $body);
        }
    }

    public function testAcceptedAndRejectedCountsRemainExplicit(): void
    {
        $service = new BaiduIndexingService(static fn()=>['status'=>200, 'body'=>'{"success":1,"remain":3,"not_valid":["https://example.com/old"]}']);
        $result = $service->submitUrls('https://example.com', 'offline-token', ['https://example.com/tour', 'https://example.com/old']);
        $this->assertTrue($result['success']);
        $this->assertSame(1, $result['success_count']);
        $this->assertSame(['https://example.com/old'], $result['rejected_urls']);
        $empty = (new BaiduIndexingService(static fn()=>['status'=>200, 'body'=>'{"success":0,"remain":0}']))->submitUrls('https://example.com', 'offline-token', ['https://example.com/tour']);
        $this->assertFalse($empty['success']);
    }

    public function testForeignAndNonHttpUrlsAreRejectedBeforeTransport(): void
    {
        $service = new BaiduIndexingService(static function (): array { throw new RuntimeException('Transport must not run'); });
        foreach (['https://other.test/tour', 'ftp://example.com/tour', 'not-a-url'] as $url) {
            $this->assertFalse($service->submitUrls('https://example.com', 'offline-token', [$url])['success']);
        }
    }
}
