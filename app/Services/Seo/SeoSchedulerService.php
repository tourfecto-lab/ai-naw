<?php

/**
 * Tourfecto - SEO Scheduler Service (جدولة إعادة التدقيق والفهرسة)
 * @version 1.0.0
 *
 * بيكمّل "التنفيذ التلقائي" بجدولة دورية من غير تدخل يدوي:
 * - إعادة فهرسة (IndexNow): كل فترة بنبعت الصفحة الرئيسية + sitemap لمحركات
 *   البحث عشان أي تعديل جديد يتفهرس من غير ما العميل يضغط أي زرار.
 * - إعادة تدقيق: حسب التكرار المختار لكل موقع (daily/weekly/monthly) بنعيد
 *   فحص الموقع وبنطبّق الإصلاحات الجديدة تلقائيًا.
 *
 * السكربت cron/auto_seo_scheduler.php بينادي الدوال دي، والجزء الثقيل
 * (إعادة التدقيق) بيتحط في طابور المهام العادي مش في نفس الـ request.
 */
class SeoSchedulerService
{
    /** @var Database */
    private $db;

    /** عدد أيام انتظار بين كل إعادة فهرسة (IndexNow) لنفس الموقع */
    private const REINDEX_INTERVAL_DAYS = 1;

    public function __construct(Database $db)
    {
        $this->db = $db;
    }

    /**
     * المواقع المستحقة لإعادة الفهرسة (IndexNow مفعّل + مفتاح موجود + مرّ وقت كافٍ).
     * @return array قائمة صفوف المواقع (id, main_url, indexnow_key)
     */
    public function reindexDueSites(int $limit = 100): array
    {
        // بعد فشل نستنى FAILURE_BACKOFF_HOURS قبل ما نحاول تاني (بدل ما نضرب كل ساعة بلا فايدة)
        $backoff = $this->hasHealthColumns()
            ? " AND (indexnow_last_error_at IS NULL OR indexnow_last_error_at <= DATE_SUB(NOW(), INTERVAL " . self::FAILURE_BACKOFF_HOURS . " HOUR))"
            : '';
        return $this->db->query(
            "SELECT id, user_id, main_url, indexnow_key FROM websites
             WHERE is_connected = 1 AND indexnow_enabled = 1
               AND indexnow_key IS NOT NULL AND indexnow_key <> ''
               AND (last_indexnow_at IS NULL OR last_indexnow_at <= DATE_SUB(NOW(), INTERVAL ? DAY))
               {$backoff}
             ORDER BY last_indexnow_at ASC
             LIMIT ?",
            [self::REINDEX_INTERVAL_DAYS, $limit]
        );
    }

    /**
     * إعادة فهرسة موقع واحد (الصفحة الرئيسية + sitemap) وتحديث last_indexnow_at.
     * @return array ['success'=>bool, 'status'=>?int, 'submitted'=>?int]
     */
    public function reindexSite(array $site): array
    {
        $host = parse_url((string) ($site['main_url'] ?? ''), PHP_URL_HOST);
        if (!$host) {
            $this->recordReindexResult($site, ['success' => false, 'error' => 'invalid main_url']);
            return ['success' => false, 'error' => 'invalid main_url'];
        }

        // IndexNow بياخد روابط صفحات بس (الـ sitemap بيتعرف من robots.txt/Search Console مش من هنا)
        $base = rtrim((string) $site['main_url'], '/');
        $urls = [$base . '/'];

        $service = new IndexNowService();
        $result = $service->submitUrls($host, (string) $site['indexnow_key'], $urls);

        if (!empty($result['success'])) {
            $this->db->exec("UPDATE websites SET last_indexnow_at = NOW() WHERE id = ?", [$site['id']]);
        }
        $this->recordReindexResult($site, $result);

        return $result;
    }

    /** نجاح بيمسح آخر خطأ، وفشل بيتسجّل (والعميل يشوفه) ويتبعت إشعار مرة واحدة لكل سلسلة فشل. */
    public function recordReindexResult(array $site, array $result): void
    {
        $id = (int) ($site['id'] ?? 0);
        if ($id <= 0 || !$this->hasHealthColumns()) {
            return;
        }
        if (!empty($result['success'])) {
            $this->db->exec("UPDATE websites SET indexnow_last_error = NULL, indexnow_last_error_at = NULL WHERE id = ?", [$id]);
            return;
        }
        $this->recordFailure($id, (int) ($site['user_id'] ?? 0), 'indexnow', self::customerMessage('indexnow', (string) ($result['error'] ?? '')));
    }

    /**
     * المواقع المستحقة لإعادة التدقيق حسب التكرار المختار.
     * last_seo_audit_at NULL = أول مرة (مستحق فورًا).
     * @return array قائمة صفوف المواقع (id, user_id, main_url, auto_pilot_mode, seo_audit_frequency)
     */
    public function reauditDueSites(int $limit = 50): array
    {
        $backoff = $this->hasHealthColumns()
            ? "AND (seo_audit_last_error_at IS NULL OR seo_audit_last_error_at <= DATE_SUB(NOW(), INTERVAL " . self::FAILURE_BACKOFF_HOURS . " HOUR))"
            : '';
        $sites = $this->db->query(
            "SELECT id, user_id, main_url, auto_pilot_mode, seo_audit_frequency FROM websites
             WHERE is_connected = 1 AND auto_fix_enabled = 1
               {$backoff}
               AND (
                   last_seo_audit_at IS NULL
                   OR (seo_audit_frequency = 'daily' AND last_seo_audit_at <= DATE_SUB(NOW(), INTERVAL 1 DAY))
                   OR (seo_audit_frequency = 'weekly' AND last_seo_audit_at <= DATE_SUB(NOW(), INTERVAL 7 DAY))
                   OR (seo_audit_frequency = 'monthly' AND last_seo_audit_at <= DATE_SUB(NOW(), INTERVAL 30 DAY))
               )
             ORDER BY last_seo_audit_at ASC
             LIMIT ?",
            [$limit]
        );
        // الكرون كل ساعة: موقع جوبه لسه في الطابور (أو شغال) مايتضافش تاني، وإلا بيتراكم نفس التدقيق كذا مرة
        $queued = $this->queuedReauditWebsiteIds();
        return array_values(array_filter($sites, static fn (array $s): bool => !isset($queued[(int) $s['id']])));
    }

    /** @return array<int,true> مواقع ليها AutoSeoReauditJob مستني أو شغال */
    public function queuedReauditWebsiteIds(): array
    {
        try {
            $rows = $this->db->query("SELECT payload FROM jobs WHERE job_class = 'AutoSeoReauditJob' AND status IN ('pending','processing')");
        } catch (Throwable $e) {
            return [];
        }
        $ids = [];
        foreach ($rows as $row) {
            $payload = json_decode((string) ($row['payload'] ?? ''), true);
            if (is_array($payload) && (int) ($payload['website_id'] ?? 0) > 0) {
                $ids[(int) $payload['website_id']] = true;
            }
        }
        return $ids;
    }

    /** تحديد آخر موعد إعادة تدقيق لموقع (بعد نجاح الدورة) */
    public function markReaudited(int $websiteId): void
    {
        $this->db->exec("UPDATE websites SET last_seo_audit_at = NOW() WHERE id = ?", [$websiteId]);
        if ($this->hasHealthColumns()) {
            $this->db->exec("UPDATE websites SET seo_audit_last_error = NULL, seo_audit_last_error_at = NULL WHERE id = ?", [$websiteId]);
        }
    }

    /**
     * فشل إعادة التدقيق: بنسجّل سبب مفهوم للعميل (بيظهر في صفحة Auto SEO) ونبعتله إشعار،
     * ومش بنحدّث last_seo_audit_at عشان ما نبيّنش إن الفحص تم.
     */
    public function markAuditFailed(int $websiteId, int $userId, string $rawError): void
    {
        $this->recordFailure($websiteId, $userId, 'audit', self::customerMessage('audit', $rawError));
    }

    /** إصلاحات تلقائية فشل تطبيقها في دورة اكتملت: العميل لازم يعرف. */
    public function markFixesFailed(int $websiteId, int $userId, int $failed, int $applied): void
    {
        $msg = 'اكتمل الفحص لكن ' . $failed . ' إصلاح تلقائي ما اتطبقش'
            . ($applied > 0 ? ' (اتطبق ' . $applied . ' بنجاح)' : '') . '. هنحاول تاني في الدورة الجاية، أو راجع سجل التغييرات.';
        $this->recordFailure($websiteId, $userId, 'audit', $msg);
    }

    /** آخر مشكلة معروضة للعميل لموقع واحد (للشاشات). */
    public function healthFor(int $websiteId): array
    {
        $empty = ['audit_error' => null, 'audit_error_at' => null, 'indexnow_error' => null, 'indexnow_error_at' => null];
        if (!$this->hasHealthColumns()) {
            return $empty;
        }
        $r = $this->db->query(
            "SELECT seo_audit_last_error, seo_audit_last_error_at, indexnow_last_error, indexnow_last_error_at FROM websites WHERE id = ? LIMIT 1",
            [$websiteId]
        )[0] ?? null;
        if (!$r) {
            return $empty;
        }
        return [
            'audit_error' => $r['seo_audit_last_error'] ?: null,
            'audit_error_at' => $r['seo_audit_last_error_at'] ?: null,
            'indexnow_error' => $r['indexnow_last_error'] ?: null,
            'indexnow_error_at' => $r['indexnow_last_error_at'] ?: null,
        ];
    }

    private function recordFailure(int $websiteId, int $userId, string $kind, string $message): void
    {
        if ($websiteId <= 0 || !$this->hasHealthColumns()) {
            return;
        }
        $col = $kind === 'indexnow' ? 'indexnow_last_error' : 'seo_audit_last_error';
        $prev = $this->db->query("SELECT {$col} AS e FROM websites WHERE id = ? LIMIT 1", [$websiteId])[0]['e'] ?? null;
        $this->db->exec("UPDATE websites SET {$col} = ?, {$col}_at = NOW() WHERE id = ?", [mb_substr($message, 0, 500), $websiteId]);
        // إشعار واحد لكل سلسلة فشل (مش كل محاولة)
        if ($userId > 0 && ($prev === null || $prev === '') && class_exists('Notification')) {
            Notification::notify(
                $userId,
                'seo_auto_failed',
                $kind === 'indexnow' ? 'تعذّر إبلاغ محركات البحث بتحديثات موقعك' : 'فشلت المراجعة التلقائية لموقعك',
                $message,
                '/auto-seo'
            );
        }
    }

    /** رسالة عربية مفهومة للعميل بدل نص تقني إنجليزي. $kind: 'audit' أو 'indexnow'. */
    public static function customerMessage(string $kind, string $raw): string
    {
        $r = strtolower($raw);
        if ($kind === 'indexnow') {
            if (str_contains($r, 'key file')) {
                return 'ملف مفتاح IndexNow مش ظاهر على موقعك. ارفع ملف المفتاح على الجذر وتأكد إنه بيفتح من المتصفح، وهنعيد المحاولة تلقائيًا.';
            }
            if (str_contains($r, 'no verified live')) {
                return 'صفحات موقعك الرئيسية ما فتحتش أو عليها noindex، فمبعتناش إشعار لمحركات البحث. تأكد إن الموقع شغال وعلني.';
            }
            if (str_contains($r, 'invalid main_url')) {
                return 'رابط الموقع المسجّل عندنا غير صالح. عدّل رابط الموقع من صفحة المواقع.';
            }
            if (str_contains($r, 'invalid customer key')) {
                return 'مفتاح IndexNow غير صالح. ولّد مفتاح جديد من صفحة Auto SEO.';
            }
            return 'محركات البحث ما قبلتش إشعار IndexNow دلوقتي، وهنحاول تاني تلقائيًا. لو استمرت المشكلة راجع المفتاح وحالة الموقع.';
        }
        if (str_contains($r, 'maintenance') || str_contains($r, 'coming-soon')) {
            return 'موقعك بيعرض صفحة صيانة أو "قريبًا" للزوار الآليين، فالفحص التلقائي اتوقف. راجع الكاش أو الحماية على الاستضافة.';
        }
        if (str_contains($r, 'time budget') || str_contains($r, 'timeout') || str_contains($r, 'timed out')) {
            return 'موقعك اتأخر في الرد أثناء الفحص التلقائي، هنحاول تاني قريب. لو اتكررت راجع سرعة الاستضافة.';
        }
        if (str_contains($r, 'ssrf') || str_contains($r, 'private') || str_contains($r, 'blocked')) {
            return 'ما قدرناش نفتح رابط موقعك للفحص (الرابط محظور أو مش علني). تأكد إنه رابط عام يبدأ بـ https.';
        }
        return 'الفحص التلقائي ما اكتملش بسبب خطأ مؤقت أو في الوصول لموقعك. هنحاول تاني تلقائيًا، ولو اتكرر كلّم الدعم.';
    }

    private const FAILURE_BACKOFF_HOURS = 6;

    private ?bool $healthColumns = null;

    /** الأعمدة دي بتتضاف بميجريشن يدوي؛ لحد ما تتطبق السيرفر يكمل شغله القديم من غير ما يكسر. */
    private function hasHealthColumns(): bool
    {
        if ($this->healthColumns === null) {
            try {
                $rows = $this->db->query(
                    "SELECT COUNT(*) AS c FROM information_schema.columns
                     WHERE table_schema = DATABASE() AND table_name = 'websites'
                       AND column_name IN ('seo_audit_last_error','seo_audit_last_error_at','indexnow_last_error','indexnow_last_error_at')"
                );
                $this->healthColumns = (int) ($rows[0]['c'] ?? 0) === 4;
            } catch (Throwable $e) {
                $this->healthColumns = false;
            }
        }
        return $this->healthColumns;
    }
}
