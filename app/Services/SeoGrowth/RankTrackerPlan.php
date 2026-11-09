<?php
require_once __DIR__ . '/../Subscription/BillingPlanCatalog.php';

/**
 * حدود متابعة الترتيب من باقة العميل: عدد الكلمات (seo_rank_keywords) وتكرار الفحص (seo_rank_frequency: daily|weekly).
 * لو الباقة ماكتبتش الحد في features_json بنرجع لافتراضي حسب اسم الباقة.
 */
final class RankTrackerPlan
{
    private const DEFAULTS = [
        'starter' => ['keywords' => 10, 'frequency' => 'weekly'],
        'professional' => ['keywords' => 30, 'frequency' => 'daily'],
        'enterprise' => ['keywords' => 100, 'frequency' => 'daily'],
        'seo-essential' => ['keywords' => 15, 'frequency' => 'weekly'],
        'seo-growth' => ['keywords' => 50, 'frequency' => 'daily'],
        'seo-agency' => ['keywords' => 150, 'frequency' => 'daily'],
    ];
    public const FALLBACK = ['keywords' => 10, 'frequency' => 'weekly'];

    /** @return array{plan_key:string,keywords:int,frequency:string} */
    public static function forUser(int $userId, ?Database $db = null): array
    {
        $db ??= Database::getInstance();
        $owner = (int) ($db->query('SELECT owner_user_id FROM users WHERE id = ? LIMIT 1', [$userId])[0]['owner_user_id'] ?? 0) ?: $userId;
        $sub = class_exists('Subscription') ? Subscription::activeSubscriptionRow($owner) : null;
        $key = (string) ($sub['plan_name'] ?? '');
        $base = self::DEFAULTS[$key] ?? self::FALLBACK;
        $features = [];
        if ($sub) {
            try {
                $row = !empty($sub['plan_id']) ? ($db->query('SELECT * FROM subscription_plans WHERE id = ? LIMIT 1', [(int) $sub['plan_id']])[0] ?? null) : null;
                $features = BillingPlanCatalog::features($row ?: ['plan_code' => $key . '_' . ($sub['plan_type'] ?? 'monthly'), 'features_json' => $sub['plan_features_json'] ?? '{}']);
            } catch (Throwable $e) { $features = []; }
        }
        $n = $features['seo_rank_keywords'] ?? null;
        $freq = $features['seo_rank_frequency'] ?? null;
        return [
            'plan_key' => $key,
            'keywords' => is_numeric($n) && (int) $n > 0 ? min(1000, (int) $n) : $base['keywords'],
            'frequency' => in_array($freq, ['daily', 'weekly'], true) ? $freq : $base['frequency'],
        ];
    }

    /** كام كلمة لسه تقدر تضيفها (مجموع كل أسواق الموقع) */
    public static function remaining(Database $db, int $userId, int $websiteId): int
    {
        $limit = self::forUser($userId, $db)['keywords'];
        $used = (int) ($db->query('SELECT COUNT(*) c FROM tracked_keywords WHERE website_id = ? AND user_id = ?', [$websiteId, $userId])[0]['c'] ?? 0);
        return max(0, $limit - $used);
    }
}
