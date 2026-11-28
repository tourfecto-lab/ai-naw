<?php

/**
 * إيميل «واقفين في حاجة؟» للشركات اللي فتحت التقرير المجاني ومسجّلتش.
 * الصنف ده نقي (من غير إرسال): بيحدد مين يستاحق وبيكتب الرسالة. الإرسال نفسه في PlatformOutreachService::runFunnelFollowUps
 * عشان يمرّ على نفس حدود السعة (الحد اليومي/الساعة/التبريد/الارتداد) وMailPolicy (الرسالة فيها List-Unsubscribe يعني bulk).
 *
 * موقوف افتراضيًا (إعداد outreach_funnel_followup = 0). أقصى رسالتين لكل شركة، ومفيش حاجة بتتبعت لمن سجّل أو ردّ أو ألغى.
 */
final class FunnelFollowUp
{
    /** رقم الرسالة في platform_lead_messages (أعلى من خطوات التسلسل العادي 1-6) */
    public const STEP_1 = 11;
    public const STEP_2 = 12;

    /** حالات الشركة اللي ممنوع نبعتلها المتابعة: سجّلت/ردّت (الفريق بيتعامل يدويًا)/ألغت/إيميل غلط */
    public const BLOCKED_STATUSES = ['signed_up', 'replied', 'unsubscribed', 'invalid', 'bounced', 'paused'];
    public const BLOCKED_DESK = ['replied', 'interested', 'trial', 'subscribed', 'wrong_number'];

    /** أقدم فتح للتقرير ممكن نتابعه (بعدها الشركة بردت خلاص) */
    public const MAX_AGE_DAYS = 14;

    /** @return array{0:int,1:int} أيام الانتظار بعد أول فتح للتقرير للرسالة الأولى والتانية */
    public static function gaps(string $setting): array
    {
        $p = array_map('intval', explode(',', $setting));
        $a = max(1, min(30, $p[0] ?? 1));
        $b = max($a + 1, min(60, $p[1] ?? 4));
        return [$a, $b];
    }

    /**
     * أي رسالة تستاحقها الشركة دلوقتي: 1 أو 2 أو null.
     * @param array<string,mixed> $lead صف platform_leads (+ sent_stuck عدد رسايل المتابعة المتبعتة، last_stuck_at آخر واحدة)
     */
    public static function dueStep(array $lead, array $gaps, ?int $now = null): ?int
    {
        $now ??= time();
        if (empty($lead['report_viewed_at']) || empty($lead['email']) || !empty($lead['signup_user_id'])) {
            return null;
        }
        if (in_array((string) $lead['status'], self::BLOCKED_STATUSES, true) || in_array((string) ($lead['desk_action'] ?? ''), self::BLOCKED_DESK, true)) {
            return null;
        }
        $viewed = strtotime((string) $lead['report_viewed_at']);
        if (!$viewed || $now - $viewed > self::MAX_AGE_DAYS * 86400) {
            return null;
        }
        // رسالة عادية اتبعتت من أقل من يوم: مانزحمش الشركة
        if (!empty($lead['last_sent_at']) && $now - (int) strtotime((string) $lead['last_sent_at']) < 86400) {
            return null;
        }
        $sent = (int) ($lead['sent_stuck'] ?? 0);
        if ($sent === 0 && $now - $viewed >= $gaps[0] * 86400) {
            return 1;
        }
        if ($sent === 1 && $now - $viewed >= $gaps[1] * 86400 && $now - (int) strtotime((string) ($lead['last_stuck_at'] ?? 'now')) >= 86400) {
            return 2;
        }
        return null;
    }

    /**
     * نص الرسالة. subject + html + text + unsubscribe.
     * @param array<string,mixed> $lead
     * @param array<string,mixed> $set إعدادات التسويق (sender_name, company_address)
     * @return array{subject:string,html:string,text:string,unsubscribe:string}
     */
    public static function compose(array $lead, int $which, array $set): array
    {
        $lang = in_array($lead['language'] ?? '', ['ar', 'en', 'tr'], true) ? (string) $lead['language'] : 'en';
        $base = defined('APP_URL') ? rtrim(APP_URL, '/') : 'https://tourfecto.pro';
        $company = class_exists('OutreachAudit') && OutreachAudit::cleanName((string) ($lead['company'] ?? '')) !== ''
            ? OutreachAudit::shortName((string) $lead['company'])
            : ['ar' => 'شركتكم', 'en' => 'your company', 'tr' => 'şirketiniz'][$lang];
        $who = trim((string) ($set['sender_name'] ?? '')) ?: 'Tourfecto';
        $T = [
            'ar' => [
                's1' => '{c}: وقفتوا في حاجة؟',
                's2' => 'آخر رسالة بخصوص تقرير {c}',
                'b1' => ["أهلًا {c}،", 'شوفنا إن تقرير موقعكم اتفتح، وعايزين نتأكد إن مفيش حاجة وقفتكم.', 'لو التسجيل مش واضح أو مش عارفين تبدأوا منين، رُدّوا على الإيميل ده بكلمة وهنساعدكم بنفسنا.', 'أو ابدأوا دلوقتي: التسجيل بإيميل وباسورد بس، وبعدها بتشوفوا نتيجة فحص موقعكم بالتفصيل.'],
                'b2' => ["أهلًا {c}،", 'التقرير لسه موجود لحد ما تحتاجوه، ومش هنكتر عليكم بعد الرسالة دي.', 'لو الوقت مش مناسب مفيش أي مشكلة. وأي سؤال عن الأسعار أو الإعداد، اسألوا بالرد على الإيميل ده.'],
                'cta' => 'ابدأوا مجانًا', 'report' => 'افتحوا التقرير تاني', 'bye' => 'تحياتي،',
                'foot' => 'وصلتك الرسالة دي لأنك فتحت التقرير المجاني. مش عاوز رسايل تاني؟', 'unsub' => 'إلغاء الاشتراك',
            ],
            'en' => [
                's1' => '{c}: did you get stuck?',
                's2' => 'Last note about the {c} report',
                'b1' => ['Hi {c},', 'We saw your website report was opened, and we want to make sure nothing got in your way.', 'If signing up was unclear or you are not sure where to start, just reply to this email with one line and we will help you ourselves.', 'Or start now: sign up with just an email and password, then see your website scan results in detail.'],
                'b2' => ['Hi {c},', 'Your report stays available whenever you need it, and we will not write again after this note.', 'If the timing is not right, no problem at all. For any question about pricing or setup, just reply to this email.'],
                'cta' => 'Start free', 'report' => 'Open the report again', 'bye' => 'Best,',
                'foot' => 'You received this because you opened your free report. Prefer no more emails?', 'unsub' => 'Unsubscribe',
            ],
            'tr' => [
                's1' => '{c}: takıldığınız bir yer mi var?',
                's2' => '{c} raporu hakkında son not',
                'b1' => ['Merhaba {c},', 'Web sitesi raporunuzun açıldığını gördük, önünüzde bir engel olmadığından emin olmak istiyoruz.', 'Kayıt net değilse ya da nereden başlayacağınızı bilmiyorsanız bu e-postayı tek satırla yanıtlayın, size bizzat yardımcı olalım.', 'Ya da hemen başlayın: yalnızca e-posta ve şifreyle kaydolun, ardından site tarama sonucunuzu ayrıntılı görün.'],
                'b2' => ['Merhaba {c},', 'Rapor ihtiyaç duyduğunuz sürece burada; bu nottan sonra tekrar yazmayacağız.', 'Zamanlama uygun değilse sorun değil. Fiyat ya da kurulumla ilgili sorularınız için bu e-postayı yanıtlayın.'],
                'cta' => 'Ücretsiz başlayın', 'report' => 'Raporu tekrar açın', 'bye' => 'Sevgiler,',
                'foot' => 'Bu e-postayı ücretsiz raporunuzu açtığınız için aldınız. Başka e-posta istemiyor musunuz?', 'unsub' => 'Abonelikten çıkın',
            ],
        ][$lang];
        $c = static fn (string $s): string => str_replace('{c}', $company, $s);
        $e = static fn (string $s): string => htmlspecialchars($s, ENT_QUOTES, 'UTF-8');
        $lines = array_map($c, $T['b' . $which]);
        $subject = $c($T['s' . $which]);
        $tok = (string) $lead['token'];
        $cta = $base . '/p/c/' . $tok . '/5?src=stuck';
        $report = $base . '/p/r/' . $tok . '?s=5';
        $unsub = $base . '/p/u/' . $tok;
        $offer = class_exists('PlatformOutreachService') ? PlatformOutreachService::trialOffer($lang) : '';
        $dir = $lang === 'ar' ? 'rtl' : 'ltr';
        $html = '<div dir="' . $dir . '" style="font-family:Arial,Tahoma,sans-serif;font-size:15px;line-height:1.7;color:#1f2933;max-width:600px">';
        foreach ($lines as $ln) {
            $html .= '<p style="margin:0 0 12px">' . $e($ln) . '</p>';
        }
        if ($which === 1) {
            $html .= ($offer !== '' ? '<p style="margin:0 0 8px;font-weight:bold">' . $e($offer) . '</p>' : '')
                . '<p style="margin:0 0 14px"><a href="' . $e($cta) . '" style="display:inline-block;background:#0E4D64;color:#fff;text-decoration:none;padding:12px 24px;border-radius:10px;font-weight:bold">' . $e($T['cta']) . '</a></p>';
        }
        $html .= '<p style="margin:0 0 12px"><a href="' . $e($report) . '" style="color:#0E4D64">' . $e($T['report']) . '</a></p>'
            . '<p style="margin:0">' . $e($T['bye']) . '<br>' . $e($who) . '</p>'
            . '<p style="font-size:12px;color:#888;margin-top:26px;border-top:1px solid #eee;padding-top:10px">' . $e($T['foot']) . ' <a href="' . $e($unsub) . '" style="color:#888">' . $e($T['unsub']) . '</a><br>' . $e((string) ($set['company_address'] ?? '')) . '</p></div>';
        $text = implode("\n\n", $lines) . "\n\n" . ($which === 1 ? $T['cta'] . ': ' . $cta . "\n" : '') . $T['report'] . ': ' . $report . "\n\n" . $T['bye'] . "\n" . $who . "\n\n" . $T['unsub'] . ': ' . $unsub;
        return ['subject' => $subject, 'html' => $html, 'text' => $text, 'unsubscribe' => $unsub];
    }
}
