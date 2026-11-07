<?php

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../../app/Services/Seo/SeoUrlResolver.php';
require_once __DIR__ . '/../../app/Services/Seo/SeoRobotsPolicy.php';
require_once __DIR__ . '/../../app/Services/Seo/SeoIndexability.php';
require_once __DIR__ . '/../../app/Services/AutoFix/PageContext.php';
require_once __DIR__ . '/../../app/Controllers/WebsiteOptimizerController.php';

final class SeoTechnicalReliabilityTest extends TestCase
{
    /** @dataProvider references */
    public function testRelativeReferencesKeepCorrectPageIdentity(string $reference, ?string $expected): void
    {
        $this->assertSame($expected, SeoUrlResolver::resolve('https://travel.test:8443/tours/cairo.html?old=1', $reference));
    }

    public static function references(): array
    {
        return [
            ['booking.html', 'https://travel.test:8443/tours/booking.html'],
            ['../booking.html', 'https://travel.test:8443/booking.html'],
            ['./a/../booking.html', 'https://travel.test:8443/tours/booking.html'],
            ['//cdn.test/a.jpg', 'https://cdn.test/a.jpg'],
            ['?id=12&language=en', 'https://travel.test:8443/tours/cairo.html?id=12&language=en'],
            ['#details', 'https://travel.test:8443/tours/cairo.html?old=1#details'],
            ['/tour.php?id=12&amp;lang=en', 'https://travel.test:8443/tour.php?id=12&lang=en'],
            ['https://other.test/a/../tour', 'https://other.test/tour'],
            ['javascript:alert(1)', null], ['data:text/plain,test', null],
            ['https://user:pass@travel.test/path', null], ["/path\nheader", null],
        ];
    }

    /** @dataProvider robotsCases */
    public function testRobotsUsesApplicableGroupsAndLongestRules(string $body, string $agent, string $path, bool $allowed): void
    {
        $this->assertSame($allowed, SeoRobotsPolicy::access($body, $agent, 'https://travel.test' . $path)['allowed']);
    }

    public static function robotsCases(): array
    {
        return [
            ["User-agent: *\nDisallow: /", 'OAI-SearchBot', '/tours', false],
            ["User-agent: GPTBot\nUser-agent: OAI-SearchBot\n# grouped bots\nDisallow: /", 'OAI-SearchBot', '/', false],
            ["User-agent: *\nDisallow: /\nUser-agent: Googlebot\nAllow: /", 'Googlebot', '/tours', true],
            ["User-agent: *\nDisallow: /private\nAllow: /private/public", 'Googlebot', '/private/public/a', true],
            ["User-agent: *\nDisallow: /same\nAllow: /same", 'Googlebot', '/same', true],
            ["User-agent: *\nDisallow: /*?sort=*$", 'Googlebot', '/tours?sort=price', false],
            ["User-agent: *\nDisallow: /tour$", 'Googlebot', '/tours', true],
            ["User-agent: Googlebot\nDisallow: /one\nUser-agent: Googlebot\nDisallow: /two", 'Googlebot', '/two', false],
            ["User-agent: *\nDisallow:", 'Googlebot', '/', true],
            ["User-agent: *\nDisallow: /%7Etour", 'Googlebot', '/~tour', false],
            ["User-agent: *\nDisallow: /a%2fb", 'Googlebot', '/a/b', true],
        ];
    }

    /** @dataProvider indexingCases */
    public function testIndexabilityCombinesApplicableMetaAndHeaders(string $html, array $headers, bool $noindex, bool $nofollow): void
    {
        $result = SeoIndexability::inspect($html, $headers);
        $this->assertSame($noindex, $result['noindex']);
        $this->assertSame($nofollow, $result['nofollow']);
    }

    public static function indexingCases(): array
    {
        return [
            ['<meta content="noindex" name="robots">', [], true, false],
            ['<meta content="NONE" NAME="Googlebot">', [], true, true],
            ['<meta content="index, follow" name="robots">', ['X-Robots-Tag' => 'noindex'], true, false],
            ['', ['x-robots-tag' => ['googlebot: noindex', 'nofollow']], true, true],
            ['', ['X-Robots-Tag' => 'bingbot: noindex, nofollow'], false, false],
            ['', ['X-Robots-Tag' => 'bingbot: noindex, googlebot: nofollow'], false, true],
            ['', ['X-Robots-Tag' => "bingbot: nofollow\nnoindex"], true, false],
            ['<meta name="robots" content="index"><meta name="googlebot" content="noindex">', [], true, false],
            ['<meta name="bingbot" content="noindex">', [], false, false],
        ];
    }

    public function testInformationalChecksCannotHideCriticalIndexingBlocker(): void
    {
        $controller = (new ReflectionClass(WebsiteOptimizerController::class))->newInstanceWithoutConstructor();
        $method = new ReflectionMethod($controller, 'calculateScore');
        $finding = static fn ($status, $severity = 'info') => ['status' => $status, 'severity' => $severity, 'category' => 'seo'];
        $findings = array_fill(0, 89, $finding('pass'));
        $findings[] = $finding('fail', 'critical');
        $this->assertLessThan(50, $method->invoke($controller, $findings));
        $plain = [$finding('pass'), $finding('fail', 'medium')];
        $this->assertSame($method->invoke($controller, $plain), $method->invoke($controller, array_merge($plain, array_fill(0, 100, $finding('info')))));
    }

    public function testDiscoveryIncludesLinksBeyondTheEightDisplayLinksAndHonorsBase(): void
    {
        $links = '';
        for ($i = 1; $i <= 15; $i++) $links .= '<a href="tour.php?id=' . $i . '">Tour ' . $i . '</a>';
        $reader = new class($links) extends PageContext {
            private string $links;
            public function __construct(string $links) { $this->links = $links; }
            protected function isSafe(string $url): bool { return true; }
            protected function isImage(string $url): bool { return false; }
            protected function get(string $url, bool $withBody, string $method = 'GET'): array {
                return ['http' => 200, 'error' => null, 'headers' => ['x-robots-tag' => 'googlebot: noindex'], 'final_url' => $url, 'body' => '<html><head><base href="/travel/"><title>Tours</title></head><body>' . $this->links . '</body></html>'];
            }
        };
        $page = $reader->fetch('https://travel.test/tours/cairo.html');
        $this->assertTrue($page['ok']);
        $this->assertCount(8, $page['links']);
        $this->assertCount(15, $page['discovery_links']);
        $this->assertContains('https://travel.test/travel/tour.php?id=15', $page['discovery_links']);
        $this->assertStringContainsString('noindex', $page['robots']);
    }

    public function testBasePageTransportBlocksPrivateDestinationBeforeAnyHttpRequest(): void
    {
        $before = getenv('SSRF_ALLOW_PRIVATE');
        putenv('SSRF_ALLOW_PRIVATE=false');
        try {
            $reader = new class extends PageContext {
                public function probe(string $url): array { return $this->get($url, true); }
            };
            $response = $reader->probe('http://127.0.0.1/private');
            $this->assertSame(0, $response['http']);
            $this->assertSame('', $response['body']);
            $this->assertStringStartsWith('blocked:', $response['error_detail']);
        } finally { $before === false ? putenv('SSRF_ALLOW_PRIVATE') : putenv('SSRF_ALLOW_PRIVATE=' . $before); }
    }
}
