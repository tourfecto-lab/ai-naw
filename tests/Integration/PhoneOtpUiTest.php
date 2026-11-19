<?php

use PHPUnit\Framework\TestCase;

/** Phone OTP UI markup: empty when off/unavailable, card/badge/prompt when active; i18n + JS wiring. */
class PhoneOtpUiTest extends TestCase
{
    private SystemSettingsService $settings;

    protected function setUp(): void
    {
        $this->settings = new SystemSettingsService();
        $this->wipe();
        OtpPolicy::resetCache();
        if (!OtpPolicy::available()) {
            $this->markTestSkipped('phone_otp migration not applied in the test DB');
        }
    }

    protected function tearDown(): void
    {
        $this->wipe();
        OtpPolicy::resetCache();
    }

    private function wipe(): void
    {
        $pdo = Database::getInstance()->getConnection();
        try {
            $pdo->exec('DELETE FROM phone_verifications WHERE user_id = 987654');
        } catch (Throwable $e) {
        }
        $pdo->exec("DELETE FROM system_settings WHERE setting_key LIKE 'otp\_%'");
    }

    private function user(string $phone = '01012345678'): array
    {
        return ['id' => 987654, 'phone' => $phone];
    }

    private function forceAvailable(?bool $v): void
    {
        $ref = new ReflectionProperty(OtpPolicy::class, 'available');
        $ref->setAccessible(true);
        $ref->setValue(null, $v);
    }

    public function testEverythingIsEmptyWhenDisabled(): void
    {
        $this->assertFalse(OtpPolicy::active());
        $this->assertSame('', OtpUi::card($this->user(), 'tok'));
        $this->assertSame('', OtpUi::badge($this->user(), '01012345678'));
        $this->assertSame('', OtpUi::signupPrompt($this->user()));
    }

    public function testEverythingIsEmptyWhenTablesMissing(): void
    {
        $this->settings->set('otp_enabled', '1');
        $this->forceAvailable(false);
        $this->assertSame('', OtpUi::card($this->user(), 'tok'));
        $this->assertSame('', OtpUi::badge($this->user(), '01012345678'));
        $this->assertSame('', OtpUi::signupPrompt($this->user()));
    }

    public function testUnverifiedCardBadgeAndPromptWhenActive(): void
    {
        $this->settings->set('otp_enabled', '1');
        OtpPolicy::resetCache();
        $card = OtpUi::card($this->user(), 'tok"<x>');
        $this->assertStringContainsString('id="tfOtpCard"', $card);
        $this->assertStringContainsString('id="tfOtpSend"', $card);
        $this->assertStringContainsString('/assets/js/phone-otp.js', $card);
        $this->assertStringNotContainsString('tok"<x>', $card, 'csrf must be escaped');
        $this->assertStringContainsString('data-csrf="tok&quot;&lt;x&gt;"', $card);
        $this->assertStringContainsString('data-otp-badge="unverified"', OtpUi::badge($this->user(), '01012345678'));
        $this->assertSame('', OtpUi::badge($this->user(''), ''));
        $this->assertStringContainsString('id="tfOtpPrompt"', OtpUi::signupPrompt($this->user()));
        $this->assertSame('', OtpUi::signupPrompt($this->user('')), 'no prompt without a phone');
        $noPhone = OtpUi::card($this->user(''), 'tok');
        $this->assertStringNotContainsString('tfOtpSend', $noPhone);
    }

    public function testVerifiedShowsBadgeAndNoPrompt(): void
    {
        $this->settings->set('otp_enabled', '1');
        OtpPolicy::resetCache();
        Database::getInstance()->getConnection()->prepare('INSERT INTO phone_verifications (user_id, phone, verified_at) VALUES (?, ?, NOW())')->execute([987654, '+201012345678']);
        $this->assertStringContainsString('data-otp-badge="verified"', OtpUi::badge($this->user(), '01012345678'));
        $card = OtpUi::card($this->user(), 'tok');
        $this->assertStringNotContainsString('tfOtpSend', $card);
        $this->assertSame('', OtpUi::signupPrompt($this->user()));
        // تغيير الرقم بيلغي التوثيق
        $this->assertStringContainsString('data-otp-badge="unverified"', OtpUi::badge($this->user('01112345678'), '01112345678'));
    }

    public function testEnglishDictionaryCoversUiStrings(): void
    {
        $dict = require dirname(__DIR__, 2) . '/app/Lang/auto_en_new_screens.php';
        $js = (string) file_get_contents(dirname(__DIR__, 2) . '/public_html/assets/i18n/en-dict-extra.js');
        $src = (string) file_get_contents(dirname(__DIR__, 2) . '/app/Services/Otp/OtpUi.php');
        foreach (['ابعت الكود', 'ابعت الكود تاني', 'جاري التحقق', 'تم توثيق رقمك', 'غير موثّق', 'رقم موثّق', 'توثيق رقم الموبايل', 'وثّق دلوقتي', 'لاحقًا'] as $k) {
            $this->assertArrayHasKey($k, $dict, $k);
            $this->assertStringContainsString(json_encode($k, JSON_UNESCAPED_UNICODE), $js, $k);
        }
        $this->assertStringContainsString("'ابعت الكود'", $src);
    }

    public function testJsUsesCsrfHeaderAndOtpEndpoints(): void
    {
        $js = (string) file_get_contents(dirname(__DIR__, 2) . '/public_html/assets/js/phone-otp.js');
        $this->assertStringContainsString("'X-CSRF-Token'", $js);
        $this->assertStringContainsString('/api/otp/send', $js);
        $this->assertStringContainsString('/api/otp/verify', $js);
        $this->assertStringContainsString('setInterval', $js);
    }
}
