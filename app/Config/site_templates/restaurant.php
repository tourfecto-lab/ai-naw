<?php

/** قالب: مطعم - version 1. بيشتغل على محرك الرحلات (tours) كحجوزات تجارب/طاولات. من غير قوائم أسعار أو أطباق مخترعة. */
return [
    'key' => 'restaurant',
    'version' => 1,
    'icon' => '🍽️',
    'business_type' => 'restaurant',
    'niche_key' => 'tours',
    'industry' => 'tours',
    'currency_hint' => 'EGP',
    'name' => ['مطعم', 'Restaurant'],
    'summary' => [
        'موقع لمطعم أو كافيه: حجز طاولة، مناسبات خاصة، وتجارب أكل. 3 خدمات نموذجية وأسئلة شائعة.',
        'A site for a restaurant or cafe: table reservations, private events and dining experiences. 3 sample services and FAQ.',
    ],
    'pages' => [
        ['home', ['الرئيسية', 'Home']],
        ['trips', ['الحجز والتجارب', 'Reservations and experiences']],
        ['about', ['عن المطعم', 'About']],
        ['contact', ['تواصل معنا', 'Contact']],
        ['faq', ['أسئلة شائعة', 'FAQ']],
    ],
    'site' => [
        'business_name' => ['{{sample}} اسم مطعمك', '{{sample}} Your restaurant name'],
        'tagline' => ['{{sample}} أكل بيتحب وقعدة تستاهل', '{{sample}} Food worth coming back for'],
        'hero_headline' => ['{{sample}} احجز طاولتك واستمتع بالأكل', '{{sample}} Reserve your table and enjoy the food'],
        'hero_subtext' => [
            '{{sample}} اكتب جملتين عن نوع أكلك وجو المكان. الخدمات تحت أمثلة، وكل الأطباق والمواعيد لازم تكتبها بنفسك.',
            '{{sample}} Write two sentences about your food and the atmosphere. The services below are examples; add your own dishes and hours.',
        ],
        'about_title' => ['عن المطعم', 'About the restaurant'],
        'about_text' => [
            '{{sample}} احكي قصة المطعم: الأكل، الفريق، وإيه اللي بيميز المكان. اكتب الحقائق الحقيقية بس.',
            '{{sample}} Tell the story of the restaurant: the food, the team and what makes it special. Write only real facts.',
        ],
        'cta_text' => ['{{sample}} ابعتلنا على واتساب واحجز طاولتك', '{{sample}} Message us on WhatsApp to reserve your table'],
    ],
    'items' => [
        [
            'slug' => 'sample-table-reservation',
            'name' => ['{{sample}} حجز طاولة', '{{sample}} Table reservation'],
            'short_description' => ['{{sample}} احجز طاولة لعيلتك أو أصحابك. اكتب هنا مواعيد الشغل وسياسة الحجز الحقيقية.', '{{sample}} Reserve a table for family or friends. Add your real opening hours and booking policy.'],
            'duration' => ['{{sample}} اكتب مدة الحجز', '{{sample}} Add the booking length'],
            'group_size' => ['{{sample}} اكتب عدد الأفراد', '{{sample}} Add the party size'],
        ],
        [
            'slug' => 'sample-private-event',
            'name' => ['{{sample}} مناسبة خاصة', '{{sample}} Private event'],
            'short_description' => ['{{sample}} عيد ميلاد أو اجتماع. وصّف المساحة والخدمة اللي بتقدمها فعلًا.', '{{sample}} A birthday or meeting. Describe the space and service you really offer.'],
            'duration' => ['{{sample}} اكتب المدة', '{{sample}} Add the duration'],
            'group_size' => ['{{sample}} اكتب عدد الأفراد', '{{sample}} Add the party size'],
        ],
        [
            'slug' => 'sample-tasting-experience',
            'name' => ['{{sample}} تجربة تذوّق', '{{sample}} Tasting experience'],
            'short_description' => ['{{sample}} تجربة أكل مميزة. اكتب هنا محتوى التجربة الحقيقي.', '{{sample}} A special dining experience. Add the real content of the experience here.'],
            'duration' => ['{{sample}} اكتب المدة', '{{sample}} Add the duration'],
            'group_size' => ['{{sample}} اكتب عدد الأفراد', '{{sample}} Add the party size'],
        ],
    ],
    'faq' => [
        [['إزاي أحجز طاولة؟', 'How do I reserve a table?'], ['ابعتلنا اليوم والوقت وعدد الأفراد على واتساب أو من نموذج الحجز وهنأكد معاك.', 'Send us the day, time and number of guests on WhatsApp or through the booking form and we will confirm.']],
        [['مواعيد الشغل؟', 'What are your opening hours?'], ['مواعيد الشغل بتتأكد معاك وقت الحجز وموجودة في صفحة التواصل.', 'Opening hours are confirmed when you book and shown on the contact page.']],
        [['فيه أكل لحساسية أو نظام معين؟', 'Do you cater for allergies or special diets?'], ['قولنا احتياجاتك وقت الحجز وهنوضحلك المتاح.', 'Tell us your needs when booking and we will explain what is available.']],
        [['الدفع بيتم إزاي؟', 'How does payment work?'], ['بنأكد معاك طرق الدفع المتاحة وقت الحجز.', 'We confirm the available payment methods when you book.']],
        [['أتواصل معاكم إزاي؟', 'How can I contact you?'], ['من صفحة التواصل: واتساب أو تليفون أو إيميل.', 'Use the contact page: WhatsApp, phone or email.']],
    ],
    'blog' => [
        [['قصة أطباقنا: من فين بنجيب الفكرة', 'The story behind our dishes'], ['حكاية من مطبخك الحقيقي', 'A story from your real kitchen']],
        [['إزاي تحجز طاولة لمناسبة عائلية', 'How to book a table for a family occasion'], ['نصايح للتنظيم', 'Planning tips']],
        [['أحسن وقت تيجي فيه تتجنب الزحمة', 'The best time to come and avoid the rush'], ['من خبرة شغلك', 'From your experience']],
        [['أكلات المواسم', 'Seasonal dishes'], ['اللي بتقدمه في كل موسم', 'What you serve through the seasons']],
        [['سر طبق بيحبه الزباين', 'The secret behind a guest favourite'], ['وراء الكواليس', 'Behind the scenes']],
        [['نصايح لتنظيم عيد ميلاد في مطعم', 'Tips for hosting a birthday at a restaurant'], ['خطوات عملية', 'Practical steps']],
        [['أكل صحي بدون ما تضحي بالطعم', 'Eating well without losing flavour'], ['خيارات من منيو حقيقي', 'Options from your real menu']],
        [['أسئلة بنتسأل عليها قبل الحجز', 'Questions we get before booking'], ['من رسائل الزباين', 'From guest messages']],
    ],
    'social' => [
        ['صورة طبق من الأكتر طلبًا مع سؤال: إنت بتحب إيه عندنا؟', 'A photo of a popular dish with a question: what do you love here?'],
        ['فيديو قصير للمطبخ وهو بيحضّر طلب.', 'A short kitchen video preparing an order.'],
        ['تعريف بالشيف أو الفريق.', 'Meet the chef or the team.'],
        ['رأي زبون حقيقي (بإذنه).', 'A real guest quote (with permission).'],
        ['سؤال وجواب: إزاي أحجز طاولة؟', 'Q&A: how do I reserve a table?'],
        ['نصيحة: أحسن وقت تيجي فيه للهدوء.', 'Tip: the best time to come for a quieter visit.'],
        ['إعلان عن طبق أو تجربة جديدة (بعد ما تأكد التفاصيل).', 'Announce a new dish or experience (once details are confirmed).'],
        ['صورة المكان قبل الفتح مع كلمة ترحيب.', 'A photo of the place before opening with a welcome note.'],
    ],
    'review_request' => [
        'أهلاً {name} 🍽️ شكراً إنك زرتنا! لو استمتعت بالأكل، ممكن تسيب لنا تقييم قصير هنا: {link} . رأيك بيفرق معانا.',
        'Hi {name} 🍽️ thank you for visiting! If you enjoyed the meal, would you leave a short review here: {link} . Your opinion means a lot to us.',
    ],
    'owner_tips' => [
        ['اكتب أطباقك ومواعيدك بنفسك: القالب ما بيحطش منيو ولا أسعار.', 'Write your dishes and hours yourself: the template adds no menu or prices.'],
        ['حط السعر لو عايز دفع أونلاين مقدّم: من غير سعر الطلب بيوصلك كاستفسار.', 'Set a price if you want online prepayment: without one, requests reach you as enquiries.'],
    ],
];
