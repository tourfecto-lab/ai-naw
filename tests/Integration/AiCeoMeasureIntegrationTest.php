<?php

/**
 * AI CEO: قياس الأثر من الأول للآخر: baseline وقت "اتنفّذ"، ومفيش حكم قبل المدة، وحكم بعدها، ومؤشر مش متاح بيستنى.
 */

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../../app/Services/AiCeo/AiCeoStore.php';
require_once __DIR__ . '/../../app/Services/AiCeo/AiCeoMeasure.php';

final class AiCeoMeasureIntegrationTest extends TestCase
{
    private ?Database $db = null;

    protected function setUp(): void
    {
        try {
            $app = dirname(__DIR__, 2) . '/app';
            if (!defined('APP_ENV')) foreach (['app.php', 'database.php', 'encryption.php'] as $cfg) if (file_exists($app . '/Config/' . $cfg)) require_once $app . '/Config/' . $cfg;
            if (!class_exists('Database')) require_once $app . '/Core/Database.php';
            $this->db = Database::getInstance();
            BrainSchema::ensure($this->db);
            if (!BrainSchema::ensureAiCeoMeasurements($this->db)) $this->markTestSkipped('جدول القياس مش متاح');
        } catch (Throwable $e) {
            $this->markTestSkipped('DB غير متاحة: ' . $e->getMessage());
        }
        $this->clean();
    }

    protected function tearDown(): void
    {
        if ($this->db) $this->clean();
    }

    private function clean(): void
    {
        foreach (['aiceo_measurements', 'aiceo_decisions', 'aiceo_memory', 'aiceo_activity'] as $t) $this->db->query("DELETE FROM {$t}");
    }

    private function makeDue(): void
    {
        $this->db->query('UPDATE aiceo_measurements SET due_at = ?', [gmdate('Y-m-d H:i:s', time() - 60)]);
    }

    public function testBaselineThenNoVerdictBeforeWindowThenVerdict(): void
    {
        $m = new AiCeoMeasure($this->db);
        $store = new AiCeoStore($this->db);
        $this->assertTrue($m->recordBaseline(7, 'save_at_risk_customers', 'customer_success', ['customers' => ['paying_at_risk' => 8]]));
        // مرة واحدة بس لكل قياس مفتوح
        $this->assertFalse($m->recordBaseline(7, 'save_at_risk_customers', 'customer_success', ['customers' => ['paying_at_risk' => 8]]));
        // قبل المدة: مفيش حكم
        $this->assertSame(0, $m->measureDue(['customers' => ['paying_at_risk' => 0]], $store));
        $this->makeDue();
        $this->assertSame(1, $m->measureDue(['customers' => ['paying_at_risk' => 2]], $store));
        $r = $m->report();
        $this->assertSame('improved', $r['items'][0]['outcome']);
        $this->assertSame(8.0, $r['items'][0]['before']);
        $this->assertSame(2.0, $r['items'][0]['after']);
        $this->assertSame(1, $r['by_area'][0]['improved']);
        // اتحكم عليه: ماينفعش يتحكم تاني
        $this->assertSame(0, $m->measureDue(['customers' => ['paying_at_risk' => 50]], $store));
        $this->assertNotEmpty($this->db->query("SELECT 1 FROM aiceo_memory WHERE kind = 'result' AND title LIKE 'Measured:%'"));
    }

    public function testUnavailableMetricWaitsInsteadOfGuessing(): void
    {
        $m = new AiCeoMeasure($this->db);
        $m->recordBaseline(9, 'error_spike', 'development', ['errors' => ['errors_24h' => 300]]);
        $this->makeDue();
        $this->assertSame(0, $m->measureDue(['errors' => null]));
        $this->assertNull($m->report()['items'][0]['outcome']);
        $this->assertSame(1, $m->measureDue(['errors' => ['errors_24h' => 400]]));
        $this->assertSame('worse', $m->report()['items'][0]['outcome']);
    }

    public function testNoBaselineWhenMetricUnavailableOrDecisionHasNoMetric(): void
    {
        $m = new AiCeoMeasure($this->db);
        $this->assertFalse($m->recordBaseline(1, 'error_spike', 'development', ['errors' => null]));
        $this->assertFalse($m->recordBaseline(2, 'sales_postal_address', 'sales', ['errors' => ['errors_24h' => 1]]));
        $this->assertSame([], $m->report()['items']);
    }

    public function testPastResultsChangeThePriorityOfTheSameDecisionType(): void
    {
        $m = new AiCeoMeasure($this->db);
        $store = new AiCeoStore($this->db);
        $snap = ['customers' => ['healthy' => 1, 'watch' => 0, 'at_risk' => 9, 'paying_at_risk' => 9, 'mrr_at_risk' => 500]];
        $base = null;
        foreach ($store->sync($snap) as $d) if ($d['key'] === 'save_at_risk_customers') $base = $d['priority'];
        $this->assertNotNull($base);
        // حكمين "نفع" على نفس النوع
        foreach ([101, 102] as $id) {
            $m->recordBaseline($id, 'save_at_risk_customers', 'customer_success', $snap);
        }
        $this->makeDue();
        $m->measureDue(['customers' => ['paying_at_risk' => 0]]);
        $after = null;
        foreach ($store->sync($snap) as $d) if ($d['key'] === 'save_at_risk_customers') { $after = $d['priority']; $this->assertSame(1.2, $d['learning']['weight']); }
        $this->assertEqualsWithDelta($base * 1.2, $after, 0.02);
    }
}
