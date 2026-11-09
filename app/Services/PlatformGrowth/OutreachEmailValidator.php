<?php

/**
 * Tourfecto - فحص الإيميل قبل الإرسال عشان نقلل الارتداد: صيغة، دومين مؤقت، إيميلات نظام مش لشركة، دومين مالوش بريد (MX بكاش)،
 * وعناوين ارتدت قبل كده (قايمة منع دايمة). مفيش إرسال هنا ولا اتصال بره غير فحص DNS (ويتحقن في الاختبارات).
 * الإيميلات العامة للشركة (info@، booking@…) مسموحة: هي الأنسب للتواصل بين الشركات.
 */
final class OutreachEmailValidator
{
    /** دومينات إيميل مؤقت/وهمي شائعة: مفيش شركة سياحة حقيقية بتستقبل عليها */
    private const DISPOSABLE = [
        'mailinator.com', 'guerrillamail.com', 'guerrillamail.net', 'guerrillamail.org', 'sharklasers.com', '10minutemail.com', '10minutemail.net', 'temp-mail.org', 'tempmail.com',
        'tempmail.net', 'tempmailo.com', 'throwawaymail.com', 'yopmail.com', 'yopmail.fr', 'trashmail.com', 'trashmail.net', 'getnada.com', 'maildrop.cc', 'dispostable.com',
        'fakeinbox.com', 'mailnesia.com', 'mintemail.com', 'mytemp.email', 'emailondeck.com', 'moakt.com', 'mohmal.com', 'spamgourmet.com', 'discard.email', 'burnermail.io',
        'mailcatch.com', 'tempinbox.com', 'getairmail.com', 'e4ward.com', 'spambox.us', 'inboxkitten.com', 'tmpmail.org', 'tmpmail.net', 'harakirimail.com', 'mail.tm',
    ];
    /** عناوين نظام: مش بتوصل لحد بيقرا، والكتابة لها بتضر السمعة */
    private const SYSTEM_LOCAL = ['abuse', 'postmaster', 'mailer-daemon', 'mailerdaemon', 'noreply', 'no-reply', 'donotreply', 'do-not-reply', 'hostmaster', 'webmaster', 'spam', 'root', 'bounce', 'bounces', 'unsubscribe', 'privacy', 'dmarc', 'security'];
    /** دومينات أمثلة/قوالب بتظهر في مواقع كتير (حقل إيميل متساب بالقيمة الافتراضية): مفيش حد بيستقبل عليها */
    private const PLACEHOLDER_DOMAINS = [
        'example.com', 'example.org', 'example.net', 'yoursite.com', 'yourdomain.com', 'yourwebsite.com', 'yourcompany.com', 'yourbusiness.com', 'yourname.com',
        'mysite.com', 'mydomain.com', 'mywebsite.com', 'mycompany.com', 'domain.com', 'domain.org', 'website.com', 'company.com', 'sitename.com', 'site.com',
        'email.com', 'test.com', 'sample.com', 'sentry.io', 'sentry-next.wixpress.com', 'wixpress.com', 'godaddy.com', 'placeholder.com',
    ];
    /** الجزء قبل الـ @ لما يبقى قالب مش عنوان حقيقي */
    private const PLACEHOLDER_LOCAL = ['your', 'youremail', 'your-email', 'yourname', 'your.name', 'name', 'email', 'username', 'test', 'example', 'someone', 'sample', 'xxx', 'xxxx', 'johndoe', 'john.doe', 'firstname.lastname', 'first.last'];
    private const OK_TTL = 604800;   // 7 أيام
    private const BAD_TTL = 86400;   // يوم: ممكن يكون DNS مؤقت

    /** @var callable(string):?bool fn(domain) => true لو بيستقبل بريد، false لو لأ، null لو مش قادرين نحدد */
    private $resolver;
    private ?PDO $pdo;
    private bool $tables = false;
    /** @var array<string,bool> */
    private array $memo = [];

    public function __construct(?PDO $pdo = null, ?callable $resolver = null)
    {
        $this->pdo = $pdo;
        $this->resolver = $resolver ?? [self::class, 'dnsAccepts'];
    }

    public static function dnsAccepts(string $domain): ?bool
    {
        if (!function_exists('checkdnsrr')) {
            return null;
        }
        return checkdnsrr($domain, 'MX') || checkdnsrr($domain, 'A') || checkdnsrr($domain, 'AAAA');
    }

    /** إيميل قالب (contact@yoursite.com)، أو اسم ملف صورة/سكريبت اتقرا غلط كإيميل (logo@2x.png)، أو hash طويل زي بتاع Sentry */
    public static function isPlaceholder(string $local, string $domain): bool
    {
        $local = strtolower($local);
        $domain = strtolower($domain);
        foreach (self::PLACEHOLDER_DOMAINS as $d) {
            if ($domain === $d || str_ends_with($domain, '.' . $d)) {
                return true;
            }
        }
        if (in_array($local, self::PLACEHOLDER_LOCAL, true)) {
            return true;
        }
        if (preg_match('/\.(png|jpe?g|gif|svg|webp|ico|css|js|woff2?|ttf|pdf)$/', $domain)) {
            return true;
        }
        return (bool) preg_match('/^[0-9a-f]{24,}$/', $local);
    }

    public static function isDisposable(string $domain): bool
    {
        $d = strtolower($domain);
        foreach (self::DISPOSABLE as $x) {
            if ($d === $x || str_ends_with($d, '.' . $x)) {
                return true;
            }
        }
        return false;
    }

    /**
     * @return array{ok:bool, reason:?string, role:bool, email:string}
     *  reason: syntax | placeholder | disposable | system_address | no_mx | known_bounced
     */
    public function validate(string $email, bool $checkDns = true): array
    {
        $email = strtolower(trim($email));
        $out = static fn (bool $ok, ?string $reason, bool $role = false) => ['ok' => $ok, 'reason' => $reason, 'role' => $role, 'email' => $email];
        if (strlen($email) > 254 || !filter_var($email, FILTER_VALIDATE_EMAIL) || substr_count($email, '@') !== 1) {
            return $out(false, 'syntax');
        }
        [$local, $domain] = explode('@', $email);
        if (!str_contains($domain, '.') || strlen($local) > 64 || preg_match('/\.\./', $email)) {
            return $out(false, 'syntax');
        }
        if (self::isPlaceholder($local, $domain)) {
            return $out(false, 'placeholder');
        }
        if (self::isDisposable($domain)) {
            return $out(false, 'disposable');
        }
        if (in_array($local, self::SYSTEM_LOCAL, true)) {
            return $out(false, 'system_address');
        }
        $role = class_exists('SalesCompliance') && SalesCompliance::isRoleEmail($email);
        if ($this->isSuppressed($email)) {
            return $out(false, 'known_bounced', $role);
        }
        if ($checkDns && !$this->domainAccepts($domain)) {
            return $out(false, 'no_mx', $role);
        }
        return $out(true, null, $role);
    }

    /** MX/A بكاش في الذاكرة وفي قاعدة البيانات. فشل DNS المؤقت (null) مابيتحسبش رفض */
    public function domainAccepts(string $domain): bool
    {
        $domain = strtolower($domain);
        if (isset($this->memo[$domain])) {
            return $this->memo[$domain];
        }
        if ($this->pdo && $this->ensureTables()) {
            try {
                $st = $this->pdo->prepare('SELECT ok, UNIX_TIMESTAMP(checked_at) ts FROM platform_mx_cache WHERE domain=?');
                $st->execute([$domain]);
                if ($row = $st->fetch(PDO::FETCH_ASSOC)) {
                    $ttl = (int) $row['ok'] === 1 ? self::OK_TTL : self::BAD_TTL;
                    if (time() - (int) $row['ts'] < $ttl) {
                        return $this->memo[$domain] = (int) $row['ok'] === 1;
                    }
                }
            } catch (Throwable $e) {
                // الكاش مش متاح: نسأل DNS
            }
        }
        $r = ($this->resolver)($domain);
        if ($r === null) {
            return true; // مش قادرين نحدد: ماننضرش الشركة بسبب عطل DNS عندنا
        }
        if ($this->pdo && $this->ensureTables()) {
            try {
                $this->pdo->prepare('INSERT INTO platform_mx_cache(domain,ok,checked_at) VALUES(?,?,NOW()) ON DUPLICATE KEY UPDATE ok=VALUES(ok), checked_at=NOW()')->execute([$domain, $r ? 1 : 0]);
            } catch (Throwable $e) {
                // نكمّل من غير كاش
            }
        }
        return $this->memo[$domain] = $r;
    }

    public function isSuppressed(string $email): bool
    {
        if (!$this->pdo || !$this->ensureTables()) {
            return false;
        }
        try {
            $st = $this->pdo->prepare('SELECT 1 FROM platform_email_suppression WHERE email=? LIMIT 1');
            $st->execute([strtolower(trim($email))]);
            return (bool) $st->fetchColumn();
        } catch (Throwable $e) {
            return false;
        }
    }

    /** عنوان ارتد ارتداد دائم: يتمنع للأبد (حتى لو الشركة اتحذفت وانضافت تاني) */
    public function suppress(string $email, string $reason = 'hard_bounce'): void
    {
        $email = strtolower(trim($email));
        if ($email === '' || !$this->pdo || !$this->ensureTables()) {
            return;
        }
        $this->pdo->prepare('INSERT IGNORE INTO platform_email_suppression(email,reason,created_at) VALUES(?,?,NOW())')->execute([mb_substr($email, 0, 254), mb_substr($reason, 0, 40)]);
    }

    public function suppressedCount(): int
    {
        if (!$this->pdo || !$this->ensureTables()) {
            return 0;
        }
        try {
            return (int) $this->pdo->query('SELECT COUNT(*) FROM platform_email_suppression')->fetchColumn();
        } catch (Throwable $e) {
            return 0;
        }
    }

    private function ensureTables(): bool
    {
        if ($this->tables) {
            return true;
        }
        try {
            $this->pdo->exec('CREATE TABLE IF NOT EXISTS platform_mx_cache (domain VARCHAR(255) NOT NULL PRIMARY KEY, ok TINYINT NOT NULL DEFAULT 0, checked_at DATETIME NOT NULL) DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci');
            $this->pdo->exec('CREATE TABLE IF NOT EXISTS platform_email_suppression (email VARCHAR(254) NOT NULL PRIMARY KEY, reason VARCHAR(40) NOT NULL DEFAULT \'hard_bounce\', created_at DATETIME NOT NULL) DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci');
            return $this->tables = true;
        } catch (Throwable $e) {
            return false;
        }
    }
}
