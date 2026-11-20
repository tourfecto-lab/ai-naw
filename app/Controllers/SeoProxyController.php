<?php

/**
 * Tourfecto - SEO Proxy Controller (Server-Side Edge)
 * @version 1.0.0
 *
 * نقطة الدخول العامة (من غير AuthMiddleware) اللي بتخدم صفحة موقع خارجي
 * مربوط بالمنصة بعد إعادة كتابتها Server-Side. العميل بيشير DNS بتاعه
 * (CNAME) ناحية سيرفرنا، والروبت أو الزائر بيشوف النسخة المحسّنة مباشرة -
 * مش مجرد حقن مؤقت بالـ embed.js. وضع CNAME بيخدم بس المواقع المتحقق من ملكيتها.
 * مسار /s/{token}/... معاينة لصاحب الموقع المسجّل دخول بس (معزولة بـ CSP sandbox).
 *
 * ده الجزء اللي بيحوّل "التنفيذ التلقائي" لشيء محركات البحث (جوجل/بينج/
 * ChatGPT/Perplexity) تشوفه فعليًا وقت الزحف، مش بس المتصفح.
 */
class SeoProxyController extends Controller
{
    /**
     * GET /s/{token}[/{path}...]: معاينة لصاحب الموقع المسجّل دخول بس.
     * بيسحب المسار الحقيقي من REQUEST_URI لأنه ممكن يكون متعدد المقاطع
     * (المسار بيوصلنا عبر Passthrough في index.php مش عبر Router عادي).
     *
     * المسار ده بيعرض HTML وسكربتات موقع العميل على دومين المنصة، فكل رد بيتعزل
     * في origin معزول (CSP sandbox) فسكربتات الموقع ما تقدرش تلمس جلسة المنصة،
     * وما بيتفهرسش ولا بيتكاش في كاش مشترك.
     */
    public function serve(array $params = []): void
    {
        foreach (self::previewHeaders() as $line) {
            header($line);
        }
        $token = (string) ($params['token'] ?? '');
        if ($token === '' || !preg_match('/^emb_[a-f0-9]{24}$/', $token)) {
            http_response_code(400);
            header('Content-Type: text/plain; charset=utf-8');
            echo 'Tourfecto proxy: invalid token';
            exit;
        }

        if ($this->isRateLimited()) {
            http_response_code(429);
            header('Content-Type: text/plain; charset=utf-8');
            echo 'Tourfecto proxy: too many requests';
            exit;
        }

        if (!$this->isAuthenticated() || (int) ($this->user['id'] ?? 0) <= 0) {
            http_response_code(404);
            header('Content-Type: text/plain; charset=utf-8');
            echo SeoProxyService::PREVIEW_UNAVAILABLE;
            exit;
        }
        // جلب الأصل ممكن ياخد ثواني: نفك قفل الجلسة عشان باقي صفحات المنصة ما تستناش
        if (session_status() === PHP_SESSION_ACTIVE) {
            session_write_close();
        }

        $requestTarget = (string) ($_SERVER['REQUEST_URI'] ?? '/');
        $requestPath = parse_url($requestTarget, PHP_URL_PATH) ?: '/';
        $prefix = '/s/' . $token;
        $path = $requestPath === $prefix ? '/' : substr($requestPath, strlen($prefix));
        if ($path === '' || $path[0] !== '/') {
            $path = '/';
        }

        $query = parse_url($requestTarget, PHP_URL_QUERY);
        if (is_string($query)) $path .= '?' . $query;

        try {
            $service = new SeoProxyService($this->db);
            $result = $service->render($token, $path, (int) $this->user['id']);
        } catch (Throwable $e) {
            Logger::error('SeoProxy Serve Error', ['message' => $e->getMessage()]);
            http_response_code(500);
            header('Content-Type: text/plain; charset=utf-8');
            echo 'Tourfecto proxy: internal error';
            exit;
        }

        http_response_code($result['status']);
        header('Content-Type: ' . $result['content_type']);
        $this->originHeaders($result['origin_headers']??[]);
        if (!empty($result['location'])) {
            $location=$result['location'];
            if (str_starts_with($location,'/') && !str_starts_with($location,'//')) $location=$prefix.$location;
            header('Location: '.$location);
        }
        // Cache-Control: private, no-store من previewHeaders(): المعاينة مربوطة بجلسة صاحبها
        echo $result['body'];
        exit;
    }

    /**
     * رؤوس كل ردود /s/ (حتى الأخطاء). sandbox من غير allow-same-origin بيخلّي الصفحة
     * في origin معزول: سكربتات موقع العميل بتشتغل للمعاينة لكن من غير كوكيز المنصة
     * ولا قراءة أي API بتاعها. بيستبدل CSP العام بتاع المنصة للرد ده بس.
     * @return string[]
     */
    public static function previewHeaders(): array
    {
        return [
            "Content-Security-Policy: sandbox allow-scripts allow-popups; frame-ancestors 'self'",
            'X-Robots-Tag: noindex, nofollow, noarchive',
            'Cache-Control: private, no-store',
            'Vary: Cookie',
            'Referrer-Policy: no-referrer',
        ];
    }

    /**
     * التحقق من إن الـ Host header الحالي بيطابق موقع مربوط (وضع CNAME).
     * بيُستخدم في index.php كبوابة قبل ما نسلم الرد للـ CNAME passthrough،
     * عشان منكسرش مسارات لوحة التحكم نفسها (هترجع false لـ host اللوحة).
     */
    public function shouldHandleCname(): bool
    {
        $host = (string) ($_SERVER['HTTP_HOST'] ?? '');
        if ($host === '') {
            return false;
        }
        // طلب جاي أصلاً من proxy تاني: ما نحوّلوش تاني (قطع أي حلقة)
        if (!empty($_SERVER['HTTP_X_TOURFECTO_PROXY'])) {
            return false;
        }
        try {
            $service = new SeoProxyService($this->db);
            return $service->findByHost($host) !== null;
        } catch (Throwable $e) {
            Logger::error('SeoProxy CNAME Check Error', ['host' => $host, 'message' => $e->getMessage()]);
            return false;
        }
    }

    /**
     * CNAME Passthrough (بدون /s/{token}) - الطلب بيوصل هنا لما العميل يشير
     * DNS بتاعه ناحية سيرفرنا والـ Host header بيبقى دومينه هو.
     */
    public function serveCname(array $params = []): void
    {
        $host = (string) ($_SERVER['HTTP_HOST'] ?? '');
        $requestPath = (string) ($_SERVER['REQUEST_URI'] ?? '/');

        if ($this->isRateLimited()) {
            http_response_code(429);
            header('Content-Type: text/plain; charset=utf-8');
            echo 'Tourfecto proxy: too many requests';
            exit;
        }

        try {
            $service = new SeoProxyService($this->db);
            $site = $service->findByHost($host);
            if ($site === null) {
                http_response_code(404);
                header('Content-Type: text/plain; charset=utf-8');
                echo 'Tourfecto proxy: host not connected';
                exit;
            }
            $result = $service->renderSite($site, $requestPath);
        } catch (Throwable $e) {
            Logger::error('SeoProxy CNAME Error', ['host' => $host, 'message' => $e->getMessage()]);
            http_response_code(500);
            header('Content-Type: text/plain; charset=utf-8');
            echo 'Tourfecto proxy: internal error';
            exit;
        }

        http_response_code($result['status']);
        header('Content-Type: ' . $result['content_type']);
        $this->originHeaders($result['origin_headers']??[]);
        if (!empty($result['location'])) header('Location: '.$result['location']);
        // الأخطاء ما تتكاشيش على الـ CDN/المتصفح (رسالة الـ timeout كانت بتفضل 5 دقايق بعد الإصلاح)
        header(((int) ($result['status'] ?? 200)) === 200 ? 'Cache-Control: public, max-age=60, s-maxage=300' : 'Cache-Control: no-store');
        echo $result['body'];
        exit;
    }

    /**
     * نقطة فحص صحة للـ Edge/Load Balancer (بتتفحص من غير Auth).
     * بترجع "ok" طالما الخدمة شغالة ومتصلة بقاعدة البيانات.
     */
    public function edgeHealth(array $params = []): void
    {
        http_response_code(200);
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode([
            'status' => 'ok',
            'service' => 'tourfecto-seo-proxy',
            'time' => date('c'),
        ]);
        exit;
    }

    /** Retain separately scoped indexing directives from the original response. */
    private function originHeaders(array $headers): void
    {
        foreach($headers as $name=>$values){
            if(!in_array($name,['x-robots-tag','link','content-language','retry-after','last-modified','x-content-type-options'],true))continue;
            foreach((array)$values as $value)if(is_string($value)&&!preg_match('/[\r\n]/',$value))header($name.': '.$value,false);
        }
    }

    /**
     * IP الزائر للحد: لو الطلب جاي من بروكسي موثوق (loopback/شبكة خاصة، زي nginx قدام PHP) بنقرا الهيدرز اللي
     * هو كتبها (X-Real-IP، وإلا آخر عنصر في X-Forwarded-For)، وإلا مفيش ثقة في أي هيدر ونستخدم REMOTE_ADDR.
     * من غير كده كل الزوار ورا nginx بيبانوا IP واحد، والهيدر المزوّر من زائر مباشر كان هيفلت من الحد.
     * مقصودة منفصلة عن get_client_ip() اللي بتصدّق الهيدرز دايمًا.
     */
    public static function clientIp(array $server): string
    {
        $remote = (string) ($server['REMOTE_ADDR'] ?? '');
        if ($remote === '') {
            return 'unknown';
        }
        if (!class_exists('HttpsDetector') || !HttpsDetector::isTrustedProxy($remote)) {
            return $remote;
        }
        $candidates = [(string) ($server['HTTP_X_REAL_IP'] ?? '')];
        $forwarded = array_map('trim', explode(',', (string) ($server['HTTP_X_FORWARDED_FOR'] ?? '')));
        $candidates[] = (string) end($forwarded);
        foreach ($candidates as $candidate) {
            if ($candidate !== '' && filter_var($candidate, FILTER_VALIDATE_IP)) {
                return $candidate;
            }
        }
        return $remote;
    }

    /** Public proxy limit: 120 requests per client IP per minute. */
    private function isRateLimited(): bool
    {
        try {
            if (!class_exists('RateLimiter', false)) {
                $rlFile = APP_PATH . '/Services/Security/RateLimiter.php';
                if (file_exists($rlFile)) {
                    require_once $rlFile;
                }
            }
            if (!class_exists('RateLimiter', false)) {
                return false;
            }
            $ip = self::clientIp($_SERVER);
            $limiter = new RateLimiter();
            $check = $limiter->checkWithDetails($ip, 'seo_proxy', 120, 60);
            return !$check['allowed'];
        } catch (Exception $e) {
            // لو الـ rate limiter مش متاح (جدول rate_limit_blocks مش موجود)،
            // بنكمل من غير تقييد بدل ما نكسر الـ proxy.
            return false;
        }
    }
}
