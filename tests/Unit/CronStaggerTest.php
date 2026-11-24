<?php

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../../app/Services/Cron/CronStagger.php';

final class CronStaggerTest extends TestCase
{
    public function testOnlyPlainStepExpressionsAreStaggered(): void
    {
        $this->assertSame(15, CronStagger::step('*/15 * * * *'));
        $this->assertSame(2, CronStagger::step('*/2 * * * *'));
        $this->assertNull(CronStagger::step('* * * * *'));
        $this->assertNull(CronStagger::step('0 * * * *'));
        $this->assertNull(CronStagger::step('*/15 9 * * *'));
        $this->assertNull(CronStagger::step('0,30 * * * *'));
        $this->assertNull(CronStagger::step('*/1 * * * *'));
    }

    public function testEveryStepJobStillRunsExactlyOncePerWindow(): void
    {
        foreach (['automation_recipes', 'email_booking_drip', 'ai_followups', 'x'] as $key) {
            foreach ([2, 5, 10, 15, 30] as $n) {
                $hits = 0;
                for ($m = 0; $m < 60; $m++) {
                    $hits += CronStagger::isDue($key, $n, $m) ? 1 : 0;
                }
                $this->assertSame(60 / $n, $hits, "{$key} */{$n}");
            }
        }
    }

    public function testRealScheduleNoLongerStartsEverythingOnTheSameMinute(): void
    {
        $jobs = require __DIR__ . '/../../cron/schedule.php';
        $perMinute = array_fill(0, 15, 0);
        $steppers = 0;
        foreach ($jobs as $key => $job) {
            if (CronStagger::step((string) $job['when']) === 15) {
                $steppers++;
                for ($m = 0; $m < 15; $m++) {
                    $perMinute[$m] += CronStagger::isDue($key, 15, $m) ? 1 : 0;
                }
            }
        }
        $this->assertGreaterThan(3, $steppers, 'فيه كرونات */15 كفاية عشان الاختبار يبقى له معنى');
        $this->assertLessThan($steppers, max($perMinute), 'مش كلهم يشتغلوا في نفس الدقيقة');
    }
}
