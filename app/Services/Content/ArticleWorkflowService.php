<?php

/**
 * Article workflow: draft -> approved -> scheduled -> published.
 *
 * Approval is stored beside ai_articles (article_approvals) together with a hash of the content that was approved.
 * An edit after approval changes the hash, so the approval stops counting: the article is "needs re-approval" and neither
 * the schedule endpoint nor the publishing job/cron will release it. ai_articles.status (and its enum) is not touched.
 */
class ArticleWorkflowService
{
    private static bool $ready = false;
    private Database $db;

    public function __construct(?Database $db = null)
    {
        $this->db = $db ?? Database::getInstance();
        self::ensureTables($this->db);
    }

    public static function ensureTables(Database $db): void
    {
        if (self::$ready) return;
        try {
            $pdo = $db->getConnection();
            $pdo->exec("CREATE TABLE IF NOT EXISTS article_approvals (
                article_id INT NOT NULL PRIMARY KEY, user_id INT NOT NULL, content_hash CHAR(64) NOT NULL,
                approved_by INT NOT NULL, approved_at DATETIME NOT NULL, KEY idx_article_approvals_user (user_id)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
            $pdo->exec("CREATE TABLE IF NOT EXISTS article_derivatives (
                id INT AUTO_INCREMENT PRIMARY KEY, article_id INT NOT NULL, user_id INT NOT NULL, kind VARCHAR(20) NOT NULL,
                body MEDIUMTEXT NOT NULL, lang VARCHAR(10) NOT NULL DEFAULT 'en', source_hash CHAR(64) NULL,
                created_at DATETIME NOT NULL, updated_at DATETIME NOT NULL,
                UNIQUE KEY uq_article_kind (article_id, kind), KEY idx_article_derivatives_user (user_id)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
            $pdo->exec("CREATE TABLE IF NOT EXISTS article_variants (
                article_id INT NOT NULL PRIMARY KEY, source_article_id INT NOT NULL, user_id INT NOT NULL, lang VARCHAR(10) NOT NULL,
                created_at DATETIME NOT NULL, UNIQUE KEY uq_variant_source_lang (source_article_id, lang), KEY idx_article_variants_user (user_id)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
            self::$ready = true;
        } catch (Throwable $e) {
            error_log('[ArticleWorkflowService] tables unavailable: ' . $e->getMessage());
        }
    }

    /** Hash of everything that is published (an edit to any of it voids the approval). */
    public static function contentHash(array $article): string
    {
        return hash('sha256', json_encode([
            trim((string) ($article['title'] ?? '')),
            trim((string) ($article['meta_description'] ?? '')),
            trim((string) ($article['slug'] ?? '')),
            str_replace("\r\n", "\n", trim((string) ($article['content'] ?? ''))),
            (string) ($article['faqs_json'] ?? ''),
        ], JSON_UNESCAPED_UNICODE));
    }

    private function articleRow(int $articleId): ?array
    {
        return $this->db->query('SELECT * FROM ai_articles WHERE id = ? LIMIT 1', [$articleId])[0] ?? null;
    }

    public function approvalRow(int $articleId): ?array
    {
        try {
            return $this->db->query('SELECT * FROM article_approvals WHERE article_id = ? LIMIT 1', [$articleId])[0] ?? null;
        } catch (Throwable $e) {
            return null;
        }
    }

    /** Approved AND not edited since. */
    public function isApprovalCurrent(int $articleId): bool
    {
        $row = $this->approvalRow($articleId);
        $article = $this->articleRow($articleId);
        return $row !== null && $article !== null && hash_equals((string) $row['content_hash'], self::contentHash($article));
    }

    /** Workflow state shown to the owner and in the content calendar. */
    public function state(array $article): array
    {
        $status = (string) $article['status'];
        $row = $this->approvalRow((int) $article['id']);
        $current = $row !== null && hash_equals((string) $row['content_hash'], self::contentHash($article));
        $stale = $row !== null && !$current;
        $state = match (true) {
            $status === 'published' => 'published',
            $status === 'scheduled' => 'scheduled',
            $status === 'generating' => 'writing',
            $status === 'failed' => 'failed',
            $current => 'approved',
            $stale => 'needs_reapproval',
            default => 'draft',
        };
        return [
            'state' => $state,
            'approved' => $current,
            'needs_reapproval' => $stale,
            'approved_at' => $row['approved_at'] ?? null,
            'scheduled_at' => $status === 'scheduled' ? ($article['scheduled_at'] ?? null) : null,
            // a scheduled article whose content changed after approval is held back at publish time
            'will_be_held' => $status === 'scheduled' && $stale,
        ];
    }

    /** @return array{success:bool,error?:string,state?:array} */
    public function approve(int $articleId, int $ownerId, int $actorId): array
    {
        $a = $this->articleRow($articleId);
        if (!$a || (int) $a['user_id'] !== $ownerId) return ['success' => false, 'error' => 'not_found'];
        if (!in_array($a['status'], ['completed', 'schedule_failed', 'publish_failed'], true)) {
            return ['success' => false, 'error' => 'not_ready'];
        }
        if (trim((string) $a['title']) === '' || trim(strip_tags((string) $a['content'])) === '') {
            return ['success' => false, 'error' => 'empty'];
        }
        $this->db->query(
            'INSERT INTO article_approvals (article_id, user_id, content_hash, approved_by, approved_at) VALUES (?, ?, ?, ?, NOW())
             ON DUPLICATE KEY UPDATE content_hash = VALUES(content_hash), approved_by = VALUES(approved_by), approved_at = NOW()',
            [$articleId, $ownerId, self::contentHash($a), $actorId]
        );
        return ['success' => true, 'state' => $this->state($this->articleRow($articleId))];
    }

    /** Withdraw the approval (not while scheduled/published - cancel the schedule first). */
    public function revoke(int $articleId, int $ownerId): array
    {
        $a = $this->articleRow($articleId);
        if (!$a || (int) $a['user_id'] !== $ownerId) return ['success' => false, 'error' => 'not_found'];
        if (in_array($a['status'], ['scheduled', 'published'], true)) return ['success' => false, 'error' => 'locked'];
        $this->db->query('DELETE FROM article_approvals WHERE article_id = ?', [$articleId]);
        return ['success' => true, 'state' => $this->state($a)];
    }

    /**
     * Gate used right before anything is released. An article that went through the approval step must still match the
     * approved content; articles with no approval record (scheduled before this feature existed) keep the old behaviour.
     * @return string|null reason when it must NOT be published
     */
    public function publishBlockReason(int $articleId): ?string
    {
        if ($this->approvalRow($articleId) === null) return null;
        return $this->isApprovalCurrent($articleId) ? null : 'edited_after_approval';
    }

    /**
     * An approved+scheduled article was edited: take it off the schedule (back to a draft that needs re-approval), drop the
     * pending queue job and tell the owner. Never publishes.
     */
    public function hold(int $articleId): void
    {
        $a = $this->articleRow($articleId);
        if (!$a || $a['status'] !== 'scheduled') return;
        $jobId = (int) ($a['scheduled_job_id'] ?? 0);
        if ($jobId > 0) {
            try {
                $this->db->query("DELETE FROM `jobs` WHERE id = ? AND status = 'pending'", [$jobId]);
            } catch (Throwable $e) {
                // the job re-checks status/approval itself, so a leftover row is harmless
            }
        }
        $note = 'اتعدّل بعد الموافقة عليه، فتوقّف النشر المجدول. راجعه ووافق عليه تاني وبعدين جدوله.';
        $this->db->query("UPDATE ai_articles SET status = 'completed', scheduled_at = NULL, scheduled_job_id = NULL, error_message = ? WHERE id = ? AND status = 'scheduled'", [$note, $articleId]);
        if (class_exists('Notification')) {
            try {
                Notification::notify((int) $a['user_id'], 'article_needs_reapproval', 'مقال مجدول محتاج موافقة تاني', 'مقال "' . $a['title'] . '" اتعدّل بعد الموافقة فاتشال من الجدولة. وافق عليه من جديد عشان يتنشر.', '/content-plus?article=' . $articleId);
            } catch (Throwable $e) {
                error_log('[ArticleWorkflowService] notify failed: ' . $e->getMessage());
            }
        }
    }

    /** Preview payload: what would be published, sanitised. */
    public function preview(int $articleId, int $ownerId): ?array
    {
        $row = $this->articleRow($articleId);
        if (!$row || (int) $row['user_id'] !== $ownerId) return null;
        $article = (new AIArticle())->find($articleId);
        if (!$article) return null;
        return [
            'article_id' => $articleId,
            'title' => (string) $row['title'],
            'meta' => (string) $row['meta_description'],
            'lang' => (string) $row['target_language'],
            'words' => (int) $row['word_count'],
            'html' => HostedBlogService::clean(ContentFormatter::markdownToHtml($article->contentForPresentation())),
            'workflow' => $this->state($row),
        ];
    }
}
