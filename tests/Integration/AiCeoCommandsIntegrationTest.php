<?php

/**
 * AI CEO أوامر الشات: التغيير بيتقترح الأول ومابيتنفّذش غير بعد تنفيذ صريح، ومرة واحدة، وبيتسجل، وحسابات الأدمن محمية.
 */

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../../app/Services/AiCeo/AiCeoStore.php';
require_once __DIR__ . '/../../app/Services/AiCeo/AiCeoCommands.php';

final class AiCeoCommandsIntegrationTest extends TestCase
{
    private ?Database $db = null;
    private int $uid = 0;
    private int $adminId = 0;
    private string $email = '';

    protected function setUp(): void
    {
        try {
            $app = dirname(__DIR__, 2) . '/app';
            if (!defined('APP_ENV')) foreach (['app.php', 'database.php', 'encryption.php'] as $cfg) if (file_exists($app . '/Config/' . $cfg)) require_once $app . '/Config/' . $cfg;
            if (!class_exists('Database')) require_once $app . '/Core/Database.php';
            $this->db = Database::getInstance();
            BrainSchema::ensure($this->db);
            if (!BrainSchema::ensureAiCeoCommands($this->db)) $this->markTestSkipped('جدول الأوامر مش متاح');
        } catch (Throwable $e) {
            $this->markTestSkipped('DB غير متاحة: ' . $e->getMessage());
        }
        // قاعدة الاختبار ممكن تكون عندها enum قديم لـ users.status؛ الإنتاج بيستخدم 'suspended'. بنعدّل قاعدة الاختبار بس.
        $dbName = (string) ($this->db->query('SELECT DATABASE() AS d')[0]['d'] ?? '');
        $type = (string) ($this->db->query("SHOW COLUMNS FROM users LIKE 'status'")[0]['Type'] ?? '');
        if (!str_contains($type, 'suspended')) {
            if (!str_contains($dbName, 'test')) $this->markTestSkipped('users.status مش فيه suspended');
            $this->db->getConnection()->exec("ALTER TABLE users MODIFY status ENUM('active','inactive','banned','suspended','cancelled','pending') NOT NULL DEFAULT 'active'");
        }
        $this->clean();
        $this->email = 'cmdtest' . mt_rand(1000, 99999) . '@example.test';
        $this->db->query("INSERT INTO users (email, password_hash, company_name, role, status, created_at) VALUES (?, 'x', 'Cmd Test Co', 'client', 'active', NOW())", [$this->email]);
        $this->uid = (int) $this->db->query('SELECT id FROM users WHERE email = ?', [$this->email])[0]['id'];
        $adm = 'cmdadmin' . mt_rand(1000, 99999) . '@example.test';
        $this->db->query("INSERT INTO users (email, password_hash, company_name, role, status, created_at) VALUES (?, 'x', 'Cmd Admin', 'admin', 'active', NOW())", [$adm]);
        $this->adminId = (int) $this->db->query('SELECT id FROM users WHERE email = ?', [$adm])[0]['id'];
    }

    protected function tearDown(): void
    {
        if (!$this->db) return;
        $this->db->query('DELETE FROM users WHERE id IN (?, ?)', [$this->uid, $this->adminId]);
        $this->clean();
    }

    private function clean(): void
    {
        foreach (['aiceo_commands', 'aiceo_activity', 'aiceo_dev_backlog'] as $t) { try { $this->db->query("DELETE FROM {$t}"); } catch (Throwable $e) { /* الجدول ممكن مايكونش موجود */ } }
    }

    private function userStatus(): string
    {
        return (string) $this->db->query('SELECT status FROM users WHERE id = ?', [$this->uid])[0]['status'];
    }

    public function testSuspendIsProposedFirstThenExecutedOnceAndLogged(): void
    {
        $c = new AiCeoCommands($this->db);
        $store = new AiCeoStore($this->db);
        $p = $c->propose('suspend_user', ['customer' => $this->email], 1);
        $this->assertSame('pending', $p['status']);
        $this->assertStringContainsString('Cmd Test Co', $p['summary']);
        $this->assertSame('active', $this->userStatus(), 'الاقتراح مايغيّرش حاجة');
        $r = $c->execute($p['id'], 1, $store);
        $this->assertSame('executed', $r['status'], json_encode($r['result']));
        $this->assertSame('suspended', $this->userStatus());
        // مرة واحدة بس
        $this->expectException(InvalidArgumentException::class);
        try { $c->execute($p['id'], 1, $store); } finally {
            $this->assertNotEmpty($this->db->query("SELECT 1 FROM aiceo_activity WHERE action = 'command_executed'"));
        }
    }

    public function testCancelledCommandCannotRun(): void
    {
        $c = new AiCeoCommands($this->db);
        $p = $c->propose('suspend_user', ['customer' => (string) $this->uid], 1);
        $this->assertTrue($c->cancel($p['id'], 1));
        $this->expectException(InvalidArgumentException::class);
        try { $c->execute($p['id'], 1); } finally { $this->assertSame('active', $this->userStatus()); }
    }

    public function testAdminAccountsAreNotReachable(): void
    {
        $c = new AiCeoCommands($this->db);
        $this->expectException(InvalidArgumentException::class);
        $c->propose('suspend_user', ['customer' => (string) $this->adminId], 1);
    }

    public function testAmbiguousOrUnknownCustomerIsRefused(): void
    {
        $c = new AiCeoCommands($this->db);
        $this->db->query("INSERT INTO users (email, password_hash, company_name, role, status, created_at) VALUES (?, 'x', 'Cmd Test Co', 'client', 'active', NOW())", ['cmdtest2' . mt_rand(1000, 99999) . '@example.test']);
        try {
            $c->resolveCustomer('Cmd Test Co');
            $this->fail('كان لازم يرفض الاسم المتكرر');
        } catch (InvalidArgumentException $e) {
            $this->assertStringContainsString('أكتر من عميل', $e->getMessage());
        } finally {
            $this->db->query("DELETE FROM users WHERE email LIKE 'cmdtest2%@example.test'");
        }
        $this->expectException(InvalidArgumentException::class);
        $c->resolveCustomer('no-such-customer-zzz');
    }

    public function testChatPlanRunsReadsNowAndOnlyProposesWrites(): void
    {
        $ai = fn () => json_encode(['reply' => 'تمام', 'actions' => [
            ['name' => 'diagnose_complaint', 'params' => ['customer' => $this->email, 'complaint' => 'مش شغال']],
            ['name' => 'suspend_user', 'params' => ['customer' => $this->email]],
        ]]);
        $r = (new AiCeoCommands($this->db, $ai))->handle('العميل ده بيشتكي', [], 1);
        $this->assertSame('diagnose_complaint', $r['results'][0]['action']);
        $this->assertNotEmpty($r['results'][0]['lines']);
        $this->assertGreaterThanOrEqual(1, count($r['proposals']));
        $this->assertSame('active', $this->userStatus(), 'الشات مايغيّرش حاجة من غير تنفيذ');
    }

    public function testBacklogRequestForPlatformChange(): void
    {
        $c = new AiCeoCommands($this->db);
        $p = $c->propose('add_backlog', ['service' => 'Billing page', 'problem' => 'Add a coupon field'], 1);
        $r = $c->execute($p['id'], 1);
        $this->assertSame('executed', $r['status']);
        $this->assertNotEmpty($this->db->query("SELECT 1 FROM aiceo_dev_backlog WHERE problem = 'Add a coupon field'"));
    }

    public function testListCustomersRunsAgainstTheDatabase(): void
    {
        $ai = fn () => json_encode(['reply' => '', 'actions' => [['name' => 'list_customers', 'params' => ['segment' => 'past_due']]]]);
        $r = (new AiCeoCommands($this->db, $ai))->handle('مين متأخر في الدفع؟', [], 1);
        $this->assertSame('list_customers', $r['results'][0]['action']);
        $this->assertNotEmpty($r['results'][0]['lines']);
        $this->assertSame([], $r['errors']);
    }
}
