<?php

/**
 * Tourfecto - تطبيق المالك (PWA)
 *  GET  /app                          الصفحة (خفيفة، من غير كاش، بتتحمل بعد تسجيل الدخول)
 *  GET  /api/app/home                 كل بيانات الصفحة الرئيسية في JSON واحد
 *  GET  /api/app/push/config          حالة الـ push + المفتاح العام
 *  POST /api/app/push/subscribe       تسجيل جهاز (CSRF)
 *  POST /api/app/push/unsubscribe     إلغاء جهاز (CSRF)
 *  GET  /api/app/notification-prefs   تفضيلات الإشعارات
 *  POST /api/app/notification-prefs   حفظ التفضيلات (CSRF)
 * كل النقط محمية بالمصادقة؛ الـ Service Worker مايخزّنش أي منها.
 */
class OwnerAppController extends Controller
{
    public function page(array $params = []): array
    {
        if (!$this->isAuthenticated()) {
            header('Location: /login');
            exit;
        }
        $csrf = htmlspecialchars(class_exists('Csrf') ? Csrf::token() : '', ENT_QUOTES, 'UTF-8');
        $v = (int) @filemtime(dirname(__DIR__, 2) . '/public_html/assets/app/owner-app.js');
        header('Content-Type: text/html; charset=utf-8');
        header('Cache-Control: no-store, no-cache, must-revalidate, private, max-age=0');
        header('Pragma: no-cache');
        header('X-LiteSpeed-Cache-Control: no-cache');
        echo self::renderPage($csrf, $v);
        exit;
    }

    public function home(array $params = []): array
    {
        if (!$this->isAuthenticated()) {
            return $this->error('Unauthorized', 401);
        }
        $this->noStore();
        return $this->success((new OwnerAppHomeService())->forUser((int) $this->user['id']));
    }

    public function pushConfig(array $params = []): array
    {
        if (!$this->isAuthenticated()) {
            return $this->error('Unauthorized', 401);
        }
        $this->noStore();
        $push = (new OwnerPushService())->webPush();
        return $this->success(['enabled' => $push->isReady(), 'public_key' => $push->publicKey()]);
    }

    public function subscribe(array $params = []): array
    {
        if (!$this->isAuthenticated()) {
            return $this->error('Unauthorized', 401);
        }
        if ($csrf = $this->verifyCsrf()) {
            return $csrf;
        }
        if ($limited = $this->rateLimitGuard('user', 'owner_push', 20, 60)) {
            return $limited;
        }
        $sub = $this->get('subscription', $this->all());
        $sub = is_array($sub) ? $sub : [];
        $keys = is_array($sub['keys'] ?? null) ? $sub['keys'] : [];
        $r = (new OwnerPushService())->subscribe(
            (int) $this->user['id'],
            (string) ($sub['endpoint'] ?? ''),
            (string) ($keys['p256dh'] ?? ''),
            (string) ($keys['auth'] ?? ''),
            (string) ($_SERVER['HTTP_USER_AGENT'] ?? '')
        );
        if ($r['ok']) {
            return $this->success(['subscribed' => true]);
        }
        $code = match ($r['error'] ?? '') {
            'push_disabled' => 503,
            'too_many_devices' => 409,
            'storage_unavailable' => 503,
            default => 422,
        };
        return $this->error('تعذر تفعيل الإشعارات على الجهاز ده', $code, ['reason' => $r['error'] ?? 'unknown']);
    }

    public function unsubscribe(array $params = []): array
    {
        if (!$this->isAuthenticated()) {
            return $this->error('Unauthorized', 401);
        }
        if ($csrf = $this->verifyCsrf()) {
            return $csrf;
        }
        $endpoint = (string) $this->get('endpoint', '');
        if ($endpoint === '') {
            return $this->error('endpoint مطلوب', 422);
        }
        (new OwnerPushService())->unsubscribe((int) $this->user['id'], $endpoint);
        return $this->success(['subscribed' => false]);
    }

    public function prefs(array $params = []): array
    {
        if (!$this->isAuthenticated()) {
            return $this->error('Unauthorized', 401);
        }
        $this->noStore();
        return $this->success(['prefs' => (new OwnerPushService())->prefs((int) $this->user['id'])]);
    }

    public function savePrefs(array $params = []): array
    {
        if (!$this->isAuthenticated()) {
            return $this->error('Unauthorized', 401);
        }
        if ($csrf = $this->verifyCsrf()) {
            return $csrf;
        }
        $r = (new OwnerPushService())->savePrefs((int) $this->user['id'], $this->all());
        if (!$r['ok']) {
            return $this->error($r['error'] === 'invalid_prefs' ? 'قيمة غير صحيحة (الوقت بصيغة 00:00)' : 'تعذر الحفظ - جرّب تاني', $r['error'] === 'invalid_prefs' ? 422 : 503);
        }
        return $this->success(['prefs' => $r['prefs']]);
    }

    private function noStore(): void
    {
        if (!headers_sent()) {
            header('Cache-Control: no-store, private');
        }
    }

    public static function renderPage(string $csrfEscaped, int $assetVersion): string
    {
        $v = (int) $assetVersion;
        return <<<HTML
<!DOCTYPE html>
<html lang="ar" dir="rtl">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">
<meta name="csrf-token" content="{$csrfEscaped}">
<meta name="robots" content="noindex,nofollow">
<link rel="manifest" href="/manifest.webmanifest">
<meta name="theme-color" content="#0A1A2E">
<meta name="mobile-web-app-capable" content="yes">
<meta name="apple-mobile-web-app-capable" content="yes">
<meta name="apple-mobile-web-app-title" content="Tourfecto">
<link rel="apple-touch-icon" href="/assets/icons/apple-touch-icon.png">
<title>تطبيق Tourfecto</title>
<style>
:root{--bg:#f4f5f8;--card:#fff;--tx:#14213d;--mu:#667085;--ac:#0a6cff;--bd:#e4e7ec;--ok:#12805c;--warn:#b54708}
@media(prefers-color-scheme:dark){:root{--bg:#0b1220;--card:#131c2e;--tx:#e8edf7;--mu:#94a3b8;--ac:#6ea8ff;--bd:#25324a;--ok:#4ade80;--warn:#fbbf24}}
*{box-sizing:border-box}body{margin:0;background:var(--bg);color:var(--tx);font:16px/1.5 system-ui,-apple-system,"Segoe UI",Tahoma,sans-serif;padding:env(safe-area-inset-top) 12px 80px}
header{display:flex;align-items:center;justify-content:space-between;padding:14px 4px}h1{font-size:20px;margin:0}
.card{background:var(--card);border:1px solid var(--bd);border-radius:14px;padding:14px;margin:0 0 12px}.card h2{font-size:15px;margin:0 0 8px;display:flex;justify-content:space-between}
.num{font-size:28px;font-weight:700}.mu{color:var(--mu);font-size:13px}.row{display:flex;justify-content:space-between;gap:8px;padding:6px 0;border-top:1px solid var(--bd)}
.grid{display:grid;grid-template-columns:1fr 1fr;gap:12px}a{color:var(--ac);text-decoration:none}
button,.btn{font:inherit;background:var(--ac);color:#fff;border:0;border-radius:10px;padding:10px 14px;min-height:44px}button.ghost{background:transparent;color:var(--ac);border:1px solid var(--bd)}
label{display:flex;align-items:center;gap:8px;min-height:40px}input[type=time]{font:inherit;padding:6px;border-radius:8px;border:1px solid var(--bd);background:var(--card);color:var(--tx)}
#msg{position:fixed;bottom:14px;inset-inline:12px;background:var(--tx);color:var(--bg);padding:10px 14px;border-radius:10px;display:none}
</style>
</head>
<body>
<header><h1>تطبيق Tourfecto</h1><button id="install" class="ghost" hidden>تثبيت التطبيق</button></header>
<main id="root" aria-live="polite"><div class="card mu">جاري التحميل...</div></main>
<div id="msg" role="status"></div>
<script src="/assets/app/owner-app.js?v={$v}" defer></script>
</body>
</html>
HTML;
    }
}
