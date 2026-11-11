<?php

/**
 * Tourfecto - فحص الإيميل قبل الإرسال عشان نقلل الارتداد: صيغة، دومين مؤقت، إيميلات نظام مش لشركة، دومين مالوش بريد (MX بكاش)،
 * عناوين ارتدت قبل كده (قايمة منع دايمة)، وفحص RCPT حقيقي اختياري (العنوان نفسه موجود فعلاً عند السيرفر، مش بس دومينه بيستقبل بريد).
 * مفيش إرسال رسالة هنا؛ الاتصالات الوحيدة هي فحص DNS وفحص RCPT (من غير MAIL FROM فيه محتوى) وكلاهما بيتحقن في الاختبارات.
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
    private const MAILBOX_OK_TTL = 259200;  // 3 أيام
    private const MAILBOX_BAD_TTL = 86400;  // يوم: ممكن يكون غريليستينج مؤقت

    /** @var callable(string):?bool fn(domain) => true لو بيستقبل بريد، false لو لأ، null لو مش قادرين نحدد */
    private $resolver;
    /** @var callable(string):?bool fn(email) => true لو السيرفر قبل العنوان (RCPT)، false لو رفضه صراحة (550)، null لو مش قادرين نتأكد */
    private $rcptProbe;
    private ?PDO $pdo;
    private bool $tables = false;
    /** @var array<string,bool> */
    private array $memo = [];

    public function __construct(?PDO $pdo = null, ?callable $resolver = null, ?callable $rcptProbe = null)
    {
        $this->pdo = $pdo;
        $this->resolver = $resolver ?? [self::class, 'dnsAccepts'];
        $this->rcptProbe = $rcptProbe ?? [self::class, 'smtpRcptAccepts'];
    }

    public static function dnsAccepts(string $domain): ?bool
    {
        if (!function_exists('checkdnsrr')) {
            return null;
        }
        return checkdnsrr($domain, 'MX') || checkdnsrr($domain, 'A') || checkdnsrr($domain, 'AAAA');
    }

    /**
     * فحص RCPT حقيقي (من غير إرسال رسالة): بيتصل بسيرفر الشركة ويسأله "هتقبل الإيميل ده؟" بـ MAIL FROM فاضي.
     * 550/551/553 = العنوان مش موجود فعليًا. أي حاجة تانية (تايم آوت، رفض مؤقت، بورت 25 مقفول) = مش قادرين نتأكد،
     * فمانمنعش الشركة بسبب عطل عندنا (نفس فلسفة dnsAccepts).
     */
    public static function smtpRcptAccepts(string $email): ?bool
    {
        if (!function_exists('stream_socket_client') || !class_exists('SafeHttp')) {
            return null;
        }
        $at = strrpos($email, '@');
        if ($at === false) {
            return null;
        }
        $domain = substr($email, $at + 1);
        $hosts = [];
        $weights = [];
        if (function_exists('getmxrr') && @getmxrr($domain, $hosts, $weights) && $hosts) {
            array_multisort($weights, $hosts);
        } else {
            $hosts = [$domain];
        }
        foreach (array_slice($hosts, 0, 2) as $host) {
            $result = self::probeMx((string) $host, $email);
            if ($result !== null) {
                return $result;
            }
        }
        return null;
    }

    private static function probeMx(string $host, string $email): ?bool
    {
        $ip = @gethostbyname($host);
        if ($ip === $host || !SafeHttp::isPublicIp($ip)) {
            return null; // ماقدرناش نحله لـ IP عام: مانحكمش على الشركة بسبب كده
        }
        $fp = @stream_socket_client('tcp://' . $ip . ':25', $errno, $errstr, 4);
        if (!$fp) {
            return null;
        }
        stream_set_timeout($fp, 4);
        try {
            $read = static function () use ($fp): string {
                $resp = '';
                do {
                    $line = fgets($fp, 1024);
                    if ($line === false) {
                        break;
                    }
                    $resp = $line;
                } while (isset($line[3]) && $line[3] === '-');
                return $resp;
            };
            if (!str_starts_with($read(), '2')) {
                return null;
            }
            fwrite($fp, "EHLO tourfecto.pro\r\n");
            $read();
            fwrite($fp, "MAIL FROM:<>\r\n");
            if (!str_starts_with($read(), '2')) {
                return null;
            }
            fwrite($fp, 'RCPT TO:<' . $email . ">\r\n");
            $rcpt = $read();
            fwrite($fp, "QUIT\r\n");
            $meta = stream_get_meta_data($fp);
            if (!empty($meta['timed_out'])) {
                return null;
            }
            $code = (int) substr($rcpt, 0, 3);
            if ($code >= 200 && $code < 300) {
                return true;
            }
            if (in_array($code, [550, 551, 553], true)) {
                return false;
            }
            return null;
        } finally {
            fclose($fp);
        }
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
     *  reason: syntax | placeholder | disposable | system_address | no_mx | no_mailbox | known_bounced
     * @param bool $checkMailbox فحص RCPT حقيقي على السيرفر (بطيء شوية: اتصال شبكة). بس وقت الإرسال الفعلي الحقيقي، مش في الموافقة الجماعية
     */
    public function validate(string $email, bool $checkDns = true, bool $checkMailbox = false): array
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
        if ($checkMailbox && !$this->mailboxAccepts($email)) {
            return $out(false, 'no_mailbox', $role);
        }
        return $out(true, null, $role);
    }

    /** MX بيرد لكن العنوان نفسه مش موجود (RCPT رفض صراحة 550/551/553). بكاش في الذاكرة وفي قاعدة البيانات */
    public function mailboxAccepts(string $email): bool
    {
        $email = strtolower(trim($email));
        if (isset($this->memo['mb:' . $email])) {
            return $this->memo['mb:' . $email];
        }
        if ($this->pdo && $this->ensureTables()) {
            try {
                $st = $this->pdo->prepare('SELECT ok, UNIX_TIMESTAMP(checked_at) ts FROM platform_rcpt_cache WHERE email=?');
                $st->execute([$email]);
                if ($row = $st->fetch(PDO::FETCH_ASSOC)) {
                    $ttl = (int) $row['ok'] === 1 ? self::MAILBOX_OK_TTL : self::MAILBOX_BAD_TTL;
                    if (time() - (int) $row['ts'] < $ttl) {
                        return $this->memo['mb:' . $email] = (int) $row['ok'] === 1;
                    }
                }
            } catch (Throwable $e) {
                // الكاش مش متاح: نسأل السيرفر
            }
        }
        $r = ($this->rcptProbe)($email);
        if ($r === null) {
            return true; // مش قادرين نتأكد: ماننضرش الشركة بسبب بورت 25 مقفول أو غريليستينج
        }
        if ($this->pdo && $this->ensureTables()) {
            try {
                $this->pdo->prepare('INSERT INTO platform_rcpt_cache(email,ok,checked_at) VALUES(?,?,NOW()) ON DUPLICATE KEY UPDATE ok=VALUES(ok), checked_at=NOW()')->execute([$email, $r ? 1 : 0]);
            } catch (Throwable $e) {
                // نكمّل من غير كاش
            }
        }
        return $this->memo['mb:' . $email] = $r;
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
            $this->pdo->exec('CREATE TABLE IF NOT EXISTS platform_rcpt_cache (email VARCHAR(254) NOT NULL PRIMARY KEY, ok TINYINT NOT NULL DEFAULT 0, checked_at DATETIME NOT NULL) DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci');
            return $this->tables = true;
        } catch (Throwable $e) {
            return false;
        }
    }
}
