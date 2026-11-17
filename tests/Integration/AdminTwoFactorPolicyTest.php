<?php

use PHPUnit\Framework\TestCase;

/**
 * سياسة 2FA للأدمن (off/warn/enforce)، فترة السماح، حماية آخر Super Admin، أكواد الطوارئ، replay للـ TOTP،
 * إعادة ضبط 2FA، ورسالة فشل مهمة توليد السيو + سطر الصحة.
 */
final class AdminTwoFactorPolicyTest extends TestCase
{
    private Database $db;
    private array $userIds = [];
    private array $settingBackup = [];
    private array $superBackup = [];
    private array $failedBackup = [];
    private string $pw = 'Correct#Horse9';
    private const KEYS = ['admin_2fa_policy', 'admin_2fa_grace_days', 'admin_2fa_enforce_since'];

    protected function setUp(): void
    {
        $this->db = Database::getInstance();
        $in = "'" . implode("','", self::KEYS) . "'";
        $this->settingBackup = $this->db->query("SELECT * FROM system_settings WHERE setting_key IN ($in) OR setting_key LIKE '2fa_last_step_%'");
        $this->db->query("DELETE FROM system_settings WHERE setting_key IN ($in) OR setting_key LIKE '2fa_last_step_%'");
        // أي Super Admin موجود قبل الاختبار: نخلّيه من غير 2FA مؤقتًا عشان شرط "واحد على الأقل" يتحكم فيه الاختبار
        $this->superBackup = $this->db->query("SELECT id FROM users WHERE role = 'super_admin' AND two_factor_enabled = 1");
        $this->db->query("UPDATE users SET two_factor_enabled = 0 WHERE role = 'super_admin' AND two_factor_enabled = 1");
        $this->failedBackup = $this->db->query("SELECT id, updated_at FROM seo_content_items WHERE status = 'failed'");
        $this->db->query("UPDATE seo_content_items SET updated_at = '2000-01-01 00:00:00' WHERE status = 'failed'");
        AdminActivityLog::resetCache();
    }

    protected function tearDown(): void
    {
        foreach ($this->userIds as $id) {
            $this->db->query('DELETE FROM users WHERE id = ?', [$id]);
        }
        $in = "'" . implode("','", self::KEYS) . "'";
        $this->db->query("DELETE FROM system_settings WHERE setting_key IN ($in) OR setting_key LIKE '2fa_last_step_%'");
        foreach ($this->settingBackup as $r) {
            $this->db->query('INSERT INTO system_settings (setting_key, setting_value, is_secret, category) VALUES (?, ?, ?, ?)', [$r['setting_key'], $r['setting_value'], $r['is_secret'], $r['category']]);
        }
        foreach ($this->superBackup as $r) {
            $this->db->query('UPDATE users SET two_factor_enabled = 1 WHERE id = ?', [(int) $r['id']]);
        }
        $this->db->query('DELETE FROM seo_content_items WHERE campaign_id = 987654');
        foreach ($this->failedBackup as $r) {
            $this->db->query('UPDATE seo_content_items SET updated_at = ? WHERE id = ?', [$r['updated_at'], (int) $r['id']]);
        }
        if (AdminActivityLog::tableExists()) {
            $this->db->query("DELETE FROM admin_activity_log WHERE actor_email LIKE 'tfa-test-%' OR target_label LIKE 'tfa-test-%'");
        }
    }

    private function makeUser(string $role, bool $twoFactor = false): array
    {
        $email = 'tfa-test-' . bin2hex(random_bytes(5)) . '@tourfecto.test';
        $hash = password_hash($this->pw, PASSWORD_DEFAULT);
        $this->db->query(
            "INSERT INTO users (email, password, password_hash, company_name, role, status, two_factor_enabled, two_factor_secret, created_at) VALUES (?, ?, ?, 'Tfa test', ?, 'active', ?, ?, NOW())",
            [$email, $hash, $hash, $role, $twoFactor ? 1 : 0, $twoFactor ? TotpService::generateSecret() : null]
        );
        $id = (int) $this->db->query('SELECT id FROM users WHERE email = ?', [$email])[0]['id'];
        $this->userIds[] = $id;
        return ['id' => $id, 'email' => $email, 'role' => $role];
    }

    // ------------------------------------------------------------------ السياسة

    public function testOffIsTheDefaultAndNeverBlocksOrWarns(): void
    {
        $admin = $this->makeUser('admin');
        $this->assertSame('off', AdminTwoFactorPolicy::mode());
        $this->assertSame('ok', AdminTwoFactorPolicy::evaluate($admin, '/admin/users')['state']);
    }

    public function testWarnShowsBannerOnlyForAdminsWithout2fa(): void
    {
        $super = $this->makeUser('super_admin', true);
        $admin = $this->makeUser('admin');
        $with = $this->makeUser('admin', true);
        $customer = $this->makeUser('user');
        $this->assertTrue(AdminTwoFactorPolicy::setPolicy($super, 'warn')['ok']);
        $e = AdminTwoFactorPolicy::evaluate($admin, '/admin/users');
        $this->assertSame('warn', $e['state']);
        $this->assertSame('ok', AdminTwoFactorPolicy::evaluate($with, '/admin/users')['state']);
        $this->assertSame('ok', AdminTwoFactorPolicy::evaluate($customer, '/admin/users')['state']);

        $html = AdminTwoFactorPolicy::injectBanner('<html><body class="x"><h1>hi</h1></body></html>', $e);
        $this->assertStringContainsString('adm2fa-banner', $html);
        $this->assertStringContainsString('max-age=86400', $html); // إخفاء 24 ساعة
        $this->assertStringContainsString('/profile/settings', $html);
        $this->assertSame(1, substr_count(AdminTwoFactorPolicy::injectBanner($html, $e), 'id="adm2fa-banner"'));
    }

    public function testEnforceBlocksAfterGraceButNeverTheSetupPaths(): void
    {
        $super = $this->makeUser('super_admin', true);
        $admin = $this->makeUser('admin');
        $this->assertTrue(AdminTwoFactorPolicy::setPolicy($super, 'enforce', 0)['ok']);
        $e = AdminTwoFactorPolicy::evaluate($admin, '/admin/users');
        $this->assertSame('block', $e['state']);
        $this->assertSame('admin_2fa_required', $e['reason']);
        foreach (['/profile/settings', '/api/user/2fa/setup', '/api/user/2fa/enable', '/logout', '/api/auth/logout'] as $p) {
            $this->assertSame('ok', AdminTwoFactorPolicy::evaluate($admin, $p)['state'], $p);
        }
        $this->assertSame('ok', AdminTwoFactorPolicy::evaluate($super, '/admin/users')['state']);
        $this->assertSame('ok', AdminTwoFactorPolicy::evaluate($this->makeUser('admin', true), '/admin/users')['state']);
    }

    public function testGracePeriodCountsFromTheMomentEnforceIsSwitchedOn(): void
    {
        $super = $this->makeUser('super_admin', true);
        $admin = $this->makeUser('admin');
        $this->assertTrue(AdminTwoFactorPolicy::setPolicy($super, 'enforce', 7)['ok']);
        $e = AdminTwoFactorPolicy::evaluate($admin, '/admin/users');
        $this->assertSame('warn', $e['state'], 'جوه فترة السماح: تحذير مش قفل');
        $this->assertSame(7, $e['days_left']);
        $now = time();
        $this->assertSame('warn', AdminTwoFactorPolicy::evaluate($admin, '/admin/users', $now + 6 * 86400)['state']);
        $this->assertSame('block', AdminTwoFactorPolicy::evaluate($admin, '/admin/users', $now + 8 * 86400)['state']);
        // حفظ enforce تاني مايعيدش تشغيل العدّاد
        $since = AdminTwoFactorPolicy::enforceSince();
        $this->assertTrue(AdminTwoFactorPolicy::setPolicy($super, 'enforce', 7)['ok']);
        $this->assertSame($since, AdminTwoFactorPolicy::enforceSince());
        // الرجوع لـ off بيمسح البداية
        $this->assertTrue(AdminTwoFactorPolicy::setPolicy($super, 'off')['ok']);
        $this->assertNull(AdminTwoFactorPolicy::enforceSince());
    }

    public function testEnforceRefusedUntilASuperAdminHas2fa(): void
    {
        $super = $this->makeUser('super_admin', false);
        $r = AdminTwoFactorPolicy::setPolicy($super, 'enforce', 0);
        $this->assertFalse($r['ok']);
        $this->assertSame(409, $r['code']);
        $this->assertSame('off', AdminTwoFactorPolicy::mode());
        // أدمن عادي مع 2FA مش بيحل المشكلة (لازم Super Admin)
        $this->makeUser('admin', true);
        $this->assertSame(409, AdminTwoFactorPolicy::setPolicy($super, 'enforce', 0)['code']);
        // أدمن عادي مايغيّرش السياسة أصلًا
        $this->assertSame(403, AdminTwoFactorPolicy::setPolicy($this->makeUser('admin', true), 'warn')['code']);
        // لما Super Admin يفعّل 2FA يتقبل
        $this->db->query('UPDATE users SET two_factor_enabled = 1 WHERE id = ?', [$super['id']]);
        $this->assertTrue(AdminTwoFactorPolicy::setPolicy($super, 'enforce', 0)['ok']);
    }

    public function testApiGateReturnsMachineReadable403InEnforceAndStillAllowsWhenOff(): void
    {
        $super = $this->makeUser('super_admin', true);
        $admin = $this->makeUser('admin');
        $bk = $_SERVER;
        try {
            $_SERVER['REQUEST_METHOD'] = 'GET';
            $_SERVER['REQUEST_URI'] = '/api/admin/governance/roles';
            AdminAccess::resetSecurityCache();
            $this->assertNull(AdminAccess::enforceRequest($admin + ['role' => 'admin']), 'off: مفيش قفل');
            $this->assertTrue(AdminTwoFactorPolicy::setPolicy($super, 'enforce', 0)['ok']);
            $r = AdminAccess::enforceRequest($admin);
            $this->assertSame(403, $r['code']);
            $this->assertSame('admin_2fa_required', $r['reason']);
            $this->assertSame('/profile/settings#2fa', $r['setup_url']);
            $this->assertNull(AdminAccess::enforceRequest($super), 'Super Admin عنده 2FA مش متقفل');
        } finally {
            $_SERVER = $bk;
            http_response_code(200);
            AdminAccess::resetSecurityCache();
        }
    }

    public function testInvalidModeAndGraceAreRejected(): void
    {
        $super = $this->makeUser('super_admin', true);
        $this->assertSame(422, AdminTwoFactorPolicy::setPolicy($super, 'always')['code']);
        $this->assertSame(422, AdminTwoFactorPolicy::setPolicy($super, 'warn', 400)['code']);
    }

    // ------------------------------------------------------------------ أكواد الطوارئ و TOTP

    public function testRecoveryCodeIsSingleUse(): void
    {
        $codes = TotpService::generateRecoveryCodes(10);
        $this->assertCount(10, $codes);
        $hashed = TotpService::hashRecoveryCodes($codes);
        $this->assertStringNotContainsString($codes[3], json_encode($hashed));
        $left = TotpService::consumeRecoveryCode($hashed, strtolower($codes[3])); // حالة الحروف مش مهمة
        $this->assertIsArray($left);
        $this->assertCount(9, $left);
        $this->assertNull(TotpService::consumeRecoveryCode($left, $codes[3]), 'نفس الكود مايشتغلش مرتين');
        $this->assertNotNull(TotpService::consumeRecoveryCode($left, str_replace('-', '', $codes[4])));
        $this->assertNull(TotpService::consumeRecoveryCode($left, 'ZZZZ-ZZZZ'));
        $this->assertNull(TotpService::consumeRecoveryCode($left, ''));
    }

    public function testTotpReplayIsRejectedAndSkewWindowIsSmall(): void
    {
        $u = $this->makeUser('admin', true);
        $secret = TotpService::generateSecret();
        $now = 1700000010;
        $code = TotpService::getCode($secret, $now);
        $this->assertTrue(AdminTwoFactorPolicy::verifyTotpOnce($u['id'], $secret, $code, $now));
        $this->assertFalse(AdminTwoFactorPolicy::verifyTotpOnce($u['id'], $secret, $code, $now), 'نفس الكود مرتين');
        $this->assertFalse(AdminTwoFactorPolicy::verifyTotpOnce($u['id'], $secret, $code, $now + 20), 'نفس الكود جوه النافذة برضه مرفوض');
        $older = TotpService::getCode($secret, $now - 30);
        $this->assertFalse(AdminTwoFactorPolicy::verifyTotpOnce($u['id'], $secret, $older, $now), 'كود أقدم من آخر مقبول');
        $next = TotpService::getCode($secret, $now + 30); // فرق ساعة 30 ثانية مقبول
        $this->assertTrue(AdminTwoFactorPolicy::verifyTotpOnce($u['id'], $secret, $next, $now));
        $far = TotpService::getCode($secret, $now + 150);
        $this->assertFalse(AdminTwoFactorPolicy::verifyTotpOnce($u['id'], $secret, $far, $now), 'بره نافذة ±30 ثانية');
        $this->assertFalse(AdminTwoFactorPolicy::verifyTotpOnce($u['id'], $secret, '12ab56', $now));
    }

    // ------------------------------------------------------------------ إعادة الضبط

    public function testOnlySuperAdminResetsAnAdmins2faWithPasswordAndIsLoggedAndAlerted(): void
    {
        $super = $this->makeUser('super_admin', true);
        $plain = $this->makeUser('admin', true);
        $target = $this->makeUser('admin', true);
        $sent = [];
        $sender = function ($s, $h, $t) use (&$sent) {
            $sent[] = $t;
            return ['sent' => true];
        };
        $this->assertSame(403, AdminTwoFactorPolicy::resetFor($plain, $target['id'], $this->pw, $sender)['code'], 'أدمن عادي');
        $this->assertSame(403, AdminTwoFactorPolicy::resetFor($super, $target['id'], 'wrong', $sender)['code'], 'باسورد غلط');
        $this->assertSame(403, AdminTwoFactorPolicy::resetFor($super, $super['id'], $this->pw, $sender)['code'], 'نفسه');
        $this->assertSame(1, (int) $this->db->query('SELECT two_factor_enabled FROM users WHERE id = ?', [$target['id']])[0]['two_factor_enabled']);
        $this->assertSame([], $sent);

        $r = AdminTwoFactorPolicy::resetFor($super, $target['id'], $this->pw, $sender);
        $this->assertTrue($r['ok']);
        $this->assertTrue($r['alerted']);
        $row = $this->db->query('SELECT two_factor_enabled, two_factor_secret, two_factor_recovery_codes FROM users WHERE id = ?', [$target['id']])[0];
        $this->assertSame(0, (int) $row['two_factor_enabled']);
        $this->assertNull($row['two_factor_secret']);
        $this->assertCount(1, $sent);
        $this->assertStringContainsString($target['email'], $sent[0]);
        if (AdminActivityLog::tableExists()) {
            $this->assertNotEmpty($this->db->query("SELECT id FROM admin_activity_log WHERE action = 'admin2fa.reset' AND target_label = ?", [$target['email']]));
        }
    }

    public function testSnapshotListsPolicyForRoleReviewPage(): void
    {
        $snap = AdminTwoFactorPolicy::snapshot();
        $this->assertSame('off', $snap['mode']);
        $this->assertFalse($snap['can_enforce']);
        $this->makeUser('super_admin', true);
        $this->assertTrue(AdminTwoFactorPolicy::snapshot()['can_enforce']);
        $this->assertArrayHasKey('two_factor', AdminRoleReview::admins()[0]);
    }

    // ------------------------------------------------------------------ السيو

    public function testJobFailureMessageNamesTopTwoReasonsWithoutSecrets(): void
    {
        $errs = array_merge(
            array_fill(0, 3, 'Article price is not in confirmed business facts: $99'),
            array_fill(0, 2, 'Article states duration or family suitability that is not confirmed'),
            ['AI engine failed key=sk-live1234567890abcdefABCDEF token=abc123secret']
        );
        $msg = SeoContentGenerateJob::failureMessage($errs, 6);
        $this->assertStringStartsWith('SeoContentGenerateJob: all items failed', $msg);
        $this->assertStringContainsString('price is not in confirmed', $msg);
        $this->assertStringContainsString('(x3)', $msg);
        $this->assertStringContainsString('duration or family', $msg);
        $this->assertStringNotContainsString('AI engine', $msg, 'أول سببين بس');
        $secret = SeoContentGenerateJob::failureMessage(['boom key=sk-live1234567890abcdefABCDEF token=abc123secret Bearer abcdefghijklmnop'], 1);
        $this->assertStringNotContainsString('sk-live', $secret);
        $this->assertStringNotContainsString('abc123secret', $secret);
        $this->assertStringNotContainsString('abcdefghijklmnop', $secret);
        $long = SeoContentGenerateJob::failureMessage([str_repeat('x ', 400)], 1);
        $this->assertLessThan(260, mb_strlen($long));
        $this->assertSame('SeoContentGenerateJob: all items failed', SeoContentGenerateJob::failureMessage([], 0));
    }

    private function addFailedItems(string $reason, int $n): void
    {
        for ($i = 0; $i < $n; $i++) {
            $this->db->query(
                "INSERT INTO seo_content_items (campaign_id, topic, status, error_message, created_at, updated_at) VALUES (987654, 'topic', 'failed', ?, NOW(), NOW())",
                [$reason]
            );
        }
    }

    public function testHealthLineIsInfoForQualityGuardRefusal(): void
    {
        $this->addFailedItems('Article price is not in confirmed business facts', 4);
        $c = (new PlatformHealthService($this->db))->seoGenerationFailure();
        $this->assertNotNull($c);
        $this->assertSame('info', $c['status']);
        $this->assertStringStartsWith('آخر فشل توليد مقالات السيو: ', $c['message']);
        $this->assertStringContainsString('(4 عنصر)', $c['message']);
    }

    public function testHealthLineIsWarnForOtherReasonsAndAbsentWithoutFailures(): void
    {
        $svc = new PlatformHealthService($this->db);
        $this->assertNull($svc->seoGenerationFailure());
        $this->addFailedItems('فشل الاتصال بمحرك الذكاء الاصطناعي', 2);
        $c = $svc->seoGenerationFailure();
        $this->assertSame('warn', $c['status']);
        $this->assertStringContainsString('(2 عنصر)', $c['message']);
    }

    public function testCustomerExplanationSuggestsTheFix(): void
    {
        $e = SeoFailureReasons::explain('Article price is not in confirmed business facts');
        $this->assertTrue($e['guard']);
        $this->assertStringContainsString('بيانات الشركة', $e['fix']);
        $this->assertStringContainsString('مدد', SeoFailureReasons::explain('duration or family suitability')['fix']);
        $this->assertFalse(SeoFailureReasons::explain('something odd')['guard']);
    }
}
