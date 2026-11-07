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

    const go = async url => {
        if (busy) return;
        url = (url || '').trim(); if (!url) { toast('اكتبي لينك الموقع الأول', true); return; }
        busy = true; const out = root.querySelector('#scOut'), btn = root.querySelector('[data-go]'); btn.disabled = true;
        out.innerHTML = '<p class="dk-muted">⏳ بفتح الموقع وصفحات التواصل ومن نحن… (حتى 40 ثانية)</p>';
        try {
            const resp = await P.fetchJSON('/api/admin/outreach-desk/site-scan', { method: 'POST', headers: { 'Content-Type': 'application/json' }, body: JSON.stringify({ url, csrf_token: csrf }) });
            if (!resp?.success) throw new Error(resp?.error || 'حصلت مشكلة');
            last = resp.data; out.innerHTML = result(last); if (last.ok) saveHist(last.url);
        } catch (e) { out.innerHTML = `<p class="dk-msg bad">${esc(e.message)}</p>`; }
        finally { busy = false; btn.disabled = false; }
    };

    window.SiteScan = {
        init: (panel, token) => {
            P = panel; csrf = token || ''; root = document.getElementById('scanRoot'); if (!root || !P) return;
            root.innerHTML = form('');
            root.addEventListener('click', async e => {
                const t = e.target.closest('button'); if (!t) return;
                if (t.dataset.go !== undefined) return go(root.querySelector('[data-url]').value);
                if (t.dataset.h) { root.querySelector('[data-url]').value = t.dataset.h; return go(t.dataset.h); }
                if (t.dataset.copy) { toast(await copy(t.dataset.copy) ? 'اتنسخ ✅' : 'مقدرتش أنسخ', false); return; }
                if (t.dataset.copyAll !== undefined) { toast(await copy(root.querySelector('[data-summary]')?.value || '') ? 'اتنسخ الملخص ✅' : 'مقدرتش أنسخ', false); }
            });
            root.addEventListener('keydown', e => { if (e.key === 'Enter' && e.target.matches('[data-url]')) go(e.target.value); });
        },
    };
})();
