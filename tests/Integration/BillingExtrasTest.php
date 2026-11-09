<?php

use PHPUnit\Framework\TestCase;

/**
 * Billing extras: sequential tax invoices + VAT split, coupon abuse, proration preview/edge cases,
 * referral rewards and fraud guards, ledger CSV. Runs against the test DB.
 */
final class BillingExtrasTest extends TestCase
{
    private const U1 = 999961; // buyer / referred
    private const U2 = 999962; // referrer
    private const U3 = 999963; // other customer
    private PDO $pdo;
    private Database $db;

    protected function setUp(): void
    {
        $this->db = Database::getInstance();
        $this->pdo = $this->db->getConnection();
        $this->assertSame(TOURFECTO_TEST_DB, $this->pdo->query('SELECT DATABASE()')->fetchColumn());
        $this->clean();
        foreach ([self::U1 => 'be-buyer@buyer.test', self::U2 => 'be-referrer@referrer.test', self::U3 => 'be-other@other.test'] as $id => $email) {
            $this->pdo->prepare("INSERT INTO users(id,company_name,email,password_hash,status,created_at,updated_at) VALUES (?,?,?,'unused','active',NOW(),NOW())")->execute([$id, 'BE ' . $id, $email]);
        }
    }

    protected function tearDown(): void
    {
        if (isset($this->pdo)) {
            $this->clean();
        }
    }

    private function ids(): string
    {
        return implode(',', [self::U1, self::U2, self::U3]);
    }

    private function clean(): void
    {
        $ids = $this->ids();
        $this->pdo->exec("DELETE r FROM coupon_redemptions r JOIN coupons c ON c.id=r.coupon_id WHERE c.code LIKE 'BETEST%'");
        $this->pdo->exec("DELETE FROM coupons WHERE code LIKE 'BETEST%'");
        $this->pdo->exec("DELETE FROM coupon_redemptions WHERE user_id IN ($ids)");
        foreach (['referrals' => 'referred_user_id', 'referral_codes' => 'user_id', 'invoices' => 'user_id', 'payment_transactions' => 'user_id', 'wallet_transactions' => 'user_id', 'subscriptions' => 'user_id', 'users' => 'id'] as $t => $c) {
            $this->pdo->exec("DELETE FROM `$t` WHERE `$c` IN ($ids)");
        }
        $this->pdo->exec("DELETE FROM referrals WHERE referrer_user_id IN ($ids)");
        $this->pdo->exec("DELETE FROM wallet_payment_settings WHERE setting_key IN ('referral_reward_cents','company_name','company_tax_id')");
        $this->pdo->exec("DELETE FROM tax_rules WHERE country_code='ZZ'");
        $this->pdo->exec("DELETE FROM billing_profiles WHERE user_id IN ($ids)");
    }

    private function price(string $plan = 'content-lite'): float
    {
        return (float) SubscriptionPlan::allAsLegacyArray()[$plan]['price_monthly'];
    }

    private function fund(int $uid, float $amount): void
    {
        $this->assertTrue((new WalletService())->applyCardTopUp($uid, $amount, 'USD', 'cs_be_' . bin2hex(random_bytes(6)))['success']);
    }

    private function coupon(string $suffix, array $o = []): int
    {
        $o += ['discount_type' => 'percent', 'amount' => 50, 'max_redemptions' => null, 'per_user_limit' => 1, 'valid_from' => null, 'valid_until' => null, 'plan_codes' => null, 'first_payment_only' => 0, 'is_active' => 1];
        $this->pdo->prepare('INSERT INTO coupons (code,discount_type,amount,max_redemptions,per_user_limit,valid_from,valid_until,plan_codes,first_payment_only,is_active) VALUES (?,?,?,?,?,?,?,?,?,?)')
            ->execute(['BETEST' . $suffix, $o['discount_type'], $o['amount'], $o['max_redemptions'], $o['per_user_limit'], $o['valid_from'], $o['valid_until'], $o['plan_codes'], $o['first_payment_only'], $o['is_active']]);
        return (int) $this->pdo->lastInsertId();
    }

    private function walletBalance(int $uid): float
    {
        return (new WalletService())->getBalance($uid);
    }

    // ------------------------------------------------------------------ proration

    private function sub(float $price, string $plan, string $cycle, int $startAgoDays, int $endInDays): array
    {
        return ['price' => $price, 'plan_name' => $plan, 'plan_type' => $cycle, 'status' => 'active', 'lifecycle_status' => 'active',
            'current_period_start' => date('Y-m-d H:i:s', 1_800_000_000 - $startAgoDays * 86400), 'current_period_end' => date('Y-m-d H:i:s', 1_800_000_000 + $endInDays * 86400)];
    }

    private function plan(string $id, float $m, float $y): array
    {
        return ['id' => $id, 'price_monthly' => $m, 'price_yearly' => $y];
    }

    public function testProrationUpgradeInSameCycleChargesOnlyTheDifferenceForRemainingTime(): void
    {
        $q = ProrationCalculator::compute($this->sub(100, 'a', 'monthly', 15, 15), $this->plan('b', 300, 3000), 'monthly', 1_800_000_000);
        $this->assertSame(5000, $q['credit_cents']);
        $this->assertSame(15000, $q['new_cost_cents']);
        $this->assertSame(10000, $q['charge_cents']);
        $this->assertSame(100.0, $q['charge']);
        $this->assertSame('upgrade', $q['kind']);
        $p = ProrationCalculator::preview($q);
        $this->assertSame('50.00', $p['unused_credit']);
        $this->assertSame('100.00', $p['charge']);
        $this->assertSame(15, $p['remaining_days']);
    }

    public function testProrationDowngradeIsNeverNegativeAndNeverRefundsOrCharges(): void
    {
        $q = ProrationCalculator::compute($this->sub(300, 'b', 'monthly', 10, 20), $this->plan('a', 100, 1000), 'monthly', 1_800_000_000);
        $this->assertSame(0, $q['charge_cents']);
        $this->assertSame('downgrade', $q['kind']);
        $this->assertTrue(WalletService::isScheduledDowngrade($this->sub(300, 'b', 'monthly', 10, 20), $q, 100.0));
    }

    public function testProrationCycleChangeCreditsUnusedValueAgainstFullNewPrice(): void
    {
        $q = ProrationCalculator::compute($this->sub(100, 'a', 'monthly', 15, 15), $this->plan('a', 100, 1000), 'yearly', 1_800_000_000);
        $this->assertSame(5000, $q['credit_cents']);
        $this->assertSame(100000 - 5000, $q['charge_cents']);
        $this->assertFalse($q['preserve']);
    }

    public function testProrationEdgeCases(): void
    {
        // same plan + cycle: nothing to pay
        $same = ProrationCalculator::compute($this->sub(100, 'a', 'monthly', 5, 25), $this->plan('a', 100, 1000), 'monthly', 1_800_000_000);
        $this->assertTrue($same['same']);
        $this->assertSame(0, $same['charge_cents']);
        // period already over: no credit, no negative numbers
        $over = ProrationCalculator::compute($this->sub(100, 'a', 'monthly', 40, -10), $this->plan('b', 300, 3000), 'monthly', 1_800_000_000);
        $this->assertSame(0, $over['credit_cents']);
        $this->assertGreaterThanOrEqual(0, $over['charge_cents']);
        // zero-length period must not divide by zero
        $zero = $this->sub(100, 'a', 'monthly', 0, 0);
        $z = ProrationCalculator::compute($zero, $this->plan('b', 300, 3000), 'monthly', 1_800_000_000);
        $this->assertSame(0, $z['credit_cents']);
        // odd cents round half up, integer result
        $odd = ProrationCalculator::compute($this->sub(33.33, 'a', 'monthly', 20, 10), $this->plan('b', 99.99, 999.9), 'monthly', 1_800_000_000);
        $this->assertIsInt($odd['charge_cents']);
        $this->assertGreaterThanOrEqual(0, $odd['charge_cents']);
        $this->assertLessThanOrEqual(9999, $odd['new_cost_cents']);
        // trial / past_due / admin grant start a new full-price period
        foreach (['trialing', 'past_due'] as $st) {
            $t = ProrationCalculator::compute(['lifecycle_status' => $st] + $this->sub(100, 'a', 'monthly', 5, 25), $this->plan('b', 300, 3000), 'monthly', 1_800_000_000);
            $this->assertSame(30000, $t['charge_cents'], $st);
            $this->assertSame(0, $t['credit_cents']);
        }
        $g = ProrationCalculator::compute(['payment_gateway' => 'admin_grant'] + $this->sub(100, 'a', 'monthly', 5, 25), $this->plan('b', 300, 3000), 'monthly', 1_800_000_000);
        $this->assertSame(30000, $g['charge_cents']);
        // charge + credit always reconcile with the new cost for a cycle change
        $c = ProrationCalculator::compute($this->sub(10, 'a', 'monthly', 29, 1), $this->plan('a', 10, 100), 'yearly', 1_800_000_000);
        $this->assertSame($c['new_cost_cents'], $c['charge_cents'] + $c['credit_cents']);
    }

    public function testPreviewMatchesTheRealChargeAndNothingIsChargedTwice(): void
    {
        $price = $this->price();
        $this->fund(self::U1, $price + 50);
        $wallet = new WalletService();
        $before = $this->walletBalance(self::U1);
        $quote = WalletService::subscriptionQuote(null, SubscriptionPlan::allAsLegacyArray()['content-lite'], 'monthly');
        $key = 'idem_be_' . bin2hex(random_bytes(6));
        $r1 = $wallet->subscribeWithBalance(self::U1, 'content-lite', 'monthly', $key, null, $quote['charge']);
        $this->assertTrue($r1['success'], $r1['error'] ?? '');
        $after = $this->walletBalance(self::U1);
        $this->assertEqualsWithDelta($price, $before - $after, 0.001);
        // identical retry (double click): same state, no second charge
        $r2 = $wallet->subscribeWithBalance(self::U1, 'content-lite', 'monthly', $key, null, $quote['charge']);
        $this->assertEqualsWithDelta($after, $this->walletBalance(self::U1), 0.001);
        $this->assertSame(1, (int) $this->pdo->query('SELECT COUNT(*) FROM wallet_transactions WHERE user_id=' . self::U1 . " AND type='subscription_charge'")->fetchColumn());
        $this->assertTrue($r2['success'] ?? false);
    }

    public function testStalePreviewAmountIsRefusedBeforeAnyCharge(): void
    {
        $price = $this->price();
        $this->fund(self::U1, $price + 10);
        $before = $this->walletBalance(self::U1);
        $r = (new WalletService())->subscribeWithBalance(self::U1, 'content-lite', 'monthly', null, null, $price - 1);
        $this->assertFalse($r['success']);
        $this->assertEqualsWithDelta($before, $this->walletBalance(self::U1), 0.001);
    }

    // ------------------------------------------------------------------ invoices

    public function testInvoicesGetSequentialNumbersAndEachPaymentCreatesOne(): void
    {
        $a = InvoiceNumberer::next($this->db, 2099);
        $b = InvoiceNumberer::next($this->db, 2099);
        $this->assertMatchesRegularExpression('/^TF-2099-\d{6}$/', $a);
        $this->assertSame((int) substr($a, -6) + 1, (int) substr($b, -6));
        $this->pdo->exec("DELETE FROM billing_counters WHERE name='invoice_2099'");

        $this->fund(self::U1, $this->price() + 10);
        (new WalletService())->subscribeWithBalance(self::U1, 'content-lite', 'monthly');
        $inv = $this->pdo->query('SELECT * FROM invoices WHERE user_id=' . self::U1)->fetch(PDO::FETCH_ASSOC);
        $this->assertMatchesRegularExpression('/^TF-' . date('Y') . '-\d{6}$/', $inv['invoice_number']);
        $this->assertSame('paid', $inv['status']);
    }

    public function testVatIsIncludedInThePriceAndDefaultsToNone(): void
    {
        $svc = new TaxService();
        $none = $svc->splitInclusive(11400, 'ZZ');
        $this->assertSame(0, $none['tax_cents']);
        $this->assertSame(11400, $none['net_cents']);
        $this->db->exec("INSERT INTO tax_rules (country_code,tax_type,tax_rate_percent,is_active) VALUES ('ZZ','VAT',14,1)");
        $s = $svc->splitInclusive(11400, 'ZZ');
        $this->assertSame(10000, $s['net_cents']);
        $this->assertSame(1400, $s['tax_cents']);
        $this->assertSame(11400, $s['net_cents'] + $s['tax_cents']);
        $this->assertSame(1, $svc->splitInclusive(1, 'ZZ')['net_cents'] + $svc->splitInclusive(1, 'ZZ')['tax_cents']);

        // end to end: a customer in ZZ pays; the charge is unchanged and the invoice carries a VAT line
        $this->pdo->prepare("INSERT INTO billing_profiles (user_id, country) VALUES (?, 'ZZ')")->execute([self::U1]);
        $price = $this->price();
        $this->fund(self::U1, $price + 10);
        $before = $this->walletBalance(self::U1);
        (new WalletService())->subscribeWithBalance(self::U1, 'content-lite', 'monthly');
        $this->assertEqualsWithDelta($price, $before - $this->walletBalance(self::U1), 0.001);
        $inv = $this->pdo->query('SELECT * FROM invoices WHERE user_id=' . self::U1)->fetch(PDO::FETCH_ASSOC);
        $this->assertEqualsWithDelta($price, (float) $inv['amount'], 0.001);
        $doc = TaxInvoiceService::document($inv);
        $this->assertSame(BillingMoney::toCents($price), $doc['net_cents'] + $doc['tax_cents']);
        $this->assertGreaterThan(0, $doc['tax_cents']);
        $this->assertSame('VAT', $doc['tax_type']);
    }

    public function testTaxInvoicePageEscapesDataUsesCompanySettingsAndRespectsOwnership(): void
    {
        $this->pdo->exec("INSERT INTO wallet_payment_settings (setting_key,setting_value) VALUES ('company_name','<script>alert(1)</script> Co'),('company_tax_id','TX-77') ON DUPLICATE KEY UPDATE setting_value=VALUES(setting_value)");
        $this->fund(self::U1, $this->price() + 10);
        (new WalletService())->subscribeWithBalance(self::U1, 'content-lite', 'monthly');
        $inv = $this->pdo->query('SELECT * FROM invoices WHERE user_id=' . self::U1)->fetch(PDO::FETCH_ASSOC);
        $html = TaxInvoiceService::renderHtml(TaxInvoiceService::document($inv, ['legal_name' => '"><img src=x onerror=1>']), TaxInvoiceService::companyDetails());
        $this->assertStringNotContainsString('<script>alert', $html);
        $this->assertStringNotContainsString('<img src=x', $html);
        $this->assertStringContainsString('TX-77', $html);
        $this->assertStringContainsString($inv['invoice_number'], $html);

        $id = (int) $inv['id'];
        $this->assertNotNull(TaxInvoiceService::findForUser($id, ['id' => self::U1, 'role' => 'user']));
        $this->assertNull(TaxInvoiceService::findForUser($id, ['id' => self::U3, 'role' => 'user']), 'another customer must not read it');
        $this->assertNotNull(TaxInvoiceService::findForUser($id, ['id' => self::U3, 'role' => 'user', 'owner_user_id' => self::U1]), 'team member sees the owner invoices');
        $this->assertNotNull(TaxInvoiceService::findForUser($id, ['id' => self::U3, 'role' => 'admin']));
    }

    // ------------------------------------------------------------------ coupons

    public function testCouponAbuseIsRejectedServerSide(): void
    {
        $svc = new CouponService();
        $price = $this->price();
        $this->coupon('OFF', ['amount' => 25]);
        $this->coupon('OLD', ['valid_until' => '2020-01-01 00:00:00']);
        $this->coupon('FUT', ['valid_from' => '2999-01-01 00:00:00']);
        $this->coupon('OFFLINE', ['is_active' => 0]);
        $this->coupon('PLANX', ['plan_codes' => json_encode(['some-other-plan'])]);
        $this->coupon('FIX', ['discount_type' => 'fixed', 'amount' => 99999]);
        $this->coupon('FIRST', ['first_payment_only' => 1]);

        $ok = $svc->evaluate('  betestoff ', self::U1, 'content-lite', $price);
        $this->assertTrue($ok['ok']);
        $this->assertEqualsWithDelta($price * 0.75, $ok['final'], 0.01);
        foreach (['BETESTOLD', 'BETESTFUT', 'BETESTOFFLINE', 'BETESTPLANX', 'NOSUCHCODE', ''] as $code) {
            $this->assertFalse($svc->evaluate($code, self::U1, 'content-lite', $price)['ok'], $code);
        }
        $fix = $svc->evaluate('BETESTFIX', self::U1, 'content-lite', $price);
        $this->assertSame(0.0, $fix['final'], 'a fixed discount can never push the price below zero');
        $this->assertFalse($svc->evaluate('BETESTOFF', self::U1, 'content-lite', $price, true)['ok'], 'not on plan changes');
        $this->assertFalse($svc->evaluate('BETESTOFF', self::U1, 'content-lite', 0.0)['ok']);

        // admin save validation: >100% or negative are refused
        $this->assertFalse($svc->save(['code' => 'BETESTBAD', 'discount_type' => 'percent', 'amount' => 150], null, 1)['ok']);
        $this->assertFalse($svc->save(['code' => 'BETESTBAD', 'discount_type' => 'fixed', 'amount' => -5], null, 1)['ok']);
        $this->assertFalse($svc->save(['code' => 'BETESTBAD', 'amount' => 10, 'valid_from' => '2030-01-02', 'valid_until' => '2030-01-01'], null, 1)['ok']);
    }

    public function testCouponIsSingleUsePerAccountAndMaxUsesHold(): void
    {
        $price = $this->price();
        $cid = $this->coupon('ONCE', ['amount' => 20, 'max_redemptions' => 1]);
        $this->fund(self::U1, $price * 3);
        $this->fund(self::U3, $price * 3);
        $wallet = new WalletService();
        $r = $wallet->subscribeWithBalance(self::U1, 'content-lite', 'monthly', null, 'BETESTONCE', round($price * 0.8, 2));
        $this->assertTrue($r['success'], $r['error'] ?? '');
        $this->assertEqualsWithDelta($price * 0.2, $r['discount'], 0.01);
        $this->assertSame(1, (int) $this->pdo->query("SELECT COUNT(*) FROM coupon_redemptions WHERE coupon_id=$cid AND user_id=" . self::U1)->fetchColumn());

        // same account again: refused, even with a fresh subscription state
        $this->pdo->exec('UPDATE subscriptions SET status="cancelled" WHERE user_id=' . self::U1);
        $again = (new CouponService())->evaluate('BETESTONCE', self::U1, 'content-lite', $price);
        $this->assertFalse($again['ok']);
        // another account: max_redemptions reached
        $this->assertFalse((new CouponService())->evaluate('BETESTONCE', self::U3, 'content-lite', $price)['ok']);
        // race: the locked re-check inside the payment transaction refuses the extra redemption
        $this->expectException(Exception::class);
        $this->expectExceptionMessageMatches('/^COUPON:/');
        (new CouponService())->redeem($cid, self::U3, 'content-lite', $price, 1.0);
    }

    public function testFullDiscountCouponActivatesWithoutAnyWalletCharge(): void
    {
        $this->coupon('FREE', ['amount' => 100]);
        $wallet = new WalletService();
        $r = $wallet->subscribeWithBalance(self::U1, 'content-lite', 'monthly', null, 'BETESTFREE', 0.0);
        $this->assertTrue($r['success'], $r['error'] ?? '');
        $this->assertSame(0.0, (float) $r['charged']);
        $this->assertSame(0, (int) $this->pdo->query('SELECT COUNT(*) FROM wallet_transactions WHERE user_id=' . self::U1 . " AND type='subscription_charge'")->fetchColumn());
        $this->assertSame(1, (int) $this->pdo->query('SELECT COUNT(*) FROM subscriptions WHERE user_id=' . self::U1 . " AND status='active'")->fetchColumn());
    }

    public function testCouponUsageReportCountsRedemptionsAndDiscount(): void
    {
        $price = $this->price();
        $cid = $this->coupon('REP', ['amount' => 10]);
        $this->fund(self::U1, $price * 2);
        (new WalletService())->subscribeWithBalance(self::U1, 'content-lite', 'monthly', null, 'BETESTREP', round($price * 0.9, 2));
        $rep = (new CouponService())->usageReport($cid);
        $row = array_values(array_filter($rep['coupons'], fn($c) => (int) $c['id'] === $cid))[0];
        $this->assertSame(1, (int) $row['used']);
        $this->assertEqualsWithDelta($price * 0.1, $row['total_discount_cents'] / 100, 0.011);
        $this->assertSame('be-buyer@buyer.test', $rep['redemptions'][0]['email']);
    }

    // ------------------------------------------------------------------ referral

    private function setReward(int $cents): void
    {
        $this->pdo->prepare("INSERT INTO wallet_payment_settings (setting_key,setting_value) VALUES ('referral_reward_cents',?) ON DUPLICATE KEY UPDATE setting_value=VALUES(setting_value)")->execute([(string) $cents]);
    }

    public function testReferralRewardIsOffByDefault(): void
    {
        $svc = new ReferralService();
        $code = $svc->codeFor(self::U2, '10.0.0.1');
        $this->assertSame($code, $svc->codeFor(self::U2), 'stable per customer');
        $this->assertTrue($svc->attach(self::U1, $code, '10.9.9.9', 'be-buyer@buyer.test')['ok']);
        $this->fund(self::U1, $this->price() + 10);
        (new WalletService())->subscribeWithBalance(self::U1, 'content-lite', 'monthly');
        $this->assertEqualsWithDelta(0.0, $this->walletBalance(self::U2), 0.001);
        $this->assertSame('pending', $this->pdo->query('SELECT status FROM referrals WHERE referred_user_id=' . self::U1)->fetchColumn());
    }

    public function testReferralRewardsReferrerOnceOnFirstPaidPlan(): void
    {
        $this->setReward(500);
        $svc = new ReferralService();
        $code = $svc->codeFor(self::U2, '10.0.0.1');
        $this->assertTrue($svc->attach(self::U1, $code, '10.9.9.9', 'be-buyer@buyer.test')['ok']);
        $price = $this->price();
        $this->fund(self::U1, $price * 3);
        $wallet = new WalletService();
        $wallet->subscribeWithBalance(self::U1, 'content-lite', 'monthly');
        $this->assertEqualsWithDelta(5.0, $this->walletBalance(self::U2), 0.001);
        $this->assertSame('rewarded', $this->pdo->query('SELECT status FROM referrals WHERE referred_user_id=' . self::U1)->fetchColumn());
        // direct replay and a later purchase never pay twice
        $this->assertSame(0, $svc->onPaidPlan(self::U1, 1000, 'content-lite'));
        $this->pdo->exec('UPDATE subscriptions SET status="cancelled" WHERE user_id=' . self::U1);
        $wallet->subscribeWithBalance(self::U1, 'content-lite', 'yearly');
        $this->assertEqualsWithDelta(5.0, $this->walletBalance(self::U2), 0.001);
        $this->assertSame(1, (int) $this->pdo->query("SELECT COUNT(*) FROM wallet_transactions WHERE user_id=" . self::U2 . " AND idempotency_key='referral_reward_" . self::U1 . "'")->fetchColumn());
    }

    public function testReferralFraudGuards(): void
    {
        $this->setReward(500);
        $svc = new ReferralService();
        $code = $svc->codeFor(self::U2, '10.0.0.1');
        // self referral
        $this->assertFalse($svc->attach(self::U2, $code, '10.0.0.1', 'be-referrer@referrer.test')['ok']);
        // unknown code
        $this->assertFalse($svc->attach(self::U1, 'ZZZZZZZZ', '1.1.1.1', 'x@y.test')['ok']);
        // same IP: flagged, not rewarded automatically
        $a = $svc->attach(self::U1, $code, '10.0.0.1', 'be-buyer@buyer.test');
        $this->assertSame('flagged', $a['status']);
        $this->assertContains('same_ip', $a['flags']);
        $this->assertFalse($svc->attach(self::U1, $code, '10.0.0.1', 'be-buyer@buyer.test')['ok'], 'one referral row per referred account');
        $this->fund(self::U1, $this->price() + 10);
        (new WalletService())->subscribeWithBalance(self::U1, 'content-lite', 'monthly');
        $this->assertEqualsWithDelta(0.0, $this->walletBalance(self::U2), 0.001);
        // an admin reviewing it can approve; reward is granted once
        $id = (int) $this->pdo->query('SELECT id FROM referrals WHERE referred_user_id=' . self::U1)->fetchColumn();
        $this->assertSame(500, $svc->adminApprove($id, true));
        $this->assertSame(0, $svc->adminApprove($id, true));
        $this->assertEqualsWithDelta(5.0, $this->walletBalance(self::U2), 0.001);
        // same company e-mail domain is flagged, public mail domains are not
        $this->pdo->exec("UPDATE users SET email='boss@acme-travel.test' WHERE id=" . self::U2);
        $b = $svc->attach(self::U3, $code, '8.8.8.8', 'staff@acme-travel.test');
        $this->assertContains('same_email_domain', $b['flags']);
        $this->pdo->exec("DELETE FROM referrals WHERE referred_user_id=" . self::U3);
        $this->pdo->exec("UPDATE users SET email='someone@gmail.com' WHERE id=" . self::U2);
        $this->assertSame('pending', $svc->attach(self::U3, $code, '8.8.8.8', 'other@gmail.com')['status']);
    }

    public function testFreeActivationDoesNotTriggerReferralReward(): void
    {
        $this->setReward(500);
        $svc = new ReferralService();
        $svc->attach(self::U1, $svc->codeFor(self::U2, '10.0.0.1'), '10.9.9.9', 'be-buyer@buyer.test');
        $this->assertSame(0, $svc->onPaidPlan(self::U1, 0, 'content-lite'));
        $this->assertEqualsWithDelta(0.0, $this->walletBalance(self::U2), 0.001);
    }

    // ------------------------------------------------------------------ ledger CSV

    public function testLedgerCsvExportsAmountsAndNeutralisesFormulas(): void
    {
        $this->fund(self::U1, 12.34);
        $this->pdo->prepare("INSERT INTO wallet_transactions (user_id,type,amount,currency,status,reference_note) VALUES (?, 'admin_adjustment', -1.50, 'USD', 'completed', '=HYPERLINK(\"http://evil\")')")->execute([self::U1]);
        $csv = LedgerExport::build('wallet', date('Y-m-d'), date('Y-m-d'));
        $this->assertStringStartsWith("\xEF\xBB\xBF", $csv);
        $this->assertStringContainsString('12.34', $csv);
        $this->assertStringContainsString('-1.50', $csv);
        $this->assertStringContainsString("'=HYPERLINK", $csv);
        $this->assertStringNotContainsString(',=HYPERLINK', $csv);
        $this->assertNull(LedgerExport::validDate('2026-13-45'));
        $this->assertStringContainsString('invoice_number', LedgerExport::build('invoices', null, null));
    }
}
