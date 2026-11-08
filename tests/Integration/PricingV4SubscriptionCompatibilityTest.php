<?php

use PHPUnit\Framework\TestCase;

/** Real wallet/subscription persistence after the catalog migration, without gateway or provider calls. */
final class PricingV4SubscriptionCompatibilityTest extends TestCase
{
    private const UID = 999953;
    private PDO $pdo;

    protected function setUp(): void
    {
        $this->pdo = Database::getInstance()->getConnection();
        $this->assertSame(TOURFECTO_TEST_DB, $this->pdo->query('SELECT DATABASE()')->fetchColumn());
        $this->clean();
        $statement = $this->pdo->prepare("INSERT INTO users(id,company_name,email,password_hash,status,created_at,updated_at) VALUES (?,'Catalog regression','catalog-v4@tourfecto.test','unused','active',NOW(),NOW())");
        $statement->execute([self::UID]);
    }

    protected function tearDown(): void { if (isset($this->pdo)) $this->clean(); }

    private function clean(): void
    {
        foreach (['invoices', 'payment_transactions', 'wallet_transactions', 'subscriptions', 'users'] as $table) {
            $column = $table === 'users' ? 'id' : 'user_id';
            $this->pdo->exec('DELETE FROM `' . $table . '` WHERE `' . $column . '`=' . self::UID);
        }
    }

    private function persistedSubscription(Subscription $subscription): array
    {
        $statement = $this->pdo->prepare('SELECT plan_id,plan_name,price FROM subscriptions WHERE id=? AND user_id=?');
        $statement->execute([(int) $subscription->getAttribute('id'), self::UID]);
        $row = $statement->fetch(PDO::FETCH_ASSOC);
        $this->assertIsArray($row);
        return $row;
    }

    public function testV4ContentPlanCanBePaidFromTheWalletWithoutChangingItsCatalogPrice(): void
    {
        $plan = $this->pdo->query("SELECT id,price,currency,is_active FROM subscription_plans WHERE plan_code='content-lite_monthly'")->fetch(PDO::FETCH_ASSOC);
        $this->assertIsArray($plan);
        $this->assertSame(1, (int) $plan['is_active']);
        $price = (float) $plan['price'];
        $wallet = new WalletService();
        $this->assertTrue($wallet->applyCardTopUp(self::UID, $price + 50, 'USD', 'cs_test_catalog_v4_' . bin2hex(random_bytes(6)))['success']);
        $result = $wallet->subscribeWithBalance(self::UID, 'content-lite', 'monthly');
        $this->assertTrue($result['success'], $result['error'] ?? 'Subscription failed');
        $subscription = $result['subscription'];
        $this->assertSame('content-lite', $subscription->getAttribute('plan_name'));
        $stored = $this->persistedSubscription($subscription);
        $this->assertSame('content-lite', $stored['plan_name']);
        $this->assertSame((int) $plan['id'], (int) $stored['plan_id']);
        $this->assertEqualsWithDelta($price, (float) $stored['price'], 0.00001);
        $this->assertEqualsWithDelta($price, (float) $subscription->getAttribute('price'), 0.00001);
        $this->assertEqualsWithDelta(50, $wallet->getBalance(self::UID), 0.00001);
        $invoice = $this->pdo->query('SELECT status,amount FROM invoices WHERE user_id=' . self::UID . ' ORDER BY id DESC LIMIT 1')->fetch(PDO::FETCH_ASSOC);
        $this->assertSame('paid', $invoice['status']);
        $this->assertEqualsWithDelta($price, (float) $invoice['amount'], 0.00001);
        $this->assertSame($plan, $this->pdo->query("SELECT id,price,currency,is_active FROM subscription_plans WHERE plan_code='content-lite_monthly'")->fetch(PDO::FETCH_ASSOC));
    }

    public function testLegacyPlanStillRetainsItsExactKeyAndBillingReference(): void
    {
        $plan = $this->pdo->query("SELECT id,price FROM subscription_plans WHERE plan_code='starter_monthly'")->fetch(PDO::FETCH_ASSOC);
        $subscription = Subscription::createSubscription(self::UID, 'starter', 'monthly');
        $this->assertNotNull($subscription);
        $this->assertSame('starter', $subscription->getAttribute('plan_name'));
        $stored = $this->persistedSubscription($subscription);
        $this->assertSame('starter', $stored['plan_name']);
        $this->assertSame((int) $plan['id'], (int) $stored['plan_id']);
        $this->assertEqualsWithDelta((float) $plan['price'], (float) $stored['price'], 0.00001);
        $this->assertEqualsWithDelta((float) $plan['price'], (float) $subscription->getAttribute('price'), 0.00001);
    }

    public function testPhaseTwoPlansRemainClosedAndCannotConsumeWalletFunds(): void
    {
        $wallet = new WalletService();
        $this->assertTrue($wallet->applyCardTopUp(self::UID, 10000, 'USD', 'cs_test_closed_v4_' . bin2hex(random_bytes(6)))['success']);
        $codes = ['chat-lite', 'chat-pro', 'chat-max', 'ads-lite', 'ads-pro', 'ads-max'];
        foreach ($codes as $code) {
            foreach (['monthly', 'yearly'] as $cycle) {
                $statement = $this->pdo->prepare('SELECT is_active FROM subscription_plans WHERE plan_code=?');
                $statement->execute([$code . '_' . $cycle]);
                $this->assertSame(0, (int) $statement->fetchColumn(), $code . '_' . $cycle);
                $this->assertNull(Subscription::createSubscription(self::UID, $code, $cycle), $code);
                $result = $wallet->subscribeWithBalance(self::UID, $code, $cycle);
                $this->assertFalse($result['success'], $code);
            }
        }
        $this->assertEqualsWithDelta(10000, $wallet->getBalance(self::UID), 0.00001);
        $this->assertSame(0, (int) $this->pdo->query('SELECT COUNT(*) FROM subscriptions WHERE user_id=' . self::UID)->fetchColumn());
    }
}
