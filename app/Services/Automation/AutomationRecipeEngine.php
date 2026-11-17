<?php

/**
 * Tourfecto - محرك وصفات الأتمتة (تشغيل + أمان + سجل)
 *
 * الترتيب لكل (وصفة، إجراء، حدث):
 *   1) مفتاح الإيقاف الطارئ / الوصفة موقوفة بالقاطع / الوصفة مقفولة → مانعمل حاجة.
 *   2) مفتاح عدم التكرار (وصفة + حدث + إجراء) في automation_runs: مرة واحدة بس مهما اتكرر الـ cron.
 *   3) الإيميل: صالح؟ محظور؟ ملغي الاشتراك؟ (تسويقي: لازم مشترك) → تخطي نهائي بسبب مفهوم.
 *   4) ساعات الهدوء + حد التكرار لكل شخص (كل المصادر) → تأجيل (بيتعاد في الدورة الجاية، وبيتلغي بعد 48 ساعة).
 *   5) قاطع الأمان: 5 إخفاقات متتالية أو أكتر من 30 إرسال في الساعة → إيقاف الوصفة + إشعار + إيميل لصاحب الحساب.
 *   6) الإجراء: إيميل / مهمة CRM / وسم / إشعار داخلي. مفيش أي رسالة واتساب/ماسنجر/إنستجرام ولا نشر على Meta/Google.
 * وضع التجربة (dryRun) بيرجّع مين هيتأثر من غير ما يكتب أو يبعت أي حاجة.
 */
class AutomationRecipeEngine
{
    public const MAX_ATTEMPTS = 3;
    public const HOURLY_SEND_LIMIT = 30;
    public const BREAKER_FAILURES = 5;
    public const DEFER_EXPIRY_HOURS = 48;
    public const RETENTION_DAYS = 90;
    /** أسباب بتأجّل (مش بتحرق الحدث) */
    private const TRANSIENT = ['quiet_hours', 'frequency_cap', 'no_payment_link', 'no_review_url'];

    /** @var object */
    private $db;
    /** @var callable|null fn(int $userId, string $email, string $name, string $subject, string $html): array{success:bool,error?:string} */
    private $sender;
    /** @var callable|null fn(int $userId, string $title, string $body): void  (للاختبار بدل إيميل المالك الحقيقي) */
    private $ownerMailer;
    private AutomationRecipeGuard $guard;

    public function __construct($db = null, ?callable $sender = null, ?callable $clock = null, ?callable $ownerMailer = null)
    {
        $this->db = $db ?? Database::getInstance();
        $this->sender = $sender;
        $this->ownerMailer = $ownerMailer;
        $this->guard = new AutomationRecipeGuard($this->db, $clock);
    }

    public function guard(): AutomationRecipeGuard
    {
        return $this->guard;
    }

    // =====================================================================
    // الوصفات: قراءة / تفعيل / تعديل
    // =====================================================================

    public function row(int $userId, string $key): ?array
    {
        try {
            return $this->db->query('SELECT * FROM automation_recipes WHERE user_id = ? AND recipe_key = ? LIMIT 1', [$userId, $key])[0] ?? null;
        } catch (\Throwable $e) {
            return null;
        }
    }

    /** المحتوى الفعلي = الافتراضي مدموج عليه تعديلات العميل */
    public function content(int $userId, string $key): array
    {
        $def = AutomationRecipeCatalog::get($key);
        if (!$def) {
            return [];
        }
        $out = [];
        foreach (['email', 'task', 'notify'] as $part) {
            if (isset($def[$part])) {
                $out[$part] = $def[$part];
            }
        }
        $out['review_url'] = '';
        $out['resume_url'] = '';
        $saved = [];
        $row = $this->row($userId, $key);
        if ($row && !empty($row['content_json'])) {
            $saved = json_decode((string) $row['content_json'], true) ?: [];
        }
        foreach (['email' => ['subject', 'body'], 'task' => ['title', 'desc'], 'notify' => ['title', 'body']] as $part => $fields) {
            foreach (['ar', 'en'] as $lang) {
                foreach ($fields as $f) {
                    $v = $saved[$part][$lang][$f] ?? null;
                    if (is_string($v) && trim($v) !== '' && isset($out[$part][$lang])) {
                        $out[$part][$lang][$f] = $v;
                    }
                }
            }
        }
        foreach (['review_url', 'resume_url'] as $u) {
            if (isset($saved[$u]) && is_string($saved[$u])) {
                $out[$u] = $saved[$u];
            }
        }
        return $out;
    }

    /** بيانات المعرض كاملة لصفحة العميل */
    public function gallery(int $userId): array
    {
        $rows = [];
        try {
            foreach ($this->db->query('SELECT * FROM automation_recipes WHERE user_id = ?', [$userId]) as $r) {
                $rows[$r['recipe_key']] = $r;
            }
        } catch (\Throwable $e) {
        }
        $stats = [];
        try {
            foreach ($this->db->query(
                "SELECT recipe_key, result, COUNT(*) n FROM automation_runs WHERE user_id = ? AND created_at >= (NOW() - INTERVAL 30 DAY) GROUP BY recipe_key, result",
                [$userId]
            ) as $s) {
                $stats[$s['recipe_key']][$s['result']] = (int) $s['n'];
            }
        } catch (\Throwable $e) {
        }
        $out = [];
        foreach (AutomationRecipeCatalog::all() as $key => $def) {
            $r = $rows[$key] ?? null;
            $content = $this->content($userId, $key);
            $out[] = [
                'key' => $key,
                'icon' => $def['icon'],
                'trigger' => $def['trigger'],
                'name' => $def['name'], 'desc' => $def['desc'],
                'actions' => array_map(static fn($a) => $a['type'], $def['actions']),
                'needs' => $def['needs'] ?? [],
                'enabled' => $r ? (int) $r['enabled'] : 0,
                'paused' => $r ? (int) $r['paused_by_breaker'] : 0,
                'paused_reason' => $r['paused_reason'] ?? null,
                'consecutive_failures' => $r ? (int) $r['consecutive_failures'] : 0,
                'content' => $content,
                'stats' => $stats[$key] ?? [],
            ];
        }
        return $out;
    }

    public function setEnabled(int $userId, string $key, bool $enabled): array
    {
        $def = AutomationRecipeCatalog::get($key);
        if (!$def) {
            return ['success' => false, 'error' => 'unknown_recipe'];
        }
        if ($enabled) {
            $content = $this->content($userId, $key);
            foreach ($def['needs'] ?? [] as $need) {
                if (trim((string) ($content[$need] ?? '')) === '') {
                    return ['success' => false, 'error' => 'needs_' . $need];
                }
            }
        }
        $this->db->query(
            'INSERT INTO automation_recipes (user_id, recipe_key, enabled) VALUES (?, ?, ?) ON DUPLICATE KEY UPDATE enabled = VALUES(enabled)',
            [$userId, $key, $enabled ? 1 : 0]
        );
        return ['success' => true];
    }

    /** العميل بيرجّع وصفة وقفها القاطع (بعد ما يراجع السبب) */
    public function resume(int $userId, string $key): array
    {
        $row = $this->row($userId, $key);
        if (!$row) {
            return ['success' => false, 'error' => 'unknown_recipe'];
        }
        $this->db->query(
            'UPDATE automation_recipes SET paused_by_breaker = 0, paused_reason = NULL, paused_at = NULL, consecutive_failures = 0 WHERE user_id = ? AND recipe_key = ?',
            [$userId, $key]
        );
        return ['success' => true];
    }

    public function saveContent(int $userId, string $key, array $in): array
    {
        $def = AutomationRecipeCatalog::get($key);
        if (!$def) {
            return ['success' => false, 'error' => 'unknown_recipe'];
        }
        $row = $this->row($userId, $key);
        $saved = $row && !empty($row['content_json']) ? (json_decode((string) $row['content_json'], true) ?: []) : [];
        $limits = ['subject' => 200, 'title' => 200, 'body' => 20000, 'desc' => 1000];
        foreach (['email' => ['subject', 'body'], 'task' => ['title', 'desc'], 'notify' => ['title', 'body']] as $part => $fields) {
            if (!isset($def[$part]) || !isset($in[$part]) || !is_array($in[$part])) {
                continue;
            }
            foreach (['ar', 'en'] as $lang) {
                foreach ($fields as $f) {
                    if (!isset($in[$part][$lang][$f]) || !is_string($in[$part][$lang][$f])) {
                        continue;
                    }
                    $v = $in[$part][$lang][$f];
                    $v = ($part === 'email' && $f === 'body') ? EmailPostBookingDripService::sanitizeBody($v) : trim(strip_tags($v));
                    if ($v === '' && $f !== 'desc') {
                        return ['success' => false, 'error' => 'empty_text'];
                    }
                    if (mb_strlen($v) > ($limits[$f] ?? 500)) {
                        return ['success' => false, 'error' => 'too_long'];
                    }
                    $saved[$part][$lang][$f] = $v;
                }
            }
        }
        foreach (['review_url', 'resume_url'] as $u) {
            if (array_key_exists($u, $in)) {
                $v = trim((string) $in[$u]);
                if ($v !== '' && (!preg_match('#^https?://#i', $v) || !filter_var($v, FILTER_VALIDATE_URL) || strlen($v) > 500)) {
                    return ['success' => false, 'error' => 'invalid_url'];
                }
                $saved[$u] = $v;
            }
        }
        $this->db->query(
            'INSERT INTO automation_recipes (user_id, recipe_key, enabled, content_json) VALUES (?, ?, 0, ?) ON DUPLICATE KEY UPDATE content_json = VALUES(content_json)',
            [$userId, $key, json_encode($saved, JSON_UNESCAPED_UNICODE)]
        );
        return ['success' => true];
    }

    // =====================================================================
    // التشغيل (cron)
    // =====================================================================

    /** @return array{users:int,sent:int,skipped:int,failed:int,deferred:int,paused:int} */
    public function processAll(): array
    {
        $out = ['users' => 0, 'sent' => 0, 'skipped' => 0, 'failed' => 0, 'deferred' => 0, 'paused' => 0];
        try {
            $users = $this->db->query('SELECT DISTINCT user_id FROM automation_recipes WHERE enabled = 1 AND paused_by_breaker = 0');
        } catch (\Throwable $e) {
            return $out;
        }
        foreach ($users as $u) {
            $out['users']++;
            $r = $this->processUser((int) $u['user_id']);
            foreach (['sent', 'skipped', 'failed', 'deferred', 'paused'] as $k) {
                $out[$k] += $r[$k];
            }
        }
        $this->maintenance();
        return $out;
    }

    public function processUser(int $userId): array
    {
        $out = ['sent' => 0, 'skipped' => 0, 'failed' => 0, 'deferred' => 0, 'paused' => 0];
        if ($this->guard->killSwitchOn($userId)) {
            return $out;
        }
        $lock = 'autorec_' . $userId;
        $got = false;
        try {
            $got = (int) ($this->db->query('SELECT GET_LOCK(?, 0) AS l', [$lock])[0]['l'] ?? 0) === 1;
        } catch (\Throwable $e) {
        }
        if (!$got) {
            return $out; // دورة تانية شغّالة على نفس الحساب
        }
        try {
            $rows = $this->db->query('SELECT * FROM automation_recipes WHERE user_id = ? AND enabled = 1 AND paused_by_breaker = 0', [$userId]);
            $settings = $this->guard->settings($userId);
            foreach ($rows as $row) {
                $def = AutomationRecipeCatalog::get((string) $row['recipe_key']);
                if (!$def) {
                    continue;
                }
                $r = $this->processRecipe($userId, (string) $row['recipe_key'], $def, $settings);
                foreach (['sent', 'skipped', 'failed', 'deferred'] as $k) {
                    $out[$k] += $r[$k];
                }
                $out['paused'] += $r['paused'] ? 1 : 0;
            }
        } finally {
            try {
                $this->db->query('SELECT RELEASE_LOCK(?)', [$lock]);
            } catch (\Throwable $e) {
            }
        }
        return $out;
    }

    private function processRecipe(int $userId, string $key, array $def, array $settings): array
    {
        $out = ['sent' => 0, 'skipped' => 0, 'failed' => 0, 'deferred' => 0, 'paused' => false];
        foreach ($def['actions'] as $action) {
            $events = $this->candidates($userId, $key, $action['type'], null);
            foreach ($events as $ev) {
                $res = $this->handle($userId, $key, $def, $action, $ev, $settings);
                if (isset($out[$res])) {
                    $out[$res]++;
                }
                if ($res === 'paused') {
                    $out['paused'] = true;
                    return $out;
                }
            }
        }
        return $out;
    }

    /** مسح السجل الأقدم من 90 يوم + إلغاء المؤجّل اللي عدّى عليه 48 ساعة */
    public function maintenance(): void
    {
        try {
            $this->db->exec("UPDATE automation_runs SET result = 'skipped', reason = 'expired' WHERE result = 'deferred' AND created_at < (NOW() - INTERVAL " . self::DEFER_EXPIRY_HOURS . " HOUR)");
            $this->db->exec('DELETE FROM automation_runs WHERE created_at < (NOW() - INTERVAL ' . self::RETENTION_DAYS . ' DAY) LIMIT 5000');
        } catch (\Throwable $e) {
            error_log('[AutomationRecipeEngine] maintenance: ' . $e->getMessage());
        }
    }

    // =====================================================================
    // معالجة حدث واحد
    // =====================================================================

    /** @return string sent|skipped|failed|deferred|duplicate|paused */
    private function handle(int $userId, string $key, array $def, array $action, array $ev, array $settings): string
    {
        $type = $action['type'];
        $eventKey = $ev['base'] . ':' . $type;
        $run = $this->claim($userId, $key, $def['trigger'], $eventKey, $type, $ev);
        if ($run === null) {
            return 'duplicate';
        }
        $verdict = $this->evaluate($userId, $key, $def, $action, $ev, $settings, true);
        if ($verdict['decision'] === 'rate_limit') {
            $this->trip($userId, $key, 'rate_limit', $this->tr('أكتر من ' . self::HOURLY_SEND_LIMIT . ' إيميل في ساعة واحدة', 'More than ' . self::HOURLY_SEND_LIMIT . ' emails in one hour'));
            return 'paused';
        }
        if ($verdict['decision'] === 'skip') {
            $this->finish((int) $run['id'], 'skipped', $verdict['reason'], $verdict['detail'] ?? null);
            return 'skipped';
        }
        if ($verdict['decision'] === 'defer') {
            $this->finish((int) $run['id'], 'deferred', $verdict['reason'], $verdict['detail'] ?? null);
            return 'deferred';
        }

        $attempts = (int) $run['attempts'] + 1;
        [$ok, $reason, $detail, $final] = $this->execute($userId, $key, $def, $type, $ev);
        if ($ok) {
            $this->finish((int) $run['id'], 'sent', 'ok', $detail, $attempts);
            $this->noteSuccess($userId, $key);
            return 'sent';
        }
        if ($final) {
            $this->finish((int) $run['id'], 'skipped', $reason, $detail, $attempts);
            return 'skipped';
        }
        $this->finish((int) $run['id'], 'failed', $reason, $detail, $attempts);
        if ($this->noteFailure($userId, $key, $reason, $detail)) {
            return 'paused';
        }
        return 'failed';
    }

    /**
     * القرار من غير تنفيذ (بيستخدمه وضع التجربة كمان).
     * @return array{decision:string,reason?:string,detail?:?string}  decision: run|skip|defer|rate_limit
     */
    private function evaluate(int $userId, string $key, array $def, array $action, array $ev, array $settings, bool $checkRate): array
    {
        $type = $action['type'];
        if ($type === 'email') {
            $email = strtolower(trim((string) ($ev['email'] ?? '')));
            if ($r = $this->guard->emailBlockReason($userId, $email, !empty($action['marketing']))) {
                return ['decision' => 'skip', 'reason' => $r];
            }
            if ($r = $this->recipeSkip($userId, $key, $ev)) {
                return $r;
            }
            if ($this->guard->inQuietHours($userId, $settings)) {
                return ['decision' => 'defer', 'reason' => 'quiet_hours', 'detail' => sprintf('%02d:00-%02d:00', $settings['quiet_start'], $settings['quiet_end'])];
            }
            $until = $this->guard->capBlockedUntil($userId, $email, $settings);
            if ($until !== null) {
                return ['decision' => 'defer', 'reason' => 'frequency_cap', 'detail' => date('Y-m-d H:i', $until)];
            }
            if ($checkRate && $this->sentLastHour($userId, $key) >= self::HOURLY_SEND_LIMIT) {
                return ['decision' => 'rate_limit', 'reason' => 'rate_limit'];
            }
            return ['decision' => 'run'];
        }
        if ($type === 'tag' && !empty($ev['has_tag'])) {
            return ['decision' => 'skip', 'reason' => 'already_vip'];
        }
        if (in_array($type, ['task', 'tag'], true) && !empty($ev['contact_id']) && !$this->contactOwned($userId, (int) $ev['contact_id'])) {
            return ['decision' => 'skip', 'reason' => 'contact_missing'];
        }
        return ['decision' => 'run'];
    }

    /** شروط خاصة بكل وصفة بتتفحص قبل الإرسال */
    private function recipeSkip(int $userId, string $key, array $ev): ?array
    {
        $b = $ev['booking'] ?? null;
        if ($b) {
            $fresh = $this->db->query('SELECT * FROM bookings WHERE id = ? AND user_id = ? LIMIT 1', [(int) $b['id'], $userId])[0] ?? null;
            if (!$fresh) {
                return ['decision' => 'skip', 'reason' => 'booking_not_active'];
            }
            $st = (string) $fresh['status'];
            $okStatus = match ($key) {
                'trip_tomorrow' => ['confirmed'],
                'payment_pending', 'abandoned_booking' => ['pending'],
                default => ['confirmed', 'completed'],
            };
            if (!in_array($st, $okStatus, true)) {
                return ['decision' => 'skip', 'reason' => in_array($key, ['payment_pending', 'abandoned_booking'], true) ? 'already_paid' : 'booking_not_active'];
            }
            if (in_array($key, ['payment_pending', 'abandoned_booking'], true) && isset($fresh['amount_paid']) && (float) $fresh['amount_paid'] >= (float) $fresh['total_amount'] && (float) $fresh['total_amount'] > 0) {
                return ['decision' => 'skip', 'reason' => 'already_paid'];
            }
        }
        if ($key === 'payment_pending' && trim((string) ($ev['vars']['pay_url'] ?? '')) === '') {
            return ['decision' => 'defer', 'reason' => 'no_payment_link'];
        }
        if ($key === 'review_request' && trim((string) ($ev['vars']['review_url'] ?? '')) === '') {
            return ['decision' => 'defer', 'reason' => 'no_review_url'];
        }
        $dripStep = ['booking_confirmed' => 'thank_you', 'trip_tomorrow' => 'pre_trip', 'review_request' => 'review_request'][$key] ?? null;
        if ($dripStep && $this->dripCovers($userId, $dripStep)) {
            return ['decision' => 'skip', 'reason' => 'covered_by_drip'];
        }
        return null;
    }

    private function dripCovers(int $userId, string $step): bool
    {
        try {
            $s = (new EmailPostBookingDripService($this->db))->settings($userId);
            if (empty($s['enabled']) || empty($s['steps'][$step]['enabled'])) {
                return false;
            }
            return $step !== 'review_request' || trim((string) $s['review_url']) !== '';
        } catch (\Throwable $e) {
            return false;
        }
    }

    private function contactOwned(int $userId, int $contactId): bool
    {
        try {
            return !empty($this->db->query('SELECT id FROM crm_contacts WHERE id = ? AND user_id = ? LIMIT 1', [$contactId, $userId]));
        } catch (\Throwable $e) {
            return false;
        }
    }

    private function sentLastHour(int $userId, string $key): int
    {
        try {
            return (int) ($this->db->query(
                "SELECT COUNT(*) c FROM automation_runs WHERE user_id = ? AND recipe_key = ? AND action = 'email' AND result = 'sent' AND updated_at >= (NOW() - INTERVAL 1 HOUR)",
                [$userId, $key]
            )[0]['c'] ?? 0);
        } catch (\Throwable $e) {
            return 0;
        }
    }

    // =====================================================================
    // مفتاح عدم التكرار + السجل
    // =====================================================================

    /** @return array|null صف السجل لو لازم نشتغل عليه، null لو اتعمل قبل كده */
    private function claim(int $userId, string $key, string $trigger, string $eventKey, string $action, array $ev): ?array
    {
        $pdo = $this->db->getConnection();
        $ins = $pdo->prepare(
            "INSERT IGNORE INTO automation_runs (user_id, recipe_key, trigger_event, event_key, action, contact_id, contact_email, contact_name, booking_id, result, attempts)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, 'deferred', 0)"
        );
        $ins->execute([
            $userId, $key, $trigger, $eventKey, $action,
            $ev['contact_id'] ?? null, isset($ev['email']) ? strtolower((string) $ev['email']) : null,
            isset($ev['name']) ? mb_substr((string) $ev['name'], 0, 191) : null, $ev['booking']['id'] ?? null,
        ]);
        $row = $this->db->query('SELECT * FROM automation_runs WHERE user_id = ? AND recipe_key = ? AND event_key = ? LIMIT 1', [$userId, $key, $eventKey])[0] ?? null;
        if (!$row) {
            return null;
        }
        if ($ins->rowCount() === 1 || $row['result'] === 'deferred') {
            return $row;
        }
        if ($row['result'] === 'failed' && (int) $row['attempts'] < self::MAX_ATTEMPTS) {
            return $row;
        }
        return null;
    }

    private function finish(int $runId, string $result, ?string $reason, ?string $detail, ?int $attempts = null): void
    {
        $this->db->query(
            'UPDATE automation_runs SET result = ?, reason = ?, detail = ?' . ($attempts !== null ? ', attempts = ' . (int) $attempts : '') . ' WHERE id = ?',
            [$result, $reason, $detail !== null ? mb_substr($detail, 0, 500) : null, $runId]
        );
    }

    // =====================================================================
    // قاطع الأمان
    // =====================================================================

    private function noteSuccess(int $userId, string $key): void
    {
        $this->db->query('UPDATE automation_recipes SET consecutive_failures = 0 WHERE user_id = ? AND recipe_key = ? AND consecutive_failures > 0', [$userId, $key]);
    }

    /** @return bool true لو القاطع وقف الوصفة */
    private function noteFailure(int $userId, string $key, ?string $reason, ?string $detail): bool
    {
        $this->db->query('UPDATE automation_recipes SET consecutive_failures = consecutive_failures + 1 WHERE user_id = ? AND recipe_key = ?', [$userId, $key]);
        $row = $this->row($userId, $key);
        if ($row && (int) $row['consecutive_failures'] >= self::BREAKER_FAILURES) {
            $this->trip($userId, $key, 'failures', $this->tr(self::BREAKER_FAILURES . ' إخفاقات ورا بعض (آخرها: ' . mb_substr((string) ($detail ?: $reason), 0, 120) . ')', self::BREAKER_FAILURES . ' failures in a row (last: ' . mb_substr((string) ($detail ?: $reason), 0, 120) . ')'));
            return true;
        }
        return false;
    }

    public function trip(int $userId, string $key, string $code, string $reasonText): void
    {
        $changed = $this->db->query(
            'UPDATE automation_recipes SET paused_by_breaker = 1, paused_reason = ?, paused_at = NOW() WHERE user_id = ? AND recipe_key = ? AND paused_by_breaker = 0',
            [mb_substr($code . ': ' . $reasonText, 0, 255), $userId, $key]
        );
        if (!$changed) {
            return; // اتوقفت قبل كده: ماننبّهش تاني
        }
        $def = AutomationRecipeCatalog::get($key);
        $name = $def ? AutomationRecipeCatalog::label($def['name'], 'ar') : $key;
        $title = 'الأتمتة "' . $name . '" اتوقفت تلقائيًا للأمان';
        $body = 'السبب: ' . $reasonText . '. ماحدش هيوصله حاجة منها لحد ما تراجعها وتضغط "كمّل". افتح صفحة وصفات الأتمتة.';
        if (class_exists('Notification')) {
            try {
                Notification::notify($userId, 'automation_paused', $title, $body, '/automation/recipes');
            } catch (\Throwable $e) {
            }
        }
        $this->mailOwner($userId, $title, $body);
    }

    private function mailOwner(int $userId, string $title, string $body): void
    {
        try {
            if ($this->ownerMailer) {
                call_user_func($this->ownerMailer, $userId, $title, $body);
                return;
            }
            $u = $this->db->query('SELECT email, name FROM users WHERE id = ? LIMIT 1', [$userId])[0] ?? null;
            if (!$u || empty($u['email'])) {
                return;
            }
            $url = rtrim(defined('APP_URL') ? (string) APP_URL : 'https://tourfecto.pro', '/') . '/automation/recipes';
            $html = '<div dir="rtl" style="font-family:Arial;font-size:15px;line-height:1.8"><p>' . htmlspecialchars($body, ENT_QUOTES, 'UTF-8') . '</p><p><a href="' . htmlspecialchars($url, ENT_QUOTES, 'UTF-8') . '">' . htmlspecialchars($url, ENT_QUOTES, 'UTF-8') . '</a></p></div>';
            (new Mailer())->send((string) $u['email'], (string) ($u['name'] ?? ''), $title, $html);
        } catch (\Throwable $e) {
            error_log('[AutomationRecipeEngine] owner mail: ' . $e->getMessage());
        }
    }

    private function tr(string $ar, string $en): string
    {
        return $ar;
    }

    // =====================================================================
    // التنفيذ
    // =====================================================================

    /** @return array{0:bool,1:string,2:?string,3:bool} [نجح, سبب, تفصيل, نهائي(مش هنعيد)] */
    private function execute(int $userId, string $key, array $def, string $type, array $ev): array
    {
        $content = $this->content($userId, $key);
        $lang = $ev['lang'] ?? 'ar';
        $vars = $ev['vars'] ?? [];
        try {
            switch ($type) {
                case 'email':
                    return $this->sendEmail($userId, $key, $content, $ev, $lang, $vars);
                case 'task':
                    $t = $content['task'][$lang] ?? $content['task']['ar'];
                    $cfg = $def['task'];
                    $due = date('Y-m-d 09:00:00', $this->guard->now() + ((int) ($cfg['due_days'] ?? 0)) * 86400);
                    $this->insertTask($userId, [
                        'title' => $this->fill($t['title'], $vars, false),
                        'description' => $this->fill((string) ($t['desc'] ?? ''), $vars, false),
                        'due_date' => $due, 'priority' => $cfg['priority'] ?? 'medium',
                        'related_type' => $ev['related_type'] ?? null, 'related_id' => $ev['related_id'] ?? null,
                    ]);
                    return [true, 'ok', null, false];
                case 'tag':
                    return $this->addTag($userId, (int) $ev['contact_id'], (string) $def['tag']);
                case 'notify':
                    $n = $content['notify'][$lang] ?? $content['notify']['ar'];
                    if (class_exists('Notification')) {
                        Notification::notify($userId, 'automation_recipe', $this->fill($n['title'], $vars, false), $this->fill($n['body'], $vars, false), '/crm/tasks');
                    }
                    return [true, 'ok', null, false];
            }
        } catch (\Throwable $e) {
            return [false, 'action_failed', $e->getMessage(), false];
        }
        return [false, 'action_failed', 'unknown action', false];
    }

    /** قيم enum لعمود في crm_tasks (الجدول اتعمل بأكتر من migration وقيم الحالة بتختلف: open / pending) */
    private function taskEnum(string $col): array
    {
        static $cache = [];
        if (!isset($cache[$col])) {
            $cache[$col] = [];
            try {
                $row = $this->db->query("SHOW COLUMNS FROM crm_tasks LIKE '" . $col . "'")[0] ?? null;
                if ($row && preg_match_all("/'([^']+)'/", (string) $row['Type'], $m)) {
                    $cache[$col] = $m[1];
                }
            } catch (\Throwable $e) {
            }
        }
        return $cache[$col];
    }

    private function insertTask(int $userId, array $t): void
    {
        $status = in_array('open', $this->taskEnum('status'), true) ? 'open' : 'pending';
        $prio = (string) ($t['priority'] ?? 'medium');
        $prios = $this->taskEnum('priority');
        if ($prios && !in_array($prio, $prios, true)) {
            $prio = in_array('high', $prios, true) ? 'high' : 'medium';
        }
        $rt = $t['related_type'] ?? null;
        $types = $this->taskEnum('related_type');
        if ($rt !== null && $types) {
            $short = preg_replace('/^crm_/', '', rtrim((string) $rt, 's'));
            $rt = in_array($short, $types, true) ? $short : (in_array($rt, $types, true) ? $rt : null);
        }
        $this->db->query(
            'INSERT INTO crm_tasks (user_id, created_by_user_id, assigned_to_user_id, related_type, related_id, title, description, due_date, priority, status)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)',
            [$userId, $userId, $userId, $rt, $rt !== null ? ($t['related_id'] ?? null) : null, mb_substr((string) $t['title'], 0, 190), (string) ($t['description'] ?? ''), $t['due_date'] ?? null, $prio, $status]
        );
    }

    private function addTag(int $userId, int $contactId, string $tag): array
    {
        $c = $this->db->query('SELECT id, tags FROM crm_contacts WHERE id = ? AND user_id = ? LIMIT 1', [$contactId, $userId])[0] ?? null;
        if (!$c) {
            return [false, 'contact_missing', null, true];
        }
        $tags = json_decode((string) ($c['tags'] ?? ''), true);
        $tags = is_array($tags) ? $tags : [];
        if (!in_array($tag, $tags, true)) {
            $tags[] = $tag;
            $this->db->query('UPDATE crm_contacts SET tags = ? WHERE id = ? AND user_id = ?', [json_encode($tags, JSON_UNESCAPED_UNICODE), $contactId, $userId]);
        }
        return [true, 'ok', null, false];
    }

    private function sendEmail(int $userId, string $key, array $content, array $ev, string $lang, array $vars): array
    {
        $email = strtolower(trim((string) $ev['email']));
        $name = (string) ($ev['name'] ?? '');
        $sub = $this->guard->ensureSubscriber($userId, $email, $name);
        if (!$sub) {
            return [false, 'send_failed', 'subscriber_create_failed', false];
        }
        $tpl = $content['email'][$lang] ?? $content['email']['ar'];
        $subject = trim(html_entity_decode($this->fill($tpl['subject'], $vars, true), ENT_QUOTES | ENT_HTML5, 'UTF-8'));
        $body = AutomationRecipeCatalog::expandButtons($tpl['body'], $lang);
        $body = $this->fill($body, $vars, true);
        $body = preg_replace('#<p[^>]*><a href="">[^<]*</a></p>#u', '', $body) ?? $body; // زر من غير رابط
        $unsub = rtrim(defined('APP_URL') ? (string) APP_URL : 'https://tourfecto.pro', '/') . '/api/email-marketing/unsubscribe/' . rawurlencode((string) $sub['unsubscribe_token']);
        $dir = $lang === 'en' ? 'ltr' : 'rtl';
        $footer = '<div style="text-align:center;font-size:11px;color:#9ca3af;padding:16px 0;">'
            . ($lang === 'en' ? 'No longer want to receive these emails? ' : 'لم تعد ترغب في استلام هذه الرسائل؟ ')
            . '<a href="' . htmlspecialchars($unsub, ENT_QUOTES, 'UTF-8') . '" style="color:#6b7280;">' . ($lang === 'en' ? 'Unsubscribe' : 'إلغاء الاشتراك') . '</a></div>';
        $html = '<!DOCTYPE html><html lang="' . $lang . '" dir="' . $dir . '"><head><meta charset="UTF-8"><meta name="viewport" content="width=device-width, initial-scale=1.0"></head>'
            . '<body style="margin:0;padding:0;background-color:#f3f4f6;"><table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="padding:24px 0;"><tr><td align="center">'
            . '<table role="presentation" width="600" cellpadding="0" cellspacing="0" style="max-width:600px;width:100%;background-color:#ffffff;border-radius:12px;"><tr>'
            . '<td dir="' . $dir . '" style="padding:28px 32px;font-family:Arial,Helvetica,sans-serif;font-size:15px;line-height:1.8;color:#111827;text-align:' . ($lang === 'en' ? 'left' : 'right') . ';">'
            . $body . '</td></tr></table>' . $footer . '</td></tr></table></body></html>';
        try {
            $res = $this->sender
                ? (array) call_user_func($this->sender, $userId, $email, $name, $subject, $html)
                : (array) (new SmtpSettingsService())->mailerForUser($userId)->send($email, $name, $subject, $html);
        } catch (\Throwable $e) {
            $res = ['success' => false, 'error' => $e->getMessage()];
        }
        if (!empty($res['success'])) {
            return [true, 'ok', null, false];
        }
        $error = substr((string) ($res['error'] ?? 'send_failed'), 0, 400);
        if (class_exists('EmailReputationGuard') && EmailReputationGuard::isHardBounce(EmailReputationGuard::classifyError($error))) {
            try {
                (new ContactManagementService())->recordDeliveryIssue($userId, $email, 'bounce', $error);
            } catch (\Throwable $e) {
            }
            return [false, 'hard_bounce', $error, true];
        }
        return [false, 'send_failed', $error, false];
    }

    private function fill(string $text, array $vars, bool $escape): string
    {
        return (string) preg_replace_callback('/\{\{([a-z_]+)\}\}/', static function ($m) use ($vars, $escape) {
            $v = (string) ($vars[$m[1]] ?? '');
            if (!$escape) {
                return $v;
            }
            return htmlspecialchars($v, ENT_QUOTES, 'UTF-8');
        }, $text);
    }

    // =====================================================================
    // وضع التجربة: مين هيتأثر من غير ما نبعت أو نكتب حاجة
    // =====================================================================

    public function dryRun(int $userId, string $key, int $limit = 50): array
    {
        $def = AutomationRecipeCatalog::get($key);
        if (!$def) {
            return ['success' => false, 'error' => 'unknown_recipe'];
        }
        $settings = $this->guard->settings($userId);
        $row = $this->row($userId, $key);
        $global = null;
        if ($settings['kill_switch']) {
            $global = 'kill_switch';
        } elseif ($row && (int) $row['paused_by_breaker']) {
            $global = 'recipe_paused';
        } elseif (!$row || !(int) $row['enabled']) {
            $global = 'recipe_disabled';
        }
        $items = [];
        $would = 0;
        foreach ($def['actions'] as $action) {
            foreach ($this->candidates($userId, $key, $action['type'], null, $limit) as $ev) {
                $v = $this->evaluate($userId, $key, $def, $action, $ev, $settings, false);
                $outcome = $v['decision'] === 'run' ? 'would_run' : ($v['decision'] === 'defer' ? 'would_defer' : 'would_skip');
                $would += $outcome === 'would_run' ? 1 : 0;
                $items[] = [
                    'action' => $action['type'], 'contact_name' => (string) ($ev['name'] ?? ''), 'contact_email' => (string) ($ev['email'] ?? ''),
                    'booking_id' => $ev['booking']['id'] ?? null, 'outcome' => $outcome,
                    'reason' => $v['reason'] ?? 'would_send', 'detail' => $v['detail'] ?? null,
                ];
                if (count($items) >= $limit) {
                    break 2;
                }
            }
        }
        return ['success' => true, 'recipe' => $key, 'blocked_by' => $global, 'would_affect' => $would, 'items' => $items];
    }

    // =====================================================================
    // "ليه ماشتغلتش؟" لعميل بعينه
    // =====================================================================

    public function explain(int $userId, string $query): array
    {
        $query = trim($query);
        if ($query === '') {
            return ['success' => false, 'error' => 'empty_query'];
        }
        $contact = null;
        if (ctype_digit($query)) {
            $contact = $this->db->query('SELECT id, name, email, language FROM crm_contacts WHERE id = ? AND user_id = ? LIMIT 1', [(int) $query, $userId])[0] ?? null;
        }
        if (!$contact) {
            $like = '%' . str_replace(['%', '_'], ['\\%', '\\_'], $query) . '%';
            $contact = $this->db->query('SELECT id, name, email, language FROM crm_contacts WHERE user_id = ? AND (email = ? OR name LIKE ? OR email LIKE ?) ORDER BY (email = ?) DESC, id DESC LIMIT 1', [$userId, strtolower($query), $like, $like, strtolower($query)])[0] ?? null;
        }
        $email = $contact ? strtolower(trim((string) $contact['email'])) : (filter_var($query, FILTER_VALIDATE_EMAIL) ? strtolower($query) : '');
        if (!$contact && $email === '') {
            return ['success' => false, 'error' => 'contact_not_found'];
        }
        $settings = $this->guard->settings($userId);
        $general = [];
        if ($settings['kill_switch']) {
            $general[] = 'kill_switch';
        }
        if ($email === '') {
            $general[] = 'no_email';
        } else {
            if ($r = $this->guard->emailBlockReason($userId, $email, false)) {
                $general[] = $r;
            }
            if ($this->guard->capBlockedUntil($userId, $email, $settings) !== null) {
                $general[] = 'frequency_cap';
            }
        }
        if ($this->guard->inQuietHours($userId, $settings)) {
            $general[] = 'quiet_hours';
        }
        $filter = ['contact_id' => $contact ? (int) $contact['id'] : 0, 'email' => $email];
        $recipes = [];
        foreach (AutomationRecipeCatalog::all() as $key => $def) {
            $row = $this->row($userId, $key);
            $runs = [];
            try {
                $runs = $this->db->query(
                    'SELECT action, result, reason, detail, created_at FROM automation_runs WHERE user_id = ? AND recipe_key = ? AND (contact_id = ? OR (contact_email <> \'\' AND contact_email = ?)) ORDER BY id DESC LIMIT 3',
                    [$userId, $key, $filter['contact_id'], $email]
                );
            } catch (\Throwable $e) {
            }
            $reason = null;
            if ($settings['kill_switch']) {
                $reason = 'kill_switch';
            } elseif (!$row || !(int) $row['enabled']) {
                $reason = 'recipe_disabled';
            } elseif ((int) $row['paused_by_breaker']) {
                $reason = 'recipe_paused';
            } elseif ($runs) {
                $reason = 'ok';
                foreach ($runs as $lr) {
                    if ($lr['result'] !== 'sent') {
                        $reason = (string) ($lr['reason'] ?: 'ok');
                        break;
                    }
                }
            } else {
                $match = false;
                foreach ($def['actions'] as $a) {
                    if ($this->candidates($userId, $key, $a['type'], $filter, 1)) {
                        $match = true;
                        break;
                    }
                }
                $reason = $match ? 'will_fire' : 'trigger_not_met';
            }
            $recipes[] = [
                'key' => $key, 'name' => $def['name'], 'enabled' => $row ? (int) $row['enabled'] : 0,
                'reason' => $reason, 'last_runs' => $runs,
            ];
        }
        return [
            'success' => true,
            'contact' => $contact ? ['id' => (int) $contact['id'], 'name' => (string) $contact['name'], 'email' => (string) $contact['email']] : ['id' => null, 'name' => '', 'email' => $email],
            'general' => $general, 'recipes' => $recipes,
        ];
    }

    // =====================================================================
    // سجل التشغيل (للصفحة)
    // =====================================================================

    public function runs(int $userId, array $f = [], int $page = 1, int $perPage = 50): array
    {
        $where = ['user_id = ?'];
        $args = [$userId];
        if (!empty($f['recipe']) && AutomationRecipeCatalog::get((string) $f['recipe'])) {
            $where[] = 'recipe_key = ?';
            $args[] = (string) $f['recipe'];
        }
        if (!empty($f['result']) && in_array($f['result'], ['sent', 'skipped', 'failed', 'deferred'], true)) {
            $where[] = 'result = ?';
            $args[] = (string) $f['result'];
        }
        if (!empty($f['q'])) {
            $like = '%' . str_replace(['%', '_'], ['\\%', '\\_'], trim((string) $f['q'])) . '%';
            $where[] = '(contact_email LIKE ? OR contact_name LIKE ? OR event_key LIKE ?)';
            array_push($args, $like, $like, $like);
        }
        $perPage = max(10, min(100, $perPage));
        $page = max(1, $page);
        $w = implode(' AND ', $where);
        $total = (int) ($this->db->query("SELECT COUNT(*) c FROM automation_runs WHERE {$w}", $args)[0]['c'] ?? 0);
        $rows = $this->db->query(
            "SELECT id, recipe_key, trigger_event, action, contact_id, contact_email, contact_name, booking_id, result, reason, detail, attempts, created_at, updated_at
               FROM automation_runs WHERE {$w} ORDER BY id DESC LIMIT " . $perPage . ' OFFSET ' . (($page - 1) * $perPage),
            $args
        );
        foreach ($rows as &$r) {
            $r['reason_text'] = AutomationRecipeCatalog::reasonText($r['reason']);
            $r['recipe_name'] = ($d = AutomationRecipeCatalog::get($r['recipe_key'])) ? AutomationRecipeCatalog::label($d['name']) : $r['recipe_key'];
        }
        unset($r);
        return ['total' => $total, 'page' => $page, 'per_page' => $perPage, 'items' => $rows];
    }

    public function summary(int $userId): array
    {
        $out = ['sent' => 0, 'skipped' => 0, 'failed' => 0, 'deferred' => 0];
        try {
            foreach ($this->db->query("SELECT result, COUNT(*) n FROM automation_runs WHERE user_id = ? AND created_at >= (NOW() - INTERVAL 7 DAY) GROUP BY result", [$userId]) as $r) {
                $out[$r['result']] = (int) $r['n'];
            }
        } catch (\Throwable $e) {
        }
        return $out;
    }

    /** لصحة المنصة وملخص المالك: كل الحسابات */
    public function platformSummary(): array
    {
        $out = ['sent_24h' => 0, 'skipped_24h' => 0, 'failed_24h' => 0, 'paused' => [], 'with_errors' => 0, 'ready' => true];
        try {
            foreach ($this->db->query("SELECT result, COUNT(*) n FROM automation_runs WHERE created_at >= (NOW() - INTERVAL 1 DAY) GROUP BY result") as $r) {
                if (isset($out[$r['result'] . '_24h'])) {
                    $out[$r['result'] . '_24h'] = (int) $r['n'];
                }
            }
            $out['paused'] = $this->db->query("SELECT user_id, recipe_key, paused_reason, paused_at FROM automation_recipes WHERE paused_by_breaker = 1 ORDER BY paused_at DESC LIMIT 50");
            $out['with_errors'] = (int) ($this->db->query("SELECT COUNT(*) c FROM automation_recipes WHERE enabled = 1 AND paused_by_breaker = 0 AND consecutive_failures > 0")[0]['c'] ?? 0);
        } catch (\Throwable $e) {
            $out['ready'] = false;
        }
        return $out;
    }

    // =====================================================================
    // الأحداث المرشّحة لكل وصفة
    // =====================================================================

    private function done(int $userId, string $key, string $keyExpr): string
    {
        return "NOT EXISTS (SELECT 1 FROM automation_runs ar WHERE ar.user_id = " . (int) $userId . " AND ar.recipe_key = '" . $key . "' AND ar.event_key = {$keyExpr}"
            . " AND (ar.result IN ('sent','skipped') OR (ar.result = 'failed' AND ar.attempts >= " . self::MAX_ATTEMPTS . ")))";
    }

    private function dt(int $secondsAgo): string
    {
        return date('Y-m-d H:i:s', $this->guard->now() - $secondsAgo);
    }

    private array $companyCache = [];

    private function company(int $userId): string
    {
        if (!isset($this->companyCache[$userId])) {
            try {
                $this->companyCache[$userId] = (string) ($this->db->query('SELECT company_name FROM users WHERE id = ? LIMIT 1', [$userId])[0]['company_name'] ?? '');
            } catch (\Throwable $e) {
                $this->companyCache[$userId] = '';
            }
        }
        return $this->companyCache[$userId];
    }

    private static function firstName(string $name): string
    {
        $name = trim($name);
        return $name === '' ? '' : (string) mb_substr($name, 0, (int) mb_strpos($name . ' ', ' '));
    }

    private static function pickLang(?string $lang, string $name): string
    {
        $lang = strtolower(trim((string) $lang));
        if ($lang === 'en' || $lang === 'ar') {
            return $lang;
        }
        return preg_match('/\p{Arabic}/u', $name) ? 'ar' : ($name === '' ? 'ar' : 'en');
    }

    /** مرشّح مبني على عميل CRM */
    private function contactEvent(int $userId, array $c, string $base, array $extra = []): array
    {
        $name = (string) ($c['name'] ?? '');
        return array_merge([
            'base' => $base, 'contact_id' => (int) $c['id'], 'email' => strtolower(trim((string) ($c['email'] ?? ''))), 'name' => $name,
            'lang' => self::pickLang($c['language'] ?? null, $name),
            'vars' => ['first_name' => self::firstName($name), 'name' => $name, 'company_name' => $this->company($userId)],
        ], $extra);
    }

    private function bookingFilter(?array $f): array
    {
        if (!$f) {
            return ['', []];
        }
        return [' AND (b.customer_id = ? OR (b.customer_email <> \'\' AND b.customer_email = ?))', [(int) $f['contact_id'], (string) $f['email']]];
    }

    /**
     * @param array|null $filter ['contact_id'=>int,'email'=>string] لتضييق البحث على عميل (للتفسير)
     * @return array<int,array>
     */
    public function candidates(int $userId, string $key, string $action, ?array $filter, ?int $limit = null): array
    {
        $limit = $limit ?? ($key === 'winback_90d' ? 5 : 100);
        $limit = max(1, min(200, $limit));
        try {
            $method = 'cand' . str_replace(' ', '', ucwords(str_replace('_', ' ', $key)));
            return method_exists($this, $method) ? $this->$method($userId, $key, $action, $filter, $limit) : [];
        } catch (\Throwable $e) {
            error_log('[AutomationRecipeEngine] candidates ' . $key . ': ' . $e->getMessage());
            return [];
        }
    }

    private function candNewLead(int $uid, string $key, string $action, ?array $f, int $limit): array
    {
        $args = [$uid, $this->dt(48 * 3600)];
        $fc = '';
        if ($f) {
            $fc = ' AND c.id = ?';
            $args[] = (int) $f['contact_id'];
        }
        $rows = $this->db->query(
            "SELECT l.id lid, c.id, c.name, c.email, c.language FROM crm_leads l JOIN crm_contacts c ON c.id = l.contact_id
              WHERE c.user_id = ? AND l.created_at >= ? AND l.status = 'new'{$fc} AND " . $this->done($uid, $key, "CONCAT('lead:', l.id, ':{$action}')") . "
              ORDER BY l.id DESC LIMIT {$limit}",
            $args
        );
        $out = [];
        foreach ($rows as $r) {
            $out[] = $this->contactEvent($uid, $r, 'lead:' . $r['lid'], ['related_type' => 'crm_leads', 'related_id' => (int) $r['lid']]);
        }
        return $out;
    }

    private function candLeadNoReply(int $uid, string $key, string $action, ?array $f, int $limit): array
    {
        $t3 = $this->dt(3 * 86400);
        $args = [$uid, $this->dt(14 * 86400), $t3, $t3, $uid, $t3, $uid, $t3];
        $fc = '';
        if ($f) {
            $fc = ' AND c.id = ?';
            $args[] = (int) $f['contact_id'];
        }
        $rows = $this->db->query(
            "SELECT l.id lid, c.id, c.name, c.email, c.language FROM crm_leads l JOIN crm_contacts c ON c.id = l.contact_id
              WHERE c.user_id = ? AND l.status = 'new' AND l.created_at >= ? AND l.created_at <= ?
                AND (l.last_engagement_at IS NULL OR l.last_engagement_at <= ?)
                AND NOT EXISTS (SELECT 1 FROM crm_notes n WHERE n.user_id = ? AND n.related_id = l.id AND n.related_type IN ('crm_leads','lead') AND n.created_at >= ?)
                AND NOT EXISTS (SELECT 1 FROM crm_activities a WHERE a.user_id = ? AND a.related_id = l.id AND a.related_type IN ('lead','crm_leads') AND a.created_at >= ?){$fc}
                AND " . $this->done($uid, $key, "CONCAT('lead:', l.id, ':noreply:{$action}')") . "
              ORDER BY l.id DESC LIMIT {$limit}",
            $args
        );
        $out = [];
        foreach ($rows as $r) {
            $out[] = $this->contactEvent($uid, $r, 'lead:' . $r['lid'] . ':noreply', ['related_type' => 'crm_leads', 'related_id' => (int) $r['lid']]);
        }
        return $out;
    }

    /** حجوزات بشرط SQL معيّن → أحداث */
    private function bookingEvents(int $uid, string $key, string $action, ?array $f, int $limit, string $cond, array $condArgs, string $suffix, array $extraVars = []): array
    {
        [$fc, $fa] = $this->bookingFilter($f);
        $rows = $this->db->query(
            "SELECT b.*, p.name AS product_name FROM bookings b LEFT JOIN crm_products p ON p.id = b.product_id AND p.user_id = b.user_id
              WHERE b.user_id = ? AND b.customer_email IS NOT NULL AND b.customer_email <> '' AND {$cond}{$fc}
                AND " . $this->done($uid, $key, "CONCAT('booking:', b.id, ':{$suffix}{$action}')") . "
              ORDER BY b.id DESC LIMIT {$limit}",
            array_merge([$uid], $condArgs, $fa)
        );
        $company = $this->company($uid);
        $out = [];
        foreach ($rows as $b) {
            $name = (string) $b['customer_name'];
            $vars = [
                'first_name' => self::firstName($name), 'name' => $name, 'company_name' => $company,
                'trip_name' => (string) ($b['product_name'] ?? ''), 'trip_date' => (string) $b['start_date'],
                'booking_reference' => (string) $b['booking_reference'],
            ] + $extraVars;
            $ev = [
                'base' => 'booking:' . $b['id'] . ($suffix !== '' ? ':' . rtrim($suffix, ':') : ''), 'contact_id' => $b['customer_id'] ? (int) $b['customer_id'] : null,
                'email' => strtolower(trim((string) $b['customer_email'])), 'name' => $name,
                'lang' => self::pickLang(null, $name), 'booking' => ['id' => (int) $b['id']], 'vars' => $vars,
            ];
            $out[] = $ev;
        }
        return $out;
    }

    private function candBookingConfirmed(int $uid, string $key, string $action, ?array $f, int $limit): array
    {
        return $this->bookingEvents($uid, $key, $action, $f, $limit, "b.status IN ('confirmed','completed') AND b.updated_at >= ?", [$this->dt(2 * 86400)], '');
    }

    private function activePayLink(int $bookingId): string
    {
        try {
            $t = $this->db->query("SELECT token FROM booking_payment_links WHERE booking_id = ? AND status = 'active' AND expires_at > NOW() ORDER BY id DESC LIMIT 1", [$bookingId])[0]['token'] ?? '';
            return $t !== '' ? PaymentLinkService::url((string) $t) : '';
        } catch (\Throwable $e) {
            return '';
        }
    }

    private function candPaymentPending(int $uid, string $key, string $action, ?array $f, int $limit): array
    {
        $evs = $this->bookingEvents($uid, $key, $action, $f, $limit, "b.status = 'pending' AND b.created_at <= ? AND b.created_at >= ?", [$this->dt(86400), $this->dt(7 * 86400)], 'pay:');
        foreach ($evs as &$e) {
            $e['vars']['pay_url'] = $this->activePayLink((int) $e['booking']['id']);
        }
        return $evs;
    }

    private function candTripTomorrow(int $uid, string $key, string $action, ?array $f, int $limit): array
    {
        $tomorrow = (new DateTimeImmutable('@' . $this->guard->now()))->setTimezone($this->guard->ownerTimezone($uid))->modify('+1 day')->format('Y-m-d');
        return $this->bookingEvents($uid, $key, $action, $f, $limit, "b.status = 'confirmed' AND b.start_date = ?", [$tomorrow], 'tips:');
    }

    private function candReviewRequest(int $uid, string $key, string $action, ?array $f, int $limit): array
    {
        $tz = $this->guard->ownerTimezone($uid);
        $today = new DateTimeImmutable('@' . $this->guard->now());
        $today = $today->setTimezone($tz);
        $end = $this->hasEndDate() ? 'COALESCE(b.end_date, b.start_date)' : 'b.start_date';
        $reviewUrl = (string) ($this->content($uid, $key)['review_url'] ?? '');
        return $this->bookingEvents($uid, $key, $action, $f, $limit, "b.status IN ('confirmed','completed') AND {$end} BETWEEN ? AND ?", [$today->modify('-3 day')->format('Y-m-d'), $today->modify('-1 day')->format('Y-m-d')], 'review:', ['review_url' => $reviewUrl]);
    }

    private function hasEndDate(): bool
    {
        static $cache = null;
        if ($cache === null) {
            try {
                $cache = !empty($this->db->query("SHOW COLUMNS FROM bookings LIKE 'end_date'"));
            } catch (\Throwable $e) {
                $cache = false;
            }
        }
        return $cache;
    }

    private function candAbandonedBooking(int $uid, string $key, string $action, ?array $f, int $limit): array
    {
        $evs = $this->bookingEvents(
            $uid, $key, $action, $f, $limit,
            "b.status = 'pending' AND b.created_at <= ? AND b.created_at >= ? AND NOT EXISTS (SELECT 1 FROM payment_transactions t WHERE t.booking_id = b.id AND t.status = 'succeeded')",
            [$this->dt(2 * 3600), $this->dt(86400)], 'abandoned:'
        );
        $resume = (string) ($this->content($uid, $key)['resume_url'] ?? '');
        foreach ($evs as &$e) {
            $link = $this->activePayLink((int) $e['booking']['id']);
            $e['vars']['resume_url'] = $link !== '' ? $link : $resume;
        }
        return $evs;
    }

    /** عملاء ليهم حجزين أو أكتر (بالـ id أو بالإيميل) */
    private function vipIdsSql(int $uid, string $since = ''): string
    {
        $sinceSql = $since !== '' ? " AND b.created_at >= '" . $since . "'" : '';
        $having = $since !== '' ? '' : ' HAVING COUNT(*) >= 2';
        $uid = (int) $uid;
        if ($since === '') {
            return "SELECT b.customer_id AS cid FROM bookings b WHERE b.user_id = {$uid} AND b.customer_id IS NOT NULL AND b.status IN ('confirmed','completed') GROUP BY b.customer_id{$having}
                    UNION SELECT c2.id FROM bookings b JOIN crm_contacts c2 ON c2.user_id = b.user_id AND c2.email = b.customer_email WHERE b.user_id = {$uid} AND b.customer_email <> '' AND b.status IN ('confirmed','completed') GROUP BY c2.id{$having}";
        }
        return "SELECT b.customer_id FROM bookings b WHERE b.user_id = {$uid} AND b.customer_id IS NOT NULL AND b.status IN ('confirmed','completed'){$sinceSql}
                UNION SELECT c2.id FROM bookings b JOIN crm_contacts c2 ON c2.user_id = b.user_id AND c2.email = b.customer_email WHERE b.user_id = {$uid} AND b.customer_email <> '' AND b.status IN ('confirmed','completed'){$sinceSql}";
    }

    private function candVipCustomer(int $uid, string $key, string $action, ?array $f, int $limit): array
    {
        $args = [$uid];
        $fc = '';
        if ($f) {
            $fc = ' AND c.id = ?';
            $args[] = (int) $f['contact_id'];
        }
        $extra = '';
        if ($action === 'email') {
            // الشكر بس لمن حجز فعلًا في آخر 7 أيام (عشان أول تفعيل ما يبعتش لكل العملاء القدام مرة واحدة)
            $extra = ' AND c.id IN (' . $this->vipIdsSql($uid, $this->dt(7 * 86400)) . ')';
            $extra .= " AND EXISTS (SELECT 1 FROM email_subscribers s WHERE s.user_id = c.user_id AND s.email = c.email AND s.status = 'subscribed')";
        }
        $rows = $this->db->query(
            "SELECT c.id, c.name, c.email, c.language, c.tags FROM crm_contacts c
              WHERE c.user_id = ? AND c.id IN (" . $this->vipIdsSql($uid) . "){$fc}{$extra}
                AND " . $this->done($uid, $key, "CONCAT('contact:', c.id, ':vip:{$action}')") . "
              ORDER BY c.id DESC LIMIT {$limit}",
            $args
        );
        $out = [];
        foreach ($rows as $r) {
            $tags = json_decode((string) ($r['tags'] ?? ''), true);
            $out[] = $this->contactEvent($uid, $r, 'contact:' . $r['id'] . ':vip', ['has_tag' => is_array($tags) && in_array('VIP', $tags, true)]);
        }
        return $out;
    }

    private function candNegativeReview(int $uid, string $key, string $action, ?array $f, int $limit): array
    {
        if ($f) {
            return [];
        }
        $rows = $this->db->query(
            "SELECT r.id, r.reviewer_name, r.review_text, r.rating FROM reviews r
              WHERE r.user_id = ? AND r.rating > 0 AND r.rating <= 2 AND COALESCE(r.review_date, r.created_at) >= ?
                AND " . $this->done($uid, $key, "CONCAT('review:', r.id, ':{$action}')") . "
              ORDER BY r.id DESC LIMIT {$limit}",
            [$uid, $this->dt(7 * 86400)]
        );
        $out = [];
        foreach ($rows as $r) {
            $out[] = [
                'base' => 'review:' . $r['id'], 'contact_id' => null, 'email' => '', 'name' => (string) ($r['reviewer_name'] ?? ''),
                'lang' => 'ar', 'vars' => ['rating' => rtrim(rtrim((string) $r['rating'], '0'), '.'), 'text' => mb_substr((string) $r['review_text'], 0, 300), 'name' => (string) ($r['reviewer_name'] ?? '')],
            ];
        }
        return $out;
    }

    private function candWinback90d(int $uid, string $key, string $action, ?array $f, int $limit): array
    {
        $t = $this->dt(90 * 86400);
        $half = date('Y', $this->guard->now()) . '-H' . ((int) date('n', $this->guard->now()) <= 6 ? 1 : 2);
        $args = [$uid, $t, $t, $uid, $t];
        $fc = '';
        if ($f) {
            $fc = ' AND c.id = ?';
            $args[] = (int) $f['contact_id'];
        }
        $recentBookings = $this->vipIdsSql($uid, $t);
        $rows = $this->db->query(
            "SELECT c.id, c.name, c.email, c.language FROM crm_contacts c
              WHERE c.user_id = ? AND c.status = 'active' AND c.email IS NOT NULL AND c.email <> '' AND c.created_at <= ? AND c.updated_at <= ?
                AND EXISTS (SELECT 1 FROM email_subscribers s WHERE s.user_id = c.user_id AND s.email = c.email AND s.status = 'subscribed')
                AND c.id NOT IN ({$recentBookings})
                AND NOT EXISTS (SELECT 1 FROM crm_activities a WHERE a.user_id = ? AND a.related_type IN ('contact','crm_contacts') AND a.related_id = c.id AND a.created_at >= ?){$fc}
                AND " . $this->done($uid, $key, "CONCAT('contact:', c.id, ':winback:{$half}:{$action}')") . "
              ORDER BY c.id ASC LIMIT {$limit}",
            $args
        );
        $out = [];
        foreach ($rows as $r) {
            $out[] = $this->contactEvent($uid, $r, 'contact:' . $r['id'] . ':winback:' . $half);
        }
        return $out;
    }
}
