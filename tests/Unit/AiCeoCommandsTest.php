<?php

/**
 * AI CEO أوامر الشات (منطق نقي): قايمة الإجراءات المسموحة، الحدود، قراءة خطة الذكاء الاصطناعي، وتشخيص الشكوى.
 */

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../../app/Services/AiCeo/AiCeoCommands.php';

final class AiCeoCommandsTest extends TestCase
{
    public function testUnknownActionIsRejected(): void
    {
        $this->expectException(InvalidArgumentException::class);
        AiCeoCommands::normalize(['name' => 'drop_database', 'params' => []]);
    }

    public function testMissingParamIsRejected(): void
    {
        $this->expectException(InvalidArgumentException::class);
        AiCeoCommands::normalize(['name' => 'extend_trial', 'params' => ['customer' => 'a@b.com']]);
    }

    public function testDaysAreBounded(): void
    {
        $this->assertSame(7, AiCeoCommands::normalize(['name' => 'extend_trial', 'params' => ['customer' => 'a@b.com', 'days' => '7']])['params']['days']);
        foreach ([0, 91, -3] as $d) {
            try {
                AiCeoCommands::normalize(['name' => 'extend_trial', 'params' => ['customer' => 'a@b.com', 'days' => $d]]);
                $this->fail("days {$d} should be rejected");
            } catch (InvalidArgumentException $e) {
                $this->assertStringContainsString('1 لـ 90', $e->getMessage());
            }
        }
    }

    public function testExtraParamsAreDropped(): void
    {
        $n = AiCeoCommands::normalize(['name' => 'suspend_user', 'params' => ['customer' => '5', 'sql' => 'DROP TABLE users']]);
        $this->assertSame(['customer' => '5'], $n['params']);
    }

    public function testParsePlanFromFencedJsonKeepsOnlyValidActions(): void
    {
        $txt = "```json\n{\"reply\":\"تمام\",\"actions\":[{\"name\":\"extend_trial\",\"params\":{\"customer\":\"x@y.com\",\"days\":5}},{\"name\":\"hack\",\"params\":{}}]}\n```";
        $p = AiCeoCommands::parsePlan($txt);
        $this->assertSame('تمام', $p['reply']);
        $this->assertCount(1, $p['actions']);
        $this->assertSame('extend_trial', $p['actions'][0]['name']);
        $this->assertCount(1, $p['errors']);
    }

    public function testPlainTextReplyHasNoActions(): void
    {
        $p = AiCeoCommands::parsePlan('معنديش إجراء لده');
        $this->assertSame([], $p['actions']);
        $this->assertSame('معنديش إجراء لده', $p['reply']);
    }

    public function testActionsAreCappedAtFive(): void
    {
        $a = array_fill(0, 9, ['name' => 'find_customer', 'params' => ['q' => 'x']]);
        $this->assertCount(5, AiCeoCommands::parsePlan(json_encode(['reply' => '', 'actions' => $a]))['actions']);
    }

    public function testDiagnoseFindsRealCausesAndSuggestsFixes(): void
    {
        $now = strtotime('2026-11-09 12:00:00 UTC');
        $d = AiCeoCommands::diagnose(['user' => ['status' => 'suspended'], 'sub' => ['status' => 'trialing', 'trial_ends_at' => '2026-11-05 00:00:00'], 'sites' => 0, 'connections' => 0, 'ai_failed_7d' => 6, 'ai_calls_7d' => 10, 'days_since_seen' => 20, 'now' => $now]);
        $text = implode(' | ', $d['findings']);
        foreach (['مش مفعّل', 'التجربة خلصت', 'ماضافش موقعه', 'بتفشل', 'مادخلش من 20'] as $needle) $this->assertStringContainsString($needle, $text);
        $names = array_column($d['suggested'], 'name');
        $this->assertContains('activate_user', $names);
        $this->assertContains('extend_trial', $names);
        $this->assertContains('add_backlog', $names);
    }

    public function testDiagnoseDoesNotInventACause(): void
    {
        $d = AiCeoCommands::diagnose(['user' => ['status' => 'active'], 'sub' => ['status' => 'active'], 'sites' => 1, 'connections' => 2, 'ai_failed_7d' => 0, 'ai_calls_7d' => 20, 'days_since_seen' => 1, 'now' => time()]);
        $this->assertCount(1, $d['findings']);
        $this->assertStringContainsString('مالقيتش سبب واضح', $d['findings'][0]);
        $this->assertSame([], $d['suggested']);
    }

    public function testEveryWriteActionHasADescription(): void
    {
        foreach (AiCeoCommands::ACTIONS as $name => [$kind, $req]) {
            if ($kind !== 'write') continue;
            $p = array_fill_keys($req, 'x');
            $this->assertNotSame($name, AiCeoCommands::describe($name, $p, 'عميل (#1)'), $name);
        }
    }

    public function testListCustomersSegmentIsWhitelisted(): void
    {
        $this->assertSame('past_due', AiCeoCommands::normalize(['name' => 'list_customers', 'params' => ['segment' => 'past_due']])['params']['segment']);
        $this->expectException(InvalidArgumentException::class);
        AiCeoCommands::normalize(['name' => 'list_customers', 'params' => ['segment' => "x'; DROP TABLE users"]]);
    }
}
