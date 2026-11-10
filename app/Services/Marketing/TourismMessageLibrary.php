<?php

/**
 * Tourfecto - مكتبة رسائل التواصل السياحية الجاهزة (إيميل + واتساب).
 *
 * إيميل: قوالب بنفس صيغة EmailTemplateEditorService::catalog() (بلوكات)، فبتظهر في
 *        معرض القوالب وتتنسخ بـ createFromCatalog من غير أي كود إضافي.
 * واتساب: قوالب MARKETING جاهزة للتسجيل عند Meta عبر create-template. كل قالب:
 *        فيه "STOP" (شرط المنصة)، والمتغيرات مش في أول/آخر النص، وعيّنة لكل متغير،
 *        والدعوة لاتخاذ إجراء = "ابعتلنا كلمة" عشان العميل يرد ويفتح شباك الـ24 ساعة.
 *
 * مفيش أسعار ولا تواريخ ثابتة: كل رقم/ميعاد بيتكتب وقت الإرسال.
 */
final class TourismMessageLibrary
{
    public const PLACEHOLDER_URL = 'https://example.com';

    public static function emailCategories(): array
    {
        return [
            'trip_promo' => 'عروض الرحلات',
            'trip_followup' => 'متابعة الاستفسارات',
            'trip_journey' => 'قبل وبعد الرحلة',
            'trip_loyalty' => 'ولاء وإعادة تنشيط',
        ];
    }

    /** @return array<string,array> بنفس شكل catalog() في EmailTemplateEditorService */
    public static function emailTemplates(): array
    {
        $sp = static fn(string $h = '24') => ['type' => 'spacer', 'height' => $h];
        $h1 = static fn(string $t) => ['type' => 'heading', 'text' => $t, 'level' => 'h1', 'align' => 'center'];
        $h2 = static fn(string $t) => ['type' => 'heading', 'text' => $t, 'level' => 'h2', 'align' => 'right'];
        $p = static fn(string $t, string $style = '') => ['type' => 'text', 'content' => '<p' . ($style ? ' style="' . $style . '"' : '') . '>' . $t . '</p>'];
        $btn = static fn(string $t, string $bg = '#2563eb') => ['type' => 'button', 'text' => $t, 'url' => self::PLACEHOLDER_URL, 'bg' => $bg, 'color' => '#ffffff'];
        $note = 'text-align:center;font-size:13px;color:#6b7280;';

        return [
            'trip_early_bird' => [
                'name' => 'حجز مبكر لرحلة',
                'category' => 'trip_promo',
                'subject' => '{{first_name}}، الحجز المبكر اتفتح 🌴',
                'description' => 'إعلان فتح الحجز المبكر لرحلة جديدة بميزة واضحة وزر حجز.',
                'blocks' => [
                    $sp('28'), $h1('الحجز المبكر اتفتح'),
                    $p('أهلًا {{first_name}}، فتحنا الحجز لرحلتنا الجاية، والأماكن بتتحجز بالترتيب. اللي بيحجز بدري بياخد أحسن سعر وأحسن اختيار للمواعيد.', 'text-align:center;'),
                    ['type' => 'columns', 'left_title' => 'إيه اللي هتاخده', 'left_text' => 'برنامج واضح، وإقامة ومواصلات مظبوطة، ومرشد معاك طول الرحلة.',
                        'right_title' => 'ليه تحجز دلوقتي', 'right_text' => 'سعر الحجز المبكر وأماكن محدودة. اكتب هنا الخصم والمدة بالظبط.'],
                    $btn('شوف التفاصيل واحجز'),
                    $p('عندك سؤال قبل ما تحجز؟ ردّ على الإيميل ده وهنرد عليك.', $note),
                    $sp(),
                ],
            ],
            'trip_last_seats' => [
                'name' => 'آخر مقاعد متاحة',
                'category' => 'trip_promo',
                'subject' => 'فاضل كام مقعد بس على الرحلة 🔥',
                'description' => 'رسالة استعجال صادقة لرحلة قاربت تكمل، بدون وعود مبالغ فيها.',
                'blocks' => [
                    $sp('28'), $h1('آخر المقاعد'),
                    $p('{{first_name}}، الرحلة قربت تكمل. اكتب هنا عدد المقاعد المتبقي الحقيقي وميعاد الحجز الأخير.', 'text-align:center;'),
                    $p('لو ناوي تيجي معانا، ثبّت مكانك دلوقتي. بعد ما المقاعد تخلص ممكن نضيفك على قائمة الانتظار بس.', 'text-align:center;'),
                    $btn('احجز مكانك', '#dc2626'),
                    $p('بنقولك الأرقام الحقيقية دايمًا، ومش بنعمل ضغط وهمي.', $note),
                    $sp(),
                ],
            ],
            'trip_inquiry_followup' => [
                'name' => 'متابعة استفسار عن رحلة',
                'category' => 'trip_followup',
                'subject' => '{{first_name}}، لسه مهتم بالرحلة؟',
                'description' => 'متابعة لطيفة لشخص سأل عن رحلة ولسه ما حجزش.',
                'blocks' => [
                    $sp(), $h2('أهلًا {{first_name}} 👋'),
                    $p('كنت سألتنا عن رحلتنا، وحبينا نطمن لو محتاج أي توضيح: البرنامج، السعر، المواعيد، أو طريقة الدفع.'),
                    $p('لو مش متأكد من حاجة، ردّ على الإيميل ده بسؤالك وهنجاوبك بسرعة.'),
                    $btn('كمّل الحجز'),
                    $p('ولو غيّرت رأيك، مفيش مشكلة خالص. اضغط إلغاء الاشتراك تحت وهنوقف الرسائل.', $note),
                    $sp(),
                ],
            ],
            'trip_pre_departure' => [
                'name' => 'قبل السفر: تجهيزات الرحلة',
                'category' => 'trip_journey',
                'subject' => '{{first_name}}، كل اللي محتاجه قبل رحلتنا ✈️',
                'description' => 'قايمة تجهيزات وتعليمات قبل الرحلة بيومين، بتقلل الأسئلة والمشاكل.',
                'blocks' => [
                    $sp(), $h2('رحلتنا قربت!'),
                    $p('أهلًا {{first_name}}، عشان رحلتك تبدأ مريحة، دي أهم حاجات تجهّزها:'),
                    $p('<ul><li>البطاقة أو جواز السفر ساري المفعول</li><li>ملابس مناسبة للطقس وحذاء مريح</li><li>شاحن وباور بانك</li><li>نسخة من تأكيد الحجز على موبايلك</li></ul>'),
                    $p('<b>ميعاد ومكان التجمع:</b> اكتبهم هنا بالظبط، ومعاهم رقم المسؤول عن الرحلة.'),
                    $btn('افتح تفاصيل حجزي', '#059669'),
                    $sp(),
                ],
            ],
            'trip_post_review' => [
                'name' => 'بعد الرحلة: رأيك وتقييمك',
                'category' => 'trip_journey',
                'subject' => '{{first_name}}، رجعت بالسلامة؟ رأيك يهمنا 🙏',
                'description' => 'طلب تقييم بعد الرحلة مع دعوة خفيفة للرحلة الجاية.',
                'blocks' => [
                    $sp(), $h2('شكرًا إنك كنت معانا'),
                    $p('{{first_name}}، نتمنى الرحلة تكون عجبتك. رأيك بيساعدنا نتحسن، وبيساعد مسافرين تانيين يختاروا بثقة.'),
                    $btn('اكتب تقييمك (دقيقة واحدة)', '#f59e0b'),
                    ['type' => 'divider', 'color' => '#e5e7eb', 'thickness' => '1'],
                    $p('لو حابب تعمل رحلة تانية، ردّ علينا وهنقترح عليك أنسب رحلة حسب اللي عجبك.'),
                    $sp(),
                ],
            ],
            'trip_season_offer' => [
                'name' => 'عروض الموسم',
                'category' => 'trip_promo',
                'subject' => 'رحلات {{campaign_name}} جاهزة ليك 🌞',
                'description' => 'عرض رحلتين للموسم (صيف/شتا/أعياد) بكروت جنب بعض.',
                'blocks' => [
                    $sp('28'), $h1('عروض الموسم'),
                    $p('أهلًا {{first_name}}، جهزنا لك أحسن رحلتين للموسم ده.', 'text-align:center;'),
                    ['type' => 'columns', 'left_title' => 'الرحلة الأولى', 'left_text' => 'اكتب الوجهة والمدة وأهم ميزة.', 'left_button' => 'التفاصيل', 'left_url' => self::PLACEHOLDER_URL,
                        'right_title' => 'الرحلة التانية', 'right_text' => 'اكتب الوجهة والمدة وأهم ميزة.', 'right_button' => 'التفاصيل', 'right_url' => self::PLACEHOLDER_URL],
                    $p('الأماكن محدودة، والحجز بيتم بالترتيب.', $note),
                    $sp(),
                ],
            ],
            'trip_winback' => [
                'name' => 'وحشتنا (إعادة تنشيط)',
                'category' => 'trip_loyalty',
                'subject' => '{{first_name}}، وحشتنا رحلاتك معانا',
                'description' => 'رسالة لعميل قديم من فترة ما حجزش، بدون ضغط.',
                'blocks' => [
                    $sp(), $h2('بقالنا فترة ما اتقابلناش'),
                    $p('أهلًا {{first_name}}، جهزنا رحلات جديدة ممكن تعجبك. ولو حابب نقترح عليك رحلة على مزاجك، ردّ علينا وقولنا بتحب إيه.'),
                    $btn('شوف الرحلات الجديدة'),
                    $sp(),
                ],
            ],
            'trip_referral' => [
                'name' => 'اصطحب صحابك',
                'category' => 'trip_loyalty',
                'subject' => 'الرحلة أحلى مع صحابك، {{first_name}} 🎒',
                'description' => 'دعوة لعميل راضي يجيب أصحابه، بمكافأة تحددها أنت.',
                'blocks' => [
                    $sp(), $h1('الرحلة أحلى بصحابك'),
                    $p('{{first_name}}، لو حابب تعمل رحلة مع أصحابك أو عيلتك، ابعتلنا عددكم وهنظبط لكم عرض جماعي.', 'text-align:center;'),
                    $p('اكتب هنا المكافأة اللي هتقدمها (خصم أو ميزة) بوضوح وبشروطها.', 'text-align:center;'),
                    $btn('ابعت لنا عدد المسافرين', '#7c3aed'),
                    $sp(),
                ],
            ],
        ];
    }

    /**
     * قوالب واتساب MARKETING جاهزة. body/examples متوافقين مع createTemplate().
     * @return array<string,array>
     */
    public static function whatsappTemplates(): array
    {
        return [
            'tf_mkt_early_bird' => [
                'title' => 'حجز مبكر', 'goal' => 'فتح رحلة جديدة للحجز', 'language' => 'ar',
                'body' => "أهلًا {{1}} 👋\nفتحنا الحجز المبكر لرحلة {{2}}، والأماكن محدودة.\nابعتلنا كلمة \"تفاصيل\" وهنرد عليك بالبرنامج والسعر فورًا.\nلإيقاف الرسائل ابعت STOP",
                'examples' => ['أحمد', 'شرم الشيخ'],
                'tip' => 'ابعته الصبح أو بعد 6 مساءً. الرد بكلمة "تفاصيل" بيفتح لك شباك 24 ساعة لرسايل حرّة.',
            ],
            'tf_mkt_last_seats' => [
                'title' => 'آخر مقاعد', 'goal' => 'استعجال صادق قبل اكتمال الرحلة', 'language' => 'ar',
                'body' => "أهلًا {{1}}\nفاضل {{2}} مقاعد بس على رحلة {{3}}.\nلو حابب تثبّت مكانك ابعتلنا كلمة \"احجز\".\nلإيقاف الرسائل ابعت STOP",
                'examples' => ['سارة', '4', 'الأقصر وأسوان'],
                'tip' => 'استخدمه بس لما العدد المتبقي حقيقي. Meta بتراجع الشكاوى.',
            ],
            'tf_mkt_inquiry_followup' => [
                'title' => 'متابعة استفسار', 'goal' => 'استرجاع شخص سأل ولم يحجز', 'language' => 'ar',
                'body' => "أهلًا {{1}} 👋\nكنت سألتنا عن رحلة {{2}}، ولسه عندنا أماكن.\nلو محتاج توضيح في البرنامج أو الدفع ردّ علينا بسؤالك.\nلإيقاف الرسائل ابعت STOP",
                'examples' => ['محمد', 'دهب'],
                'tip' => 'ابعته بعد 1 إلى 3 أيام من الاستفسار، ولمرة واحدة فقط لكل شخص.',
            ],
            'tf_mkt_post_trip' => [
                'title' => 'بعد الرحلة', 'goal' => 'طلب رأي ورحلة جاية', 'language' => 'ar',
                'body' => "أهلًا {{1}}، رجعت بالسلامة من رحلة {{2}}؟ 🙏\nرأيك يهمنا جدًا. ردّ علينا بتقييمك من 1 لـ 5.\nولو حابب نقترح عليك رحلتك الجاية ابعت \"رحلة\".\nلإيقاف الرسائل ابعت STOP",
                'examples' => ['منى', 'الجونة'],
                'tip' => 'ابعته بعد الرحلة بيوم أو اتنين. للعملاء اللي حجزوا فعلًا بس.',
            ],
            'tf_mkt_winback' => [
                'title' => 'وحشتنا', 'goal' => 'إعادة تنشيط عميل قديم', 'language' => 'ar',
                'body' => "أهلًا {{1}} 👋\nبقالنا فترة ما اتقابلناش. جهزنا رحلات جديدة ممكن تعجبك.\nابعتلنا كلمة \"عروض\" وهنقترح عليك رحلة على مزاجك.\nلإيقاف الرسائل ابعت STOP",
                'examples' => ['خالد'],
                'tip' => 'للعملاء اللي آخر حجز ليهم من 6 شهور أو أكتر.',
            ],
            'tf_mkt_season' => [
                'title' => 'عروض الموسم', 'goal' => 'ترويج رحلات موسمية', 'language' => 'ar',
                'body' => "أهلًا {{1}}\nرحلات {{2}} جاهزة ليك، وبعدد أماكن محدود.\nابعتلنا كلمة \"الموسم\" وهنبعتلك الاختيارات المتاحة.\nلإيقاف الرسائل ابعت STOP",
                'examples' => ['هبة', 'الصيف'],
                'tip' => 'اعمله قبل الموسم بـ 3 إلى 4 أسابيع.',
            ],
            'tf_mkt_group' => [
                'title' => 'رحلات جماعية', 'goal' => 'استهداف العيل والشلل', 'language' => 'ar',
                'body' => "أهلًا {{1}} 👋\nلو بتفكر تعمل رحلة مع عيلتك أو أصحابك، عندنا عروض جماعية.\nابعتلنا عدد المسافرين وهنظبط لك عرض مناسب.\nلإيقاف الرسائل ابعت STOP",
                'examples' => ['ياسر'],
                'tip' => 'مناسب قبل الأعياد والإجازات.',
            ],
            'tf_mkt_early_bird_en' => [
                'title' => 'Early bird (English)', 'goal' => 'Open a new trip for booking', 'language' => 'en',
                'body' => "Hi {{1}} 👋\nBooking is now open for our {{2}} trip, with limited seats.\nReply \"details\" and we will send you the program and price right away.\nReply STOP to opt out",
                'examples' => ['Anna', 'Luxor'],
                'tip' => 'For international guests. Reply keyword opens the 24-hour window.',
            ],
        ];
    }

    /** هل الـ HTML فيه روابط placeholder لازم تتغير قبل الإرسال؟ */
    public static function hasPlaceholderLinks(string $html): bool
    {
        return stripos($html, self::PLACEHOLDER_URL) !== false;
    }
}
