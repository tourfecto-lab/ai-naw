<?php

/** قالب: سفاري وصحراء - version 1 (من غير أسعار/تراخيص/جوايز/وعود أمان مخترعة) */
return [
    'key' => 'safari_desert',
    'version' => 1,
    'icon' => '🏜️',
    'business_type' => null,
    'niche_key' => 'desert_safari',
    'industry' => 'tours',
    'currency_hint' => 'USD',
    'name' => ['سفاري وصحراء', 'Safari and desert'],
    'summary' => [
        'موقع لرحلات الصحراء والسفاري: غروب، مبيت في المخيم، ومغامرات الكثبان. 3 رحلات نموذجية وأسئلة شائعة.',
        'A site for desert and safari trips: sunset, overnight camp and dune adventures. 3 sample trips and FAQ.',
    ],
    'pages' => [
        ['home', ['الرئيسية', 'Home']],
        ['trips', ['الرحلات', 'Trips']],
        ['about', ['من نحن', 'About']],
        ['contact', ['تواصل معنا', 'Contact']],
        ['faq', ['أسئلة شائعة', 'FAQ']],
    ],
    'site' => [
        'business_name' => ['{{sample}} اسم شركة السفاري', '{{sample}} Your safari company name'],
        'tagline' => ['{{sample}} مغامرات الصحراء بعيون أهلها', '{{sample}} Desert adventures with local hosts'],
        'hero_headline' => ['{{sample}} اعيش تجربة الصحراء الحقيقية', '{{sample}} Experience the real desert'],
        'hero_subtext' => [
            '{{sample}} اكتب جملتين عن رحلاتك ومنطقتك. الرحلات تحت أمثلة، ولازم تكتب بنفسك تفاصيل المعدات والسلامة والمواعيد.',
            '{{sample}} Write two sentences about your trips and area. The trips below are examples; add your own equipment, safety and timing details.',
        ],
        'about_title' => ['من نحن', 'About us'],
        'about_text' => [
            '{{sample}} عرّف بفريقك ومنطقتك وإزاي بتتعاملوا مع الضيوف. اكتب الحقائق الحقيقية بس.',
            '{{sample}} Introduce your team, your area and how you look after guests. Write only real facts.',
        ],
        'cta_text' => ['{{sample}} ابعتلنا على واتساب واحجز غروبك', '{{sample}} Message us on WhatsApp to reserve your sunset'],
    ],
    'items' => [
        [
            'slug' => 'sample-sunset-safari',
            'name' => ['{{sample}} سفاري الغروب', '{{sample}} Sunset safari'],
            'short_description' => ['{{sample}} رحلة صحراوية لوقت الغروب. وصّف مسارك ونشاطاتك الحقيقية هنا.', '{{sample}} A desert trip timed for sunset. Describe your real route and activities here.'],
            'duration' => ['{{sample}} اكتب المدة', '{{sample}} Add the duration'],
            'group_size' => ['{{sample}} اكتب حجم المجموعة', '{{sample}} Add the group size'],
        ],
        [
            'slug' => 'sample-overnight-camp',
            'name' => ['{{sample}} مبيت في المخيم الصحراوي', '{{sample}} Overnight desert camp'],
            'short_description' => ['{{sample}} ليلة تحت النجوم. اكتب هنا الإقامة والأكل اللي بتقدمه فعلًا.', '{{sample}} A night under the stars. Add the accommodation and food you actually provide.'],
            'duration' => ['{{sample}} اكتب المدة', '{{sample}} Add the duration'],
            'group_size' => ['{{sample}} اكتب حجم المجموعة', '{{sample}} Add the group size'],
        ],
        [
            'slug' => 'sample-dune-adventure',
            'name' => ['{{sample}} مغامرة الكثبان', '{{sample}} Dune adventure'],
            'short_description' => ['{{sample}} نشاطات الكثبان. اكتب العمر الأدنى وقواعد السلامة اللي بتطبقها.', '{{sample}} Dune activities. Add the minimum age and the safety rules you apply.'],
            'duration' => ['{{sample}} اكتب المدة', '{{sample}} Add the duration'],
            'group_size' => ['{{sample}} اكتب حجم المجموعة', '{{sample}} Add the group size'],
        ],
    ],
    'faq' => [
        [['إزاي أحجز؟', 'How do I book?'], ['ابعتلنا على واتساب أو من نموذج الحجز في صفحة الرحلة وهنأكد معاك التفاصيل.', 'Message us on WhatsApp or use the booking form on the trip page and we will confirm the details.']],
        [['أجهّز نفسي بإيه؟', 'What should I bring?'], ['هنبعتلك قائمة بالحاجات المناسبة لرحلتك بعد الحجز.', 'We will send you a list of suitable items for your trip after booking.']],
        [['الأطفال والعائلات؟', 'Children and families?'], ['كلمنا عن عمر الأطفال وهنوضحلك الرحلات المناسبة.', 'Tell us the children’s ages and we will explain which trips suit them.']],
        [['لو الجو مش مناسب؟', 'What if the weather is not suitable?'], ['بنتواصل معاك ونتفق على موعد بديل أو حل مناسب حسب سياسة الإلغاء.', 'We will contact you and agree a new date or another solution under the cancellation policy.']],
        [['أتواصل معاكم إزاي؟', 'How can I contact you?'], ['من صفحة التواصل: واتساب أو تليفون أو إيميل.', 'Use the contact page: WhatsApp, phone or email.']],
    ],
    'blog' => [
        [['أحسن موسم لرحلات الصحراء', 'The best season for desert trips'], ['طقس ودرجات حرارة', 'Weather and temperatures']],
        [['إيه تلبس في الصحراء بالنهار وبالليل', 'What to wear in the desert, day and night'], ['طبقات وحماية من الشمس', 'Layers and sun protection']],
        [['النجوم في الصحراء: إزاي تستمتع بالليل', 'Stargazing in the desert: enjoying the night'], ['إضاءة وتصوير', 'Light and photography']],
        [['أكل بدوي تقليدي لازم تجربه', 'Traditional Bedouin food to try'], ['من تجربة مجتمعك المحلي', 'From your local community']],
        [['سفاري مع الأطفال: نصايح عملية', 'Safari with children: practical tips'], ['أمان وراحة', 'Safety and comfort']],
        [['إزاي تصور غروب الصحراء', 'How to photograph a desert sunset'], ['إعدادات وتوقيت', 'Settings and timing']],
        [['احترام البيئة الصحراوية', 'Respecting the desert environment'], ['سلوكيات الزائر المسؤول', 'Responsible visitor habits']],
        [['أسئلة بنتسأل عليها قبل السفاري', 'Questions we get before a safari'], ['من أسئلة عملائك', 'From your guests’ real questions']],
    ],
    'social' => [
        ['صورة غروب من آخر رحلة مع سؤال: إنت فين شفت أحلى غروب؟', 'A sunset photo from your latest trip with a question: where did you see your best sunset?'],
        ['فيديو قصير للكثبان بصوت المكان الحقيقي.', 'A short dune video with the real sound of the place.'],
        ['نصيحة: 4 حاجات تحميك من الشمس في الصحراء.', 'Tip: four things that protect you from the sun in the desert.'],
        ['وراء الكواليس: تجهيز المخيم قبل وصول الضيوف.', 'Behind the scenes: setting up camp before guests arrive.'],
        ['تعريف بالمرشد أو السواق اللي هيكون مع الضيوف.', 'Meet the guide or driver who will be with guests.'],
        ['رأي ضيف حقيقي (بإذنه).', 'A real guest quote (with permission).'],
        ['سؤال وجواب: هل الرحلة مناسبة للأطفال؟', 'Q&A: is the trip suitable for children?'],
        ['إعلان المواعيد المتاحة في عطلة الأسبوع.', 'Announce available dates for the weekend.'],
    ],
    'review_request' => [
        'أهلاً {name} 🌅 نورتنا في الصحراء! لو الرحلة عجبتك، ممكن تسيب لنا تقييم قصير هنا: {link} . شكراً من القلب.',
        'Hi {name} 🌅 thank you for joining us in the desert! If you enjoyed the trip, a short review here would help a lot: {link} . Thank you.',
    ],
    'owner_tips' => [
        ['اكتب قواعد السلامة والعمر الأدنى بنفسك: القالب ما بيتعهدش بأي حاجة عنها.', 'Write your safety rules and minimum age yourself: the template makes no promises about them.'],
        ['حط السعر بعد ما تعدّل الرحلة: الحجز الأونلاين بيشتغل بس لما يكون فيه سعر.', 'Set the price after you edit a trip: online booking only works once a price is set.'],
    ],
];
