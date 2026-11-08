<?php

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../../tools/migration_report.php';

/** Exercise the real migration against isolated legacy schemas, never the shared subscriptions definition. */
final class SubscriptionPlanNamesMigrationTest extends TestCase
{
    private PDO $pdo;
    private ?string $table = null;

    protected function setUp(): void
    {
        $this->pdo = Database::getInstance()->getConnection();
        $this->assertSame(TOURFECTO_TEST_DB, $this->pdo->query('SELECT DATABASE()')->fetchColumn());
    }

    protected function tearDown(): void
    {
        if ($this->table !== null) $this->pdo->exec('DROP TABLE IF EXISTS `' . $this->table . '`');
    }

    private function migrate(): void
    {
        $sql = (string) file_get_contents(__DIR__ . '/../../database/migrations/2026_11_08_000003_pricing_v4_subscription_plan_names.sql');
        $sql = str_replace('subscriptions', (string) $this->table, $sql);
        foreach (SqlStatementSplitter::split($sql) as $statement) {
            $result = $this->pdo->query($statement);
            if ($result !== false) {
                if ($result->columnCount() > 0) $result->fetchAll();
                $result->closeCursor();
            }
        }
    }

    private function definition(): array
    {
        $statement = $this->pdo->prepare("SELECT DATA_TYPE,CHARACTER_MAXIMUM_LENGTH,IS_NULLABLE,COLUMN_DEFAULT,CHARACTER_SET_NAME,COLLATION_NAME,COLUMN_COMMENT FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=? AND COLUMN_NAME='plan_name'");
        $statement->execute([$this->table]);
        return $statement->fetch(PDO::FETCH_ASSOC);
    }

    /** @dataProvider legacyDefinitions */
    public function testMigrationPreservesExistingValuesAndColumnSettingsAndCanBeRepeated(string $definition, array $values, int $width): void
    {
        $this->table = 'test_plan_names_' . bin2hex(random_bytes(5));
        $this->pdo->exec('CREATE TABLE `' . $this->table . '` (id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY, plan_name ' . $definition . ', KEY idx_plan(plan_name)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci');
        $insert = $this->pdo->prepare('INSERT INTO `' . $this->table . '` (plan_name) VALUES (?)');
        foreach ($values as $value) $insert->execute([$value]);
        $before = $this->definition();
        $this->migrate();
        $after = $this->definition();
        $this->assertSame('varchar', $after['DATA_TYPE']);
        $this->assertSame($width, (int) $after['CHARACTER_MAXIMUM_LENGTH']);
        foreach (['IS_NULLABLE', 'COLUMN_DEFAULT', 'CHARACTER_SET_NAME', 'COLLATION_NAME', 'COLUMN_COMMENT'] as $key) $this->assertSame($before[$key], $after[$key], $key);
        $this->assertSame($values, $this->pdo->query('SELECT plan_name FROM `' . $this->table . '` ORDER BY id')->fetchAll(PDO::FETCH_COLUMN));
        $index = $this->pdo->query('SHOW INDEX FROM `' . $this->table . '` WHERE Key_name=\'idx_plan\'')->fetch(PDO::FETCH_ASSOC);
        $this->assertSame('plan_name', $index['Column_name']);
        $insert->execute(['content-lite']);
        $this->migrate();
        $this->assertSame($after, $this->definition());
        $this->assertSame('content-lite', $this->pdo->query('SELECT plan_name FROM `' . $this->table . '` ORDER BY id DESC LIMIT 1')->fetchColumn());
    }

    public static function legacyDefinitions(): array
    {
        return [
            'original enum' => ["ENUM('starter','professional','enterprise') NOT NULL DEFAULT 'starter' COMMENT 'Plan key'", ['starter', 'professional', 'enterprise'], 50],
            'nullable enum' => ["ENUM('starter','professional','enterprise') NULL DEFAULT NULL COMMENT 'Nullable plan key'", [null, 'starter', 'enterprise'], 50],
            'custom enum default' => ["ENUM('starter','professional','enterprise') NULL DEFAULT 'enterprise' COMMENT 'Custom default'", ['professional', null, 'enterprise'], 50],
            'narrow varchar' => ["VARCHAR(16) NOT NULL DEFAULT 'professional' COMMENT 'Existing narrow key'", ['starter', 'professional'], 50],
            'wide varchar unchanged' => ["VARCHAR(90) NULL DEFAULT NULL COMMENT 'Existing wide key'", [null, 'starter', str_repeat('x', 70)], 90],
            'long legacy enum retained' => ["ENUM('starter','" . str_repeat('x', 70) . "') NOT NULL DEFAULT 'starter' COMMENT 'Legacy value'", ['starter', str_repeat('x', 70)], 70],
        ];
    }
}
