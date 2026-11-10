<?php

/**
 * Tourfecto - إيراد الحملات (تقديري - آخر كليك)
 * @version 1.0.0
 *
 * الإسناد نفسه بيحصل في EmailPlatformBridge (الرابط الموسوم tf_em → الحجز → email_booking_attribution).
 * هنا بس القراءة/التقرير بنفس القواعد:
 *   - حجز واحد بينتسب لحملة واحدة (آخر كليك على رابط موسوم).
 *   - الكليك لازم يكون خلال 7 أيام قبل إنشاء الحجز.
 *   - الحجز لازم يكون متأكد (credited_at) وغير ملغي (reversed_at).
 *   - الإيراد حسب العملة، ومفيش تحويل عملات. الرقم دايمًا بيتعرض بعنوان "تقديري - آخر كليك".
 * كل الاستعلامات محصورة في user_id صاحب الحساب.
 */
class EmailCampaignRevenueService
{
    public const WINDOW_DAYS = 7;
    public const LABEL_EN = 'estimated, last click';
    public const LABEL_AR = 'تقديري - آخر كليك';

    /** @var object */
    private $db;

    public function __construct($db = null)
    {
        $this->db = $db ?? Database::getInstance();
    }

    public static function label(): array
    {
        return ['en' => self::LABEL_EN, 'ar' => self::LABEL_AR, 'window_days' => self::WINDOW_DAYS];
    }

    /**
     * إيراد كل حملة (الأعلى أولًا). حملة بدون حجوزات منسوبة مش بتظهر.
     * @return array<int,array{campaign_id:int,name:string,currency:string,bookings:int,revenue:float}>
     */
    public function perCampaign(int $userId, int $limit = 50): array
    {
        try {
            $rows = $this->db->query(
                "SELECT c.id AS campaign_id, c.name, a.currency, COUNT(*) AS bookings, SUM(a.amount) AS revenue
                 FROM email_booking_attribution a
                 JOIN email_campaigns c ON c.id = a.campaign_id AND c.user_id = a.user_id
                 JOIN bookings b ON b.id = a.booking_id AND b.user_id = a.user_id
                 JOIN email_campaign_recipients r ON r.click_token = a.click_token AND r.campaign_id = c.id
                 WHERE a.user_id = ? AND a.credited_at IS NOT NULL AND a.reversed_at IS NULL
                   AND r.clicked_at IS NOT NULL
                   AND b.created_at <= DATE_ADD(r.clicked_at, INTERVAL " . self::WINDOW_DAYS . " DAY)
                 GROUP BY c.id, c.name, a.currency
                 ORDER BY revenue DESC
                 LIMIT " . max(1, min(200, $limit)),
                [$userId]
            );
        } catch (\Throwable $e) {
            return [];
        }
        return array_map(static function ($r) {
            return [
                'campaign_id' => (int) $r['campaign_id'], 'name' => (string) $r['name'], 'currency' => (string) $r['currency'],
                'bookings' => (int) $r['bookings'], 'revenue' => round((float) $r['revenue'], 2),
            ];
        }, $rows);
    }

    /** إيراد حملة واحدة (لازم تكون بتاعة الحساب). @return array{bookings:int,by_currency:array,label:array} */
    public function forCampaign(int $userId, int $campaignId): array
    {
        $by = [];
        $bookings = 0;
        foreach ($this->perCampaign($userId, 200) as $row) {
            if ($row['campaign_id'] === $campaignId) {
                $by[] = ['currency' => $row['currency'], 'bookings' => $row['bookings'], 'revenue' => $row['revenue']];
                $bookings += $row['bookings'];
            }
        }
        return ['bookings' => $bookings, 'by_currency' => $by, 'label' => self::label()];
    }

    public function summary(int $userId): array
    {
        return ['campaigns' => $this->perCampaign($userId), 'label' => self::label()];
    }
}
