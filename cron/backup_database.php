<?php
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
require_once __DIR__ . '/bootstrap.php';

$val = static function (string $k, string $d = '') { $v = getenv($k); return $v !== false ? (string) $v : (defined($k) ? (string) constant($k) : $d); };
$cfg = ['host' => $val('DB_HOST', '127.0.0.1'), 'port' => $val('DB_PORT', '3306'), 'name' => $val('DB_NAME'), 'user' => $val('DB_USER'), 'pass' => $val('DB_PASS', $val('DB_PASSWORD'))];
$keep = max(1, (int) ($val('BACKUP_KEEP_DAYS', '7')));
$r = (new DatabaseBackupService(ROOT_PATH))->run($cfg, $keep);
echo ($r['ok'] ? 'backup ok: ' . $r['file'] . ' (' . $r['method'] . ', ' . $r['size'] . " bytes)\n" : 'backup FAILED: ' . $r['error'] . "\n");
exit($r['ok'] ? 0 : 1);
