<?php

use PHPUnit\Framework\TestCase;

final class OutreachCapacityRulesTest extends TestCase
{
    public function testSmtpReplyClassification(): void
    {
        $this->assertSame(OutreachCapacity::DEFERRAL, OutreachCapacity::classify('رد غير متوقع من سيرفر البريد: 451 4.7.1 Ratelimit "hostinger_out_ratelimit" exceeded'));
        foreach (['421 4.7.0 try again later', '450 4.2.1 mailbox busy', '452 4.5.3 Too many recipients', 'Rate limit exceeded', 'too many messages this hour'] as $e) {
            $this->assertSame(OutreachCapacity::DEFERRAL, OutreachCapacity::classify($e), $e);
        }
        $this->assertSame(OutreachCapacity::PERMANENT, OutreachCapacity::classify('550 5.1.1 user unknown'));
        $this->assertSame(OutreachCapacity::PERMANENT, OutreachCapacity::classify('554 5.7.1 rejected'));
        $this->assertSame(OutreachCapacity::SENDER, OutreachCapacity::classify('535 5.7.8 authentication failed'));
        $this->assertSame(OutreachCapacity::OTHER, OutreachCapacity::classify('تعذر الاتصال بسيرفر البريد (timed out)'));
        $this->assertSame(OutreachCapacity::OTHER, OutreachCapacity::classify(''));
        $this->assertSame(OutreachCapacity::OTHER, OutreachCapacity::classify('port 14510 refused'), 'digits inside other numbers do not count');
    }

    public function testBackoffDoublesAndIsCapped(): void
    {
        $this->assertSame([15, 30, 60, 120, 240, 360, 360], array_map(static fn ($n) => OutreachCapacity::backoffMinutes($n), [1, 2, 3, 4, 5, 6, 7]));
    }

    public function testRampStepRules(): void
    {
        $this->assertSame(['limit' => 24, 'changed' => true], array_intersect_key(OutreachCapacity::rampStep(20, 20, 100, true, false), ['limit' => 1, 'changed' => 1]));
        $this->assertSame(20, OutreachCapacity::rampStep(20, 20, 100, false, false)['limit'], 'bounce rate too high');
        $this->assertSame(20, OutreachCapacity::rampStep(20, 20, 100, true, true)['limit'], 'provider deferral yesterday');
        $this->assertSame(100, OutreachCapacity::rampStep(95, 20, 100, true, false)['limit'], 'ceiling');
        $this->assertSame(100, OutreachCapacity::rampStep(100, 20, 100, true, false)['limit']);
        $this->assertSame(11, OutreachCapacity::rampStep(10, 1, 100, true, false)['limit'], 'always at least +1');
        $this->assertSame(50, OutreachCapacity::rampStep(80, 20, 50, true, false)['limit'], 'a stale value above the ceiling is pulled down');
    }
}
