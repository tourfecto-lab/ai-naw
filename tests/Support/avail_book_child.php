<?php
// Child process for TripAvailabilityTest::testConcurrentBookingsNeverOversell.
// argv: userId productId date barrierUnixFloat
require_once dirname(__DIR__, 2) . '/cron/bootstrap.php';
[, $uid, $pid, $date, $barrier] = $argv;
while (microtime(true) < (float) $barrier) {
    usleep(500);
}
try {
    (new BookingEngine())->createBooking((int) $uid, [
        'product_id' => (int) $pid, 'start_date' => $date, 'customer_name' => 'Child ' . getmypid(),
        'adults_count' => 1, 'children_count' => 0, 'source' => 'website',
    ]);
    echo 'OK';
} catch (Throwable $e) {
    echo 'FAIL:' . $e->getMessage();
}
