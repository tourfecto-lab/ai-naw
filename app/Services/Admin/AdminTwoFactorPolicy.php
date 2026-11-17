<?php

/**
 * Tourfecto - سياسة التحقق بخطوتين للأدمن
 *
 * الإعداد admin_2fa_policy: off (الافتراضي - من غير تغيير) | warn (بانر في كل صفحات الأدمن) | enforce (الأدمن من غير 2FA
 * مايدخلش أي صفحة/API أدمن غير بعد تفعيله، بعد فترة سماح بالأيام تتحسب من لحظة تفعيل enforce).
 *
 * ضمانات:
 *  - مفيش enforce إلا لو فيه Super Admin نشط واحد على الأقل مفعّل عليه 2FA بالفعل (مايتقفلش حد بره).
 *  - مسارات إعداد الـ2FA والبروفايل وتسجيل الخروج مسموحة دايمًا (isAlwaysAllowedPath).
 *  - إعادة ضبط 2FA لأدمن تانٍ: Super Admin فقط + باسورده + تتسجّل في سجل النشاط + تنبيه للمالك.
 *  - كود TOTP مايتقبلش مرتين (replay): بنحفظ آخر خطوة زمنية اتقبلت لكل مستخدم.
 */
class AdminTwoFactorPolicy
{
    public const KEY_MODE = 'admin_2fa_policy';
    public const KEY_GRACE_DAYS = 'admin_2fa_grace_days';
    public const KEY_SINCE = 'admin_2fa_enforce_since';
    public const MODES = ['off', 'warn', 'enforce'];
    public const DEFAULT_GRACE_DAYS = 7;
    public const MAX_GRACE_DAYS = 90;
    public const DISMISS_COOKIE = 'adm2fa_dismiss';
    public const SETUP_URL = '/profile/settings#2fa';
    public const MAX_BAD_PASSWORDS = 5;
    public const LOCK_MINUTES = 15;

    // ------------------------------------------------------------------ الإعدادات

    private static function settings(): SystemSettingsService
    {
        return new SystemSettingsService();
    }

    public static function mode(): string
    {
        try {
            $m = strtolower(trim(self::settings()->get(self::KEY_MODE, 'off')));
        } catch (\Throwable $e) {
            return 'off';
        }
        return in_array($m, self::MODES, true) ? $m : 'off';
    }

    public static function graceDays(): int
    {
        try {
            $raw = self::settings()->get(self::KEY_GRACE_DAYS, '');
        } catch (\Throwable $e) {
            $raw = '';
        }
        return $raw === '' ? self::DEFAULT_GRACE_DAYS : max(0, min(self::MAX_GRACE_DAYS, (int) $raw));
    }

    /** لحظة تفعيل enforce (Y-m-d H:i:s) أو null */
    public static function enforceSince(): ?string
    {
        try {
            $v = trim(self::settings()->get(self::KEY_SINCE, ''));
        } catch (\Throwable $e) {
            return null;
        }
        return $v !== '' ? $v : null;
    }

    /** timestamp نهاية فترة السماح أو null لو enforce مش شغال */
    public static function graceEndsAt(?int $now = null): ?int
    {
        $since = self::enforceSince();
        if ($since === null) {
            return null;
        }
        $t = strtotime($since);
        return $t === false ? null : $t + self::graceDays() * 86400;
    }

    public static function inGrace(?int $now = null): bool
    {
        $end = self::graceEndsAt($now);
        return $end !== null && ($now ?? time()) < $end;
    }

    // ------------------------------------------------------------------ القرار

    /** المسارات اللي مالهاش علاقة بلوحة الأدمن ومسموحة دايمًا حتى في enforce (إعداد 2FA، البروفايل، الخروج) */
    public static function isAlwaysAllowedPath(string $path): bool
    {
        $path = '/' . trim($path, '/');
        foreach (['#^/profile(/|$)#', '#^/api/user/2fa(/|$)#', '#^/api/user/profile$#', '#^/logout$#', '#^/api/auth/logout$#', '#^/login/2fa#'] as $re) {
            if (preg_match($re, $path)) {
                return true;
            }
        }
        return false;
    }

    /**
     * @param array{id?:int|string,role?:string} $user
     * @return array{state:string,mode:string,days_left?:int,reason?:string}  state: ok | warn | block
     */
    public static function evaluate(array $user, string $path, ?int $now = null, ?Database $db = null): array
    {
        $mode = self::mode();
        $base = ['state' => 'ok', 'mode' => $mode];
        if ($mode === 'off' || !in_array((string) ($user['role'] ?? ''), AdminRoleReview::ADMIN_ROLES, true)) {
            return $base;
        }
        if (self::isAlwaysAllowedPath($path) || self::userHas2fa((int) ($user['id'] ?? 0), $db)) {
            return $base;
        }
        if ($mode === 'warn') {
            return ['state' => 'warn', 'mode' => $mode];
        }
        // enforce
        if (self::inGrace($now)) {
            $end = (int) self::graceEndsAt($now);
            return ['state' => 'warn', 'mode' => $mode, 'days_left' => max(1, (int) ceil(($end - ($now ?? time())) / 86400))];
        }
        return ['state' => 'block', 'mode' => $mode, 'reason' => 'admin_2fa_required'];
    }

    public static function userHas2fa(int $uid, ?Database $db = null): bool
    {
        try {
            $db = $db ?: Database::getInstance();
            $r = $db->query('SELECT two_factor_enabled FROM users WHERE id = ? LIMIT 1', [$uid]);
            return !empty($r[0]['two_factor_enabled']);
        } catch (\Throwable $e) {
            return true; // مانقفلش اللوحة لو مش قادرين نتأكد
        }
    }

    // ------------------------------------------------------------------ تغيير السياسة

    /**
     * @param array $actor الجلسة (الدور بيتقرا من القاعدة)
     * @return array{ok:bool,error?:string,code?:int,mode?:string,grace_days?:int}
     */
    public static function setPolicy(array $actor, string $mode, ?int $graceDays = null, ?Database $db = null): array
    {
        $db = $db ?: Database::getInstance();
        $actorId = (int) ($actor['id'] ?? 0);
        $a = $actorId > 0 ? ($db->query('SELECT id, email, role FROM users WHERE id = ? AND deleted_at IS NULL LIMIT 1', [$actorId])[0] ?? null) : null;
        if (!$a || $a['role'] !== 'super_admin') {
            return ['ok' => false, 'error' => 'تغيير سياسة 2FA متاح للـ Super Admin فقط', 'code' => 403];
        }
        $actor = ['id' => $actorId, 'email' => $a['email'], 'role' => $a['role']];
        $mode = strtolower(trim($mode));
        if (!in_array($mode, self::MODES, true)) {
            return ['ok' => false, 'error' => 'قيمة السياسة غير صحيحة (off / warn / enforce)', 'code' => 422];
        }
        if ($graceDays !== null && ($graceDays < 0 || $graceDays > self::MAX_GRACE_DAYS)) {
            return ['ok' => false, 'error' => 'فترة السماح من 0 إلى ' . self::MAX_GRACE_DAYS . ' يوم', 'code' => 422];
        }
        if ($mode === 'enforce' && self::superAdminsWith2fa($db) < 1) {
            AdminActivityLog::record($actor, 'admin2fa.policy_failed', 'settings', null, [], ['mode' => $mode], ['reason' => 'no_super_admin_with_2fa']);
            return ['ok' => false, 'error' => 'مينفعش تفعّل الإلزام قبل ما Super Admin واحد على الأقل يفعّل 2FA على حسابه (عشان ماتتقفلش خارج اللوحة). فعّله على حسابك الأول.', 'code' => 409];
        }

        $s = self::settings();
        $before = ['mode' => self::mode(), 'grace_days' => self::graceDays()];
        if ($graceDays !== null) {
            $s->set(self::KEY_GRACE_DAYS, (string) $graceDays);
        }
        if ($mode === 'enforce') {
            // فترة السماح بتتحسب من لحظة التحويل لـ enforce (مش كل مرة بتتحفظ فيها نفس القيمة)
            if ($before['mode'] !== 'enforce' || self::enforceSince() === null) {
                $s->set(self::KEY_SINCE, date('Y-m-d H:i:s'));
            }
        } else {
            $s->set(self::KEY_SINCE, '');
        }
        $s->set(self::KEY_MODE, $mode);
        $after = ['mode' => $mode, 'grace_days' => self::graceDays()];
        AdminActivityLog::record($actor, 'admin2fa.policy_changed', 'settings', null, $before, $after);
        return ['ok' => true, 'mode' => $mode, 'grace_days' => $after['grace_days']];
    }

    /** عدد الـ Super Admin النشطين اللي مفعّل عليهم 2FA */
    public static function superAdminsWith2fa(?Database $db = null): int
    {
        $db = $db ?: Database::getInstance();
        return (int) ($db->query(
            "SELECT COUNT(*) c FROM users WHERE role = 'super_admin' AND deleted_at IS NULL AND status = 'active' AND two_factor_enabled = 1"
        )[0]['c'] ?? 0);
    }

    // ------------------------------------------------------------------ إعادة ضبط 2FA لأدمن

    /**
     * @param callable|null $sender function(string $subject, string $html, string $text): array{sent:bool}
     * @return array{ok:bool,error?:string,code?:int,alerted?:bool}
     */
    public static function resetFor(array $actor, int $targetId, string $password, ?callable $sender = null, ?Database $db = null): array
    {
        $db = $db ?: Database::getInstance();
        $actorId = (int) ($actor['id'] ?? 0);
        $a = $actorId > 0 ? ($db->query('SELECT id, email, role, password_hash FROM users WHERE id = ? AND deleted_at IS NULL LIMIT 1', [$actorId])[0] ?? null) : null;
        $actorRow = $a ? ['id' => $actorId, 'email' => $a['email'], 'role' => $a['role']] : $actor;
        $fail = static function (string $msg, int $code, string $why) use ($actorRow, $targetId): array {
            AdminActivityLog::record($actorRow, 'admin2fa.reset_failed', 'users', $targetId, [], [], ['reason' => $why]);
            return ['ok' => false, 'error' => $msg, 'code' => $code];
        };

        if (!$a || $a['role'] !== 'super_admin') {
            return $fail('إعادة ضبط 2FA لأدمن متاحة للـ Super Admin فقط', 403, 'actor_not_super_admin');
        }
        if (self::recentBadPasswords($db, $actorId) >= self::MAX_BAD_PASSWORDS) {
            return ['ok' => false, 'error' => 'محاولات باسورد غلط كتير. استنى ' . self::LOCK_MINUTES . ' دقيقة وحاول تاني.', 'code' => 429];
        }
        if ($password === '' || !password_verify($password, (string) $a['password_hash'])) {
            AdminActivityLog::record($actorRow, 'admin2fa.reset_failed', 'users', $targetId, [], [], ['reason' => 'bad_password']);
            return ['ok' => false, 'error' => 'الباسورد غلط - اكتب باسورد حسابك الحالي', 'code' => 403];
        }
        if ($targetId === $actorId) {
            return $fail('مينفعش تعيد ضبط 2FA لحسابك من هنا (استخدم إعدادات حسابك)', 403, 'self');
        }
        $t = $db->query('SELECT id, email, role, two_factor_enabled FROM users WHERE id = ? AND deleted_at IS NULL LIMIT 1', [$targetId])[0] ?? null;
        if (!$t) {
            return $fail('الحساب مش موجود', 404, 'target_missing');
        }
        if (empty($t['two_factor_enabled'])) {
            return ['ok' => false, 'error' => 'التحقق بخطوتين مش مفعّل أصلًا على الحساب ده', 'code' => 422];
        }

        $db->exec('UPDATE users SET two_factor_enabled = 0, two_factor_secret = NULL, two_factor_recovery_codes = NULL, two_factor_confirmed_at = NULL WHERE id = ?', [$targetId]);
        try {
            self::settings()->set(self::lastStepKey($targetId), '');
        } catch (\Throwable $e) {
        }
        AdminActivityLog::record($actorRow, 'admin2fa.reset', 'users', $targetId, ['two_factor' => true], ['two_factor' => false], [], (string) $t['email']);

        $subject = '⚠️ إعادة ضبط التحقق بخطوتين لحساب أدمن - Tourfecto';
        $text = $actorRow['email'] . ' أعاد ضبط 2FA للحساب ' . $t['email'] . " (" . $t['role'] . ").\nلو مش أنت أو مش متوقع: افتح /admin/activity-log وغيّر باسوردك فورًا.";
        $html = '<div dir="rtl" style="font-family:Tahoma,Arial;max-width:600px;white-space:pre-line;line-height:1.8">' . htmlspecialchars($text, ENT_QUOTES, 'UTF-8') . '</div>';
        $alerted = false;
        try {
            $r = $sender ? $sender($subject, $html, $text) : (new AdminAlertService($db))->deliver($subject, $html, $text);
            $alerted = !empty($r['sent']);
        } catch (\Throwable $e) {
        }
        return ['ok' => true, 'alerted' => $alerted];
    }

    private static function recentBadPasswords(Database $db, int $actorId): int
    {
        if (!AdminActivityLog::tableExists()) {
            return 0;
        }
        try {
            return (int) ($db->query(
                "SELECT COUNT(*) c FROM admin_activity_log WHERE actor_id = ? AND action = 'admin2fa.reset_failed' AND meta_json LIKE '%bad_password%' AND created_at >= DATE_SUB(NOW(), INTERVAL " . (int) self::LOCK_MINUTES . ' MINUTE)',
                [$actorId]
            )[0]['c'] ?? 0);
        } catch (\Throwable $e) {
            return 0;
        }
    }

    // ------------------------------------------------------------------ TOTP بحماية replay

    public static function lastStepKey(int $uid): string
    {
        return '2fa_last_step_' . $uid;
    }

    /**
     * يتحقق من كود TOTP ويرفض لو الكود (أو أي كود أقدم) اتستخدم قبل كده. بيحفظ الخطوة عند القبول.
     */
    public static function verifyTotpOnce(int $uid, string $secret, string $code, ?int $now = null): bool
    {
        if ($secret === '') {
            return false;
        }
        $step = TotpService::matchStep($secret, $code, 1, $now);
        if ($step === null) {
            return false;
        }
        $s = self::settings();
        $key = self::lastStepKey($uid);
        $last = (int) $s->get($key, '0');
        if ($step <= $last) {
            return false;
        }
        $s->set($key, (string) $step);
        return true;
    }

    // ------------------------------------------------------------------ البانر (warn)

    public static function bannerHtml(array $eval): string
    {
        $msg = !empty($eval['days_left'])
            ? 'لوحة الأدمن هتتقفل عليك بعد ' . (int) $eval['days_left'] . ' يوم لو ماتفعّلتش التحقق بخطوتين (2FA).'
            : 'حسابك أدمن من غير تحقق بخطوتين (2FA). فعّله دلوقتي لحماية المنصة.';
        return '<div id="adm2fa-banner" dir="rtl" style="position:sticky;top:0;z-index:99999;background:#B26A00;color:#fff;padding:10px 14px;font:14px/1.6 Tahoma,Arial,sans-serif;display:flex;gap:12px;align-items:center;justify-content:center;flex-wrap:wrap">'
            . '<span>⚠️ ' . htmlspecialchars($msg, ENT_QUOTES, 'UTF-8') . '</span>'
            . '<a href="' . self::SETUP_URL . '" style="color:#fff;font-weight:700;text-decoration:underline">فعّل 2FA</a>'
            . '<button type="button" onclick="document.cookie=\'' . self::DISMISS_COOKIE . '=1;path=/;max-age=86400;SameSite=Lax\';this.parentNode.remove()" style="background:transparent;border:1px solid #fff;color:#fff;border-radius:6px;padding:2px 10px;cursor:pointer">إخفاء 24 ساعة</button></div>';
    }

    /** يحقن البانر بعد <body> في أي صفحة HTML تتولّد بعد كده (بدون ما نعدّل كل صفحة أدمن) */
    public static function injectBanner(string $html, array $eval): string
    {
        if (stripos($html, '<body') === false || strpos($html, 'id="adm2fa-banner"') !== false) {
            return $html;
        }
        $banner = self::bannerHtml($eval);
        return (string) preg_replace('/(<body\b[^>]*>)/i', '$1' . str_replace(['\\', '$'], ['\\\\', '\\$'], $banner), $html, 1);
    }

    // ------------------------------------------------------------------ لقطة للعرض

    /** @return array{mode:string,grace_days:int,enforce_since:?string,grace_ends:?string,in_grace:bool,super_admins_with_2fa:int,can_enforce:bool} */
    public static function snapshot(?Database $db = null): array
    {
        $end = self::graceEndsAt();
        $n = 0;
        try {
            $n = self::superAdminsWith2fa($db);
        } catch (\Throwable $e) {
        }
        return [
            'mode' => self::mode(),
            'grace_days' => self::graceDays(),
            'enforce_since' => self::enforceSince(),
            'grace_ends' => $end ? date('Y-m-d H:i:s', $end) : null,
            'in_grace' => self::inGrace(),
            'super_admins_with_2fa' => $n,
            'can_enforce' => $n >= 1,
        ];
    }
}
