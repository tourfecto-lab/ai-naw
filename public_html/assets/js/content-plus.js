/* موافقة وتحويل المحتوى: معاينة + موافقة + جدولة، تحويل لمسودات نصية، ترجمة، قائمة المقالات اللي محتاجة تحديث، وكود نموذج النشرة. */
(function () {
    const root = document.getElementById('cplus');
    if (!root || !window.Panel) return;
    const P = window.Panel;
    const ar = (document.documentElement.lang || 'ar').toLowerCase().startsWith('ar');
    const t = (a, e) => (ar ? a : e);
    const esc = s => String(s == null ? '' : s).replace(/[&<>"']/g, c => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));
    const sel = document.getElementById('cplusSite');
    const body = document.getElementById('cplusBody');
    const jh = { 'Content-Type': 'application/json' };
    const get = p => P.fetchJSON('/api/content-plus' + p);
    const post = (p, d) => P.fetchJSON('/api/content-plus' + p, { method: 'POST', headers: jh, body: JSON.stringify(d || {}) });
    let D = null, decay = null, openId = Number(new URLSearchParams(location.search).get('article')) || 0;

    const STATE = {
        draft: ['', t('مسودة — محتاج موافقة', 'Draft — needs approval')],
        approved: ['green', t('اتوافق عليه', 'Approved')],
        needs_reapproval: ['red', t('اتعدّل بعد الموافقة — وافق تاني', 'Edited after approval — approve again')],
        scheduled: ['blue', t('مجدول', 'Scheduled')],
        published: ['green', t('اتنشر', 'Published')],
    };
    const KIND = { social_post: t('بوست سوشيال', 'Social post'), newsletter: t('فقرة للنشرة', 'Newsletter blurb'), video_script: t('سكريبت فيديو 60 ثانية', '60-second video script') };

    async function load() {
        body.innerHTML = '<div class="p-loading-row">…</div>';
        const [a, d] = await Promise.all([get('/articles/' + sel.value), get('/decay/' + sel.value)]);
        D = a && a.success ? a.data : null;
        decay = d && d.success ? d.data : null;
        render();
    }

    function render() {
        if (!D) { body.innerHTML = `<div class="p-card" style="padding:16px">${t('تعذر التحميل', 'Could not load')}</div>`; return; }
        const list = D.items.length ? D.items.map(card).join('') : `<div class="p-card" style="padding:20px"><b>${t('مفيش مقالات جاهزة لسه', 'No finished articles yet')}</b><p class="p-cell-muted">${t('أول ما مقال يتكتب هتلاقيه هنا عشان توافق عليه وتجدوله.', 'Once an article is written it appears here so you can approve and schedule it.')}</p></div>`;
        body.innerHTML = list + decayHtml() + signupHtml();
        if (openId) { const el = body.querySelector(`[data-id="${openId}"]`); if (el) el.scrollIntoView({ block: 'center' }); }
    }

    function card(a) {
        const w = a.workflow, st = STATE[w.state] || STATE.draft;
        const langs = Object.entries(D.languages).filter(([c]) => c !== String(a.lang).slice(0, 2).toLowerCase());
        const canSchedule = w.approved && a.status !== 'scheduled' && a.status !== 'published';
        return `<article class="p-card" data-id="${a.id}" style="padding:16px;margin-bottom:12px">
            <div style="display:flex;gap:10px;flex-wrap:wrap;align-items:center;justify-content:space-between">
                <h3 dir="auto" style="margin:0;font-size:16px">${esc(a.title)} ${a.translation_of ? `<small class="p-cell-muted">(${t('ترجمة', 'translation')} · ${esc(a.lang)})</small>` : ''}</h3>
                <span class="ccal-st ${st[0]}">${st[1]}</span></div>
            <p class="p-cell-muted" style="margin:6px 0">${a.words} ${t('كلمة', 'words')} · ${esc(a.lang)}${w.scheduled_at ? ` · 📅 ${esc(w.scheduled_at)}` : ''}${w.will_be_held ? ` · ⚠️ ${t('اتعدّل بعد الموافقة وهيتوقف النشر', 'edited after approval; publishing will be held')}` : ''}</p>
            ${a.error ? `<p class="ccal-err">${esc(a.error)}</p>` : ''}
            <div style="display:flex;gap:8px;flex-wrap:wrap;margin-top:8px">
                <button class="p-btn outline xs" data-act="preview">👁 ${t('معاينة', 'Preview')}</button>
                ${a.status === 'published' ? (a.url ? `<a class="p-btn outline xs" href="${esc(a.url)}" target="_blank" rel="noopener">${t('افتح', 'Open')} ↗</a>` : '') :
                  a.status === 'scheduled' ? `<button class="p-btn outline xs" data-act="cancel">${t('إلغاء الجدولة', 'Cancel schedule')}</button>` :
                  (w.approved ? `<button class="p-btn ghost xs" data-act="revoke">${t('سحب الموافقة', 'Withdraw approval')}</button>` : `<button class="p-btn primary xs" data-act="approve">✅ ${t('وافق', 'Approve')}</button>`)}
                ${canSchedule ? `<input type="datetime-local" data-when class="p-input" style="width:auto"><button class="p-btn primary xs" data-act="schedule">📅 ${t('جدول', 'Schedule')}</button>` : ''}
                <button class="p-btn outline xs" data-act="drafts">✨ ${t('حوّله لبوست/نشرة/فيديو', 'Repurpose')}</button>
                ${a.translation_of ? '' : `<button class="p-btn outline xs" data-act="tr-open">🌍 ${t('ترجمة', 'Translate')}</button>`}
            </div>
            <div data-panel="${a.id}" ${openId === a.id ? '' : 'hidden'} style="margin-top:12px">
                <div data-tr hidden><p class="p-cell-muted">${t(`اختار لحد ${D.max_languages} لغات (كل لغة بتتحسب مقال من باقتك). الترجمة مسودة منفصلة ومش بتتنشر لوحدها.`, `Pick up to ${D.max_languages} languages (each counts as one article from your plan). Each is a separate draft and is never published automatically.`)}</p>
                    <div style="display:flex;gap:10px;flex-wrap:wrap">${langs.map(([c, n]) => `<label><input type="checkbox" data-lang value="${esc(c)}"> ${esc(n)}</label>`).join('')}</div>
                    <button class="p-btn primary xs" data-act="translate" style="margin-top:8px">${t('ترجم', 'Translate')}</button></div>
                <div data-out></div></div>
        </article>`;
    }

    function decayHtml() {
        let h = `<h3 style="margin:22px 0 8px">📉 ${t('مقالات محتاجة تحديث', 'Articles that need a refresh')}</h3>`;
        if (!decay) return h + `<div class="p-card" style="padding:14px">${t('تعذر التحميل', 'Could not load')}</div>`;
        if (!decay.total_published) return h + `<div class="p-card" style="padding:14px"><span class="p-cell-muted">${t('لسه مفيش مقالات منشورة على الموقع ده.', 'No published articles on this site yet.')}</span></div>`;
        if (!decay.items.length) return h + `<div class="p-card" style="padding:14px">✅ ${t('مفيش مقال ترتيبه نازل دلوقتي.', 'No article is losing ranking right now.')}${decay.has_data ? '' : ` <span class="p-cell-muted">${t('(لسه مفيش بيانات ترتيب كفاية — اتابع كلماتك من «الكلمات وترتيبك».)', '(Not enough ranking data yet — track your keywords under “Keywords and rankings”.)')}</span>`}</div>`;
        return h + decay.items.map(i => `<div class="p-card" style="padding:12px;margin-bottom:8px"><b dir="auto">${esc(i.title)}</b> <small class="p-cell-muted">${i.reason === 'rank' ? t('الترتيب', 'ranking') : i.reason === 'clicks' ? t('الزيارات', 'clicks') : t('العمر', 'age')}</small>
            <p style="margin:6px 0 0">💡 ${esc(i.suggestion)}</p>${i.url ? `<a href="${esc(i.url)}" target="_blank" rel="noopener" class="p-cell-muted">${t('افتح المقال', 'Open article')} ↗</a>` : ''}</div>`).join('');
    }

    function signupHtml() {
        if (!D.blog) return '';
        return `<h3 style="margin:22px 0 8px">✉️ ${t('نموذج اشتراك النشرة', 'Newsletter signup box')}</h3>
            <div class="p-card" style="padding:14px"><p class="p-cell-muted">${t('بيظهر تلقائي تحت كل مقال في مدونتك على Tourfecto. وعشان تحطه في أي صفحة تانية انسخ الكود ده (من غير أي سكربت خارجي). المشترك بيوصله إيميل تأكيد وبيتسجل في قائمة «Blog subscribers».', 'It shows automatically under every article on your Tourfecto blog. To place it on any other page copy this code (no third-party script). Subscribers get a confirmation email and are saved in the “Blog subscribers” list.')}</p>
            <textarea readonly rows="6" style="width:100%;font-family:monospace;font-size:12px" dir="ltr" onclick="this.select()">${esc(D.blog.embed)}</textarea></div>`;
    }

    function drafts(list) {
        if (!list.length) return '';
        return list.map(d => `<div class="p-card" style="padding:10px;margin-top:8px"><b>${esc(KIND[d.kind] || d.kind)}</b>${d.stale ? ` <small class="p-cell-muted">(${t('المقال اتعدّل بعد التوليد', 'article changed since')})</small>` : ''}
            <pre dir="auto" style="white-space:pre-wrap;margin:6px 0 0;font:inherit">${esc(d.body)}</pre></div>`).join('') + `<p class="p-cell-muted">${t('مسودات نصية بس — ماتنشرتش ولا اتبعتت لأي حتة.', 'Text drafts only — nothing was posted or sent.')}</p>`;
    }

    body.addEventListener('click', async e => {
        const btn = e.target.closest('[data-act]');
        if (!btn) return;
        const cardEl = btn.closest('[data-id]');
        const id = Number(cardEl.dataset.id);
        const panel = cardEl.querySelector('[data-panel]');
        const out = cardEl.querySelector('[data-out]');
        const act = btn.dataset.act;
        const done = (res, reload) => {
            if (res && res.success) { P.toast(res.message || 'OK', 'success'); if (reload) { openId = id; return load(); } }
            else P.toast((res && res.error) || t('حصل خطأ', 'Something went wrong'), 'error');
        };
        if (act === 'tr-open') { panel.hidden = false; cardEl.querySelector('[data-tr]').hidden = false; return; }
        btn.disabled = true;
        try {
            if (act === 'preview') {
                const r = await get('/article/' + id + '/preview');
                if (!r.success) return done(r);
                panel.hidden = false;
                out.innerHTML = `<h4 dir="auto">${esc(r.data.title)}</h4><p class="p-cell-muted" dir="auto">${esc(r.data.meta)}</p><iframe sandbox title="preview" style="width:100%;height:420px;border:1px solid #e2e8f0;border-radius:8px;background:#fff" srcdoc="${esc('<base target="_blank"><body dir="auto" style="font:16px/1.7 system-ui;padding:12px">' + r.data.html + '</body>')}"></iframe>`;
            } else if (act === 'approve') done(await post('/article/' + id + '/approve'), true);
            else if (act === 'revoke') done(await post('/article/' + id + '/revoke'), true);
            else if (act === 'cancel') done(await P.fetchJSON('/api/ai/article/' + id + '/schedule/cancel', { method: 'POST', headers: jh, body: '{}' }), true);
            else if (act === 'schedule') {
                const v = cardEl.querySelector('[data-when]').value;
                if (!v) { P.toast(t('اختار تاريخ ووقت', 'Pick a date and time'), 'error'); return; }
                done(await P.fetchJSON('/api/ai/article/' + id + '/schedule', { method: 'POST', headers: jh, body: JSON.stringify({ scheduled_at: v.replace('T', ' ') + ':00', website_id: Number(sel.value) }) }), true);
            } else if (act === 'drafts') {
                panel.hidden = false;
                const cur = await get('/article/' + id);
                out.innerHTML = cur.success && cur.data.drafts.length ? drafts(cur.data.drafts) : '';
                if (!cur.success || !cur.data.drafts.length || confirm(t('تعمل مسودات جديدة؟ ده بيخصم من باقتك.', 'Generate new drafts? This uses your plan.'))) {
                    out.innerHTML = `<p class="p-cell-muted">…</p>`;
                    const r = await post('/article/' + id + '/repurpose');
                    if (r.success) { P.toast(r.message, 'success'); out.innerHTML = drafts(r.data.drafts); } else { P.toast(r.error, 'error'); out.innerHTML = ''; }
                }
            } else if (act === 'translate') {
                const langs = [...cardEl.querySelectorAll('[data-lang]:checked')].map(x => x.value);
                if (!langs.length) { P.toast(t('اختار لغة', 'Pick a language'), 'error'); return; }
                if (langs.length > D.max_languages) { P.toast(t('أقصى حد 3 لغات', 'At most 3 languages'), 'error'); return; }
                out.innerHTML = `<p class="p-cell-muted">${t('بنترجم… ممكن ياخد دقيقة', 'Translating… may take a minute')}</p>`;
                const r = await post('/article/' + id + '/translate', { languages: langs });
                done(r, !!(r && r.success));
            }
        } finally { btn.disabled = false; }
    });

    sel.addEventListener('change', () => { openId = 0; load(); });
    load();
})();
