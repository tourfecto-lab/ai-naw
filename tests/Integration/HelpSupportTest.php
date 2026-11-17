<?php

use PHPUnit\Framework\TestCase;

/** Help center articles + retrieval, the support assistant guards, ticket priority/ack/reopen window, and the public status page. */
final class HelpSupportTest extends TestCase
{
    private Database $db;
    /** @var int[] */
    private array $users = [];

    protected function setUp(): void
    {
        $this->db = Database::getInstance();
        SupportTicketService::ensureSchema();
        SupportAssistant::$quotaHook = null;
        SupportAssistant::$aiHook = null;
        SupportAssistant::$consumeHook = null;
        SupportTicketService::$mailSender = null;
        SupportAssistant::$limitSalt = '_t' . uniqid();
    }

    protected function tearDown(): void
    {
        SupportAssistant::$quotaHook = null;
        SupportAssistant::$aiHook = null;
        SupportAssistant::$consumeHook = null;
        SupportTicketService::$mailSender = null;
        SupportAssistant::$limitSalt = '';
        foreach ($this->users as $id) {
            $this->db->query('DELETE FROM support_ticket_messages WHERE ticket_id IN (SELECT id FROM support_tickets WHERE user_id = ?)', [$id]);
            $this->db->query('DELETE FROM support_tickets WHERE user_id = ?', [$id]);
            $this->db->query('DELETE FROM users WHERE id = ?', [$id]);
        }
        $this->users = [];
    }

    private function user(string $email = null): int
    {
        $email = $email ?? 'help_' . uniqid() . '@example.com';
        $id = (int) $this->db->query(
            'INSERT INTO users (company_name, email, password, phone, is_active, role) VALUES (?, ?, ?, ?, 1, ?)',
            ['Help test', $email, password_hash('x', PASSWORD_DEFAULT), '+200000000', 'manager']
        );
        $this->users[] = $id;
        return $id;
    }

    // ------------------------------------------------------------------ articles

    public function testAtLeastTwentyFiveCompleteBilingualArticles(): void
    {
        $all = HelpCenter::all();
        $this->assertGreaterThanOrEqual(25, count($all));
        foreach ($all as $slug => $a) {
            $this->assertMatchesRegularExpression('/^[a-z0-9-]+$/', $slug);
            $this->assertGreaterThanOrEqual(1, (int) $a['version'], $slug);
            foreach (['ar', 'en'] as $l) {
                $this->assertNotSame('', trim($a[$l]['title'] ?? ''), "$slug $l title");
                $this->assertNotSame('', trim($a[$l]['tldr'] ?? ''), "$slug $l tldr");
                $this->assertGreaterThanOrEqual(3, count($a[$l]['steps'] ?? []), "$slug $l steps");
            }
            $this->assertSame(count($a['ar']['steps']) > 0, true);
            $this->assertStringStartsWith('/', (string) $a['screen'], $slug);
            foreach ($a['related'] ?? [] as $r) {
                $this->assertArrayHasKey($r, $all, "$slug related $r");
            }
        }
        foreach (HelpCenter::screenMap() as $path => $slug) {
            $this->assertArrayHasKey($slug, $all, "screen map $path");
        }
    }

    public function testSearchFindsTheRightArticleInArabicAndEnglish(): void
    {
        $this->assertSame('connect-website', HelpCenter::search('إزاي أربط موقعي', 'ar')[0]['slug'] ?? null);
        $this->assertSame('take-booking-deposit', HelpCenter::search('عايز آخد عربون من العميل', 'ar')[0]['slug'] ?? null);
        $this->assertSame('invoices-receipts', HelpCenter::search('where is my invoice', 'en')[0]['slug'] ?? null);
        $this->assertSame('two-factor-auth', HelpCenter::search('تفعيل 2fa', 'ar')[0]['slug'] ?? null);
        $this->assertSame([], HelpCenter::search('zzzz qqqq', 'en'));
        // كلمة واحدة شائعة لازم ترجّع مقالات (كانت بترجّع فاضي على الموقع الحي)
        $this->assertNotEmpty(HelpCenter::search('booking', 'en'));
        $this->assertNotEmpty(HelpCenter::search('حجز', 'ar'));
    }

    public function testScreenMapGivesTheContextualArticle(): void
    {
        $this->assertSame('take-booking-deposit', HelpCenter::slugForPath('/bookings'));
        $this->assertSame('import-contacts', HelpCenter::slugForPath('/crm/import?x=1'));
        $this->assertSame('today-tasks', HelpCenter::slugForPath('/crm/leads'));
        $this->assertNull(HelpCenter::slugForPath('/totally-unknown'));
    }

    // ------------------------------------------------------------------ assistant

    public function testAssistantRefusesWithoutAnArticleMatchAndNeverCallsTheAi(): void
    {
        $calls = 0;
        SupportAssistant::$quotaHook = fn () => true;
        SupportAssistant::$aiHook = function () use (&$calls) { $calls++; return 'x'; };
        $r = SupportAssistant::ask($this->user(), '10.0.0.1', 'ما هي عاصمة فرنسا وكم سعر الدولار اليوم', 'ar');
        $this->assertTrue($r['ok']);
        $this->assertFalse($r['matched']);
        $this->assertSame(0, $calls);
        $this->assertSame([], $r['sources']);
        $this->assertSame('/support?new=1', $r['ticket_url']);
        $this->assertStringContainsString('معنديش إجابة', $r['answer']);
        $en = SupportAssistant::ask($this->user(), '10.0.0.2', 'who won the football world cup', 'en');
        $this->assertFalse($en['matched']);
        $this->assertStringContainsString('I do not know', $en['answer']);
    }

    public function testAssistantAnswersFromTheArticleAndCitesIt(): void
    {
        $prompt = '';
        $consumed = 0;
        SupportAssistant::$quotaHook = fn () => true;
        SupportAssistant::$aiHook = function ($p) use (&$prompt) { $prompt = $p; return 'افتح الحجوزات واضغط طلب عربون.'; };
        SupportAssistant::$consumeHook = function () use (&$consumed) { $consumed++; };
        $r = SupportAssistant::ask($this->user(), '10.0.0.3', 'إزاي آخد عربون من العميل؟ ابعتلي على test@example.com رقم 01012345678', 'ar');
        $this->assertTrue($r['matched']);
        $this->assertTrue($r['used_ai']);
        $this->assertSame('take-booking-deposit', $r['sources'][0]['slug']);
        $this->assertSame(1, $consumed);
        $this->assertStringContainsString('طلب عربون', $prompt);                 // article text is in the prompt
        $this->assertStringNotContainsString('test@example.com', $prompt);        // no PII to the AI
        $this->assertStringNotContainsString('01012345678', $prompt);
    }

    public function testNoQuotaFallsBackToTheArticleWithoutAiOrCharge(): void
    {
        $calls = 0;
        $consumed = 0;
        SupportAssistant::$quotaHook = fn () => false;
        SupportAssistant::$aiHook = function () use (&$calls) { $calls++; return 'x'; };
        SupportAssistant::$consumeHook = function () use (&$consumed) { $consumed++; };
        $r = SupportAssistant::ask($this->user(), '10.0.0.4', 'how do I take a deposit booking', 'en');
        $this->assertTrue($r['matched']);
        $this->assertFalse($r['used_ai']);
        $this->assertSame(0, $calls);
        $this->assertSame(0, $consumed);
        $this->assertStringContainsString('In 60 seconds', $r['answer']);
    }

    public function testAiSayingNoAnswerIsTreatedAsUnknown(): void
    {
        SupportAssistant::$quotaHook = fn () => true;
        SupportAssistant::$aiHook = fn () => 'NO_ANSWER';
        $r = SupportAssistant::ask($this->user(), '10.0.0.5', 'إزاي آخد عربون من العميل', 'ar');
        $this->assertFalse($r['matched']);
    }

    public function testPerUserRateLimit(): void
    {
        SupportAssistant::$quotaHook = fn () => false;
        $uid = $this->user();
        $ip = '10.1.' . random_int(1, 250) . '.' . random_int(1, 250);
        $last = null;
        for ($i = 0; $i < SupportAssistant::USER_PER_10MIN + 1; $i++) {
            $last = SupportAssistant::ask($uid, $ip, 'إزاي آخد عربون من العميل', 'ar');
            if ($i < SupportAssistant::USER_PER_10MIN) {
                $this->assertTrue($last['ok'], "request $i should pass");
            }
        }
        $this->assertFalse($last['ok']);
        $this->assertSame('rate_limited', $last['code']);
        // another user from another IP is not affected
        $this->assertTrue(SupportAssistant::ask($this->user(), '10.2.' . random_int(1, 250) . '.9', 'إزاي آخد عربون من العميل', 'ar')['ok']);
    }

    public function testPerIpRateLimit(): void
    {
        SupportAssistant::$quotaHook = fn () => false;
        $ip = '10.3.' . random_int(1, 250) . '.' . random_int(1, 250);
        $last = null;
        for ($i = 0; $i < SupportAssistant::IP_PER_10MIN + 1; $i++) {
            $last = SupportAssistant::ask($this->user(), $ip, 'إزاي آخد عربون من العميل', 'ar'); // a different user each time
        }
        $this->assertSame('rate_limited', $last['code'] ?? '');
    }

    public function testScrubRemovesPersonalData(): void
    {
        $s = SupportAssistant::scrub('mail me a.b@c.com or +20 100 123 4567 or see https://x.io/a?t=1 key abcdefghijklmnopqrstuvwxyz0123');
        $this->assertStringNotContainsString('a.b@c.com', $s);
        $this->assertStringNotContainsString('4567', $s);
        $this->assertStringNotContainsString('x.io', $s);
        $this->assertStringNotContainsString('abcdefghijklmnopqrstuvwxyz0123', $s);
    }

    // ------------------------------------------------------------------ tickets

    public function testPriorityFromKeywords(): void
    {
        $this->assertSame('high', SupportTicketService::detectPriority('الدفع فشل', 'جربت كارتين', 'normal'));
        $this->assertSame('high', SupportTicketService::detectPriority('مشكلة', 'مش قادر ادخل على حسابي', 'low'));
        $this->assertSame('high', SupportTicketService::detectPriority('Payment failed', 'x', 'low'));
        $this->assertSame('high', SupportTicketService::detectPriority('help', "I can't log in", 'normal'));
        $this->assertSame('low', SupportTicketService::detectPriority('اقتراح', 'ضيفوا لون جديد', 'low'));
        $this->assertSame('normal', SupportTicketService::detectPriority('سؤال', 'عايز اعرف', 'urgent'));
    }

    public function testCreateAcknowledgesWithTicketNumberAndKeepsScrubbedContext(): void
    {
        $sent = [];
        SupportTicketService::$mailSender = function ($to, $subject, $html) use (&$sent) { $sent[] = [$to, $subject, $html]; };
        $email = 'ack_' . uniqid() . '@example.com';
        $uid = $this->user($email);
        $id = SupportTicketService::create($uid, 'الدفع فشل', 'محاولة دفع العربون فشلت مرتين', 'billing', 'normal', "الصفحة: /bookings\nالعميل: كلمني على mo@x.com أو 01012345678");
        $this->assertCount(1, $sent);
        $this->assertSame($email, $sent[0][0]);
        $this->assertStringContainsString(SupportTicketService::ticketNumber($id), $sent[0][1]);
        $this->assertStringContainsString('/support?ticket=' . $id, $sent[0][2]);
        $d = SupportTicketService::getForUser($uid, $id);
        $this->assertSame('high', $d['ticket']['priority']);
        $this->assertSame('open', $d['ticket']['customer_status']);
        $body = $d['messages'][0]['body'];
        $this->assertStringContainsString('/bookings', $body);
        $this->assertStringNotContainsString('mo@x.com', $body);
        $this->assertStringNotContainsString('01012345678', $body);
    }

    public function testCustomerStatusWordsAndReopenWindow(): void
    {
        $uid = $this->user();
        $staff = $this->user();
        $id = SupportTicketService::create($uid, 'سؤال عن الفاتورة', 'عايز نسخة PDF من الفاتورة', 'question');
        SupportTicketService::staffReply($staff, $id, 'اتحلت', false, 'pending');
        $this->assertSame('waiting_you', SupportTicketService::getForUser($uid, $id)['ticket']['customer_status']);
        SupportTicketService::staffReply($staff, $id, 'تم', false, 'resolved');
        $t = SupportTicketService::getForUser($uid, $id)['ticket'];
        $this->assertSame('solved', $t['customer_status']);
        $this->assertTrue($t['can_reopen']);

        // 10 days after closing: customer can still reply and reopen
        $this->db->query('UPDATE support_tickets SET closed_at = DATE_SUB(NOW(), INTERVAL 10 DAY) WHERE id = ?', [$id]);
        SupportTicketService::customerReply($uid, $id, 'المشكلة رجعت تاني');
        $this->assertSame('open', SupportTicketService::getForUser($uid, $id)['ticket']['status']);

        // 15 days after closing: no reply, no reopen
        SupportTicketService::staffReply($staff, $id, 'اتحلت', false, 'closed');
        $this->db->query('UPDATE support_tickets SET closed_at = DATE_SUB(NOW(), INTERVAL 15 DAY) WHERE id = ?', [$id]);
        $t = SupportTicketService::getForUser($uid, $id)['ticket'];
        $this->assertFalse($t['can_reopen']);
        $this->assertFalse(SupportTicketService::customerSetClosed($uid, $id, false));
        $this->expectException(InvalidArgumentException::class);
        SupportTicketService::customerReply($uid, $id, 'متأخر');
    }

    public function testOtherCustomerCannotSeeOrReplyToATicket(): void
    {
        $a = $this->user();
        $b = $this->user();
        $id = SupportTicketService::create($a, 'تذكرة خاصة', 'محتوى خاص بالعميل الأول');
        $this->assertNull(SupportTicketService::getForUser($b, $id));
        $this->expectException(InvalidArgumentException::class);
        SupportTicketService::customerReply($b, $id, 'محاولة');
    }

    public function testStaleHighPriorityAndFirstResponseStats(): void
    {
        $uid = $this->user();
        $staff = $this->user();
        $before = SupportTicketService::staleHighPriority()['count'];
        $id = SupportTicketService::create($uid, 'مش قادر ادخل', 'الحساب مقفول');
        $this->assertSame($before, SupportTicketService::staleHighPriority()['count']); // fresh: not stale yet
        $this->db->query('UPDATE support_tickets SET last_activity_at = DATE_SUB(NOW(), INTERVAL 5 HOUR), created_at = DATE_SUB(NOW(), INTERVAL 5 HOUR) WHERE id = ?', [$id]);
        $this->assertSame($before + 1, SupportTicketService::staleHighPriority()['count']);
        $this->assertSame($before + 1, SupportTicketService::stats()['stale_high']);

        SupportTicketService::staffReply($staff, $id, 'جرّب إعادة تعيين كلمة المرور', false, 'pending');
        $this->assertSame($before, SupportTicketService::staleHighPriority()['count']);
        $this->assertNotNull(SupportTicketService::avgFirstResponseMinutes());
    }

    public function testCannedRepliesExist(): void
    {
        $c = SupportTicketService::cannedReplies();
        $this->assertGreaterThanOrEqual(5, count($c));
        $this->assertNotSame('', $c[0]['body']);
    }

    // ------------------------------------------------------------------ public status page

    public function testPublicStatusLeaksNoInternalsOrCustomerData(): void
    {
        $email = 'leak_' . uniqid() . '@example.com';
        $uid = $this->user($email);
        SupportTicketService::create($uid, 'سر العميل', 'محتوى خاص');
        $s = AdminInsightsController::publicStatus();
        $this->assertSame(['overall', 'components', 'active_incidents'], array_keys($s));
        $this->assertContains($s['overall'], ['operational', 'degraded', 'outage', 'maintenance']);
        $this->assertSame(array_keys(AdminInsightsController::components()), array_keys($s['components']));
        foreach ($s['components'] as $v) {
            $this->assertContains($v, ['operational', 'degraded', 'outage', 'maintenance']);
        }
        $json = json_encode($s, JSON_UNESCAPED_UNICODE);
        foreach ([$email, 'سر العميل', 'password', 'smtp', 'DB_', 'localhost', '127.0.0.1'] as $needle) {
            $this->assertStringNotContainsString($needle, (string) $json);
        }
    }
}
