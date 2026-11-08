<?php

/**
 * فشل الأتمتة والتسلسلات في الـCRM لازم يظهر لصاحب الحساب (إشعار)، مش يتسجل في اللوج بس:
 * - قاعدة أتمتة فيها إجراء فاشل => إشعار + باقي القواعد تكمّل.
 * - خطوة تسلسل فاشلة => التسلسل يتوقف (paused) + إشعار، وما يوقفش باقي التسلسلات.
 * - القاعدة بحدث/إجراء مش مدعوم بتترفض وقت الحفظ.
 * - assign_owner مبيعيّنش مسؤول من خارج فريق الحساب.
 */

use PHPUnit\Framework\TestCase;

final class CrmAutomationFailureVisibilityTest extends TestCase
{
    private const OWNER = 998610;
    private const OTHER = 998611;

    private PDO $pdo;

    protected function setUp(): void
    {
        try {
            $this->pdo = Database::getInstance()->getConnection();
            foreach (['crm_automation_rules', 'crm_sequences', 'crm_sequence_enrollments', 'notifications', 'crm_contacts', 'crm_leads'] as $t) {
                if (!$this->pdo->query("SHOW TABLES LIKE '{$t}'")->fetchAll()) {
                    $this->markTestSkipped("جدول {$t} غير متاح");
                }
            }
        } catch (Throwable $e) {
            $this->markTestSkipped('DB غير متاحة');
        }
        $this->cleanup();
        foreach ([self::OWNER, self::OTHER] as $id) {
            $this->pdo->exec("INSERT INTO users (id, email, password, company_name, created_at)
                              VALUES ({$id}, 'crm-fail-{$id}@tourfecto.test', 'x', 'CRM failure test', NOW())
                              ON DUPLICATE KEY UPDATE email = email");
        }
    }

    protected function tearDown(): void
    {
        if (isset($this->pdo)) {
            $this->cleanup();
        }
    }

    private function cleanup(): void
    {
        $ids = self::OWNER . ',' . self::OTHER;
        $this->pdo->exec('SET FOREIGN_KEY_CHECKS=0');
        $this->pdo->exec("DELETE FROM crm_sequence_enrollments WHERE user_id IN ({$ids})");
        $this->pdo->exec("DELETE FROM crm_sequences WHERE user_id IN ({$ids})");
        $this->pdo->exec("DELETE FROM crm_automation_rules WHERE user_id IN ({$ids})");
        $this->pdo->exec("DELETE FROM notifications WHERE user_id IN ({$ids})");
        $this->pdo->exec("DELETE FROM crm_leads WHERE contact_id IN (SELECT id FROM crm_contacts WHERE user_id IN ({$ids}))");
        $this->pdo->exec("DELETE FROM crm_contacts WHERE user_id IN ({$ids})");
        $this->pdo->exec("DELETE FROM users WHERE id IN ({$ids})");
        $this->pdo->exec('SET FOREIGN_KEY_CHECKS=1');
    }

    private function notifications(string $type): array
    {
        $q = $this->pdo->prepare('SELECT title, body FROM notifications WHERE user_id = ? AND type = ?');
        $q->execute([self::OWNER, $type]);
        return $q->fetchAll(PDO::FETCH_ASSOC);
    }

    private function rule(string $name, array $actions): void
    {
        $this->pdo->prepare("INSERT INTO crm_automation_rules (user_id, name, trigger_event, conditions, actions, is_active)
                             VALUES (?, ?, 'lead.created', '[]', ?, 1)")
            ->execute([self::OWNER, $name, json_encode($actions)]);
    }

    public function testFailedActionNotifiesOwnerAndOtherRulesStillRun(): void
    {
        $this->rule('قاعدة بايظة', [['type' => 'bogus_action']]);
        $this->rule('قاعدة سليمة', [['type' => 'notify_user', 'title' => 'سليمة اشتغلت']]);

        (new CrmAutomationService())->trigger('lead.created', self::OWNER, ['lead_id' => 1, 'contact_id' => 1]);

        $failed = $this->notifications('crm_automation_failed');
        $this->assertCount(1, $failed);
        $this->assertStringContainsString('قاعدة بايظة', $failed[0]['title']);
        $this->assertCount(1, $this->notifications('crm_automation'), 'القاعدة السليمة لازم تكمّل');
    }

    public function testRuleWithUnsupportedEventOrActionIsRejectedAtSave(): void
    {
        $svc = new CrmAutomationService();
        foreach ([
            ['name' => 'x', 'trigger_event' => 'nope.event', 'actions' => [['type' => 'notify_user']]],
            ['name' => 'x', 'trigger_event' => 'lead.created', 'actions' => [['type' => 'send_money']]],
            ['name' => 'x', 'trigger_event' => 'lead.created', 'actions' => ['notify_user']],
        ] as $bad) {
            try {
                $svc->create(self::OWNER, $bad);
                $this->fail('كان لازم القاعدة تترفض');
            } catch (Exception $e) {
                $this->assertSame(422, $e->getCode());
            }
        }
        $ok = $svc->create(self::OWNER, ['name' => 'ok', 'trigger_event' => 'lead.created', 'actions' => [['type' => 'notify_user']]]);
        $this->assertGreaterThan(0, (int) $ok->getAttribute('id'));
    }

    public function testFailedSequenceStepPausesEnrollmentAndNotifies(): void
    {
        $this->pdo->prepare("INSERT INTO crm_contacts (user_id, name) VALUES (?, 'Sara')")->execute([self::OWNER]);
        $contactId = (int) $this->pdo->lastInsertId();
        $this->pdo->prepare("INSERT INTO crm_sequences (user_id, name, steps, is_active) VALUES (?, 'seq', ?, 1)")
            ->execute([self::OWNER, json_encode([['type' => 'bogus_step']])]);
        $seqId = (int) $this->pdo->lastInsertId();
        $this->pdo->prepare("INSERT INTO crm_sequence_enrollments (user_id, sequence_id, related_type, related_id, current_step, next_run_at, status)
                             VALUES (?, ?, 'contact', ?, 0, NOW() - INTERVAL 1 MINUTE, 'active')")
            ->execute([self::OWNER, $seqId, $contactId]);
        $enrollmentId = (int) $this->pdo->lastInsertId();

        $svc = new CrmSequenceService();
        $enrollment = (new CrmSequenceEnrollment())->findOwned(self::OWNER, $enrollmentId);
        $this->assertSame([], $svc->processEnrollment(self::OWNER, $enrollment));

        $status = $this->pdo->query("SELECT status FROM crm_sequence_enrollments WHERE id = {$enrollmentId}")->fetchColumn();
        $this->assertSame('paused', $status);
        $this->assertCount(1, $this->notifications('crm_sequence_failed'));
    }

    public function testAssignOwnerActionRefusesUserOutsideTenant(): void
    {
        $this->pdo->prepare("INSERT INTO crm_contacts (user_id, name) VALUES (?, 'Sara')")->execute([self::OWNER]);
        $contactId = (int) $this->pdo->lastInsertId();
        $this->pdo->prepare('INSERT INTO crm_leads (contact_id, owner_user_id) VALUES (?, ?)')->execute([$contactId, self::OWNER]);
        $leadId = (int) $this->pdo->lastInsertId();
        $this->rule('assign', [['type' => 'assign_owner', 'owner_user_id' => self::OTHER]]);

        (new CrmAutomationService())->trigger('lead.created', self::OWNER, ['lead_id' => $leadId, 'contact_id' => $contactId]);

        $owner = (int) $this->pdo->query("SELECT owner_user_id FROM crm_leads WHERE id = {$leadId}")->fetchColumn();
        $this->assertSame(self::OWNER, $owner);
        $this->assertCount(1, $this->notifications('crm_automation_failed'));
    }
}
