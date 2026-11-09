<?php

/**
 * Tourfecto - نسخة احتياطية يومية لقاعدة البيانات (mysqldump + gzip، أو PHP بحت لو mysqldump مش موجود).
 * الملفات في storage/backups (محمي بـ .htaccess و index) والحالة في status.json للصحة.
 * ماتخزنش أي باسوردات في اسم الملف أو اللوج أو الحالة.
 */
class DatabaseBackupService
{
    public const STALE_HOURS = 36;
    public const DEFAULT_KEEP_DAYS = 7;

    private string $dir;

    public function __construct(string $root)
    {
        $this->dir = rtrim(str_replace('\\', '/', $root), '/') . '/storage/backups';
    }

    public function dir(): string
    {
        return $this->dir;
    }

    /** @param array{host:string,port:string,name:string,user:string,pass:string} $cfg */
    public function run(array $cfg, int $keepDays = self::DEFAULT_KEEP_DAYS, ?string $dumpBinary = null, ?PDO $pdo = null): array
    {
        $started = time();
        try {
            if (!preg_match('/^[A-Za-z0-9_]+$/D', $cfg['name'])) {
                throw new RuntimeException('اسم قاعدة البيانات غير صالح');
            }
            $this->prepareDir();
            $file = $this->dir . '/db-' . date('Ymd-His', $started) . '.sql.gz';
            $method = 'mysqldump';
            $binary = $dumpBinary === null ? $this->findDump() : ($dumpBinary === '' ? null : $dumpBinary);
            $ok = $binary !== null && $this->viaMysqldump($binary, $cfg, $file);
            if (!$ok) {
                @unlink($file);
                $method = 'php';
                $this->viaPhp($pdo ?: $this->connect($cfg), $file);
            }
            $size = (int) @filesize($file);
            if ($size < 20) {
                throw new RuntimeException('الملف الناتج فاضي');
            }
            @chmod($file, 0600);
            $deleted = $this->prune($keepDays);
            $status = ['ok' => true, 'at' => $started, 'file' => basename($file), 'size' => $size, 'method' => $method, 'pruned' => $deleted, 'seconds' => time() - $started];
        } catch (Throwable $e) {
            // رسالة عامة فقط: لا نسجّل تفاصيل قد تحتوي على بيانات اتصال
            $status = ['ok' => false, 'at' => $started, 'error' => mb_substr(preg_replace('/\s+/', ' ', get_class($e) . ': ' . $this->scrub($e->getMessage(), $cfg)), 0, 200)];
        }
        $this->writeStatus($status);
        return $status;
    }

    /** @return array{status:string,message:string} */
    public function health(?int $now = null): array
    {
        $now = $now ?? time();
        $raw = @file_get_contents($this->dir . '/status.json');
        $s = $raw ? json_decode($raw, true) : null;
        if (!is_array($s) || empty($s['at'])) {
            return ['status' => 'warn', 'message' => 'مفيش نسخة احتياطية اتعملت لسه'];
        }
        $lastOk = (int) ($s['last_ok_at'] ?? (!empty($s['ok']) ? $s['at'] : 0));
        if (empty($s['ok'])) {
            return ['status' => 'warn', 'message' => 'آخر محاولة فشلت: ' . ($s['error'] ?? 'غير معروف')];
        }
        $age = $now - $lastOk;
        if ($age > self::STALE_HOURS * 3600) {
            return ['status' => 'warn', 'message' => 'آخر نسخة ناجحة من ' . (int) floor($age / 3600) . ' ساعة'];
        }
        return ['status' => 'ok', 'message' => 'آخر نسخة من ' . (int) floor($age / 3600) . ' ساعة (' . round(($s['size'] ?? 0) / 1048576, 1) . ' MB)'];
    }

    public function prune(int $keepDays): int
    {
        $deleted = 0;
        $limit = time() - max(1, $keepDays) * 86400;
        foreach (glob($this->dir . '/db-*.sql.gz') ?: [] as $f) {
            if (@filemtime($f) < $limit && @unlink($f)) {
                $deleted++;
            }
        }
        return $deleted;
    }

    private function prepareDir(): void
    {
        if (!is_dir($this->dir) && !@mkdir($this->dir, 0700, true) && !is_dir($this->dir)) {
            throw new RuntimeException('تعذر إنشاء فولدر النسخ');
        }
        @file_put_contents($this->dir . '/.htaccess', "Require all denied\nDeny from all\n");
        @file_put_contents($this->dir . '/index.html', '');
    }

    private function writeStatus(array $s): void
    {
        if (!is_dir($this->dir)) {
            return;
        }
        $old = json_decode((string) @file_get_contents($this->dir . '/status.json'), true);
        $s['last_ok_at'] = !empty($s['ok']) ? $s['at'] : (int) ($old['last_ok_at'] ?? (!empty($old['ok']) ? $old['at'] : 0));
        @file_put_contents($this->dir . '/status.json', json_encode($s), LOCK_EX);
    }

    private function scrub(string $m, array $cfg): string
    {
        foreach (['pass', 'user'] as $k) {
            if (($cfg[$k] ?? '') !== '') {
                $m = str_replace($cfg[$k], '***', $m);
            }
        }
        return $m;
    }

    private function findDump(): ?string
    {
        if (!function_exists('proc_open')) {
            return null;
        }
        foreach (['/usr/bin/mysqldump', '/usr/local/bin/mysqldump', '/www/server/mysql/bin/mysqldump', 'mysqldump'] as $b) {
            if ($b[0] !== '/' || is_file($b)) {
                return $b;
            }
        }
        return null;
    }

    private function viaMysqldump(string $binary, array $cfg, string $file): bool
    {
        $cnf = tempnam(sys_get_temp_dir(), 'tfb');
        if ($cnf === false) {
            return false;
        }
        @chmod($cnf, 0600);
        $q = static fn (string $v) => '"' . str_replace(['\\', "\n", "\r", '"'], ['\\\\', '\\n', '\\r', '\\"'], $v) . '"';
        file_put_contents($cnf, "[client]\nhost={$q($cfg['host'])}\nport={$q($cfg['port'])}\nuser={$q($cfg['user'])}\npassword={$q($cfg['pass'])}\n");
        $gz = @gzopen($file, 'wb6');
        try {
            if (!$gz || !function_exists('proc_open')) {
                return false;
            }
            $p = @proc_open([$binary, '--defaults-extra-file=' . $cnf, '--single-transaction', '--quick', '--routines', '--triggers', '--hex-blob', $cfg['name']],
                [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
            if (!is_resource($p)) {
                return false;
            }
            fclose($pipes[0]);
            stream_set_blocking($pipes[2], false);
            while (!feof($pipes[1])) {
                $chunk = fread($pipes[1], 65536);
                if ($chunk === false || ($chunk === '' && feof($pipes[1]))) {
                    break;
                }
                gzwrite($gz, $chunk);
                fread($pipes[2], 8192); // نفضّي stderr عشان ما يتعلقش
            }
            fclose($pipes[1]);
            fclose($pipes[2]);
            return proc_close($p) === 0;
        } finally {
            if ($gz) {
                gzclose($gz);
            }
            @unlink($cnf);
        }
    }

    private function connect(array $cfg): PDO
    {
        return new PDO("mysql:host={$cfg['host']};port={$cfg['port']};dbname={$cfg['name']};charset=utf8mb4", $cfg['user'], $cfg['pass'],
            [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::MYSQL_ATTR_USE_BUFFERED_QUERY => false]);
    }

    /** بديل PHP بحت: CREATE TABLE + INSERT على دفعات (بدون views/triggers) */
    private function viaPhp(PDO $pdo, string $file): void
    {
        $gz = gzopen($file, 'wb6');
        if (!$gz) {
            throw new RuntimeException('تعذر فتح ملف النسخة');
        }
        try {
            gzwrite($gz, "-- Tourfecto PHP dump " . date('c') . "\nSET NAMES utf8mb4;\nSET FOREIGN_KEY_CHECKS=0;\n");
            $tables = $pdo->query("SHOW FULL TABLES WHERE Table_type = 'BASE TABLE'")->fetchAll(PDO::FETCH_NUM);
            foreach ($tables as $row) {
                $t = '`' . str_replace('`', '``', (string) $row[0]) . '`';
                $create = $pdo->query("SHOW CREATE TABLE $t")->fetch(PDO::FETCH_NUM);
                gzwrite($gz, "\nDROP TABLE IF EXISTS $t;\n" . $create[1] . ";\n");
                $st = $pdo->query("SELECT * FROM $t");
                $batch = [];
                while ($r = $st->fetch(PDO::FETCH_NUM)) {
                    $vals = array_map(static fn ($v) => $v === null ? 'NULL' : $pdo->quote((string) $v), $r);
                    $batch[] = '(' . implode(',', $vals) . ')';
                    if (count($batch) >= 200) {
                        gzwrite($gz, "INSERT INTO $t VALUES " . implode(",\n", $batch) . ";\n");
                        $batch = [];
                    }
                }
                if ($batch) {
                    gzwrite($gz, "INSERT INTO $t VALUES " . implode(",\n", $batch) . ";\n");
                }
            }
            gzwrite($gz, "\nSET FOREIGN_KEY_CHECKS=1;\n");
        } finally {
            gzclose($gz);
        }
    }
}
