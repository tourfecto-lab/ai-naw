<?php

/**
 * Content+ : approval before scheduling, preview, repurposing (text drafts), translation drafts, content-decay list,
 * and the public newsletter signup endpoint for blog articles.
 * Owner checks everywhere (team members act on the account owner's articles), CSRF on every state-changing call.
 */
class ContentPlusController extends Controller
{
    private static function L(string $ar, string $en): string
    {
        return function_exists('current_lang') && !str_starts_with(current_lang(), 'ar') ? $en : $ar;
    }

    private function owner(): int
    {
        return !empty($this->user['owner_user_id']) ? (int) $this->user['owner_user_id'] : (int) ($this->user['id'] ?? 0);
    }

    private function ownSite(int $id): bool
    {
        return $id > 0 && (bool) $this->db->query('SELECT id FROM websites WHERE id = ? AND user_id = ?' . WebsiteSchema::alive() . ' LIMIT 1', [$id, $this->owner()]);
    }

    /** @return array|null article row if it belongs to the account owner */
    private function article(int $id): ?array
    {
        return $this->db->query('SELECT * FROM ai_articles WHERE id = ? AND user_id = ? LIMIT 1', [$id, $this->owner()])[0] ?? null;
    }

    private function writeGuard(): ?array
    {
        if (!$this->isAuthenticated()) return $this->error('Unauthorized', 401);
        return $this->verifyCsrf();
    }

    // ===================== page =====================

    /** GET /content-plus */
    public function index(array $params = []): void
    {
        $sites = $this->db->query('SELECT id, `' . Website::urlColumn() . '` AS main_url FROM websites WHERE user_id = ?' . WebsiteSchema::alive() . ' ORDER BY id ASC', [$this->owner()]);
        $opts = '';
        foreach ($sites as $s) {
            $opts .= '<option value="' . (int) $s['id'] . '">' . htmlspecialchars(preg_replace('~^https?://(www\.)?~i', '', rtrim((string) $s['main_url'], '/')), ENT_QUOTES, 'UTF-8') . '</option>';
        }
        $js = htmlspecialchars(asset_v('/assets/js/content-plus.js'), ENT_QUOTES, 'UTF-8');
        if (!$sites) {
            $body = '<div class="p-card" style="padding:24px"><b>' . self::L('ضيف موقعك الأول', 'Add your website first') . '</b><p class="p-cell-muted">'
                . self::L('موافقة المقالات وتحويلها وترجمتها بتشتغل على مقالات موقعك.', 'Approval, repurposing and translation work on your website’s articles.') . '</p><a class="p-btn primary" href="/websites">' . self::L('ضيف موقع', 'Add website') . '</a></div>';
        } else {
            $body = '<div id="cplus" data-site-count="' . count($sites) . '"><div class="p-card" style="padding:12px;margin-bottom:12px"><select id="cplusSite" class="p-select"' . (count($sites) < 2 ? ' hidden' : '') . '>' . $opts . '</select></div>'
                . '<div id="cplusBody"><div class="p-loading-row">…</div></div></div><script defer src="' . $js . '"></script>';
        }
        echo $this->renderPanelPage('content_plus', self::L('موافقة وتحويل المحتوى', 'Approve and repurpose content'), self::L('وافق على المقال قبل جدولته، حوّله لبوست ونشرة وسكريبت فيديو، ترجمه، وشوف المقالات اللي محتاجة تحديث', 'Approve before scheduling, turn an article into a post, newsletter and video script, translate it, and see articles that need a refresh'), $body);
        exit;
    }

    // ===================== read =====================

    /** GET /api/content-plus/articles/{site} */
    public function articles(array $params = []): array
    {
        if (!$this->isAuthenticated()) return $this->error('Unauthorized', 401);
        $site = (int) ($params['site'] ?? 0);
        if (!$this->ownSite($site)) return $this->error(self::L('غير موجود', 'Not found'), 404);
        $wf = new ArticleWorkflowService($this->db);
        $variantOf = [];
        foreach ($this->db->query('SELECT article_id, source_article_id, lang FROM article_variants WHERE user_id = ?', [$this->owner()]) as $v) {
            $variantOf[(int) $v['article_id']] = $v;
        }
        $rows = $this->db->query(
            "SELECT * FROM ai_articles WHERE user_id = ? AND website_id = ? AND status IN ('completed','scheduled','published','schedule_failed','publish_failed') ORDER BY id DESC LIMIT 100",
            [$this->owner(), $site]
        );
        $items = [];
        foreach ($rows as $r) {
            $id = (int) $r['id'];
            $items[] = [
                'id' => $id, 'title' => $r['title'], 'lang' => $r['target_language'], 'words' => (int) $r['word_count'],
                'status' => $r['status'], 'workflow' => $wf->state($r), 'url' => $r['published_url'] ?: null,
                'translation_of' => isset($variantOf[$id]) ? (int) $variantOf[$id]['source_article_id'] : null,
                'error' => in_array($r['status'], ['schedule_failed', 'publish_failed'], true) || $r['error_message'] ? mb_substr((string) $r['error_message'], 0, 200) : null,
            ];
        }
        $blog = null;
        try {
            $b = (new HostedBlogService())->get($site);
            if ($b) $blog = ['handle' => $b['handle'], 'embed' => self::embedSnippet((string) $b['handle'])];
        } catch (Throwable $e) {
            $blog = null;
        }
        return $this->success([
            'items' => $items, 'languages' => ArticleTranslationService::LANGUAGES, 'max_languages' => ArticleTranslationService::MAX_LANGUAGES,
            'blog' => $blog, 'now' => date('Y-m-d H:i:s'),
        ]);
    }

    /** GET /api/content-plus/article/{id} */
    public function show(array $params = []): array
    {
        if (!$this->isAuthenticated()) return $this->error('Unauthorized', 401);
        $a = $this->article((int) ($params['id'] ?? 0));
        if (!$a) return $this->error(self::L('المقال غير موجود', 'Article not found'), 404);
        return $this->success([
            'workflow' => (new ArticleWorkflowService($this->db))->state($a),
            'drafts' => (new ArticleRepurposeService($this->db))->drafts((int) $a['id'], $this->owner()),
            'variants' => (new ArticleTranslationService($this->db))->variants((int) $a['id'], $this->owner()),
        ]);
    }

    /** GET /api/content-plus/article/{id}/preview */
    public function preview(array $params = []): array
    {
        if (!$this->isAuthenticated()) return $this->error('Unauthorized', 401);
        $p = (new ArticleWorkflowService($this->db))->preview((int) ($params['id'] ?? 0), $this->owner());
        return $p ? $this->success($p) : $this->error(self::L('المقال غير موجود', 'Article not found'), 404);
    }

    /** GET /api/content-plus/decay/{site} */
    public function decay(array $params = []): array
    {
        if (!$this->isAuthenticated()) return $this->error('Unauthorized', 401);
        $site = (int) ($params['site'] ?? 0);
        if (!$this->ownSite($site)) return $this->error(self::L('غير موجود', 'Not found'), 404);
        $isAr = !str_starts_with(function_exists('current_lang') ? current_lang() : 'ar', 'en');
        return $this->success((new ContentRefreshAdvisor($this->db))->forWebsite($this->owner(), $site, $isAr));
    }

    // ===================== approval =====================

    /** POST /api/content-plus/article/{id}/approve */
    public function approve(array $params = []): array
    {
        if ($e = $this->writeGuard()) return $e;
        if ($e = $this->rateLimitGuard('user', 'content_plus_approve', 120, 3600)) return $e;
        $r = (new ArticleWorkflowService($this->db))->approve((int) ($params['id'] ?? 0), $this->owner(), (int) $this->user['id']);
        if (empty($r['success'])) {
            return match ($r['error']) {
                'not_found' => $this->error(self::L('المقال غير موجود', 'Article not found'), 404),
                'not_ready' => $this->error(self::L('المقال لسه بيتكتب أو ماكتملش', 'The article is still being written'), 422),
                default => $this->error(self::L('المقال فاضي', 'The article is empty'), 422),
            };
        }
        return $this->success($r['state'], self::L('اتوافق عليه ✓ — تقدر تجدوله دلوقتي', 'Approved ✓ — you can schedule it now'));
    }

    /** POST /api/content-plus/article/{id}/revoke */
    public function revoke(array $params = []): array
    {
        if ($e = $this->writeGuard()) return $e;
        $r = (new ArticleWorkflowService($this->db))->revoke((int) ($params['id'] ?? 0), $this->owner());
        if (empty($r['success'])) {
            return $r['error'] === 'not_found' ? $this->error(self::L('المقال غير موجود', 'Article not found'), 404)
                : $this->error(self::L('الغي الجدولة الأول', 'Cancel the schedule first'), 422);
        }
        return $this->success($r['state'], self::L('اتسحبت الموافقة', 'Approval withdrawn'));
    }

    // ===================== repurpose =====================

    /** POST /api/content-plus/article/{id}/repurpose  (one 'ai_tool' unit from the plan, or the wallet) */
    public function repurpose(array $params = []): array
    {
        if ($e = $this->writeGuard()) return $e;
        if ($e = $this->rateLimitGuard('user', 'content_plus_repurpose', 20, 3600)) return $e;
        $a = $this->article((int) ($params['id'] ?? 0));
        if (!$a) return $this->error(self::L('المقال غير موجود', 'Article not found'), 404);
        $owner = $this->owner();
        if (class_exists('PlanUsage')) {
            $check = PlanUsage::check($owner, 'ai_tool', 'ai_tool', self::L('رصيد المحفظة مش كافي لتحويل المقال', 'Wallet balance is not enough to repurpose the article'));
            if (!$check['ok']) return $this->error($check['error'], 402, ['shortfall' => $check['shortfall'] ?? null]);
        }
        $r = (new ArticleRepurposeService($this->db))->generate((int) $a['id'], $owner);
        if (empty($r['success'])) return $this->error($this->repurposeError((string) $r['error']), $r['error'] === 'not_found' ? 404 : 422);
        if (class_exists('PlanUsage')) {
            PlanUsage::charge($owner, 'ai_tool', 'ai_tool', 'تحويل مقال: ' . mb_substr((string) $a['title'], 0, 100));
        }
        return $this->success(['drafts' => $r['drafts']], self::L('اتجهزت 3 مسودات — مش بتتنشر لأي حتة، انسخها واستخدمها', '3 drafts ready — nothing is posted anywhere; copy and use them'));
    }

    private function repurposeError(string $code): string
    {
        return match ($code) {
            'not_ready' => self::L('المقال لسه ماكتملش', 'The article is not ready yet'),
            'language_mixed' => self::L('الناتج طلع فيه لغتين مخلوطين فاتلغى، جرّب تاني', 'The result mixed two languages and was discarded; try again'),
            default => self::L('ماقدرناش نحوّل المقال دلوقتي — جرّب تاني', 'Could not repurpose the article right now — try again'),
        };
    }

    // ===================== translate =====================

    /** POST /api/content-plus/article/{id}/translate {languages:["en","fr"]} - up to 3, one article credit per language */
    public function translate(array $params = []): array
    {
        if ($e = $this->writeGuard()) return $e;
        if ($e = $this->rateLimitGuard('user', 'content_plus_translate', 6, 3600)) return $e;
        $a = $this->article((int) ($params['id'] ?? 0));
        if (!$a) return $this->error(self::L('المقال غير موجود', 'Article not found'), 404);
        $langs = $this->get('languages', []);
        if (!is_array($langs)) $langs = array_filter(array_map('trim', explode(',', (string) $langs)));
        $owner = $this->owner();
        $gate = function (string $lang) use ($owner): ?string {
            if (!class_exists('PlanUsage')) return null;
            $c = PlanUsage::check($owner, 'article_generation', 'article_generation', self::L('رصيد المحفظة مش كافي للترجمة', 'Wallet balance is not enough to translate'));
            return $c['ok'] ? null : (string) $c['error'];
        };
        $charge = function (string $lang) use ($owner, $a): void {
            if (class_exists('PlanUsage')) PlanUsage::charge($owner, 'article_generation', 'article_generation', 'ترجمة (' . $lang . '): ' . mb_substr((string) $a['title'], 0, 100));
        };
        $r = (new ArticleTranslationService($this->db))->translate((int) $a['id'], $owner, $langs, $gate, $charge);
        if (empty($r['success']) && !$r['results']) {
            return $this->error(match ($r['error'] ?? '') {
                'too_many' => self::L('أقصى حد 3 لغات في المرة', 'At most 3 languages at a time'),
                'no_languages' => self::L('اختار لغة مختلفة عن لغة المقال', 'Pick a language different from the article’s'),
                'is_translation' => self::L('ده مقال مترجم — ترجم المقال الأصلي', 'This is a translation — translate the original article'),
                'not_ready' => self::L('المقال لسه ماكتملش', 'The article is not ready yet'),
                default => self::L('غير موجود', 'Not found'),
            }, 422);
        }
        $created = count(array_filter($r['results'], fn ($x) => $x['status'] === 'created'));
        return $this->success(['results' => $r['results'], 'variants' => (new ArticleTranslationService($this->db))->variants((int) $a['id'], $owner)],
            $created ? sprintf(self::L('اتعملت %d مسودة مترجمة — راجعها ووافق عليها قبل النشر', '%d translated draft(s) created — review and approve before publishing'), $created)
                : self::L('مفيش ترجمة جديدة اتعملت', 'No new translation was created'));
    }

    // ===================== public newsletter signup =====================

    public static function embedSnippet(string $handle): string
    {
        $action = rtrim(defined('APP_URL') ? (string) APP_URL : '', '/') . '/webhooks/blog-subscribe';
        return BlogSignupService::boxHtml($handle, 'en', $action);
    }

    /**
     * POST /webhooks/blog-subscribe  (public, no auth, no third-party scripts)
     * fields: blog (hosted blog handle), email, lang, company_website (honeypot - must stay empty)
     * Honeypot hit -> silent fake success. Per-IP and per-address rate limits. Double opt-in email is sent by EmailListService.
     */
    public function publicSubscribe(array $params = []): array
    {
        $wantsJson = str_contains((string) ($_SERVER['HTTP_ACCEPT'] ?? ''), 'application/json') || (string) $this->get('format') === 'json';
        $lang = (string) $this->get('lang') === 'ar' ? 'ar' : 'en';
        $done = function (int $code, string $msgAr, string $msgEn, bool $ok) use ($wantsJson, $lang) {
            $msg = $lang === 'ar' ? $msgAr : $msgEn;
            if ($wantsJson) {
                return $ok ? $this->success([], $msg, $code) : $this->error($msg, $code);
            }
            http_response_code($code);
            header('Content-Type: text/html; charset=utf-8');
            header('X-Content-Type-Options: nosniff');
            echo '<!doctype html><html lang="' . $lang . '" dir="' . ($lang === 'ar' ? 'rtl' : 'ltr') . '"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><meta name="robots" content="noindex"><title>'
                . htmlspecialchars($msg, ENT_QUOTES, 'UTF-8') . '</title></head><body style="font:16px system-ui,sans-serif;text-align:center;margin:80px 16px"><p>' . ($ok ? '✅ ' : '⚠️ ') . htmlspecialchars($msg, ENT_QUOTES, 'UTF-8') . '</p></body></html>';
            exit;
        };
        $okAr = 'تمام! بعتنالك رسالة تأكيد على إيميلك — دوس على الرابط اللي فيها عشان يتفعّل الاشتراك.';
        $okEn = 'Almost done! We sent you a confirmation email — click the link in it to activate your subscription.';

        // honeypot: real visitors never see this field
        if (trim((string) $this->get('company_website')) !== '') {
            return $done(200, $okAr, $okEn, true);
        }
        if ($limited = $this->rateLimitGuard('ip', 'blog_subscribe_ip', 6, 600)) {
            return $done(429, 'محاولات كتير — جرّب بعد شوية.', 'Too many attempts — try again in a while.', false);
        }
        $email = strtolower(trim((string) $this->get('email')));
        if (strlen($email) > 190 || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
            return $done(422, 'الإيميل غير صحيح.', 'That email address is not valid.', false);
        }
        {
            try {
                $rl = (new RateLimiter())->checkWithDetails('email:' . hash('sha256', $email), 'blog_subscribe_email', 3, 3600);
                if (!$rl['allowed']) return $done(429, 'محاولات كتير — جرّب بعد شوية.', 'Too many attempts — try again in a while.', false);
            } catch (Throwable $e) {
                // limiter unavailable: the per-IP limit above still applies
            }
        }
        $ip = function_exists('get_client_ip') ? (string) get_client_ip() : (string) ($_SERVER['REMOTE_ADDR'] ?? '');
        $r = (new BlogSignupService($this->db))->subscribe((string) $this->get('blog'), $email, (string) $this->get('name'), $ip, (string) ($_SERVER['HTTP_USER_AGENT'] ?? ''));
        if (empty($r['success'])) {
            return match ($r['error'] ?? '') {
                'invalid_email' => $done(422, 'الإيميل غير صحيح.', 'That email address is not valid.', false),
                'invalid_blog' => $done(404, 'المدونة غير موجودة.', 'Blog not found.', false),
                default => $done(503, 'مش قادرين نسجّل اشتراكك دلوقتي — جرّب بعد شوية.', 'We cannot register your subscription right now — try again later.', false),
            };
        }
        return $done(200, $okAr, $okEn, true);
    }
}
