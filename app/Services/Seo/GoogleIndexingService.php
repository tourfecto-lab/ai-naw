<?php
require_once __DIR__ . '/SeoPublicPageReader.php';

/**
 * Tourfecto - SEO: Google Indexing API Service (G3)
 * @version 1.0.0
 *
 * Google's specialized Indexing API accepts JobPosting pages and live streams
 * with BroadcastEvent embedded in VideoObject. Ordinary tourism pages/articles
 * use Search Console sitemaps and URL Inspection instead. Acceptance of this
 * notification never establishes that Google indexed the page.
 *   POST https://indexing.googleapis.com/v3/urlNotifications:publish
 *   { "url": "...", "type": "URL_UPDATED" }
 *
 * المصادقة: OAuth 2.0 عبر Service Account (JWT RS256 مُوقّع بـ openssl).
 * الإعداد: متغير البيئة `GOOGLE_SERVICE_ACCOUNT_JSON` (base64 للـ JSON
 * الخاص بحساب الخدمة - client_email + private_key + token_uri).
 *
 * الـ Guardrail (NO FAKE DATA): لو المفتاح مش متظبط، كل دالة ترجع
 * available=false بسبب واضح "google_service_account_not_configured"
 * من غير أي محاولة تخمين/اختلاق. **لم يُختبَر** (بيحتاج حساب خدمة Google
 * حقيقي + تفعيل Indexing API) - مُوثّق في COMPETITIVE_ANALYSIS.
 */
class GoogleIndexingService
{
    private const ENDPOINT = 'https://indexing.googleapis.com/v3/urlNotifications:publish';
    private const SCOPE = 'https://www.googleapis.com/auth/indexing';

    /** @var array|null creds محللة من GOOGLE_SERVICE_ACCOUNT_JSON */
    private $creds;
    private ?SeoPublicPageReader $reader;
    private $transport;

    public function __construct(?SeoPublicPageReader $reader = null, ?callable $transport = null)
    {
        $this->reader = $reader;
        $this->transport = $transport;
        $raw = (getenv('GOOGLE_SERVICE_ACCOUNT_JSON') ?: (isset($_ENV['GOOGLE_SERVICE_ACCOUNT_JSON']) ? (string) $_ENV['GOOGLE_SERVICE_ACCOUNT_JSON'] : false));
        if (!is_string($raw) || $raw === '') {
            $this->creds = null;
            return;
        }
        $decoded = json_decode(base64_decode($raw), true);
        if (is_array($decoded) && !empty($decoded['client_email']) && !empty($decoded['private_key'])) {
            $this->creds = $decoded;
        } else {
            $this->creds = null;
        }
    }

    /** هل حساب خدمة Google مهيأ فعلًا (creds صالحة) ويمكن استخدامه؟ */
    public function isConfigured(): bool
    {
        return $this->creds !== null && function_exists('openssl_sign');
    }

    /** سبب عدم التهيئة (للواجهة). */
    public function configReason(): ?string
    {
        if ($this->creds !== null) {
            return function_exists('openssl_sign') ? null : 'openssl extension missing';
        }
        return 'google_service_account_not_configured';
    }

    /** Content-type eligibility only, not a rich-results/schema validity verdict. */
    public static function eligibleContentType(string $html): ?string
    {
        if ($html === '' || strlen($html) > 1000000) return null;
        $doc = new DOMDocument();
        if (!@$doc->loadHTML($html, LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING)) return null;
        $nodes = [];
        $collect = static function (array $value) use (&$collect, &$nodes): void {
            if (isset($value['@type'])) $nodes[] = $value;
            foreach ($value as $child) if (is_array($child)) $collect($child);
        };
        foreach ($doc->getElementsByTagName('script') as $script) {
            if (strtolower(trim(explode(';', $script->getAttribute('type'))[0])) !== 'application/ld+json') continue;
            $value = json_decode($script->textContent, true, 64);
            if (is_array($value)) $collect($value);
        }
        $hasType = static function (array $node, string $expected): bool {
            foreach ((array)($node['@type'] ?? []) as $type) {
                if (!is_string($type)) continue;
                if (preg_replace('~^(?:https?://schema\.org/|schema:)~i', '', $type) === $expected) return true;
            }
            return false;
        };
        $byId = [];
        foreach ($nodes as $node) if (is_string($node['@id'] ?? null)) $byId[$node['@id']] = $node;
        foreach ($nodes as $node) {
            if ($hasType($node, 'JobPosting')) return 'JobPosting';
            if (!$hasType($node, 'VideoObject')) continue;
            $publications = $node['publication'] ?? [];
            if (!is_array($publications)) continue;
            if (isset($publications['@type']) || isset($publications['@id'])) $publications = [$publications];
            foreach ($publications as $publication) {
                if (!is_array($publication)) continue;
                if (is_string($publication['@id'] ?? null) && isset($byId[$publication['@id']])) $publication = $byId[$publication['@id']];
                if ($hasType($publication, 'BroadcastEvent')) return 'VideoObject/BroadcastEvent';
            }
        }
        return null;
    }

    /**
     * إبلاغ Google بفهرسة URL واحد.
     * @return array{available:bool, reason:?string, success:bool, status:?int, error:?string}
     */
    public function notify(string $url, string $type = 'URL_UPDATED'): array
    {
        if (!$this->isConfigured()) {
            return ['available' => false, 'reason' => $this->configReason(), 'success' => false, 'status' => null, 'error' => 'Google Indexing API غير مهيأ (GOOGLE_SERVICE_ACCOUNT_JSON)'];
        }
        if (!filter_var($url, FILTER_VALIDATE_URL) || !in_array(strtolower((string)parse_url($url, PHP_URL_SCHEME)), ['http', 'https'], true)) {
            return ['available' => true, 'reason' => null, 'success' => false, 'status' => null, 'error' => 'رابط غير صالح'];
        }
        // Removed URLs need previously verified eligibility; no such history is stored here.
        if ($type !== 'URL_UPDATED') {
            return ['available'=>false, 'reason'=>'indexing_deletion_requires_verified_history', 'success'=>false, 'status'=>null, 'error'=>'إشعار الحذف يحتاج سجل أهلية موثقًا؛ لا تُرسل روابط عامة إلى Indexing API.'];
        }
        try { $page = ($this->reader ?? new SeoPublicPageReader())->fetch($url); }
        catch (Throwable $e) { $page = []; }
        if (empty($page['success']) || (int)($page['http_status'] ?? 0) !== 200 || ($page['url'] ?? $url) !== $url) {
            return ['available'=>false, 'reason'=>'indexing_eligibility_unverified', 'success'=>false, 'status'=>null, 'error'=>'تعذر التحقق من نوع الصفحة؛ لم يُرسل أي إشعار إلى Google.'];
        }
        $contentType = self::eligibleContentType((string)($page['html'] ?? ''));
        if ($contentType === null) {
            return ['available'=>false, 'reason'=>'unsupported_indexing_content', 'success'=>false, 'status'=>null, 'error'=>'Indexing API مخصصة للوظائف والبث المباشر المؤهل فقط. استخدم خريطة الموقع وفحص URL للصفحات والمقالات العادية.'];
        }

        $token = $this->fetchAccessToken();
        if ($token === null) {
            return ['available' => true, 'reason' => null, 'success' => false, 'status' => null, 'error' => 'فشل الحصول على OAuth token من حساب الخدمة'];
        }

        $payload = json_encode(['url' => $url, 'type' => 'URL_UPDATED']);

        if ($this->transport !== null) {
            $response = ($this->transport)(self::ENDPOINT, ['url'=>$url, 'type'=>'URL_UPDATED'], $token);
            $body = $response['body'] ?? false;
            $code = (int)($response['status'] ?? 0);
            $error = (string)($response['error'] ?? '');
        } else {
            $ch = curl_init(self::ENDPOINT);
            curl_setopt_array($ch, [
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_TIMEOUT => 15,
                CURLOPT_CONNECTTIMEOUT => 6,
                CURLOPT_SSL_VERIFYPEER => true,
                CURLOPT_POST => true,
                CURLOPT_POSTFIELDS => $payload,
                CURLOPT_HTTPHEADER => [
                    'Content-Type: application/json',
                    'Authorization: Bearer ' . $token,
                ],
            ]);
            $body = curl_exec($ch);
            $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
            $error = curl_error($ch);
            curl_close($ch);
        }

        if ($body === false) {
            return ['available' => true, 'reason' => null, 'success' => false, 'status' => $code, 'error' => $error ?: 'network error'];
        }
        if ($code >= 200 && $code < 300) {
            $decoded = json_decode((string)$body, true);
            if (($decoded['urlNotificationMetadata']['url'] ?? null) !== $url) {
                return ['available'=>true, 'reason'=>'invalid_provider_response', 'success'=>false, 'status'=>$code, 'error'=>'استجابة Google لم تؤكد قبول إشعار الرابط.'];
            }
            return ['available' => true, 'reason' => null, 'success' => true, 'status' => $code, 'error' => null, 'content_type'=>$contentType, 'indexed'=>null];
        }
        $decoded = json_decode((string) $body, true);
        $errMsg = $decoded['error']['message'] ?? $body;
        return ['available' => true, 'reason' => null, 'success' => false, 'status' => $code, 'error' => mb_substr((string) $errMsg, 0, 300)];
    }

    /**
     * Notify explicit eligible URLs only; never submit a generic homepage/site crawl.
     * يحترم عزل التينانت (تحقق website_id + user_id) و google_indexing_enabled.
     *
     * @param Database $db
     * @param int      $websiteId
     * @param int      $userId
     * @param string[] $extraUrls روابط إضافية (اختياري)
     * @return array{available:bool, reason:?string, success:bool, submitted:int, results:array, error:?string}
     */
    public function submitSite(Database $db, int $websiteId, int $userId, array $extraUrls = []): array
    {
        $sites = $db->query(
            "SELECT id, user_id, main_url, google_indexing_enabled FROM websites WHERE id = ? AND user_id = ? LIMIT 1",
            [$websiteId, $userId]
        );
        if (empty($sites)) {
            return ['available' => false, 'reason' => null, 'success' => false, 'submitted' => 0, 'results' => [], 'error' => 'الموقع غير موجود'];
        }
        $site = $sites[0];

        if (!(int) ($site['google_indexing_enabled'] ?? 0)) {
            return ['available' => false, 'reason' => 'google_indexing_disabled_for_website', 'success' => false, 'submitted' => 0, 'results' => [], 'error' => 'Google Indexing مش مفعّل على الموقع ده'];
        }

        if (!$this->isConfigured()) {
            return ['available'=>false, 'reason'=>$this->configReason(), 'success'=>false, 'submitted'=>0, 'results'=>[], 'error'=>'Google Indexing API غير مهيأ'];
        }
        if (!$extraUrls || count($extraUrls) > 200) {
            return ['available'=>false, 'reason'=>'google_indexing_requires_eligible_urls', 'success'=>false, 'submitted'=>0, 'results'=>[], 'error'=>'حدد حتى 200 رابط وظائف أو بث مباشر مؤهل؛ الصفحات العادية تستخدم خريطة الموقع وفحص URL.'];
        }
        $mainUrl = (string)$site['main_url'];
        if (!preg_match('#^https?://#i', $mainUrl)) $mainUrl = 'https://' . $mainUrl;
        $host = strtolower((string)parse_url($mainUrl, PHP_URL_HOST));
        $urls = [];
        foreach ($extraUrls as $u) {
            if (!is_string($u) || !filter_var($u, FILTER_VALIDATE_URL) || strtolower((string)parse_url($u, PHP_URL_HOST)) !== $host) {
                return ['available'=>false, 'reason'=>'indexing_url_outside_website', 'success'=>false, 'submitted'=>0, 'results'=>[], 'error'=>'كل رابط يجب أن يكون صالحًا ومن نفس نطاق الموقع.'];
            }
            $urls[] = $u;
        }
        $urls = array_values(array_unique($urls));

        $results = [];
        $submitted = 0;
        $available = false;
        foreach ($urls as $u) {
            $res = $this->notify($u, 'URL_UPDATED');
            $available = $available || !empty($res['available']);
            $results[] = ['url' => $u, 'status' => $res['status'], 'error' => $res['error'], 'reason'=>$res['reason'], 'accepted'=>!empty($res['success'])];
            if ($res['success']) {
                $submitted++;
            }
        }

        if ($submitted > 0) {
            $db->exec("UPDATE websites SET last_google_indexed_at = NOW() WHERE id = ? AND user_id = ?", [$websiteId, $userId]);
        }

        return [
            'available' => $available,
            'reason' => $submitted > 0 ? null : ($results[0]['reason'] ?? null),
            'success' => $submitted > 0,
            'submitted' => $submitted,
            'results' => $results,
            'error' => $submitted > 0 ? null : ($results[0]['error'] ?? 'لم يتم قبول أي إشعار رابط'),
            'indexed' => null,
        ];
    }

    /**
     * توليد OAuth access token من creds حساب الخدمة (JWT RS256).
     */
    public function fetchAccessToken(): ?string
    {
        if (!$this->isConfigured()) {
            return null;
        }
        $clientEmail = (string) $this->creds['client_email'];
        $privateKey = (string) $this->creds['private_key'];
        $tokenUri = (string) ($this->creds['token_uri'] ?? 'https://oauth2.googleapis.com/token');

        $now = time();
        $header = $this->b64url(json_encode(['alg' => 'RS256', 'typ' => 'JWT']));
        $claims = $this->b64url(json_encode([
            'iss' => $clientEmail,
            'scope' => self::SCOPE,
            'aud' => $tokenUri,
            'iat' => $now,
            'exp' => $now + 3600,
        ]));
        $signingInput = $header . '.' . $claims;

        $signature = '';
        if (!openssl_sign($signingInput, $signature, $privateKey, OPENSSL_ALGO_SHA256)) {
            return null;
        }
        $jwt = $signingInput . '.' . $this->b64url($signature);

        $ch = curl_init($tokenUri);
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => 12,
            CURLOPT_CONNECTTIMEOUT => 6,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => http_build_query([
                'grant_type' => 'urn:ietf:params:oauth:grant-type:jwt-bearer',
                'assertion' => $jwt,
            ]),
        ]);
        $body = curl_exec($ch);
        $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);

        if ($body === false || $code < 200 || $code >= 300) {
            return null;
        }
        $decoded = json_decode((string) $body, true);
        return is_array($decoded) && !empty($decoded['access_token']) ? (string) $decoded['access_token'] : null;
    }

    /** Base64url (RFC 4648 §5) - بلا padding. */
    private function b64url(string $data): string
    {
        return rtrim(strtr(base64_encode($data), '+/', '-_'), '=');
    }
}
