<?php
/** Runtime fallback for an unapplied 2026_11_09_000010 migration (CREATE TABLE IF NOT EXISTS only, never inside a transaction). */
final class SeoGrowthSchema
{
    private static bool $ready = false;
    public static function ensureSchema(Database $db): void
    {
        if (self::$ready) return;
        $pdo = $db->getConnection();
        if ($pdo->inTransaction()) return;
        $sql = (string) @file_get_contents(dirname(__DIR__, 3) . '/database/migrations/2026_11_09_000010_seo_growth_rank_ai_links.sql');
        foreach (array_filter(array_map('trim', explode(';', preg_replace('/^--.*$/m', '', $sql)))) as $stmt) {
            try { $pdo->exec($stmt); } catch (Throwable $e) { error_log('[SeoGrowthSchema] ' . $e->getMessage()); return; }
        }
        self::$ready = true;
    }
}
