<?php

use PHPUnit\Framework\TestCase;

/**
 * حوكمة الأدمن: سجل النشاط، مراجعة الأدوار والتنزيل، تنبيه المالك، تحذير 2FA في الصحة،
 * النسخة الاحتياطية قبل تحديثات القاعدة + المعاينة + حجز RUN_AFTER_REVIEW_*، والصلاحيات الدقيقة.
 */
final class AdminGovernanceTest extends TestCase
{
    private Database $db;
    private array $userIds = [];
    private array $settingBackup = [];
    private array $serverBackup = [];
    private array $postBackup = [];
    private string $pw = 'Correct#Horse9';

    protected function setUp(): void
    {
        $this->db = Database::getInstance();
        $this->serverBackup = $_SERVER;
        $this->postBackup = $_POST;
        $this->settingBackup = $this->db->query("SELECT * FROM system_settings WHERE setting_key = ?", [AdminRoleReview::SNAPSHOT_KEY]);
        $this->db->query("DELETE FROM system_settings WHERE setting_key = ?", [AdminRoleReview::SNAPSHOT_KEY]);
        AdminActivityLog::resetCache();
        AdminAccess::resetCache();
        $this->setPrimaryOwner(-1);
    }

    protected function tearDown(): void
    {
        foreach ($this->userIds as $id) {
            $this->db->query('DELETE FROM admin_staff WHERE user_id = ?', [$id]);
            $this->db->query('DELETE FROM users WHERE id = ?', [$id]);
        }
        if (AdminActivityLog::tableExists()) {
            $this->db->query("DELETE FROM admin_activity_log WHERE actor_email LIKE 'gov-test-%' OR target_label LIKE 'gov-test-%' OR action = 'gov.test'");
        }
        $this->db->query("DELETE FROM system_settings WHERE setting_key = ?", [AdminRoleReview::SNAPSHOT_KEY]);
        foreach ($this->settingBackup as $r) {
            $this->db->query('INSERT INTO system_settings (setting_key, setting_value, is_secret, category) VALUES (?, ?, ?, ?)', [$r['setting_key'], $r['setting_value'], $r['is_secret'], $r['category']]);
        }
        $_SERVER = $this->serverBackup;
        $_POST = $this->postBackup;
        $this->setPrimaryOwner(null);
        AdminActivityLog::resetCache();
        AdminAccess::resetCache();
    }

    private function setPrimaryOwner(?int $id): void
    {
        $p = new ReflectionProperty(AdminAccess::class, 'primaryOwner');
        $p->setAccessible(true);
        $p->setValue(null, $id);
    }

    private function makeUser(string $role, bool $twoFactor = false, string $status = 'active'): array
    {
        $email = 'gov-test-' . bin2hex(random_bytes(5)) . '@tourfecto.test';
        $hash = password_hash($this->pw, PASSWORD_DEFAULT);
        $this->db->query(
            "INSERT INTO users (email, password, password_hash, company_name, role, status, two_factor_enabled, created_at) VALUES (?, ?, ?, 'Gov test', ?, ?, ?, NOW())",
            [$email, $hash, $hash, $role, $status, $twoFactor ? 1 : 0]
        );
        $id = (int) $this->db->query('SELECT id FROM users WHERE email = ?', [$email])[0]['id'];
        $this->userIds[] = $id;
        return ['id' => $id, 'email' => $email, 'role' => $role];
    }

    private function roleOf(int $id): string
    {
        return (string) $this->db->query('SELECT role FROM users WHERE id = ?', [$id])[0]['role'];
    }

    private function logRows(string $action): array
    {
        return $this->db->query('SELECT * FROM admin_activity_log WHERE action = ? ORDER BY id DESC', [$action]);
    }

    // ------------------------------------------------------------------ سجل النشاط

    public function testSanitizeHidesSecretsAndTruncates(): void
    {
        $clean = AdminActivityLog::sanitize([
            'role' => 'admin', 'password' => 'hunter2', 'new_password_hash' => 'x', 'api_key' => 'sk_live_abc', 'Authorization' => 'Bearer z',
            'nested' => ['client_secret' => 's', 'ok' => 'fine'], 'long' => str_repeat('a', 900),
        ]);
        $this->assertSame('admin', $clean['role']);
        foreach (['password', 'new_password_hash', 'api_key', 'Authorization'] as $k) {
            $this->assertSame('[hidden]', $clean[$k], $k);
        }
        $this->assertSame('[hidden]', $clean['nested']['client_secret']);
        $this->assertSame('fine', $clean['nested']['ok']);
        $this->assertLessThan(400, mb_strlen($clean['long']));
    }

    public function testRecordStoresWhoWhatWhenIpAndBeforeAfterWithoutSecrets(): void
    {
        $actor = $this->makeUser('super_admin');
        $_SERVER['REMOTE_ADDR'] = '203.0.113.9';
        $ok = AdminActivityLog::record($actor, 'gov.test', 'users', 77, ['role' => 'manager', 'token' => 'abc'], ['role' => 'admin'], ['reason' => 'x'], 'gov-test-target@x');
        $this->assertTrue($ok);
        $row = $this->logRows('gov.test')[0];
        $this->assertSame((int) $actor['id'], (int) $row['actor_id']);
        $this->assertSame($actor['email'], $row['actor_email']);
        $this->assertSame('203.0.113.9', $row['ip_address']);
        $this->assertSame('users', $row['target_type']);
        $this->assertSame('77', $row['target_id']);
        $this->assertSame('manager', json_decode($row['before_json'], true)['role']);
        $this->assertSame('[hidden]', json_decode($row['before_json'], true)['token']);
        $this->assertSame('admin', json_decode($row['after_json'], true)['role']);
        $this->assertNotEmpty($row['created_at']);
    }

    public function testRecordToleratesMissingTable(): void
    {
        $p = new ReflectionProperty(AdminActivityLog::class, 'tableOk');
        $p->setAccessible(true);
        $p->setValue(null, false); // كأن الجدول لسه ماتعملش
        $before = (int) $this->db->query('SELECT COUNT(*) c FROM admin_activity_log')[0]['c'];
        $this->assertFalse(AdminActivityLog::record(['id' => 1, 'email' => 'gov-test-x@x', 'role' => 'admin'], 'gov.test'));
        $this->assertSame([], AdminActivityLog::search([])['items']);
        $this->assertTrue(AdminActivityLog::search([])['table_missing']);
        $p->setValue(null, null);
        $this->assertSame($before, (int) $this->db->query('SELECT COUNT(*) c FROM admin_activity_log')[0]['c']);
    }

    public function testSearchFiltersByActionActorAndDate(): void
    {
        $a = $this->makeUser('super_admin');
        $b = $this->makeUser('super_admin');
        AdminActivityLog::record($a, 'gov.test', 'users', 1, [], [], [], 'gov-test-one');
        AdminActivityLog::record($b, 'gov.test', 'users', 2, [], [], [], 'gov-test-two');
        $byActor = AdminActivityLog::search(['actor' => (string) $a['id'], 'action' => 'gov.test']);
        $this->assertSame(1, $byActor['total']);
        $this->assertSame('gov-test-one', $byActor['items'][0]['target_label']);
        $byText = AdminActivityLog::search(['q' => 'gov-test-two']);
        $this->assertSame(1, $byText['total']);
        $this->assertSame(0, AdminActivityLog::search(['actor' => (string) $a['id'], 'from' => '2999-01-01'])['total']);
        $this->assertSame(1, AdminActivityLog::search(['actor' => (string) $a['id'], 'from' => date('Y-m-d', time() - 86400), 'to' => date('Y-m-d', time() + 86400)])['total']);
        $this->assertCount(2, AdminActivityLog::exportRows(['action' => 'gov.test']) );
    }

    public function testCsvCellBlocksFormulaInjection(): void
    {
        $this->assertSame("'=HYPERLINK(\"x\")", AdminActivityLog::csvCell('=HYPERLINK("x")'));
        $this->assertSame("'+1", AdminActivityLog::csvCell('+1'));
        $this->assertSame('plain', AdminActivityLog::csvCell('plain'));
        $this->assertSame('', AdminActivityLog::csvCell(null));
    }

    public function testGenericFallbackRecordsOnlyWhenNothingExplicitWasLogged(): void
    {
        $u = $this->makeUser('admin');
        AdminActivityLog::resetCache();
        $n = (int) $this->db->query("SELECT COUNT(*) c FROM admin_activity_log WHERE action = 'admin.request' AND actor_id = ?", [$u['id']])[0]['c'];
        AdminActivityLog::recordGenericIfNone($u['id'], 'POST', '/api/admin/faq', 500); // فشل = مايتسجلش
        AdminActivityLog::recordGenericIfNone($u['id'], 'POST', '/api/admin/faq', 200, ['question']);
        $this->assertSame($n + 1, (int) $this->db->query("SELECT COUNT(*) c FROM admin_activity_log WHERE action = 'admin.request' AND actor_id = ?", [$u['id']])[0]['c']);
        // بعد تسجيل صريح في نفس الطلب: مفيش تكرار
        AdminActivityLog::record($u, 'gov.test');
        AdminActivityLog::recordGenericIfNone($u['id'], 'POST', '/api/admin/faq', 200);
        $this->assertSame($n + 1, (int) $this->db->query("SELECT COUNT(*) c FROM admin_activity_log WHERE action = 'admin.request' AND actor_id = ?", [$u['id']])[0]['c']);
    }

    // ------------------------------------------------------------------ مراجعة الأدوار والتنزيل

    public function testAdminsListShowsCreatedByLastLoginAnd2fa(): void
    {
        $owner = $this->makeUser('super_admin', true);
        $target = $this->makeUser('admin', false);
        $this->db->query('UPDATE users SET last_login = NOW() WHERE id = ?', [$target['id']]);
        AdminActivityLog::record($owner, 'account.role_changed', 'users', $target['id'], ['role' => 'manager'], ['role' => 'admin'], [], $target['email']);
        $byId = [];
        foreach (AdminRoleReview::admins() as $a) {
            $byId[$a['id']] = $a;
        }
        $this->assertSame($owner['email'], $byId[$target['id']]['created_by']);
        $this->assertFalse($byId[$target['id']]['two_factor']);
        $this->assertTrue($byId[$owner['id']]['two_factor']);
        $this->assertNotEmpty($byId[$target['id']]['last_login']);
        $this->assertNotEmpty($byId[$target['id']]['created_at']);
        $this->assertNull($byId[$owner['id']]['created_by']);
    }

    public function testDemoteRequiresSuperAdmin(): void
    {
        $plain = $this->makeUser('admin');
        $target = $this->makeUser('admin');
        $r = AdminRoleReview::demote($plain, $target['id'], $this->pw);
        $this->assertFalse($r['ok']);
        $this->assertSame(403, $r['code']);
        $this->assertSame('admin', $this->roleOf($target['id']));
        $this->assertNotEmpty($this->logRows('role.demote_failed'));
    }

    public function testDemoteWithWrongPasswordIsRejectedAndLogged(): void
    {
        $actor = $this->makeUser('super_admin');
        $target = $this->makeUser('admin');
        $r = AdminRoleReview::demote($actor, $target['id'], 'nope');
        $this->assertFalse($r['ok']);
        $this->assertSame('admin', $this->roleOf($target['id']));
        $this->assertStringContainsString('bad_password', (string) $this->logRows('role.demote_failed')[0]['meta_json']);
        $this->assertFalse(AdminRoleReview::demote($actor, $target['id'], '')['ok']);
    }

    public function testDemoteLocksAfterRepeatedBadPasswords(): void
    {
        $actor = $this->makeUser('super_admin');
        $target = $this->makeUser('admin');
        for ($i = 0; $i < AdminRoleReview::MAX_BAD_PASSWORDS; $i++) {
            AdminRoleReview::demote($actor, $target['id'], 'wrong' . $i);
        }
        $r = AdminRoleReview::demote($actor, $target['id'], $this->pw); // الباسورد الصح بعد القفل
        $this->assertFalse($r['ok']);
        $this->assertSame(429, $r['code']);
        $this->assertSame('admin', $this->roleOf($target['id']));
    }

    public function testDemoteSucceedsAndLogsBeforeAfterAndCleansStaffRow(): void
    {
        $actor = $this->makeUser('super_admin');
        $target = $this->makeUser('admin');
        $this->db->query("INSERT INTO admin_staff (user_id, staff_role, extra_permissions, created_by) VALUES (?, 'finance', '[]', ?)", [$target['id'], $actor['id']]);
        $r = AdminRoleReview::demote($actor, $target['id'], $this->pw);
        $this->assertTrue($r['ok'], json_encode($r));
        $this->assertSame('manager', $this->roleOf($target['id']));
        $this->assertSame([], $this->db->query('SELECT 1 FROM admin_staff WHERE user_id = ?', [$target['id']]));
        $row = $this->logRows('role.demoted')[0];
        $this->assertSame('admin', json_decode($row['before_json'], true)['role']);
        $this->assertSame('manager', json_decode($row['after_json'], true)['role']);
        $this->assertSame((int) $actor['id'], (int) $row['actor_id']);
        $this->assertStringNotContainsString($this->pw, json_encode($row));
    }

    public function testDemoteRefusesSelfPrimaryOwnerAndNonAdminTargets(): void
    {
        $actor = $this->makeUser('super_admin');
        $other = $this->makeUser('super_admin');
        $plain = $this->makeUser('manager');
        $this->assertSame(403, AdminRoleReview::demote($actor, $actor['id'], $this->pw)['code']);
        $this->assertSame(404, AdminRoleReview::demote($actor, $plain['id'], $this->pw)['code']);
        $this->setPrimaryOwner($other['id']);
        $r = AdminRoleReview::demote($actor, $other['id'], $this->pw);
        $this->assertFalse($r['ok']);
        $this->assertSame('super_admin', $this->roleOf($other['id']));
        $this->setPrimaryOwner(-1);
        // دور الأدمن بيتقرا من القاعدة مش من الجلسة: جلسة قديمة بدور super_admin لمستخدم اتنزّل = مرفوض
        $this->db->query("UPDATE users SET role = 'manager' WHERE id = ?", [$actor['id']]);
        $this->assertSame(403, AdminRoleReview::demote($actor, $other['id'], $this->pw)['code']);
        $this->assertSame('super_admin', $this->roleOf($other['id']));
    }

    public function testDemoteAnotherSuperAdminWorksWhileTwoExist(): void
    {
        $actor = $this->makeUser('super_admin');
        $other = $this->makeUser('super_admin');
        $this->assertTrue(AdminRoleReview::demote($actor, $other['id'], $this->pw)['ok']);
        $this->assertSame('manager', $this->roleOf($other['id']));
        $this->assertSame('super_admin', $this->roleOf($actor['id']));
    }

    // ------------------------------------------------------------------ تنبيه المالك

    public function testDiffDetectsNewAdminsAndRaisesOnly(): void
    {
        $current = [
            ['id' => 1, 'email' => 'a@x', 'role' => 'super_admin'],
            ['id' => 2, 'email' => 'b@x', 'role' => 'admin'],       // جديد
            ['id' => 3, 'email' => 'c@x', 'role' => 'super_admin'], // اترفع
            ['id' => 4, 'email' => 'd@x', 'role' => 'admin'],       // زي ما هو
            ['id' => 5, 'email' => 'e@x', 'role' => 'admin'],       // اتنزل من super_admin = مش تنبيه
        ];
        $changes = AdminRoleReview::diff(['1' => 'super_admin', '3' => 'admin', '4' => 'admin', '5' => 'super_admin'], $current);
        $this->assertSame([2, 3], array_column($changes, 'id'));
        $this->assertNull($changes[0]['from']);
        $this->assertSame('admin', $changes[1]['from']);
    }

    public function testScanSeedsSilentlyThenAlertsOnNewAdminAndRaise(): void
    {
        $sent = [];
        $sender = function ($subject, $html, $text) use (&$sent) {
            $sent[] = $text;
            return ['sent' => true];
        };
        $first = AdminRoleReview::scanAndAlert($sender);
        $this->assertTrue($first['seeded']);
        $this->assertSame([], $sent);

        $this->assertSame([], AdminRoleReview::scanAndAlert($sender)['changes']);

        $new = $this->makeUser('admin');
        $r = AdminRoleReview::scanAndAlert($sender);
        $this->assertTrue($r['sent']);
        $this->assertCount(1, $sent);
        $this->assertStringContainsString($new['email'], $sent[0]);
        $this->assertSame([], AdminRoleReview::scanAndAlert($sender)['changes'], 'نفس التغيير مايتبلّغش مرتين');

        $this->db->query("UPDATE users SET role = 'super_admin' WHERE id = ?", [$new['id']]);
        $r = AdminRoleReview::scanAndAlert($sender);
        $this->assertCount(2, $sent);
        $this->assertSame('admin', $r['changes'][0]['from']);
        $this->assertSame('super_admin', $r['changes'][0]['role']);
    }

    public function testFailedDeliveryKeepsTheChangePendingForRetry(): void
    {
        AdminRoleReview::scanAndAlert(fn () => ['sent' => true]);
        $new = $this->makeUser('admin');
        $this->assertFalse(AdminRoleReview::scanAndAlert(fn () => ['sent' => false])['sent']);
        $r = AdminRoleReview::scanAndAlert(fn () => ['sent' => true]);
        $this->assertTrue($r['sent']);
        $this->assertContains($new['id'], array_column($r['changes'], 'id'));
    }

    public function testHealthWarnsWhenAnAdminHasNo2fa(): void
    {
        $bad = $this->makeUser('admin', false);
        $section = (new PlatformHealthService())->adminSecurity();
        $check = $section['checks'][0];
        $this->assertSame('admin_2fa', $check['key']);
        $this->assertSame('warn', $check['status']);
        $this->assertStringContainsString($bad['email'], $check['message']);
        $this->assertNotEmpty($check['action']);
        $this->assertContains($bad['email'], array_column(AdminRoleReview::without2fa(), 'email'));
    }

    // ------------------------------------------------------------------ تحديثات قاعدة البيانات

    public function testHeldMigrationFilesAreNeverAutoApplied(): void
    {
        $this->assertTrue(SchemaUpdater::isHeld('RUN_AFTER_REVIEW_pricing_v4_phase2_activate.sql'));
        $this->assertTrue(SchemaUpdater::isHeld('run_after_review_x.sql'));
        $this->assertFalse(SchemaUpdater::isHeld('2026_11_09_000010_admin_activity_log.sql'));
        $u = new SchemaUpdater();
        // ROOT_PATH ممكن يتغير في اختبارات تانية: نثبّت فولدر الملفات الحقيقي
        $dir = new ReflectionProperty(SchemaUpdater::class, 'dir');
        $dir->setAccessible(true);
        $dir->setValue($u, dirname(__DIR__, 2) . '/database/migrations');
        foreach ($u->status()['files'] as $f) {
            $this->assertStringStartsNotWith('RUN_AFTER_REVIEW_', $f['file']);
        }
        $dry = $u->dryRun();
        foreach ($dry['files'] as $f) {
            $this->assertStringStartsNotWith('RUN_AFTER_REVIEW_', $f['file']);
        }
        $this->assertContains('RUN_AFTER_REVIEW_pricing_v4_phase2_activate.sql', $dry['held']);
    }

    public function testDryRunListsPendingStatementsWithoutChangingTheDatabase(): void
    {
        $before = $this->db->query('SELECT COUNT(*) c FROM schema_migrations')[0]['c'] ?? null;
        $dry = (new SchemaUpdater())->dryRun();
        $after = $this->db->query('SELECT COUNT(*) c FROM schema_migrations')[0]['c'] ?? null;
        $this->assertSame($before, $after);
        $this->assertSame(count($dry['files']), $dry['pending_files']);
        foreach ($dry['files'] as $f) {
            $this->assertNotEmpty($f['statements'], $f['file']);
            foreach ($f['statements'] as $s) {
                $this->assertContains($s['action'], ['run', 'skip']);
                $this->assertNotSame('', $s['sql']);
            }
        }
    }

    public function testGuardBlocksWhenBackupFailsAndDoesNotApply(): void
    {
        $actor = $this->makeUser('super_admin');
        $applied = 0;
        $r = SchemaApplyGuard::run($actor, false, fn () => ['ok' => false, 'error' => 'disk full'], function () use (&$applied) {
            $applied++;
            return ['files' => [], 'errors' => 0];
        });
        $this->assertFalse($r['ok']);
        $this->assertTrue($r['backup_failed']);
        $this->assertSame(0, $applied);
        $this->assertStringContainsString('النسخة الاحتياطية فشلت', $r['error']);
        $this->assertStringContainsString('disk full', $r['error']);
        $this->assertNotEmpty($this->logRows('migrations.blocked'));
    }

    public function testGuardAppliesAfterSuccessfulBackupAndLogsTheBackupFile(): void
    {
        $actor = $this->makeUser('super_admin');
        $order = [];
        $r = SchemaApplyGuard::run($actor, false, function () use (&$order) {
            $order[] = 'backup';
            return ['ok' => true, 'file' => 'db-test.sql.gz', 'size' => 123];
        }, function () use (&$order) {
            $order[] = 'apply';
            return ['files' => [['file' => 'x.sql']], 'enums' => [], 'data' => [], 'errors' => 0];
        });
        $this->assertTrue($r['ok']);
        $this->assertSame(['backup', 'apply'], $order);
        $meta = json_decode($this->logRows('migrations.applied')[0]['meta_json'], true);
        $this->assertSame('db-test.sql.gz', $meta['backup_file']);
        $this->assertSame(['x.sql'], $meta['files']);
        $this->assertFalse($meta['override_without_backup']);
    }

    public function testOverrideWithoutBackupIsOwnerOnlyAndExplicit(): void
    {
        $owner = $this->makeUser('super_admin');
        $admin = $this->makeUser('admin');
        $fail = fn () => ['ok' => false, 'error' => 'no mysqldump'];
        $ran = 0;
        $apply = function () use (&$ran) {
            $ran++;
            return ['files' => [], 'errors' => 0];
        };
        $this->assertSame(403, SchemaApplyGuard::run($admin, true, $fail, $apply)['code']);
        $this->assertSame(0, $ran);
        $r = SchemaApplyGuard::run($owner, true, $fail, $apply);
        $this->assertTrue($r['ok']);
        $this->assertSame(1, $ran);
        $this->assertTrue(json_decode($this->logRows('migrations.applied')[0]['meta_json'], true)['override_without_backup']);
    }

    public function testBackupExceptionIsTreatedAsFailure(): void
    {
        $actor = $this->makeUser('super_admin');
        $r = SchemaApplyGuard::run($actor, false, function () {
            throw new RuntimeException('boom');
        }, fn () => ['files' => [], 'errors' => 0]);
        $this->assertFalse($r['ok']);
        $this->assertTrue($r['backup_failed']);
    }

    // ------------------------------------------------------------------ الصلاحيات الدقيقة

    public function testGovernanceRoutesAreGatedByStaffRole(): void
    {
        $this->assertSame('audit.view', AdminAccess::requiredFor('GET', '/admin/activity-log'));
        $this->assertSame('team.view', AdminAccess::requiredFor('GET', '/admin/role-review'));
        $this->assertSame('audit.view', AdminAccess::requiredFor('GET', '/api/admin/governance/activity'));
        $this->assertSame('audit.view', AdminAccess::requiredFor('GET', '/api/admin/governance/activity/export'));
        $this->assertSame('team.view', AdminAccess::requiredFor('GET', '/api/admin/governance/roles'));
        $this->assertSame('team.manage', AdminAccess::requiredFor('POST', '/api/admin/governance/roles/5/demote'));
        $this->assertSame('settings.manage', AdminAccess::requiredFor('GET', '/api/admin/insights/health/schema-dry-run'));

        $own = $this->makeUser('super_admin');
        $adm = $this->makeUser('admin');          // من غير سجل = سلوك قديم
        $ana = $this->makeUser('admin');          // قراءة فقط
        $sup = $this->makeUser('admin');          // دعم
        $fin = $this->makeUser('admin');          // مالية
        foreach ([[$ana, 'analyst'], [$sup, 'support'], [$fin, 'finance']] as [$u, $role]) {
            $this->db->query("INSERT INTO admin_staff (user_id, staff_role, extra_permissions, created_by) VALUES (?, ?, '[]', ?)", [$u['id'], $role, $own['id']]);
        }
        AdminAccess::resetCache();

        $this->assertTrue(AdminAccess::can($own, 'team.manage'));
        $this->assertTrue(AdminAccess::can($adm, 'audit.view'), 'الأدمن القديم يفضل يشوف السجل');
        $this->assertTrue(AdminAccess::can($adm, 'settings.manage'), 'الأدمن القديم يفضل يطبّق التحديثات');
        $this->assertFalse(AdminAccess::can($adm, 'team.manage'), 'التنزيل للمالك بس');
        $this->assertTrue(AdminAccess::can($ana, 'audit.view'));
        $this->assertFalse(AdminAccess::can($ana, 'team.manage'));
        $this->assertFalse(AdminAccess::can($ana, 'settings.manage'));
        $this->assertFalse(AdminAccess::can($sup, 'audit.view'));
        $this->assertFalse(AdminAccess::can($sup, 'team.manage'));
        $this->assertFalse(AdminAccess::can($fin, 'team.manage'));
        $this->assertFalse(AdminAccess::can($fin, 'settings.manage'));
    }

    public function testReadOnlyRoleCannotReachAnyWriteRoute(): void
    {
        $own = $this->makeUser('super_admin');
        $ana = $this->makeUser('admin');
        $this->db->query("INSERT INTO admin_staff (user_id, staff_role, extra_permissions, created_by) VALUES (?, 'analyst', '[]', ?)", [$ana['id'], $own['id']]);
        AdminAccess::resetCache();
        $writes = [
            ['POST', '/api/admin/governance/roles/9/demote'], ['POST', '/api/admin/insights/health/apply-schema'], ['PUT', '/api/admin/users/9'],
            ['POST', '/api/admin/users/9/suspend'], ['DELETE', '/api/admin/users/9'], ['POST', '/api/admin/users/9/impersonate'],
            ['POST', '/api/admin/users/9/grant-plan'], ['PUT', '/api/admin/system-settings'], ['POST', '/api/admin/insights/accounts/9/password'],
            ['POST', '/api/admin/ops/team/9/role'], ['POST', '/api/admin/wallet/9/approve'],
        ];
        foreach ($writes as [$m, $p]) {
            $perm = AdminAccess::requiredFor($m, $p);
            if ($perm === 'users.view') {
                continue; // الصلاحية الفعلية جوه الكنترولر (AdminAccountsController::allowed)
            }
            $this->assertFalse(AdminAccess::can($ana, (string) $perm), "$m $p ($perm)");
        }
    }

    // ------------------------------------------------------------------ الكنترولر (CSRF + باسورد)

    private function controller(array $user, array $data): AdminGovernanceController
    {
        $c = new AdminGovernanceController();
        foreach (['authenticated' => true, 'user' => $user, 'data' => $data] as $prop => $value) {
            $r = new ReflectionProperty(Controller::class, $prop);
            $r->setAccessible(true);
            $r->setValue($c, $value);
        }
        return $c;
    }

    public function testDemoteEndpointRejectsMissingCsrfThenSucceedsWithToken(): void
    {
        $actor = $this->makeUser('super_admin');
        $target = $this->makeUser('admin');
        unset($_SERVER['HTTP_X_CSRF_TOKEN'], $_POST['csrf_token'], $_GET['csrf_token'], $_REQUEST['csrf_token']);
        $res = $this->controller($actor, ['password' => $this->pw])->demote(['id' => $target['id']]);
        $this->assertSame(419, $res['code']);
        $this->assertSame('admin', $this->roleOf($target['id']));

        $res = $this->controller($actor, ['password' => 'wrong', 'csrf_token' => Csrf::token()])->demote(['id' => $target['id']]);
        $this->assertFalse($res['success']);
        $this->assertSame('admin', $this->roleOf($target['id']));

        $res = $this->controller($actor, ['password' => $this->pw, 'csrf_token' => Csrf::token()])->demote(['id' => $target['id']]);
        $this->assertTrue($res['success'], json_encode($res));
        $this->assertSame('manager', $this->roleOf($target['id']));
    }

    public function testRolesEndpointExposesDemoteOnlyToSuperAdmin(): void
    {
        $owner = $this->makeUser('super_admin');
        $admin = $this->makeUser('admin');
        $this->assertTrue($this->controller($owner, [])->roles()['data']['can_demote']);
        $this->assertFalse($this->controller($admin, [])->roles()['data']['can_demote']);
    }

    public function testActivityEndpointReturnsParsedBeforeAfterWithoutUserAgent(): void
    {
        $actor = $this->makeUser('super_admin');
        AdminActivityLog::record($actor, 'gov.test', 'users', 5, ['role' => 'manager'], ['role' => 'admin'], [], 'gov-test-x');
        $res = $this->controller($actor, ['action' => 'gov.test'])->activity();
        $this->assertTrue($res['success']);
        $item = $res['data']['items'][0];
        $this->assertSame(['role' => 'manager'], $item['before']);
        $this->assertSame(['role' => 'admin'], $item['after']);
        $this->assertArrayNotHasKey('user_agent', $item);
        $this->assertArrayNotHasKey('before_json', $item);
    }
}
