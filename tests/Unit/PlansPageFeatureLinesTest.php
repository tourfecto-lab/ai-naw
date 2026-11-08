<?php

use PHPUnit\Framework\TestCase;

/** صفحة /plans: مفيش «0 رسالة» ولا أصفار، والخدمة المقفولة بتظهر «قريبًا» (زي /pricing). */
final class PlansPageFeatureLinesTest extends TestCase
{
    protected function setUp(): void
    {
        if (!class_exists('SubscriptionController')) {
            require_once dirname(__DIR__, 2) . '/app/Controllers/SubscriptionController.php';
        }
    }

    public function testClosedServicesShowComingSoonNotZero(): void
    {
        $lines = SubscriptionController::planFeatureLines('professional', [
            'multiple_websites' => 3, 'ai_analysis' => 50, 'competitor_analysis' => 0,
            'chat_credits' => 0, 'review_credits' => 0, 'auto_pilot' => false, 'advanced_analytics' => true,
        ]);
        $text = implode("\n", $lines);
        $this->assertStringNotContainsString('0 رسالة', $text);
        $this->assertStringNotContainsString('0 رد', $text);
        $this->assertStringNotContainsString('0 تحليل منافسين', $text);
        $this->assertStringContainsString('الشات الذكي للرسائل: قريبًا', $text);
        $this->assertStringContainsString('حتى 3 مواقع', $text);
    }

    public function testContentPlanShowsItsOwnAllowances(): void
    {
        $lines = implode("\n", SubscriptionController::planFeatureLines('content-pro', [
            'multiple_websites' => 1, 'ai_analysis' => 0, 'articles' => 12, 'media_images' => 40, 'media_videos' => 0,
            'website_generations' => 5, 'chat_credits' => 0, 'review_credits' => 0,
        ]));
        $this->assertStringContainsString('12 مقال', $lines);
        $this->assertStringContainsString('40 صورة', $lines);
        $this->assertStringNotContainsString('فيديو', $lines);
        $this->assertStringNotContainsString('0 تحليل AI', $lines);
    }

    public function testPaidChatCreditsStillShown(): void
    {
        $lines = implode("\n", SubscriptionController::planFeatureLines('chat-pro', ['chat_credits' => 1500, 'review_credits' => 20]));
        $this->assertStringContainsString('1,500 رسالة شات', $lines);
        $this->assertStringContainsString('20 رد على مراجعات', $lines);
    }
}
