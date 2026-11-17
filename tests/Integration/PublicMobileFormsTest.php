<?php

use PHPUnit\Framework\TestCase;

/**
 * الصفحات العامة على الموبايل: viewport، autocomplete/inputmode في حقول الدخول والتسجيل،
 * زر إظهار كلمة المرور، وعدم وجود عرض ثابت بالبكسل أكبر من الشاشة في الـ inline styles.
 */
final class PublicMobileFormsTest extends TestCase
{
    protected function setUp(): void
    {
        try {
            $app = dirname(__DIR__, 2) . '/app';
            if (!defined('APP_ENV')) foreach (['app.php', 'database.php', 'encryption.php'] as $cfg) if (file_exists($app . '/Config/' . $cfg)) require_once $app . '/Config/' . $cfg;
            if (!class_exists('Database')) require_once $app . '/Core/Database.php';
            Database::getInstance();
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
    }

    private function auth(string $method, array $args = []): string
    {
        $c = (new ReflectionClass(AuthController::class))->newInstanceWithoutConstructor();
        $m = new ReflectionMethod(AuthController::class, $method);
        $m->setAccessible(true);
        return (string) $m->invokeArgs($c, $args);
    }

    /** @return array<string,string> */
    private function pages(): array
    {
        $reset = $this->auth('renderResetPasswordPage', ['tok', true]);
        return [
            'login' => $this->auth('renderAuthPage', ['login']),
            'register' => $this->auth('renderAuthPage', ['register']),
            'forgot' => $this->auth('renderForgotPasswordPage'),
            'reset' => $reset,
        ];
    }

    private function input(string $html, string $id): string
    {
        $this->assertSame(1, preg_match('/<input[^>]*\bid="' . preg_quote($id, '/') . '"[^>]*>/i', $html, $m), "الحقل #$id مش موجود");
        return $m[0];
    }

    public function testEveryPublicPageHasViewportMeta(): void
    {
        foreach ($this->pages() as $name => $html) {
            $this->assertMatchesRegularExpression('/<meta name="viewport" content="width=device-width/i', $html, $name);
        }
        $root = dirname(__DIR__, 2);
        foreach (['app/Controllers/MagicLinkController.php', 'app/Controllers/ActivationController.php', 'app/Services/Marketing/PublicLayout.php'] as $f) {
            $this->assertStringContainsString('name="viewport" content="width=device-width', (string) file_get_contents($root . '/' . $f), $f);
        }
    }

    public function testLoginFieldsHaveAutocompleteAndInputmode(): void
    {
        $html = $this->auth('renderAuthPage', ['login']);
        $email = $this->input($html, 'email');
        $this->assertStringContainsString('autocomplete="username"', $email);
        $this->assertStringContainsString('inputmode="email"', $email);
        $this->assertStringContainsString('autocomplete="current-password"', $this->input($html, 'password'));
    }

    public function testRegisterFieldsHaveAutocompleteAndInputmode(): void
    {
        $html = $this->auth('renderAuthPage', ['register']);
        $email = $this->input($html, 'email');
        $this->assertStringContainsString('autocomplete="email"', $email);
        $this->assertStringContainsString('inputmode="email"', $email);
        $this->assertStringContainsString('autocomplete="new-password"', $this->input($html, 'password'));
        $phone = $this->input($html, 'phone');
        $this->assertStringContainsString('autocomplete="tel"', $phone);
        $this->assertStringContainsString('inputmode="tel"', $phone);
        $this->assertStringContainsString('autocomplete="organization"', $this->input($html, 'company_name'));
    }

    public function testForgotAndResetFields(): void
    {
        $forgot = $this->input($this->auth('renderForgotPasswordPage'), 'email');
        $this->assertStringContainsString('autocomplete="email"', $forgot);
        $this->assertStringContainsString('inputmode="email"', $forgot);
        $reset = $this->auth('renderResetPasswordPage', ['tok', true]);
        $this->assertStringContainsString('autocomplete="new-password"', $this->input($reset, 'password'));
        $this->assertStringContainsString('autocomplete="new-password"', $this->input($reset, 'password_confirm'));
    }

    public function testMagicLinkEmailFieldIsMobileFriendly(): void
    {
        $src = (string) file_get_contents(dirname(__DIR__, 2) . '/app/Controllers/MagicLinkController.php');
        $this->assertStringContainsString('autocomplete="email" inputmode="email"', $src);
        $this->assertStringContainsString('font-size:16px', $src, 'خط 16px يمنع تكبير iOS');
    }

    public function testPasswordPagesLoadTheShowHideToggle(): void
    {
        foreach (['login', 'register', 'reset'] as $name) {
            $this->assertStringContainsString('auth-pw-toggle.js', $this->pages()[$name], $name);
        }
        $this->assertFileExists(dirname(__DIR__, 2) . '/public_html/assets/js/auth-pw-toggle.js');
    }

    public function testNoFixedPixelWidthWiderThanAPhoneInInlineStyles(): void
    {
        $root = dirname(__DIR__, 2);
        $sources = $this->pages();
        foreach (['app/Controllers/MagicLinkController.php', 'app/Controllers/ActivationController.php', 'app/Services/Marketing/PublicLayout.php'] as $f) {
            $sources[$f] = (string) file_get_contents($root . '/' . $f);
        }
        $this->addToAssertionCount(1);
        foreach ($sources as $name => $html) {
            preg_match_all('/style=["\'][^"\']*?(?<![-a-z])(?:width|min-width)\s*:\s*(\d{3,4})px/i', $html, $m);
            foreach ($m[1] as $px) {
                $this->assertLessThanOrEqual(375, (int) $px, "$name: عرض ثابت {$px}px داخل style");
            }
        }
    }

    public function testMobileCssGuardsExist(): void
    {
        $root = dirname(__DIR__, 2) . '/public_html/assets/css/';
        $site = (string) file_get_contents($root . 'site.css');
        $this->assertStringContainsString('(min-width:761px) and (max-width:960px)', $site, 'قائمة الموبايل على التابلت');
        $this->assertStringContainsString('font-size:16px', $site);
        $this->assertStringContainsString('.pw-toggle', (string) file_get_contents($root . 'style.css'));
    }
}
