<?php

/** قالب: مكتب سياحة وسفر - version 1. من غير أسعار تذاكر/عروض/تراخيص/عضويات مخترعة. */
return [
    'key' => 'travel_agency',
    'version' => 1,
    'icon' => '✈️',
    'business_type' => 'agency',
    'niche_key' => 'travel_agency',
    'industry' => 'tours',
    'currency_hint' => 'EGP',
    'name' => ['مكتب سياحة وسفر', 'Travel agency'],
    'summary' => [
        'موقع لمكتب سفر: باقات إجازات، مساعدة في التخطيط، ورحلات مصممة حسب الطلب. 3 خدمات نموذجية وأسئلة شائعة.',
        'A site for a travel agency: holiday packages, planning help and tailor-made trips. 3 sample services and FAQ.',
    ],
    'pages' => [
        ['home', ['الرئيسية', 'Home']],
        ['trips', ['الباقات والخدمات', 'Packages and services']],
        ['about', ['من نحن', 'About']],
        ['contact', ['تواصل معنا', 'Contact']],
        ['faq', ['أسئلة شائعة', 'FAQ']],
    ],
    'site' => [
        'business_name' => ['{{sample}} اسم مكتب السفر', '{{sample}} Your agency name'],
        'tagline' => ['{{sample}} سفرك علينا من أول خطوة', '{{sample}} Your trip, handled from the first step'],
        'hero_headline' => ['{{sample}} خطط إجازتك مع ناس بتفهم السفر', '{{sample}} Plan your holiday with people who know travel'],
        'hero_subtext' => [
            '{{sample}} اكتب جملتين عن خدماتك والوجهات اللي بتشتغل عليها. الباقات تحت أمثلة، وكل التفاصيل لازم تكتبها بنفسك.',
            '{{sample}} Write two sentences about your services and the destinations you cover. The packages below are examples; add every detail yourself.',
        ],
        'about_title' => ['من نحن', 'About us'],
        'about_text' => [
            '{{sample}} عرّف بمكتبك وفريقك وطريقتك في خدمة العملاء. اكتب الحقائق الحقيقية بس.',
            '{{sample}} Introduce your agency, your team and how you look after customers. Write only real facts.',
        ],
        'cta_text' => ['{{sample}} ابعتلنا على واتساب واحكيلنا خطتك', '{{sample}} Message us on WhatsApp and tell us your plan'],
    ],
    'items' => [
        [
            'slug' => 'sample-weekend-getaway',
            'name' => ['{{sample}} باقة إجازة قصيرة', '{{sample}} Short getaway package'],
            'short_description' => ['{{sample}} باقة لإجازة قصيرة. وصّف الوجهة والخدمات اللي بتشملها فعلًا.', '{{sample}} A package for a short break. Describe the destination and what you really include.'],
            'duration' => ['{{sample}} اكتب المدة', '{{sample}} Add the duration'],
            'group_size' => ['{{sample}} اكتب حجم المجموعة', '{{sample}} Add the group size'],
        ],
        [
            'slug' => 'sample-custom-holiday',
            'name' => ['{{sample}} إجازة مصممة حسب طلبك', '{{sample}} Tailor-made holiday'],
            'short_description' => ['{{sample}} رحلة متعددة الأيام نصممها مع العميل. اكتب هنا طريقة شغلك.', '{{sample}} A multi-day trip designed with the customer. Describe how you work.'],
            'duration' => ['{{sample}} اكتب المدة', '{{sample}} Add the duration'],
            'group_size' => ['{{sample}} اكتب حجم المجموعة', '{{sample}} Add the group size'],
        ],
        [
            'slug' => 'sample-planning-consultation',
            'name' => ['{{sample}} استشارة تخطيط سفر', '{{sample}} Travel planning consultation'],
            'short_description' => ['{{sample}} جلسة تساعد العميل يختار وجهته وخطته. اكتب هنا اللي بتقدمه في الاستشارة.', '{{sample}} A session helping the customer choose a destination and plan. Add what you offer in the consultation.'],
            'duration' => ['{{sample}} اكتب مدة الجلسة', '{{sample}} Add the session length'],
            'group_size' => ['{{sample}} اكتب عدد الأفراد', '{{sample}} Add the number of people'],
        ],
    ],
    'faq' => [
        [['إزاي أبدأ تخطيط رحلتي معاكم؟', 'How do I start planning with you?'], ['ابعتلنا وجهتك وتواريخك وعدد المسافرين على واتساب وهنرجعلك بالخيارات.', 'Send us your destination, dates and number of travellers on WhatsApp and we will come back with options.']],
        [['بتساعدوا في التأشيرات والتذاكر؟', 'Do you help with visas and tickets?'], ['كلمنا بالوجهة المحددة وهنوضحلك اللي نقدر نساعد فيه.', 'Tell us your destination and we will explain what we can help with.']],
        [['الدفع بيتم إزاي؟', 'How does payment work?'], ['بنأكد معاك طرق الدفع وجدولها عند تأكيد الحجز.', 'We confirm payment methods and schedule when confirming your booking.']],
        [['لو غيرت خطتي؟', 'What if my plans change?'], ['كلمنا في أقرب وقت ونوضحلك الخيارات حسب شروط كل خدمة وسياسة الإلغاء المكتوبة.', 'Contact us early and we will explain the options under each service’s terms and the written cancellation policy.']],
        [['أتواصل معاكم إزاي؟', 'How can I contact you?'], ['من صفحة التواصل: واتساب أو تليفون أو إيميل.', 'Use the contact page: WhatsApp, phone or email.']],
    ],
    'blog' => [
        [['إزاي تخطط إجازة من غير توتر', 'How to plan a holiday without stress'], ['خطوات بسيطة بالترتيب', 'Simple steps in order']],
        [['أحسن وقت تحجز فيه إجازتك', 'The best time to book your holiday'], ['من خبرتك مع الحجز', 'From your booking experience']],
        [['أوراق السفر: قائمة تراجعها قبل ما تسافر', 'Travel documents: a checklist before you go'], ['راجع الجهات الرسمية', 'Always check official sources']],
        [['سفر بالعائلة: نصايح لتنظيم الرحلة', 'Family travel: tips for organising the trip'], ['حاجات عملية', 'Practical items']],
        [['وجهات هادية لإجازة قصيرة', 'Quiet destinations for a short break'], ['من وجهات بتشتغل عليها', 'From destinations you work with']],
        [['إزاي تقارن بين عروض السفر', 'How to compare travel offers'], ['إيه اللي بيتحسب وإيه اللي لأ', 'What is and is not included']],
        [['تأمين السفر: أسئلة تسألها', 'Travel insurance: questions to ask'], ['من غير وعود محددة', 'Without specific promises']],
        [['أسئلة عملائنا الأكتر تكرارًا', 'Our customers’ most common questions'], ['من محادثاتك الحقيقية', 'From your real conversations']],
    ],
    'social' => [
        ['صورة وجهة مع سؤال: عايز تسافر فين المرة الجاية؟', 'A destination photo with a question: where do you want to go next?'],
        ['قائمة: 5 حاجات لازم تراجعها قبل ما تحجز.', 'Checklist: five things to review before booking.'],
        ['تعريف بفريقك: مين اللي هيخطط رحلتك.', 'Meet your team: who will plan your trip.'],
        ['قصة عميل سافر معاكم (بإذنه).', 'A story from a customer who travelled with you (with permission).'],
        ['سؤال وجواب: إزاي أبدأ التخطيط؟', 'Q&A: how do I start planning?'],
        ['نصيحة: إمتى تحجز عشان تلحق الأماكن.', 'Tip: when to book to secure your spot.'],
        ['إعلان عن وجهة جديدة بتشتغل عليها (بعد ما تأكد التفاصيل).', 'Announce a new destination you work on (once details are confirmed).'],
        ['وراء الكواليس: إزاي بنجهز رحلة لعميل.', 'Behind the scenes: how we prepare a trip for a customer.'],
    ],
    'review_request' => [
        'أهلاً {name} ✈️ الحمد لله على السلامة! لو رحلتك عجبتك، ممكن تسيب لنا تقييم قصير هنا: {link} . رأيك مهم لينا ولغيرك.',
        'Hi {name} ✈️ welcome back! If you enjoyed your trip, would you leave a short review here: {link} . Your feedback matters to us and to other travellers.',
    ],
    'owner_tips' => [
        ['اكتب الوجهات والخدمات اللي بتقدمها بنفسك: القالب ما بيحطش عروض ولا أسعار.', 'Write the destinations and services you offer yourself: the template adds no offers or prices.'],
        ['حط السعر بعد ما تعدّل الباقة: الحجز الأونلاين بيشتغل بس لما يكون فيه سعر.', 'Set the price after you edit a package: online booking only works once a price is set.'],
    ],
];
