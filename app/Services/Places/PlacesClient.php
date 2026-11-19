<?php

/**
 * Tourfecto - عميل Google Places موحّد (خارج مسارات GoogleBusiness)
 *
 * بيجرّب Places API (New) الأول (places.googleapis.com/v1) ولو جوجل ردّت إن الـ API
 * مش مفعّل على المشروع أو المفتاح مقيّد، بيرجع تلقائي للـ API القديم
 * (maps.googleapis.com/maps/api/place/*) ويفتكر الوضع اللي اشتغل 24 ساعة.
 * النتيجة بترجع بأسماء الحقول القديمة (name, formatted_address, rating,
 * user_ratings_total, geometry.location, place_id, website,
 * international_phone_number, types, photos) عشان اللي بينادي مايتغيّرش.
 *
 * الإعدادات (system_settings):
 *   places_api_mode        auto (افتراضي) | new | legacy
 *   places_daily_limit     حد أقصى لعدد النداءات في اليوم (0/فاضي = بلا حد)
 *   places_working_mode    (بيتكتب هنا) "new|legacy" + وقت آخر نجاح
 *
 * المفتاح مابيتسجلش ولا بيظهر في أي رسالة.
 */
class PlacesClient
{
    public const MODE_NEW = 'new';
    public const MODE_LEGACY = 'legacy';
    public const REMEMBER_SECONDS = 86400;
    public const CACHE_SECONDS = 600;

    private const NEW_BASE = 'https://places.googleapis.com/v1';
    private const LEGACY_BASE = 'https://maps.googleapis.com/maps/api/place';
    private const TIMEOUT = 12;

    /** اسم الحقل القديم => اسم الحقل في الـ API الجديد */
    private const FIELD_MAP = [
        'place_id' => 'id',
        'name' => 'displayName',
        'formatted_address' => 'formattedAddress',
        'rating' => 'rating',
        'user_ratings_total' => 'userRatingCount',
        'geometry' => 'location',
        'website' => 'websiteUri',
        'international_phone_number' => 'internationalPhoneNumber',
        'types' => 'types',
        'photos' => 'photos',
        'opening_hours' => 'regularOpeningHours',
        'business_status' => 'businessStatus',
    ];

    private const DEFAULT_SEARCH_FIELDS = ['place_id', 'name', 'formatted_address', 'rating', 'user_ratings_total', 'geometry', 'types', 'business_status'];

    private string $apiKey;
    /** @var callable function(string $method, string $url, array $headers, ?string $body): array{http:int, body:string, error:string} */
    private $transport;
    /** @var array<string,array> */
    private static array $memory = [];
    /** @var array<string,array{0:int,1:array}> */
    private static array $localCache = [];

    public function __construct(?string $apiKey = null, ?callable $transport = null)
    {
        $this->apiKey = $apiKey !== null ? trim($apiKey) : self::resolveKey();
        $this->injected = $transport !== null;
        $this->transport = $transport ?? [self::class, 'defaultTransport'];
    }

    /** @var bool نقل (transport) متحقن من برّه (اختبارات): بيتخطى مفتاح الإيقاف */
    private $injected = false;

    /**
     * مفتاح الإيقاف الرئيسي (قرار المالك): Places API كان بيسحب فلوس على تسويق المنصة من غير فايدة.
     * الافتراضي متوقف؛ بيتشغّل بس لو system_settings.places_enabled = '1'. لما يبقى متوقف مفيش ولا نداء HTTP لجوجل ومفيش تكلفة.
     */
    public static function enabled(): bool
    {
        try {
            return (string) (new SystemSettingsService())->get('places_enabled', '0') === '1';
        } catch (Throwable $e) {
            return false;
        }
    }

    /** مفتاح لوحة الأدمن أولاً، وبعدين ثابت .env */
    public static function resolveKey(): string
    {
        $key = '';
        try {
            $s = new SystemSettingsService();
            $key = trim($s->get('google_maps_api_key', '') ?: $s->get('integration_google_maps_api_key', ''));
        } catch (Throwable $e) {
            $key = '';
        }
        if ($key === '' && defined('GOOGLE_MAPS_API_KEY')) {
            $key = trim((string) GOOGLE_MAPS_API_KEY);
        }
        return $key;
    }

    public function isConfigured(): bool
    {
        return $this->apiKey !== '' && ($this->injected || self::enabled());
    }

    // ------------------------------------------------------------------ واجهة الاستخدام

    /**
     * @param string[]|null $fields أسماء الحقول القديمة المطلوبة
     * @return array{ok:bool, mode:?string, error:?string, message:string, http:int, results:array}
     */
    public function textSearch(string $query, ?array $fields = null, int $limit = 20): array
    {
        $fields = $fields ?: self::DEFAULT_SEARCH_FIELDS;
        return $this->run('textsearch', ['q' => $query, 'fields' => $fields, 'limit' => $limit], 'results');
    }

    /**
     * @param string[]|null $fields
     * @return array{ok:bool, mode:?string, error:?string, message:string, http:int, result:array}
     */
    public function details(string $placeId, ?array $fields = null): array
    {
        if (trim($placeId) === '') {
            return $this->fail('invalid_request', 'place_id فاضي', 0, null, 'result');
        }
        return $this->run('details', ['id' => $placeId, 'fields' => $fields ?: self::DEFAULT_SEARCH_FIELDS], 'result');
    }

    /**
     * بديل findplacefromtext: بيرجّع نفس الشكل القديم (status + candidates).
     * @param string[]|null $fields
     * @return array{ok:bool, mode:?string, error:?string, message:string, http:int, candidates:array, status:string}
     */
    public function findPlace(string $input, ?array $fields = null): array
    {
        $fields = $fields ?: ['place_id', 'name', 'types', 'rating', 'user_ratings_total', 'opening_hours', 'business_status'];
        $r = $this->run('findplace', ['q' => $input, 'fields' => $fields, 'limit' => 3], 'candidates');
        $r['status'] = $r['ok'] ? ($r['candidates'] ? 'OK' : 'ZERO_RESULTS') : 'ERROR';
        return $r;
    }

    /** اختبار اتصال خفيف (بيطلب IDs بس، أرخص فئة) للوحة الأدمن والـ cron */
    public function testConnection(): array
    {
        if ($this->apiKey !== '' && !$this->injected && !self::enabled()) {
            return $this->fail('disabled_by_owner', 'Google Places متوقف بقرار الأدمن (places_enabled=0)', 0, null, 'results');
        }
        if (!$this->isConfigured()) {
            return $this->fail('not_configured', 'مفتاح Google Maps غير مضبوط', 0, null, 'results');
        }
        return $this->run('textsearch', ['q' => 'Cairo', 'fields' => ['place_id'], 'limit' => 1], 'results', false);
    }

    // ------------------------------------------------------------------ المنطق الداخلي

    private function run(string $op, array $params, string $dataKey, bool $useCache = true): array
    {
        if ($this->apiKey !== '' && !$this->injected && !self::enabled()) {
            return $this->fail('disabled_by_owner', 'Google Places متوقف بقرار الأدمن (places_enabled=0)', 0, null, $dataKey);
        }
        if (!$this->isConfigured()) {
            return $this->fail('not_configured', 'مفتاح Google Maps غير مضبوط', 0, null, $dataKey);
        }
        $order = $this->modeOrder();
        $ck = 'places_' . sha1($op . '|' . json_encode($params) . '|' . implode(',', $order));
        if ($useCache && ($hit = $this->cacheGet($ck)) !== null) {
            return $hit;
        }
        if (!$this->withinDailyLimit()) {
            return $this->fail('budget_exceeded', 'اتعدّى الحد اليومي لنداءات Places (places_daily_limit)', 0, null, $dataKey);
        }

        // حارس تكلفة المنصة (ميزانية Places الشهرية + kill switch): قبل أي نداء HTTP
        if (class_exists('CostGuard') && !CostGuard::allow('google_places', self::costPerCall())) {
            return $this->fail('budget_exceeded', (string) (CostGuard::lastReason() ?? 'ميزانية Places الشهرية خلصت'), 0, null, $dataKey);
        }

        $errors = [];
        $last = null;
        foreach ($order as $i => $mode) {
            $this->countCall();
            $r = $mode === self::MODE_NEW ? $this->callNew($op, $params, $dataKey) : $this->callLegacy($op, $params, $dataKey);
            if ($r['ok']) {
                $this->remember($mode);
                if ($useCache) {
                    $this->cachePut($ck, $r);
                }
                return $r;
            }
            $errors[] = $mode . ': ' . $r['message'];
            $last = $r;
            // نجرّب الوضع التاني بس لو الوضع ده "مش مفعّل / المفتاح مقيّد عليه"
            if (!in_array($r['error'], ['api_not_enabled', 'key_restricted'], true)) {
                break;
            }
        }
        $last = $last ?? $this->fail('request_failed', 'فشل غير معروف', 0, null, $dataKey);
        if (count($errors) > 1) {
            $last['message'] = $this->scrub(implode(' | ', $errors));
        }
        return $last;
    }

    /** @return string[] */
    private function modeOrder(): array
    {
        $mode = 'auto';
        try {
            $mode = strtolower(trim((new SystemSettingsService())->get('places_api_mode', 'auto')));
        } catch (Throwable $e) {
            $mode = 'auto';
        }
        if ($mode === self::MODE_NEW) {
            return [self::MODE_NEW];
        }
        if ($mode === self::MODE_LEGACY) {
            return [self::MODE_LEGACY];
        }
        $remembered = $this->rememberedMode();
        return $remembered === self::MODE_LEGACY ? [self::MODE_LEGACY, self::MODE_NEW] : [self::MODE_NEW, self::MODE_LEGACY];
    }

    public function rememberedMode(): ?string
    {
        $k = $this->apiKey;
        if (isset(self::$memory[$k]) && self::$memory[$k]['at'] > time() - self::REMEMBER_SECONDS) {
            return self::$memory[$k]['mode'];
        }
        try {
            $raw = (new SystemSettingsService())->get('places_working_mode', '');
            if (preg_match('/^(new|legacy)\|(\d+)$/', $raw, $m) && (int) $m[2] > time() - self::REMEMBER_SECONDS) {
                self::$memory[$k] = ['mode' => $m[1], 'at' => (int) $m[2]];
                return $m[1];
            }
        } catch (Throwable $e) {
            // مفيش ذاكرة: عادي
        }
        return null;
    }

    private function remember(string $mode): void
    {
        $prev = self::$memory[$this->apiKey]['mode'] ?? null;
        self::$memory[$this->apiKey] = ['mode' => $mode, 'at' => time()];
        if ($prev === $mode) {
            return; // مانكتبش في الداتابيز كل نداء
        }
        try {
            (new SystemSettingsService())->set('places_working_mode', $mode . '|' . time());
        } catch (Throwable $e) {
            error_log('[PlacesClient] remember failed: ' . $this->scrub($e->getMessage()));
        }
    }

    /** مسح الذاكرة المحلية (للاختبارات) */
    public static function resetMemory(): void
    {
        self::$memory = [];
        self::$localCache = [];
    }

    private function withinDailyLimit(): bool
    {
        try {
            $s = new SystemSettingsService();
            $limit = (int) $s->get('places_daily_limit', '0');
            if ($limit <= 0) {
                return true;
            }
            return (int) $s->get('places_calls_' . date('Ymd'), '0') < $limit;
        } catch (Throwable $e) {
            return true;
        }
    }

    /** تكلفة النداء الواحد المقدّرة بالدولار (Text Search/Details بحقول Pro): places_cost_per_call_usd لتعديلها */
    public static function costPerCall(): float
    {
        try {
            $v = (float) (new SystemSettingsService())->get('places_cost_per_call_usd', '0.035');
            return is_finite($v) && $v > 0 ? $v : 0.035;
        } catch (Throwable $e) {
            return 0.035;
        }
    }

    private function countCall(): void
    {
        if (class_exists('CostLedger')) {
            $ctx = CostLedger::context();
            CostLedger::record('google_places', (string) ($ctx['feature'] ?? 'places'), self::costPerCall(), 1);
        }
        try {
            $s = new SystemSettingsService();
            if ((int) $s->get('places_daily_limit', '0') <= 0) {
                return;
            }
            $k = 'places_calls_' . date('Ymd');
            $s->set($k, (string) ((int) $s->get($k, '0') + 1));
        } catch (Throwable $e) {
            // العدّاد مش حرج
        }
    }

    // ------------------------------------------------------------------ API الجديد

    private function callNew(string $op, array $params, string $dataKey): array
    {
        $fields = (array) $params['fields'];
        $newFields = [];
        foreach ($fields as $f) {
            if (isset(self::FIELD_MAP[$f])) {
                $newFields[] = self::FIELD_MAP[$f];
            }
        }
        $newFields = array_values(array_unique($newFields ?: ['id']));
        $headers = ['X-Goog-Api-Key: ' . $this->apiKey, 'Content-Type: application/json'];

        if ($op === 'details') {
            $headers[] = 'X-Goog-FieldMask: ' . implode(',', $newFields);
            $res = $this->send('GET', self::NEW_BASE . '/places/' . rawurlencode((string) $params['id']), $headers, null);
        } else {
            $headers[] = 'X-Goog-FieldMask: ' . implode(',', array_map(static fn ($f) => 'places.' . $f, $newFields));
            $body = json_encode(['textQuery' => (string) $params['q'], 'pageSize' => max(1, min(20, (int) $params['limit'])), 'languageCode' => 'en'], JSON_UNESCAPED_UNICODE);
            $res = $this->send('POST', self::NEW_BASE . '/places:searchText', $headers, $body);
        }
        if ($res['error'] !== '') {
            return $this->fail('network', 'السيرفر مش قادر يوصل لـ Google: ' . $res['error'], 0, self::MODE_NEW, $dataKey);
        }
        $j = json_decode($res['body'], true);
        if ($res['http'] < 200 || $res['http'] >= 300 || !is_array($j)) {
            $err = is_array($j) ? ($j['error'] ?? []) : [];
            $status = (string) ($err['status'] ?? '');
            $reasons = [];
            foreach ((array) ($err['details'] ?? []) as $d) {
                if (is_array($d) && isset($d['reason'])) {
                    $reasons[] = (string) $d['reason'];
                }
            }
            $msg = (string) ($err['message'] ?? '');
            $code = self::classify($res['http'], $status . ' ' . implode(' ', $reasons), $msg);
            return $this->fail($code, trim(($status ?: 'HTTP ' . $res['http']) . ' - ' . self::shortReason($code, $msg)), $res['http'], self::MODE_NEW, $dataKey);
        }

        if ($op === 'details') {
            return $this->okResult(self::MODE_NEW, $res['http'], $dataKey, self::mapNewPlace($j));
        }
        $list = [];
        foreach ((array) ($j['places'] ?? []) as $p) {
            if (is_array($p)) {
                $list[] = self::mapNewPlace($p);
            }
        }
        return $this->okResult(self::MODE_NEW, $res['http'], $dataKey, $list);
    }

    /** تحويل مكان من شكل الـ API الجديد لأسماء الحقول القديمة */
    public static function mapNewPlace(array $p): array
    {
        $o = [];
        if (isset($p['id'])) {
            $o['place_id'] = (string) $p['id'];
        }
        if (isset($p['displayName'])) {
            $o['name'] = is_array($p['displayName']) ? (string) ($p['displayName']['text'] ?? '') : (string) $p['displayName'];
        }
        if (isset($p['formattedAddress'])) {
            $o['formatted_address'] = (string) $p['formattedAddress'];
        }
        if (isset($p['rating'])) {
            $o['rating'] = (float) $p['rating'];
        }
        if (isset($p['userRatingCount'])) {
            $o['user_ratings_total'] = (int) $p['userRatingCount'];
        }
        if (isset($p['location']['latitude'], $p['location']['longitude'])) {
            $o['geometry'] = ['location' => ['lat' => (float) $p['location']['latitude'], 'lng' => (float) $p['location']['longitude']]];
        }
        if (isset($p['websiteUri'])) {
            $o['website'] = (string) $p['websiteUri'];
        }
        if (isset($p['internationalPhoneNumber'])) {
            $o['international_phone_number'] = (string) $p['internationalPhoneNumber'];
        }
        if (isset($p['types'])) {
            $o['types'] = array_values(array_map('strval', (array) $p['types']));
        }
        if (isset($p['businessStatus'])) {
            $o['business_status'] = (string) $p['businessStatus'];
        }
        if (isset($p['photos'])) {
            $photos = [];
            foreach ((array) $p['photos'] as $ph) {
                $photos[] = ['photo_reference' => (string) ($ph['name'] ?? ''), 'width' => (int) ($ph['widthPx'] ?? 0), 'height' => (int) ($ph['heightPx'] ?? 0)];
            }
            $o['photos'] = $photos;
            $o['photos_count'] = count($photos);
        }
        if (isset($p['regularOpeningHours']) && is_array($p['regularOpeningHours'])) {
            $o['opening_hours'] = ['open_now' => $p['regularOpeningHours']['openNow'] ?? null, 'weekday_text' => (array) ($p['regularOpeningHours']['weekdayDescriptions'] ?? [])];
        }
        return $o;
    }

    // ------------------------------------------------------------------ API القديم

    private function callLegacy(string $op, array $params, string $dataKey): array
    {
        $fields = implode(',', array_map('rawurlencode', (array) $params['fields']));
        $key = rawurlencode($this->apiKey);
        if ($op === 'details') {
            $url = self::LEGACY_BASE . '/details/json?place_id=' . rawurlencode((string) $params['id']) . '&fields=' . $fields . '&key=' . $key;
        } elseif ($op === 'findplace') {
            $url = self::LEGACY_BASE . '/findplacefromtext/json?inputtype=textquery&fields=' . $fields . '&input=' . rawurlencode((string) $params['q']) . '&key=' . $key;
        } else {
            $url = self::LEGACY_BASE . '/textsearch/json?query=' . rawurlencode((string) $params['q']) . '&key=' . $key;
        }
        $res = $this->send('GET', $url, [], null);
        if ($res['error'] !== '') {
            return $this->fail('network', 'السيرفر مش قادر يوصل لـ Google: ' . $res['error'], 0, self::MODE_LEGACY, $dataKey);
        }
        $j = json_decode($res['body'], true);
        if (!is_array($j)) {
            return $this->fail('request_failed', 'رد غير مفهوم من Google (HTTP ' . $res['http'] . ')', $res['http'], self::MODE_LEGACY, $dataKey);
        }
        $status = (string) ($j['status'] ?? '');
        if ($status !== 'OK' && $status !== 'ZERO_RESULTS') {
            $msg = (string) ($j['error_message'] ?? '');
            $code = self::classify($res['http'], $status, $msg);
            return $this->fail($code, trim($status . ' - ' . self::shortReason($code, $msg)), $res['http'], self::MODE_LEGACY, $dataKey);
        }
        $data = $op === 'details' ? (array) ($j['result'] ?? []) : (array) ($j[$op === 'findplace' ? 'candidates' : 'results'] ?? []);
        if (isset($data['photos']) && is_array($data['photos'])) {
            $data['photos_count'] = count($data['photos']);
        }
        if ($op !== 'details') {
            foreach ($data as $i => $row) {
                if (is_array($row) && isset($row['photos']) && is_array($row['photos'])) {
                    $data[$i]['photos_count'] = count($row['photos']);
                }
            }
        }
        return $this->okResult(self::MODE_LEGACY, $res['http'], $dataKey, $data);
    }

    // ------------------------------------------------------------------ أخطاء ورسائل

    /** تصنيف الخطأ لكود ثابت */
    public static function classify(int $http, string $status, string $message): string
    {
        $t = strtolower($status . ' ' . $message);
        if (strpos($t, 'billing') !== false) {
            return 'billing_disabled';
        }
        if (strpos($t, 'referer') !== false || strpos($t, 'referrer') !== false || strpos($t, 'ip address') !== false
            || strpos($t, 'api_key_service_blocked') !== false || strpos($t, 'api_key_http_referrer_blocked') !== false
            || strpos($t, 'api_key_ip_address_blocked') !== false || strpos($t, 'restriction') !== false
            || (strpos($t, 'blocked') !== false && strpos($t, 'api_key') !== false)) {
            return 'key_restricted';
        }
        if (strpos($t, 'legacy') !== false || strpos($t, 'not enabled') !== false || strpos($t, 'has not been used') !== false
            || strpos($t, 'service_disabled') !== false || strpos($t, 'is disabled') !== false || strpos($t, 'not authorized to use this api') !== false
            || ($http === 403 && strpos($t, 'permission_denied') !== false && strpos($t, 'invalid') === false)) {
            return 'api_not_enabled';
        }
        if (strpos($t, 'api key not valid') !== false || strpos($t, 'api_key_invalid') !== false || strpos($t, 'invalid') !== false || strpos($t, 'expired') !== false || $http === 401) {
            return 'invalid_key';
        }
        if (strpos($t, 'over_query_limit') !== false || strpos($t, 'resource_exhausted') !== false || strpos($t, 'quota') !== false || $http === 429) {
            return 'quota_exceeded';
        }
        if (strpos($t, 'invalid_request') !== false) {
            return 'invalid_request';
        }
        return 'request_failed';
    }

    private static function shortReason(string $code, string $message): string
    {
        $map = [
            'api_not_enabled' => 'API not enabled for this project',
            'key_restricted' => 'key restricted (IP/referrer/API list)',
            'billing_disabled' => 'billing not enabled',
            'quota_exceeded' => 'quota exceeded',
            'invalid_key' => 'invalid API key',
        ];
        if (isset($map[$code])) {
            return $map[$code];
        }
        return mb_substr(trim($message), 0, 120);
    }

    /** الخطوة الجاية بالعربي حسب كود الخطأ */
    public static function hint(string $code): string
    {
        switch ($code) {
            case 'api_not_enabled':
                return 'فعّل "Places API (New)" على نفس مشروع Google Cloud بتاع المفتاح: APIs & Services ← Library ← Places API (New) ← Enable.';
            case 'key_restricted':
                return 'المفتاح مقيّد (IP أو Referrer أو قائمة APIs). في Google Cloud ← Credentials ← المفتاح: خليه Application restriction = None (أو IP السيرفر) وضيف "Places API (New)" في API restrictions.';
            case 'billing_disabled':
                return 'الفوترة مقفولة على المشروع. فعّل Billing من Google Cloud ← Billing وربطه بالمشروع.';
            case 'quota_exceeded':
                return 'الحصة أو الحد اليومي خلص. شوف Google Cloud ← Quotas أو ارفع الحد، وجرّب بعد شوية.';
            case 'invalid_key':
                return 'المفتاح غلط أو منتهي. انسخ مفتاح جديد من Google Cloud ← Credentials وحطه في الأدمن ← الإعدادات ← Google Maps.';
            case 'not_configured':
                return 'حط مفتاح Google Maps في الأدمن ← الإعدادات ← Google Maps / Places.';
            case 'budget_exceeded':
                return 'اتعدّى places_daily_limit. ارفعه أو استنى لبكرة.';
            case 'network':
                return 'السيرفر مش واصل لـ Google. راجع الإنترنت/الفايروول وجرّب تاني.';
            default:
                return 'راجع رسالة الخطأ وجرّب تاني.';
        }
    }

    // ------------------------------------------------------------------ أدوات

    private function send(string $method, string $url, array $headers, ?string $body): array
    {
        try {
            $r = ($this->transport)($method, $url, $headers, $body);
        } catch (Throwable $e) {
            return ['http' => 0, 'body' => '', 'error' => $this->scrub($e->getMessage())];
        }
        return ['http' => (int) ($r['http'] ?? 0), 'body' => (string) ($r['body'] ?? ''), 'error' => $this->scrub((string) ($r['error'] ?? ''))];
    }

    /** النقل الافتراضي: SafeHttp + مهلة */
    public static function defaultTransport(string $method, string $url, array $headers, ?string $body): array
    {
        if (!function_exists('curl_init')) {
            return ['http' => 0, 'body' => '', 'error' => 'curl_extension_missing'];
        }
        $opts = [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => self::TIMEOUT,
            CURLOPT_CONNECTTIMEOUT => 6,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_CUSTOMREQUEST => $method,
            CURLOPT_HTTPHEADER => $headers,
        ];
        if ($body !== null) {
            $opts[CURLOPT_POSTFIELDS] = $body;
        }
        $r = SafeHttp::exec($url, $opts, 0);
        return ['http' => (int) $r['code'], 'body' => is_string($r['response']) ? $r['response'] : '', 'error' => (string) $r['error']];
    }

    /** شيل المفتاح (والشكل الشبيه بالمفاتيح) من أي نص */
    private function scrub(string $s): string
    {
        if ($this->apiKey !== '') {
            $s = str_replace([$this->apiKey, rawurlencode($this->apiKey), urlencode($this->apiKey)], '[key]', $s);
        }
        $s = (string) preg_replace('/AIza[0-9A-Za-z_\-]{20,}/', '[key]', $s);
        return (string) preg_replace('/([?&]key=)[^&\s]+/i', '$1[key]', $s);
    }

    private function okResult(string $mode, int $http, string $dataKey, array $data): array
    {
        return ['ok' => true, 'mode' => $mode, 'error' => null, 'message' => 'OK', 'http' => $http, $dataKey => $data];
    }

    private function fail(string $code, string $message, int $http, ?string $mode, string $dataKey): array
    {
        return ['ok' => false, 'mode' => $mode, 'error' => $code, 'message' => $this->scrub($message), 'http' => $http, $dataKey => []];
    }

    private function cacheGet(string $k): ?array
    {
        if (isset(self::$localCache[$k]) && self::$localCache[$k][0] > time()) {
            return self::$localCache[$k][1];
        }
        return null;
    }

    private function cachePut(string $k, array $v): void
    {
        if (count(self::$localCache) > 200) {
            self::$localCache = [];
        }
        self::$localCache[$k] = [time() + self::CACHE_SECONDS, $v];
    }
}
