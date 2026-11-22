<?php

/**
 * المكتب (Office): الوصول لقاعدة البيانات + فحص جاهزية الجداول.
 * قبل تطبيق migration `2026_11_23_000001_admin_office.sql` available() = false وكل خدمات المكتب بتتخطى بهدوء (زي MailPolicy::available()).
 */
class OfficeStore
{
    /** @var bool|null */
    private static $available = null;
    /** @var int|null */
    private static $nowOverride = null;

    public static function resetCache(): void
    {
        self::$available = null;
    }

    public static function available(): bool
    {
        if (self::$available !== null) {
            return self::$available;
        }
        try {
            $db = Database::getInstance();
            self::$available = !empty($db->query("SHOW TABLES LIKE 'office_tasks'"))
                && !empty($db->query("SHOW TABLES LIKE 'office_employees'"))
                && !empty($db->query("SHOW TABLES LIKE 'office_task_log'"));
        } catch (Throwable $e) {
            self::$available = false;
        }
        return self::$available;
    }

    /** SELECT آمن: أي خطأ (جدول/عمود ناقص) = مصفوفة فاضية، عشان موظف واحد مايوقعش المكتب كله */
    public static function rows(string $sql, array $params = []): array
    {
        try {
            $r = Database::getInstance()->query($sql, $params);
            return is_array($r) ? $r : [];
        } catch (Throwable $e) {
            return [];
        }
    }

    public static function one(string $sql, array $params = []): ?array
    {
        $r = self::rows($sql, $params);
        return $r[0] ?? null;
    }

    public static function value(string $sql, array $params = [], $default = 0)
    {
        $r = self::one($sql, $params);
        return $r ? array_values($r)[0] : $default;
    }

    public static function tableExists(string $table): bool
    {
        if (!preg_match('/^[a-z0-9_]+$/', $table)) {
            return false;
        }
        return !empty(self::rows("SHOW TABLES LIKE '{$table}'"));
    }

    public static function hasColumn(string $table, string $col): bool
    {
        if (!preg_match('/^[a-z0-9_]+$/', $table) || !preg_match('/^[a-z0-9_]+$/', $col)) {
            return false;
        }
        return !empty(self::rows("SHOW COLUMNS FROM `{$table}` LIKE '{$col}'"));
    }

    public static function now(): int
    {
        return self::$nowOverride ?? time();
    }

    public static function setNow(?int $ts): void
    {
        self::$nowOverride = $ts;
    }
}
