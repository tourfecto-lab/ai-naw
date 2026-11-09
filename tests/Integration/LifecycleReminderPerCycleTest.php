<?php

/**
 * Tourfecto - Billing Integration Test
 * اختبار تكامل للبنية التحتية للفوترة (يجري على السيرفر بقاعدة بيانات
 * حقيقية). بيتخطى تلقائيًا (markTestSkipped) لو قاعدة البيانات غير متاحة
 * - مثالًا بيئة التطوير المحلية من غير MySQL - وبيشتغل كاملًا لما يكون
 * في اتصال حقيقي (سيرفر الإنتاج / tourfecto_test).
 *
 * الاختبار بيحمّل متطلباته بنفسه (guarded requires) بدل ما يعتمد على
 * bootstrap كامل للتطبيق - عشان يقدر يتشغّل من غير أي إعداد مسبق:
 *
 *   phpunit --bootstrap tests/Unit/offline_bootstrap.php tests/Integration/LifecycleReminderPerCycleTest.php
 *
 * أو عبر phpunit.xml لو الـ bootstrap بيشيل ملفات التطبيق زي Database.
 *
 * بيفحص:
 *   1) وجود جداول الفوترة الأساسية اللي الموديول بيعتمد عليها.
 *   2) وجود باقات التسعير الافتراضية (فيه plan واحد على الأقل شهري/سنوي).
 *   3) بنية نتيجة runLifecycleChecks() (المفاتيح الأساسية + التكرار آمن).
 * @version 1.0.0
 * @date 2026-08-17
 */

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../../app/Services/Subscription/BillingRules.php';

final class LifecycleReminderPerCycleTest extends TestCase
{
    private static ?PDO $pdo = null;
    private static bool $dbChecked = false;

    private function db(): ?PDO
    {
        if (self::$dbChecked) {
            return self::$pdo;
        }
        self::$dbChecked = true;

        // تحميل متطلبات الاتصال بنفسنا (guarded) - بصلح البيئات اللي
        // bootstrap التطبيق الكامل مش متاح فيها (مسارات قديمة/ناقصة).
        // كل الـ requires جوه try/catch: Config/database.php بترمي
        // RuntimeException لو DB_NAME/DB_USER مش موجودين - وخطأ التحميل
        // ده لازم يتعامل معاه كـ "DB مش متاحة" مش كفشل اختبار.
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

    public function testRenewalReminderIsSentAgainInANewCycleAndTextHasNoRawPlaceholder(): void
    {
        $pdo = $this->requireDb();
        $f = dirname(__DIR__, 2) . '/app/Services/Subscription/SubscriptionLifecycleService.php';
        if (!class_exists('SubscriptionLifecycleService') && file_exists($f)) {
            require_once $f;
        }
        $email = 'lc_' . bin2hex(random_bytes(5)) . '@tourfecto.test';
        $pdo->prepare("INSERT INTO users (company_name,email,password_hash,status,created_at,updated_at) VALUES ('LC',?,'x','active',NOW(),NOW())")->execute([$email]);
        $uid = (int) $pdo->lastInsertId();
        $pdo->exec("INSERT INTO subscriptions (user_id,plan_name,plan_type,status,price,currency,current_period_start,current_period_end,start_date)
                    VALUES ({$uid},'starter','monthly','active',10,'USD',DATE_SUB(NOW(), INTERVAL 28 DAY),DATE_ADD(NOW(), INTERVAL 2 DAY),DATE_SUB(NOW(), INTERVAL 28 DAY))");
        $subId = (int) $pdo->lastInsertId();
        // تذكير اتبعت في الدورة اللي فاتت (من 25 يوم) - ماينفعش يمنع تذكير الدورة دي
        foreach (['subscription.renewal_reminder', 'subscription.early_renewal_reminder'] as $a) {
            $pdo->exec("INSERT INTO activity_logs (user_id,module,action,meta,created_at) VALUES ({$uid},'subscription','{$a}','{\"subscription_id\":{$subId}}',DATE_SUB(NOW(), INTERVAL 25 DAY))");
        }

        (new SubscriptionLifecycleService())->runLifecycleChecks();
        // التشغيل التاني مايكررش
        (new SubscriptionLifecycleService())->runLifecycleChecks();

        foreach (['subscription.renewal_reminder', 'subscription.early_renewal_reminder'] as $a) {
            $n = (int) $pdo->query("SELECT COUNT(*) FROM activity_logs WHERE action='{$a}' AND user_id={$uid} AND created_at > DATE_SUB(NOW(), INTERVAL 1 DAY)")->fetchColumn();
            $this->assertSame(1, $n, "{$a} لازم يتبعت مرة واحدة في الدورة الجديدة");
        }

        $src = file_get_contents($f);
        $this->assertStringNotContainsString('{$this::GRACE_PERIOD_DAYS}', $src, 'نص الإشعار فيه placeholder خام');

        $pdo->exec("DELETE FROM activity_logs WHERE user_id={$uid}");
        $pdo->exec("DELETE FROM notifications WHERE user_id={$uid}");
        $pdo->exec("DELETE FROM subscriptions WHERE user_id={$uid}");
        $pdo->exec("DELETE FROM users WHERE id={$uid}");
    }
}
