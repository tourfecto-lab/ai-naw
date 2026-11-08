/* إشعار «ثبّت التطبيق» — موبايل وكمبيوتر، وبعد كده بيسكت 14 يوم لو العميل قفله.
   كروم/إيدج (أندرويد وكمبيوتر): زرار تثبيت بيفتح نافذة المتصفح. آيفون/سفاري: شرح خطوتين (مفيش API للتثبيت هناك).
   أي متصفح مابيدّيش حدث التثبيت (فايرفوكس، سفاري ماك) مابنعرضلوش حاجة مش هتشتغل. */
(function () {
    'use strict';
    var KEY = 'tf_pwa_banner_until';
    var DELAY_MS = 6000;
    var SNOOZE_MS = 14 * 24 * 3600 * 1000;

    function store(op, v) {
        try { return op === 'get' ? localStorage.getItem(KEY) : localStorage.setItem(KEY, v); } catch (e) { return null; }
    }
    function standalone() {
        return (window.matchMedia && window.matchMedia('(display-mode: standalone)').matches) || window.navigator.standalone === true;
    }
    var ua = navigator.userAgent || '';
    var isIOS = /iPad|iPhone|iPod/.test(ua) || (navigator.platform === 'MacIntel' && navigator.maxTouchPoints > 1);
    // متصفحات داخل تطبيقات (فيسبوك/إنستجرام/لاين...) مابتقدرش تثبّت
    var inApp = /FBAN|FBAV|Instagram|Line\/|MicroMessenger|; wv\)/i.test(ua);
    var isSafariIOS = isIOS && /Safari/.test(ua) && !/CriOS|FxiOS|EdgiOS|OPiOS/.test(ua);

    if (inApp || standalone() || /^\/admin(\/|$)/.test(location.pathname)) return;
    var until = parseInt(store('get') || '0', 10);
    if (until && Date.now() < until) return;

    var lang = (document.documentElement.lang || 'ar').slice(0, 2);
    var T = {
        ar: { title: 'ثبّت Tourfecto كتطبيق', sub: 'تفتحه بضغطة واحدة من غير ما تكتب العنوان كل مرة.', ok: 'تثبيت', later: 'مش دلوقتي', ios: 'اضغط زر المشاركة', ios2: 'ثم «إضافة إلى الشاشة الرئيسية»', close: 'إغلاق' },
        en: { title: 'Install Tourfecto as an app', sub: 'Open it in one click without typing the address each time.', ok: 'Install', later: 'Not now', ios: 'Tap the Share button', ios2: 'then “Add to Home Screen”', close: 'Close' },
        de: { title: 'Tourfecto als App installieren', sub: 'Mit einem Klick öffnen, ohne jedes Mal die Adresse einzugeben.', ok: 'Installieren', later: 'Nicht jetzt', ios: 'Tippe auf „Teilen“', ios2: 'dann „Zum Home-Bildschirm“', close: 'Schließen' },
        fr: { title: 'Installez Tourfecto comme application', sub: 'Ouvrez-le en un clic, sans saisir l’adresse à chaque fois.', ok: 'Installer', later: 'Plus tard', ios: 'Appuyez sur Partager', ios2: 'puis « Sur l’écran d’accueil »', close: 'Fermer' }
    };
    var t = T[lang] || T.en;

    var deferred = null;
    var shown = false;
    window.addEventListener('beforeinstallprompt', function (e) { e.preventDefault(); deferred = e; });
    window.addEventListener('appinstalled', function () { deferred = null; remove(); store('set', String(Date.now() + 365 * 24 * 3600 * 1000)); });

    var el = null;
    function remove() { if (el && el.parentNode) el.parentNode.removeChild(el); el = null; }
    function snooze() { store('set', String(Date.now() + SNOOZE_MS)); remove(); }

    function show() {
        if (shown || standalone()) return;
        // أندرويد من غير حدث تثبيت (فايرفوكس/سامسونج...) أو حدث لسه مجاش: مانعرضش حاجة مش هتشتغل
        if (!deferred && !isSafariIOS) return;
        shown = true;
        var css = document.createElement('style');
        css.textContent = '.tf-pwa{position:fixed;left:12px;right:12px;bottom:12px;z-index:9999;background:var(--panel-card-bg,#0f1b2d);color:var(--panel-text,#fff);border:1px solid var(--panel-border,rgba(255,255,255,.15));border-radius:16px;padding:14px 14px 12px;box-shadow:0 12px 34px rgba(0,0,0,.35);font-size:14px;line-height:1.6}'
            + '.tf-pwa b{display:block;font-size:15px;margin-bottom:2px;padding-inline-end:26px}.tf-pwa p{margin:0 0 10px;opacity:.85}'
            + '@media(min-width:640px){.tf-pwa{left:auto;right:20px;bottom:20px;width:400px}}'
            + '.tf-pwa-x{position:absolute;top:8px;inset-inline-end:10px;background:none;border:0;color:inherit;font-size:20px;line-height:1;cursor:pointer;opacity:.7;padding:4px}'
            + '.tf-pwa-row{display:flex;gap:8px}.tf-pwa-row button{flex:1;border-radius:10px;padding:10px 12px;font:inherit;cursor:pointer;border:1px solid var(--panel-border,rgba(255,255,255,.2));background:transparent;color:inherit}'
            + '.tf-pwa-row .tf-pwa-ok{background:var(--panel-accent,#2563eb);border-color:transparent;color:#fff;font-weight:600}'
            + '.tf-pwa-ios{display:flex;align-items:center;gap:8px;background:rgba(127,127,127,.12);border-radius:10px;padding:8px 10px;margin-bottom:10px}';
        el = document.createElement('div');
        el.className = 'tf-pwa';
        el.setAttribute('role', 'dialog');
        el.setAttribute('aria-label', t.title);
        var body = '<button type="button" class="tf-pwa-x" aria-label="' + t.close + '">×</button><b>' + t.title + '</b><p>' + t.sub + '</p>';
        if (deferred) {
            body += '<div class="tf-pwa-row"><button type="button" class="tf-pwa-later">' + t.later + '</button><button type="button" class="tf-pwa-ok">' + t.ok + '</button></div>';
        } else {
            body += '<div class="tf-pwa-ios"><svg width="22" height="22" viewBox="0 0 24 24" fill="none" aria-hidden="true"><path d="M12 15V4m0 0L8 8m4-4l4 4M6 12v7a2 2 0 002 2h8a2 2 0 002-2v-7" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"/></svg><span>' + t.ios + ' — ' + t.ios2 + '</span></div>'
                + '<div class="tf-pwa-row"><button type="button" class="tf-pwa-later">' + t.later + '</button></div>';
        }
        el.appendChild(css);
        el.insertAdjacentHTML('beforeend', body);
        document.body.appendChild(el);
        el.querySelector('.tf-pwa-x').addEventListener('click', snooze);
        el.querySelector('.tf-pwa-later').addEventListener('click', snooze);
        var ok = el.querySelector('.tf-pwa-ok');
        if (ok) ok.addEventListener('click', function () {
            var p = deferred; deferred = null;
            if (!p) { snooze(); return; }
            ['pwaInstallBtn'].forEach(function (id) { var b = document.getElementById(id); if (b) b.style.display = 'none'; });
            remove();
            try { p.prompt(); p.userChoice.then(function (r) { if (!r || r.outcome !== 'accepted') store('set', String(Date.now() + SNOOZE_MS)); }); } catch (e) { snooze(); }
        });
    }

    function start() { setTimeout(show, DELAY_MS); }
    if (document.readyState === 'complete') start(); else window.addEventListener('load', start);
})();
