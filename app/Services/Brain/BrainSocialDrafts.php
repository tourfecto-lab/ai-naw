<?php

/**
 * Tourfecto - العقل الاستراتيجي: مسودات بوستات لرحلة محتاجة حجوزات قبل الموسم
 *
 * القرار promote_peak_{id}: بيجهّز لحد 3 مسودات بوست (زوايا مختلفة) للرحلة من قوالب جاهزة، من غير ذكاء اصطناعي
 * (فمفيش استهلاك من حدود الحساب)، ويحطها في social_posts بحالة draft من غير أي هدف نشر ومن غير جدولة.
 * مفيش حاجة بتتنشر أو بتتجدول من هنا: صاحب الشركة يفتح السوشيال، يراجع ويعدّل، ويختار الحسابات والميعاد بنفسه.
 * النص مابيعدش بسعر أو ميعاد أو "أماكن محدودة" لأن العقل مايعرفش ده. نفس الرحلة مابيتكتبلهاش مسودات تانية قبل 14 يوم.
 * الرحلة لازم تكون بتاعة المستخدم، والموقع بتاعه.
 */
final class BrainSocialDrafts
{
    public const MAX_DRAFTS = 3;
    public const REPEAT_DAYS = 14;
    public const KEY_PATTERN = '/^promote_peak_(\d+)$/';

    private Database $db;

    public function __construct(?Database $db = null)
    {
        $this->db = $db ?? Database::getInstance();
    }

    public static function tripIdFromKey(string $key): ?int
    {
        return preg_match(self::KEY_PATTERN, $key, $m) ? (int) $m[1] : null;
    }

    /** نصوص البوستات: عربي لو اسم الرحلة بحروف عربية، وإلا إنجليزي */
    public static function templates(string $trip): array
    {
        $trip = trim(preg_replace('/\s+/u', ' ', $trip)) ?: '';
        if (preg_match('/\p{Arabic}/u', $trip)) {
            return [
                "✨ {$trip}\nالموسم قرّب، وده وقت حلو تحجز فيه. ابعتلنا رسالة ونرد على كل أسئلتك عن التفاصيل والمواعيد المتاحة.",
                "🌍 بتفكر في {$trip}؟\nقولنا إيه اللي يهمك: البرنامج، أو مدة الرحلة، أو اللي مشمول. هنوضحلك كل حاجة قبل ما تقرر.",
                "📅 احجز {$trip} بدري\nكل ما حجزت بدري، اخترت الميعاد اللي يناسبك براحتك. كلمنا دلوقتي ونجهزلك التفاصيل.",
            ];
        }
        return [
            "✨ {$trip}\nThe season is getting closer, a great time to plan. Send us a message and we will answer all your questions about the details and available dates.",
            "🌍 Thinking about {$trip}?\nTell us what matters to you: the programme, the length, or what is included. We will explain everything before you decide.",
            "📅 Book {$trip} early\nBooking early lets you pick the date that suits you. Message us now and we will prepare the details.",
        ];
    }

    /** @return array{id:int,name:string}|null الرحلة لو بتاعة المستخدم (ولموقعه أو من غير موقع) */
    private function trip(int $uid, int $wid, int $tripId): ?array
    {
        $r = $this->db->query('SELECT id, name FROM crm_products WHERE id = ? AND user_id = ? AND (website_id IS NULL OR website_id = ?) LIMIT 1', [$tripId, $uid, $wid])[0] ?? null;
        return $r && trim((string) $r['name']) !== '' ? ['id' => (int) $r['id'], 'name' => (string) $r['name']] : null;
    }

    /** مسودات الرحلة الحديثة (نفس النص بالظبط، لسه مسودة) */
    private function existing(int $uid, int $wid, array $texts): array
    {
        $found = [];
        foreach ($texts as $t) {
            $n = (int) ($this->db->query("SELECT COUNT(*) AS c FROM social_posts WHERE user_id = ? AND website_id = ? AND status = 'draft' AND content = ?
                AND created_at > DATE_SUB(NOW(), INTERVAL " . self::REPEAT_DAYS . " DAY)", [$uid, $wid, $t])[0]['c'] ?? 0);
            if ($n > 0) $found[$t] = true;
        }
        return $found;
    }

    public function preview(int $uid, int $wid, string $key): array
    {
        $base = ['action' => 'social_drafts', 'without_draft' => 0, 'not_on_google' => 0, 'ready_drafts' => 0, 'will_draft' => 0, 'ai_calls_max' => 0, 'publishes' => false, 'review_url' => '/social'];
        $tripId = self::tripIdFromKey($key);
        $trip = $tripId ? $this->trip($uid, $wid, $tripId) : null;
        if (!$trip) return $base;
        $texts = self::templates($trip['name']);
        $have = $this->existing($uid, $wid, $texts);
        return ['without_draft' => count($texts) - count($have), 'ready_drafts' => count($have), 'will_draft' => count($texts) - count($have), 'trip_name' => $trip['name']] + $base;
    }

    /** يكتب المسودات الناقصة. مابينشرش ومابيجدولش. */
    public function run(int $uid, int $wid, string $key): array
    {
        $tripId = self::tripIdFromKey($key);
        $trip = $tripId ? $this->trip($uid, $wid, $tripId) : null;
        if (!$trip) throw new InvalidArgumentException('Trip not found');
        $lock = 'tourfecto:brain-social:' . $uid;
        if ((int) ($this->db->query('SELECT GET_LOCK(?, 0) AS l', [$lock])[0]['l'] ?? 0) !== 1) throw new RuntimeException('busy');
        try {
            $texts = self::templates($trip['name']);
            $have = $this->existing($uid, $wid, $texts);
            $drafted = 0;
            $skipped = 0;
            foreach ($texts as $t) {
                if (isset($have[$t])) continue;
                try {
                    $this->db->query("INSERT INTO social_posts (user_id, website_id, content, media_item_id, hashtags, status)
                        VALUES (?, ?, ?, NULL, NULL, 'draft')", [$uid, $wid, $t]);
                    $drafted++;
                } catch (Throwable $e) {
                    $skipped++;
                }
            }
            return ['drafted' => $drafted, 'skipped' => $skipped] + $this->preview($uid, $wid, $key);
        } finally {
            $this->db->query('SELECT RELEASE_LOCK(?)', [$lock]);
        }
    }
}
