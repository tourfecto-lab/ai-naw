<?php

/**
 * Tourfecto - Starter site templates catalog (v1)
 *
 * قوالب جاهزة حسب نوع النشاط. البيانات في ملفات versioned تحت app/Config/site_templates
 * (من غير جداول ولا migration). كل نص في القالب زوج [عربي، إنجليزي].
 *
 * قواعد المحتوى (والتست بيفرضها):
 *  - كل نص مؤقت بيبدأ بعلامة "[نموذج]" / "[Sample]" في الحقول اللي صاحب الموقع يقدر يعدّلها،
 *    والنشر بيتمنع لحد ما كل العلامات تتشال وبيانات التواصل تتملى.
 *  - مفيش أسعار ولا تراخيص ولا جوايز ولا أرقام مخترعة. السعر فاضي، والحجز الأونلاين مقفول لحد ما صاحب الموقع يحط سعر.
 *  - مفيش صور خارجية: الموقع بيتبني من غير صور وصاحبه يرفع صوره.
 */
class SiteTemplateCatalog
{
    public const MARK_AR = '[نموذج]';
    public const MARK_EN = '[Sample]';
    public const LANGUAGES = ['ar', 'en'];
    public const KEYS = ['day_trips', 'umrah_hajj', 'safari_desert', 'small_hotel', 'restaurant', 'travel_agency'];

    /** @var array<string, array> */
    private static $cache = [];

    public static function dir(): string
    {
        return dirname(__DIR__, 2) . '/Config/site_templates';
    }

    public static function normalizeLanguage(string $lang): string
    {
        return $lang === 'ar' ? 'ar' : 'en';
    }

    public static function marker(string $lang): string
    {
        return $lang === 'ar' ? self::MARK_AR : self::MARK_EN;
    }

    /** البيانات الخام للقالب (أزواج ar/en) أو null لو المفتاح مش معروف */
    public static function raw(string $key): ?array
    {
        if (!in_array($key, self::KEYS, true)) {
            return null;
        }
        if (!isset(self::$cache[$key])) {
            $file = self::dir() . '/' . $key . '.php';
            $data = is_file($file) ? require $file : null;
            self::$cache[$key] = is_array($data) ? $data : [];
        }
        return self::$cache[$key] ?: null;
    }

    /** ملخّص كل القوالب للمعاينة في الاختيار */
    public static function listAll(string $lang): array
    {
        $lang = self::normalizeLanguage($lang);
        $out = [];
        foreach (self::KEYS as $key) {
            $t = self::raw($key);
            if (!$t) {
                continue;
            }
            $out[] = [
                'key' => $key,
                'version' => (int) $t['version'],
                'icon' => (string) $t['icon'],
                'name' => self::pick($t['name'], $lang),
                'summary' => self::pick($t['summary'], $lang),
                'business_type' => $t['business_type'] ?? null,
                'item_count' => count($t['items']),
            ];
        }
        return $out;
    }

    /** القالب المقترح لنوع نشاط الحساب (ActivationService::TYPES) */
    public static function keyForBusinessType(?string $type): ?string
    {
        foreach (self::KEYS as $key) {
            $t = self::raw($key);
            if ($t && $type !== null && ($t['business_type'] ?? null) === $type) {
                return $key;
            }
        }
        return null;
    }

    /**
     * القالب بعد اختيار اللغة: content جاهز يتحفظ في generated_websites.content_json
     * + kit (تقويم المقالات، أفكار السوشيال، طلب التقييم) + preview.
     */
    public static function render(string $key, string $lang): ?array
    {
        $t = self::raw($key);
        if (!$t) {
            return null;
        }
        $lang = self::normalizeLanguage($lang);
        $mark = self::marker($lang);
        $p = fn ($pair) => self::pick($pair, $lang, $mark);
        $site = $t['site'];
        $isHotel = ($t['industry'] ?? 'tours') === 'hotel';

        $items = [];
        foreach ($t['items'] as $it) {
            $row = [
                'name' => $p($it['name']),
                'slug' => (string) $it['slug'],
                'short_description' => $p($it['short_description']),
                'price' => '',
                'currency_hint' => (string) ($t['currency_hint'] ?? ''),
                'online_booking' => false,
                'highlights' => array_map($p, $it['highlights'] ?? []),
                'image_url' => null,
                'is_template_sample' => true,
            ];
            if ($isHotel) {
                $row['capacity'] = $p($it['capacity']);
                $row['size'] = $p($it['size']);
                $row['amenities'] = [];
            } else {
                $row['duration'] = $p($it['duration']);
                $row['group_size'] = $p($it['group_size']);
                $row['itinerary'] = [];
                $row['includes'] = [];
                $row['excludes'] = [];
            }
            $items[] = $row;
        }

        $faq = [];
        foreach ($t['faq'] as [$q, $a]) {
            $faq[] = ['q' => self::pick($q, $lang), 'a' => self::pick($a, $lang)];
        }

        $kit = [
            'blog_calendar' => array_map(fn ($b, $i) => ['week' => $i + 1, 'title' => self::pick($b[0], $lang), 'angle' => self::pick($b[1], $lang)], $t['blog'], array_keys($t['blog'])),
            'social_posts' => array_map(fn ($s) => self::pick($s, $lang), $t['social']),
            'review_request' => self::pick($t['review_request'], $lang),
            'faq_suggestions' => $faq,
            'owner_tips' => array_map(fn ($s) => self::pick($s, $lang), $t['owner_tips'] ?? []),
        ];

        $content = [
            'business_name' => $p($site['business_name']),
            'tagline' => $p($site['tagline']),
            'hero_headline' => $p($site['hero_headline']),
            'hero_subtext' => $p($site['hero_subtext']),
            'about_title' => self::pick($site['about_title'], $lang),
            'about_text' => $p($site['about_text']),
            'cta_text' => $p($site['cta_text']),
            'contact' => ['phone' => '', 'whatsapp' => '', 'email' => '', 'address' => ''],
            'faq' => $faq,
            'industry' => $isHotel ? 'hotel' : 'tours',
            'language' => $lang,
            'service_type' => self::pick($t['name'], $lang),
            '_template' => ['key' => $key, 'version' => (int) $t['version']],
            'starter_kit' => $kit,
        ];
        if ($isHotel) {
            $content['rooms'] = $items;
            $content['hotel_amenities'] = [];
        } else {
            $content['tours'] = $items;
        }

        return [
            'key' => $key,
            'version' => (int) $t['version'],
            'language' => $lang,
            'icon' => (string) $t['icon'],
            'name' => self::pick($t['name'], $lang),
            'niche_key' => (string) ($t['niche_key'] ?? ''),
            'pages' => array_map(fn ($pg) => ['key' => $pg[0], 'label' => self::pick($pg[1], $lang)], $t['pages']),
            'content' => $content,
            'kit' => $kit,
        ];
    }

    /**
     * سبب منع نشر موقع مبني من قالب (null = مسموح): لسه فيه نصوص نموذجية، أو مفيش وسيلة تواصل.
     * مواقع مش من قالب مش بتتأثر.
     */
    public static function publishBlocker(array $content): ?string
    {
        if (empty($content['_template'])) {
            return null;
        }
        $ar = ($content['language'] ?? 'ar') === 'ar';
        $scan = $content;
        unset($scan['starter_kit'], $scan['_template']);
        if (self::containsMarker($scan)) {
            return $ar
                ? 'لسه في نصوص نموذجية في موقعك (' . self::MARK_AR . ' / ' . self::MARK_EN . '). عدّلها بنصوصك الحقيقية الأول وبعدين انشر.'
                : 'Your site still has sample text (' . self::MARK_EN . ' / ' . self::MARK_AR . '). Replace it with your real details before publishing.';
        }
        $c = (array) ($content['contact'] ?? []);
        if (trim((string) ($c['phone'] ?? '')) === '' && trim((string) ($c['whatsapp'] ?? '')) === '' && trim((string) ($c['email'] ?? '')) === '') {
            return $ar ? 'ضيف وسيلة تواصل واحدة على الأقل (واتساب أو تليفون أو إيميل) قبل النشر.' : 'Add at least one contact method (WhatsApp, phone or email) before publishing.';
        }
        return null;
    }

    public static function containsMarker($value): bool
    {
        if (is_array($value)) {
            foreach ($value as $v) {
                if (self::containsMarker($v)) {
                    return true;
                }
            }
            return false;
        }
        return is_string($value) && (strpos($value, self::MARK_AR) !== false || strpos($value, self::MARK_EN) !== false);
    }

    /** زوج [ar, en] ← نص اللغة؛ {{sample}} بيتحوّل لعلامة النموذج */
    private static function pick($pair, string $lang, string $mark = ''): string
    {
        $s = is_array($pair) ? (string) ($pair[$lang === 'ar' ? 0 : 1] ?? '') : (string) $pair;
        return $mark !== '' ? str_replace('{{sample}}', $mark, $s) : str_replace('{{sample}} ', '', $s);
    }
}
