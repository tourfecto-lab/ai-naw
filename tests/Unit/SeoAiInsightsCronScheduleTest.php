<?php

use PHPUnit\Framework\TestCase;

/** The AI-answer tone classification only ran when a customer pressed the button; it now runs daily. */
final class SeoAiInsightsCronScheduleTest extends TestCase
{
    public function testSentimentCronIsScheduledDailyAfterTheMorningMeasurements(): void
    {
        $jobs = require __DIR__ . '/../../cron/schedule.php';
        $job = $jobs['seo_ai_insights'] ?? null;

        $this->assertIsArray($job);
        $this->assertSame('seo_ai_insights.php', $job['file']);
        $this->assertFileExists(__DIR__ . '/../../cron/' . $job['file']);
        $this->assertTrue($job['enabled']);
        $this->assertMatchesRegularExpression('/^\d+ \d+ \* \* \*$/', $job['when'], 'once a day');
        [$minute, $hour] = array_map('intval', explode(' ', $job['when']));
        $this->assertGreaterThan(6 * 60 + 30, $hour * 60 + $minute, 'after the 06:00 weekly and 06:30 daily AI answer checks');
        $this->assertSame(1, count(array_filter($jobs, static fn (array $j): bool => $j['file'] === 'seo_ai_insights.php')), 'scheduled once');
    }
}
