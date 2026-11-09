<?php
/**
 * Tourfecto - التقرير الشهري للعملاء (يوم 1-3 من كل شهر؛ كل عميل مرة واحدة في الشهر بفضل جدول monthly_report_log)
 */
require_once __DIR__ . '/bootstrap.php';
echo json_encode((new MonthlyReportService())->runDue()) . "\n";
