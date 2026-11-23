<?php

/**
 * المكتب: كتالوج الإجراءات اللي ممكن تتنفذ بضغطة. كل إجراء بينادي خدمة موجودة فعلًا (مابنعيدش بناء حاجة) ولا بيشتغل إلا من الأدمن
 * (الكنترولر بيفحص CSRF + أدمن) أو من الـ cron لو الإجراء "آمن" والموظف على مستوى "ضمن حدود".
 *
 * risk:
 *   safe      داخلي، من غير رسايل ولا تكلفة (ينفع يتنفذ تلقائيًا).
 *   outbound  بيبعت/بيجهّز رسايل لعملاء أو شركات: لازم موافقة صريحة دايمًا، وبيحترم ميزانيات البريد (MailPolicy).
 *   cost      بيصرف على مزوّد مدفوع: لازم موافقة صريحة ويعدّي على CostGuard وبيتوقف لو الميزانية خلصت.
 *
 * ممنوع هنا أي إجراء على ربط/نشر/رد ميتا أو واتساب أو جوجل (Meta / Google OAuth). المكتب بيقرا بياناتهم بس.
 */
class OfficeActions
{
    public const SAFE = 'safe';
    public const OUTBOUND = 'outbound';
    public const COST = 'cost';

    /** @return array<string,array{label:string,risk:string,desc:string}> */
    public static function catalog(): array
    {
        return [
            'ticket_escalate' => ['label' => 'ارفع أولوية التذكرة', 'risk' => self::SAFE, 'desc' => 'يرفع أولوية التذكرة لـ "عالية" عشان تظهر في أول قايمة الدعم.'],
            'health_recheck' => ['label' => 'أعد فحص الصحة الآن', 'risk' => self::SAFE, 'desc' => 'يشغّل فحص صحة المنصة تاني ويقفل المهمة لو المشكلة اتحلت.'],
            'outreach_approve' => ['label' => 'وافق على دفعة شركات', 'risk' => self::OUTBOUND, 'desc' => 'يوافق على أول دفعة شركات جاهزة. الموافقة بتعدّي على البوابة القانونية والإرسال نفسه بيمشي على حدود المرسل والسمعة.'],
            'activation_run' => ['label' => 'ابعت إيميلات التفعيل المستحقة', 'risk' => self::OUTBOUND, 'desc' => 'يشغّل خدمة التفعيل الحالية (ActivationService). البريد بيعدّي على سياسة البريد وبيتأجل لو الميزانية العادية خلصت.'],
            'mail_retry' => ['label' => 'أعد محاولة البريد المؤجّل', 'risk' => self::OUTBOUND, 'desc' => 'يشغّل طابور إعادة محاولة البريد المؤجّل (MailRetryQueue) بحد أقصى 40 رسالة.'],
            'seo_requeue' => ['label' => 'أعد توليد المقالات الفاشلة', 'risk' => self::COST, 'desc' => 'يرجّع المقالات الفاشلة للطابور (توليد جديد بتكلفة AI). بيتوقف لو ميزانية AI خلصت.'],
        ];
    }

    public static function exists(string $type): bool
    {
        return isset(self::catalog()[$type]);
    }

    public static function risk(string $type): ?string
    {
        return self::catalog()[$type]['risk'] ?? null;
    }

    /**
     * @param array<string,mixed> $payload
     * @return array{ok:bool,message:string,close:bool}  close = اقفل المهمة (تم)
     */
    public static function run(string $type, array $payload, int $actorId): array
    {
        if (in_array(self::risk($type), [self::OUTBOUND, self::COST], true)) {
            if (($why = OfficePolicies::blocksOutbound()) !== null) {
                return ['ok' => false, 'message' => $why, 'close' => false];
            }
            $cap = OfficePolicies::dailyLimit();
            if ($cap !== null && isset($payload['limit'])) {
                $payload['limit'] = max(1, min((int) $payload['limit'], $cap));
            }
        }
        try {
            switch ($type) {
                case 'ticket_escalate':
                    return self::ticketEscalate($payload);
                case 'health_recheck':
                    return self::healthRecheck($payload);
                case 'outreach_approve':
                    return self::outreachApprove($payload);
                case 'activation_run':
                    return self::activationRun($payload);
                case 'mail_retry':
                    return self::mailRetry($payload);
                case 'seo_requeue':
                    return self::seoRequeue($payload);
            }
        } catch (Throwable $e) {
            error_log('[OfficeActions] ' . $type . ': ' . $e->getMessage());
            return ['ok' => false, 'message' => 'الإجراء فشل: ' . mb_substr($e->getMessage(), 0, 160), 'close' => false];
        }
        return ['ok' => false, 'message' => 'إجراء غير معروف', 'close' => false];
    }

    private static function ticketEscalate(array $p): array
    {
        $id = (int) ($p['ticket_id'] ?? 0);
        $t = OfficeStore::one('SELECT id, status, priority FROM support_tickets WHERE id = ?', [$id]);
        if (!$t) {
            return ['ok' => false, 'message' => 'التذكرة مش موجودة', 'close' => false];
        }
        if (!in_array($t['status'], ['open', 'pending'], true)) {
            return ['ok' => true, 'message' => 'التذكرة اتقفلت قبل كده، مفيش حاجة تتعمل', 'close' => true];
        }
        if (in_array($t['priority'], ['high', 'urgent'], true)) {
            return ['ok' => true, 'message' => 'التذكرة أولويتها عالية أصلًا', 'close' => false];
        }
        SupportTicketService::setPriority($id, 'high');
        return ['ok' => true, 'message' => 'اتحدّثت أولوية التذكرة #' . $id . ' لـ "عالية". لسه محتاجة رد من الفريق.', 'close' => false];
    }

    private static function healthRecheck(array $p): array
    {
        $report = OfficeQaEngineer::$healthProvider ? (OfficeQaEngineer::$healthProvider)() : (new PlatformHealthService())->report();
        $sec = (string) ($p['section'] ?? '');
        $key = (string) ($p['check'] ?? '');
        foreach ((array) ($report['sections'][$sec]['checks'] ?? []) as $c) {
            if ((string) ($c['key'] ?? '') === $key) {
                if (in_array($c['status'] ?? '', ['ok', 'info', 'protected'], true)) {
                    return ['ok' => true, 'message' => 'الفحص رجع سليم: ' . mb_substr((string) ($c['message'] ?? ''), 0, 120), 'close' => true];
                }
                return ['ok' => true, 'message' => 'المشكلة لسه موجودة: ' . mb_substr((string) ($c['message'] ?? ''), 0, 160), 'close' => false];
            }
        }
        return ['ok' => true, 'message' => 'الفحص مابقاش ظاهر في التقرير (غالبًا اتحل)', 'close' => true];
    }

    private static function outreachApprove(array $p): array
    {
        $limit = max(1, min(OfficeSalesManager::APPROVE_BATCH, (int) ($p['limit'] ?? OfficeSalesManager::APPROVE_BATCH)));
        $ids = array_map('intval', array_column(OfficeStore::rows(
            "SELECT id FROM platform_leads WHERE approved = 0 AND step = 0 AND status = 'new' AND track IS NOT NULL AND email IS NOT NULL ORDER BY COALESCE(priority,0) DESC, id ASC LIMIT {$limit}"
        ), 'id'));
        if (!$ids) {
            $ids = array_map('intval', array_column(OfficeStore::rows(
                "SELECT id FROM platform_leads WHERE approved = 0 AND step = 0 AND status = 'new' AND track IS NOT NULL AND email IS NOT NULL ORDER BY id ASC LIMIT {$limit}"
            ), 'id'));
        }
        if (!$ids) {
            return ['ok' => true, 'message' => 'مفيش شركات مستنية موافقة', 'close' => true];
        }
        $blocked = [];
        $n = (new PlatformOutreachService())->approve($ids, false, '', false, $blocked);
        $msg = 'اتوافق على ' . $n . ' شركة من ' . count($ids) . ' (الباقي رفضته البوابة القانونية أو فحص الإيميل).';
        return ['ok' => true, 'message' => $msg, 'close' => $n > 0];
    }

    private static function activationRun(array $p): array
    {
        $limit = max(1, min(100, (int) ($p['limit'] ?? 50)));
        $r = (new ActivationService())->runEmails(null, $limit);
        if (!empty($r['error'])) {
            return ['ok' => false, 'message' => 'البريد مش مضبوط: ' . $r['error'], 'close' => false];
        }
        return ['ok' => true, 'message' => 'فحص ' . (int) $r['checked'] . '، اتبعت ' . (int) $r['sent'] . '، اتخطّى ' . (int) $r['skipped'] . '، فشل ' . (int) $r['failed'] . '.', 'close' => (int) $r['failed'] === 0];
    }

    private static function mailRetry(array $p): array
    {
        if (!class_exists('MailPolicy') || !MailPolicy::available()) {
            return ['ok' => false, 'message' => 'طابور البريد المؤجّل لسه مش متفعّل (تحديث قاعدة البيانات)', 'close' => false];
        }
        $r = MailRetryQueue::processDue(40);
        return ['ok' => true, 'message' => 'نتيجة إعادة المحاولة: ' . json_encode($r, JSON_UNESCAPED_UNICODE), 'close' => false];
    }

    private static function seoRequeue(array $p): array
    {
        $ids = array_values(array_filter(array_map('intval', (array) ($p['ids'] ?? []))));
        $ids = array_slice($ids, 0, 20);
        if (!$ids) {
            return ['ok' => false, 'message' => 'مفيش عناصر', 'close' => false];
        }
        $guard = CostGuard::check('gemini', 0.05 * count($ids));
        if (empty($guard['allowed'])) {
            return ['ok' => false, 'message' => 'اتأجّل: ' . (string) ($guard['message'] ?? 'ميزانية الذكاء الاصطناعي خلصت'), 'close' => false];
        }
        $in = implode(',', array_fill(0, count($ids), '?'));
        $n = Database::getInstance()->query("UPDATE seo_content_items SET status = 'queued', error_message = NULL, updated_at = NOW() WHERE status = 'failed' AND id IN ({$in})", $ids);
        return ['ok' => true, 'message' => 'اتحط ' . (int) $n . ' مقال في طابور التوليد من جديد.', 'close' => $n > 0];
    }
}
