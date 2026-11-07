<?php

/** A model's lack of flagged claims cannot substitute for review of an article. */
final class SeoEditorialReview
{
    public static function fingerprint(array $task): string
    {
        return hash('sha256', json_encode([
            'title' => (string) ($task['title'] ?? ''),
            'body' => (string) ($task['expected_value'] ?? ''),
        ], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));
    }

    public static function stamp(array $task, int $userId): array
    {
        return ['user_id' => $userId, 'content_hash' => self::fingerprint($task),
            'reviewed_at' => gmdate('c'), 'basis' => 'explicit_customer_article_review'];
    }

    public static function approved(array $task): bool
    {
        $evidence = $task['evidence'] ?? json_decode((string) ($task['evidence_json'] ?? ''), true) ?? [];
        $review = $evidence['editorial_review'] ?? [];
        return ($task['kind'] ?? '') === 'content'
            && (int) ($review['user_id'] ?? 0) === (int) ($task['user_id'] ?? -1)
            && ($review['basis'] ?? '') === 'explicit_customer_article_review'
            && is_string($review['content_hash'] ?? null)
            && hash_equals(self::fingerprint($task), $review['content_hash']);
    }
}
