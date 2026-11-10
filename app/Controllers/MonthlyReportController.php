<?php

/**
 * Tourfecto - التقرير الشهري للعميل
 *  GET  /monthly-report          معاينة التقرير + الإعدادات (تشغيل/إيقاف + اللغة)
 *  GET  /monthly-report/print    صفحة جاهزة للطباعة / حفظ PDF من المتصفح
 *  POST /api/monthly-report      حفظ الإعدادات
 *  POST /api/monthly-report/send-now   ابعتلي التقرير على إيميلي دلوقتي (تجربة)
 */
class MonthlyReportController extends Controller
{
    private function lang(MonthlyReportService $svc, int $uid): string
    {
        $q = (string) $this->get('lang', '');
        return in_array($q, ['ar', 'en'], true) ? $q : $svc->settings($uid)['language'];
    }

    public function show(array $params = []): array
    {
        if (!$this->isAuthenticated()) {
            header('Location: /login?redirect=' . urlencode('/monthly-report'));
            exit;
        }
        $svc = new MonthlyReportService();
        $uid = (int) $this->user['id'];
        $s = $svc->settings($uid);
        $lang = $this->lang($svc, $uid);
        $report = $svc->build($uid, $lang);
        $srcdoc = htmlspecialchars($svc->renderHtml($report, false, ''), ENT_QUOTES, 'UTF-8');
        $ready = $svc->tablesReady();
        $chk = $s['enabled'] ? 'checked' : '';
        $selAr = $s['language'] === 'ar' ? 'selected' : '';
        $selEn = $s['language'] === 'en' ? 'selected' : '';
        $notReady = $ready ? '' : '<div class="p-cell-muted" style="font-size:12.5px;margin-bottom:10px;">ℹ️ الإرسال التلقائي لسه مش متفعّل على السيرفر. تقدر تعاين التقرير وتطبعه دلوقتي.</div>';
        $body = <<<HTML
        <div class="p-card" style="margin-bottom:16px;">
            <div class="p-card-head"><h3>⚙️ إعدادات التقرير الشهري</h3><span class="p-card-sub">بيوصلك على إيميلك في أول 3 أيام من كل شهر</span></div>
            {$notReady}
            <label style="display:flex;align-items:center;gap:10px;margin:10px 0;font-weight:700;"><input type="checkbox" id="mrEnabled" {$chk}> ابعتلي التقرير الشهري على الإيميل</label>
            <div style="display:flex;gap:10px;flex-wrap:wrap;align-items:flex-end;">
                <div style="min-width:160px;"><label for="mrLang" class="form-label">لغة التقرير</label>
                    <select id="mrLang" class="form-control"><option value="ar" {$selAr}>عربي</option><option value="en" {$selEn}>English</option></select></div>
                <button type="button" class="p-btn primary" onclick="mrSave()">💾 احفظ</button>
                <button type="button" class="p-btn outline" onclick="mrSendNow()">📧 ابعتهولي دلوقتي</button>
                <a class="p-btn outline" id="mrPrint" href="/monthly-report/print" target="_blank" rel="noopener">🖨️ طباعة / PDF</a>
            </div>
        </div>
        <div class="p-card"><iframe title="التقرير الشهري" sandbox srcdoc="{$srcdoc}" style="width:100%;height:760px;border:0;border-radius:12px;background:#eef1f6;"></iframe></div>
HTML;
        $script = <<<'JS'
(function () {
    function el(id) { return document.getElementById(id); }
    function note(msg, ok) { if (window.Panel && window.Panel.toast) window.Panel.toast(msg, ok ? 'success' : 'error'); else alert(msg); }
    async function call(url, body) {
        body.csrf_token = window.TF_CSRF_TOKEN || '';
        const r = await fetch(url, { method: 'POST', credentials: 'same-origin', headers: { 'Accept': 'application/json', 'Content-Type': 'application/json', 'X-CSRF-Token': body.csrf_token }, body: JSON.stringify(body) });
        try { return await r.json(); } catch (e) { return { success: false, error: 'HTTP ' + r.status }; }
    }
    el('mrPrint').addEventListener('click', function () { this.href = '/monthly-report/print?lang=' + encodeURIComponent(el('mrLang').value); });
    window.mrSave = async function () {
        const r = await call('/api/monthly-report', { enabled: el('mrEnabled').checked ? 1 : 0, language: el('mrLang').value });
        note(r.success ? r.message : (r.error || 'تعذر الحفظ'), r.success);
        if (r.success) { location.href = '/monthly-report?lang=' + encodeURIComponent(el('mrLang').value); }
    };
    window.mrSendNow = async function () {
        const r = await call('/api/monthly-report/send-now', { language: el('mrLang').value });
        note(r.success ? r.message : (r.error || 'تعذر الإرسال'), r.success);
    };
})();
JS;
        header('Content-Type: text/html; charset=utf-8');
        echo $this->renderPanelPage('dashboard', 'التقرير الشهري', 'الشهر اللي فات مقارنة بالشهر اللي قبله', $body, $script);
        exit;
    }

    public function printPage(array $params = []): array
    {
        if (!$this->isAuthenticated()) {
            header('Location: /login?redirect=' . urlencode('/monthly-report/print'));
            exit;
        }
        $svc = new MonthlyReportService();
        $uid = (int) $this->user['id'];
        $report = $svc->build($uid, $this->lang($svc, $uid));
        if (!headers_sent()) {
            header('Content-Type: text/html; charset=utf-8');
            header('Cache-Control: no-store, private');
        }
        echo $svc->renderHtml($report, true, '');
        exit;
    }

    public function save(array $params = []): array
    {
        if (!$this->isAuthenticated()) {
            return $this->error('Unauthorized', 401);
        }
        if ($csrf = $this->verifyCsrf()) {
            return $csrf;
        }
        $r = (new MonthlyReportService())->save((int) $this->user['id'], [
            'enabled' => $this->get('enabled', 0),
            'language' => (string) $this->get('language', 'ar'),
        ]);
        return $r['ok'] ? $this->success([], 'اتحفظت إعدادات التقرير الشهري') : $this->error($r['error'], 422);
    }

    public function sendNow(array $params = []): array
    {
        if (!$this->isAuthenticated()) {
            return $this->error('Unauthorized', 401);
        }
        if ($csrf = $this->verifyCsrf()) {
            return $csrf;
        }
        if ($rl = $this->rateLimitGuard('user', 'monthly_report_now', 3, 3600)) {
            return $rl;
        }
        $r = (new MonthlyReportService())->sendPreview((int) $this->user['id']);
        return $r['ok'] ? $this->success([], 'اتبعت التقرير على إيميلك ✓') : $this->error($r['error'] ?? 'تعذر الإرسال', 422);
    }
}
