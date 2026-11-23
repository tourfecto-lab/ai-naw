<?php

/** مسؤول خدمة العملاء: تذاكر منتظرة رد + عملاء اتعطلوا في الانضمام. */
class OfficeSupportAgent extends OfficeEmployee
{
    public function generate(): array
    {
        $out = [];
        $sla = class_exists('SupportTicketService') ? (int) SupportTicketService::HIGH_PRIORITY_SLA_HOURS : 4;
        $tickets = OfficeStore::rows(
            "SELECT id, user_id, subject, priority, last_activity_at, created_at FROM support_tickets
              WHERE status = 'open' AND last_reply_by = 'customer' AND last_activity_at < DATE_SUB(NOW(), INTERVAL {$sla} HOUR)
              ORDER BY FIELD(priority,'urgent','high','normal','low'), last_activity_at ASC LIMIT 20"
        );
        foreach ($tickets as $t) {
            $hours = max(1, (int) floor((OfficeStore::now() - strtotime((string) $t['last_activity_at'])) / 3600));
            $hot = in_array($t['priority'], ['urgent', 'high'], true);
            $action = null;
            if (!$hot && $hours >= 24) {
                $action = ['type' => 'ticket_escalate', 'payload' => ['ticket_id' => (int) $t['id']]];
            }
            $out[] = [
                'key' => 'ticket:' . (int) $t['id'] . ':' . substr((string) $t['last_activity_at'], 0, 10),
                'title' => 'تذكرة #' . (int) $t['id'] . ' منتظرة رد من ' . $hours . ' ساعة: ' . mb_substr((string) $t['subject'], 0, 70),
                'why' => 'العميل هو آخر واحد رد، والتذكرة من غير رد من الفريق بقالها ' . $hours . ' ساعة (الأولوية: ' . ($t['priority'] ?: 'normal') . ').',
                'evidence' => ['رقم التذكرة' => (int) $t['id'], 'العميل' => (int) $t['user_id'], 'آخر نشاط' => (string) $t['last_activity_at']],
                'action' => $action,
                'link' => '/admin/support',
                'priority' => $hot ? 1 : 2,
                'due_hours' => $hot ? $sla : 24,
                'ai' => ['kind' => 'ticket_reply', 'ticket_id' => (int) $t['id']],
            ];
        }

        $stuck = OfficeStore::rows(
            "SELECT u.id, COALESCE(NULLIF(u.company_name,''), u.email) AS label, u.created_at
               FROM users u
              WHERE " . self::CUSTOMER . " AND u.created_at <= DATE_SUB(NOW(), INTERVAL 2 DAY) AND u.created_at >= DATE_SUB(NOW(), INTERVAL 14 DAY)
                AND NOT EXISTS (SELECT 1 FROM websites w WHERE w.user_id = u.id)
              ORDER BY u.created_at DESC LIMIT 50"
        );
        if (count($stuck) >= 1) {
            $out[] = [
                'key' => 'onboarding-stuck:' . $this->bucket('week'),
                'title' => count($stuck) . ' عميل سجّلوا ومضافوش أي موقع لحد دلوقتي',
                'why' => 'سجّلوا من يومين لأسبوعين وماكملوش الإعداد الأول (مفيش موقع)، وده أكبر سبب لخسارة العميل قبل ما يشوف قيمة.',
                'evidence' => ['العملاء' => $this->names($stuck, 'label', 5), 'أقدمهم' => (string) end($stuck)['created_at']],
                'action' => null,
                'link' => '/admin/onboarding-funnel',
                'priority' => 2,
                'due_hours' => 48,
            ];
        }
        return $out;
    }
}
