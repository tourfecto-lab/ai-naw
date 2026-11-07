/* Tourfecto - فحص موقع: لينك أي موقع ← بيانات التواصل (إيميل، تليفون، واتساب، سوشيال، عنوان) + احتياجات الموقع والخدمات المناسبة */
(() => {
    'use strict';
    const esc = s => String(s ?? '').replace(/[&<>"']/g, c => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));
    let P, root, csrf = '', busy = false, last = null;
    const HIST_KEY = 'siteScanHistory';
    const hist = () => { try { return JSON.parse(localStorage.getItem(HIST_KEY) || '[]'); } catch (e) { return []; } };
    const saveHist = u => { try { localStorage.setItem(HIST_KEY, JSON.stringify([u, ...hist().filter(x => x !== u)].slice(0, 8))); } catch (e) { /* التخزين اختياري */ } };
    const copy = async t => { try { await navigator.clipboard.writeText(t); return true; } catch (e) { return false; } };
    const toast = (m, bad) => { const el = root.querySelector('#scMsg'); if (!el) return; el.textContent = m; el.className = 'dk-msg' + (bad ? ' bad' : ''); el.hidden = !m; clearTimeout(toast.t); if (m) toast.t = setTimeout(() => { el.hidden = true; }, 2600); };
    const row = (label, value, copyText) => `<div class="dk-line"><span class="dk-label">${label}</span>${value}${copyText ? `<button class="dk-btn xs" data-copy="${esc(copyText)}">نسخ</button>` : ''}</div>`;

    const form = (url) => `<div id="scMsg" class="dk-msg bad" hidden></div>
        <section class="dk-top"><div class="dk-tip">اكتبي لينك أي موقع (مثلًا example.com) والفاحص يفتح الموقع وصفحات التواصل ومن نحن فيه ويطلّع بيانات التواصل واحتياجات الموقع. الفحص بياخد من 10 لـ 40 ثانية. <a href="/admin/outreach-desk">⬅ مكتب التواصل</a></div>
        <div class="dk-st-bar"><label style="flex:1;min-width:260px">لينك الموقع <input data-url dir="ltr" placeholder="https://example.com" value="${esc(url || '')}"></label>
            <button class="dk-btn primary" data-go>🔍 افحصي الموقع</button></div>
            ${hist().length ? `<div class="dk-fn-row">${hist().map(h => `<button class="dk-chip" data-h="${esc(h)}">${esc(h.replace(/^https?:\/\//, ''))}</button>`).join('')}</div>` : ''}</section>
        <section id="scOut"></section>`;

    const score = s => `<span class="dk-b ${s >= 70 ? 'green' : s >= 45 ? '' : 'hot'}">درجة الموقع ${s}/100</span>`;
    const yn = (v, t, f) => `<span class="dk-b ${v ? 'green' : ''}">${v ? '✅' : '❌'} ${v ? t : f}</span>`;

    const result = r => {
        if (!r.ok) return `<p class="dk-msg bad">${esc(r.error || 'مقدرتش أفحص الموقع')}</p>`;
        const c = r.contacts, t = r.tech;
        const emails = c.emails.length ? c.emails.map(e => `<div class="dk-line"><b dir="ltr">${esc(e.email)}</b> ${e.own_domain ? '<span class="dk-b green">من دومين الموقع</span>' : '<span class="dk-b">دومين تاني</span>'}${e.generic ? ' <span class="dk-b">عام (info/contact)</span>' : ' <span class="dk-b hot">شخصي</span>'}<button class="dk-btn xs" data-copy="${esc(e.email)}">نسخ</button><a class="dk-btn xs" href="mailto:${esc(e.email)}">✉️ ابعتي</a></div>`).join('') : '<p class="dk-muted">مالقيتش إيميل ظاهر في الصفحات (ممكن يكون مخفي في فورم أو صورة).</p>';
        const phones = c.phones.length ? c.phones.map(p => `<div class="dk-line"><b dir="ltr">${esc(p.display)}</b> ${p.verified ? '<span class="dk-b green">رقم مؤكد (لينك اتصال/واتساب)</span>' : '<span class="dk-b">مكتوب في الصفحة: راجعيه</span>'}<button class="dk-btn xs" data-copy="${esc(p.display)}">نسخ</button>${p.wa_link ? `<a class="dk-btn xs green" href="${esc(p.wa_link)}" target="_blank" rel="noopener noreferrer">💬 واتساب</a>` : ''}</div>`).join('') : '<p class="dk-muted">مالقيتش رقم تليفون ظاهر.</p>';
        const wa = c.whatsapp.length ? c.whatsapp.map(w => `<div class="dk-line"><b dir="ltr">${esc(w.number)}</b> <span class="dk-b green">زرار واتساب على الموقع</span><a class="dk-btn xs green" href="${esc(w.link)}" target="_blank" rel="noopener noreferrer">💬 افتحي الشات</a></div>`).join('') : '';
        const social = c.social.length ? c.social.map(s => `<div class="dk-line"><span class="dk-label">${esc(s.label)}</span><a href="${esc(s.url)}" target="_blank" rel="noopener noreferrer" dir="ltr">${esc(s.url.replace(/^https?:\/\/(www\.)?/, ''))}</a></div>`).join('') : '<p class="dk-muted">مفيش روابط سوشيال ميديا على الموقع.</p>';
        const gaps = r.gaps.length ? `<ul>${r.gaps.map(g => `<li>${esc(g.text)} <small class="dk-muted">(أهمية ${g.severity}/10)</small></li>`).join('')}</ul>` : '<p class="dk-muted">مفيش نواقص واضحة في الفحص.</p>';
        const needs = r.needs.length ? r.needs.map(n => `<div class="dk-line"><span class="dk-b ${n.score >= 100 ? 'hot' : ''}">${esc(n.label)}</span> ${esc(n.service)} <small class="dk-muted">(${n.count} ${n.count === 1 ? 'نقطة' : 'نقاط'})</small></div>`).join('') : '';
        const summary = [`الموقع: ${r.url}`, r.name ? `الاسم: ${r.name}` : '', ...c.emails.slice(0, 3).map(e => 'إيميل: ' + e.email), ...c.phones.slice(0, 3).map(p => 'تليفون: ' + p.display), ...c.social.map(s => s.label + ': ' + s.url), c.address ? 'العنوان: ' + c.address : '', `الدرجة: ${r.score}/100`, 'النواقص: ' + (r.gaps.map(g => g.text).join(' | ') || 'لا يوجد')].filter(Boolean).join('\n');
        return `<article class="dk-card open"><div class="dk-head"><h3>${esc(r.name || r.domain)}</h3> <a href="${esc(r.url)}" target="_blank" rel="noopener noreferrer" dir="ltr">${esc(r.url)}</a> ${score(r.score)} <small class="dk-muted">فحصت ${r.pages_scanned} صفحات</small>
            <button class="dk-btn xs" data-copy-all="1">📋 نسخ الملخص</button></div>
            ${r.description ? `<p class="dk-muted">${esc(r.description)}</p>` : ''}
            <div class="dk-body"><div class="dk-col"><h3>📞 بيانات التواصل</h3>
                <div class="dk-label">✉️ الإيميلات</div>${emails}<div class="dk-label">📱 التليفونات</div>${phones}${wa ? '<div class="dk-label">💬 واتساب</div>' + wa : ''}
                <div class="dk-label">🌐 السوشيال ميديا</div>${social}
                ${c.address ? row('📍 العنوان', esc(c.address), c.address) : ''}${c.maps ? row('🗺️ الخريطة', `<a href="${esc(c.maps)}" target="_blank" rel="noopener noreferrer">فتح على جوجل ماب</a>`) : ''}
                ${row('📝 فورم تواصل', c.contact_form ? '<span class="dk-b green">موجود</span>' : '<span class="dk-b">مش موجود</span>')}${c.contact_page ? row('📄 صفحة التواصل', `<a href="${esc(c.contact_page)}" target="_blank" rel="noopener noreferrer" dir="ltr">${esc(c.contact_page)}</a>`) : ''}</div>
            <div class="dk-col"><h3>🧭 احتياجات الموقع</h3>${needs ? '<div class="dk-label">الخدمات المناسبة من Tourfecto (الأهم الأول)</div>' + needs : ''}
                <div class="dk-label">اللي لقيناه ناقص</div>${gaps}
                <div class="dk-label">تفاصيل تقنية</div><div class="dk-tagrow">${yn(t.https, 'HTTPS', 'من غير HTTPS')} ${yn(t.mobile, 'متوافق مع الموبايل', 'مش متوافق مع الموبايل')} ${yn(t.booking_engine || t.payments, 'فيه حجز/دفع', 'مفيش حجز ودفع')} ${yn(t.whatsapp_widget || t.chat_widget, 'فيه واتساب/شات', 'مفيش واتساب/شات')} ${yn(t.meta_pixel, 'Meta Pixel', 'من غير Meta Pixel')} ${yn(t.google_tag, 'Google Analytics', 'من غير Google Analytics')} ${yn(t.blog, 'فيه مدونة', 'مفيش مدونة')} ${yn(t.sitemap, 'Sitemap', 'مفيش Sitemap')}
                    <span class="dk-b">⏱ تحميل ${esc(t.load_s)} ث</span> <span class="dk-b">🌐 لغات: ${t.languages.length ? esc(t.languages.join(', ')) : 'غير محددة'}</span>${t.copyright_year ? ` <span class="dk-b">© ${esc(t.copyright_year)}</span>` : ''}</div></div></div>
            <textarea hidden data-summary>${esc(summary)}</textarea></article>`;
    };


    // ===== رسالة تواصل جاهزة: واتساب (نفس رسالة المكتب) + إيميل تسويق فوري =====
    let prep = null, confirmMail = false;
    const post = async (path, body) => {
        const resp = await P.fetchJSON(path, { method: 'POST', headers: { 'Content-Type': 'application/json' }, body: JSON.stringify({ ...body, csrf_token: csrf }) });
        if (!resp?.success) throw new Error(resp?.error || resp?.message || 'حصلت مشكلة');
        return resp.data;
    };
    const composer = r => {
        const c = r.contacts;
        const emails = c.emails.map(e => `<option value="${esc(e.email)}">${esc(e.email)}${e.own_domain ? '' : ' (دومين تاني)'}</option>`).join('');
        const phones = c.phones.map(p => `<option value="${esc(p.wa_link ? '+' + p.digits : p.display)}">${esc(p.display)}${p.wa_link ? '' : ' (من غير كود دولة)'}</option>`).join('');
        return `<article class="dk-card open" id="scCompose"><div class="dk-head"><h3>✉️ رسالة تواصل جاهزة للشركة دي</h3></div>
            <div style="padding:12px 16px">
            <p class="dk-muted">بنحفظ الموقع كشركة في مكتب التواصل، نفحصه بنفس فحص المكتب، ونجهّز نفس رسالة واتساب الرسمية (بنتايج الفحص ولينك التقرير المجاني) ورسالة إيميل مصمّمة زي إيميل التسويق. مفيش حاجة بتتبعت قبل ما تدوسي إرسال.</p>
            <div class="dk-st-bar"><label style="flex:1;min-width:220px">إيميل الشركة ${emails ? `<select data-p-email dir="ltr">${emails}</select>` : '<input data-p-email dir="ltr" placeholder="اكتبي إيميل (اختياري)">'}</label>
                <label style="flex:1;min-width:200px">رقم واتساب الشركة ${phones ? `<select data-p-phone dir="ltr">${phones}</select>` : '<input data-p-phone dir="ltr" placeholder="+20 100 000 0000">'}</label>
                <button class="dk-btn primary" data-prepare>📝 جهّزي الرسالة</button></div>
            <div id="scPrep"></div></div></article>`;
    };
    const prepared = () => {
        const p = prep; if (!p) return '';
        const st = p.state || {};
        const warn = st.desk_by ? `<p class="dk-msg bad">⚠️ الشركة دي اتبعتلها ${esc(st.desk_by)} قبل كده، راجعي قبل ما تبعتي.</p>` : '';
        const wa = `<div class="dk-label">💬 رسالة واتساب ${p.wa.phone ? `<span class="dk-b green" dir="ltr">${esc(p.wa.phone)}</span>` : '<span class="dk-b hot">مفيش رقم واتساب صالح</span>'}</div>
            <textarea data-wa-text rows="15" style="width:100%;min-height:260px" dir="auto">${esc(p.message)}</textarea>
            <div class="dk-fn-row"><button class="dk-btn primary" data-wa-send ${p.wa.digits ? '' : 'disabled'}>💬 افتحي واتساب بالرسالة</button>
                <button class="dk-btn" data-copy-text>📋 نسخ الرسالة</button>
                <button class="dk-btn" data-wa-second>🔁 رسالة الخدمات (بعد ما يردّوا)</button>
                <a class="dk-btn" href="${esc(p.report_url)}" target="_blank" rel="noopener noreferrer">📄 شوفي التقرير</a></div>`;
        const m = p.email;
        const mail = !m ? '<div class="dk-label">✉️ إيميل</div><p class="dk-muted">مفيش إيميل للشركة دي: اختاري أو اكتبي إيميل وجهّزي تاني.</p>'
            : `<div class="dk-label">✉️ إيميل تسويق إلى <b dir="ltr">${esc(m.to)}</b></div>
            ${m.sent ? '<p class="dk-msg bad">اتبعتلها إيميل قبل كده' + (m.sent_at ? ' (' + esc(m.sent_at) + ')' : '') + '.</p>' : ''}
            <label>عنوان الإيميل <input data-subject style="width:100%" value="${esc(m.subject)}"></label>
            <details style="margin:8px 0"><summary>👁 معاينة الإيميل</summary><iframe sandbox="" srcdoc="${esc(m.html)}" style="width:100%;height:520px;border:1px solid #444;border-radius:8px;background:#fff"></iframe></details>
            <div class="dk-fn-row"><button class="dk-btn ${confirmMail ? 'hot' : 'primary'}" data-mail-send ${m.sent ? 'disabled' : ''}>${confirmMail ? '✅ تأكيد: ابعتي الإيميل دلوقتي' : '✉️ ابعتي الإيميل فورًا'}</button>${confirmMail ? '<button class="dk-btn" data-mail-cancel>إلغاء</button>' : ''}</div>
            <p class="dk-muted">الإيميل بيتبعت من إعدادات تسويق المنصة، فيه لينك إلغاء اشتراك وتتبّع فتح التقرير، ومفيش رسايل متابعة بتتبعت لوحدها بعده.</p>`;
        return `${warn}${wa}${mail}`;
    };
    const paintPrep = () => { const el = root.querySelector('#scPrep'); if (el) el.innerHTML = prepared(); };
    const doPrepare = async (btn, force) => {
        if (!last?.ok) return;
        const em = root.querySelector('[data-p-email]')?.value || '', ph = root.querySelector('[data-p-phone]')?.value || '';
        btn.disabled = true; const el = root.querySelector('#scPrep'); el.innerHTML = '<p class="dk-muted">⏳ بحفظ الشركة وبفحصها وبجهّز الرسالة… (حتى دقيقة)</p>';
        try { prep = await post('/api/admin/outreach-desk/site-scan/prepare', { url: last.url, name: last.name || last.domain, email: em, phone: ph, force_customer: force ? '1' : '' }); confirmMail = false; paintPrep(); }
        catch (e) { el.innerHTML = `<p class="dk-msg bad">${esc(e.message)}</p>` + (/ابعتي برضو/.test(e.message) ? '<button class="dk-btn hot" data-force>ابعتي برضو (تجهيز الرسالة)</button>' : ''); }
        finally { btn.disabled = false; }
    };
    const doWa = async () => {
        const ta = root.querySelector('[data-wa-text]'); const text = (ta?.value || '').trim();
        if (!prep?.wa?.digits || !text) return;
        let url = 'https://wa.me/' + prep.wa.digits + '?text=' + encodeURIComponent(text), tooLong = false;
        if (url.length > 20000) { url = 'https://wa.me/' + prep.wa.digits; tooLong = true; await copy(text); }
        window.open(url, '_blank', 'noopener');
        try { await post('/api/admin/outreach-desk/leads/' + prep.lead_id + '/action', { action: 'contacted', note: 'من صفحة فحص موقع' }); toast(tooLong ? 'الرسالة طويلة: اتنسخت، الصقيها في الشات. واتسجّلت في المرسول لهم ✅' : 'اتسجّلت في المرسول لهم ✅', false); }
        catch (e) { toast(e.message, true); }
    };
    const doMail = async btn => {
        if (!confirmMail) { confirmMail = true; paintPrep(); return; }
        btn.disabled = true;
        try { const r = await post('/api/admin/outreach-desk/site-scan/send-email', { lead_id: prep.lead_id, subject: root.querySelector('[data-subject]')?.value || '' }); prep.email.sent = true; prep.email.sent_at = 'دلوقتي'; confirmMail = false; paintPrep(); toast('الإيميل اتبعت إلى ' + r.to + ' ✅', false); }
        catch (e) { confirmMail = false; paintPrep(); toast(e.message, true); }
    };

    const go = async url => {
        if (busy) return;
        url = (url || '').trim(); if (!url) { toast('اكتبي لينك الموقع الأول', true); return; }
        busy = true; const out = root.querySelector('#scOut'), btn = root.querySelector('[data-go]'); btn.disabled = true;
        out.innerHTML = '<p class="dk-muted">⏳ بفتح الموقع وصفحات التواصل ومن نحن… (حتى 40 ثانية)</p>';
        try {
            const resp = await P.fetchJSON('/api/admin/outreach-desk/site-scan', { method: 'POST', headers: { 'Content-Type': 'application/json' }, body: JSON.stringify({ url, csrf_token: csrf }) });
            if (!resp?.success) throw new Error(resp?.error || 'حصلت مشكلة');
            last = resp.data; prep = null; confirmMail = false; out.innerHTML = result(last) + (last.ok ? composer(last) : ''); if (last.ok) { saveHist(last.url); const pb = root.querySelector('[data-prepare]'); if (pb) doPrepare(pb); }
        } catch (e) { out.innerHTML = `<p class="dk-msg bad">${esc(e.message)}</p>`; }
        finally { busy = false; btn.disabled = false; }
    };

    window.SiteScan = {
        init: (panel, token) => {
            P = panel; csrf = token || ''; root = document.getElementById('scanRoot'); if (!root || !P) return;
            root.innerHTML = form('');
            root.addEventListener('click', async e => {
                const t = e.target.closest('button'); if (!t) return;
                if (t.dataset.prepare !== undefined) return doPrepare(t);
                if (t.dataset.force !== undefined) return doPrepare(root.querySelector('[data-prepare]'), true);
                if (t.dataset.waSend !== undefined) return doWa();
                if (t.dataset.copyText !== undefined) { toast(await copy(root.querySelector('[data-wa-text]')?.value || '') ? 'اتنسخت الرسالة ✅' : 'مقدرتش أنسخ', false); return; }
                if (t.dataset.waSecond !== undefined) { const ta = root.querySelector('[data-wa-text]'); if (ta && prep) { const first = ta.value === prep.message; ta.value = first ? prep.message2 : prep.message; t.textContent = first ? '↩️ رجّعي الرسالة الأولى' : '🔁 رسالة الخدمات (بعد ما يردّوا)'; } return; }
                if (t.dataset.mailSend !== undefined) return doMail(t);
                if (t.dataset.mailCancel !== undefined) { confirmMail = false; paintPrep(); return; }
                if (t.dataset.go !== undefined) return go(root.querySelector('[data-url]').value);
                if (t.dataset.h) { root.querySelector('[data-url]').value = t.dataset.h; return go(t.dataset.h); }
                if (t.dataset.copy) { toast(await copy(t.dataset.copy) ? 'اتنسخ ✅' : 'مقدرتش أنسخ', false); return; }
                if (t.dataset.copyAll !== undefined) { toast(await copy(root.querySelector('[data-summary]')?.value || '') ? 'اتنسخ الملخص ✅' : 'مقدرتش أنسخ', false); }
            });
            root.addEventListener('keydown', e => { if (e.key === 'Enter' && e.target.matches('[data-url]')) go(e.target.value); });
        },
    };
})();
