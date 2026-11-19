<?php

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../../app/Services/Seo/SeoUrlResolver.php';
require_once __DIR__ . '/../../app/Services/SeoProfessional/SeoTechnicalGraph.php';
require_once __DIR__ . '/../../app/Services/SeoExpert/SeoDiscoveryService.php';

/** sitemap.xml.gz is a format Google accepts; discovery and the audit used to call it "invalid". */
final class SeoGzipSitemapTest extends TestCase
{
    private const XML = '<?xml version="1.0" encoding="UTF-8"?><urlset xmlns="http://www.sitemaps.org/schemas/sitemap/0.9">'
        . '<url><loc>https://gz-site.example/tours/nile</loc></url><url><loc>https://gz-site.example/tours/aswan</loc></url></urlset>';

    protected function setUp(): void
    {
        if (!function_exists('gzencode')) {
            $this->markTestSkipped('zlib is required');
        }
    }

    public function testGzippedSitemapIsReadByDiscoveryAndTheAudit(): void
    {
        if (!class_exists('WordPressConnector')) {
            $this->markTestSkipped('WordPressConnector (host comparison) is not autoloadable here');
        }
        $parsed = SeoDiscoveryService::parseSitemap(gzencode(self::XML), 'https://gz-site.example/');
        $this->assertTrue($parsed['valid']);
        $this->assertSame(['https://gz-site.example/tours/nile', 'https://gz-site.example/tours/aswan'], $parsed['pages']);

        $graph = SeoTechnicalGraph::sitemap(gzencode(self::XML));
        $this->assertSame('valid', $graph['state']);
        $this->assertCount(2, $graph['pages']);
    }

    public function testPlainXmlIsUnchangedAndBrokenOrOversizedGzipIsRejected(): void
    {
        $this->assertSame(self::XML, SeoTechnicalGraph::sitemapXml(self::XML));
        $this->assertNull(SeoTechnicalGraph::sitemapXml("\x1f\x8bnot really gzip"));

        // ~3MB after decompression, a few KB compressed: refused before parsing
        $bomb = gzencode('<urlset>' . str_repeat('<url><loc>https://gz-site.example/a</loc></url>', 70000) . '</urlset>', 9);
        $this->assertLessThan(200000, strlen($bomb));
        $this->assertNull(SeoTechnicalGraph::sitemapXml($bomb));
        $this->assertSame('invalid', SeoTechnicalGraph::sitemap($bomb)['state']);
    }
}
