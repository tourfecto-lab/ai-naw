<?php

/**
 * Tourfecto - وصفات الأتمتة الجاهزة + سجل التشغيل (صفحات العميل + API)
 *
 * /automation/recipes   معرض الوصفات + الأمان + "ليه ماشتغلتش؟"
 * /automation/runs      سجل التشغيل (90 يوم)
 * كل API لازم يكون مسجّل دخول، وكل قراءة/كتابة مقيّدة بـ user_id الحساب، وكل تعديل بيتحقق من CSRF.
 */
class AutomationRecipesController extends Controller
{
    private function uid(): int
    {
        return (int) ($this->user['id'] ?? 0);
    }

    private function L(string $ar, string $en): string
    {
        return (function_exists('current_lang') && current_lang() !== 'ar') ? $en : $ar;
    }

    private function engine(): AutomationRecipeEngine
    {
        return new AutomationRecipeEngine();
    }

    private function errText(string $code): string
    {
        $map = [
            'unknown_recipe' => $this->L('الوصفة غير موجودة', 'Unknown recipe'),
            'needs_review_url' => $this->L('لازم تكتب رابط التقييم الأول (من زرار تعديل)', 'Add your review link first (Edit)'),
            'needs_resume_url' => $this->L('لازم تكتب رابط إكمال الحجز الأول', 'Add the resume link first'),
            'invalid_url' => $this->L('الرابط لازم يبدأ بـ http:// أو https://', 'The link must start with http:// or https://'),
            'empty_text' => $this->L('الموضوع والنص مينفعش يبقوا فاضيين', 'Subject and text cannot be empty'),
            'too_long' => $this->L('النص أطول من المسموح', 'The text is too long'),
            'empty_query' => $this->L('اكتب اسم أو إيميل العميل', 'Type the contact name or email'),
            'contact_not_found' => $this->L('مفيش عميل بالاسم أو الإيميل ده في حسابك', 'No contact with that name or email on your account'),
        ];
        return $map[$code] ?? $this->L('البيانات غير صالحة', 'Invalid input');
    }

    // =====================================================================
    // API
    // =====================================================================

    /** GET /api/automation/recipes */
    public function overview(array $params = []): array
    {
        if (!$this->isAuthenticated()) {
            return $this->error('Unauthorized', 401);
        }
        $e = $this->engine();
        $recipes = $e->gallery($this->uid());
        foreach ($recipes as &$r) {
            $r['name_t'] = AutomationRecipeCatalog::label($r['name']);
            $r['desc_t'] = AutomationRecipeCatalog::label($r['desc']);
        }
        unset($r);
        return $this->success([
            'recipes' => $recipes,
            'settings' => $e->guard()->settings($this->uid()),
            'summary' => $e->summary($this->uid()),
            'variables' => AutomationRecipeCatalog::VARIABLES,
        ]);
    }

    /** POST /api/automation/recipes/{key}/toggle  {enabled} */
    public function toggle(array $params = []): array
    {
        if (!$this->isAuthenticated()) {
            return $this->error('Unauthorized', 401);
        }
        if ($e = $this->verifyCsrf()) {
            return $e;
        }
        $key = (string) ($params['key'] ?? '');
        $on = filter_var($this->get('enabled', false), FILTER_VALIDATE_BOOLEAN);
        $r = $this->engine()->setEnabled($this->uid(), $key, $on);
        if (empty($r['success'])) {
            return $this->error($this->errText((string) $r['error']), 422);
        }
        $this->log('automation_recipe_toggled', ['recipe' => $key, 'enabled' => $on]);
        return $this->success([], $this->L('اتحفظ', 'Saved'));
    }

    /** POST /api/automation/recipes/{key}/content */
    public function saveContent(array $params = []): array
    {
        if (!$this->isAuthenticated()) {
            return $this->error('Unauthorized', 401);
        }
        if ($e = $this->verifyCsrf()) {
            return $e;
        }
        $key = (string) ($params['key'] ?? '');
        $r = $this->engine()->saveContent($this->uid(), $key, $this->all());
        if (empty($r['success'])) {
            return $this->error($this->errText((string) $r['error']), 422);
        }
        $this->log('automation_recipe_edited', ['recipe' => $key]);
        return $this->success([], $this->L('اتحفظ', 'Saved'));
    }

    /** POST /api/automation/recipes/{key}/resume */
    public function resume(array $params = []): array
    {
        if (!$this->isAuthenticated()) {
            return $this->error('Unauthorized', 401);
        }
        if ($e = $this->verifyCsrf()) {
            return $e;
        }
        $r = $this->engine()->resume($this->uid(), (string) ($params['key'] ?? ''));
        if (empty($r['success'])) {
            return $this->error($this->errText((string) $r['error']), 404);
        }
        $this->log('automation_recipe_resumed', ['recipe' => (string) ($params['key'] ?? '')]);
        return $this->success([], $this->L('الأتمتة رجعت تشتغل', 'Automation resumed'));
    }

    /** GET /api/automation/recipes/{key}/dry-run : مين هيتأثر من غير إرسال */
    public function dryRun(array $params = []): array
    {
        if (!$this->isAuthenticated()) {
            return $this->error('Unauthorized', 401);
        }
        $r = $this->engine()->dryRun($this->uid(), (string) ($params['key'] ?? ''));
        if (empty($r['success'])) {
            return $this->error($this->errText((string) $r['error']), 404);
        }
        foreach ($r['items'] as &$i) {
            $i['reason_text'] = AutomationRecipeCatalog::reasonText($i['reason']);
        }
        unset($i);
        $r['blocked_text'] = $r['blocked_by'] ? AutomationRecipeCatalog::reasonText($r['blocked_by']) : null;
        return $this->success($r);
    }

    /** POST /api/automation/settings  {kill_switch?, quiet_enabled?, quiet_start?, quiet_end?, freq_cap_hours?} */
    public function saveSettings(array $params = []): array
    {
        if (!$this->isAuthenticated()) {
            return $this->error('Unauthorized', 401);
        }
        if ($e = $this->verifyCsrf()) {
            return $e;
        }
        $r = $this->engine()->guard()->saveSettings($this->uid(), $this->all());
        if (empty($r['success'])) {
            return $this->error($this->L('قيمة غير صالحة', 'Invalid value'), 422);
        }
        $this->log('automation_settings_saved', ['kill_switch' => $r['settings']['kill_switch']]);
        return $this->success(['settings' => $r['settings']], $this->L('اتحفظ', 'Saved'));
    }

    /** GET /api/automation/runs */
    public function runs(array $params = []): array
    {
        if (!$this->isAuthenticated()) {
            return $this->error('Unauthorized', 401);
        }
        $data = $this->engine()->runs($this->uid(), [
            'recipe' => (string) $this->get('recipe', ''), 'result' => (string) $this->get('result', ''), 'q' => (string) $this->get('q', ''),
        ], (int) $this->get('page', 1), 50);
        return $this->success($data);
    }

    /** GET /api/automation/why?q= */
    public function why(array $params = []): array
    {
        if (!$this->isAuthenticated()) {
            return $this->error('Unauthorized', 401);
        }
        $r = $this->engine()->explain($this->uid(), (string) $this->get('q', ''));
        if (empty($r['success'])) {
            return $this->error($this->errText((string) $r['error']), 404);
        }
        foreach ($r['general'] as $k => $code) {
            $r['general'][$k] = ['code' => $code, 'text' => AutomationRecipeCatalog::reasonText($code)];
        }
        foreach ($r['recipes'] as &$rc) {
            $rc['name_t'] = AutomationRecipeCatalog::label($rc['name']);
            $rc['reason_text'] = AutomationRecipeCatalog::reasonText($rc['reason']);
            foreach ($rc['last_runs'] as &$lr) {
                $lr['reason_text'] = AutomationRecipeCatalog::reasonText($lr['reason']);
            }
            unset($lr);
        }
        unset($rc);
        return $this->success($r);
    }

    // =====================================================================
    // الصفحات
    // =====================================================================

    private function nav(string $active): string
    {
        $a = static fn(string $href, string $label, bool $on) => '<a class="p-btn xs ' . ($on ? 'primary' : 'outline') . '" href="' . $href . '">' . $label . '</a>';
        return '<div style="display:flex;gap:8px;flex-wrap:wrap;margin:0 0 16px">'
            . $a('/automation', $this->L('الخدمات والموافقات', 'Services & approvals'), false)
            . $a('/automation/recipes', $this->L('وصفات جاهزة', 'Ready-made recipes'), $active === 'recipes')
            . $a('/automation/runs', $this->L('سجل التشغيل', 'Run log'), $active === 'runs')
            . '</div>';
    }

    private function i18n(array $keys): string
    {
        $out = [];
        foreach ($keys as $k => [$ar, $en]) {
            $out[$k] = $this->L($ar, $en);
        }
        return json_encode($out, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP);
    }

    public function recipesPage(array $params = []): array
    {
        $T = $this->i18n([
            'loading' => ['بنحمّل...', 'Loading...'], 'on' => ['شغّالة', 'On'], 'off' => ['مقفولة', 'Off'],
            'turn_on' => ['شغّلها', 'Turn on'], 'turn_off' => ['وقّفها', 'Turn off'], 'edit' => ['عدّل النص', 'Edit text'],
            'preview' => ['مين هيتأثر؟ (تجربة)', 'Who would be affected? (dry run)'], 'save' => ['احفظ', 'Save'], 'cancel' => ['إلغاء', 'Cancel'],
            'saved' => ['اتحفظ', 'Saved'], 'resume' => ['كمّل الأتمتة', 'Resume'], 'paused' => ['اتوقفت تلقائيًا للأمان', 'Auto-paused for safety'],
            'kill_on' => ['الأتمتة كلها موقوفة دلوقتي', 'All automations are stopped'], 'kill_off' => ['الأتمتة شغّالة', 'Automations are running'],
            'kill_btn_on' => ['شغّل الأتمتة تاني', 'Turn automations back on'], 'kill_btn_off' => ['إيقاف طارئ للكل', 'Emergency stop all'],
            'kill_confirm' => ['توقّف كل الأتمتة لحسابك دلوقتي؟', 'Stop all automations for your account now?'],
            'quiet' => ['ساعات الهدوء (مفيش إيميلات فيها)', 'Quiet hours (no emails)'], 'from' => ['من', 'From'], 'to' => ['إلى', 'To'],
            'cap' => ['أقل فترة بين إيميلين تلقائيين لنفس الشخص (بالساعات، 0 = بدون حد)', 'Minimum hours between automated emails to the same person (0 = no limit)'],
            'quiet_on' => ['مفعّلة', 'Enabled'], 'last7' => ['آخر 7 أيام', 'Last 7 days'], 'sent' => ['اتبعت', 'Sent'], 'skipped' => ['اتخطى', 'Skipped'],
            'failed' => ['فشل', 'Failed'], 'deferred' => ['مأجّل', 'Postponed'], 'runlog' => ['سجل التشغيل', 'Run log'],
            'why_title' => ['ليه ماشتغلتش مع عميل معيّن؟', 'Why did it not fire for a contact?'], 'why_ph' => ['اسم العميل أو إيميله أو رقمه', 'Contact name, email or id'],
            'why_go' => ['اعرف السبب', 'Find out'], 'why_general' => ['موانع عامة دلوقتي', 'General blockers right now'], 'why_none' => ['مفيش موانع عامة', 'No general blockers'],
            'why_empty_runs' => ['لسه مفيش تشغيل لهذا العميل', 'No runs for this contact yet'],
            'dry_empty' => ['مفيش حد مطابق دلوقتي. ده طبيعي لو مفيش أحداث جديدة.', 'Nobody matches right now. That is normal if there are no new events.'],
            'dry_note' => ['ده عرض فقط: ماتبعتش ولا اتكتب أي حاجة.', 'Preview only: nothing was sent or written.'],
            'would_run' => ['هيتنفّذ', 'Would run'], 'would_skip' => ['هيتخطى', 'Would skip'], 'would_defer' => ['هيتأجّل', 'Would wait'],
            'empty_recipes' => ['مفيش وصفات', 'No recipes'], 'email' => ['إيميل', 'Email'], 'task' => ['مهمة CRM', 'CRM task'], 'tag' => ['وسم', 'Tag'], 'notify' => ['إشعار لك', 'Notice to you'],
            'subject' => ['الموضوع', 'Subject'], 'body' => ['النص', 'Body'], 'title' => ['العنوان', 'Title'], 'desc' => ['الوصف', 'Description'],
            'review_url' => ['رابط التقييم (Google أو TripAdvisor)', 'Review link (Google or TripAdvisor)'], 'resume_url' => ['رابط إكمال الحجز (اختياري)', 'Resume-booking link (optional)'],
            'vars' => ['متغيرات تقدر تستخدمها:', 'Variables you can use:'], 'arabic' => ['عربي', 'Arabic'], 'english' => ['English', 'English'],
            'needs_setup' => ['محتاجة رابط التقييم قبل التشغيل', 'Needs the review link before turning on'],
            'safe_note' => ['كل وصفة بتحترم إلغاء الاشتراك والإيميلات المرتدة وساعات الهدوء وحد التكرار. مفيش أي رسالة واتساب أو ماسنجر.', 'Every recipe respects unsubscribes, bounces, quiet hours and the frequency cap. No WhatsApp or Messenger messages are sent.'],
        ]);
        $tRun = $this->L('سجل التشغيل', 'Run log');
        $body = $this->nav('recipes') . <<<HTML
<style>
.ar-safe{display:grid;grid-template-columns:repeat(auto-fit,minmax(260px,1fr));gap:14px;margin-bottom:18px}
.ar-kill{border-inline-start:4px solid var(--panel-success)}
.ar-kill.on{border-inline-start-color:var(--panel-danger)}
.ar-grid{display:grid;grid-template-columns:repeat(auto-fill,minmax(330px,1fr));gap:16px}
.ar-card{display:flex;flex-direction:column;gap:10px}
.ar-card h3{margin:0;font-size:15px}
.ar-card p{margin:0;color:var(--panel-text-muted);font-size:12.5px;line-height:1.7}
.ar-chips{display:flex;gap:6px;flex-wrap:wrap}
.ar-chip{font-size:11.5px;padding:2px 9px;border-radius:99px;background:var(--panel-accent-light);color:var(--panel-accent)}
.ar-row{display:flex;gap:8px;flex-wrap:wrap;align-items:center}
.ar-pause{background:rgba(220,38,38,.1);border-radius:10px;padding:8px 12px;font-size:12.5px;color:var(--panel-danger)}
.ar-stats{font-size:12px;color:var(--panel-text-muted)}
.ar-state{font-weight:700;font-size:12px}.ar-state.on{color:var(--panel-success)}
.ar-field{display:flex;flex-direction:column;gap:4px;margin-bottom:10px;font-size:13px}
.ar-field input,.ar-field textarea,.ar-field select{font:inherit;padding:8px 10px;border-radius:8px;border:1px solid var(--panel-border);background:var(--panel-card-bg);color:var(--panel-text)}
.ar-field textarea{min-height:110px}
.ar-lang{display:flex;gap:6px;margin-bottom:10px}
.ar-why-res{margin-top:12px;display:flex;flex-direction:column;gap:6px;font-size:13px}
.ar-why-item{padding:8px 12px;border:1px solid var(--panel-border);border-radius:10px}
.ar-why-item b{display:block}
.ar-dry{max-height:50vh;overflow:auto}
</style>
<p class="am-intro" style="color:var(--panel-text-muted);font-size:13.5px;line-height:1.8;max-width:820px;margin:0 0 14px" id="arNote"></p>
<div class="ar-safe">
  <div class="p-card ar-kill" id="arKill"></div>
  <div class="p-card" id="arQuiet"></div>
  <div class="p-card" id="arSummary"></div>
</div>
<div class="p-card" style="margin-bottom:18px">
  <h3 style="margin:0 0 8px;font-size:15px" id="arWhyTitle"></h3>
  <div class="ar-row"><input id="arWhyQ" class="ar-field-input" style="flex:1;min-width:220px;font:inherit;padding:8px 10px;border-radius:8px;border:1px solid var(--panel-border);background:var(--panel-card-bg);color:var(--panel-text)"><button class="p-btn primary xs" id="arWhyGo"></button></div>
  <div class="ar-why-res" id="arWhyRes"></div>
</div>
<div class="ar-grid" id="arGrid"><div class="p-card"><div class="p-cell-muted" id="arLoading"></div></div></div>
<div class="p-modal-overlay" id="arModal"><div class="p-modal" style="max-width:640px">
  <div class="p-modal-head"><h3 id="arModalTitle"></h3><button class="p-modal-close" type="button" onclick="P.closeModal('arModal')">×</button></div>
  <div class="p-modal-body" id="arModalBody"></div>
</div></div>
HTML;
        $script = <<<'JS'
const T = window.AR_T;
const $ = id => document.getElementById(id);
const esc = s => String(s == null ? '' : s).replace(/[&<>"']/g, c => ({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'}[c]));
const J = (url, body) => P.fetchJSON(url, body === undefined ? undefined : { method: 'POST', headers: { 'Content-Type': 'application/json' }, body: JSON.stringify(body) });
let DATA = null;
$('arNote').textContent = T.safe_note; $('arWhyTitle').textContent = T.why_title; $('arWhyQ').placeholder = T.why_ph; $('arWhyGo').textContent = T.why_go; $('arLoading').textContent = T.loading;

function hourSel(id, v) { let o = ''; for (let h = 0; h < 24; h++) o += '<option value="' + h + '"' + (h === v ? ' selected' : '') + '>' + String(h).padStart(2, '0') + ':00</option>'; return '<select id="' + id + '">' + o + '</select>'; }
function renderTop() {
  const s = DATA.settings, k = s.kill_switch === 1;
  $('arKill').className = 'p-card ar-kill' + (k ? ' on' : '');
  $('arKill').innerHTML = '<b>' + esc(k ? T.kill_on : T.kill_off) + '</b><div style="margin-top:10px"><button class="p-btn xs ' + (k ? 'primary' : 'danger') + '" id="arKillBtn">' + esc(k ? T.kill_btn_on : T.kill_btn_off) + '</button></div>';
  $('arKillBtn').onclick = async () => {
    if (!k && !confirm(T.kill_confirm)) return;
    const r = await J('/api/automation/settings', { kill_switch: k ? 0 : 1 });
    P.toast(r.message || r.error || '', r.success ? 'success' : 'error'); load();
  };
  $('arQuiet').innerHTML = '<b>' + esc(T.quiet) + '</b><div class="ar-row" style="margin-top:8px"><label><input type="checkbox" id="arQE"' + (s.quiet_enabled ? ' checked' : '') + '> ' + esc(T.quiet_on) + '</label>' + esc(T.from) + ' ' + hourSel('arQS', s.quiet_start) + ' ' + esc(T.to) + ' ' + hourSel('arQN', s.quiet_end) + '</div>'
    + '<div class="ar-field" style="margin-top:10px"><label for="arCap">' + esc(T.cap) + '</label><input type="number" min="0" max="168" id="arCap" value="' + s.freq_cap_hours + '"></div><button class="p-btn xs primary" id="arQSave">' + esc(T.save) + '</button>';
  $('arQSave').onclick = async () => {
    const r = await J('/api/automation/settings', { quiet_enabled: $('arQE').checked ? 1 : 0, quiet_start: +$('arQS').value, quiet_end: +$('arQN').value, freq_cap_hours: +$('arCap').value });
    P.toast(r.message || r.error || '', r.success ? 'success' : 'error'); load();
  };
  const m = DATA.summary;
  $('arSummary').innerHTML = '<b>' + esc(T.last7) + '</b><div class="ar-stats" style="margin-top:8px;font-size:14px">' + esc(T.sent) + ': <b>' + m.sent + '</b> · ' + esc(T.skipped) + ': <b>' + m.skipped + '</b> · ' + esc(T.failed) + ': <b>' + m.failed + '</b> · ' + esc(T.deferred) + ': <b>' + m.deferred + '</b></div><div style="margin-top:10px"><a class="p-btn xs outline" href="/automation/runs">' + esc(T.runlog) + '</a></div>';
}
function renderGrid() {
  $('arGrid').innerHTML = DATA.recipes.map(r => {
    const acts = r.actions.map(a => '<span class="ar-chip">' + esc(T[a] || a) + '</span>').join('');
    const st = r.stats || {};
    const needs = r.needs.length && !r.enabled && !(r.content[r.needs[0]] || '').trim() ? '<div class="ar-stats">' + esc(T.needs_setup) + '</div>' : '';
    return '<div class="p-card ar-card" data-k="' + r.key + '"><div class="ar-row" style="justify-content:space-between"><h3>' + esc(r.name_t) + '</h3><span class="ar-state ' + (r.enabled && !r.paused ? 'on' : '') + '">' + esc(r.enabled ? T.on : T.off) + '</span></div>'
      + '<p>' + esc(r.desc_t) + '</p><div class="ar-chips">' + acts + '</div>' + needs
      + (r.paused ? '<div class="ar-pause">' + esc(T.paused) + ': ' + esc(r.paused_reason || '') + '<div style="margin-top:6px"><button class="p-btn xs primary" data-a="resume">' + esc(T.resume) + '</button></div></div>' : '')
      + '<div class="ar-stats">' + esc(T.sent) + ' ' + (st.sent || 0) + ' · ' + esc(T.skipped) + ' ' + (st.skipped || 0) + ' · ' + esc(T.failed) + ' ' + (st.failed || 0) + '</div>'
      + '<div class="ar-row"><button class="p-btn xs ' + (r.enabled ? 'outline' : 'primary') + '" data-a="toggle">' + esc(r.enabled ? T.turn_off : T.turn_on) + '</button><button class="p-btn xs outline" data-a="edit">' + esc(T.edit) + '</button><button class="p-btn xs outline" data-a="dry">' + esc(T.preview) + '</button></div></div>';
  }).join('') || '<div class="p-card">' + esc(T.empty_recipes) + '</div>';
  $('arGrid').querySelectorAll('[data-a]').forEach(b => b.onclick = () => act(b.closest('.ar-card').dataset.k, b.dataset.a));
}
async function act(key, a) {
  const r = DATA.recipes.find(x => x.key === key);
  if (a === 'toggle') { const res = await J('/api/automation/recipes/' + key + '/toggle', { enabled: r.enabled ? 0 : 1 }); P.toast(res.message || res.error || '', res.success ? 'success' : 'error'); if (!res.success && r.needs.length) return edit(r); load(); }
  else if (a === 'resume') { const res = await J('/api/automation/recipes/' + key + '/resume', {}); P.toast(res.message || res.error || '', res.success ? 'success' : 'error'); load(); }
  else if (a === 'edit') edit(r);
  else if (a === 'dry') dry(r);
}
function field(label, id, val, area) { return '<div class="ar-field"><label for="' + id + '">' + esc(label) + '</label>' + (area ? '<textarea id="' + id + '">' + esc(val) + '</textarea>' : '<input id="' + id + '" value="' + esc(val) + '">') + '</div>'; }
function edit(r) {
  $('arModalTitle').textContent = r.name_t;
  const c = r.content, parts = [['email', ['subject', 'body']], ['task', ['title', 'desc']], ['notify', ['title', 'body']]];
  let h = '';
  ['ar', 'en'].forEach(l => {
    h += '<div data-lang="' + l + '"' + (l === 'en' ? ' style="display:none"' : '') + '>';
    parts.forEach(([p, fs]) => { if (c[p]) fs.forEach(f => { h += field(T[p] + ' - ' + T[f], 'f_' + p + '_' + l + '_' + f, c[p][l][f], f === 'body' || f === 'desc'); }); });
    h += '</div>';
  });
  let urls = '';
  if (r.needs.indexOf('review_url') >= 0) urls += field(T.review_url, 'f_review_url', c.review_url || '');
  if (r.key === 'abandoned_booking') urls += field(T.resume_url, 'f_resume_url', c.resume_url || '');
  const vars = Object.keys(DATA.variables).map(v => '<code>' + esc(v) + '</code>').join(' ');
  $('arModalBody').innerHTML = '<div class="ar-lang"><button class="p-btn xs primary" data-l="ar">' + esc(T.arabic) + '</button><button class="p-btn xs outline" data-l="en">' + esc(T.english) + '</button></div>' + h + urls
    + '<p class="ar-stats">' + esc(T.vars) + ' ' + vars + '</p><div class="ar-row"><button class="p-btn primary xs" id="arSave">' + esc(T.save) + '</button><button class="p-btn outline xs" onclick="P.closeModal(\'arModal\')">' + esc(T.cancel) + '</button></div>';
  $('arModalBody').querySelectorAll('[data-l]').forEach(b => b.onclick = () => {
    $('arModalBody').querySelectorAll('[data-lang]').forEach(d => d.style.display = d.dataset.lang === b.dataset.l ? '' : 'none');
    $('arModalBody').querySelectorAll('[data-l]').forEach(x => x.className = 'p-btn xs ' + (x === b ? 'primary' : 'outline'));
  });
  $('arSave').onclick = async () => {
    const body = {};
    parts.forEach(([p, fs]) => { if (!c[p]) return; body[p] = { ar: {}, en: {} }; ['ar', 'en'].forEach(l => fs.forEach(f => { body[p][l][f] = $('f_' + p + '_' + l + '_' + f).value; })); });
    if ($('f_review_url')) body.review_url = $('f_review_url').value;
    if ($('f_resume_url')) body.resume_url = $('f_resume_url').value;
    const res = await J('/api/automation/recipes/' + r.key + '/content', body);
    P.toast(res.message || res.error || '', res.success ? 'success' : 'error');
    if (res.success) { P.closeModal('arModal'); load(); }
  };
  P.openModal('arModal');
}
async function dry(r) {
  $('arModalTitle').textContent = T.preview + ': ' + r.name_t;
  $('arModalBody').innerHTML = '<div class="p-cell-muted">' + esc(T.loading) + '</div>'; P.openModal('arModal');
  const res = await P.fetchJSON('/api/automation/recipes/' + r.key + '/dry-run');
  if (!res.success) { $('arModalBody').innerHTML = esc(res.error || ''); return; }
  const d = res.data;
  const rows = d.items.map(i => '<div class="ar-why-item"><b>' + esc(i.contact_name || i.contact_email || '-') + ' <span class="ar-chip">' + esc(T[i.action] || i.action) + '</span> <span class="ar-chip">' + esc(T[i.outcome]) + '</span></b>' + esc(i.reason_text || '') + (i.detail ? ' (' + esc(i.detail) + ')' : '') + '</div>').join('');
  $('arModalBody').innerHTML = '<p class="ar-stats">' + esc(T.dry_note) + '</p>' + (d.blocked_text ? '<div class="ar-pause">' + esc(d.blocked_text) + '</div>' : '') + '<div class="ar-dry ar-why-res">' + (rows || '<div class="p-cell-muted">' + esc(T.dry_empty) + '</div>') + '</div>';
}
$('arWhyGo').onclick = async () => {
  const q = $('arWhyQ').value.trim(); if (!q) return;
  const res = await P.fetchJSON('/api/automation/why?q=' + encodeURIComponent(q));
  if (!res.success) { $('arWhyRes').innerHTML = '<div class="ar-why-item">' + esc(res.error || '') + '</div>'; return; }
  const d = res.data;
  let h = '<div class="ar-why-item"><b>' + esc(d.contact.name || d.contact.email) + ' ' + esc(d.contact.email || '') + '</b>' + (d.general.length ? esc(T.why_general) + ': ' + d.general.map(g => esc(g.text)).join(' · ') : esc(T.why_none)) + '</div>';
  d.recipes.forEach(r => { h += '<div class="ar-why-item"><b>' + esc(r.name_t) + '</b>' + esc(r.reason_text) + (r.last_runs.length ? '<div class="ar-stats">' + r.last_runs.map(x => esc(x.created_at) + ' - ' + esc(T[x.action] || x.action) + ': ' + esc(x.result) + (x.reason_text ? ' (' + esc(x.reason_text) + ')' : '')).join('<br>') + '</div>' : '') + '</div>'; });
  $('arWhyRes').innerHTML = h;
};
async function load() { const res = await P.fetchJSON('/api/automation/recipes'); if (!res.success) { $('arGrid').innerHTML = '<div class="p-card">' + esc(res.error || '') + '</div>'; return; } DATA = res.data; renderTop(); renderGrid(); }
load();
JS;
        $this->renderPage('automation', $this->L('وصفات الأتمتة الجاهزة', 'Ready-made automations'), $this->L('شغّلها بضغطة وعدّل النص براحتك', 'Switch them on in one click and edit the text any time'), $body, 'window.AR_T = ' . $T . ";\n(function(){\n" . $script . "\n})();");
        return [];
    }

    public function runsPage(array $params = []): array
    {
        $T = $this->i18n([
            'loading' => ['بنحمّل...', 'Loading...'], 'time' => ['الوقت', 'Time'], 'recipe' => ['الأتمتة', 'Automation'], 'trigger' => ['الحدث', 'Trigger'],
            'contact' => ['العميل', 'Contact'], 'action' => ['الإجراء', 'Action'], 'result' => ['النتيجة', 'Result'], 'why' => ['التفسير', 'Explanation'],
            'all' => ['الكل', 'All'], 'search' => ['ابحث باسم أو إيميل العميل', 'Search by contact name or email'], 'sent' => ['اتبعت', 'Sent'],
            'skipped' => ['اتخطى', 'Skipped'], 'failed' => ['فشل', 'Failed'], 'deferred' => ['مأجّل', 'Postponed'], 'email' => ['إيميل', 'Email'],
            'task' => ['مهمة CRM', 'CRM task'], 'tag' => ['وسم', 'Tag'], 'notify' => ['إشعار', 'Notice'], 'prev' => ['السابق', 'Previous'], 'next' => ['التالي', 'Next'],
            'empty' => ['لسه مفيش تشغيل. أول ما تشغّل وصفة وتحصل أحداث، هتلاقي كل حاجة هنا لمدة 90 يوم.', 'No runs yet. Once you switch a recipe on and events happen, everything appears here for 90 days.'],
            'retention' => ['السجل بيتحفظ 90 يوم.', 'The log is kept for 90 days.'], 'total' => ['إجمالي', 'Total'],
        ]);
        $recipes = [];
        foreach (AutomationRecipeCatalog::all() as $k => $d) {
            $recipes[$k] = AutomationRecipeCatalog::label($d['name']);
        }
        $rj = json_encode($recipes, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP);
        $body = $this->nav('runs') . <<<'HTML'
<style>
.rn-f{display:flex;gap:8px;flex-wrap:wrap;margin-bottom:14px}
.rn-f select,.rn-f input{font:inherit;padding:8px 10px;border-radius:8px;border:1px solid var(--panel-border);background:var(--panel-card-bg);color:var(--panel-text)}
.rn-b{font-size:11.5px;padding:2px 9px;border-radius:99px;font-weight:700}
.rn-b.sent{background:rgba(22,163,74,.15);color:var(--panel-success)}.rn-b.failed{background:rgba(220,38,38,.12);color:var(--panel-danger)}
.rn-b.skipped{background:rgba(127,127,127,.15)}.rn-b.deferred{background:rgba(217,119,6,.15);color:var(--panel-warning)}
</style>
<p id="rnNote" style="color:var(--panel-text-muted);font-size:13px;margin:0 0 12px"></p>
<div class="rn-f"><select id="rnRecipe"></select><select id="rnResult"></select><input id="rnQ" type="search" style="min-width:240px"></div>
<div class="p-card" style="padding:0"><div class="p-table-scroll"><table class="p-table"><thead><tr id="rnHead"></tr></thead><tbody id="rnBody"></tbody></table></div><div id="rnEmpty" class="p-cell-muted" style="padding:20px;display:none"></div></div>
<div style="display:flex;gap:8px;align-items:center;margin-top:12px"><button class="p-btn xs outline" id="rnPrev"></button><span id="rnPage" class="p-cell-muted"></span><button class="p-btn xs outline" id="rnNext"></button></div>
HTML;
        $script = <<<'JS'
const T = window.RN_T, R = window.RN_R;
const $ = id => document.getElementById(id);
const esc = s => String(s == null ? '' : s).replace(/[&<>"']/g, c => ({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'}[c]));
let page = 1, last = null, timer = null;
$('rnNote').textContent = T.retention;
$('rnRecipe').innerHTML = '<option value="">' + esc(T.all) + '</option>' + Object.keys(R).map(k => '<option value="' + k + '">' + esc(R[k]) + '</option>').join('');
$('rnResult').innerHTML = '<option value="">' + esc(T.all) + '</option>' + ['sent', 'skipped', 'failed', 'deferred'].map(k => '<option value="' + k + '">' + esc(T[k]) + '</option>').join('');
$('rnQ').placeholder = T.search; $('rnPrev').textContent = T.prev; $('rnNext').textContent = T.next;
$('rnHead').innerHTML = ['time', 'recipe', 'trigger', 'contact', 'action', 'result', 'why'].map(k => '<th>' + esc(T[k]) + '</th>').join('');
async function load() {
  $('rnBody').innerHTML = '<tr><td colspan="7" class="p-cell-muted">' + esc(T.loading) + '</td></tr>';
  const qs = new URLSearchParams({ page: page, recipe: $('rnRecipe').value, result: $('rnResult').value, q: $('rnQ').value.trim() });
  const res = await P.fetchJSON('/api/automation/runs?' + qs.toString());
  if (!res.success) { $('rnBody').innerHTML = '<tr><td colspan="7">' + esc(res.error || '') + '</td></tr>'; return; }
  const d = res.data; last = d;
  $('rnEmpty').style.display = d.items.length ? 'none' : ''; $('rnEmpty').textContent = T.empty;
  $('rnBody').innerHTML = d.items.map(r => '<tr><td>' + esc(r.created_at) + '</td><td>' + esc(r.recipe_name) + '</td><td><code>' + esc(r.trigger_event) + '</code></td><td>' + esc(r.contact_name || '') + '<div class="p-cell-muted">' + esc(r.contact_email || '') + '</div></td><td>' + esc(T[r.action] || r.action) + '</td><td><span class="rn-b ' + esc(r.result) + '">' + esc(T[r.result] || r.result) + '</span></td><td>' + esc(r.reason_text || '') + (r.detail ? '<div class="p-cell-muted">' + esc(r.detail) + '</div>' : '') + '</td></tr>').join('');
  const pages = Math.max(1, Math.ceil(d.total / d.per_page));
  $('rnPage').textContent = T.total + ' ' + d.total + ' · ' + d.page + '/' + pages;
  $('rnPrev').disabled = d.page <= 1; $('rnNext').disabled = d.page >= pages;
}
['rnRecipe', 'rnResult'].forEach(i => $(i).onchange = () => { page = 1; load(); });
$('rnQ').oninput = () => { clearTimeout(timer); timer = setTimeout(() => { page = 1; load(); }, 350); };
$('rnPrev').onclick = () => { page = Math.max(1, page - 1); load(); };
$('rnNext').onclick = () => { page++; load(); };
load();
JS;
        $this->renderPage('automation', $this->L('سجل التشغيل', 'Run log'), $this->L('كل مرة اشتغلت فيها أتمتة وإيه اللي حصل', 'Every time an automation ran and what happened'), $body, 'window.RN_T = ' . $T . ';window.RN_R = ' . $rj . ";\n(function(){\n" . $script . "\n})();");
        return [];
    }

    private function renderPage(string $tab, string $title, string $subtitle, string $body, string $script): void
    {
        header('Content-Type: text/html; charset=utf-8');
        echo $this->renderPanelPage($tab, $title, $subtitle, $body, $script);
        exit;
    }
}
