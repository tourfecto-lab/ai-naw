/**
 * Tourfecto - ترجمة واجهة AI Mission Control للعربي (قاموس + مترجم نصوص بعد كل رسم).
 * الصفحة بتترسم بالـ JavaScript بنصوص إنجليزي؛ لما لغة الصفحة عربي (data-lang="ar") بنبدّل أي نص معروف.
 * بيانات العملاء والشركات (أسماء، إيميلات، أرقام) مابتتلمسش: النص القصير بيتبدّل لو مطابق بالكامل بس،
 * والجمل الطويلة بتتبدّل جزء جزء (الأرقام بتفضل زي ما هي).
 */
(() => {
  'use strict';
  const D = {
    // ---- عناوين وتبويبات
    'AI Mission Control': 'مركز قيادة الذكاء الاصطناعي', 'AI CEO Chat': 'شات AI CEO', 'Approvals & Tasks': 'الموافقات والمهام', 'Business Health & Reports': 'صحة الشركة والتقارير',
    'Tourism Companies': 'شركات السياحة', 'Leads & Sales': 'العملاء المحتملين والمبيعات', 'Brand Growth': 'نمو العلامة', 'Customer Success': 'نجاح العملاء', 'Finance & Strategy': 'المالية والاستراتيجية',
    'Platform & Dev Advisor': 'مستشار المنصة والتطوير', 'AI Costs': 'تكاليف الذكاء الاصطناعي', 'Setup & Integrations': 'الإعداد والتكاملات', 'Memory': 'الذاكرة', 'Audit Log': 'سجل المراجعة', 'Overview': 'نظرة عامة',
    'Approval mode': 'وضع الموافقة', 'Auto mode': 'وضع تلقائي', 'Emergency stop': 'إيقاف طوارئ', 'Resume AI CEO': 'تشغيل AI CEO تاني', 'Executive Overview': 'نظرة تنفيذية', 'Refresh data': 'حدّث البيانات',
    'Top priorities': 'أهم الأولويات', 'See all approvals & tasks': 'شوف كل الموافقات والمهام', 'Strategic Radar · Tasks & Approvals': 'الرادار الاستراتيجي · المهام والموافقات', 'Did the decisions work?': 'القرارات نفعت ولا لأ؟',
    'Actions from chat': 'إجراءات من الشات', 'Waiting for your OK': 'مستني موافقتك', 'Done ✓': 'اتنفّذ ✓', 'Failed ✗': 'فشل ✗', 'Execute': 'نفّذ', 'Cancel': 'إلغاء', 'Execute this action now?': 'تنفّذ الإجراء ده دلوقتي؟',
    'Cancelled': 'اتلغى', 'AI Boardroom': 'مجلس الإدارة الذكي', 'AI Cost Optimization': 'تحسين تكلفة الذكاء الاصطناعي', 'Strategic brain admin': 'إدارة العقل الاستراتيجي', 'Loading…': 'جارٍ التحميل…',
    'Loading AI Mission Control…': 'جارٍ تحميل مركز القيادة…', 'Loading AI costs…': 'جارٍ تحميل التكاليف…', 'Loading the company database…': 'جارٍ تحميل قاعدة الشركات…', 'Something went wrong.': 'حصلت مشكلة.',
    // ---- مؤشرات
    'MRR': 'الإيراد الشهري (MRR)', 'ARR': 'الإيراد السنوي (ARR)', 'ARPU': 'متوسط الإيراد للعميل', 'CAC': 'تكلفة جلب العميل', 'LTV': 'قيمة العميل', 'LTV : CAC': 'قيمة العميل : تكلفة جلبه', 'Paying customers': 'عملاء بيدفعوا',
    'Churn (30 days)': 'الإلغاء (30 يوم)', 'Sign-ups (7 days)': 'تسجيلات (7 أيام)', 'Active trials': 'تجارب شغالة', 'Paying customers at risk': 'عملاء بيدفعوا معرّضين للإلغاء', 'Platform health': 'صحة المنصة',
    'Errors (24h)': 'أخطاء (24 ساعة)', 'AI cost today': 'تكلفة الذكاء الاصطناعي النهارده', 'Outreach companies': 'شركات التواصل', 'MRR at risk': 'إيراد معرّض للخطر', 'Active customers': 'عملاء نشطين',
    'AI cost': 'تكلفة الذكاء الاصطناعي', 'AI cost (30d)': 'تكلفة الذكاء الاصطناعي (30 يوم)', 'AI cost / customer': 'تكلفة الذكاء الاصطناعي / عميل', 'Cost / customer': 'التكلفة / عميل', 'Sign-ups': 'التسجيلات',
    'Sign-ups (90d)': 'تسجيلات (90 يوم)', 'Customers': 'العملاء', 'Paying': 'بيدفعوا', 'Trial': 'تجربة', 'Signed up': 'سجّل', 'Added website': 'أضاف موقع', 'Connected a service': 'ربط خدمة', 'Used a service': 'استخدم خدمة',
    'Visitors': 'الزوار', 'Visitors (public pages)': 'الزوار (الصفحات العامة)', 'Conversion': 'التحويل', 'Retention': 'الاحتفاظ', 'Revenue': 'الإيراد', 'Profit': 'الربح', 'Margin': 'الهامش', 'Net': 'الصافي',
    'Healthy': 'سليم', 'Watch': 'مراقبة', 'At risk': 'معرّض للخطر', 'Cash in': 'النقدية الداخلة', 'Revenue & unit economics': 'الإيراد واقتصاديات العميل', 'Revenue forecast (MRR)': 'توقع الإيراد (MRR)',
    'Profit & loss (6 months)': 'الأرباح والخسائر (6 شهور)', 'Revenue per customer / month': 'إيراد العميل / شهر', 'Costs / month': 'التكاليف / شهر', 'Profit / month': 'الربح / شهر', 'Payback month': 'شهر استرداد التكلفة',
    // ---- القرارات
    'Proposed': 'مقترح', 'In progress': 'شغالين عليه', 'Done': 'اتنفّذ', 'Resolved': 'اتحل', 'Not now': 'مش دلوقتي', 'Approve': 'وافق', 'Mark done': 'علّم إنه اتنفّذ', 'Restore': 'رجّعه', 'Low risk': 'خطر قليل',
    'Needs approval': 'محتاج موافقتك', 'High risk — explicit approval': 'خطر عالي — موافقة صريحة', 'Impact': 'الأثر', 'Urgency': 'الاستعجال', 'Confidence': 'الثقة', 'Risk': 'الخطر', 'Cost': 'التكلفة', 'Effort': 'المجهود', 'ROI': 'العائد',
    'depends on:': 'بيعتمد على:', 'priority': 'الأولوية', 'auto-approved': 'اتوافق عليه تلقائيًا', 'Evidence': 'الدليل', 'Done / resolved (': 'اتنفّذ / اتحل (', 'Not now (': 'مش دلوقتي (',
    '✓ No open decisions from the current data.': '✓ مفيش قرارات مفتوحة من البيانات الحالية.', 'open decisions. The three most important:': 'قرارات مفتوحة. أهم تلاتة:',
    'open · ': 'مفتوح · ', 'waiting for a decision': 'مستنية قرار', 'Measuring:': 'بيتقاس:', 'was': 'كان', 'when marked done. Verdict after': 'وقت ما اتعلّم "اتنفّذ". الحكم بعد', '✓ Improved': '✓ اتحسّن', '✗ Got worse': '✗ ساء', '— No clear change': '— مفيش تغيير واضح',
    'days after done)': 'يوم من التنفيذ)', 'Improved': 'اتحسّن', 'Worse': 'ساء', 'No change': 'مفيش تغيير', 'Waiting': 'مستني', 'Measured': 'اتقاس', 'Area': 'المجال',
    'Learned from past results of this decision type:': 'اتعلّمنا من نتايج سابقة لنفس نوع القرار:', 'helped,': 'نفعت،', 'got worse,': 'ساءت،', 'no change → priority ×': 'مفيش تغيير ← الأولوية ×',
    'When you mark a decision done, the AI CEO saves the related number and checks it again': 'لما تعلّم قرار "اتنفّذ"، AI CEO بيحفظ الرقم المرتبط بيه ويراجعه تاني بعد',
    'days later. A change is a correlation, not proof: other things may have moved it too. Small changes count as no change.': 'يوم. التغيير ارتباط مش إثبات: ممكن حاجات تانية تكون أثّرت. التغيير الصغير بيتعد "مفيش تغيير".',
    'Nothing measured yet. Mark a decision done to start.': 'لسه مفيش حاجة اتقاست. علّم قرار "اتنفّذ" عشان نبدأ.',
    // ---- الشات
    'Ask in Arabic or English. Core questions are answered straight from the numbers (no AI cost); other questions use the platform\'s AI with the same data.': 'اسأل بالعربي أو الإنجليزي. الأسئلة الأساسية بتتجاوب من الأرقام مباشرة (من غير تكلفة ذكاء اصطناعي)، وباقي الطلبات (شكاوى، تعديلات على عميل أو المنصة) بيفهمها الذكاء الاصطناعي. أي تغيير بيستنى موافقتك.',
    'No questions yet.': 'لسه مفيش أسئلة.', 'Ask': 'اسأل', 'Thinking…': 'بيفكر…', 'Ask the board': 'اسأل المجلس', 'Past board answers (': 'إجابات المجلس السابقة (', 'The board is thinking… up to a minute.': 'المجلس بيفكر… لحد دقيقة.',
    'AI CEO answers without an AI call': 'AI CEO بيجاوب من غير مكالمة ذكاء اصطناعي', 'Ask a strategic question (Arabic or English). The CFO, CMO, CTO and COO answer from the platform data with three scenarios. Uses the AI CEO budget. Owner only.': 'اسأل سؤال استراتيجي (بالعربي أو الإنجليزي). المدير المالي والتسويقي والتقني والتشغيلي بيجاوبوا من بيانات المنصة بتلات سيناريوهات. بيستهلك من ميزانية AI CEO. لصاحب المنصة بس.',
    // ---- أوضاع وإيقاف
    'APPROVAL MODE — the AI CEO prepares decisions and waits for your approval.': 'وضع الموافقة — AI CEO بيجهّز القرارات ويستنى موافقتك.',
    'AUTO MODE — low-risk internal decisions are approved automatically. Anything involving money, pricing, permissions, outside contact or production always waits for you.': 'الوضع التلقائي — القرارات الداخلية قليلة الخطر بتتوافق تلقائيًا. أي حاجة فيها فلوس أو أسعار أو صلاحيات أو تواصل بره المنصة أو Production بتستناك دايمًا.',
    'Only the platform owner can change the mode or approve.': 'صاحب المنصة بس يقدر يغيّر الوضع أو يوافق.', 'Mode saved ✓': 'اتحفظ الوضع ✓', 'AI CEO resumed ✓': 'AI CEO اشتغل تاني ✓', 'Emergency stop is on': 'الإيقاف الطارئ شغال', 'Emergency stop: why? (optional)': 'إيقاف طارئ: ليه؟ (اختياري)', 'Mode:': 'الوضع:',
    // ---- نصوص عامة
    'Save': 'احفظ', 'Close': 'اقفل', 'Search': 'بحث', 'Compare': 'قارن', 'Simulate': 'حاكي', 'Refresh': 'تحديث', 'Add': 'أضف', 'Show all': 'اعرض الكل', 'Show the first 50': 'اعرض أول 50', 'Saved ✓': 'اتحفظ ✓', 'Added ✓': 'اتضاف ✓',
    'Approved ✓': 'اتوافق ✓', 'Paused ✓': 'اتوقف ✓', 'Removed ✓': 'اتشال ✓', 'Restored ✓': 'اترجّع ✓', 'Checked ✓': 'اتفحص ✓', 'Checks done ✓': 'الفحوصات خلصت ✓', 'Re-checked ✓': 'اتراجع ✓', 'Erased ✓': 'اتمسح ✓',
    'Merged ✓': 'اتدمج ✓', 'Merge undone ✓': 'الدمج اتلغى ✓', 'Moved to CRM ✓': 'اتنقل للـ CRM ✓', 'Saved to memory ✓': 'اتحفظ في الذاكرة ✓', 'Budgets saved ✓': 'الميزانيات اتحفظت ✓', 'Task added ✓': 'المهمة اتضافت ✓', 'Goal added ✓': 'الهدف اتضاف ✓',
    'Issue created ✓': 'اتعمل Issue ✓', 'Audit done ✓': 'الفحص خلص ✓', 'Plan saved to memory ✓': 'الخطة اتحفظت في الذاكرة ✓', 'Answer saved to memory ✓': 'الإجابة اتحفظت في الذاكرة ✓', 'Recorded ✓': 'اتسجل ✓', 'Marked as expected ✓': 'اتعلّم إنه متوقع ✓',
    'Customer': 'العميل', 'Customers ×': 'العملاء ×', 'Sign-ups ×': 'التسجيلات ×', 'Company': 'الشركة', 'Companies': 'الشركات', 'Name': 'الاسم', 'Phone': 'التليفون', 'Email': 'الإيميل', 'Website': 'الموقع', 'Country': 'الدولة', 'Countries': 'الدول',
    'Plan': 'الباقة', 'Plans': 'الباقات', 'Plans (': 'الباقات (', 'Status': 'الحالة', 'Stage': 'المرحلة', 'Source': 'المصدر', 'Score': 'الدرجة', 'Title': 'العنوان', 'Note': 'ملاحظة', 'Type': 'النوع', 'Time': 'الوقت', 'Month': 'الشهر', 'Months': 'الشهور',
    'Today': 'النهارده', 'This month': 'الشهر ده', 'Last days': 'آخر الأيام', 'Priority': 'الأولوية', 'Priorities': 'الأولويات', 'Problem': 'المشكلة', 'Improvement': 'التحسين', 'Benefit': 'الفايدة', 'How to test': 'إزاي نختبر', 'Severity': 'الخطورة',
    'Before': 'قبل', 'After': 'بعد', 'Result': 'النتيجة', 'Next step': 'الخطوة الجاية', 'Recommendation:': 'التوصية:', 'Assumptions': 'الافتراضات', 'Resources': 'الموارد', 'Risks': 'المخاطر', 'Target': 'الهدف', 'Weight': 'الوزن',
    'None.': 'مفيش.', 'No data.': 'مفيش بيانات.', 'No data in the last 30 days.': 'مفيش بيانات آخر 30 يوم.', 'Not ready.': 'مش جاهز.', 'Ready.': 'جاهز.', 'Configured': 'متظبّط', 'not checked': 'ماتفحصش', 'nothing yet': 'لسه مفيش', 'no data': 'مفيش بيانات',
    '"—" means the source is unavailable, not zero.': '"—" معناها إن المصدر مش متاح، مش صفر.', 'Snapshot': 'لقطة', 'UTC': 'UTC', 'UTC · "—" means the source is unavailable, not zero.': 'UTC · "—" معناها إن المصدر مش متاح، مش صفر.', 'priority ×': 'الأولوية ×',
    // ---- الشركات والمبيعات
    'Every tourism business discovered or imported (Apify, CSV/JSON), kept with its analysis history, contact history and consent log. Separate from platform customers. Published contact details are': 'كل شركة سياحة اتكشفت أو اتستوردت (Apify، CSV/JSON)، محفوظة بتاريخ تحليلها وتاريخ التواصل وسجل الموافقات. منفصلة عن عملاء المنصة. بيانات التواصل المنشورة',
    'marketing consent.': 'موافقة تسويقية.', 'may be contacted': 'ممكن نتواصل معاهم', 'blocked by the gate. Sorted by ideal-customer fit.': 'ممنوعين بالبوابة. مرتبين حسب مطابقة العميل المثالي.', 'companies · page': 'شركة · صفحة',
    'Possible duplicates': 'تكرارات محتملة', 'Find duplicates': 'دوّر على تكرارات', 'Do not contact': 'ماتتواصلش', 'Unsubscribe': 'إلغاء اشتراك', 'Objection': 'اعتراض', 'Consent & objections (': 'الموافقات والاعتراضات (', 'Contact history (': 'تاريخ التواصل (',
    'Latest analysis': 'آخر تحليل', 'Merges (': 'الدمج (', 'Merge #': 'ادمج #', 'ICP fit': 'مطابقة العميل المثالي', 'Lead score': 'درجة العميل المحتمل', 'With email': 'ليهم إيميل', 'Explicit opt-in': 'موافقة صريحة',
    'Same domain, same phone, or same name in the same city. Merging fills the primary\'s empty fields and pauses the duplicate; it can be undone.': 'نفس الدومين أو التليفون أو الاسم في نفس المدينة. الدمج بيكمّل الحقول الفاضية في الأساسي ويوقف المكرر، وممكن يتلغى.',
    'Lawful basis & targeting': 'الأساس القانوني والاستهداف', 'Target markets': 'الأسواق المستهدفة', 'Europe (EU/EEA/UK/CH)': 'أوروبا (EU/EEA/UK/CH)', 'Gulf (GCC)': 'الخليج (GCC)', 'United States': 'الولايات المتحدة', 'Canada': 'كندا', 'Rest of world': 'باقي العالم',
    'Canada (CASL) always needs a recorded opt-in.': 'كندا (CASL) دايمًا محتاجة موافقة مسجّلة.', 'First-message approvals': 'موافقات أول رسالة', 'Approve all': 'وافق على الكل', 'Pause these': 'أوقف دول', 'Sales pipeline': 'مسار المبيعات', 'CRM handoff': 'التسليم للـ CRM',
    'No first message is approved unless it passes this gate. This is a conservative safeguard, not legal advice. When in doubt, keep a region off and ask your lawyer.': 'مفيش أول رسالة بتتوافق غير لما تعدّي البوابة دي. ده تحفّظ احترازي مش استشارة قانونية. لو مش متأكد سيب المنطقة مقفولة واسأل محاميك.',
    'Approve every company that passes the gate? Their email sequence starts within the daily limit.': 'توافق على كل شركة بتعدّي البوابة؟ سلسلة الإيميلات بتبدأ في حدود الحد اليومي.',
    'Pause these sequences? No more emails go to them.': 'توقف السلاسل دي؟ مفيش إيميلات هتتبعت ليهم تاني.', 'Why companies are blocked': 'ليه الشركات ممنوعة', 'Gate': 'البوابة', 'Where visitors and sign-ups come from (30 days)': 'الزوار والتسجيلات جايين منين (30 يوم)',
    'By source / channel': 'حسب المصدر / القناة', 'By region': 'حسب المنطقة', 'All channels': 'كل القنوات', 'Landing pages': 'صفحات الهبوط', 'Referrers': 'المصادر المحوّلة', 'Customer journey (sign-ups in the last 90 days)': 'رحلة العميل (تسجيلات آخر 90 يوم)',
    'Became customers': 'بقوا عملاء', 'Sign-ups without a tracked visit': 'تسجيلات من غير زيارة متتبّعة', 'Used only to compute CAC.': 'بتُستخدم لحساب تكلفة جلب العميل بس.',
    'A sign-up is credited to the first page and referrer of the visitor who signed up. From the platform\'s own visitor log; logged-in, admin and API pages are excluded.': 'التسجيل بيتنسب لأول صفحة ومصدر للزائر اللي سجّل. من سجل زوار المنصة نفسها، وبتستبعد صفحات المسجّلين والأدمن والـ API.',
    // ---- العلامة والنجاح
    'Tourfecto website SEO / AEO': 'سيو وظهور موقع Tourfecto (SEO / AEO)', 'Tourfecto on its own platform': 'Tourfecto على منصته هو', 'Run audit now': 'شغّل الفحص دلوقتي', 'Auditing the site… this can take a minute.': 'بنفحص الموقع… ممكن ياخد دقيقة.', 'Pages checked': 'صفحات اتفحصت',
    'Critical issues': 'مشاكل حرجة', 'SEO score': 'درجة السيو', 'Pages with issues': 'صفحات فيها مشاكل', 'Issues by type': 'المشاكل حسب النوع', 'Monthly content & ads plan': 'خطة المحتوى والإعلانات الشهرية', 'Write the plan': 'اكتب الخطة', 'Writing the plan… this can take a minute.': 'بنكتب الخطة… ممكن ياخد دقيقة.',
    'Saved plans (': 'الخطط المحفوظة (', 'Customer requests, market signals and knowledge': 'طلبات العملاء وإشارات السوق والمعرفة', 'Requests and suggestions from customers (90 days)': 'طلبات واقتراحات العملاء (90 يوم)', 'Topics with 3+ messages become a development decision in Approvals.': 'المواضيع اللي فيها 3 رسائل أو أكتر بتتحول لقرار تطوير في الموافقات.',
    'Health, upsell and cross-sell': 'الصحة والترقية والبيع الإضافي', 'Upsell candidates (': 'مرشحين للترقية (', 'Paying customers at risk (': 'عملاء بيدفعوا معرّضين للإلغاء (', 'Upcoming renewals': 'التجديدات القادمة', 'Why customers cancel': 'ليه العملاء بيلغوا', 'Payments, renewals and cancellations': 'المدفوعات والتجديدات والإلغاءات',
    'Past due:': 'متأخر الدفع:', 'Renewals in 30 days:': 'تجديدات خلال 30 يوم:', 'set to cancel': 'هيلغوا', 'customers stuck for 3+ days': 'عملاء واقفين 3 أيام أو أكتر', 'Onboarding assistant:': 'مساعد البداية:', 'Suggested message': 'رسالة مقترحة',
    'Suggested messages for the next step. Nothing is sent automatically: copy, review and send them yourself (email or WhatsApp with their consent).': 'رسايل مقترحة للخطوة الجاية. مفيش حاجة بتتبعت تلقائيًا: انسخها وراجعها وابعتها بنفسك (إيميل أو واتساب بموافقتهم).',
    // ---- التكلفة
    'Cost-saving opportunities': 'فرص توفير التكلفة', 'Model routing review': 'مراجعة توزيع النماذج', 'Cost by task (last 8 days)': 'التكلفة حسب المهمة (آخر 8 أيام)', 'Cost and speed by model (this month)': 'التكلفة والسرعة حسب النموذج (الشهر ده)', 'Top accounts by AI cost (this month)': 'أعلى الحسابات تكلفة (الشهر ده)',
    'AI output quality (7 days)': 'جودة مخرجات الذكاء الاصطناعي (7 أيام)', 'Unusual usage today': 'استهلاك غير معتاد النهارده', 'Budgets': 'الميزانيات', 'Platform AI budget per month (USD)': 'ميزانية الذكاء الاصطناعي للمنصة شهريًا (دولار)', 'AI CEO budget per day (USD)': 'ميزانية AI CEO اليومية (دولار)', 'AI CEO budget per month (USD)': 'ميزانية AI CEO الشهرية (دولار)',
    'Separate from customers. Chat stops calling AI when reached.': 'منفصلة عن العملاء. الشات بيبطّل ينادي الذكاء الاصطناعي لما توصلها.', 'AI CEO spend (month)': 'صرف AI CEO (الشهر)', 'AI CEO spend: today': 'صرف AI CEO: النهارده', 'AI spend today': 'صرف الذكاء الاصطناعي النهارده', 'Projected month-end': 'المتوقع آخر الشهر',
    'Measured savings (month)': 'التوفير المقاس (الشهر)', 'From api_usage_logs (every provider call the platform makes). Goal: the lowest cost that keeps the required quality.': 'من api_usage_logs (كل مكالمة مزود بتعملها المنصة). الهدف: أقل تكلفة تحافظ على الجودة المطلوبة.',
    'Suggestions only: prices, plans and services are never changed automatically.': 'اقتراحات بس: الأسعار والباقات والخدمات مابتتغيّرش تلقائيًا.', 'Per-account limits are set in': 'حدود كل حساب بتتظبط في', 'Per request': 'للطلب', 'Requests': 'طلبات', 'Calls': 'مكالمات', 'Avg time': 'متوسط الوقت', 'Avg tokens': 'متوسط التوكنز', 'Avg ms': 'متوسط ms',
    'failure rate': 'نسبة الفشل', 'Provider': 'المزود', 'Model': 'النموذج', 'Service': 'الخدمة', 'Service (AI task)': 'الخدمة (مهمة ذكاء اصطناعي)',
    // ---- العمليات والتطوير
    'Page checks': 'فحص الصفحات', 'Run checks now': 'شغّل الفحوصات دلوقتي', 'Checking the pages… about a minute.': 'بنفحص الصفحات… حوالي دقيقة.', 'Backups': 'النسخ الاحتياطية', 'Abuse & security': 'الإساءة والأمان', 'Providers & integrations (24 hours)': 'المزودين والتكاملات (24 ساعة)', 'Integrations': 'التكاملات',
    'Development backlog (': 'قايمة التطوير (', 'Incidents (': 'الحوادث (', 'Recurring failures (3+ times in 30 days)': 'أعطال متكررة (3 مرات أو أكتر في 30 يوم)', 'Recently resolved (': 'اتحلت مؤخرًا (', 'Add an item': 'أضف بند', 'Add a competitor': 'أضف منافس', 'Competitors': 'المنافسين', 'Strengths': 'نقاط القوة', 'Weaknesses': 'نقاط الضعف',
    'Create GitHub issue': 'اعمل GitHub Issue', 'Create a GitHub issue for this item?': 'تعمل GitHub Issue للبند ده؟', 'Copy issue text': 'انسخ نص الـ Issue', 'Allow creating GitHub issues': 'اسمح بإنشاء GitHub Issues', 'Needed by the AI CEO': 'مطلوب لـ AI CEO', 'Remove this competitor?': 'تشيل المنافس ده؟', 'Remove this cost?': 'تشيل التكلفة دي؟',
    'Remove before publishing:': 'شيل قبل النشر:', 'Not built yet (needs your decision): reading inbound replies by email, A/B tests of templates, a referral program and partnership discovery.': 'لسه ماتبناش (محتاج قرارك): قراءة الردود الواردة بالإيميل، واختبارات A/B للقوالب، وبرنامج إحالة، واكتشاف شراكات.',
    'Opened automatically from failed checks, platform health failures, errors repeated 20+ times a day, failing providers and stale backups; closed automatically when the problem is gone.': 'بتتفتح تلقائيًا من الفحوصات الفاشلة وأعطال صحة المنصة والأخطاء المتكررة 20 مرة أو أكتر في اليوم والمزودين الواقعين والنسخ الاحتياطية القديمة؛ وبتتقفل تلقائيًا لما المشكلة تختفي.',
    'Every cron cycle the platform\'s own pages are opened without login: public pages must answer 200, protected pages must redirect to login. No accounts or customer data are used.': 'في كل دورة كرون بنفتح صفحات المنصة من غير تسجيل دخول: الصفحات العامة لازم ترد 200، والمحمية لازم تحوّل لتسجيل الدخول. مفيش حسابات ولا بيانات عملاء بتتستخدم.',
    'Each item: service, problem, evidence, severity, improvement, priority (out of 50), cost (S/M/L), benefit, how to test, and whether it needs approval. Built from recurring incidents, recurring support topics and the Tourfecto site audit, or added by you. High-risk fixes are never deployed to production without your approval.': 'كل بند فيه: الخدمة والمشكلة والدليل والخطورة والتحسين والأولوية (من 50) والتكلفة (S/M/L) والفايدة وإزاي نختبر وهل محتاج موافقة. بيتبني من الحوادث والمواضيع المتكررة في الدعم وفحص موقع Tourfecto، أو بتضيفه إنت. الإصلاحات عالية الخطر مابتتنشرش على Production من غير موافقتك.',
    // ---- المالية
    'Fixed monthly costs (': 'التكاليف الشهرية الثابتة (', 'Add cost': 'أضف تكلفة', 'Monthly cost (USD)': 'التكلفة الشهرية (دولار)', 'One-time cost (USD)': 'تكلفة لمرة واحدة (دولار)', 'Quarterly goals': 'أهداف الربع', 'Add goal': 'أضف هدف', 'Scenarios for a decision': 'سيناريوهات لقرار', 'Digital Twin (estimates)': 'التوأم الرقمي (تقديرات)',
    'Enter a decision\'s numbers to compare conservative, balanced and aggressive outcomes.': 'اكتب أرقام قرار عشان تقارن النتايج المحافظة والمتوازنة والجريئة.', 'To judge a new idea before building it, use Finance & Strategy → Scenarios, or ask the AI Boardroom.': 'عشان تحكم على فكرة جديدة قبل ما تبنيها، استخدم المالية والاستراتيجية ← السيناريوهات، أو اسأل مجلس الإدارة الذكي.',
    'Estimate, not a fact. Assumptions:': 'تقدير مش حقيقة. الافتراضات:', 'New customers / month': 'عملاء جدد / شهر', 'Churn % / month': 'الإلغاء % / شهر', 'New country cost / month': 'تكلفة دولة جديدة / شهر', 'New country customers': 'عملاء الدولة الجديدة', 'Lose customers %': 'خسارة العملاء %', 'API cost change %': 'تغيّر تكلفة الـ API %',
    'A simple model of Tourfecto built from the last 30 days:': 'نموذج بسيط لـ Tourfecto من آخر 30 يوم:', 'active customers,': 'عملاء نشطين،', 'paying, ARPU': 'بيدفعوا، متوسط الإيراد', 'per customer, fixed': 'للعميل، ثابت', 'sign-ups/month.': 'تسجيل/شهر.', 'Starting price (USD/month)': 'سعر البداية (دولار/شهر)',
    'Competitor median starting price': 'متوسط سعر بداية المنافسين', 'Pricing notes': 'ملاحظات التسعير', 'Positioning:': 'التموضع:', 'Weaknesses (where Tourfecto wins)': 'نقاط ضعفهم (فين Tourfecto بيكسب)',
    // ---- صحة الشركة والذاكرة
    'TOURFECTO BUSINESS HEALTH SCORE': 'مؤشر صحة شركة Tourfecto', 'Business health': 'صحة الشركة', 'Data complete': 'البيانات كاملة', 'Incomplete': 'ناقصة', 'Main problem': 'أهم مشكلة', 'What happened': 'اللي حصل', 'Today\'s executive report': 'تقرير النهارده التنفيذي',
    'The score is shown only when every component has real data. Missing:': 'الدرجة بتظهر بس لما كل عنصر يبقى ليه بيانات حقيقية. الناقص:', 'Missing data:': 'بيانات ناقصة:', 'Data quality': 'جودة البيانات', 'Data quality before decisions': 'جودة البيانات قبل القرارات', 'Real results': 'نتايج حقيقية', 'Lessons learned': 'دروس مستفادة', 'Add lesson': 'أضف درس',
    'Decisions, plans and results the AI CEO keeps so it does not repeat mistakes.': 'القرارات والخطط والنتايج اللي AI CEO بيحتفظ بيها عشان مايكررش الغلطات.', 'AI CEO self-review (30 days)': 'مراجعة AI CEO لنفسه (30 يوم)', 'Institutional Memory': 'الذاكرة المؤسسية', 'Daily & weekly reports (': 'التقارير اليومية والأسبوعية (', 'Saved daily & weekly reports (': 'التقارير اليومية والأسبوعية المحفوظة (',
    'Controlled activation': 'التفعيل المتدرّج', 'Observe': 'مراقبة', 'Limited auto': 'تلقائي محدود', 'What runs automatically': 'اللي بيشتغل تلقائيًا', 'Waiting for platform reviews': 'مستني مراجعات المنصة',
    // ---- متنوع
    'Suggestions': 'اقتراحات', 'Item': 'البند', 'Detail': 'التفاصيل', 'Check': 'فحص', 'Component': 'العنصر', 'Account': 'الحساب', 'Action': 'الإجراء', 'Category': 'الفئة', 'Feature': 'الميزة', 'Features': 'الميزات', 'Issues': 'المشاكل', 'Errors': 'الأخطاء', 'Support': 'الدعم', 'Growth': 'النمو', 'Social:': 'السوشيال:', 'WhatsApp': 'واتساب',
    'month $': 'الشهر $', 'this week': 'الأسبوع ده', 'this month': 'الشهر ده', 'prior week': 'الأسبوع اللي قبله', 'previous day': 'اليوم اللي قبله', '30 days ago': 'من 30 يوم', 'await approval': 'مستنية موافقة', 'emails sent': 'إيميل اتبعت', 'end within 24h': 'بتخلص خلال 24 ساعة', 'in the last hour': 'آخر ساعة', 'failing': 'بتفشل', 'warnings': 'تحذيرات',
    'IPs with 20+ failed logins in the last hour:': 'عناوين IP فيها 20 محاولة دخول فاشلة أو أكتر آخر ساعة:', 'Server capacity used': 'سعة السيرفر المستخدمة', 'Weaknesses (': 'نقاط الضعف (', 'today vs': 'النهارده مقابل', 'Last check': 'آخر فحص', 'Last run': 'آخر تشغيل',
    'Execute this action now?': 'تنفّذ الإجراء ده دلوقتي؟',
    'replied or interested companies are not in the CRM yet. Moving creates a contact and a deal with a follow-up tomorrow in the platform owner\'s CRM.': 'شركات ردّت أو مهتمة لسه مش في الـ CRM. النقل بيعمل جهة اتصال وصفقة بمتابعة بكرة في الـ CRM بتاع صاحب المنصة.',
    'Logo churn %': 'نسبة إلغاء العملاء %', 'Failing platform checks': 'فحوصات المنصة الفاشلة', 'Platform warnings': 'تحذيرات المنصة', 'AI cost per day (7d avg, USD)': 'تكلفة الذكاء الاصطناعي في اليوم (متوسط 7 أيام، دولار)', 'Failed AI requests today': 'طلبات ذكاء اصطناعي فاشلة النهارده',
    'Customers stuck in onboarding': 'عملاء واقفين في البداية', 'Failed payments': 'مدفوعات فاشلة', 'Unanswered support': 'دعم من غير رد', 'Renewals set to cancel': 'تجديدات هتتلغي', 'Errors (24h)': 'أخطاء (24 ساعة)',
    'Sign-ups (7 days)': 'تسجيلات (7 أيام)', 'Snapshot': 'لقطة', 'Mark done': 'علّم إنه اتنفّذ'
  };
  const keys = Object.keys(D).sort((a, b) => b.length - a.length);
  const SKIP = 'script,style,code,pre,textarea,input,select,option,[data-keep]';
  const has = (k) => Object.prototype.hasOwnProperty.call(D, k);
  const tr = (text) => {
    if (typeof text !== 'string') return text;
    const t = text.trim();
    if (!t) return text;
    if (has(t)) return text.replace(t, D[t]);
    // "Impact 5 · ROI 4 · …": كل جزء لوحده (اسم + رقم)
    if (t.includes(' · ')) {
      const parts = t.split(' · ');
      const out = parts.map((p) => {
        const m = p.match(/^([A-Za-z][A-Za-z \-&]*?)\s+(\$?\d.*)$/);
        if (m && has(m[1])) return D[m[1]] + ' ' + m[2];
        return has(p.trim()) ? D[p.trim()] : tr(p);
      });
      const joined = out.join(' · ');
      if (joined !== t) return text.replace(t, joined);
    }
    const lm = t.match(/^([A-Za-z][A-Za-z \-&]*?)\s+(\d.*)$/);
    if (lm && has(lm[1]) && lm[1].length >= 5) return text.replace(t, D[lm[1]] + ' ' + lm[2]);
    let out = text, hit = false;
    for (const k of keys) {
      // الكلمات المفردة القصيرة بتتبدّل لو النص كله هو هي بس، عشان ماتلمسش أسماء شركات وبيانات عملاء
      if (!(k.includes(' ') ? k.length >= 8 : (k.endsWith(':') || k.length >= 12)) || !out.includes(k)) continue;
      out = out.split(k).join(D[k]);
      hit = true;
    }
    return hit ? out : text;
  };
  const apply = (root) => {
    const w = document.createTreeWalker(root, NodeFilter.SHOW_TEXT);
    const nodes = [];
    while (w.nextNode()) nodes.push(w.currentNode);
    for (const n of nodes) {
      const p = n.parentElement;
      if (!p || p.closest(SKIP)) continue;
      const v = tr(n.nodeValue);
      if (v !== n.nodeValue) n.nodeValue = v;
    }
    for (const el of root.querySelectorAll('[placeholder],[title],[aria-label]')) {
      for (const a of ['placeholder', 'title', 'aria-label']) { const v = el.getAttribute(a); if (v) { const x = tr(v); if (x !== v) el.setAttribute(a, x); } }
    }
  };
  window.TF_AICEO_AR = { tr, apply, dict: D };
})();
