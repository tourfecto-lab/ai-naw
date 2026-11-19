# تشغيل الاختبارات (Windows / XAMPP)

## المتطلبات
- XAMPP بـ PHP 8.2 وMariaDB شغّالة (لو واقفة: `C:\xampp\mysql\bin\mysqld.exe --defaults-file=C:\xampp\mysql\bin\my.ini --standalone`).
- `composer install` مرة واحدة.
- قاعدة الاختبار بتتعمل لوحدها. لو عندك أكتر من جلسة شغالة في نفس الوقت، لازم كل واحدة تاخد اسم قاعدة مختلف
  (`TOURFECTO_TEST_DB=tourfecto_test_<اسم>`) وإلا هيتخبطوا في بعض.

## الأمر الواحد (موصى به)
```powershell
bash tools/run_tests_chunked.sh 1 mine
```
- الرقم الأول = seed للترتيب العشوائي، التاني = اسم قاعدة الاختبار المعزولة (`tourfecto_test_mine`).
- بيطبع سطر لكل دفعة (7 دفعات: Integration بالحروف A-B / C-F / G-N / O-R / S / T-Z ثم Unit) وبيخرج بـ 1 لو في فشل.
- السجلات الكاملة في `tmp-test-logs/` (أو `LOGDIR=...`).
- جرّب أكتر من seed (مثلاً 1 و2 و3) علشان تكشف الاعتماد على الترتيب.

## ليه دفعات؟
`app/Config/app.php` بيحط `max_execution_time = 300` ثانية، فالتشغيل الكامل مرة واحدة بيتقتل في النص.
الحل: نقسّم على دفعات بـ `--filter` على أول حرف من اسم الكلاس (الأمر فوق بيعمل ده).

لدفعة واحدة يدويًا:
```powershell
$env:TOURFECTO_TEST_DB='tourfecto_test_mine'; $env:DB_HOST='127.0.0.1'; $env:DB_NAME='tourfecto_test'; $env:DB_USER='root'; $env:DB_PASS=''
vendor/bin/phpunit --configuration tests/phpunit.xml --testsuite Integration --filter '/^[C-Fc-f]/' --order-by=random --random-order-seed=7
```

## قواعد كتابة اختبار ثابت (مش بيفشل مرة وينجح مرة)
- أي اختبار بيغيّر `$_POST/$_GET/$_SERVER/$_SESSION` أو المنطقة الزمنية يستخدم `GlobalState::snapshot()` في `setUp` و`GlobalState::restore()` في `tearDown`
  (`tests/Support/GlobalState.php`).
- الخدمات اللي بتحسب "النهارده" بتوقيت صاحب النشاط: ثبّت المنطقة الزمنية صراحةً (`GlobalState::useTimezone('Africa/Cairo')`).
- معرّفات الصفوف (ids/emails) فريدة لكل اختبار، وما تفترضش إن القاعدة فاضية.
- اختبار بيعتمد على جدول بتنشئه خدمة (lazy) لازم يبني الخدمة قبل ما ينضّف الجدول.
- `ROOT_PATH` بيتعرّف في `tests/bootstrap.php` على مجلد sandbox في temp (فيه رابط `app` لكود المشروع) علشان اختبارات الاستوديو ما تمسحش ملفات حقيقية من `public_html/uploads/media`؛ ما تحطّوش جذر المشروع الحقيقي.

## ملاحظات على قاعدة الاختبار
- كل تشغيل (bootstrap) بيمسح الـ fixtures وسجل التكلفة (`cost_ledger/cost_monthly/cost_guard_events` و`cost_*` في system_settings)،
  لأن الاختبارات بتسجّل صرف وهمي في الشهر الحالي ومع التكرار كان بيوصل لميزانية المزوّد الافتراضية وبيحجب اختبارات تانية.
  وده معناه إن تشغيل دفعتين بالتوازي على نفس القاعدة بيخبّط في بعض (deadlock / فشل عشوائي): شغّلهم ورا بعض أو بقاعدتين مختلفتين.
- exit code = 1 من phpunit مع "OK, but there were issues" معناه تحذيرات/تخطّي بس (`failOnWarning`)؛ السكربت بيعتبر فشل بس لو ظهر `FAILURES!` أو `ERRORS!`.
- تخطّيات معروفة على ويندوز: `symlink()` (محتاج Developer Mode)، sodium، shebang executables، OpenSSL EC (اظبط `OPENSSL_CONF`)،
  وكلاسات legacy script-style (`SsrfGuardTest`, `CiPermissionsTest`) مش بتمتد من TestCase.
