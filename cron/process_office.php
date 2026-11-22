<?php
/**
 * Tourfecto - المكتب (Office): بيشغّل الموظفين الافتراضيين (كل 30 دقيقة).
 * كل موظف بيقرا بيانات المنصة (قواعد بس، من غير AI) ويسجّل مهام جديدة جوه ساعات شغله وحصته اليومية من غير تكرار.
 * الإجراءات الآمنة بس (داخلية، من غير رسايل ولا تكلفة) للموظف على مستوى "ضمن حدود" بتتنفذ تلقائيًا بحد يومي؛ أي حاجة تانية بتستنى موافقة الأدمن.
 * قبل تطبيق migration المكتب (2026_11_23_000001) بيخرج بهدوء. بيشتغل بقفل ملف (مايشتغلش نسختين مع بعض).
 * يدويًا: php cron/process_office.php [--force] [--only=seo]
 */
require_once __DIR__ . '/bootstrap.php';

$lockHandle = @fopen(sys_get_temp_dir() . '/tourfecto_office.lock', 'c');
if ($lockHandle && !flock($lockHandle, LOCK_EX | LOCK_NB)) {
    echo '[' . date('Y-m-d H:i:s') . "] office skipped: previous instance still running\n";
    exit(0);
}

$opt = ['force' => in_array('--force', $argv ?? [], true)];
foreach ($argv ?? [] as $a) {
    if (strpos($a, '--only=') === 0) {
        $opt['only'] = substr($a, 7);
    }
}

$code = 0;
try {
    $res = OfficeTaskEngine::run($opt);
    echo '[' . date('Y-m-d H:i:s') . '] office: ' . json_encode($res, JSON_UNESCAPED_UNICODE) . "\n";
} catch (Throwable $e) {
    fwrite(STDERR, 'office: ' . $e->getMessage() . "\n");
    $code = 1;
}
if ($lockHandle) {
    flock($lockHandle, LOCK_UN);
}
exit($code);
