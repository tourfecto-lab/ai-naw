<?php

use PHPUnit\Framework\TestCase;

/**
 * رحلة العميل الجديد: ?plan= في /register، تحقق بخطوتين من فورم الدخول، وقفل الدخول بعد إعادة تعيين كلمة المرور.
 */
final class SignupJourneyTest extends TestCase
{
    private ?Database $db = null;

    protected function setUp(): void
    {
        try {
            $app = dirname(__DIR__, 2) . '/app';
            if (!defined('APP_ENV')) foreach (['app.php', 'database.php', 'encryption.php'] as $cfg) if (file_exists($app . '/Config/' . $cfg)) require_once $app . '/Config/' . $cfg;
            if (!class_exists('Database')) require_once $app . '/Core/Database.php';
            $this->db = Database::getInstance();
        } catch (Throwable $e) {
            $this->markTestSkipped('DB غير متاحة: ' . $e->getMessage());
        }
        if (!class_exists('AuthController', false)) require_once dirname(__DIR__, 2) . '/app/Controllers/AuthController.php';
        $_GET = [];
        $_SESSION = [];
    }

    protected function tearDown(): void
    {
        $_GET = [];
        $_SESSION = [];
        if ($this->db) {
            $this->db->query("DELETE FROM login_history WHERE email_attempted = 'journey-lock@phpunit.test'");
            $this->db->query("DELETE FROM users WHERE email = 'journey-lock@phpunit.test'");
        }
    }

    private function controller(): AuthController
    {
        return (new ReflectionClass(AuthController::class))->newInstanceWithoutConstructor();
    }

    private function call(string $method, array $args = [])
    {
        $m = new ReflectionMethod(AuthController::class, $method);
        $m->setAccessible(true);
        return $m->invokeArgs($this->controller(), $args);
    }

    private function anyPlanKey(): ?string
    {
        $plans = class_exists('SubscriptionPlan') ? SubscriptionPlan::allAsLegacyArray() : [];
        return $plans ? (string) array_key_first($plans) : null;
    }

    public function testRegisterAcceptsOnlyRealPlanKeys(): void
    {
        $key = $this->anyPlanKey();
        if ($key === null) $this->markTestSkipped('مفيش باقات في الداتابيز');

        $_GET['plan'] = $key;
        $sel = $this->call('selectedPlanFromRequest');
        $this->assertSame($key, $sel[0]);

        foreach (['no-such-plan-xyz', '<script>alert(1)</script>', "../../etc", str_repeat('a', 80), ''] as $bad) {
            $_GET['plan'] = $bad;
            $this->assertNull($this->call('selectedPlanFromRequest'), 'مفتاح باقة مرفوض: ' . $bad);
        }
        unset($_GET['plan']);
        $this->assertNull($this->call('selectedPlanFromRequest'));
    }

    public function testRegisterPageHonoursPlanAndKeepsItInSession(): void
    {
        $key = $this->anyPlanKey();
        if ($key === null) $this->markTestSkipped('مفيش باقات في الداتابيز');
        $_GET['plan'] = $key;
        $html = $this->call('renderAuthPage', ['register']);
        $this->assertStringContainsString('/onboarding?plan=' . rawurlencode($key), $html);
        $this->assertSame($key, $_SESSION['signup_plan'] ?? null);

        // مفتاح مجهول: التسجيل يشتغل عادي من غير أي أثر
        $_GET['plan'] = 'bogus-plan';
        $_SESSION = [];
        $html = $this->call('renderAuthPage', ['register']);
        $this->assertStringNotContainsString('bogus-plan', $html);
        $this->assertArrayNotHasKey('signup_plan', $_SESSION);
    }

    public function testLoginFormSendsTwoFactorUsersToTheCodePage(): void
    {
        $html = $this->call('renderAuthPage', ['login']);
        $this->assertStringContainsString('two_factor_required', $html);
        $this->assertStringContainsString('/login/2fa', $html);
    }

    public function testAuthScriptHasNoHardcodedArabicErrorsOutsideI18n(): void
    {
        $html = $this->call('renderAuthPage', ['login']);
        $this->assertStringContainsString('AUTH_I18N.network', $html);
        $this->assertStringNotContainsString("alertBox.textContent = 'تعذر الاتصال", $html);
    }

    public function testLockoutIsClearedByCompletedPasswordReset(): void
    {
        $email = 'journey-lock@phpunit.test';
        $this->db->query("INSERT INTO users (email, password_hash, role, status, company_name) VALUES (?, 'x', 'manager', 'active', 'Lock Co')", [$email]);
        $uid = (int) $this->db->query('SELECT id FROM users WHERE email = ?', [$email])[0]['id'];
        for ($i = 0; $i < 5; $i++) {
            $this->db->query("INSERT INTO login_history (user_id, email_attempted, status, created_at) VALUES (?, ?, 'failed', NOW() - INTERVAL 5 MINUTE)", [$uid, $email]);
        }
        $locked = $this->call('checkLoginRateLimit', [$email]);
        $this->assertIsArray($locked, '5 محاولات فاشلة لازم تقفل');

        $this->db->query("INSERT INTO password_reset_tokens (user_id, token_hash, expires_at, used_at) VALUES (?, ?, NOW() + INTERVAL 1 HOUR, NOW() - INTERVAL 1 MINUTE)", [$uid, hash('sha256', 'journey')]);
        $this->assertNull($this->call('checkLoginRateLimit', [$email]), 'بعد إعادة تعيين الباسورد مايفضلش مقفول');
        $this->db->query('DELETE FROM password_reset_tokens WHERE user_id = ?', [$uid]);
    }
}
