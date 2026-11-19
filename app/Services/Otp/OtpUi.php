<?php

/**
 * Tourfecto - واجهة التحقق برقم الموبايل (HTML بس). كل الدوال بترجع '' لو الميزة مقفولة (otp_enabled=0)
 * أو الجداول ماتطبقتش، فالصفحات بتطلع بالظبط زي ما كانت. النصوص عربي مباشرة وبتتترجم بقاموس auto_en_new_screens.
 */
class OtpUi
{
    private static function e($v): string
    {
        return htmlspecialchars((string) $v, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }

    /** @return array{enabled:bool,verified:bool,phone:?string} */
    private static function status(?array $user): array
    {
        $off = ['enabled' => false, 'verified' => false, 'phone' => null];
        try {
            $uid = (int) ($user['id'] ?? 0);
            if ($uid <= 0 || !class_exists('OtpPolicy') || !OtpPolicy::active()) {
                return $off;
            }
            return OtpPolicy::userStatus($uid, (string) ($user['phone'] ?? ''));
        } catch (Throwable $e) {
            return $off;
        }
    }

    /** شارة جنب رقم الموبايل: "موثّق" أو "غير موثّق". '' لو مقفول أو مفيش رقم. */
    public static function badge(?array $user, string $phone): string
    {
        if (trim($phone) === '') {
            return '';
        }
        $s = self::status($user);
        if (!$s['enabled']) {
            return '';
        }
        return $s['verified']
            ? '<span class="tf-otp-badge ok" data-otp-badge="verified" style="display:inline-block;margin-top:4px;padding:2px 10px;border-radius:999px;font-size:12px;background:rgba(14,159,110,.12);color:#0e9f6e;border:1px solid rgba(14,159,110,.4)">✔ رقم موثّق</span>'
            : '<span class="tf-otp-badge" data-otp-badge="unverified" style="display:inline-block;margin-top:4px;padding:2px 10px;border-radius:999px;font-size:12px;background:rgba(217,119,6,.1);color:#b45309;border:1px solid rgba(217,119,6,.35)">غير موثّق</span>';
    }

    /** نصوص الواجهة اللي بيحتاجها الـ JS (بتتترجم مع الصفحة لأنها data attributes) */
    private static function msgAttrs(): string
    {
        $m = [
            'sending' => 'جاري الإرسال',
            'sent' => 'بعتنا كود من 6 أرقام على رقمك',
            'verifying' => 'جاري التحقق',
            'verified' => 'تم توثيق رقمك',
            'bad_code' => 'اكتب الكود المكوّن من 6 أرقام',
            'net' => 'تعذّر الاتصال. جرّب تاني',
            'resend_in' => 'إعادة الإرسال بعد',
            'seconds' => 'ثانية',
            'resend' => 'ابعت الكود تاني',
            'send' => 'ابعت الكود',
            'fail' => 'حصل خطأ. جرّب تاني',
        ];
        $o = '';
        foreach ($m as $k => $v) {
            $o .= ' data-m-' . $k . '="' . self::e($v) . '"';
        }
        return $o;
    }

    /** كارت "وثّق رقم موبايلك" في صفحة الإعدادات. '' لو مقفول أو مفيش رقم محفوظ. */
    public static function card(?array $user, string $csrf): string
    {
        $s = self::status($user);
        if (!$s['enabled']) {
            return '';
        }
        $has = trim((string) ($user['phone'] ?? '')) !== '';
        $phone = self::e((string) ($user['phone'] ?? ''));
        $html = '<div class="p-card" id="tfOtpCard" style="margin-top:16px;" data-csrf="' . self::e($csrf) . '"' . self::msgAttrs() . '>'
            . '<div class="p-card-head"><h3>توثيق رقم الموبايل</h3></div>';
        if (!$has) {
            return $html . '<p class="p-cell-muted" style="font-size:13px;margin:0">احفظ رقم موبايلك في بيانات الحساب الأول وبعدين وثّقه من هنا</p></div>';
        }
        if ($s['verified']) {
            return $html . '<p style="margin:0"><span dir="ltr" style="display:inline-block">' . $phone . '</span> '
                . '<span class="tf-otp-badge ok" style="display:inline-block;padding:2px 10px;border-radius:999px;font-size:12px;background:rgba(14,159,110,.12);color:#0e9f6e;border:1px solid rgba(14,159,110,.4)">✔ رقم موثّق</span></p></div>';
        }
        return $html
            . '<p class="p-cell-muted" style="font-size:13px;margin:0 0 10px">هنبعتلك كود من 6 أرقام على رقمك <span dir="ltr" style="display:inline-block">' . $phone . '</span> عشان نتأكد إنه ليك</p>'
            . '<div class="tf-otp-row" style="display:flex;gap:10px;flex-wrap:wrap;align-items:center">'
            . '<button type="button" class="p-btn primary" id="tfOtpSend">ابعت الكود</button>'
            . '<input type="text" id="tfOtpCode" class="form-control" inputmode="numeric" autocomplete="one-time-code" maxlength="6" pattern="[0-9]{6}" dir="ltr" aria-label="كود التحقق" placeholder="000000" style="display:none;max-width:140px;letter-spacing:4px;text-align:center">'
            . '<button type="button" class="p-btn outline" id="tfOtpVerify" style="display:none">تحقق</button>'
            . '</div>'
            . '<p id="tfOtpMsg" role="status" aria-live="polite" style="margin:10px 0 0;font-size:13px"></p>'
            . '<script src="/assets/js/phone-otp.js" defer></script></div>';
    }

    /** تنبيه غير مانع بعد التسجيل (مخفي، والـ JS بيظهره بس لو التسجيل لسه حاصل ومادوسش إخفاء). */
    public static function signupPrompt(?array $user): string
    {
        $s = self::status($user);
        if (!$s['enabled'] || $s['verified'] || trim((string) ($user['phone'] ?? '')) === '') {
            return '';
        }
        return '<div id="tfOtpPrompt" role="status" style="margin:0 0 16px;padding:12px 16px;border-radius:12px;background:rgba(14,159,110,.1);border:1px solid rgba(14,159,110,.35);font-size:14px;display:none;gap:10px;align-items:center;flex-wrap:wrap">'
            . '<span style="flex:1;min-width:200px">📱 وثّق رقم موبايلك عشان حسابك يبقى أأمن</span>'
            . '<a class="p-btn primary xs" href="/profile/settings#section_profile" style="text-decoration:none">وثّق دلوقتي</a>'
            . '<button type="button" class="p-btn outline xs" id="tfOtpPromptClose" aria-label="إغلاق">لاحقًا</button>'
            . '<script src="/assets/js/phone-otp.js" defer></script></div>';
    }
}
