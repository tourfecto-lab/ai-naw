<?php

/**
 * Newsletter signup box for hosted blog articles. No third-party script: a plain HTML form posting to our own endpoint.
 * The visitor lands in the blog OWNER's email_subscribers as pending_optin and only becomes 'subscribed' after clicking the
 * confirmation link (EmailListService double opt-in). The subscriber is attached to a "Blog subscribers" list of the owner.
 */
class BlogSignupService
{
    public const LIST_NAME = 'Blog subscribers';

    private Database $db;

    public function __construct(?Database $db = null)
    {
        $this->db = $db ?? Database::getInstance();
    }

    /** Blog by handle -> ['website_id','user_id','handle'] (only blogs that exist). */
    public function resolve(string $handle): ?array
    {
        $handle = strtolower(trim($handle));
        if ($handle === '' || !preg_match('/^[a-z0-9-]{1,60}$/', $handle)) return null;
        try {
            return $this->db->query('SELECT website_id, user_id, handle FROM hosted_blogs WHERE handle = ? LIMIT 1', [$handle])[0] ?? null;
        } catch (Throwable $e) {
            return null;
        }
    }

    private function ownerListId(int $userId): ?int
    {
        $row = $this->db->query('SELECT id FROM email_lists WHERE user_id = ? AND name = ? LIMIT 1', [$userId, self::LIST_NAME])[0] ?? null;
        if ($row) return (int) $row['id'];
        $r = (new EmailListService())->createList($userId, self::LIST_NAME, 'Subscribers who signed up from your blog articles');
        return !empty($r['success']) ? (int) $r['id'] : null;
    }

    /**
     * @return array{success:bool,error?:string,pending_optin?:bool}  error: invalid_blog | invalid_email | unavailable
     */
    public function subscribe(string $handle, string $email, string $name = '', string $ip = '', string $userAgent = ''): array
    {
        $blog = $this->resolve($handle);
        if (!$blog) return ['success' => false, 'error' => 'invalid_blog'];
        $email = strtolower(trim($email));
        if (strlen($email) > 190 || !filter_var($email, FILTER_VALIDATE_EMAIL)) return ['success' => false, 'error' => 'invalid_email'];
        $name = mb_substr(trim(strip_tags($name)), 0, 100);
        $userId = (int) $blog['user_id'];
        $listId = $this->ownerListId($userId);
        if ($listId === null) return ['success' => false, 'error' => 'unavailable'];

        $res = (new EmailListService())->subscribe($userId, $email, [
            'name' => $name, 'source' => 'blog_form', 'require_optin' => true,
            'consent_ip' => $ip, 'user_agent' => mb_substr($userAgent, 0, 255),
            'consent_text' => 'Blog newsletter signup form (double opt-in)',
        ], $listId);
        if (empty($res['success'])) return ['success' => false, 'error' => 'unavailable'];
        return ['success' => true, 'pending_optin' => (bool) ($res['pending_optin'] ?? false)];
    }

    /** The embeddable box. Plain HTML + the honeypot; works with no JavaScript. */
    public static function boxHtml(string $handle, string $lang, string $actionUrl): string
    {
        $ar = $lang === 'ar';
        $e = fn ($s) => htmlspecialchars((string) $s, ENT_QUOTES, 'UTF-8');
        $t = $ar
            ? ['title' => 'اشترك في النشرة', 'body' => 'نصايح سفر وعروض جديدة على إيميلك. هنبعتلك رسالة تأكيد الأول.', 'email' => 'بريدك الإلكتروني', 'btn' => 'اشترك']
            : ['title' => 'Get our travel newsletter', 'body' => 'Travel tips and new offers by email. We will send you a confirmation message first.', 'email' => 'Your email', 'btn' => 'Subscribe'];
        return '<aside class="hb-news" style="margin:28px 0;padding:18px 20px;border:1px solid #e2e8f0;border-radius:12px;background:#f8fafc" dir="' . ($ar ? 'rtl' : 'ltr') . '">'
            . '<b style="display:block;font-size:17px;margin-bottom:4px">' . $e($t['title']) . '</b><p style="margin:0 0 12px;color:#475569;font-size:14px">' . $e($t['body']) . '</p>'
            . '<form method="post" action="' . $e($actionUrl) . '" style="display:flex;gap:8px;flex-wrap:wrap">'
            . '<input type="hidden" name="blog" value="' . $e($handle) . '"><input type="hidden" name="lang" value="' . $e($lang) . '">'
            // honeypot: invisible to people, bots fill it
            . '<div style="position:absolute;left:-9999px;top:auto;width:1px;height:1px;overflow:hidden" aria-hidden="true"><label>Website <input type="text" name="company_website" tabindex="-1" autocomplete="off"></label></div>'
            . '<input type="email" name="email" required maxlength="190" autocomplete="email" placeholder="' . $e($t['email']) . '" aria-label="' . $e($t['email']) . '" style="flex:1;min-width:200px;padding:10px 12px;border:1px solid #cbd5e1;border-radius:8px;font:inherit">'
            . '<button type="submit" style="padding:10px 18px;border:0;border-radius:8px;background:#0f766e;color:#fff;font:inherit;font-weight:600;cursor:pointer">' . $e($t['btn']) . '</button></form></aside>';
    }
}
