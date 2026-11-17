<?php

/**
 * Tourfecto - معرض الوصفات الجاهزة (10 أتمتات بتتشغّل بضغطة)
 *
 * كل وصفة = حدث (trigger) + إجراء أو اتنين من: email / task / tag / notify.
 * مفيش أي إجراء بيبعت واتساب/ماسنجر/إنستجرام أو بينشر على Meta/Google (مقفولين لحد ما المراجعات تخلص).
 * الإيميل 'marketing' => true معناه إنه لازم يكون المستلم مشترك فعلًا (مش بس عنده إيميل).
 * كل نص قابل للتعديل (عربي/إنجليزي)، والتعديل بيتحفظ في automation_recipes.content_json.
 */
class AutomationRecipeCatalog
{
    public const VARIABLES = [
        '{{first_name}}' => ['ar' => 'الاسم الأول', 'en' => 'First name'],
        '{{company_name}}' => ['ar' => 'اسم شركتك', 'en' => 'Your company'],
        '{{trip_name}}' => ['ar' => 'اسم الرحلة', 'en' => 'Trip name'],
        '{{trip_date}}' => ['ar' => 'تاريخ الرحلة', 'en' => 'Trip date'],
        '{{booking_reference}}' => ['ar' => 'مرجع الحجز', 'en' => 'Booking reference'],
        '{{pay_url}}' => ['ar' => 'رابط الدفع', 'en' => 'Payment link'],
        '{{review_url}}' => ['ar' => 'رابط التقييم', 'en' => 'Review link'],
        '{{resume_url}}' => ['ar' => 'رابط إكمال الحجز', 'en' => 'Resume-booking link'],
    ];

    public static function button(string $url, string $label): string
    {
        return '<p style="text-align:center;margin:24px 0;"><a href="' . $url . '" style="display:inline-block;padding:12px 28px;background:#2563eb;color:#ffffff;text-decoration:none;border-radius:8px;font-weight:bold;">' . $label . '</a></p>';
    }

    public static function all(): array
    {
        return [
            'new_lead' => [
                'icon' => 'user-plus', 'trigger' => 'lead.created',
                'name' => ['ar' => 'عميل محتمل جديد: شكر + مهمة متابعة', 'en' => 'New lead: thank-you + follow-up task'],
                'desc' => ['ar' => 'أول ما عميل محتمل يتسجّل يوصله إيميل شكر، وتتعمل لك مهمة متابعة بكرة.', 'en' => 'A new lead gets a thank-you email and a follow-up task is created for tomorrow.'],
                'actions' => [['type' => 'email', 'marketing' => false], ['type' => 'task']],
                'email' => [
                    'ar' => ['subject' => 'شكرًا {{first_name}} على تواصلك مع {{company_name}}', 'body' => '<p>أهلًا {{first_name}}،</p><p>شكرًا إنك تواصلت مع {{company_name}}. استلمنا طلبك وهنرجعلك قريب جدًا.</p><p>لو عندك أي تفاصيل تحب تضيفها، ردّ على الرسالة دي.</p>'],
                    'en' => ['subject' => 'Thank you {{first_name}} for contacting {{company_name}}', 'body' => '<p>Hi {{first_name}},</p><p>Thanks for getting in touch with {{company_name}}. We received your request and will get back to you very soon.</p><p>If you want to add any details, just reply to this email.</p>'],
                ],
                'task' => [
                    'ar' => ['title' => 'تابع مع {{name}} (عميل محتمل جديد)', 'desc' => 'عميل محتمل جديد اتسجّل أمس. كلّمه وافهم احتياجه.'],
                    'en' => ['title' => 'Follow up with {{name}} (new lead)', 'desc' => 'A new lead came in yesterday. Reach out and learn what they need.'],
                    'due_days' => 1, 'priority' => 'high',
                ],
            ],
            'lead_no_reply' => [
                'icon' => 'clock', 'trigger' => 'lead.no_reply_3d',
                'name' => ['ar' => 'عميل محتمل مفيش رد منه 3 أيام: مهمة تذكير', 'en' => 'Lead silent for 3 days: reminder task'],
                'desc' => ['ar' => 'لو عميل محتمل لسه جديد ومفيش أي نشاط معاه من 3 أيام، بتتعمل لك مهمة تذكير.', 'en' => 'If a lead is still new and nothing has happened for 3 days, a reminder task is created.'],
                'actions' => [['type' => 'task']],
                'task' => [
                    'ar' => ['title' => 'مفيش رد من {{name}} من 3 أيام: كلّمه تاني', 'desc' => 'مفيش أي تواصل أو ملاحظة على العميل ده من 3 أيام.'],
                    'en' => ['title' => 'No reply from {{name}} for 3 days: follow up again', 'desc' => 'No contact or notes on this lead for 3 days.'],
                    'due_days' => 0, 'priority' => 'medium',
                ],
            ],
            'booking_confirmed' => [
                'icon' => 'check', 'trigger' => 'booking.confirmed',
                'name' => ['ar' => 'حجز اتأكد: إيميل تأكيد بالتفاصيل', 'en' => 'Booking confirmed: confirmation email'],
                'desc' => ['ar' => 'أول ما الحجز يتأكد، العميل بيوصله إيميل فيه تفاصيل الرحلة ومرجع الحجز.', 'en' => 'As soon as a booking is confirmed, the guest gets an email with the trip details and reference.'],
                'actions' => [['type' => 'email', 'marketing' => false]],
                'email' => [
                    'ar' => ['subject' => 'حجزك اتأكد: {{trip_name}} ({{booking_reference}})', 'body' => '<p>أهلًا {{first_name}}،</p><p>حجزك مع {{company_name}} اتأكد ✅</p><ul><li>الرحلة: <strong>{{trip_name}}</strong></li><li>التاريخ: {{trip_date}}</li><li>مرجع الحجز: {{booking_reference}}</li></ul><p>احتفظ بالرسالة دي، ولو عندك أي سؤال ردّ عليها.</p>'],
                    'en' => ['subject' => 'Your booking is confirmed: {{trip_name}} ({{booking_reference}})', 'body' => '<p>Hi {{first_name}},</p><p>Your booking with {{company_name}} is confirmed ✅</p><ul><li>Trip: <strong>{{trip_name}}</strong></li><li>Date: {{trip_date}}</li><li>Booking reference: {{booking_reference}}</li></ul><p>Keep this email, and reply to it if you have any question.</p>'],
                ],
            ],
            'payment_pending' => [
                'icon' => 'credit-card', 'trigger' => 'booking.payment_pending_24h',
                'name' => ['ar' => 'دفع معلّق 24 ساعة: تذكير برابط الدفع', 'en' => 'Payment pending 24h: payment-link reminder'],
                'desc' => ['ar' => 'لو حجز فيه رابط دفع ولسه ماتدفعش بعد 24 ساعة، العميل بيوصله تذكير بنفس الرابط.', 'en' => 'If a booking has a payment link and is still unpaid after 24 hours, the guest gets a reminder with the link.'],
                'actions' => [['type' => 'email', 'marketing' => false]],
                'email' => [
                    'ar' => ['subject' => 'فاضل خطوة واحدة لتأكيد حجزك: {{trip_name}}', 'body' => '<p>أهلًا {{first_name}}،</p><p>حجزك لرحلة <strong>{{trip_name}}</strong> يوم {{trip_date}} لسه مستني الدفع عشان يتأكد.</p>__BTN_PAY_AR__<p>لو واجهتك أي مشكلة في الدفع ردّ علينا وهنساعدك.</p>'],
                    'en' => ['subject' => 'One step left to confirm your booking: {{trip_name}}', 'body' => '<p>Hi {{first_name}},</p><p>Your booking for <strong>{{trip_name}}</strong> on {{trip_date}} is still waiting for payment to be confirmed.</p>__BTN_PAY_EN__<p>If you had any trouble paying, reply to this email and we will help.</p>'],
                ],
            ],
            'trip_tomorrow' => [
                'icon' => 'map', 'trigger' => 'booking.trip_tomorrow',
                'name' => ['ar' => 'الرحلة بكرة: إيميل نصايح', 'en' => 'Trip tomorrow: tips email'],
                'desc' => ['ar' => 'قبل الرحلة بيوم العميل بيوصله إيميل بنصايح سريعة وتفاصيل الحجز.', 'en' => 'The day before the trip the guest gets a short tips email with the booking details.'],
                'actions' => [['type' => 'email', 'marketing' => false]],
                'email' => [
                    'ar' => ['subject' => 'بكرة رحلتك: {{trip_name}} 🌴', 'body' => '<p>أهلًا {{first_name}}،</p><p>رحلتك <strong>{{trip_name}}</strong> بكرة ({{trip_date}}). نصايح سريعة:</p><ul><li>خد معاك بطاقتك/جواز السفر وتأكيد الحجز (مرجع {{booking_reference}}).</li><li>البس لبس مريح وخد مياه وواقي شمس.</li><li>وصّل في الميعاد المتفق عليه.</li></ul><p>نتمنالك رحلة جميلة!</p>'],
                    'en' => ['subject' => 'Tomorrow: {{trip_name}} 🌴', 'body' => '<p>Hi {{first_name}},</p><p>Your trip <strong>{{trip_name}}</strong> is tomorrow ({{trip_date}}). Quick tips:</p><ul><li>Bring your ID/passport and booking confirmation (ref {{booking_reference}}).</li><li>Wear comfortable clothes and bring water and sunscreen.</li><li>Arrive at the agreed meeting time.</li></ul><p>Have a wonderful trip!</p>'],
                ],
            ],
            'review_request' => [
                'icon' => 'star', 'trigger' => 'booking.trip_done_1d',
                'name' => ['ar' => 'بعد الرحلة بيوم: طلب تقييم (إيميل بس)', 'en' => 'Day after the trip: review request (email only)'],
                'desc' => ['ar' => 'بعد الرحلة بيوم بنبعت إيميل بيطلب تقييم. محتاجة رابط التقييم بتاعك (Google أو TripAdvisor).', 'en' => 'The day after the trip an email asks for a review. Needs your review link (Google or TripAdvisor).'],
                'actions' => [['type' => 'email', 'marketing' => false]],
                'needs' => ['review_url'],
                'email' => [
                    'ar' => ['subject' => 'إزاي كانت رحلتك يا {{first_name}}؟', 'body' => '<p>أهلًا {{first_name}}،</p><p>نتمنى رحلة <strong>{{trip_name}}</strong> تكون عجبتك. رأيك مهم لينا ولغيرك من المسافرين، وياخد دقيقة بس.</p>__BTN_REVIEW_AR__'],
                    'en' => ['subject' => 'How was your trip, {{first_name}}?', 'body' => '<p>Hi {{first_name}},</p><p>We hope you enjoyed <strong>{{trip_name}}</strong>. Your feedback matters to us and other travelers, and it takes just a minute.</p>__BTN_REVIEW_EN__'],
                ],
            ],
            'abandoned_booking' => [
                'icon' => 'shopping-cart', 'trigger' => 'booking.abandoned',
                'name' => ['ar' => 'استمارة حجز ماتكملتش: إيميل تشجيع', 'en' => 'Abandoned booking form: nudge email'],
                'desc' => ['ar' => 'لو حد بدأ حجز وماكملش الدفع لمدة ساعتين (وأقل من 24 ساعة)، بيوصله إيميل يكمّل منه.', 'en' => 'If someone started a booking and has not paid after 2 hours (and under 24), they get an email to finish it.'],
                'actions' => [['type' => 'email', 'marketing' => false]],
                'email' => [
                    'ar' => ['subject' => '{{first_name}}، حجزك لسه مستنيك', 'body' => '<p>أهلًا {{first_name}}،</p><p>لاحظنا إنك بدأت تحجز <strong>{{trip_name}}</strong> يوم {{trip_date}} وماكملتش. الأماكن ممكن تخلص، فكمّل حجزك في أي وقت.</p>__BTN_RESUME_AR__<p>لو محتاج مساعدة ردّ على الرسالة دي.</p>'],
                    'en' => ['subject' => '{{first_name}}, your booking is still waiting', 'body' => '<p>Hi {{first_name}},</p><p>We noticed you started booking <strong>{{trip_name}}</strong> on {{trip_date}} but did not finish. Spots can run out, so complete your booking any time.</p>__BTN_RESUME_EN__<p>If you need any help, reply to this email.</p>'],
                ],
            ],
            'vip_customer' => [
                'icon' => 'award', 'trigger' => 'contact.vip',
                'name' => ['ar' => 'عميل VIP (حجزين أو أكتر): وسم + شكر', 'en' => 'VIP customer (2+ bookings): tag + thank-you'],
                'desc' => ['ar' => 'العميل اللي حجز مرتين أو أكتر بياخد وسم VIP وإيميل شكر (للمشتركين بس).', 'en' => 'A customer with 2+ bookings gets a VIP tag and a thank-you email (subscribers only).'],
                'actions' => [['type' => 'tag'], ['type' => 'email', 'marketing' => true]],
                'tag' => 'VIP',
                'email' => [
                    'ar' => ['subject' => 'شكرًا إنك معانا يا {{first_name}} 💙', 'body' => '<p>أهلًا {{first_name}}،</p><p>إنت من عملائنا المميزين في {{company_name}}، وحجزت معانا أكتر من مرة. شكرًا على ثقتك، وهنكون دايمًا جاهزين لأي رحلة جاية.</p>'],
                    'en' => ['subject' => 'Thank you for being with us, {{first_name}} 💙', 'body' => '<p>Hi {{first_name}},</p><p>You are one of our valued guests at {{company_name}} and have booked with us more than once. Thank you for your trust, we are always ready for your next trip.</p>'],
                ],
            ],
            'negative_review' => [
                'icon' => 'alert-triangle', 'trigger' => 'review.negative',
                'name' => ['ar' => 'تقييم سلبي: مهمة عاجلة ليك', 'en' => 'Negative review: urgent task for you'],
                'desc' => ['ar' => 'أول ما ينزل تقييم 1 أو 2 نجمة، بتتعمل لك مهمة عاجلة وإشعار، وماحدش بيرد على العميل أوتوماتيك.', 'en' => 'When a 1-2 star review arrives, an urgent task and a notice are created. Nobody is auto-replied to.'],
                'actions' => [['type' => 'task'], ['type' => 'notify']],
                'task' => [
                    'ar' => ['title' => 'عاجل: تقييم سلبي ({{rating}} نجمة) محتاج ردك', 'desc' => 'التقييم: {{text}}'],
                    'en' => ['title' => 'Urgent: negative review ({{rating}} stars) needs your reply', 'desc' => 'Review: {{text}}'],
                    'due_days' => 0, 'priority' => 'urgent',
                ],
                'notify' => [
                    'ar' => ['title' => 'تقييم سلبي جديد ({{rating}} نجمة)', 'body' => 'اتعملت مهمة عاجلة في الـ CRM. راجع التقييم ورد عليه بنفسك.'],
                    'en' => ['title' => 'New negative review ({{rating}} stars)', 'body' => 'An urgent CRM task was created. Review it and reply yourself.'],
                ],
            ],
            'winback_90d' => [
                'icon' => 'refresh-cw', 'trigger' => 'contact.inactive_90d',
                'name' => ['ar' => 'عميل ساكت 90 يوم: إيميل نرجّعه', 'en' => 'Contact quiet for 90 days: win-back email'],
                'desc' => ['ar' => 'عميل مفيش أي نشاط أو حجز معاه من 90 يوم (ومشترك في الإيميلات) بيوصله إيميل يرجّعه. مرة كل 6 شهور بالكتير.', 'en' => 'A subscribed contact with no activity or booking for 90 days gets a win-back email, at most once every 6 months.'],
                'actions' => [['type' => 'email', 'marketing' => true]],
                'email' => [
                    'ar' => ['subject' => 'وحشتنا يا {{first_name}} 👋', 'body' => '<p>أهلًا {{first_name}}،</p><p>بقالنا فترة ماسمعناش منك. عندنا رحلات جديدة ممكن تعجبك، وأي وقت تحب تحجز ردّ على الرسالة دي وهنظبطلك أحسن ميعاد.</p>'],
                    'en' => ['subject' => 'We miss you, {{first_name}} 👋', 'body' => '<p>Hi {{first_name}},</p><p>It has been a while since we heard from you. We have new trips you might like, and whenever you want to book just reply to this email and we will find you the best date.</p>'],
                ],
            ],
        ];
    }

    public static function keys(): array
    {
        return array_keys(self::all());
    }

    public static function get(string $key): ?array
    {
        return self::all()[$key] ?? null;
    }

    public static function label(array $pair, ?string $lang = null): string
    {
        $lang = $lang ?: (function_exists('current_lang') ? current_lang() : 'ar');
        return $pair[$lang] ?? $pair['en'] ?? $pair['ar'] ?? '';
    }

    /** نص الزر المحمول داخل القوالب الافتراضية (بيتبدل وقت الإرسال لو الرابط متاح، ويتشال لو لأ) */
    public static function expandButtons(string $html, string $lang): string
    {
        $map = [
            '__BTN_PAY_AR__' => ['{{pay_url}}', 'ادفع دلوقتي'], '__BTN_PAY_EN__' => ['{{pay_url}}', 'Pay now'],
            '__BTN_REVIEW_AR__' => ['{{review_url}}', 'اكتب تقييمك'], '__BTN_REVIEW_EN__' => ['{{review_url}}', 'Leave a review'],
            '__BTN_RESUME_AR__' => ['{{resume_url}}', 'كمّل حجزك'], '__BTN_RESUME_EN__' => ['{{resume_url}}', 'Complete your booking'],
        ];
        foreach ($map as $token => [$var, $label]) {
            $html = str_replace($token, self::button($var, $label), $html);
        }
        return $html;
    }

    /** الأسباب المفهومة: كود → جملة واحدة بسيطة */
    public static function reasons(): array
    {
        return [
            'kill_switch' => ['ar' => 'الأتمتة موقوفة كلها من زر الإيقاف الطارئ.', 'en' => 'All automations are stopped by the master kill switch.'],
            'recipe_paused' => ['ar' => 'الأتمتة دي اتوقفت تلقائيًا من قاطع الأمان وتنتظر موافقتك لتكمل.', 'en' => 'This automation was auto-paused by the circuit breaker and waits for you to resume it.'],
            'recipe_disabled' => ['ar' => 'الأتمتة دي مش مفعّلة.', 'en' => 'This automation is switched off.'],
            'no_email' => ['ar' => 'العميل مالوش إيميل صالح.', 'en' => 'The contact has no valid email address.'],
            'suppressed' => ['ar' => 'الإيميل ده في قائمة المنع (ارتداد أو شكوى أو منع يدوي).', 'en' => 'This address is on the suppression list (bounce, complaint or manual block).'],
            'unsubscribed' => ['ar' => 'العميل ألغى الاشتراك فمابنبعتلوش.', 'en' => 'The contact unsubscribed, so nothing is sent.'],
            'not_subscribed' => ['ar' => 'الإيميل ده تسويقي والعميل مش مشترك في الإيميلات.', 'en' => 'This is a marketing email and the contact is not a subscriber.'],
            'quiet_hours' => ['ar' => 'دلوقتي ساعات الهدوء، فالإيميل مأجّل لحد ما تخلص.', 'en' => 'It is quiet hours now, so the email is postponed until they end.'],
            'frequency_cap' => ['ar' => 'العميل استلم إيميل تلقائي تاني في الفترة الأخيرة، فده مأجّل عشان مانزعجوش.', 'en' => 'The contact already received an automated email recently, so this one waits.'],
            'rate_limit' => ['ar' => 'عدد الإرسال في الساعة عدّى الحد الآمن فاتوقفت الأتمتة.', 'en' => 'Sends per hour exceeded the safe limit, so the automation was paused.'],
            'covered_by_drip' => ['ar' => 'رسائل ما بعد الحجز المفعّلة عندك بتغطّي نفس الإيميل، فمابعتناهوش مرتين.', 'en' => 'Your post-booking drip already covers this email, so it was not sent twice.'],
            'no_payment_link' => ['ar' => 'مفيش رابط دفع نشط للحجز ده. اعمل رابط من صفحة الحجز.', 'en' => 'There is no active payment link for this booking. Create one from the booking page.'],
            'already_paid' => ['ar' => 'الحجز اتدفع أو اتلغى، مفيش داعي للتذكير.', 'en' => 'The booking was paid or cancelled, no reminder needed.'],
            'booking_not_active' => ['ar' => 'حالة الحجز اتغيّرت (ملغي أو لسه معلّق).', 'en' => 'The booking status changed (cancelled or still pending).'],
            'no_review_url' => ['ar' => 'مفيش رابط تقييم متسجّل في الوصفة.', 'en' => 'No review link is set on this recipe.'],
            'already_vip' => ['ar' => 'العميل متوسّم VIP بالفعل.', 'en' => 'The contact is already tagged VIP.'],
            'contact_missing' => ['ar' => 'العميل اتمسح أو مش تابع لحسابك.', 'en' => 'The contact was deleted or is not on your account.'],
            'expired' => ['ar' => 'الحدث فات عليه وقت طويل وهو مأجّل، فاتلغى.', 'en' => 'The event waited too long and expired.'],
            'send_failed' => ['ar' => 'الإرسال فشل (مشكلة في إعدادات الإيميل أو عند المزوّد).', 'en' => 'Sending failed (mail settings or provider problem).'],
            'hard_bounce' => ['ar' => 'العنوان مش موجود أو بيرفض الرسائل، واتضاف للمنع.', 'en' => 'The address does not exist or rejects mail, and was added to suppression.'],
            'action_failed' => ['ar' => 'الإجراء فشل (ماقدرناش نعمل المهمة أو الوسم).', 'en' => 'The action failed (could not create the task or tag).'],
            'trigger_not_met' => ['ar' => 'العميل ده مش مطابق لشرط الأتمتة دلوقتي (مفيش حدث مناسب في الفترة المسموحة).', 'en' => 'The contact does not currently meet the trigger conditions (no matching event in the allowed window).'],
            'will_fire' => ['ar' => 'مطابق للشرط وهيشتغل في الدورة الجاية (كل 15 دقيقة).', 'en' => 'Matches the trigger and will fire on the next run (every 15 minutes).'],
            'ok' => ['ar' => 'اتنفّذ.', 'en' => 'Done.'],
            'would_send' => ['ar' => 'كان هيتبعت لو الأتمتة شغّالة.', 'en' => 'Would be sent if the automation ran.'],
        ];
    }

    public static function reasonText(?string $code, ?string $lang = null): string
    {
        $lang = $lang ?: (function_exists('current_lang') ? current_lang() : 'ar');
        $r = self::reasons()[(string) $code] ?? null;
        if ($r === null) {
            return $code ? (string) $code : '';
        }
        return $r[$lang] ?? $r['en'];
    }
}
