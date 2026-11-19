# مراجعة أمنية — نوفمبر 2026 (فرع `sec-harden`)

النطاق: `app/Controllers`, `app/Core`, `app/Security`, `app/Services`, `public_html`.
الأسلوب: فحص يدوي + بحث نمطي (grep) عن الأنماط الخطرة، وكل إصلاح معاه اختبار في `tests/Unit/SecurityHardeningTest.php`.
ممنوع لمسه (اتحترم): صلاحيات/redirect/webhook paths/verify tokens بتاعة Meta/WhatsApp/Google، شاشات الربط/النشر/الرد، صفحات الخصوصية والشروط.

## اللي اتصلّح

| # | الخطورة | الثغرة | مسار الاستغلال | الإصلاح |
|---|---|---|---|---|
| 1 | عالية | **XSS مخزّن عبر رفع لوجو SVG** (`SiteLogoUploadHandler`) — كان بيتأكد بس إن الملف فيه `<svg` ويحفظه زي ما هو في `/uploads/branding` على نفس الدومين | رفع SVG فيه `<script>` أو `onload=`، وأول ما أي حد (أدمن) يفتح رابط الصورة بيتنفذ JS بجلسته (الـ CSP بيسمح بـ inline) | `SiteLogoUploadHandler::svgIsSafe()` بيرفض: script / foreignObject / iframe / أحداث `on*` / `javascript:` / DOCTYPE-ENTITY / أي href خارجي |
| 2 | عالية | **SSRF** في تحليل صفحة الإعلان (`LandingPageAnalysisService::fetchPage`) | العميل يحط رابط `http://169.254.169.254/...` أو `127.0.0.1` فالسيرفر يجيبه ويدّي نص الصفحة للـ AI ويرجّع جزء منه (`page_text`) | استبدال curl بـ `SafeHttp::exec` (يمنع العناوين الداخلية ويفحص كل redirect) |
| 3 | عالية | **SSRF** في جلب نص موقع المنافس (`AdsCompetitorInsightsService::tryFetchSiteText`) | نفس السابق عبر خانة دومين المنافس | نفس الإصلاح |
| 4 | متوسطة | `AssetController` كان بيخدم أي ملف جوه `public_html` كله من مسار `/assets/..` و`/.well-known/..`، والمقارنة بـ `strpos` من غير فاصل (ممكن تعدّي لمجلد شقيق بنفس البادئة) | محاولة الوصول لملفات خارج `assets` (مثلاً كود PHP كنص) | حصر كل مسار في مجلده (`assets` / `.well-known`)، وقائمة أنواع مسموحة لـ `/assets`، وإضافة `nosniff` |
| 5 | متوسطة | **كوكي الجلسة من غير `Secure` وHSTS غايب** لو السيرفر وراء بروكسي (aaPanel/nginx) ومش بيمرّر `HTTPS` | `$_SERVER['HTTPS']` فاضي، فالكوكي ممكن تتبعت على http | كلاس جديد `HttpsDetector` بيقرا `X-Forwarded-Proto` **بس** لو الطلب جاي من بروكسي محلي/خاص (التزوير من برّه مرفوض) |
| 6 | متوسطة | تسريب تفاصيل تقنية للعميل: اسم جدول/عمود (`Unknown column`, `Table ... doesn't exist`)، مسارات السيرفر (`/www/...`, `C:\`) | أي خطأ DB يتعرض في رسالة API لعميل عادي | توسيع فلتر `CustomerError` (بيرجّع رسالة عامة والتفاصيل في اللوج بس) |
| 7 | منخفضة | مقارنة verify-token لواتساب CRM بـ `===` (توقيت) | تخمين الـ token بقياس زمن الرد | `hash_equals` (من غير تغيير أي token أو مسار) |

## اللي اتفحص وطلع سليم (مفيش تغيير)
- **CSRF**: `RequestOriginGuard` عام على كل POST/PUT/PATCH/DELETE بجلسة، والمستثنيات هي الـ webhooks والصفحات العامة بس.
- **SQL**: مفيش أي استعلام بيدمج `$_GET/$_POST` مباشرة؛ كله prepared.
- **الجلسة والهيدرز**: `HttpOnly` + `SameSite=Lax`، و`nosniff` و`X-Frame-Options` و`Referrer-Policy` و`CSP` و`HSTS` موجودين.
- **تسجيل الدخول/نسيت الباسورد/2FA**: حد لكل IP (30/دقيقة) + قفل 5 محاولات فاشلة/15 دقيقة لكل إيميل + حد 3 طلبات استعادة/15 دقيقة، ورسالة موحّدة (مفيش user enumeration).
- **الرفع**: رفع الصور بيتفحص بالمحتوى (`getimagesize`/`finfo`) ومجلدات الرفع عليها `.htaccess` يمنع تنفيذ PHP، وتحميل الميديا الخاصة (`PrivateMedia`) بيتأكد من المالك أو توقيع بانتهاء.
- **الـ webhooks**: Stripe/Paymob/XPay/Meta بتتحقق من التوقيع بـ `hash_equals`.
- **IDOR**: الحجوزات والمدفوعات والـ CRM والميديا كلها مقيّدة بـ `user_id`/`owner_user_id`.

## متبقّي — محتاج قرارك أو متابعة
1. **`crm_pipeline_stages` من غير مالك**: نقل الصفقة (`CrmController`) بيقبل أي `stage_id` موجود (حتى لو تبع وكالة تانية). تأثيره بسيط (ربط بمرحلة، مفيش قراءة بيانات)، وإصلاحه يحتاج قرار على شكل البيانات (stage عام ولا خاص بالوكالة) فمالمستش.
2. **CSP فيه `'unsafe-inline'` و`'unsafe-eval'`**: ده بيضعف الحماية من XSS. تشديده يحتاج نقل السكربتات المضمّنة لملفات خارجية أو nonce — شغل كبير ومخاطرة كسر الشاشات.
3. **بعد رفع الإصلاح #5**: اتأكد من السيرفر إن nginx بيبعت `X-Forwarded-Proto` (aaPanel بيبعتها افتراضيًا)، وبعدها الكوكي هتبقى `Secure` تلقائيًا. لو في ملفات لوجو SVG قديمة مرفوعة في `public_html/uploads/branding/` راجعها يدويًا.
4. **حدود المعدّل للـ API العامة** (`/api/chat/send`, `/api/public/*`) مستثناة من فحص المصدر بطبيعتها؛ يستحسن تتأكد إن عليها rate limit على مستوى nginx/Cloudflare.
5. شاشات Meta/Google (الربط/النشر/الرد) ما اتفحصتش بالتغيير عمدًا لحد ما المراجعة تخلص.
