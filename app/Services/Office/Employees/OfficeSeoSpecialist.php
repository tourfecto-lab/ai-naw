<?php

/** أخصائي السيو: مقالات السيو اللي فشل توليدها أو اتولّدت ومانشرتش (seo_content_items). */
class OfficeSeoSpecialist extends OfficeEmployee
{
    public function generate(): array
    {
        $out = [];
        $failed = OfficeStore::rows(
            "SELECT i.id, i.campaign_id, i.topic, i.keyword, i.error_message, i.updated_at
               FROM seo_content_items i WHERE i.status = 'failed' AND i.updated_at >= DATE_SUB(NOW(), INTERVAL 7 DAY)
              ORDER BY i.updated_at DESC LIMIT 60"
        );
        if ($failed) {
            $byCampaign = [];
            foreach ($failed as $r) {
                $byCampaign[(int) $r['campaign_id']][] = $r;
            }
            foreach ($byCampaign as $cid => $items) {
                $ids = array_map(static fn ($r) => (int) $r['id'], $items);
                $first = $items[0];
                $reason = trim((string) $first['error_message']);
                $out[] = [
                    'key' => 'seo-failed:' . $cid . ':' . $this->bucket('week'),
                    'title' => 'مقالات سيو فشل توليدها (' . count($items) . ') في حملة #' . $cid,
                    'why' => 'آخر 7 أيام: ' . count($items) . ' عنصر وقف عند "فشل" في الحملة دي. أشهرهم: ' . mb_substr((string) $first['topic'], 0, 80),
                    'evidence' => [
                        'عدد الفاشل' => count($items),
                        'سبب آخر فشل' => $reason !== '' ? mb_substr($reason, 0, 160) : 'غير مسجّل',
                        'أرقام العناصر' => implode(', ', array_slice($ids, 0, 10)),
                    ],
                    'action' => ['type' => 'seo_requeue', 'payload' => ['ids' => array_slice($ids, 0, 20)]],
                    'link' => '/admin/jobs',
                    'priority' => count($items) >= 5 ? 1 : 2,
                    'due_hours' => 48,
                ];
            }
        }

        $stuck = OfficeStore::rows(
            "SELECT id, topic, keyword, updated_at FROM seo_content_items
              WHERE status = 'generated' AND updated_at < DATE_SUB(NOW(), INTERVAL 3 DAY) AND updated_at >= DATE_SUB(NOW(), INTERVAL 30 DAY)
              ORDER BY updated_at ASC LIMIT 40"
        );
        if ($stuck) {
            $out[] = [
                'key' => 'seo-unpublished:' . $this->bucket('week'),
                'title' => count($stuck) . ' مقال سيو اتولّد ومانشرش من أكتر من 3 أيام',
                'why' => 'مقالات جاهزة بقالها أيام من غير نشر، يعني مجهود وتكلفة توليد من غير أثر على الترتيب.',
                'evidence' => ['أقدم مقال' => (string) $stuck[0]['updated_at'], 'مواضيع' => $this->names($stuck, 'topic', 4)],
                'action' => null,
                'link' => '/admin/jobs',
                'priority' => 3,
                'due_hours' => 72,
            ];
        }
        return $out;
    }
}
