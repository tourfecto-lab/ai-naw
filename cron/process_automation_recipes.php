<?php

/**
 * Tourfecto - وصفات الأتمتة الجاهزة (cron كل 15 دقيقة من cron/schedule.php → automation_recipes).
 * بيحترم: مفتاح الإيقاف الطارئ، قاطع الأمان، ساعات الهدوء، حد التكرار، القوائم المحظورة.
 * مفيش أي رسالة واتساب/ماسنجر/إنستجرام ولا نشر على Meta/Google.
 * خيار: --dry-run=USER_ID يطبع مين هيتأثر من غير ما يبعت أو يكتب حاجة.
 */

require_once __DIR__ . '/bootstrap.php';

$startedAt = microtime(true);

try {
    if (!class_exists('AutomationRecipeEngine')) {
        fwrite(STDOUT, '[' . date('Y-m-d H:i:s') . "] AutomationRecipeEngine غير موجودة - ارفع الملفات الأول\n");
        exit(0);
    }
    $engine = new AutomationRecipeEngine();
    foreach ($argv ?? [] as $arg) {
        if (strpos($arg, '--dry-run=') === 0) {
            $uid = (int) substr($arg, 10);
            foreach (AutomationRecipeCatalog::keys() as $key) {
                $r = $engine->dryRun($uid, $key);
                fwrite(STDOUT, sprintf("%s: %d هيتنفّذ من %d\n", $key, $r['would_affect'] ?? 0, count($r['items'] ?? [])));
            }
            exit(0);
        }
    }
    $r = $engine->processAll();
    fwrite(STDOUT, sprintf(
        "[%s] Automation recipes: %d حساب، %d اتبعت/اتنفّذ، %d اتخطى، %d اتأجّل، %d فشل، %d وصفة اتوقفت بالقاطع (%dms)\n",
        date('Y-m-d H:i:s'), $r['users'], $r['sent'], $r['skipped'], $r['deferred'], $r['failed'], $r['paused'],
        round((microtime(true) - $startedAt) * 1000)
    ));
} catch (\Throwable $e) {
    fwrite(STDERR, '[' . date('Y-m-d H:i:s') . '] Automation recipes failed: ' . $e->getMessage() . "\n");
    exit(1);
}
