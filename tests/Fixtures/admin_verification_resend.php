<?php
// Isolated behavioral test: executes the real controller and verification service without SMTP or a live DB.
declare(strict_types=1);
define('APP_URL', 'https://example.test');
class Controller {
    protected $db;
    public function __construct() { $this->db = Database::getInstance(); }
    protected function success(array $data = [], string $message = 'Success', int $code = 200): array { return compact('data', 'message', 'code') + ['success' => true]; }
    protected function error(string $error, int $code = 400, array $details = []): array { return compact('error', 'code', 'details') + ['success' => false]; }
}
class Database {
    public static $instance;
    public array $tokens = [];
    public string $scenario;
    public array $log;
    public array $user;
    public static function getInstance(): self { return self::$instance; }
    public function query(string $sql, array $params = []): array {
        if (strpos($sql, 'FROM mail_log') !== false) return $this->scenario === 'missing_log' ? [] : [$this->log];
        if (strpos($sql, 'SHOW TABLES') !== false) return [['table' => 'email_verification_tokens']];
        if (strpos($sql, 'FROM users WHERE email = ?') !== false) return $this->scenario === 'missing_account' || $params[0] !== $this->user['email'] ? [] : [['id' => $this->user['id']]];
        if (strpos($sql, 'FROM users WHERE id = ?') !== false) {
            if ($params[0] !== $this->user['id']) throw new RuntimeException('Wrong account selected');
            return [$this->user];
        }
        if (strpos($sql, 'SELECT COUNT(*) AS c') !== false) return [['c' => $this->scenario === 'throttled' ? 5 : count($this->tokens)]];
        if (strpos($sql, 'INSERT INTO email_verification_tokens') !== false) {
            if ($params[0] !== 42 || strlen($params[1]) !== 64 || strpos($sql, 'INTERVAL 24 HOUR') === false) throw new RuntimeException('Invalid token creation');
            $this->tokens[] = $params[1];
            return [];
        }
        throw new RuntimeException('Unexpected query: ' . $sql);
    }
}
class MailLog { public const BODY_DAYS = 30; }
class Logger { public static function warning(...$args): void {} public static function error(...$args): void {} }
class Mailer {
    public static array $sent = [];
    public static array $response = ['success' => true];
    public static bool $configured = true;
    private string $context = '';
    private ?int $userId = null;
    public function isConfigured(): bool { return self::$configured; }
    public function context(string $context, ?int $userId = null): self { $this->context = $context; $this->userId = $userId; return $this; }
    public function resentFrom(int $id): self { return $this; }
    public function send(string $to, string $name, string $subject, string $body): array {
        self::$sent[] = ['to' => $to, 'body' => $body, 'context' => $this->context, 'user_id' => $this->userId];
        return self::$response;
    }
}
$root = dirname(__DIR__, 2);
require $root . '/app/Services/Auth/EmailVerification.php';
require $root . '/app/Controllers/AdminInsightsController.php';
$case = $argv[1] ?? 'fresh';
$db = new Database();
Database::$instance = $db;
$db->scenario = $case;
$db->user = ['id' => 42, 'email' => 'customer@example.test', 'first_name' => 'Customer', 'company_name' => 'Tours', 'language' => 'en', 'email_verified_at' => null];
$db->log = ['id' => 9, 'context' => 'email_verification', 'to_email' => 'customer@example.test', 'to_name' => 'Old name', 'subject' => 'Old subject', 'body_html' => '<a href="https://example.test/verify-email/expired-old-token">old</a>', 'user_id' => 999, 'created_at' => '2020-01-01 00:00:00'];
if ($case === 'verified') $db->user['email_verified_at'] = '2026-01-01 00:00:00';
if ($case === 'redacted_body') $db->log['body_html'] = null;
if ($case === 'deferred') Mailer::$response = ['success' => true, 'deferred' => true];
if ($case === 'provider_failure') Mailer::$response = ['success' => false, 'error' => '550 rejected'];
if ($case === 'unconfigured') Mailer::$configured = false;
if ($case === 'ordinary') { $db->log['context'] = 'welcome'; $db->log['body_html'] = '<p>welcome</p>'; }
if ($case === 'expired_reset') $db->log['context'] = 'password_reset';
$controller = new AdminInsightsController();
$r = $controller->resendEmail(['id' => 9]);
$check = static function (bool $ok, string $why): void { if (!$ok) throw new RuntimeException($why); };
if (in_array($case, ['fresh', 'redacted_body', 'deferred', 'twice'], true)) {
    $check($r['success'] === true, 'Resend should succeed');
    $check(count($db->tokens) === 1 && count(Mailer::$sent) === 1, 'Exactly one new token and message');
    $mail = Mailer::$sent[0];
    $check($mail['to'] === 'customer@example.test' && $mail['user_id'] === 42, 'Bind to current recipient, not stale log user ID');
    $check(strpos($mail['body'], 'expired-old-token') === false, 'Must never replay old verification token');
    preg_match('~/verify-email/([a-f0-9]{64})~', $mail['body'], $match);
    $check(isset($match[1]) && hash('sha256', $match[1]) === $db->tokens[0], 'Fresh mailed token matches stored hash');
    $check($db->user['email_verified_at'] === null, 'Sending must not verify the customer');
    $check(($r['data']['deferred'] ?? null) === ($case === 'deferred'), 'Expose deferred without claiming sent');
    if ($case === 'twice') {
        $controller->resendEmail(['id' => 9]);
        $check(count($db->tokens) === 2 && $db->tokens[0] !== $db->tokens[1], 'Every resend generates a distinct token');
    }
} elseif ($case === 'ordinary') {
    $check($r['success'] && count(Mailer::$sent) === 1 && Mailer::$sent[0]['body'] === '<p>welcome</p>' && !$db->tokens, 'Ordinary resend preserved');
} elseif ($case === 'verified') {
    $check($r['success'] && ($r['data']['already_verified'] ?? false) && !Mailer::$sent && !$db->tokens, 'Verified account is not emailed');
} else {
    $expected = ['missing_log' => 404, 'missing_account' => 404, 'throttled' => 429, 'provider_failure' => 503, 'unconfigured' => 503, 'expired_reset' => 422];
    $check(!$r['success'] && $r['code'] === $expected[$case], 'Expected safe failure');
    if (in_array($case, ['missing_log', 'missing_account', 'throttled', 'unconfigured', 'expired_reset'], true)) $check(!Mailer::$sent, 'No mail may be sent');
}
echo json_encode(['case' => $case, 'passed' => true], JSON_THROW_ON_ERROR), PHP_EOL;
