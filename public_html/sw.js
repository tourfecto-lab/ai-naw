/**
 * Tourfecto - Service Worker
 * استراتيجية آمنة ومحافظة: بنخزّن الأصول الثابتة بس (CSS/JS/خطوط/أيقونات)
 * عشان الموقع يفتح بسرعة ويشتغل كـ PWA قابل للتثبيت. أي طلب API أو أي
 * صفحة HTML ديناميكية بيروح للشبكة مباشرة دايمًا - عمدًا - عشان محدش
 * يشوف بيانات قديمة (تحليلات، رسائل شات، إشعارات...) وهي فاكرة إنها
 * محدّثة. لو النت مقطوع، الصفحة اللي كانت مفتوحة قبل كده هتفضل شغالة
 * (مش هنعمل offline page كامل - مش مناسب لأداة SaaS بيانات حيّة).
 */
// إشعارات OneSignal: نفس الـ Service Worker بتاع الـ PWA (اتنين على نفس النطاق بيشيلوا بعض).
// لو الـ CDN واقع مانوقفش الـ PWA.
try { importScripts('https://cdn.onesignal.com/sdks/web/v16/OneSignalSDK.sw.js'); } catch (e) {}

const CACHE_VERSION = 'tourfecto-static-v7';
const OFFLINE_URL = '/assets/app/offline.html';
// مسارات مايتدخلش فيها الـ SW أبدًا (دفع/ويبهوك/أدمن/API/جلسات): أمان قبل أي حاجة.
const NEVER_INTERCEPT = ['/api/', '/webhook', '/webhooks', '/admin', '/checkout', '/pay', '/payment', '/login', '/logout', '/register', '/oauth', '/auth', '/download', '/storage', '/uploads'];
const STATIC_ASSETS = [
    '/assets/css/style.css',
    '/assets/css/panel.css',
    '/assets/css/compass.css',
    '/assets/js/panel.js',
    '/assets/icons/icon-192.png',
    '/assets/icons/icon-512.png',
    '/assets/app/owner-app.js',
    OFFLINE_URL,
];

self.addEventListener('install', (event) => {
    event.waitUntil(
        caches.open(CACHE_VERSION).then((cache) => cache.addAll(STATIC_ASSETS)).catch(() => {})
    );
    self.skipWaiting();
});

self.addEventListener('activate', (event) => {
    event.waitUntil(
        caches.keys().then((keys) =>
            Promise.all(keys.filter((key) => key !== CACHE_VERSION).map((key) => caches.delete(key)))
        )
    );
    self.clients.claim();
});

self.addEventListener('fetch', (event) => {
    const url = new URL(event.request.url);

    // أي حاجة API أو أي طلب مش GET أو مسار حساس أو من نطاق تاني - على طول للشبكة، مفيش cache خالص
    if (url.origin !== self.location.origin || event.request.method !== 'GET' ||
        NEVER_INTERCEPT.some((p) => url.pathname.startsWith(p))) {
        return;
    }

    // صفحة تطبيق المالك: دايمًا من الشبكة. لو النت مقطوع بس نعرض صفحة ثابتة (من غير أي بيانات). الـ HTML نفسه مايتخزنش أبدًا.
    if (event.request.mode === 'navigate' && (url.pathname === '/app' || url.pathname === '/app/')) {
        event.respondWith(fetch(event.request).catch(() => caches.match(OFFLINE_URL)));
        return;
    }

    // أصول ثابتة بس (CSS/JS/صور) - cache-first عشان السرعة
    const isStaticAsset = url.pathname.startsWith('/assets/') &&
        /\.(css|js|png|jpg|jpeg|svg|woff2?)$/i.test(url.pathname);

    if (isStaticAsset) {
        // ملف عليه رقم نسخة (?v=) مش هيتغير: من الكاش على طول عشان السرعة.
        // ملف من غير رقم: من الشبكة الأول عشان أي تحديث يوصل فورًا، والكاش لو النت فاصل بس.
        const versioned = url.searchParams.has('v');
        const save = (response) => {
            if (response && response.ok) {
                const clone = response.clone();
                caches.open(CACHE_VERSION).then((cache) => cache.put(event.request, clone));
            }
            return response;
        };
        event.respondWith(versioned
            ? caches.match(event.request).then((cached) => cached || fetch(event.request).then(save))
            : fetch(event.request).then(save).catch(() => caches.match(event.request))
        );
    }
    // أي صفحة HTML أو أي حاجة تانية: نسيبها تروح للشبكة عادي من غير تدخل
});

// ---- Web Push لتطبيق المالك: بنعرض بس الإشعارات اللي علامتها tf:1 (غير كده يسيبها لـ OneSignal)
// النص عام وقصير (اتحدد في السيرفر) ومفيهوش بيانات شخصية. الضغط دايمًا بيفتح /app مش رابط جاي من الإشعار.
self.addEventListener('push', (event) => {
    let d = null;
    try { d = event.data ? event.data.json() : null; } catch (e) { d = null; }
    if (!d || d.tf !== 1) { return; }
    const title = String(d.title || 'Tourfecto').slice(0, 60);
    const body = String(d.body || '').slice(0, 140);
    const tag = /^[a-z0-9_-]{1,40}$/i.test(String(d.tag || '')) ? String(d.tag) : 'tf-app';
    event.waitUntil(self.registration.showNotification(title, {
        body, tag, lang: 'ar', dir: 'rtl',
        icon: '/assets/icons/icon-192.png', badge: '/assets/icons/icon-192.png', data: { tf: 1 },
    }));
});

self.addEventListener('notificationclick', (event) => {
    if (!event.notification.data || event.notification.data.tf !== 1) { return; }
    event.notification.close();
    event.waitUntil(self.clients.matchAll({ type: 'window', includeUncontrolled: true }).then((list) => {
        for (const c of list) {
            if (new URL(c.url).pathname.startsWith('/app') && 'focus' in c) { return c.focus(); }
        }
        return self.clients.openWindow('/app');
    }));
});
