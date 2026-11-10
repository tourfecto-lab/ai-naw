<?php

/**
 * Cron backstop for scheduled articles. The normal path is the delayed queue job (PublishScheduledArticleJob); this picks up
 * anything that is due but still 'scheduled' after a grace period (queue worker down, job lost) and publishes it through the
 * SAME job, so approval gating and status checks are identical. Idempotent: a per-article DB lock plus the job's own
 * "status must still be scheduled" check mean running it twice (or next to the queue) publishes once.
 */
class ScheduledArticlePublisher
{
    private Database $db;
    /** @var callable|null fn(): PublishScheduledArticleJob */
    private $jobFactory;

    public function __construct(?Database $db = null, ?callable $jobFactory = null)
    {
        $this->db = $db ?? Database::getInstance();
        $this->jobFactory = $jobFactory;
    }

    /**
     * @return array{due:int,published:int,held:int,skipped:int,failed:int}
     */
    public function run(int $limit = 20, int $graceMinutes = 2): array
    {
        $stats = ['due' => 0, 'published' => 0, 'held' => 0, 'skipped' => 0, 'failed' => 0];
        $rows = $this->db->query(
            "SELECT id, website_id, scheduled_job_id FROM ai_articles
              WHERE status = 'scheduled' AND scheduled_at IS NOT NULL AND scheduled_at <= DATE_SUB(NOW(), INTERVAL " . (int) $graceMinutes . " MINUTE)
              ORDER BY scheduled_at ASC LIMIT " . (int) $limit
        );
        $stats['due'] = count($rows);
        $workflow = new ArticleWorkflowService($this->db);
        foreach ($rows as $row) {
            $id = (int) $row['id'];
            $lock = 'tf_pub_article_' . $id;
            $got = (int) ($this->db->query('SELECT GET_LOCK(?, 0) AS l', [$lock])[0]['l'] ?? 0);
            if ($got !== 1) { $stats['skipped']++; continue; }
            try {
                $fresh = $this->db->query('SELECT status, website_id, scheduled_job_id FROM ai_articles WHERE id = ?', [$id])[0] ?? null;
                if (!$fresh || $fresh['status'] !== 'scheduled') { $stats['skipped']++; continue; }

                if ($workflow->publishBlockReason($id) !== null) {
                    $workflow->hold($id);
                    $stats['held']++;
                    continue;
                }
                $payload = ['article_id' => $id, 'website_id' => (int) $fresh['website_id'], 'draft' => false];
                $jobId = (int) ($fresh['scheduled_job_id'] ?? 0);
                if ($jobId > 0) {
                    $job = $this->db->query('SELECT payload FROM `jobs` WHERE id = ? LIMIT 1', [$jobId])[0] ?? null;
                    $p = $job ? json_decode((string) $job['payload'], true) : null;
                    if (is_array($p)) {
                        $payload['website_id'] = (int) ($p['website_id'] ?? $payload['website_id']);
                        $payload['draft'] = (bool) ($p['draft'] ?? false);
                    }
                }
                $handler = $this->jobFactory ? call_user_func($this->jobFactory) : new PublishScheduledArticleJob();
                $handler->handle($payload);
                $after = (string) ($this->db->query('SELECT status FROM ai_articles WHERE id = ?', [$id])[0]['status'] ?? '');
                $after === 'published' ? $stats['published']++ : $stats['failed']++;
                if ($jobId > 0) $this->db->query("DELETE FROM `jobs` WHERE id = ? AND status = 'pending'", [$jobId]);
            } catch (Throwable $e) {
                $stats['failed']++;
                error_log('[ScheduledArticlePublisher] article ' . $id . ': ' . $e->getMessage());
            } finally {
                $this->db->query('SELECT RELEASE_LOCK(?)', [$lock]);
            }
        }
        return $stats;
    }
}
