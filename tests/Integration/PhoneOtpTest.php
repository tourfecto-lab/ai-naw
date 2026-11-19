<?php

use PHPUnit\Framework\TestCase;

/** Phone OTP: disabled by default, hashed codes, expiry, attempt lock, cooldown, hourly limits, cost guard, E.164, provider adapters. */
class PhoneOtpTest extends TestCase
{
    private const T0 = '2031-05-01 10:00:00';
    private const PHONE = '01012345678';
    private const E164 = '+201012345678';

    private SystemSettingsService $settings;
    private PhoneOtpFakeProvider $fake;

    protected function setUp(): void
    {
        $this->settings = new SystemSettingsService();
        $this->wipe();
        OtpPolicy::resetCache();
        CostGuard::resetCache();
        CostLedger::resetState();
        OtpService::setNow(strtotime(self::T0 . ' UTC'));
        $this->fake = new PhoneOtpFakeProvider();
        OtpHttp::$transport = null;
        LogProvider::$sent = [];
        if (!OtpPolicy::available()) {
            $this->markTestSkipped('phone_otp migration not applied in the test DB');
        }
    }

    protected function tearDown(): void
    {
        $this->wipe();
        OtpService::setNow(null);
        OtpHttp::$transport = null;
        OtpPolicy::resetCache();
        CostGuard::resetCache();
        CostLedger::resetState();
    }

    private function wipe(): void
    {
        $pdo = Database::getInstance()->getConnection();
        foreach (['phone_otp_codes', 'phone_verifications'] as $t) {
            try {
                $pdo->exec("DELETE FROM $t");
            } catch (Throwable $e) {
            }
        }
        $pdo->exec("DELETE FROM system_settings WHERE setting_key LIKE 'otp\\_%' OR setting_key = 'cost_paused_sms'");
        foreach (['cost_ledger', 'cost_monthly'] as $t) {
            try {
                $pdo->exec("DELETE FROM $t WHERE provider = 'sms'");
            } catch (Throwable $e) {
            }
        }
    }

    private function enable(): void
    {
        $this->settings->set('otp_enabled', '1');
    }

    public function testDisabledByDefaultAndNothingIsSent(): void
    {
        $this->assertFalse(OtpPolicy::enabled());
        $this->assertSame('log', OtpPolicy::providerName());
        $r = OtpService::issue(self::PHONE, 1, '1.1.1.1', 'ar', $this->fake);
        $this->assertFalse($r['ok']);
        $this->assertSame('disabled', $r['code']);
        $this->assertCount(0, $this->fake->sent);
        $this->assertSame('disabled', OtpService::verify(self::PHONE, '123456', 1, $this->fake)['code']);
        $this->assertFalse(OtpPolicy::userStatus(1, self::PHONE)['enabled']);
    }

    public function testFailsSafeWhenTablesAreMissing(): void
    {
        $this->enable();
        $ref = new ReflectionProperty(OtpPolicy::class, 'available');
        $ref->setAccessible(true);
        $ref->setValue(null, false);
        $this->assertSame('unavailable', OtpService::issue(self::PHONE, 1, '', 'ar', $this->fake)['code']);
        $this->assertFalse(OtpPolicy::active());
    }

    public function testE164Normalization(): void
    {
        foreach (['01012345678', '1012345678', '+20 101 234 5678', '0020 (101) 234-5678', '201012345678', "\u{0660}\u{0661}\u{0660}\u{0661}\u{0662}\u{0663}\u{0664}\u{0665}\u{0666}\u{0667}\u{0668}"] as $raw) {
            $this->assertSame(self::E164, PhoneNumber::normalize($raw), $raw);
        }
        $this->assertSame('+966512345678', PhoneNumber::normalize('+966 51 234 5678'));
        foreach (['', 'abc', '0223456789', '+20123', '12345', '+0123456789', '010-1234-567890123', '01012+345678'] as $bad) {
            $this->assertNull(PhoneNumber::normalize($bad), $bad);
        }
    }

    public function testIssueAndVerifyHappyPathStoresOnlyAHash(): void
    {
        $this->enable();
        $r = OtpService::issue(self::PHONE, 7, '2.2.2.2', 'ar', $this->fake);
        $this->assertTrue($r['ok'], json_encode($r));
        $this->assertSame(self::E164, $r['phone']);
        $code = $this->fake->lastCode();
        $this->assertMatchesRegularExpression('/^\d{6}$/', $code);
        $row = Database::getInstance()->query('SELECT * FROM phone_otp_codes ORDER BY id DESC LIMIT 1')[0];
        $this->assertNotSame($code, $row['code_hash']);
        $this->assertSame(64, strlen($row['code_hash']));
        $this->assertStringNotContainsString($code, json_encode($row));
        $this->assertSame(OtpService::hashCode(self::E164, $code), $row['code_hash']);

        $v = OtpService::verify(self::PHONE, $code, 7, $this->fake);
        $this->assertTrue($v['ok'], json_encode($v));
        $this->assertTrue(OtpPolicy::userStatus(7, self::PHONE)['verified']);
        // تغيير الرقم بيلغي التحقق
        $this->assertFalse(OtpPolicy::userStatus(7, '01112345678')['verified']);
        // الكود اتحرق
        $this->assertSame('no_code', OtpService::verify(self::PHONE, $code, 7, $this->fake)['code']);
    }

    public function testWrongCodeLocksAfterFiveAttemptsEvenForTheRightCode(): void
    {
        $this->enable();
        OtpService::issue(self::PHONE, 7, '', 'ar', $this->fake);
        $good = $this->fake->lastCode();
        $bad = $good === '000000' ? '111111' : '000000';
        for ($i = 1; $i <= 4; $i++) {
            $r = OtpService::verify(self::PHONE, $bad, 7, $this->fake);
            $this->assertSame('wrong_code', $r['code']);
            $this->assertSame(5 - $i, $r['attempts_left']);
        }
        $this->assertSame('locked', OtpService::verify(self::PHONE, $bad, 7, $this->fake)['code']);
        $this->assertFalse(OtpService::verify(self::PHONE, $good, 7, $this->fake)['ok']);
        $this->assertFalse(OtpPolicy::userStatus(7, self::PHONE)['verified']);
    }

    public function testCodeExpiresAfterTenMinutes(): void
    {
        $this->enable();
        OtpService::issue(self::PHONE, 7, '', 'ar', $this->fake);
        $code = $this->fake->lastCode();
        OtpService::setNow(strtotime(self::T0 . ' UTC') + 601);
        $this->assertSame('expired', OtpService::verify(self::PHONE, $code, 7, $this->fake)['code']);

        OtpService::setNow(strtotime(self::T0 . ' UTC') + 700);
        OtpService::issue(self::PHONE, 7, '', 'ar', $this->fake);
        OtpService::setNow(strtotime(self::T0 . ' UTC') + 700 + 599);
        $this->assertTrue(OtpService::verify(self::PHONE, $this->fake->lastCode(), 7, $this->fake)['ok']);
    }

    public function testResendCooldownIs60SecondsAndOldCodeIsReplaced(): void
    {
        $this->enable();
        $this->assertTrue(OtpService::issue(self::PHONE, 7, '', 'ar', $this->fake)['ok']);
        $first = $this->fake->lastCode();
        OtpService::setNow(strtotime(self::T0 . ' UTC') + 30);
        $r = OtpService::issue(self::PHONE, 7, '', 'ar', $this->fake);
        $this->assertSame('cooldown', $r['code']);
        $this->assertSame(30, $r['retry_after']);
        $this->assertCount(1, $this->fake->sent);
        OtpService::setNow(strtotime(self::T0 . ' UTC') + 61);
        $this->assertTrue(OtpService::issue(self::PHONE, 7, '', 'ar', $this->fake)['ok']);
        $second = $this->fake->lastCode();
        if ($first !== $second) {
            $this->assertSame('wrong_code', OtpService::verify(self::PHONE, $first, 7, $this->fake)['code']);
        }
        $this->assertTrue(OtpService::verify(self::PHONE, $second, 7, $this->fake)['ok']);
    }

    public function testPerPhoneHourlyLimit(): void
    {
        $this->enable();
        $this->settings->set('otp_max_per_phone_hour', '2');
        $base = strtotime(self::T0 . ' UTC');
        foreach ([0, 61] as $off) {
            OtpService::setNow($base + $off);
            $this->assertTrue(OtpService::issue(self::PHONE, 7, '', 'ar', $this->fake)['ok']);
        }
        OtpService::setNow($base + 122);
        $this->assertSame('rate_limited_phone', OtpService::issue(self::PHONE, 7, '', 'ar', $this->fake)['code']);
        OtpService::setNow($base + 3700);
        $this->assertTrue(OtpService::issue(self::PHONE, 7, '', 'ar', $this->fake)['ok'], 'window rolls after an hour');
    }

    public function testPerIpHourlyLimitAcrossPhones(): void
    {
        $this->enable();
        $this->settings->set('otp_max_per_ip_hour', '2');
        $this->assertTrue(OtpService::issue('01011111111', null, '9.9.9.9', 'ar', $this->fake)['ok']);
        $this->assertTrue(OtpService::issue('01022222222', null, '9.9.9.9', 'ar', $this->fake)['ok']);
        $this->assertSame('rate_limited_ip', OtpService::issue('01033333333', null, '9.9.9.9', 'ar', $this->fake)['code']);
        $this->assertTrue(OtpService::issue('01044444444', null, '8.8.8.8', 'ar', $this->fake)['ok'], 'other IP unaffected');
    }

    public function testCostGuardBlocksPaidProviderBeforeSending(): void
    {
        $this->enable();
        $this->settings->set('cost_paused_sms', '1');
        CostGuard::resetCache();
        $r = OtpService::issue(self::PHONE, 7, '', 'ar', $this->fake);
        $this->assertSame('cost_blocked', $r['code']);
        $this->assertCount(0, $this->fake->sent);
        $this->assertSame(0, (int) Database::getInstance()->query('SELECT COUNT(*) c FROM phone_otp_codes')[0]['c']);
    }

    public function testPaidSendIsRecordedInTheCostLedgerUnderSms(): void
    {
        $this->enable();
        $this->settings->set('otp_cost_per_sms_usd', '0.07');
        $this->assertTrue(OtpService::issue(self::PHONE, 7, '', 'ar', $this->fake)['ok']);
        $this->assertEqualsWithDelta(0.07, CostLedger::monthSpend('sms'), 0.0001);
    }

    public function testFailedSendIsMarkedFailedAndCharged_Nothing(): void
    {
        $this->enable();
        $this->fake->failNext = true;
        $r = OtpService::issue(self::PHONE, 7, '', 'ar', $this->fake);
        $this->assertSame('send_failed', $r['code']);
        $this->assertSame('failed', Database::getInstance()->query('SELECT status FROM phone_otp_codes LIMIT 1')[0]['status']);
        $this->assertEqualsWithDelta(0.0, CostLedger::monthSpend('sms'), 0.0001);
    }

    public function testInvalidPhoneAndUnconfiguredProvider(): void
    {
        $this->enable();
        $this->assertSame('invalid_phone', OtpService::issue('123', 7, '', 'ar', $this->fake)['code']);
        $this->settings->set('otp_provider', 'twilio_verify');
        $this->assertSame('provider_not_configured', OtpService::issue(self::PHONE, 7)['code']);
    }

    public function testLogProviderWorksEndToEnd(): void
    {
        $this->enable();
        $this->assertTrue(OtpService::issue(self::PHONE, 7)['ok']);
        $sent = end(LogProvider::$sent);
        $this->assertSame(self::E164, $sent['phone']);
        $this->assertTrue(OtpService::verify(self::PHONE, $sent['code'], 7)['ok']);
        $this->assertEqualsWithDelta(0.0, CostLedger::monthSpend('sms'), 0.0001, 'log provider is free');
    }

    public function testTwilioVerifyAdapterUsesProviderCheck(): void
    {
        $this->enable();
        $this->settings->set('otp_provider', 'twilio_verify');
        $this->settings->set('otp_twilio_account_sid', 'ACtest');
        $this->settings->set('otp_twilio_auth_token', 'tok');
        $this->settings->set('otp_twilio_verify_sid', 'VA' . str_repeat('a', 32));
        $calls = [];
        OtpHttp::$transport = function (string $m, string $url, array $h, string $body) use (&$calls): array {
            $calls[] = [$url, $body];
            if (substr($url, -13) === '/Verification' || substr($url, -14) === '/Verifications') {
                return ['code' => 201, 'body' => '{"status":"pending"}', 'error' => ''];
            }
            parse_str($body, $p);
            return ['code' => 200, 'body' => json_encode(['status' => ($p['Code'] ?? '') === '424242' ? 'approved' : 'pending']), 'error' => ''];
        };
        $this->assertTrue(OtpService::issue(self::PHONE, 7)['ok']);
        $this->assertStringContainsString('/Verifications', $calls[0][0]);
        $this->assertSame('wrong_code', OtpService::verify(self::PHONE, '111111', 7)['code']);
        $this->assertTrue(OtpService::verify(self::PHONE, '424242', 7)['ok']);
        // الاعتماد مش متخزن في الداتابيز كنص صريح
        $raw = Database::getInstance()->query("SELECT setting_value FROM system_settings WHERE setting_key = 'otp_twilio_auth_token'")[0]['setting_value'];
        $this->assertNotSame('tok', $raw);
    }

    public function testVonageAdapterParsesStatus(): void
    {
        $this->settings->set('otp_vonage_api_key', 'k');
        $this->settings->set('otp_vonage_api_secret', 's');
        $this->settings->set('otp_vonage_from', 'Tourfecto');
        $p = new VonageProvider();
        $this->assertTrue($p->isConfigured());
        $seen = '';
        OtpHttp::$transport = function (string $m, string $url, array $h, string $body) use (&$seen): array {
            $seen = $url . '?' . $body;
            return ['code' => 200, 'body' => '{"messages":[{"status":"0"}]}', 'error' => ''];
        };
        $this->assertTrue($p->send(self::E164, '123456')['ok']);
        $this->assertStringStartsWith('https://rest.nexmo.com/', $seen);
        $this->assertStringContainsString('to=201012345678', $seen);
        OtpHttp::$transport = fn () => ['code' => 200, 'body' => '{"messages":[{"status":"4"}]}', 'error' => ''];
        $this->assertFalse($p->send(self::E164, '123456')['ok']);
    }
}

/** مزوّد وهمي للاختبارات: اسمه مش 'log' فبيتعامل كمزوّد مدفوع (حارس التكلفة + دفتر التكلفة). */
class PhoneOtpFakeProvider implements OtpProviderInterface
{
    public array $sent = [];
    public bool $failNext = false;

    public function name(): string
    {
        return 'fake';
    }

    public function isConfigured(): bool
    {
        return true;
    }

    public function managesCodes(): bool
    {
        return false;
    }

    public function send(string $phoneE164, string $code, string $lang = 'ar'): array
    {
        if ($this->failNext) {
            $this->failNext = false;
            return ['ok' => false, 'error' => 'boom'];
        }
        $this->sent[] = ['phone' => $phoneE164, 'code' => $code];
        return ['ok' => true];
    }

    public function check(string $phoneE164, string $code): array
    {
        return ['ok' => false];
    }

    public function lastCode(): string
    {
        return (string) end($this->sent)['code'];
    }
}
