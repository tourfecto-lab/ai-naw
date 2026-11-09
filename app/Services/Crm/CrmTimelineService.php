<?php

/**
 * Tourfecto - تايم لاين موحّد لجهة الاتصال: ملاحظات، مهام، عروض أسعار، حجوزات، مواعيد، صفقات، رسائل.
 * بيقرا من الجداول الموجودة بس؛ أي جدول ناقص (migration مش متطبق) بيتخطى من غير ما يوقع الصفحة.
 */
class CrmTimelineService
{
    /** @return array<int,array{type:string,at:string,title:string,detail:string,ref_id:int,status:?string}> */
    public function forContact(int $userId, int $contactId, int $limit = 200): array
    {
        $contact = (new CrmContact())->find($contactId);
        if (!$contact || (int) $contact->getAttribute('user_id') !== $userId) {
            throw new Exception('جهة الاتصال غير موجودة', 404);
        }
        $db = Database::getInstance();
        $items = [];
        $add = function (string $type, $at, string $title, string $detail, int $id, ?string $status = null) use (&$items) {
            if ($at) {
                $items[] = ['type' => $type, 'at' => (string) $at, 'title' => $title, 'detail' => $detail, 'ref_id' => $id, 'status' => $status];
            }
        };
        $safe = function (callable $fn) {
            try {
                $fn();
            } catch (Throwable $e) {
                // جدول ناقص: تخطي القسم
            }
        };

        $safe(function () use ($db, $userId, $contactId, $add) {
            foreach ($db->query("SELECT id, body, created_at FROM crm_notes WHERE user_id = ? AND related_type IN ('contact','crm_contacts') AND related_id = ?", [$userId, $contactId]) as $n) {
                $add('note', $n['created_at'], 'ملاحظة', mb_substr((string) $n['body'], 0, 300), (int) $n['id']);
            }
        });
        $safe(function () use ($db, $userId, $contactId, $add) {
            foreach ($db->query("SELECT id, title, status, due_date, completed_at, created_at FROM crm_tasks WHERE user_id = ? AND related_type IN ('contact','crm_contacts') AND related_id = ?", [$userId, $contactId]) as $t) {
                $add('task', $t['completed_at'] ?: $t['created_at'], 'مهمة: ' . $t['title'],
                    $t['due_date'] ? 'الموعد ' . $t['due_date'] : '', (int) $t['id'], $t['status']);
            }
        });
        $safe(function () use ($db, $userId, $contactId, $add) {
            foreach ($db->query('SELECT id, quote_number, title, total, currency, status, created_at, sent_at, responded_at, response_name FROM crm_quotes WHERE user_id = ? AND contact_id = ?', [$userId, $contactId]) as $q) {
                $label = $q['quote_number'] . ' - ' . $q['title'] . ' (' . $q['total'] . ' ' . $q['currency'] . ')';
                $add('quote', $q['sent_at'] ?: $q['created_at'], 'عرض سعر اتبعت', $label, (int) $q['id'], 'sent');
                if ($q['responded_at']) {
                    $add('quote', $q['responded_at'], $q['status'] === 'accepted' ? 'العميل وافق على عرض السعر' : 'العميل رفض عرض السعر',
                        $label . ($q['response_name'] ? ' - ' . $q['response_name'] : ''), (int) $q['id'], $q['status']);
                }
            }
        });
        $safe(function () use ($db, $userId, $contactId, $add) {
            foreach ($db->query('SELECT id, booking_reference, start_date, total_amount, currency, status, created_at FROM bookings WHERE user_id = ? AND customer_id = ?', [$userId, $contactId]) as $b) {
                $add('booking', $b['created_at'], 'حجز ' . $b['booking_reference'],
                    'بتاريخ ' . $b['start_date'] . ' - ' . $b['total_amount'] . ' ' . $b['currency'], (int) $b['id'], $b['status']);
            }
        });
        $safe(function () use ($db, $userId, $contactId, $add) {
            foreach ($db->query('SELECT m.id, m.direction, m.body, m.sent_at, m.status, c.channel
                                 FROM crm_messages m JOIN crm_conversations c ON c.id = m.conversation_id
                                 WHERE c.user_id = ? AND c.contact_id = ? ORDER BY m.sent_at DESC LIMIT 100', [$userId, $contactId]) as $m) {
                $add('message', $m['sent_at'], ($m['direction'] === 'inbound' ? 'رسالة واردة' : 'رسالة صادرة') . ' (' . $m['channel'] . ')',
                    mb_substr((string) $m['body'], 0, 200), (int) $m['id'], $m['status']);
            }
        });
        $safe(function () use ($db, $userId, $contactId, $add) {
            foreach ($db->query('SELECT id, title, value, currency, status, created_at FROM crm_deals WHERE contact_id = ? AND owner_user_id = ?', [$contactId, $userId]) as $d) {
                $add('deal', $d['created_at'], 'صفقة: ' . $d['title'], $d['value'] . ' ' . $d['currency'], (int) $d['id'], $d['status']);
            }
        });
        $safe(function () use ($contactId, $userId, $add) {
            foreach ((new CrmMeeting())->forContact($contactId) as $m) {
                $a = $m->toArray();
                if ((int) ($a['user_id'] ?? $userId) !== $userId) {
                    continue;
                }
                $add('meeting', $a['starts_at'] ?? ($a['created_at'] ?? null), 'موعد: ' . ($a['title'] ?? ''), '', (int) ($a['id'] ?? 0), $a['status'] ?? null);
            }
        });

        usort($items, fn ($a, $b) => strcmp($b['at'], $a['at']));
        return array_slice($items, 0, max(1, min(500, $limit)));
    }
}
