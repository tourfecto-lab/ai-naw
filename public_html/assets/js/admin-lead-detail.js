/* Tourfecto - نافذة «كل بيانات الشركة»: مشتركة بين تسويق المنصة ومكتب التواصل والمرسول لهم.
   window.TFLeadDetail.open(id) بتفتح نافذة بكل اللي النظام عارفه عن الشركة (السحب، فحص الموقع، جوجل، المقارنة، الرسايل، السجل).
   المحتوى بيتعرض جوه iframe عشان أي نص جاي من موقع الشركة يفضل معزول. */
(() => {
    'use strict';
    if (window.TFLeadDetail) return;
    const esc = s => String(s ?? '').replace(/[&<>"']/g, c => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));
    const LBL = {
        company: 'الاسم', email: 'الإيميل', phone: 'التليفون', website: 'الموقع', domain: 'الدومين', city: 'المدينة', country: 'الدولة', category: 'النشاط', rating: 'التقييم', reviews: 'عدد التقييمات',
        maps_url: 'رابط الخريطة', language: 'اللغة', status: 'الحالة', step: 'رقم آخر رسالة', source: 'المصدر', track: 'المسار الأساسي', track2: 'المسار التاني', score: 'الدرجة', priority: 'الأولوية',
        approved: 'متوافق عليها', created_at: 'اتضافت', scanned_at: 'آخر فحص', last_sent_at: 'آخر إرسال', next_send_at: 'الإرسال الجاي', report_views: 'مرات فتح التقرير', report_viewed_at: 'أول فتح للتقرير',
        whatsapp_at: 'ضغطت واتساب', clicked_at: 'ضغطت اللينك', notes: 'ملاحظات', desk_action: 'آخر تواصل يدوي', desk_note: 'ملاحظة التواصل', desk_tag: 'تصنيف',
        title: 'عنوان الصفحة', meta_description: 'وصف جوجل', h1: 'العنوان الرئيسي', https: 'HTTPS', load_ms: 'سرعة الفتح (مللي ثانية)', sitemap: 'Sitemap', pages: 'صفحات اتفحصت', whatsapp: 'زر واتساب', viewport: 'مناسب للموبايل',
        found: 'لقيناها على جوجل', hours: 'مواعيد العمل', gaps: 'النواقص', bench: 'المقارنة بالمنافسين', google: 'جوجل', site: 'فحص الموقع', audit: 'الفحص', ta: 'TripAdvisor', ranking: 'الترتيب', photos: 'الصور', award: 'جايزة', negative: 'تقييمات سلبية',
        median_reviews: 'متوسط التقييمات عند المنافسين', avg_rating: 'متوسط تقييمهم', top: 'أقوى المنافسين', total: 'الإجمالي', at: 'وقت الفحص', site_status: 'حالة الموقع',
        booking_engine: 'نظام حجز', payments: 'دفع أونلاين', chat_widget: 'شات على الموقع', meta_pixel: 'Meta Pixel', google_tag: 'Google Tag', blog: 'مدونة', contact_form: 'فورم تواصل', social: 'السوشيال',
        images: 'عدد الصور', images_no_alt: 'صور من غير وصف', langs: 'لغات الموقع', schema: 'Schema', address: 'العنوان', sender: 'الصندوق', to_email: 'المستلم', subject: 'العنوان', sent_at: 'وقت الإرسال', error: 'الخطأ'
    };
    const kv = (val, depth = 0) => {
        if (val === null || val === undefined || val === '') return '<span class="m">—</span>';
        if (typeof val === 'boolean') return val ? 'نعم' : 'لا';
        if (typeof val !== 'object') { const s = String(val); return esc(s.length > 400 ? s.slice(0, 400) + '…' : s); }
        const items = Array.isArray(val) ? val.map((x, i) => [i + 1, x]) : Object.entries(val);
        if (!items.length) return '<span class="m">—</span>';
        if (depth > 3) return '<span class="m">' + esc(JSON.stringify(val).slice(0, 300)) + '</span>';
        return '<table>' + items.map(([k, x]) => `<tr><th>${esc(Array.isArray(val) ? k : (LBL[k] || k))}</th><td>${kv(x, depth + 1)}</td></tr>`).join('') + '</table>';
    };
    const page = (r, trackName) => {
        const l = r.lead, d = r.data || {};
        const { site, audit, ta, ...rest } = d;
        const sec = (title, body) => `<h3>${title}</h3>${body}`;
        return `<!doctype html><meta charset="utf-8"><body dir="rtl" style="font:14px/1.6 system-ui,Tahoma,sans-serif;margin:12px;color:#1a2233;background:#fff"><style>h3{margin:18px 0 6px;font-size:15px;border-bottom:1px solid #dde3ee;padding-bottom:4px}table{border-collapse:collapse;width:100%}th,td{border:1px solid #e3e8f2;padding:4px 8px;text-align:right;vertical-align:top}th{background:#f5f7fb;width:34%;font-weight:600}table table{margin:-4px}.m{color:#8a94a8}</style>`
            + sec('بيانات الشركة (اللي اتسحب والمسجّل)', kv(l))
            + (r.needs && r.needs.length ? sec('الاحتياجات اللي طلعت من الفحص', kv(r.needs.map(n => ({ المسار: trackName(n.track), الدرجة: n.score, تفاصيل: n.facts })))) : '')
            + (audit ? sec('نتيجة الفحص (النواقص، جوجل، المقارنة بالمنافسين)', kv(audit)) : sec('نتيجة الفحص', '<span class="m">لسه ماتفحصتش</span>'))
            + (site ? sec('فحص الموقع', kv(site)) : '')
            + (ta && Object.keys(ta).length ? sec('بيانات TripAdvisor', kv(ta)) : '')
            + (Object.keys(rest).length ? sec('بيانات تانية', kv(rest)) : '')
            + sec('الرسايل اللي اتبعتت (' + (r.messages || []).length + ')', (r.messages || []).length ? kv(r.messages) : '<span class="m">لسه مفيش</span>')
            + sec('سجل النشاط', (r.timeline || []).length ? kv(r.timeline.map(e => ({ الوقت: e.at, الحدث: (e.icon || '') + ' ' + e.text, بواسطة: e.by }))) : '<span class="m">لسه مفيش</span>');
    };
    let dlg;
    const ensure = () => {
        if (dlg) return dlg;
        dlg = document.createElement('dialog');
        dlg.id = 'tfLeadDlg';
        dlg.setAttribute('dir', 'rtl');
        dlg.style.cssText = 'width:min(960px,96vw);height:min(86vh,900px);padding:0;border:1px solid #cfd6e4;border-radius:12px;overflow:hidden;background:#fff;color:#1a2233';
        dlg.innerHTML = '<div style="display:flex;align-items:center;justify-content:space-between;padding:10px 14px;border-bottom:1px solid #e3e8f2"><b data-t style="font-size:16px"></b><button type="button" data-x style="cursor:pointer;padding:4px 12px;border:1px solid #cfd6e4;border-radius:8px;background:#f5f7fb">إغلاق</button></div><iframe data-f style="border:0;width:100%;height:calc(100% - 50px)" title="بيانات الشركة"></iframe>';
        dlg.addEventListener('click', e => { if (e.target === dlg || e.target.closest('[data-x]')) dlg.close(); });
        document.body.appendChild(dlg);
        return dlg;
    };
    const open = async (id, trackName = t => t || '—') => {
        const el = ensure();
        el.querySelector('[data-t]').textContent = 'بيحمّل…';
        el.querySelector('[data-f]').srcdoc = '';
        if (!el.open) { if (el.showModal) el.showModal(); else el.setAttribute('open', ''); }
        try {
            const F = window.Panel && window.Panel.fetchJSON;
            const r = F ? await F('/api/admin/growth/leads/' + Number(id)) : await (await fetch('/api/admin/growth/leads/' + Number(id), { credentials: 'same-origin' })).json();
            if (!r || !r.success) throw new Error((r && r.error) || 'حصلت مشكلة');
            el.querySelector('[data-t]').textContent = r.data.lead.company || 'الشركة';
            el.querySelector('[data-f]').srcdoc = page(r.data, trackName);
        } catch (e) {
            el.querySelector('[data-t]').textContent = 'تعذر التحميل';
            el.querySelector('[data-f]').srcdoc = '<body dir="rtl" style="font:14px system-ui;margin:16px">' + esc(e.message || 'حصلت مشكلة') + '</body>';
        }
    };
    // ---- رسالة المتابعة لشركة فتحت التقرير: الرسالة جاهزة (تتعدّل)، نسخ، واتساب بالرسالة، إيميل بالرسالة
    let fdlg;
    const followUp = async id => {
        if (!fdlg) {
            fdlg = document.createElement('dialog');
            fdlg.setAttribute('dir', 'rtl');
            fdlg.style.cssText = 'width:min(640px,94vw);padding:16px;border:1px solid #cfd6e4;border-radius:12px;background:#fff;color:#1a2233';
            fdlg.addEventListener('click', e => { if (e.target === fdlg || e.target.closest('[data-x]')) fdlg.close(); });
            document.body.appendChild(fdlg);
        }
        fdlg.innerHTML = '<p>بيحمّل…</p>';
        if (!fdlg.open) { if (fdlg.showModal) fdlg.showModal(); else fdlg.setAttribute('open', ''); }
        try {
            const F = window.Panel && window.Panel.fetchJSON;
            const r = F ? await F('/api/admin/growth/leads/' + Number(id) + '/follow-up') : await (await fetch('/api/admin/growth/leads/' + Number(id) + '/follow-up', { credentials: 'same-origin' })).json();
            if (!r || !r.success) throw new Error((r && r.error) || 'حصلت مشكلة');
            const d = r.data;
            const btn = 'display:inline-block;padding:7px 14px;border-radius:8px;border:1px solid #cfd6e4;background:#f5f7fb;color:#1a2233;text-decoration:none;cursor:pointer;font:inherit;margin:0 0 6px 6px';
            const green = 'display:inline-block;padding:7px 14px;border-radius:8px;border:1px solid #16a34a;background:#16a34a;color:#fff;text-decoration:none;cursor:pointer;font:inherit;margin:0 0 6px 6px';
            fdlg.innerHTML = `<div style="display:flex;justify-content:space-between;align-items:center;margin-bottom:8px"><b style="font-size:16px">📨 رسالة المتابعة لـ ${esc(d.company)}</b><button type="button" data-x style="${btn}">إغلاق</button></div>
<p style="margin:0 0 8px;color:#5b667a;font-size:13px">${d.viewed ? '👀 فتحت التقرير ' + (d.views || 1) + ' مرة' + (d.last_at ? ' · آخر مرة ' + esc(String(d.last_at).slice(0, 16)) : '') : 'لسه مافتحتش التقرير'}${d.phone ? ' · 📞 <span dir="ltr">' + esc(d.phone) + '</span>' : ''}${d.email ? ' · ✉️ <span dir="ltr">' + esc(d.email) + '</span>' : ''}</p>
<textarea data-m rows="7" style="width:100%;box-sizing:border-box;padding:10px;border:1px solid #cfd6e4;border-radius:8px;font:inherit;line-height:1.7">${esc(d.message)}</textarea>
<p style="margin:6px 0 10px;color:#5b667a;font-size:12px">الرسالة بتتعدّل قبل الإرسال. زرار واتساب بيفتح الرسالة الأصلية، فانسخي المعدّلة وابعتيها بنفسك لو غيّرتي فيها.</p>
<div>${d.phone ? `<button type="button" data-send style="${green}" title="بيبعت من رقم واتساب المنصة الرسمي من غير ما يفتح واتساب برّه">📤 ابعت من واتساب المنصة</button>` : ''}<button type="button" data-copy style="${btn}">📋 نسخ الرسالة</button>${d.wa_url ? `<a href="${esc(d.wa_url)}" target="_blank" rel="noopener noreferrer" style="${btn}">💬 افتح واتساب برّه (تطبيق/ويب)</a>` : ''}${d.mailto ? `<a href="${esc(d.mailto)}" style="${btn}">✉️ افتح إيميل بالرسالة</a>` : ''}${!d.wa_url && !d.mailto ? '<span style="color:#b45309">مفيش رقم ولا إيميل للشركة دي.</span>' : ''}</div>
<p data-st style="margin:8px 0 0;font-size:13px;line-height:1.7" hidden></p>`;
            const sendBtn = fdlg.querySelector('[data-send]');
            if (sendBtn) {
                const st = fdlg.querySelector('[data-st]');
                sendBtn.addEventListener('click', async e => {
                    const b = e.currentTarget;
                    // تأكيد بضغطتين (متصفح التطبيق بيلغي confirm())
                    if (b.dataset.armed !== '1') { b.dataset.armed = '1'; b.dataset.orig = b.textContent; b.textContent = 'اضغطي تاني للتأكيد: هتتبعت لـ ' + d.company; setTimeout(() => { if (b.dataset.armed === '1') { delete b.dataset.armed; b.textContent = b.dataset.orig; } }, 6000); return; }
                    delete b.dataset.armed; b.disabled = true; b.textContent = '⏳ بيتبعت…'; st.hidden = false; st.style.color = '#5b667a'; st.textContent = '';
                    try {
                        const F = window.Panel && window.Panel.fetchJSON;
                        const r = await F('/api/admin/growth/leads/' + Number(id) + '/whatsapp-send', { method: 'POST', headers: { 'Content-Type': 'application/json' }, body: JSON.stringify({ message: fdlg.querySelector('[data-m]').value }) });
                        if (!r || !r.success) throw new Error((r && (r.error || r.message)) || 'حصلت مشكلة');
                        b.textContent = '✅ اتبعتت من واتساب المنصة'; st.style.color = '#16a34a';
                        st.textContent = r.data && r.data.via === 'template' ? 'اتبعتت بقالب متوافق عليه. أي رد منهم هيوصل في الوارد والبوت يكمّل.' : 'اتبعتت. أي رد منهم هيوصل في الوارد والبوت يكمّل.';
                    } catch (err) {
                        b.disabled = false; b.textContent = b.dataset.orig || '📤 ابعت من واتساب المنصة'; st.style.color = '#b45309'; st.textContent = err.message || 'حصلت مشكلة';
                    }
                });
            }
            fdlg.querySelector('[data-copy]').addEventListener('click', async e => {
                const ta = fdlg.querySelector('[data-m]');
                try { await navigator.clipboard.writeText(ta.value); } catch (x) { ta.select(); document.execCommand('copy'); }
                e.target.textContent = '✅ اتنسخت';
            });
        } catch (e) {
            fdlg.innerHTML = '<p>' + esc(e.message || 'حصلت مشكلة') + '</p><button type="button" data-x>إغلاق</button>';
        }
    };
    window.TFLeadDetail = { open, followUp };
})();
