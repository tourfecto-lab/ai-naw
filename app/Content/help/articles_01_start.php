<?php
/**
 * Help articles: getting started. One entry per article; edit text here (no DB). Bump `version` when you change an article.
 * Keys: slug, service, version, screen (main screen path), related[], keywords[] (extra search words), ar{title,tldr,steps[],tips[]}, en{...}
 */
return [
    [
        'slug' => 'connect-website', 'service' => 'start', 'version' => 1, 'screen' => '/website-builder', 'related' => ['add-trip', 'common-errors'],
        'keywords' => ['موقع', 'موقعي', 'ربط', 'اربط', 'اربطه', 'رابط', 'ووردبريس', 'wordpress', 'website', 'connect', 'url'],
        'ar' => ['title' => 'ربط موقعك بالمنصة', 'tldr' => 'ضيف رابط موقعك (أو ابنِ موقع حجز جاهز) من «بناء الموقع»، وبعدها كل خدمات السيو والشات والتقييمات بتشتغل عليه.',
            'steps' => ['افتح «بناء الموقع» من القائمة الجانبية.', 'لو عندك موقع: اكتب رابطه كامل يبدأ بـ https:// واضغط «إضافة».', 'لو مفيش موقع: اختار «ابنِ موقع حجز» وكمّل الخطوات.', 'لو موقعك ووردبريس: ثبّت إضافة Tourfecto واربطها بالرمز اللي بيظهرلك (مرة واحدة).', 'استنى دقيقة لحد ما يظهر «تم الربط» وبعدها افتح أي خدمة.'],
            'tips' => ['لازم الرابط يفتح من برّه الشبكة عندك (مش localhost).', 'لو الربط وقف: شوف مقال «أخطاء شائعة وحلولها».']],
        'en' => ['title' => 'Connect your website', 'tldr' => 'Add your site URL (or build a ready booking site) from Website Builder; SEO, chat and reviews then run on it.',
            'steps' => ['Open Website Builder in the sidebar.', 'If you have a site: type the full URL starting with https:// and press Add.', 'No site yet: choose Build a booking site and follow the steps.', 'WordPress site: install the Tourfecto plugin and paste the one-time connection token.', 'Wait a minute until you see Connected, then open any service.'],
            'tips' => ['The URL must be reachable from the internet (not localhost).', 'If connecting stalls, read the Common errors article.']],
    ],
    [
        'slug' => 'first-day-checklist', 'service' => 'start', 'version' => 1, 'screen' => '/overview', 'related' => ['connect-website', 'add-trip', 'set-availability'],
        'keywords' => ['ابدأ', 'بداية', 'أول يوم', 'start', 'onboarding', 'checklist', 'تجهيز'],
        'ar' => ['title' => 'أول يوم: خمس خطوات لحد أول حجز', 'tldr' => 'اربط الموقع، ضيف رحلة، حدد المواعيد المتاحة، فعّل الدفع، وشارك رابط الحجز. ده كل المطلوب لأول حجز.',
            'steps' => ['اربط موقعك أو ابنِ موقع حجز.', 'ضيف أول رحلة بسعرها وصورها.', 'حدد المواعيد والعدد المتاح لكل يوم.', 'فعّل دفع العربون من إعدادات الحجز.', 'انسخ رابط الحجز وابعته على واتساب أو انشره على صفحتك.'],
            'tips' => ['شاشة «نظرة عامة» بتوريك أنهي خطوة لسه ناقصة.']],
        'en' => ['title' => 'Day one: five steps to your first booking', 'tldr' => 'Connect the site, add a trip, set availability, turn on deposits, share the booking link.',
            'steps' => ['Connect your website or build a booking site.', 'Add your first trip with price and photos.', 'Set dates and seats available per day.', 'Turn on deposit payments in booking settings.', 'Copy the booking link and send it on WhatsApp or post it.'],
            'tips' => ['The Overview screen shows which step is still missing.']],
    ],
    [
        'slug' => 'integrations-connect', 'service' => 'start', 'version' => 1, 'screen' => '/integrations', 'related' => ['common-errors'],
        'keywords' => ['ربط', 'تكاملات', 'واتساب', 'جوجل', 'فيسبوك', 'integrations', 'whatsapp', 'google', 'facebook', 'instagram'],
        'ar' => ['title' => 'ربط واتساب وجوجل وفيسبوك وإنستجرام', 'tldr' => 'كل الربط من صفحة «الربط والتكاملات»: دوس «ربط» جنب الخدمة وسجّل دخول بحسابك ووافق على الصلاحيات.',
            'steps' => ['افتح «الربط والتكاملات».', 'اختار الخدمة (واتساب، Google Business، فيسبوك، إنستجرام…).', 'دوس «ربط» وسجّل دخول بحساب صاحب الصفحة أو النشاط.', 'وافق على الصلاحيات المطلوبة واستنى الرجوع للمنصة.', 'تأكد إن الحالة بقت «متصل».'],
            'tips' => ['استخدم حساب أدمن الصفحة مش حساب موظف.', 'لو النافذة اتقفلت: جرّب من متصفح عادي (Chrome) مش من المتصفح المدمج.']],
        'en' => ['title' => 'Connect WhatsApp, Google, Facebook and Instagram', 'tldr' => 'All connections live in Integrations: press Connect next to the service, sign in and approve the permissions.',
            'steps' => ['Open Integrations.', 'Pick the service (WhatsApp, Google Business, Facebook, Instagram…).', 'Press Connect and sign in with the account that owns the page/business.', 'Approve the requested permissions and wait for the redirect back.', 'Check the status shows Connected.'],
            'tips' => ['Use the page admin account, not an employee account.', 'If the popup closes, try a regular browser such as Chrome.']],
    ],
];
