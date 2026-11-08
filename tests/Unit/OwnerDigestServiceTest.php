<?php

use PHPUnit\Framework\TestCase;

final class OwnerDigestServiceTest extends TestCase
{
    // الاثنين 2026-11-09 12:00 UTC (مش أحد)
    private const MON = 1794225600;

    private function check(string $key, string $status, string $msg = 'm', ?string $action = 'خطوة'): array
    {
        return ['key' => $key, 'label' => 'L-' . $key, 'status' => $status, 'message' => $msg, 'action' => $action];
    }

    private function health(array $checks, array $jobs = []): array
    {
        return ['sections' => ['x' => ['title' => 'T', 'checks' => $checks], 'cron' => ['title' => 'C', 'checks' => [], 'jobs' => $jobs]]];
    }

    public function testEverythingFineHasNoItemsAndIsSilent(): void
    {
        $d = OwnerDigestService::compose(['health' => $this->health([$this->check('a', 'ok'), $this->check('p', 'protected', 'الحماية شغالة')]),
            'journal' => [['text' => 'أعدت 2 مهمة']], 'queue_done' => 10], self::MON);
        $this->assertFalse($d['has_items']);
        $this->assertSame([], $d['needs_owner']);
        $this->assertStringContainsString('مفيش حاجة محتاجاك', $d['text']);
        $this->assertStringContainsString('أعدت 2 مهمة', $d['text']);
    }

    public function testOnlyOwnerItemsAreNumberedWithPageAndAction(): void
    {
        $health = $this->health([
            $this->check('scheduler', 'ok'),
            $this->check('migrations', 'warn', '12 ملف لسه ماتطبقش', 'دوس طبّق'),
            $this->check('integrations_required', 'fail', 'ناقص: البريد', 'حط المفاتيح'),
            $this->check('php', 'warn', 'قديمة'),
            $this->check('outreach_window', 'warn', 'خارج المواعيد'),
            $this->check('outreach_enabled', 'protected', 'متوقفة حماية'),
        ]);
        $d = OwnerDigestService::compose(['health' => $health], self::MON);
        $this->assertTrue($d['has_items']);
        $this->assertCount(2, $d['needs_owner']);
        $this->assertSame('integrations_required', $d['needs_owner'][0]['key']); // الحرج الأول
        $this->assertSame(1, $d['needs_owner'][0]['n']);
        $this->assertSame('/admin/integrations', $d['needs_owner'][0]['link']);
        $this->assertStringContainsString('1) L-integrations_required', $d['text']);
        $this->assertStringContainsString('2) L-migrations', $d['text']);
        $this->assertStringNotContainsString('قديمة', $d['text']);
        $this->assertSame(['L-outreach_enabled: متوقفة حماية'], $d['protected']);
        $this->assertStringContainsString('اتحمى تلقائيًا', $d['text']);
    }

    public function testErrorLoopAndParkedJobsBecomeOwnerItemsOnce(): void
    {
        $loop = ['key' => 'abc', 'count' => 96, 'message' => 'Query Error', 'sample' => '', 'area' => 'جدول reviews'];
        $chk = $this->check('app_errors', 'warn');
        $chk['loop'] = true;
        $d = OwnerDigestService::compose(['health' => $this->health([$chk]), 'loops' => [$loop], 'parked' => 3], self::MON);
        $this->assertCount(2, $d['needs_owner']);
        $this->assertStringContainsString('96 مرة', $d['needs_owner'][0]['title']);
        $this->assertStringContainsString('جدول reviews', $d['needs_owner'][0]['title']);
        $this->assertStringContainsString('3 مهمة خلفية', $d['needs_owner'][1]['title']);
    }

    public function testOwnerChoiceIsOnlyRemindedWeeklyButAlwaysShownOnOverview(): void
    {
        $h = $this->health([$this->check('integrations_owner_choice', 'warn', 'Paymob لسه')]);
        $mon = OwnerDigestService::compose(['health' => $h], self::MON);
        $this->assertFalse($mon['has_items']);
        $this->assertCount(1, $mon['needs_owner_all']);
        $sun = OwnerDigestService::compose(['health' => $h], self::MON - 86400);
        $this->assertTrue($sun['has_items']);
    }

    public function testQuietHours(): void
    {
        $this->assertTrue(OwnerDigestService::isQuietHour(23, 22, 8));
        $this->assertTrue(OwnerDigestService::isQuietHour(3, 22, 8));
        $this->assertFalse(OwnerDigestService::isQuietHour(8, 22, 8));
        $this->assertFalse(OwnerDigestService::isQuietHour(12, 22, 8));
        $this->assertFalse(OwnerDigestService::isQuietHour(5, 5, 5));
    }
}
