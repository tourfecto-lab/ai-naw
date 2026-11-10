<?php

/**
 * قالب: عمرة وحج - version 1
 * محتوى محترم ومحايد: مفيش وعود بتأشيرات أو مواعيد أو مسافات فنادق أو أسعار، ومفيش ذكر لتراخيص أو تصاريح.
 */
return [
    'key' => 'umrah_hajj',
    'version' => 1,
    'icon' => '🕋',
    'business_type' => null,
    'niche_key' => 'religious_tourism',
    'industry' => 'tours',
    'currency_hint' => 'EGP',
    'name' => ['شركة عمرة وحج', 'Umrah and Hajj company'],
    'summary' => [
        'موقع لبرامج العمرة والزيارة: 3 برامج نموذجية، من نحن، تواصل، وأسئلة شائعة بصياغة هادية وبدون وعود.',
        'A site for Umrah and pilgrimage programs: 3 sample programs, about, contact and a calm, promise-free FAQ.',
    ],
    'pages' => [
        ['home', ['الرئيسية', 'Home']],
        ['trips', ['البرامج', 'Programs']],
        ['about', ['من نحن', 'About']],
        ['contact', ['تواصل معنا', 'Contact']],
        ['faq', ['أسئلة شائعة', 'FAQ']],
    ],
    'site' => [
        'business_name' => ['{{sample}} اسم شركتك', '{{sample}} Your company name'],
        'tagline' => ['{{sample}} رحلة إيمانية بتنظيم مريح', '{{sample}} A spiritual journey, calmly organised'],
        'hero_headline' => ['{{sample}} برامج عمرة منظمة وتواصل واضح', '{{sample}} Well-organised Umrah programs, clear communication'],
        'hero_subtext' => [
            '{{sample}} اكتب جملتين عن برامجك وطريقة خدمتك للمعتمرين. البرامج تحت أمثلة، وكل التفاصيل (التواريخ، الإقامة، المواصلات) لازم تكتبها بنفسك.',
            '{{sample}} Write two sentences about your programs and how you serve pilgrims. The programs below are examples; you must add every detail (dates, accommodation, transport) yourself.',
        ],
        'about_title' => ['من نحن', 'About us'],
        'about_text' => [
            '{{sample}} عرّف بشركتك وفريقك وطريقة المتابعة مع المعتمر قبل السفر وأثناءه. اكتب الحقائق الحقيقية بس.',
            '{{sample}} Introduce your company, your team and how you support pilgrims before and during the trip. Write only real facts.',
        ],
        'cta_text' => ['{{sample}} ابعتلنا على واتساب واسأل عن البرامج المتاحة', '{{sample}} Message us on WhatsApp to ask about available programs'],
    ],
    'items' => [
        [
            'slug' => 'sample-umrah-standard',
            'name' => ['{{sample}} برنامج عمرة أساسي', '{{sample}} Standard Umrah program'],
            'short_description' => ['{{sample}} برنامج عمرة للمعتمر لأول مرة. اكتب هنا تفاصيل برنامجك الحقيقية.', '{{sample}} An Umrah program for first-time pilgrims. Add your real program details here.'],
            'duration' => ['{{sample}} اكتب المدة', '{{sample}} Add the duration'],
            'group_size' => ['{{sample}} اكتب حجم المجموعة', '{{sample}} Add the group size'],
        ],
        [
            'slug' => 'sample-umrah-extended-madinah',
            'name' => ['{{sample}} عمرة مع إقامة أطول في المدينة', '{{sample}} Umrah with a longer stay in Madinah'],
            'short_description' => ['{{sample}} برنامج بوقت أكبر للزيارة. وصّف الإقامة والمواصلات اللي بتوفرها فعلًا.', '{{sample}} A program with more time for visiting. Describe the accommodation and transport you really provide.'],
            'duration' => ['{{sample}} اكتب المدة', '{{sample}} Add the duration'],
            'group_size' => ['{{sample}} اكتب حجم المجموعة', '{{sample}} Add the group size'],
        ],
        [
            'slug' => 'sample-umrah-family-group',
            'name' => ['{{sample}} عمرة للعائلات والمجموعات', '{{sample}} Family and group Umrah'],
            'short_description' => ['{{sample}} برنامج للعائلات بخدمة أهدى. اكتب شروط الأطفال وكبار السن اللي بتطبقها.', '{{sample}} A family program with a gentler pace. Add the rules for children and elderly guests that you apply.'],
            'duration' => ['{{sample}} اكتب المدة', '{{sample}} Add the duration'],
            'group_size' => ['{{sample}} اكتب حجم المجموعة', '{{sample}} Add the group size'],
        ],
    ],
    'faq' => [
        [['إزاي أسجل في برنامج؟', 'How do I register for a program?'], ['ابعتلنا بياناتك على واتساب أو من نموذج الحجز وهنرد عليك بالخطوات والمستندات المطلوبة.', 'Send us your details on WhatsApp or through the booking form and we will reply with the steps and required documents.']],
        [['إيه المستندات المطلوبة؟', 'Which documents are required?'], ['بنوضحلك المستندات المطلوبة وقت التسجيل حسب البرنامج.', 'We explain the required documents at registration, depending on the program.']],
        [['الدفع بيتم إزاي؟', 'How does payment work?'], ['بنأكد معاك طرق الدفع وجدولها وقت تأكيد التسجيل.', 'We confirm payment methods and schedule when we confirm your registration.']],
        [['هل أقدر أسأل قبل ما أحجز؟', 'Can I ask questions before booking?'], ['طبعًا، كلمنا وهنجاوب على أي سؤال عن البرامج.', 'Of course, contact us and we will answer any question about the programs.']],
        [['أتواصل معاكم إزاي؟', 'How can I contact you?'], ['من صفحة التواصل: واتساب أو تليفون أو إيميل.', 'Use the contact page: WhatsApp, phone or email.']],
    ],
    'blog' => [
        [['دليل المعتمر لأول مرة: من أين تبدأ', 'First-time pilgrim guide: where to start'], ['خطوات مبسطة قبل السفر', 'Simple steps before you travel']],
        [['قائمة التجهيز للعمرة', 'Umrah packing checklist'], ['حاجات عملية ومريحة', 'Practical, comfortable essentials']],
        [['نصائح للسفر مع كبار السن', 'Tips for travelling with elderly parents'], ['راحة وصحة ومتابعة', 'Comfort, health and follow-up']],
        [['السفر بالعائلة والأطفال في رحلة إيمانية', 'Travelling with family and children on a spiritual trip'], ['تنظيم وهدوء', 'Organisation and calm']],
        [['أسئلة تسألها لأي شركة قبل التسجيل', 'Questions to ask any company before registering'], ['شفافية ووضوح', 'Transparency and clarity']],
        [['آداب الزيارة والتعامل داخل المجموعة', 'Etiquette of visiting and group conduct'], ['سلوكيات مريحة للجميع', 'Considerate habits for everyone']],
        [['تجهيزات نفسية وروحانية قبل الرحلة', 'Spiritual and mental preparation before the trip'], ['تأملات هادية', 'Calm reflections']],
        [['أسئلة شائعة من معتمرين سابقين', 'Common questions from previous pilgrims'], ['تجميع من عملائك الفعليين', 'Gather from your actual guests']],
    ],
    'social' => [
        ['دعاء أو آية مناسبة مع صورة هادية (بدون عروض).', 'A fitting prayer or verse with a calm image (no promotions).'],
        ['قائمة تجهيز: 5 حاجات متنساهاش في حقيبة العمرة.', 'Checklist: 5 things not to forget in your Umrah bag.'],
        ['نصيحة لكبار السن قبل السفر.', 'A tip for elderly travellers before the trip.'],
        ['سؤال وجواب: المستندات اللي بنطلبها عادة.', 'Q&A: the documents we usually ask for.'],
        ['تعريف بفريق المتابعة اللي هيكون مع المعتمرين.', 'Meet the support team who will be with the pilgrims.'],
        ['رسالة شكر لمعتمرين سابقين (بإذنهم).', 'A thank-you message to previous pilgrims (with permission).'],
        ['إعلان فتح التسجيل لموعد جديد (بعد ما تأكد التفاصيل).', 'Announce registration opening for a new date (once details are confirmed).'],
        ['خطوات التسجيل في 3 نقاط بسيطة.', 'The registration steps in three simple points.'],
    ],
    'review_request' => [
        'السلام عليكم {name}، تقبل الله منكم 🤍 لو حابب تشاركنا رأيك في الرحلة، ممكن تكتب تقييم قصير هنا: {link} . جزاك الله خيراً.',
        'Peace be upon you {name}, may your Umrah be accepted 🤍 if you would like to share your experience, a short review here would mean a lot: {link} . Thank you.',
    ],
    'owner_tips' => [
        ['اكتب التواريخ والإقامة والمواصلات بنفسك: القالب ما بيقولش أي حاجة عنها.', 'Write dates, accommodation and transport yourself: the template says nothing about them.'],
        ['حط السعر بعد ما تعدّل البرنامج: الحجز الأونلاين بيشتغل بس لما يكون فيه سعر.', 'Set the price after you edit a program: online booking only works once a price is set.'],
    ],
];
