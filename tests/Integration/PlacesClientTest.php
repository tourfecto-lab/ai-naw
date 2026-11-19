<?php

use PHPUnit\Framework\TestCase;

/** PlacesClient: API الجديد، الرجوع للقديم، الأخطاء، ومفيش مفتاح في الرسائل (من غير شبكة حقيقية) */
class PlacesClientTest extends TestCase
{
    private const KEY = 'AIzaSyFAKEKEYFORTESTS_1234567890abcdef';
    private array $calls = [];
    private SystemSettingsService $settings;

    protected function setUp(): void
    {
        $this->settings = new SystemSettingsService();
        foreach (['places_api_mode', 'places_working_mode', 'places_daily_limit'] as $k) {
            $this->settings->set($k, '');
        }
        PlacesClient::resetMemory();
        $this->calls = [];
    }

    protected function tearDown(): void
    {
        foreach (['places_api_mode', 'places_working_mode', 'places_daily_limit'] as $k) {
            $this->settings->set($k, '');
        }
        PlacesClient::resetMemory();
    }

    private function client(callable $handler): PlacesClient
    {
        return new PlacesClient(self::KEY, function (string $m, string $url, array $h, ?string $b) use ($handler): array {
            $this->calls[] = ['m' => $m, 'url' => $url, 'h' => $h, 'b' => $b];
            return $handler($m, $url, $h, $b);
        });
    }

    private static function newOk(): array
    {
        return ['http' => 200, 'error' => '', 'body' => json_encode(['places' => [[
            'id' => 'ChIJabc', 'displayName' => ['text' => 'Nile Tours', 'languageCode' => 'en'],
            'formattedAddress' => 'Cairo, Egypt', 'rating' => 4.6, 'userRatingCount' => 120,
            'location' => ['latitude' => 30.04, 'longitude' => 31.23], 'websiteUri' => 'https://nile.example',
            'internationalPhoneNumber' => '+20 100 000 0000', 'types' => ['travel_agency'], 'photos' => [['name' => 'places/x/photos/1'], ['name' => 'places/x/photos/2']],
        ]]])];
    }

    private static function newDenied(): array
    {
        return ['http' => 403, 'error' => '', 'body' => json_encode(['error' => ['code' => 403, 'status' => 'PERMISSION_DENIED',
            'message' => 'Places API (New) has not been used in project 123 before or it is disabled.', 'details' => [['reason' => 'SERVICE_DISABLED']]]])];
    }

    private static function legacyDenied(): array
    {
        return ['http' => 200, 'error' => '', 'body' => json_encode(['status' => 'REQUEST_DENIED',
            'error_message' => "You're calling a legacy API, which is not enabled for your project."])];
    }

    private static function legacyOk(): array
    {
        return ['http' => 200, 'error' => '', 'body' => json_encode(['status' => 'OK', 'results' => [['place_id' => 'L1', 'name' => 'Old Tours', 'photos' => [['photo_reference' => 'a']]]]])];
    }

    public function testNewApiSuccessMapsToLegacyFieldNames(): void
    {
        $c = $this->client(fn () => self::newOk());
        $r = $c->textSearch('tours in Cairo', ['place_id', 'name', 'formatted_address', 'rating', 'user_ratings_total', 'geometry', 'website', 'international_phone_number', 'types', 'photos']);
        $this->assertTrue($r['ok']);
        $this->assertSame('new', $r['mode']);
        $p = $r['results'][0];
        $this->assertSame('ChIJabc', $p['place_id']);
        $this->assertSame('Nile Tours', $p['name']);
        $this->assertSame('Cairo, Egypt', $p['formatted_address']);
        $this->assertSame(4.6, $p['rating']);
        $this->assertSame(120, $p['user_ratings_total']);
        $this->assertSame(30.04, $p['geometry']['location']['lat']);
        $this->assertSame(31.23, $p['geometry']['location']['lng']);
        $this->assertSame('https://nile.example', $p['website']);
        $this->assertSame('+20 100 000 0000', $p['international_phone_number']);
        $this->assertSame(['travel_agency'], $p['types']);
        $this->assertSame(2, $p['photos_count']);
        $this->assertCount(1, $this->calls);
        $this->assertStringStartsWith('https://places.googleapis.com/v1/places:searchText', $this->calls[0]['url']);
        $hdr = implode("\n", $this->calls[0]['h']);
        $this->assertStringContainsString('X-Goog-Api-Key: ' . self::KEY, $hdr);
        $this->assertStringContainsString('X-Goog-FieldMask: places.id,places.displayName', $hdr);
        $this->assertStringNotContainsString(self::KEY, $this->calls[0]['url']);
    }

    public function testDetailsUsesPlaceUrlAndMinimalMask(): void
    {
        $c = $this->client(fn () => ['http' => 200, 'error' => '', 'body' => json_encode(['id' => 'P1', 'websiteUri' => 'https://x.example', 'displayName' => ['text' => 'X']])]);
        $r = $c->details('P1', ['website', 'name']);
        $this->assertTrue($r['ok']);
        $this->assertSame('https://x.example', $r['result']['website']);
        $this->assertSame('https://places.googleapis.com/v1/places/P1', $this->calls[0]['url']);
        $this->assertStringContainsString('X-Goog-FieldMask: websiteUri,displayName', implode("\n", $this->calls[0]['h']));
    }

    public function testFindPlaceReturnsLegacyShape(): void
    {
        $c = $this->client(fn () => ['http' => 200, 'error' => '', 'body' => json_encode(['places' => [['id' => 'F1', 'displayName' => ['text' => 'Biz'], 'rating' => 4.0, 'userRatingCount' => 9, 'businessStatus' => 'OPERATIONAL', 'regularOpeningHours' => ['openNow' => true]]]])]);
        $r = $c->findPlace('Biz Cairo');
        $this->assertSame('OK', $r['status']);
        $c0 = $r['candidates'][0];
        $this->assertSame('F1', $c0['place_id']);
        $this->assertSame('OPERATIONAL', $c0['business_status']);
        $this->assertNotEmpty($c0['opening_hours']);
    }

    public function testFallsBackToLegacyWhenNewApiNotEnabledAndRemembersMode(): void
    {
        $c = $this->client(function ($m, $url) {
            return strpos($url, 'places.googleapis.com') !== false ? self::newDenied() : self::legacyOk();
        });
        $r = $c->textSearch('x');
        $this->assertTrue($r['ok']);
        $this->assertSame('legacy', $r['mode']);
        $this->assertSame('L1', $r['results'][0]['place_id']);
        $this->assertSame(1, $r['results'][0]['photos_count']);
        $this->assertCount(2, $this->calls);
        $this->assertSame('legacy', $c->rememberedMode());

        // النداء التاني بيبدأ بالقديم مباشرة (مفيش محاولة للجديد)
        $this->calls = [];
        $r2 = $c->textSearch('y');
        $this->assertSame('legacy', $r2['mode']);
        $this->assertCount(1, $this->calls);
        $this->assertStringContainsString('maps.googleapis.com/maps/api/place/textsearch', $this->calls[0]['url']);

        // الذاكرة بتتقرا من الإعدادات كمان (عملية تانية)
        PlacesClient::resetMemory();
        $this->assertSame('legacy', $this->client(fn () => self::legacyOk())->rememberedMode());
    }

    public function testBothFailGivesClearErrorAndNeverLeaksKey(): void
    {
        $c = $this->client(function ($m, $url) {
            return strpos($url, 'places.googleapis.com') !== false ? self::newDenied() : self::legacyDenied();
        });
        $r = $c->textSearch('x');
        $this->assertFalse($r['ok']);
        $this->assertSame('api_not_enabled', $r['error']);
        $this->assertStringContainsString('new:', $r['message']);
        $this->assertStringContainsString('legacy:', $r['message']);
        $this->assertStringNotContainsString(self::KEY, json_encode($r));
        $this->assertStringContainsString('Places API (New)', PlacesClient::hint($r['error']));
    }

    public function testKeyIsScrubbedFromTransportErrors(): void
    {
        $c = $this->client(fn () => ['http' => 0, 'body' => '', 'error' => 'Could not resolve https://x/?key=' . self::KEY]);
        $r = $c->textSearch('x');
        $this->assertFalse($r['ok']);
        $this->assertSame('network', $r['error']);
        $this->assertStringNotContainsString(self::KEY, json_encode($r));
        $this->assertStringContainsString('[key]', $r['message']);
    }

    public function testInvalidKeyDoesNotFallBack(): void
    {
        $c = $this->client(fn () => ['http' => 400, 'error' => '', 'body' => json_encode(['error' => ['code' => 400, 'status' => 'INVALID_ARGUMENT', 'message' => 'API key not valid. Please pass a valid API key.']])]);
        $r = $c->textSearch('x');
        $this->assertSame('invalid_key', $r['error']);
        $this->assertCount(1, $this->calls);
    }

    public function testClassify(): void
    {
        $this->assertSame('billing_disabled', PlacesClient::classify(200, 'REQUEST_DENIED', 'You must enable Billing on the Google Cloud Project'));
        $this->assertSame('key_restricted', PlacesClient::classify(200, 'REQUEST_DENIED', 'This IP address is not authorized. API keys with referer restrictions cannot be used'));
        $this->assertSame('key_restricted', PlacesClient::classify(403, 'PERMISSION_DENIED API_KEY_SERVICE_BLOCKED', 'Requests to this API are blocked'));
        $this->assertSame('quota_exceeded', PlacesClient::classify(200, 'OVER_QUERY_LIMIT', ''));
        $this->assertSame('quota_exceeded', PlacesClient::classify(429, 'RESOURCE_EXHAUSTED', ''));
        $this->assertSame('api_not_enabled', PlacesClient::classify(200, 'REQUEST_DENIED', "You're calling a legacy API, which is not enabled for your project."));
    }

    public function testForcedModesDoNotFallBack(): void
    {
        $this->settings->set('places_api_mode', 'new');
        $r = $this->client(fn () => self::newDenied())->textSearch('x');
        $this->assertFalse($r['ok']);
        $this->assertCount(1, $this->calls);

        $this->settings->set('places_api_mode', 'legacy');
        $this->calls = [];
        $r = $this->client(fn () => self::legacyOk())->textSearch('x');
        $this->assertSame('legacy', $r['mode']);
        $this->assertCount(1, $this->calls);
    }

    public function testResultsAreCachedBriefly(): void
    {
        $c = $this->client(fn () => self::newOk());
        $c->textSearch('same');
        $c->textSearch('same');
        $this->assertCount(1, $this->calls);
        $c->textSearch('other');
        $this->assertCount(2, $this->calls);
    }

    public function testDailyLimitBlocksCalls(): void
    {
        $this->settings->set('places_daily_limit', '1');
        $this->settings->set('places_calls_' . date('Ymd'), '1');
        $r = $this->client(fn () => self::newOk())->textSearch('x');
        $this->assertSame('budget_exceeded', $r['error']);
        $this->assertCount(0, $this->calls);
        $this->settings->set('places_daily_limit', '');
        $this->settings->set('places_calls_' . date('Ymd'), '');
    }

    public function testNotConfigured(): void
    {
        $r = (new PlacesClient('', fn () => self::newOk()))->textSearch('x');
        $this->assertSame('not_configured', $r['error']);
    }

    public function testTestConnectionReportsMode(): void
    {
        $r = $this->client(fn ($m, $url) => strpos($url, 'places.googleapis.com') !== false ? self::newDenied() : self::legacyOk())->testConnection();
        $this->assertTrue($r['ok']);
        $this->assertSame('legacy', $r['mode']);
    }

    public function testRecordCheckStoresSanitizedRowAndHealthShowsIt(): void
    {
        IntegrationsController::recordCheck('google_maps', false, 'REQUEST_DENIED - legacy API not enabled key=' . self::KEY, 200, 'api_not_enabled', 'فعّل Places API (New)');
        $row = json_decode($this->settings->get('integration_last_check_google_maps', ''), true);
        $this->assertSame('failed', $row['status']);
        $this->assertSame(200, $row['http']);
        $this->assertSame('api_not_enabled', $row['code']);
        $this->assertStringNotContainsString(self::KEY, json_encode($row));

        $line = PlatformHealthService::brokenLine(['label' => 'Google Maps / Places API', 'last_check_message' => $row['message'], 'last_check_hint' => '', 'last_checked_at' => date('Y-m-d H:i:s', time() - 3 * 3600)]);
        $this->assertStringContainsString('Google Maps / Places API: REQUEST_DENIED', $line);
        $this->assertStringContainsString('آخر اختبار منذ 3 ساعة', $line);
        $this->assertStringNotContainsString(self::KEY, $line);
    }

    /** قرار المالك: Places متوقف افتراضيًا (كان بيسحب فلوس من غير فايدة): مفيش نداء HTTP ومفيش عطل ظاهر في الصحة */
    public function testPlacesIsOffByDefaultAndMakesNoHttpCall(): void
    {
        $settings = new SystemSettingsService();
        $old = (string) $settings->get('places_enabled', '0');
        $settings->set('places_enabled', '0');
        try {
            $this->assertFalse(PlacesClient::enabled());
            // نقل ما بيتحقنش => نفس مسار الإنتاج: لازم يقف قبل أي طلب شبكة
            $r = (new PlacesClient('AIzaFAKEKEY1234567890'))->textSearch('hotels cairo');
            $this->assertFalse($r['ok']);
            $this->assertSame('disabled_by_owner', $r['error']);
            $this->assertFalse((new PlacesClient('AIzaFAKEKEY1234567890'))->isConfigured());
            $t = (new PlacesClient('AIzaFAKEKEY1234567890'))->testConnection();
            $this->assertSame('disabled_by_owner', $t['error']);
            $settings->set('places_enabled', '1');
            $this->assertTrue(PlacesClient::enabled());
        } finally {
            $settings->set('places_enabled', $old);
        }
    }
}
