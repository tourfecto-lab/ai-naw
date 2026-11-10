<?php

/**
 * Tourfecto - publish due scheduled articles (backstop for the delayed queue job).
 * Runs through cron/scheduler.php (see cron/schedule.php, key 'publish_due_articles'). Safe to run twice: each article is
 * claimed with a DB lock and published only if it is still 'scheduled' and its approval is still current.
 */

require_once __DIR__ . '/bootstrap.php';

try {
    $stats = (new ScheduledArticlePublisher())->run();
    echo '[' . date('Y-m-d H:i:s') . '] publish_due_articles ' . json_encode($stats) . PHP_EOL;
} catch (Throwable $e) {
    error_log('[publish_due_articles] ' . $e->getMessage());
    echo '[' . date('Y-m-d H:i:s') . '] publish_due_articles failed: ' . $e->getMessage() . PHP_EOL;
    exit(1);
}
