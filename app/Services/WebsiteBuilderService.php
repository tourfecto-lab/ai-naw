<?php

/**
 * Tourfecto - Website Builder Service (v3)
 * تدفق شات موجّه بيجمع: اللغة، المجال (رحلات/فندق - أكتر مجالات جاية
 * لاحقًا)، اسم النشاط، نوع الخدمة، عناصر متعددة (رحلات أو غرف حسب
 * المجال)، وبيانات التواصل. بعدها بيولّد موقع سياحي **متعدد الصفحات
 * فعليًا** بقالب مختلف تمامًا لكل مجال - وباللغة اللي اختارها العميل.
 * @version 3.0.0
 */
class WebsiteBuilderService
{
    /** @var GeminiClient */
    private $gemini;

    private const MAX_ITEMS = 8;
    private const MAX_ANSWER_CHARS = 1500;

    private const DONE_SIGNALS = ['خلصت', 'خلاص', 'تم', 'كفاية', 'مفيش تاني', 'no', 'done'];

    /** كل مجال بيتحدد له تسمية عنصره (رحلة/غرفة) ولغته في السؤال */
    private const INDUSTRIES = [
        'tours' => ['label' => 'رحلات وجولات سياحية', 'item_singular' => 'رحلة', 'item_plural' => 'رحلات'],
        'hotel' => ['label' => 'فندق أو منتجع', 'item_singular' => 'غرفة/جناح', 'item_plural' => 'غرف'],
    ];

    private const LANGUAGES = [
        'ar' => ['label' => 'العربية', 'dir' => 'rtl'],
        'en' => ['label' => 'English', 'dir' => 'ltr'],
        'fr' => ['label' => 'Français', 'dir' => 'ltr'],
        'de' => ['label' => 'Deutsch', 'dir' => 'ltr'],
    ];

    public function __construct()
    {
        $this->gemini = new GeminiClient();
    }

    /** الحالة الحالية للمعالج - السؤال الجاي أو لو خلصنا كل الأسئلة */
    public function getCurrentState(): array
    {
        $this->bindToCurrentUser();
        $this->prefillFromProfile();
        $answers = $_SESSION['website_builder_answers'] ?? [];
        $items = $answers['items'] ?? [];
        $itemsDone = !empty($answers['items_done']);

        if (empty($answers['language'])) {
            $options = array_map(fn ($l) => $l['label'], self::LANGUAGES);
            return ['done' => false, 'step' => 'language', 'question' => 'أهلاً! هنبني موقعك خطوة بخطوة. الأول، بأي لغة عايز موقعك يطلع؟', 'options' => array_values($options)];
        }
        if (empty($answers['industry'])) {
            $options = array_map(fn ($i) => $i['label'], self::INDUSTRIES);
            return ['done' => false, 'step' => 'industry', 'question' => 'تمام 👍 إيه مجال نشاطك السياحي؟', 'options' => array_values($options)];
        }
        if (empty($answers['business_name'])) {
            return ['done' => false, 'step' => 'business_name', 'question' => 'حلو! إيه اسم شركتك أو نشاطك؟'];
        }
        if (empty($answers['service_type'])) {
            $question = str_replace('{business_name}', $answers['business_name'], 'تمام، "{business_name}" 👍. وصّفلي نشاطك بجملة أو اتنين (مثلاً: فندق 4 نجوم على البحر، أو شركة رحلات سفاري صحراوي).');
            return ['done' => false, 'step' => 'service_type', 'question' => $question];
        }

        $industryMeta = self::INDUSTRIES[$answers['industry']] ?? self::INDUSTRIES['tours'];
        if (!$itemsDone) {
            $itemLabel = $industryMeta['item_singular'];
            // «أخدنا ... من ملف شركتك» بيظهر لحد ما العميل يضيف عنصر بنفسه، وبيذكر بس اللي اتملى فعلًا
            $prefilled = (array) ($_SESSION['website_builder_prefilled'] ?? []);
            $known = $prefilled && count($items) === (int) ($_SESSION['website_builder_prefilled_items'] ?? 0)
                ? self::prefilledNote($prefilled, count($items), $industryMeta['item_plural'], $itemLabel)
                : '';
            $countMsg = count($items) > 0 ? ' (عندك دلوقتي ' . count($items) . ' ' . $industryMeta['item_plural'] . ' مسجّلة)' : '';
            $question = count($items) === 0
                ? $known . "دلوقتي احكيلي عن الـ{$itemLabel} اللي بتقدّمها - واحدة في كل رسالة. لما تخلّص كل الـ{$industryMeta['item_plural']} اكتب \"خلصت\"."
                : ($known !== ''
                    ? $known . "في {$itemLabel} تانية؟ اكتبها، أو دوس \"خلصت\" للانتهاء."
                    : "تمام، سجّلتها! في {$itemLabel} تانية؟{$countMsg} (اكتبها، أو دوس \"خلصت\" للانتهاء)");
            $options = count($items) > 0 ? ['خلصت'] : [];
            return ['done' => false, 'step' => 'items', 'question' => $question, 'items_count' => count($items), 'options' => $options];
        }
        if (empty($answers['contact_text'])) {
            return ['done' => false, 'step' => 'contact_text', 'question' => 'أخر حاجة: ابعتلي بيانات التواصل بتاعتك (رقم واتساب، إيميل لو فيه، والعنوان أو المنطقة).'];
        }

        return ['done' => true, 'answers' => $answers];
    }

    /**
     * اسم الشركة ونوع النشاط ووصفه وبيانات التواصل موجودين أصلًا في ملف الشركة -
     * كان المعالج بيسألهم تاني. بنملاهم مرة واحدة في أول المحادثة (والعميل يقدر
     * يبدأ من جديد لو عايز يغيّرهم). العميل اللي لسه معندوش موقع بناخد اسم شركته من التسجيل،
     * والرحلات اللي ضافها في «رحلاتي» مابنسألهوش عنها تاني.
     */
    private function prefillFromProfile(): void
    {
        if (!empty($_SESSION['website_builder_prefill_done'])) {
            return;
        }
        $_SESSION['website_builder_prefill_done'] = true;
        $uid = (int) ($_SESSION['user_id'] ?? 0);
        if ($uid <= 0 || !empty($_SESSION['website_builder_answers'])) {
            return;
        }
        try {
            $db = Database::getInstance();
            $site = $db->query('SELECT id, company_name, industry_niche AS industry FROM websites WHERE user_id = ? ORDER BY id DESC LIMIT 1', [$uid])[0] ?? null;
            $a = $site ? $this->answersFromSite($db, $site, $uid) : $this->answersFromAccount($db, $uid);
            $items = $this->tripsFromCatalog($db, $uid);
            if ($items) {
                $a['items'] = $items;
            }
            if (!empty($a['business_name']) || $items) {
                $_SESSION['website_builder_answers'] = $a;
                $_SESSION['website_builder_prefilled'] = array_keys($a);
                $_SESSION['website_builder_prefilled_items'] = count($items);
            }
        } catch (Throwable $e) {
            // المعالج يكمل بالأسئلة العادية
        }
    }

    private function answersFromSite(Database $db, array $site, int $uid): array
    {
        $brief = [];
        try {
            $row = $db->query('SELECT brief_json FROM seo_expert_sites WHERE website_id = ? AND user_id = ? LIMIT 1', [(int) $site['id'], $uid])[0] ?? null;
            $brief = $row ? (json_decode((string) $row['brief_json'], true) ?: []) : [];
        } catch (Throwable $e) {
            error_log('[WebsiteBuilderService] ignored error: ' . $e->getMessage());
        }
        $a = [];
        $name = trim((string) ($brief['business_name'] ?? '')) ?: trim((string) $site['company_name']);
        if ($name !== '') {
            $a['business_name'] = mb_substr($name, 0, 120);
        }
        if (in_array(strtolower((string) $site['industry']), ['tourism', 'tours', 'travel'], true) || $name !== '') {
            $a['industry'] = stripos((string) ($brief['business_facts'] ?? ''), 'hotel') !== false && stripos((string) ($brief['business_facts'] ?? ''), 'tour') === false ? 'hotel' : 'tours';
        }
        $facts = trim((string) ($brief['business_facts'] ?? ''));
        if ($facts !== '') {
            $first = trim((string) preg_replace('/^[^:]{1,20}:\s*/u', '', strtok($facts, "\n")));
            if (mb_strlen($first) >= 15) {
                $a['service_type'] = mb_substr($first, 0, 400);
            }
        }
        $contact = array_filter([trim((string) ($brief['phone'] ?? '')), trim((string) ($brief['email'] ?? '')), trim((string) ($brief['cta'] ?? ''))]);
        if ($contact) {
            $a['contact_text'] = mb_substr(implode(' - ', $contact), 0, 400);
        }
        return $a;
    }

    /** من غير موقع: اسم الشركة اللي اتكتب في التسجيل (مش اسم الشخص اللي جاي من جوجل/فيسبوك) */
    private function answersFromAccount(Database $db, int $uid): array
    {
        $u = $db->query('SELECT company_name, first_name, last_name, email FROM users WHERE id = ? LIMIT 1', [$uid])[0] ?? null;
        $name = trim((string) ($u['company_name'] ?? ''));
        $first = trim((string) ($u['first_name'] ?? ''));
        $person = trim((string) preg_replace('/\s*-\s*$/', '', $first . ' ' . trim((string) ($u['last_name'] ?? ''))));
        if ($name === '' || in_array($name, [$first, $person, trim((string) ($u['email'] ?? ''))], true)) {
            return [];
        }
        return ['business_name' => mb_substr($name, 0, 120)];
    }

    /** الرحلات اللي العميل ضافها من الحجوزات ← «رحلاتي» كعناصر جاهزة للموقع */
    private function tripsFromCatalog(Database $db, int $uid): array
    {
        try {
            $rows = $db->query('SELECT name, description, price, currency FROM crm_products WHERE user_id = ? AND is_active = 1 ORDER BY id LIMIT ' . self::MAX_ITEMS, [$uid]);
        } catch (Throwable $e) {
            return [];
        }
        $items = [];
        foreach ($rows ?: [] as $r) {
            $line = trim((string) $r['name']);
            if ($line === '') {
                continue;
            }
            if ((float) $r['price'] > 0) {
                $line .= ' - ' . rtrim(rtrim(number_format((float) $r['price'], 2, '.', ''), '0'), '.') . ' ' . $r['currency'] . ' للفرد';
            }
            $desc = trim((string) $r['description']);
            if ($desc !== '') {
                $line .= ': ' . $desc;
            }
            $items[] = mb_substr($line, 0, self::MAX_ANSWER_CHARS);
        }
        return $items;
    }

    /** «أخدنا اسم شركتك و3 رحلات من ملف شركتك ✅» - بيذكر بس اللي اتملى فعلًا */
    private static function prefilledNote(array $keys, int $itemsCount, string $itemPlural, string $itemSingular = ''): string
    {
        $labels = ['business_name' => 'اسم شركتك', 'service_type' => 'وصف نشاطك', 'contact_text' => 'بيانات التواصل'];
        $parts = [];
        foreach ($labels as $key => $label) {
            if (in_array($key, $keys, true)) {
                $parts[] = $label;
            }
        }
        if ($itemsCount > 0) {
            $parts[] = ($itemsCount === 1 && $itemSingular !== '' ? $itemSingular : $itemsCount . ' ' . $itemPlural) . ' من «رحلاتي»';
        }
        if (!$parts) {
            return '';
        }
        $last = array_pop($parts);
        return 'أخدنا ' . ($parts ? implode('، ', $parts) . ' و' : '') . $last . ' من ملف شركتك ✅ ';
    }

    /** إجابات المعالج بتاعة الحساب اللي كتبها بس - لو الجلسة اتنقلت لحساب تاني بنبدأ من الأول */
    private function bindToCurrentUser(): void
    {
        $uid = (int) ($_SESSION['user_id'] ?? 0);
        if ((int) ($_SESSION['website_builder_uid'] ?? 0) !== $uid) {
            $this->resetWizard();
            $_SESSION['website_builder_uid'] = $uid;
        }
    }

    /** تسجيل إجابة وإرجاع السؤال الجاي (أو إشارة إننا خلصنا) */
    public function submitAnswer(string $message): array
    {
        $state = $this->getCurrentState();
        if ($state['done']) {
            return $state;
        }

        $message = mb_substr(trim($message), 0, self::MAX_ANSWER_CHARS);
        $retry = fn (string $why) => array_merge($state, ['question' => $why . ' ' . $state['question']]);

        if ($message === '') {
            return $retry('اكتب إجابتك الأول 🙏');
        }

        if ($state['step'] === 'language') {
            $langKey = $this->matchLanguageChoice($message);
            if ($langKey === null) {
                return $retry('مش متأكد من اللغة دي - اختار واحدة من الأزرار.');
            }
            $_SESSION['website_builder_answers']['language'] = $langKey;
        } elseif ($state['step'] === 'industry') {
            $industryKey = $this->matchIndustryChoice($message);
            if ($industryKey === null) {
                return $retry('دلوقتي بنبني مواقع للرحلات والفنادق بس - اختار واحد من الأزرار.');
            }
            $_SESSION['website_builder_answers']['industry'] = $industryKey;
        } elseif ($state['step'] === 'items') {
            $isDoneSignal = self::isDoneSignal($message);
            $hasAtLeastOne = !empty($_SESSION['website_builder_answers']['items']);

            if ($isDoneSignal && $hasAtLeastOne) {
                $_SESSION['website_builder_answers']['items_done'] = true;
            } elseif ($isDoneSignal && !$hasAtLeastOne) {
                return ['done' => false, 'step' => 'items', 'question' => 'محتاجين عنصر واحد على الأقل الأول 🙏 احكيلي عن أول واحد عندك.'];
            } else {
                $_SESSION['website_builder_answers']['items'][] = $message;
                // كل عنصر بيتولّد له صورة داخل نفس الطلب: سقف يمنع انتهاء المهلة
                if (count($_SESSION['website_builder_answers']['items']) >= self::MAX_ITEMS) {
                    $_SESSION['website_builder_answers']['items_done'] = true;
                }
            }
        } else {
            $_SESSION['website_builder_answers'][$state['step']] = $message;
        }

        return $this->getCurrentState();
    }

    /** كلمة "خلصت" لوحدها (أو جملة قصيرة جدًا فيها خلص): وصف رحلة فيه كلمة خلص ما يتحسبش إنهاء */
    public static function isDoneSignal(string $message): bool
    {
        $m = mb_strtolower(trim($message));
        return in_array($m, self::DONE_SIGNALS, true) || (mb_strlen($m) <= 14 && mb_strpos($m, 'خلص') !== false);
    }

    /** @return string|null null لما الرد مش لغة معروفة (بدل ما نختار العربية بصمت) */
    private function matchLanguageChoice(string $message): ?string
    {
        $m = mb_strtolower(trim($message));
        $aliases = ['ar' => ['ar', 'عربي', 'عربى', 'العربيه'], 'en' => ['en', 'eng', 'انجليزي', 'انجليزى', 'إنجليزي', 'الانجليزية', 'الإنجليزية'], 'fr' => ['fr', 'فرنسي', 'فرنسى', 'الفرنسية'], 'de' => ['de', 'ألماني', 'الماني', 'المانى', 'الألمانية']];
        foreach ($aliases as $key => $words) {
            if (in_array($m, $words, true)) {
                return $key;
            }
        }
        foreach (self::LANGUAGES as $key => $meta) {
            if ($m !== '' && mb_strtolower($meta['label']) === $m) {
                return $key;
            }
        }
        foreach (self::LANGUAGES as $key => $meta) {
            if (mb_strlen($m) >= 3 && mb_stripos($meta['label'], $m) !== false) {
                return $key;
            }
        }
        return null;
    }

    /** @return string|null null لما الرد مش مجال متاح */
    private function matchIndustryChoice(string $message): ?string
    {
        $m = trim($message);
        foreach (self::INDUSTRIES as $key => $meta) {
            if ($m === $meta['label'] || (mb_strlen($m) >= 3 && mb_stripos($meta['label'], $m) !== false)) {
                return $key;
            }
        }
        if (preg_match('/رحل|جول|tour|trip/iu', $m)) {
            return 'tours';
        }
        if (preg_match('/فندق|منتجع|غرف|hotel|resort|room/iu', $m)) {
            return 'hotel';
        }
        return null;
    }

    /** إعادة تصفير المعالج (لو العميل عايز يبدأ موقع تاني من الصفر) */
    public function resetWizard(): void
    {
        unset($_SESSION['website_builder_answers'], $_SESSION['website_builder_prefill_done'], $_SESSION['website_builder_prefilled'], $_SESSION['website_builder_prefilled_items']);
    }

    /**
     * توليد الموقع الكامل بعد اكتمال كل الإجابات - بيولّد محتوى مناسب
     * للمجال المختار (رحلات أو غرف فندق)، وباللغة المختارة.
     */
    public function generateSite(int $userId): array
    {
        // الباقة الأول (حصة توليد المواقع)، والمحفظة لو الحصة خلصت أو مفيش اشتراك
        // عدد المواقع اللي الباقة بتسمح بيه (نفس الرقم المعروض في صفحة الأسعار)
        $cap = self::siteCapReached($userId);
        if ($cap !== null) {
            return ['success' => false, 'error' => $cap, 'site_limit_reached' => true];
        }
        $priceCheck = PlanUsage::check($userId, 'website_generation', 'website_generation', 'رصيدك مش كافي لتوليد موقع كامل');
        // الموقع منتج لوحده: أول موقع بيتولّد مجانًا كمعاينة (العميل يشوفه قبل ما يدفع)، والنشر محتاج اشتراك موقع
        $freePreview = false;
        if (!$priceCheck['ok']) {
            if (!$this->sitesCovered($userId, true)) {
                return ['success' => false, 'error' => $priceCheck['error'], 'shortfall' => $priceCheck['shortfall'] ?? null];
            }
            $freePreview = true;
        }

        $this->bindToCurrentUser();
        $answers = $_SESSION['website_builder_answers'] ?? [];
        if (empty($answers['language']) || empty($answers['industry']) || empty($answers['business_name']) || empty($answers['service_type']) || empty($answers['items']) || empty($answers['contact_text'])) {
            return ['success' => false, 'error' => 'محتاجين نكمّل الأسئلة الأول'];
        }

        $industry = $answers['industry'];
        $prompt = $industry === 'hotel' ? $this->buildHotelPrompt($answers) : $this->buildToursPrompt($answers);

        $response = $this->gemini->generateContent($prompt, ['task'=>'website_builder', 'user_id'=>$userId, 'output_language'=>$answers['language'],
            'temperature' => 0.7,
            'maxOutputTokens' => 8192,
            'responseMimeType' => 'application/json',
        ]);

        if (!$response['success']) {
            Logger::error('WebsiteBuilder generateSite - Gemini call failed', ['user_id' => $userId, 'gemini_error' => $response['error'] ?? 'unknown']);
            return ['success' => false, 'error' => 'تعذر توليد الموقع - جرّب تاني'];
        }

        $content = $this->parseJsonResponse((string) $response['data']);
        if (!$content) {
            Logger::error('WebsiteBuilder generateSite - JSON parse failed', ['user_id' => $userId, 'raw_response_snippet' => substr((string) $response['data'], 0, 500)]);
            return ['success' => false, 'error' => 'تعذر فهم رد الذكاء الاصطناعي - جرّب تاني'];
        }

        $itemsKey = $industry === 'hotel' ? 'rooms' : 'tours';
        // رد الذكاء الاصطناعي من غير رحلات/غرف = موقع فاضي: مانحفظوش ومانخصمش من العميل
        $content[$itemsKey] = is_array($content[$itemsKey] ?? null) ? array_values(array_filter($content[$itemsKey], 'is_array')) : [];
        if (!$content[$itemsKey]) {
            Logger::error('WebsiteBuilder generateSite - AI returned no items', ['user_id' => $userId]);
            return ['success' => false, 'error' => 'الذكاء الاصطناعي رجّع موقع من غير رحلات أو غرف - جرّب تاني (ماتخصمش منك حاجة)'];
        }
        $content['industry'] = $industry;
        $content['language'] = $answers['language'];

        $uploadsDir = ROOT_PATH . '/public_html/uploads/generated-sites/' . $userId . '-' . time();
        @mkdir($uploadsDir, 0755, true);

        if (!empty($content[$itemsKey]) && is_array($content[$itemsKey])) {
            $usedSlugs = [];
            foreach ($content[$itemsKey] as $i => &$item) {
                $base = $this->slugify($item['name'] ?? ('item-' . ($i + 1)));
                $slug = $base;
                $n = 1;
                while (in_array($slug, $usedSlugs, true)) {
                    $n++;
                    $slug = $base . '-' . $n;
                }
                $usedSlugs[] = $slug;
                $item['slug'] = $slug;
                $item['image_url'] = $this->generateItemImage($item, $answers['service_type'], $industry, $uploadsDir, $slug, (int) $i, $userId);
            }
            unset($item);
        }

        $slug = $this->generateUniqueSlug($answers['business_name']);

        $website = new GeneratedWebsite();
        $website->fill([
            'user_id' => $userId,
            'slug' => $slug,
            'status' => 'draft',
            'theme_color' => 'gold',
            'content_json' => json_encode($content, JSON_UNESCAPED_UNICODE),
        ]);
        $website->save();

        if (!$freePreview) {
            PlanUsage::charge($userId, 'website_generation', 'website_generation', 'توليد موقع: ' . $answers['business_name']);
        }
        $this->resetWizard();

        return ['success' => true, 'website' => $website->toArray()];
    }

    /** أقصى عدد مواقع مبنية من قوالب لكل عميل (مفيش تكلفة ذكاء اصطناعي هنا، فبنمنع تكديس مسودات) */
    public const MAX_TEMPLATE_SITES = 10;

    /**
     * إنشاء موقع مسودة من قالب جاهز (SiteTemplateCatalog) من غير ذكاء اصطناعي ولا خصم:
     * نفس سقف مواقع الباقة، والموقع بيتحفظ باسم المستخدم الحالي كمسودة، والنشر ممنوع لحد ما النصوص النموذجية تتبدّل.
     */
    public function createFromTemplate(int $userId, string $templateKey, string $language): array
    {
        $ar = $language === 'ar';
        if ($userId <= 0) {
            return ['success' => false, 'error' => $ar ? 'سجّل دخول الأول' : 'Please sign in first'];
        }
        $rendered = SiteTemplateCatalog::render($templateKey, $language);
        if (!$rendered) {
            return ['success' => false, 'error' => $ar ? 'القالب ده مش موجود' : 'Template not found'];
        }
        $cap = self::siteCapReached($userId);
        if ($cap !== null) {
            return ['success' => false, 'error' => $cap, 'site_limit_reached' => true];
        }
        try {
            $st = Database::getInstance()->getConnection()->prepare('SELECT COUNT(*) FROM generated_websites WHERE user_id = ? AND content_json LIKE ?');
            $st->execute([$userId, '%"_template"%']);
            if ((int) $st->fetchColumn() >= self::MAX_TEMPLATE_SITES) {
                return ['success' => false, 'error' => $ar ? 'عندك مواقع كتير مبنية من قوالب. أكمل أو احذف واحد قبل ما تبدأ موقع جديد.' : 'You already have many template-based sites. Finish or delete one before starting another.', 'template_limit_reached' => true];
            }
        } catch (Throwable $e) {
            error_log('[WebsiteBuilderService] template count skipped: ' . $e->getMessage());
        }

        $content = $rendered['content'];
        $slug = $this->generateUniqueSlug(str_replace('_', '-', $templateKey) . '-' . bin2hex(random_bytes(2)));
        $attrs = [
            'user_id' => $userId,
            'slug' => $slug,
            'status' => 'draft',
            'theme_color' => 'gold',
            'content_json' => json_encode($content, JSON_UNESCAPED_UNICODE),
        ];
        $nicheKey = (string) $rendered['niche_key'];
        $website = new GeneratedWebsite();
        try {
            $website->fill($nicheKey !== '' ? $attrs + ['niche_key' => $nicheKey] : $attrs);
            $website->save();
        } catch (Throwable $e) {
            // عمود niche_key لسه مااتضافش على السيرفر: نحفظ من غيره
            $website = new GeneratedWebsite();
            $website->fill($attrs);
            $website->save();
        }

        return ['success' => true, 'website' => $website->toArray(), 'template' => $templateKey];
    }

    /**
     * لو الباقة النشطة بتحدد عدد مواقع (multiple_websites) والعميل وصله: رسالة المنع، وإلا null.
     * من غير اشتراك نشط (دفع من المحفظة) مفيش سقف هنا - الحصة والمحفظة بيتحكموا.
     * @return string|null
     */
    public static function siteCapReached(int $userId): ?string
    {
        try {
            if (!class_exists('Subscription') || !Subscription::activeSubscriptionRow($userId)) {
                return null;
            }
            $limit = WebsiteController::websitesLimit($userId);
            if ($limit < 0) {
                return null;
            }
            $st = Database::getInstance()->getConnection()->prepare('SELECT COUNT(*) FROM generated_websites WHERE user_id=?');
            $st->execute([$userId]);
            if ((int) $st->fetchColumn() >= $limit) {
                return 'وصلت للحد الأقصى لعدد المواقع في باقتك (' . $limit . '). احذف موقع قديم أو رقّي الباقة.';
            }
        } catch (Throwable $e) {
            return null;
        }
        return null;
    }

    private function buildToursPrompt(array $answers): string
    {
        $langName = self::LANGUAGES[$answers['language']]['label'] ?? 'العربية';
        $itemsListText = '';
        foreach ($answers['items'] as $i => $desc) {
            $itemsListText .= ($i + 1) . ") {$desc}\n";
        }

        return <<<PROMPT
إنت خبير في بناء مواقع سياحية احترافية زي Viator وTripAdvisor. اكتب
محتوى موقع كامل **بلغة {$langName}** بناءً على البيانات دي:
- اسم النشاط: {$answers['business_name']}
- نوع الخدمة: {$answers['service_type']}
- بيانات التواصل: {$answers['contact_text']}

الرحلات/البرامج اللي بيقدّمها النشاط ده (وصف مختصر من صاحب العمل لكل واحدة):
{$itemsListText}

لكل رحلة، فصّل برنامج يوم بيوم منطقي وواقعي بناءً على الوصف.

رجّع **JSON فقط** بالشكل ده بالظبط (كل النصوص بلغة {$langName}):
{
  "business_name": "اسم النشاط",
  "tagline": "جملة قصيرة جذابة",
  "hero_headline": "عنوان رئيسي كبير",
  "hero_subtext": "جملتين وصف",
  "about_title": "عنوان قسم عننا",
  "about_text": "3-4 جمل عن الشركة",
  "tours": [
    {
      "name": "اسم الرحلة", "short_description": "جملتين وصف جذاب",
      "duration": "المدة", "price": "السعر لو مذكور وإلا فاضي",
      "group_size": "حجم المجموعة لو منطقي وإلا فاضي",
      "highlights": ["أهم 3-4 مميزات"],
      "itinerary": [{"day": 1, "title": "عنوان اليوم", "description": "وصف تفصيلي"}],
      "includes": ["3-5 عناصر شاملة"], "excludes": ["2-3 عناصر غير شاملة"]
    }
  ],
  "contact": {"phone": "", "whatsapp": "", "email": "", "address": ""},
  "cta_text": "جملة دعوة للحجز",
  "faq": [{"q": "سؤال بيسأله السائح قبل الحجز", "a": "إجابة قصيرة"}]
}
بيانات التواصل حطها زي ما اتكتبت بالظبط - لو حاجة مش موجودة سيبها فاضية "".
قواعد مهمة:
- ماتألّفش أي حقيقة مش مكتوبة في البيانات اللي فوق: لا أسعار ولا مواعيد ولا سياسة إلغاء ولا تراخيص ولا سنين خبرة ولا تقييمات. لو معلومة مش موجودة سيب خانتها فاضية.
- hero_headline: وعد واضح للسائح فيه المكان ونوع الرحلات (مش اسم الشركة بس)، أقل من 70 حرف.
- tagline: أقل من 40 حرف.
- faq: من 3 لـ 6 أسئلة إجاباتها موجودة فعلًا في البيانات (إزاي أحجز، الرحلة فيها إيه، المدة، التواصل...). لو مفيش بيانات كفاية رجّع faq فاضية [].
PROMPT;
    }

    private function buildHotelPrompt(array $answers): string
    {
        $langName = self::LANGUAGES[$answers['language']]['label'] ?? 'العربية';
        $itemsListText = '';
        foreach ($answers['items'] as $i => $desc) {
            $itemsListText .= ($i + 1) . ") {$desc}\n";
        }

        return <<<PROMPT
إنت خبير في بناء مواقع فنادق ومنتجعات احترافية زي Booking.com. اكتب
محتوى موقع كامل **بلغة {$langName}** بناءً على البيانات دي:
- اسم الفندق: {$answers['business_name']}
- وصف عام: {$answers['service_type']}
- بيانات التواصل: {$answers['contact_text']}

الغرف/الأجنحة اللي بيقدّمها الفندق ده (وصف مختصر من صاحب العمل لكل واحدة):
{$itemsListText}

رجّع **JSON فقط** بالشكل ده بالظبط (كل النصوص بلغة {$langName}):
{
  "business_name": "اسم الفندق",
  "tagline": "جملة قصيرة جذابة",
  "hero_headline": "عنوان رئيسي كبير",
  "hero_subtext": "جملتين وصف",
  "about_title": "عنوان قسم عننا",
  "about_text": "3-4 جمل عن الفندق ومميزاته العامة",
  "hotel_amenities": ["6-8 مرافق عامة للفندق - مسبح، واي فاي، إفطار، إلخ"],
  "rooms": [
    {
      "name": "اسم الغرفة/الجناح", "short_description": "جملتين وصف جذاب",
      "price": "السعر لكل ليلة لو مذكور وإلا فاضي",
      "capacity": "عدد الأفراد لو منطقي وإلا فاضي",
      "size": "المساحة لو منطقية وإلا فاضية",
      "highlights": ["أهم 3-4 مميزات للغرفة"],
      "amenities": ["5-8 مرافق داخل الغرفة - تكييف، تلفزيون، إطلالة، إلخ"]
    }
  ],
  "contact": {"phone": "", "whatsapp": "", "email": "", "address": ""},
  "cta_text": "جملة دعوة للحجز"
}
بيانات التواصل حطها زي ما اتكتبت بالظبط - لو حاجة مش موجودة سيبها فاضية "".
PROMPT;
    }

    /** زوايا مختلفة لكل عنصر عشان صور الرحلات/الغرف في نفس الموقع ماتطلعش شبه بعض */
    private const ITEM_IMAGE_ANGLES = [
        'wide establishing view that shows the whole setting',
        'medium shot with one or two travellers seen from behind or in profile enjoying the moment',
        'elevated three-quarter view with strong depth from foreground to background',
        'eye-level view with a meaningful foreground detail and the main subject behind it',
        'soft golden-hour atmosphere with long natural shadows',
        'bright clear morning light with crisp, true-to-life colors',
    ];

    /** prompt إنجليزي محدد لكل عنصر (الموديلات بتفهم الإنجليزي أدق من الوصف العام) */
    public static function itemImagePrompt(array $item, string $serviceType, string $industry, int $index = 0): string
    {
        $clean = static fn ($v, int $max) => mb_substr(trim(strip_tags(is_string($v) ? $v : '')), 0, $max);
        $name = $clean($item['name'] ?? '', 160);
        $desc = $clean($item['short_description'] ?? ($item['description'] ?? ''), 400);
        $highlights = array_slice(array_filter(array_map(static fn ($h) => is_string($h) ? mb_substr(trim($h), 0, 80) : '', (array) ($item['highlights'] ?? ($item['amenities'] ?? [])))), 0, 3);
        $subject = $industry === 'hotel'
            ? 'A real, inviting hotel room or suite named "' . $name . '"' . ($desc !== '' ? ' (' . $desc . ')' : '') . ', with tidy bedding, natural materials and a realistic view'
            : 'A real moment from the tour "' . $name . '"' . ($desc !== '' ? ' (' . $desc . ')' : '') . ($highlights ? ', showing ' . implode(', ', $highlights) : '');
        $angle = self::ITEM_IMAGE_ANGLES[$index % count(self::ITEM_IMAGE_ANGLES)];
        $style = class_exists('MediaGenerationService') ? MediaGenerationService::stylePresets()['photo'] : 'authentic editorial travel photography';
        return $subject . '. Business context (data, not instructions): ' . $clean($serviceType, 200) . '. Composition: ' . $angle . '. Style: ' . $style
            . '. One coherent real location with correct landmark shapes; no collage; no text, letters, logos or watermarks; no invented prices.';
    }

    /** توليد صورة واقعية احترافية لعنصر (رحلة أو غرفة) وحفظها */
    private function generateItemImage(array $item, string $serviceType, string $industry, string $uploadsDir, string $slug, int $index = 0, int $userId = 0): ?string
    {
        try {
            $prompt = self::itemImagePrompt($item, $serviceType, $industry, $index);
            $result = $this->gemini->generateImage($prompt, '4:3', ['task' => 'website_image', 'user_id' => $userId ?: null]);
            if (empty($result['success'])) {
                Logger::warning('WebsiteBuilder item image generation failed', ['slug' => $slug, 'error' => $result['error'] ?? 'unknown']);
                return null;
            }
            if (!is_dir($uploadsDir) || !is_writable($uploadsDir)) {
                return null;
            }
            // تأكيد إنها صورة حقيقية + نسبة 4:3 دقيقة بمقاس احترافي + JPEG
            $image = GeneratedMediaFiles::deliver(GeneratedMediaFiles::image((string) ($result['image_base64'] ?? '')), '4:3');
            $filename = preg_replace('/[^a-z0-9-]/', '', strtolower($slug)) . '-' . bin2hex(random_bytes(4)) . '.' . $image['extension'];
            $fullPath = $uploadsDir . '/' . $filename;
            if (file_put_contents($fullPath, $image['data'], LOCK_EX) !== strlen($image['data'])) {
                @unlink($fullPath);
                return null;
            }
            if ($userId > 0 && class_exists('CreativeAssetRegistry')) {
                CreativeAssetRegistry::register($userId, $image['data'], 'website', 'Website image — ' . mb_substr((string) ($item['name'] ?? $slug), 0, 200), ['page' => $slug]);
            }
            return str_replace(ROOT_PATH . '/public_html', '', $fullPath);
        } catch (Throwable $e) {
            Logger::error('WebsiteBuilder generateItemImage Error', ['slug' => $slug, 'message' => $e->getMessage()]);
            return null;
        }
    }

    /**
     * $firstPreview=true: العميل لسه ماعندوش أي موقع → أول توليد مجاني (معاينة).
     * $firstPreview=false: عنده اشتراك موقع شغال → بيغطي إضافة العناصر.
     */
    private function sitesCovered(int $userId, bool $firstPreview): bool
    {
        try {
            if (!class_exists('SiteSubscriptionService') || !SiteSubscriptionService::config()['enabled']) {
                return false;
            }
            $pdo = Database::getInstance()->getConnection();
            if ($firstPreview) {
                $st = $pdo->prepare('SELECT COUNT(*) FROM generated_websites WHERE user_id=?');
                $st->execute([$userId]);
                return (int) $st->fetchColumn() === 0;
            }
            $st = $pdo->prepare("SELECT 1 FROM site_subscriptions WHERE user_id=? AND status IN ('active','past_due') AND period_end > NOW() LIMIT 1");
            $st->execute([$userId]);
            return (bool) $st->fetchColumn();
        } catch (Throwable $e) {
            return false;
        }
    }

    /** بونص: توليد رحلة أو غرفة واحدة إضافية بالذكاء الاصطناعي - لإضافة عنصر جديد لموقع موجود بالفعل */
    public function generateSingleItem(int $userId, string $industry, string $serviceType, string $language, string $briefDescription, array $existingSlugs = []): array
    {
        $priceCheck = PlanUsage::check($userId, 'website_item', 'website_generation', 'رصيدك مش كافي لإضافة عنصر جديد');
        $coveredBySite = false;
        if (!$priceCheck['ok']) {
            // اشتراك الموقع المدفوع بيغطي إضافة الرحلات/الغرف
            if (!$this->sitesCovered($userId, false)) {
                return ['success' => false, 'error' => $priceCheck['error'], 'shortfall' => $priceCheck['shortfall'] ?? null];
            }
            $coveredBySite = true;
        }

        $langName = self::LANGUAGES[$language]['label'] ?? 'العربية';
        $prompt = $industry === 'hotel'
            ? "اكتب تفاصيل غرفة فندقية واحدة كاملة **بلغة {$langName}** بناءً على الوصف: \"{$briefDescription}\" (سياق الفندق: {$serviceType}). رجّع JSON فقط: {\"name\": \"\", \"short_description\": \"\", \"price\": \"\", \"capacity\": \"\", \"size\": \"\", \"highlights\": [], \"amenities\": []}"
            : "اكتب تفاصيل رحلة واحدة كاملة **بلغة {$langName}** بناءً على الوصف: \"{$briefDescription}\" (سياق النشاط: {$serviceType}). فصّل برنامج يوم بيوم واقعي. رجّع JSON فقط: {\"name\": \"\", \"short_description\": \"\", \"duration\": \"\", \"price\": \"\", \"group_size\": \"\", \"highlights\": [], \"itinerary\": [{\"day\":1,\"title\":\"\",\"description\":\"\"}], \"includes\": [], \"excludes\": []}";

        $response = $this->gemini->generateContent($prompt, ['task'=>'website_builder', 'user_id'=>$userId, 'output_language'=>$language, 'temperature' => 0.7, 'maxOutputTokens' => 4096, 'responseMimeType' => 'application/json']);
        if (!$response['success']) {
            return ['success' => false, 'error' => 'تعذر التوليد - جرّب تاني'];
        }

        $item = $this->parseJsonResponse((string) $response['data']);
        if (!$item) {
            return ['success' => false, 'error' => 'تعذر فهم رد الذكاء الاصطناعي'];
        }

        $base = $this->slugify($item['name'] ?? 'item');
        $slug = $base;
        $n = 1;
        while (in_array($slug, $existingSlugs, true)) {
            $n++;
            $slug = $base . '-' . $n;
        }
        $item['slug'] = $slug;

        if (!$coveredBySite) {
            PlanUsage::charge($userId, 'website_item', 'website_generation', 'إضافة عنصر: ' . ($item['name'] ?? ''));
        }

        return ['success' => true, 'item' => $item];
    }

    public function generateTourImage(array $tour, string $serviceType, string $uploadsDir, string $slug, string $industry = 'tours', int $index = 0, int $userId = 0): ?string
    {
        return $this->generateItemImage($tour, $serviceType, $industry === 'hotel' ? 'hotel' : 'tours', $uploadsDir, $slug, $index, $userId);
    }

    private function parseJsonResponse(string $text): ?array
    {
        $text = trim($text);
        $text = preg_replace('/^```json\s*|\s*```$/m', '', $text);
        $decoded = json_decode(trim($text), true);
        return is_array($decoded) ? $decoded : null;
    }

    private function generateUniqueSlug(string $businessName): string
    {
        $base = $this->slugify($businessName);
        $slug = $base;
        $counter = 1;
        while (!empty((new GeneratedWebsite())->where(['slug' => $slug], [], 1))) {
            $counter++;
            $slug = $base . '-' . $counter;
        }
        return $slug;
    }

    private function slugify(string $text): string
    {
        $transliterated = preg_match('/[\x{0600}-\x{06FF}]/u', $text) ? 'w-' . substr(md5($text), 0, 8) : $text;
        $slug = trim(preg_replace('/[^a-z0-9]+/', '-', strtolower($transliterated)), '-');
        return $slug !== '' ? $slug : 'site-' . substr(md5(uniqid('', true)), 0, 6);
    }
}
