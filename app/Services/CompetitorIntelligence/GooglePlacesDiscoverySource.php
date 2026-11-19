<?php

/**
 * Tourfecto - Competitor Intelligence: Google Places Discovery Source
 * @version 1.0.0
 *
 * مصدر اكتشاف خارجي حقيقي يستخدم Google Places API (Text Search +
 * Place Details) عشان يلاقي أنشطة تجارية حقيقية بنفس القطاع/الدولة -
 * بيانات فعلية من دليل جوجل العام، مش مُخترعة.
 *
 * يعيد استخدام مفتاح Google Maps/Places - نفس المفتاح المُستخدم في
 * خريطة GBP (GoogleBusinessContentController)، وبقى دلوقتي قابل
 * للتعديل من لوحة تحكم الأدمن (Super Admin > الإعدادات > Google Maps /
 * Places) بدل ما يتحدد من .env بس - بنفس أسلوب GeminiClient بالظبط:
 * SystemSettingsService أولاً، ولو مش متسجّل فيها بيرجع لقيمة .env
 * الاحتياطية. لو المفتاح غير موجود أو الطلب فشل (مثلاً Places API مش
 * مفعّلة على نفس المشروع)، يرجّع available=false بسبب واضح - لا يخترع
 * نتائج بديلة أبدًا.
 */
class GooglePlacesDiscoverySource implements CompetitorDiscoverySourceInterface
{
    private const MAX_RESULTS = 6;
    private ?PlacesClient $client = null;

    public function discover(array $context): array
    {
        $apiKey = $this->resolveApiKey();
        if ($apiKey === '') {
            return ['available' => false, 'reason' => 'google_maps_api_key_not_configured', 'candidates' => []];
        }

        $industry = trim((string) ($context['industry'] ?? ''));
        $country = trim((string) ($context['country'] ?? ''));

        if ($industry === '') {
            return ['available' => false, 'reason' => 'missing_industry_for_search_query', 'candidates' => []];
        }

        $query = $industry . ($country !== '' ? " in {$country}" : '');
        $searchResult = $this->textSearch($query, $apiKey);

        if (!$searchResult['success']) {
            return ['available' => false, 'reason' => 'google_places_request_failed: ' . $searchResult['error'], 'candidates' => []];
        }

        $candidates = [];
        foreach (array_slice($searchResult['places'], 0, self::MAX_RESULTS) as $place) {
            $details = $this->placeDetails($place['place_id'] ?? '', $apiKey);
            $candidates[] = [
                'name' => $place['name'] ?? 'Unknown',
                'website' => $details['website'] ?? null,
                'industry' => $industry,
                'country' => $country ?: null,
                'category' => 'potential', // من دليل عام - يحتاج مراجعة المستخدم قبل اعتباره منافس مباشر
                'confidence' => !empty($details['website']) ? 'medium' : 'low',
            ];
        }

        return ['available' => true, 'reason' => null, 'candidates' => $candidates];
    }

    public function sourceName(): string
    {
        return 'google_places';
    }

    /**
     * الأولوية لمفتاح لوحة الأدمن (system_settings.google_maps_api_key)،
     * واحتياطيًا GOOGLE_MAPS_API_KEY من .env لو الأدمن لسه ما ضبطش
     * الإعداد من اللوحة.
     */
    private function resolveApiKey(): string
    {
        if (class_exists('SystemSettingsService')) {
            $fromAdminPanel = (new SystemSettingsService())->get('google_maps_api_key', defined('GOOGLE_MAPS_API_KEY') ? GOOGLE_MAPS_API_KEY : '');
            if ($fromAdminPanel !== '') {
                return $fromAdminPanel;
            }
        }
        return defined('GOOGLE_MAPS_API_KEY') ? GOOGLE_MAPS_API_KEY : '';
    }

    private function textSearch(string $query, string $apiKey): array
    {
        $r = $this->client($apiKey)->textSearch($query, ['place_id', 'name'], self::MAX_RESULTS);
        if (!$r['ok']) {
            return ['success' => false, 'error' => (string) $r['error'], 'places' => []];
        }
        return ['success' => true, 'error' => null, 'places' => $r['results']];
    }

    private function placeDetails(string $placeId, string $apiKey): array
    {
        if ($placeId === '') {
            return [];
        }
        $r = $this->client($apiKey)->details($placeId, ['website', 'name']);
        if (!$r['ok']) {
            return [];
        }
        return ['website' => $r['result']['website'] ?? null];
    }

    private function client(string $apiKey): PlacesClient
    {
        return $this->client ??= new PlacesClient($apiKey);
    }
}
