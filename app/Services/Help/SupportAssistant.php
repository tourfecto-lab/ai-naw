<?php

/**
 * Tourfecto - support assistant: answers ONLY from the help article files (HelpCenter retrieval), cites the article,
 * and says "I do not know" (with the ticket form) when nothing matches. No web, no customer data in the prompt.
 *
 * Cost control: per-user and per-IP rate limits; a question with no matching article never calls the AI; the AI call is
 * counted against the plan's small-AI quota ('ai_tool') and NEVER charged to the wallet. When the quota is used up or the
 * AI is unavailable the customer still gets the best article's summary and steps (no AI).
 */
class SupportAssistant
{
    public const USER_PER_10MIN = 10;
    public const USER_PER_DAY = 40;
    public const IP_PER_10MIN = 25;
    public const MAX_QUESTION = 400;

    /** @var callable|null test hook: fn(int $userId): bool  (is there small-AI quota left?) */
    public static $quotaHook = null;
    /** @var callable|null test hook: fn(string $prompt): ?string  (AI call) */
    public static $aiHook = null;
    /** @var callable|null test hook: fn(int $userId): void  (count one unit of quota) */
    public static $consumeHook = null;

    /** test hook: makes rate-limit keys unique per test run (test DBs reuse user ids, the limiter cache outlives them) */
    public static string $limitSalt = '';

    private static bool $logReady = false;

    /** remove emails, long numbers, tokens and control characters before anything is logged or sent to the AI */
    public static function scrub(string $s, bool $placeholders = true): string
    {
        $s = preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F]/u', '', $s) ?? $s;
        $s = preg_replace('/[\w.+-]+@[\w-]+\.[\w.-]+/u', ($placeholders ? '[email]' : ' '), $s) ?? $s;
        $s = preg_replace('/https?:\/\/\S+/iu', ($placeholders ? '[link]' : ' '), $s) ?? $s;
        $s = preg_replace('/\d[\d\s-]{6,}\d/u', ($placeholders ? '[number]' : ' '), $s) ?? $s;
        $s = preg_replace('/\b[A-Za-z0-9_-]{28,}\b/', ($placeholders ? '[secret]' : ' '), $s) ?? $s;
        return trim($s);
    }

    private static function limited(string $id, string $scope, int $max, int $window): bool
    {
        try {
            $r = (new RateLimiter())->checkWithDetails($id, $scope, $max, $window);
            return empty($r['allowed']);
        } catch (Throwable $e) {
            return false; // a broken limiter must not lock customers out; the quota still protects cost
        }
    }

    /**
     * @param array<int,array{role:string,text:string}> $history last turns of this chat (client-supplied, scrubbed and capped here)
     * @return array{ok:bool,code?:string,error?:string,answer?:string,matched?:bool,used_ai?:bool,sources?:array,ticket_url?:string}
     */
    public static function ask(int $userId, string $ip, string $question, string $lang = 'ar', array $history = []): array
    {
        $lang = HelpCenter::lang($lang);
        $question = trim(mb_substr(trim($question), 0, self::MAX_QUESTION));
        $ticket = '/support?new=1';
        if (mb_strlen($question) < 3) {
            return ['ok' => false, 'code' => 'empty', 'error' => $lang === 'ar' ? 'اكتب سؤالك.' : 'Please type your question.'];
        }
        if (self::limited('user_' . $userId . self::$limitSalt, 'help_assistant', self::USER_PER_10MIN, 600)
            || self::limited('user_' . $userId . self::$limitSalt, 'help_assistant_day', self::USER_PER_DAY, 86400)
            || self::limited($ip !== '' ? $ip : '0.0.0.0', 'help_assistant_ip', self::IP_PER_10MIN, 600)) {
            return ['ok' => false, 'code' => 'rate_limited', 'ticket_url' => $ticket,
                'error' => $lang === 'ar' ? 'أسئلة كتير في وقت قصير. استنى شوية، أو افتح تذكرة لو الموضوع مستعجل.' : 'Too many questions in a short time. Please wait a little, or open a ticket if it is urgent.'];
        }

        $clean = self::scrub($question);
        $articles = HelpCenter::retrieve(self::scrub($question, false), $lang, 3);
        if (!$articles) {
            self::log($lang, false, '', false, $clean);
            return self::noAnswer($lang, $ticket);
        }

        $sources = array_map(fn ($a) => ['slug' => $a['slug'], 'title' => $a[$lang]['title']], $articles);
        $top = $articles[0];
        $answer = null;
        $usedAi = false;

        if (self::hasQuota($userId)) {
            $ai = self::callAi(self::buildPrompt($clean, $articles, $lang, $history), $userId);
            if ($ai !== null) {
                if (preg_match('/^\s*NO_ANSWER\b/u', $ai)) {
                    self::log($lang, false, $top['slug'], true, $clean);
                    return self::noAnswer($lang, $ticket);
                }
                $answer = $ai;
                $usedAi = true;
            }
        }
        if ($answer === null) {
            $answer = self::extractive($top, $lang);
        }
        self::log($lang, true, $top['slug'], $usedAi, $clean);
        return ['ok' => true, 'matched' => true, 'used_ai' => $usedAi, 'answer' => $answer, 'sources' => $sources, 'ticket_url' => $ticket];
    }

    private static function noAnswer(string $lang, string $ticket): array
    {
        return ['ok' => true, 'matched' => false, 'used_ai' => false, 'sources' => [], 'ticket_url' => $ticket,
            'answer' => $lang === 'ar'
                ? 'معنديش إجابة مؤكدة عن ده في مقالات المساعدة. بدل ما أخمّن، افتح تذكرة وفريق الدعم هيرد عليك (الزرار تحت بيجهّز التذكرة بمحادثتنا).'
                : 'I do not know the answer to that from the help articles. Rather than guess, please open a ticket and the support team will reply (the button below pre-fills it with this chat).'];
    }

    private static function extractive(array $a, string $lang): string
    {
        $t = $a[$lang];
        $out = ($lang === 'ar' ? 'في 60 ثانية: ' : 'In 60 seconds: ') . $t['tldr'] . "\n";
        foreach (array_slice($t['steps'] ?? [], 0, 6) as $i => $s) {
            $out .= ($i + 1) . '. ' . $s . "\n";
        }
        return trim($out);
    }

    private static function buildPrompt(string $q, array $articles, string $lang, array $history): string
    {
        $docs = '';
        foreach ($articles as $a) {
            $t = $a[$lang];
            $docs .= "### [" . $a['slug'] . '] ' . $t['title'] . "\n" . $t['tldr'] . "\n";
            foreach ($t['steps'] ?? [] as $i => $s) {
                $docs .= ($i + 1) . '. ' . $s . "\n";
            }
            foreach ($t['tips'] ?? [] as $s) {
                $docs .= '- ' . $s . "\n";
            }
            $docs .= "\n";
        }
        $conv = '';
        foreach (array_slice($history, -4) as $h) {
            $role = ($h['role'] ?? '') === 'assistant' ? 'assistant' : 'user';
            $conv .= $role . ': ' . mb_substr(self::scrub((string) ($h['text'] ?? '')), 0, 300) . "\n";
        }
        $rules = $lang === 'ar'
            ? "إنت مساعد دعم لمنصة Tourfecto. جاوب بالعربي المصري المبسّط وبشكل مختصر (أقل من 120 كلمة) باستخدام المقالات المرفقة فقط. ممنوع تضيف أي معلومة مش موجودة فيها أو تخترع أزرار أو أسعار أو وعود. لو المقالات ما بتجاوبش على السؤال اكتب كلمة NO_ANSWER بس. اكتب نص عادي من غير روابط."
            : 'You are the support assistant of the Tourfecto platform. Answer briefly (under 120 words) using ONLY the attached articles. Never add facts, buttons, prices or promises that are not in them. If the articles do not answer the question, reply with the single word NO_ANSWER. Plain text, no links.';
        return $rules . "\n\nARTICLES:\n" . $docs . ($conv !== '' ? "CHAT SO FAR:\n" . $conv . "\n" : '') . "QUESTION: " . $q . "\nANSWER:";
    }

    // ------------------------------------------------------------------ AI + quota

    private static function hasQuota(int $userId): bool
    {
        if (self::$quotaHook) {
            return (bool) (self::$quotaHook)($userId);
        }
        try {
            return class_exists('PlanUsage') && !empty(PlanUsage::quota($userId, 'ai_tool')['covered']);
        } catch (Throwable $e) {
            return false;
        }
    }

    private static function callAi(string $prompt, int $userId): ?string
    {
        try {
            if (self::$aiHook) {
                $txt = (self::$aiHook)($prompt);
            } else {
                if (!class_exists('GeminiClient')) {
                    return null;
                }
                $r = (new GeminiClient())->generateContent($prompt, ['task' => 'help_assistant']);
                $txt = !empty($r['success']) ? (string) $r['data'] : null;
            }
            $txt = $txt === null ? '' : trim($txt);
            if ($txt === '') {
                return null;
            }
            // one small-AI unit from the plan, only after a real answer (never the wallet)
            if (self::$consumeHook) {
                (self::$consumeHook)($userId);
            } elseif (class_exists('PlanUsage')) {
                PlanUsage::consume($userId, 'ai_tool', 'مساعد الدعم');
            }
            return mb_substr($txt, 0, 1200);
        } catch (Throwable $e) {
            error_log('[SupportAssistant] ai failed: ' . get_class($e));
            return null;
        }
    }

    // ------------------------------------------------------------------ gap log (no user id, scrubbed text)

    private static function log(string $lang, bool $matched, string $slug, bool $usedAi, string $question): void
    {
        try {
            $db = Database::getInstance();
            if (!self::$logReady) {
                $db->exec("CREATE TABLE IF NOT EXISTS help_assistant_log (
                    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY, created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
                    lang VARCHAR(2) NOT NULL DEFAULT 'ar', matched TINYINT(1) NOT NULL DEFAULT 0, used_ai TINYINT(1) NOT NULL DEFAULT 0,
                    article_slug VARCHAR(80) NOT NULL DEFAULT '', question VARCHAR(200) NOT NULL DEFAULT '',
                    KEY idx_hal_created (created_at), KEY idx_hal_matched (matched, created_at)
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
                self::$logReady = true;
            }
            $db->query('INSERT INTO help_assistant_log (lang, matched, used_ai, article_slug, question) VALUES (?, ?, ?, ?, ?)',
                [$lang, $matched ? 1 : 0, $usedAi ? 1 : 0, mb_substr($slug, 0, 80), mb_substr($question, 0, 200)]);
        } catch (Throwable $e) {
            // logging is optional
        }
    }

    /** questions the assistant could not answer lately (to write the next article): [{question, n}] */
    public static function topMisses(int $days = 30, int $limit = 15): array
    {
        try {
            return Database::getInstance()->query(
                'SELECT question, COUNT(*) n FROM help_assistant_log WHERE matched = 0 AND created_at >= DATE_SUB(NOW(), INTERVAL ' . (int) $days . ' DAY) GROUP BY question ORDER BY n DESC, MAX(id) DESC LIMIT ' . (int) $limit
            ) ?: [];
        } catch (Throwable $e) {
            return [];
        }
    }
}
