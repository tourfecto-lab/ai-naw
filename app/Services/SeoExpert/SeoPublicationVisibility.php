<?php
require_once __DIR__ . '/SeoPublicationRevision.php';

/** Removal preserves the article and its history; restoration cannot revive an older revision. */
final class SeoPublicationVisibility
{
    public static function available(array $task, string $site): ?string
    {
        $evidence = $task['evidence'] ?? json_decode((string) ($task['evidence_json'] ?? ''), true) ?? [];
        if (!empty($evidence['superseded_by_task_id'])) return null;
        if (SeoPublicationRevision::eligible($task, $site)) return 'withdraw';
        if (($task['status'] ?? '') !== 'reverted' || !empty($task['is_active'])
            || ($evidence['publication_visibility']['state'] ?? '') !== 'withdrawn') return null;
        return SeoPublicationRevision::eligible(array_replace($task, ['status' => 'active', 'is_active' => 1]), $site) ? 'restore' : null;
    }

    public static function transition(array $task, string $site, string $operation): array
    {
        if (!in_array($operation, ['withdraw', 'restore'], true) || self::available($task, $site) !== $operation) {
            throw new InvalidArgumentException('This article cannot be removed or restored in its current state.');
        }
        $evidence = json_decode((string) ($task['evidence_json'] ?? ''), true) ?: [];
        $history = $evidence['publication_visibility']['history'] ?? [];
        $history[] = ['operation' => $operation, 'at' => gmdate('c'), 'user_id' => (int) $task['user_id']];
        $evidence['publication_visibility'] = ['state' => $operation === 'withdraw' ? 'withdrawn' : 'restored',
            'requested_at' => gmdate('c'), 'verification' => 'pending', 'history' => array_slice($history, -100)];
        $evidence['reason'] = $operation === 'withdraw'
            ? 'Article removal requested. The saved text and history are retained. Public removal is pending the connector and website cache refresh.'
            : 'Reviewed article restoration requested at the same URL. Public verification is pending.';
        return ['is_active' => $operation === 'restore' ? 1 : 0,
            'status' => $operation === 'restore' ? 'active' : 'reverted', 'evidence' => $evidence];
    }

    public static function withdrawalObservation(array $context, ?string $expectedUrl = null): string
    {
        if ($expectedUrl !== null && ($context['final_url'] ?? '') !== $expectedUrl) return 'not_measured';
        if (in_array((int) ($context['http_status'] ?? 0), [404, 410], true)) return 'removed';
        return !empty($context['ok']) ? 'still_visible' : 'not_measured';
    }
}
