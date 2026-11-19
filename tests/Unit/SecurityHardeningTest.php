<?php

use PHPUnit\Framework\TestCase;

/** تصلبات أمنية (2026-11): SVG مخزّن، SSRF في جلب صفحات العميل، HTTPS خلف بروكسي، تسريب أخطاء تقنية، hash_equals. */
final class SecurityHardeningTest extends TestCase
{
    /** @dataProvider badSvgs */
    public function testActiveSvgIsRejected(string $svg): void
    {
        $this->assertFalse(SiteLogoUploadHandler::svgIsSafe($svg));
    }

    public static function badSvgs(): array
    {
        return [
            'script' => ['<svg xmlns="http://www.w3.org/2000/svg"><script>alert(1)</script></svg>'],
            'onload' => ['<svg onload="alert(1)"></svg>'],
            'slash onload' => ['<svg/onload=alert(1)></svg>'],
            'foreignObject' => ['<svg><foreignObject><iframe src="x"></iframe></foreignObject></svg>'],
            'javascript href' => ['<svg><a xlink:href="javascript:alert(1)"><text>x</text></a></svg>'],
            'entity encoded js' => ['<svg><a href="&#106;avascript:alert(1)"><text>x</text></a></svg>'],
            'external href' => ['<svg><image href="https://evil.example/x.png"/></svg>'],
            'doctype entity' => ['<!DOCTYPE svg [<!ENTITY x SYSTEM "file:///etc/passwd">]><svg>&x;</svg>'],
            'animate set href' => ['<svg><a><set attributeName="href" to="javascript:alert(1)"/><text>x</text></a></svg>'],
        ];
    }

    public function testPlainSvgLogoIsAccepted(): void
    {
        $svg = '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 10 10"><defs><linearGradient id="g"/></defs><path fill="url(#g)" d="M0 0h10v10z"/><use href="#g"/></svg>';
        $this->assertTrue(SiteLogoUploadHandler::svgIsSafe($svg));
    }

    public function testFetchersForCustomerUrlsRefuseInternalAddresses(): void
    {
        $this->assertFalse(getenv('SSRF_ALLOW_PRIVATE') === 'true', 'SSRF_ALLOW_PRIVATE must be off in tests');
        $landing = (new ReflectionClass(LandingPageAnalysisService::class))->newInstanceWithoutConstructor();
        $m = new ReflectionMethod($landing, 'fetchPage');
        $m->setAccessible(true);
        $this->assertNull($m->invoke($landing, 'http://127.0.0.1/'));
        $this->assertNull($m->invoke($landing, 'http://169.254.169.254/latest/meta-data/'));

        $ads = (new ReflectionClass(AdsCompetitorInsightsService::class))->newInstanceWithoutConstructor();
        $m2 = new ReflectionMethod($ads, 'tryFetchSiteText');
        $m2->setAccessible(true);
        $this->assertNull($m2->invoke($ads, '127.0.0.1'));
        $this->assertNull($m2->invoke($ads, 'http://[::1]/'));
    }

    public function testHttpsDetectedBehindLocalProxyOnly(): void
    {
        $s = ['REMOTE_ADDR' => '127.0.0.1', 'HTTP_X_FORWARDED_PROTO' => 'https'];
        HttpsDetector::normalize($s);
        $this->assertSame('on', $s['HTTPS']);

        $spoof = ['REMOTE_ADDR' => '203.0.113.9', 'HTTP_X_FORWARDED_PROTO' => 'https'];
        HttpsDetector::normalize($spoof);
        $this->assertArrayNotHasKey('HTTPS', $spoof);

        $plain = ['REMOTE_ADDR' => '127.0.0.1'];
        HttpsDetector::normalize($plain);
        $this->assertArrayNotHasKey('HTTPS', $plain);
    }

    public function testTechnicalErrorsAreNotShownToCustomers(): void
    {
        foreach (["Table 'db.crm_x' doesn't exist", "Unknown column 'secret' in 'field list'", 'Error in /www/wwwroot/tourfectoai.pro/app/X.php on line 12', 'C:\Users\omar\x.php failed'] as $msg) {
            $out = CustomerError::message($msg, 422);
            $this->assertStringNotContainsString('secret', $out);
            $this->assertStringNotContainsString('wwwroot', $out);
            $this->assertStringNotContainsString('crm_x', $out);
            $this->assertStringNotContainsString('omar', $out);
        }
        $this->assertSame('الاسم مطلوب', CustomerError::message('الاسم مطلوب', 422));
    }

    public function testStaticAssetRouteCannotServeSourceFiles(): void
    {
        $c = (new ReflectionClass(AssetController::class))->newInstanceWithoutConstructor();
        $r = $c->serve(['path' => 'index.php']);
        $this->assertFalse($r['success'] ?? true);
        $root = dirname(__DIR__, 2) . '/public_html';
        $m = new ReflectionMethod($c, 'serveFile');
        $m->setAccessible(true);
        $out = $m->invoke($c, $root . '/index.php', null, $root . '/assets');
        $this->assertFalse($out['success'] ?? true, 'file outside the assets base must be refused');
    }

    public function testWhatsAppVerifyTokenUsesConstantTimeCompare(): void
    {
        $src = (string) file_get_contents(dirname(__DIR__, 2) . '/app/Services/Crm/CrmWhatsAppService.php');
        $this->assertStringContainsString('hash_equals((string) $expectedToken, $token)', $src);
    }
}
