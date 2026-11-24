/* Tourfecto - مكتب التواصل (فريق المبيعات): شركات كل دولة بأرقامها والرسالة جاهزة للنسخ */
(() => {
    'use strict';
    const esc = s => String(s ?? '').replace(/[&<>"']/g, c => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));
    const COUNTRY = {
        EG: 'مصر', TR: 'تركيا', AE: 'الإمارات', SA: 'السعودية', JO: 'الأردن', MA: 'المغرب', TN: 'تونس', OM: 'عُمان', QA: 'قطر', KW: 'الكويت', BH: 'البحرين', LB: 'لبنان', IQ: 'العراق',
        GR: 'اليونان', CY: 'قبرص', IT: 'إيطاليا', ES: 'إسبانيا', PT: 'البرتغال', FR: 'فرنسا', DE: 'ألمانيا', NL: 'هولندا', GB: 'بريطانيا', US: 'أمريكا', IN: 'الهند', TH: 'تايلاند', ZA: 'جنوب أفريقيا',
    };
    const flag = c => /^[A-Z]{2}$/.test(c) ? String.fromCodePoint(...[...c].map(x => 0x1F1E6 + x.charCodeAt(0) - 65)) : '🌐';
    const countryName = c => c === '?' || !c ? 'دولة مش معروفة' : (COUNTRY[c] || c);
    const LANG = { ar: 'عربي', en: 'English', tr: 'Türkçe' };
    const VIEWS = [['todo', 'لسه ماتواصلتش', 'todo'], ['opened', '👀 فتحوا التقرير', 'opened'], ['followup', '⏰ محتاجة متابعة', 'followup'], ['contacted', 'اتواصلت', 'contacted'], ['hot', 'ردّوا / مهتمين', 'hot'], ['won', '🎉 جرّبوا / اشتركوا', 'won'], ['closed', 'اتقفلت', 'closed'], ['weak', 'رسالتها ضعيفة (مخفية)', 'weak'], ['all', 'الكل', null]];
    const ACTIONS = [
        ['contacted', '✅ بعتّ على واتساب', 'تم الإرسال على واتساب'], ['replied', '💬 ردّوا', 'ردّوا'], ['interested', '🔥 مهتمين', 'مهتمين'],
        ['trial', '🧪 جرّبوا المنصة', 'جرّبوا المنصة'], ['subscribed', '🎉 اشتركوا', 'اشتركوا'],
        ['call_back', '⏰ أكلمهم تاني', 'هكلمهم تاني'], ['not_interested', '🚫 مش مهتمين', 'مش مهتمين'], ['wrong_number', '📵 الرقم غلط', 'الرقم غلط'],
    ];
    const ACTION_LABEL = Object.fromEntries(ACTIONS.map(([k, , l]) => [k, l]));
    const BUCKET = { contacted: 'contacted', call_back: 'contacted', replied: 'hot', interested: 'hot', trial: 'hot', subscribed: 'hot', not_interested: 'closed', wrong_number: 'closed' };
    const STATUS = { new: 'جديدة', no_email: 'من غير إيميل', contacted: 'اتبعتلها إيميل', finished: 'خلصت رسايل الإيميل', replied: 'ردّت', interested: 'مهتمة', signed_up: 'سجّلت في المنصة 🎉', unsubscribed: 'ألغت الاشتراك', bounced: 'الإيميل راجع', paused: 'متوقفة' };

    const TIERS = [['', 'كل الأولويات'], ['high', '🔥 عالية'], ['medium', 'متوسطة'], ['low', 'منخفضة'], ['top100', '⭐ أفضل 100']];
    const TIER_BADGE = { high: ['🔥 أولوية عالية', 'hot'], medium: ['أولوية متوسطة', ''], low: ['أولوية منخفضة', 'dim'] };
    const num = n => Number(n || 0).toLocaleString('en');
    let suAlerts = [], dkTab = null, signups = [], signupsAll = false, P, root, csrf = '', state = { country: '', view: 'todo', tier: '', q: '', page: 1 }, counts = [], tiers = {}, rows = [], total = 0, pages = 1, funnel = null, funnelFor = null, me = {}, staffName = '', onboardingBlocked = false, lostReasons = {}, canSeeTeam = false, teamStats = null, teamLoaded = false, DESK_TAGS = [];

    // بطاقة الفحص: الأسطر المش معروفة بتبان «لسه ماتفحصش» عشان الموظفة تفرّق بين «مفيش» و«ماعرفناش»
    const scorecard = r => {
        const sc = r.scorecard || {}, out = [];
        const g = sc.google || {}, a = sc.tripadvisor || {}, w = sc.website || {};
        out.push(['🗺️', 'جوجل ماب', g.status === 'found' && g.rating != null ? `⭐ ${Number(g.rating).toFixed(1)} (${num(g.reviews)} تقييم)${g.hours === false ? ' · مواعيد العمل مش مكتوبة' : ''}` : (g.status === 'missing' ? '❌ مالقيناش ملف للشركة' : null), g.status === 'missing' ? 'bad' : '']);
        out.push(['✈️', 'تريب أدفايزر', a.status === 'found' && a.rating != null ? `⭐ ${Number(a.rating).toFixed(1)} (${num(a.reviews)} تقييم)${a.ranking ? ' · ' + esc(a.ranking) : ''}${a.award ? ' 🏆' : ''}` : (a.status === 'linked' ? '✅ صفحتهم مربوطة بالموقع (التقييم مش معروف)' : (a.status === 'missing' ? 'مش مربوطة بالموقع' : null)), '', a.url]);
        [['facebook', '📘', 'فيسبوك'], ['instagram', '📸', 'إنستجرام']].forEach(([k, icon, name]) => {
            const s = sc[k] || {};
            out.push([icon, name, s.status === 'linked' ? '✅ مربوط بالموقع' : (s.status === 'missing' ? '❌ مش مربوط بالموقع' : (s.status === 'placeholder' ? '⚠️ الرابط على موقعهم افتراضي (مش صفحتهم)' : null)), s.status === 'missing' || s.status === 'placeholder' ? 'bad' : '', s.url, k, s.activity]);
        });
        const webTxt = w.status === 'ok' ? `شغّال${w.score != null ? ' · الدرجة ' + w.score + '/100' : ''}${w.https === false ? ' · من غير HTTPS' : ''}${w.mobile === false ? ' · مش متوافق مع الموبايل' : ''}` : (w.status === 'down' ? '❌ مش بيفتح' : (w.status === 'none' ? '❌ مفيش موقع' : null));
        out.push(['🌐', 'الموقع', webTxt, w.status === 'down' || w.status === 'none' ? 'bad' : '']);
        // السيو: «ناقص» بس لو الفحص أثبت إنه ناقص (مش بنقول مفيش سيو لموقع عليه سيو)
        const seo = r.seo || {}, parts = { title: 'عنوان الصفحة', description: 'وصف جوجل', h1: 'H1', schema: 'Schema', sitemap: 'خريطة الموقع', blog: 'مدونة', alt: 'وصف الصور' };
        const seoTxt = seo.state === 'good' ? '✅ الأساسيات موجودة' : (seo.state === 'partial' ? `⚠️ أساسيات موجودة، ناقص: ${(seo.fails || []).map(k => parts[k] || k).join('، ')}` : (seo.state === 'missing' ? `❌ شبه معدوم، ناقص: ${(seo.fails || []).map(k => parts[k] || k).join('، ')}` : null));
        out.splice(4, 0, ['🔎', 'السيو', seoTxt, seo.state === 'missing' ? 'bad' : '']);
        // نشاط فيسبوك وإنستجرام مش بيتقري آليًا: الموظفة بتفتح الصفحة وتسجّل اللي شافته، وده اللي بيدخل الرسالة
        const SEEN = [['active', 'نشيطة'], ['stale', 'آخر منشور قديم'], ['empty', 'مفيهاش منشورات'], ['notfound', 'مش موجودة']];
        const controls = (net, cur) => `<div class="dk-seen"><span class="dk-muted">إيه اللي على الصفحة؟</span>${SEEN.map(([v, l]) => `<button class="dk-btn xs ${cur === v ? 'on' : ''}" data-seen="${net}:${v}">${l}</button>`).join('')}${cur ? `<button class="dk-btn xs" data-seen="${net}:">مسح</button>` : ''}</div>`;
        return `<div class="dk-sc">${out.map(([icon, name, txt, cls, url, net, cur]) => `<div class="dk-sc-row ${cls || ''}"><span>${icon} <b>${name}</b></span><span>${txt == null ? '<i class="dk-muted">لسه ماتفحصش</i>' : txt}${cur ? ` · <b>${esc((SEEN.find(x => x[0] === cur) || [0, cur])[1])}</b>` : ''}${url && /^https?:\/\//i.test(url) ? ` <a href="${esc(url)}" target="_blank" rel="noopener noreferrer">افتح ↗</a>` : ''}</span>${net ? controls(net, cur) : ''}</div>`).join('')}</div>`;
    };

    const store = {
        get: k => { try { return localStorage.getItem(k); } catch (e) { return null; } },
        set: (k, v) => { try { localStorage.setItem(k, v); } catch (e) { /* مش مهم */ } },
    };
    const MTABS = [['today', '🏠 اليوم'], ['viewers', '👀 مين فتح'], ['companies', '🏢 الشركات'], ['signups', '🎉 المشتركون'], ['perf', '📊 الأداء'], ['tools', '🧰 أدوات']];
    const openCards = new Set();
    // أوقات قاعدة البيانات UTC: «من 3 ساعات» / «من يومين»
    const rel = ts => {
        const t = Date.parse(String(ts || '').replace(' ', 'T') + 'Z'); if (!t) return '';
        const m = Math.max(0, Math.round((Date.now() - t) / 60000));
        if (m < 2) return 'من دقيقة'; if (m < 60) return 'من ' + m + ' دقيقة';
        const h = Math.round(m / 60); if (h < 24) return h === 1 ? 'من ساعة' : (h === 2 ? 'من ساعتين' : 'من ' + h + ' ساعات');
        const d = Math.round(h / 24); return d === 1 ? 'من يوم' : (d === 2 ? 'من يومين' : 'من ' + d + ' أيام');
    };
    let kbIndex = -1;
    const api = async (url, body) => {
        const r = await P.fetchJSON(url, body ? { method: 'POST', headers: { 'Content-Type': 'application/json' }, body: JSON.stringify({ ...body, csrf_token: csrf }) } : undefined);
        if (!r?.success) throw new Error(r?.error || 'حصلت مشكلة');
        return r.data;
    };
    const toast = (msg, bad) => {
        const el = root.querySelector('#dkMsg'); if (!el) return;
        el.textContent = msg; el.className = 'dk-msg' + (bad ? ' bad' : ''); el.hidden = !msg;
        clearTimeout(toast.t); if (msg) toast.t = setTimeout(() => { el.hidden = true; }, bad ? 9000 : 2600);
    };
    const copy = async text => {
        try { await navigator.clipboard.writeText(text); return true; } catch (e) { /* بنجرّب الطريقة القديمة */ }
        const ta = document.createElement('textarea'); ta.value = text; ta.style.position = 'fixed'; ta.style.opacity = '0'; document.body.appendChild(ta); ta.select();
        let ok = false; try { ok = document.execCommand('copy'); } catch (e) { ok = false; } ta.remove(); return ok;
    };
    const cur = () => counts.find(c => c.country === state.country) || { total: 0, todo: 0, weak: 0, contacted: 0, opened: 0, followup: 0, hot: 0, won: 0, closed: 0 };

    // احتمال الاشتراك: تقدير من نشاط الشركة (مش توقع إحصائي)، والأسباب في التلميح
    const probBadge = r => {
        const w = r.win; if (!w) return '';
        const why = (w.why || []).join('\n') + '\n\nنقاط لترتيب المتابعة، وليست احتمال شراء أو إثبات دفع.';
        return `<span class="dk-prob ${esc(w.level)}" title="${esc(why)}">🎯 درجة الاهتمام <b>${w.pct}/100</b> · ${esc(w.label)}</span>`;
    };
    const card = r => {
        const OPEN = window.matchMedia && window.matchMedia('(max-width:640px)').matches ? '' : ' open';
        const dir = r.language === 'ar' ? 'rtl' : 'ltr';
        const d = r.desk || {};
        const last = d.action ? `<div class="dk-last">آخر نتيجة: <b>${esc(ACTION_LABEL[d.action] || d.action)}</b> · ${esc(d.at || '')} · ${esc(d.by || '')}${d.reason ? ' · السبب: ' + esc(lostReasons[d.reason] || d.reason) : ''}${d.note ? ' · ' + esc(d.note) : ''}${d.followup_at ? ' · ⏰ متابعة ' + esc(String(d.followup_at).slice(0, 16)) : ''}</div>${state.view === 'followup' && r.is_followup ? (() => { const days = d.at ? Math.max(0, Math.floor((Date.now() - new Date(String(d.at).replace(' ', 'T')).getTime()) / 86400000)) : 0; const seen = r.report_viewed ? `👀 فتحت التقرير ${r.report_views || 1} مرة${r.report_last_at ? ' (آخر مرة ' + esc(String(r.report_last_at).slice(5, 16)) + ')' : ''}` : 'التقرير لسه ماتفتحش'; return `<div class="dk-banner ${r.report_viewed ? 'good' : ''}">⏰ حالة المتابعة: اتبعتلها من ${days} يوم · ${seen} · 💬 رسالة المتابعة جاهزة في زرار واتساب</div>`; })() : ''}` : '';
        const emailInfo = r.email_step > 0 ? `اتبعتلها إيميل ${r.email_step} (${esc(r.email_sent_at || '')})${r.email_clicked ? ' · ضغطت على اللينك' : ''}${r.report_viewed ? ' · فتحت التقرير' : ''}` : 'ماتبعتلهاش إيميل لسه';
        const meta = [r.city, r.category && String(r.category).split(',')[0]].filter(Boolean).map(esc).join(' · ');
        const rating = r.rating ? `⭐ ${Number(r.rating).toFixed(1)}${r.reviews ? ' (' + Number(r.reviews).toLocaleString('en') + ')' : ''}` : '';
        const head = `<div class="dk-head"><div><h3>${esc(r.company)}</h3><div class="dk-sub">${meta}${rating ? ' · ' + rating : ''}</div></div>
            <div class="dk-badges">${TIER_BADGE[r.tier] ? `<span class="dk-b prio ${TIER_BADGE[r.tier][1]}" title="أولوية الإرسال ${esc(r.priority)}/100: بتتحسب من نواقص الشركة وحجم شغلها">${TIER_BADGE[r.tier][0]}</span>` : ''}<span class="dk-b">${esc(LANG[r.language] || r.language)}</span><span class="dk-b ${r.status === 'signed_up' ? 'green' : ''}">${esc(STATUS[r.status] || r.status)}</span>${r.report_viewed ? `<span class="dk-b hot" title="أول فتح: ${esc(r.report_first_at || '')}">👀 فتحت التقرير${r.report_views > 1 ? ' ' + num(r.report_views) + ' مرات' : ''} · آخر مرة ${esc(r.report_last_at || '')}</span>` : ''}${d.action ? `<span class="dk-b ${BUCKET[d.action] === 'hot' ? 'green' : ''}">${esc(ACTION_LABEL[d.action])}</span>` : ''}${r.category_flag ? `<span class="dk-b prio" title="تريب أدفايزر مصنّفها تحت هذا التصنيف: ممكن تبقى جولة فعلًا وممكن محل أو مطعم أو نادي">⚠️ تصنيفها «${esc(r.category_flag)}»: التأكد إنها شركة سياحة قبل الإرسال</span>` : ''}${r.tag ? `<span class="dk-b tag">🏷️ ${esc(r.tag)}</span>` : ''}</div></div>`;
        if (r.blocked) return `<article class="dk-card blocked" data-id="${r.id}">${head}<div class="dk-block">🚫 الشركة دي ألغت الاشتراك: ممنوع التواصل معاها بأي وسيلة.</div></article>`;
        const phone = r.phone_intl || r.phone;
        // «اتبعتت على واتساب» + اسم الموظفة والوقت، جنب الزرار؛ وتراجع لو فتحت واتساب وماضغطتش إرسال
        const sentLabel = d.action === 'contacted' ? 'اتبعتت على واتساب' : (ACTION_LABEL[d.action] || '');
        const sent = d.action ? `<span class="dk-sent ${BUCKET[d.action] === 'hot' ? 'hot' : ''}">${d.action === 'contacted' ? '✅' : '•'} ${esc(sentLabel)} · <b>${esc(d.by || '')}</b> · ${esc(d.at || '')}</span>${d.action === 'contacted' || d.action === 'call_back' ? '<button class="dk-btn xs" data-undo title="لو واتساب اتفتح ومحصلش إرسال">↩ تراجع</button>' : ''}` : '';
        const details = `<div class="dk-col">
            <div class="dk-phone"><span class="dk-label">📞 الرقم</span><b dir="ltr">${esc(phone)}</b>
                ${r.wa_url ? '' : '<span class="dk-muted">(الرقم مش بصيغة دولية: نسخ الرقم وفتح واتساب يدويًا)</span>'}<button class="dk-btn" data-copy-phone="${esc(phone)}">📋 نسخ الرقم</button>
                ${sent}</div>
            ${r.wa_url && !r.wa_has_text ? '<div class="dk-muted">الرسالة طويلة: هيفتح الشات فاضي، والرسالة بتتنسخ من تحت وتتلصق.</div>' : ''}
            <div class="dk-tagrow"><span class="dk-muted">🏷️ تاج:</span>${DESK_TAGS.map(t => `<button class="dk-btn xs ${r.tag === t ? 'on' : ''}" data-tag="${esc(t)}">${esc(t)}</button>`).join('')}<input class="dk-tag-free" data-tag-free placeholder="تاج تاني…" maxlength="20" value="${r.tag && !DESK_TAGS.includes(r.tag) ? esc(r.tag) : ''}">${r.tag ? '<button class="dk-btn xs" data-tag="">مسح</button>' : ''}</div>
            <div class="dk-line"><span class="dk-label">✉️ الإيميل</span><span dir="ltr">${esc(r.email || '—')}</span>${r.email ? `<button class="dk-btn xs" data-copy-phone="${esc(r.email)}">نسخ</button>` : ''}</div>
            <div class="dk-line"><span class="dk-label">🌐 الموقع</span>${r.website ? `<a href="${esc(r.website)}" target="_blank" rel="noopener noreferrer" dir="ltr">${esc(r.website)}</a>` : '—'}</div>
            <div class="dk-line"><span class="dk-label">📊 الدرجة الرقمية</span><b>${r.score != null ? esc(r.score) + '/100' : '—'}</b></div>
            <details class="dk-more"${OPEN}><summary>🔎 نتيجة الفحص</summary>${scorecard(r)}
            ${r.gaps.length ? `<div class="dk-gaps"><span class="dk-label">اللي لقيناه عندهم</span><ul>${r.gaps.map(g => `<li>${esc(g)}</li>`).join('')}</ul></div>` : (r.needs.length ? `<div class="dk-line"><span class="dk-label">احتياجهم</span>${r.needs.map(n => `<span class="dk-b">${esc(n)}</span>`).join(' ')}</div>` : '')}
            <div class="dk-muted">${emailInfo}</div></details></div>`;
        const customTag = r.custom ? ' <span class="dk-b green" title="الرسالة اتكتبت خصيصًا للشركة دي من نتيجة فحصها: نقاط قوتها ونواقصها وإزاي Tourfecto بتصلّحها">✨ مخصّصة للشركة دي</span>' : (r.has_report && pzBusy.has(r.id) ? ' <span class="dk-b">⏳ بتتخصّص…</span>' : (r.has_report ? ' <span class="dk-b">رسالة قياسية</span>' : ''));
        const msg = `<div class="dk-col"><div class="dk-label">💬 الرسالة${customTag}${r.has_report ? '' : ' <span class="dk-warn">الشركة لسه ماتفحصتش: الرسالة عامة</span>'}</div>
            <details class="dk-more"${OPEN}><summary>عرض نص الرسالة</summary><textarea class="dk-msgbox" readonly rows="10" dir="${dir}">${esc(r.message)}</textarea></details>
            <div class="dk-actions"><button class="dk-btn primary" data-copy-msg>📋 نسخ الرسالة</button><button class="dk-btn" data-edit-msg>✏️ تعديل قبل النسخ</button>${r.has_report ? '<button class="dk-btn" data-pz title="يكتب الرسالة من جديد بصياغة مختلفة من نفس بيانات الشركة">✨ أعيدي صياغتها</button>' : ''}<button class="dk-btn" data-copy-link="${esc(r.report_url)}">🔗 نسخ لينك التقرير</button><a class="dk-btn" href="${esc(r.report_preview_url)}" target="_blank" rel="noopener noreferrer">👁 معاينة التقرير</a></div>
            ${r.message2 ? `<details class="dk-msg2"><summary>📨 الخطوة التالية حسب نتيجة التواصل (بعد موافقة العميل)</summary><textarea class="dk-msgbox" readonly rows="9" dir="${dir}">${esc(r.message2)}</textarea><div class="dk-actions"><button class="dk-btn primary" data-copy-msg2>📋 نسخ رسالة المتابعة</button>${r.wa_url2 ? `<a class="dk-btn green" href="${esc(r.wa_url2)}" target="_blank" rel="noopener noreferrer">💬 افتح واتساب بالرسالة 2</a>` : ''}</div></details>` : ''}</div>`;
        const reasonOpts = Object.entries(lostReasons).map(([k, l]) => `<option value="${k}" ${d.reason === k ? 'selected' : ''}>${esc(l)}</option>`).join('');
        const acts = `<div class="dk-result"><div class="dk-actions">${ACTIONS.map(([k, l]) => `<button class="dk-btn ${d.action === k ? 'on' : ''}" data-act="${k}">${l}</button>`).join('')}</div>
            <select class="dk-reason" data-reason ${d.action === 'not_interested' ? '' : 'hidden'}><option value="">سبب الرفض…</option>${reasonOpts}</select>
            <input class="dk-note" placeholder="ملاحظة (اختياري): مين ردّ، هنكلمه إمتى..." maxlength="500" value="${esc(d.note || '')}">
            <label class="dk-followup-l">📅 موعد متابعة مخصّص (اختياري)<input type="datetime-local" class="dk-followup" data-followup value="${d.followup_at ? esc(String(d.followup_at).replace(' ', 'T').slice(0, 16)) : ''}"></label>
            <button class="dk-btn xs" data-asst-for="${r.id}">🤖 اسألي المساعد عن الشركة دي</button><button class="dk-btn xs" data-hist>📜 السجل</button><button class="dk-btn xs" data-lead-all="${r.id}">📋 كل بيانات الشركة</button>${r.report_viewed ? `<button class="dk-btn xs green" data-follow-up="${r.id}">📨 رسالة المتابعة</button>` : ""}${last}<div class="dk-hist" hidden></div></div>`;
        const isOpen = openCards.has(r.id);
        const quick = `<div class="dk-quick">${r.wa_url ? `<a class="dk-btn green" data-wa href="${esc(r.wa_url)}" target="_blank" rel="noopener noreferrer">${r.wa_has_text ? '💬 افتح واتساب بالرسالة' : '💬 افتح واتساب'}</a>` : ''}${!d.action || ['contacted', 'call_back'].includes(d.action) ? '<button class="dk-btn xs" data-confirm-sent>أؤكد إرسال الرسالة</button>' : ''}${probBadge(r)}${d.action ? `<span class="dk-sent ${BUCKET[d.action] === 'hot' ? 'hot' : ''}">${d.action === 'contacted' ? '✅' : '•'} ${esc(sentLabel)} · <b>${esc(d.by || '')}</b></span>` : ''}${r.report_viewed && r.report_last_at ? `<span class="dk-b hot" title="آخر فتح للتقرير">👀 فتحت التقرير ${esc(rel(r.report_last_at))}${r.report_views > 1 ? ' · ' + r.report_views + ' مرات' : ''}</span>` : ''}<button class="dk-btn xs dk-toggle" data-toggle-card>${isOpen ? '⌃ إخفاء' : '⌄ التفاصيل والنتيجة'}</button></div>`;
        return `<article class="dk-card${isOpen ? ' open' : ''}" data-id="${r.id}">${head}${quick}<div class="dk-body">${details}${msg}</div>${acts}</article>`;
    };

    // نتايج التواصل للدولة المختارة: واتساب (اتبعتلهم ← ردّوا ← جرّبوا ← اشتركوا) وإيميل، وأداء كل موظفة آخر 7 أيام
    const funnelHtml = () => {
        if (!funnel) return '';
        const w = funnel.whatsapp || {}, e = funnel.email || {};
        const step = (n, l, hint) => `<div class="dk-fn"><b>${n === null ? 'غير متاح' : num(n)}</b><span>${l}</span>${hint ? `<small>${hint}</small>` : ''}</div>`;
        const staff = (funnel.staff || []).map(s => `<span class="dk-b">${esc(s.name)}: إرسال <b>${num(s.sent)}</b> · ردّوا <b>${num(s.replied)}</b></span>`).join(' ');
        return `<div class="dk-funnel"><div class="dk-fn-row"><span class="dk-label">واتساب</span>${step(w.sent, 'تواصل مسجّل', 'يشمل السجل القديم؛ قد يحتوي فتح محادثة فقط')}${step(w.confirmed_sent, 'إرسال مؤكد يدويًا', 'منذ تحديث القياس')}${step(w.replied, 'ردّوا', w.reply_rate !== null && w.reply_rate !== undefined ? w.reply_rate + '% من اللي اتبعتلهم' : '')}${step(w.signed_up, 'سجّلوا في المنصة', 'بعد رسالة واتساب')}${step(w.trial, 'جرّبوا المنصة')}${step(w.subscribed, 'اشتراك مسجّل يدويًا')}${step(w.paid, 'دفع مؤكد', 'فاتورة اشتراك مدفوعة')}</div>
            <div class="dk-fn-row"><span class="dk-label">إيميل</span>${step(e.sent, 'اتبعتلهم')}${step(e.report_viewed, 'فتحوا التقرير')}${step(e.signed_up, 'سجّلوا في المنصة')}</div>
            ${(funnel.experiments || []).length ? '<div class="dk-fn-row">' + funnel.experiments.map(x => `<span class="dk-b">${esc(x.variant)}: إرسال مؤكد ${num(x.sent)} · ردود ${num(x.replied)} · دفع ${x.paid === null ? 'غير متاح' : num(x.paid)}${x.small_sample ? ' · عينة صغيرة' : ''}</span>`).join('') + '</div>' : ''}
            ${staff ? `<div class="dk-fn-row"><span class="dk-label">آخر 7 أيام</span>${staff}</div>` : ''}</div>`;
    };
    const loadFunnel = async () => {
        if (funnelFor === state.country) return;
        funnelFor = state.country;
        try { funnel = (await api('/api/admin/outreach-desk/funnel?country=' + encodeURIComponent(state.country))) || null; } catch (e) { funnel = null; }
        const el = root.querySelector('.dk-funnel-slot'); if (el) el.innerHTML = funnelHtml();
    };

    // لوحة أداء يومية للمالك: كل موظف، هدفه اليومي، كام بعت وكام ردّوا عليه النهارده - للمالك بس
    const teamHtml = () => {
        if (!teamStats || !teamStats.staff.length) return '';
        const row = s => {
            const pct = s.daily_goal ? Math.min(100, Math.round(100 * s.sent_today / s.daily_goal)) : null;
            return `<div class="dk-team-row"><span class="dk-team-name">${esc(s.name)}</span>
                <span class="dk-team-n">${num(s.sent_today)}${s.daily_goal ? ' / ' + num(s.daily_goal) : ''}</span>
                ${pct !== null ? `<div class="dk-goal-track dk-team-track"><div class="dk-goal-fill" style="width:${pct}%"></div></div>` : (s.sent_today === 0 ? '<span class="dk-warn">لسه مابدأش</span>' : '')}
                <span class="dk-b ${s.replied_today > 0 ? 'green' : ''}">💬 ${num(s.replied_today)}</span></div>`;
        };
        return `<div class="dk-team"><div class="dk-fn-row"><span class="dk-label">أداء النهارده</span><div class="dk-fn"><b>${num(teamStats.totals.sent)}</b><span>اتبعت</span></div><div class="dk-fn"><b>${num(teamStats.totals.replied)}</b><span>ردّوا</span></div></div>
            ${teamStats.staff.map(row).join('')}</div>`;
    };
    const loadTeamToday = async () => {
        if (!canSeeTeam || teamLoaded) return;
        teamLoaded = true;
        try { teamStats = (await api('/api/admin/outreach-desk/team-today')) || null; } catch (e) { teamStats = null; }
        const el = root.querySelector('.dk-team-slot'); if (el) el.innerHTML = teamHtml();
    };

    // مشتركون جدد بعد ما الموظف كلّمهم: كل واحد برسالة واتساب جاهزة حسب مرحلته + مساعد يرد على أي رد بسكرين
    const SU_STATE = { active: 'نشط', idle: 'ساكت', dormant: 'خامل', never_returned: 'دخل مرة ومرجعش' };
    const suHtml = () => {
        if (!signups.length && !canSeeTeam) return '';
        const cards = signups.map(j => {
            const trial = j.plan && j.plan.trial_days_left !== null ? ` · تجربة باقي ${Math.max(0, j.plan.trial_days_left)} يوم` : '';
            const dir = j.language === 'ar' ? 'rtl' : 'ltr';
            return `<div class="dk-card dk-su" data-su="${j.user.id}"><div class="dk-line"><b>🎉 ${esc(j.user.name)}</b> <span class="dk-muted">${esc(j.user.email)}</span></div>
                <div class="dk-line"><span class="dk-label">الحالة</span>${esc(SU_STATE[j.state] || j.state)} · آخر ظهور من ${j.hours_since_last_seen} ساعة${esc(trial)} · التفعيل ${j.activation.done}/${j.activation.total}${j.source && j.source.staff && signupsAll ? ' · الموظف: ' + esc(j.source.staff.name || '') : ''}</div>
                <div class="dk-line"><span class="dk-label">🎯 الخطوة دلوقتي</span><b>${esc((j.stage || {}).label || '')}</b></div>
                <textarea class="dk-msgbox" rows="5" readonly dir="${dir}" data-su-msg>${esc((j.contact || {}).message || '')}</textarea>
                <div class="dk-actions"><button class="dk-btn primary" data-su-copy>📋 نسخ الرسالة</button>${(j.contact || {}).wa_url ? `<a class="dk-btn" target="_blank" rel="noopener" href="${esc(j.contact.wa_url)}">💬 افتح واتساب بالرسالة</a>` : '<span class="dk-muted">مفيش رقم تليفون</span>'}<button class="dk-btn" data-su-asst="${j.user.id}">🤖 رد عليه (سكرين/نص)</button></div></div>`;
        }).join('');
        return `<section class="dk-su-box"><h3>🎉 شركات سجّلت في المنصة ${signupsAll ? '(كل الفريق)' : 'بعد ما كلّمتيها'} <b>${signups.length}</b></h3>
            <p class="dk-muted">الرسالة اتجهزت لوحدها حسب مرحلة كل شركة. انسخيها وابعتيها، ولو ردّوا ابعتي سكرين الرد للمساعد وهو يقترح ردّ.</p>
            ${canSeeTeam ? `<button class="dk-btn xs" data-su-all>${signupsAll ? 'اعرض بتاعتي بس' : 'اعرض كل الفريق'}</button>` : ''}${signups.length ? '' : '<p class="dk-muted">مفيش مشتركين جدد منسوبين ليكي لسه.</p>'}<div class="dk-su-list">${cards}</div></section>`;
    };
    const loadSignups = async () => {
        try { signups = (await api('/api/admin/outreach-desk/signups' + (signupsAll ? '?all=1' : ''))).signups || []; } catch (e) { signups = []; }
        const el = root.querySelector('.dk-su-slot'); if (el) el.innerHTML = suHtml() || (dkTab === 'signups' ? '<p class="dk-muted">مفيش مشتركين جدد لسه.</p>' : '');
        const tb = root.querySelector('.dk-mtab[data-tab="signups"]'); if (tb) tb.innerHTML = '🎉 المشتركون' + (signups.length ? ` <b>${num(signups.length)}</b>` : '');
    };

    // مين فتح التقرير وكام مرة: الأكتر فتحًا الأول، مع آخر جهاز ومكان، ورسالة متابعة قصيرة جاهزة
    let viewers = null;
    const NET = { hosting: 'سيرفر أو VPN (غالبًا مش إنسان)', mobile: 'شبكة موبايل', fixed: 'إنترنت منزل/شركة' };
    const vwHtml = () => {
        if (viewers === null) return '<p class="dk-muted">⏳ بيحمّل…</p>';
        if (!viewers.length) return '<p class="dk-muted">مفيش شركة فتحت التقرير لسه.</p>';
        const cards = viewers.map(v => `<div class="dk-card dk-vw" data-vw="${v.id}"><div class="dk-line"><b>${esc(v.company)}</b> <button class="dk-btn xs" data-lead-all="${v.id}">📋 بيانات</button>
                <span class="dk-b ${v.views >= 3 ? 'hot' : ''}">👀 ${num(v.views)} ${v.views === 1 ? 'مرة' : 'مرات'}</span>${v.signed ? '<span class="dk-b green">🎉 سجّلت</span>' : ''}${v.action ? `<span class="dk-b ${BUCKET[v.action] === 'hot' ? 'green' : ''}">${esc(ACTION_LABEL[v.action] || v.action)}</span>` : ''}</div>
            <div class="dk-line dk-muted">آخر فتح ${esc(rel(v.last_at))} (${esc(String(v.last_at || '').slice(0, 16))})${v.first_at && v.first_at !== v.last_at ? ' · أول فتح ' + esc(String(v.first_at).slice(5, 16)) : ''}${v.by ? ' · بعتلها: <b>' + esc(v.by) + '</b>' : ''}</div>
            ${v.device || v.where ? `<div class="dk-line dk-muted">📱 ${esc([v.device, v.where, NET[v.net] || ''].filter(Boolean).join(' · '))}</div>` : ''}
            <div class="dk-line"><span class="dk-label">📞</span><b dir="ltr">${esc(v.phone || "مفيش رقم")}</b>${v.email ? ` <span class="dk-muted" dir="ltr">✉️ ${esc(v.email)}</span>` : ""}</div>
            <div class="dk-line"><span class="dk-label">📨 الرسالة اللي هتتبعت</span><span class="dk-sm">${esc(v.message)}</span></div>
            <div class="dk-actions">${v.wa_url ? `<a class="dk-btn green" target="_blank" rel="noopener noreferrer" href="${esc(v.wa_url)}">💬 افتح واتساب برسالة متابعة</a>` : ''}${!v.wa_url && v.mailto ? `<a class="dk-btn green" href="${esc(v.mailto)}">✉️ ابعتي إيميل بالرسالة</a>` : ''}<button class="dk-btn green" data-follow-up="${v.id}">📤 ابعت من واتساب المنصة</button><button class="dk-btn" data-vw-copy="${v.id}">📋 نسخ الرسالة</button><button class="dk-btn xs" data-vw-hist="${v.id}">📜 السجل</button></div><div class="dk-hist" hidden></div></div>`).join('');
        return `<section class="dk-su-box"><h3>👀 شركات فتحت التقرير <b>${viewers.length}</b></h3><p class="dk-muted">مرتّبة بالأكتر فتحًا. الشركة اللي فتحت أكتر من مرة أقرب لقرار: كلميها النهارده. الجهاز والمكان بيظهروا للفتحات الجديدة بس. رسالة المتابعة قصيرة من غير لينك.</p><div class="dk-su-list">${cards}</div></section>`;
    };
    const loadViewers = async () => {
        try { viewers = (await api('/api/admin/outreach-desk/viewers')).viewers || []; } catch (e) { viewers = []; }
        const el = root.querySelector('.dk-vw-slot'); if (el) el.innerHTML = vwHtml();
        const tb = root.querySelector('.dk-mtab[data-tab="viewers"]'); if (tb) tb.innerHTML = '👀 مين فتح' + (viewers.length ? ` <b>${num(viewers.length)}</b>` : '');
    };

    // تنبيه فوري: شركة اتنسبت للموظفة (أو أي مشترك جديد للمدير) سجّلت في المنصة ولسه ماحدش بعتلها الرسالة
    const suSeenGet = () => { try { return JSON.parse(store.get('dk-su-seen') || '[]'); } catch (e) { return []; } };
    const suSeenAdd = ids => { const all = Array.from(new Set(suSeenGet().concat(ids))).slice(-200); store.set('dk-su-seen', JSON.stringify(all)); };
    const suNotified = new Set();
    const suAlertHtml = () => {
        if (!suAlerts.length) return '';
        const names = suAlerts.slice(0, 3).map(a => esc(a.name)).join('، ') + (suAlerts.length > 3 ? ' و' + (suAlerts.length - 3) + ' كمان' : '');
        const perm = typeof Notification !== 'undefined' && Notification.permission === 'default' ? '<button class="dk-btn xs" data-su-perm>🔔 فعّلي تنبيهات المتصفح</button>' : '';
        return `<div class="dk-banner good dk-su-alert">🎉 <b>${suAlerts.length === 1 ? 'شركة سجّلت' : suAlerts.length + ' شركات سجّلت'} في المنصة دلوقتي:</b> ${names}. الرسالة جاهزة: ابعتيلها وهي لسه سخنة <button class="dk-btn primary" data-su-open>افتحي الرسالة</button><button class="dk-btn xs" data-su-dismiss>تمام</button>${perm}</div>`;
    };
    const suBeep = () => { try { const C = window.AudioContext || window.webkitAudioContext; const c = new C(), o = c.createOscillator(), g = c.createGain(); o.connect(g); g.connect(c.destination); o.frequency.value = 880; g.gain.value = 0.08; o.start(); setTimeout(() => { o.stop(); c.close(); }, 220); } catch (e) { /* الصوت اختياري */ } };
    const suAlertCheck = async () => {
        if (document.hidden && suAlerts.length === 0 && suNotified.size > 0) return;
        try {
            const d = await api('/api/admin/outreach-desk/signups-alert' + (signupsAll ? '?all=1' : ''));
            const seen = new Set(suSeenGet()), cutoff = Date.now() - 48 * 3600 * 1000;
            const fresh = (d.items || []).filter(i => !seen.has(i.id) && new Date(String(i.created_at).replace(' ', 'T') + 'Z').getTime() > cutoff);
            const wasEmpty = suAlerts.length === 0;
            suAlerts = fresh;
            const slot = root.querySelector('.dk-su-alert-slot'); if (slot) slot.innerHTML = suAlertHtml();
            const brandNew = fresh.filter(i => !suNotified.has(i.id));
            if (brandNew.length) {
                brandNew.forEach(i => suNotified.add(i.id));
                suBeep();
                try { if (typeof Notification !== 'undefined' && Notification.permission === 'granted') new Notification('🎉 ' + brandNew[0].name + ' سجّلت في المنصة', { body: 'الرسالة جاهزة في مكتب التواصل: ابعتيلها دلوقتي' }); } catch (e) { /* الإذن اختياري */ }
                if (wasEmpty || brandNew.length) { const t0 = document.title.replace(/^🎉 /, ''); document.title = '🎉 ' + t0; }
            }
            if (!fresh.length) document.title = document.title.replace(/^🎉 /, '');
        } catch (e) { /* التنبيه مش حرج */ }
    };

    // تنبيه فوري لما شركة تفتح التقرير: صوت وإشعار ولينك واتساب برسالة متابعة (وهي لسه شايفاه). بيتنبّه تاني لو فتحته مرة تانية
    let opAlerts = [];
    const opSeenGet = () => { try { return JSON.parse(store.get('dk-op-seen') || '[]'); } catch (e) { return []; } };
    const opSeenAdd = keys => { store.set('dk-op-seen', JSON.stringify(Array.from(new Set(opSeenGet().concat(keys))).slice(-300))); };
    const opNotified = new Set();
    let cnAlerts = [];
    const cnAlertHtml = () => {
        if (!cnAlerts.length) return '';
        const rows = cnAlerts.slice(0, 4).map((a, i) => `<div class="dk-line"><b>${esc(a.name)}</b> <span class="dk-b" dir="ltr">${esc(a.domain)}</span> <span class="dk-muted">طلب ${esc(rel(a.created_at))}${a.phone ? ' · ' + esc(a.phone) : ' · ' + esc(a.email)}</span>
            ${a.wa_url ? `<button class="dk-btn primary xs" data-cn-wa="${i}">💬 واتساب: ابدأي الربط</button>` : ''}<button class="dk-btn xs" data-cn-done="${i}">✅ خدت الطلب</button></div>`).join('');
        return `<div class="dk-banner bad dk-cn-alert">🙋 <b>${cnAlerts.length === 1 ? 'عميل طلب' : cnAlerts.length + ' عملاء طلبوا'} مساعدة في ربط موقعه:</b> كلميه دلوقتي واربطي الموقع معاه (10 دقايق)${rows}</div>`;
    };
    const opAlertHtml = () => {
        if (!opAlerts.length) return cnAlertHtml();
        const rows = opAlerts.slice(0, 4).map((a, i) => `<div class="dk-line"><b>${esc(a.company)}</b> <span class="dk-b ${a.views >= 3 ? 'hot' : ''}">👀 ${num(a.views)} ${a.views === 1 ? 'مرة' : 'مرات'}</span> <span class="dk-muted">آخر فتح ${esc(rel(a.last_at))}${a.by ? ' · بعتلها ' + esc(a.by) : ''}</span>
            ${a.wa_url ? `<button class="dk-btn primary xs" data-op-wa="${i}">💬 واتساب برسالة متابعة</button>` : '<span class="dk-b">مفيش رقم</span>'}<button class="dk-btn xs" data-op-copy="${i}">📋 نسخ</button></div>`).join('');
        const more = opAlerts.length > 4 ? `<div class="dk-muted">و${opAlerts.length - 4} شركة كمان في تبويب «مين فتح»</div>` : '';
        const perm = typeof Notification !== 'undefined' && Notification.permission === 'default' ? '<button class="dk-btn xs" data-op-perm>🔔 فعّلي تنبيهات المتصفح</button>' : '';
        return cnAlertHtml() + `<div class="dk-banner good dk-op-alert">👀 <b>${opAlerts.length === 1 ? 'شركة فتحت' : opAlerts.length + ' شركات فتحوا'} التقرير دلوقتي:</b> كلميها وهي لسه شايفاه${rows}${more}<button class="dk-btn xs" data-op-dismiss>تمام</button>${perm}</div>`;
    };
    const opAlertCheck = async () => {
        if (document.hidden && opAlerts.length === 0 && opNotified.size > 0) return;
        try {
            const d = await api('/api/admin/outreach-desk/opens-alert' + (signupsAll ? '?all=1' : ''));
            const seen = new Set(opSeenGet());
            const fresh = (d.items || []).filter(i => !seen.has(i.key) && Date.now() - new Date(String(i.last_at).replace(' ', 'T') + 'Z').getTime() < 26 * 3600 * 1000 && !['subscribed', 'not_interested', 'wrong_number'].includes(i.action));
            opAlerts = fresh;
            const cnPrev = cnAlerts.length; cnAlerts = d.connect || [];
            if (cnAlerts.length > cnPrev && !document.hidden) suBeep();
            const slot = root.querySelector('.dk-op-alert-slot'); if (slot) slot.innerHTML = opAlertHtml();
            const brandNew = fresh.filter(i => !opNotified.has(i.key));
            if (brandNew.length) {
                brandNew.forEach(i => opNotified.add(i.key));
                suBeep();
                try { if (typeof Notification !== 'undefined' && Notification.permission === 'granted') new Notification('👀 ' + brandNew[0].company + ' فتحت التقرير', { body: 'كلميها دلوقتي: رسالة المتابعة جاهزة في مكتب التواصل' }); } catch (e) { /* الإذن اختياري */ }
            }
        } catch (e) { /* التنبيه مش حرج */ }
    };

    const exportUrl = () => '/api/admin/outreach-desk/export?' + new URLSearchParams({ country: state.country, view: state.view, tier: state.tier, q: state.q });
    const render = () => {
        if (!dkTab) { const t = store.get('dk-tab'); dkTab = MTABS.some(x => x[0] === t) ? t : 'companies'; }
        const c = cur();
        const countries = counts.map(x => `<button class="dk-chip ${x.country === state.country ? 'on' : ''}" data-country="${esc(x.country)}">${flag(x.country)} ${esc(countryName(x.country))} <b>${x.total}</b>${x.todo ? `<small>${x.todo} لسه</small>` : ''}</button>`).join('');
        const tabs = VIEWS.map(([k, l, key]) => `<button class="dk-tab ${state.view === k ? 'on' : ''}" data-view="${k}">${l}${key ? ` <b>${c[key] || 0}</b>` : ` <b>${c.total || 0}</b>`}</button>`).join('');
        // الموقع مالوش تنبيه ولا زرار: بيتطلب مع إذن الكاميرا لما التصوير يفتح (openWizard)، عشان الموظف مايتفاجأش بإذنين منفصلين
        const due = counts.reduce((a, c) => a + (c.followup || 0), 0);
        const opened = counts.reduce((a, x) => a + (x.opened || 0), 0);
        const hot = counts.reduce((a, c) => a + (c.hot || 0), 0);
        // تنبيهات لازم تتشاف في أي تبويب (الموقوف والبطاقة)، والباقي في «اليوم»
        const critical = (onboardingBlocked ? `<div class="dk-banner bad">⛔ عدّى 24 ساعة من تعيينك ولسه مصوّرتش البطاقة والصورة الشخصية: مكتب التواصل موقوف لحد ما تصوّر <button class="dk-btn primary" data-id-wizard-main>📷 تصوير</button></div>` : '')
            + (me.id_card === false ? `<div class="dk-banner">🪪 ${me.recapture ? 'مطلوب إعادة تصوير البطاقة والصورة الشخصية' : 'تصوير البطاقة والصورة الشخصية'} <button class="dk-btn primary" data-id-wizard-main>📷 تصوير</button></div>` : '');
        const urgent = (hot > 0 ? `<div class="dk-banner good">👋 ${num(hot)} شركة ردّت أو مهتمة ومحتاجة ردّك: ماتسيبهاش تبرد <button class="dk-btn primary" data-go-hot>فتح الردود</button></div>` : '')
            + (opened > 0 ? `<div class="dk-banner">👀 ${num(opened)} شركة فتحت التقرير ومفيش نتيجة لسه: الأنسب التواصل معاها دلوقتي وهي لسه شايفاه <button class="dk-btn primary" data-go-opened>شوف مين فتح</button></div>` : '')
            + (due > 0 ? `<div class="dk-banner">⏰ ${num(due)} شركة محتاجة متابعة (اتبعتلها واتساب من يومين أو أكتر من غير نتيجة) <button class="dk-btn primary" data-go-followup>فتح المتابعة</button></div>` : '')
            + (me.profile_missing > 0 && me.id_card ? `<div class="dk-banner">📋 بيانات الملف ناقصة (${me.profile_missing}) وبتتكمّل من «كشف الشغل».</div>` : '');
        const goalPct = me.daily_goal ? Math.min(100, Math.round(100 * (me.sent_today || 0) / me.daily_goal)) : 0;
        const goalBar = me.daily_goal ? `<div class="dk-goal"><span class="dk-label">🎯 هدفك النهارده: <b>${num(me.sent_today || 0)}</b> من <b>${num(me.daily_goal)}</b></span><div class="dk-goal-track"><div class="dk-goal-fill" style="width:${goalPct}%"></div></div>${goalPct >= 100 ? '<span class="dk-b green">خلصتي الهدف 🎉</span>' : ''}</div>` : '';
        const tabN = { today: hot + opened + due, viewers: (viewers || []).length, companies: c.total || 0, signups: signups.length };
        const tabBar = `<nav class="dk-mtabs" aria-label="أقسام المكتب">${MTABS.map(([k, l]) => `<button class="dk-mtab ${dkTab === k ? 'on' : ''}" data-tab="${k}">${l}${tabN[k] ? ` <b>${num(tabN[k])}</b>` : ''}</button>`).join('')}</nav>`;
        const sec = {
            today: `${goalBar}${urgent || '<div class="dk-banner good">✅ مفيش حاجة عاجلة دلوقتي. افتحي «الشركات» وكمّلي الإرسال.</div>'}${signups.length ? `<div class="dk-su-slot">${suHtml()}</div>` : ''}
                <div class="dk-tip">الشغل اليومي: «الشركات» ← انسخي الرسالة وابعتيها على واتساب ← سجّلي النتيجة. اللي ردّ أو اهتم أو رفض الإيميلات بتقف عنده لوحدها.</div>`,
            companies: `<section class="dk-top">${(state.q || '').trim() ? `<div class="dk-banner">🔎 نتايج البحث عن «${esc(state.q)}» في <b>كل الدول</b> وكل الحالات: ${num(total)} شركة <button class="dk-btn xs" data-clear-search>✕ مسح البحث</button></div>` : ''}<div class="dk-chips">${countries || '<span class="dk-muted">لسه مفيش شركات ليها أرقام.</span>'}</div>
                <div class="dk-prio"><span class="dk-label">الأولوية:</span>${TIERS.map(([k, l]) => `<button class="dk-tab ${state.tier === k ? 'on' : ''}" data-tier="${k}">${l}${k && k !== 'top100' ? ` <b>${tiers[k] || 0}</b>` : ''}</button>`).join('')}<span class="dk-muted dk-hide-m">القايمة مترتّبة بالأولوية: الشركات اللي محتاجة فعلًا وشغّالة فعلًا.</span></div>
                <div class="dk-bar"><div class="dk-tabs">${tabs}</div><input id="dkQ" class="dk-search" placeholder="🔎 بحث في كل الدول: اسم، رقم تليفون (بأي شكل)، إيميل، مدينة   ( / )" value="${esc(state.q)}"></div></section>
                <div class="dk-muted dk-hide-m dk-kbhint">⌨️ اختصارات: <b>J / K</b> تنقّل بين الشركات · <b>C</b> نسخ الرسالة · <b>W</b> واتساب · <b>Enter</b> التفاصيل · <b>/</b> بحث</div>
                <section class="dk-list">${rows.length ? rows.map(card).join('') : '<p class="dk-empty">مفيش شركات هنا بالفلتر ده.</p>'}</section>
                <div class="dk-pager"><span class="dk-muted">${total} شركة · صفحة ${state.page} من ${pages || 1}</span>${state.page > 1 ? '<button class="dk-btn" data-page="-1">السابق</button>' : ''}${state.page < pages ? '<button class="dk-btn" data-page="1">التالي</button>' : ''}</div>`,
            signups: `<div class="dk-su-slot">${suHtml() || '<p class="dk-muted">مفيش مشتركين جدد لسه.</p>'}</div>`,
            viewers: `<div class="dk-vw-slot">${vwHtml()}</div>`,
            perf: `${goalBar}<div class="dk-links"><button class="dk-btn primary" data-staff-open>📋 كشف الشغل والعمولة والراتب</button></div>
                <div class="dk-chips">${countries}</div>
                <div class="dk-funnel-slot">${funnelFor === state.country ? funnelHtml() : ''}</div>
                ${canSeeTeam ? `<div class="dk-team-slot">${teamLoaded ? teamHtml() : ''}</div>` : ''}`,
            tools: `<div class="dk-sign"><label>✍️ اسمك في توقيع الرسالة <input id="dkSign" maxlength="40" placeholder="مثلًا: سلمى" value="${esc(staffName)}"></label><button class="dk-btn" data-sign-save>حفظ</button>${staffName ? '' : '<span class="dk-warn">مفيش اسم: الرسالة هتتوقّع باسم Tourfecto</span>'}</div>
                <div class="dk-links"><button class="dk-btn primary" data-asst-open>🤖 المساعد الذكي</button> <a class="dk-btn" href="/admin/outreach-sent">📤 المرسول لهم (حسب اليوم)</a> <a class="dk-btn" href="${exportUrl()}">⬇️ تصدير القايمة الحالية CSV</a> <button class="dk-btn" data-id-wizard-main>🪪 تصوير البطاقة والصورة</button></div>`,
        };
        root.innerHTML = `<div id="dkMsg" class="dk-msg" hidden></div><div class="dk-su-alert-slot">${suAlertHtml()}</div><div class="dk-op-alert-slot">${opAlertHtml()}</div>${critical}${tabBar}<div class="dk-pane">${sec[dkTab] || sec.companies}</div>`;
    };

    // تخصيص الرسالة لكل شركة في الخلفية (واحدة واحدة)، وتتخزّن فمش بتتعاد
    const pzBusy = new Set(), pzTried = new Set();
    let pzRun = false;
    const pzApply = (id, j) => {
        const row = rows.find(x => x.id === id); if (!row) return;
        Object.assign(row, { message: j.message, wa_url: j.wa_url || row.wa_url, wa_has_text: !!j.wa_has_text, custom: true });
        const el = root.querySelector(`.dk-card[data-id="${id}"]`);
        if (el && !el.querySelector('.dk-msgbox.editing')) el.outerHTML = card(row);
    };
    const pzOne = async (id, force) => {
        pzBusy.add(id);
        const el0 = root.querySelector(`.dk-card[data-id="${id}"]`); const row0 = rows.find(x => x.id === id);
        if (el0 && row0 && !el0.querySelector('.dk-msgbox.editing')) el0.outerHTML = card(row0);
        try { pzApply(id, await api('/api/admin/outreach-desk/leads/' + id + '/personalize', force ? { force: '1' } : {})); return true; }
        catch (err) { return false; }
        finally { pzBusy.delete(id); }
    };
    const personalizeQueue = async () => {
        if (pzRun) return; pzRun = true;
        try {
            for (const r of rows.slice()) {
                if (!r.has_report || r.custom || r.blocked || (r.desk && r.desk.action) || pzTried.has(r.id)) continue;
                pzTried.add(r.id);
                if (!await pzOne(r.id, false)) break; // الذكاء الاصطناعي مش متاح: نوقف ونسيب القالب العادي
            }
        } finally { pzRun = false; }
    };

    const load = async (keepScroll) => {
        const searching = !!(state.q || '').trim();
        const q = new URLSearchParams({ country: searching ? '' : state.country, view: searching ? 'all' : state.view, tier: searching ? '' : state.tier, q: state.q, page: state.page });
        const r = await api('/api/admin/outreach-desk/leads?' + q.toString());
        csrf = r.csrf_token || csrf; staffName = r.staff_name || ''; me = r.me || me; counts = r.counts || []; tiers = r.tiers || {}; rows = r.rows || []; total = r.total || 0; pages = r.pages || 1; onboardingBlocked = !!r.onboarding_blocked; lostReasons = r.lost_reasons || lostReasons; canSeeTeam = !!r.can_see_team; DESK_TAGS = r.desk_tags || DESK_TAGS;
        if (!state.country && counts.length && !searching) { state.country = counts[0].country; return load(keepScroll); }
        render();
        loadFunnel();
        loadTeamToday();
        loadSignups();
        loadViewers();
        personalizeQueue();
        if (!keepScroll) window.scrollTo({ top: 0, behavior: 'smooth' });
    };

    const mark = async (id, action, note, reason, followupAt) => {
        const row = rows.find(x => x.id === id); if (!row) return;
        const r = await api('/api/admin/outreach-desk/leads/' + id + '/action', { action, note, reason: reason || '', followup_at: followupAt || '' });
        const c = cur(), prev = row.desk?.action ? BUCKET[row.desk.action] : 'todo', next = action === 'undo' ? 'todo' : BUCKET[action];
        if (prev !== next) { c[prev] = Math.max(0, (c[prev] || 0) - 1); c[next] = (c[next] || 0) + 1; }
        row.desk = r;
        const el = root.querySelector(`.dk-card[data-id="${id}"]`);
        if (el) { el.outerHTML = card(row); }
        const tabs = root.querySelector('.dk-tabs'); if (tabs) tabs.innerHTML = VIEWS.map(([k, l, key]) => `<button class="dk-tab ${state.view === k ? 'on' : ''}" data-view="${k}">${l} <b>${key ? (c[key] || 0) : (c.total || 0)}</b></button>`).join('');
        toast(action === 'undo' ? 'اتمسح تسجيل الإرسال ✅' : 'اتسجّل: ' + (ACTION_LABEL[action] || action) + ' ✅');
        funnelFor = null; loadFunnel();
        teamLoaded = false; loadTeamToday();
    };

    const refreshTabs = () => { const c = cur(), tabs = root.querySelector('.dk-tabs'); if (tabs) tabs.innerHTML = VIEWS.map(([k, l, key]) => `<button class="dk-tab ${state.view === k ? 'on' : ''}" data-view="${k}">${l} <b>${key ? (c[key] || 0) : (c.total || 0)}</b></button>`).join(''); };
    // شركة اتبعتلها موظف تاني (أو ألغت الاشتراك): بتتشال من القايمة في لحظتها
    const dropRows = (ids, msg) => {
        const c = cur();
        ids.forEach(id => {
            const row = rows.find(x => x.id === id);
            if (row && !row.desk?.action) c.todo = Math.max(0, (c.todo || 0) - 1);
            rows = rows.filter(x => x.id !== id); total = Math.max(0, total - 1);
            const el = root.querySelector(`.dk-card[data-id="${id}"]`); if (el) el.remove();
        });
        refreshTabs(); if (msg) toast(msg, true);
    };
    // تحديث كل 8 ثواني: اللي اتبعتلها موظف تاني بيختفي من قايمتي
    const poll = async () => {
        if (document.hidden || !['todo', 'weak'].includes(state.view)) return;
        const ids = rows.filter(r => !r.desk?.action).map(r => r.id); if (!ids.length) return;
        try {
            const d = await api('/api/admin/outreach-desk/claimed?ids=' + ids.join(','));
            if ((d.claimed || []).length) dropRows(d.claimed.map(x => x.id), 'اتشالت ' + d.claimed.length + ' شركة من القايمة: اتبعتلها موظف تاني');
        } catch (e) { /* التحديث التلقائي مش حرج */ }
    };

    // دوس «افتح واتساب»: الشركة بتتحجز باسم الموظف في اللحظة دي (لو موظف تاني حجزها قبله الشات مابيفتحش وبتتشال من القايمة)، وبعدها الشات بيفتح بالرسالة جاهزة
    const claimAndOpen = async (a, e) => {
        const el = a.closest('.dk-card'), id = Number(el.dataset.id), row = rows.find(x => x.id === id);
        // في «محتاجة متابعة» فتح واتساب تاني = متابعة جديدة: بنسجّلها عشان المهلة تبدأ من جديد
        const skip = ['replied', 'interested', 'trial', 'subscribed', 'not_interested', 'wrong_number'].concat(state.view === 'followup' ? [] : ['contacted']);
        if (!row || skip.includes(row.desk?.action)) return; // اللينك بيفتح عادي
        e.preventDefault();
        const w = window.open('about:blank', '_blank'); // بنفتح النافذة في نفس الضغطة (عشان المتصفح مايمنعهاش) ونكمّل بعد الحجز
        try {
            await api('/api/admin/outreach-desk/leads/' + id + '/action', {action: 'opened'});
            toast('المحادثة اتفتحت فقط. بعد الإرسال اضغط «أؤكد إرسال الرسالة».');
            if (w) { w.opener = null; w.location.href = a.href; } else toast('المتصفح منع فتح النافذة: الزرار بيتضغط مرة تانية', true);
        } catch (err) {
            if (w) w.close();
            toast(err.message, true);
            if (/اتبعتلها/.test(err.message)) dropRows([id]);
        }
    };

    // كشف الموظفة: شغلها بالتاريخ والتفاصيل، والعملاء اللي جابتهم ونسبتها الشهرية، والراتب، وإجمالي الشهر
    const COMP = { none: 'غير محدد', commission: 'نسبة على العملاء', salary: 'راتب شهري ثابت', both: 'راتب + نسبة' };
    const egp = n => num(Math.round(Number(n || 0))) + ' جنيه';
    const staffUi = { userId: 0, month: new Date().toISOString().slice(0, 7), el: null };
    const staffHtml = d => {
        const r = d.report, c = r.comp, t = r.totals, s = r.summary;
        const picker = (d.staff || []).length ? `<label>الموظف <select data-st-user>${d.staff.map(x => `<option value="${x.user_id}" ${x.user_id === r.staff.user_id ? 'selected' : ''}>${esc(x.name)} (${esc(COMP[x.comp_type])}) · ${x.actions} إجراء${x.profile_missing ? ' · بياناته ناقصة' : ''}</option>`).join('')}</select></label>` : '';
        const compForm = d.can_manage ? `<div class="dk-comp"><b>تعويض ${esc(r.staff.name)}</b>
            <label>النوع <select data-st-type>${Object.entries(COMP).map(([k, l]) => `<option value="${k}" ${c.comp_type === k ? 'selected' : ''}>${l}</option>`).join('')}</select></label>
            <label>النسبة % من الاشتراك الشهري <input type="number" min="0" max="100" step="0.5" data-st-pct value="${esc(c.commission_pct)}"></label>
            <label>الراتب الشهري (جنيه) <input type="number" min="0" step="50" data-st-salary value="${esc(c.monthly_salary)}"></label>
            <input data-st-note placeholder="ملاحظة (اختياري)" maxlength="255" value="${esc(c.note || '')}">
            <button class="dk-btn primary" data-st-save>حفظ</button>${c.updated_by ? `<small class="dk-muted">آخر تعديل: ${esc(c.updated_by)} · ${esc(c.updated_at || '')}</small>` : ''}</div>`
            : `<div class="dk-comp"><b>تعويضك:</b> ${esc(COMP[c.comp_type])}${c.commission_pct ? ' · ' + esc(c.commission_pct) + '% من كل اشتراك شهريًا' : ''}${c.monthly_salary ? ' · راتب ' + egp(c.monthly_salary) : ''}</div>`;
        const p = r.profile || {}, canEdit = d.is_self || d.can_manage;
        const PAY = { vodafone_cash: 'فودافون كاش', instapay: 'إنستاباي', bank: 'تحويل بنكي', cash: 'كاش' };
        const inp = (k, l, type) => `<label>${l}<input data-pf="${k}" type="${type || 'text'}" value="${esc(p[k] || '')}"></label>`;
        const ownerFields = d.can_manage ? inp('job_title', 'المسمى الوظيفي') + inp('start_date', 'تاريخ التعيين', 'date')
            + `<label>الحالة <select data-pf="status">${[['active', 'شغّال'], ['paused', 'موقوف مؤقتًا'], ['left', 'ساب الشغل']].map(([k, l]) => `<option value="${k}" ${p.status === k ? 'selected' : ''}>${l}</option>`).join('')}</select></label>` + inp('internal_note', 'ملاحظة داخلية (للمالك بس)') + inp('daily_goal', 'الهدف اليومي (عدد رسايل)', 'number')
            + `<label class="dk-check"><input type="checkbox" data-pf="id_exempt" ${p.id_exempt ? 'checked' : ''}> معفى من رفع البطاقة والصورة الشخصية</label>` : '';
        const profile = canEdit ? `<div class="dk-comp dk-prof"><b>ملف الموظف</b>
            ${inp('sign_name', 'الاسم في توقيع الرسايل')}${inp('full_name', 'الاسم بالكامل')}${inp('phone', 'رقم التليفون / واتساب', 'tel')}${inp('national_id', 'الرقم القومي أو جواز السفر')}${inp('address', 'العنوان')}
            ${inp('emergency_name', 'شخص للطوارئ')}${inp('emergency_phone', 'تليفون الطوارئ', 'tel')}
            <label>طريقة استلام المستحقات <select data-pf="pay_method"><option value="">—</option>${Object.entries(PAY).map(([k, l]) => `<option value="${k}" ${p.pay_method === k ? 'selected' : ''}>${l}</option>`).join('')}</select></label>
            ${inp('pay_account', 'رقم المحفظة / الحساب')}${ownerFields}
            <button class="dk-btn primary" data-pf-save>حفظ البيانات</button>
            <small class="dk-muted">الرقم القومي ورقم الحساب بيتخزّنوا مشفّرين، ومايظهروش كاملين غير لصاحب الملف ولمالك المنصة (الباقي بيشوف آخر 4 أرقام).</small></div>`
            : `<div class="dk-comp"><b>بيانات الموظف:</b> ${esc(p.full_name || '—')} · ${esc(p.phone || '—')} · ${esc(p.job_title || '—')}${p.start_date ? ' · تعيين ' + esc(p.start_date) : ''} · ${esc(PAY[p.pay_method] || 'طريقة الاستلام غير مسجّلة')} ${esc(p.pay_account || '')}</div>`;
        const ic = r.id_card, loc = r.location, uid = r.staff.user_id, mgr = !!d.can_manage;
        const docUrl = side => `/api/admin/outreach-desk/staff-id-card?side=${side}&user_id=${uid}`;
        const CLIP = { front: 'fclip', back: 'bclip', photo: 'pclip' };
        const del = (attrs, text) => `<button class="dk-btn xs dk-del" ${attrs}>🗑 ${text}</button>`;
        const thumb = (side, label) => {
            const still = ic && ic[side], clip = ic && ic[CLIP[side]];
            if (!still && !clip) return `<div class="dk-doc none"><span>${label}: لسه</span></div>`;
            // الصورة دايمًا هي اللي بتبان أول حاجة (الوش واضح على طول يتأكّد منه نظرة واحدة)؛ الفيديو زرار منفصل جنبها، مش بيغطّيها بعلامة التشغيل
            const media = still
                ? `<a href="${docUrl(side)}" target="_blank" rel="noopener noreferrer"><img src="${docUrl(side)}" alt="${label}"></a>`
                : `<video controls preload="none" playsinline src="${docUrl(CLIP[side])}"></video>`;
            return `<div class="dk-doc">${media}<span>${label} · ${esc(String(clip || still).slice(0, 10))}${clip && still ? ` · <a href="${docUrl(CLIP[side])}" target="_blank" rel="noopener noreferrer">🎥 الفيديو</a>` : ''}</span><span class="dk-delrow">${clip ? del(`data-del-side="${CLIP[side]}"`, 'الفيديو') : ''}${still ? del(`data-del-side="${side}"`, 'الصورة') : ''}</span></div>`;
        };
        // الصور (الشخصية ووش البطاقة وضهرها) للأدمن بس؛ الموظف بيشوف حالة الرفع من غير الصور
        const SIDE_LABEL = { front: 'وش البطاقة', back: 'ضهر البطاقة', photo: 'الصورة الشخصية', fclip: 'فيديو الوش', bclip: 'فيديو الضهر', pclip: 'فيديو الشخصية' };
        const hist = mgr && (r.id_history || []).length ? `<details class="dk-more"><summary>🗂️ النسخ القديمة (${r.id_history.length})</summary><div class="dk-hist">${r.id_history.map(h => `<a href="${docUrl(h.side)}&history_id=${h.id}" target="_blank" rel="noopener noreferrer">${esc(SIDE_LABEL[h.side] || h.side)} · ${esc(String(h.uploaded_at).slice(0, 16))}</a> ${del(`data-del-hist="${h.id}"`, '')}`).join('')}</div></details>` : '';
        const docs = mgr ? `<div class="dk-docs">${thumb('photo', 'الصورة الشخصية')}${thumb('front', 'وش البطاقة')}${thumb('back', 'ضهر البطاقة')}</div>${hist}${ic && (ic.front || ic.back || ic.photo || ic.fclip || ic.bclip || ic.pclip || (r.id_history || []).length) ? `<div>${del('data-del-all', 'حذف كل صور وفيديوهات الموظف (الحالي والقديم) نهائيًا')}</div>` : ''}${(r.doc_views || []).length ? `<small class="dk-muted">آخر اطلاع على الصور: ${r.doc_views.map(v => esc(v.viewer) + ' (' + esc(v.at) + ')').join(' · ')}</small>` : ''}` : '';
        const idStatus = p.id_exempt ? '✅ معفى من رفع البطاقة والصورة الشخصية' : (ic ? (ic.front && ic.photo ? '✅ البطاقة والصورة الشخصية اتسجّلوا' : '⚠️ لسه ناقص: ' + [!ic.front && 'وش البطاقة', !ic.back && 'ضهر البطاقة', !ic.photo && 'الصورة الشخصية'].filter(Boolean).join('، ')) : '');
        const idBox = canEdit ? `<div class="dk-comp dk-id"><b>🪪 البطاقة والصورة الشخصية</b><span>${idStatus}</span>
            ${p.id_exempt ? '' : `<button class="dk-btn primary" data-id-wizard>📷 ${ic && ic.front ? 'إعادة التصوير' : 'التصوير'}</button>
            ${mgr && !d.is_self ? `<button class="dk-btn" data-recapture>🔔 اطلب منه يعيد التصوير</button>${p.recapture_at ? `<small class="dk-muted">اتطلب ${esc(String(p.recapture_at).slice(0, 16))} ولسه ماصوّرش</small>` : ''}` : ''}`}
            <p class="dk-id-note"></p></div>` : '';
        // الموقع للأدمن بس (الإحداثيات والمسافة من العنوان)؛ الموظف بيشوف إنه اتسجّل ومش أكتر
        const locLine = !loc ? 'لسه ماتسجّلش' : `<b>موقع وقت التسجيل (قراءة واحدة، مش تتبّع مباشر)</b> · <a href="${esc(loc.first.maps_url)}" target="_blank" rel="noopener noreferrer">على الخريطة ↗</a> · اتسجّل ${esc(loc.first.at)}${loc.first.accuracy_m != null ? ' · دقة ±' + num(loc.first.accuracy_m) + ' متر' : ''}${loc.count > 1 ? ` · آخر تحديث ${esc(loc.latest.at)}` : ''}
            <br>${!loc.has_address ? '⚠️ مفيش عنوان في الملف عشان نقارنه' : (!loc.address_located ? '⚠️ ماقدرناش نحوّل العنوان لموقع على الخريطة: المقارنة تتعمل يدويًا' : (loc.far ? `🚨 الموقع بعيد <b>${num(loc.distance_km)} كم</b> عن العنوان المسجّل (الحد ${loc.far_km} كم)` : `✅ الموقع قريب من العنوان (${num(loc.distance_km)} كم)`))}`;
        const locBtn = ''; // مفيش زرار موقع: بيتسجّل مع إذن الكاميرا في تصوير البطاقة
        const locBox = mgr ? `<div class="dk-comp dk-loc"><b>📍 الموقع</b><span>${locLine}</span>${locBtn}</div>`
            : (d.is_self ? `<div class="dk-comp dk-loc"><b>📍 الموقع</b><span>${r.location_recorded ? '✅ تم تسجيل الموقع' : 'لسه ماتسجّلش'}</span>${locBtn}</div>` : '');
        const profBanner = (p.missing || []).length ? `<p class="dk-st-msg bad">⚠️ بيانات ناقصة: ${p.missing.map(esc).join('، ')}</p>` : '<p class="dk-st-msg">✅ بيانات الموظف كاملة</p>';
        const tile = (n, l) => `<div class="dk-fn"><b>${n}</b><span>${l}</span></div>`;
        const custs = r.customers.length ? `<table class="dk-tbl"><thead><tr><th>العميل</th><th>الباقة</th><th>اشترك من</th><th>الشهر ده</th><th>الدفع</th><th>قيمة الشهر</th><th>النسبة</th></tr></thead><tbody>${r.customers.map(x => `<tr><td>${esc(x.company)}</td><td>${esc(x.plan)} (${x.cycle === 'yearly' ? 'سنوي' : 'شهري'})</td><td>${esc(String(x.since).slice(0, 10))}</td><td>${x.active_in_month ? '✅ ساري' : '— مش ساري'}</td><td>${!x.active_in_month ? '—' : (x.paid_confirmed ? '✅ مؤكد' : '⏳ بانتظار فاتورة مدفوعة')}</td><td>${x.monthly_egp == null ? '؟' : egp(x.monthly_egp)}</td><td><b>${egp(x.commission_egp)}</b></td></tr>`).join('')}</tbody></table>` : '<p class="dk-muted">لسه مفيش عملاء مدفوعين منسوبين للموظف (العميل بيتنسب لأول موظف سجّل إرسال واتساب ليه).</p>';
        const log = r.log.length ? `<table class="dk-tbl"><thead><tr><th>الوقت</th><th>الشركة</th><th>اللي حصل</th><th>ملاحظة</th></tr></thead><tbody>${r.log.map(x => `<tr><td>${esc(x.at)}</td><td>${esc(x.company)}</td><td>${esc(x.label)}</td><td>${esc(x.note || '')}</td></tr>`).join('')}</tbody></table>` : '<p class="dk-muted">مفيش شغل مسجّل في الشهر ده.</p>';
        return `<div class="dk-modal-box"><button class="dk-btn" data-st-close>✕ إغلاق</button><div class="dk-st-head">${mgr && ic && ic.photo ? `<img class="dk-avatar" src="${docUrl('photo')}" alt="">` : ''}<h2>كشف ${esc(r.staff.name)}</h2></div><p class="dk-st-msg"></p>
            <div class="dk-st-bar">${picker}<label>الشهر <input type="month" data-st-month value="${esc(r.month)}"></label></div>
            <div class="dk-fn-row">${tile(num(s.sent), 'شركات بعتلها')}${tile(num(s.replied), 'ردّوا')}${tile(num(s.trial), 'جرّبوا')}${tile(num(s.subscribed), 'اشتركوا')}${tile(num(r.customers_active), 'عملاء مدفوعين سارين')}</div>
            ${docs}${profBanner}${idBox}${profile}${locBox}${compForm}
            <div class="dk-totals"><span>نسبة مؤكّد دفعها: <b>${egp(t.commission_confirmed_egp)}</b></span>${t.commission_pending_egp > 0 ? `<span class="dk-muted">بانتظار تأكيد الدفع: <b>${egp(t.commission_pending_egp)}</b></span>` : ''}<span>الراتب: <b>${egp(t.salary_egp)}</b></span><span class="tot">الإجمالي المستحق: <b>${egp(t.total_egp)}</b></span></div>
            <h3>العملاء اللي جابتهم</h3>${custs}<h3>سجل الشغل (${r.log.length})</h3><div class="dk-scroll">${log}</div>
            <ul class="dk-notes">${(r.notes || []).map(n => `<li>${esc(n)}</li>`).join('')}</ul></div>`;
    };
    const stMsg = (m, bad) => { const el = staffUi.el && staffUi.el.querySelector('.dk-st-msg'); if (el) { el.textContent = m; el.className = 'dk-st-msg' + (bad ? ' bad' : ''); el.scrollIntoView({ block: 'nearest' }); } };
    // الموقع: مرة واحدة بإذن الموظفة (المتصفح بيسألها)، ومفيش تتبّع مستمر
    const doLocation = () => new Promise((resolve, reject) => {
        if (!navigator.geolocation) return reject(new Error('المتصفح ده مش بيدعم تحديد الموقع'));
        navigator.geolocation.getCurrentPosition(async pos => {
            try { resolve(await api('/api/admin/outreach-desk/staff-location', { lat: pos.coords.latitude, lng: pos.coords.longitude, accuracy: pos.coords.accuracy, consent: '1' })); } catch (e) { reject(e); }
        }, err => reject(new Error(err.code === 1 ? 'إذن الموقع اتمنع: بيتفعّل من القفل اللي جنب رابط الموقع وبعدها المحاولة تتعاد' : 'مقدرناش نحدد الموقع: المحاولة تتعاد')), { enableHighAccuracy: true, timeout: 20000, maximumAge: 0 });
    });
    // الصورة بتتصغّر في المتصفح قبل الرفع (أسرع وأخف على الموبايل)، والسيرفر بيعيد ترميزها كمان
    const shrinkImage = file => new Promise((res, rej) => {
        const img = new Image(), url = URL.createObjectURL(file);
        img.onload = () => {
            const k = Math.min(1, 1600 / Math.max(img.width, img.height)), c = document.createElement('canvas');
            c.width = Math.round(img.width * k); c.height = Math.round(img.height * k); c.getContext('2d').drawImage(img, 0, 0, c.width, c.height); URL.revokeObjectURL(url);
            c.toBlob(b => b ? res(b) : rej(new Error('الصورة مش مقروءة')), 'image/jpeg', 0.85);
        };
        img.onerror = () => { URL.revokeObjectURL(url); rej(new Error('الصورة مش مقروءة')); };
        img.src = url;
    });
    // تصوير تلقائي: الصورة الشخصية (سيلفي) ← وش البطاقة ← (لما البيانات تتقرا صح) قلب البطاقة ← ضهرها ← صفحة مراجعة بالبيانات (تتعدّل وتتحفظ).
    // مفيش زرار تصوير: الكاميرا بتصوّر لوحدها لما الصورة تبقى واضحة وثابتة، وبتكرر لحد ما القراءة تطلع صح
    const wiz = { el: null, stream: null, userId: 0, step: 'front', fields: null, partial: null, timer: null, busy: false, t0: 0, still: 0, prev: null, frontGray: null, fails: 0, mirror: false, best: 0, seen: 0 };
    const WIZ = { sharpMin: 90, sharpMinFace: 25, steadyMax: 8, flipMin: 14, graceMs: 9000, hardGraceMs: 18000, tickMs: 400, w: 320 };
    const wizStop = () => { clearInterval(wiz.timer); wiz.timer = null; clearInterval(wiz.recTimer); clearInterval(wiz.liveTimer); if (wiz.rec) { try { if (wiz.rec.mr.state !== 'inactive') wiz.rec.mr.stop(); } catch (e) { /* خلص */ } wiz.rec = null; } if (wiz.stream) { wiz.stream.getTracks().forEach(t => t.stop()); wiz.stream = null; } };
    const wizClose = () => { wizStop(); if (wiz.el) wiz.el.hidden = true; };
    // الإلغاء في نص الخطوة: الفيديو اللي اتسجّل لحد اللحظة دي بيتحفظ برضو (من غير صورة) ويظهر للمالك، والإغلاق مابيستناش الرفع
    const wizCancel = async () => {
        const r = wiz.rec, side = wiz.step; let clip = null;
        if (r && !wiz.busy && r.mr.state !== 'inactive') {
            clearInterval(wiz.recTimer);
            try { r.mr.stop(); clip = await Promise.race([r.done, new Promise(res => setTimeout(() => res(null), 3000))]); } catch (e) { clip = null; }
        }
        wizClose();
        if (clip && clip.size > 0 && clip.size < 6 * 1024 * 1024) { try { await wizUpload(side, null, clip); } catch (e) { /* الفيديو اختياري: مابنزعجش الموظف */ } }
    };
    // مقطع فيديو قصير لكل لقطة: بيتسجّل من أول الخطوة، وبيتجدّد كل 8 ثواني (بنحتفظ بآخر مقطع بس)، وبيكمّل ثانية وشوية بعد اللقطة الناجحة
    const wizRecStart = () => {
        clearInterval(wiz.recTimer); wiz.rec = null;
        if (!window.MediaRecorder || !wiz.stream) return;
        const mime = ['video/webm;codecs=vp8', 'video/webm', 'video/mp4'].find(m => MediaRecorder.isTypeSupported(m)); if (!mime) return;
        const begin = () => {
            const chunks = []; let mr; try { mr = new MediaRecorder(wiz.stream, { mimeType: mime, videoBitsPerSecond: 1000000 }); } catch (e) { return; }
            mr.ondataavailable = e => { if (e.data && e.data.size) chunks.push(e.data); };
            wiz.rec = { mr, chunks, mime: mime.split(';')[0], done: new Promise(res => { mr.onstop = () => res(chunks.length ? new Blob(chunks, { type: mime.split(';')[0] }) : null); }) };
            try { mr.start(1000); } catch (e) { wiz.rec = null; }
        };
        begin();
        // حفظ تدريجي: كل 4 ثواني بنبعت اللي اتسجّل لحد دلوقتي (بيستبدل المقطع الحالي)، فالفيديو يفضل عندنا حتى لو الموظف قفل التاب فجأة
        clearInterval(wiz.liveTimer); let lastSize = 0;
        wiz.liveTimer = setInterval(() => {
            const r = wiz.rec; if (!r || wiz.busy || !r.chunks.length) return;
            const blob = new Blob(r.chunks, { type: r.mime }); if (blob.size === lastSize || blob.size > 5.5 * 1024 * 1024) return; lastSize = blob.size;
            const side = wiz.step;
            wiz.live = Promise.resolve(wiz.live).then(() => wizUpload(side, null, blob, true)).catch(() => { /* اختياري */ });
        }, 4000);
        wiz.recTimer = setInterval(() => { const old = wiz.rec; if (!old || wiz.busy) return; old.mr.onstop = () => {}; try { old.mr.stop(); } catch (e) { /* خلص */ } begin(); }, 8000);
    };
    const wizClip = async () => {
        const r = wiz.rec; if (!r || r.mr.state === 'inactive') return null;
        await new Promise(res => setTimeout(res, 1200));
        try { r.mr.stop(); } catch (e) { return null; }
        return Promise.race([r.done, new Promise(res => setTimeout(() => res(null), 3000))]);
    };
    const wizUpload = async (side, blob, clip, live) => {
        if (!live) await wiz.live; // أي رفع تدريجي شغال لازم يخلص الأول عشان ما يكتبش فوق المقطع النهائي
        const fd = new FormData(); if (live) fd.append('live', '1'); fd.append('consent', '1'); fd.append('csrf_token', csrf); if (wiz.userId) fd.append('user_id', wiz.userId); if (blob) fd.append(side, blob, side + '.jpg');
        if (clip && clip.size > 0 && clip.size < 6 * 1024 * 1024) fd.append(side + '_clip', clip, side + (clip.type === 'video/mp4' ? '.mp4' : '.webm'));
        const resp = await fetch('/api/admin/outreach-desk/staff-id-card', { method: 'POST', body: fd, credentials: 'same-origin', headers: { 'X-CSRF-Token': csrf } });
        const r = await resp.json().catch(() => null);
        if (!r?.success) throw new Error(r?.error || 'الرفع فشل');
        return r.data;
    };
    const wizMsg = (text, bad) => { const m = wiz.el && wiz.el.querySelector('.dk-cam-msg'); if (m) { m.textContent = text; m.classList.toggle('bad', !!bad); } };
    // المنطقة اللي جوه المربع بالنسبة لإحداثيات الفيديو (الفيديو معروض object-fit:cover، وممكن يكون معكوس في السيلفي)
    const wizRect = () => {
        const view = wiz.el.querySelector('.dk-cam-view'), v = view.querySelector('video'), fr = view.querySelector('.dk-cam-frame');
        if (!v.videoWidth) return null;
        const vr = view.getBoundingClientRect(), f = fr.getBoundingClientRect(), s = Math.max(vr.width / v.videoWidth, vr.height / v.videoHeight);
        const ox = (vr.width - v.videoWidth * s) / 2, oy = (vr.height - v.videoHeight * s) / 2;
        let sx = Math.max(0, (f.left - vr.left - ox) / s); const sy = Math.max(0, (f.top - vr.top - oy) / s), sw = f.width / s, sh = f.height / s;
        if (wiz.mirror) sx = Math.max(0, v.videoWidth - sx - sw);
        return { v, sx, sy, sw: Math.min(sw, v.videoWidth - sx), sh: Math.min(sh, v.videoHeight - sy) };
    };
    // صورة صغيرة رمادية للمنطقة: بنقيس بيها الوضوح (تباين لابلاس) والثبات (الفرق عن اللقطة اللي فاتت)
    const wizGray = () => {
        const r = wizRect(); if (!r) return null;
        const w = WIZ.w, h = Math.max(1, Math.round(w * r.sh / r.sw)), c = document.createElement('canvas'); c.width = w; c.height = h;
        const ctx = c.getContext('2d', { willReadFrequently: true }); ctx.drawImage(r.v, r.sx, r.sy, r.sw, r.sh, 0, 0, w, h);
        const d = ctx.getImageData(0, 0, w, h).data, g = new Float32Array(w * h);
        for (let i = 0; i < g.length; i++) g[i] = 0.299 * d[i * 4] + 0.587 * d[i * 4 + 1] + 0.114 * d[i * 4 + 2];
        return { g, w, h };
    };
    const wizSharp = ({ g, w, h }) => {
        let n = 0, sum = 0, sq = 0;
        for (let y = 1; y < h - 1; y++) for (let x = 1; x < w - 1; x++) { const i = y * w + x, l = 4 * g[i] - g[i - 1] - g[i + 1] - g[i - w] - g[i + w]; sum += l; sq += l * l; n++; }
        const m = sum / n; return sq / n - m * m;
    };
    const wizDiff = (a, b) => { if (!a || !b || a.g.length !== b.g.length) return 255; let s = 0, n = 0; for (let i = 0; i < a.g.length; i += 5) { s += Math.abs(a.g[i] - b.g[i]); n++; } return s / n; };
    const wizBlob = () => {
        const r = wizRect(); if (!r) throw new Error('الكاميرا لسه بتفتح');
        const k = Math.min(1, 1600 / r.sw), c = document.createElement('canvas'); c.width = Math.round(r.sw * k); c.height = Math.round(r.sh * k);
        c.getContext('2d').drawImage(r.v, r.sx, r.sy, r.sw, r.sh, 0, 0, c.width, c.height);
        return new Promise((res, rej) => c.toBlob(b => b ? res(b) : rej(new Error('التصوير فشل')), 'image/jpeg', 0.9));
    };
    const STEPS = {
        front: { title: 'وش البطاقة', cam: 'environment', idle: 'وش البطاقة جوه المربع' },
        back: { title: 'ضهر البطاقة', cam: 'environment', idle: 'قلب البطاقة لضهرها جوه المربع' },
        photo: { title: 'صورة شخصية', cam: 'user', idle: 'الوش جوه الشكل البيضاوي' },
    };
    const wizStart = async (step, text, bad) => {
        wizStop(); wiz.step = step; wiz.busy = false; wiz.prev = null; wiz.still = 0; wiz.best = 0; wiz.seen = 0; wiz.t0 = Date.now(); wiz.mirror = STEPS[step].cam === 'user';
        const st = STEPS[step];
        wiz.el.innerHTML = `<div class="dk-cam-box"><button class="dk-btn" data-wz-close>✕ إلغاء</button><h3>${esc(st.title)}</h3>
            <div class="dk-cam-view ${wiz.mirror ? 'mirror' : ''}"><video autoplay playsinline muted></video><div class="dk-cam-frame ${step === 'photo' ? 'oval' : ''}"></div></div>
            <p class="dk-cam-msg ${bad ? 'bad' : ''}">${esc(text || st.idle)}</p><p class="dk-cam-hint"></p>
            <div class="dk-cam-actions">${step === 'photo' ? '' : `<label class="dk-btn">🖼️ اختيار صورة من الجهاز<input type="file" accept="image/*" capture="environment" hidden data-wz-file></label>`}
            ${step === 'front' ? '<button class="dk-btn" data-wz-manual>✍️ كتابة البيانات يدويًا</button>' : (step === 'back' ? '<button class="dk-btn" data-wz-skip>تخطّي</button>' : '')}</div></div>`;
        try {
            wiz.stream = await navigator.mediaDevices.getUserMedia({ video: { facingMode: { ideal: st.cam }, width: { ideal: 1920 }, height: { ideal: 1080 } }, audio: false });
            const v = wiz.el.querySelector('video'); v.srcObject = wiz.stream;
            try { await wiz.stream.getVideoTracks()[0].applyConstraints({ advanced: [{ focusMode: 'continuous' }] }); } catch (e) { /* مش كل الكاميرات بتدعم ضبط الفوكس */ }
            wiz.timer = setInterval(wizTick, WIZ.tickMs); wizRecStart();
        } catch (e) {
            // السلفي لازم يكون كاميرا حية فعلًا: لو اتمنعت، مفيش بديل باختيار صورة
            wizMsg(step === 'photo' ? 'الكاميرا مش متاحة أو الإذن اتمنع: الصورة الشخصية لازم تتصوّر لايف، لازم تدّي إذن الكاميرا وتجرّب تاني' : 'الكاميرا مش متاحة أو الإذن اتمنع: اختيار صورة من الجهاز', true);
            wiz.el.querySelector('.dk-cam-view').hidden = step !== 'photo';
        }
    };
    const wizTick = async () => {
        if (wiz.busy || !wiz.el || wiz.el.hidden || Date.now() < wiz.t0) return;
        const cur = wizGray(); if (!cur) return;
        const hint = wiz.el.querySelector('.dk-cam-hint'), face = wiz.step === 'photo';
        const steady = wizDiff(cur, wiz.prev) < WIZ.steadyMax; wiz.prev = cur; wiz.still = steady ? wiz.still + 1 : 0;
        const sharp = wizSharp(cur), min = face ? WIZ.sharpMinFace : WIZ.sharpMin;
        const flipped = wiz.step !== 'back' || wizDiff(cur, wiz.frontGray) > WIZ.flipMin; // الضهر لازم يختلف عن الوش
        const waited = Date.now() - wiz.t0 > WIZ.graceMs;
        // السلفي مفيهوش تخطّي ولا اختيار من الجهاز (لازم كاميرا حية): لو كاميرا الموظف ضعيفة ومستحملتش توصل للوضوح المطلوب أبدًا، بعد مهلة أطول بنصوّر أيًا كان الوضوح
        // عشان الخطوة متقفلش للأبد، وفحص الوش بالذكاء الاصطناعي (بعد الرفع) هو اللي بيتأكد إن اللقطة فيها وش فعلًا
        const hardWait = face && Date.now() - wiz.t0 > WIZ.hardGraceMs;
        // الفوكس التلقائي بياخد ثواني: مابنصوّرش غير لما الوضوح يوصل قريب من أحسن وضوح شفناه في الخطوة دي
        wiz.seen++; wiz.best = Math.max(wiz.best, sharp);
        const focused = wiz.seen >= 4 && sharp >= 0.75 * wiz.best;
        if (!flipped) hint.textContent = '↩️ لسه على وش البطاقة';
        else if (!steady) hint.textContent = '⏳ الكاميرا بتتحرك';
        else if (sharp < min) hint.textContent = '🔍 الصورة لسه مش واضحة: تقريب أو تبعيد شوية';
        else hint.textContent = '✅ واضحة وثابتة… بنصوّر';
        // بنصوّر لما تبقى واضحة وثابتة، أو بعد مهلة لو الكاميرا نفسها مش بتديل أوضح من كده
        if (flipped && wiz.still >= 2 && ((sharp >= min && focused) || (waited && sharp >= min / 2.5) || hardWait)) await wizShoot(cur);
    };
    const wizShoot = async cur => {
        wiz.busy = true;
        try { const blob = await wizBlob(); wizMsg('📷 بنصوّر…'); const clip = await wizClip(); await wizProcess(blob, cur, clip); } catch (err) { wiz.busy = false; wizMsg(err.message, true); }
    };
    const wizReview = () => {
        wizStop(); const f = wiz.fields || wiz.partial || {};
        const extra = f.birth_date ? `ميلاد ${f.birth_date} · ${f.gender === 'male' ? 'ذكر' : 'أنثى'} · ${f.governorate}` : '';
        wiz.el.innerHTML = `<div class="dk-cam-box"><button class="dk-btn" data-wz-close>✕ إغلاق</button><h3>البيانات اللي اتقرت من البطاقة</h3>
            <p class="dk-cam-msg">${esc(extra)}</p>
            <div class="dk-comp"><label>الاسم بالكامل<input data-wz-f="full_name" value="${esc(f.full_name || '')}"></label>
            <label>الرقم القومي<input data-wz-f="national_id" inputmode="numeric" value="${esc(f.national_id || '')}"></label>
            <label>العنوان<input data-wz-f="address" value="${esc(f.address || '')}"></label>
            <label>رقم التليفون / واتساب<input data-wz-f="phone" type="tel" value=""></label>
            <label>شخص للطوارئ<input data-wz-f="emergency_name" value=""></label>
            <label>تليفون الطوارئ<input data-wz-f="emergency_phone" type="tel" value=""></label>
            <label>طريقة استلام المستحقات<select data-wz-f="pay_method"><option value="">—</option><option value="vodafone_cash">فودافون كاش</option><option value="instapay">إنستاباي</option><option value="bank">تحويل بنكي</option><option value="cash">كاش</option></select></label>
            <label>رقم المحفظة / الحساب<input data-wz-f="pay_account" value=""></label></div>
            <p class="dk-cam-msg bad" data-wz-err></p><div class="dk-cam-actions"><button class="dk-btn primary" data-wz-save>✅ حفظ</button></div></div>`;
    };
    const wizProcess = async (blob, gray, clip) => {
        const step = wiz.step; wiz.busy = true; wizMsg(step === 'front' ? '📖 بنقرا البطاقة…' : '⬆️ بيترفع…');
        try {
            const d = await wizUpload(step, blob, clip);
            if (step === 'photo') return wizStart('front');
            if (step === 'back') return wizReview();
            const ex = d.extract, f = ex && ex.ok ? ex.fields : null;
            wiz.partial = f;
            if (f && f.full_name && f.national_id && !f.warning) { wiz.fields = f; wiz.frontGray = gray || null; await wizStart('back', '✅ اتقرت البطاقة صح. قلب البطاقة لضهرها'); wiz.t0 = Date.now() + 1500; }
            else { wiz.fails++; await wizStart('front', (ex && ex.error) || 'مقدرناش نقرا الاسم والرقم القومي صح: بنحاول تاني (الإضاءة كويسة ومن غير لمعان)', true); wiz.t0 = Date.now() + 2500; }
        } catch (err) { wiz.busy = false; wizMsg(err.message, true); wiz.t0 = Date.now() + 3000; }
    };
    const openWizard = userId => {
        if (!wiz.el) {
            wiz.el = document.createElement('div'); wiz.el.className = 'dk-modal dk-cam'; wiz.el.dir = 'rtl'; document.body.appendChild(wiz.el);
            wiz.el.addEventListener('click', async e => {
                const t = e.target.closest('button'); if (!t) return;
                try {
                    if (t.dataset.wzClose !== undefined) return wizCancel();
                    if (t.dataset.wzManual !== undefined) return wizReview();
                    if (t.dataset.wzSkip !== undefined) return wizReview();
                    if (t.dataset.wzSave !== undefined) {
                        const body = {}; if (wiz.userId) body.user_id = wiz.userId;
                        // الاسم والرقم القومي والعنوان بيتبعتوا دايمًا (اللي اتقرا من البطاقة)، والباقي بس لو اتكتب: عشان ما نمسحش بيانات محفوظة قبل كده
                        const core = ['full_name', 'national_id', 'address'];
                        wiz.el.querySelectorAll('[data-wz-f]').forEach(el => { if (core.includes(el.dataset.wzF) || el.value !== '') body[el.dataset.wzF] = el.value; });
                        t.disabled = true;
                        try { await api('/api/admin/outreach-desk/staff-profile', body); } catch (err) { t.disabled = false; wiz.el.querySelector('[data-wz-err]').textContent = err.message; return; }
                        wizClose(); toast('اتحفظت البيانات ✅');
                        if (staffUi.el && !staffUi.el.hidden) await loadStaff();
                        await load(true);
                    }
                } catch (err) { wizMsg(err.message, true); }
            });
            wiz.el.addEventListener('change', async e => {
                const f = e.target.files && e.target.files[0]; if (!f || e.target.dataset.wzFile === undefined) return;
                // اختيار صورة من الجهاز برضو بياخد المقطع اللي كان بيتسجّل من الكاميرا المفتوحة قدامه (نفس المعاينة الحية اللي شايفها)
                wiz.busy = true; try { const clip = await wizClip(); await wizProcess(await shrinkImage(f), null, clip); } catch (err) { wiz.busy = false; wizMsg(err.message, true); }
            });
        }
        wiz.userId = userId || 0; wiz.fields = null; wiz.partial = null; wiz.frontGray = null; wiz.fails = 0; wiz.el.hidden = false;
        // الموقع بيتطلب في نفس اللحظة مع الكاميرا (المتصفح بيعرض الإذنين مع بعض). للموظف نفسه بس، ومرة واحدة، وفشله مابيوقفش التصوير
        if (!wiz.userId && me.location_recorded !== true) doLocation().then(() => { me.location_recorded = true; }).catch(() => { /* الموقع اختياري هنا */ });
        wizStart('photo');
    };
    // المساعد الذكي: بيقترح ردّ احترافي من سكرين شات أو رسالة، ومايحفظش حاجة لحد ما الموظفة تراجع وتدوس «تسجيل»
    const asst = { userId: 0, el: null, result: null, matches: [], matchId: 0, fixedId: 0, fixedLabel: '', context: '', history: [] };
    const ASST_QUICK = [['✂️ اختصريه', 'اختصري الردّ أكتر من غير ما تغيّري المعنى'], ['😊 خليها أرسمي', 'خليها رسمية أكتر'], ['🌐 English', 'rewrite the reply in English'], ['🇹🇷 Türkçe', 'rewrite the reply in Turkish']];
    const asstRender = () => {
        const r = asst.result;
        const matchOpts = asst.matches.map(m => `<option value="${m.id}">${esc(m.company)} · ${esc(m.phone_intl || m.phone)}</option>`).join('');
        const thread = asst.history.length ? `<div class="dk-asst-thread">${asst.history.map(t => `<div class="dk-asst-msg ${t.role}">${t.role === 'assistant' ? '🤖 ' : '🙋 '}${esc(t.text)}</div>`).join('')}</div>` : '';
        asst.el.innerHTML = `<div class="dk-modal-box"><button class="dk-btn" data-asst-close>✕ إغلاق</button>
            <h2>🤖 المساعد الذكي</h2>
            <p class="dk-muted">اكتبي اللي قالته الشركة أو ارفعي سكرين شات واتساب، والمساعد بيقترح ردّ احترافي بنفس اللغة. هو بيقترح بس، إنتِ اللي بتبعتي وبتسجّلي. تقدري تكملي الكلام معاه («اختصريه»، «بالإنجليزي»...) وهو هيفتكر اللي قبله.</p>
            ${asst.fixedId ? `<p class="dk-b">📌 عن شركة: ${esc(asst.fixedLabel)}</p><p class="dk-muted">✅ واخد باله من نواقصها وآخر تواصل معاها، مش لازم تشرحيله من الأول</p>` : ''}
            ${thread}
            <div class="dk-comp"><textarea class="dk-msgbox" data-asst-msg rows="3" placeholder="مثلًا: قالت هتكلمنا بعد 3 أيام، أو سيبي الخانة دي فاضية لو هترفعي سكرين بس"></textarea>
            <label class="dk-btn">📷 رفع سكرين شات (اختياري)<input type="file" accept="image/*" hidden data-asst-img></label><span class="dk-muted" data-asst-imgname></span>
            <button class="dk-btn primary" data-asst-send>📨 ابعتي للمساعد</button>${asst.history.length ? '<button class="dk-btn" data-asst-reset>🔄 محادثة جديدة</button>' : ''}</div>
            <p class="dk-cam-msg" data-asst-status hidden></p>
            ${r ? `<div class="dk-comp dk-asst-result">
                ${r.company_hint ? `<div class="dk-line"><span class="dk-label">🏢 شركة محتملة</span>${esc(r.company_hint)}</div>` : ''}
                <div class="dk-line"><span class="dk-label">📝 ملخص</span>${esc(r.summary || '—')}</div>
                <div class="dk-label">💬 الردّ المقترح (${esc({ ar: 'عربي', en: 'إنجليزي', tr: 'تركي' }[r.language] || r.language)})</div>
                <textarea class="dk-msgbox" rows="5" readonly data-asst-reply>${esc(r.suggested_reply || '')}</textarea>
                <div class="dk-actions"><button class="dk-btn primary" data-asst-copy>📋 نسخ الردّ</button>${ASST_QUICK.map(([l, q]) => `<button class="dk-btn xs" data-asst-quick="${esc(q)}">${l}</button>`).join('')}</div>
                <div class="dk-comp dk-asst-apply" ${asst.userId && !asst.fixedId ? 'hidden' : ''}><b>📌 ${asst.fixedId ? 'تسجيل على ' + esc(asst.fixedLabel) : 'تسجيل على شركة'}</b>
                    ${asst.fixedId ? '' : `<input class="dk-note" data-asst-search placeholder="دوّري على اسم الشركة أو الرقم…" value="${esc(r.company_hint || '')}">
                    ${asst.matches.length ? `<select data-asst-match>${matchOpts}</select>` : (asst.searched ? '<span class="dk-muted">مفيش نتيجة، جرّبي اسم تاني</span>' : '')}`}
                    <select data-asst-action>${ACTIONS.map(([k, l]) => `<option value="${k}" ${k === 'replied' ? 'selected' : ''}>${l}</option>`).join('')}</select>
                    <input class="dk-note" data-asst-note value="${esc(r.summary || '')}" placeholder="ملاحظة">
                    <input type="datetime-local" data-asst-followup value="${r.followup_date ? esc(r.followup_date.replace(' ', 'T').slice(0, 16)) : ''}">
                    <button class="dk-btn primary" data-asst-apply>📌 تسجيل</button></div>
            </div>` : ''}</div>`;
    };
    const openAssistant = (leadId, signup) => {
        if (!asst.el) {
            asst.el = document.createElement('div'); asst.el.className = 'dk-modal'; asst.el.dir = 'rtl'; document.body.appendChild(asst.el);
            const status = (msg, bad) => { const el = asst.el.querySelector('[data-asst-status]'); if (!el) return; el.textContent = msg; el.hidden = !msg; el.classList.toggle('bad', !!bad); };
            asst.el.addEventListener('change', e => {
                if (e.target.dataset.asstImg !== undefined) { const n = asst.el.querySelector('[data-asst-imgname]'); if (n) n.textContent = e.target.files[0] ? '📎 ' + e.target.files[0].name : ''; }
            });
            let searchTimer;
            asst.el.addEventListener('input', e => {
                if (e.target.dataset.asstSearch === undefined) return;
                clearTimeout(searchTimer);
                searchTimer = setTimeout(async () => {
                    const q = e.target.value.trim(); if (!q) { asst.matches = []; asst.searched = false; return asstRender(); }
                    try { const r = await api('/api/admin/outreach-desk/leads?view=all&country=' + encodeURIComponent(state.country) + '&q=' + encodeURIComponent(q)); asst.matches = (r.rows || []).slice(0, 8); }
                    catch (err) { asst.matches = []; }
                    asst.searched = true; asstRender();
                    const inp = asst.el.querySelector('[data-asst-search]'); if (inp) { inp.focus(); inp.setSelectionRange(inp.value.length, inp.value.length); }
                }, 350);
            });
            asst.el.addEventListener('click', async e => {
                const t = e.target.closest('button'); if (!t) return;
                try {
                    if (t.dataset.asstClose !== undefined) { asst.el.hidden = true; return; }
                    if (t.dataset.asstCopy !== undefined) { const box = asst.el.querySelector('[data-asst-reply]'); toast(await copy(box.value) ? 'اتنسخ الردّ ✅' : 'مقدرتش أنسخ'); return; }
                    if (t.dataset.asstSend !== undefined || t.dataset.asstQuick !== undefined) {
                        const msg = t.dataset.asstQuick !== undefined ? t.dataset.asstQuick : (asst.el.querySelector('[data-asst-msg]')?.value || '');
                        const file = t.dataset.asstQuick !== undefined ? null : (asst.el.querySelector('[data-asst-img]') || {}).files?.[0];
                        if (!msg.trim() && !file) { status('اكتبي حاجة أو ارفعي سكرين الأول', true); return; }
                        t.disabled = true; status('⏳ المساعد بيقرا…');
                        const fd = new FormData(); fd.append('message', msg); fd.append('csrf_token', csrf); if (file) fd.append('image', file); if (asst.context) fd.append('lead_context', asst.context); if (asst.userId) fd.append('user_id', asst.userId);
                        // المحادثة المحفوظة في قاعدة البيانات لنفس الشركة هي المصدر؛ من غير شركة مربوطة، السجل بيتبعت من المتصفح بس
                        if (asst.fixedId) fd.append('lead_id', asst.fixedId); else fd.append('history', JSON.stringify(asst.history.map(h => ({ role: h.role, text: h.text }))));
                        try {
                            const resp = await fetch('/api/admin/outreach-desk/assistant', { method: 'POST', body: fd, credentials: 'same-origin', headers: { 'X-CSRF-Token': csrf } });
                            const r = await resp.json().catch(() => null);
                            if (!r?.success) throw new Error(r?.error || 'المساعد مقدرش يرد');
                            asst.history.push({ role: 'user', text: msg.trim() || '[سكرين مرفق]' });
                            asst.history.push({ role: 'assistant', text: r.data.suggested_reply || '' });
                            asst.result = r.data; asst.matches = []; asst.searched = false; status(''); asstRender();
                            const box = asst.el.querySelector('[data-asst-msg]'); if (box) box.value = '';
                            if (r.data.company_hint && !asst.fixedId) asst.el.querySelector('[data-asst-search]')?.dispatchEvent(new Event('input', { bubbles: true }));
                        } catch (err) { status(err.message, true); } finally { t.disabled = false; }
                        return;
                    }
                    if (t.dataset.asstReset !== undefined) { asst.history = []; asst.result = null; status(''); asstRender(); return; }
                    if (t.dataset.asstApply !== undefined) {
                        const sel = asst.el.querySelector('[data-asst-match]'), id = asst.fixedId || (sel ? Number(sel.value) : 0);
                        if (!id) { toast('اختاري الشركة الأول من نتايج البحث', true); return; }
                        const action = asst.el.querySelector('[data-asst-action]').value, note = asst.el.querySelector('[data-asst-note]').value, followupAt = (asst.el.querySelector('[data-asst-followup]').value || '').replace('T', ' ');
                        t.disabled = true;
                        try { await api('/api/admin/outreach-desk/leads/' + id + '/action', { action, note, reason: '', followup_at: followupAt }); toast('اتسجّل على الشركة ✅'); asst.el.hidden = true; await load(true); }
                        catch (err) { toast(err.message, true); } finally { t.disabled = false; }
                        return;
                    }
                } catch (err) { status(err.message, true); }
            });
        }
        asst.result = null; asst.matches = []; asst.searched = false; asst.history = []; asst.userId = 0;
        if (signup) {
            // مشترك جديد: السيرفر هو اللي بيبني سياقه (حالته وإيه اللي عمله)، والمحادثة بتتحفظ على شركته لو جاي من حملة
            asst.userId = signup.user.id; asst.fixedId = (signup.source && signup.source.lead_id) || 0; asst.fixedLabel = signup.user.name + ' (مشترك جديد)'; asst.context = '';
            asstRender(); asst.el.hidden = false;
            if (asst.fixedId) { const forId = asst.fixedId; api('/api/admin/outreach-desk/leads/' + forId + '/assistant-history').then(r => { if (asst.fixedId !== forId || !asst.el || asst.el.hidden) return; if ((r.history || []).length) { asst.history = r.history.map(h => ({ role: h.role, text: h.text })); asstRender(); } }).catch(() => { /* تبدأ من غير سجل قديم */ }); }
            return;
        }
        const row = leadId ? rows.find(x => x.id === leadId) : null;
        asst.fixedId = row ? leadId : 0; asst.fixedLabel = row ? row.company + ' · ' + (row.phone_intl || row.phone) : '';
        asst.context = row ? [
            'الاسم: ' + row.company, row.score != null ? 'درجة الفحص: ' + row.score + '/100' : '',
            (row.gaps || []).length ? 'النواقص اللي عندها: ' + row.gaps.join(' · ') : '',
            row.desk && row.desk.note ? 'آخر ملاحظة متسجّلة: ' + row.desk.note : '',
            row.desk && row.desk.action ? 'آخر نتيجة متسجّلة: ' + (ACTION_LABEL[row.desk.action] || row.desk.action) + (row.desk.at ? ' بتاريخ ' + row.desk.at : '') : '',
            row.email_step > 0 ? 'اتبعتلها إيميل قبل كده (خطوة ' + row.email_step + ')' : '',
        ].filter(Boolean).join('\n') : '';
        asstRender(); asst.el.hidden = false;
        if (asst.fixedId) {
            const forId = asst.fixedId;
            api('/api/admin/outreach-desk/leads/' + forId + '/assistant-history').then(r => {
                if (asst.fixedId !== forId || !asst.el || asst.el.hidden) return; // اتقفل أو اتغيّرت الشركة قبل ما الطلب يرجع
                if ((r.history || []).length) { asst.history = r.history.map(h => ({ role: h.role, text: h.text })); asstRender(); }
            }).catch(() => { /* لو فشل، المحادثة تبدأ عادي من غير سجل قديم */ });
        }
    };
    const openStaff = async () => {
        if (!staffUi.el) {
            staffUi.el = document.createElement('div'); staffUi.el.className = 'dk-modal'; staffUi.el.dir = 'rtl'; document.body.appendChild(staffUi.el);
            staffUi.el.addEventListener('click', async e => {
                const t = e.target.closest('button'); if (!t) return;
                try {
                    if (t.dataset.stClose !== undefined) { staffUi.el.hidden = true; return; }
                    if (t.classList.contains('dk-del')) {
                        // ضغطتين عشان مايتحذفش بالغلط: الأولى بتجهّز والتانية بتحذف نهائيًا (من غير أي أثر)
                        if (!t.dataset.armed) { t.dataset.armed = '1'; t.dataset.txt = t.textContent; t.textContent = '⚠️ اضغط تاني للحذف النهائي'; setTimeout(() => { if (t.isConnected && t.dataset.armed) { delete t.dataset.armed; t.textContent = t.dataset.txt; } }, 4000); return; }
                        const body = { user_id: staffUi.userId };
                        if (t.dataset.delAll !== undefined) body.all = '1'; else if (t.dataset.delHist) body.history_id = t.dataset.delHist; else body.side = t.dataset.delSide;
                        t.disabled = true; await api('/api/admin/outreach-desk/staff-id-delete', body); await loadStaff(); stMsg('اتحذف نهائيًا ✅'); return;
                    }
                    if (t.dataset.recapture !== undefined) { t.disabled = true; t.textContent = '⏳ بيتبعت…'; try { await api('/api/admin/outreach-desk/staff-recapture', { user_id: staffUi.userId }); } catch (err) { t.disabled = false; t.textContent = '🔔 اطلب منه يعيد التصوير'; throw err; } await loadStaff(); const nb = staffUi.el.querySelector('[data-recapture]'); if (nb) { nb.textContent = '✅ اتطلب منه'; nb.disabled = true; } stMsg('اتطلب منه إعادة التصوير: التنبيه هيظهر له أول ما يفتح المكتب ✅'); return; }
                    if (t.dataset.idWizard !== undefined) { openWizard(staffUi.isSelf ? 0 : staffUi.userId); return; }
                    if (t.dataset.locSave !== undefined) { t.disabled = true; try { await doLocation(); me.location_recorded = true; await loadStaff(); stMsg('اتسجّل موقعك ✅'); } finally { t.disabled = false; } return; }
                    if (t.dataset.pfSave !== undefined) {
                        const body = { user_id: staffUi.userId };
                        staffUi.el.querySelectorAll('[data-pf]').forEach(el => { body[el.dataset.pf] = el.type === 'checkbox' ? (el.checked ? '1' : '0') : el.value; });
                        const saved = await api('/api/admin/outreach-desk/staff-profile', body); await loadStaff(); stMsg('اتحفظت البيانات ✅' + (saved.profile && saved.profile.released ? ` · رجعت ${saved.profile.released} شركة لقايمة «لسه ماتواصلتش» (الموظف ساب الشغل)` : '')); return;
                    }
                    if (t.dataset.stSave !== undefined) {
                        const q = s => staffUi.el.querySelector(s);
                        await api('/api/admin/outreach-desk/staff-comp', { user_id: staffUi.userId, comp_type: q('[data-st-type]').value, commission_pct: q('[data-st-pct]').value, monthly_salary: q('[data-st-salary]').value, note: q('[data-st-note]').value });
                        await loadStaff(); stMsg('اتحفظ التعويض ✅');
                    }
                } catch (err) { stMsg(err.message, true); }
            });
            staffUi.el.addEventListener('change', async e => {
                try {
                    if (e.target.dataset.stUser !== undefined) { staffUi.userId = Number(e.target.value); await loadStaff(); }
                    if (e.target.dataset.stMonth !== undefined && e.target.value) { staffUi.month = e.target.value; await loadStaff(); }
                } catch (err) { stMsg(err.message, true); }
            });
        }
        staffUi.el.hidden = false; staffUi.el.innerHTML = '<div class="dk-modal-box"><p>جاري التحميل…</p></div>';
        try { await loadStaff(); } catch (err) { staffUi.el.innerHTML = `<div class="dk-modal-box"><button class="dk-btn" data-st-close>✕ إغلاق</button><p class="dk-msg bad">${esc(err.message)}</p></div>`; }
    };
    const loadStaff = async () => {
        const d = await api('/api/admin/outreach-desk/staff-report?month=' + encodeURIComponent(staffUi.month) + (staffUi.userId ? '&user_id=' + staffUi.userId : ''));
        staffUi.userId = d.report.staff.user_id; staffUi.isSelf = !!d.is_self;
        staffUi.el.innerHTML = staffHtml(d);
    };

    const bind = () => {
        // اختصارات الكيبورد في تبويب الشركات: J/K تنقّل · C نسخ الرسالة · W واتساب · Enter تفاصيل · / بحث
        document.addEventListener('keydown', e => {
            if (dkTab !== 'companies' || e.ctrlKey || e.metaKey || e.altKey) return;
            const tag = (e.target.tagName || '').toLowerCase(); if (['input', 'textarea', 'select'].includes(tag) || e.target.isContentEditable) return;
            const cards = [...root.querySelectorAll('.dk-card')]; if (!cards.length) return;
            const k = e.key.toLowerCase();
            const setKb = i => { kbIndex = Math.max(0, Math.min(cards.length - 1, i)); cards.forEach((c, n) => c.classList.toggle('kb', n === kbIndex)); cards[kbIndex].scrollIntoView({ block: 'center', behavior: 'smooth' }); };
            if (k === '/') { e.preventDefault(); root.querySelector('#dkQ')?.focus(); return; }
            if (k === 'j') { e.preventDefault(); setKb(kbIndex + 1); return; }
            if (k === 'k') { e.preventDefault(); setKb(kbIndex < 0 ? 0 : kbIndex - 1); return; }
            const cur = cards[kbIndex]; if (!cur) return;
            if (k === 'c') { e.preventDefault(); cur.querySelector('[data-copy-msg]')?.click(); return; }
            if (k === 'w') { e.preventDefault(); cur.querySelector('a[data-wa]')?.click(); return; }
            if (k === 'enter') { e.preventDefault(); cur.querySelector('[data-toggle-card]')?.click(); return; }
        });
        root.addEventListener('click', async e => {
            const wa = e.target.closest('a[data-wa]');
            if (wa) { claimAndOpen(wa, e); return; }
            const t = e.target.closest('button'); if (!t) return;
            const cardEl = t.closest('.dk-card');
            try {
                if (t.dataset.confirmSent !== undefined && cardEl) { await mark(Number(cardEl.dataset.id), 'contacted', 'تأكيد يدوي من الموظف بعد الإرسال'); return; }
                if (t.dataset.tab) { dkTab = t.dataset.tab; store.set('dk-tab', dkTab); render(); window.scrollTo({ top: 0 }); if (dkTab === 'perf') { loadFunnel(); loadTeamToday(); } return; }
                if (t.dataset.clearSearch !== undefined) { state.q = ''; state.page = 1; await load(true); return; }
                if (t.dataset.editMsg !== undefined && cardEl) {
                    const box = cardEl.querySelector('.dk-msgbox'), on = box.readOnly;
                    box.readOnly = !on; box.classList.toggle('editing', on); t.textContent = on ? '🔒 تثبيت' : '✏️ تعديل قبل النسخ';
                    if (on) { box.focus(); toast('عدّلي الرسالة وبعدين «نسخ الرسالة». زرار واتساب بيفتح الرسالة الأصلية، فاستخدمي النسخ بعد التعديل.'); } return;
                }
                if (t.dataset.leadAll !== undefined) { window.TFLeadDetail.open(Number(t.dataset.leadAll)); return; }
                if (t.dataset.followUp !== undefined) { window.TFLeadDetail.followUp(Number(t.dataset.followUp)); return; }
                if (t.dataset.vwCopy !== undefined) { const v = (viewers || []).find(x => x.id === Number(t.dataset.vwCopy)); toast(v && await copy(v.message) ? 'اتنسخت رسالة المتابعة ✅' : 'مقدرتش أنسخ', false); return; }
                if (t.dataset.vwHist !== undefined) {
                    const box = t.closest('.dk-vw').querySelector('.dk-hist');
                    if (!box.hidden) { box.hidden = true; return; }
                    box.hidden = false; box.innerHTML = '<span class="dk-muted">⏳ بيحمّل السجل…</span>';
                    try {
                        const d = await api('/api/admin/outreach-desk/leads/' + t.dataset.vwHist + '/history');
                        box.innerHTML = (d.events || []).length ? '<ul class="dk-hist-list">' + d.events.map(e => `<li><span>${esc(e.icon)}</span> ${esc(e.text)}${e.by ? ' · <b>' + esc(e.by) + '</b>' : ''} <small class="dk-muted">${esc(rel(e.at))}</small></li>`).join('') + '</ul>' : '<span class="dk-muted">مفيش نشاط متسجّل.</span>';
                    } catch (err) { box.innerHTML = '<span class="dk-muted">تعذّر تحميل السجل.</span>'; }
                    return;
                }
                if (t.dataset.pz !== undefined && cardEl) {
                    const id = Number(cardEl.dataset.id); t.disabled = true; t.textContent = '⏳ بتتكتب…';
                    if (await pzOne(id, true)) toast('اتكتبت رسالة جديدة للشركة دي ✅'); else { toast('الذكاء الاصطناعي مش متاح دلوقتي، جرّبي بعد شوية', true); const row = rows.find(x => x.id === id); const el = root.querySelector(`.dk-card[data-id="${id}"]`); if (el && row) el.outerHTML = card(row); }
                    return;
                }
                if (t.dataset.hist !== undefined && cardEl) {
                    const box = cardEl.querySelector('.dk-hist');
                    if (!box.hidden) { box.hidden = true; return; }
                    box.hidden = false; box.innerHTML = '<span class="dk-muted">⏳ بيحمّل السجل…</span>';
                    try {
                        const d = await api('/api/admin/outreach-desk/leads/' + cardEl.dataset.id + '/history');
                        box.innerHTML = (d.events || []).length ? '<ul class="dk-hist-list">' + d.events.map(e => `<li><span>${esc(e.icon)}</span> ${esc(e.text)}${e.by ? ' · <b>' + esc(e.by) + '</b>' : ''} <small class="dk-muted">${esc(rel(e.at))}</small></li>`).join('') + '</ul>' : '<span class="dk-muted">مفيش أي نشاط متسجّل للشركة دي لسه.</span>';
                    } catch (err) { box.innerHTML = '<span class="dk-muted">تعذّر تحميل السجل.</span>'; }
                    return;
                }
                if (t.dataset.toggleCard !== undefined && cardEl) { const id = Number(cardEl.dataset.id); if (openCards.has(id)) openCards.delete(id); else openCards.add(id); cardEl.classList.toggle('open', openCards.has(id)); t.textContent = openCards.has(id) ? '⌃ إخفاء' : '⌄ التفاصيل والنتيجة'; return; }
                if (t.dataset.seen !== undefined) {
                    const [net, state] = t.dataset.seen.split(':');
                    t.disabled = true;
                    await api('/api/admin/outreach-desk/leads/' + cardEl.dataset.id + '/social', { network: net, state });
                    const y = window.scrollY; await load(true); window.scrollTo(0, y); // الرسالة بتتغيّر على حسب اللي شافته
                    toast('اتسجّل، والرسالة اتحدّثت ✅'); return;
                }
                if (t.dataset.tag !== undefined) {
                    t.disabled = true;
                    const row = rows.find(x => x.id === Number(cardEl.dataset.id)); if (row) row.tag = (await api('/api/admin/outreach-desk/leads/' + cardEl.dataset.id + '/tag', { tag: t.dataset.tag })).tag;
                    const el = root.querySelector(`.dk-card[data-id="${cardEl.dataset.id}"]`); if (el) el.outerHTML = card(row);
                    toast(t.dataset.tag ? 'اتحط التاج ✅' : 'اتمسح التاج ✅'); return;
                }
                if (t.dataset.staffOpen !== undefined) { staffUi.userId = 0; return await openStaff(); }
                if (t.dataset.suDismiss !== undefined) { suSeenAdd(suAlerts.map(x => x.id)); suAlerts = []; document.title = document.title.replace(/^🎉 /, ''); const sl = root.querySelector('.dk-su-alert-slot'); if (sl) sl.innerHTML = ''; return; }
                if (t.dataset.suOpen !== undefined) { const first = suAlerts[0]; suSeenAdd(suAlerts.map(x => x.id)); suAlerts = []; document.title = document.title.replace(/^🎉 /, ''); const sl = root.querySelector('.dk-su-alert-slot'); if (sl) sl.innerHTML = ''; dkTab = 'signups'; store.set('dk-tab', dkTab); render(); await loadSignups(); const card = first && root.querySelector('.dk-su[data-su="' + first.id + '"]'); (card || root.querySelector('.dk-su-box'))?.scrollIntoView({ behavior: 'smooth', block: 'center' }); return; }
                if (t.dataset.cnWa !== undefined) { const a = cnAlerts[Number(t.dataset.cnWa)]; if (a?.wa_url) window.open(a.wa_url, '_blank', 'noopener'); return; }
                if (t.dataset.cnDone !== undefined) { const a = cnAlerts[Number(t.dataset.cnDone)]; if (!a) return; try { await api('/api/admin/outreach-desk/connect-requests/' + a.id + '/handled', {}); } catch (e) { toast(e.message, true); return; } cnAlerts = cnAlerts.filter(x => x.id !== a.id); const sl = root.querySelector('.dk-op-alert-slot'); if (sl) sl.innerHTML = opAlertHtml(); toast('اتسجّل إنك خدتي الطلب ✅', false); return; }
                if (t.dataset.opDismiss !== undefined) { opSeenAdd(opAlerts.map(x => x.key)); opAlerts = []; const sl = root.querySelector('.dk-op-alert-slot'); if (sl) sl.innerHTML = ''; return; }
                if (t.dataset.opWa !== undefined) { const a = opAlerts[Number(t.dataset.opWa)]; if (a?.wa_url) { window.open(a.wa_url, '_blank', 'noopener'); opSeenAdd([a.key]); opAlerts = opAlerts.filter(x => x.key !== a.key); const sl = root.querySelector('.dk-op-alert-slot'); if (sl) sl.innerHTML = opAlertHtml(); } return; }
                if (t.dataset.opCopy !== undefined) { const a = opAlerts[Number(t.dataset.opCopy)]; toast(a && await copy(a.message) ? 'اتنسخت الرسالة ✅' : 'مقدرتش أنسخ', false); return; }
                if (t.dataset.opPerm !== undefined) { try { await Notification.requestPermission(); } catch (e) { /* مش متاح */ } const sl = root.querySelector('.dk-op-alert-slot'); if (sl) sl.innerHTML = opAlertHtml(); return; }
                if (t.dataset.suPerm !== undefined) { try { await Notification.requestPermission(); } catch (e) { /* مش متاح */ } const sl = root.querySelector('.dk-su-alert-slot'); if (sl) sl.innerHTML = suAlertHtml(); return; }
                if (t.dataset.suCopy !== undefined) { const box = t.closest('.dk-su').querySelector('[data-su-msg]'); toast(await copy(box.value) ? 'اتنسخت الرسالة ✅' : 'مقدرتش أنسخ', false); return; }
                if (t.dataset.suAll !== undefined) { signupsAll = !signupsAll; return await loadSignups(); }
                if (t.dataset.suAsst !== undefined) { return openAssistant(0, signups.find(x => x.user.id === Number(t.dataset.suAsst))); }
                if (t.dataset.asstOpen !== undefined) { return openAssistant(); }
                if (t.dataset.asstFor !== undefined) { return openAssistant(Number(t.dataset.asstFor)); }
                if (t.dataset.idWizardMain !== undefined) { openWizard(0); return; }
                if (t.dataset.signSave !== undefined) { const v = (root.querySelector('#dkSign') || {}).value || ''; await api('/api/admin/outreach-desk/staff-profile', { sign_name: v }); toast('اتحفظ اسمك في التوقيع ✅'); return await load(true); }
                if (t.dataset.goHot !== undefined) { const c = counts.find(x => x.hot > 0); if (c) { state.country = c.country; dkTab = 'companies'; store.set('dk-tab', dkTab); state.view = 'hot'; state.tier = ''; state.page = 1; store.set('dk-country', state.country); return await load(); } return; }
                if (t.dataset.goOpened !== undefined) { const c = counts.find(x => x.opened > 0); if (c) { state.country = c.country; dkTab = 'companies'; store.set('dk-tab', dkTab); state.view = 'opened'; state.tier = ''; state.page = 1; store.set('dk-country', state.country); return await load(); } return; }
                if (t.dataset.goFollowup !== undefined) { const c = counts.find(x => x.followup > 0); if (c) { state.country = c.country; dkTab = 'companies'; store.set('dk-tab', dkTab); state.view = 'followup'; state.tier = ''; state.page = 1; store.set('dk-country', state.country); return await load(); } return; }
                if (t.dataset.locFirst !== undefined) { t.disabled = true; try { await doLocation(); me.location_recorded = true; render(); toast('اتسجّل موقعك ✅ شكرًا'); } finally { t.disabled = false; } return; }
                if (t.dataset.copyMsg2 !== undefined) { const box = cardEl.querySelector('.dk-msg2 .dk-msgbox'); toast(await copy(box.value) ? 'اتنسخت رسالة الخدمات ✅' : 'مقدرتش أنسخ', false); return; }
                if (t.dataset.undo !== undefined) { t.disabled = true; await mark(Number(cardEl.dataset.id), 'undo', ''); return; }
                if (t.dataset.country) { state.country = t.dataset.country; state.view = 'todo'; state.tier = ''; state.page = 1; store.set('dk-country', state.country); return await load(); }
                if (t.dataset.view) { state.view = t.dataset.view; state.page = 1; return await load(); }
                if (t.dataset.tier !== undefined) { state.tier = t.dataset.tier; state.page = 1; return await load(); }
                if (t.dataset.page) { state.page += Number(t.dataset.page); return await load(); }
                if (t.dataset.copyPhone !== undefined) { toast(await copy(t.dataset.copyPhone) ? 'اتنسخ ✅' : 'النسخ التلقائي مش متاح: النص بيتظلّل وبيتنسخ يدويًا', false); return; }
                if (t.dataset.copyLink !== undefined) { toast(await copy(t.dataset.copyLink) ? 'اتنسخ لينك التقرير ✅' : 'مقدرتش أنسخ', false); return; }
                if (t.dataset.copyMsg !== undefined) { const box = cardEl.querySelector('.dk-msgbox'); toast(await copy(box.value) ? 'اتنسخت الرسالة ✅' : 'النسخ التلقائي مش متاح: الرسالة بتتظلّل وبتتنسخ يدويًا', false); return; }
                if (t.dataset.act) {
                    const note = cardEl.querySelector('.dk-note')?.value || '', followupAt = (cardEl.querySelector('[data-followup]')?.value || '').replace('T', ' ');
                    let reason = '';
                    if (t.dataset.act === 'not_interested') {
                        const sel = cardEl.querySelector('[data-reason]');
                        if (sel.hidden) { sel.hidden = false; toast('اختاري سبب الرفض وبعدين دوسي تاني', true); return; }
                        reason = sel.value;
                        if (!reason) { toast('لازم تختاري سبب الرفض', true); return; }
                    }
                    t.disabled = true; await mark(Number(cardEl.dataset.id), t.dataset.act, note, reason, followupAt);
                }
            } catch (err) { toast(err.message, true); if (t) t.disabled = false; }
        });
        let timer;
        root.addEventListener('input', e => {
            if (e.target.id !== 'dkQ') return;
            clearTimeout(timer); timer = setTimeout(async () => { state.q = e.target.value.trim(); state.page = 1; try { await load(true); } catch (err) { toast(err.message, true); } const q = root.querySelector('#dkQ'); if (q) { q.focus(); q.setSelectionRange(q.value.length, q.value.length); } }, 350);
        });
        root.addEventListener('change', async e => {
            if (e.target.dataset.tagFree === undefined) return;
            const cardEl = e.target.closest('.dk-card'), id = Number(cardEl.dataset.id), v = e.target.value.trim();
            try {
                const row = rows.find(x => x.id === id); if (row) row.tag = (await api('/api/admin/outreach-desk/leads/' + id + '/tag', { tag: v })).tag;
                const el = root.querySelector(`.dk-card[data-id="${id}"]`); if (el) el.outerHTML = card(row);
                toast(v ? 'اتحط التاج ✅' : 'اتمسح التاج ✅');
            } catch (err) { toast(err.message, true); }
        });
    };

    window.OutreachDesk = {
        init: async panel => {
            P = panel; root = document.getElementById('deskRoot'); if (!root || !P) return;
            state.country = store.get('dk-country') || '';
            try { bind(); await load(true); setInterval(poll, 8000); suAlertCheck(); setInterval(suAlertCheck, 60000); opAlertCheck(); setInterval(opAlertCheck, 60000); } catch (e) { root.innerHTML = `<p class="dk-msg bad">${esc(e.message)}</p>`; }
        },
    };
})();

