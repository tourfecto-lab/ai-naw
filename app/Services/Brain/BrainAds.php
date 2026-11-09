<?php

/**
 * Tourfecto - العقل الاستراتيجي: توصيات الإعلانات (قراءة بس من توصيات خدمة الإعلانات)
 *
 * خدمة الإعلانات بتحسب لكل حملة نشطة توصية "الخطوة التالية" من بيانات المزامنة الفعلية (ROAS، استغلال الميزانية،
 * ميل CTR) وبتحفظها في ad_recommendations. العقل مابيعيدش الحساب ولا بيعمل مزامنة ولا بيكلم جوجل أو ميتا:
 * بيقرا آخر توصية محفوظة لكل حملة نشطة (آخر 3 أيام، ثقة متوسطة أو عالية، لسه معلّقة) ويحطها في ترتيب الأولويات مع
 * باقي الخدمات (ولو الحساب فيه أكتر من موقع: حملات الموقع ده والحملات من غير موقع بس). ماينفعش يغيّر ميزانية ولا يوقف حملة: ده بيتم من صفحة الإعلانات بموافقة صاحب الشركة.
 */
final class BrainAds
{
    public const ACTIONS = ['decrease_budget', 'pause_campaign', 'increase_budget', 'rotate_creative', 'review_targeting'];
    public const FRESH_DAYS = 3;

    private Database $db;

    public function __construct(?Database $db = null)
    {
        $this->db = $db ?? Database::getInstance();
    }

    /**
     * آخر قراءة لكل حملة نشطة (من آخر 7 أيام، أي توصية حتى "استنى")، عشان قرارات الإعلانات تتقاس قبل وبعد:
     * ROAS (للزيادة)، وCTR واستغلال الميزانية (لتحسين الإعلان والاستهداف). الحملة من غير قراءة حديثة مش بتظهر هنا، فمفيش حكم.
     * @return array{roas:array<int,float>,ctr:array<int,float>,utilization:array<int,float>}|null
     */
    public function metrics(int $uid, ?int $wid = null): ?array
    {
        try {
            $scope = $wid !== null ? ' AND (c.website_id = ? OR c.website_id IS NULL)' : '';
            $rows = $this->db->query("SELECT r.campaign_id, r.signals FROM ad_recommendations r JOIN ad_campaigns c ON c.id = r.campaign_id AND c.user_id = r.user_id
                WHERE r.user_id = ? AND c.status = 'active' AND r.recommendation_date >= DATE_SUB(CURDATE(), INTERVAL 7 DAY)$scope
                ORDER BY r.recommendation_date DESC, r.id DESC", array_merge([$uid], $wid !== null ? [$wid] : []));
        } catch (Throwable $e) {
            return null;
        }
        $out = ['roas' => [], 'ctr' => [], 'utilization' => []];
        $seen = [];
        foreach ($rows ?: [] as $r) {
            $cid = (int) $r['campaign_id'];
            if (isset($seen[$cid])) continue;
            $seen[$cid] = true;
            $sig = json_decode((string) ($r['signals'] ?? ''), true) ?: [];
            foreach (['roas' => 'roas', 'ctr' => 'recent_ctr', 'utilization' => 'budget_utilization_pct'] as $k => $field) {
                if (isset($sig[$field]) && is_numeric($sig[$field])) $out[$k][$cid] = round((float) $sig[$field], 2);
            }
        }
        return $out;
    }

    /** @return array<int,array<string,mixed>>|null null لو الجدول مش متاح */
    public function forCompany(int $uid, ?int $wid = null): ?array
    {
        try {
            $scope = $wid !== null ? ' AND (c.website_id = ? OR c.website_id IS NULL)' : '';
            $in = implode(',', array_fill(0, count(self::ACTIONS), '?'));
            $rows = $this->db->query("SELECT r.campaign_id, c.name, c.currency, r.action, r.confidence, r.reason, r.signals, r.recommendation_date
                FROM ad_recommendations r JOIN ad_campaigns c ON c.id = r.campaign_id AND c.user_id = r.user_id
                WHERE r.user_id = ? AND c.status = 'active' AND r.status = 'pending' AND r.confidence IN ('moderate','high')
                  AND r.recommendation_date >= DATE_SUB(CURDATE(), INTERVAL " . self::FRESH_DAYS . " DAY) AND r.action IN ($in)$scope
                ORDER BY r.recommendation_date DESC, r.id DESC", array_merge([$uid], self::ACTIONS, $wid !== null ? [$wid] : []));
        } catch (Throwable $e) {
            return null;
        }
        $seen = [];
        $out = [];
        foreach ($rows ?: [] as $r) {
            $cid = (int) $r['campaign_id'];
            if (isset($seen[$cid])) continue; // آخر توصية لكل حملة بس
            $seen[$cid] = true;
            $sig = json_decode((string) ($r['signals'] ?? ''), true) ?: [];
            $out[] = ['campaign_id' => $cid, 'name' => (string) $r['name'], 'currency' => (string) ($r['currency'] ?: 'USD'), 'action' => (string) $r['action'],
                'confidence' => (string) $r['confidence'], 'reason' => (string) $r['reason'],
                'roas' => isset($sig['roas']) && is_numeric($sig['roas']) ? round((float) $sig['roas'], 2) : null,
                'ctr' => isset($sig['recent_ctr']) && is_numeric($sig['recent_ctr']) ? round((float) $sig['recent_ctr'], 2) : null,
                'utilization' => isset($sig['budget_utilization_pct']) && is_numeric($sig['budget_utilization_pct']) ? round((float) $sig['budget_utilization_pct'], 2) : null,
                'recent_spend' => isset($sig['recent_spend']) && is_numeric($sig['recent_spend']) ? round((float) $sig['recent_spend'], 2) : null];
        }
        return $out;
    }
}
