<?php
/**
 * Tourfecto - طابور بريد النظام (كل دقيقتين):
 *  1) إعادة إرسال الرسايل المؤجّلة (رد مؤقت من المزوّد / ميزانية الفئة / تبريد) بـ backoff 5/15/45/120 دقيقة، الحرج الأول.
 *  2) إرسال ملخص تنبيهات الأدمن المجمّع (مرة كل admin_mail_batch_minutes، الافتراضي 30 دقيقة).
 * بيشتغل بقفل ملف: لو النسخة اللي قبله لسه شغّالة بيخرج من غير ما يعمل حاجة (مستحيل رسالة تتبعت مرتين).
 */
require_once __DIR__ . '/bootstrap.php';

$lockHandle = @fopen(sys_get_temp_dir() . '/tourfecto_mail_queue.lock', 'c');
if ($lockHandle && !flock($lockHandle, LOCK_EX | LOCK_NB)) {
    echo '[' . date('Y-m-d H:i:s') . "] mail_queue skipped: previous instance still running\n";
    exit(0);
}

$code = 0;
try {
    echo '[' . date('Y-m-d H:i:s') . '] retry: ' . json_encode(MailRetryQueue::processDue(), JSON_UNESCAPED_UNICODE) . "\n";
} catch (Throwable $e) {
    fwrite(STDERR, 'retry: ' . $e->getMessage() . "\n");
    $code = 1;
}
try {
    echo '[' . date('Y-m-d H:i:s') . '] digest: ' . json_encode(AdminMailBatcher::flush(), JSON_UNESCAPED_UNICODE) . "\n";
} catch (Throwable $e) {
    fwrite(STDERR, 'digest: ' . $e->getMessage() . "\n");
    $code = 1;
}
if ($lockHandle) {
    flock($lockHandle, LOCK_UN);
}
exit($code);
