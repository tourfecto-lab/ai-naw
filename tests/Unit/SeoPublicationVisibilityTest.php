<?php
use PHPUnit\Framework\TestCase;
require_once __DIR__ . '/../../app/Services/SeoExpert/SeoPublicationVisibility.php';

final class SeoPublicationVisibilityTest extends TestCase
{
    private function article(): array
    {
        return ['kind' => 'content', 'user_id' => 7, 'status' => 'verified', 'is_active' => 1,
            'external_post_id' => null, 'published_url' => 'https://trip.test/guides/nile',
            'expected_value' => 'Preserved article', 'evidence_json' => '{"old_observation":true}'];
    }
    public function testWithdrawalAndRestorationPreserveHistoryWithoutDeletingText(): void
    {
        $article = $this->article();
        $change = SeoPublicationVisibility::transition($article, 'https://trip.test', 'withdraw');
        $this->assertSame(0, $change['is_active']);
        $this->assertTrue($change['evidence']['old_observation']);
        $this->assertSame('pending', $change['evidence']['publication_visibility']['verification']);
        $withdrawn = array_replace($article, ['is_active' => 0, 'status' => 'reverted', 'evidence_json' => json_encode($change['evidence'])]);
        $this->assertSame('restore', SeoPublicationVisibility::available($withdrawn, 'https://trip.test'));
        $restored = SeoPublicationVisibility::transition($withdrawn, 'https://trip.test', 'restore');
        $this->assertSame(1, $restored['is_active']);
        $this->assertCount(2, $restored['evidence']['publication_visibility']['history']);
        $this->assertSame('Preserved article', $withdrawn['expected_value']);
    }
    public function testForeignWordpressAndSupersededArticlesCannotBeChanged(): void
    {
        $this->assertNull(SeoPublicationVisibility::available($this->article(), 'https://other.test'));
        $this->assertNull(SeoPublicationVisibility::available(array_replace($this->article(), ['external_post_id' => 21]), 'https://trip.test'));
        $this->assertNull(SeoPublicationVisibility::available(array_replace($this->article(), ['evidence_json' => '{"superseded_by_task_id":99}']), 'https://trip.test'));
    }
    public function testRemovalIsNotClaimedOnNetworkOrServerFailure(): void
    {
        $this->assertSame('removed', SeoPublicationVisibility::withdrawalObservation(['http_status' => 410, 'ok' => false]));
        $this->assertSame('still_visible', SeoPublicationVisibility::withdrawalObservation(['http_status' => 200, 'ok' => true]));
        $this->assertSame('not_measured', SeoPublicationVisibility::withdrawalObservation(['http_status' => 503, 'ok' => false]));
        $this->assertSame('not_measured', SeoPublicationVisibility::withdrawalObservation(['http_status'=>404,'final_url'=>'https://other.test/'], 'https://trip.test/guides/nile'));
    }
}
