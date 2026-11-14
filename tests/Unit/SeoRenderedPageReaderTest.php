<?php
use PHPUnit\Framework\TestCase;
require_once __DIR__ . '/../../app/Services/Seo/SeoRenderedPageReader.php';

final class SeoRenderedPageReaderTest extends TestCase
{
    private $previous;
    protected function setUp(): void { $this->previous = getenv('SEO_JS_RENDER_ENABLED'); putenv('SEO_JS_RENDER_ENABLED=1'); }
    protected function tearDown(): void { $this->previous === false ? putenv('SEO_JS_RENDER_ENABLED') : putenv('SEO_JS_RENDER_ENABLED=' . $this->previous); }
    private function response(array $replace = []): string
    {
        return json_encode(array_replace(['ok'=>true,'http'=>200,'html'=>'<html><h1>Rendered tour</h1></html>',
            'final_url'=>'https://8.8.8.8/tour','headers'=>['x-robots-tag'=>'noindex'],'blocked_requests'=>2], $replace));
    }
    public function testDisabledRenderingDoesNotStartAProcess(): void
    {
        putenv('SEO_JS_RENDER_ENABLED=0');
        $reader = new SeoRenderedPageReader(static function () { throw new LogicException('Must not run'); });
        $this->assertSame('disabled', $reader->read('https://8.8.8.8/tour')['state']);
    }
    public function testValidatedRenderedHtmlRetainsIndexingHeadersAndCoverage(): void
    {
        $reader = new SeoRenderedPageReader(fn () => $this->response());
        $result = $reader->read('https://8.8.8.8/tour');
        $this->assertTrue($result['ok']);
        $this->assertSame('noindex', $result['headers']['x-robots-tag']);
        $this->assertSame(2, $result['blocked_requests']);
    }
    public function testForeignRedirectsAndMalformedOrFailedOutputFallBackHonestly(): void
    {
        foreach (['invalid', $this->response(['final_url'=>'https://1.1.1.1/tour']), $this->response(['http'=>500]), $this->response(['html'=>''])] as $raw) {
            $result = (new SeoRenderedPageReader(static fn () => $raw))->read('https://8.8.8.8/tour');
            $this->assertFalse($result['ok']); $this->assertSame('unavailable', $result['state']);
        }
    }
    public function testCredentialsAreRejectedBeforeStartingTheWorker(): void
    {
        $reader = new SeoRenderedPageReader(static function () { throw new LogicException('Must not run'); });
        $this->assertSame('blocked', $reader->read('https://user:password@8.8.8.8/tour')['state']);
    }
    public function testRealChildProtocolDoesNotInheritApplicationSecrets(): void
    {
        if (!function_exists('proc_open')) $this->markTestSkipped('proc_open unavailable');
        // The stub child is a "#!/usr/bin/env php" script executed directly, which Windows cannot do.
        if (DIRECTORY_SEPARATOR === '\\') $this->markTestSkipped('shebang executables are not supported on Windows');
        $binary = tempnam(sys_get_temp_dir(), 'seo-render-stub-');
        $previousNode = getenv('SEO_JS_RENDER_NODE');
        $previousSecret = getenv('SEO_TEST_PRIVATE_SECRET');
        file_put_contents($binary, '#!/usr/bin/env php' . "\n" . <<<'PHP'
<?php
$request=json_decode(stream_get_contents(STDIN),true);
echo json_encode(['ok'=>getenv('SEO_TEST_PRIVATE_SECRET')===false,'http'=>200,
    'html'=>'<html><h1>Child protocol result</h1></html>',
    'final_url'=>$request['url'],'headers'=>[],'blocked_requests'=>0]);
PHP);
        chmod($binary,0700);
        putenv('SEO_JS_RENDER_NODE='.$binary);putenv('SEO_TEST_PRIVATE_SECRET=fixture-secret');
        try {
            $result=(new SeoRenderedPageReader())->read('https://8.8.8.8/tour');
            $this->assertTrue($result['ok']);
            $this->assertStringContainsString('Child protocol result',$result['html']);
        } finally {
            unlink($binary);
            $previousNode===false?putenv('SEO_JS_RENDER_NODE'):putenv('SEO_JS_RENDER_NODE='.$previousNode);
            $previousSecret===false?putenv('SEO_TEST_PRIVATE_SECRET'):putenv('SEO_TEST_PRIVATE_SECRET='.$previousSecret);
        }
    }
}
