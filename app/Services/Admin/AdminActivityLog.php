<?php

/**
 * Tourfecto - سجل نشاط الأدمن (حوكمة)
 *
 * كل تغيير حالة من جهة الأدمن (تغيير دور، إنشاء/حذف/إيقاف حساب، باسورد، باقة، إعدادات، تطبيق تحديثات
 * قاعدة البيانات، انتحال) بيتكتب هنا: مين / إيه / إمتى / IP / القيمة قبل وبعد.
 *
 *  - مفيش أسرار: أي مفتاح اسمه فيه password/secret/token/key/hash/otp/cvv بيتخبّى، والقيم الطويلة بتتقصّ.
 *  - لو الجدول لسه ماتعملش (قبل تطبيق ملف 2026_11_09_000010) التسجيل بيتخطّى بهدوء ومابيكسرش العملية الأصلية.
 *  - record() ما بترميش استثناء أبدًا.
 */
class AdminActivityLog
{
    private const SECRET_KEY = '/pass|secret|token|api[_-]?key|private|hash|otp|cvv|card|authorization|credential|signature/i';

    /** @var bool اتسجّل فيه حدث صريح في الطلب ده (عشان التسجيل العام ما يكرّرش) */
    public static $recordedThisRequest = false;

    /** @var bool|null */
    private static $tableOk = null;

    /** اسم الإجراء بالعربي للعرض */
    public const LABELS = [
        'account.role_changed' => 'تغيير دور حساب',
        'account.created' => 'إنشاء حساب',
        'account.updated' => 'تعديل حساب',
        'account.deleted' => 'حذف حساب',
        'account.hard_deleted' => 'حذف نهائي لحساب',
        'account.restored' => 'استرجاع حساب',
        'account.suspended' => 'إيقاف حساب',
        'account.activated' => 'تفعيل حساب',
        'account.password_set' => 'تعيين باسورد',
        'account.password_link' => 'إرسال رابط باسورد',
        'role.demoted' => 'تنزيل أدمن لمدير',
        'role.demote_failed' => 'محاولة تنزيل فشلت',
        'admin2fa.policy_changed' => 'تغيير سياسة 2FA للأدمن',
        'admin2fa.policy_failed' => 'رفض تغيير سياسة 2FA',
        'admin2fa.reset' => 'إعادة ضبط 2FA لأدمن',
        'admin2fa.reset_failed' => 'محاولة إعادة ضبط 2FA فشلت',
        'team.role_set' => 'تغيير دور موظف',
        'team.removed' => 'إزالة موظف من الفريق',
        'team.status' => 'إيقاف/تفعيل موظف',
        'plan.granted' => 'منح باقة',
        'plan.grant_ended' => 'إنهاء منحة باقة',
        'settings.updated' => 'تغيير إعدادات',
        'migrations.applied' => 'تطبيق تحديثات قاعدة البيانات',
        'migrations.blocked' => 'رفض تطبيق التحديثات',
        'impersonation.started' => 'دخول بحساب عميل',
        'activity.exported' => 'تصدير سجل النشاط',
        'admin.request' => 'إجراء أدمن (تسجيل عام)',
    ];

    // ------------------------------------------------------------------ الكتابة

    /**
     * @param array|null $actor صف المستخدم المنفّذ (id,email,role) — null = النظام
     */
    public static function record(?array $actor, string $action, ?string $targetType = null, $targetId = null, array $before = [], array $after = [], array $meta = [], ?string $targetLabel = null): bool
    {
        try {
            if (!self::tableExists()) {
                return false;
            }
            $db = Database::getInstance();
            $db->exec(
                'INSERT INTO admin_activity_log (actor_id, actor_email, actor_role, action, target_type, target_id, target_label, before_json, after_json, meta_json, ip_address, user_agent)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)',
                [
                    isset($actor['id']) ? (int) $actor['id'] : null,
                    isset($actor['email']) ? mb_substr((string) $actor['email'], 0, 191) : null,
                    isset($actor['role']) ? mb_substr((string) $actor['role'], 0, 30) : null,
                    mb_substr($action, 0, 80),
                    $targetType !== null ? mb_substr($targetType, 0, 40) : null,
                    $targetId !== null ? mb_substr((string) $targetId, 0, 64) : null,
                    $targetLabel !== null ? mb_substr($targetLabel, 0, 191) : null,
                    $before ? self::encode($before) : null,
                    $after ? self::encode($after) : null,
                    $meta ? self::encode($meta) : null,
                    substr((string) (function_exists('get_client_ip') ? get_client_ip() : ($_SERVER['REMOTE_ADDR'] ?? '')), 0, 45) ?: null,
                    isset($_SERVER['HTTP_USER_AGENT']) ? substr((string) $_SERVER['HTTP_USER_AGENT'], 0, 255) : null,
                ]
            );
            self::$recordedThisRequest = true;
            return true;
        } catch (\Throwable $e) {
            error_log('[AdminActivityLog] ' . $e->getMessage());
            return false;
        }
    }

    /** تسجيل عام لأي تعديل أدمن ماسجّلوش كود صريح (بيتنادى من AdminAccess بعد انتهاء الطلب) */
    public static function recordGenericIfNone(int $uid, string $method, string $path, int $status, array $fields = []): void
    {
        if (self::$recordedThisRequest || $status >= 400 || !self::tableExists()) {
            return;
        }
        try {
            $r = Database::getInstance()->query('SELECT id, email, role FROM users WHERE id = ? LIMIT 1', [$uid]);
            $actor = $r[0] ?? ['id' => $uid];
        } catch (\Throwable $e) {
            $actor = ['id' => $uid];
        }
        $parts = array_values(array_filter(explode('/', $path)));
        $objId = preg_match('#/(\d+)(/|$)#', $path, $m) ? $m[1] : null;
        self::record($actor, 'admin.request', $parts[2] ?? ($parts[1] ?? null), $objId, [], [], ['method' => strtoupper($method), 'path' => $path, 'status' => $status, 'fields' => array_slice($fields, 0, 25)]);
    }

    /** يخفي الأسرار ويقصّ القيم. دالة نقية (للاختبار). */
    public static function sanitize($value, int $depth = 0)
    {
        if (is_array($value)) {
            if ($depth > 4) {
                return '[…]';
            }
            $out = [];
            $i = 0;
            foreach ($value as $k => $v) {
                if (++$i > 40) {
                    $out['…'] = 'truncated';
                    break;
                }
                $out[$k] = is_string($k) && preg_match(self::SECRET_KEY, $k) ? '[hidden]' : self::sanitize($v, $depth + 1);
            }
            return $out;
        }
        if (is_string($value)) {
            return mb_strlen($value) > 300 ? mb_substr($value, 0, 300) . '…' : $value;
        }
        if (is_object($value)) {
            return '[object]';
        }
        return $value;
    }

    private static function encode(array $data): string
    {
        $j = json_encode(self::sanitize($data), JSON_UNESCAPED_UNICODE | JSON_PARTIAL_OUTPUT_ON_ERROR);
        return mb_substr((string) $j, 0, 8000);
    }

    // ------------------------------------------------------------------ القراءة

    public static function tableExists(): bool
    {
        if (self::$tableOk !== null) {
            return self::$tableOk;
        }
        try {
            Database::getInstance()->query('SELECT 1 FROM admin_activity_log LIMIT 1');
            return self::$tableOk = true;
        } catch (\Throwable $e) {
            return self::$tableOk = false;
        }
    }

    public static function resetCache(): void
    {
        self::$tableOk = null;
        self::$recordedThisRequest = false;
    }

    /** @return array{0:string,1:array} where + bind */
    public static function filterSql(array $f): array
    {
        $w = ['1 = 1'];
        $b = [];
        if (($q = trim((string) ($f['q'] ?? ''))) !== '') {
            $like = '%' . addcslashes($q, '%_\\') . '%';
            $w[] = '(a.action LIKE ? OR a.target_label LIKE ? OR a.target_id = ? OR a.actor_email LIKE ? OR a.ip_address = ?)';
            array_push($b, $like, $like, $q, $like, $q);
        }
        if (($act = trim((string) ($f['action'] ?? ''))) !== '') {
            $w[] = 'a.action = ?';
            $b[] = $act;
        }
        if ((int) ($f['actor'] ?? 0) > 0) {
            $w[] = 'a.actor_id = ?';
            $b[] = (int) $f['actor'];
        }
        if (($tt = trim((string) ($f['target_type'] ?? ''))) !== '') {
            $w[] = 'a.target_type = ?';
            $b[] = $tt;
        }
        foreach (['from' => '>=', 'to' => '<='] as $k => $op) {
            $d = (string) ($f[$k] ?? '');
            if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $d)) {
                $w[] = "a.created_at $op ?";
                $b[] = $d . ($k === 'from' ? ' 00:00:00' : ' 23:59:59');
            }
        }
        return [implode(' AND ', $w), $b];
    }

    /** @return array{items:array,total:int,page:int,per:int,table_missing:bool} */
    public static function search(array $filters, int $page = 1, int $per = 30): array
    {
        $per = max(10, min(100, $per));
        $page = max(1, $page);
        if (!self::tableExists()) {
            return ['items' => [], 'total' => 0, 'page' => $page, 'per' => $per, 'table_missing' => true];
        }
        [$where, $bind] = self::filterSql($filters);
        $db = Database::getInstance();
        $total = (int) ($db->query("SELECT COUNT(*) c FROM admin_activity_log a WHERE $where", $bind)[0]['c'] ?? 0);
        $items = $db->query(
            "SELECT a.* FROM admin_activity_log a WHERE $where ORDER BY a.id DESC LIMIT " . (int) $per . ' OFFSET ' . (int) (($page - 1) * $per),
            $bind
        ) ?: [];
        foreach ($items as &$it) {
            $it['label'] = self::LABELS[$it['action']] ?? $it['action'];
        }
        unset($it);
        return ['items' => $items, 'total' => $total, 'page' => $page, 'per' => $per, 'table_missing' => false];
    }

    /** صفوف التصدير (حد أقصى 5000) */
    public static function exportRows(array $filters): array
    {
        if (!self::tableExists()) {
            return [];
        }
        [$where, $bind] = self::filterSql($filters);
        return Database::getInstance()->query("SELECT a.* FROM admin_activity_log a WHERE $where ORDER BY a.id DESC LIMIT 5000", $bind) ?: [];
    }

    /** خلية CSV آمنة من حقن الصيغ (Excel) */
    public static function csvCell($v): string
    {
        $s = (string) $v;
        return $s !== '' && strpos("=+-@\t\r", $s[0]) !== false ? "'" . $s : $s;
    }

    /** مين رقّى/أنشأ حساب أدمن (لو معروف من السجل أو من admin_staff) */
    public static function creatorOf(int $userId): ?string
    {
        try {
            if (self::tableExists()) {
                $r = Database::getInstance()->query(
                    "SELECT actor_email FROM admin_activity_log WHERE target_type = 'users' AND target_id = ? AND action IN ('account.role_changed','account.created','team.role_set') AND actor_email IS NOT NULL ORDER BY id ASC LIMIT 1",
                    [(string) $userId]
                );
                if (!empty($r[0]['actor_email'])) {
                    return (string) $r[0]['actor_email'];
                }
            }
        } catch (\Throwable $e) {
            // نكمّل للمصدر التاني
        }
        try {
            $r = Database::getInstance()->query('SELECT u.email FROM admin_staff s JOIN users u ON u.id = s.created_by WHERE s.user_id = ? LIMIT 1', [$userId]);
            if (!empty($r[0]['email'])) {
                return (string) $r[0]['email'];
            }
        } catch (\Throwable $e) {
            // الجدول مش موجود
        }
        return null;
    }
}
