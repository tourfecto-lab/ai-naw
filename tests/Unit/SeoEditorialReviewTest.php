<?php
use PHPUnit\Framework\TestCase;
require_once __DIR__ . '/../../app/Services/SeoExpert/SeoEditorialReview.php';

final class SeoEditorialReviewTest extends TestCase
{
    public function testReviewIsBoundToTheCustomerAndExactArticle(): void
    {
        $task = ['kind' => 'content', 'user_id' => 7, 'title' => 'A real trip', 'expected_value' => 'Facts reviewed by its owner.'];
        $this->assertFalse(SeoEditorialReview::approved($task));
        $task['evidence'] = ['editorial_review' => SeoEditorialReview::stamp($task, 7)];
        $this->assertTrue(SeoEditorialReview::approved($task));
        $this->assertFalse(SeoEditorialReview::approved(array_replace($task, ['user_id' => 8])));
        $this->assertFalse(SeoEditorialReview::approved(array_replace($task, ['expected_value' => 'Unreviewed new claims.'])));
        $this->assertFalse(SeoEditorialReview::approved(array_replace($task, ['title' => 'A new unreviewed title'])));
    }
}
