<?php

/**
 * دخول بالرابط السحري: GET/POST /login/magic  و  GET/POST /login/magic/{token}
 * الرابط في الإيميل بيفتح صفحة تأكيد (GET مابيستهلكش التوكن عشان سكانر الإيميلات)، والزرار (POST) هو اللي بيدخّل.
 */
class MagicLinkController extends Controller
{
    private function page(string $title, string $body): void
    {
        $ar = (function_exists('current_lang') ? current_lang() : 'ar') === 'ar';
        header('Content-Type: text/html; charset=utf-8');
        header('Cache-Control: no-store');
        header('Referrer-Policy: no-referrer');
        echo '<!doctype html><html lang="' . ($ar ? 'ar' : 'en') . '" dir="' . ($ar ? 'rtl' : 'ltr') . '"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><meta name="robots" content="noindex"><style>input,button{font-family:inherit}input[type=email]{font-size:16px;min-height:46px;direction:ltr;text-align:start}[dir=rtl] input[type=email]{text-align:right}button{min-height:46px}a{display:inline-block;padding:10px 6px}:focus-visible{outline:2px solid #2563eb;outline-offset:2px}</style><title>'
            . htmlspecialchars($title, ENT_QUOTES, 'UTF-8') . '</title></head><body style="font-family:Segoe UI,Tahoma,Arial,sans-serif;background:#f4f6f8;display:flex;align-items:center;justify-content:center;min-height:100vh;margin:0"><div style="background:#fff;padding:32px;border-radius:14px;max-width:420px;width:90%;box-shadow:0 4px 20px #0001"><h1 style="font-size:21px;margin-top:0">'
            . htmlspecialchars($title, ENT_QUOTES, 'UTF-8') . '</h1>' . $body . '</div></body></html>';
        exit;
    }

    private function lang(): string
    {
        return (function_exists('current_lang') ? current_lang() : 'ar') === 'ar' ? 'ar' : 'en';
    }

    private function csrfField(): string
    {
        return '<input type="hidden" name="csrf_token" value="' . htmlspecialchars(class_exists('Csrf') ? Csrf::token() : '', ENT_QUOTES, 'UTF-8') . '">';
    }

    private const BTN = 'background:#2563eb;color:#fff;border:0;padding:12px 22px;border-radius:10px;font-size:15px;cursor:pointer;width:100%';

    /** GET /login/magic */
    public function showForm(array $params = []): array
    {
        $ar = $this->lang() === 'ar';
        $this->page(
            $ar ? 'الدخول برابط على إيميلك' : 'Sign in with an email link',
            '<p style="color:#555;line-height:1.7">' . ($ar ? 'اكتب إيميلك وهنبعتلك رابط يدخّلك من غير باسورد.' : 'Enter your email and we will send you a link that signs you in without a password.') . '</p>'
            . '<form method="post" action="/login/magic">' . $this->csrfField()
            . '<input type="email" name="email" required autocomplete="email" inputmode="email" autocapitalize="none" spellcheck="false" enterkeyhint="send" style="width:100%;padding:11px;border:1px solid #cbd5e1;border-radius:8px;margin-bottom:12px;box-sizing:border-box">'
            . '<button style="' . self::BTN . '">' . ($ar ? 'ابعتلي الرابط' : 'Email me the link') . '</button></form>'
            . '<p style="text-align:center"><a href="/login">' . ($ar ? 'الدخول بالباسورد' : 'Use password instead') . '</a></p>'
        );
        return [];
    }

    /** POST /login/magic - رد عام دايمًا */
    public function request(array $params = []): array
    {
        if ($e = $this->verifyCsrf()) {
            return $e;
        }
        if ($e = $this->rateLimitGuard('ip', 'magic_link_ip', 10, 900)) {
            return $e;
        }
        $email = trim((string) $this->get('email'));
        $ip = function_exists('get_client_ip') ? get_client_ip() : (string) ($_SERVER['REMOTE_ADDR'] ?? '');
        try {
            $svc = new MagicLinkService();
            $raw = $svc->issue($email, $ip);
            if ($raw !== null) {
                $lang = (string) (Database::getInstance()->query('SELECT language FROM users WHERE email = ? LIMIT 1', [$email])[0]['language'] ?? 'ar');
                $svc->sendLink($email, $raw, $lang === 'en' ? 'en' : 'ar');
            }
        } catch (Throwable $e) {
            Logger::error('Magic link request failed', ['message' => $e->getMessage()]);
        }
        $ar = $this->lang() === 'ar';
        $this->page(
            $ar ? 'شوف إيميلك' : 'Check your email',
            '<p style="color:#555;line-height:1.7">' . ($ar ? 'لو الإيميل ده عليه حساب، هيوصله رابط الدخول خلال دقايق. الرابط صالح 15 دقيقة ولمرة واحدة.' : 'If an account exists for that email, a sign-in link is on its way. It works once and expires in 15 minutes.') . '</p>'
            . '<p style="text-align:center"><a href="/login">' . ($ar ? 'رجوع' : 'Back') . '</a></p>'
        );
        return [];
    }

    /** GET /login/magic/{token} - صفحة تأكيد، مابتستهلكش التوكن */
    public function confirm(array $params = []): array
    {
        $ar = $this->lang() === 'ar';
        $token = (string) ($params['token'] ?? '');
        if (!(new MagicLinkService())->isValid($token)) {
            $this->page($ar ? 'الرابط مش صالح' : 'Link not valid', '<p style="color:#555;line-height:1.7">' . ($ar ? 'الرابط ده انتهت صلاحيته أو اتستخدم قبل كده.' : 'This link has expired or was already used.') . '</p><p style="text-align:center"><a href="/login/magic">' . ($ar ? 'اطلب رابط جديد' : 'Request a new link') . '</a></p>');
        }
        $this->page(
            $ar ? 'تأكيد الدخول' : 'Confirm sign-in',
            '<form method="post" action="/login/magic/' . htmlspecialchars($token, ENT_QUOTES, 'UTF-8') . '">' . $this->csrfField()
            . '<button style="' . self::BTN . '">' . ($ar ? 'ادخل حسابي' : 'Sign me in') . '</button></form>'
        );
        return [];
    }

    /** POST /login/magic/{token} - الاستهلاك وفتح الجلسة */
    public function consume(array $params = []): array
    {
        if ($e = $this->verifyCsrf()) {
            return $e;
        }
        if ($e = $this->rateLimitGuard('ip', 'magic_link_consume', 20, 900)) {
            return $e;
        }
        $uid = null;
        try {
            $uid = (new MagicLinkService())->consume((string) ($params['token'] ?? ''));
            if ($uid) {
                $auth = (new ReflectionClass('AuthController'))->newInstanceWithoutConstructor();
                $user = (new User())->find($uid);
                if ($user) {
                    $hist = new ReflectionMethod('AuthController', 'recordLoginHistory');
                    $hist->setAccessible(true);
                    $hist->invoke($auth, $uid, (string) $user->getAttribute('email'), 'success');
                    $login = new ReflectionMethod('AuthController', 'completeLogin');
                    $login->setAccessible(true);
                    $login->invoke($auth, $user);
                    header('Location: /dashboard');
                    exit;
                }
            }
        } catch (Throwable $e) {
            Logger::error('Magic link login failed', ['message' => $e->getMessage()]);
        }
        $ar = $this->lang() === 'ar';
        $this->page($ar ? 'الرابط مش صالح' : 'Link not valid', '<p style="color:#555;line-height:1.7">' . ($ar ? 'الرابط ده انتهت صلاحيته أو اتستخدم قبل كده.' : 'This link has expired or was already used.') . '</p><p style="text-align:center"><a href="/login/magic">' . ($ar ? 'اطلب رابط جديد' : 'Request a new link') . '</a></p>');
        return [];
    }
}
