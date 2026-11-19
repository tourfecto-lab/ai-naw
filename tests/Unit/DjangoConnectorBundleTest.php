<?php

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../../app/Services/AutoFix/DjangoConnectorBundle.php';

final class DjangoConnectorBundleTest extends TestCase
{
    private string $source;
    private const PREFIX = 'tourfecto-django-connector/';

    protected function setUp(): void
    {
        $this->source = sys_get_temp_dir() . '/tf-django-' . bin2hex(random_bytes(8));
        mkdir($this->source, 0700);
        foreach (DjangoConnectorBundle::SOURCE_FILES as $name) {
            $path = $this->source . '/' . $name;
            if (!is_dir(dirname($path))) mkdir(dirname($path), 0700, true);
            file_put_contents($path, 'Reviewed source: ' . $name . "\n");
        }
    }

    protected function tearDown(): void
    {
        $remove = static function (string $path) use (&$remove): void {
            if (is_link($path) || is_file($path)) { unlink($path); return; }
            foreach (scandir($path) ?: [] as $name) if ($name !== '.' && $name !== '..') $remove($path . '/' . $name);
            rmdir($path);
        };
        $remove($this->source);
    }

    private function files(int $websiteId = 42): array
    {
        return DjangoConnectorBundle::files($websiteId, 'https://tourfecto.example/platform/', 'https://www.colona.example/en/', $this->source);
    }

    public function testBundleContainsOnlyAllowlistedRuntimeAndSiteSpecificConfiguration(): void
    {
        file_put_contents($this->source . '/.env', 'PROVIDER_SECRET=never ship');
        mkdir($this->source . '/tests');
        file_put_contents($this->source . '/tests/test_private.py', 'Never ship tests');
        mkdir($this->source . '/tourfecto_connector/__pycache__');
        file_put_contents($this->source . '/tourfecto_connector/__pycache__/private.pyc', 'Never ship bytecode');
        $files = $this->files();
        $this->assertCount(count(DjangoConnectorBundle::SOURCE_FILES) + 3, $files);
        foreach (DjangoConnectorBundle::SOURCE_FILES as $name) $this->assertArrayHasKey(self::PREFIX . $name, $files);
        foreach (array_keys($files) as $name) {
            $this->assertStringNotContainsString('.env', $name);
            $this->assertStringNotContainsString('__pycache__', $name);
            $this->assertStringNotContainsString('/tests/', $name);
        }
        $config = json_decode($files[self::PREFIX . 'tourfecto-settings.example.json'], true, 512, JSON_THROW_ON_ERROR)['TOURFECTO_SEO'];
        $this->assertSame('https://www.colona.example', $config['SITE_URL']);
        $this->assertSame('https://tourfecto.example/platform/index.php?__tf_api=%2Fapi%2Fedge%2Frules', $config['RULES_URL']);
        $this->assertSame(42, EdgeRules::parseToken($config['TOKEN']));
        $this->assertFalse($config['GUIDES_ENABLED']);
        $this->assertSame('tourfecto', $config['CACHE_ALIAS']);
        $this->assertSame('', $config['ARTICLE_TEMPLATE']);
        $this->assertSame('', $config['INDEX_TEMPLATE']);
        $this->assertStringContainsString('outside the public web root', $files[self::PREFIX . 'INSTALL-SITE.md']);
        $this->assertStringContainsString("CACHES['tourfecto']", $files[self::PREFIX . 'INSTALL-SITE.md']);
        if (defined('ENCRYPTION_KEY')) foreach ($files as $bytes) $this->assertStringNotContainsString((string) ENCRYPTION_KEY, $bytes);
    }

    public function testTokensAreBoundToTheOwnedWebsiteAndAreNeverCopiedBetweenSites(): void
    {
        $first = json_decode($this->files(42)[self::PREFIX . 'tourfecto-settings.example.json'], true)['TOURFECTO_SEO'];
        $other = json_decode($this->files(43)[self::PREFIX . 'tourfecto-settings.example.json'], true)['TOURFECTO_SEO'];
        $this->assertNotSame($first['TOKEN'], $other['TOKEN']);
        $this->assertSame(43, EdgeRules::parseToken($other['TOKEN']));
        $this->assertSame($first['SITE_URL'], $other['SITE_URL']);
    }

    public function testChecksumsCoverEveryProductionAndGeneratedFileExceptTheChecksumItself(): void
    {
        $files = $this->files();
        $lines = array_filter(explode("\n", $files[self::PREFIX . 'SHA256SUMS.txt']));
        $this->assertCount(count($files) - 1, $lines);
        foreach ($lines as $line) {
            [$hash, $name] = explode('  ', $line, 2);
            $this->assertSame(hash('sha256', $files[self::PREFIX . $name]), $hash);
        }
    }

    public function testArchiveOpensWithAStandardZipReaderAndIsReproducible(): void
    {
        if (!class_exists('ZipArchive')) $this->markTestSkipped('ZIP interoperability check requires the optional ZIP extension.');
        $files = $this->files();
        $archive = DjangoConnectorBundle::archive($files);
        $this->assertSame($archive, DjangoConnectorBundle::archive(array_reverse($files, true)));
        $path = $this->source . '/archive.zip';
        file_put_contents($path, $archive);
        $zip = new ZipArchive();
        $this->assertTrue($zip->open($path, ZipArchive::CHECKCONS));
        $this->assertSame(count($files), $zip->numFiles);
        foreach ($files as $name => $bytes) $this->assertSame($bytes, $zip->getFromName($name));
        $zip->close();
    }

    public function testMissingSourceFailsClosedInsteadOfDownloadingAnIncompleteInstallation(): void
    {
        unlink($this->source . '/tourfecto_connector/apps.py');
        $this->expectException(RuntimeException::class);
        $this->files();
    }

    public function testSymlinkedSourceCannotLeakAnUnrelatedLocalFile(): void
    {
        unlink($this->source . '/tourfecto_connector/apps.py');
        file_put_contents($this->source . '/private-secret', 'must never be packaged');
        if (!@symlink($this->source . '/private-secret', $this->source . '/tourfecto_connector/apps.py')) {
            $this->markTestSkipped('symlink() غير مسموح هنا (ويندوز من غير صلاحية Developer Mode/admin)');
        }
        $this->expectException(RuntimeException::class);
        $this->files();
    }

    public function testSymlinkedParentDirectoryIsRejectedEvenIfItsTargetRemainsInsideThePackage(): void
    {
        rename($this->source . '/tourfecto_connector/management', $this->source . '/actual-management');
        if (!@symlink($this->source . '/actual-management', $this->source . '/tourfecto_connector/management')) {
            $this->markTestSkipped('symlink() غير مسموح هنا (ويندوز من غير صلاحية Developer Mode/admin)');
        }
        $this->expectException(RuntimeException::class);
        $this->files();
    }

    public function testOversizedSourceIsRejectedBeforeCreatingTheArchive(): void
    {
        file_put_contents($this->source . '/README.md', str_repeat('x', 262145));
        $this->expectException(RuntimeException::class);
        $this->files();
    }

    public function testArchiveRejectsTraversalAbsoluteHiddenAndBackslashNames(): void
    {
        foreach (['../escape.py', '/absolute.py', 'tourfecto-django-connector/../escape.py', 'tourfecto-django-connector/.env', 'tourfecto-django-connector/a\\escape.py'] as $name) {
            try {
                DjangoConnectorBundle::archive([$name => 'x']);
                $this->fail('Unsafe entry accepted: ' . $name);
            } catch (InvalidArgumentException $e) {
                $this->assertNotSame('', $e->getMessage());
            }
        }
    }

    public function testInvalidOrInsecureConfigurationDoesNotGenerateACustomerDownload(): void
    {
        foreach (['http://example.com', 'https://user:secret@example.com', 'https://example.com?secret=x', 'https://example.com/#fragment', "https://example.com/\r\nInjected: yes", 'https://localhost', 'https://127.0.0.1', 'https://192.168.0.1', 'https://example.com:8443', 'https://site.local', 'https://site.localhost', 'https://site.internal'] as $site) {
            try {
                DjangoConnectorBundle::files(42, 'https://tourfecto.example', $site, $this->source);
                $this->fail('Invalid configuration accepted: ' . $site);
            } catch (InvalidArgumentException $e) {
                $this->assertNotSame('', $e->getMessage());
            }
        }
        $this->expectException(InvalidArgumentException::class);
        DjangoConnectorBundle::files(0, 'https://tourfecto.example', 'https://example.com', $this->source);
    }

    public function testPlatformPortMustAlsoMatchTheDjangoHttpsDeploymentPolicy(): void
    {
        $this->expectException(InvalidArgumentException::class);
        DjangoConnectorBundle::files(42, 'https://tourfecto.example:8443', 'https://example.com', $this->source);
    }

    public function testAnAbsentOrEmptyGlobalKeyCannotCreateAnArchiveWithTheKnownFallbackSecret(): void
    {
        foreach (['', "define('ENCRYPTION_KEY', '');"] as $configuration) {
            $script = $configuration . 'require ' . var_export(realpath(__DIR__ . '/../../app/Services/AutoFix/DjangoConnectorBundle.php'), true) . ';'
                . 'try { DjangoConnectorBundle::files(42,"https://platform.example","https://site.example"); echo "UNSAFE"; exit(1); }'
                . 'catch (RuntimeException $e) { echo "missing-key-refused"; }';
            $pipes = [];
            $process = proc_open([PHP_BINARY, '-n', '-r', $script], [['pipe', 'r'], ['pipe', 'w'], ['pipe', 'w']], $pipes);
            $this->assertIsResource($process);
            fclose($pipes[0]);
            $output = stream_get_contents($pipes[1]);
            $errors = stream_get_contents($pipes[2]);
            fclose($pipes[1]);
            fclose($pipes[2]);
            $this->assertSame(0, proc_close($process));
            $this->assertSame('missing-key-refused', $output);
            $this->assertSame('', $errors);
        }
    }
}
