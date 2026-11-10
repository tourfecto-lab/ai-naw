<?php
/**
 * Tourfecto - تحرير الحجوزات المؤقتة اللي ماتدفعتش (مهلة hold_minutes لكل رحلة) ورجوع المقاعد.
 */
require_once __DIR__ . '/bootstrap.php';
echo json_encode((new TripAvailabilityService())->releaseExpiredHolds()) . "\n";
