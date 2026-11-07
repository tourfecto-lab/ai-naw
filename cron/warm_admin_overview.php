<?php
/**
 * Tourfecto - تسخين كاش إحصائيات لوحة الأدمن (كل دقيقتين من المنظّم)
 * استعلامات الـ overview بتاخد ~3.6 ثانية؛ هنا بتتحسب في الخلفية فالأدمن يفتح اللوحة والأرقام جاهزة.
 */
require_once __DIR__ . '/bootstrap.php';

try {
    echo json_encode((new AdminProController())->warmOverviewCache()) . "
";
} catch (Throwable $e) {
    Logger::error('Admin overview warm cron failed', ['error' => $e->getMessage()]);
    echo 'error: ' . $e->getMessage() . "
";
    exit(1);
}
