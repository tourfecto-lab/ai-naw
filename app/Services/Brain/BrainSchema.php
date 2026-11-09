<?php
/** جدول قرارات العقل وقت التشغيل (الهجرات بتتطبق يدوي على السيرفر). DDL مايتعملش جوه transaction. */
final class BrainSchema
{
    private static bool $ready = false;
    private static ?bool $extras = null;
    private static ?bool $tripSites = null;
    private static ?bool $aiceoMeasurements = null;
    private static ?bool $aiceoCommands = null;

    public static function ensure(Database $db): void
    {
        if (self::$ready) return;
        $pdo = $db->getConnection();
        if ($pdo->inTransaction()) throw new RuntimeException('Install brain schema before starting transactions');
        $dir = dirname(__DIR__, 3) . '/database/migrations/';
        foreach (['brain_decisions' => '2026_10_29_000003_strategic_brain.sql', 'brain_sharing' => '2026_10_29_000004_brain_shared_market.sql',
            'market_signals' => '2026_10_29_000004_brain_shared_market.sql', 'market_fetch_log' => '2026_10_29_000004_brain_shared_market.sql',
            'brain_settings' => '2026_10_29_000005_brain_settings.sql',
            'aiceo_decisions' => '2026_10_29_000006_ai_ceo_foundation.sql', 'aiceo_memory' => '2026_10_29_000006_ai_ceo_foundation.sql', 'aiceo_activity' => '2026_10_29_000006_ai_ceo_foundation.sql',
            'tbi_reports' => '2026_10_29_000007_tourism_business_intelligence.sql', 'tbi_consent_events' => '2026_10_29_000007_tourism_business_intelligence.sql',
            'tbi_suppression' => '2026_10_29_000007_tourism_business_intelligence.sql', 'tbi_merges' => '2026_10_29_000007_tourism_business_intelligence.sql',
            'tbi_crm_handoffs' => '2026_10_29_000008_ai_ceo_sales.sql', 'aiceo_brand_audits' => '2026_10_29_000009_ai_ceo_brand.sql',
            'aiceo_ops_checks' => '2026_10_29_000010_ai_ceo_ops.sql', 'aiceo_incidents' => '2026_10_29_000010_ai_ceo_ops.sql', 'aiceo_dev_backlog' => '2026_10_29_000010_ai_ceo_ops.sql',
            'aiceo_cost_items' => '2026_10_29_000011_ai_ceo_finance.sql', 'aiceo_goals' => '2026_10_29_000011_ai_ceo_finance.sql', 'aiceo_goal_tasks' => '2026_10_29_000011_ai_ceo_finance.sql',
            'aiceo_health_scores' => '2026_10_29_000012_ai_ceo_executive.sql', 'aiceo_competitors' => '2026_10_29_000012_ai_ceo_executive.sql'] as $table => $file) {
            if ($db->query("SELECT 1 FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=?", [$table])) continue;
            // نفس تعريف الجدول من ملف الهجرة بالظبط (مصدر واحد للحقيقة)
            if (!preg_match('/CREATE TABLE IF NOT EXISTS ' . $table . ' \\(.*?\\) ENGINE=[^;]+;/s', (string) file_get_contents($dir . $file), $m)) throw new RuntimeException('Brain migration missing: ' . $table);
            $pdo->exec($m[0]);
        }
        self::$ready = true;
    }

    /** جدول ربط الرحلات بالمواقع. منفصل: لو السيرفر رفض DDL العقل بيشتغل من غير ربط. */
    public static function ensureTripSites(Database $db): bool
    {
        if (self::$tripSites !== null) return self::$tripSites;
        try {
            if ($db->query("SELECT 1 FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='brain_trip_sites'")) return self::$tripSites = true;
            $pdo = $db->getConnection();
            if ($pdo->inTransaction()) return false;
            $sql = (string) file_get_contents(dirname(__DIR__, 3) . '/database/migrations/2026_11_09_000001_brain_trip_sites.sql');
            if (!preg_match('/CREATE TABLE IF NOT EXISTS brain_trip_sites \\(.*?\\) ENGINE=[^;]+;/s', $sql, $m)) return self::$tripSites = false;
            $pdo->exec($m[0]);
            return self::$tripSites = true;
        } catch (Throwable $e) {
            if (class_exists('Logger')) Logger::warning('Brain trip-sites schema unavailable', ['error' => $e->getMessage()]);
            return self::$tripSites = false;
        }
    }

    /** جدول قياس أثر قرارات AI CEO. منفصل: لو السيرفر رفض DDL القرارات تفضل شغالة من غير قياس. */
    public static function ensureAiCeoMeasurements(Database $db): bool
    {
        if (self::$aiceoMeasurements !== null) return self::$aiceoMeasurements;
        try {
            if ($db->query("SELECT 1 FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='aiceo_measurements'")) return self::$aiceoMeasurements = true;
            $pdo = $db->getConnection();
            if ($pdo->inTransaction()) return false;
            $sql = (string) file_get_contents(dirname(__DIR__, 3) . '/database/migrations/2026_11_09_000002_aiceo_measurements.sql');
            if (!preg_match('/CREATE TABLE IF NOT EXISTS aiceo_measurements \\(.*?\\) ENGINE=[^;]+;/s', $sql, $m)) return self::$aiceoMeasurements = false;
            $pdo->exec($m[0]);
            return self::$aiceoMeasurements = true;
        } catch (Throwable $e) {
            if (class_exists('Logger')) Logger::warning('AI CEO measurements schema unavailable', ['error' => $e->getMessage()]);
            return self::$aiceoMeasurements = false;
        }
    }

    /** جدول أوامر الشات لـ AI CEO. منفصل: لو السيرفر رفض DDL الشات يفضل بيجاوب بس من غير تنفيذ. */
    public static function ensureAiCeoCommands(Database $db): bool
    {
        if (self::$aiceoCommands !== null) return self::$aiceoCommands;
        try {
            if ($db->query("SELECT 1 FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='aiceo_commands'")) return self::$aiceoCommands = true;
            $pdo = $db->getConnection();
            if ($pdo->inTransaction()) return false;
            $sql = (string) file_get_contents(dirname(__DIR__, 3) . '/database/migrations/2026_11_09_000003_aiceo_commands.sql');
            if (!preg_match('/CREATE TABLE IF NOT EXISTS aiceo_commands \\(.*?\\) ENGINE=[^;]+;/s', $sql, $m)) return self::$aiceoCommands = false;
            $pdo->exec($m[0]);
            return self::$aiceoCommands = true;
        } catch (Throwable $e) {
            if (class_exists('Logger')) Logger::warning('AI CEO commands schema unavailable', ['error' => $e->getMessage()]);
            return self::$aiceoCommands = false;
        }
    }

    /**
     * جداول الأهداف والسياسة والذاكرة والسجل. منفصلة عن ensure() عن قصد: لو السيرفر مارضيش يعمل DDL،
     * العقل الأساسي (القرارات) يفضل شغال، والإضافات دي بس هي اللي تتعطل.
     */
    public static function ensureExtras(Database $db): bool
    {
        if (self::$extras !== null) return self::$extras;
        try {
            $pdo = $db->getConnection();
            if ($pdo->inTransaction()) return false;
            $file = dirname(__DIR__, 3) . '/database/migrations/2026_11_04_000001_brain_goals_plan_control.sql';
            $sql = (string) file_get_contents($file);
            foreach (['brain_goals', 'brain_policy', 'brain_prefs', 'brain_memory', 'brain_audit'] as $table) {
                if ($db->query("SELECT 1 FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=?", [$table])) continue;
                if (!preg_match('/CREATE TABLE IF NOT EXISTS ' . $table . ' \\(.*?\\) ENGINE=[^;]+;/s', $sql, $m)) return self::$extras = false;
                $pdo->exec($m[0]);
            }
            return self::$extras = true;
        } catch (Throwable $e) {
            if (class_exists('Logger')) Logger::warning('Brain extras schema unavailable', ['error' => $e->getMessage()]);
            return self::$extras = false;
        }
    }
}
