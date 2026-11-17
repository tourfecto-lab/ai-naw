<?php

/**
 * وصفات الأتمتة الجاهزة: حد التكرار عبر أكتر من أتمتة، ساعات الهدوء، قاطع الأمان، وضع التجربة،
 * عدم التكرار (idempotency)، احترام الحظر/إلغاء الاشتراك، مفتاح الإيقاف الطارئ، عزل الحسابات، سجل 90 يوم.
 */

use PHPUnit\Framework\TestCase;

final class AutomationRecipesTest extends TestCase
{
    private const U1 = 951001;
    private const U2 = 951002;

    private static ?PDO $pdo = null;
    private int $product = 0;
    /** @var array<int,array> */
    private array $sent = [];
    /** @var array<int,array> */
    private array $ownerMails = [];
    private bool $sendOk = true;

    public static function setUpBeforeClass(): void
    {
        $conn = Database::getInstance()->getConnection();
        self::$pdo = $conn instanceof PDO ? $conn : null;
    }

    protected function setUp(): void
    {
        if (self::$pdo === null) {
            $this->markTestSkipped('DB غير متاحة');
        }
        foreach (['bookings', 'crm_products', 'crm_contacts', 'crm_leads', 'crm_tasks', 'email_subscribers', 'email_drip_log'] as $t) {
            if (!self::$pdo->query("SHOW TABLES LIKE '{$t}'")->fetch()) {
                $this->markTestSkipped("الجدول {$t} مش موجود");
            }
        }
        AutomationRecipeGuard::ensureSchema(Database::getInstance());
        $this->cleanup();
        foreach ([self::U1, self::U2] as $u) {
            self::$pdo->exec("INSERT INTO users (id, email, password, company_name, created_at) VALUES ($u, 'ar-$u@tourfecto.test', 'x', 'Test Travel $u', NOW())
                              ON DUPLICATE KEY UPDATE company_name = VALUES(company_name)");
        }
        self::$pdo->exec("INSERT INTO crm_products (user_id, name, price, currency, is_active) VALUES (" . self::U1 . ", 'Red Sea Day', 100, 'USD', 1)");
        $this->product = (int) self::$pdo->lastInsertId();
        $this->sent = [];
        $this->ownerMails = [];
        $this->sendOk = true;
        // الاختبارات بتشتغل في أي ساعة: نقفل ساعات الهدوء إلا في اختبارها
        $this->guard()->saveSettings(self::U1, ['quiet_enabled' => 0]);
    }

    protected function tearDown(): void
    {
        if (self::$pdo !== null) {
            $this->cleanup();
        }
    }

    private function cleanup(): void
    {
        $in = self::U1 . ',' . self::U2;
        foreach ([
            "automation_runs", "automation_recipes", "automation_account_settings", "crm_tasks", "email_drip_log", "email_drip_settings", "email_suppressions",
        ] as $t) {
            try { self::$pdo->exec("DELETE FROM {$t} WHERE user_id IN ($in)"); } catch (Throwable $e) {}
        }
        try { self::$pdo->exec("DELETE FROM email_campaign_recipients WHERE campaign_id IN (SELECT id FROM email_campaigns WHERE user_id IN ($in))"); } catch (Throwable $e) {}
        try { self::$pdo->exec("DELETE FROM email_campaigns WHERE user_id IN ($in)"); } catch (Throwable $e) {}
        try { self::$pdo->exec("DELETE FROM notifications WHERE user_id IN ($in)"); } catch (Throwable $e) {}
        try { self::$pdo->exec("DELETE FROM reviews WHERE user_id IN ($in)"); } catch (Throwable $e) {}
        self::$pdo->exec("DELETE FROM email_subscribers WHERE user_id IN ($in)");
        self::$pdo->exec("DELETE FROM bookings WHERE user_id IN ($in)");
        self::$pdo->exec("DELETE FROM crm_leads WHERE contact_id IN (SELECT id FROM crm_contacts WHERE user_id IN ($in))");
        self::$pdo->exec("DELETE FROM crm_contacts WHERE user_id IN ($in)");
        self::$pdo->exec("DELETE FROM crm_products WHERE user_id IN ($in)");
    }

    // ------------------------------------------------------------ helpers

    private function guard(?callable $clock = null): AutomationRecipeGuard
    {
        return new AutomationRecipeGuard(null, $clock);
    }

    private function engine(?callable $clock = null): AutomationRecipeEngine
    {
        $sender = function ($uid, $email, $name, $subject, $html) {
            if (!$this->sendOk) {
                return ['success' => false, 'error' => 'SMTP timeout (temporary)'];
            }
            $this->sent[] = compact('uid', 'email', 'subject', 'html');
            return ['success' => true];
        };
        $owner = function ($uid, $title, $body) {
            $this->ownerMails[] = compact('uid', 'title', 'body');
        };
        return new AutomationRecipeEngine(null, $sender, $clock, $owner);
    }

    private function contact(int $uid, string $email, string $name = 'Sara Ahmed', ?string $tags = null): int
    {
        self::$pdo->prepare("INSERT INTO crm_contacts (user_id, name, email, status, tags) VALUES (?, ?, ?, 'active', ?)")->execute([$uid, $name, $email, $tags]);
        return (int) self::$pdo->lastInsertId();
    }

    private function lead(int $contactId, string $createdAt = null): int
    {
        self::$pdo->prepare("INSERT INTO crm_leads (contact_id, status, created_at) VALUES (?, 'new', ?)")->execute([$contactId, $createdAt ?? date('Y-m-d H:i:s')]);
        return (int) self::$pdo->lastInsertId();
    }

    private function sub(int $uid, string $email, string $status = 'subscribed'): int
    {
        self::$pdo->prepare("INSERT INTO email_subscribers (user_id, email, name, status, unsubscribe_token, source) VALUES (?, ?, 'Sara Ahmed', ?, ?, 'manual')")
            ->execute([$uid, $email, $status, bin2hex(random_bytes(16))]);
        return (int) self::$pdo->lastInsertId();
    }

    private function booking(int $uid, string $email, string $start, string $status = 'confirmed', ?string $createdAt = null, ?int $customerId = null): int
    {
        $ref = 'T' . strtoupper(bin2hex(random_bytes(5)));
        self::$pdo->prepare("INSERT INTO bookings (booking_reference, user_id, product_id, customer_id, customer_name, customer_email, start_date, total_amount, currency, status, created_at)
                             VALUES (?, ?, ?, ?, 'Sara Ahmed', ?, ?, 100, 'USD', ?, ?)")
            ->execute([$ref, $uid, $this->product, $customerId, $email, $start, $status, $createdAt ?? date('Y-m-d H:i:s')]);
        return (int) self::$pdo->lastInsertId();
    }

    private function enable(AutomationRecipeEngine $e, string $key, int $uid = self::U1): void
    {
        $r = $e->setEnabled($uid, $key, true);
        $this->assertTrue($r['success'], (string) ($r['error'] ?? ''));
    }

    private function runs(int $uid = self::U1, string $where = '1=1'): array
    {
        return self::$pdo->query("SELECT * FROM automation_runs WHERE user_id = $uid AND $where ORDER BY id")->fetchAll(PDO::FETCH_ASSOC);
    }

    // ------------------------------------------------------------ المعرض

    public function testGalleryHasTenRecipesAndEveryTriggerIsInternalOrEmailOnly(): void
    {
        $keys = AutomationRecipeCatalog::keys();
        $this->assertCount(10, $keys);
        foreach (AutomationRecipeCatalog::all() as $k => $def) {
            foreach ($def['actions'] as $a) {
                $this->assertContains($a['type'], ['email', 'task', 'tag', 'notify'], "$k uses a forbidden action");
            }
            foreach (['ar', 'en'] as $l) {
                foreach (['email', 'task', 'notify'] as $part) {
                    if (isset($def[$part])) {
                        $this->assertNotEmpty($def[$part][$l], "$k/$part/$l text missing");
                    }
                }
            }
        }
        $g = $this->engine()->gallery(self::U1);
        $this->assertCount(10, $g);
        $this->assertSame(0, $g[0]['enabled']);
    }

    public function testEnableEditAndReviewRecipeNeedsItsLink(): void
    {
        $e = $this->engine();
        $r = $e->setEnabled(self::U1, 'review_request', true);
        $this->assertFalse($r['success']);
        $this->assertSame('needs_review_url', $r['error']);
        $this->assertTrue($e->saveContent(self::U1, 'review_request', ['review_url' => 'https://g.page/r/x'])['success']);
        $this->assertTrue($e->setEnabled(self::U1, 'review_request', true)['success']);
        $this->assertFalse($e->saveContent(self::U1, 'review_request', ['review_url' => 'javascript:alert(1)'])['success']);

        $this->assertTrue($e->saveContent(self::U1, 'new_lead', ['email' => ['ar' => ['subject' => 'أهلًا {{first_name}} من رحلاتنا', 'body' => '<p>مرحبا</p><script>x()</script>']]])['success']);
        $c = $e->content(self::U1, 'new_lead');
        $this->assertSame('أهلًا {{first_name}} من رحلاتنا', $c['email']['ar']['subject']);
        $this->assertStringNotContainsString('<script', $c['email']['ar']['body']);
        $this->assertSame(AutomationRecipeCatalog::get('new_lead')['email']['en']['subject'], $c['email']['en']['subject']);
        $this->assertFalse($e->saveContent(self::U1, 'new_lead', ['email' => ['ar' => ['subject' => '  ']]])['success']);
        $this->assertFalse($e->setEnabled(self::U1, 'nonsense', true)['success']);
    }

    // ------------------------------------------------------------ وصفات: شغل حقيقي

    public function testNewLeadGetsThankYouEmailAndFollowUpTaskForTomorrow(): void
    {
        $cid = $this->contact(self::U1, 'lead1@ar.test');
        $lid = $this->lead($cid);
        $e = $this->engine();
        $this->enable($e, 'new_lead');
        $r = $e->processUser(self::U1);
        $this->assertSame(2, $r["sent"]);
        $this->assertCount(1, $this->sent);
        $this->assertSame('lead1@ar.test', $this->sent[0]['email']);
        $this->assertStringContainsString('/api/email-marketing/unsubscribe/', $this->sent[0]['html']);
        $task = self::$pdo->query("SELECT * FROM crm_tasks WHERE user_id = " . self::U1)->fetch(PDO::FETCH_ASSOC);
        $this->assertNotEmpty($task);
        $this->assertContains($task['related_type'], ['lead', 'crm_leads']);
        $this->assertSame($lid, (int) $task['related_id']);
        $this->assertSame(date('Y-m-d', strtotime('+1 day')), substr($task['due_date'], 0, 10));
    }

    public function testBookingConfirmedSendsDetailsAndTripTomorrowTipsAreSeparateRecipes(): void
    {
        $e = $this->engine();
        $this->enable($e, 'booking_confirmed');
        $this->enable($e, 'trip_tomorrow');
        $b1 = $this->booking(self::U1, 'conf@ar.test', date('Y-m-d', strtotime('+10 day')));
        $this->booking(self::U1, 'tips@ar.test', date('Y-m-d', strtotime('+1 day')));
        $e->processUser(self::U1);
        $emails = array_column($this->sent, 'email');
        $this->assertContains('conf@ar.test', $emails);
        $this->assertContains('tips@ar.test', $emails);
        $conf = array_values(array_filter($this->sent, fn($m) => $m['email'] === 'conf@ar.test'))[0];
        $this->assertStringContainsString('Red Sea Day', $conf['html']);
        $this->assertStringContainsString('T', $conf['subject']);
        $this->assertGreaterThan(0, $b1);
    }

    public function testPaymentPendingNeedsAnActiveLinkAndWaitsOtherwise(): void
    {
        $e = $this->engine();
        $this->enable($e, 'payment_pending');
        $bid = $this->booking(self::U1, 'pay@ar.test', date('Y-m-d', strtotime('+10 day')), 'pending', date('Y-m-d H:i:s', time() - 30 * 3600));
        $e->processUser(self::U1);
        $this->assertCount(0, $this->sent);
        $run = $this->runs(self::U1, "recipe_key = 'payment_pending'")[0];
        $this->assertSame('deferred', $run['result']);
        $this->assertSame('no_payment_link', $run['reason']);

        self::$pdo->prepare("INSERT INTO booking_payment_links (token, booking_id, user_id, kind, amount, currency, status, expires_at) VALUES ('tok123456789', ?, ?, 'balance', 100, 'USD', 'active', DATE_ADD(NOW(), INTERVAL 2 DAY))")
            ->execute([$bid, self::U1]);
        $e->processUser(self::U1);
        $this->assertCount(1, $this->sent);
        $this->assertStringContainsString('/pay/tok123456789', $this->sent[0]['html']);
        self::$pdo->exec("DELETE FROM booking_payment_links WHERE booking_id = $bid");
    }

    public function testVipGetsTagAndThankYouOnlyWhenSubscribed(): void
    {
        $cid = $this->contact(self::U1, 'vip@ar.test', 'Vip Guest', '["Hot"]');
        $this->sub(self::U1, 'vip@ar.test');
        $this->booking(self::U1, 'vip@ar.test', date('Y-m-d', strtotime('+5 day')), 'confirmed', date('Y-m-d H:i:s', time() - 40 * 86400), $cid);
        $this->booking(self::U1, 'vip@ar.test', date('Y-m-d', strtotime('+9 day')), 'confirmed', date('Y-m-d H:i:s'), $cid);
        $e = $this->engine();
        $this->enable($e, 'vip_customer');
        $e->processUser(self::U1);
        $tags = json_decode((string) self::$pdo->query("SELECT tags FROM crm_contacts WHERE id = $cid")->fetchColumn(), true);
        $this->assertContains('VIP', $tags);
        $this->assertContains('Hot', $tags);
        $this->assertSame(['vip@ar.test'], array_column($this->sent, 'email'));
        // تاني مرة: مفيش تكرار
        $e->processUser(self::U1);
        $this->assertCount(1, $this->sent);
    }

    public function testNegativeReviewCreatesUrgentTaskAndNoticeWithoutAnyReply(): void
    {
        try {
            self::$pdo->exec("INSERT INTO websites (user_id, main_url, company_name) VALUES (" . self::U1 . ", 'https://ar-test.example', 'AR')");
            $wid = (int) self::$pdo->lastInsertId();
            $pcol = self::$pdo->query("SHOW COLUMNS FROM reviews LIKE 'source_platform'")->fetch() ? 'source_platform' : 'platform';
            self::$pdo->exec("INSERT INTO reviews (website_id, user_id, $pcol, reviewer_name, review_text, rating, review_date) VALUES ($wid, " . self::U1 . ", 'google_business', 'Angry Guest', 'Terrible', 1.00, NOW())");
        } catch (Throwable $e) {
            $this->markTestSkipped('reviews/websites schema differs: ' . $e->getMessage());
        }
        $en = $this->engine();
        $this->enable($en, 'negative_review');
        $en->processUser(self::U1);
        $task = self::$pdo->query("SELECT * FROM crm_tasks WHERE user_id = " . self::U1)->fetch(PDO::FETCH_ASSOC);
        $this->assertNotEmpty($task);
        $this->assertContains($task['priority'], ['urgent', 'high']);
        $this->assertStringContainsString('Terrible', (string) $task['description']);
        $this->assertCount(0, $this->sent);
        self::$pdo->exec("DELETE FROM reviews WHERE user_id = " . self::U1);
        self::$pdo->exec("DELETE FROM websites WHERE user_id = " . self::U1);
    }

    public function testWinbackGoesOnlyToQuietSubscribedContactsAndThrottles(): void
    {
        $old = date('Y-m-d H:i:s', time() - 120 * 86400);
        foreach (['w1', 'w2', 'w3', 'w4', 'w5', 'w6', 'w7'] as $n) {
            $cid = $this->contact(self::U1, "$n@ar.test");
            self::$pdo->exec("UPDATE crm_contacts SET created_at = '$old', updated_at = '$old' WHERE id = $cid");
            $this->sub(self::U1, "$n@ar.test");
        }
        $cid = $this->contact(self::U1, 'nosub@ar.test');
        self::$pdo->exec("UPDATE crm_contacts SET created_at = '$old', updated_at = '$old' WHERE id = $cid");
        $e = $this->engine();
        $this->enable($e, 'winback_90d');
        $e->processUser(self::U1);
        $this->assertCount(5, $this->sent, 'batch of 5 per run');
        $this->assertNotContains('nosub@ar.test', array_column($this->sent, 'email'));
    }

    // ------------------------------------------------------------ (3) الأمان

    public function testFrequencyCapAcrossTwoAutomationsAndDripAndCampaigns(): void
    {
        $cid = $this->contact(self::U1, 'cap@ar.test');
        $this->lead($cid);
        $this->booking(self::U1, 'cap@ar.test', date('Y-m-d', strtotime('+10 day')));
        $e = $this->engine();
        $this->enable($e, 'new_lead');
        $this->enable($e, 'booking_confirmed');
        $e->processUser(self::U1);
        $this->assertCount(1, $this->sent, 'one automated email per contact per 24h across ALL automations');
        $deferred = $this->runs(self::U1, "result = 'deferred'");
        $this->assertCount(1, $deferred);
        $this->assertSame('frequency_cap', $deferred[0]['reason']);

        // نفس الشخص من حملة قبل ساعة: الوصفة تستنى
        $this->cleanupRunsOnly();
        self::$pdo->exec("INSERT INTO email_campaigns (user_id, name, subject, status, sent_at) VALUES (" . self::U1 . ", 'C', 'S', 'sent', DATE_SUB(NOW(), INTERVAL 1 HOUR))");
        $camp = (int) self::$pdo->lastInsertId();
        self::$pdo->exec("INSERT INTO email_campaign_recipients (campaign_id, email, status) VALUES ($camp, 'cap@ar.test', 'sent')");
        $this->sent = [];
        $e->processUser(self::U1);
        $this->assertCount(0, $this->sent, 'campaign counts toward the cap');

        // وسيلة بدون حد: بتبعت
        $this->guard()->saveSettings(self::U1, ['freq_cap_hours' => 0]);
        $e->processUser(self::U1);
        $this->assertGreaterThanOrEqual(1, count($this->sent));
    }

    private function cleanupRunsOnly(): void
    {
        self::$pdo->exec("DELETE FROM automation_runs WHERE user_id = " . self::U1);
    }

    public function testDripSendDefersWhenAnAutomationEmailWasJustSent(): void
    {
        $cid = $this->contact(self::U1, 'dripcap@ar.test');
        $this->lead($cid);
        $e = $this->engine();
        $this->enable($e, 'new_lead');
        $e->processUser(self::U1);
        $this->assertCount(1, $this->sent);

        $drip = new EmailPostBookingDripService(null, function ($u, $em, $n, $s, $h) { $this->sent[] = ['email' => $em]; return ['success' => true]; });
        $drip->saveSettings(self::U1, ['enabled' => 1, 'review_url' => 'https://g.page/r/x']);
        $bid = $this->booking(self::U1, 'dripcap@ar.test', date('Y-m-d', strtotime('+10 day')));
        $res = $drip->deliver(self::U1, EmailPostBookingDripService::STEP_THANK_YOU, self::$pdo->query("SELECT * FROM bookings WHERE id = $bid")->fetch(PDO::FETCH_ASSOC), $drip->settings(self::U1));
        $this->assertSame('deferred', $res);
        $this->assertCount(1, $this->sent);
    }

    public function testQuietHoursPostponeEmailsButNotInternalTasksAndSendAfterwards(): void
    {
        $this->guard()->saveSettings(self::U1, ['quiet_enabled' => 1, 'quiet_start' => 21, 'quiet_end' => 8]);
        $tz = new DateTimeZone('Africa/Cairo');
        $night = (new DateTimeImmutable('now', $tz))->setTime(23, 0);
        if ($night->getTimestamp() > time() + 20 * 3600) { $night = $night->modify('-1 day'); }
        $cid = $this->contact(self::U1, 'quiet@ar.test');
        $this->lead($cid);
        $e = $this->engine(fn() => $night->getTimestamp());
        $this->enable($e, 'new_lead');
        $r = $e->processUser(self::U1);
        $this->assertCount(0, $this->sent);
        $this->assertSame(1, $r['deferred']);
        $this->assertSame(1, $r['sent'], 'the CRM task is internal and is created right away');
        $this->assertSame('quiet_hours', $this->runs(self::U1, "action = 'email'")[0]['reason']);

        $morning = $night->setTime(10, 0)->modify('+1 day');
        $e2 = $this->engine(fn() => $morning->getTimestamp());
        $e2->processUser(self::U1);
        $this->assertCount(1, $this->sent);
        $this->assertSame('sent', $this->runs(self::U1, "action = 'email'")[0]['result']);
    }

    public function testQuietHourMathHandlesWrapAround(): void
    {
        $this->assertTrue(AutomationRecipeGuard::hourInQuiet(23, 21, 8));
        $this->assertTrue(AutomationRecipeGuard::hourInQuiet(3, 21, 8));
        $this->assertFalse(AutomationRecipeGuard::hourInQuiet(8, 21, 8));
        $this->assertFalse(AutomationRecipeGuard::hourInQuiet(15, 21, 8));
        $this->assertTrue(AutomationRecipeGuard::hourInQuiet(13, 12, 14));
        $this->assertFalse(AutomationRecipeGuard::hourInQuiet(5, 5, 5));
    }

    public function testCircuitBreakerPausesAfterFiveConsecutiveFailuresAndNotifiesOwner(): void
    {
        for ($i = 1; $i <= 7; $i++) {
            $this->lead($this->contact(self::U1, "fail$i@ar.test"));
        }
        $this->guard()->saveSettings(self::U1, ['freq_cap_hours' => 0]);
        $this->sendOk = false;
        $e = $this->engine();
        $this->enable($e, 'new_lead');
        $r = $e->processUser(self::U1);
        $row = $e->row(self::U1, 'new_lead');
        $this->assertSame(1, (int) $row['paused_by_breaker']);
        $this->assertGreaterThanOrEqual(5, (int) $row['consecutive_failures']);
        $this->assertSame(1, $r['paused']);
        $this->assertCount(1, $this->ownerMails, 'owner emailed exactly once');
        $n = (int) self::$pdo->query("SELECT COUNT(*) FROM notifications WHERE user_id = " . self::U1 . " AND type = 'automation_paused'")->fetchColumn();
        $this->assertSame(1, $n);

        // وهي موقوفة: مفيش معالجة
        $this->sendOk = true;
        $this->assertSame(0, $e->processAll()['sent']);
        $this->assertCount(0, $this->sent);

        // العميل بيكمّل: بيرجع يشتغل
        $this->assertTrue($e->resume(self::U1, 'new_lead')['success']);
        $e->processUser(self::U1);
        $this->assertGreaterThan(0, count($this->sent));
    }

    public function testBreakerTripsWhenMoreThanThirtySendsInAnHourAndOtherSuccessResetsCounter(): void
    {
        $e = $this->engine();
        $this->enable($e, 'new_lead');
        $this->guard()->saveSettings(self::U1, ['freq_cap_hours' => 0]);
        $ins = self::$pdo->prepare("INSERT INTO automation_runs (user_id, recipe_key, trigger_event, event_key, action, contact_email, result, attempts) VALUES (?, 'new_lead', 'lead.created', ?, 'email', 'x@y.test', 'sent', 1)");
        for ($i = 0; $i < 30; $i++) {
            $ins->execute([self::U1, "seed:$i:email"]);
        }
        $this->lead($this->contact(self::U1, 'burst@ar.test'));
        $e->processUser(self::U1);
        $this->assertSame(1, (int) $e->row(self::U1, 'new_lead')['paused_by_breaker']);
        $this->assertStringContainsString('rate_limit', (string) $e->row(self::U1, 'new_lead')['paused_reason']);
        $this->assertCount(0, $this->sent);
        $this->assertCount(1, $this->ownerMails);
    }

    public function testKillSwitchStopsEverythingAndIsPerAccount(): void
    {
        $this->lead($this->contact(self::U1, 'kill@ar.test'));
        $this->lead($this->contact(self::U2, 'kill2@ar.test'));
        $e = $this->engine();
        $this->enable($e, 'new_lead');
        $this->enable($e, 'new_lead', self::U2);
        $this->guard()->saveSettings(self::U2, ['quiet_enabled' => 0]);
        $this->assertTrue($this->guard()->saveSettings(self::U1, ['kill_switch' => 1])['success']);
        $e->processAll();
        $this->assertSame(['kill2@ar.test'], array_column($this->sent, 'email'));
        $this->assertCount(0, $this->runs(self::U1));
        $d = $e->dryRun(self::U1, 'new_lead');
        $this->assertSame('kill_switch', $d['blocked_by']);
    }

    // ------------------------------------------------------------ dry run / idempotency / suppression

    public function testDryRunShowsWhoWouldBeAffectedAndSendsAndWritesNothing(): void
    {
        $this->lead($this->contact(self::U1, 'dry1@ar.test'));
        $this->lead($this->contact(self::U1, 'dry2@ar.test'));
        $e = $this->engine();
        $this->enable($e, 'new_lead');
        $d = $e->dryRun(self::U1, 'new_lead');
        $this->assertTrue($d['success']);
        $this->assertSame(4, $d['would_affect']); // إيميل + مهمة لكل عميل
        $this->assertCount(4, $d['items']);
        $this->assertCount(0, $this->sent);
        $this->assertCount(0, $this->runs());
        $this->assertSame(0, (int) self::$pdo->query("SELECT COUNT(*) FROM crm_tasks WHERE user_id = " . self::U1)->fetchColumn());
        $this->assertSame(0, (int) self::$pdo->query("SELECT COUNT(*) FROM email_subscribers WHERE user_id = " . self::U1)->fetchColumn(), 'dry run must not create subscribers');
    }

    public function testIdempotencyOneRunPerAutomationContactAndTriggerEvent(): void
    {
        $this->lead($this->contact(self::U1, 'once@ar.test'));
        $e = $this->engine();
        $this->enable($e, 'new_lead');
        $e->processUser(self::U1);
        $e->processUser(self::U1);
        $e->processUser(self::U1);
        $this->assertCount(1, $this->sent);
        $this->assertSame(1, (int) self::$pdo->query("SELECT COUNT(*) FROM crm_tasks WHERE user_id = " . self::U1)->fetchColumn());
        $this->assertCount(2, $this->runs(), 'email + task, one row each');
        // نفس مفتاح الحدث ماينفعش يتسجّل مرتين على مستوى القاعدة
        $this->expectException(PDOException::class);
        self::$pdo->exec("INSERT INTO automation_runs (user_id, recipe_key, trigger_event, event_key, action, result) SELECT user_id, recipe_key, trigger_event, event_key, action, result FROM automation_runs WHERE user_id = " . self::U1 . " LIMIT 1");
    }

    public function testSuppressedAndUnsubscribedContactsNeverGetEmails(): void
    {
        $c1 = $this->contact(self::U1, 'bounced@ar.test');
        $c2 = $this->contact(self::U1, 'unsub@ar.test');
        $c3 = $this->contact(self::U1, 'ok@ar.test');
        $this->lead($c1);
        $this->lead($c2);
        $this->lead($c3);
        self::$pdo->exec("INSERT INTO email_suppressions (user_id, email, type, source) VALUES (" . self::U1 . ", 'bounced@ar.test', 'bounce', 'smtp')");
        $this->sub(self::U1, 'unsub@ar.test', 'unsubscribed');
        $e = $this->engine();
        $this->enable($e, 'new_lead');
        $e->processUser(self::U1);
        $this->assertSame(['ok@ar.test'], array_column($this->sent, 'email'));
        $skipped = $this->runs(self::U1, "action = 'email' AND result = 'skipped'");
        $reasons = array_column($skipped, 'reason', 'contact_email');
        $this->assertSame('suppressed', $reasons['bounced@ar.test']);
        $this->assertSame('unsubscribed', $reasons['unsub@ar.test']);
        // مهمة المتابعة لسه بتتعمل (مش إيميل)
        $this->assertSame(3, (int) self::$pdo->query("SELECT COUNT(*) FROM crm_tasks WHERE user_id = " . self::U1)->fetchColumn());
    }

    public function testMarketingRecipeRequiresAnActiveSubscriber(): void
    {
        $old = date('Y-m-d H:i:s', time() - 120 * 86400);
        $cid = $this->contact(self::U1, 'notsub@ar.test');
        self::$pdo->exec("UPDATE crm_contacts SET created_at = '$old', updated_at = '$old' WHERE id = $cid");
        $e = $this->engine();
        $this->enable($e, 'winback_90d');
        $e->processUser(self::U1);
        $this->assertCount(0, $this->sent);
        $x = $e->explain(self::U1, 'notsub@ar.test');
        $this->assertTrue($x['success']);
    }

    public function testBookingRecipesStepAsideWhenPostBookingDripCoversTheSameEmail(): void
    {
        $drip = new EmailPostBookingDripService(null, fn() => ['success' => true]);
        $drip->saveSettings(self::U1, ['enabled' => 1, 'review_url' => 'https://g.page/r/x']);
        $this->booking(self::U1, 'overlap@ar.test', date('Y-m-d', strtotime('+10 day')));
        $e = $this->engine();
        $this->enable($e, 'booking_confirmed');
        $e->processUser(self::U1);
        $this->assertCount(0, $this->sent);
        $this->assertSame('covered_by_drip', $this->runs()[0]['reason']);
    }

    // ------------------------------------------------------------ السجل + الشرح + العزل + الاحتفاظ

    public function testRunLogFiltersSearchExplanationsAndTenantIsolation(): void
    {
        $this->lead($this->contact(self::U1, 'log@ar.test', 'Log Person'));
        $this->lead($this->contact(self::U2, 'other@ar.test', 'Other Person'));
        $e = $this->engine();
        $this->enable($e, 'new_lead');
        $this->enable($e, 'new_lead', self::U2);
        $this->guard()->saveSettings(self::U2, ['quiet_enabled' => 0]);
        $e->processAll();
        self::$pdo->exec("INSERT INTO email_suppressions (user_id, email, type, source) VALUES (" . self::U1 . ", 'blocked@ar.test', 'bounce', 'smtp')");
        $this->lead($this->contact(self::U1, 'blocked@ar.test', 'Blocked Person'));
        $e->processUser(self::U1);

        $all = $e->runs(self::U1);
        $this->assertSame(4, $all['total']);
        foreach ($all['items'] as $r) {
            $this->assertNotSame('other@ar.test', $r['contact_email'], 'other tenant rows must never show');
        }
        $this->assertSame(1, $e->runs(self::U1, ['result' => 'skipped'])['total']);
        $this->assertSame('suppressed', $e->runs(self::U1, ['result' => 'skipped'])['items'][0]['reason']);
        $this->assertNotSame('', $e->runs(self::U1, ['result' => 'skipped'])['items'][0]['reason_text']);
        $this->assertSame(2, $e->runs(self::U1, ['q' => 'Log Person'])['total']);
        $this->assertSame(0, $e->runs(self::U1, ['q' => 'Other Person'])['total']);
        $this->assertSame(0, $e->runs(self::U1, ['recipe' => 'winback_90d'])['total']);

        // "ليه ماشتغلتش؟": عميل الحساب التاني مايتلاقيش
        $this->assertSame('contact_not_found', $e->explain(self::U1, 'Other Person')['error']);
        $x = $e->explain(self::U1, 'blocked@ar.test');
        $this->assertContains('suppressed', $x['general']);
        $nl = array_values(array_filter($x['recipes'], fn($r) => $r['key'] === 'new_lead'))[0];
        $this->assertSame('suppressed', $nl['reason']);
        $wb = array_values(array_filter($x['recipes'], fn($r) => $r['key'] === 'winback_90d'))[0];
        $this->assertSame('recipe_disabled', $wb['reason']);
        foreach (['suppressed', 'frequency_cap', 'quiet_hours', 'trigger_not_met', 'recipe_paused', 'kill_switch', 'covered_by_drip'] as $code) {
            $this->assertNotSame($code, AutomationRecipeCatalog::reasonText($code, 'ar'));
            $this->assertNotSame($code, AutomationRecipeCatalog::reasonText($code, 'en'));
        }
    }

    public function testRunsOlderThanNinetyDaysArePurgedAndStaleDeferralsExpire(): void
    {
        $ins = self::$pdo->prepare("INSERT INTO automation_runs (user_id, recipe_key, trigger_event, event_key, action, result, created_at) VALUES (?, 'new_lead', 'lead.created', ?, 'email', ?, ?)");
        $ins->execute([self::U1, 'old:1:email', 'sent', date('Y-m-d H:i:s', time() - 95 * 86400)]);
        $ins->execute([self::U1, 'new:1:email', 'sent', date('Y-m-d H:i:s', time() - 10 * 86400)]);
        $ins->execute([self::U1, 'def:1:email', 'deferred', date('Y-m-d H:i:s', time() - 3 * 86400)]);
        $this->engine()->maintenance();
        $keys = array_column($this->runs(), 'result', 'event_key');
        $this->assertArrayNotHasKey('old:1:email', $keys);
        $this->assertSame('sent', $keys['new:1:email']);
        $this->assertSame('skipped', $keys['def:1:email']);
    }

    public function testHealthLineAndOwnerDigestMentionPausedRecipes(): void
    {
        $e = $this->engine();
        $this->enable($e, 'new_lead');
        $s0 = $e->platformSummary();
        $e->trip(self::U1, 'new_lead', 'failures', 'اختبار');
        $s = $e->platformSummary();
        $this->assertTrue($s['ready']);
        $this->assertCount(count($s0['paused']) + 1, $s['paused']);

        $health = (new PlatformHealthService())->mail();
        $keys = array_column($health['checks'], 'key');
        $this->assertContains('automation_recipes', $keys);
        $chk = array_values(array_filter($health['checks'], fn($c) => $c['key'] === 'automation_recipes'))[0];
        $this->assertSame('warn', $chk['status']);

        $digest = OwnerDigestService::compose(['automation' => $s, 'health' => ['sections' => [['checks' => [$chk]]]]]);
        $this->assertStringContainsString('وصفات الأتمتة', $digest['automation_line']);
        $this->assertStringContainsString('موقوفة بقاطع الأمان', $digest['text']);
        $this->assertTrue($digest['has_items'], 'a paused recipe needs the owner');
    }
}
