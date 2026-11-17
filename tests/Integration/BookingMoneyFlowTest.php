<?php

/**
 * Tourfecto - Booking money flow: deposit/balance, cancellation policy refunds, reminders, ticket (all idempotent).
 * Skips automatically when the DB or the 2026_11_09_000010 migration tables are missing.
 */

use PHPUnit\Framework\TestCase;

final class BookingMoneyFlowTest extends TestCase
{
    private const OWNER = 999810;
    private const OTHER = 999811;
    private const PRODUCT = 999812;
    private const OTHER_PRODUCT = 999813;

    private ?Database $db = null;
    private array $savedSession = [];
    private array $savedServer = [];
    private array $savedPost = [];
    private array $savedGet = [];
    private int $seq = 0;

    private string $savedTz;

    protected function setUp(): void
    {
        // الخدمة بتحسب «النهارده» بتوقيت صاحب النشاط (القاهرة)؛ لازم date() في الاختبار يبقى بنفس التوقيت وإلا الاختبار بيفشل بعد منتصف الليل بالقاهرة
        $this->savedTz = date_default_timezone_get();
        date_default_timezone_set('Africa/Cairo');
        try {
            $this->db = Database::getInstance();
            $need = $this->db->query("SELECT COUNT(*) c FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name IN ('bookings','booking_money_events','booking_cancellations','booking_money_plans','booking_product_money_settings','payment_transactions','refunds','booking_payment_links')")[0]['c'] ?? 0;
        } catch (Throwable $e) {
            $this->markTestSkipped('DB unavailable');
        }
        if ((int) $need < 8) {
            $this->markTestSkipped('booking money migration not applied');
        }
        $this->savedSession = $_SESSION ?? [];
        $this->savedServer = $_SERVER;
        $this->savedPost = $_POST;
        $this->savedGet = $_GET;
        $this->cleanup();
        $this->db->exec("INSERT INTO users (id, email, password, company_name, created_at) VALUES (?, 'bm-owner@tourfecto.test', 'x', 'Money Co', NOW()), (?, 'bm-other@tourfecto.test', 'x', 'Other Co', NOW())", [self::OWNER, self::OTHER]);
        $this->db->exec("INSERT INTO crm_products (id, user_id, name, sku, price, currency, is_active) VALUES (?, ?, 'Trip A', 'BM-A', 100.00, 'USD', 1), (?, ?, 'Trip B', 'BM-B', 100.00, 'USD', 1)", [self::PRODUCT, self::OWNER, self::OTHER_PRODUCT, self::OTHER]);
    }

    protected function tearDown(): void
    {
        if (isset($this->savedTz)) { date_default_timezone_set($this->savedTz); }
        if ($this->db === null) { return; }
        $this->cleanup();
        $_SESSION = $this->savedSession;
        $_SERVER = $this->savedServer;
        $_POST = $this->savedPost;
        $_GET = $this->savedGet;
    }

    private function cleanup(): void
    {
        $ids = "SELECT id FROM bookings WHERE user_id IN (" . self::OWNER . "," . self::OTHER . ")";
        foreach (['booking_money_events', 'booking_money_plans', 'booking_cancellations', 'booking_payment_links', 'booking_status_history'] as $t) {
            $this->db->exec("DELETE FROM $t WHERE booking_id IN ($ids)");
        }
        $this->db->exec("DELETE FROM refunds WHERE payment_transaction_id IN (SELECT id FROM payment_transactions WHERE user_id IN (" . self::OWNER . "," . self::OTHER . "))");
        $this->db->exec("DELETE FROM payment_transactions WHERE user_id IN (" . self::OWNER . "," . self::OTHER . ")");
        $this->db->exec("DELETE FROM bookings WHERE user_id IN (" . self::OWNER . "," . self::OTHER . ")");
        $this->db->exec("DELETE FROM booking_product_money_settings WHERE product_id IN (" . self::PRODUCT . "," . self::OTHER_PRODUCT . ")");
        $this->db->exec("DELETE FROM crm_products WHERE id IN (" . self::PRODUCT . "," . self::OTHER_PRODUCT . ")");
        $this->db->exec("DELETE FROM system_settings WHERE setting_key = ?", ['op_pay_methods_' . self::OWNER]);
        $this->db->exec("DELETE FROM notifications WHERE user_id IN (" . self::OWNER . "," . self::OTHER . ")");
        $this->db->exec("DELETE FROM users WHERE id IN (" . self::OWNER . "," . self::OTHER . ")");
    }

    /** @return array{int,callable} */
    private function service(array &$sent = null, ?RefundService $refunds = null): BookingMoneyService
    {
        $sent = [];
        $store = &$sent;
        return new BookingMoneyService($this->db, $refunds, function ($owner, $b, $subject, $text) use (&$store) {
            $store[] = ['to' => $b['customer_email'] ?? null, 'subject' => $subject, 'text' => $text];
            return ['ok' => true, 'channel' => 'email', 'error' => null];
        });
    }

    private function booking(int $daysAhead, string $total = '300.00', string $paid = '0.00', string $status = 'confirmed', string $name = 'Alice Traveler', int $owner = self::OWNER): int
    {
        $this->seq++;
        $ref = 'BM' . substr(md5(uniqid('', true)), 0, 10) . $this->seq;
        $pid = $owner === self::OWNER ? self::PRODUCT : self::OTHER_PRODUCT;
        $this->db->exec(
            "INSERT INTO bookings (booking_reference, user_id, product_id, customer_name, customer_email, start_date, total_amount, amount_paid, currency, status, ticket_token)
             VALUES (?, ?, ?, ?, 'bm-customer@example.com', ?, ?, ?, 'USD', ?, ?)",
            [$ref, $owner, $pid, $name, date('Y-m-d', strtotime("+$daysAhead days")), $total, $paid, $status, bin2hex(random_bytes(16))]
        );
        return (int) $this->db->query('SELECT id FROM bookings WHERE booking_reference = ?', [$ref])[0]['id'];
    }

    private function tx(int $bookingId, string $amount, string $gateway, string $gwId = ''): int
    {
        $this->db->exec(
            "INSERT INTO payment_transactions (internal_transaction_id, user_id, amount, currency, payment_method, gateway, gateway_transaction_id, status, booking_id, metadata, idempotency_key)
             VALUES (?, ?, ?, 'USD', 'card', ?, ?, 'succeeded', ?, '{}', ?)",
            ['T-' . bin2hex(random_bytes(6)), self::OWNER, $amount, $gateway, $gwId ?: null, $bookingId, 'k-' . bin2hex(random_bytes(8))]
        );
        return (int) $this->db->query('SELECT MAX(id) m FROM payment_transactions WHERE booking_id = ?', [$bookingId])[0]['m'];
    }

    private function enableManualPay(): void
    {
        OperatorPayments::saveManualMethods(self::OWNER, ['instapay' => 'bm@instapay']);
    }

    private function eventCount(int $bookingId, string $like): int
    {
        return (int) $this->db->query('SELECT COUNT(*) c FROM booking_money_events WHERE booking_id = ? AND event_key LIKE ?', [$bookingId, $like])[0]['c'];
    }

    // ------------------------------------------------------------------ pure helpers

    public function testMinorUnitsAndPaymentStatus(): void
    {
        $this->assertSame(12550, BookingMoneyService::toMinor('125.50', 'USD'));
        $this->assertSame(5000, BookingMoneyService::toMinor('5000.00', 'JPY'));
        $this->assertSame(0.1 + 0.2 === 0.3 ? 30 : 30, BookingMoneyService::toMinor(0.1 + 0.2, 'USD'));
        $this->assertSame(125.5, BookingMoneyService::fromMinor(12550, 'USD'));
        $this->assertSame('unpaid', BookingMoneyService::paymentStatus(10000, 0));
        $this->assertSame('partially_paid', BookingMoneyService::paymentStatus(10000, 1));
        $this->assertSame('paid', BookingMoneyService::paymentStatus(10000, 10000));
        $this->assertSame('1,250.5 USD', BookingMoneyService::formatMinor(125050, 'USD'));
    }

    public function testRefundPercentTiers(): void
    {
        $tiers = [['days' => 3, 'percent' => 50], ['days' => 7, 'percent' => 100], ['days' => 0, 'percent' => 10]];
        $this->assertSame(100, BookingMoneyService::refundPercentFor($tiers, 30));
        $this->assertSame(100, BookingMoneyService::refundPercentFor($tiers, 7));
        $this->assertSame(50, BookingMoneyService::refundPercentFor($tiers, 6));
        $this->assertSame(50, BookingMoneyService::refundPercentFor($tiers, 3));
        $this->assertSame(10, BookingMoneyService::refundPercentFor($tiers, 0));
        $this->assertSame(0, BookingMoneyService::refundPercentFor($tiers, -1), 'after the trip started nothing is refunded');
        $this->assertSame(0, BookingMoneyService::refundPercentFor([], 30));
        $this->assertSame([], BookingMoneyService::normalizeTiers([['days' => -1, 'percent' => 10], ['days' => 5, 'percent' => 101], 'x']));
    }

    public function testMessagesArabicAndEnglish(): void
    {
        $ctx = ['name' => 'Sara', 'reference' => 'BK1', 'trip' => 'Luxor', 'date' => '2027-01-10', 'remaining' => '200 USD', 'due' => '2027-01-03', 'days' => 3, 'pay_url' => 'https://x/pay/abc', 'paid_now' => '100 USD'];
        foreach (['deposit_received', 'paid_in_full', 'balance_reminder'] as $type) {
            $ar = BookingMoneyMessages::customer($type, $ctx, 'ar');
            $en = BookingMoneyMessages::customer($type, $ctx, 'en');
            $this->assertMatchesRegularExpression('/\p{Arabic}/u', $ar['subject'] . $ar['text']);
            $this->assertDoesNotMatchRegularExpression('/\p{Arabic}/u', $en['subject'] . $en['text']);
            $this->assertStringContainsString('BK1', $en['text']);
        }
        $this->assertStringContainsString('https://x/pay/abc', BookingMoneyMessages::customer('balance_reminder', $ctx, 'en')['text']);
        $c = BookingMoneyMessages::customer('cancelled', $ctx + ['refund' => '150 USD', 'refund_minor' => 15000, 'percent' => 50, 'paid' => '300 USD', 'manual' => true], 'ar');
        $this->assertStringContainsString('150 USD', $c['text']);
        $none = BookingMoneyMessages::customer('cancelled', $ctx + ['refund_minor' => 0], 'en');
        $this->assertStringContainsString('no refund', $none['text']);
    }

    // ------------------------------------------------------------------ settings

    public function testSettingsValidationAndOwnership(): void
    {
        $svc = $this->service($sent);
        $this->assertFalse($svc->saveSettings(self::OWNER, self::PRODUCT, ['deposit_percent' => 3])['ok']);
        $this->assertFalse($svc->saveSettings(self::OWNER, self::PRODUCT, ['deposit_percent' => 99])['ok']);
        $this->assertFalse($svc->saveSettings(self::OWNER, self::PRODUCT, ['deposit_percent' => 30, 'tiers' => [['days' => 5, 'percent' => 120]]])['ok']);
        $this->assertFalse($svc->saveSettings(self::OWNER, self::PRODUCT, ['deposit_percent' => 30, 'tiers' => [['days' => 5, 'percent' => 50], ['days' => 5, 'percent' => 60]]])['ok']);
        $this->assertFalse($svc->saveSettings(self::OTHER, self::PRODUCT, ['deposit_percent' => 30])['ok'], 'another account cannot edit this trip');
        $r = $svc->saveSettings(self::OWNER, self::PRODUCT, ['deposit_percent' => 30, 'balance_due_days' => 10, 'tiers' => [['days' => 3, 'percent' => 50], ['days' => 7, 'percent' => 100]]]);
        $this->assertTrue($r['ok']);
        $this->assertSame([['days' => 7, 'percent' => 100], ['days' => 3, 'percent' => 50]], $r['settings']['tiers']);
        $this->assertSame(0, $svc->settings(self::OTHER, self::PRODUCT)['deposit_percent'], 'settings are scoped by owner');
    }

    // ------------------------------------------------------------------ deposit / balance

    public function testDepositLinkNeedsPaymentMethodThenIsReusedOnDoubleClick(): void
    {
        $svc = $this->service($sent);
        $svc->saveSettings(self::OWNER, self::PRODUCT, ['deposit_percent' => 30, 'balance_due_days' => 7]);
        $b = $this->booking(30, '300.00', '0.00', 'pending');
        $r = $svc->createDepositLink(self::OWNER, self::OWNER, $b);
        $this->assertFalse($r['ok'], 'no payment method configured: clear error, no crash');
        $this->assertNotSame('', $r['error']);

        $this->enableManualPay();
        $first = $svc->createDepositLink(self::OWNER, self::OWNER, $b);
        $this->assertTrue($first['ok'], $first['error'] ?? '');
        $this->assertSame(90.0, $first['link']['amount'], '30% of 300');
        $this->assertSame('deposit', $first['link']['kind']);
        $second = $svc->createDepositLink(self::OWNER, self::OWNER, $b);
        $this->assertTrue($second['reused']);
        $this->assertSame($first['link']['token'], $second['link']['token'], 'double click returns the same link');
        $this->assertSame(1, (int) $this->db->query("SELECT COUNT(*) c FROM booking_payment_links WHERE booking_id = ?", [$b])[0]['c']);

        $plan = $this->db->query('SELECT * FROM booking_money_plans WHERE booking_id = ?', [$b])[0];
        $this->assertSame(9000, (int) $plan['deposit_minor']);
        $this->assertSame(date('Y-m-d', strtotime('+23 days')), $plan['balance_due_date'], 'trip - 7 days');
    }

    public function testDepositAndBalanceLinkOwnershipAndEdgeCases(): void
    {
        $svc = $this->service($sent);
        $this->enableManualPay();
        $svc->saveSettings(self::OWNER, self::PRODUCT, ['deposit_percent' => 25]);
        $b = $this->booking(20, '200.00', '0.00', 'confirmed');
        $this->assertFalse($svc->createDepositLink(self::OTHER, self::OTHER, $b)['ok'], 'foreign booking');
        $this->assertFalse($svc->createBalanceLink(self::OTHER, self::OTHER, $b)['ok'], 'foreign booking');
        $this->assertFalse($svc->createBalanceLink(self::OWNER, self::OWNER, $b, '2999-01-01')['ok'], 'due date after the trip');
        $this->assertFalse($svc->createBalanceLink(self::OWNER, self::OWNER, $b, 'not-a-date')['ok']);

        $this->db->exec("UPDATE bookings SET amount_paid = 50 WHERE id = ?", [$b]);
        $r = $svc->createDepositLink(self::OWNER, self::OWNER, $b);
        $this->assertFalse($r['ok'], 'deposit already covered by the payment');
        $bal = $svc->createBalanceLink(self::OWNER, self::OWNER, $b);
        $this->assertTrue($bal['ok'], $bal['error'] ?? '');
        $this->assertSame(150.0, $bal['link']['amount']);
        $this->assertSame($bal['link']['token'], $svc->createBalanceLink(self::OWNER, self::OWNER, $b)['link']['token']);

        $this->db->exec("UPDATE bookings SET amount_paid = 200 WHERE id = ?", [$b]);
        $this->assertFalse($svc->createBalanceLink(self::OWNER, self::OWNER, $b)['ok'], 'already paid in full');
        $this->assertSame('paid', $svc->summary(self::OWNER, $b)['payment_status']);
        $this->assertNull($svc->summary(self::OTHER, $b));
    }

    public function testPartiallyPaidAndPaymentNoticeIsIdempotent(): void
    {
        $b = $this->booking(30, '300.00', '90.00', 'confirmed', 'Ahmed');
        $tx = $this->tx($b, '90.00', 'manual');
        $svc = $this->service($sent);
        $this->assertSame('partially_paid', $svc->summary(self::OWNER, $b)['payment_status']);

        BookingMoneyService::onPaymentRecorded($tx);
        BookingMoneyService::onPaymentRecorded($tx);
        BookingMoneyService::onPaymentRecorded($tx);
        $this->assertSame(1, $this->eventCount($b, 'paid_notice:tx%'), 'webhook replays create one notice only');
        $plan = $this->db->query('SELECT balance_due_date FROM booking_money_plans WHERE booking_id = ?', [$b])[0] ?? null;
        $this->assertNotNull($plan, 'a due date is scheduled for the balance');

        // fully paid: a separate transaction gets its own single notice
        $this->db->exec('UPDATE bookings SET amount_paid = total_amount WHERE id = ?', [$b]);
        $tx2 = $this->tx($b, '210.00', 'manual');
        BookingMoneyService::onPaymentRecorded($tx2);
        BookingMoneyService::onPaymentRecorded($tx2);
        $this->assertSame(2, $this->eventCount($b, 'paid_notice:tx%'));
    }

    // ------------------------------------------------------------------ reminders

    public function testBalanceRemindersAreSentOncePerStageAndSkipPaidOrCancelled(): void
    {
        $svc = $this->service($sent);
        $b = $this->booking(10, '300.00', '90.00', 'confirmed', 'سارة');
        $paid = $this->booking(10, '300.00', '300.00', 'confirmed');
        $cancelled = $this->booking(10, '300.00', '90.00', 'cancelled');
        $far = $this->booking(40, '300.00', '90.00', 'confirmed');
        $tz = new DateTimeZone('Africa/Cairo');
        $today = new DateTimeImmutable('today', $tz);
        foreach ([[$b, 2], [$paid, 2], [$cancelled, 2], [$far, 20]] as [$id, $days]) {
            $this->db->exec('INSERT INTO booking_money_plans (booking_id, user_id, currency, deposit_minor, balance_due_date) VALUES (?, ?, \'USD\', 9000, ?)', [$id, self::OWNER, $today->modify("+$days days")->format('Y-m-d')]);
        }
        $r1 = $svc->runBalanceReminders();
        $r2 = $svc->runBalanceReminders();
        $this->assertSame(1, $r1['sent']);
        $this->assertSame(0, $r2['sent'], 'second cron run sends nothing');
        $this->assertCount(1, $sent);
        $this->assertMatchesRegularExpression('/\p{Arabic}/u', $sent[0]['text'], 'Arabic customer gets Arabic');
        $this->assertStringContainsString('210', $sent[0]['text']);
        $this->assertSame(1, $this->eventCount($b, 'balance_reminder:d3'));
        $this->assertSame(0, $this->eventCount($paid, 'balance_reminder:%'));
        $this->assertSame(0, $this->eventCount($cancelled, 'balance_reminder:%'));
        $this->assertSame(0, $this->eventCount($far, 'balance_reminder:%'));

        // due date arrives: the next stage fires once
        $this->db->exec('UPDATE booking_money_plans SET balance_due_date = ? WHERE booking_id = ?', [$today->format('Y-m-d'), $b]);
        $this->assertSame(1, $svc->runBalanceReminders()['sent']);
        $this->assertSame(0, $svc->runBalanceReminders()['sent']);
        $this->assertSame(1, $this->eventCount($b, 'balance_reminder:d0'));
    }

    // ------------------------------------------------------------------ cancellation

    private function fakeStripeRefunds(int &$calls): RefundService
    {
        $fake = new class($calls) {
            private $calls;
            public function __construct(&$c) { $this->calls = &$c; }
            public function refundCheckout(string $session, float $amount, string $currency, int $refundId): array { $this->calls++; return ['id' => 're_' . $refundId, 'status' => 'succeeded']; }
            public function retrieveRefund(string $id): array { return ['id' => $id, 'status' => 'succeeded']; }
        };
        return new RefundService($this->db, fn () => $fake);
    }

    private function policy(): void
    {
        (new BookingMoneyService($this->db))->saveSettings(self::OWNER, self::PRODUCT, ['deposit_percent' => 0, 'tiers' => [['days' => 7, 'percent' => 100], ['days' => 3, 'percent' => 50]]]);
    }

    public function testCancellationRefundsThroughGatewayAndManualAndIsIdempotent(): void
    {
        $this->policy();
        $calls = 0;
        $svc = $this->service($sent, $this->fakeStripeRefunds($calls));
        $b = $this->booking(5, '300.00', '300.00', 'confirmed', 'Alice');
        $manualTx = $this->tx($b, '200.00', 'manual');
        $stripeTx = $this->tx($b, '100.00', 'stripe', 'cs_test_1');

        $preview = $svc->previewCancellation(self::OWNER, $b)['plan'];
        $this->assertSame(5, $preview['days_before']);
        $this->assertSame(50, $preview['refund_percent']);
        $this->assertSame(15000, $preview['refund_minor']);
        $this->assertSame(15000, $preview['retained_minor']);

        $this->assertFalse($svc->cancel(self::OTHER, self::OTHER, $b)['ok'], 'foreign account cannot cancel');
        $this->assertSame('confirmed', $this->db->query('SELECT status FROM bookings WHERE id = ?', [$b])[0]['status']);

        $r = $svc->cancel(self::OWNER, self::OWNER, $b, 'customer request');
        $this->assertTrue($r['ok'], $r['error'] ?? '');
        $this->assertFalse($r['already']);
        $this->assertSame('cancelled', $this->db->query('SELECT status FROM bookings WHERE id = ?', [$b])[0]['status']);
        $c = $this->db->query('SELECT * FROM booking_cancellations WHERE booking_id = ?', [$b])[0];
        $this->assertSame(15000, (int) $c['refund_minor']);
        $this->assertSame(10000, (int) $c['refunded_minor'], 'newest payment (gateway) refunded first, 100.00');
        $this->assertSame('manual_pending', $c['refund_status'], 'remaining 50.00 sits on the cash payment');
        $this->assertSame(1, $calls);
        $this->assertSame(1, (int) $this->db->query("SELECT COUNT(*) c FROM refunds WHERE payment_transaction_id = ?", [$stripeTx])[0]['c']);
        $this->assertCount(1, $sent, 'one customer notice');
        $this->assertStringContainsString('150', $sent[0]['text']);

        // double click / replay: nothing happens twice
        $again = $svc->cancel(self::OWNER, self::OWNER, $b);
        $this->assertTrue($again['ok']);
        $this->assertTrue($again['already']);
        $this->assertSame(1, $calls, 'no second gateway refund');
        $this->assertCount(1, $sent, 'no second notice');
        $this->assertSame(1, (int) $this->db->query("SELECT COUNT(*) c FROM refunds WHERE payment_transaction_id = ?", [$stripeTx])[0]['c']);

        // manual record
        $this->assertFalse($svc->recordManualRefund(self::OTHER, self::OTHER, $b, 'R-1')['ok']);
        $this->assertFalse($svc->recordManualRefund(self::OWNER, self::OWNER, $b, '')['ok']);
        $m = $svc->recordManualRefund(self::OWNER, self::OWNER, $b, 'R-1');
        $this->assertTrue($m['ok'], $m['error'] ?? '');
        $m2 = $svc->recordManualRefund(self::OWNER, self::OWNER, $b, 'R-1');
        $this->assertTrue($m2['ok']);
        $this->assertTrue($m2['already']);
        $this->assertFalse($svc->recordManualRefund(self::OWNER, self::OWNER, $b, 'R-2')['ok'], 'a different receipt cannot overwrite');
        $c = $this->db->query('SELECT * FROM booking_cancellations WHERE booking_id = ?', [$b])[0];
        $this->assertSame('manual_recorded', $c['refund_status']);
        $this->assertSame(15000, (int) $c['refunded_minor']);
        $this->assertSame('partially_refunded', $this->db->query('SELECT status FROM payment_transactions WHERE id = ?', [$manualTx])[0]['status']);
    }

    public function testCancellationBeforeWindowRefundsEverythingAndInsideWindowNothing(): void
    {
        $this->policy();
        $calls = 0;
        $svc = $this->service($sent, $this->fakeStripeRefunds($calls));
        $b = $this->booking(20, '100.00', '100.00', 'confirmed');
        $this->tx($b, '100.00', 'stripe', 'cs_test_2');
        $r = $svc->cancel(self::OWNER, self::OWNER, $b);
        $this->assertSame('refunded', $r['cancellation']['refund_status']);
        $this->assertSame(10000, (int) $r['cancellation']['refunded_minor']);
        $this->assertSame(1, $calls);

        $late = $this->booking(1, '100.00', '100.00', 'confirmed');
        $this->tx($late, '100.00', 'stripe', 'cs_test_3');
        $r2 = $svc->cancel(self::OWNER, self::OWNER, $late);
        $this->assertTrue($r2['ok']);
        $this->assertSame('none', $r2['cancellation']['refund_status']);
        $this->assertSame(0, (int) $r2['cancellation']['refund_minor']);
        $this->assertSame(1, $calls, 'no gateway call when nothing is refundable');
        $this->assertStringContainsString('no refund', $sent[1]['text']);
    }

    public function testGatewayFailureFallsBackToManualRefundAndManualReceiptAtCancel(): void
    {
        $this->policy();
        $failing = new RefundService($this->db, function () { throw new RuntimeException('gateway down'); });
        $svc = $this->service($sent, $failing);
        $b = $this->booking(20, '100.00', '100.00', 'confirmed');
        $this->tx($b, '100.00', 'stripe', 'cs_test_4');
        $r = $svc->cancel(self::OWNER, self::OWNER, $b);
        $this->assertTrue($r['ok']);
        $this->assertSame('processing', $r['cancellation']['refund_status'], 'ambiguous gateway outcome stays reserved for reconciliation, never re-sent');
        $this->assertSame(0, (int) $r['cancellation']['refunded_minor']);
        $again = $svc->cancel(self::OWNER, self::OWNER, $b);
        $this->assertTrue($again['already']);
        $this->assertSame(1, (int) $this->db->query("SELECT COUNT(*) c FROM refunds r JOIN payment_transactions t ON t.id = r.payment_transaction_id WHERE t.booking_id = ?", [$b])[0]['c'], 'replay does not reserve a second refund');

        // gateway that cannot refund at all: manual refund recorded
        $unsupported = $this->booking(20, '100.00', '100.00', 'confirmed');
        $this->tx($unsupported, '100.00', 'xpay', 'x_1');
        $r3 = $svc->cancel(self::OWNER, self::OWNER, $unsupported);
        $this->assertSame('manual_pending', $r3['cancellation']['refund_status']);

        // cash payment with the receipt supplied during cancellation: refunded in one step
        $cash = $this->booking(20, '100.00', '100.00', 'confirmed');
        $this->tx($cash, '100.00', 'manual');
        $r2 = $this->service($sent2)->cancel(self::OWNER, self::OWNER, $cash, '', 'CASH-77');
        $this->assertSame('refunded', $r2['cancellation']['refund_status']);
        $this->assertSame(1, (int) $this->db->query("SELECT COUNT(*) c FROM refunds r JOIN payment_transactions t ON t.id = r.payment_transaction_id WHERE t.booking_id = ?", [$cash])[0]['c']);
    }

    public function testCannotCancelCompletedOrAlreadyCancelledWithoutPolicyRow(): void
    {
        $svc = $this->service($sent);
        $done = $this->booking(1, '100.00', '0.00', 'completed');
        $this->assertFalse($svc->cancel(self::OWNER, self::OWNER, $done)['ok']);
        $old = $this->booking(10, '100.00', '0.00', 'cancelled');
        $this->assertFalse($svc->cancel(self::OWNER, self::OWNER, $old)['ok']);
        $this->assertFalse($svc->cancel(self::OWNER, self::OWNER, 999999999)['ok']);
    }

    // ------------------------------------------------------------------ ticket

    public function testTicketSignatureStatesAndPrivacy(): void
    {
        $token = bin2hex(random_bytes(16));
        $sig = TicketService::signature($token);
        $this->assertTrue(TicketService::verifySignature($token, $sig));
        $this->assertFalse(TicketService::verifySignature($token, 'deadbeefdead'));
        $this->assertFalse(TicketService::verifySignature($token, ''));
        $this->assertFalse(TicketService::verifySignature(bin2hex(random_bytes(16)), $sig), 'signature is bound to the token');
        $this->assertStringContainsString('/ticket/' . $token . '?s=' . $sig, TicketService::signedUrl($token));

        $row = ['status' => 'confirmed', 'checked_in_at' => null];
        $this->assertSame('valid', BookingTicketController::ticketState($row, true));
        $this->assertSame('used', BookingTicketController::ticketState(['checked_in_at' => '2027-01-01 10:00:00'] + $row, true));
        $this->assertSame('invalid', BookingTicketController::ticketState(['status' => 'cancelled'] + $row, true));
        $this->assertSame('invalid', BookingTicketController::ticketState($row, false));

        $b = ['booking_reference' => 'BKX', 'product_name' => 'Pyramids <b>', 'start_date' => '2027-02-01', 'start_time' => null, 'adults_count' => 2, 'children_count' => 1,
              'customer_name' => 'Ali', 'currency' => 'USD', 'total_amount' => '300.00', 'amount_paid' => '100.00', 'ticket_token' => $token, 'company_name' => 'Co'];
        $public = BookingTicketController::render($b, 'valid', true, true, false, 'en', '', $sig);
        $this->assertStringContainsString('Valid ticket', $public);
        $this->assertStringContainsString('<svg', $public);
        $this->assertStringNotContainsString('check-in', $public, 'no check-in control for the public');
        $this->assertStringNotContainsString('300', $public, 'amounts are not shown to the public');
        $this->assertStringContainsString('Pyramids &lt;b&gt;', $public, 'output is escaped');

        $op = BookingTicketController::render($b, 'valid', true, true, true, 'ar', 'CSRFTOK', $sig);
        $this->assertStringContainsString('data-c="CSRFTOK"', $op);
        $this->assertStringContainsString('مدفوع جزئيًا', $op);
        $this->assertStringContainsString('200 USD', $op, 'operator sees the balance to collect');

        $used = BookingTicketController::render($b, 'used', true, true, true, 'en', 'CSRFTOK', $sig);
        $this->assertStringContainsString('Already used', $used);
        $this->assertStringNotContainsString('id="ci"', $used);

        $forged = BookingTicketController::render($b, 'invalid', true, false, false, 'en', '', 'bad');
        $this->assertStringContainsString('Invalid ticket', $forged);
        $this->assertStringNotContainsString('Pyramids', $forged, 'a forged signature reveals nothing');
    }

    public function testTicketCheckInEndpointOwnershipCsrfAndReplay(): void
    {
        $b = $this->booking(3, '100.00', '100.00', 'confirmed');
        $token = (string) $this->db->query('SELECT ticket_token FROM bookings WHERE id = ?', [$b])[0]['ticket_token'];

        $call = function (?int $userId, ?string $csrf, string $tok) {
            $_SESSION = $userId ? ['user' => ['id' => $userId], 'csrf_token' => 'tok123'] : ['csrf_token' => 'tok123'];
            $_SERVER['HTTP_X_CSRF_TOKEN'] = $csrf ?? '';
            unset($_SERVER['HTTP_AUTHORIZATION']);
            $_SERVER['CONTENT_TYPE'] = 'application/json';
            $_POST = [];
            return (new BookingTicketController())->checkIn(['token' => $tok]);
        };

        $this->assertFalse($call(null, 'tok123', $token)['success'], 'anonymous cannot check in');
        $this->assertFalse($call(self::OWNER, 'wrong', $token)['success'], 'CSRF enforced');
        $this->assertFalse($call(self::OTHER, 'tok123', $token)['success'], 'another account cannot check in');
        $this->assertFalse($call(self::OWNER, 'tok123', str_repeat('a', 32))['success'], 'unknown token');
        $this->assertNull($this->db->query('SELECT checked_in_at FROM bookings WHERE id = ?', [$b])[0]['checked_in_at']);

        $ok = $call(self::OWNER, 'tok123', $token);
        $this->assertTrue($ok['success'], json_encode($ok));
        $this->assertFalse($ok['data']['already_checked_in']);
        $replay = $call(self::OWNER, 'tok123', $token);
        $this->assertTrue($replay['success']);
        $this->assertTrue($replay['data']['already_checked_in'], 'second scan reports used');
    }
}
