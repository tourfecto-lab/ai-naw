/* Creative Studio: brand kit, ready templates, batch variations, cost log, missing files. */
(function () {
    'use strict';
    var panel = document.getElementById('ckPanel');
    if (!panel) { return; }
    var csrf = (document.querySelector('meta[name="csrf-token"]') || {}).content || '';
    var tab = 'kit';
    var kit = null;

    function esc(s) { return String(s == null ? '' : s).replace(/[&<>"']/g, function (c) { return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]; }); }
    function money(n) { return '$' + (Number(n) || 0).toFixed(2); }
    function rid() { var a = new Uint8Array(12); (window.crypto || {}).getRandomValues ? crypto.getRandomValues(a) : a.forEach(function (_, i) { a[i] = Math.floor(Math.random() * 256); }); return 'ck' + Array.prototype.map.call(a, function (b) { return ('0' + b.toString(16)).slice(-2); }).join(''); }

    function api(method, url, body, isForm) {
        var opts = { method: method, credentials: 'same-origin', headers: { 'X-CSRF-Token': csrf, 'Accept': 'application/json' } };
        if (body !== undefined && body !== null) {
            if (isForm) { opts.body = body; } else { opts.headers['Content-Type'] = 'application/json'; opts.body = JSON.stringify(body); }
        }
        return fetch(url, opts).then(function (r) { return r.json().catch(function () { return { success: false, error: 'تعذر قراءة الرد' }; }); })
            .catch(function () { return { success: false, error: 'مشكلة في الاتصال' }; });
    }
    function msg(el, text, ok) { el.textContent = text || ''; el.style.color = ok ? '#16a34a' : '#f87171'; }
    function errText(r) { return (r && (r.error || r.message)) || 'حصل خطأ'; }

    // ---------------------------------------------------------------- brand kit
    function previewHtml(k) {
        var f = (k.fonts && k.fonts[k.font_key]) ? k.fonts[k.font_key].css : 'sans-serif';
        var logo = k.has_logo ? '<img src="/api/creative-studio/brand-kit/logo?t=' + Date.now() + '" alt="" style="height:38px;background:#fff;border-radius:8px;padding:4px">' : '';
        return '<div style="border-radius:14px;padding:22px;color:#fff;background:linear-gradient(160deg,' + esc(k.primary_color) + ',#000 160%);font-family:' + f + ';min-height:150px">' +
            '<div style="display:flex;justify-content:space-between;align-items:center">' + logo + '<span></span></div>' +
            '<div style="font-size:26px;font-weight:800;margin:14px 0 6px">عنوان العرض هنا</div>' +
            '<div style="opacity:.85;margin-bottom:14px">' + esc(k.tone_words || 'كلمات نبرة العلامة') + '</div>' +
            '<span style="display:inline-block;padding:8px 20px;border-radius:99px;background:' + esc(k.secondary_color) + ';color:#111;font-weight:700">' + esc(k.default_cta || 'احجز الآن') + '</span></div>';
    }
    function renderKit() {
        var k = kit;
        var fontOpts = Object.keys(k.fonts || {}).map(function (key) { return '<option value="' + esc(key) + '"' + (key === k.font_key ? ' selected' : '') + '>' + esc(k.fonts[key].label) + '</option>'; }).join('');
        panel.innerHTML = '<div class="p-card" style="padding:18px"><div style="display:grid;grid-template-columns:repeat(auto-fit,minmax(280px,1fr));gap:18px">' +
            '<div><h3>هوية العلامة</h3>' +
            '<label>اللون الأساسي <input type="color" id="ckPrimary" value="' + esc(k.primary_color) + '"></label><br>' +
            '<label>اللون الثانوي <input type="color" id="ckSecondary" value="' + esc(k.secondary_color) + '"></label><br>' +
            '<label>الخط <select id="ckFont" class="p-select">' + fontOpts + '</select></label><br>' +
            '<label>كلمات النبرة (مفصولة بفاصلة) <input id="ckTone" class="p-select" maxlength="300" value="' + esc(k.tone_words) + '" style="width:100%"></label><br>' +
            '<label>الدعوة للإجراء الافتراضية <input id="ckCta" class="p-select" maxlength="60" value="' + esc(k.default_cta) + '" style="width:100%"></label><br>' +
            '<button class="p-btn" id="ckSave" style="margin-top:10px">حفظ الهوية</button> <span id="ckSaveMsg" role="status"></span>' +
            '<hr><label>اللوجو (PNG / JPG / WebP حتى 2 ميجا، بيتعاد ترميزه تلقائيًا؛ SVG غير مسموح) <input type="file" id="ckLogo" accept="image/png,image/jpeg,image/webp"></label>' +
            (k.has_logo ? ' <button class="p-btn outline xs" id="ckLogoDel">حذف اللوجو</button>' : '') + ' <span id="ckLogoMsg" role="status"></span>' +
            '</div><div><h3>معاينة</h3><div id="ckPreview">' + previewHtml(k) + '</div>' +
            '<p class="p-cell-muted" style="margin-top:10px">الهوية دي بتتضاف تلقائيًا لكل صورة وفيديو بتولّده، وبتُستخدم في القوالب الجاهزة.</p>' +
            (k.prompt_preview ? '<details><summary>اللي بيتبعت لنموذج التوليد</summary><code style="direction:ltr;display:block;font-size:12px">' + esc(k.prompt_preview) + '</code></details>' : '') +
            '</div></div></div>';
        function live() {
            var cur = Object.assign({}, k, { primary_color: val('ckPrimary'), secondary_color: val('ckSecondary'), font_key: val('ckFont'), tone_words: val('ckTone'), default_cta: val('ckCta') });
            document.getElementById('ckPreview').innerHTML = previewHtml(cur);
        }
        ['ckPrimary', 'ckSecondary', 'ckFont', 'ckTone', 'ckCta'].forEach(function (id) { document.getElementById(id).addEventListener('input', live); });
        document.getElementById('ckSave').onclick = function () {
            api('POST', '/api/creative-studio/brand-kit', { primary_color: val('ckPrimary'), secondary_color: val('ckSecondary'), font_key: val('ckFont'), tone_words: val('ckTone'), default_cta: val('ckCta') }).then(function (r) {
                if (r.success) { kit = r.data.kit; renderKit(); msg(document.getElementById('ckSaveMsg'), 'اتحفظت ✓', true); } else { msg(document.getElementById('ckSaveMsg'), errText(r)); }
            });
        };
        document.getElementById('ckLogo').onchange = function (e) {
            var f = e.target.files[0]; if (!f) { return; }
            var fd = new FormData(); fd.append('logo', f); fd.append('csrf_token', csrf);
            api('POST', '/api/creative-studio/brand-kit/logo', fd, true).then(function (r) {
                if (r.success) { kit = r.data.kit; renderKit(); msg(document.getElementById('ckLogoMsg'), 'اتحفظ ✓', true); } else { msg(document.getElementById('ckLogoMsg'), errText(r)); }
            });
        };
        var del = document.getElementById('ckLogoDel');
        if (del) { del.onclick = function () { api('POST', '/api/creative-studio/brand-kit/logo/delete', {}).then(function (r) { if (r.success) { kit = r.data.kit; renderKit(); } }); }; }
    }
    function val(id) { return document.getElementById(id).value; }

    // ---------------------------------------------------------------- templates
    function renderTemplates() {
        api('GET', '/api/creative-studio/templates').then(function (r) {
            if (!r.success) { panel.innerHTML = '<div class="p-card" style="padding:18px">' + esc(errText(r)) + '</div>'; return; }
            var d = r.data;
            if (!d.available) { panel.innerHTML = '<div class="p-card" style="padding:18px">' + esc(d.message) + '</div>'; return; }
            var opts = d.templates.map(function (t) { return '<option value="' + esc(t.key) + '">' + esc(t.label) + ' (' + t.width + '×' + t.height + ')</option>'; }).join('');
            panel.innerHTML = '<div class="p-card" style="padding:18px"><div style="display:grid;grid-template-columns:repeat(auto-fit,minmax(280px,1fr));gap:18px"><div>' +
                '<h3>قوالب جاهزة بهويتك</h3><p class="p-cell-muted">من غير توليد بالذكاء الاصطناعي، من غير أي تكلفة.</p>' +
                '<label>القالب <select id="tpKey" class="p-select">' + opts + '</select></label><br>' +
                '<label>العنوان <input id="tpHead" class="p-select" maxlength="120" style="width:100%"></label><br>' +
                '<label>سطر تحت العنوان <input id="tpSub" class="p-select" maxlength="200" style="width:100%"></label><br>' +
                '<label>زر الإجراء (فاضي = الافتراضي من الهوية) <input id="tpCta" class="p-select" maxlength="60" style="width:100%"></label><br>' +
                '<label>شارة (مثلاً خصم 30%) <input id="tpBadge" class="p-select" maxlength="30" style="width:100%"></label><br>' +
                '<label>اسم العميل (لكارت التقييم) <input id="tpAuthor" class="p-select" maxlength="60" style="width:100%"></label><br>' +
                '<label>عدد النجوم <select id="tpStars" class="p-select"><option>5</option><option>4</option><option>3</option><option>2</option><option>1</option></select></label><br>' +
                '<label>رقم صورة خلفية من مكتبتك (اختياري) <input id="tpBg" class="p-select" inputmode="numeric" pattern="[0-9]*" style="width:100%"></label><br>' +
                '<button class="p-btn" id="tpRender" style="margin-top:10px">معاينة</button> <button class="p-btn outline" id="tpSaveLib" style="margin-top:10px">حفظ في المكتبة</button> <span id="tpMsg" role="status"></span>' +
                '</div><div><div id="tpOut" class="p-cell-muted">المعاينة هتظهر هنا</div></div></div></div>';
            function payload(save) { return { template: val('tpKey'), headline: val('tpHead'), subline: val('tpSub'), cta: val('tpCta'), badge: val('tpBadge'), author: val('tpAuthor'), stars: Number(val('tpStars')), background_media_id: val('tpBg').trim() || 0, save: save ? 1 : 0 }; }
            function run(save) {
                msg(document.getElementById('tpMsg'), 'جارٍ التجهيز...', true);
                api('POST', '/api/creative-studio/templates/render', payload(save)).then(function (r) {
                    if (!r.success) { msg(document.getElementById('tpMsg'), errText(r)); return; }
                    document.getElementById('tpOut').innerHTML = '<img alt="" style="max-width:100%;border-radius:12px" src="' + r.data.image + '"><br><a class="p-btn outline xs" download="tourfecto-template.png" href="' + r.data.image + '">تنزيل PNG</a>';
                    msg(document.getElementById('tpMsg'), save ? 'اتحفظ في المكتبة ✓' : '', true);
                });
            }
            document.getElementById('tpRender').onclick = function () { run(false); };
            document.getElementById('tpSaveLib').onclick = function () { run(true); };
        });
    }

    // ---------------------------------------------------------------- batch
    function renderBatch() {
        panel.innerHTML = '<div class="p-card" style="padding:18px"><h3>دفعة صور (نسخ متعددة بزوايا مختلفة)</h3>' +
            '<label>الوصف <textarea id="bPrompt" rows="3" class="p-select" maxlength="2000" style="width:100%"></textarea></label><br>' +
            '<label>النوع <select id="bType" class="p-select"><option value="social_image">بوست مربع</option><option value="instagram_post">إنستجرام</option><option value="story">ستوري</option><option value="facebook_cover">غلاف</option><option value="marketing_image">تسويقي</option></select></label> ' +
            '<label>الأسلوب <select id="bStyle" class="p-select"><option value="photo">صورة حقيقية</option><option value="cinematic">سينمائي</option><option value="luxury">فاخر</option><option value="minimal">بسيط</option><option value="product">منتج</option><option value="illustration">رسم</option></select></label> ' +
            '<label>عدد النسخ <select id="bCount" class="p-select"><option>2</option><option>3</option><option selected>4</option></select></label><br>' +
            '<button class="p-btn outline" id="bQuote" style="margin-top:10px">احسب التكلفة</button> <span id="bMsg" role="status"></span>' +
            '<div id="bQuoteBox" style="margin-top:12px"></div></div>';
        var lastQuote = null;
        function body() { return { prompt: val('bPrompt'), type: val('bType'), style: val('bStyle'), count: Number(val('bCount')), options: {} }; }
        document.getElementById('bQuote').onclick = function () {
            msg(document.getElementById('bMsg'), 'جارٍ الحساب...', true);
            api('POST', '/api/creative-studio/batch/quote', body()).then(function (r) {
                if (!r.success) { msg(document.getElementById('bMsg'), errText(r)); return; }
                msg(document.getElementById('bMsg'), '', true);
                var q = r.data; lastQuote = q; var capLine = q.cap.cap > 0 ? '<div>الحد الشهري: ' + q.cap.used + ' / ' + q.cap.cap + (q.cap.within ? '' : ' — <b style="color:#f87171">الدفعة هتعدّي الحد</b>') + '</div>' : '';
                document.getElementById('bQuoteBox').innerHTML = '<div class="p-card" style="padding:14px"><div>' + q.count + ' نسخ: <b>' + q.plan_units + '</b> من حصة الباقة + <b>' + q.wallet_units + '</b> من المحفظة</div>' +
                    '<div>الإجمالي المتوقع من المحفظة: <b>' + money(q.total) + '</b> (رصيدك ' + money(q.balance) + ')</div>' + capLine +
                    (q.ok ? '<button class="p-btn" id="bGo" style="margin-top:10px">تأكيد وبدء التوليد</button>' : '<div style="color:#f87171;margin-top:8px">' + (q.cap.within ? 'رصيدك ناقص ' + money(q.shortfall) : 'الدفعة هتعدّي الحد الشهري') + '</div>') + '</div>';
                var go = document.getElementById('bGo');
                if (go) {
                    var key = rid();
                    go.onclick = function () {
                        go.disabled = true;
                        var b = body(); b.request_key = key; b.quote_hash = lastQuote.hash;
                        api('POST', '/api/creative-studio/batch', b).then(function (r2) {
                            if (r2.success) { document.getElementById('bQuoteBox').innerHTML = '<div class="p-card" style="padding:14px">✓ اتبعتت الدفعة. هتلاقي النتائج في <a href="/creative-studio">المكتبة</a> أول ما تخلص.</div>'; }
                            else { go.disabled = false; msg(document.getElementById('bMsg'), errText(r2)); }
                        });
                    };
                }
            });
        };
    }

    // ---------------------------------------------------------------- costs
    function renderCosts() {
        panel.innerHTML = '<div class="p-card" style="padding:18px">جارٍ التحميل...</div>';
        api('GET', '/api/creative-studio/costs').then(function (r) {
            if (!r.success) { panel.innerHTML = '<div class="p-card" style="padding:18px">' + esc(errText(r)) + '</div>'; return; }
            var s = r.data.summary, rows = r.data.items;
            var pct = s.cap > 0 ? Math.min(100, Math.round(100 * s.cap_used / s.cap)) : 0;
            var planLine = ['image', 'video'].map(function (k) { var p = s.plan[k]; return (k === 'image' ? 'الصور' : 'الفيديو') + ': ' + (p.limit < 0 ? 'غير محدود' : p.used + ' / ' + p.limit); }).join(' — ');
            panel.innerHTML = '<div class="p-card" style="padding:18px;margin-bottom:12px"><h3>شهر ' + esc(s.month) + '</h3>' +
                '<div>إجمالي التكلفة التقديرية: <b>' + money(s.total_estimated) + '</b> — اتخصم فعليًا من المحفظة: <b>' + money(s.total_charged) + '</b></div>' +
                '<div>حصة الباقة (' + esc(planLine) + ')</div>' +
                '<div style="margin-top:8px">الحد الشهري الصارم: ' + s.cap_used + ' / ' + s.cap + ' توليدة</div>' +
                '<div style="height:10px;background:rgba(128,128,128,.25);border-radius:6px;margin-top:4px"><div style="height:10px;width:' + pct + '%;background:' + (pct >= 90 ? '#f87171' : '#16a34a') + ';border-radius:6px"></div></div></div>' +
                '<div class="p-card" style="padding:0"><div class="p-table-scroll"><table class="p-table"><thead><tr><th>#</th><th>النوع</th><th>الموديل</th><th>الحالة</th><th>التغطية</th><th>التكلفة التقديرية</th><th>اتخصم</th><th>التاريخ</th></tr></thead><tbody>' +
                (rows.length ? rows.map(function (i) {
                    return '<tr><td>' + i.id + '</td><td>' + (i.type === 'video' ? 'فيديو' : 'صورة') + '</td><td dir="ltr">' + esc(i.model) + '</td><td>' + esc(i.status) + '</td><td>' + (i.covered_by === 'plan' ? 'الباقة' : i.covered_by === 'wallet' ? 'المحفظة' : '—') + '</td><td>' + money(i.estimated_cost) + '</td><td>' + money(i.charged) + '</td><td>' + esc(i.created_at) + '</td></tr>';
                }).join('') : '<tr><td colspan="8" class="p-cell-muted">مفيش توليدات الشهر ده.</td></tr>') + '</tbody></table></div></div>';
        });
    }

    // ---------------------------------------------------------------- missing files
    function renderMissing() {
        panel.innerHTML = '<div class="p-card" style="padding:18px">جارٍ الفحص...</div>';
        api('GET', '/api/creative-studio/missing-files').then(function (r) {
            if (!r.success) { panel.innerHTML = '<div class="p-card" style="padding:18px">' + esc(errText(r)) + '</div>'; return; }
            var items = r.data.items;
            if (!items.length) { panel.innerHTML = '<div class="p-card" style="padding:18px">✓ كل ملفاتك موجودة على السيرفر ده.</div>'; return; }
            panel.innerHTML = '<div class="p-card" style="padding:18px"><h3>' + items.length + ' ملف ناقص على السيرفر ده</h3><p class="p-cell-muted">الملفات دي اتولّدت على سيرفر تاني. تقدر تعيد توليدها (هتشوف التكلفة قبل ما تتأكد) أو تحذفها من المكتبة (بتروح لسلة المحذوفات ومش بتتمسح نهائيًا).</p>' +
                '<div id="mfMsg" role="status"></div><div>' + items.map(function (i) {
                    return '<div class="p-card" style="padding:12px;margin:8px 0" data-id="' + i.id + '"><b>#' + i.id + '</b> ' + (i.kind === 'video' ? '🎥' : '🖼️') + ' ' + esc(i.prompt) +
                        '<div class="mf-actions" style="margin-top:8px">' + (i.can_regenerate ? '<button class="p-btn outline xs" data-act="quote">إعادة توليد (احسب التكلفة)</button> ' : '<span class="p-cell-muted">' + esc(i.reason) + '</span> ') +
                        '<button class="p-btn outline xs" data-act="remove">حذف من المكتبة</button></div><div class="mf-q"></div></div>';
                }).join('') + '</div></div>';
            Array.prototype.forEach.call(panel.querySelectorAll('[data-act]'), function (btn) {
                btn.onclick = function () {
                    var card = btn.closest('[data-id]'), id = card.dataset.id, q = card.querySelector('.mf-q'), m = document.getElementById('mfMsg');
                    if (btn.dataset.act === 'remove') {
                        if (!window.confirm('تنقل الملف ده لسلة المحذوفات؟')) { return; }
                        api('POST', '/api/creative-studio/missing-files/' + id + '/remove', {}).then(function (x) { if (x.success) { card.remove(); } else { msg(m, errText(x)); } });
                        return;
                    }
                    api('POST', '/api/creative-studio/missing-files/' + id + '/quote', {}).then(function (x) {
                        if (!x.success) { msg(m, errText(x)); return; }
                        var d = x.data, key = rid();
                        q.innerHTML = '<div style="margin-top:8px">التكلفة: ' + (d.plan_units ? 'من حصة الباقة (مجانًا)' : money(d.total) + ' من المحفظة') + (d.ok ? '' : ' — <b style="color:#f87171">رصيدك ناقص ' + money(d.shortfall) + '</b>') + '</div>' +
                            (d.ok ? '<button class="p-btn xs" data-go="1">تأكيد إعادة التوليد</button>' : '');
                        var go = q.querySelector('[data-go]');
                        if (go) {
                            go.onclick = function () {
                                go.disabled = true;
                                api('POST', '/api/creative-studio/missing-files/' + id + '/regenerate', { request_key: key, quote_hash: d.hash }).then(function (y) {
                                    if (y.success) { card.innerHTML = '✓ اتبعت طلب إعادة التوليد للملف #' + id + '. هتلاقيه في المكتبة.'; } else { go.disabled = false; msg(m, errText(y)); }
                                });
                            };
                        }
                    });
                };
            });
        });
    }

    function show(t) {
        tab = t;
        Array.prototype.forEach.call(document.querySelectorAll('#ckTabs .p-tab'), function (b) { b.classList.toggle('active', b.dataset.tab === t); });
        if (t === 'kit') { if (kit) { renderKit(); } else { api('GET', '/api/creative-studio/brand-kit').then(function (r) { if (r.success) { kit = r.data.kit; renderKit(); } else { panel.textContent = errText(r); } }); } }
        else if (t === 'templates') { renderTemplates(); }
        else if (t === 'batch') { renderBatch(); }
        else if (t === 'costs') { renderCosts(); }
        else if (t === 'missing') { renderMissing(); }
    }
    Array.prototype.forEach.call(document.querySelectorAll('#ckTabs .p-tab'), function (b) { b.addEventListener('click', function () { show(b.dataset.tab); }); });
    show('kit');
})();
