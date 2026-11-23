<?php

/** مسؤول الأمان: أدمن من غير 2FA، محاولات دخول مشبوهة، ومراجعة الأدوار الدورية. قراءة فقط. */
class OfficeSecurityOfficer extends OfficeEmployee
{
    public function generate(): array
    {
        $out = [];
        $bad = class_exists('AdminRoleReview') ? $this->safe(static fn () => AdminRoleReview::without2fa()) : [];
        if ($bad) {
            $out[] = [
                'key' => 'admin-no-2fa:' . $this->bucket('week'),
                'title' => count($bad) . ' حساب أدمن من غير تحقق بخطوتين',
                'why' => 'حساب الأدمن من غير 2FA هو أخطر نقطة ضعف: أي باسورد مسرّب يعني تحكم كامل في المنصة.',
                'evidence' => ['الحسابات' => implode('، ', array_map(static fn ($b) => (string) $b['email'], array_slice($bad, 0, 5))), 'العدد' => count($bad)],
                'action' => null,
                'link' => '/admin/role-review',
                'priority' => 1,
                'due_hours' => 24,
            ];
        }

        $ips = OfficeStore::rows(
            "SELECT ip_address, COUNT(*) AS fails, COUNT(DISTINCT email_attempted) AS emails, MAX(created_at) AS last_at
               FROM login_history WHERE status = 'failed' AND created_at >= DATE_SUB(NOW(), INTERVAL 24 HOUR) AND ip_address IS NOT NULL AND ip_address <> ''
              GROUP BY ip_address HAVING COUNT(*) >= 10 ORDER BY fails DESC LIMIT 5"
        );
        foreach ($ips as $r) {
            $ok = (int) OfficeStore::value(
                "SELECT COUNT(*) FROM login_history WHERE status = 'success' AND ip_address = ? AND created_at >= DATE_SUB(NOW(), INTERVAL 24 HOUR)",
                [(string) $r['ip_address']]
            );
            $out[] = [
                'key' => 'suspicious-ip:' . md5((string) $r['ip_address']) . ':' . $this->bucket('day'),
                'title' => (int) $r['fails'] . ' محاولة دخول فاشلة من IP واحد آخر 24 ساعة',
                'why' => 'محاولات متكررة على ' . (int) $r['emails'] . ' إيميل مختلف من نفس العنوان' . ($ok > 0 ? '، وفيه ' . $ok . ' دخول ناجح من نفس العنوان (راجعه فورًا).' : '.') . ' ممكن تخمين باسورد.',
                'evidence' => ['IP' => (string) $r['ip_address'], 'محاولات فاشلة' => (int) $r['fails'], 'إيميلات مختلفة' => (int) $r['emails'], 'دخول ناجح' => $ok, 'آخر محاولة' => (string) $r['last_at']],
                'action' => null,
                'link' => '/admin/login-history',
                'priority' => $ok > 0 ? 1 : 2,
                'due_hours' => $ok > 0 ? 4 : 24,
            ];
        }

        $admins = (int) OfficeStore::value("SELECT COUNT(*) FROM users WHERE role IN ('admin','super_admin') AND deleted_at IS NULL AND status = 'active'");
        if ($admins > 0) {
            $out[] = [
                'key' => 'role-review:' . $this->bucket('month'),
                'title' => 'مراجعة الأدوار الشهرية: ' . $admins . ' حساب أدمن',
                'why' => 'مرة في الشهر راجع مين عنده صلاحية أدمن وهل لسه محتاجها. نزّل أي حساب مش محتاج.',
                'evidence' => ['حسابات الأدمن' => $admins],
                'action' => null,
                'link' => '/admin/role-review',
                'priority' => 3,
                'due_hours' => 168,
            ];
        }
        return $out;
    }

    private function safe(callable $f): array
    {
        try {
            return (array) $f();
        } catch (Throwable $e) {
            return [];
        }
    }
}
