<?php

/**
 * مساعد للاختبارات: لقطة من الحالة العامة (superglobals + المنطقة الزمنية + متغيرات البيئة)
 * ورجوعها لأصلها في tearDown، علشان اختبار ما يسيبش $_POST/$_SERVER/... متسرّبة لاختبار تاني.
 *
 * الاستخدام:
 *   private array $snap;
 *   protected function setUp(): void    { $this->snap = GlobalState::snapshot(); GlobalState::clearRequest(); }
 *   protected function tearDown(): void { GlobalState::restore($this->snap); }
 *
 * وللمنطقة الزمنية: GlobalState::useTimezone('Africa/Cairo') بعد snapshot() (restore بيرجّع الأصلية).
 */
final class GlobalState
{
    private const GLOBALS = ['_GET', '_POST', '_COOKIE', '_REQUEST', '_FILES', '_SERVER'];

    /** @param list<string> $env أسماء متغيرات بيئة هيتم حفظها واسترجاعها */
    public static function snapshot(array $env = []): array
    {
        $snap = ['tz' => date_default_timezone_get(), 'session' => null, 'env' => []];
        foreach (self::GLOBALS as $g) {
            $snap[$g] = $GLOBALS[$g] ?? [];
        }
        if (isset($_SESSION)) {
            $snap['session'] = $_SESSION;
        }
        foreach ($env as $name) {
            $v = getenv($name);
            $snap['env'][$name] = $v === false ? null : $v;
        }
        return $snap;
    }

    public static function restore(array $snap): void
    {
        foreach (self::GLOBALS as $g) {
            $GLOBALS[$g] = $snap[$g] ?? [];
        }
        if ($snap['session'] !== null) {
            $_SESSION = $snap['session'];
        } elseif (isset($_SESSION)) {
            $_SESSION = [];
        }
        foreach ($snap['env'] ?? [] as $name => $v) {
            $v === null ? putenv($name) : putenv($name . '=' . $v);
        }
        if (!empty($snap['tz'])) {
            date_default_timezone_set($snap['tz']);
        }
    }

    /** يفضّي بيانات الطلب اللي بتتسرّب أكتر (POST/GET/REQUEST/FILES + CONTENT_TYPE وأخواتها) */
    public static function clearRequest(): void
    {
        $_GET = $_POST = $_REQUEST = $_FILES = [];
        foreach (['CONTENT_TYPE', 'CONTENT_LENGTH', 'HTTP_X_CSRF_TOKEN', 'HTTP_ORIGIN', 'HTTP_REFERER', 'HTTP_AUTHORIZATION', 'HTTP_X_REQUESTED_WITH'] as $k) {
            unset($_SERVER[$k]);
        }
    }

    public static function useTimezone(string $tz): void
    {
        date_default_timezone_set($tz);
    }
}
