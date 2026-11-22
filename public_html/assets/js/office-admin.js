/* Tourfecto - المكتب (/admin/office): أرضية الموظفين، لوحة المهام، اجتماع الصباح، الأداء الأسبوعي، وتفاصيل كل موظف */
(() => {
    'use strict';
    const esc = s => String(s ?? '').replace(/[&<>"']/g, c => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));
    let P, root, csrf = '', S = null, tab = 'floor', filt = { employee: '', status: 'open', priority: '', q: '' }, openEmp = null;
    const PRIO = { 1: ['عاجل', 'p1'], 2: ['عادي', 'p2'], 3: ['يستنى', 'p3'] };
    const RISK = { safe: 'آمن', outbound: 'بيبعت رسايل', cost: 'بتكلفة AI' };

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
        const tabs = [['floor', 'أرضية المكتب'], ['tasks', 'المهام'], ['morning', 'اجتماع الصباح'], ['scores', 'الأداء الأسبوعي']];
        root.innerHTML = `<div id="ofMsg" class="of-msg" hidden></div>
<nav class="of-tabs" role="tablist">${tabs.map(([k, v]) => `<button role="tab" class="of-tab${tab === k ? ' on' : ''}" data-tab="${k}">${v}</button>`).join('')}
<button class="of-btn" data-run title="يشغّل كل الموظفين دلوقتي (بيتجاهل ساعات الشغل بس مش الحصة اليومية)">شغّل المكتب دلوقتي</button></nav>
<div id="ofBody"></div><div id="ofModal" class="of-modal" hidden></div>`;
        if (tab === 'floor') floor();
        else if (tab === 'tasks') tasks();
        else if (tab === 'morning') morning();
        else scores();
    }

    // ---------------------------------------------------------------- الأرضية
    function floor() {
        const body = root.querySelector('#ofBody');
        const dec = S.morning.decisions_total;
        body.innerHTML = `<p class="of-sum">${esc(S.morning.summary)}${dec ? ` <button class="of-link" data-tab="morning">شوف القرارات</button>` : ''}</p>
<div class="of-grid">${S.floor.map(e => `<article class="of-card ${e.status}" data-emp="${esc(e.key)}">
  <header><span class="of-av">${esc(e.avatar)}</span><div><h3>${esc(e.name)}</h3><div class="of-muted">${esc(e.title)}</div></div>${pill(e.status_label, 's-' + e.status)}</header>
  <dl><div><dt>مهام النهارده</dt><dd>${e.today_created}</dd></div><div><dt>اتقفل</dt><dd>${e.today_done}</dd></div><div><dt>مفتوحة</dt><dd>${e.open}</dd></div><div><dt>درجة الأسبوع</dt><dd>${e.score === null ? '—' : e.score + '%'}</dd></div></dl>
  <footer><span class="of-muted">آخر نشاط: ${esc(when(e.last_activity))}</span>${e.waiting ? pill(e.waiting + ' مستنية موافقتك', 'warn') : ''}</footer>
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

    // ---------------------------------------------------------------- اجتماع الصباح
    function morning() {
        const m = S.morning, body = root.querySelector('#ofBody');
        body.innerHTML = `<p class="of-sum">${esc(m.summary)}</p>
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
        root.addEventListener('click', async ev => {
            const t = ev.target.closest('button,article,a'); if (!t) return;
            if (t.dataset.tab) { tab = t.dataset.tab; return render(); }
            if (t.hasAttribute('data-run')) { const r = await act(() => api('/api/admin/office/run', {}), x => 'اتشغّل المكتب'); if (r) { await load(); } return; }
            if (t.dataset.runEmp) { await act(() => api('/api/admin/office/run', { employee: t.dataset.runEmp }), 'اتشغّل'); return load(); }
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
        });
        root.addEventListener('submit', async ev => {
            const f = ev.target;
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
