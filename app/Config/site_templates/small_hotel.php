<?php

/** قالب: فندق صغير - version 1 (industry = hotel: rooms بدل tours). من غير نجوم/جوايز/أسعار/مرافق مخترعة. */
return [
    'key' => 'small_hotel',
    'version' => 1,
    'icon' => '🏨',
    'business_type' => 'hotel',
    'niche_key' => 'hotels',
    'industry' => 'hotel',
    'currency_hint' => 'EGP',
    'name' => ['فندق صغير أو نزل', 'Small hotel or guesthouse'],
    'summary' => [
        'موقع لفندق صغير أو بيت ضيافة: 3 أنواع غرف نموذجية، من نحن، تواصل، وأسئلة شائعة عن الإقامة.',
        'A site for a small hotel or guesthouse: 3 sample room types, about, contact and stay FAQ.',
    ],
    'pages' => [
        ['home', ['الرئيسية', 'Home']],
        ['trips', ['الغرف', 'Rooms']],
        ['about', ['عن الفندق', 'About']],
        ['contact', ['تواصل معنا', 'Contact']],
        ['faq', ['أسئلة شائعة', 'FAQ']],
    ],
    'site' => [
        'business_name' => ['{{sample}} اسم فندقك', '{{sample}} Your hotel name'],
        'tagline' => ['{{sample}} إقامة هادية وضيافة بسيطة', '{{sample}} A calm stay and simple hospitality'],
        'hero_headline' => ['{{sample}} ارتاح في فندق صغير بروح بيتية', '{{sample}} Rest in a small hotel with a homely feel'],
        'hero_subtext' => [
            '{{sample}} اكتب جملتين عن فندقك والمنطقة. أنواع الغرف تحت أمثلة، ولازم تكتب مرافقك الحقيقية بنفسك.',
            '{{sample}} Write two sentences about your hotel and area. The room types below are examples; add your real facilities yourself.',
        ],
        'about_title' => ['عن الفندق', 'About the hotel'],
        'about_text' => [
            '{{sample}} احكي عن الفندق: الموقع، الأجواء، وإيه اللي بيميز إقامة ضيوفك. اكتب الحقائق الحقيقية بس.',
            '{{sample}} Tell guests about the hotel: location, atmosphere and what makes a stay special. Write only real facts.',
        ],
        'cta_text' => ['{{sample}} ابعتلنا على واتساب واسأل عن التواريخ المتاحة', '{{sample}} Message us on WhatsApp to ask about available dates'],
    ],
    'items' => [
        [
            'slug' => 'sample-double-room',
            'name' => ['{{sample}} غرفة مزدوجة', '{{sample}} Double room'],
            'short_description' => ['{{sample}} غرفة مريحة لشخصين. وصّف الغرفة الحقيقية: السراير والإطلالة والمميزات.', '{{sample}} A comfortable room for two. Describe the real room: beds, view and features.'],
            'capacity' => ['{{sample}} اكتب عدد الأفراد', '{{sample}} Add the capacity'],
            'size' => ['{{sample}} اكتب المساحة', '{{sample}} Add the room size'],
        ],
        [
            'slug' => 'sample-family-room',
            'name' => ['{{sample}} غرفة عائلية', '{{sample}} Family room'],
            'short_description' => ['{{sample}} غرفة أوسع للعائلات. اكتب هنا تقسيم الغرفة الحقيقي.', '{{sample}} A roomier option for families. Add the real layout here.'],
            'capacity' => ['{{sample}} اكتب عدد الأفراد', '{{sample}} Add the capacity'],
            'size' => ['{{sample}} اكتب المساحة', '{{sample}} Add the room size'],
        ],
        [
            'slug' => 'sample-suite',
            'name' => ['{{sample}} جناح', '{{sample}} Suite'],
            'short_description' => ['{{sample}} جناح بمساحة أكبر. وصّف الإطلالة والمميزات اللي عندك فعلًا.', '{{sample}} A suite with more space. Describe the view and features you actually have.'],
            'capacity' => ['{{sample}} اكتب عدد الأفراد', '{{sample}} Add the capacity'],
            'size' => ['{{sample}} اكتب المساحة', '{{sample}} Add the room size'],
        ],
    ],
    'faq' => [
        [['إزاي أحجز غرفة؟', 'How do I book a room?'], ['ابعتلنا التواريخ وعدد الأفراد على واتساب أو من نموذج الحجز وهنرد عليك بالتوافر.', 'Send us your dates and number of guests on WhatsApp or through the booking form and we will reply with availability.']],
        [['مواعيد الدخول والخروج؟', 'What are check-in and check-out times?'], ['هنأكد معاك مواعيد الدخول والخروج عند تأكيد الحجز.', 'We will confirm check-in and check-out times when we confirm your booking.']],
        [['الدفع بيتم إزاي؟', 'How does payment work?'], ['بنأكد معاك طرق الدفع المتاحة عند تأكيد الحجز.', 'We confirm the available payment methods when confirming your booking.']],
        [['لو عايز ألغي أو أغير الحجز؟', 'What if I need to cancel or change?'], ['كلمنا في أقرب وقت وهنوضحلك الخيارات حسب سياسة الإلغاء المكتوبة في الموقع.', 'Contact us early and we will explain the options under the cancellation policy shown on the site.']],
        [['أتواصل معاكم إزاي؟', 'How can I contact you?'], ['من صفحة التواصل: واتساب أو تليفون أو إيميل.', 'Use the contact page: WhatsApp, phone or email.']],
    ],
    'blog' => [
        [['أحسن وقت لزيارة منطقتنا', 'The best time to visit our area'], ['مواسم وطقس وفعاليات', 'Seasons, weather and events']],
        [['إيه تعمل في 3 أيام حوالين الفندق', 'What to do in three days around the hotel'], ['برنامج مقترح من تجربتك', 'A suggested plan from your own experience']],
        [['إزاي تختار غرفة مناسبة لعيلتك', 'How to choose the right room for your family'], ['مقارنة بين أنواع الغرف', 'Comparing room types']],
        [['أكل محلي قريب من الفندق', 'Local food near the hotel'], ['أماكن بتنصح بيها فعلًا', 'Places you genuinely recommend']],
        [['إقامة طويلة: نصايح للضيف', 'Long stays: tips for guests'], ['راحة وتنظيم', 'Comfort and organisation']],
        [['أماكن زيارة قريبة تقدر توصلها بسهولة', 'Nearby places that are easy to reach'], ['مواصلات وتوقيتات', 'Transport and timing']],
        [['سفر بالعائلة: تجهيزات الإقامة', 'Family travel: preparing for your stay'], ['حاجات عملية', 'Practical items']],
        [['أسئلة بيسألها الضيوف قبل الحجز', 'Questions guests ask before booking'], ['من رسائلك الفعلية', 'From your real messages']],
    ],
    'social' => [
        ['صورة من ركن تحبه في الفندق مع سؤال للمتابعين.', 'A photo of a favourite corner of the hotel with a question for followers.'],
        ['تعريف بفريق الاستقبال: مين هيستقبلك.', 'Meet the front-desk team: who will welcome you.'],
        ['صورة صباحية: فطار أو منظر الصبح (لو متاح عندك).', 'A morning photo: breakfast or the morning view (if you offer them).'],
        ['رأي ضيف حقيقي (بإذنه).', 'A real guest quote (with permission).'],
        ['نصيحة: 3 أماكن قريبة تستاهل الزيارة.', 'Tip: three nearby places worth visiting.'],
        ['سؤال وجواب: إزاي تحجز مباشرة معانا.', 'Q&A: how to book directly with us.'],
        ['الغرف المتاحة في عطلة الأسبوع القادمة.', 'Rooms available next weekend.'],
        ['وراء الكواليس: تجهيز الغرف لاستقبال الضيوف.', 'Behind the scenes: preparing rooms for guests.'],
    ],
    'review_request' => [
        'أهلاً {name} 🏨 شكراً إنك أقمت عندنا! لو إقامتك عجبتك، ممكن تسيب لنا تقييم قصير هنا: {link} . رأيك مهم جداً.',
        'Hi {name} 🏨 thank you for staying with us! If you enjoyed your stay, would you leave a short review here: {link} . Your opinion matters a lot.',
    ],
    'owner_tips' => [
        ['اكتب مرافق الفندق الحقيقية في إعدادات الموقع: القالب ما بيحطش مرافق مخترعة.', 'Add your real hotel facilities in the site settings: the template adds no invented facilities.'],
        ['حط سعر الليلة بعد ما تعدّل الغرفة: الحجز الأونلاين بيشتغل بس لما يكون فيه سعر.', 'Set the nightly rate after you edit a room: online booking only works once a price is set.'],
    ],
];
