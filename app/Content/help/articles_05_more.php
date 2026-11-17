<?php
return [
    [
        'slug' => 'knowledge-base', 'service' => 'chat', 'version' => 1, 'screen' => '/knowledge-base', 'related' => ['chat-assistant-bot'],
        'keywords' => ['معرفة', 'معلومات', 'اسئلة', 'knowledge', 'faq', 'answers', 'bot training'],
        'ar' => ['title' => 'قاعدة المعرفة: علّم البوت عن شغلك', 'tldr' => 'اكتب في «قاعدة المعرفة» أسعارك ومواعيدك وسياساتك وأسئلة العملاء المتكررة، والبوت بيرد منها بس.',
            'steps' => ['افتح «قاعدة المعرفة».', 'اضغط «إضافة» واكتب السؤال والإجابة بوضوح.', 'ضيف: الأسعار، مكان التجمع، سياسة الإلغاء، إيه المشمول.', 'احفظ وجرّب سؤال من محادثة تجريبية.'],
            'tips' => ['اكتب إجابات قصيرة ومحددة.', 'حدّثها لما الأسعار تتغير.']],
        'en' => ['title' => 'Knowledge base: teach the bot about your business', 'tldr' => 'Write your prices, hours, policies and common customer questions in Knowledge base and the bot answers from it only.',
            'steps' => ['Open Knowledge base.', 'Press Add and write the question and a clear answer.', 'Add: prices, meeting point, cancellation policy, what is included.', 'Save and test with a trial conversation.'],
            'tips' => ['Keep answers short and specific.', 'Update when prices change.']],
    ],
    [
        'slug' => 'google-business', 'service' => 'reputation', 'version' => 1, 'screen' => '/gbp-content', 'related' => ['integrations-connect', 'reviews-requests'],
        'keywords' => ['جوجل بيزنس', 'خرائط', 'ملف النشاط', 'google business', 'maps', 'gbp', 'profile', 'local'],
        'ar' => ['title' => 'ملف نشاطك على خرائط جوجل (Google Business)', 'tldr' => 'اربط ملف النشاط من «الربط» وبعدها من «محتوى Google Business» تنشر عروض وصور وترد على التقييمات.',
            'steps' => ['اربط Google Business من «الربط والتكاملات».', 'اختار الملف الصح لو عندك أكتر من فرع.', 'افتح «Google Business» وشوف الاقتراحات.', 'انشر عرض أو صورة جديدة كل أسبوع.'],
            'tips' => ['استخدم نفس حساب جوجل اللي مالك الملف.']],
        'en' => ['title' => 'Your Google Business profile', 'tldr' => 'Connect the profile in Integrations, then in Google Business post offers and photos and reply to reviews.',
            'steps' => ['Connect Google Business in Integrations.', 'Pick the right profile if you have several branches.', 'Open Google Business and read the suggestions.', 'Post a new offer or photo every week.'],
            'tips' => ['Use the Google account that owns the profile.']],
    ],
    [
        'slug' => 'wallet-topup', 'service' => 'billing', 'version' => 1, 'screen' => '/subscription', 'related' => ['usage-quota', 'plans-billing'],
        'keywords' => ['محفظة', 'شحن', 'رصيد', 'wallet', 'top up', 'balance', 'credit', 'دفع'],
        'ar' => ['title' => 'شحن المحفظة', 'tldr' => 'المحفظة بتغطي الاستخدام بعد ما حصة الباقة تخلص؛ اشحنها من «الاشتراك» بالكارت وهتشوف الرصيد فورًا.',
            'steps' => ['افتح «الاشتراك» وروح لقسم المحفظة.', 'اكتب المبلغ واضغط «شحن».', 'أكمل الدفع في صفحة الدفع الآمنة.', 'ارجع للمنصة وراجع الرصيد وحركة المحفظة.'],
            'tips' => ['لو الرصيد ماظهرش بعد 10 دقايق افتح تذكرة بتاريخ ومبلغ العملية.']],
        'en' => ['title' => 'Top up the wallet', 'tldr' => 'The wallet covers usage after the plan allowance ends; top it up from Subscription by card and the balance appears right away.',
            'steps' => ['Open Subscription and go to the Wallet section.', 'Enter the amount and press Top up.', 'Complete payment on the secure payment page.', 'Return to the platform and check the balance and history.'],
            'tips' => ['If the balance does not show after 10 minutes open a ticket with the date and amount.']],
    ],
];
