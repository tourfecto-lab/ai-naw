<?php

use PHPUnit\Framework\TestCase;

final class DatabaseBackupServiceTest extends TestCase
{
    private string $root;

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/tf-bk-' . bin2hex(random_bytes(4));
        mkdir($this->root, 0777, true);
    }

    protected function tearDown(): void
    {
        foreach (glob($this->root . '/storage/backups/{,.}*', GLOB_BRACE) ?: [] as $f) {
            is_file($f) && @unlink($f);
        }
        @rmdir($this->root . '/storage/backups');
        @rmdir($this->root . '/storage');
        @rmdir($this->root);
    }

    private function writeStatus(array $s): void
    {
        $d = $this->root . '/storage/backups';
        @mkdir($d, 0777, true);
        file_put_contents($d . '/status.json', json_encode($s));
    }

    public function testMissingStatusIsWarn(): void
    {
        $this->assertSame('warn', (new DatabaseBackupService($this->root))->health()['status']);
    }

    public function testFreshIsOkAndOldIsWarn(): void
    {
        $svc = new DatabaseBackupService($this->root);
        $this->writeStatus(['ok' => true, 'at' => time() - 3600, 'size' => 1000]);
        $this->assertSame('ok', $svc->health()['status']);
        $this->writeStatus(['ok' => true, 'at' => time() - 37 * 3600, 'size' => 1000]);
        $this->assertSame('warn', $svc->health()['status']);
    }

    public function testFailedAttemptIsWarn(): void
    {
        $this->writeStatus(['ok' => false, 'at' => time(), 'error' => 'x', 'last_ok_at' => time()]);
        $this->assertSame('warn', (new DatabaseBackupService($this->root))->health()['status']);
    }

    public function testPrunesOldFilesOnly(): void
    {
        $svc = new DatabaseBackupService($this->root);
        $d = $this->root . '/storage/backups';
        mkdir($d, 0777, true);
        file_put_contents("$d/db-old.sql.gz", 'x');
        touch("$d/db-old.sql.gz", time() - 10 * 86400);
        file_put_contents("$d/db-new.sql.gz", 'x');
        $this->assertSame(1, $svc->prune(7));
        $this->assertFileDoesNotExist("$d/db-old.sql.gz");
        $this->assertFileExists("$d/db-new.sql.gz");
        unlink("$d/db-new.sql.gz");
    }

    public function testPhpFallbackProducesGzipDumpAndStatusWithoutSecrets(): void
    {
        $host = getenv('DB_HOST') ?: '127.0.0.1';
        $name = getenv('DB_NAME') ?: 'tourfecto_test';
        $user = getenv('DB_USER') ?: 'root';
        $pass = getenv('DB_PASS') !== false ? getenv('DB_PASS') : '';
        try {
            $pdo = new PDO("mysql:host=$host;dbname=$name;charset=utf8mb4", $user, $pass, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::MYSQL_ATTR_USE_BUFFERED_QUERY => false]);
        } catch (Throwable $e) {
            $this->markTestSkipped('no test DB');
        }
        $svc = new DatabaseBackupService($this->root);
        $r = $svc->run(['host' => $host, 'port' => '3306', 'name' => $name, 'user' => $user, 'pass' => 'SECRETPASS'], 7, '', $pdo);
        $this->assertTrue($r['ok'], json_encode($r));
        $this->assertSame('php', $r['method']);
        $path = $svc->dir() . '/' . $r['file'];
        $this->assertStringContainsString('CREATE TABLE', (string) gzfile($path)[2] . implode('', gzfile($path)));
        $this->assertSame('ok', $svc->health()['status']);
        $this->assertStringNotContainsString('SECRETPASS', file_get_contents($svc->dir() . '/status.json') . $r['file']);
        $this->assertFileExists($svc->dir() . '/.htaccess');
        array_map('unlink', glob($svc->dir() . '/db-*.sql.gz'));
    }

    public function testBadDbNameFailsWithoutLeakingPassword(): void
    {
        $svc = new DatabaseBackupService($this->root);
        $r = $svc->run(['host' => 'h', 'port' => '1', 'name' => 'bad name;', 'user' => 'u', 'pass' => 'SECRETPASS']);
        $this->assertFalse($r['ok']);
        $this->assertStringNotContainsString('SECRETPASS', json_encode($r));
        $this->assertSame('warn', $svc->health()['status']);
    }
}
