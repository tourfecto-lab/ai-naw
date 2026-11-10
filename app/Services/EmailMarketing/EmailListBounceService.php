<?php

/**
 * Tourfecto - نسبة الارتداد لكل قائمة (تنضيف القوائم)
 * @version 1.0.0
 *
 * الحظر التلقائي لـ hard bounce موجود أصلًا في ContactManagementService::recordDeliveryIssue
 * (بيدخل العنوان email_suppressions ويحوّل المشترك لـ bounced). هنا:
 *   - sweep(): يلحق أي مشترك عنده ارتداد مسجّل في الحملات/الأتمتة بس لسه subscribed
 *     (يتعامل كـ hard bounce → suppression + status = bounced). Idempotent.
 *   - rates(): نسبة المشتركين bounced لكل قائمة، مع تحذير فوق 2% وخطر فوق 5%.
 */
class EmailListBounceService
{
    public const WARN_RATE = 0.02;
    public const FAIL_RATE = 0.05;
    /** قوائم أصغر من كده نسبتها مش ذات معنى */
    public const MIN_LIST_SIZE = 20;

    /** @var object */
    private $db;

    public function __construct($db = null)
    {
        $this->db = $db ?? Database::getInstance();
    }

    public static function severity(float $rate, int $total): string
    {
        if ($total < self::MIN_LIST_SIZE) {
            return 'ok';
        }
        if ($rate >= self::FAIL_RATE) {
            return 'fail';
        }
        return $rate >= self::WARN_RATE ? 'warn' : 'ok';
    }

    /**
     * @param int $userId 0 = كل الحسابات
     * @return array<int,array{user_id:int,list_id:int,name:string,total:int,bounced:int,rate:float,severity:string}>
     */
    public function rates(int $userId = 0): array
    {
        try {
            $rows = $this->db->query(
                "SELECT l.id AS list_id, l.user_id, l.name, COUNT(s.id) AS total, COALESCE(SUM(s.status = 'bounced'), 0) AS bounced
                 FROM email_lists l
                 JOIN email_list_subscriber ls ON ls.list_id = l.id
                 JOIN email_subscribers s ON s.id = ls.subscriber_id AND s.user_id = l.user_id
                 " . ($userId > 0 ? 'WHERE l.user_id = ?' : '') . "
                 GROUP BY l.id, l.user_id, l.name
                 HAVING COUNT(s.id) >= " . self::MIN_LIST_SIZE . "
                 ORDER BY bounced DESC
                 LIMIT 500",
                $userId > 0 ? [$userId] : []
            );
        } catch (\Throwable $e) {
            return [];
        }
        $out = [];
        foreach ($rows as $r) {
            $total = (int) $r['total'];
            $bounced = (int) $r['bounced'];
            $rate = $total > 0 ? $bounced / $total : 0.0;
            $out[] = [
                'user_id' => (int) $r['user_id'], 'list_id' => (int) $r['list_id'], 'name' => (string) $r['name'],
                'total' => $total, 'bounced' => $bounced, 'rate' => round($rate, 4), 'severity' => self::severity($rate, $total),
            ];
        }
        return $out;
    }

    /**
     * يلحق الارتدادات الصلبة اللي ما اتحظرتش: مستلم حملة status=bounced ومشتركه لسه subscribed.
     * @return int عدد العناوين اللي اتحظرت
     */
    public function sweep(int $userId = 0, int $limit = 500): int
    {
        try {
            $rows = $this->db->query(
                "SELECT DISTINCT s.user_id, s.email FROM email_campaign_recipients r
                 JOIN email_campaigns c ON c.id = r.campaign_id
                 JOIN email_subscribers s ON s.id = r.subscriber_id AND s.user_id = c.user_id
                 WHERE r.status = 'bounced' AND s.status = 'subscribed'" . ($userId > 0 ? ' AND c.user_id = ?' : '') . "
                 LIMIT " . max(1, min(2000, $limit)),
                $userId > 0 ? [$userId] : []
            );
        } catch (\Throwable $e) {
            return 0;
        }
        $contacts = new ContactManagementService();
        $n = 0;
        foreach ($rows as $r) {
            try {
                $contacts->recordDeliveryIssue((int) $r['user_id'], (string) $r['email'], 'bounce', 'swept: campaign recipient bounced', false);
                $n++;
            } catch (\Throwable $e) {
                // نكمل الباقي
            }
        }
        return $n;
    }
}
