<?php

/**
 * نوع النشاط + قايمة التفعيل + إلغاء اشتراك إيميلات التفعيل.
 *  GET  /welcome/business-type        شاشة اختيار نوع النشاط (أول شاشة بعد التسجيل)
 *  POST /api/activation/business-type {type}
 *  GET  /api/activation               تقدم القايمة
 *  GET/POST /activation/unsubscribe/{token}   (عام)
 */
class ActivationController extends Controller
{
    private function lang(): string
    {
        return (function_exists('current_lang') ? current_lang() : 'ar') === 'ar' ? 'ar' : 'en';
    }

    /** مسار داخلي آمن بس (منع open redirect) */
    public static function safeNext(string $next): string
    {
        if ($next === '' || $next[0] !== '/' || str_starts_with($next, '//') || str_contains($next, '\\') || preg_match('/[\r\n]/', $next)) {
            return '/onboarding';
        }
        return $next;
    }

    /** GET /welcome/business-type */
    public function showBusinessType(array $params = []): array
    {
        if (!$this->isAuthenticated()) {
            header('Location: /login');
            exit;
        }
        $lang = $this->lang();
        $ar = $lang === 'ar';
        $next = self::safeNext((string) ($_GET['next'] ?? ''));
        $current = (new ActivationService())->businessType((int) $this->user['id']);
        $cards = '';
        foreach (ActivationService::typeLabels($lang) as $key => $c) {
            $cards .= '<button type="button" class="bt" data-type="' . $key . '"' . ($current === $key ? ' aria-pressed="true"' : '') . '><span class="ic">' . $c['icon'] . '</span><b>'
                . htmlspecialchars($c['label'], ENT_QUOTES, 'UTF-8') . '</b><small>' . htmlspecialchars($c['hint'], ENT_QUOTES, 'UTF-8') . '</small></button>';
        }
        $csrf = htmlspecialchars(class_exists('Csrf') ? Csrf::token() : '', ENT_QUOTES, 'UTF-8');
        $nextJs = json_encode($next, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT);
        header('Content-Type: text/html; charset=utf-8');
        echo '<!doctype html><html lang="' . $lang . '" dir="' . ($ar ? 'rtl' : 'ltr') . '"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><meta name="robots" content="noindex"><title>'
            . ($ar ? 'إيه نوع نشاطك؟' : 'What is your business?') . '</title><style>'
            . 'body{font-family:Segoe UI,Tahoma,Arial,sans-serif;background:#f4f6f8;margin:0;padding:24px;color:#0f172a}.w{max-width:760px;margin:auto}h1{font-size:26px}'
            . '.g{display:grid;grid-template-columns:repeat(auto-fit,minmax(210px,1fr));gap:14px;margin:20px 0}.bt{background:#fff;border:2px solid #e2e8f0;border-radius:14px;padding:18px;cursor:pointer;text-align:start;font:inherit}'
            . '.bt:hover,.bt[aria-pressed=true]{border-color:#2563eb}.bt .ic{font-size:28px;display:block}.bt b{display:block;margin:6px 0 2px}.bt small{color:#475569}a{color:#475569;display:inline-block;padding:12px 4px}.bt:focus-visible,a:focus-visible{outline:2px solid #2563eb;outline-offset:2px}.bt{min-height:44px}@media(max-width:480px){body{padding:16px}.g{grid-template-columns:1fr}}'
            . '</style></head><body><div class="w"><h1>' . ($ar ? 'إيه نوع نشاطك؟' : 'What is your business?') . '</h1><p>'
            . ($ar ? 'هنظبطلك الخطوات والافتراضيات على حسب نشاطك. تقدر تغيّره بعدين.' : 'We will tailor your steps and defaults. You can change this later.')
            . '</p><div class="g">' . $cards . '</div><p id="err" style="color:#b91c1c" hidden></p><a href="/website-templates" style="margin-inline-end:16px">' . ($ar ? 'ابدأ بموقع جاهز من قالب' : 'Start from a ready-made site template') . '</a><a href="' . htmlspecialchars($next, ENT_QUOTES, 'UTF-8') . '">' . ($ar ? 'تخطي دلوقتي' : 'Skip for now') . '</a></div>'
            . '<script>var NEXT=' . $nextJs . ',CSRF="' . $csrf . '";document.querySelectorAll(".bt").forEach(function(b){b.addEventListener("click",function(){'
            . 'fetch("/api/activation/business-type",{method:"POST",credentials:"same-origin",headers:{"Content-Type":"application/json","X-CSRF-Token":CSRF},body:JSON.stringify({type:b.dataset.type,csrf_token:CSRF})})'
            . '.then(function(r){return r.json()}).then(function(j){if(j&&j.success){location.href=NEXT}else{var e=document.getElementById("err");e.hidden=false;e.textContent=(j&&j.error)||"Error"}})'
            . '.catch(function(){var e=document.getElementById("err");e.hidden=false;e.textContent="Error"})})});</script></body></html>';
        exit;
    }

    /** POST /api/activation/business-type */
    public function saveBusinessType(array $params = []): array
    {
        if ($e = $this->verifyCsrf()) {
            return $e;
        }
        $uid = (int) ($this->user['id'] ?? 0);
        if ($uid <= 0) {
            return $this->error('Unauthorized', 401);
        }
        $type = (string) $this->get('type');
        if (!ActivationService::isValidType($type)) {
            return $this->error($this->lang() === 'ar' ? 'نوع النشاط غير صحيح' : 'Invalid business type', 422);
        }
        (new ActivationService())->setBusinessType($uid, $type);
        return $this->success(['type' => $type, 'defaults' => ActivationService::defaults($type)]);
    }

    /** GET /api/activation */
    public function progress(array $params = []): array
    {
        $uid = (int) ($this->user['id'] ?? 0);
        if ($uid <= 0) {
            return $this->error('Unauthorized', 401);
        }
        return $this->success((new ActivationService())->checklist($uid, $this->lang()));
    }

    /** GET/POST /activation/unsubscribe/{token} - عام. GET صفحة تأكيد، POST (زرار أو One-Click) بينفّذ */
    public function unsubscribe(array $params = []): array
    {
        $svc = new ActivationService();
        $token = (string) ($params['token'] ?? '');
        $row = $svc->findByToken($token);
        $post = strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET')) === 'POST';
        if ($post && $row) {
            $svc->unsubscribe($token);
        }
        $ar = $this->lang() === 'ar';
        $done = $row && ($post || !empty($row['emails_unsubscribed_at']));
        $title = $done ? ($ar ? 'تم إلغاء الاشتراك' : 'You are unsubscribed') : ($ar ? 'إلغاء الاشتراك' : 'Unsubscribe');
        $msg = !$row ? ($ar ? 'الرابط ده مش صالح.' : 'This link is not valid.')
            : ($done ? ($ar ? 'مش هنبعتلك رسايل التفعيل دي تاني.' : 'You will not receive these setup emails any more.')
                : ($ar ? 'متأكد إنك مش عايز رسايل مساعدة الإعداد؟' : 'Stop the setup help emails?'));
        $btn = ($row && !$done) ? '<form method="post"><button style="background:#2563eb;color:#fff;border:0;padding:12px 22px;border-radius:8px;font-size:15px;cursor:pointer">' . ($ar ? 'أيوه، ألغِ الاشتراك' : 'Yes, unsubscribe') . '</button></form>' : '';
        header('Content-Type: text/html; charset=utf-8');
        header('Cache-Control: no-store');
        echo '<!doctype html><html lang="' . ($ar ? 'ar' : 'en') . '" dir="' . ($ar ? 'rtl' : 'ltr') . '"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><meta name="robots" content="noindex"><title>' . $title . '</title></head><body style="font-family:Arial,Tahoma,sans-serif;background:#f4f6f8;display:flex;align-items:center;justify-content:center;min-height:100vh;margin:0"><div style="background:#fff;padding:32px;border-radius:14px;max-width:420px;text-align:center;box-shadow:0 4px 20px #0001"><h1 style="font-size:22px">' . $title . '</h1><p style="color:#555;line-height:1.7">' . $msg . '</p>' . $btn . '</div></body></html>';
        exit;
    }

    /** كارت القايمة للداشبورد: سكربت بيرسم الكارت قبل #onboardingChecklist. فاضي لو العميل اتفعّل. */
    public static function cardScript(int $userId, string $lang): string
    {
        try {
            $svc = new ActivationService();
            $l = $svc->checklist($userId, $lang);
        } catch (Throwable $e) {
            return '';
        }
        if ($l['activated']) {
            return '';
        }
        $ar = $lang === 'ar';
        $e = static fn ($v) => htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8');
        $rows = '';
        foreach ($l['steps'] as $s) {
            $rows .= '<div style="display:flex;align-items:center;gap:10px;padding:8px 0;border-top:1px dashed #e5e7eb"><span style="width:20px;height:20px;border-radius:50%;border:2px solid ' . ($s['done'] ? '#16a34a;background:#16a34a;color:#fff' : '#cbd5e1') . ';display:grid;place-items:center;font-size:12px">' . ($s['done'] ? '✓' : '') . '</span>'
                . '<span style="flex:1"><b style="font-size:14px;' . ($s['done'] ? 'text-decoration:line-through;opacity:.6' : '') . '">' . $e($s['icon'] . ' ' . $s['label']) . '</b><small style="display:block;color:#64748b">' . $e($s['hint']) . '</small></span>'
                . ($s['done'] ? '' : '<a href="' . $e($s['link']) . '" style="background:#2563eb;color:#fff;padding:7px 14px;border-radius:8px;text-decoration:none;font-size:13px;white-space:nowrap">' . $e($s['button']) . '</a>') . '</div>';
        }
        $typeLink = $l['type'] === null ? '<a href="/welcome/business-type?next=/dashboard" style="font-size:13px">' . ($ar ? 'اختار نوع نشاطك' : 'Choose your business type') . '</a>' : '';
        $html = '<div id="activationCard" style="border:1px solid rgba(37,99,235,.35);border-radius:16px;padding:16px 18px;margin-bottom:16px;background:#fff"><div style="display:flex;justify-content:space-between;align-items:center;gap:10px;flex-wrap:wrap"><h3 style="margin:0;font-size:18px">🚀 '
            . ($ar ? 'فعّل حسابك' : 'Activate your account') . '</h3><b dir="ltr" style="color:#2563eb">' . (int) $l['percent'] . '%</b></div>'
            . '<div role="progressbar" aria-valuenow="' . (int) $l['percent'] . '" aria-valuemin="0" aria-valuemax="100" style="height:6px;border-radius:6px;background:#e5e7eb;margin:12px 0"><div style="height:100%;width:' . (int) $l['percent'] . '%;border-radius:6px;background:linear-gradient(90deg,#16a34a,#2563eb)"></div></div>'
            . $rows . $typeLink . '</div>';
        $json = json_encode($html, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT);
        return "(function(){var el=document.getElementById('onboardingChecklist');if(el&&!document.getElementById('activationCard')){el.insertAdjacentHTML('beforebegin',{$json});}})();";
    }
}
