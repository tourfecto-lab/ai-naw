<?php

/**
 * خدمة مش جاهزة للبيع («قريبًا» في الأسعار) مانوعدش بيها في الإيميل: مسار الشات الذكي بيتبدّل بمسار جاهز وقت الكتابة.
 */

use PHPUnit\Framework\TestCase;

final class OutreachPausedTrackTest extends TestCase
{
    protected function setUp(): void
    {
        $app = dirname(__DIR__, 2) . '/app/Services/PlatformGrowth';
        foreach (['OutreachNeeds', 'OutreachAudit'] as $c) if (!class_exists($c)) require_once $app . '/' . $c . '.php';
        if (!class_exists('PlatformOutreachService')) require_once $app . '/PlatformOutreachService.php';
    }

    public function testChatTrackIsPausedAndOthersAreNot(): void
    {
        $this->assertTrue(OutreachNeeds::isPaused('chat'));
        $this->assertFalse(OutreachNeeds::isPaused('seo'));
        $this->assertFalse(OutreachNeeds::isPaused(null));
    }

    public function testPausedTrackFallsBackToSecondTrackThenSeoOrWebsite(): void
    {
        $this->assertSame('seo', OutreachNeeds::deliverableTrack(['track2' => 'seo'], 'chat'));
        $this->assertSame('social', OutreachNeeds::deliverableTrack(['track2' => 'social', 'website' => ''], 'chat'));
        $this->assertSame('seo', OutreachNeeds::deliverableTrack(['track2' => 'chat', 'website' => 'https://x.test'], 'chat'));
        $this->assertSame('website', OutreachNeeds::deliverableTrack(['track2' => '', 'website' => ''], 'chat'));
        $this->assertSame('reputation', OutreachNeeds::deliverableTrack(['track2' => 'seo'], 'reputation'), 'ready tracks are untouched');
    }

    public function testStepTrackNeverReturnsAPausedTrack(): void
    {
        $lead = ['track' => 'chat', 'track2' => null, 'website' => 'https://x.test'];
        foreach ([1, 2, 3, 4, 5] as $step) {
            $this->assertFalse(OutreachNeeds::isPaused(PlatformOutreachService::stepTrack($lead, $step)[0]), 'step ' . $step);
        }
        $this->assertSame(['seo', 1], PlatformOutreachService::stepTrack($lead, 1));
        $this->assertSame(['reputation', 2], PlatformOutreachService::stepTrack(['track' => 'reputation', 'track2' => 'chat'], 2));
    }

    public function testChatIsNotOfferedAsAnotherService(): void
    {
        $others = OutreachNeeds::otherServices('seo', [['track' => 'chat'], ['track' => 'social']], 8);
        $this->assertNotContains('chat', $others);
        $this->assertContains('social', $others);
    }
}
