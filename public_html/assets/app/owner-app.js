/* Tourfecto - تطبيق المالك (PWA). خفيف: من غير مكتبات. كل النصوص بتتحط بـ textContent (مفيش innerHTML ببيانات). */
(function () {
    'use strict';
    var root = document.getElementById('root');
    var msgEl = document.getElementById('msg');
    var csrf = (document.querySelector('meta[name="csrf-token"]') || {}).content || '';
    // اللغة من <html lang> (السيرفر بيحدّدها): الإنجليزي بيترجم النصوص الثابتة من القاموس تحت، والباقي (بيانات الحساب) زي ما هو
    var EN = String(document.documentElement.lang || 'ar').toLowerCase().indexOf('ar') !== 0;
    var DICT = {
        'فتح': 'Open', 'تجربة مجانية': 'Free trial', 'نشط': 'Active', 'محتاج تجديد': 'Needs renewal', 'ملغي': 'Cancelled', 'منتهي': 'Expired',
        'مفيش اشتراك': 'No subscription', 'إيه اللي أعمله النهاردة': 'What to do today', 'حجوزات النهاردة': 'Today\'s bookings',
        'مستنية تأكيد': 'awaiting confirmation', 'عملاء جداد': 'New leads', 'محتاجين متابعة': 'need follow-up', 'جدول النهاردة': 'Today\'s schedule',
        'فرد': 'pax', 'مؤكد': 'confirmed', 'مستني': 'pending', 'آخر العملاء المحتملين': 'Latest leads', 'غير مقروء': 'Unread', 'محادثة': 'chats',
        'إشعار': 'notifications', 'الاشتراك': 'Subscription', 'لحد': 'until', 'إعدادات الإشعارات': 'Notification settings',
        'تفعيل إشعارات الجهاز ده': 'Turn on notifications for this device', 'إيقاف إشعارات الجهاز ده': 'Turn off notifications for this device',
        'حجز جديد': 'New booking', 'عميل محتمل جديد': 'New lead', 'ساعات هدوء (من غير إشعارات)': 'Quiet hours (no notifications)',
        'من': 'From', 'إلى': 'To', 'حفظ': 'Save', 'اتحفظت': 'Saved', 'تعذر الحفظ': 'Could not save',
        'المتصفح ده مش بيدعم إشعارات الجهاز.': 'This browser does not support device notifications.',
        'إشعارات الجهاز مش متاحة دلوقتي.': 'Device notifications are not available right now.',
        'اتوقفت': 'Turned off', 'لازم تسمح بالإشعارات من إعدادات المتصفح': 'You need to allow notifications in the browser settings',
        'اتفعّلت': 'Turned on', 'تعذر التفعيل': 'Could not turn on', 'تعذر تغيير الإشعارات': 'Could not change notifications',
        'تعذر التحميل': 'Could not load', 'تعذر التحميل - اتأكد من الاتصال': 'Could not load - check your connection'
    };
    function T(s) { return EN && Object.prototype.hasOwnProperty.call(DICT, s) ? DICT[s] : s; }

    function el(tag, cls, text) {
        var n = document.createElement(tag);
        if (cls) { n.className = cls; }
        if (text != null) { n.textContent = T(text); }
        return n;
    }
    function toast(t) {
        msgEl.textContent = T(t); msgEl.style.display = 'block';
        setTimeout(function () { msgEl.style.display = 'none'; }, 3500);
    }
    function api(path, body) {
        var o = { credentials: 'same-origin', headers: { 'Accept': 'application/json', 'X-CSRF-Token': csrf }, cache: 'no-store' };
        if (body !== undefined) { o.method = 'POST'; o.headers['Content-Type'] = 'application/json'; o.body = JSON.stringify(body); }
        return fetch(path, o).then(function (r) {
            if (r.status === 401) { location.href = '/login'; throw new Error('auth'); }
            return r.json();
        });
    }
    function card(title, link) {
        var c = el('section', 'card'), h = el('h2');
        h.appendChild(el('span', '', title));
        if (link) { var a = el('a', '', 'فتح'); a.href = link; h.appendChild(a); }
        c.appendChild(h);
        return c;
    }
    function big(c, n, sub) { c.appendChild(el('div', 'num', String(n))); if (sub) { c.appendChild(el('div', 'mu', sub)); } }
    function line(c, a, b) { var r = el('div', 'row'); r.appendChild(el('span', '', a)); r.appendChild(el('span', 'mu', b || '')); c.appendChild(r); }

    var SUB = { trialing: 'تجربة مجانية', active: 'نشط', past_due: 'محتاج تجديد', cancelled: 'ملغي', expired: 'منتهي', none: 'مفيش اشتراك' };

    function render(d) {
        root.textContent = '';
        var t = d.tasks && d.tasks.tasks ? d.tasks.tasks : [];
        if (t.length) {
            var tc = card('إيه اللي أعمله النهاردة', null);
            t.forEach(function (x) { var r = el('div', 'row'); var a = el('a', '', x.title); a.href = x.url; r.appendChild(a); r.appendChild(el('span', 'mu', x.cta || '')); tc.appendChild(r); });
            root.appendChild(tc);
        }
        var g = el('div', 'grid');
        var b = card('حجوزات النهاردة', d.bookings_today.url); big(b, d.bookings_today.count, d.bookings_today.pending_total + ' ' + T('مستنية تأكيد')); g.appendChild(b);
        var l = card('عملاء جداد', d.new_leads.url); big(l, d.new_leads.count, 'محتاجين متابعة'); g.appendChild(l);
        root.appendChild(g);
        if (d.bookings_today.items.length) {
            var bl = card('جدول النهاردة', d.bookings_today.url);
            d.bookings_today.items.forEach(function (i) { line(bl, (i.time ? i.time + ' · ' : '') + i.customer, i.pax + ' ' + T('فرد') + ' · ' + T(i.status === 'confirmed' ? 'مؤكد' : 'مستني')); });
            root.appendChild(bl);
        }
        if (d.new_leads.items.length) {
            var ll = card('آخر العملاء المحتملين', d.new_leads.url);
            d.new_leads.items.forEach(function (i) { line(ll, i.name, i.source); });
            root.appendChild(ll);
        }
        var u = card('غير مقروء', d.unread.chat_url); big(u, d.unread.total, d.unread.chats + ' ' + T('محادثة') + ' · ' + d.unread.notifications + ' ' + T('إشعار')); root.appendChild(u);
        var s = card('الاشتراك', d.subscription.url);
        s.appendChild(el('div', 'num', SUB[d.subscription.status] || d.subscription.status));
        s.appendChild(el('div', 'mu', (d.subscription.plan || '') + (d.subscription.ends_at ? ' · ' + T('لحد') + ' ' + String(d.subscription.ends_at).slice(0, 10) : '')));
        root.appendChild(s);
        root.appendChild(settingsCard());
    }

    // ---------------- الإشعارات والتفضيلات
    function b64uToBytes(s) {
        s = s.replace(/-/g, '+').replace(/_/g, '/'); while (s.length % 4) { s += '='; }
        var raw = atob(s), out = new Uint8Array(raw.length);
        for (var i = 0; i < raw.length; i++) { out[i] = raw.charCodeAt(i); }
        return out;
    }
    function settingsCard() {
        var c = card('إعدادات الإشعارات', null), form = el('div');
        c.appendChild(form);
        var pushBtn = el('button', 'ghost', 'تفعيل إشعارات الجهاز ده'); form.appendChild(pushBtn);
        var note = el('div', 'mu'); form.appendChild(note);
        var inputs = {};
        function chk(key, label) { var lb = el('label'); var i = el('input'); i.type = 'checkbox'; inputs[key] = i; lb.appendChild(i); lb.appendChild(el('span', '', label)); form.appendChild(lb); }
        function tm(key, label) { var lb = el('label'); lb.appendChild(el('span', '', label)); var i = el('input'); i.type = 'time'; inputs[key] = i; lb.appendChild(i); form.appendChild(lb); }
        chk('push_booking', 'حجز جديد'); chk('push_lead', 'عميل محتمل جديد'); chk('quiet_enabled', 'ساعات هدوء (من غير إشعارات)');
        tm('quiet_start', 'من'); tm('quiet_end', 'إلى');
        var save = el('button', '', 'حفظ'); form.appendChild(save);

        api('/api/app/notification-prefs').then(function (r) {
            var p = (r.data || {}).prefs || {};
            ['push_booking', 'push_lead', 'quiet_enabled'].forEach(function (k) { inputs[k].checked = !!Number(p[k]); });
            inputs.quiet_start.value = p.quiet_start || '22:00'; inputs.quiet_end.value = p.quiet_end || '08:00';
        });
        save.onclick = function () {
            api('/api/app/notification-prefs', {
                push_booking: inputs.push_booking.checked, push_lead: inputs.push_lead.checked, quiet_enabled: inputs.quiet_enabled.checked,
                quiet_start: inputs.quiet_start.value, quiet_end: inputs.quiet_end.value, tz_offset: -new Date().getTimezoneOffset()
            }).then(function (r) { toast(r.success ? 'اتحفظت' : (r.error || 'تعذر الحفظ')); });
        };

        if (!('serviceWorker' in navigator) || !('PushManager' in window) || !('Notification' in window)) { pushBtn.hidden = true; note.textContent = T('المتصفح ده مش بيدعم إشعارات الجهاز.'); return c; }
        api('/api/app/push/config').then(function (r) {
            var cfg = r.data || {};
            if (!cfg.enabled) { pushBtn.hidden = true; note.textContent = T('إشعارات الجهاز مش متاحة دلوقتي.'); return; }
            navigator.serviceWorker.ready.then(function (reg) {
                reg.pushManager.getSubscription().then(function (sub) {
                    function paint(on) { pushBtn.textContent = T(on ? 'إيقاف إشعارات الجهاز ده' : 'تفعيل إشعارات الجهاز ده'); pushBtn.dataset.on = on ? '1' : ''; }
                    paint(!!sub);
                    pushBtn.onclick = function () {
                        reg.pushManager.getSubscription().then(function (cur) {
                            if (cur) {
                                var ep = cur.endpoint;
                                return cur.unsubscribe().then(function () { return api('/api/app/push/unsubscribe', { endpoint: ep }); }).then(function () { paint(false); toast('اتوقفت'); });
                            }
                            return Notification.requestPermission().then(function (perm) {
                                if (perm !== 'granted') { toast('لازم تسمح بالإشعارات من إعدادات المتصفح'); return; }
                                return reg.pushManager.subscribe({ userVisibleOnly: true, applicationServerKey: b64uToBytes(cfg.public_key) }).then(function (ns) {
                                    return api('/api/app/push/subscribe', { subscription: ns.toJSON() }).then(function (res) {
                                        if (res.success) { paint(true); toast('اتفعّلت'); } else { ns.unsubscribe(); toast(res.error || 'تعذر التفعيل'); }
                                    });
                                });
                            });
                        }).catch(function () { toast('تعذر تغيير الإشعارات'); });
                    };
                });
            });
        });
        return c;
    }

    // ---------------- التثبيت
    var deferred = null, installBtn = document.getElementById('install');
    window.addEventListener('beforeinstallprompt', function (e) { e.preventDefault(); deferred = e; installBtn.hidden = false; });
    installBtn.addEventListener('click', function () {
        if (!deferred) { return; }
        deferred.prompt(); deferred.userChoice.finally(function () { deferred = null; installBtn.hidden = true; });
    });
    window.addEventListener('appinstalled', function () { installBtn.hidden = true; });

    if ('serviceWorker' in navigator) { navigator.serviceWorker.register('/sw.js', { scope: '/' }).catch(function () {}); }

    api('/api/app/home').then(function (r) {
        if (!r.success) { root.textContent = ''; root.appendChild(el('div', 'card', r.error || 'تعذر التحميل')); return; }
        render(r.data);
    }).catch(function () { root.textContent = ''; root.appendChild(el('div', 'card', 'تعذر التحميل - اتأكد من الاتصال')); });
})();
