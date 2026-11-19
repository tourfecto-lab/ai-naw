<?php

/**
 * Tourfecto - Veo Video Generation Client
 * توليد فيديوهات قصيرة حقيقية (Veo 3.1 Fast) بنفس GEMINI_API_KEY
 * المستخدم فعلاً لكل خدمات الذكاء الاصطناعي في المنصة - مفيش حساب أو
 * مفتاح API جديد مطلوب. التوليد عملية غير متزامنة (long-running
 * operation) بتستغرق من دقيقة لحد ~6 دقايق، فالتصميم هنا مبني على
 * "بدء + فحص حالة" منفصلين (بدل استنى/sleep داخل نفس الطلب) عشان يتوافق
 * مع طابور المهام الحالي (GenerateVideoJob بيعيد جدولة نفسه للفحص - شوف
 * app/Jobs/GenerateVideoJob.php)، ومحدود بمهلة تنفيذ PHP القصيرة على
 * استضافة مشتركة عادةً.
 * @version 1.0.0
 */
class VeoClient
{
    /** @var string */
    protected $apiKey;

    /** @var string */
    protected $model;

    /** @var string */
    protected $baseUrl;

    /** @var int HTTP timeout of request(); the Omni client raises it because the clip is generated inside one request */
    protected $timeout = 30;

    public function __construct(?string $model=null)
    {
        $this->apiKey = class_exists('SystemSettingsService')
            ? (new SystemSettingsService())->get('gemini_api_key', defined('GEMINI_API_KEY')?GEMINI_API_KEY:'')
            : (defined('GEMINI_API_KEY')?GEMINI_API_KEY:'');
        if(class_exists('AiServiceRouting'))$this->apiKey=AiServiceRouting::apiKey('veo');
        $this->model = $model ?? (defined('VEO_MODEL')?VEO_MODEL:'gemini-omni-1.1-flash');
        $this->baseUrl = defined('GEMINI_API_URL')?rtrim(GEMINI_API_URL,'/'):'https://generativelanguage.googleapis.com/v1beta'; // https://generativelanguage.googleapis.com/v1beta
    }

    /**
     * بدء عملية توليد فيديو جديدة (نصّ فقط - text-to-video).
     * @param string $prompt وصف الفيديو (بعد إضافة الأسلوب/الأبعاد المطلوبة)
     * @param string $aspectRatio '16:9' | '9:16'
     * @param int    $durationSeconds 4 | 6 | 8
     * @return array ['success'=>bool, 'operation_name'=>?string, 'error'=>?string]
     */
    public static function supportsResolution(string $resolution,?string $model=null): bool
    {
        if($model===null&&class_exists('AiServiceRouting')){$policy=AiServiceRouting::policy('creative_studio_video');$model=$policy['models']['veo']??null;}
        $model=$model??(defined('VEO_MODEL')?VEO_MODEL:'gemini-omni-1.1-flash');
        return $resolution==='720p'||((str_starts_with($model,'veo-3.1-')||str_starts_with($model,'gemini-omni'))&&!str_contains($model,'lite')&&in_array($resolution,['1080p','4k'],true));
    }
    public static function generationPayload(string $prompt,string $ratio,int $duration,array $settings=[]): array
    {
        $resolution=$settings['resolution']??'720p';$reference=$settings['reference']??null;
        if(!in_array($ratio,['16:9','9:16'],true)||!in_array($duration,[4,6,8],true)||!is_string($resolution)||!self::supportsResolution($resolution,$settings['model']??null)||(($resolution!=='720p'||$reference)&&$duration!==8))throw new InvalidArgumentException('Invalid video settings');
        $instance=['prompt'=>$prompt];if($reference){if(!is_array($reference))throw new InvalidArgumentException('Invalid reference');ReferenceMedia::validateInline($reference);$instance['image']=['inlineData'=>$reference];}
        $parameters=['aspectRatio'=>$ratio,'durationSeconds'=>$duration,'resolution'=>$resolution,'personGeneration'=>$reference?'allow_adult':'allow_all'];
        $negative=$settings['negative_prompt']??'';if(is_string($negative)&&trim($negative)!=='')$parameters['negativePrompt']=mb_substr(trim($negative),0,1000);
        return ['instances'=>[$instance],'parameters'=>$parameters];
    }
    public function startGeneration(string $prompt, string $aspectRatio = '16:9', int $durationSeconds = 8, array $settings = []): array
    {
        if($this->apiKey==='')return ['success'=>false,'error'=>'Video provider not configured'];
        if(!in_array($aspectRatio,['16:9','9:16'],true)||!in_array($durationSeconds,[4,6,8],true))return ['success'=>false,'error'=>'Invalid video settings'];
        $videoCost=CostLedger::videoCost((string)$this->model,$durationSeconds);
        if(class_exists('CostGuard')&&!CostGuard::allow('video',$videoCost))return ['success'=>false,'error'=>(string)CostGuard::lastReason(),'error_kind'=>'platform_budget','quota_charged'=>false];
        $url = $this->baseUrl . '/models/' . $this->model . ':predictLongRunning';

        if(!isset($settings['model']))$settings['model']=$this->model;
        try{$payload=self::generationPayload($prompt,$aspectRatio,$durationSeconds,$settings);}catch(InvalidArgumentException $e){return ['success'=>false,'error'=>'Invalid video settings'];}

        $result = $this->request('POST', $url, $payload);

        // Google retires preview models (the Veo 3.1 Fast preview was switched off): find a Veo model that still exists and retry once.
        if (!$result['success'] && self::isRetiredModelError((string) ($result['error'] ?? ''))) {
            $alt = self::pickModel($this->listVideoModels(), $this->model);
            if ($alt !== null && $alt !== $this->model) {
                Logger::warning('Veo model retired, switching', ['from' => $this->model, 'to' => $alt]);
                $settings['model'] = $alt;
                try {
                    $payload = self::generationPayload($prompt, $aspectRatio, $durationSeconds, $settings);
                } catch (InvalidArgumentException $e) {
                    return ['success' => false, 'error' => 'Invalid video settings'];
                }
                $this->model = $alt;
                $result = $this->request('POST', $this->baseUrl . '/models/' . $alt . ':predictLongRunning', $payload);
            }
        }

        if (!$result['success']) {
            return $result;
        }

        $operationName = $result['data']['name'] ?? null;
        if (!$operationName) {
            return ['success' => false, 'error' => 'رد غير متوقع من Veo - مفيش اسم عملية (operation name)'];
        }

        CostLedger::record('video', 'veo', CostLedger::videoCost((string) $this->model, $durationSeconds), $durationSeconds);
        return ['success' => true, 'operation_name' => $operationName];
    }

    /**
     * فحص حالة عملية توليد الفيديو الحالية.
     * @param string $operationName الاسم اللي رجع من startGeneration()
     * @return array ['success'=>bool, 'done'=>bool, 'video_uri'=>?string, 'error'=>?string]
     */
    public function checkOperation(string $operationName): array
    {
        if(!preg_match('#^models/[A-Za-z0-9._-]+/operations/[A-Za-z0-9_-]+$#D',$operationName))return ['success'=>false,'done'=>true,'error'=>'Invalid operation reference'];
        // operationName بييجي بالشكل "models/xxx/operations/yyy" - كامل المسار
        $url = $this->baseUrl . '/' . ltrim($operationName, '/');

        $result = $this->request('GET', $url, null);

        if (!$result['success']) {
            return ['success' => false, 'done' => false, 'error' => $result['error']];
        }

        $data = $result['data'];
        $done = (bool) ($data['done'] ?? false);

        if (!$done) {
            return ['success' => true, 'done' => false];
        }

        // فيديو فشل بسبب سياسات السلامة أو خطأ من الموديل
        if (!empty($data['error'])) {
            return ['success' => false, 'done' => true, 'error' => $data['error']['message'] ?? 'فشل توليد الفيديو من Veo'];
        }

        $videoUri = $data['response']['generateVideoResponse']['generatedSamples'][0]['video']['uri'] ?? null;
        $filteredCount = $data['response']['generateVideoResponse']['raiMediaFilteredCount'] ?? 0;

        if (!$videoUri) {
            $reason = $data['response']['generateVideoResponse']['raiMediaFilteredReasons'][0] ?? null;
            $msg = $filteredCount > 0
                ? ('تم حجب الفيديو بواسطة فلاتر السلامة' . ($reason ? (": {$reason}") : ''))
                : 'اكتملت العملية لكن بدون رابط فيديو صالح';
            return ['success' => false, 'done' => true, 'error' => $msg];
        }

        return ['success' => true, 'done' => true, 'video_uri' => $videoUri];
    }

    /**
     * تحميل بيانات الفيديو الفعلية (bytes) من الرابط المؤقت اللي رجع من
     * checkOperation() بعد الاكتمال.
     * @return array ['success'=>bool, 'data'=>?string binary, 'error'=>?string]
     */
    public static function allowedDownloadUrl(string $url): bool
    {
        $p=parse_url($url);if(!$p||($p['scheme']??'')!=='https'||isset($p['user'])||isset($p['pass'])||(isset($p['port'])&&$p['port']!==443))return false;
        $host=strtolower($p['host']??'');
        return $host==='generativelanguage.googleapis.com'||$host==='storage.googleapis.com'||preg_match('/^[a-z0-9.-]+\.googleusercontent\.com$/D',$host)===1;
    }
    public function downloadVideo(string $videoUri): array
    {
        try{
            for($redirects=0;$redirects<=4;$redirects++){
                if(!self::allowedDownloadUrl($videoUri))throw new RuntimeException('Untrusted video download URL');
                $host=strtolower((string)parse_url($videoUri,PHP_URL_HOST));$body='';$location=null;
                $ch=curl_init($videoUri);
                curl_setopt_array($ch,[CURLOPT_FOLLOWLOCATION=>false,CURLOPT_TIMEOUT=>120,CURLOPT_CONNECTTIMEOUT=>15,CURLOPT_SSL_VERIFYPEER=>true,CURLOPT_PROTOCOLS=>CURLPROTO_HTTPS,
                    CURLOPT_HTTPHEADER=>$host==='generativelanguage.googleapis.com'?['x-goog-api-key: '.$this->apiKey]:[],
                    CURLOPT_HEADERFUNCTION=>function($ch,$line)use(&$location){if(stripos($line,'location:')===0)$location=trim(substr($line,9));return strlen($line);},
                    CURLOPT_WRITEFUNCTION=>function($ch,$chunk)use(&$body){if(strlen($body)+strlen($chunk)>150*1024*1024)return 0;$body.=$chunk;return strlen($chunk);}
                ]);
                $ok=curl_exec($ch);$http=(int)curl_getinfo($ch,CURLINFO_HTTP_CODE);curl_close($ch);
                if($ok===false)throw new RuntimeException('Video transfer failed or exceeded size limit');
                if(in_array($http,[301,302,303,307,308],true)&&is_string($location)){
                    if(str_starts_with($location,'/'))$location='https://'.$host.$location;
                    $videoUri=$location;continue;
                }
                if($http!==200||$body==='')throw new RuntimeException('Video download failed');
                return ['success'=>true,'data'=>$body];
            }
            throw new RuntimeException('Video redirect limit exceeded');
        }catch(Throwable $e){Logger::error('Video transfer failed',['message'=>$e->getMessage()]);return ['success'=>false,'error'=>'Video transfer could not complete'];}
    }

    /** Provider messages that mean the configured model no longer exists. */
    public static function isRetiredModelError(string $message): bool
    {
        return (bool) preg_match('/no longer available|is not found|not supported for predictLongRunning|has been (retired|deprecated|shut ?down)|HTTP\s*404/i', $message);
    }

    /**
     * Models of this API key that can generate video (method predictLongRunning), e.g. ['veo-3.1-generate-preview', ...].
     * @return string[]
     */
    public function listVideoModels(): array
    {
        $names = [];
        $token = '';
        for ($page = 0; $page < 5; $page++) {
            $url = $this->baseUrl . '/models?pageSize=200' . ($token !== '' ? '&pageToken=' . rawurlencode($token) : '');
            $r = $this->request('GET', $url, null);
            if (!$r['success']) {
                break;
            }
            foreach ((array) ($r['data']['models'] ?? []) as $m) {
                $name = preg_replace('#^models/#', '', (string) ($m['name'] ?? ''));
                if (str_starts_with($name, 'veo-') && in_array('predictLongRunning', (array) ($m['supportedGenerationMethods'] ?? []), true)) {
                    $names[] = $name;
                }
            }
            $token = (string) ($r['data']['nextPageToken'] ?? '');
            if ($token === '') {
                break;
            }
        }
        return array_values(array_unique($names));
    }

    /** Best replacement: newest version, then the fast variant, then a stable (-001) build over a preview, never a lite model when another exists. */
    public static function pickModel(array $models, ?string $exclude = null): ?string
    {
        $models = array_values(array_filter($models, static fn ($m) => is_string($m) && $m !== $exclude));
        if (!$models) {
            return null;
        }
        $score = static function (string $m): float {
            preg_match('/^veo-(\d+(?:\.\d+)?)/', $m, $v);
            $s = ((float) ($v[1] ?? 0)) * 1000;
            $s += str_contains($m, 'fast') ? 50 : 0;
            $s += str_contains($m, 'preview') ? 0 : 20;
            $s -= str_contains($m, 'lite') ? 200 : 0;
            return $s;
        };
        usort($models, static fn ($a, $b) => $score($b) <=> $score($a));
        return $models[0];
    }

    /** @return array ['success'=>bool, 'data'=>?array, 'error'=>?string] */
    protected function request(string $method, string $url, ?array $payload): array
    {
        try {
            $ch = curl_init($url);
            $headers = ['x-goog-api-key: ' . $this->apiKey, 'Content-Type: application/json'];

            $options = [
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_HTTPHEADER => $headers,
                CURLOPT_TIMEOUT => $this->timeout,
                CURLOPT_CONNECTTIMEOUT => 10,
                CURLOPT_SSL_VERIFYPEER => true,
                CURLOPT_USERAGENT => 'Tourfecto/1.0',
            ];

            if ($method === 'POST') {
                $options[CURLOPT_POST] = true;
                $options[CURLOPT_POSTFIELDS] = json_encode($payload);
            }

            curl_setopt_array($ch, $options);

            $response = curl_exec($ch);
            $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
            $curlError = curl_error($ch);
            curl_close($ch);

            if ($curlError) {
                throw new Exception('cURL Error: ' . $curlError);
            }

            $data = json_decode((string)$response, true);
            if(!is_array($data))throw new RuntimeException('Invalid video provider response');

            if ($httpCode < 200 || $httpCode >= 300) {
                $errorMessage = $data['error']['message'] ?? "Veo API Error (HTTP {$httpCode})";
                throw new Exception($errorMessage);
            }

            return ['success' => true, 'data' => $data];
        } catch (Throwable $e) {
            Logger::error('Veo API Error', ['message' => $e->getMessage()]);
            return ['success' => false, 'error' => $e->getMessage()];
        }
    }
}
