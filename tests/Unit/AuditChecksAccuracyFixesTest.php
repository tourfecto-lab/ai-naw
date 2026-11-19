<?php

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../../app/Services/Seo/AuditChecksService.php';

/** Audit checks that used to report problems on healthy sites (anchor text, canonical order, HTTP→HTTPS). */
final class AuditChecksAccuracyFixesTest extends TestCase
{
    private const CTX = ['url' => 'https://tours.example/', 'origin' => 'https://tours.example', 'host' => 'tours.example', 'headers' => [], 'schema_types' => [], 'body_text' => 'x'];

    /** @param array<string,array{0:int,1:array<string,string>}> $responses url => [status, headers] */
    private function run_(string $html, array $responses = [], ?array &$requested = null): array
    {
        $requested = [];
        $transport = static function (string $url, array $opts, int $maxRedirects) use ($responses, &$requested): array {
            $requested[] = [$url, $maxRedirects];
            [$code, $headers] = $responses[$url] ?? [404, []];
            $raw = "HTTP/1.1 {$code} X\r\n";
            foreach ($headers as $k => $v) {
                $raw .= "{$k}: {$v}\r\n";
            }
            $raw .= "\r\n";
            $withHeaders = !empty($opts[CURLOPT_HEADER]);
            return ['response' => $withHeaders ? $raw : '', 'code' => $code, 'error' => '', 'redirects' => 0, 'header_size' => $withHeaders ? strlen($raw) : 0, 'url' => $url];
        };
        $svc = new AuditChecksService($transport);
        $out = [];
        foreach ($svc->run(self::CTX + ['html' => $html])['findings'] as $f) {
            $out[$f['check_key']] = $f;
        }
        return $out;
    }

    public function testImageAndIconLinksWithAccessibleNamesAreNotGenericAnchors(): void
    {
        $html = '<body><a href="/"><img src="/logo.png" alt="Nile Tours home"></a>'
            . '<a href="https://facebook.com/x" aria-label="Facebook"><svg></svg></a>'
            . '<a href="https://instagram.com/x"><svg><title>Instagram</title></svg></a>'
            . '<a href="/tours"><i class="icon" title="All tours"></i></a></body>';
        $this->assertSame('pass', $this->run_($html)['anchor_text']['status']);

        $bad = $this->run_('<body><a href="/x"><img src="/a.png"></a><a href="/y">Read more</a></body>')['anchor_text'];
        $this->assertSame('warn', $bad['status']);
        $this->assertStringContainsString('2', $bad['message'], 'An image link without alt and a generic text link are both counted');
    }

    public function testCanonicalIsReadWhateverTheAttributeOrder(): void
    {
        $f = $this->run_('<head><link href="https://tours.example/" rel="canonical"></head><body></body>');
        $this->assertSame('pass', $f['canonical_self']['status']);

        $relative = $this->run_('<head><link rel=canonical href="/"></head><body></body>');
        $this->assertSame('pass', $relative['canonical_self']['status'], 'A relative self canonical is the same page');

        $other = $this->run_('<head><link href="https://tours.example/other" rel="canonical"></head><body></body>');
        $this->assertSame('warn', $other['canonical_self']['status']);
    }

    public function testHttpToHttpsRedirectIsReadFromTheRedirectItself(): void
    {
        $direct = $this->run_('<body></body>', ['http://tours.example/' => [301, ['Location' => 'https://tours.example/']]], $requested);
        $this->assertSame('pass', $direct['http_https_redirect']['status']);
        $httpCalls = array_values(array_filter($requested, static fn ($r) => $r[0] === 'http://tours.example/'));
        $this->assertSame([['http://tours.example/', 0]], $httpCalls, 'One request, redirects not followed');

        $twoHops = $this->run_('<body></body>', [
            'http://tours.example/' => [301, ['Location' => 'http://www.tours.example/']],
            'http://www.tours.example/' => [301, ['Location' => 'https://www.tours.example/']],
        ]);
        $this->assertSame('pass', $twoHops['http_https_redirect']['status']);

        $none = $this->run_('<body></body>', ['http://tours.example/' => [200, []]]);
        $this->assertSame('warn', $none['http_https_redirect']['status']);

        $elsewhere = $this->run_('<body></body>', ['http://tours.example/' => [302, ['Location' => 'http://parked.example/']]]);
        $this->assertSame('warn', $elsewhere['http_https_redirect']['status']);
    }
}
