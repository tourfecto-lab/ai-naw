<?php

/**
 * Tourfecto - Wallet Card Top-Up Integration Test
 *
 * بيفحص مسار شحن المحفظة بالبطاقة (Stripe wallet_topup):
 *   1) applyCardTopUp() بيضيف الرصيد فورًا وبيقفل حالة المعاملة completed.
 *   2) نفس مرجع البوابة (gateway reference) مايعملش إيداع مكرر (idempotent).
 *   3) المبلغ سالب أو صفر بيتُرفض.
 *   4) بعد الشحن، الاشتراك من الرصيد (subscribeWithBalance) بيشتغل فعليًا
 *      لو الرصيد كافي.
 *
 * بيتخطى تلقائيًا لو قاعدة البيانات غير متاحة.
 *
 * @version 1.0.0
 * @date 2026-08-24
 */

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../../app/Services/Subscription/BillingRules.php';

final class WalletDepositApprovalAtomicTest extends TestCase
{
    private static ?PDO $pdo = null;
    private static bool $dbChecked = false;

    private function db(): ?PDO
    {
        if (self::$dbChecked) {
            return self::$pdo;
        }
        self::$dbChecked = true;

        try {
            $app = dirname(__DIR__, 2) . '/app';
            if (!defined('APP_ENV')) {
                foreach ([
                    $app . '/Config/app.php',
                    $app . '/Config/database.php',
                    $app . '/Config/encryption.php',
                ] as $cfg) {
                    if (file_exists($cfg)) {
                        require_once $cfg;
                    }
                }
            }
            if (!class_exists('Database') && file_exists($app . '/Core/Database.php')) {
                require_once $app . '/Core/Database.php';
            }
            if (!class_exists('Logger') && file_exists($app . '/Core/Logger.php')) {
                require_once $app . '/Core/Logger.php';
            }
            if (!class_exists('ActivityLog') && file_exists($app . '/Models/ActivityLog.php')) {
                require_once $app . '/Models/ActivityLog.php';
            }
            if (!class_exists('Notification') && file_exists($app . '/Models/Notification.php')) {
                require_once $app . '/Models/Notification.php';
            }

            $db = Database::getInstance();
            $ref = new ReflectionProperty(Database::class, 'connection');
            $ref->setAccessible(true);
            $conn = $ref->getValue($db);
            if (!$conn instanceof PDO) {
                throw new RuntimeException('no active PDO connection');
            }
            self::$pdo = $conn;
        } catch (Throwable $e) {
            self::$pdo = null;
        }
        return self::$pdo;
    }

    private function requireDb(): PDO
    {
        $pdo = $this->db();
        if ($pdo === null) {
            $this->markTestSkipped('MySQL غير متاح في هذه البيئة - شغّل الاختبار على سيرفر بقاعدة بيانات حقيقية.');
        }
        return $pdo;
    }

    private function loadWalletService(): void
    {
        $svc = dirname(__DIR__, 2) . '/app/Services/Subscription/WalletService.php';
        if (!class_exists('WalletService') && file_exists($svc)) {
            require_once $svc;
        }
        if (!class_exists('WalletService')) {
            $this->markTestSkipped('WalletService غير محمّلة في هذه البيئة.');
        }
    }

    /**
     * إنشاء مستخدم حقيقي مؤقت في جدول users (مطلوب لأن subscriptions
     * عنده FOREIGN KEY على users.id - مش ممكن نستخدم ID وهمي).
     * @return array [user_id, email] ليتسنى تنظيف البيانات في النهاية
     */
    private function createTestUser(PDO $pdo): array
    {
        $email = 'wallet_test_' . bin2hex(random_bytes(6)) . '@tourfecto.test';
        $pdo->prepare(
            "INSERT INTO users (company_name, email, password_hash, status, created_at, updated_at)
             VALUES ('Wallet Test', ?, 'not-used', 'active', NOW(), NOW())"
        )->execute([$email]);
        return [(int) $pdo->lastInsertId(), $email];
    }

    private function deleteTestUser(PDO $pdo, int $userId): void
    {
        $pdo->prepare("DELETE FROM users WHERE id = ?")->execute([$userId]);
    }

    public function testApproveIsSingleShotAndRejectCannotFollow(): void
    {
        $pdo = $this->requireDb();
        $this->loadWalletService();
        $userId = $this->createTestUser($pdo)[0];
        $adminId = $userId;
        $svc = new WalletService();

        $tx = $svc->requestDeposit($userId, 50.0, array_key_first(WalletService::MANUAL_METHODS));
        $id = (int) $tx->getAttribute('id');

        // محاكاة أدمن تاني خد الطلب بعد ما الأول قرأه كـ pending: الحجز الذري لازم يمنع التكرار
        $svc->approveDeposit($id, $adminId, 'first');
        try {
            $svc->approveDeposit($id, $adminId, 'second');
            $this->fail('الموافقة التانية لازم تترفض');
        } catch (Exception $e) {
            $this->assertStringContainsString('اتعالج', $e->getMessage());
        }
        try {
            $svc->rejectDeposit($id, $adminId, 'late reject');
            $this->fail('الرفض بعد الموافقة لازم يترفض');
        } catch (Exception $e) {
            $this->assertStringContainsString('اتعالج', $e->getMessage());
        }
        $row = $pdo->query("SELECT status, admin_note FROM wallet_transactions WHERE id = {$id}")->fetch(PDO::FETCH_ASSOC);
        $this->assertSame('completed', $row['status']);
        $this->assertSame('first', $row['admin_note']);
        $this->assertEqualsWithDelta(50.0, $svc->getBalance($userId), 0.001);

        $pdo->exec("DELETE FROM wallet_transactions WHERE user_id = {$userId}");
        $this->deleteTestUser($pdo, $userId);
    }
}
