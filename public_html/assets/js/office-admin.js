/* Tourfecto - المكتب (/admin/office): أرضية الموظفين، لوحة المهام، اجتماع الصباح، الأداء الأسبوعي، وتفاصيل كل موظف */
(() => {
    'use strict';
    const esc = s => String(s ?? '').replace(/[&<>"']/g, c => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));
    let P, root, csrf = '', S = null, tab = 'dash', scene = null, sceneMode = '', lowQ = false, deptF = '', meetKeys = [], chatKey = null, filt = { employee: '', status: 'open', priority: '', q: '' }, openEmp = null;
    const PRIO = { 1: ['عاجل', 'p1'], 2: ['عادي', 'p2'], 3: ['يستنى', 'p3'] };
    const RISK = { safe: 'آمن', outbound: 'بيبعت رسايل', cost: 'بتكلفة AI' };
    let runningOffice = false, lastRun = null;

    const api = async (url, body) => {
        const r = await P.fetchJSON(url, body ? { method: 'POST', headers: { 'Content-Type': 'application/json' }, body: JSON.stringify({ ...body, csrf_token: csrf }) } : undefined);
        if (!r?.success) throw new Error(r?.error || r?.message || 'حصلت مشكلة');
        if (r.data?.csrf_token) csrf = r.data.csrf_token;
        return r.data;
    };
    const toast = (m, bad) => {
        const el = root.querySelector('#ofMsg'); if (!el) return;
        el.textContent = m; el.className = 'of-msg' + (bad ? ' bad' : ''); el.hidden = !m;
        clearTimeout(toast.t); if (m) toast.t = setTimeout(() => { el.hidden = true; }, 5000);
    };
    const act = async (fn, ok) => { try { const r = await fn(); if (ok) toast(typeof ok === 'function' ? ok(r) : ok); return r; } catch (e) { toast(e.message, true); return null; } };
    const when = s => { if (!s) return '—'; const d = new Date(String(s).replace(' ', 'T')); return isNaN(d) ? s : d.toLocaleString('ar-EG', { dateStyle: 'medium', timeStyle: 'short' }); };
    const pill = (t, c) => `<span class="of-pill ${c || ''}">${esc(t)}</span>`;

    async function load() {
        const d = await act(() => api('/api/admin/office'));
        if (!d) return;
        S = d;
        render();
    }

    function render() {
        if (!S.available) {
            root.innerHTML = `<div id="ofMsg" class="of-msg" hidden></div><div class="of-notice"><b>تحديث قاعدة البيانات الخاص بالمكتب لسه ماتطبقش.</b><p>الملف: <code>database/migrations/2026_11_23_000001_admin_office.sql</code> (أو <code>database/manual_ALL_pending_2026_11_23.sql</code> فيه كل المعلّق). الصقه في phpMyAdmin ← SQL ← Go بعد ما تاخد Export. لحد وقتها المكتب ساكت ومفيش حاجة تانية في المنصة اتأثرت.</p></div>`;
            return;
        }
        if (scene) { scene.dispose(); scene = null; }
        const tabs = [['dash', 'الداشبورد'], ['plan', 'خطة الشركة'], ['office', 'المكتب'], ['floor', 'الموظفين'], ['tasks', 'المهام'], ['morning', 'اجتماع'], ['managers', 'اجتماع مديري الأقسام'], ['eng', 'الهندسة والجودة'], ['growth', 'النمو'], ['agents', 'الوكلاء (AI)'], ['scores', 'الأداء']];
        root.innerHTML = `<div id="ofMsg" class="of-msg" hidden></div>
<nav class="of-tabs" role="tablist">${tabs.map(([k, v]) => `<button role="tab" class="of-tab${tab === k ? ' on' : ''}" data-tab="${k}">${v}</button>`).join('')}
<button type="button" class="of-btn of-run-main" data-run ${runningOffice ? 'disabled aria-busy="true"' : ''} title="يراجع مهام الموظفين دلوقتي من غير تشغيل الوكلاء المدفوعين">${runningOffice ? '⏳ جاري مراجعة الموظفين…' : '▶ تشغيل فحص الموظفين'}</button></nav>
<div id="ofRunResult" class="of-run-result" role="status" aria-live="polite">${lastRun ? officeRunMarkup(lastRun) : ''}</div>
<div id="ofBody"></div><div id="ofModal" class="of-modal" hidden></div>`;
        if (tab === 'dash') dash();
        else if (tab === 'office') office();
        else if (tab === 'eng') eng();
        else if (tab === 'growth') growth();
        else if (tab === 'agents') agents();
        else if (tab === 'plan') plan();
        else if (tab === 'floor') floor();
        else if (tab === 'tasks') tasks();
        else if (tab === 'morning') morning();
        else if (tab === 'managers') managersMeeting();
        else scores();
    }

    function officeRunMarkup(data) {
        if (!data) return '';
        const sum = data.summary || {}, count = Number(sum.created || 0);
        const issues = Array.isArray(sum.issues) ? sum.issues : [];
        return `<div class="of-run-status"><div><b>${count ? '✅ فحص المكتب اكتمل' : '✅ الفحص اكتمل، مفيش مهام جديدة'}</b><div class="of-run-stats">
<span>👥 اتراجع: ${Number(sum.checked || 0)}</span><span>📝 جديد: ${count}</span><span>🔁 مكرر: ${Number(sum.duplicates || 0)}</span><span>📅 تجاوز الحصة: ${Number(sum.over_quota || 0)}</span>
${issues.length ? `<span class="of-run-errors">⚠️ مشاكل عند: ${esc(issues.join('، '))}</span>` : ''}</div>
<small class="of-muted">الفحص اليدوي بيراجع المهام فقط، ومش بيشغّل الوكلاء أو يرسل رسائل من غير موافقتك.</small></div>
<button type="button" class="of-btn ghost" data-run-dismiss aria-label="إغلاق نتيجة الفحص">×</button></div>`;
    }

    // ---------------------------------------------------------------- الداشبورد
    const bar = (v, max, cls) => `<span class="of-bar"><i class="${cls || ''}" style="width:${max ? Math.min(100, Math.round(v / max * 100)) : 0}%"></i></span>`;
    function spark(vals, w, h, key) {
        const max = Math.max(1, ...vals.map(v => v[key] ?? v)), n = vals.length;
        const pts = vals.map((v, i) => `${(i / (n - 1)) * w},${h - ((v[key] ?? v) / max) * (h - 4) - 2}`).join(' ');
        return `<svg viewBox="0 0 ${w} ${h}" class="of-spark" preserveAspectRatio="none"><polyline points="${pts}" fill="none" stroke="currentColor" stroke-width="2"/></svg>`;
    }
    function dash() {
        const body = root.querySelector('#ofBody'), t = S.tiles, c = S.cost, f = S.floor;
        const depts = Object.entries(S.depts).filter(([k]) => f.some(e => e.dept === k));
        const list = f.filter(e => !deptF || e.dept === deptF);
        const maxOpen = Math.max(1, ...list.map(e => e.load.open));
        const trend = Object.entries(S.trend).map(([d, v]) => ({ d, ...v }));
        const mx = Math.max(1, ...trend.map(x => x.done));
        const dec = S.morning.decisions;
        body.innerHTML = `
${S.alerts.length ? `<div class="of-alerts">${S.alerts.map(a => a.go ? `<button type="button" class="of-al go ${a.level}" data-go="${esc(a.go)}">${esc(a.text)}</button>` : `<span class="of-al ${a.level}">${esc(a.text)}</span>`).join('')}</div>` : ''}
<div class="of-tiles">
 <button type="button" class="of-tile go" data-go="tasks|open"><b>${t.open}</b><span>مهام مفتوحة</span></button><button type="button" class="of-tile go ok" data-go="tasks|done_today"><b>${t.done_today}</b><span>اتقفلت النهارده</span></button>
 <button type="button" class="of-tile go warn" data-go="tasks|waiting_approval"><b>${t.waiting}</b><span>مستنية قرارك</span></button><button type="button" class="of-tile go ${t.overdue ? 'bad' : ''}" data-go="tasks|overdue"><b>${t.overdue}</b><span>متأخرة</span></button>
 <button type="button" class="of-tile go" data-go="agents"><b>$${c.ai_today.toFixed(2)}</b><span>ذكاء المكتب النهارده (سقف $${c.ai_daily_cap.toFixed(2)})</span></button></div>
<div class="of-cost"><b>تكلفة المكتب</b> · الذكاء الاصطناعي: النهارده $${c.ai_today.toFixed(2)} · الشهر $${c.ai_month.toFixed(2)} من $${c.ai_month_budget.toFixed(2)} · إيميلات النهارده: ${c.emails_sent_today ?? '—'}${c.emails_day_budget ? ' من ' + c.emails_day_budget : ''} · مدفوعات تانية: ${c.other_paid_calls}
 <button class="of-btn ${c.ai_enabled ? 'bad' : ''}" data-ai="${c.ai_enabled ? 0 : 1}">${c.ai_enabled ? 'اقفل الذكاء الاصطناعي' : 'فعّل الذكاء الاصطناعي (مقفول حاليًا)'}</button></div>
<div class="of-dgrid">
 <section class="of-panel"><h3><button type="button" class="of-link" data-go="tasks|waiting_approval">قرارات للمالك (${S.morning.decisions_total})</button></h3>${dec.length ? dec.map(d => `<div class="of-dec"><span class="of-av sm">${esc(d.avatar)}</span><div><b>${esc(d.title)}</b><div class="of-muted">${esc(d.employee)}</div></div><button class="of-btn" data-goto="${d.id}">افتح</button></div>`).join('') : '<p class="of-empty">مفيش قرارات.</p>'}</section>
 <section class="of-panel"><h3>اتجاه المهام المقفولة (14 يوم)</h3><div class="of-trend">${trend.map(x => `<i title="${esc(x.d)}: ${x.done}" style="height:${Math.round(x.done / mx * 100)}%"></i>`).join('')}</div><div class="of-muted">اتقفل ${trend.reduce((a, x) => a + x.done, 0)} · طلع ${trend.reduce((a, x) => a + x.created, 0)}</div></section>
 <section class="of-panel"><h3>لوحة الشرف الأسبوعية</h3>${S.leaderboard.length ? S.leaderboard.map((l, i) => `<div class="of-lb"><span>${i + 1}</span><span class="of-av sm">${esc(l.avatar)}</span><b>${esc(l.name)}</b><span class="of-muted">${esc(l.title)}</span><em>${l.score}%</em></div>`).join('') : '<p class="of-empty">لسه من غير درجات.</p>'}</section>
 <section class="of-panel"><h3>بطاقة جودة الخدمات</h3>${S.qa.map(q => `<div class="of-qa"><span>${esc(q.label)}</span>${bar(q.score ?? 0, 100, q.score !== null && q.score < q.target ? 'bad' : 'ok')}<b>${q.score ?? '—'}</b></div>`).join('')}</section>
</div>
<section class="of-panel wide"><h3>أهداف الشهر <button class="of-btn" data-brief>🗂️ ملخص الصباح من هالة</button></h3><div id="ofBriefOut"></div>${(S.goals || []).map(g => `<div class="of-fun"><span>${esc(g.label)}</span>${bar(g.actual, g.target || 1, g.pct >= 100 ? 'ok' : '')}<b>${g.actual}</b><em>من ${g.target} (${g.pct ?? 0}%)</em></div>`).join('') || '<span class="of-muted">حط أهداف الشهر من تبويب الوكلاء.</span>'}</section>
<section class="of-panel wide"><h3>حمل الموظفين <select data-dept class="of-sel"><option value="">كل الأقسام</option>${depts.map(([k, v]) => `<option value="${k}"${deptF === k ? ' selected' : ''}>${esc(v)}</option>`).join('')}</select></h3>
${list.map(e => `<div class="of-load" data-emp="${esc(e.key)}"><span class="of-av sm">${esc(e.avatar)}</span><b>${esc(e.name)}</b><span class="of-muted">${esc(e.dept_label)}</span>${bar(e.load.open, maxOpen, e.load.waiting ? 'warn' : '')}<em>${e.load.open}</em></div>`).join('')}</section>
<section class="of-panel wide"><h3>مراجعة الموارد البشرية (توازن الحمل)</h3>${S.hr.filter(h => h.state !== 'ok').map(h => `<span class="of-pill ${h.state === 'overloaded' ? 'bad' : 'warn'}">${esc(h.name)}: ${h.state === 'overloaded' ? 'مضغوط' : h.state === 'stuck' ? 'واقف' : 'فاضي'} (${h.open})</span> `).join('') || '<span class="of-muted">الحمل متوازن.</span>'}</section>`;
    }

    // ---------------------------------------------------------------- المكتب (3D / 2D)
    async function ensureScene() {
        if (window.OfficeScene) return;
        await new Promise((res, rej) => { const el = document.createElement('script'); el.src = '/assets/js/office-scene.js?v=20261127b'; el.onload = res; el.onerror = rej; document.head.appendChild(el); });
    }
    async function office() {
        const body = root.querySelector('#ofBody');
        body.innerHTML = `<div class="of-bar2"><button class="of-btn" data-scene-mode="3d">3D</button><button class="of-btn" data-scene-mode="2d">مخطط 2D</button><button class="of-btn" data-quality>جودة: ${lowQ ? 'خفيفة' : 'عالية'}</button><button class="of-btn primary" data-meet-open>📣 نادي اجتماع</button><span class="of-muted" id="ofSceneInfo"></span></div>
<div class="of-stage"><div id="ofScene" class="of-scene" aria-label="مشهد المكتب"></div><aside id="ofSide" class="of-side" hidden></aside></div>
<div id="ofMeet" class="of-meetbox" hidden></div>
<p class="of-muted">اسحب للتدوير، عجلة الماوس أو القرص بإصبعين للتكبير، واضغط على أي موظف. الدايرة الملونة: أخضر شغّال · برتقالي مستني قرارك · رمادي فاضي أو خارج الساعات · أحمر موقوف. الرقم الأحمر = مهامه المفتوحة.</p>`;
        const host = root.querySelector('#ofScene');
        try {
            await ensureScene();
            scene = await window.OfficeScene.mount(host, S, k => openSide(k), { mode: sceneMode || undefined, low: lowQ });
            root.querySelector('#ofSceneInfo').textContent = scene.mode === '3d' ? 'عرض ثلاثي الأبعاد' : 'مخطط 2D (WebGL مش متاح أو الجهاز خفيف)';
            if (meetKeys.length) scene.setMeeting(meetKeys);
        } catch (e) { host.innerHTML = '<p class="of-empty">تعذر تحميل المشهد. استخدم تبويب "الموظفين".</p>'; }
    }
    async function openSide(key) {
        // Switching employees must end the old session, never carry the microphone over.
        voice.hands = false;
        stopListening();
        chatKey = key;
        const e = S.floor.find(x => x.key === key), side = root.querySelector('#ofSide'); if (!e || !side) return;
        const sc = S.scores[key] || {};
        side.hidden = false;
        side.innerHTML = `<button class="of-x" data-side-close aria-label="إغلاق">×</button><h3><span class="of-av">${esc(e.avatar)}</span> ${esc(e.name)}</h3><div class="of-muted">${esc(e.title)} · ${esc(e.dept_label)}</div>
<p class="of-resp">${esc(e.responsibilities).replace(/\n/g, '<br>')}</p>
<div class="of-kpis"><div><b>${e.open}</b><span>مفتوحة</span></div><div><b>${e.today_done}</b><span>اتقفل</span></div><div><b>${sc.score == null ? '—' : sc.score + '%'}</b><span>درجة</span></div></div>
<button class="of-btn ghost" data-emp-detail="${esc(key)}">إعدادات الموظف</button><h4>مهام اليوم</h4><div id="ofSideTasks">…</div>
<h4>اتكلم معاه</h4><div class="of-chat-mode"><button type="button" class="of-btn ${S.cost && S.cost.chat_enabled ? "primary" : ""}" data-chat-ai-toggle="${S.cost && S.cost.chat_enabled ? 0 : 1}">${S.cost && S.cost.chat_enabled ? "✨ المحادثة الذكية شغالة" : "✨ فعّل محادثة ذكية"}</button><span class="of-muted">محادثة طبيعية بسياق الأسئلة السابقة، مع سقف تكلفة المكتب. تشغيل الشات مش بيشغّل تنفيذ المهام تلقائيًا.</span></div><div id="ofChat" class="of-chat"></div>
<div class="of-voice"><button type="button" class="of-btn of-mic-btn" data-mic aria-pressed="false" title="اضغط وتكلم مع الموظف">🎤 اتكلم مع الموظف</button><label class="of-voice-label">صوت الموظف <select class="of-sel" data-employee-voice></select></label><button type="button" class="of-btn" data-voice-preview>🔊 جرّب صوت الموظف</button><label class="of-chk"><input type="checkbox" data-hands${voice.hands ? ' checked' : ''}> محادثة مفتوحة</label><label class="of-chk"><input type="checkbox" data-textonly${voice.textOnly ? ' checked' : ''}> نص فقط</label><span id="ofVState" class="of-muted" role="status">اضغط الميكروفون للتحدث</span></div><p class="of-muted">${SR ? 'الصوت بيتعالج في متصفحك (مفيش تسجيل بيتخزّن عندنا). تنبيه: متصفح Chrome ممكن يبعت الصوت لخدمة جوجل للتعرّف عليه.' : 'متصفحك مابيدعمش التعرّف على الصوت: اكتب رسالتك.'}</p>
<form data-chat="${esc(key)}" class="of-chatform"><textarea name="message" rows="2" maxlength="3000" placeholder="اتكلم معاه بحرية... اسأله، ناقشه، أو اطلب منه يشرحلك أي حاجة"></textarea><button class="of-btn primary">ابعت</button></form>`;
        populateVoicePicker(key);
        const [tk, ch] = await Promise.all([act(() => api('/api/admin/office/tasks?status=open&employee=' + encodeURIComponent(key))), act(() => api('/api/admin/office/chat/' + encodeURIComponent(key)))]);
        if (chatKey !== key) return;
        const tb = side.querySelector('#ofSideTasks'); if (tb) tb.innerHTML = tk && tk.tasks.length ? tk.tasks.slice(0, 6).map(t => `<div class="of-hist">${pill(t.status_label, 'st')} <span>#${t.id} ${esc(t.title)}</span></div>`).join('') : '<p class="of-empty">مفيش مهام.</p>';
        const cb = side.querySelector('#ofChat'); if (cb && ch) { cb.innerHTML = ch.messages.map(m => `<div class="of-msgb ${m.role}"><div${m.role === 'employee' ? ' data-reply-body' : ''}>${esc(m.body).replace(/\n/g, '<br>')}</div>${m.role === 'employee' ? '<button type="button" class="of-replay-btn" data-replay-reply>🔊 اسمع الرد</button>' : ''}</div>`).join(''); cb.scrollTop = cb.scrollHeight; }
    }
    function meetBox() {
        const box = root.querySelector('#ofMeet'); if (!box) return;
        if (!box.hidden) { box.hidden = true; return; }
        box.hidden = false; box.innerHTML = '<p>جاري تجهيز جدول الأعمال…</p>';
        act(() => api('/api/admin/office/agenda')).then(d => {
            if (!d) return;
            const a = d.agenda;
            if (!box.isConnected || box.hidden) return;
            box.innerHTML = `<h3>اجتماع</h3><p class="of-muted">اختار لحد 6 موظفين في الاجتماع. لو ماحددتش حد، هيحضر فريق صغير تلقائيًا بدل استدعاء الـ36 موظف.</p><form data-meeting><label>العنوان<input name="title" value="اجتماع الصباح" maxlength="200"></label>
<fieldset><legend>الحضور (فاضي = الكل)</legend>${S.floor.filter(e => e.enabled).map(e => `<label class="of-chk"><input type="checkbox" name="att" value="${esc(e.key)}"> ${esc(e.avatar + ' ' + e.name)}</label>`).join('')}</fieldset>
<div class="of-agenda"><b>جدول الأعمال:</b> ${esc(a.summary)}<ul>${a.decisions.map(x => `<li>قرار: #${x.id} ${esc(x.title)} (${esc(x.employee)})</li>`).join('')}${Object.entries(a.by_dept).map(([k, v]) => `<li><b>${esc(k)}:</b> ${v.map(x => esc(x.employee + ': ' + x.title)).join(' · ')}</li>`).join('')}${a.shipped.map(x => `<li>اتشحن: ${esc(x.title)} [${esc(x.status)}]</li>`).join('')}</ul></div>
<label>سؤالك للمجموعة<input name="question" maxlength="600" placeholder="مثلًا: كل واحد يقولي بيشتغل على إيه؟"></label><div class="of-meeting-voicebar"><button type="button" class="of-btn of-mic-btn" data-meeting-mic="team" aria-pressed="false">🎤 اتكلم مع المجموعة</button><span class="of-muted">الكلام هيتكتب في السؤال فوق قبل بدء الاجتماع</span></div>
<label>بنود الشغل (سطر لكل بند، وممكن "seo: نص" لتحديد الموظف)<textarea name="items" rows="3"></textarea></label>
<button class="of-btn primary" data-meeting-submit>ابدأ الاجتماع واحفظ المحضر</button></form><div id="ofMinutes" role="status" aria-live="polite"></div>`;
        });
    }
    // ---------------------------------------------------------------- الهندسة والجودة
    async function eng() {
        const body = root.querySelector('#ofBody');
        body.innerHTML = '<p>جاري التحميل…</p>';
        const d = await act(() => api('/api/admin/office/dev?status=open'));
        if (!d) return;
        const opts = st => Object.entries(d.statuses).map(([k, v]) => `<option value="${k}"${k === st ? ' selected' : ''}>${esc(v)}</option>`).join('');
        body.innerHTML = `<section class="of-panel wide"><h3>بطاقة جودة الخدمات <button class="of-btn" data-qa-run>شغّل جولة التحقق الآن</button></h3><div class="of-qgrid">${S.qa.map(q => `<div class="of-qcard"><b>${esc(q.label)}</b><div class="of-big ${q.score !== null && q.score < q.target ? 'bad' : 'ok'}">${q.score ?? '—'}</div><div class="of-muted">الهدف ${q.target}${q.previous !== null ? ' · السابقة ' + q.previous : ''}</div>${q.trend.length > 1 ? spark(q.trend.map(v => v ?? 0), 100, 28, 'x') : ''}</div>`).join('')}</div></section>
<section class="of-panel wide"><h3>طابور تذاكر التطوير (${d.tickets.length})</h3><p class="of-muted">بيتملي من الأخطاء المتكررة وفحوصات الصحة والمهام الفاشلة وتذاكر الدعم وأسئلة المساعدة وفجوات خارطة الطريق وهبوط جودة الخدمات. الـ coding agent بيقراه من <code>storage/office/dev_queue.json</code> (docs/ops/OFFICE_DEV_LOOP_AR.md).</p>
${d.tickets.map(t => `<article class="of-task"><header><div class="of-tt"><h4>#${t.id} ${esc(t.title)}</h4><div class="of-muted">${esc(t.service || '')} · ${esc(t.source)} · ${esc(t.owner_employee || 'غير مسند')}${t.commit_ref ? ' · ' + esc(t.commit_ref) : ''}</div></div>${pill(t.severity, t.severity === 'high' || t.severity === 'critical' ? 'p1' : 'p2')}<select data-dev-status="${t.id}" class="of-sel">${opts(t.status)}</select></header><p class="of-why">${esc(t.suggested_fix || '')}</p></article>`).join('') || '<p class="of-empty">مفيش تذاكر مفتوحة. 🎉</p>'}</section>`;
    }
    // ---------------------------------------------------------------- النمو
    async function growth() {
        const body = root.querySelector('#ofBody'), f = S.funnel;
        const ex = await act(() => api('/api/admin/office/experiments'));
        const st = [['leads', 'شركات', f.leads], ['contacted', 'تواصل', f.contacted], ['replied', 'ردود', f.replied], ['trials', 'تجارب', f.trials], ['paid', 'مدفوع', f.paid]];
        const mx = Math.max(1, f.leads);
        body.innerHTML = `<section class="of-panel wide"><h3>قمع النمو (آخر 7 أيام)</h3>${st.map(([k, l, v]) => `<div class="of-fun"><span>${l}</span>${bar(v, mx, '')}<b>${v}</b><em>${f.rates[k] ? f.rates[k].rate + '% (المعيار ' + f.rates[k].benchmark + '%)' : ''}</em></div>`).join('')}
${f.weakest ? `<p class="of-sum">أضعف مرحلة: <b>${esc(f.weakest.label)}</b>. ${esc(f.weakest.advice)}</p>` : '<p class="of-muted">مفيش بيانات كفاية لتحديد أضعف مرحلة.</p>'}</section>
<section class="of-panel wide"><h3>تجارب النمو (A/B)</h3>${ex && ex.experiments.length ? ex.experiments.map(e => `<div class="of-hist"><b>${esc(e.name)}</b> <span class="of-muted">A: ${e.a_wins}/${e.a_sent} · B: ${e.b_wins}/${e.b_sent}</span> ${pill(e.status, e.status === 'done' ? 'r-safe' : 'st')} <span>${esc(e.evaluation.message)}</span></div>`).join('') : '<p class="of-empty">لسه مفيش تجارب.</p>'}
<form data-exp class="of-form"><div class="of-row"><label>اسم التجربة<input name="name" maxlength="200" required></label><label>النسخة A<input name="a" maxlength="255"></label><label>النسخة B<input name="b" maxlength="255"></label></div><label>الفرضية<input name="hypothesis" maxlength="1000"></label><button class="of-btn">سجّل تجربة</button></form></section>`;
    }

    // ---------------------------------------------------------------- الصوت (المستوى 1: المتصفح فقط، مجاني، من غير رفع صوت لسيرفرنا)
    const SR = window.SpeechRecognition || window.webkitSpeechRecognition;
    const voice = { rec: null, on: false, hands: false, textOnly: (() => { try { return localStorage.getItem('of_text_only') === '1'; } catch (e) { return false; } })(), speaking: false, state: 'idle' };
    const hashN = k => { let h = 0; for (const c of String(k)) h = (h * 31 + c.charCodeAt(0)) >>> 0; return h; };
    const voiceKey = key => 'of_emp_voice_' + String(key);
    function savedVoice(key) { try { return localStorage.getItem(voiceKey(key)) || ''; } catch (_) { return ''; } }
    function arabicVoices() {
        return (window.speechSynthesis?.getVoices() || []).filter(v => /^ar(?:[-_]|$)/i.test(v.lang));
    }
    function populateVoicePicker(key) {
        const el = root.querySelector('#ofSide [data-employee-voice]');
        if (!el || key !== chatKey) return;
        const voices = arabicVoices(), saved = savedVoice(key);
        el.innerHTML = '<option value="">صوت تلقائي</option>' +
            voices.map(v => `<option value="${esc(v.voiceURI)}"${saved === v.voiceURI ? ' selected' : ''}>${esc(v.name + ' (' + v.lang + ')')}</option>`).join('');
        if (!voices.length) el.innerHTML += '<option disabled>مفيش أصوات عربية متاحة على الجهاز</option>';
    }
    function pickVoice(key) {
        const pool = arabicVoices(), preferred = savedVoice(key), picked = pool.find(v => v.voiceURI === preferred);
        const eg = pool.filter(v => /^ar[-_]EG/i.test(v.lang));
        const available = eg.length ? eg : pool;
        return {
            v: picked || (available.length ? available[hashN(key) % available.length] : null),
            pitch: 0.87 + (hashN(key) % 6) * 0.045,
            rate: 0.92 + (hashN(key + 'r') % 5) * 0.035
        };
    }
    function setVState(st) {
        voice.state = st;
        const label = { idle: voice.hands ? '🟢 المحادثة المفتوحة جاهزة — اضغط الميكروفون لو الاستماع وقف' : 'اضغط الميكروفون للتحدث', listening: '🔴 بسمعك… اتكلم دلوقتي', thinking: '💭 بستنى الرد…', speaking: '🔊 الموظف بيتكلم…' }[st] || '';
        const el = root.querySelector('#ofVState'); if (el) el.textContent = label;
        root.querySelectorAll('[data-mic], [data-meeting-mic]').forEach(b => { b.classList.toggle('of-mic-live', st === 'listening'); b.setAttribute('aria-pressed', st === 'listening' ? 'true' : 'false'); });
    }
    function resumeOpenConversation(key) {
        if (!voice.hands || voice.textOnly || chatKey !== key || chatSending || !root.querySelector('#ofSide form[data-chat]')) return;
        // Some Android browsers disallow programmatic restart even after permission.
        // In that case listen() displays a specific error and stops the automatic loop.
        if (!listen('chat')) {
            voice.hands = false;
            root.querySelectorAll('[data-hands]').forEach(c => { c.checked = false; });
            setVState('idle');
            toast('المتصفح منع استكمال المحادثة تلقائيًا. اضغط «اتكلم مع الموظف» علشان تكمل.', true);
        }
    }
    function speak(text, key, done, inMeeting = false) {
        const conversationKey = key;
        if (voice.textOnly || !window.speechSynthesis || !text) {
            if (done) done();
            else if (!inMeeting) resumeOpenConversation(conversationKey);
            return;
        }
        if (!inMeeting) speechSynthesis.cancel();
        const u = new SpeechSynthesisUtterance(text), p = pickVoice(key || 'x');
        u.lang = p.v ? p.v.lang : 'ar-EG'; if (p.v) u.voice = p.v; u.pitch = p.pitch; u.rate = p.rate;
        let finished = false, started = false;
        u.onstart = () => { started = true; voice.speaking = true; setVState('speaking'); };
        const finish = () => {
            if (finished) return;
            finished = true;
            voice.speaking = false;
            setVState('idle');
            if (done) done();
            else if (!inMeeting) resumeOpenConversation(conversationKey);
        };
        u.onend = finish;
        u.onerror = e => {
            if (!started) toast('المتصفح مش قادر يشغّل الصوت دلوقتي. تقدر تقرأ الرد وتكمل من زر الميكروفون.', true);
            finish();
        };
        try { speechSynthesis.speak(u); }
        catch (e) { toast('فشل تشغيل صوت الموظف: ' + (e.message || e), true); finish(); }
    }
    // One-shot push-to-talk works for staff chat AND meeting questions (no chatKey required).
    // SpeechRecognition is optional: provide explicit browser/permission feedback and keyboard fallback.
    function stopListening() {
        const current = voice.rec;
        voice.rec = null;
        if (current) { try { current.abort(); } catch (_) {} }
        setVState('idle');
    }
    function listen(target = 'chat') {
        if (!window.isSecureContext) { toast('الميكروفون محتاج HTTPS. افتح المنصة برابط https://', true); return false; }
        if (!SR) {
            toast('التعرف على الكلام مش متاح في المتصفح ده. استخدم ميكروفون لوحة مفاتيح الموبايل لكتابة كلامك، أو جرّب Chrome.', true);
            return false;
        }
        const sel = target === 'chat' ? '#ofSide form[data-chat] textarea'
            : target === 'managers' ? 'form[data-manager-meeting] textarea[name="question"]'
            : 'form[data-meeting] input[name="question"]';
        const inp = root.querySelector(sel);
        if (!inp) { toast('افتح محادثة الموظف أو صفحة الاجتماع الأول.', true); return false; }
        if (voice.rec) { stopListening(); return true; }
        if (voice.textOnly) {
            voice.textOnly = false;
            root.querySelectorAll('[data-textonly]').forEach(c => { c.checked = false; });
            try { localStorage.setItem('of_text_only', '0'); } catch (_) {}
        }
        if (window.speechSynthesis) speechSynthesis.cancel();
        voice.speaking = false;
        const rec = new SR();
        voice.rec = rec;
        rec.lang = 'ar-EG';
        rec.continuous = false;
        rec.interimResults = true;
        rec.maxAlternatives = 1;
        const before = inp.value.trim();
        let finalText = '', interimText = '', closed = false, hadError = false;
        const putText = () => {
            if (inp.isConnected) inp.value = [before, (finalText || interimText).trim()].filter(Boolean).join(' ').trim();
        };
        rec.onresult = ev => {
            finalText = ''; interimText = '';
            for (let i = 0; i < ev.results.length; i++) {
                const t = (ev.results[i][0]?.transcript || '').trim();
                if (ev.results[i].isFinal) finalText += (finalText ? ' ' : '') + t;
                else interimText += (interimText ? ' ' : '') + t;
            }
            putText();
        };
        rec.onerror = ev => {
            hadError = true;
            // No endless retry on permission, network or recognition failures.
            if (target === 'chat' && voice.hands) {
                voice.hands = false;
                root.querySelectorAll('[data-hands]').forEach(c => { c.checked = false; });
            }
            const errors = {
                'not-allowed': 'صلاحية الميكروفون مرفوضة. من علامة الإعدادات بجوار عنوان الموقع في Chrome، اسمح بالميكروفون وأعد المحاولة.',
                'service-not-allowed': 'خدمة التعرف على الكلام مش مسموحة للمتصفح ده. استخدم ميكروفون الكيبورد أو Chrome.',
                'audio-capture': 'الموبايل مش قادر يفتح الميكروفون. اقفل أي تطبيق بيستخدمه وجرب تاني.',
                'network': 'خدمة تحويل الصوت لنص مش متصلة بالإنترنت دلوقتي. اكتب الرسالة أو استخدم ميكروفون الكيبورد.',
                'language-not-supported': 'المتصفح مش داعم التعرف على اللهجة دي. استخدم ميكروفون الكيبورد.',
                'no-speech': 'ماسمعتش كلام واضح. اضغط الميكروفون وجرب تتكلم مرة تانية.',
                'aborted': ''
            };
            if (errors[ev.error] !== '') toast(errors[ev.error] || 'مشكلة في الميكروفون: ' + ev.error, true);
        };
        rec.onend = () => {
            if (closed) return;
            closed = true;
            if (voice.rec === rec) voice.rec = null;
            // Some Android engines close the session with only an interim
            // transcript. Preserve that text instead of silently dropping it.
            if (!finalText.trim() && interimText.trim() && !hadError) finalText = interimText.trim();
            putText();
            setVState('idle');
            if (target === 'chat' && finalText.trim() && !hadError && chatKey && !chatSending) {
                // Open conversation takes another turn after the employee finishes speaking.
                sendChat(inp.value, true);
            } else if (target === 'chat' && voice.hands && !hadError && !finalText.trim()) {
                // Don't loop forever if the user was silent.
                voice.hands = false;
                root.querySelectorAll('[data-hands]').forEach(c => { c.checked = false; });
                toast('ماسمعتش كلام، المحادثة اتوقفت. اضغط الميكروفون علشان تبدأ تاني.');
            } else if (finalText.trim() && target !== 'chat') {
                toast('سمعت كلامك وكتبته في موضوع الاجتماع. اضغط «ابدأ الاجتماع» لإرساله.');
            }
        };
        try {
            rec.start();
            setVState('listening');
            return true;
        } catch (e) {
            voice.rec = null;
            setVState('idle');
            toast('تعذر تشغيل الميكروفون: ' + (e.message || e), true);
            return false;
        }
    }
    let chatSending = false;
    async function sendChat(msg, fromVoice) {
        const activeKey = chatKey, box = root.querySelector('#ofChat');
        if (!box || !activeKey || chatSending || !msg.trim()) return;
        chatSending = true;
        box.insertAdjacentHTML('beforeend', `<div class="of-msgb owner">${esc(msg)}</div>`);
        box.scrollTop = box.scrollHeight;
        const form = root.querySelector('#ofSide form[data-chat]'), inp = form && form.querySelector('textarea');
        const send = form && form.querySelector('button');
        if (inp) { inp.value = ''; inp.disabled = true; }
        if (send) send.disabled = true;
        setVState('thinking');
        try {
            const r = await act(() => api('/api/admin/office/chat/' + encodeURIComponent(activeKey), { message: msg }));
            if (chatKey !== activeKey || !box.isConnected) return;
            if (!r) {
                box.insertAdjacentHTML('beforeend', '<div class="of-msgb employee">حصلت مشكلة في الاتصال. جرّب تاني.</div>');
                return;
            }
            box.insertAdjacentHTML('beforeend', `<div class="of-msgb employee"><div data-reply-body>${esc(r.reply).replace(/\n/g, '<br>')}</div><button type="button" class="of-replay-btn" data-replay-reply title="اسمع الرد">🔊 اسمع الرد</button></div>`);
            box.scrollTop = box.scrollHeight;
            if (['prioritize', 'approve_safe', 'postpone', 'dispatch', 'policy', 'remind'].includes(r.intent)) load();
            if (fromVoice || voice.hands) speak(r.spoken_reply || r.reply, activeKey);
        } finally {
            chatSending = false;
            if (inp && inp.isConnected) inp.disabled = false;
            if (send && send.isConnected) send.disabled = false;
            if (!voice.speaking) setVState('idle');
        }
    }

    /** Spoken meeting is queued by explicit user tap, not auto-play (mobile browsers block it). */
    let lastMeetingMinutes = '', meetingPlayback = 0;
    function stopMeetingSpeech() {
        meetingPlayback++;
        if (window.speechSynthesis) window.speechSynthesis.cancel();
        voice.speaking = false;
        setVState('idle');
    }
    function speakMinutes(minutes) {
        if (voice.textOnly || !window.speechSynthesis) { toast('فعّل الصوت من إعدادات الموظف أو استخدم متصفح بيدعم النطق.', true); return; }
        const lines = String(minutes).split('\n')
            .map(l => l.match(/^\*\*(.+?) \((.+?)\):\*\* (.+)$/)).filter(Boolean);
        if (!lines.length) { toast('مفيش ردود صوتية في محضر الاجتماع. اكتب سؤال للموظفين وجرب تاني.', true); return; }
        stopMeetingSpeech();
        const playbackId = meetingPlayback, q = lines.slice();
        const next = () => {
            if (playbackId !== meetingPlayback) return;
            const m = q.shift();
            if (!m) { toast('خلص الاستماع للاجتماع'); return; }
            const e = S.floor.find(x => x.name === m[1]);
            speak(m[3], e ? e.key : m[1], next, true);
        };
        next();
    }
    // ---------------------------------------------------------------- الوكلاء (AI)
    async function agents() {
        const body = root.querySelector('#ofBody'); body.innerHTML = '<p>جاري التحميل…</p>';
        const d = await act(() => api('/api/admin/office/agents')); if (!d) return;
        const c = S.cost, off = new Set(d.disabled), paused = d.paused || {};
        body.innerHTML = `<section class="of-panel wide"><h3>مفتاح الذكاء الاصطناعي <button class="of-btn ${d.ai_enabled ? 'bad' : ''}" data-ai="${d.ai_enabled ? 0 : 1}">${d.ai_enabled ? 'اقفل الكل (kill switch)' : 'فعّل الوكلاء'}</button></h3>
<p class="of-muted">${d.ai_enabled ? 'الإدارة الذاتية مفعّلة للمهام الداخلية المسموحة؛ دورات الوكلاء بتشتغل من الجدولة، والإجراءات الخارجية والمدفوعة بتحتاج موافقة.' : 'الإدارة الذاتية غير مفعلة: القواعد الأساسية فقط شغالة؛ اضغط «فعّل الوكلاء» علشان تبدأ دورات AI المجدولة بعد النشر وتأكيد تشغيل cron.'}. سقف الموظف اليومي $${d.employee_cap.toFixed(2)} · سقف المكتب اليومي $${c.ai_daily_cap.toFixed(2)} · ميزانية الشهر $${c.ai_month_budget.toFixed(2)} (صرفنا $${c.ai_month.toFixed(2)}). كل أداة بتتسجّل في السجل أدناه. dry-run بيوريك الخطة من غير تنفيذ.</p></section>
<section class="of-panel wide"><h3>⚙️ التشغيل الذاتي الفعلي</h3><p class="of-why">الموظفون يقدروا ينفّذوا تلقائيًا الأدوات الداخلية المسموحة: قراءة المؤشرات، تسجيل مهام، تسليم الشغل بين الأقسام، فتح تذاكر تطوير، تجهيز تجارب نمو، ومتابعة الأداء. التنفيذ ده بيتسجل في سجل الوكلاء، ومعاه سقوف تكلفة وإيقاف عند الأخطاء.</p><p class="of-muted">إرسال بريد أو واتساب لشركات، إطلاق إعلانات، صرف رصيد، أو نشر تعديل على الإنتاج: يحتاج سياسة واضحة وموافقة صريحة قبل التنفيذ. عدد المهام مش مقياس لنجاح التسويق؛ راقب التجارب والاشتراكات المدفوعة.</p></section>
<section class="of-panel wide"><h3>أهداف الشهر</h3>${d.goals.map(g => `<div class="of-fun"><span>${esc(g.label)}</span>${bar(g.actual, g.target || 1, g.pct >= 100 ? 'ok' : '')}<b>${g.actual}</b><em>من ${g.target} (${g.pct ?? 0}%)</em></div>`).join('') || '<p class="of-muted">لسه مفيش أهداف.</p>'}
<form data-goal class="of-row"><label>المقياس<select name="metric">${Object.entries(d.metrics).map(([k, v]) => `<option value="${k}">${esc(v)}</option>`).join('')}</select></label><label>الهدف<input name="target" type="number" min="0" step="1" required></label><button class="of-btn">احفظ الهدف</button></form></section>
<section class="of-panel wide"><h3>الوكلاء</h3>${S.floor.map(e => `<div class="of-load"><span class="of-av sm">${esc(e.avatar)}</span><b>${esc(e.name)}</b><span class="of-muted">${esc(e.title)}</span>${paused[e.key] ? pill('موقوف تلقائيًا: ' + paused[e.key], 'bad') : ''}<label class="of-chk"><input type="checkbox" data-agent-toggle="${esc(e.key)}"${off.has(e.key) ? '' : ' checked'}> شغّال</label><button class="of-btn ghost" data-agent-run="${esc(e.key)}">dry-run</button></div>`).join('')}</section>
<section class="of-panel wide"><h3>سجل الوكلاء</h3><div id="ofAgentOut"></div>${d.log.map(r => `<article class="of-task"><header><div class="of-tt"><h4>${esc(r.name)} · ${esc(r.run_date)} · ${esc(r.mode)}</h4><div class="of-muted">${esc(r.status)}${r.reason ? ' — ' + esc(r.reason) : ''} · ${r.steps} خطوات · $${Number(r.cost_usd).toFixed(4)}</div></div></header>${r.report ? `<p class="of-why">${esc(r.report)}</p>` : ''}${r.plan ? `<p class="of-muted">الخطة: ${esc(r.plan)}</p>` : ''}${r.calls.map(x => `<div class="of-hist">${pill(x.status, x.status === 'ok' ? 'r-safe' : x.status === 'error' || x.status === 'denied' ? 'bad' : 'st')} <b>${esc(x.tool)}</b> <span class="of-muted">${esc((x.result || '').slice(0, 140))}</span></div>`).join('')}</article>`).join('') || '<p class="of-empty">مفيش دورات لسه.</p>'}</section>`;
    }

    // ---------------------------------------------------------------- الأرضية
    function floor() {
        const body = root.querySelector('#ofBody');
        const dec = S.morning.decisions_total;
        body.innerHTML = `<p class="of-sum">${esc(S.morning.summary)}${dec ? ` <button class="of-link" data-tab="morning">شوف القرارات</button>` : ''}</p>
<div class="of-grid">${S.floor.map(e => `<article class="of-card ${e.status}" data-emp="${esc(e.key)}">
  <header><span class="of-av">${esc(e.avatar)}</span><div><h3>${esc(e.name)}</h3><div class="of-muted">${esc(e.title)}</div></div>${pill(e.status_label, 's-' + e.status)}</header>
  <dl><div><dt>مهام النهارده</dt><dd>${e.today_created}</dd></div><div><dt>اتقفل</dt><dd>${e.today_done}</dd></div><div><dt>مفتوحة</dt><dd>${e.open}</dd></div><div><dt>درجة الأسبوع</dt><dd>${e.score === null ? '—' : e.score + '%'}</dd></div></dl>
  <footer><span class="of-muted">آخر نشاط: ${esc(when(e.last_activity))}</span>${e.waiting ? pill(e.waiting + ' مستنية موافقتك', 'warn') : ''}<button type="button" class="of-btn primary" data-talk-to="${esc(e.key)}">🎤 اتكلم معاه</button></footer>
</article>`).join('')}</div>`;
    }

    // ---------------------------------------------------------------- المهام
    async function tasks() {
        const body = root.querySelector('#ofBody');
        const emps = S.floor.map(e => `<option value="${esc(e.key)}"${filt.employee === e.key ? ' selected' : ''}>${esc(e.avatar + ' ' + e.name)}</option>`).join('');
        const st = [['open', 'المفتوحة'], ['waiting_approval', 'مستنية موافقتي'], ['new', 'جديدة'], ['in_progress', 'شغّالة'], ['done', 'تمت'], ['dismissed', 'متجاهلة'], ['', 'الكل']];
        body.innerHTML = `<form class="of-filters" data-filter>
<select name="employee"><option value="">كل الموظفين</option>${emps}</select>
<select name="status">${st.map(([k, v]) => `<option value="${k}"${filt.status === k ? ' selected' : ''}>${v}</option>`).join('')}</select>
<select name="priority"><option value="">كل الأولويات</option>${[1, 2, 3].map(p => `<option value="${p}"${String(filt.priority) === String(p) ? ' selected' : ''}>${PRIO[p][0]}</option>`).join('')}</select>
<input name="q" type="search" placeholder="بحث في المهام" value="${esc(filt.q)}"><button class="of-btn">تصفية</button></form><div id="ofList"><p>جاري التحميل…</p></div>`;
        const qs = new URLSearchParams(Object.fromEntries(Object.entries(filt).filter(([, v]) => v !== '' && v != null)));
        if (filt.status === '') qs.set('status', '');
        const d = await act(() => api('/api/admin/office/tasks?' + qs.toString()));
        const list = root.querySelector('#ofList');
        if (!d || !list) return;
        list.innerHTML = d.tasks.length ? d.tasks.map(taskCard).join('') : '<p class="of-empty">مفيش مهام بالفلتر ده. 🎉</p>';
    }

    function taskCard(t) {
        const pr = PRIO[t.priority] || PRIO[2];
        const ev = Object.entries(t.evidence_items || {}).map(([k, v]) => `<li><b>${esc(k)}:</b> ${esc(typeof v === 'object' ? JSON.stringify(v) : v)}</li>`).join('');
        const open = ['new', 'in_progress', 'waiting_approval'].includes(t.status);
        const risk = t.action_risk ? pill(RISK[t.action_risk] || t.action_risk, 'r-' + t.action_risk) : '';
        return `<article class="of-task st-${esc(t.status)}" data-task="${t.id}">
<header><span class="of-av sm">${esc(t.employee_avatar)}</span><div class="of-tt"><h4>${esc(t.title)}</h4><div class="of-muted">${esc(t.employee_name)} · ${esc(when(t.created_at))}${t.due_at ? ' · المهلة: ' + esc(when(t.due_at)) : ''}</div></div>
${pill(pr[0], pr[1])}${pill(t.status_label, 'st')}${t.overdue ? pill('متأخرة', 'bad') : ''}</header>
<p class="of-why">${esc(t.why)}</p>${ev ? `<ul class="of-ev">${ev}</ul>` : ''}
${t.result ? `<p class="of-result">النتيجة: ${esc(t.result)}</p>` : ''}
${t.ai_draft ? `<div class="of-draft"><b>مسودة AI (راجعها قبل أي إرسال):</b><pre>${esc(t.ai_draft)}</pre></div>` : ''}
<footer>${t.link ? `<a class="of-btn ghost" href="${esc(t.link)}">افتح الصفحة</a>` : ''}
${open && t.can_execute ? `<button class="of-btn primary" data-exec="${t.id}" data-risk="${esc(t.action_risk)}" data-label="${esc(t.action_label)}">${t.status === 'waiting_approval' ? 'وافق ونفّذ: ' : 'نفّذ: '}${esc(t.action_label)}</button>${risk}` : ''}
${open && !t.can_execute && t.action_label ? `<span class="of-muted">الإجراء ده مقفول (الموظف على "اقتراح فقط" أو موقوف)</span>` : ''}
${open && t.can_draft ? `<button class="of-btn ghost" data-draft="${t.id}">اكتب مسودة (AI)</button>` : ''}
${open && t.status === 'new' ? `<button class="of-btn ghost" data-st="${t.id}:in_progress">ابدأ</button>` : ''}
${open ? `<button class="of-btn ghost" data-st="${t.id}:done">تمت</button><button class="of-btn ghost" data-st="${t.id}:dismissed">تجاهل</button>` : ''}
<button class="of-link" data-log="${t.id}">السجل</button></footer><div class="of-log" hidden></div></article>`;
    }

    // ---------------------------------------------------------------- اجتماع مديري الأقسام (ممثل واحد لكل قسم)
    // ---------------------------------------------------------------- خطة الشركة (المدير التنفيذي)
    async function plan() {
        const body = root.querySelector('#ofBody'); body.innerHTML = '<p>جاري التحميل…</p>';
        const d = await act(() => api('/api/admin/office/coo'));
        if (!d || !body.isConnected || tab !== 'plan') return;
        if (!d.available) { body.innerHTML = '<div class="of-notice"><b>تحديث قاعدة البيانات الخاص بالمدير التنفيذي لسه ماتطبقش.</b><p>الملف: <code>database/migrations/2026_11_27_000001_office_coo.sql</code> (أو <code>database/manual_ALL_pending_2026_11_27.sql</code>). لحد وقتها خطة الشركة ساكتة ومفيش حاجة تانية اتأثرت.</p></div>'; return; }
        const lvl = { high: 'bad', medium: 'warn', low: 'st' }, KIND = { assign: 'توزيع', reassign: 'إعادة إسناد', dedupe: 'دمج تكرار', escalate: 'تصعيد' };
        const m = Object.entries(d.metrics);
        body.innerHTML = `<section class="of-panel wide"><h3>أهداف ${esc(d.period)} (OKRs) <span><button class="of-btn" data-coo-accept>اقبل أهداف شريف المقترحة</button> <button class="of-btn primary" data-coo-run>شغّل المدير التنفيذي دلوقتي</button></span></h3>
${d.okrs.map(o => `<div class="of-fun"><span>${esc(o.label)}${d.focus.includes(o.metric) ? ' ⭐' : ''}</span>${bar(o.actual, o.target || 1, o.met ? 'ok' : (o.on_track ? '' : 'bad'))}<b>${o.actual}</b><em>من ${o.target} (${o.pct ?? 0}%) · ${o.met ? 'تحقق' : (o.on_track ? 'ماشي صح' : 'متأخر')} · ${o.source === 'coo' ? 'اقتراح شريف' : 'من المالك'}</em></div>`).join('') || '<p class="of-muted">لسه مفيش أهداف: حدّدها تحت أو اقبل المقترحة.</p>'}
<form data-okr class="of-row"><label>الهدف<select name="metric">${m.map(([k, v]) => `<option value="${k}">${esc(v.label)}</option>`).join('')}</select></label><label>القيمة المستهدفة<input name="target" type="number" min="0" step="any" required></label><button class="of-btn">احفظ الهدف</button></form>
<details><summary class="of-muted">مقترحات شريف (${d.suggestions.length})</summary>${d.suggestions.map(x => `<div class="of-hist"><b>${esc(x.label)}</b> → ${x.target} <span class="of-muted">${esc(x.reason)}</span></div>`).join('')}</details></section>
<section class="of-panel wide"><h3>أهم 5 حاجات الشركة تعملها</h3>${d.top5.map((t, i) => `<div class="of-hist"><b>${i + 1}.</b> ${esc(t.title)} <span class="of-muted">عائد ${t.roi} · ${esc(t.why)}</span></div>`).join('') || '<p class="of-muted">محتاج أهداف الأول.</p>'}</section>
<section class="of-panel wide"><h3>مبادرات الأسبوع حسب القسم</h3>${Object.entries(d.initiatives).map(([dept, list]) => `<h4>${esc(dept)}</h4>${list.map(i => `<article class="of-task"><header><div class="of-tt"><h4>${esc(i.title)}</h4><div class="of-muted">${esc(i.owner_name)} · الموعد ${esc(i.due_date || '-')} · ${esc(i.expected_impact || '')}</div></div>${pill(['', 'عاجل', 'عادي', 'يستنى'][i.priority] || '', 'p' + i.priority)}</header>${bar(i.progress, 100, i.progress >= 100 ? 'ok' : '')}<p class="of-why">ليه الشغل ده لفلان؟ ${esc(i.rationale || '')}</p></article>`).join('')}`).join('') || '<p class="of-empty">لسه مفيش مبادرات: حدّد أهداف وشغّل المدير التنفيذي.</p>'}</section>
<section class="of-panel wide"><h3>سجل المخاطر</h3>${d.risks.map(r => `<div class="of-hist">${pill(r.level, lvl[r.level])} <b>${esc(r.area)}</b> ${esc(r.title)}</div>`).join('') || '<p class="of-muted">مفيش مخاطر مفتوحة.</p>'}</section>
<section class="of-panel wide"><h3>تقارير الإدارة</h3>${['standup', 'weekly', 'monthly'].map(k => d.reports[k] ? `<details><summary><b>${{ standup: 'Stand-up اليومي', weekly: 'المراجعة الأسبوعية', monthly: 'التقرير الشهري' }[k]}</b> <span class="of-muted">${esc(d.reports[k].period)}</span></summary><pre class="of-minutes">${esc(d.reports[k].body)}</pre></details>` : '').join('') || '<p class="of-muted">التقارير بتتولّد مع أول دورة.</p>'}</section>
<section class="of-panel wide"><h3>قرارات المدير التنفيذي (مع تراجع)</h3>${d.decisions.map(x => `<div class="of-hist">${pill(KIND[x.kind] || x.kind, 'st')} <span>${esc(x.title || ('#' + x.task_id))}</span> <span class="of-muted">${esc((x.rationale || '').slice(0, 160))}</span>${x.undone == 1 ? pill('اتراجع', 'warn') : `<button class="of-btn ghost" data-coo-undo="${x.id}">تراجع</button>`}</div>`).join('') || '<p class="of-muted">مفيش قرارات لسه.</p>'}</section>`;
    }

    async function managersMeeting() {
        const body = root.querySelector('#ofBody');
        body.innerHTML = '<p>جاري تجهيز مجلس مديري الأقسام…</p>';
        const d = await act(() => api('/api/admin/office/agenda'));
        if (!d || !body.isConnected || tab !== 'managers') return;
        const managers = d.managers || [];
        body.innerHTML = `<section class="of-panel wide">
<h3>🏢 مجلس مديري الأقسام</h3>
<p class="of-muted">كل قسم يمثله مسؤول واحد من الموظفين الموجودين بالفعل. اختيار المسؤولين بيتم من النظام تلقائيًا، ولو المسؤول الأساسي موقوف بيختار بديل نشط من نفس القسم. من غير تنفيذ أي قرارات تلقائيًا.</p>
<div class="of-manager-grid">${managers.map(m => `<article class="of-manager-card"><span class="of-av">${esc(m.avatar)}</span><div><b>${esc(m.dept_label)}</b><div>${m.available ? esc(m.name) : 'مفيش ممثل نشط'}</div><small class="of-muted">${esc(m.title || '')}</small></div></article>`).join('')}</div>
<form data-manager-meeting class="of-form">
<label>عنوان الاجتماع<input name="title" maxlength="160" value="الاجتماع الاستراتيجي"></label>
<label>موضوع الاجتماع أو السؤال للمديرين<textarea name="question" rows="4" maxlength="3000" required placeholder="مثلاً: إزاي نزود اشتراكات Tourfecto خلال الشهر الجاي؟ كل مدير يقترح خطة من قسمه."></textarea></label>
<div class="of-meeting-voicebar"><button type="button" class="of-btn of-mic-btn" data-meeting-mic="managers" aria-pressed="false">🎤 اتكلم مع المديرين</button><span class="of-muted">اتكلم، وهيتكتب كلامك فوق. بعد كده اضغط بدء الاجتماع.</span></div>
<p class="of-muted">هيتم حفظ محضر الاجتماع وعرض رأي كل مدير. أصواتهم تقدر تسمعها بالتتابع بعد الحفظ. استخدام الذكاء الاصطناعي خاضع لسقف ميزانية المكتب.</p>
<button type="submit" class="of-btn primary">📣 ابدأ اجتماع المديرين</button>
</form><div id="ofManagerMinutes" aria-live="polite"></div></section>`;
    }

    // ---------------------------------------------------------------- اجتماع الصباح
    function morning() {
        const m = S.morning, body = root.querySelector('#ofBody');
        body.innerHTML = `<p class="of-sum">${esc(m.summary)}</p>
<div class="of-meeting-entry"><button type="button" class="of-btn primary" data-tab="office" data-start-meeting>📣 ابدأ اجتماع تفاعلي مع الموظفين</button><p class="of-muted">اختار الحاضرين واسألهم سؤال. هتلاقي محضر الاجتماع ورد كل موظف، وممكن تسمعهم واحد واحد لو جهازك بيدعم الصوت.</p></div>
<h3 class="of-h">محتاجين قرارك (${m.decisions.length}${m.decisions_total > m.decisions.length ? ' من ' + m.decisions_total : ''})</h3>
${m.decisions.length ? m.decisions.map(d => `<div class="of-dec"><span class="of-av sm">${esc(d.avatar)}</span><div><b>${esc(d.title)}</b><div class="of-muted">${esc(d.employee)} · ${esc(d.why).slice(0, 160)}</div></div>${d.action_label ? pill(d.action_label, 'warn') : ''}<button class="of-btn" data-goto="${d.id}">افتح</button></div>`).join('') : '<p class="of-empty">مفيش قرارات معلقة النهارده.</p>'}
<h3 class="of-h">إيه اللي عمله كل موظف آخر 24 ساعة</h3>
${m.employees.map(e => `<div class="of-meet"><div class="of-mh"><span class="of-av sm">${esc(e.avatar)}</span><b>${esc(e.name)}</b> <span class="of-muted">${esc(e.title)}${e.enabled ? '' : ' (موقوف)'}</span></div>
<div class="of-muted">طلّع ${e.created} مهمة · أنجز ${e.done}${e.auto_executed ? ' · نفّذ تلقائيًا ' + e.auto_executed : ''}</div>
${e.finished.length ? `<ul>${e.finished.map(f => `<li>✔ ${esc(f.title)}${f.result ? ' — ' + esc(f.result) : ''}</li>`).join('')}</ul>` : ''}
${e.highlights.length ? `<ul class="of-new">${e.highlights.map(f => `<li>• ${esc(f.title)}</li>`).join('')}</ul>` : ''}</div>`).join('')}`;
    }

    // ---------------------------------------------------------------- الأداء
    function scores() {
        const body = root.querySelector('#ofBody');
        body.innerHTML = `<p class="of-sum">درجة الأسبوع = المهام المنجزة ÷ (المنجزة + المتأخرة عن مهلتها)، مع وزن أكبر للمهام العاجلة. مهام اتجاهلتها مابتأثرش.</p>
<div class="of-tablewrap"><table class="of-table"><thead><tr><th>الموظف</th><th>الدرجة</th><th>اتقفل</th><th>متأخر</th><th>طلّع</th><th>اتجاهل</th><th>متوسط الإنجاز</th></tr></thead><tbody>
${S.floor.map(e => { const s = S.scores[e.key] || {}; return `<tr><td>${esc(e.avatar + ' ' + e.name)}</td><td><b>${s.score == null ? '—' : s.score + '%'}</b></td><td>${s.done ?? 0}</td><td>${s.overdue ?? 0}</td><td>${s.created ?? 0}</td><td>${s.dismissed ?? 0}</td><td>${s.avg_hours == null ? '—' : s.avg_hours + ' ساعة'}</td></tr>`; }).join('')}</tbody></table></div>`;
    }

    // ---------------------------------------------------------------- تفاصيل موظف
    async function empDetail(key) {
        const e = S.floor.find(x => x.key === key); if (!e) return;
        const sc = S.scores[key] || {};
        const modal = root.querySelector('#ofModal');
        modal.hidden = false;
        modal.innerHTML = `<div class="of-sheet"><button class="of-x" data-close aria-label="إغلاق">×</button>
<h2><span class="of-av">${esc(e.avatar)}</span> ${esc(e.name)} <small>${esc(e.title)}</small></h2>
<p class="of-resp">${esc(e.responsibilities).replace(/\n/g, '<br>')}</p>
<div class="of-kpis"><div><b>${sc.score == null ? '—' : sc.score + '%'}</b><span>درجة الأسبوع</span></div><div><b>${sc.done ?? 0}</b><span>اتقفل (7 أيام)</span></div><div><b>${sc.overdue ?? 0}</b><span>متأخر</span></div><div><b>${e.today_created}/${e.quota}</b><span>حصة النهارده</span></div></div>
<form class="of-form" data-save="${esc(key)}">
<label class="of-sw"><input type="checkbox" name="enabled"${e.enabled ? ' checked' : ''}> شغّال (لو اتقفل مابيطلّعش مهام ولا بينفّذ)</label>
<div class="of-row"><label>الاسم<input name="name" value="${esc(e.name)}" maxlength="80"></label><label>الوظيفة<input name="title" value="${esc(e.title)}" maxlength="120"></label><label>الأيقونة<input name="avatar" value="${esc(e.avatar)}" maxlength="8" size="4"></label></div>
<div class="of-row"><label>مستوى الاستقلال<select name="autonomy">${Object.entries(S.autonomy).map(([k, v]) => `<option value="${k}"${e.autonomy === k ? ' selected' : ''}>${esc(v)}</option>`).join('')}</select></label>
<label>يشتغل من الساعة<input name="from" type="number" min="0" max="23" value="${e.from}"></label><label>إلى الساعة<input name="to" type="number" min="1" max="24" value="${e.to}"></label><label>حصة المهام اليومية<input name="quota" type="number" min="1" max="100" value="${e.quota}"></label></div>
<label>المسؤوليات<textarea name="responsibilities" rows="4" maxlength="2000">${esc(e.responsibilities)}</textarea></label>
<p class="of-muted">اقتراح فقط: بيطلّع مهام برابط بس · تنفيذ بموافقة: زرار واحد بيعمل الإجراء بعد موافقتك · تنفيذ ضمن حدود: الإجراءات الداخلية الآمنة بتتنفذ لوحدها (حد 5 يوميًا)، والرسايل والتكلفة دايمًا بموافقتك.</p>
<button class="of-btn primary">احفظ</button> <button type="button" class="of-btn ghost" data-run-emp="${esc(key)}">شغّله دلوقتي</button></form>
<h3 class="of-h">آخر مهامه</h3><div id="ofEmpTasks"><p>جاري التحميل…</p></div></div>`;
        const d = await act(() => api('/api/admin/office/tasks?status=&employee=' + encodeURIComponent(key)));
        const box = modal.querySelector('#ofEmpTasks'); if (!box) return;
        box.innerHTML = d && d.tasks.length ? d.tasks.slice(0, 12).map(t => `<div class="of-hist">${pill(t.status_label, 'st')} <span>${esc(t.title)}</span><span class="of-muted">${esc(when(t.created_at))}</span></div>`).join('') : '<p class="of-empty">لسه من غير مهام.</p>';
    }

    // ---------------------------------------------------------------- أحداث
    function bind() {
        // Enter sends; Shift+Enter adds a new line, like a normal messenger.
        root.addEventListener('keydown', ev => {
            if (ev.key !== 'Enter' || ev.shiftKey || ev.ctrlKey || ev.altKey || ev.isComposing || !ev.target.matches('.of-chatform textarea')) return;
            ev.preventDefault();
            if (!chatSending) ev.target.closest('form')?.requestSubmit();
        });
        root.addEventListener('click', async ev => {
            const t = ev.target.closest('button,article,a'); if (!t) return;
            if (t.dataset.talkTo) {
                const key = t.dataset.talkTo;
                stopListening(); tab = 'office'; render(); openSide(key);
                return;
            }
            if (t.hasAttribute('data-start-meeting')) { tab = 'office'; render(); return meetBox(); }
            if (t.dataset.go) {
                const [gTab, gFlt] = t.dataset.go.split('|');
                voice.hands = false; stopListening(); tab = gTab;
                if (gTab === 'tasks') {
                    filt = { employee: '', status: 'open', priority: '', q: '' };
                    if (gFlt === 'waiting_approval') { filt.status = 'waiting_approval'; }
                    else if (gFlt === 'done_today') { filt.status = 'done'; filt.done_today = '1'; }
                    else if (gFlt === 'overdue') { filt.overdue = '1'; }
                }
                return render();
            }
            if (t.dataset.tab) { voice.hands = false; stopListening(); tab = t.dataset.tab; return render(); }
            if (t.hasAttribute('data-coo-accept')) { await act(() => api('/api/admin/office/coo/accept', {}), r => 'اتضاف ' + r.added + ' هدف'); return plan(); }
            if (t.hasAttribute('data-coo-run')) { t.disabled = true; await act(() => api('/api/admin/office/coo/run', {}), 'خلّص المدير التنفيذي دورته'); await load(); tab = 'plan'; return plan(); }
            if (t.dataset.cooUndo) { await act(() => api('/api/admin/office/coo/undo/' + t.dataset.cooUndo, {}), 'تم التراجع'); return plan(); }
            if (t.hasAttribute('data-ai')) { await act(() => api('/api/admin/office/ai', { enabled: t.dataset.ai === '1' }), r => r.cost.ai_enabled ? 'اتفعّل ذكاء المكتب' : 'اتقفل ذكاء المكتب'); await load(); return; }
            if (t.hasAttribute('data-chat-ai-toggle')) {
                const enabled = t.dataset.chatAiToggle === '1';
                const r = await act(() => api('/api/admin/office/chat-ai', { enabled }), x => x.cost.chat_enabled ? 'المحادثة الذكية جاهزة' : 'المحادثة الذكية اتقفلت');
                if (r) {
                    S.cost = r.cost;
                    t.dataset.chatAiToggle = enabled ? '0' : '1';
                    t.classList.toggle('primary', enabled);
                    t.textContent = enabled ? '✨ المحادثة الذكية شغالة' : '✨ فعّل محادثة ذكية';
                }
                return;
            }
            if (t.hasAttribute('data-qa-run')) { await act(() => api('/api/admin/office/qa/run', {}), 'اتشغّلت الجولة'); await load(); return; }
            if (t.dataset.sceneMode) { sceneMode = t.dataset.sceneMode; return render(); }
            if (t.hasAttribute('data-quality')) { lowQ = !lowQ; return render(); }
            if (t.hasAttribute('data-meet-open')) { return meetBox(); }
            if (t.hasAttribute('data-play-meeting')) { return speakMinutes(lastMeetingMinutes); }
            if (t.hasAttribute('data-stop-meeting')) { stopMeetingSpeech(); return; }
            if (t.hasAttribute('data-replay-reply')) {
                const body = t.parentElement?.querySelector('[data-reply-body]')?.textContent || '';
                if (body) speak(body, chatKey);
                return;
            }
            if (t.hasAttribute('data-voice-preview')) {
                if (!window.speechSynthesis) { toast('المتصفح مش بيدعم الصوت.', true); return; }
                const emp = S.floor.find(x => x.key === chatKey);
                if (emp) speak('أهلاً، أنا ' + emp.name + '، ' + emp.title + '. ده صوتي في المكتب.', chatKey);
                return;
            }
            if (t.hasAttribute('data-mic')) { listen('chat'); return; }
            if (t.hasAttribute('data-meeting-mic')) { listen(t.dataset.meetingMic); return; }
            if (t.dataset.agentRun) { const r = await act(() => api('/api/admin/office/agents/run', { employee: t.dataset.agentRun, dry: true }), 'خلصت الدورة'); if (r) root.querySelector('#ofAgentOut').innerHTML = `<div class="of-agenda"><b>${esc(r.status)}</b> ${esc(r.reason || '')}<ul>${r.calls.map(c => `<li>${esc(c.tool)}: ${esc(c.result)}</li>`).join('')}</ul>${esc(r.report || '')}</div>`; return; }
            if (t.hasAttribute('data-brief')) { const b = await act(() => api('/api/admin/office/briefing')); if (b) { root.querySelector('#ofBriefOut').innerHTML = `<pre class="of-minutes">${esc(b.text)}</pre>`; speak(b.spoken, 'secretary'); } return; }
            if (t.hasAttribute('data-side-close')) { voice.hands = false; stopListening(); if (window.speechSynthesis) speechSynthesis.cancel(); root.querySelector('#ofSide').hidden = true; return; }
            if (t.dataset.empDetail) { return empDetail(t.dataset.empDetail); }
            if (t.hasAttribute('data-run-dismiss')) {
                lastRun = null;
                const el = root.querySelector('#ofRunResult'); if (el) el.innerHTML = '';
                return;
            }
            if (t.hasAttribute('data-run')) {
                if (runningOffice) return;
                runningOffice = true;
                t.disabled = true; t.setAttribute('aria-busy', 'true'); t.textContent = '⏳ جاري مراجعة الموظفين…';
                const status = root.querySelector('#ofRunResult');
                if (status) status.innerHTML = '<p class="of-run-loading" role="status">بيتم فحص الموظفين والمهام المسجلة. مش بيتم تشغيل وكلاء AI تلقائيًا.</p>';
                try {
                    const r = await api('/api/admin/office/run', {});
                    lastRun = r;
                    await load();
                    const result = root.querySelector('#ofRunResult');
                    if (result) result.innerHTML = officeRunMarkup(r);
                } catch (e) {
                    const result = root.querySelector('#ofRunResult');
                    if (result) result.innerHTML = `<p class="of-run-error" role="alert">تعذر تشغيل الفحص: ${esc(e.message || 'خطأ غير معروف')}. راجع الصلاحيات أو سجلات السيرفر.</p>`;
                    toast('الفحص فشل — التفاصيل ظاهرة تحت زر التشغيل', true);
                } finally {
                    runningOffice = false;
                    const button = root.querySelector('[data-run]');
                    if (button) { button.disabled = false; button.removeAttribute('aria-busy'); button.textContent = '▶ تشغيل فحص الموظفين'; }
                }
                return;
            }
            if (t.dataset.runEmp) {
                if (runningOffice) return;
                t.disabled = true;
                try {
                    const r = await api('/api/admin/office/run', { employee: t.dataset.runEmp });
                    lastRun = r;
                    await load();
                    toast(r.summary?.created ? 'اتعملت ' + r.summary.created + ' مهمة جديدة' : 'اتراجع الموظف، مفيش مهام جديدة');
                } catch (e) { toast('تعذر تشغيل الموظف: ' + e.message, true); }
                finally { if (t.isConnected) t.disabled = false; }
                return;
            }
            if (t.hasAttribute('data-close')) { root.querySelector('#ofModal').hidden = true; return; }
            if (t.dataset.goto) { tab = 'tasks'; filt = { employee: '', status: 'open', priority: '', q: '' }; render(); return; }
            if (t.dataset.exec) {
                const risky = t.dataset.risk !== 'safe';
                if (risky && !confirm('تأكيد: ' + t.dataset.label + '\nالإجراء ده ' + (t.dataset.risk === 'cost' ? 'بيصرف على مزوّد AI مدفوع' : 'بيجهّز/بيبعت رسايل') + '. تكمّل؟')) return;
                t.disabled = true;
                await act(() => api('/api/admin/office/tasks/' + t.dataset.exec + '/execute', {}), r => r.message || 'تم');
                return tasks();
            }
            if (t.dataset.draft) { t.disabled = true; await act(() => api('/api/admin/office/tasks/' + t.dataset.draft + '/draft', {}), 'المسودة جاهزة'); return tasks(); }
            if (t.dataset.st) { const [id, st] = t.dataset.st.split(':'); await act(() => api('/api/admin/office/tasks/' + id + '/status', { status: st }), 'تم'); await load(); return; }
            if (t.dataset.log) {
                const card = t.closest('.of-task'), box = card.querySelector('.of-log');
                if (!box.hidden) { box.hidden = true; return; }
                const d = await act(() => api('/api/admin/office/tasks/' + t.dataset.log));
                if (d) { box.innerHTML = d.log.map(l => `<div><b>${esc(l.event)}</b> ${esc(l.detail || '')} <span class="of-muted">${esc(when(l.created_at))}</span></div>`).join('') || 'مفيش سجل'; box.hidden = false; }
                return;
            }
            const card = ev.target.closest('.of-card'); if (card && card.dataset.emp) return empDetail(card.dataset.emp);
            const ld = ev.target.closest('.of-load'); if (ld && ld.dataset.emp) { tab = 'office'; render(); setTimeout(() => openSide(ld.dataset.emp), 600); }
        });
        root.addEventListener('change', async ev => {
            const t = ev.target;
            if (t.hasAttribute('data-employee-voice')) {
                if (chatKey) { try { localStorage.setItem(voiceKey(chatKey), t.value); } catch (_) {} }
                toast('اتحفظ اختيار الصوت على المتصفح ده.');
                return;
            }
            if (t.hasAttribute('data-dept')) { deptF = t.value; return dash(); }
            if (t.hasAttribute('data-hands')) {
                if (t.checked) {
                    voice.hands = true;
                    if (!listen('chat')) {
                        voice.hands = false;
                        t.checked = false;
                        setVState('idle');
                    }
                } else {
                    voice.hands = false;
                    stopListening();
                    if (window.speechSynthesis) speechSynthesis.cancel();
                    voice.speaking = false;
                    setVState('idle');
                }
                return;
            }
            if (t.hasAttribute('data-textonly')) { if (t.checked) { voice.hands = false; root.querySelectorAll('[data-hands]').forEach(c => { c.checked = false; }); } voice.textOnly = t.checked; try { localStorage.setItem('of_text_only', t.checked ? '1' : '0'); } catch (e) { /* */ } if (t.checked) { window.speechSynthesis && speechSynthesis.cancel(); try { voice.rec && voice.rec.stop(); } catch (e) { /* */ } } return; }
            if (t.dataset.agentToggle) { await act(() => api('/api/admin/office/agents/toggle', { employee: t.dataset.agentToggle, enabled: t.checked }), 'اتحدّث'); return; }
            if (t.dataset.devStatus) {
                const st = t.value, body = { status: st };
                if (st === 'shipped') { const c = prompt('رقم/اسم الـ commit الخاص بالإصلاح؟'); if (!c) { return eng(); } body.commit = c; }
                await act(() => api('/api/admin/office/dev/' + t.dataset.devStatus + '/status', body), r => r.message || 'اتحدّثت'); await load(); if (tab === 'eng') eng();
            }
        });
        if (window.speechSynthesis) speechSynthesis.addEventListener?.('voiceschanged', () => { if (chatKey) populateVoicePicker(chatKey); });
        window.addEventListener('pagehide', () => { stopListening(); stopMeetingSpeech(); if (scene) { scene.dispose(); scene = null; } });
        root.addEventListener('submit', async ev => {
            const f = ev.target;
            if (f.hasAttribute('data-okr')) { ev.preventDefault(); const fd = new FormData(f); if (await act(() => api('/api/admin/office/coo/okr', { metric: fd.get('metric'), target: +fd.get('target') }), 'اتحفظ الهدف')) plan(); return; }
            if (f.hasAttribute('data-goal')) { ev.preventDefault(); const fd = new FormData(f); if (await act(() => api('/api/admin/office/goals', { metric: fd.get('metric'), target: +fd.get('target') }), 'اتحفظ الهدف')) { await load(); agents(); } return; }
            if (f.dataset.chat) {
                ev.preventDefault(); const inp0 = f.querySelector('textarea'), m0 = inp0 && inp0.value.trim(); if (m0) sendChat(m0, false); return;
            }
            if (false) {
                ev.preventDefault(); const inp = f.querySelector('input'), msg = inp.value.trim(); if (!msg) return; inp.value = '';
                const box = root.querySelector('#ofChat'); box.insertAdjacentHTML('beforeend', `<div class="of-msgb owner">${esc(msg)}</div>`);
                const r = await act(() => api('/api/admin/office/chat/' + f.dataset.chat, { message: msg }));
                if (r) { box.insertAdjacentHTML('beforeend', `<div class="of-msgb employee"><div data-reply-body>${esc(r.reply).replace(/\n/g, '<br>')}</div><button type="button" class="of-replay-btn" data-replay-reply title="اسمع الرد">🔊 اسمع الرد</button></div>`); box.scrollTop = box.scrollHeight; if (['prioritize', 'approve_safe'].includes(r.intent)) load(); }
                return;
            }
            if (f.hasAttribute('data-manager-meeting')) {
                ev.preventDefault();
                const fd = new FormData(f), question = String(fd.get('question') || '').trim();
                if (!question) { toast('اكتب موضوع الاجتماع الأول.', true); return; }
                const btn = f.querySelector('button[type="submit"]'), out = root.querySelector('#ofManagerMinutes');
                if (btn) { btn.disabled = true; btn.textContent = 'بنجهّز ردود المديرين مع بعض…'; }
                if (out) out.textContent = 'بنجهز الردود في طلب ذكاء اصطناعي واحد لكل الأقسام، وبعدها هنحفظ المحضر…';
                const r = await act(() => api('/api/admin/office/meetings', {
                    mode: 'managers', title: fd.get('title'), question, attendees: [], action_items: []
                }), 'اتحفظ محضر اجتماع المديرين');
                if (btn && btn.isConnected) { btn.disabled = false; btn.textContent = '📣 ابدأ اجتماع المديرين'; }
                if (r && out && out.isConnected) {
                    meetKeys = r.attendees || [];
                    lastMeetingMinutes = r.minutes;
                    out.innerHTML = `<div class="of-meeting-playback"><button type="button" class="of-btn" data-play-meeting>🔊 استمع لردود المديرين</button><button type="button" class="of-btn" data-stop-meeting>⏹ إيقاف</button></div><pre class="of-minutes">${esc(r.minutes)}</pre>`;
                } else if (out && out.isConnected) out.textContent = 'تعذر بدء الاجتماع، راجع رسالة الخطأ أعلى الصفحة.';
                return;
            }
            if (f.hasAttribute('data-meeting')) {
                ev.preventDefault();
                const fd = new FormData(f), att = fd.getAll('att');
                if (att.length > 6) { toast('اختار 6 موظفين بحد أقصى للاجتماع الواحد.', true); return; }
                const question = String(fd.get('question') || '').trim();
                if (!question && !String(fd.get('items') || '').trim()) { toast('اكتب موضوع أو سؤال للاجتماع الأول.', true); return; }
                const btn = f.querySelector('[data-meeting-submit]');
                if (btn) { btn.disabled = true; btn.textContent = 'بنجهز الاجتماع...'; }
                const out = root.querySelector('#ofMinutes');
                if (out) out.textContent = 'بيتم تجهيز محضر الاجتماع وردود الموظفين...';
                const r = await act(() => api('/api/admin/office/meetings', {
                    title: fd.get('title'), attendees: att, question,
                    action_items: String(fd.get('items') || '').split('\n').map(x => x.trim()).filter(Boolean)
                }), x => 'اتحفظ المحضر: ' + x.tasks + ' بند شغل');
                if (btn && btn.isConnected) { btn.disabled = false; btn.textContent = 'ابدأ الاجتماع واحفظ المحضر'; }
                if (r) {
                    meetKeys = (r.attendees || att).slice(0, 6);
                    if (scene && typeof scene.setMeeting === 'function') scene.setMeeting(meetKeys);
                    if (out && out.isConnected) {
                        out.innerHTML = `<div class="of-meeting-playback"><button type="button" class="of-btn" data-play-meeting>🔊 استمع للاجتماع</button><button type="button" class="of-btn" data-stop-meeting>⏹ إيقاف الصوت</button><span class="of-muted">المحضر محفوظ. تقدر تقراه حتى لو الصوت مش متاح.</span></div><pre class="of-minutes">${esc(r.minutes)}</pre>`;
                        lastMeetingMinutes = r.minutes;
                    }
                    // Voice playback needs a direct tap on mobile; do not autoplay.
                } else if (out && out.isConnected) out.textContent = 'تعذر بدء الاجتماع. الرسالة الحمراء فوق فيها تفاصيل الخطأ.';
                return;
            }
            if (f.hasAttribute('data-exp')) {
                ev.preventDefault(); const fd = new FormData(f);
                if (await act(() => api('/api/admin/office/experiments', { employee: 'growth_head', name: fd.get('name'), a: fd.get('a'), b: fd.get('b'), hypothesis: fd.get('hypothesis') }), 'اتسجّلت')) growth();
                return;
            }
            if (f.hasAttribute('data-filter')) { ev.preventDefault(); const fd = new FormData(f); filt = { employee: fd.get('employee'), status: fd.get('status'), priority: fd.get('priority'), q: fd.get('q') }; return tasks(); }
            if (f.dataset.save) {
                ev.preventDefault(); const fd = new FormData(f);
                const body = { enabled: fd.get('enabled') ? 1 : 0, name: fd.get('name'), title: fd.get('title'), avatar: fd.get('avatar'), autonomy: fd.get('autonomy'), from: +fd.get('from'), to: +fd.get('to'), quota: +fd.get('quota'), responsibilities: fd.get('responsibilities') };
                const r = await act(() => api('/api/admin/office/employees/' + f.dataset.save, body), 'اتحفظ');
                if (r) { root.querySelector('#ofModal').hidden = true; await load(); }
            }
        });
    }

    window.OfficeAdmin = { init(panel) { P = panel; root = document.getElementById('officeRoot'); if (!root) return; bind(); load(); } };
})();
