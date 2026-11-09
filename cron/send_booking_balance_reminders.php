<?php
/**
 * Tourfecto - تذكير العملاء بالمبلغ المتبقي على الحجز (مرة يوميًا). كل مرحلة (قبل بـ3 أيام / يوم الاستحقاق / فات الميعاد) بتتبعت مرة واحدة بس.
 */
require_once __DIR__ . '/bootstrap.php';
echo json_encode((new BookingMoneyService())->runBalanceReminders()) . "\n";
