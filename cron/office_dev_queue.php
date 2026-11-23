<?php
/**
 * Tourfecto - طابور تذاكر التطوير (المكتب ← الهندسة). للـ coding agent (روتين Claude Code مجدول) والمالك:
 *   php cron/office_dev_queue.php --collect                      يجمّع إشارات جديدة ويفتح تذاكر
 *   php cron/office_dev_queue.php --export                       يكتب storage/office/dev_queue.json + dev_brief.md
 *   php cron/office_dev_queue.php --list                         يطبع التذاكر المفتوحة
 *   php cron/office_dev_queue.php --top                          أعلى تذكرة جاهزة للشغل
 *   php cron/office_dev_queue.php --mark <id> <status> [commit] [branch]   حالات: new triaged in_progress in_review shipped verified wontfix
 * shipped بيعيد فحص جودة الخدمة المربوطة وبيحوّل التذكرة verified لو الدرجة اتحسّنت. التفاصيل والضوابط: docs/ops/OFFICE_DEV_LOOP_AR.md
 */
require_once __DIR__ . '/bootstrap.php';

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}
if (!OfficeDevQueue::available()) {
    fwrite(STDERR, "office tables missing (apply 2026_11_23_000001_admin_office.sql)\n");
    exit(2);
}
$a = array_slice($argv, 1);
$cmd = $a[0] ?? '--export';
switch ($cmd) {
    case '--collect':
        echo 'new tickets: ' . OfficeDevQueue::collect() . "\n";
        break;
    case '--export':
        echo json_encode(OfficeDevQueue::export(), JSON_UNESCAPED_UNICODE) . "\n";
        break;
    case '--list':
        foreach (OfficeDevQueue::list('open') as $t) {
            echo "#{$t['id']} [{$t['severity']}] {$t['status']} {$t['title']}\n";
        }
        break;
    case '--top':
        echo json_encode(OfficeDevQueue::top(), JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT) . "\n";
        break;
    case '--mark':
        if (count($a) < 3) {
            fwrite(STDERR, "usage: --mark <id> <status> [commit] [branch]\n");
            exit(1);
        }
        $r = OfficeDevQueue::setStatus((int) $a[1], $a[2], $a[3] ?? null, $a[4] ?? null);
        echo json_encode($r, JSON_UNESCAPED_UNICODE) . "\n";
        exit(!empty($r['ok']) ? 0 : 1);
    default:
        fwrite(STDERR, "unknown command\n");
        exit(1);
}
