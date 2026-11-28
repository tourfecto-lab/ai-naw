<?php

/**
 * قمع «فتح التقرير ← حساب ← أول قيمة»: أحداث القمع (مرة لكل شخص وبتتجاهل الفشل)، قواعد إيميل «واقفين في حاجة؟»
 * (موقوف افتراضيًا، ماحدش بيتبعتله بعد التسجيل أو الرد أو الإلغاء، بيحترم حدود الإرسال)، وصفحة التقرير بزرار واحد.
 * من غير إرسال حقيقي (الـ send متحقن).
 */

use PHPUnit\Framework\TestCase;

final class FunnelReportToSignupTest extends TestCase
{
    private ?Database $db = null;
    private SystemSettingsService $settings;
    private PlatformOutreachService $svc;
    private array $saved = [];
    private const KEYS = ['outreach_enabled', 'outreach_funnel_followup', 'outreach_funnel_followup_gaps', 'outreach_hour_from', 'outreach_hour_to', 'outreach_skip_days', 'outreach_daily_limit', 'outreach_first_send_date', 'outreach_senders'];

    protected function setUp(): void
    {
        try {
            $app = dirname(__DIR__, 2) . '/app';
            if (!defined('APP_ENV')) foreach (['app.php', 'database.php', 'encryption.php'] as $cfg) if (file_exists($app . '/Config/' . $cfg)) require_once $app . '/Config/' . $cfg;
            if (!class_exists('Database')) require_once $app . '/Core/Database.php';
            $this->db = Database::getInstance();
            $this->settings = new SystemSettingsService();
            $this->svc = new PlatformOutreachService(null, null, fn () => null);
        } catch (Throwable $e) {
            $this->markTestSkipped('DB غير متاحة: ' . $e->getMessage());
        }
        $this->assertTrue(FunnelEvents::ensureTable());
        foreach (self::KEYS as $k) $this->saved[$k] = $this->settings->get($k, '');
        $this->clean();
        $this->settings->set('outreach_senders', '');
        $this->settings->set('outreach_enabled', '1');
        $this->settings->set('outreach_hour_from', '0');
        $this->settings->set('outreach_hour_to', '24');
        $this->settings->set('outreach_skip_days', '');
        $this->settings->set('outreach_daily_limit', '40');
        $this->settings->set('outreach_first_send_date', date('Y-m-d'));
        $this->settings->set('outreach_funnel_followup_gaps', '1,4');
        $this->svc->checkMx = false;
    }

    protected function tearDown(): void
    {
        if (!$this->db) return;
        $this->clean();
        foreach ($this->saved as $k => $v) $this->settings->set($k, (string) $v);
    }

    private function clean(): void
    {
        $ids = array_map('intval', array_column($this->db->query("SELECT id FROM platform_leads WHERE source = 'phpunit-funnel'") ?: [], 'id'));
        if ($ids) {
            $in = implode(',', $ids);
            $this->db->query("DELETE FROM platform_lead_messages WHERE lead_id IN ($in)");
            $this->db->query("DELETE FROM platform_funnel_events WHERE lead_id IN ($in)");
        }
        $this->db->query("DELETE FROM platform_leads WHERE source = 'phpunit-funnel'");
        $this->db->query("DELETE FROM platform_funnel_events WHERE subject LIKE 'u9999%'");
    }

    private function lead(string $slug, array $v = []): int
    {
        $v += ['status' => 'contacted', 'viewed' => '2 DAY', 'step' => 1, 'lang' => 'ar'];
        $this->db->query("INSERT INTO platform_leads (source, company, email, domain, website, country, city, category, language, status, approved, step, track, score, token, report_viewed_at, report_views)
            VALUES ('phpunit-funnel', ?, ?, ?, ?, 'EG', 'Cairo', 'Tour agency', ?, ?, 1, ?, 'seo', 46, ?, DATE_SUB(NOW(), INTERVAL {$v['viewed']}), 1)",
            [ucfirst($slug) . ' Tours', 'info@' . $slug . '.funneltest.net', $slug . '.funneltest.net', 'https://' . $slug . '.funneltest.net', $v['lang'], $v['status'], $v['step'], bin2hex(random_bytes(16))]);
        return (int) ($this->db->query("SELECT MAX(id) AS id FROM platform_leads WHERE source = 'phpunit-funnel'")[0]['id'] ?? 0);
    }

    /** @return array{0:array,1:list<array>} */
    private function runFollowUp(int $max = 10): array
    {
        $sent = [];
        $res = $this->svc->runFunnelFollowUps(function ($to, $name, $subject, $html, $headers, $snd = null) use (&$sent) {
            $sent[] = compact('to', 'subject', 'html', 'headers');
            return ['success' => true];
        }, $max);
        return [$res, $sent];
    }

    // ------------------------------------------------------------------ الأحداث

    public function testEventsAreRecordedOncePerLeadAndSummarised(): void
    {
        $id = $this->lead('events');
        $this->assertTrue(FunnelEvents::record(FunnelEvents::REPORT_VIEW, $id, null, [], 'mobile'));
        $this->assertFalse(FunnelEvents::record(FunnelEvents::REPORT_VIEW, $id), 'نفس الحدث لنفس الشركة مايتعدّش مرتين');
        $this->assertTrue(FunnelEvents::record(FunnelEvents::CTA_CLICK, $id, null, ['src' => 'report']));
        $this->assertFalse(FunnelEvents::record('not_an_event', $id), 'حدث مش في القايمة مرفوض');
        $this->assertFalse(FunnelEvents::record(FunnelEvents::SIGNUP_DONE), 'من غير شركة ولا حساب مفيش حدث');

        $sum = FunnelEvents::summary(30);
        $this->assertTrue($sum['enabled']);
        $by = array_column($sum['steps'], null, 'event');
        $this->assertGreaterThanOrEqual(1, $by['report_view']['count']);
        $this->assertGreaterThanOrEqual(1, $by['report_view']['mobile']);
        $this->assertGreaterThanOrEqual(1, $by['cta_click']['count']);
        $this->assertSame(array_values(FunnelEvents::STEPS), array_column($sum['steps'], 'event'));
    }

    public function testOrganicSignupIsRecordedByUserWithoutLead(): void
    {
        $this->assertTrue(FunnelEvents::record(FunnelEvents::SIGNUP_DONE, null, 99999));
        $this->assertFalse(FunnelEvents::record(FunnelEvents::SIGNUP_DONE, null, 99999));
        $row = $this->db->query("SELECT lead_id, user_id FROM platform_funnel_events WHERE event='signup_done' AND subject='u99999'")[0] ?? null;
        $this->assertNotNull($row);
        $this->assertNull($row['lead_id']);
    }

    public function testRealReportViewRecordsReportViewEvent(): void
    {
        $id = $this->lead('viewrec', ['viewed' => '5 DAY']);
        $this->db->query('UPDATE platform_leads SET report_viewed_at=NULL, report_views=0 WHERE id=?', [$id]);
        $tok = (string) $this->db->query('SELECT token FROM platform_leads WHERE id=?', [$id])[0]['token'];
        $_SERVER['REMOTE_ADDR'] = '203.0.113.50';
        $_SERVER['HTTP_USER_AGENT'] = 'Mozilla/5.0 (iPhone; CPU iPhone OS 17_0 like Mac OS X) Mobile/15E148';
        $this->svc->report($tok, true);
        $ev = $this->db->query("SELECT device FROM platform_funnel_events WHERE event='report_view' AND lead_id=?", [$id]);
        $this->assertCount(1, $ev);
        $this->assertSame('mobile', $ev[0]['device']);
        $this->svc->report($tok, true);
        $this->assertCount(1, $this->db->query("SELECT 1 FROM platform_funnel_events WHERE event='report_view' AND lead_id=?", [$id]), 'فتح تاني مايتحسبش');
        // فتح الأدمن (record=false) مابيسجّلش حاجة
        $id2 = $this->lead('viewadmin', ['viewed' => '5 DAY']);
        $tok2 = (string) $this->db->query('SELECT token FROM platform_leads WHERE id=?', [$id2])[0]['token'];
        $this->svc->report($tok2, false);
        $this->assertCount(0, $this->db->query("SELECT 1 FROM platform_funnel_events WHERE event='report_view' AND lead_id=?", [$id2]));
    }

    // ------------------------------------------------------------------ قواعد المتابعة (نقية)

    public function testDueStepRules(): void
    {
        $now = strtotime('2026-11-28 12:00:00');
        $base = ['report_viewed_at' => '2026-11-26 12:00:00', 'email' => 'a@b.co', 'signup_user_id' => null, 'status' => 'contacted', 'desk_action' => null, 'last_sent_at' => null, 'sent_stuck' => 0];
        $this->assertSame(1, FunnelFollowUp::dueStep($base, [1, 4], $now));
        $this->assertNull(FunnelFollowUp::dueStep(['report_viewed_at' => '2026-11-28 02:00:00'] + $base, [1, 4], $now), 'لسه ماعدّاش يوم');
        $this->assertNull(FunnelFollowUp::dueStep(['report_viewed_at' => '2026-11-01 02:00:00'] + $base, [1, 4], $now), 'أقدم من 14 يوم');
        foreach (['signed_up', 'replied', 'unsubscribed', 'invalid', 'bounced', 'paused'] as $st) {
            $this->assertNull(FunnelFollowUp::dueStep(['status' => $st] + $base, [1, 4], $now), $st);
        }
        $this->assertNull(FunnelFollowUp::dueStep(['signup_user_id' => 5] + $base, [1, 4], $now));
        $this->assertNull(FunnelFollowUp::dueStep(['desk_action' => 'replied'] + $base, [1, 4], $now));
        $this->assertNull(FunnelFollowUp::dueStep(['last_sent_at' => '2026-11-28 01:00:00'] + $base, [1, 4], $now), 'رسالة عادية من أقل من يوم');
        // التانية: بعد 4 أيام من أول فتح ويوم من الأولى، ومفيش تالتة
        $second = ['report_viewed_at' => '2026-11-23 12:00:00', 'sent_stuck' => 1, 'last_stuck_at' => '2026-11-24 12:00:00'] + $base;
        $this->assertSame(2, FunnelFollowUp::dueStep($second, [1, 4], $now));
        $this->assertNull(FunnelFollowUp::dueStep(['sent_stuck' => 2] + $second, [1, 4], $now));
        $this->assertSame([1, 4], FunnelFollowUp::gaps('garbage'));
        $this->assertSame([2, 6], FunnelFollowUp::gaps('2,6'));
    }

    public function testComposeIsHonestAndHasUnsubscribeInEveryLanguage(): void
    {
        foreach (['ar', 'en', 'tr'] as $lang) {
            foreach ([1, 2] as $which) {
                $m = FunnelFollowUp::compose(['company' => 'Nile Wonders Travel', 'language' => $lang, 'token' => str_repeat('a', 32)], $which, ['sender_name' => 'Sara', 'company_address' => 'Cairo']);
                $this->assertNotSame('', $m['subject']);
                $this->assertStringContainsString('/p/u/' . str_repeat('a', 32), $m['html'], "unsubscribe $lang/$which");
                $this->assertStringContainsString('/p/r/' . str_repeat('a', 32), $m['html']);
                $this->assertStringContainsString('Nile Wonders Travel', $m['subject'] . $m['html']);
                $this->assertDoesNotMatchRegularExpression('/WhatsApp|واتساب|شات|chat/iu', $m['html'], 'مفيش وعد بمزايا مش جاهزة');
            }
        }
        $first = FunnelFollowUp::compose(['company' => 'X Tours', 'language' => 'en', 'token' => str_repeat('b', 32)], 1, []);
        $this->assertStringContainsString('/p/c/' . str_repeat('b', 32) . '/5?src=stuck', $first['html'], 'زرار واحد للبدء');
    }

    // ------------------------------------------------------------------ الإرسال

    public function testFollowUpIsOffByDefaultAndSendsNothing(): void
    {
        $this->lead('offdefault');
        $this->settings->set('outreach_funnel_followup', '');
        [$res, $sent] = $this->runFollowUp();
        $this->assertSame('disabled', $res['reason']);
        $this->assertSame([], $sent);
    }

    public function testEnabledFollowUpSendsOncePerLeadThenSecondAfterGap(): void
    {
        $this->settings->set('outreach_funnel_followup', '1');
        $id = $this->lead('stuck1', ['viewed' => '2 DAY']);
        [$res, $sent] = $this->runFollowUp();
        $mine = array_values(array_filter($sent, fn ($m) => str_ends_with($m['to'], '@stuck1.funneltest.net')));
        $this->assertCount(1, $mine);
        $this->assertArrayHasKey('List-Unsubscribe', $mine[0]['headers']);
        $this->assertSame('List-Unsubscribe=One-Click', $mine[0]['headers']['List-Unsubscribe-Post']);
        $this->assertSame(1, (int) $this->db->query("SELECT COUNT(*) c FROM platform_lead_messages WHERE lead_id=? AND step=11 AND status='sent'", [$id])[0]['c']);
        $this->assertCount(1, $this->db->query("SELECT 1 FROM platform_funnel_events WHERE event='stuck_email_sent' AND lead_id=?", [$id]));
        // نفس الدورة تاني: مفيش تكرار
        [, $again] = $this->runFollowUp();
        $this->assertCount(0, array_filter($again, fn ($m) => str_ends_with($m['to'], '@stuck1.funneltest.net')));
        // بعد 4 أيام من أول فتح ويوم من الأولى: التانية بس
        $this->db->query('UPDATE platform_leads SET report_viewed_at = DATE_SUB(NOW(), INTERVAL 5 DAY) WHERE id=?', [$id]);
        $this->db->query("UPDATE platform_lead_messages SET sent_at = DATE_SUB(NOW(), INTERVAL 2 DAY) WHERE lead_id=? AND step=11", [$id]);
        [, $third] = $this->runFollowUp();
        $this->assertCount(1, array_filter($third, fn ($m) => str_ends_with($m['to'], '@stuck1.funneltest.net')));
        [, $fourth] = $this->runFollowUp();
        $this->assertCount(0, array_filter($fourth, fn ($m) => str_ends_with($m['to'], '@stuck1.funneltest.net')), 'أقصى رسالتين');
    }

    public function testNobodyWhoSignedUpRepliedOrUnsubscribedIsEmailed(): void
    {
        $this->settings->set('outreach_funnel_followup', '1');
        $this->lead('signed', ['status' => 'signed_up']);
        $this->lead('replied', ['status' => 'replied']);
        $this->lead('unsub', ['status' => 'unsubscribed']);
        $this->lead('fresh', ['viewed' => '3 HOUR']);
        $reg = $this->lead('hasuser');
        $this->db->query('UPDATE platform_leads SET signup_user_id=77 WHERE id=?', [$reg]);
        [, $sent] = $this->runFollowUp();
        $this->assertSame([], array_values(array_filter($sent, fn ($m) => str_contains($m['to'], '.funneltest.net'))));
    }

    public function testFollowUpRespectsPausedOutreachAndDailyLimit(): void
    {
        $this->settings->set('outreach_funnel_followup', '1');
        $this->lead('paused1');
        $this->settings->set('outreach_enabled', '0');
        [$res, $sent] = $this->runFollowUp();
        $this->assertSame('outreach_disabled', $res['reason']);
        $this->assertSame([], $sent);

        $this->settings->set('outreach_enabled', '1');
        $holder = $this->lead('holder', ['status' => 'finished', 'viewed' => '30 DAY']);
        for ($i = 0; $i < 40; $i++) {
            $this->db->query("INSERT INTO platform_lead_messages (lead_id, step, subject, status, sent_at) VALUES (?, 1, 's', 'sent', NOW())", [$holder]);
        }
        [$res2, $sent2] = $this->runFollowUp();
        $this->assertSame([], $sent2, 'الحد اليومي مشترك مع التسلسل العادي');
        $this->assertSame('daily_limit', $res2['reason']);
    }

    // ------------------------------------------------------------------ صفحة التقرير

    public function testReportPageHasOneClearCtaWithSourceAndNoWhatsappButton(): void
    {
        $id = $this->lead('page');
        $tok = (string) $this->db->query('SELECT token FROM platform_leads WHERE id=?', [$id])[0]['token'];
        $src = file_get_contents(dirname(__DIR__, 2) . '/app/Controllers/PlatformOutreachController.php');
        $this->assertStringContainsString("'/p/c/' . \$l['token'] . '/' . \$step . '?src=report'", $src);
        $this->assertStringNotContainsString('btn ghost', $src, 'زرار الواتساب مابقاش منافس لزرار البدء');
        $this->assertNotSame('', $tok);
    }

    public function testEmailValuePanelNoLongerPromisesChatOrReviewAutoReplies(): void
    {
        $src = file_get_contents(dirname(__DIR__, 2) . '/app/Services/PlatformGrowth/PlatformOutreachService.php');
        $start = strpos($src, 'private const VALUE_UI');
        $end = strpos($src, 'public static function trialOffer');
        $panel = substr($src, $start, $end - $start);
        foreach (['بترد على كل تقييم', 'بترد على العملاء', 'Replies to every review', 'Answers your guests', 'Her yoruma cevap verir', 'Misafirlerinize cevap verir', 'اربطوا جوجل والواتساب', 'Connect Google & WhatsApp'] as $promise) {
            $this->assertStringNotContainsString($promise, $panel);
        }
    }
}
