<?php

/** مدير المبيعات والتواصل: بيقرا platform_leads (مكتب التواصل) ويجهّز الموافقات والمتابعات. بيبعت حاجة بنفسه أبدًا. */
class OfficeSalesManager extends OfficeEmployee
{
    /** أقصى عدد شركات في دفعة موافقة واحدة (الموافقة نفسها بتعدّي على البوابة القانونية SalesCompliance) */
    public const APPROVE_BATCH = 25;

    public function generate(): array
    {
        $out = [];
        $pending = (int) OfficeStore::value(
            "SELECT COUNT(*) FROM platform_leads WHERE approved = 0 AND step = 0 AND status = 'new' AND track IS NOT NULL AND email IS NOT NULL"
        );
        if ($pending > 0) {
            $out[] = [
                'key' => 'approve:' . $this->bucket('day'),
                'title' => $pending . ' شركة مستنية موافقتك على التواصل',
                'why' => 'اتفحصت ومعاها رسالة جاهزة، بس مفيش رسالة هتتبعت لحد ما حد يوافق. الموافقة بتعدّي على البوابة القانونية لكل دولة.',
                'evidence' => ['مستنية موافقة' => $pending, 'حجم الدفعة المقترحة' => min($pending, self::APPROVE_BATCH)],
                'action' => ['type' => 'outreach_approve', 'payload' => ['limit' => self::APPROVE_BATCH]],
                'link' => '/admin/growth',
                'priority' => $pending >= 50 ? 1 : 2,
                'due_hours' => 24,
            ];
        }

        $replies = OfficeStore::rows(
            "SELECT id, company, status, updated_at FROM platform_leads WHERE status IN ('replied','interested') AND updated_at >= DATE_SUB(NOW(), INTERVAL 14 DAY)
              ORDER BY updated_at DESC LIMIT 8"
        );
        foreach ($replies as $r) {
            $out[] = [
                'key' => 'reply:' . (int) $r['id'] . ':' . substr((string) $r['updated_at'], 0, 10),
                'title' => ($r['status'] === 'interested' ? 'شركة مهتمة: ' : 'رد جديد من: ') . mb_substr((string) $r['company'], 0, 70),
                'why' => 'الشركة ردّت أو أبدت اهتمام، والرد السريع هو أهم عامل في قفل الصفقة. صنّف الرد وكمّل معاها.',
                'evidence' => ['الشركة' => (string) $r['company'], 'الحالة' => (string) $r['status'], 'آخر تحديث' => (string) $r['updated_at']],
                'action' => null,
                'link' => '/admin/growth',
                'priority' => 1,
                'due_hours' => 24,
                'ai' => ['kind' => 'lead_reply', 'lead_id' => (int) $r['id']],
            ];
        }

        $viewed = OfficeStore::rows(
            "SELECT id, company FROM platform_leads
              WHERE report_viewed_at >= DATE_SUB(NOW(), INTERVAL 3 DAY) AND whatsapp_at IS NULL AND desk_action IS NULL
                AND status NOT IN ('unsubscribed','bounced','invalid','signed_up','replied','interested')
              ORDER BY report_viewed_at DESC LIMIT 30"
        );
        if ($viewed) {
            $out[] = [
                'key' => 'viewed:' . $this->bucket('day'),
                'title' => count($viewed) . ' شركة فتحت التقرير ولسه محدش تابعها',
                'why' => 'فتح التقرير أقوى إشارة اهتمام قبل الرد. المتابعة في نفس الأسبوع بترفع نسبة الرد.',
                'evidence' => ['الشركات' => $this->names($viewed, 'company', 5), 'العدد' => count($viewed)],
                'action' => null,
                'link' => '/admin/outreach-desk',
                'priority' => 2,
                'due_hours' => 48,
            ];
        }

        $late = (int) OfficeStore::value(
            "SELECT COUNT(*) FROM platform_leads WHERE status = 'contacted' AND approved = 1 AND next_send_at IS NOT NULL AND next_send_at < DATE_SUB(NOW(), INTERVAL 2 DAY)"
        );
        if ($late > 0) {
            $out[] = [
                'key' => 'late-followups:' . $this->bucket('week'),
                'title' => $late . ' متابعة متأخرة أكتر من يومين',
                'why' => 'متابعات موافَق عليها وميعادها عدّى بأكتر من يومين ولسه ماتبعتتش (غالبًا حد الإرسال اليومي أو السمعة).',
                'evidence' => ['متأخرة' => $late],
                'action' => null,
                'link' => '/admin/growth',
                'priority' => 3,
                'due_hours' => 72,
            ];
        }
        return $out;
    }
}
