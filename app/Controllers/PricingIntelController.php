<?php

/**
 * اقتراحات الأسعار + ملخص المنافسين + المقارنة جنب بجنب.
 *  GET  /pricing-intel                          الصفحة
 *  GET  /api/pricing-intel/suggestions          اقتراحات كل الرحلات
 *  GET  /api/pricing-intel/compare?product_id=  رحلتي مقابل رحلات المنافسين
 *  POST /api/pricing-intel/apply                تطبيق السعر المقترح (بتأكيد صريح + سجل مراجعة)
 *  POST /api/pricing-intel/digest               تشغيل/إيقاف الملخص الأسبوعي
 */
class PricingIntelController extends Controller
{
    private function owner(): int
    {
        return class_exists('TeamAccess') ? TeamAccess::billingOwner($this->user) : (!empty($this->user['owner_user_id']) ? (int) $this->user['owner_user_id'] : (int) $this->user['id']);
    }

    private function canView(): bool
    {
        return CiPermissions::can($this->user, CiPermissions::PERM_VIEW);
    }

    public function page(array $params = []): array
    {
        if (!$this->isAuthenticated()) {
            header('Location: /login?redirect=' . urlencode('/pricing-intel'));
            exit;
        }
        $owner = $this->owner();
        $digest = new CompetitorDigestService();
        $card = $digest->renderHtml($digest->build($owner), true);
        $on = $digest->enabled($owner) ? 'checked' : '';
        $note = $digest->tablesReady() ? '' : '<div class="p-cell-muted" style="font-size:12.5px;margin-bottom:8px">ℹ️ الإرسال الأسبوعي بالإيميل لسه مش متفعّل على السيرفر. الملخص ظاهر هنا.</div>';
        $tabs = $this->competitorTabsHtml('pricing_intel');
        $body = $tabs . <<<HTML
        <div class="p-card" style="margin-bottom:16px;">
            <div class="p-card-head"><h3>🛰 ملخص المنافسين (آخر 7 أيام)</h3></div>
            {$note}
            {$card}
            <label style="display:flex;align-items:center;gap:8px;margin-top:10px;font-weight:600"><input type="checkbox" id="pi-digest" {$on}> ابعتلي الملخص ده على الإيميل كل أسبوع (لو فيه تغيير)</label>
        </div>
        <div class="p-card" style="margin-bottom:16px;">
            <div class="p-card-head"><h3>💡 اقتراحات الأسعار</h3><span class="p-card-sub">اقتراحات بس: مفيش سعر بيتغيّر من غير تأكيدك</span></div>
            <div id="pi-list" class="p-cell-muted">جاري التحميل...</div>
        </div>
        <div class="p-card" id="pi-compare-card" style="display:none">
            <div class="p-card-head"><h3>⚖️ مقارنة جنب بجنب</h3></div>
            <div id="pi-compare"></div>
        </div>
HTML;
        $script = <<<'JS'
(function () {
    function el(id) { return document.getElementById(id); }
    function esc(s) { var d = document.createElement('div'); d.textContent = s == null ? '' : String(s); return d.innerHTML; }
    function note(msg, ok) { if (window.Panel && window.Panel.toast) window.Panel.toast(msg, ok ? 'success' : 'error'); else alert(msg); }
    var CONF = { high: 'ثقة عالية', medium: 'ثقة متوسطة', low: 'ثقة منخفضة', none: 'مفيش بيانات كفاية' };
    var SIM = { high: 'تشابه عالي', medium: 'تشابه متوسط', low: 'تشابه ضعيف - ممكن يكون برنامج مختلف' };
    async function post(url, body) {
        body.csrf_token = window.TF_CSRF_TOKEN || '';
        var r = await fetch(url, { method: 'POST', credentials: 'same-origin', headers: { 'Accept': 'application/json', 'Content-Type': 'application/json', 'X-CSRF-Token': body.csrf_token }, body: JSON.stringify(body) });
        try { return await r.json(); } catch (e) { return { success: false, error: 'HTTP ' + r.status }; }
    }
    async function load() {
        var r = await fetch('/api/pricing-intel/suggestions', { credentials: 'same-origin', headers: { 'Accept': 'application/json' } });
        var j = {}; try { j = await r.json(); } catch (e) {}
        var box = el('pi-list');
        var items = (j.data && j.data.suggestions) || [];
        if (!j.success) { box.textContent = j.error || 'تعذر التحميل'; return; }
        if (!items.length) { box.textContent = 'مفيش رحلات مفعّلة لسه. ضيف رحلاتك الأول.'; return; }
        box.innerHTML = items.map(function (s) {
            var act = '';
            if (s.status === 'ok' && s.suggested) {
                act = '<button class="p-btn primary xs" data-apply="' + s.product_id + '" data-price="' + esc(s.suggested) + '" data-cur="' + esc(s.currency) + '">طبّق ' + esc(s.suggested) + ' ' + esc(s.currency) + '</button> ';
            }
            return '<div style="border-bottom:1px solid #e2e8f0;padding:10px 0"><b>' + esc(s.name) + '</b> <span class="p-cell-muted">(' + esc(CONF[s.confidence] || '') + ')</span><div style="margin:4px 0">' + esc(s.reason) + '</div>' + act +
                '<button class="p-btn outline xs" data-compare="' + s.product_id + '">قارن مع المنافسين</button></div>';
        }).join('');
        box.querySelectorAll('[data-apply]').forEach(function (b) {
            b.addEventListener('click', async function () {
                var price = b.getAttribute('data-price'), cur = b.getAttribute('data-cur');
                if (!confirm('هتغيّر سعر الرحلة إلى ' + price + ' ' + cur + '. السعر الحالي هيتسجّل في سجل المراجعة. تأكيد؟')) return;
                var r = await post('/api/pricing-intel/apply', { product_id: b.getAttribute('data-apply'), new_price: price, confirm: 1 });
                note(r.success ? r.message : (r.error || 'تعذر التطبيق'), r.success);
                if (r.success) load();
            });
        });
        box.querySelectorAll('[data-compare]').forEach(function (b) {
            b.addEventListener('click', function () { compare(b.getAttribute('data-compare')); });
        });
    }
    async function compare(id) {
        var r = await fetch('/api/pricing-intel/compare?product_id=' + encodeURIComponent(id), { credentials: 'same-origin', headers: { 'Accept': 'application/json' } });
        var j = {}; try { j = await r.json(); } catch (e) {}
        if (!j.success) { note(j.error || 'تعذر التحميل', false); return; }
        var t = j.data.trip, m = j.data.matches;
        el('pi-compare-card').style.display = '';
        if (!m.length) { el('pi-compare').innerHTML = '<div class="p-cell-muted">مفيش رحلة منافس شبه «' + esc(t.name) + '» في الأسعار المتابَعة.</div>'; return; }
        var h = '<table style="width:100%;border-collapse:collapse"><tr><th></th><th>رحلتك</th><th>المنافس</th></tr>';
        m.forEach(function (x) {
            var diff = x.diff_pct == null ? (x.same_currency ? '' : 'عملة مختلفة، مش بنقارن السعر') : ((x.diff_pct >= 0 ? 'سعرك أعلى بـ ' : 'سعرك أقل بـ ') + Math.abs(x.diff_pct) + '%');
            h += '<tr style="border-top:1px solid #e2e8f0"><td><b>' + esc(x.competitor) + '</b><br><small>' + esc(SIM[x.sim.label] || '') + ' (' + Math.round(x.sim.score * 100) + '%)</small></td>' +
                '<td>' + esc(t.name) + '<br>' + esc(t.price) + ' ' + esc(t.currency) + (x.sim.duration_mine ? '<br><small>' + x.sim.duration_mine + ' يوم</small>' : '') + '</td>' +
                '<td>' + esc(x.name) + '<br>' + esc(x.price) + ' ' + esc(x.currency) + (x.sim.duration_theirs ? '<br><small>' + x.sim.duration_theirs + ' يوم</small>' : '') + '<br><small>اتسجّل ' + esc(x.date) + '</small></td></tr>' +
                '<tr><td colspan="3" style="padding-bottom:8px"><small>' + esc(diff) + (x.sim.shared.length ? ' · كلمات مشتركة: ' + esc(x.sim.shared.join('، ')) : '') + ' · المطابقة بالاسم والوجهة والمدة بس، مش ببرنامج الرحلة.</small></td></tr>';
        });
        el('pi-compare').innerHTML = h + '</table>';
        el('pi-compare-card').scrollIntoView({ behavior: 'smooth' });
    }
    el('pi-digest').addEventListener('change', async function () {
        var r = await post('/api/pricing-intel/digest', { enabled: this.checked ? 1 : 0 });
        note(r.success ? r.message : (r.error || 'تعذر الحفظ'), r.success);
    });
    load();
})();
JS;
        header('Content-Type: text/html; charset=utf-8');
        echo $this->renderPanelPage('competitor_intelligence', 'أسعار المنافسين والاقتراحات', 'مقارنة أسعارك بالسوق، من غير ما حاجة تتغيّر لوحدها', $body, $script);
        exit;
    }

    public function suggestions(array $params = []): array
    {
        if (!$this->isAuthenticated()) return $this->error('Unauthorized', 401);
        if (!$this->canView()) return $this->error('مش مصرّح لك', 403);
        $ar = (string) ($this->user['language'] ?? 'ar') !== 'en';
        return $this->success(['suggestions' => (new PricingIntelService())->suggestAll($this->owner(), $ar)]);
    }

    public function compare(array $params = []): array
    {
        if (!$this->isAuthenticated()) return $this->error('Unauthorized', 401);
        if (!$this->canView()) return $this->error('مش مصرّح لك', 403);
        $svc = new PricingIntelService();
        $trip = $svc->ownsProduct($this->owner(), (int) $this->get('product_id', 0));
        if (!$trip) return $this->error('الرحلة مش موجودة', 404);
        return $this->success($svc->compare($this->owner(), $trip));
    }

    public function apply(array $params = []): array
    {
        if (!$this->isAuthenticated()) return $this->error('Unauthorized', 401);
        if ($csrf = $this->verifyCsrf()) return $csrf;
        if (!CiPermissions::can($this->user, CiPermissions::PERM_EDIT)) return $this->error('مش مصرّح لك تغيّر الأسعار', 403);
        if ($rl = $this->rateLimitGuard('user', 'pricing_apply', 30, 3600)) return $rl;
        $confirmed = in_array($this->get('confirm', 0), [1, '1', true, 'true'], true);
        $r = (new PricingIntelService())->apply($this->owner(), (int) $this->user['id'], (int) $this->get('product_id', 0), (float) $this->get('new_price', 0), $confirmed);
        return $r['ok'] ? $this->success($r, 'السعر اتغيّر وتسجّل في سجل المراجعة ✓') : $this->error($r['error'], 422);
    }

    public function digest(array $params = []): array
    {
        if (!$this->isAuthenticated()) return $this->error('Unauthorized', 401);
        if ($csrf = $this->verifyCsrf()) return $csrf;
        $on = in_array($this->get('enabled', 0), [1, '1', true, 'true'], true);
        return (new CompetitorDigestService())->setEnabled($this->owner(), $on)
            ? $this->success([], $on ? 'هيوصلك الملخص الأسبوعي' : 'اتوقف الملخص الأسبوعي')
            : $this->error('تعذر الحفظ (الميزة لسه مش متفعّلة على السيرفر)', 422);
    }
}
