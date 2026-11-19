<?php

use PHPUnit\Framework\TestCase;

/** عناوين المواقع اللي العميل بيكتبها (ووردبريس + مثبّت الموصل) ماينفعش توصّل لعناوين داخلية. */
final class ClientUrlSsrfGuardTest extends TestCase
{
    protected function setUp(): void
    {
        if (function_exists('env') && in_array(strtolower((string) env('SSRF_ALLOW_PRIVATE', 'false')), ['1', 'true', 'yes'], true)) {
            $this->markTestSkipped('SSRF_ALLOW_PRIVATE enabled');
        }
    }

    public function testWordPressPublisherBlocksPrivateHosts(): void
    {
        foreach (['http://127.0.0.1', 'http://169.254.169.254', 'http://10.0.0.5', 'http://localhost'] as $site) {
            $r = (new WordPressPublisher())->testConnection($site, 'u', 'p');
            $this->assertFalse($r['success'], $site);
            $this->assertStringContainsString('blocked', (string) $r['error'], $site);
        }
    }

    public function testConnectorInstallerHttpGetBlocksPrivateHosts(): void
    {
        $r = PhpConnectorInstaller::httpGet('http://169.254.169.254/latest/meta-data/');
        $this->assertSame(0, $r['status']);
        $this->assertSame('', $r['body']);
    }

    public function testGhostHostOnPrivateAddressIsBlocked(): void
    {
        $r = (new CmsPublisher())->ghostTest('169.254.169.254', 'abc:deadbeef');
        $this->assertFalse($r['success']);
        $this->assertStringContainsString('blocked', (string) $r['error']);
    }
}
