/* Tourfecto - المرسول لهم: كل شركة اتبعتلها واتساب، حسب اليوم. الموظف بيشوف اللي بعتهم هو، ومالك المنصة بيشوف الكل ومين بعت */
(() => {
    'use strict';
    const esc = s => String(s ?? '').replace(/[&<>"']/g, c => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));
    const num = n => Number(n || 0).toLocaleString('en');
    const ymd = d => d.getFullYear() + '-' + String(d.getMonth() + 1).padStart(2, '0') + '-' + String(d.getDate()).padStart(2, '0');
    const addDays = (d, n) => { const x = new Date(d); x.setDate(x.getDate() + n); return x; };
    const KIND = { first: 'أول رسالة', followup: 'متابعة' };
    const ACTIONS = [
        ['contacted', '✅ بعتّ تاني'], ['replied', '💬 ردّوا'], ['interested', '🔥 مهتمين'], ['trial', '🧪 جرّبوا المنصة'], ['subscribed', '🎉 اشتركوا'],
        ['call_back', '⏰ أكلمهم تاني'], ['not_interested', '🚫 مش مهتمين'], ['wrong_number', '📵 الرقم غلط'],
    ];
    const RESULT_CLS = { replied: 'green', interested: 'green', trial: 'green', subscribed: 'green', not_interested: 'dim', wrong_number: 'dim' };
    const RESULT_LABEL = { contacted: 'اتبعتلها', replied: 'ردّت', interested: 'مهتمة', trial: 'جرّبت المنصة', subscribed: 'اشتركت', call_back: 'هنكلمها تاني', not_interested: 'مش مهتمة', wrong_number: 'الرقم غلط' };
    let P, root, data = null, busy = false, csrf = '', canManage = false, lostReasons = {}, openRow = null, sortKey = 'at', sortDir = -1, onlyNoReply = false;
    const today = () => ymd(new Date());
    const f = { from: today(), to: today(), staff_id: '', country: '', q: '' };
    const SORT_LABEL = { at: 'الوقت', company: 'الشركة', result: 'النتيجة' };
    const sortItems = items => {
        const v = x => sortKey === 'company' ? (x.company || '') : sortKey === 'result' ? (x.result_label || '') : x.at;
        return [...items].sort((a, b) => v(a) < v(b) ? -sortDir : v(a) > v(b) ? sortDir : 0);
    };

    const api = async (url, body) => {
        const r = await P.fetchJSON(url, body ? { method: 'POST', headers: { 'Content-Type': 'application/json' }, body: JSON.stringify({ ...body, csrf_token: csrf }) } : undefined);
        if (!r?.success) throw new Error(r?.error || 'حصلت مشكلة');
        return r.data;
    };
    const toast = (msg, bad) => {
        const el = root.querySelector('#snMsg'); if (!el) return;
        el.textContent = msg; el.className = 'dk-msg' + (bad ? ' bad' : ''); el.hidden = !msg;
        clearTimeout(toast.t); if (msg) toast.t = setTimeout(() => { el.hidden = true; }, bad ? 9000 : 2600);
    };
    const dayLabel = d => {
        const t = new Date(d + 'T00:00:00'), diff = Math.round((new Date(today() + 'T00:00:00') - t) / 86400000);
        const name = t.toLocaleDateString('ar-EG', { weekday: 'long', day: 'numeric', month: 'long' });
        return (diff === 0 ? 'اليوم · ' : diff === 1 ? 'أمس · ' : '') + name;
    };
    const presets = () => {
        const t = new Date();
        return [['اليوم', today(), today()], ['أمس', ymd(addDays(t, -1)), ymd(addDays(t, -1))], ['آخر 7 أيام', ymd(addDays(t, -6)), today()], ['آخر 30 يوم', ymd(addDays(t, -29)), today()]];
    };

    const actPanel = x => {
        const reasonOpts = Object.entries(lostReasons).map(([k, l]) => `<option value="${k}" ${x.reason === k ? 'selected' : ''}>${esc(l)}</option>`).join('');
        return `<div class="dk-result"><div class="dk-phone"><b dir="ltr">${esc(x.phone_intl || x.phone)}</b>${x.phone_intl ? `<a class="dk-btn green" href="https://wa.me/${esc(x.phone_intl.replace('+', ''))}" target="_blank" rel="noopener noreferrer">💬 افتح واتساب</a>` : ''}</div>
            <div class="dk-actions">${ACTIONS.map(([k, l]) => `<button class="dk-btn ${x.result === k ? 'on' : ''}" data-sn-act="${k}">${l}</button>`).join('')}</div>
            <select class="dk-reason" data-sn-reason ${x.result === 'not_interested' ? '' : 'hidden'}><option value="">سبب الرفض…</option>${reasonOpts}</select>
            <input class="dk-note" data-sn-note placeholder="ملاحظة" maxlength="500" value="${esc(x.note || '')}">
            <button class="dk-btn primary" data-sn-asst="${x.lead_id}">🤖 اسألي المساعد عن الشركة دي (ارفعي سكرين ردّهم)</button>
            <label class="dk-followup-l">📅 موعد متابعة مخصّص (اختياري)<input type="datetime-local" data-sn-followup value="${x.followup_at ? esc(String(x.followup_at).replace(' ', 'T').slice(0, 16)) : ''}"></label></div>`;
    };
    const sortTh = (key, label) => `<th class="dk-sortable" data-sort="${key}">${label}${sortKey === key ? (sortDir === 1 ? ' ▲' : ' ▼') : ''}</th>`;
    const dayTable = (day, all) => {
        const items = sortItems(onlyNoReply ? day.items.filter(x => !x.result || x.result === 'contacted') : day.items);
        if (!items.length) return '';
        return `<section class="dk-day"><h3>${esc(dayLabel(day.date))} <small>(${num(items.length)} ${items.length === day.count ? 'رسالة' : 'من ' + num(day.count)})</small></h3>
        <div class="dk-scroll"><table class="dk-tbl"><thead><tr>${sortTh('at', 'الوقت')}${sortTh('company', 'الشركة')}<th>البلد</th><th>الرقم</th>${all ? '<th>مين بعت</th>' : ''}<th>النوع</th>${sortTh('result', 'النتيجة')}<th>ملاحظة</th><th>تفاصيل</th><th></th></tr></thead><tbody>
        ${items.map(x => `<tr data-row="${x.lead_id}"><td data-l="الوقت">${esc(x.at)}</td><td data-l="الشركة"><b>${esc(x.company)}</b>${x.tag ? ` <span class="dk-b tag">🏷️ ${esc(x.tag)}</span>` : ''}</td><td data-l="البلد">${esc([x.country, x.city].filter(Boolean).join(' · '))}</td><td data-l="الرقم" dir="ltr">${esc(x.phone)}</td>${all ? `<td data-l="مين بعت">${esc(x.staff)}</td>` : ''}
            <td data-l="النوع"><span class="dk-b ${x.kind === 'followup' ? 'hot' : ''}">${KIND[x.kind]}</span></td><td data-l="النتيجة">${x.result && x.result !== 'contacted' ? `<span class="dk-b ${RESULT_CLS[x.result] || ''}">${esc(x.result_label)}</span>` : '<span class="dk-muted">لسه من غير رد</span>'}</td>
            <td data-l="ملاحظة">${esc(x.note)}</td><td data-l="تفاصيل" class="dk-sm">${x.email_step > 0 ? 'اتبعتلها إيميل ' + x.email_step : 'من غير إيميل'}${x.report_viewed ? ' · فتحت التقرير' : ''} · <a href="${esc(x.report_url)}" target="_blank" rel="noopener noreferrer">التقرير ↗</a></td>
            <td><button class="dk-btn xs" data-lead-all="${x.lead_id}">📋 بيانات</button> ${x.report_viewed ? `<button class="dk-btn xs green" data-follow-up="${x.lead_id}">📨 رسالة المتابعة</button> ` : ""}<button class="dk-btn xs" data-sn-toggle="${x.lead_id}">▾ تسجيل نتيجة</button></td></tr>
            <tr class="dk-act-row" data-act-row="${x.lead_id}" ${openRow === x.lead_id ? '' : 'hidden'}><td colspan="20">${actPanel(x)}</td></tr>`).join('')}
        </tbody></table></div></section>`;
    };

    const render = () => {
        const all = !!data.all, countries = [...new Set(data.days.flatMap(d => d.items.map(i => i.country)).filter(Boolean))].sort();
        const pre = presets().map(([l, a, b]) => `<button class="dk-tab ${f.from === a && f.to === b ? 'on' : ''}" data-preset="${a}|${b}">${l}</button>`).join('');
        const staffSel = all ? `<label>الموظف <select data-f="staff_id"><option value="">الكل</option>${data.staff.map(s => `<option value="${s.staff_id}" ${String(f.staff_id) === String(s.staff_id) ? 'selected' : ''}>${esc(s.name)}</option>`).join('')}</select></label>` : '';
        const chips = all && data.by_staff.length > 1 ? `<div class="dk-fn-row">${data.by_staff.map(s => `<button class="dk-chip ${String(f.staff_id) === String(s.staff_id) ? 'on' : ''}" data-staff="${s.staff_id}">${esc(s.name)} <b>${num(s.count)}</b></button>`).join('')}</div>` : '';
        root.innerHTML = `<div id="snMsg" class="dk-msg bad" hidden></div>
            <section class="dk-top"><div class="dk-tip">${all ? 'كل رسايل الواتساب اللي اتبعتت من كل الموظفين، حسب اليوم.' : 'الشركات اللي بعتّها على واتساب، حسب اليوم.'} <a href="/admin/outreach-desk">⬅ رجوع لمكتب التواصل</a></div>
                <div class="dk-bar"><div class="dk-tabs">${pre}</div></div>
                <div class="dk-st-bar"><label>من <input type="date" data-f="from" value="${esc(f.from)}"></label><label>إلى <input type="date" data-f="to" value="${esc(f.to)}"></label>${staffSel}
                    <label>البلد <select data-f="country"><option value="">الكل</option>${countries.map(c => `<option value="${esc(c)}" ${f.country === c ? 'selected' : ''}>${esc(c)}</option>`).join('')}</select></label>
                    <label>بحث <input data-f="q" placeholder="اسم الشركة أو الرقم أو الملاحظة" value="${esc(f.q)}"></label>
                    <button class="dk-chip ${onlyNoReply ? 'on' : ''}" data-only-noreply>📵 لسه من غير رد بس</button>
                    ${all ? '<button class="dk-btn" data-export>⬇️ تصدير CSV</button>' : ''}</div>
                <div class="dk-fn-row"><div class="dk-fn"><b>${num(data.total)}</b><span>رسالة في الفترة دي</span></div><div class="dk-fn"><b>${num(data.days.length)}</b><span>يوم فيه إرسال</span></div></div>${chips}</section>
            ${data.truncated ? '<p class="dk-msg bad">النتايج كتير: بتظهر آخر 2000 رسالة. الفترة أو الموظف يتضيّقوا للتفاصيل الباقية.</p>' : ''}
            <section class="dk-list">${(() => { const h = data.days.map(d => dayTable(d, all)).join(''); return h ? h : `<p class="dk-empty">${onlyNoReply ? 'كل الشركات ردّت أو اتسجّلت عليها نتيجة 🎉' : 'مفيش رسايل اتبعتت في الفترة دي.'}</p>`; })()}</section>`;
    };

    const csv = () => {
        const rows = [['التاريخ', 'الوقت', 'الموظف', 'الشركة', 'البلد', 'المدينة', 'الرقم', 'النوع', 'النتيجة', 'ملاحظة']];
        data.days.forEach(d => d.items.forEach(x => rows.push([d.date, x.at, x.staff, x.company, x.country, x.city, x.phone, KIND[x.kind], x.result_label, x.note])));
        const text = rows.map(r => r.map(v => '"' + String(v ?? '').replace(/"/g, '""') + '"').join(',')).join('\r\n');
        const a = document.createElement('a'); a.href = URL.createObjectURL(new Blob(['﻿' + text], { type: 'text/csv;charset=utf-8' })); a.download = `sent-${f.from}_${f.to}.csv`; document.body.appendChild(a); a.click(); a.remove();
    };

    const load = async () => {
        if (busy) return; busy = true;
        try {
            const q = new URLSearchParams({ from: f.from, to: f.to, staff_id: f.staff_id, country: f.country, q: f.q });
            data = await api('/api/admin/outreach-desk/sent?' + q.toString());
            f.from = data.from; f.to = data.to; csrf = data.csrf_token || csrf; canManage = !!data.can_manage; lostReasons = data.lost_reasons || lostReasons;
            render();
        } catch (e) { const m = root.querySelector('#snMsg'); if (m) { m.textContent = e.message; m.hidden = false; } else root.innerHTML = `<p class="dk-msg bad">${esc(e.message)}</p>`; }
        finally { busy = false; }
    };

    const findItem = id => { for (const d of data.days) { const x = d.items.find(i => i.lead_id === id); if (x) return x; } return null; };
    const mark = async (id, action, note, reason, followupAt) => {
        const r = await api('/api/admin/outreach-desk/leads/' + id + '/action', { action, note, reason: reason || '', followup_at: followupAt || '' });
        const x = findItem(id); if (!x) return;
        x.result = r.action || ''; x.result_label = r.action ? (RESULT_LABEL[r.action] || r.action) : ''; x.note = r.note || ''; x.reason = r.reason || null; x.followup_at = r.followup_at || null;
        openRow = id; render();
        toast('اتسجّل ✅');
    };
    // المساعد الذكي لشركة واحدة: سكرين ردّها (أو كلامها) -> ملخص + ردّ مقترح، والتسجيل على الشركة بعد مراجعة الموظفة
    const asst = { el: null, id: 0, label: '', context: '', history: [], result: null, pasted: null };
    const asstRender = () => {
        const r = asst.result;
        const thread = asst.history.length ? `<div class="dk-asst-thread">${asst.history.map(t => `<div class="dk-asst-msg ${t.role}">${t.role === 'assistant' ? '🤖 ' : '🙋 '}${esc(t.text)}</div>`).join('')}</div>` : '';
        asst.el.innerHTML = `<div class="dk-modal-box"><button class="dk-btn" data-a-close>✕ إغلاق</button>
            <h2>🤖 المساعد الذكي</h2><p class="dk-b">📌 عن شركة: ${esc(asst.label)}</p>
            <p class="dk-muted">ارفعي (أو الصقي Ctrl+V) سكرين ردّ الشركة على واتساب، والمساعد يقراه ويقترح الردّ بنفس لغتهم. هو بيقترح بس، إنتِ اللي بتبعتي وبتسجّلي.</p>
            ${thread}
            <div class="dk-comp"><textarea class="dk-msgbox" data-a-msg rows="3" placeholder="اكتبي اللي قالوه، أو سيبيها فاضية لو هترفعي سكرين بس"></textarea>
            <label class="dk-btn">📷 رفع سكرين الشات<input type="file" accept="image/*" hidden data-a-img></label><span class="dk-muted" data-a-imgname></span>
            <button class="dk-btn primary" data-a-send>📨 ابعتي للمساعد</button></div>
            <p class="dk-cam-msg" data-a-status hidden></p>
            ${r ? `<div class="dk-comp dk-asst-result"><div class="dk-line"><span class="dk-label">📝 ملخص</span>${esc(r.summary || '—')}</div>
                <div class="dk-label">💬 الردّ المقترح</div><textarea class="dk-msgbox" rows="5" readonly data-a-reply>${esc(r.suggested_reply || '')}</textarea>
                <div class="dk-actions"><button class="dk-btn primary" data-a-copy>📋 نسخ الردّ</button>
                <button class="dk-btn" data-a-log="replied">📌 سجّلي «ردّوا» بالملخص</button><button class="dk-btn" data-a-log="interested">🔥 سجّلي «مهتمين»</button></div></div>` : ''}</div>`;
    };
    const openAsst = async id => {
        const x = findItem(id); if (!x) return;
        if (!asst.el) {
            asst.el = document.createElement('div'); asst.el.className = 'dk-modal'; asst.el.dir = 'rtl'; document.body.appendChild(asst.el);
            const status = (m, bad) => { const el = asst.el.querySelector('[data-a-status]'); if (!el) return; el.textContent = m; el.hidden = !m; el.classList.toggle('bad', !!bad); };
            asst.el.addEventListener('change', e => { if (e.target.dataset.aImg !== undefined) { asst.pasted = null; const n = asst.el.querySelector('[data-a-imgname]'); if (n) n.textContent = e.target.files[0] ? '📎 ' + e.target.files[0].name : ''; } });
            asst.el.addEventListener('paste', e => {
                const it = [...(e.clipboardData?.items || [])].find(i => i.type.startsWith('image/')); if (!it) return;
                asst.pasted = it.getAsFile(); const n = asst.el.querySelector('[data-a-imgname]'); if (n) n.textContent = '📎 صورة ملصوقة'; e.preventDefault();
            });
            asst.el.addEventListener('click', async e => {
                const t = e.target.closest('button'); if (!t) return;
                if (t.dataset.aClose !== undefined) { asst.el.hidden = true; return; }
                if (t.dataset.aCopy !== undefined) { const v = asst.el.querySelector('[data-a-reply]').value; try { await navigator.clipboard.writeText(v); toast('اتنسخ الردّ ✅'); } catch (err) { asst.el.querySelector('[data-a-reply]').select(); toast('اتحدد النص: انسخيه بإيدك', true); } return; }
                if (t.dataset.aLog) {
                    t.disabled = true;
                    try { await mark(asst.id, t.dataset.aLog, (asst.result?.summary || '').slice(0, 500), '', ''); asst.el.hidden = true; } catch (err) { status(err.message, true); } finally { t.disabled = false; }
                    return;
                }
                if (t.dataset.aSend !== undefined) {
                    const msg = asst.el.querySelector('[data-a-msg]').value, file = asst.pasted || asst.el.querySelector('[data-a-img]').files?.[0];
                    if (!msg.trim() && !file) { status('اكتبي حاجة أو ارفعي سكرين الأول', true); return; }
                    t.disabled = true; status('⏳ المساعد بيقرا…');
                    const fd = new FormData(); fd.append('message', msg); fd.append('csrf_token', csrf); fd.append('lead_id', asst.id); fd.append('lead_context', asst.context); if (file) fd.append('image', file, file.name || 'screen.png');
                    try {
                        const resp = await fetch('/api/admin/outreach-desk/assistant', { method: 'POST', body: fd, credentials: 'same-origin', headers: { 'X-CSRF-Token': csrf } });
                        const r = await resp.json().catch(() => null);
                        if (!r?.success) throw new Error(r?.error || 'المساعد مقدرش يرد');
                        asst.history.push({ role: 'user', text: msg.trim() || '[سكرين مرفق]' }, { role: 'assistant', text: r.data.suggested_reply || '' });
                        asst.result = r.data; asst.pasted = null; asstRender();
                    } catch (err) { status(err.message, true); } finally { t.disabled = false; }
                }
            });
        }
        asst.id = id; asst.label = x.company + ' · ' + (x.phone_intl || x.phone); asst.result = null; asst.history = []; asst.pasted = null;
        asst.context = ['الاسم: ' + x.company, x.country ? 'البلد: ' + x.country : '', x.note ? 'آخر ملاحظة: ' + x.note : '', x.result_label ? 'آخر نتيجة: ' + x.result_label : '', 'اتبعتلها واتساب برسالة فيها لينك تقرير مجاني عن موقعها'].filter(Boolean).join('\n');
        asstRender(); asst.el.hidden = false;
        try { const r = await api('/api/admin/outreach-desk/leads/' + id + '/assistant-history'); if (asst.id === id && (r.history || []).length) { asst.history = r.history.map(h => ({ role: h.role, text: h.text })); asstRender(); } } catch (err) { /* من غير سجل قديم */ }
    };
    const bind = () => {
        root.addEventListener('click', async e => {
            const ab = e.target.closest('[data-sn-asst]'); if (ab) return openAsst(Number(ab.dataset.snAsst));
            const th = e.target.closest('[data-sort]');
            if (th) { if (sortKey === th.dataset.sort) sortDir = -sortDir; else { sortKey = th.dataset.sort; sortDir = -1; } return render(); }
            const t = e.target.closest('button'); if (!t) return;
            if (t.dataset.onlyNoreply !== undefined) { onlyNoReply = !onlyNoReply; return render(); }
            if (t.dataset.leadAll !== undefined) { window.TFLeadDetail.open(Number(t.dataset.leadAll)); return; }
            if (t.dataset.followUp !== undefined) { window.TFLeadDetail.followUp(Number(t.dataset.followUp)); return; }
            if (t.dataset.snToggle !== undefined) { const id = Number(t.dataset.snToggle); openRow = openRow === id ? null : id; return render(); }
            if (t.dataset.snAct) {
                const action = t.dataset.snAct, row = t.closest('[data-act-row]'), id = Number(row.dataset.actRow);
                const note = row.querySelector('[data-sn-note]')?.value || '', followupAt = (row.querySelector('[data-sn-followup]')?.value || '').replace('T', ' ');
                let reason = '';
                if (action === 'not_interested') {
                    const sel = row.querySelector('[data-sn-reason]');
                    if (sel.hidden) { sel.hidden = false; toast('اختاري سبب الرفض وبعدين دوسي تاني', true); return; }
                    reason = sel.value;
                    if (!reason) { toast('لازم تختاري سبب الرفض', true); return; }
                }
                t.disabled = true;
                try { await mark(id, action, note, reason, followupAt); } catch (err) { toast(err.message, true); } finally { t.disabled = false; }
                return;
            }
            if (t.dataset.preset) { [f.from, f.to] = t.dataset.preset.split('|'); return load(); }
            if (t.dataset.staff !== undefined) { f.staff_id = String(f.staff_id) === t.dataset.staff ? '' : t.dataset.staff; return load(); }
            if (t.dataset.export !== undefined) return csv();
        });
        let timer;
        root.addEventListener('change', e => { const k = e.target.dataset.f; if (!k || k === 'q') return; f[k] = e.target.value; load(); });
        root.addEventListener('input', e => {
            if (e.target.dataset.f !== 'q') return;
            f.q = e.target.value.trim(); clearTimeout(timer);
            timer = setTimeout(async () => { await load(); const q = root.querySelector('[data-f="q"]'); if (q) { q.focus(); q.setSelectionRange(q.value.length, q.value.length); } }, 350);
        });
    };

    window.OutreachSent = {
        init: async panel => {
            P = panel; root = document.getElementById('sentRoot'); if (!root || !P) return;
            bind(); await load();
            setInterval(() => { if (!document.hidden && f.to === today()) load(); }, 30000); // اليوم الحالي بيتحدّث لوحده
        },
    };
})();
