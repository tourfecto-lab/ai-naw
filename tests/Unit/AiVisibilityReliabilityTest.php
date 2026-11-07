<?php

use PHPUnit\Framework\TestCase;

final class AiVisibilityReliabilityTest extends TestCase
{
    public function testGeographicWordDoesNotBecomeAnInferredBrandAlias(): void
    {
        $brand = ['name' => 'Nile Tours', 'domain' => 'niletours.example', 'aliases' => []];
        $analysis = AiVisibilityDetector::analyze('The Nile is a river in Egypt. Compare independent operators.', [], $brand, []);
        $this->assertFalse($analysis['mentioned_brand']);
        $this->assertNull($analysis['brand_position']);
        $this->assertTrue(AiVisibilityDetector::analyze('Nile Tours offers this itinerary.', [], $brand, [])['mentioned_brand']);
        $aliases = AiVisibilityDetector::aliases('Nile Tours', ['Nile Adventures'], 'niletours.example');
        $this->assertContains('nile adventures', $aliases);
        $this->assertNotContains('nile', $aliases);
        $questions = array_map(static fn ($i) => "What does a Nile cruise include on day $i?", range(1, 10));
        $this->assertCount(10, AiVisibilityQuestions::validate($questions, $aliases));
    }

    public function testTrendsCarryComparableQuestionVersionAndModelCohorts(): void
    {
        $rows = [];
        foreach (['2026-10-26', '2026-11-02'] as $week) {
            foreach (range(1, 10) as $i) $rows[] = [
                'provider' => 'openai', 'week_start' => $week, 'question' => 'Question ' . $i,
                'question_hash' => hash('sha256', (string) $i), 'set_version' => 1, 'model' => 'model-a',
                'mentioned_brand' => $week === '2026-10-26', 'cited_domain' => false, 'competitors_mentioned' => [],
            ];
        }
        $metrics = AiVisibilityMetrics::summarize($rows, 10, '2026-11-07');
        $this->assertSame('mention_lost', AiVisibilityAlertService::detect($metrics)[0]['kind']);
        $rows[0]['model'] = 'model-b';
        $this->assertSame([], AiVisibilityAlertService::detect(AiVisibilityMetrics::summarize($rows, 10, '2026-11-07')));
        $rows[0]['model'] = 'model-a';
        $rows[0]['set_version'] = 2;
        $this->assertSame([], AiVisibilityAlertService::detect(AiVisibilityMetrics::summarize($rows, 10, '2026-11-07')));
        $rows[0]['set_version'] = 1;
        $rows[0]['question_hash'] = hash('sha256', 'different-question');
        $this->assertSame([], AiVisibilityAlertService::detect(AiVisibilityMetrics::summarize($rows, 10, '2026-11-07')));
    }
}
