<?php

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../../tools/migration_report.php';

/** Raw SQL catalog fixtures prove the missing prerequisite without PHP schema repairs. */
final class SubscriptionPlanWebsiteLimitMigrationTest extends TestCase
{
    private const PREREQUISITE = '2026_10_10_000001_subscription_plan_website_limit.sql';
    private PDO $pdo;
    private string $plans;
    private string $display;

    protected function setUp(): void
    {
        $this->pdo = Database::getInstance()->getConnection();
        $this->assertSame(TOURFECTO_TEST_DB, $this->pdo->query('SELECT DATABASE()')->fetchColumn());
        $suffix = bin2hex(random_bytes(5));
        $this->plans = 'test_catalog_plans_' . $suffix;
        $this->display = 'test_catalog_display_' . $suffix;
    }

    protected function tearDown(): void
    {
        if (isset($this->plans)) $this->pdo->exec('DROP TABLE IF EXISTS `' . $this->plans . '`');
        if (isset($this->display)) $this->pdo->exec('DROP TABLE IF EXISTS `' . $this->display . '`');
    }

    private function apply(string $file, ?callable $select = null): void
    {
        $sql = (string) file_get_contents(__DIR__ . '/../../database/migrations/' . $file);
        foreach (SqlStatementSplitter::split($sql) as $statement) {
            if ($select !== null && !$select($statement)) continue;
            $statement = str_replace(['subscription_plans', 'plan_pricing_display'], [$this->plans, $this->display], $statement);
            $result = $this->pdo->query($statement);
            if ($result !== false) {
                if ($result->columnCount() > 0) $result->fetchAll();
                $result->closeCursor();
            }
        }
    }

    private function createCatalog(): void
    {
        $this->apply('2026_07_25_000026_create_subscription_plans_table.sql');
    }

    private function column(): array
    {
        $statement = $this->pdo->prepare("SELECT COLUMN_TYPE,IS_NULLABLE,COLUMN_DEFAULT,COLUMN_COMMENT FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=? AND COLUMN_NAME='websites_limit'");
        $statement->execute([$this->plans]);
        return $statement->fetch(PDO::FETCH_ASSOC) ?: [];
    }

    private function snapshot(): array
    {
        return $this->pdo->query('SELECT plan_code,price,is_active,features_json FROM `' . $this->plans . '` ORDER BY plan_code')->fetchAll(PDO::FETCH_ASSOC);
    }

    public function testMissingColumnIsAddedWithoutChangingExistingPricesFeaturesOrActivation(): void
    {
        $this->createCatalog();
        $this->assertSame([], $this->column());
        $before = $this->snapshot();
        $this->apply(self::PREREQUISITE);
        $column = $this->column();
        $this->assertSame('NO', $column['IS_NULLABLE']);
        $this->assertSame(0, (int) $column['COLUMN_DEFAULT']);
        $this->assertSame($before, $this->snapshot());
        $this->assertSame(0, (int) $this->pdo->query('SELECT SUM(websites_limit) FROM `' . $this->plans . '`')->fetchColumn());
        $this->apply(self::PREREQUISITE);
        $this->assertSame($column, $this->column());
        $this->assertSame($before, $this->snapshot());
    }

    public function testConfiguredColumnAndItsZeroNullAndCustomLimitsRemainUntouched(): void
    {
        $this->createCatalog();
        $this->pdo->exec('ALTER TABLE `' . $this->plans . '` ADD COLUMN websites_limit SMALLINT NULL DEFAULT NULL COMMENT \'Configured website allowance\'');
        $this->pdo->exec("UPDATE `" . $this->plans . "` SET websites_limit=CASE plan_code WHEN 'starter_monthly' THEN 17 WHEN 'starter_yearly' THEN 0 WHEN 'professional_monthly' THEN -1 ELSE NULL END");
        $column = $this->column();
        $before = $this->snapshot();
        $limits = $this->pdo->query('SELECT plan_code,websites_limit FROM `' . $this->plans . '` ORDER BY plan_code')->fetchAll(PDO::FETCH_ASSOC);
        $this->apply(self::PREREQUISITE);
        $this->apply(self::PREREQUISITE);
        $this->assertSame($column, $this->column());
        $this->assertSame($before, $this->snapshot());
        $this->assertSame($limits, $this->pdo->query('SELECT plan_code,websites_limit FROM `' . $this->plans . '` ORDER BY plan_code')->fetchAll(PDO::FETCH_ASSOC));
    }

    public function testRawCatalogMigrationsCreateAllLiveV4PlansAndKeepPhaseTwoClosed(): void
    {
        $this->createCatalog();
        $this->apply('2026_07_22_000022_create_plan_pricing_display_table.sql');
        $this->apply(self::PREREQUISITE);
        $this->apply('2026_10_11_audit_repairs.sql', static fn (string $sql): bool => preg_match('/^UPDATE\s+subscription_plans\s/i', $sql) === 1);
        foreach (['2026_10_20_000002_seo_autopilot_plans.sql', '2026_10_24_000001_pricing_v3.sql', '2026_11_04_000001_umrah_riyadh_plans.sql',
            '2026_11_08_000001_pricing_v4_phase1_live_services.sql', '2026_11_08_000002_pricing_v4_phase2_prepare_closed.sql'] as $file) $this->apply($file);

        $live = ['starter' => 79, 'professional' => 149, 'enterprise' => 389, 'agency' => 699,
            'seo-essential' => 49, 'seo-growth' => 129, 'seo-agency' => 349, 'content-lite' => 19, 'content-pro' => 49, 'content-max' => 119];
        $find = $this->pdo->prepare('SELECT price,is_active,websites_limit FROM `' . $this->plans . '` WHERE plan_code=?');
        foreach ($live as $key => $price) {
            foreach (['monthly' => 1, 'yearly' => 10] as $cycle => $factor) {
                $find->execute([$key . '_' . $cycle]);
                $plan = $find->fetch(PDO::FETCH_ASSOC);
                $this->assertIsArray($plan, $key . '_' . $cycle);
                $this->assertSame(1, (int) $plan['is_active'], $key . '_' . $cycle);
                $this->assertEqualsWithDelta($price * $factor, (float) $plan['price'], 0.00001, $key . '_' . $cycle);
                $this->assertGreaterThan(0, (int) $plan['websites_limit'], $key . '_' . $cycle);
            }
        }
        foreach (['chat-lite', 'chat-pro', 'chat-max', 'ads-lite', 'ads-pro', 'ads-max'] as $key) {
            foreach (['monthly', 'yearly'] as $cycle) {
                $find->execute([$key . '_' . $cycle]);
                $plan = $find->fetch(PDO::FETCH_ASSOC);
                $this->assertIsArray($plan, $key . '_' . $cycle);
                $this->assertSame(0, (int) $plan['is_active'], $key . '_' . $cycle);
            }
            $statement = $this->pdo->prepare('SELECT is_active FROM `' . $this->display . '` WHERE plan_key=?');
            $statement->execute([$key]);
            $this->assertSame(0, (int) $statement->fetchColumn(), $key);
        }
    }
}
