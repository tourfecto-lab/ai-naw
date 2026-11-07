<?php

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../../app/Services/AiVisibility/AiVisibilityAlertService.php';

class AiVisibilityAlertServiceTest extends TestCase
{
    private function metrics(array $trend): array
    {
        return ['providers' => ['openai' => ['trend' => $trend]]];
    }

    private function week(string $w, int $q, ?float $sov, ?float $cit = null): array
    {
        return ['week' => $w, 'questions' => $q, 'expected_questions' => 10, 'partial' => $q < 10,
            'cohort_hash' => 'same-approved-questions-and-model', 'citation_questions' => $q,
            'share_of_voice' => $sov, 'citation_rate' => $cit];
    }

    public function testMentionLost(): void
    {
        $a = AiVisibilityAlertService::detect($this->metrics([$this->week('2026-10-26', 10, 0.4), $this->week('2026-11-02', 10, 0.0)]));
        $this->assertSame('mention_lost', $a[0]['kind']);
    }

    public function testBigDropAndCitationLost(): void
    {
        $a = AiVisibilityAlertService::detect($this->metrics([$this->week('2026-10-26', 10, 0.8, 0.5), $this->week('2026-11-02', 10, 0.4, 0.0)]));
        $this->assertSame(['sov_drop', 'citation_lost'], array_column($a, 'kind'));
    }

    public function testSmallDropAndPartialSamplesDoNotAlert(): void
    {
        $this->assertSame([], AiVisibilityAlertService::detect($this->metrics([$this->week('a', 10, 0.5), $this->week('b', 10, 0.4)])));
        $this->assertSame([], AiVisibilityAlertService::detect($this->metrics([$this->week('a', 10, 0.5), $this->week('b', 2, 0.0)])));
        $this->assertSame([], AiVisibilityAlertService::detect($this->metrics([$this->week('a', 10, 0.5)])));
    }

    public function testMessageIsHonestAboutSampling(): void
    {
        [$title, $body] = AiVisibilityAlertService::message([['provider' => 'openai', 'kind' => 'mention_lost', 'from' => 0.4, 'to' => 0.0, 'week' => 'x']]);
        $this->assertStringContainsString('ChatGPT', $body);
        $this->assertStringContainsString('40%', $body);
    }

    public function testFiveAnswersOfTwentyAndChangedCohortsDoNotAlert(): void
    {
        $old = $this->week('2026-10-26', 20, 0.75);
        $current = $this->week('2026-11-02', 5, 0.0);
        $current['expected_questions'] = 20;
        $current['partial'] = true;
        $this->assertSame([], AiVisibilityAlertService::detect($this->metrics([$old, $current])));
        $current = $this->week('2026-11-02', 20, 0.0);
        $current['cohort_hash'] = 'different-questions-or-model';
        $this->assertSame([], AiVisibilityAlertService::detect($this->metrics([$old, $current])));
    }

    public function testPartialCurrentWeekDoesNotFallBackToAnOlderDrop(): void
    {
        $this->assertSame([], AiVisibilityAlertService::detect($this->metrics([
            $this->week('2026-10-19', 10, 0.9), $this->week('2026-10-26', 10, 0.0), $this->week('2026-11-02', 2, 0.0),
        ])));
    }

    public function testUnknownCitationResultsDoNotProveCitationLoss(): void
    {
        $old = $this->week('2026-10-26', 10, 0.5, 0.5);
        $current = $this->week('2026-11-02', 10, 0.5, 0.0);
        $current['citation_questions'] = 5;
        $this->assertSame([], AiVisibilityAlertService::detect($this->metrics([$old, $current])));
    }
}
