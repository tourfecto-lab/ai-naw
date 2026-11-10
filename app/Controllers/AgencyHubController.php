<?php

/**
 * Tourfecto - لوحة الوكالة الموحدة (roadmap section 16)
 *  GET  /agency/hub                          الصفحة (عملاء + هوية + فوترة + تقارير جماعية)
 *  GET  /agency/hub/invoice/{id}             فاتورة قابلة للطباعة
 *  GET  /agency/hub/report                   تقرير جاهز لعميل (agency, client, kind, period)
 *  GET  /api/agency/{id}/hub                 صحة العملاء
 *  POST /api/agency/{id}/branding/preview    معاينة قبل الحفظ
 *  POST /api/agency/{id}/branding            حفظ الهوية + اسم المُرسل
 *  GET  /api/agency/{id}/billing             مسودة الشهر + العمولات
 *  POST /api/agency/{id}/markup              نسبة الماركب
 *  POST /api/agency/{id}/invoices            إصدار فاتورة لعميل
 *  POST /api/agency/{id}/invoices/{invoiceId}/status   مدفوعة / ملغاة
 *  POST /api/agency/{id}/bulk-report         تقرير لكل العملاء (طابور)
 *  GET  /api/agency/{id}/bulk-report         حالة الدفعة
 * كل مسار بيتأكد إن الوكالة ملك المستخدم الحالي (غير كده 404 كأنها مش موجودة).
 */
class AgencyHubController extends Controller
{
    private AgencyHubService $hub;

    public function __construct()
    {
        parent::__construct();
        $this->hub = new AgencyHubService();
    }

    private function guard(array $params, bool $write): ?array
    {
        if (!$this->isAuthenticated()) {
            return $this->error('Unauthorized', 401);
        }
        if ($write && ($csrf = $this->verifyCsrf())) {
            return $csrf;
        }
        if (!$this->hub->ownsAgency((int) $this->user['id'], (int) ($params['id'] ?? 0))) {
            return $this->error('Agency not found', 404);
        }
        return null;
    }

    public function health(array $params = []): array
    {
        if ($e = $this->guard($params, false)) {
            return $e;
        }
        $aid = (int) $params['id'];
        $h = $this->hub->clientHealth($aid);
        if ((string) $this->get('filter', '') === 'attention') {
            $h['clients'] = array_values(array_filter($h['clients'], fn ($c) => $c['needs_attention']));
        }
        return $this->success($h + ['ready' => $this->hub->ready(), 'brand' => $this->hub->brand($aid)]);
    }

    public function previewBranding(array $params = []): array
    {
        if ($e = $this->guard($params, true)) {
            return $e;
        }
        $r = $this->hub->previewHtml((int) $params['id'], $this->all(), (string) $this->get('lang', 'ar'));
        return $r['ok'] ? $this->success($r) : $this->error('بيانات الهوية غير صحيحة', 422, ['errors' => $r['errors']]);
    }

    public function saveBranding(array $params = []): array
    {
        if ($e = $this->guard($params, true)) {
            return $e;
        }
        $r = $this->hub->saveBranding((int) $params['id'], $this->all());
        if (!$r['ok']) {
            return $this->error('بيانات الهوية غير صحيحة', 422, ['errors' => $r['errors']]);
        }
        ActivityLog::record('white_label', 'agency.branding_saved', ['agency_id' => (int) $params['id']]);
        return $this->success([], $r['warning'] ?? 'اتحفظت الهوية');
    }

    public function billing(array $params = []): array
    {
        if ($e = $this->guard($params, false)) {
            return $e;
        }
        return $this->success($this->hub->billingOverview((int) $params['id'], (string) $this->get('period', '') ?: null));
    }

    public function saveMarkup(array $params = []): array
    {
        if ($e = $this->guard($params, true)) {
            return $e;
        }
        $r = $this->hub->saveMarkup((int) $params['id'], $this->get('markup_percent'));
        return $r['ok'] ? $this->success([], 'اتحفظ الماركب') : $this->error($r['error'], 422);
    }

    public function issueInvoice(array $params = []): array
    {
        if ($e = $this->guard($params, true)) {
            return $e;
        }
        if ($rl = $this->rateLimitGuard('user', 'agency_invoice', 120, 3600)) {
            return $rl;
        }
        $r = $this->hub->issueInvoice((int) $params['id'], (int) $this->get('agency_client_id', 0), (string) $this->get('period', '') ?: null, $this->get('markup_percent'), (string) $this->get('note', ''));
        if (!$r['ok']) {
            return $this->error($r['error'], 422);
        }
        if (empty($r['already'])) {
            ActivityLog::record('white_label', 'agency.invoice_issued', ['agency_id' => (int) $params['id'], 'subject_type' => 'agency_invoices', 'subject_id' => (int) $r['invoice']['id']]);
        }
        return $this->success(['invoice' => $r['invoice'], 'already' => !empty($r['already'])], !empty($r['already']) ? 'الفاتورة اتصدرت قبل كده' : 'اتصدرت الفاتورة');
    }

    public function invoiceStatus(array $params = []): array
    {
        if ($e = $this->guard($params, true)) {
            return $e;
        }
        $r = $this->hub->setInvoiceStatus((int) $params['id'], (int) ($params['invoiceId'] ?? 0), (string) $this->get('status', ''));
        return $r['ok'] ? $this->success([], 'اتحدثت الفاتورة') : $this->error($r['error'], $r['error'] === 'الفاتورة غير موجودة' ? 404 : 422);
    }

    public function bulkRun(array $params = []): array
    {
        if ($e = $this->guard($params, true)) {
            return $e;
        }
        if ($rl = $this->rateLimitGuard('user', 'agency_bulk', 20, 3600)) {
            return $rl;
        }
        $r = $this->hub->enqueueBulk((int) $params['id'], (string) $this->get('kind', ''), (string) $this->get('period', '') ?: null, !empty($this->get('send')));
        return $r['ok'] ? $this->success($r, 'اتحطّت التقارير في الطابور') : $this->error($r['error'], 422);
    }

    public function bulkStatus(array $params = []): array
    {
        if ($e = $this->guard($params, false)) {
            return $e;
        }
        return $this->success($this->hub->bulkStatus((int) $params['id'], (string) $this->get('kind', 'monthly_report'), (string) $this->get('period', '') ?: null));
    }

    // ---------------------------------------------------------------- صفحات HTML

    private function htmlOut(string $html): void
    {
        if (!headers_sent()) {
            header('Content-Type: text/html; charset=utf-8');
            header('Cache-Control: no-store, private');
            header("Content-Security-Policy: default-src 'none'; img-src https: data:; style-src 'unsafe-inline'; script-src 'unsafe-inline'; base-uri 'none'");
        }
        echo $html;
        exit;
    }

    public function invoicePage(array $params = []): array
    {
        if (!$this->isAuthenticated()) {
            header('Location: /login?redirect=' . urlencode('/agency/hub'));
            exit;
        }
        $inv = null;
        // الفاتورة تتحمّل بوكالة صاحبها فقط
        foreach ((new Agency())->where(['owner_user_id' => $this->user['id']]) as $a) {
            $inv = $this->hub->invoice((int) $a->getAttribute('id'), (int) ($params['id'] ?? 0));
            if ($inv) {
                break;
            }
        }
        if (!$inv) {
            http_response_code(404);
            $this->htmlOut('<!doctype html><meta charset="utf-8"><p>الفاتورة غير موجودة</p>');
        }
        $client = $this->hub->clientLink((int) $inv['agency_id'], (int) $inv['agency_client_id']) ?: ['company_name' => '', 'email' => ''];
        $this->htmlOut($this->hub->invoiceHtml($inv, $client));
        return [];
    }

    public function reportPage(array $params = []): array
    {
        if (!$this->isAuthenticated()) {
            header('Location: /login?redirect=' . urlencode('/agency/hub'));
            exit;
        }
        $aid = (int) $this->get('agency', 0);
        $kind = (string) $this->get('kind', 'monthly_report');
        $period = (string) $this->get('period', '');
        $html = null;
        if ($this->hub->ownsAgency((int) $this->user['id'], $aid) && in_array($kind, AgencyHubService::KINDS, true) && preg_match('/^\d{4}-\d{2}$/', $period)) {
            $html = $this->hub->bulkResultHtml($aid, (int) $this->get('client', 0), $kind, $period);
        }
        if ($html === null) {
            http_response_code(404);
            $this->htmlOut('<!doctype html><meta charset="utf-8"><p>التقرير غير موجود أو لسه ما اتجهزش</p>');
        }
        $this->htmlOut($html);
        return [];
    }

    public function page(array $params = []): array
    {
        if (!$this->isAuthenticated()) {
            header('Location: /login?redirect=' . urlencode('/agency/hub'));
            exit;
        }
        $agencies = (new Agency())->where(['owner_user_id' => $this->user['id']], ['created_at' => 'ASC']);
        if (!$agencies) {
            $body = '<div class="p-card"><div class="p-empty">لسه معندكش وكالة. ابدأ بإنشاء وكالة وإضافة عملاء، وبعدين ترجع هنا تتابع صحتهم وفواتيرهم.<br><a class="p-btn primary" href="/agency" style="margin-top:12px;display:inline-block;">إنشاء وكالة</a></div></div>';
            header('Content-Type: text/html; charset=utf-8');
            echo $this->renderPanelPage('agency', 'لوحة الوكالة', 'كل عملائك في مكان واحد', $body, '');
            exit;
        }
        $pick = (int) $this->get('agency', 0);
        $agency = $agencies[0];
        foreach ($agencies as $a) {
            if ((int) $a->getAttribute('id') === $pick) {
                $agency = $a;
            }
        }
        $aid = (int) $agency->getAttribute('id');
        $name = htmlspecialchars((string) $agency->getAttribute('name'), ENT_QUOTES, 'UTF-8');
        $body = <<<HTML
        <div class="p-toolbar" style="display:flex;gap:8px;flex-wrap:wrap;margin-bottom:12px;">
            <button class="p-btn primary" data-tab="health">صحة العملاء</button>
            <button class="p-btn outline" data-tab="branding">الهوية</button>
            <button class="p-btn outline" data-tab="billing">الفوترة والعمولات</button>
            <button class="p-btn outline" data-tab="bulk">تقارير جماعية</button>
            <a class="p-btn outline" href="/agency">إدارة الوكالة</a>
        </div>
        <div id="hubMsg" class="p-cell-muted" style="margin-bottom:8px;"></div>
        <div id="hubBody"><div class="p-empty">...</div></div>
HTML;
        $cfg = json_encode(['agencyId' => $aid, 'name' => (string) $agency->getAttribute('name')], JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP);
        $script = 'window.HUB_CFG=' . $cfg . ';' . $this->script();
        header('Content-Type: text/html; charset=utf-8');
        echo $this->renderPanelPage('agency', 'لوحة الوكالة - ' . $name, 'صحة العملاء، الهوية، الفوترة والتقارير', $body, $script);
        exit;
    }

    private function script(): string
    {
        return <<<'JS'
(function () {
  var C = window.HUB_CFG, B = document.getElementById('hubBody'), M = document.getElementById('hubMsg');
  function esc(s) { var d = document.createElement('div'); d.textContent = s == null ? '' : String(s); return d.innerHTML; }
  function msg(t, ok) { M.textContent = t || ''; M.style.color = ok === false ? '#b42318' : '#0a7a3d'; }
  function api(method, path, body) {
    var o = { method: method, credentials: 'same-origin', headers: { 'Accept': 'application/json' } };
    if (method !== 'GET') { body = body || {}; body.csrf_token = window.TF_CSRF_TOKEN || ''; o.headers['Content-Type'] = 'application/json'; o.headers['X-CSRF-Token'] = body.csrf_token; o.body = JSON.stringify(body); }
    return fetch('/api/agency/' + C.agencyId + path, o).then(function (r) { return r.json().catch(function () { return { success: false, error: 'HTTP ' + r.status }; }); });
  }
  function data(r) { return r.data || r; }
  var R = { client_suspended: 'العميل موقوف', no_subscription: 'مفيش اشتراك', sub_expired: 'الاشتراك منتهي', sub_cancelled: 'الاشتراك ملغي', sub_pending: 'الاشتراك لسه مش مفعّل', sub_past_due: 'دفعة متأخرة', trial_ending: 'التجربة قربت تخلص', cancel_scheduled: 'الإلغاء مجدول', inactive_30d: 'مدخلش من +30 يوم', inactive_14d: 'مدخلش من +14 يوم', never_active: 'عمره ما استخدم الحساب', open_tickets: 'شكاوى مفتوحة', usage_full: 'خلّص رصيد الباقة', usage_high: 'قرّب يخلّص رصيد الباقة' };
  var DOT = { green: '#16a34a', yellow: '#eab308', red: '#dc2626' };
  var LBL = { green: 'سليم', yellow: 'يحتاج متابعة', red: 'يحتاج تدخل' };
  var tab = 'health', onlyAttn = false;
  function health() {
    api('GET', '/hub' + (onlyAttn ? '?filter=attention' : '')).then(function (r) {
      var d = data(r); if (!r.success && !d.clients) { B.innerHTML = '<div class="p-empty">' + esc(r.error || 'تعذر التحميل') + '</div>'; return; }
      var c = d.counts || {}, h = '<div class="p-card"><div style="display:flex;gap:14px;flex-wrap:wrap;align-items:center;margin-bottom:10px;">'
        + ['green', 'yellow', 'red'].map(function (k) { return '<span><b style="color:' + DOT[k] + '">●</b> ' + LBL[k] + ': <b>' + (c[k] || 0) + '</b></span>'; }).join('')
        + '<label style="margin-inline-start:auto"><input type="checkbox" id="attn"' + (onlyAttn ? ' checked' : '') + '> يحتاج انتباه بس</label></div>';
      if (!(d.clients || []).length) { h += '<div class="p-empty">' + (onlyAttn ? 'كل عملائك سليمين 🎉' : 'لسه معندكش عملاء. ادعو عميل من صفحة إدارة الوكالة.') + '</div>'; }
      else {
        h += '<div style="overflow:auto"><table class="p-table" style="width:100%"><thead><tr><th>العميل</th><th>الحالة</th><th>السبب</th><th>الاستهلاك</th><th>آخر نشاط</th></tr></thead><tbody>';
        d.clients.forEach(function (x) {
          h += '<tr><td>' + esc(x.company_name || x.email) + '<div class="p-cell-muted">' + esc(x.email) + '</div></td><td><b style="color:' + DOT[x.health] + '">●</b> ' + LBL[x.health] + '</td><td>'
            + (x.reasons.map(function (z) { return esc(R[z.code] || z.code); }).join('، ') || '-') + '</td><td>' + (x.usage_percent == null ? '-' : esc(x.usage_percent) + '%') + '</td><td>' + esc(x.last_activity || '-') + '</td></tr>';
        });
        h += '</tbody></table></div>';
      }
      B.innerHTML = h + '</div>';
      document.getElementById('attn').onchange = function () { onlyAttn = this.checked; health(); };
    });
  }
  function branding() {
    api('GET', '/hub').then(function (r) {
      var b = (data(r).brand) || {}, ready = (data(r).ready) || {};
      B.innerHTML = '<div class="p-card"><div style="display:grid;gap:10px;max-width:520px">'
        + '<label>رابط الشعار (https)<input id="bl" class="form-control" value="' + esc(b.logo_url || '') + '"></label>'
        + '<label>اللون الأساسي<input id="bc" class="form-control" placeholder="#4F46E5" value="' + esc(b.color || '') + '"></label>'
        + '<label>اسم المُرسل في الإيميلات<input id="bs" class="form-control" value="' + esc(b.sender_name || '') + '"></label>'
        + '<label>إيميل الدعم<input id="be" class="form-control" value="' + esc(b.support_email || '') + '"></label>'
        + (ready.settings ? '' : '<div class="p-cell-muted">اسم المُرسل محتاج تحديث قاعدة البيانات.</div>')
        + '<div style="display:flex;gap:8px"><button class="p-btn outline" id="bp">معاينة</button><button class="p-btn primary" id="bsv">احفظ</button></div></div>'
        + '<iframe id="bf" title="preview" sandbox style="width:100%;height:520px;border:0;border-radius:12px;background:#eef1f6;margin-top:14px"></iframe></div>';
      function vals() { return { logo_url: val('bl'), color: val('bc'), sender_name: val('bs'), support_email: val('be') }; }
      function val(i) { return document.getElementById(i).value; }
      function errs(r) { var e = (r.data && r.data.errors) || r.errors || {}; return Object.keys(e).map(function (k) { return e[k]; }).join('، ') || r.error || r.message; }
      document.getElementById('bp').onclick = function () { api('POST', '/branding/preview', vals()).then(function (r) { if (r.success) { document.getElementById('bf').srcdoc = data(r).html; msg('المُرسل: ' + data(r).sender_name, true); } else msg(errs(r), false); }); };
      document.getElementById('bsv').onclick = function () { api('POST', '/branding', vals()).then(function (r) { msg(r.success ? r.message : errs(r), r.success); }); };
      document.getElementById('bp').click();
    });
  }
  function money(o) { return Object.keys(o || {}).map(function (cur) { var s = o[cur]; return esc(cur) + ': ' + Object.keys(s).map(function (st) { return esc(st) + ' ' + esc(s[st].total); }).join(' / '); }).join('<br>') || '-'; }
  function billing() {
    api('GET', '/billing').then(function (r) {
      var d = data(r), h = '<div class="p-card"><div style="display:flex;gap:8px;align-items:flex-end;flex-wrap:wrap"><label>الماركب فوق سعر الباقة (٪)<input id="mk" class="form-control" type="number" min="0" max="500" step="0.5" value="' + esc(d.markup_percent) + '"></label><button class="p-btn primary" id="mks">احفظ</button></div>'
        + (d.ready && d.ready.settings ? '' : '<div class="p-cell-muted">الماركب والفواتير محتاجين تحديث قاعدة البيانات.</div>') + '</div>';
      h += '<div class="p-card" style="margin-top:12px"><h3>فواتير شهر ' + esc(d.period) + '</h3>';
      if (!(d.rows || []).length) h += '<div class="p-empty">مفيش عملاء لسه.</div>';
      else {
        h += '<table class="p-table" style="width:100%"><thead><tr><th>العميل</th><th>سعر الباقة</th><th>إجمالي بعد الماركب</th><th></th></tr></thead><tbody>';
        d.rows.forEach(function (x) {
          var act = x.invoice ? '<a href="/agency/hub/invoice/' + x.invoice.id + '" target="_blank" rel="noopener">' + esc(x.invoice.number) + '</a> (' + esc(x.invoice.status) + ')'
            + (x.invoice.status === 'issued' ? ' <button class="p-btn outline inv-st" data-id="' + x.invoice.id + '" data-st="paid">مدفوعة</button> <button class="p-btn outline inv-st" data-id="' + x.invoice.id + '" data-st="void">إلغاء</button>' : '')
            : (x.base_amount == null ? '<span class="p-cell-muted">مفيش اشتراك بسعر</span>' : '<button class="p-btn outline inv-new" data-id="' + x.agency_client_id + '">إصدار فاتورة</button>');
          h += '<tr><td>' + esc(x.company_name || x.email) + '</td><td>' + (x.base_amount == null ? '-' : esc(x.base_amount) + ' ' + esc(x.currency)) + '</td><td>' + (x.total_amount == null ? '-' : esc(x.total_amount)) + '</td><td>' + act + '</td></tr>';
        });
        h += '</tbody></table>';
      }
      h += '</div><div class="p-card" style="margin-top:12px"><h3>العمولات</h3><div>' + money((d.commissions || {}).by_currency) + '</div><h3 style="margin-top:10px">الفواتير الصادرة</h3><div>' + money(d.invoice_totals) + '</div></div>';
      B.innerHTML = h;
      document.getElementById('mks').onclick = function () { api('POST', '/markup', { markup_percent: document.getElementById('mk').value }).then(function (r) { msg(r.success ? r.message : r.error, r.success); billing(); }); };
      Array.prototype.forEach.call(B.querySelectorAll('.inv-new'), function (b) { b.onclick = function () { api('POST', '/invoices', { agency_client_id: +b.dataset.id, period: d.period }).then(function (r) { msg(r.success ? r.message : r.error, r.success); billing(); }); }; });
      Array.prototype.forEach.call(B.querySelectorAll('.inv-st'), function (b) { b.onclick = function () { api('POST', '/invoices/' + b.dataset.id + '/status', { status: b.dataset.st }).then(function (r) { msg(r.success ? r.message : r.error, r.success); billing(); }); }; });
    });
  }
  function bulk() {
    var kind = 'monthly_report';
    function draw() {
      api('GET', '/bulk-report?kind=' + kind).then(function (r) {
        var d = data(r), h = '<div class="p-card"><div style="display:flex;gap:8px;flex-wrap:wrap;align-items:center"><select id="bk" class="form-control" style="max-width:220px"><option value="monthly_report"' + (kind === 'monthly_report' ? ' selected' : '') + '>التقرير الشهري</option><option value="seo_summary"' + (kind === 'seo_summary' ? ' selected' : '') + '>ملخص السيو</option></select>'
          + '<label><input type="checkbox" id="bsend"> ابعته للعميل بإيميل باسم الوكالة</label><button class="p-btn primary" id="brun">جهّز للكل (' + esc(d.period) + ')</button></div>';
        if (!(d.items || []).length) h += '<div class="p-empty" style="margin-top:10px">لسه ما جهّزتش تقارير الشهر ده.</div>';
        else {
          h += '<table class="p-table" style="width:100%;margin-top:10px"><thead><tr><th>العميل</th><th>الحالة</th><th></th></tr></thead><tbody>';
          d.items.forEach(function (x) { h += '<tr><td>' + esc(x.company_name || x.email) + '</td><td>' + esc(x.status) + (x.error ? ' - ' + esc(x.error) : '') + (x.emailed_at ? ' ✉️' : '') + '</td><td>' + (x.status === 'done' ? '<a target="_blank" rel="noopener" href="/agency/hub/report?agency=' + C.agencyId + '&client=' + x.client_user_id + '&kind=' + kind + '&period=' + esc(d.period) + '">فتح</a>' : '') + '</td></tr>'; });
          h += '</tbody></table>';
        }
        B.innerHTML = h + '</div>';
        document.getElementById('bk').onchange = function () { kind = this.value; draw(); };
        document.getElementById('brun').onclick = function () { api('POST', '/bulk-report', { kind: kind, send: document.getElementById('bsend').checked ? 1 : 0 }).then(function (r) { var x = data(r); msg(r.success ? ('اتحط ' + x.queued + ' · موجود ' + x.existing + (x.requeued ? ' · إعادة ' + x.requeued : '')) : r.error, r.success); draw(); }); };
      });
    }
    draw();
  }
  function show(t) { tab = t; msg(''); Array.prototype.forEach.call(document.querySelectorAll('[data-tab]'), function (b) { b.className = 'p-btn ' + (b.dataset.tab === t ? 'primary' : 'outline'); }); ({ health: health, branding: branding, billing: billing, bulk: bulk })[t](); }
  Array.prototype.forEach.call(document.querySelectorAll('[data-tab]'), function (b) { b.onclick = function () { show(b.dataset.tab); }; });
  show('health');
})();
JS;
    }
}
