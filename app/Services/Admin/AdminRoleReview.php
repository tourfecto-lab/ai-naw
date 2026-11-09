<?php

/**
 * Tourfecto - مراجعة أدوار الأدمن (حوكمة)
 *
 *  - admins(): كل حساب admin/super_admin: تاريخ الإنشاء، أنشأه مين (لو معروف)، آخر دخول، حالة 2FA.
 *  - demote(): تنزيل أدمن لمدير (manager). Super Admin فقط، بإعادة كتابة باسوردك، ومش آخر Super Admin،
 *    ومش المالك الأساسي ولا نفسك. كل محاولة (نجحت أو فشلت) بتتسجّل في سجل نشاط الأدمن.
 *  - scanAndAlert(): بيقارن الأدمنز الحاليين بلقطة محفوظة، ولو ظهر أدمن جديد أو دور اترفع بيبعت تنبيه للمالك
 *    (نفس قناة AdminAlertService). أول تشغيل بيحفظ اللقطة من غير تنبيه.
 *  - without2fa(): الأدمنز اللي من غير تحقق بخطوتين (لفحص صحة المنصة).
 */
class AdminRoleReview
{
    public const ADMIN_ROLES = ['admin', 'super_admin'];
    public const SNAPSHOT_KEY = 'admin_roles_snapshot';
    /** محاولات باسورد غلط قبل ما التنزيل يتقفل مؤقتًا */
    public const MAX_BAD_PASSWORDS = 5;
    public const LOCK_MINUTES = 15;

    // ------------------------------------------------------------------ القائمة

    public static function admins(?Database $db = null): array
    {
        $db = $db ?: Database::getInstance();
        $rows = $db->query(
            "SELECT id, email, role, status, company_name, display_name, created_at, last_login, two_factor_enabled
               FROM users WHERE role IN ('admin','super_admin') AND deleted_at IS NULL ORDER BY (role = 'super_admin') DESC, id ASC"
        ) ?: [];
        $owner = AdminAccess::primaryOwnerId();
        $out = [];
        foreach ($rows as $r) {
            $id = (int) $r['id'];
            $profile = AdminAccess::staffProfile(['id' => $id, 'role' => $r['role']]);
            $out[] = [
                'id' => $id,
                'email' => $r['email'],
                'name' => trim((string) ($r['display_name'] ?: $r['company_name'])),
                'role' => $r['role'],
                'staff_role' => $profile['role'],
                'status' => $r['status'],
                'created_at' => $r['created_at'],
                'created_by' => AdminActivityLog::creatorOf($id),
                'last_login' => $r['last_login'],
                'two_factor' => !empty($r['two_factor_enabled']),
                'is_primary_owner' => $id === $owner,
            ];
        }
        return $out;
    }

    /** @return array<int,array{id:int,email:string,role:string}> */
    public static function without2fa(?Database $db = null): array
    {
        $db = $db ?: Database::getInstance();
        $rows = $db->query(
            "SELECT id, email, role FROM users
              WHERE role IN ('admin','super_admin') AND deleted_at IS NULL AND status = 'active' AND (two_factor_enabled IS NULL OR two_factor_enabled = 0)
              ORDER BY id ASC"
        ) ?: [];
        return array_map(static fn ($r) => ['id' => (int) $r['id'], 'email' => (string) $r['email'], 'role' => (string) $r['role']], $rows);
    }

    // ------------------------------------------------------------------ التنزيل

    /**
     * @param array $actor الجلسة الحالية (id مطلوب؛ الدور بيتقرا من القاعدة مش من الجلسة)
     * @return array{ok:bool,error?:string,code?:int,before?:array,after?:array}
     */
    public static function demote(array $actor, int $targetId, string $password, ?Database $db = null): array
    {
        $db = $db ?: Database::getInstance();
        $actorId = (int) ($actor['id'] ?? 0);
        $fail = static function (string $msg, int $code, string $why) use ($actor, $targetId): array {
            AdminActivityLog::record($actor, 'role.demote_failed', 'users', $targetId, [], [], ['reason' => $why]);
            return ['ok' => false, 'error' => $msg, 'code' => $code];
        };

        $a = $actorId > 0 ? ($db->query('SELECT id, email, role, password_hash FROM users WHERE id = ? AND deleted_at IS NULL LIMIT 1', [$actorId])[0] ?? null) : null;
        if (!$a || $a['role'] !== 'super_admin') {
            return $fail('تنزيل الأدمن متاح للـ Super Admin فقط', 403, 'actor_not_super_admin');
        }
        $actor = ['id' => $actorId, 'email' => $a['email'], 'role' => $a['role']];

        if (self::recentBadPasswords($db, $actorId) >= self::MAX_BAD_PASSWORDS) {
            return ['ok' => false, 'error' => 'محاولات باسورد غلط كتير. استنى ' . self::LOCK_MINUTES . ' دقيقة وحاول تاني.', 'code' => 429];
        }
        if ($password === '' || !password_verify($password, (string) $a['password_hash'])) {
            AdminActivityLog::record($actor, 'role.demote_failed', 'users', $targetId, [], [], ['reason' => 'bad_password']);
            return ['ok' => false, 'error' => 'الباسورد غلط - اكتب باسورد حسابك الحالي', 'code' => 403];
        }
        if ($targetId === $actorId) {
            return $fail('مينفعش تنزّل نفسك', 403, 'self');
        }
        $t = $db->query("SELECT id, email, role FROM users WHERE id = ? AND role IN ('admin','super_admin') AND deleted_at IS NULL LIMIT 1", [$targetId])[0] ?? null;
        if (!$t) {
            return $fail('الحساب مش أدمن أو مش موجود', 404, 'target_not_admin');
        }
        if ($targetId === AdminAccess::primaryOwnerId()) {
            return $fail('ده حساب المالك الأساسي للمنصة - مينفعش يتنزّل', 403, 'primary_owner');
        }
        if ($t['role'] === 'super_admin') {
            $n = (int) ($db->query("SELECT COUNT(*) c FROM users WHERE role = 'super_admin' AND deleted_at IS NULL")[0]['c'] ?? 0);
            if ($n <= 1) {
                return $fail('ده آخر Super Admin في المنصة - مينفعش يتنزّل', 409, 'last_super_admin');
            }
        }

        $before = ['role' => $t['role'], 'staff_role' => AdminAccess::staffProfile(['id' => $targetId, 'role' => $t['role']])['role']];
        $db->exec("UPDATE users SET role = 'manager' WHERE id = ?", [$targetId]);
        foreach (['DELETE FROM admin_staff WHERE user_id = ?', 'UPDATE user_refresh_tokens SET revoked_at = NOW() WHERE user_id = ? AND revoked_at IS NULL', 'UPDATE users SET api_token = NULL WHERE id = ?'] as $sql) {
            try {
                $db->exec($sql, [$targetId]);
            } catch (\Throwable $e) {
                // جدول/عمود مش موجود على السيرفر ده
            }
        }
        AdminAccess::resetCache();
        $after = ['role' => 'manager'];
        AdminActivityLog::record($actor, 'role.demoted', 'users', $targetId, $before, $after, [], (string) $t['email']);
        return ['ok' => true, 'before' => $before, 'after' => $after];
    }

    private static function recentBadPasswords(Database $db, int $actorId): int
    {
        if (!AdminActivityLog::tableExists()) {
            return 0;
        }
        try {
            return (int) ($db->query(
                "SELECT COUNT(*) c FROM admin_activity_log WHERE actor_id = ? AND action = 'role.demote_failed' AND meta_json LIKE '%bad_password%' AND created_at >= DATE_SUB(NOW(), INTERVAL " . (int) self::LOCK_MINUTES . ' MINUTE)',
                [$actorId]
            )[0]['c'] ?? 0);
        } catch (\Throwable $e) {
            return 0;
        }
    }

    // ------------------------------------------------------------------ التنبيه

    /**
     * يقارن بلقطة الأدمنز المحفوظة. دالة نقية للاختبار.
     * @param array<string,string> $snapshot id => role
     * @param array<int,array{id:int|string,email:string,role:string}> $current
     * @return array<int,array{id:int,email:string,role:string,from:?string}>
     */
    public static function diff(array $snapshot, array $current): array
    {
        $rank = ['admin' => 1, 'super_admin' => 2];
        $changes = [];
        foreach ($current as $u) {
            $id = (string) $u['id'];
            $old = $snapshot[$id] ?? null;
            if ($old === null || ($rank[$u['role']] ?? 0) > ($rank[$old] ?? 0)) {
                $changes[] = ['id' => (int) $u['id'], 'email' => (string) $u['email'], 'role' => (string) $u['role'], 'from' => $old];
            }
        }
        return $changes;
    }

    /**
     * @param callable|null $sender function(string $subject, string $html, string $text): array{sent:bool}
     * @return array{seeded:bool,changes:array,sent:bool}
     */
    public static function scanAndAlert(?callable $sender = null, ?Database $db = null): array
    {
        $db = $db ?: Database::getInstance();
        $settings = new SystemSettingsService();
        $current = $db->query("SELECT id, email, role FROM users WHERE role IN ('admin','super_admin') AND deleted_at IS NULL ORDER BY id ASC") ?: [];
        $nowMap = [];
        foreach ($current as $u) {
            $nowMap[(string) $u['id']] = (string) $u['role'];
        }
        $raw = $settings->get(self::SNAPSHOT_KEY, '');
        $snapshot = $raw !== '' ? json_decode($raw, true) : null;
        if (!is_array($snapshot)) {
            $settings->set(self::SNAPSHOT_KEY, json_encode($nowMap));
            return ['seeded' => true, 'changes' => [], 'sent' => false];
        }
        $changes = self::diff($snapshot, $current);
        if (!$changes) {
            // تنزيل/حذف: نحدّث اللقطة بصمت عشان رجوع الدور بعدين يتنبّه عليه
            if ($nowMap !== $snapshot) {
                $settings->set(self::SNAPSHOT_KEY, json_encode($nowMap));
            }
            return ['seeded' => false, 'changes' => [], 'sent' => false];
        }

        $lines = [];
        foreach ($changes as $c) {
            $lines[] = '• ' . $c['email'] . ($c['from'] === null ? ' — بقى ' : ' — اترفع من ' . $c['from'] . ' إلى ') . $c['role'];
        }
        $subject = '⚠️ تغيير في صلاحيات الأدمن - Tourfecto';
        $text = "حصل تغيير في حسابات الأدمن:\n" . implode("\n", $lines) . "\n\nلو مش أنت اللي عملته: افتح /admin/role-review ونزّل الحساب فورًا وغيّر باسوردك.";
        $html = '<div dir="rtl" style="font-family:Tahoma,Arial;max-width:600px;white-space:pre-line;line-height:1.8">' . htmlspecialchars($text, ENT_QUOTES, 'UTF-8') . '</div>';
        try {
            $r = $sender ? $sender($subject, $html, $text) : (new AdminAlertService($db))->deliver($subject, $html, $text);
        } catch (\Throwable $e) {
            $r = ['sent' => false];
        }
        $sent = !empty($r['sent']);
        if ($sent) {
            $settings->set(self::SNAPSHOT_KEY, json_encode($nowMap));
        }
        return ['seeded' => false, 'changes' => $changes, 'sent' => $sent];
    }

    /** استدعاء آمن بعد أي تغيير دور: عمره ما يكسر العملية الأصلية */
    public static function scanQuietly(): void
    {
        try {
            self::scanAndAlert();
        } catch (\Throwable $e) {
            error_log('[AdminRoleReview] scan failed: ' . $e->getMessage());
        }
    }
}
