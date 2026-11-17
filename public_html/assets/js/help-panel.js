/* Tourfecto - زرار «؟» للمساعدة في كل صفحة عميل: لوحة جانبية بمقال الصفحة + مساعد دعم (من مقالات المساعدة بس) + «كلّم شخص» */
(function () {
    'use strict';
    if (window.__tfHelpPanel) return;
    window.__tfHelpPanel = true;
    var path = location.pathname.replace(/\/+$/, '') || '/';
    if (path === '/support' || path.indexOf('/admin') === 0) return;
    var lang = (document.documentElement.lang || 'ar').slice(0, 2) === 'en' ? 'en' : 'ar';
    var T = lang === 'en'
        ? { help: 'Help', article: 'This page', ask: 'Ask', search: 'Search help…', sixty: 'In 60 seconds', steps: 'Steps', tips: 'Tips', open: 'Open full article', go: 'Open the screen', none: 'No article for this page yet. Search or ask below.', ph: 'Ask about the platform…', send: 'Send', person: 'Talk to a person', thinking: 'Thinking…', src: 'Source', err: 'Something went wrong. Try again.', close: 'Close', all: 'Help center', hi: 'Ask me how to do something on the platform. I answer only from the help articles.' }
        : { help: 'مساعدة', article: 'الصفحة دي', ask: 'اسأل', search: 'ابحث في المساعدة…', sixty: 'في 60 ثانية', steps: 'الخطوات', tips: 'نصايح', open: 'افتح المقال كامل', go: 'افتح الشاشة', none: 'مفيش مقال للصفحة دي لسه. ابحث أو اسأل تحت.', ph: 'اسأل عن أي حاجة في المنصة…', send: 'إرسال', person: 'كلّم شخص', thinking: 'بفكّر…', src: 'المصدر', err: 'حصلت مشكلة. جرّب تاني.', close: 'إغلاق', all: 'مركز المساعدة', hi: 'اسألني إزاي تعمل حاجة في المنصة. بجاوب من مقالات المساعدة بس.' };
    var esc = function (s) { return String(s == null ? '' : s).replace(/[&<>"']/g, function (c) { return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]; }); };
    var csrf = function () { var m = document.querySelector('meta[name="csrf-token"]'); return m ? m.content : ''; };
    var get = function (u) { return fetch(u, { credentials: 'same-origin' }).then(function (r) { return r.json(); }); };
    var chat = [];
    var panel, body, tabA, tabQ, built = false, loadedCtx = false;

    var btn = document.createElement('button');
    btn.type = 'button'; btn.className = 'tfh-btn'; btn.textContent = '؟';
    btn.setAttribute('aria-label', T.help); btn.title = T.help;
    document.body.appendChild(btn);

    function build() {
        if (built) return; built = true;
        panel = document.createElement('aside');
        panel.className = 'tfh-panel'; panel.setAttribute('role', 'dialog'); panel.setAttribute('aria-label', T.help); panel.hidden = true;
        panel.innerHTML = '<header><b>' + esc(T.help) + '</b><button type="button" class="tfh-x" aria-label="' + esc(T.close) + '">×</button></header>' +
            '<nav><button type="button" data-tab="a" class="on">' + esc(T.article) + '</button><button type="button" data-tab="q">' + esc(T.ask) + '</button></nav>' +
            '<div class="tfh-body"></div><footer><a href="/help/center?lang=' + lang + '">' + esc(T.all) + '</a><button type="button" class="tfh-person">' + esc(T.person) + '</button></footer>';
        document.body.appendChild(panel);
        body = panel.querySelector('.tfh-body');
        tabA = panel.querySelector('[data-tab=a]'); tabQ = panel.querySelector('[data-tab=q]');
        panel.querySelector('.tfh-x').onclick = close;
        tabA.onclick = showArticleTab; tabQ.onclick = showAskTab;
        panel.querySelector('.tfh-person').onclick = toTicket;
        document.addEventListener('keydown', function (e) { if (e.key === 'Escape' && !panel.hidden) close(); });
    }
    function open() { build(); panel.hidden = false; btn.setAttribute('aria-expanded', 'true'); if (!loadedCtx) { loadedCtx = true; showArticleTab(); } }
    function close() { panel.hidden = true; btn.setAttribute('aria-expanded', 'false'); btn.focus(); }
    btn.onclick = function () { (panel && !panel.hidden) ? close() : open(); };

    function articleHtml(a) {
        var h = '<h3>' + esc(a.title) + '</h3><div class="tfh-sixty"><b>' + esc(T.sixty) + ':</b> ' + esc(a.tldr) + '</div>';
        if (a.steps && a.steps.length) h += '<h4>' + esc(T.steps) + '</h4><ol>' + a.steps.map(function (s) { return '<li>' + esc(s) + '</li>'; }).join('') + '</ol>';
        if (a.tips && a.tips.length) h += '<h4>' + esc(T.tips) + '</h4><ul>' + a.tips.map(function (s) { return '<li>' + esc(s) + '</li>'; }).join('') + '</ul>';
        h += '<p class="tfh-links"><a href="/help/center/' + encodeURIComponent(a.slug) + '?lang=' + lang + '" target="_blank" rel="noopener">' + esc(T.open) + '</a>';
        if (a.screen && a.screen !== path) h += ' · <a href="' + esc(a.screen) + '">' + esc(T.go) + '</a>';
        return h + '</p>';
    }
    function searchBox() { return '<input type="search" class="tfh-search" placeholder="' + esc(T.search) + '"><div class="tfh-results"></div>'; }
    function wireSearch() {
        var i = body.querySelector('.tfh-search'), r = body.querySelector('.tfh-results'), t;
        if (!i) return;
        i.oninput = function () {
            clearTimeout(t); var v = i.value.trim();
            if (v.length < 2) { r.innerHTML = ''; return; }
            t = setTimeout(function () {
                get('/api/help/search?lang=' + lang + '&q=' + encodeURIComponent(v)).then(function (d) {
                    var l = (d.data && d.data.results) || [];
                    r.innerHTML = l.map(function (a) { return '<button type="button" class="tfh-res" data-slug="' + esc(a.slug) + '"><b>' + esc(a.title) + '</b><span>' + esc(a.tldr) + '</span></button>'; }).join('');
                    [].forEach.call(r.querySelectorAll('.tfh-res'), function (b) { b.onclick = function () { showArticle(b.dataset.slug); }; });
                }).catch(function () {});
            }, 250);
        };
    }
    function showArticle(slug) {
        tabA.className = 'on'; tabQ.className = '';
        body.innerHTML = '<p>…</p>';
        get('/api/help/article/' + encodeURIComponent(slug) + '?lang=' + lang).then(function (d) {
            var a = d.data && d.data.article; body.innerHTML = searchBox() + (a ? articleHtml(a) : '<p>' + esc(T.err) + '</p>'); wireSearch();
        }).catch(function () { body.innerHTML = '<p>' + esc(T.err) + '</p>'; });
    }
    function showArticleTab() {
        tabA.className = 'on'; tabQ.className = '';
        body.innerHTML = '<p>…</p>';
        get('/api/help/context?lang=' + lang + '&path=' + encodeURIComponent(path)).then(function (d) {
            var a = d.data && d.data.article;
            body.innerHTML = searchBox() + (a ? articleHtml(a) : '<p class="tfh-muted">' + esc(T.none) + '</p>'); wireSearch();
        }).catch(function () { body.innerHTML = searchBox() + '<p>' + esc(T.err) + '</p>'; wireSearch(); });
    }

    function renderChat() {
        var h = '<div class="tfh-chat">' + (chat.length ? '' : '<p class="tfh-muted">' + esc(T.hi) + '</p>');
        chat.forEach(function (m) {
            h += '<div class="tfh-msg ' + m.role + '">' + esc(m.text).replace(/\n/g, '<br>');
            if (m.sources && m.sources.length) h += '<div class="tfh-src">' + esc(T.src) + ': ' + m.sources.map(function (s) { return '<a href="#" data-slug="' + esc(s.slug) + '">' + esc(s.title) + '</a>'; }).join(' · ') + '</div>';
            h += '</div>';
        });
        h += '</div><form class="tfh-form"><textarea rows="2" maxlength="400" placeholder="' + esc(T.ph) + '"></textarea><button type="submit">' + esc(T.send) + '</button></form>';
        body.innerHTML = h;
        var box = body.querySelector('.tfh-chat'); box.scrollTop = box.scrollHeight;
        [].forEach.call(body.querySelectorAll('.tfh-src a'), function (a) { a.onclick = function (e) { e.preventDefault(); showArticle(a.dataset.slug); }; });
        var f = body.querySelector('.tfh-form'), ta = f.querySelector('textarea');
        f.onsubmit = function (e) { e.preventDefault(); var q = ta.value.trim(); if (q.length >= 3) send(q); };
        ta.onkeydown = function (e) { if (e.key === 'Enter' && !e.shiftKey) { e.preventDefault(); f.requestSubmit(); } };
        ta.focus();
    }
    function showAskTab() { tabQ.className = 'on'; tabA.className = ''; renderChat(); }
    function send(q) {
        var hist = chat.slice(-4).map(function (m) { return { role: m.role, text: m.text }; });
        chat.push({ role: 'user', text: q }); chat.push({ role: 'assistant', text: T.thinking, tmp: true }); renderChat();
        fetch('/api/help/assistant', { method: 'POST', credentials: 'same-origin', headers: { 'Content-Type': 'application/json', 'X-CSRF-Token': csrf() }, body: JSON.stringify({ question: q, lang: lang, history: hist, csrf_token: csrf() }) })
            .then(function (r) { return r.json(); })
            .then(function (d) {
                chat.pop();
                if (d.success && d.data) chat.push({ role: 'assistant', text: d.data.answer, sources: d.data.sources || [] });
                else chat.push({ role: 'assistant', text: d.error || T.err });
                renderChat();
            }).catch(function () { chat.pop(); chat.push({ role: 'assistant', text: T.err }); renderChat(); });
    }

    // «كلّم شخص»: بيجهّز تذكرة بالمحادثة وسياق الصفحة (من غير ما يبعت حاجة لوحده)
    function toTicket() {
        var lastQ = ''; chat.forEach(function (m) { if (m.role === 'user') lastQ = m.text; });
        var ctx = (lang === 'en' ? 'Page: ' : 'الصفحة: ') + path + '\n' + chat.filter(function (m) { return !m.tmp; }).slice(-6).map(function (m) { return (m.role === 'user' ? (lang === 'en' ? 'Customer: ' : 'العميل: ') : (lang === 'en' ? 'Assistant: ' : 'المساعد: ')) + m.text; }).join('\n');
        try { sessionStorage.setItem('tfSupportDraft', JSON.stringify({ subject: lastQ.slice(0, 80), message: lastQ, context: ctx.slice(0, 1400) })); } catch (e) { }
        location.href = '/support?new=1';
    }
})();
