<?php
/** Offline behavioral regression test: php tests/outreach_sales_regression_test.php
 * SQLite fixtures exercise SQL results; production MySQL concurrency is a separate deployment check.
 */
class SystemSettingsService {
    public array $values = [];
    public function get(string $key, $default = '') { return $this->values[$key] ?? $default; }
}
class Logger {
    public static array $warnings = [];
    public static function warning($message, $context = []) { self::$warnings[] = $message; }
}
class OutreachFixturePdo extends PDO {
    public function prepare(string $query, array $options = []): PDOStatement|false {
        $query = str_replace('NOW()-INTERVAL 15 MINUTE', "datetime('now','-15 minutes')", $query);
        return parent::prepare($query, $options);
    }
}
require_once __DIR__ . '/../app/Services/PlatformGrowth/OutreachAudit.php';
require_once __DIR__ . '/../app/Services/PlatformGrowth/OutreachNeeds.php';
require_once __DIR__ . '/../app/Services/PlatformGrowth/PlatformOutreachService.php';
$checks = 0;
function check(bool $ok, string $message): void {
    global $checks;
    if (!$ok) throw new RuntimeException($message);
    $checks++;
}
$pdo = new OutreachFixturePdo('sqlite::memory:');
$pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$pdo->sqliteCreateFunction('NOW', fn () => date('Y-m-d H:i:s'));
$pdo->sqliteCreateFunction('SUBSTRING_INDEX', static function ($str, $delimiter, $count) {
    $parts = explode($delimiter, (string) $str);
    return implode($delimiter, $count > 0 ? array_slice($parts, 0, $count) : array_slice($parts, $count));
}, 3);
$pdo->exec("CREATE TABLE platform_leads (
    id INTEGER PRIMARY KEY, company TEXT, email TEXT, website TEXT, domain TEXT, city TEXT, category TEXT,
    country TEXT, language TEXT, reviews INTEGER, rating REAL, status TEXT DEFAULT 'new', step INTEGER DEFAULT 0,
    token TEXT, track TEXT, track2 TEXT, signup_user_id INTEGER, data_json TEXT, needs_json TEXT, score INTEGER, priority INTEGER, desk_weak INTEGER,
    scanned_at TEXT, created_at TEXT, desk_action TEXT, desk_user_id INTEGER, desk_by TEXT, desk_note TEXT, desk_at TEXT,
    desk_reason TEXT, desk_followup_at TEXT, desk_claim_user INTEGER, desk_claim_at TEXT, desk_claim_variant TEXT,
    desk_variant TEXT, desk_first_sent_at TEXT, desk_msg_ai TEXT, desk_msg_ai_at TEXT, desk_msg_key TEXT,
    report_viewed_at TEXT, next_send_at TEXT, notes TEXT
);
CREATE TABLE platform_desk_actions (id INTEGER PRIMARY KEY,lead_id INTEGER,user_id INTEGER,user_name TEXT,action TEXT,note TEXT,reason TEXT,created_at TEXT DEFAULT CURRENT_TIMESTAMP);
CREATE TABLE platform_lead_messages (lead_id INTEGER,status TEXT,sent_at TEXT);
CREATE TABLE users (id INTEGER PRIMARY KEY,email TEXT,role TEXT);
CREATE TABLE websites (user_id INTEGER,main_url TEXT);
CREATE TABLE subscriptions (user_id INTEGER,price REAL,plan_name TEXT,plan_type TEXT);
CREATE TABLE invoices (user_id INTEGER,plan_name TEXT,plan_type TEXT,status TEXT,amount REAL,paid_at TEXT);");
$settings = new SystemSettingsService();
$svc = (new ReflectionClass(PlatformOutreachService::class))->newInstanceWithoutConstructor();
foreach (['pdo' => $pdo, 'settings' => $settings, 'fetch' => static fn () => null] as $key => $value) {
    (new ReflectionProperty($svc, $key))->setValue($svc, $value);
}
$pdo->exec("INSERT INTO platform_leads(id,company,email,domain,language,token,created_at,country,city,category,reviews,rating)
    VALUES(1,'Nile Tours','info@nile.test','nile.test','en','test-token','2026-01-01','EG','','Tours',100,4.8)");
$lead = $pdo->query('SELECT * FROM platform_leads WHERE id=1')->fetch(PDO::FETCH_ASSOC);
$set = PlatformOutreachService::defaults();
$lead['data_json'] = json_encode(['audit' => ['gaps' => [['id' => 'no_booking', 'sev' => 8], ['id' => 'no_chat', 'sev' => 7]]]]);
$message = PlatformOutreachService::firstMessage($lead, $set);
check(str_contains($message, 'booking and payment'), 'First message must use strongest observation');
check(!str_contains($message, 'WhatsApp link'), 'First message must not list multiple problems');
check(!str_contains($message, 'http'), 'First cold message has no sales link');
check(substr_count($message, '?') === 1, 'First message has one question');
$unknown = $lead; $unknown['data_json'] = '{}';
check(str_contains(PlatformOutreachService::firstMessage($unknown,$set), 'Which matters most'), 'Unknown facts ask a discovery question');
foreach (['ar','en','tr'] as $lang) {
    $localized = $lead; $localized['language'] = $lang;
    check(PlatformOutreachService::firstMessage($localized,$set) !== '', 'Supported language has a message');
}
$lead['desk_msg_ai'] = 'cached';
$lead['desk_msg_key'] = PlatformOutreachService::messageCacheKey($lead,$set);
check(PlatformOutreachService::hasCurrentMessage($lead,$set), 'Matching message cache reused');
$changed = $lead; $changed['language'] = 'ar';
check(!PlatformOutreachService::hasCurrentMessage($changed,$set), 'Language change invalidates cache');
$changed = $lead; $changed['data_json'] = '{}';
check(!PlatformOutreachService::hasCurrentMessage($changed,$set), 'Changed findings invalidate cache');
check(!PlatformOutreachService::hasCurrentMessage($lead, array_replace($set,['msg_style'=>'long'])), 'Style change invalidates cache');
$changed = $lead; unset($changed['desk_msg_key']);
check(!PlatformOutreachService::hasCurrentMessage($changed,$set), 'Legacy cached message is not silently reused');
$won = PlatformOutreachService::winProbability(['status'=>'signed_up']);
check($won['level'] !== 'won' && $won['pct'] !== 95, 'Signup is not a paid sale');
check(PlatformOutreachService::lastStep(['track'=>'seo','track2'=>'chat']) === 3, 'Final follow-up really ends the sequence');
$mail = $svc->compose(array_replace($lead, ['track'=>'seo']),1,$set,static function () { throw new RuntimeException('No AI call expected'); });
check(str_contains($mail['html'],'/p/u/test-token'), 'Unsubscribe preserved');
check(!str_contains($mail['text'], '/register'), 'Cold email does not push registration');
$final = $svc->compose(array_replace($lead, ['track'=>'seo']),3,$set);
check(str_contains($final['text'], 'final follow-up'), 'Final email closes politely');
$opened = $svc->deskAction(1,'opened','',10,'Agent');
check($opened['sent'] === false, 'Opening does not claim delivery');
check($pdo->query('SELECT desk_action FROM platform_leads WHERE id=1')->fetchColumn() === null, 'Opening does not change sales stage');
check((int)$pdo->query("SELECT COUNT(*) FROM platform_desk_actions WHERE action='contacted'")->fetchColumn() === 0, 'No send event until confirmed');
$blocked = false;
try { $svc->deskAction(1,'opened','',20,'Other'); } catch (InvalidArgumentException $e) { $blocked = $e->getCode() === 409; }
check($blocked, 'Active claim excludes another agent');
$svc->deskAction(1,'contacted','Confirmed manually',10,'Agent');
check($pdo->query('SELECT desk_action FROM platform_leads WHERE id=1')->fetchColumn() === 'contacted', 'Confirmation records contact');
check($pdo->query('SELECT desk_first_sent_at FROM platform_leads WHERE id=1')->fetchColumn() !== null, 'Confirmed first contact is recorded');
check($pdo->query('SELECT desk_variant FROM platform_leads WHERE id=1')->fetchColumn() === 'v2-short', 'Actual opened message variant is attributed');
$pdo->exec("INSERT INTO users VALUES(30,'other@nile.test','manager'); INSERT INTO websites VALUES(30,'https://nile.test/tours');
INSERT INTO subscriptions VALUES(30,49,'seo-essential','monthly');
INSERT INTO invoices VALUES(30,'seo-essential','monthly','pending',49,NULL)");
check($svc->confirmedPaidLeadIds() === [], 'Nonzero subscription price is not payment');
$pdo->exec("UPDATE invoices SET status='paid',paid_at='2025-12-01'");
check($svc->confirmedPaidLeadIds() === [], 'Payment before lead acquisition is not a conversion');
$pdo->exec("UPDATE invoices SET paid_at='2026-02-01',plan_name='other'");
check($svc->confirmedPaidLeadIds() === [], 'Unrelated plan payment is not counted');
$pdo->exec("UPDATE invoices SET plan_name='seo-essential',paid_at=CURRENT_TIMESTAMP");
check($svc->confirmedPaidLeadIds() === [1], 'Paid matching invoice maps by company domain');
$experiment = $svc->messageExperiments('EG')[0];
check($experiment['sent'] === 1 && $experiment['paid'] === 1, 'Experiment counts confirmed send and verified payment');
check($experiment['small_sample'] === true, 'Small samples are labelled');
$pdo->exec('DROP TABLE invoices');
check($svc->confirmedPaidLeadIds() === null, 'Unavailable billing data is not reported as zero');
$svc->places = static function () { throw new RuntimeException('Paid Google lookup must not run'); };
$svc->audit($lead + ['website'=>null],[],false);
check($pdo->query('SELECT scanned_at FROM platform_leads WHERE id=1')->fetchColumn() !== null, 'Free audit completes without paid lookup');
check(str_contains(PlatformOutreachService::nextStepMessage(['status'=>'signed_up'],['lang'=>'en']), 'first useful task'), 'Signup receives activation help');
echo "PASS: {$checks} outreach sales regression checks\n";
