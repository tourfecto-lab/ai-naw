<?php
/**
 * Tourfecto - تسويق المنصة بالإيميل (كل 5 دقايق من المنظّم)
 * بيبعت دفعة صغيرة من الرسايل جوه مواعيد العمل وبالحد اليومي، وبيدوّر على إيميلات
 * الشركات اللي مالهاش إيميل في مواقعها.
 */
require_once __DIR__ . '/bootstrap.php';
require_once dirname(__DIR__) . '/app/Services/PlatformGrowth/PlatformOutreachService.php';

try {
    $service = new PlatformOutreachService();
    // التشخيص الأول: الشركة مابيتبعتلهاش غير بعد ما احتياجها يتحدد
    // 20 شركة / 200 ثانية كحد أقصى في الدورة (الدورة كل 5 دقايق): إعادة الفحص بعد أي تحديث بتخلص لوحدها في ساعات
    // موقوف افتراضيًا: الفحص بيسأل Google Places عن كل شركة وبيتحاسب (نوفمبر 2026: ~$108). يتفعّل بـ outreach_google_lookup=1
    $scanned = ((new SystemSettingsService())->get('outreach_google_lookup', '') === '1') ? $service->scan(20, 200) : 0;
    // تنضيف استباقي لطابور الانتظار (فحص RCPT حقيقي) قبل كل دورة إرسال: 8 عناوين كل 5 دقايق كفاية تنضف
    // أي طابور متراكم خلال ساعة أو اتنين، وتقلل نسبة الارتداد قبل ما توقف الإرسال لوحدها
    $result = ['queue_cleaned' => $service->proactiveCleanQueue(8)];
    $result += $service->run();
    // «واقفين في حاجة؟»: متابعة من فتح التقرير ومسجّلش (موقوفة افتراضيًا ومحكومة بنفس حدود الإرسال)
    $result['funnel_followup'] = $service->runFunnelFollowUps();
    $result['scanned'] = $scanned;
    $result['enriched'] = $service->enrich(6, 60);
    // تذكير يومي لكل موظف بالشركات اللي محتاجة متابعة (بعد الساعة 9 الصبح، مرة في اليوم)
    $result['digest'] = (int) date('G') >= 9 ? $service->sendFollowupDigest() : 0;
    (new SystemSettingsService())->set('outreach_last_run', date('Y-m-d H:i:s'));
    echo json_encode($result) . "\n";
} catch (Throwable $e) {
    Logger::error('Platform outreach cron failed', ['error' => $e->getMessage()]);
    echo 'error: ' . $e->getMessage() . "\n";
    exit(1);
}
