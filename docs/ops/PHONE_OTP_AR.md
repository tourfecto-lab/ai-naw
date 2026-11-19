# التحقق برقم الموبايل (Phone OTP)

إطار تحقق برقم الموبايل مستقل عن المزوّد. **مقفول افتراضيًا** (`otp_enabled = 0`)، وبعد تطبيق الـ migration مفيش أي سلوك بيتغيّر لحد ما الأدمن يفتحه.

## الملفات
- `app/Services/Otp/OtpService.php`: `issue()` و `verify()`.
- `OtpPolicy.php`: الإعدادات، `available()` (يفحص الجداول)، اختيار المزوّد.
- `PhoneNumber.php`: توحيد الأرقام إلى E.164 (الافتراضي مصر `+20`).
- المزوّدات: `LogProvider` (تطوير/اختبار)، `TwilioVerifyProvider`، `VonageProvider`. كل طلبات HTTP بتعدّي على `SafeHttp` من خلال `OtpHttp`.
- `app/Controllers/OtpController.php` + الراوتس في `app/routes/api.php` و `web.php`.
- `database/migrations/2026_11_19_000002_phone_otp.sql`: جدولين جداد فقط: `phone_otp_codes` و `phone_verifications` (مفيش ALTER على `users`).
- مزوّد واتساب (قالب) **اتعمل skip** عمدًا، لأنه هيلمس كود Meta/WhatsApp أثناء مراجعة التطبيق.

## الحماية
- الكود 6 أرقام، بيتخزّن `hash_hmac` فقط (مفتاح مشتق من `JWT_SECRET`)، والمقارنة `hash_equals`.
- صلاحية 10 دقايق، 5 محاولات كحد أقصى لكل كود، بعدها بيتقفل ولازم تطلب كود جديد. الكود بيتحرق بعد النجاح.
- تبريد 60 ثانية بين الرسايل لنفس الرقم، وكود واحد صالح لكل رقم (الجديد بيبطّل القديم).
- حد ساعة: 5 لكل رقم، 20 لكل IP (`otp_max_per_phone_hour` و `otp_max_per_ip_hour`).
- حارس التكلفة: قبل أي إرسال مدفوع بيتنادى `CostGuard::allow('sms', تكلفة)`، وبعد النجاح بيتسجّل في `CostLedger` تحت مزوّد `sms`. (إيقاف يدوي: `cost_paused_sms = 1` من شاشة تكلفة المنصة.) مزوّد `log` مجاني ومابيتحسبش.
- لو الـ migration لسه ماتطبقش: `OtpPolicy::available()` بترجع false، والخدمة بترد `unavailable` من غير أخطاء.
- بيانات الاعتماد من الإعدادات المشفّرة (system_settings) أو `.env` بس، ومابتتعرضش في الواجهة أبدًا (مضبوط/مش مضبوط).

## التشغيل (بالترتيب)
1. خد Export من القاعدة، وطبّق `database/manual_ALL_pending_2026_11_19b.sql` في phpMyAdmin (جدولين + سجل في `schema_migrations`، على MySQL من غير `IF NOT EXISTS`). الملف ده لوحده كفاية، ومش محتاج `manual_ALL_pending_2026_11_19.sql` إلا لو ماتطبقش.
2. افتح `/admin/phone-otp` (أدمن بس): اختار المزوّد، ادخل بيانات الاعتماد، احفظ.
3. جرّب "ابعت كود تجريبي" على رقمك (بتعدّي على نفس الحدود وحارس التكلفة).
4. فعّل "التحقق برقم الموبايل" واحفظ.

بيانات الاعتماد (إعداد أو `.env` بحروف كبيرة، مثلًا `OTP_TWILIO_AUTH_TOKEN`):

| المزوّد | المفاتيح |
|---|---|
| Twilio Verify | `otp_twilio_account_sid`, `otp_twilio_auth_token`, `otp_twilio_verify_sid` (VA...) |
| Vonage | `otp_vonage_api_key`, `otp_vonage_api_secret`, `otp_vonage_from` |

الإعدادات الإضافية: `otp_cost_per_sms_usd` (افتراضي 0.05)، `otp_default_country` (افتراضي 20).

## الـ API (عميل مسجّل دخول، كل POST بيحتاج CSRF)
- `GET /api/otp/status`: `{enabled, verified, phone}`. الرقم لازم يطابق الرقم المتأكَّد، فتغيير الرقم في البروفايل بيلغي التحقق تلقائيًا.
- `POST /api/otp/send` `{phone?}`: الافتراضي رقم الحساب.
- `POST /api/otp/verify` `{code, phone?}`.
- التسجيل: لو الميزة مفعّلة، رد `/register` بيضيف `user.phone_otp` (حالة التحقق) وواجهة التسجيل تقدر تعرض خطوة التحقق اختياريًا. لو مقفولة الرد زي ما هو.
- أدمن: `GET /admin/phone-otp`، `POST /api/admin/phone-otp/settings`، `POST /api/admin/phone-otp/test`.

أكواد الأخطاء: `disabled, unavailable, invalid_phone, provider_not_configured, cooldown, rate_limited_phone, rate_limited_ip, cost_blocked, send_failed, no_code, expired, wrong_code, locked`.

## إضافة مزوّد جديد
طبّق `OtpProviderInterface`، أضفه في `OtpPolicy::PROVIDERS`، وأضف الكلاس في `app/Config/project_classmap.php`.

## ملاحظات
- شاشة التسجيل/البروفايل الحالية مالمستهاش (واجهة الخطوة الاختيارية تتضاف لاحقًا فوق الـ API ده).
- الاختبارات: `tests/Integration/PhoneOtpTest.php` (مزوّد وهمي: انتهاء، محاولات، تبريد، حدود المعدل، حارس التكلفة، الإقفال الافتراضي).
