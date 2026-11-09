<?php

use PHPUnit\Framework\TestCase;

/**
 * لما مفيش Stripe ولا Paymob متظبّطين، الدفع الأونلاين للحجز لازم يفشل برسالة عربية واضحة
 * (مش يرجّع Paymob غير متظبّط ويكشف أسماء متغيرات .env للعميل).
 * ولما حساب Stripe بتاع صاحب النشاط مفتاحه ضايع (stripeFor = null) مايحصلش PHP fatal.
 */
final class BookingCheckoutGatewayFallbackTest extends TestCase
{
    private const KEYS = ['STRIPE_API_KEY', 'PAYMOB_API_KEY', 'PAYMOB_INTEGRATION_ID', 'PAYMOB_IFRAME_ID'];
    /** @var array<string,array{0:string|false,1:mixed}> */
    private array $saved = [];

    protected function setUp(): void
    {
        foreach (self::KEYS as $k) {
            $this->saved[$k] = [getenv($k), $_ENV[$k] ?? null];
        }
    }

    protected function tearDown(): void
    {
        foreach ($this->saved as $k => [$env, $arr]) {
            if ($env === false) { putenv($k); } else { putenv($k . '=' . $env); }
            if ($arr === null) { unset($_ENV[$k]); } else { $_ENV[$k] = $arr; }
        }
    }

    public function testNoGatewayConfiguredGivesClearArabicErrorNotPaymobDefault(): void
    {
        foreach (['STRIPE_API_KEY', 'PAYMOB_API_KEY', 'PAYMOB_INTEGRATION_ID', 'PAYMOB_IFRAME_ID'] as $k) {
            if (defined($k) && (string) constant($k) !== '') {
                $this->markTestSkipped("$k معرّف في البيئة");
            }
            putenv($k);
            unset($_ENV[$k]);
        }
        $ref = new ReflectionClass(BookingController::class);
        $c = $ref->newInstanceWithoutConstructor();
        $m = $ref->getMethod('resolvePaymentGateway');
        $m->setAccessible(true);
        try {
            $m->invoke($c, '');
            $this->fail('لازم يرمي استثناء لما مفيش بوابة متظبّطة');
        } catch (Exception $e) {
            $this->assertStringContainsString('غير متاح', $e->getMessage());
            $this->assertStringNotContainsString('.env', $e->getMessage());
        }
    }

    public function testCheckoutHandlesMissingOperatorStripeInsteadOfFatal(): void
    {
        $src = file_get_contents(dirname(__DIR__, 2) . '/app/Controllers/BookingController.php');
        $this->assertDoesNotMatchRegularExpression('/OperatorPayments::stripeFor\(\$userId\)->/', $src);
    }
}
