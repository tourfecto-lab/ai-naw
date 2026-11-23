<?php

/**
 * المكتب: جولات التحقق من جودة الخدمات. لكل خدمة قايمة "خبير" صريحة من بنود قواعد بس (SQL على بيانات المنصة، من غير AI ومن غير أي نداء خارجي مدفوع).
 * كل بند: عدد الناجح ÷ العدد الكلي ≥ نسبة مطلوبة (ولو العيّنة أصغر من الحد الأدنى = "مفيش بيانات" ومابيتحسبش).
 * الدرجة = البنود الناجحة ÷ البنود اللي اتقيّمت × 100. بتتخزّن في office_qa_runs (اتجاه عبر الزمن)، وبتفتح تذكرة تطوير لما تقع تحت الهدف أو تنزل 10+ نقط،
 * وبعد "shipped" بنعيد الفحص وبنحوّل التذكرة لـ verified لو الدرجة اتحسّنت فعلًا.
 */
class OfficeQaRunner
{
    public const TARGET = 70;
    public const DROP_ALERT = 10;

    /** @return array<string,array{label:string,items:array<int,array{id:string,label:string,ok:string,total:string,min:float,sample:int}>}> */
    public static function checklists(): array
    {
        return [
            'seo' => ['label' => 'السيو (توليد المقالات)', 'items' => [
                ['id' => 'gen-failure', 'label' => 'أقل من 10% من المقالات فشل توليدها (30 يوم)', 'ok' => "SELECT COUNT(*) FROM seo_content_items WHERE status <> 'failed' AND created_at >= DATE_SUB(NOW(), INTERVAL 30 DAY)", 'total' => "SELECT COUNT(*) FROM seo_content_items WHERE created_at >= DATE_SUB(NOW(), INTERVAL 30 DAY)", 'min' => 0.9, 'sample' => 5],
                ['id' => 'publish-lag', 'label' => 'المقالات المولّدة اتنشرت خلال 3 أيام (95%)', 'ok' => "SELECT COUNT(*) FROM seo_content_items WHERE status IN ('published','indexed','testing') AND created_at >= DATE_SUB(NOW(), INTERVAL 30 DAY)", 'total' => "SELECT COUNT(*) FROM seo_content_items WHERE status IN ('generated','published','indexed','testing') AND (status <> 'generated' OR updated_at < DATE_SUB(NOW(), INTERVAL 3 DAY)) AND created_at >= DATE_SUB(NOW(), INTERVAL 30 DAY)", 'min' => 0.95, 'sample' => 5],
                ['id' => 'title-length', 'label' => 'عناوين المقالات بين 30 و65 حرف (80%)', 'ok' => "SELECT COUNT(*) FROM seo_content_items WHERE title IS NOT NULL AND CHAR_LENGTH(title) BETWEEN 30 AND 65 AND created_at >= DATE_SUB(NOW(), INTERVAL 30 DAY)", 'total' => "SELECT COUNT(*) FROM seo_content_items WHERE title IS NOT NULL AND title <> '' AND created_at >= DATE_SUB(NOW(), INTERVAL 30 DAY)", 'min' => 0.8, 'sample' => 5],
                ['id' => 'slug', 'label' => 'كل مقال ليه slug (95%)', 'ok' => "SELECT COUNT(*) FROM seo_content_items WHERE slug IS NOT NULL AND slug <> '' AND status <> 'queued' AND created_at >= DATE_SUB(NOW(), INTERVAL 30 DAY)", 'total' => "SELECT COUNT(*) FROM seo_content_items WHERE status <> 'queued' AND created_at >= DATE_SUB(NOW(), INTERVAL 30 DAY)", 'min' => 0.95, 'sample' => 5],
                ['id' => 'published-url', 'label' => 'المقال المنشور ليه رابط (95%)', 'ok' => "SELECT COUNT(*) FROM seo_content_items WHERE status = 'published' AND published_url IS NOT NULL AND published_url <> ''", 'total' => "SELECT COUNT(*) FROM seo_content_items WHERE status = 'published'", 'min' => 0.95, 'sample' => 3],
            ]],
            'content' => ['label' => 'المحتوى (المدونة)', 'items' => [
                ['id' => 'meta', 'label' => 'وصف الميتا من 50 لـ160 حرف (70%)', 'ok' => "SELECT COUNT(*) FROM blog_posts WHERE status = 'published' AND CHAR_LENGTH(COALESCE(meta_description,'')) BETWEEN 50 AND 160", 'total' => "SELECT COUNT(*) FROM blog_posts WHERE status = 'published'", 'min' => 0.7, 'sample' => 3],
                ['id' => 'title', 'label' => 'عنوان المقال بين 25 و70 حرف (80%)', 'ok' => "SELECT COUNT(*) FROM blog_posts WHERE status = 'published' AND CHAR_LENGTH(title) BETWEEN 25 AND 70", 'total' => "SELECT COUNT(*) FROM blog_posts WHERE status = 'published'", 'min' => 0.8, 'sample' => 3],
                ['id' => 'length', 'label' => 'طول المقال 1200 حرف على الأقل (80%)', 'ok' => "SELECT COUNT(*) FROM blog_posts WHERE status = 'published' AND CHAR_LENGTH(body) >= 1200", 'total' => "SELECT COUNT(*) FROM blog_posts WHERE status = 'published'", 'min' => 0.8, 'sample' => 3],
                ['id' => 'cover', 'label' => 'صورة غلاف لكل مقال (80%)', 'ok' => "SELECT COUNT(*) FROM blog_posts WHERE status = 'published' AND cover_url IS NOT NULL AND cover_url <> ''", 'total' => "SELECT COUNT(*) FROM blog_posts WHERE status = 'published'", 'min' => 0.8, 'sample' => 3],
                ['id' => 'excerpt', 'label' => 'مقتطف لكل مقال (80%)', 'ok' => "SELECT COUNT(*) FROM blog_posts WHERE status = 'published' AND excerpt IS NOT NULL AND excerpt <> ''", 'total' => "SELECT COUNT(*) FROM blog_posts WHERE status = 'published'", 'min' => 0.8, 'sample' => 3],
                ['id' => 'unique-titles', 'label' => 'من غير عناوين مكررة (100%)', 'ok' => "SELECT COUNT(DISTINCT title) FROM blog_posts WHERE status = 'published'", 'total' => "SELECT COUNT(*) FROM blog_posts WHERE status = 'published'", 'min' => 1.0, 'sample' => 3],
            ]],
            'chatbot' => ['label' => 'بوت الشات (ردود الذكاء الاصطناعي)', 'items' => [
                ['id' => 'confidence', 'label' => 'ثقة الرد 0.6 أو أكتر (80%)', 'ok' => "SELECT COUNT(*) FROM chat_messages WHERE ai_reply_generated IS NOT NULL AND ai_confidence_score >= 0.6 AND created_at >= DATE_SUB(NOW(), INTERVAL 30 DAY)", 'total' => "SELECT COUNT(*) FROM chat_messages WHERE ai_reply_generated IS NOT NULL AND ai_confidence_score IS NOT NULL AND created_at >= DATE_SUB(NOW(), INTERVAL 30 DAY)", 'min' => 0.8, 'sample' => 5],
                ['id' => 'non-empty', 'label' => 'مفيش ردود فاضية أو أقصر من 15 حرف (95%)', 'ok' => "SELECT COUNT(*) FROM chat_messages WHERE ai_reply_generated IS NOT NULL AND CHAR_LENGTH(ai_reply_generated) >= 15 AND created_at >= DATE_SUB(NOW(), INTERVAL 30 DAY)", 'total' => "SELECT COUNT(*) FROM chat_messages WHERE ai_reply_generated IS NOT NULL AND created_at >= DATE_SUB(NOW(), INTERVAL 30 DAY)", 'min' => 0.95, 'sample' => 5],
                ['id' => 'polite', 'label' => 'الرد مهذّب (ترحيب/شكر) في 50% على الأقل', 'ok' => "SELECT COUNT(*) FROM chat_messages WHERE ai_reply_generated REGEXP 'مرحبا|أهلا|اهلا|شكرا|شكراً|thank|hello|welcome' AND created_at >= DATE_SUB(NOW(), INTERVAL 30 DAY)", 'total' => "SELECT COUNT(*) FROM chat_messages WHERE ai_reply_generated IS NOT NULL AND created_at >= DATE_SUB(NOW(), INTERVAL 30 DAY)", 'min' => 0.5, 'sample' => 10],
                ['id' => 'asks-contact', 'label' => 'بيطلب بيانات تواصل أو بيعرضها في 25% على الأقل', 'ok' => "SELECT COUNT(*) FROM chat_messages WHERE ai_reply_generated REGEXP 'رقم|واتساب|اتصل|تواصل|ايميل|إيميل|contact|phone|email' AND created_at >= DATE_SUB(NOW(), INTERVAL 30 DAY)", 'total' => "SELECT COUNT(*) FROM chat_messages WHERE ai_reply_generated IS NOT NULL AND created_at >= DATE_SUB(NOW(), INTERVAL 30 DAY)", 'min' => 0.25, 'sample' => 10],
                ['id' => 'answered', 'label' => 'الرسايل الواردة اتردّ عليها (85%)', 'ok' => "SELECT COUNT(*) FROM chat_messages WHERE message_direction = 'inbound' AND (ai_reply_generated IS NOT NULL OR COALESCE(agent_responded,0) = 1) AND created_at BETWEEN DATE_SUB(NOW(), INTERVAL 30 DAY) AND DATE_SUB(NOW(), INTERVAL 1 HOUR)", 'total' => "SELECT COUNT(*) FROM chat_messages WHERE message_direction = 'inbound' AND created_at BETWEEN DATE_SUB(NOW(), INTERVAL 30 DAY) AND DATE_SUB(NOW(), INTERVAL 1 HOUR)", 'min' => 0.85, 'sample' => 5],
            ]],
            'ads' => ['label' => 'الإعلانات', 'items' => [
                ['id' => 'landing', 'label' => 'كل حملة ليها صفحة هبوط (90%)', 'ok' => "SELECT COUNT(*) FROM ad_campaigns WHERE deleted_at IS NULL AND landing_page_url IS NOT NULL AND landing_page_url <> ''", 'total' => "SELECT COUNT(*) FROM ad_campaigns WHERE deleted_at IS NULL", 'min' => 0.9, 'sample' => 3],
                ['id' => 'budget', 'label' => 'ميزانية يومية محددة (95%)', 'ok' => "SELECT COUNT(*) FROM ad_campaigns WHERE deleted_at IS NULL AND daily_budget > 0", 'total' => "SELECT COUNT(*) FROM ad_campaigns WHERE deleted_at IS NULL", 'min' => 0.95, 'sample' => 3],
                ['id' => 'spend-clicks', 'label' => 'مفيش صرف من غير نقرات (95%)', 'ok' => "SELECT COUNT(*) FROM ad_campaigns WHERE deleted_at IS NULL AND status = 'active' AND NOT (spend >= 20 AND clicks = 0)", 'total' => "SELECT COUNT(*) FROM ad_campaigns WHERE deleted_at IS NULL AND status = 'active'", 'min' => 0.95, 'sample' => 3],
                ['id' => 'ctr', 'label' => 'نسبة النقر 0.5% أو أكتر (60% من الحملات)', 'ok' => "SELECT COUNT(*) FROM ad_campaigns WHERE deleted_at IS NULL AND impressions >= 1000 AND clicks / impressions >= 0.005", 'total' => "SELECT COUNT(*) FROM ad_campaigns WHERE deleted_at IS NULL AND impressions >= 1000", 'min' => 0.6, 'sample' => 3],
            ]],
            'reputation' => ['label' => 'السمعة والتقييمات', 'items' => [
                ['id' => 'reply-rate', 'label' => 'اتردّ على 70% من التقييمات (30 يوم)', 'ok' => "SELECT COUNT(*) FROM reviews WHERE reply_sent = 1 AND review_date >= DATE_SUB(NOW(), INTERVAL 30 DAY)", 'total' => "SELECT COUNT(*) FROM reviews WHERE review_date >= DATE_SUB(NOW(), INTERVAL 30 DAY)", 'min' => 0.7, 'sample' => 5],
                ['id' => 'negative-replied', 'label' => 'اتردّ على 90% من التقييمات السلبية', 'ok' => "SELECT COUNT(*) FROM reviews WHERE rating <= 2 AND reply_sent = 1 AND review_date >= DATE_SUB(NOW(), INTERVAL 30 DAY)", 'total' => "SELECT COUNT(*) FROM reviews WHERE rating <= 2 AND review_date >= DATE_SUB(NOW(), INTERVAL 30 DAY)", 'min' => 0.9, 'sample' => 3],
                ['id' => 'processed', 'label' => 'التقييمات اتحلّلت (مشاعر) 90%', 'ok' => "SELECT COUNT(*) FROM reviews WHERE sentiment IS NOT NULL AND review_date >= DATE_SUB(NOW(), INTERVAL 30 DAY)", 'total' => "SELECT COUNT(*) FROM reviews WHERE review_date >= DATE_SUB(NOW(), INTERVAL 30 DAY)", 'min' => 0.9, 'sample' => 5],
            ]],
            'booking' => ['label' => 'الحجوزات', 'items' => [
                ['id' => 'pending-lag', 'label' => 'حجوزات معلقة أقل من 15% (أقدم من يوم)', 'ok' => "SELECT COUNT(*) FROM bookings WHERE NOT (status = 'pending' AND created_at < DATE_SUB(NOW(), INTERVAL 1 DAY)) AND created_at >= DATE_SUB(NOW(), INTERVAL 30 DAY)", 'total' => "SELECT COUNT(*) FROM bookings WHERE created_at >= DATE_SUB(NOW(), INTERVAL 30 DAY)", 'min' => 0.85, 'sample' => 5],
                ['id' => 'paid', 'label' => 'الحجوزات المؤكدة فيها دفع (60%)', 'ok' => "SELECT COUNT(*) FROM bookings WHERE status = 'confirmed' AND COALESCE(amount_paid,0) > 0 AND created_at >= DATE_SUB(NOW(), INTERVAL 30 DAY)", 'total' => "SELECT COUNT(*) FROM bookings WHERE status = 'confirmed' AND created_at >= DATE_SUB(NOW(), INTERVAL 30 DAY)", 'min' => 0.6, 'sample' => 5],
                ['id' => 'contact', 'label' => 'كل حجز فيه تليفون أو إيميل (98%)', 'ok' => "SELECT COUNT(*) FROM bookings WHERE (COALESCE(customer_phone,'') <> '' OR COALESCE(customer_email,'') <> '') AND created_at >= DATE_SUB(NOW(), INTERVAL 30 DAY)", 'total' => "SELECT COUNT(*) FROM bookings WHERE created_at >= DATE_SUB(NOW(), INTERVAL 30 DAY)", 'min' => 0.98, 'sample' => 5],
            ]],
            'crm' => ['label' => 'الـ CRM', 'items' => [
                ['id' => 'followup-set', 'label' => 'كل عميل محتمل ليه ميعاد متابعة (60%)', 'ok' => "SELECT COUNT(*) FROM crm_leads WHERE next_follow_up_at IS NOT NULL AND status NOT IN ('won','lost','closed','converted')", 'total' => "SELECT COUNT(*) FROM crm_leads WHERE status NOT IN ('won','lost','closed','converted')", 'min' => 0.6, 'sample' => 5],
                ['id' => 'not-overdue', 'label' => 'متابعات متأخرة أقل من 20%', 'ok' => "SELECT COUNT(*) FROM crm_leads WHERE status NOT IN ('won','lost','closed','converted') AND NOT (next_follow_up_at IS NOT NULL AND next_follow_up_at < DATE_SUB(NOW(), INTERVAL 1 DAY))", 'total' => "SELECT COUNT(*) FROM crm_leads WHERE status NOT IN ('won','lost','closed','converted')", 'min' => 0.8, 'sample' => 5],
                ['id' => 'source', 'label' => 'مصدر العميل المحتمل معروف (80%)', 'ok' => "SELECT COUNT(*) FROM crm_leads WHERE source IS NOT NULL AND source <> ''", 'total' => "SELECT COUNT(*) FROM crm_leads", 'min' => 0.8, 'sample' => 5],
            ]],
            'studio' => ['label' => 'الاستوديو (صور وفيديو)', 'items' => [
                ['id' => 'failure', 'label' => 'فشل أقل من 10% (30 يوم)', 'ok' => "SELECT COUNT(*) FROM media_items WHERE deleted_at IS NULL AND status <> 'failed' AND created_at >= DATE_SUB(NOW(), INTERVAL 30 DAY)", 'total' => "SELECT COUNT(*) FROM media_items WHERE deleted_at IS NULL AND created_at >= DATE_SUB(NOW(), INTERVAL 30 DAY)", 'min' => 0.9, 'sample' => 5],
                ['id' => 'has-file', 'label' => 'المكتمل ليه ملف فعلي (98%)', 'ok' => "SELECT COUNT(*) FROM media_items WHERE deleted_at IS NULL AND status = 'completed' AND file_path IS NOT NULL AND file_path <> '' AND created_at >= DATE_SUB(NOW(), INTERVAL 30 DAY)", 'total' => "SELECT COUNT(*) FROM media_items WHERE deleted_at IS NULL AND status = 'completed' AND created_at >= DATE_SUB(NOW(), INTERVAL 30 DAY)", 'min' => 0.98, 'sample' => 5],
            ]],
        ];
    }

    /**
     * @return array{service:string,score:?int,passed:int,total:int,items:array<int,array<string,mixed>>}
     */
    public static function evaluate(string $service): array
    {
        $list = self::checklists()[$service] ?? null;
        $res = ['service' => $service, 'score' => null, 'passed' => 0, 'total' => 0, 'items' => []];
        if (!$list) {
            return $res;
        }
        foreach ($list['items'] as $it) {
            $total = (int) OfficeStore::value($it['total']);
            if ($total < $it['sample']) {
                $res['items'][] = ['id' => $it['id'], 'label' => $it['label'], 'status' => 'no_data', 'detail' => 'عيّنة صغيرة (' . $total . ')'];
                continue;
            }
            $ok = (int) OfficeStore::value($it['ok']);
            $ratio = $total > 0 ? $ok / $total : 0.0;
            $pass = $ratio + 1e-9 >= $it['min'];
            $res['total']++;
            $res['passed'] += $pass ? 1 : 0;
            $res['items'][] = ['id' => $it['id'], 'label' => $it['label'], 'status' => $pass ? 'pass' : 'fail', 'detail' => $ok . ' من ' . $total . ' (' . round($ratio * 100) . '%)'];
        }
        $res['score'] = $res['total'] > 0 ? (int) round(100 * $res['passed'] / $res['total']) : null;
        return $res;
    }

    /** يقيّم الخدمة ويخزّن النتيجة ويفتح/يحدّث تذاكر الهندسة. */
    public static function run(string $service): array
    {
        $r = self::evaluate($service);
        if (!OfficeStore::available()) {
            return $r;
        }
        $prev = self::latest($service);
        try {
            Database::getInstance()->query(
                'INSERT INTO office_qa_runs (service, score, passed, total, details, created_at) VALUES (?,?,?,?,?,?)',
                [$service, $r['score'], $r['passed'], $r['total'], json_encode($r['items'], JSON_UNESCAPED_UNICODE), date('Y-m-d H:i:s', OfficeStore::now())]
            );
        } catch (Throwable $e) {
            error_log('[OfficeQa] store: ' . $e->getMessage());
        }
        if ($r['score'] !== null) {
            $dropped = $prev && $prev['score'] !== null && ($prev['score'] - $r['score']) >= self::DROP_ALERT;
            if ($r['score'] < self::TARGET || $dropped) {
                $failed = array_values(array_filter($r['items'], static fn ($i) => $i['status'] === 'fail'));
                OfficeDevQueue::add(
                    'qa:' . $service . ':' . date('o-\WW', OfficeStore::now()),
                    'جودة خدمة ' . (self::checklists()[$service]['label']) . ' ' . $r['score'] . '/100' . ($dropped ? ' (نزلت من ' . $prev['score'] . ')' : ''),
                    ['score' => $r['score'], 'target' => self::TARGET, 'failed_items' => $failed],
                    $r['score'] < 40 ? 'high' : 'medium', $service, 'qa',
                    'اصلح البنود الفاشلة: ' . implode(' | ', array_map(static fn ($i) => $i['label'], $failed)),
                    'qa_test', $service, $r['score']
                );
            }
        }
        return $r;
    }

    /** @return array<int,array<string,mixed>> */
    public static function runAll(): array
    {
        $out = [];
        foreach (array_keys(self::checklists()) as $s) {
            $out[$s] = self::run($s);
        }
        return $out;
    }

    /** جولة أسبوعية واحدة لكل خدمة (آمنة للتكرار) */
    public static function runDue(): array
    {
        $ran = [];
        foreach (array_keys(self::checklists()) as $s) {
            $l = self::latest($s);
            if (!$l || strtotime((string) $l['created_at']) < OfficeStore::now() - 6 * 86400) {
                self::run($s);
                $ran[] = $s;
            }
        }
        return $ran;
    }

    public static function latest(string $service): ?array
    {
        return OfficeStore::one('SELECT service, score, passed, total, created_at FROM office_qa_runs WHERE service = ? ORDER BY id DESC LIMIT 1', [$service]);
    }

    /** بطاقة الجودة لكل خدمة مع الاتجاه (آخر 8 جولات) */
    public static function scorecard(): array
    {
        $out = [];
        foreach (self::checklists() as $s => $l) {
            $hist = OfficeStore::rows('SELECT score, created_at FROM office_qa_runs WHERE service = ? ORDER BY id DESC LIMIT 8', [$s]);
            $cur = $hist[0]['score'] ?? null;
            $prev = $hist[1]['score'] ?? null;
            $out[] = [
                'service' => $s, 'label' => $l['label'], 'score' => $cur === null ? null : (int) $cur, 'previous' => $prev === null ? null : (int) $prev,
                'target' => self::TARGET, 'last_run' => $hist[0]['created_at'] ?? null,
                'trend' => array_reverse(array_map(static fn ($h) => $h['score'] === null ? null : (int) $h['score'], $hist)),
            ];
        }
        return $out;
    }
}
