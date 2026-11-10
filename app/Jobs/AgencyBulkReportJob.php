<?php
/** One client's monthly report / SEO summary for an agency. Idempotent via agency_bulk_items claim. */
class AgencyBulkReportJob implements QueueJobInterface
{
    public function handle(array $payload): void
    {
        $r = (new AgencyHubService())->processItem(
            (int) ($payload['agency_id'] ?? 0),
            (int) ($payload['client_user_id'] ?? 0),
            (string) ($payload['kind'] ?? ''),
            (string) ($payload['period'] ?? '')
        );
        if (($r['status'] ?? '') === 'failed') {
            throw new RuntimeException('agency bulk report failed: ' . ($r['error'] ?? ''));
        }
    }
}
