<?php

/**
 * Tourfecto - رسائل ما بعد الحجز + تنضيف الارتداد (cron).
 * بيشتغل من cron/scheduler.php (cron/schedule.php → email_booking_drip) كل 15 دقيقة.
 * لا يرسل أي حاجة لحساب ما فعّلش الميزة (مقفولة افتراضيًا)، ولا لعنوان محظور/ملغي/مرتد.
 * قبل ما migration 2026_11_10_000001_email_post_booking_drip.sql تتشغّل بيخرج بهدوء.
 */

require_once __DIR__ . '/bootstrap.php';

$startedAt = microtime(true);

try {
    if (!class_exists('EmailPostBookingDripService')) {
        fwrite(STDOUT, '[' . date('Y-m-d H:i:s') . "] EmailPostBookingDripService غير موجودة - ارفع الملفات الأول\n");
        exit(0);
    }
    $swept = class_exists('EmailListBounceService') ? (new EmailListBounceService())->sweep() : 0;
    $r = (new EmailPostBookingDripService())->processDue();
    if (empty($r['ready'])) {
        fwrite(STDOUT, '[' . date('Y-m-d H:i:s') . "] الجداول مش جاهزة - شغّل database/migrations/2026_11_10_000001_email_post_booking_drip.sql\n");
        exit(0);
    }
    fwrite(STDOUT, sprintf(
        "[%s] Booking drip: %d حساب، %d اتبعت، %d اتخطى، %d فشل، %d عنوان مرتد اتحظر (%dms)\n",
        date('Y-m-d H:i:s'), $r['users'], $r['sent'], $r['skipped'], $r['failed'], $swept,
        round((microtime(true) - $startedAt) * 1000)
    ));
} catch (\Throwable $e) {
    fwrite(STDERR, '[' . date('Y-m-d H:i:s') . '] Booking drip failed: ' . $e->getMessage() . "\n");
    exit(1);
}
