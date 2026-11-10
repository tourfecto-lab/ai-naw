<?php

/**
 * قالب: منظّم رحلات اليوم الواحد (Day-trips operator) - version 1
 * كل نص زوج [عربي، إنجليزي]. {{sample}} = علامة "نموذج" بتتشال لما صاحب الموقع يكتب نصه.
 * ممنوع هنا: أسعار، تراخيص، جوايز، سنين خبرة، أرقام مخترعة، صور خارجية.
 */
return [
    'key' => 'day_trips',
    'version' => 1,
    'icon' => '🚌',
    'business_type' => 'tour_operator',
    'niche_key' => 'city_tours',
    'industry' => 'tours',
    'currency_hint' => 'EGP',
    'name' => ['منظّم رحلات اليوم الواحد', 'Day-trips operator'],
    'summary' => [
        'موقع لرحلات قصيرة وجولات داخل المدينة وحواليها: صفحة رئيسية، 3 رحلات نموذجية، من نحن، تواصل، وأسئلة شائعة.',
        'A site for short excursions and city tours: home, 3 sample trips, about, contact and FAQ.',
    ],
    'pages' => [
        ['home', ['الرئيسية', 'Home']],
        ['trips', ['الرحلات', 'Trips']],
        ['about', ['من نحن', 'About']],
        ['contact', ['تواصل معنا', 'Contact']],
        ['faq', ['أسئلة شائعة', 'FAQ']],
    ],
    'site' => [
        'business_name' => ['{{sample}} اسم شركة الرحلات', '{{sample}} Your tour company name'],
        'tagline' => ['{{sample}} رحلات يوم واحد من غير تعقيد', '{{sample}} Day trips, no hassle'],
        'hero_headline' => ['{{sample}} اكتشف وجهتك في يوم واحد', '{{sample}} Discover your destination in a day'],
        'hero_subtext' => [
            '{{sample}} اكتب هنا جملتين عن رحلاتك: الأماكن اللي بتزورها وإيه اللي بيميزك. الرحلات تحت أمثلة لازم تتعدل.',
            '{{sample}} Write two sentences about your trips: the places you visit and what makes you different. The trips below are examples you must edit.',
        ],
        'about_title' => ['من نحن', 'About us'],
        'about_text' => [
            '{{sample}} احكي قصتك: مين انتو، بتشتغلوا فين، وليه الناس بتختاركم. اكتب الحقائق الحقيقية بس (مدة الشغل، الأماكن، طريقة الحجز).',
            '{{sample}} Tell your story: who you are, where you operate and why guests choose you. Write only real facts (how long you have operated, places, how to book).',
        ],
        'cta_text' => ['{{sample}} ابعتلنا على واتساب واحجز مكانك', '{{sample}} Message us on WhatsApp to reserve your spot'],
    ],
    'items' => [
        [
            'slug' => 'sample-city-highlights',
            'name' => ['{{sample}} جولة معالم المدينة', '{{sample}} City highlights tour'],
            'short_description' => ['{{sample}} جولة نصف يوم على أهم المعالم. وصّف هنا خط السير الحقيقي بتاعك.', '{{sample}} A half-day tour of the main sights. Describe your real route here.'],
            'duration' => ['{{sample}} اكتب المدة', '{{sample}} Add the duration'],
            'group_size' => ['{{sample}} اكتب حجم المجموعة', '{{sample}} Add the group size'],
        ],
        [
            'slug' => 'sample-sea-day',
            'name' => ['{{sample}} يوم بحر', '{{sample}} Sea day trip'],
            'short_description' => ['{{sample}} يوم على المركب أو الشاطئ. اكتب هنا المكان ومواعيد التحرك الحقيقية.', '{{sample}} A day on the boat or beach. Add your real location and departure details.'],
            'duration' => ['{{sample}} اكتب المدة', '{{sample}} Add the duration'],
            'group_size' => ['{{sample}} اكتب حجم المجموعة', '{{sample}} Add the group size'],
        ],
        [
            'slug' => 'sample-countryside-day',
            'name' => ['{{sample}} يوم في الريف والطبيعة', '{{sample}} Countryside and nature day'],
            'short_description' => ['{{sample}} رحلة هادية بعيد عن الزحمة. وصّف النشاطات اللي بتقدمها فعلًا.', '{{sample}} A calm day away from the crowds. Describe the activities you really offer.'],
            'duration' => ['{{sample}} اكتب المدة', '{{sample}} Add the duration'],
            'group_size' => ['{{sample}} اكتب حجم المجموعة', '{{sample}} Add the group size'],
        ],
    ],
    'faq' => [
        [['إزاي أحجز رحلة؟', 'How do I book a trip?'], ['ابعتلنا على واتساب أو من نموذج الحجز في صفحة الرحلة، وهنرد عليك ونأكد معاك التفاصيل.', 'Message us on WhatsApp or use the booking form on the trip page and we will reply to confirm the details.']],
        [['إيه المواعيد المتاحة؟', 'Which dates are available?'], ['المواعيد المتاحة بتظهر في صفحة كل رحلة. لو التاريخ اللي عايزه مش موجود كلمنا.', 'Available dates are shown on each trip page. If your date is not listed, contact us.']],
        [['الدفع بيتم إزاي؟', 'How does payment work?'], ['بنأكد معاك طرق الدفع المتاحة وقت تأكيد الحجز.', 'We confirm the available payment methods when we confirm your booking.']],
        [['لو غيرت خطتي؟', 'What if my plans change?'], ['كلمنا في أقرب وقت ونشوف مع بعض أحسن حل حسب سياسة الإلغاء المكتوبة في الموقع.', 'Contact us as early as possible and we will find the best option under the cancellation policy shown on the site.']],
        [['أتواصل معاكم إزاي؟', 'How can I contact you?'], ['من صفحة التواصل: واتساب أو تليفون أو إيميل.', 'Use the contact page: WhatsApp, phone or email.']],
    ],
    'blog' => [
        [['أحسن وقت لرحلات اليوم الواحد في وجهتك', 'The best time for day trips in your destination'], ['مواسم وطقس وزحمة', 'Seasons, weather and crowds']],
        [['إيه تلبس وتشيل في رحلة يوم واحد', 'What to wear and pack for a day trip'], ['قائمة تحضير عملية', 'A practical packing list']],
        [['3 أماكن مش مشهورة تستاهل الزيارة', 'Three lesser-known places worth a visit'], ['أماكن من تجربتك الحقيقية', 'Places from your own experience']],
        [['رحلة يوم واحد مع الأطفال: نصايح', 'Day trips with kids: tips'], ['راحة وأمان وتسلية', 'Comfort, safety and fun']],
        [['إزاي تختار منظّم رحلات؟', 'How to choose a trip operator'], ['أسئلة تسألها قبل ما تحجز', 'Questions to ask before you book']],
        [['أحسن الصور اللي تقدر تصورها في رحلتك', 'Photo spots to look for on your trip'], ['زوايا وأوقات إضاءة', 'Angles and lighting times']],
        [['أكل محلي لازم تجربه في رحلتك', 'Local food to try on your trip'], ['أكلات من منطقتك', 'Dishes from your area']],
        [['أسئلة بنتسأل عليها قبل أي رحلة', 'Questions we get before every trip'], ['تجميع الأسئلة الشائعة من عملائك', 'Round up real customer questions']],
    ],
    'social' => [
        ['صورة من آخر رحلة + سؤال: إنت أحسن مكان زرته في يوم واحد كان إيه؟', 'A photo from your latest trip plus a question: what is the best place you visited in a single day?'],
        ['قائمة تحضير للرحلة: 5 حاجات متنساهاش في شنطتك.', 'Trip packing checklist: 5 things not to forget.'],
        ['فيديو قصير من وراء الكواليس: تجهيز الرحلة الصبح.', 'Short behind-the-scenes video: getting a trip ready in the morning.'],
        ['رأي عميل (بعد إذنه) عن رحلة عملها معاكم.', 'A guest quote (with their permission) about a trip with you.'],
        ['سؤال وجواب: أكتر سؤال بيتسأل قبل الحجز.', 'Q&A: the most common question before booking.'],
        ['نصيحة اليوم: أحسن وقت تطلع فيه رحلتك عشان تتجنب الزحمة.', 'Tip of the day: the best time to go to avoid crowds.'],
        ['إعلان المواعيد المتاحة الأسبوع الجاي.', 'Announcing next week’s available dates.'],
        ['تعريف بفريقك: مين اللي هيكون معاك في الرحلة.', 'Meet your team: who will be with you on the trip.'],
    ],
    'review_request' => [
        'أهلاً {name} 🌿 شكراً إنك كنت معانا في الرحلة! لو استمتعت، ممكن تسيب لنا تقييم قصير هنا: {link} . رأيك بيساعد ناس تانية تختار.',
        'Hi {name} 🌿 thank you for joining our trip! If you enjoyed it, would you leave us a short review here: {link} . It really helps other travellers choose.',
    ],
    'owner_tips' => [
        ['ارفع صورك الحقيقية للرحلات من لوحة الموقع.', 'Upload your own real trip photos from the site dashboard.'],
        ['حط السعر بعد ما تعدّل الرحلة: الحجز الأونلاين بيشتغل بس لما يكون فيه سعر.', 'Set the price after you edit a trip: online booking only works once a price is set.'],
    ],
];
