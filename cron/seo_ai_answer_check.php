<?php
/**
 * اختبار ظهور الشركات في إجابات الذكاء الاصطناعي (شهري لكل موقع، بيتشغل يوميًا بدفعة صغيرة بتغطي المواقع اللي لسه ماتفحصتش الشهر ده).
 * آمن للتكرار: صف واحد لكل (موقع، شهر، مزوّد، سؤال). من حصة الباقة فقط وتحت سقف geo_monthly_budget_usd.
 */
require_once __DIR__ . '/bootstrap.php';

$startedAt = microtime(true);
try {
    $settings = new SystemSettingsService();
    if ($settings->get('geo_enabled') !== '1') { fwrite(STDOUT, "AI answers monthly: not measured (disabled)\n"); exit(0); }
    $db = Database::getInstance();
    SeoGrowthSchema::ensureSchema($db);
    $svc = new AiAnswerMonthlyCheck($db);
    $month = gmdate('Y-m');
    $sites = $db->query("SELECT w.id, w.user_id FROM websites w WHERE NOT EXISTS (SELECT 1 FROM seo_ai_answer_checks c WHERE c.website_id = w.id AND c.month_key = ? AND c.status IN ('complete','pending')) ORDER BY w.id LIMIT 15", [$month]);
    $stats = ['sites' => 0, 'checked' => 0, 'skipped_no_quota' => 0, 'blocked' => 0, 'other' => 0];
    foreach ($sites as $site) {
        if (microtime(true) - $startedAt > 420) break; // الباقي في تشغيلة بكرة
        $uid = (int) $site['user_id'];
        $quota = PlanUsage::quota($uid, 'ai_visibility');
        if (empty($quota['covered']) || ($quota['remaining'] !== null && (int) $quota['remaining'] <= 0 && (int) $quota['limit'] >= 0)) { $stats['skipped_no_quota']++; continue; }
        try {
            $r = $svc->run($uid, (int) $site['id']);
        } catch (Throwable $e) {
            $stats['other']++;
            error_log('[seo_ai_answer_check] website ' . $site['id'] . ': ' . $e->getMessage());
            continue;
        }
        $stats['sites']++;
        $stats['checked'] += $r['checked'];
        if (in_array($r['state'], ['budget_exhausted'], true)) { $stats['blocked']++; break; } // الميزانية مشتركة: مفيش فايدة نكمل
        if ($r['state'] === 'quota_reached') $stats['blocked']++;
    }
    fwrite(STDOUT, sprintf("[%s] AI answers monthly: %d sites, %d answers, %d no-quota, %d blocked, %d errors (%dms)\n", date('Y-m-d H:i:s'), $stats['sites'], $stats['checked'], $stats['skipped_no_quota'], $stats['blocked'], $stats['other'], round((microtime(true) - $startedAt) * 1000)));
    fwrite(STDOUT, AiAnswerMonthlyCheck::healthLine($db) . "\n");
} catch (Throwable $e) {
    fwrite(STDERR, '[' . date('Y-m-d H:i:s') . '] AI answers monthly failed: ' . $e->getMessage() . "\n");
    exit(1);
}
