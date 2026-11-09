<?php

/**
 * Tourfecto - توفر الرحلات + رحلات النهارده (شاشة المشغّل)
 *
 *   GET  /availability                         صفحة محرر التوفر (مقاعد كل يوم، قفل أيام، جدول أسبوعي، آخر ميعاد، مهلة حجز، ويدجت)
 *   GET  /trips-today                          شاشة رحلات النهارده (موبايل) بقايمة الركاب
 *   GET  /api/availability/products            رحلات الحساب
 *   GET  /api/availability/{productId}         إعدادات + جدول أسبوعي + تقويم (from,to)
 *   POST /api/availability/{productId}/settings  {cutoff_hours, departure_time, hold_minutes}
 *   POST /api/availability/{productId}/weekly    {seats:{0..6}, apply_existing}
 *   POST /api/availability/{productId}/day       {date, capacity, closed}
 *   GET|POST /api/availability/widget            دومينات الويدجت {enabled, domains}
 *   GET  /api/trips/today?date=                رحلات اليوم وركابها
 *   GET  /api/trips/today/export?date=         CSV
 * كل الكتابة: تسجيل دخول + صلاحية تعديل + CSRF + فلترة بصاحب الحساب (ownerId) للرحلة.
 */
class TripAvailabilityController extends Controller
{
    private function ownerId(): int
    {
        $id = (int) ($this->getUser()['id'] ?? 0);
        if ($id <= 0) {
            return 0;
        }
        try {
            $o = (int) ($this->db->query('SELECT owner_user_id FROM users WHERE id = ? LIMIT 1', [$id])[0]['owner_user_id'] ?? 0);
            return $o > 0 ? $o : $id;
        } catch (Throwable $e) {
            return $id;
        }
    }

    /** null لو مسموح له يكتب؛ غير كده رد الخطأ */
    private function writeGuard(): ?array
    {
        if (!$this->isAuthenticated()) {
            return $this->error('غير مسجل دخول', 401);
        }
        if ($csrf = $this->verifyCsrf()) {
            return $csrf;
        }
        $id = (int) ($this->getUser()['id'] ?? 0);
        try {
            $r = $this->db->query('SELECT owner_user_id, workspace_role FROM users WHERE id = ? LIMIT 1', [$id]);
            if (!$r || ((int) $r[0]['owner_user_id'] > 0 && !in_array(($r[0]['workspace_role'] ?? ''), ['admin', 'manager', 'sales', 'support'], true))) {
                return $this->error('صلاحيتك مشاهدة بس - اطلب من صاحب الحساب يغيّر دورك', 403);
            }
        } catch (Throwable $e) {
            return $this->error('تعذر التحقق من الصلاحية؛ حاول لاحقًا', 503);
        }
        return $this->rateLimitGuard('user', 'trip_availability_write', 120, 600);
    }

    private function svc(): TripAvailabilityService
    {
        return new TripAvailabilityService($this->db);
    }

    // ------------------------------------------------------------------ API

    public function products(array $params = []): array
    {
        if (!$this->isAuthenticated()) {
            return $this->error('غير مسجل دخول', 401);
        }
        $rows = $this->db->query('SELECT id, name, website_id, tour_slug FROM crm_products WHERE user_id = ? AND is_active = 1 ORDER BY name LIMIT 300', [$this->ownerId()]);
        return $this->success(['products' => $rows]);
    }

    public function show(array $params = []): array
    {
        if (!$this->isAuthenticated()) {
            return $this->error('غير مسجل دخول', 401);
        }
        $pid = (int) ($params['productId'] ?? 0);
        $svc = $this->svc();
        if (!$svc->ownsProduct($this->ownerId(), $pid)) {
            return $this->error('الرحلة غير موجودة', 404);
        }
        $from = (string) $this->get('from', date('Y-m-d'));
        $to = (string) $this->get('to', date('Y-m-d', strtotime('+41 days')));
        if (!InventoryService::isValidDate($from) || !InventoryService::isValidDate($to) || $to < $from || (strtotime($to) - strtotime($from)) / 86400 > 400) {
            return $this->error('فترة غير صالحة', 422);
        }
        return $this->success([
            'settings' => $svc->settings($pid),
            'weekly' => $svc->weekly($pid),
            'calendar' => $svc->calendar($pid, $from, $to),
        ]);
    }

    public function saveSettings(array $params = []): array
    {
        if ($g = $this->writeGuard()) {
            return $g;
        }
        $r = $this->svc()->saveSettings($this->ownerId(), (int) ($params['productId'] ?? 0), [
            'cutoff_hours' => $this->get('cutoff_hours', 0), 'departure_time' => $this->get('departure_time', ''), 'hold_minutes' => $this->get('hold_minutes', 0),
        ]);
        return $r['ok'] ? $this->success($r['settings'], 'اتحفظت إعدادات الحجز') : $this->error($r['error'], 422);
    }

    public function saveWeekly(array $params = []): array
    {
        if ($g = $this->writeGuard()) {
            return $g;
        }
        $seats = $this->get('seats', []);
        $r = $this->svc()->saveWeekly($this->ownerId(), (int) ($params['productId'] ?? 0), is_array($seats) ? $seats : [], filter_var($this->get('apply_existing', true), FILTER_VALIDATE_BOOLEAN));
        return $r['ok'] ? $this->success($r, 'اتحفظ الجدول الأسبوعي') : $this->error($r['error'], 422);
    }

    public function saveDay(array $params = []): array
    {
        if ($g = $this->writeGuard()) {
            return $g;
        }
        $date = (string) $this->get('date', '');
        $cap = filter_var($this->get('capacity', 0), FILTER_VALIDATE_INT);
        if (!InventoryService::isValidDate($date) || $cap === false || $cap < 0 || $cap > 10000) {
            return $this->error('تاريخ أو عدد مقاعد غير صالح', 422);
        }
        $svc = $this->svc();
        if (!$svc->ownsProduct($this->ownerId(), (int) ($params['productId'] ?? 0))) {
            return $this->error('الرحلة غير موجودة', 404);
        }
        $r = $svc->setDay($this->ownerId(), (int) $params['productId'], $date, $cap, filter_var($this->get('closed', false), FILTER_VALIDATE_BOOLEAN) || $cap === 0);
        return $r['ok'] ? $this->success([], 'اتحفظ اليوم') : $this->error(CustomerError::message($r['error'], 422), 422);
    }

    public function widget(array $params = []): array
    {
        if (!$this->isAuthenticated()) {
            return $this->error('غير مسجل دخول', 401);
        }
        $base = (string) (function_exists('env') ? (env('APP_URL') ?: '') : '');
        return $this->success($this->svc()->widgetSettings($this->ownerId()) + ['base_url' => rtrim($base !== '' ? $base : 'https://tourfecto.pro', '/')]);
    }

    public function saveWidget(array $params = []): array
    {
        if ($g = $this->writeGuard()) {
            return $g;
        }
        $domains = $this->get('domains', '');
        $r = $this->svc()->saveWidgetSettings($this->ownerId(), filter_var($this->get('enabled', false), FILTER_VALIDATE_BOOLEAN), is_array($domains) ? implode("\n", array_map('strval', $domains)) : (string) $domains);
        return $r['ok'] ? $this->success($r['settings'], 'اتحفظت إعدادات الويدجت') : $this->error($r['error'], 422);
    }

    public function today(array $params = []): array
    {
        if (!$this->isAuthenticated()) {
            return $this->error('غير مسجل دخول', 401);
        }
        $date = (string) $this->get('date', date('Y-m-d'));
        if (!InventoryService::isValidDate($date)) {
            return $this->error('تاريخ غير صالح', 422);
        }
        return $this->success(['date' => $date, 'trips' => $this->svc()->tripsForDate($this->ownerId(), $date)]);
    }

    public function export(array $params = []): array
    {
        if (!$this->isAuthenticated()) {
            return $this->error('غير مسجل دخول', 401);
        }
        $date = (string) $this->get('date', date('Y-m-d'));
        if (!InventoryService::isValidDate($date)) {
            return $this->error('تاريخ غير صالح', 422);
        }
        $csv = $this->svc()->tripsCsv($this->ownerId(), $date);
        header('Content-Type: text/csv; charset=utf-8');
        header('Content-Disposition: attachment; filename="trips-' . $date . '.csv"');
        header('Cache-Control: no-store, private');
        echo $csv;
        exit;
    }

    // ------------------------------------------------------------------ pages

    public function page(array $params = []): array
    {
        if (!$this->isAuthenticated()) {
            header('Location: /login?redirect=%2Favailability');
            exit;
        }
        header('Content-Type: text/html; charset=utf-8');
        echo $this->renderPanelPage('bookings', 'توفر الرحلات', 'مقاعد كل يوم، الجدول الأسبوعي، آخر ميعاد للحجز، وويدجت الحجز لموقعك', self::PAGE_HTML, self::PAGE_JS);
        exit;
    }

    public function todayPage(array $params = []): array
    {
        if (!$this->isAuthenticated()) {
            header('Location: /login?redirect=%2Ftrips-today');
            exit;
        }
        header('Content-Type: text/html; charset=utf-8');
        echo $this->renderPanelPage('bookings', 'رحلات النهارده', 'قايمة الركاب لكل رحلة: الاسم، الموبايل، المقاعد، مدفوع ولا لأ', self::TODAY_HTML, self::TODAY_JS);
        exit;
    }

    private const PAGE_HTML = <<<'HTML'
<style>
.av-cal{display:grid;grid-template-columns:repeat(7,minmax(0,1fr));gap:6px}
.av-day{border:1px solid var(--panel-border);border-radius:10px;padding:6px;min-height:78px;font-size:12px;background:var(--panel-card-bg);cursor:pointer}
.av-day b{display:block}.av-day small{display:block;color:var(--panel-text-muted)}
.av-day.past{opacity:.35;cursor:default}.av-day.closed{opacity:.55;background:repeating-linear-gradient(45deg,transparent,transparent 6px,rgba(127,127,127,.12) 6px,rgba(127,127,127,.12) 12px)}
.av-day.sold_out{border-color:var(--panel-danger,#d33)}.av-day.cutoff{border-style:dashed}.av-day.none{opacity:.6}
.av-wd{text-align:center;font-size:11.5px;color:var(--panel-text-muted)}
.av-week{display:grid;grid-template-columns:repeat(auto-fit,minmax(86px,1fr));gap:8px}
.av-week label{font-size:12px;display:block}.av-week input{width:100%;box-sizing:border-box}
.av-row{display:flex;gap:10px;flex-wrap:wrap;align-items:flex-end;margin-bottom:10px}
.av-row label{font-size:12.5px;display:block}
.av-code{direction:ltr;text-align:left;white-space:pre-wrap;word-break:break-all;font-size:12px;padding:10px;border-radius:8px;background:rgba(127,127,127,.12)}
@media (max-width:640px){.av-cal{gap:3px}.av-day{padding:4px;min-height:64px;font-size:11px}}
</style>
<div class="p-card" style="padding:14px;margin-bottom:14px;">
  <div class="av-row"><label>الرحلة<br><select id="avProduct" class="p-select" onchange="avLoad()"></select></label>
  <a class="p-btn outline" href="/trips-today">🧳 رحلات النهارده</a></div>
  <div id="avNote" class="p-cell-muted" style="font-size:12.5px;"></div>
</div>
<div class="p-card" style="padding:14px;margin-bottom:14px;">
  <b>📆 الجدول الأسبوعي (مقاعد كل يوم في الأسبوع)</b>
  <p class="p-cell-muted" style="font-size:12.5px;">سيب اليوم فاضي لو مفيش رحلة فيه. بنفتح التواريخ الجاية تلقائي (حوالي 4 شهور).</p>
  <div class="av-week" id="avWeek"></div>
  <label style="font-size:12.5px;display:block;margin:8px 0;"><input type="checkbox" id="avApply" checked> طبّق على التواريخ الجاية الموجودة (مش اللي ليها سعر مخصص)</label>
  <button type="button" class="p-btn primary" onclick="avSaveWeekly()">💾 حفظ الجدول</button>
</div>
<div class="p-card" style="padding:14px;margin-bottom:14px;">
  <b>⏱️ مواعيد الحجز</b>
  <div class="av-row" style="margin-top:8px;">
    <label>وقت التحرك<br><input id="avDep" type="time" class="p-select" dir="ltr"></label>
    <label>اقفل الحجز قبل التحرك بـ (ساعة)<br><input id="avCut" type="number" min="0" max="720" class="p-select" dir="ltr" style="width:110px"></label>
    <label>مهلة الحجز من غير دفع (دقيقة، 0 = من غير مهلة)<br><input id="avHold" type="number" min="0" max="10080" class="p-select" dir="ltr" style="width:130px"></label>
    <button type="button" class="p-btn primary" onclick="avSaveSettings()">💾 حفظ</button>
  </div>
  <div class="p-cell-muted" style="font-size:12.5px;line-height:1.8;">بعد مهلة الحجز، حجز الموقع اللي ماتدفعش ولا اتبعتله لينك دفع بيتلغي والمقاعد بترجع. الحجز اليدوي منك مش بيتأثر بآخر ميعاد.</div>
</div>
<div class="p-card" style="padding:14px;margin-bottom:14px;">
  <div class="av-row"><b>📅 التقويم</b>
    <button type="button" class="p-btn outline xs" onclick="avShift(-28)">→ السابق</button>
    <button type="button" class="p-btn outline xs" onclick="avShift(28)">التالي ←</button></div>
  <div class="av-cal" id="avHead"></div><div class="av-cal" id="avGrid" style="margin-top:6px;"></div>
  <p class="p-cell-muted" style="font-size:12px;">دوس على يوم لتغيير مقاعده أو قفله/فتحه.</p>
</div>
<div class="p-card" style="padding:14px;margin-bottom:14px;">
  <b>🧩 ويدجت الحجز لأي موقع</b>
  <p class="p-cell-muted" style="font-size:12.5px;line-height:1.8;">اكتب الدومينات المسموح تعرض فيها الويدجت (سطر لكل دومين، مثال: example.com أو *.example.com). أي موقع تاني مش هيقدر يعرضها.</p>
  <textarea id="avDomains" class="form-control" rows="3" dir="ltr" placeholder="example.com"></textarea>
  <label style="font-size:12.5px;display:block;margin:8px 0;"><input type="checkbox" id="avWidgetOn"> مفعّل</label>
  <button type="button" class="p-btn primary" onclick="avSaveWidget()">💾 حفظ الويدجت</button>
  <div style="margin-top:10px;font-size:12.5px;">كود التضمين للرحلة المختارة (حطه في صفحة موقعك):</div>
  <div class="av-code" id="avSnippet"></div>
</div>
<div class="p-modal-overlay" id="avDayModal"><div class="p-modal" style="max-width:380px;">
  <div class="p-modal-head"><h3 id="avDayTitle">يوم</h3><button class="p-modal-close" onclick="avCloseDay()">×</button></div>
  <div class="p-modal-body"><div id="avDayInfo" class="p-cell-muted" style="font-size:12.5px;margin-bottom:8px;"></div>
    <label class="form-label">عدد المقاعد</label><input id="avDayCap" type="number" min="0" max="10000" class="form-control" dir="ltr">
    <label style="font-size:13px;display:block;margin-top:10px;"><input type="checkbox" id="avDayClosed"> اليوم مقفول للحجز</label></div>
  <div class="p-modal-foot"><button class="p-btn primary" onclick="avSaveDay()">💾 حفظ</button></div>
</div></div>
HTML;

    private const PAGE_JS = <<<'JS'
(function () {
    const P = window.Panel, esc = P.esc, fetchJSON = P.fetchJSON, toast = P.toast;
    const WD = ['الأحد', 'الاتنين', 'التلات', 'الأربع', 'الخميس', 'الجمعة', 'السبت'];
    const iso = d => d.getFullYear() + '-' + String(d.getMonth() + 1).padStart(2, '0') + '-' + String(d.getDate()).padStart(2, '0');
    const post = (url, body) => fetchJSON(url, { method: 'POST', headers: { 'Content-Type': 'application/json' }, body: JSON.stringify(body) });
    let products = [], start = new Date(), cal = {}, editDate = null, base = location.origin;
    start.setHours(0, 0, 0, 0);
    const pid = () => document.getElementById('avProduct').value;

    document.getElementById('avHead').innerHTML = WD.map(w => '<div class="av-wd">' + w + '</div>').join('');
    document.getElementById('avWeek').innerHTML = WD.map((w, i) => '<label>' + w + '<input type="number" min="0" max="10000" data-wd="' + i + '" placeholder="—" dir="ltr"></label>').join('');

    function snippet() {
        const p = products.find(x => String(x.id) === pid());
        const el = document.getElementById('avSnippet');
        if (!p || !p.website_id || !p.tour_slug) { el.textContent = 'الرحلة دي مش مربوطة بموقعك المبني على المنصة.'; return; }
        P.fetchJSON('/api/website-builder/' + p.website_id).then(r => {
            const slug = r && r.data && (r.data.slug || (r.data.website && r.data.website.slug));
            el.textContent = slug ? '<script src="' + base + '/assets/js/tf-booking-widget.js" data-site="' + slug + '" data-tour="' + p.tour_slug + '" async><\/script>' : 'تعذر تحديد اسم موقعك.';
        }).catch(() => { el.textContent = 'تعذر تجهيز الكود.'; });
    }

    async function init() {
        const r = await fetchJSON('/api/availability/products');
        products = r.success ? r.data.products : [];
        document.getElementById('avProduct').innerHTML = products.map(p => '<option value="' + p.id + '">' + esc(p.name) + '</option>').join('');
        const w = await fetchJSON('/api/availability/widget');
        if (w.success) {
            base = w.data.base_url || base;
            document.getElementById('avDomains').value = (w.data.domains || []).join('\n');
            document.getElementById('avWidgetOn').checked = !!w.data.enabled;
        }
        if (!products.length) { document.getElementById('avNote').textContent = 'مفيش رحلات لسه. ضيف رحلة الأول.'; return; }
        avLoad();
    }

    window.avLoad = async function () {
        if (!pid()) return;
        const s = new Date(start); s.setDate(s.getDate() - s.getDay());
        const e = new Date(s); e.setDate(e.getDate() + 34);
        const r = await fetchJSON('/api/availability/' + pid() + '?from=' + iso(s) + '&to=' + iso(e));
        if (!r.success) { toast(r.error || 'تعذر التحميل', 'error'); return; }
        const d = r.data;
        document.querySelectorAll('#avWeek input').forEach(i => { const v = d.weekly[i.dataset.wd]; i.value = v === null || v === undefined ? '' : v; });
        document.getElementById('avDep').value = d.settings.departure_time || '';
        document.getElementById('avCut').value = d.settings.cutoff_hours;
        document.getElementById('avHold').value = d.settings.hold_minutes;
        cal = {}; d.calendar.forEach(x => { cal[x.date] = x; });
        const LBL = { open: '', sold_out: 'خلصت', closed: 'مقفول', cutoff: 'فات الميعاد', past: '' };
        let html = '';
        for (let x = new Date(s); x <= e; x.setDate(x.getDate() + 1)) {
            const k = iso(x), c = cal[k], past = x < new Date(new Date().setHours(0, 0, 0, 0));
            const cls = past ? 'past' : (c ? c.state : 'none');
            html += '<div class="av-day ' + cls + '"' + (past ? '' : ' onclick="avEdit(\'' + k + '\')"') + '><b>' + x.getDate() + '/' + (x.getMonth() + 1) + '</b>'
                + (c ? '<small>' + c.booked + '/' + c.capacity + '</small><small>' + (LBL[c.state] || 'متاح') + '</small>' : '<small>مفيش رحلة</small>') + '</div>';
        }
        document.getElementById('avGrid').innerHTML = html;
        snippet();
    };
    window.avShift = function (n) { start.setDate(start.getDate() + n); avLoad(); };
    window.avSaveWeekly = async function () {
        const seats = {}; document.querySelectorAll('#avWeek input').forEach(i => { seats[i.dataset.wd] = i.value; });
        const r = await post('/api/availability/' + pid() + '/weekly', { seats: seats, apply_existing: document.getElementById('avApply').checked });
        r.success ? toast('اتحفظ الجدول (اتفتح ' + r.data.created + ' يوم جديد)', 'success') : toast(r.error || 'تعذر', 'error'); avLoad();
    };
    window.avSaveSettings = async function () {
        const r = await post('/api/availability/' + pid() + '/settings', { departure_time: document.getElementById('avDep').value, cutoff_hours: document.getElementById('avCut').value || 0, hold_minutes: document.getElementById('avHold').value || 0 });
        r.success ? toast('اتحفظ', 'success') : toast(r.error || 'تعذر', 'error'); avLoad();
    };
    window.avEdit = function (k) {
        editDate = k; const c = cal[k];
        document.getElementById('avDayTitle').textContent = k;
        document.getElementById('avDayInfo').textContent = c ? 'محجوز ' + c.booked + ' من ' + c.capacity : 'مفيش رحلة اليوم ده - احفظ لفتحه';
        document.getElementById('avDayCap').value = c ? c.capacity : '';
        document.getElementById('avDayClosed').checked = c ? (c.state === 'closed') : false;
        document.getElementById('avDayModal').classList.add('open');
    };
    window.avCloseDay = function () { document.getElementById('avDayModal').classList.remove('open'); };
    window.avSaveDay = async function () {
        const r = await post('/api/availability/' + pid() + '/day', { date: editDate, capacity: document.getElementById('avDayCap').value || 0, closed: document.getElementById('avDayClosed').checked });
        r.success ? toast('اتحفظ', 'success') : toast(r.error || 'تعذر', 'error'); avCloseDay(); avLoad();
    };
    window.avSaveWidget = async function () {
        const r = await post('/api/availability/widget', { enabled: document.getElementById('avWidgetOn').checked, domains: document.getElementById('avDomains').value });
        if (r.success) { document.getElementById('avDomains').value = r.data.domains.join('\n'); toast('اتحفظ', 'success'); } else { toast(r.error || 'تعذر', 'error'); }
    };
    init();
})();
JS;

    private const TODAY_HTML = <<<'HTML'
<style>
.td-bar{display:flex;gap:8px;flex-wrap:wrap;align-items:center;margin-bottom:12px}
.td-trip{padding:12px;margin-bottom:12px}
.td-trip h3{margin:0 0 4px;font-size:16px}
.td-pax{display:flex;justify-content:space-between;gap:8px;align-items:center;padding:9px 0;border-top:1px solid var(--panel-border,rgba(127,127,127,.25))}
.td-pax .n{font-weight:700}.td-pax .m{font-size:12.5px;color:var(--panel-text-muted)}
.td-pill{font-size:11.5px;border-radius:999px;padding:2px 9px;white-space:nowrap}
.td-paid{background:rgba(46,160,67,.18)}.td-partial{background:rgba(219,150,0,.2)}.td-unpaid{background:rgba(220,53,69,.18)}
</style>
<div class="td-bar">
  <button type="button" class="p-btn outline xs" onclick="tdShift(-1)">→ أمس</button>
  <input id="tdDate" type="date" class="p-select" dir="ltr" onchange="tdLoad()">
  <button type="button" class="p-btn outline xs" onclick="tdShift(1)">بكره ←</button>
  <a id="tdExport" class="p-btn outline xs" style="margin-inline-start:auto;" href="#">⬇️ CSV</a>
  <a class="p-btn outline xs" href="/availability">📅 التوفر</a>
</div>
<div id="tdList"></div>
HTML;

    private const TODAY_JS = <<<'JS'
(function () {
    const P = window.Panel, esc = P.esc;
    const iso = d => d.getFullYear() + '-' + String(d.getMonth() + 1).padStart(2, '0') + '-' + String(d.getDate()).padStart(2, '0');
    const PAY = { paid: ['مدفوع', 'td-paid'], partial: ['جزء مدفوع', 'td-partial'], unpaid: ['ماتدفعش', 'td-unpaid'] };
    const el = document.getElementById('tdDate');
    el.value = iso(new Date());
    window.tdShift = function (n) { const d = new Date(el.value + 'T00:00:00'); d.setDate(d.getDate() + n); el.value = iso(d); tdLoad(); };
    window.tdLoad = async function () {
        const date = el.value;
        document.getElementById('tdExport').href = '/api/trips/today/export?date=' + encodeURIComponent(date);
        const box = document.getElementById('tdList');
        box.innerHTML = '<div class="p-cell-muted">جاري التحميل...</div>';
        const r = await P.fetchJSON('/api/trips/today?date=' + encodeURIComponent(date));
        if (!r.success) { box.innerHTML = '<div class="p-cell-muted">' + esc(r.error || 'تعذر التحميل') + '</div>'; return; }
        if (!r.data.trips.length) { box.innerHTML = '<div class="p-card" style="padding:16px;">مفيش حجوزات في اليوم ده.</div>'; return; }
        box.innerHTML = r.data.trips.map(t => '<div class="p-card td-trip"><h3>' + esc(t.name) + '</h3>'
            + '<div class="p-cell-muted" style="font-size:12.5px;">' + t.pax_total + ' فرد · ' + t.passengers.length + ' حجز · مدفوع ' + t.paid_count + ' / ناقص دفع ' + t.unpaid_count + (t.capacity ? ' · السعة ' + t.booked + '/' + t.capacity : '') + '</div>'
            + t.passengers.map(p => '<div class="td-pax"><div><div class="n">' + esc(p.name || '—') + '</div><div class="m" dir="ltr">'
                + (p.phone ? '<a href="tel:' + esc(p.phone) + '">' + esc(p.phone) + '</a>' : '') + ' · ' + esc(p.reference) + (p.time ? ' · ' + esc(p.time) : '') + '</div></div>'
                + '<div style="text-align:end;"><div>' + p.seats + ' 👥</div><span class="td-pill ' + PAY[p.payment][1] + '">' + PAY[p.payment][0] + '</span></div></div>').join('')
            + '</div>').join('');
    };
    tdLoad();
})();
JS;
}
