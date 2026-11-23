<?php

/** مدير النجاح والتفعيل: تجارب بتخلص، عملاء ساكنين، وإيميلات تفعيل مستحقة. */
class OfficeSuccessManager extends OfficeEmployee
{
    public function generate(): array
    {
        $out = [];
        $trials = OfficeStore::rows(
            "SELECT s.id AS sub_id, u.id AS user_id, COALESCE(NULLIF(u.company_name,''), u.email) AS label, s.trial_ends_at
               FROM subscriptions s JOIN users u ON u.id = s.user_id
              WHERE s.status = 'trialing' AND s.trial_ends_at > NOW() AND s.trial_ends_at <= DATE_ADD(NOW(), INTERVAL 2 DAY) AND " . self::CUSTOMER . "
              ORDER BY s.trial_ends_at ASC LIMIT 15"
        );
        foreach ($trials as $t) {
            $left = max(0, (int) floor((strtotime((string) $t['trial_ends_at']) - OfficeStore::now()) / 3600));
            $out[] = [
                'key' => 'trial-ending:' . (int) $t['sub_id'],
                'title' => 'تجربة ' . mb_substr((string) $t['label'], 0, 60) . ' بتخلص بعد ' . $left . ' ساعة',
                'why' => 'آخر يومين في التجربة هما أفضل وقت لمكالمة أو رسالة تفتح بيها موضوع الاشتراك قبل ما العميل ينسى.',
                'evidence' => ['العميل' => (string) $t['label'], 'تنتهي' => (string) $t['trial_ends_at'], 'رقم العميل' => (int) $t['user_id']],
                'action' => null,
                'link' => '/admin/trials',
                'priority' => $left <= 24 ? 1 : 2,
                'due_hours' => max(1, $left),
            ];
        }

        $quiet = OfficeStore::rows(
            "SELECT u.id, COALESCE(NULLIF(u.company_name,''), u.email) AS label, u.last_login
               FROM users u
              WHERE " . self::CUSTOMER . " AND u.last_login IS NOT NULL AND u.last_login < DATE_SUB(NOW(), INTERVAL 14 DAY)
                AND EXISTS (SELECT 1 FROM subscriptions p WHERE p.user_id = u.id AND p.status = 'active' AND COALESCE(p.price,0) > 0)
              ORDER BY u.last_login ASC LIMIT 30"
        );
        if ($quiet) {
            $out[] = [
                'key' => 'inactive-paying:' . $this->bucket('week'),
                'title' => count($quiet) . ' عميل بيدفع ومادخلش من أكتر من أسبوعين',
                'why' => 'العميل اللي بيدفع وبطّل يدخل هو أول واحد هيلغي. رسالة شخصية دلوقتي أرخص بكتير من تعويضه بعدين.',
                'evidence' => ['العملاء' => $this->names($quiet, 'label', 5), 'أقدم دخول' => (string) $quiet[0]['last_login']],
                'action' => null,
                'link' => '/admin/customers-health',
                'priority' => 2,
                'due_hours' => 72,
            ];
        }

        $due = $this->dueActivationCount();
        if ($due > 0) {
            $out[] = [
                'key' => 'activation-due:' . $this->bucket('day'),
                'title' => $due . ' إيميل تفعيل مستحق للعملاء الجداد',
                'why' => 'عملاء وصلوا ليوم 1/3/7/14 وماوصلهمش إيميل التفعيل لحد دلوقتي. الإرسال بيمشي على ميزانية البريد العادي ويحترم إلغاء الاشتراك.',
                'evidence' => ['مستحق' => $due],
                'action' => ['type' => 'activation_run', 'payload' => ['limit' => 50]],
                'link' => '/admin/adoption',
                'priority' => 2,
                'due_hours' => 24,
            ];
        }
        return $out;
    }

    private function dueActivationCount(): int
    {
        if (!class_exists('ActivationService') || !OfficeStore::tableExists('activation_emails')) {
            return 0;
        }
        $users = OfficeStore::rows(
            "SELECT u.id, u.created_at FROM users u
              WHERE " . self::CUSTOMER . " AND u.created_at >= DATE_SUB(NOW(), INTERVAL 22 DAY) AND u.created_at <= DATE_SUB(NOW(), INTERVAL 1 DAY)
              ORDER BY u.id DESC LIMIT 300"
        );
        $n = 0;
        foreach ($users as $u) {
            $m = ActivationService::dueMilestone((OfficeStore::now() - strtotime((string) $u['created_at'])) / 86400);
            if ($m === null) {
                continue;
            }
            $sent = (int) OfficeStore::value('SELECT COUNT(*) FROM activation_emails WHERE user_id = ? AND milestone = ?', [(int) $u['id'], $m]);
            if ($sent === 0) {
                $n++;
            }
        }
        return $n;
    }
}
