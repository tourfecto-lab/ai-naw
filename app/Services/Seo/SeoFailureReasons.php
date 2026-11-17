<?php

/**
 * Tourfecto - أسباب فشل توليد مقالات السيو (تلخيص آمن + شرح عربي للعميل)
 *
 *  - summarize(): أكتر أسباب الفشل تكرارًا (top N) بعد تنظيفها من أي أسرار وقصّها.
 *  - isQualityGuard(): السبب ده رفض مقصود من حارس الجودة (سعر/مدة غير مؤكدة...) مش عطل.
 *  - explain(): شرح عربي بسيط + الحل المقترح للعميل.
 * حراس الجودة نفسها ما اتغيرتش: ده بس بيوضّح سبب الرفض.
 */
class SeoFailureReasons
{
    /** أنماط رفض حارس الجودة (مقصودة: المقال اتلغى بدل ما يتنشر بمعلومة غير مؤكدة) */
    private const GUARD_PATTERNS = [
        '/duration or family/i',
        '/price is not in confirmed/i',
        '/Internal article link/i',
        '/كلام عربي وسط لغة/u',
    ];

    public static function isQualityGuard(string $reason): bool
    {
        foreach (self::GUARD_PATTERNS as $re) {
            if (preg_match($re, $reason)) {
                return true;
            }
        }
        return false;
    }

    /** يشيل المفاتيح/التوكنات/الإيميلات/الـ query من الروابط ويقصّ النص */
    public static function sanitize(string $reason, int $max = 140): string
    {
        $s = preg_replace('/\s+/u', ' ', trim($reason));
        $s = preg_replace('/\b(?:sk|pk|rk|key|AIza)[-_A-Za-z0-9]{12,}/', '[مخفي]', (string) $s);
        $s = preg_replace('/(Bearer|Basic)\s+[A-Za-z0-9._~+\/=-]{8,}/i', '$1 [مخفي]', (string) $s);
        $s = preg_replace('/((?:api[_-]?key|token|secret|password|passwd|authorization)["\']?\s*[:=]\s*)["\']?[^\s"\',;&]+/i', '$1[مخفي]', (string) $s);
        $s = preg_replace('/\b[A-Za-z0-9+\/_-]{32,}\b/', '[مخفي]', (string) $s);
        $s = preg_replace('/([?&][^=\s&]+=)[^\s&]+/', '$1[مخفي]', (string) $s);
        $s = preg_replace('/[\w.+-]+@[\w-]+\.[\w.-]+/', '[بريد]', (string) $s);
        $s = (string) $s;
        return mb_strlen($s) > $max ? mb_substr($s, 0, $max - 1) . '…' : $s;
    }

    /**
     * @param array<int,string> $messages رسالة فشل لكل عنصر
     * @return array<int,array{reason:string,count:int,guard:bool}> الأكتر تكرارًا الأول
     */
    public static function summarize(array $messages, int $top = 2, int $max = 140): array
    {
        $groups = [];
        foreach ($messages as $m) {
            $m = trim((string) $m);
            if ($m === '') {
                $m = 'سبب غير معروف';
            }
            $key = self::sanitize($m, $max);
            if (!isset($groups[$key])) {
                $groups[$key] = ['reason' => $key, 'count' => 0, 'guard' => self::isQualityGuard($m)];
            }
            $groups[$key]['count']++;
        }
        $list = array_values($groups);
        usort($list, static fn ($a, $b) => $b['count'] <=> $a['count']);
        return array_slice($list, 0, max(1, $top));
    }

    /** نص قصير للاستخدام في رسالة الـ exception */
    public static function describe(array $messages, int $top = 2, int $max = 140): string
    {
        $parts = [];
        foreach (self::summarize($messages, $top, $max) as $g) {
            $parts[] = $g['reason'] . ' (x' . $g['count'] . ')';
        }
        return implode(' | ', $parts);
    }

    /** @return array{text:string,fix:string,guard:bool} */
    public static function explain(string $reason): array
    {
        $guard = self::isQualityGuard($reason);
        if (preg_match('/duration or family/i', $reason)) {
            return ['text' => 'المقال ذكر مدة رحلة أو إنها مناسبة للعائلات، والمعلومة دي مش مؤكدة في بيانات شركتك فاتلغى بدل ما يتنشر معلومة غلط.', 'fix' => 'أكّد مدد رحلاتك في بيانات الشركة (Business Facts) وجرّب تاني.', 'guard' => true];
        }
        if (preg_match('/price is not in confirmed/i', $reason)) {
            return ['text' => 'المقال ذكر سعر مش موجود في بيانات شركتك المؤكدة فاتلغى عشان ما يتنشرش سعر غلط.', 'fix' => 'أكّد أسعارك في بيانات الشركة (Business Facts) وجرّب تاني.', 'guard' => true];
        }
        if (preg_match('/Internal article link/i', $reason)) {
            return ['text' => 'المقال فيه رابط لصفحة في موقعك ما قدرناش نتأكد إنها موجودة.', 'fix' => 'جرّب التوليد تاني، ولو اتكرر تأكد إن صفحات موقعك الأساسية متاحة.', 'guard' => true];
        }
        if (preg_match('/عربي وسط لغة/u', $reason)) {
            return ['text' => 'المقال طلع فيه كلام عربي وسط لغة تانية فاتلغى بدل ما يتنشر مشوّه.', 'fix' => 'جرّب التوليد تاني.', 'guard' => true];
        }
        if (preg_match('/budget|SERP brief unavailable/i', $reason)) {
            return ['text' => 'مصدر بيانات البحث مكانش متاح وقت التجهيز.', 'fix' => 'جرّب تاني بعد شوية.', 'guard' => false];
        }
        if (preg_match('/رصيد|wallet|quota|حصة|insufficient/iu', $reason)) {
            return ['text' => 'رصيدك أو حصة المقالات في باقتك مش كافية.', 'fix' => 'اشحن المحفظة أو رقّي الباقة وجرّب تاني.', 'guard' => false];
        }
        if (preg_match('/الاتصال بمحرك|timeout|timed out|connection|rate limit/iu', $reason)) {
            return ['text' => 'محرك الكتابة مكانش متاح لحظة التوليد.', 'fix' => 'جرّب تاني بعد دقايق.', 'guard' => false];
        }
        return ['text' => 'حصلت مشكلة وقت توليد المقال.', 'fix' => 'جرّب تاني، ولو اتكرر ابعت لنا رسالة من الدعم.', 'guard' => $guard];
    }
}
