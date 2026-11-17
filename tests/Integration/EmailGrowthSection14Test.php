<?php

/**
 * قسم 14 (التسويق بالبريد): شرائح حيّة، رسائل ما بعد الحجز، قوالب النشرات،
 * إيراد الحملات (آخر كليك 7 أيام)، نسبة ارتداد القوائم.
 * أهم ضمانة: ممنوع الإرسال لأي عنوان مرتد/ملغي/محظور.
 */

use PHPUnit\Framework\TestCase;

final class EmailGrowthSection14Test extends TestCase
{
    private const U1 = 940001;
    private const U2 = 940002;

    private static ?PDO $pdo = null;
    private int $product = 0;
    /** @var array<int,array> */
    private array $sent = [];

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
        foreach (['email_drip_log', 'email_drip_settings', 'email_booking_attribution', 'bookings', 'crm_products'] as $t) {
            if (!self::$pdo->query("SHOW TABLES LIKE '{$t}'")->fetch()) {
                $this->markTestSkipped("الجدول {$t} مش موجود");
            }
        }
        $this->cleanup();
        foreach ([self::U1, self::U2] as $u) {
            self::$pdo->exec("INSERT INTO users (id, email, password, company_name, created_at) VALUES ($u, 'g14-$u@tourfecto.test', 'x', 'Test Travel $u', NOW())
                              ON DUPLICATE KEY UPDATE company_name = VALUES(company_name)");
        }
        self::$pdo->exec("INSERT INTO crm_products (user_id, name, price, currency, is_active) VALUES (" . self::U1 . ", 'Red Sea Day', 100, 'USD', 1)");
        $this->product = (int) self::$pdo->lastInsertId();
        $this->sent = [];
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
        self::$pdo->exec("DELETE FROM email_drip_log WHERE user_id IN ($in)");
        self::$pdo->exec("DELETE FROM email_drip_settings WHERE user_id IN ($in)");
        self::$pdo->exec("DELETE FROM email_booking_attribution WHERE user_id IN ($in)");
        self::$pdo->exec("DELETE FROM email_campaign_recipients WHERE campaign_id IN (SELECT id FROM email_campaigns WHERE user_id IN ($in))");
        self::$pdo->exec("DELETE FROM email_campaigns WHERE user_id IN ($in)");
        self::$pdo->exec("DELETE FROM email_list_subscriber WHERE list_id IN (SELECT id FROM email_lists WHERE user_id IN ($in))");
        self::$pdo->exec("DELETE FROM email_lists WHERE user_id IN ($in)");
        self::$pdo->exec("DELETE FROM email_subscriber_tag WHERE subscriber_id IN (SELECT id FROM email_subscribers WHERE user_id IN ($in))");
        self::$pdo->exec("DELETE FROM email_tags WHERE user_id IN ($in)");
        self::$pdo->exec("DELETE FROM email_suppressions WHERE user_id IN ($in)");
        self::$pdo->exec("DELETE FROM email_subscribers WHERE user_id IN ($in)");
        self::$pdo->exec("DELETE FROM bookings WHERE user_id IN ($in)");
        self::$pdo->exec("DELETE FROM crm_products WHERE user_id IN ($in)");
    }

    // ------------------------------------------------------------ helpers

    private function sub(int $uid, string $email, string $status = 'subscribed', ?string $attrs = null, ?string $lang = null): int
    {
        $st = self::$pdo->prepare("INSERT INTO email_subscribers (user_id, email, name, status, unsubscribe_token, source, attributes, language)
                                   VALUES (?, ?, 'Sara Ahmed', ?, ?, 'manual', ?, ?)");
        $st->execute([$uid, $email, $status, bin2hex(random_bytes(16)), $attrs, $lang]);
        return (int) self::$pdo->lastInsertId();
    }

    private function booking(int $uid, string $email, string $start, string $status = 'confirmed', float $total = 100, ?string $createdAt = null, ?string $end = null): int
    {
        $ref = 'T' . strtoupper(bin2hex(random_bytes(5)));
        $hasEnd = (bool) self::$pdo->query("SHOW COLUMNS FROM bookings LIKE 'end_date'")->fetch();
        $cols = 'booking_reference, user_id, product_id, customer_name, customer_email, start_date, total_amount, currency, status' . ($hasEnd ? ', end_date' : '') . ', created_at';
        $ph = '?,?,?,?,?,?,?,?,?' . ($hasEnd ? ',?' : '') . ',?';
        $args = [$ref, $uid, $this->product, 'Sara Ahmed', $email, $start, $total, 'USD', $status];
        if ($hasEnd) {
            $args[] = $end;
        }
        $args[] = $createdAt ?? date('Y-m-d H:i:s');
        self::$pdo->prepare("INSERT INTO bookings ($cols) VALUES ($ph)")->execute($args);
        return (int) self::$pdo->lastInsertId();
    }

    private function drip(?callable $sender = null): EmailPostBookingDripService
    {
        $sender = $sender ?? function ($uid, $email, $name, $subject, $html) {
            $this->sent[] = compact('uid', 'email', 'subject', 'html');
            return ['success' => true];
        };
        return new EmailPostBookingDripService(null, $sender);
    }

    private function enableDrip(array $extra = []): void
    {
        $r = (new EmailPostBookingDripService())->saveSettings(self::U1, $extra + [
            'enabled' => 1, 'review_url' => 'https://g.page/r/test', 'next_trip_url' => 'https://example.test/trips',
        ]);
        $this->assertTrue($r['success'], (string) ($r['error'] ?? ''));
    }

    private function day(int $offset): string
    {
        return date('Y-m-d', strtotime("$offset days"));
    }

    // ------------------------------------------------------------ (1) segments

    public function testLiveSegmentPreviewByBookingTagCountrySpendAndEngagement(): void
    {
        $c = new ContactManagementService();
        $a = $this->sub(self::U1, 'a@seg.test', 'subscribed', '{"country":"Egypt"}', 'ar');
        $b = $this->sub(self::U1, 'b@seg.test', 'subscribed', '{"country":"Germany"}', 'en');
        $this->sub(self::U1, 'gone@seg.test', 'unsubscribed', '{"country":"Egypt"}');
        $this->sub(self::U1, 'supp@seg.test', 'subscribed', '{"country":"Egypt"}');
        self::$pdo->exec("INSERT INTO email_suppressions (user_id, email, type, source) VALUES (" . self::U1 . ", 'supp@seg.test', 'bounce', 'smtp')");
        $this->sub(self::U2, 'other@seg.test', 'subscribed', '{"country":"Egypt"}'); // حساب تاني
        $this->booking(self::U1, 'a@seg.test', $this->day(-10), 'confirmed', 300);
        $this->booking(self::U1, 'b@seg.test', $this->day(-200), 'completed', 50);
        $this->booking(self::U2, 'a@seg.test', $this->day(-1), 'confirmed', 9999); // حجز حساب تاني ما يتحسبش

        $r = $c->previewConditions(self::U1, [['field' => 'country', 'operator' => 'is', 'value' => 'Egypt']]);
        $this->assertTrue($r['success']);
        $emails = array_column($r['sample'], 'email');
        $this->assertSame(1, $r['count'], 'unsubscribed + suppressed + other tenant are excluded');
        $this->assertSame(['a@seg.test'], $emails);

        $spend = $c->previewConditions(self::U1, [['field' => 'total_spend', 'operator' => 'greater_than', 'value' => 200]]);
        $this->assertSame(['a@seg.test'], array_column($spend['sample'], 'email'));

        $recent = $c->previewConditions(self::U1, [['field' => 'last_booking_date', 'operator' => 'within_days', 'value' => 30]]);
        $this->assertSame(['a@seg.test'], array_column($recent['sample'], 'email'));
        $old = $c->previewConditions(self::U1, [['field' => 'last_booking_date', 'operator' => 'older_than_days', 'value' => 90]]);
        $this->assertSame(['b@seg.test'], array_column($old['sample'], 'email'));

        $lang = $c->previewConditions(self::U1, [['field' => 'language', 'operator' => 'is', 'value' => 'en']]);
        $this->assertSame(['b@seg.test'], array_column($lang['sample'], 'email'));

        self::$pdo->exec("INSERT INTO email_tags (user_id, name) VALUES (" . self::U1 . ", 'vip')");
        $tag = (int) self::$pdo->lastInsertId();
        self::$pdo->exec("INSERT INTO email_subscriber_tag (subscriber_id, tag_id) VALUES ($b, $tag)");
        $t = $c->previewConditions(self::U1, [['field' => 'tag', 'operator' => 'is', 'value' => 'vip']]);
        $this->assertSame(['b@seg.test'], array_column($t['sample'], 'email'));

        // فتح/كليك آخر N يوم
        self::$pdo->exec("INSERT INTO email_campaigns (user_id, name, subject, status) VALUES (" . self::U1 . ", 'C', 'S', 'sent')");
        $camp = (int) self::$pdo->lastInsertId();
        self::$pdo->exec("INSERT INTO email_campaign_recipients (campaign_id, subscriber_id, email, status, opened_at) VALUES ($camp, $a, 'a@seg.test', 'opened', '" . date('Y-m-d H:i:s', time() - 2 * 86400) . "')");
        $o = $c->previewConditions(self::U1, [['field' => 'opened_last_days', 'operator' => 'is', 'value' => 7]]);
        $this->assertSame(['a@seg.test'], array_column($o['sample'], 'email'));
        $cl = $c->previewConditions(self::U1, [['field' => 'clicked_last_days', 'operator' => 'is', 'value' => 7]]);
        $this->assertSame(0, $cl['count']);

        // match any (OR)
        $any = $c->previewConditions(self::U1, [
            ['field' => 'country', 'operator' => 'is', 'value' => 'Germany'],
            ['field' => 'total_spend', 'operator' => 'greater_than', 'value' => 200],
        ], false);
        $this->assertSame(2, $any['count']);

        $this->assertFalse($c->previewConditions(self::U1, [])['success']);
        $this->assertFalse($c->previewConditions(self::U1, [['field' => 'nonsense', 'operator' => 'is', 'value' => 'x']])['success']);
    }

    // ------------------------------------------------------------ (2) drip

    public function testDripIsOffByDefaultAndSendsNothing(): void
    {
        $this->sub(self::U1, 'off@drip.test');
        $this->booking(self::U1, 'off@drip.test', $this->day(5));
        $r = $this->drip()->processDue();
        $this->assertSame(0, $r['sent']);
        $this->assertSame([], $this->sent);
    }

    public function testThankYouIsSentExactlyOncePerBookingEvenIfCronRunsTwice(): void
    {
        $this->enableDrip();
        $this->sub(self::U1, 'once@drip.test');
        $bid = $this->booking(self::U1, 'once@drip.test', $this->day(10));
        $svc = $this->drip();
        $svc->processDue();
        $svc->processDue();
        $this->drip()->processDue();
        $subjects = array_column($this->sent, 'subject');
        $this->assertCount(1, $this->sent, 'one email per booking per step');
        $this->assertStringContainsString('Test Travel', $subjects[0]);
        $this->assertStringContainsString('/api/email-marketing/unsubscribe/', $this->sent[0]['html']);
        $this->assertStringNotContainsString('/track/open/', $this->sent[0]['html'], 'no tracking pixel');
        $this->assertStringContainsString('dir="rtl"', $this->sent[0]['html']);
        $log = self::$pdo->query("SELECT status, step_key FROM email_drip_log WHERE booking_id = $bid")->fetchAll(PDO::FETCH_ASSOC);
        $this->assertSame([['status' => 'sent', 'step_key' => 'thank_you']], $log);
    }

    public function testEnglishSubscribersGetEnglishTemplate(): void
    {
        $this->enableDrip();
        $this->sub(self::U1, 'en@drip.test', 'subscribed', null, 'en');
        $this->booking(self::U1, 'en@drip.test', $this->day(10));
        $this->drip()->processDue();
        $this->assertStringContainsString('Thank you', $this->sent[0]['subject']);
        $this->assertStringContainsString('dir="ltr"', $this->sent[0]['html']);
    }

    public function testStepsFireOnTheirOwnDatesAndReviewNeedsUrl(): void
    {
        $this->enableDrip();
        $this->sub(self::U1, 'steps@drip.test');
        $this->booking(self::U1, 'steps@drip.test', $this->day(1), 'confirmed', 100, date('Y-m-d H:i:s', time() - 20 * 86400), $this->day(1)); // بكرة: pre_trip
        $this->sub(self::U1, 'steps3@drip.test');
        $this->booking(self::U1, 'steps3@drip.test', $this->day(-2), 'completed', 100, date('Y-m-d H:i:s', time() - 40 * 86400), $this->day(-1)); // امبارح: review
        $this->sub(self::U1, 'steps2@drip.test');
        $this->booking(self::U1, 'steps2@drip.test', $this->day(-31), 'completed', 100, date('Y-m-d H:i:s', time() - 60 * 86400), $this->day(-31)); // 31 يوم: next_trip
        $r = $this->drip()->processDue();
        $this->assertSame(3, $r['sent']);
        $steps = self::$pdo->query("SELECT step_key FROM email_drip_log WHERE user_id = " . self::U1 . " ORDER BY step_key")->fetchAll(PDO::FETCH_COLUMN);
        $this->assertSame(['next_trip', 'pre_trip', 'review_request'], $steps);

        // من غير رابط تقييم: خطوة التقييم ما بتتبعتش ولا بتتحرق
        $this->cleanup();
        $this->setUp();
        $this->enableDrip(['review_url' => '']);
        $this->sub(self::U1, 'norev@drip.test');
        $bid = $this->booking(self::U1, 'norev@drip.test', $this->day(-2), 'completed', 100, date('Y-m-d H:i:s', time() - 40 * 86400), $this->day(-1));
        $this->drip()->processDue();
        $this->assertSame([], $this->sent);
        $this->assertSame(0, (int) self::$pdo->query("SELECT COUNT(*) FROM email_drip_log WHERE booking_id = $bid")->fetchColumn());
    }

    public function testNeverEmailsUnsubscribedBouncedSuppressedOrCancelled(): void
    {
        $this->enableDrip();
        $this->sub(self::U1, 'unsub@drip.test', 'unsubscribed');
        $this->sub(self::U1, 'bounced@drip.test', 'bounced');
        $this->sub(self::U1, 'supp@drip.test'); // subscribed بس في suppression
        self::$pdo->exec("INSERT INTO email_suppressions (user_id, email, type, source) VALUES (" . self::U1 . ", 'supp@drip.test', 'manual', 'manual')");
        $this->sub(self::U1, 'cancel@drip.test');
        $this->sub(self::U1, 'glob@drip.test');
        self::$pdo->exec("INSERT INTO email_global_suppressions (kind, value, created_at) VALUES ('email', 'glob@drip.test', NOW()) ON DUPLICATE KEY UPDATE value = value");
        foreach (['unsub', 'bounced', 'supp', 'glob'] as $who) {
            $this->booking(self::U1, "$who@drip.test", $this->day(10));
        }
        $this->booking(self::U1, 'cancel@drip.test', $this->day(10), 'cancelled');
        $r = $this->drip()->processDue();
        self::$pdo->exec("DELETE FROM email_global_suppressions WHERE value = 'glob@drip.test'");
        $this->assertSame([], $this->sent, 'no email to suppressed/unsubscribed/bounced/cancelled');
        $this->assertSame(0, $r['sent']);
    }

    public function testBookingCancelledAfterBeingPickedIsSkippedAtSendTime(): void
    {
        $this->enableDrip();
        $this->sub(self::U1, 'late@drip.test');
        $bid = $this->booking(self::U1, 'late@drip.test', $this->day(5));
        $svc = $this->drip();
        $row = self::$pdo->query("SELECT b.*, 'x' AS product_name FROM bookings b WHERE id = $bid")->fetch(PDO::FETCH_ASSOC);
        self::$pdo->exec("UPDATE bookings SET status = 'cancelled' WHERE id = $bid");
        $this->assertSame('skipped', $svc->deliver(self::U1, 'thank_you', $row, $svc->settings(self::U1)));
        $this->assertSame([], $this->sent);
    }

    public function testNextTripOfferNeedsExistingSubscriberAndSkipsWhenTripPlanned(): void
    {
        $this->enableDrip();
        $old = date('Y-m-d H:i:s', time() - 60 * 86400);
        $this->booking(self::U1, 'nosub@drip.test', $this->day(-31), 'completed', 100, $old, $this->day(-31)); // مش مشترك
        $this->sub(self::U1, 'planned@drip.test');
        $this->booking(self::U1, 'planned@drip.test', $this->day(-31), 'completed', 100, $old, $this->day(-31));
        $this->booking(self::U1, 'planned@drip.test', $this->day(20), 'confirmed', 100, $old); // رحلة جاية
        $r = $this->drip()->processDue();
        $this->assertSame([], array_filter($this->sent, fn($m) => in_array($m['email'], ['nosub@drip.test'], true)));
        $this->assertSame(0, count(array_filter($this->sent, fn($m) => strpos($m['subject'], 'ready for your next trip') !== false || strpos($m['subject'], 'جاهز لرحلتك الجاية') !== false)));
    }

    public function testHardBounceDuringDripSuppressesAddressAndIsNotRetried(): void
    {
        $this->enableDrip();
        $this->sub(self::U1, 'dead@drip.test');
        $bid = $this->booking(self::U1, 'dead@drip.test', $this->day(10));
        $calls = 0;
        $svc = $this->drip(function () use (&$calls) {
            $calls++;
            return ['success' => false, 'error' => '550 5.1.1 The email account that you tried to reach does not exist'];
        });
        $svc->processDue();
        $svc->processDue();
        $this->assertSame(1, $calls, 'a hard bounce is never retried');
        $this->assertSame(1, (int) self::$pdo->query("SELECT COUNT(*) FROM email_suppressions WHERE user_id = " . self::U1 . " AND email = 'dead@drip.test'")->fetchColumn());
        $this->assertSame('bounced', self::$pdo->query("SELECT status FROM email_subscribers WHERE user_id = " . self::U1 . " AND email = 'dead@drip.test'")->fetchColumn());
        // وبعد كده أي خطوة تانية لنفس العنوان بتتخطى
        $this->drip()->processDue();
        $this->assertSame([], $this->sent);
    }

    public function testTemporaryFailureRetriesUpToThreeTimes(): void
    {
        $this->enableDrip();
        $this->sub(self::U1, 'temp@drip.test');
        $this->booking(self::U1, 'temp@drip.test', $this->day(10));
        $calls = 0;
        $svc = $this->drip(function () use (&$calls) {
            $calls++;
            return ['success' => false, 'error' => '421 4.7.0 try again later'];
        });
        for ($i = 0; $i < 6; $i++) {
            $svc->processDue();
        }
        $this->assertSame(EmailPostBookingDripService::MAX_ATTEMPTS, $calls);
    }

    public function testDripSettingsValidationAndSanitizing(): void
    {
        $svc = new EmailPostBookingDripService();
        $bad = $svc->saveSettings(self::U1, ['review_url' => 'javascript:alert(1)']);
        $this->assertFalse($bad['success']);
        $ok = $svc->saveSettings(self::U1, ['enabled' => 1, 'steps' => ['thank_you' => ['ar' => [
            'subject' => 'شكرًا <script>x</script>{{first_name}}',
            'body' => '<p onclick="x()">أهلًا</p><script>alert(1)</script><a href="javascript:alert(1)">x</a><a href="https://ok.test">y</a>',
        ]]]]);
        $this->assertTrue($ok['success']);
        $body = $ok['settings']['steps']['thank_you']['ar']['body'];
        $this->assertStringNotContainsString('<script', $body);
        $this->assertStringNotContainsString('onclick', $body);
        $this->assertStringNotContainsString('javascript:', $body);
        $this->assertStringContainsString('https://ok.test', $body);
        $this->assertSame(1, $ok['settings']['enabled']);
        // مالك تاني ما يشوفش الإعدادات
        $this->assertSame(0, $svc->settings(self::U2)['enabled']);
    }

    // ------------------------------------------------------------ (3) templates

    public function testEightNewsletterTemplatesAreResponsiveRtlAndTrackerFree(): void
    {
        $ed = new EmailTemplateEditorService();
        $catalog = $ed->catalog();
        $nl = array_filter($catalog, fn($t, $k) => strpos($k, 'nl_') === 0, ARRAY_FILTER_USE_BOTH);
        $this->assertCount(8, $nl);
        $renderer = new EmailRenderer();
        foreach ($nl as $key => $tpl) {
            $html = $ed->blocksToHtml($tpl['blocks']);
            $this->assertStringContainsString('dir="rtl"', $html, $key);
            $this->assertStringContainsString('max-width:600px', $html, $key);
            $this->assertStringContainsString('name="viewport"', $html, $key);
            $this->assertStringNotContainsString('<img', $html, "$key has no remote image/pixel");
            $this->assertStringNotContainsString('<style', $html, "$key uses inline CSS only");
            $final = $renderer->finalize($html, ['name' => 'Sara Ahmed', 'email' => 's@x.test'], 'o', 'c', 'https://app.test', 'https://app.test/api/email-marketing/unsubscribe/tok');
            $this->assertStringContainsString('/api/email-marketing/unsubscribe/tok', $final, $key);
            $this->assertArrayHasKey($tpl['category'], $ed->categories());
        }
    }

    // ------------------------------------------------------------ (4) revenue

    public function testRevenueIsLastClickWithinSevenDaysAndTenantScoped(): void
    {
        $s = $this->sub(self::U1, 'rev@x.test');
        self::$pdo->exec("INSERT INTO email_campaigns (user_id, name, subject, status) VALUES (" . self::U1 . ", 'Summer', 'S', 'sent')");
        $camp = (int) self::$pdo->lastInsertId();
        $clicked = date('Y-m-d H:i:s', time() - 3 * 86400);
        $mk = function (string $token, string $clickedAt, string $bookedAt, float $amount, bool $credited = true, bool $reversed = false) use ($camp, $s) {
            $tok = str_pad($token, 32, '0');
            self::$pdo->prepare("INSERT INTO email_campaign_recipients (campaign_id, subscriber_id, email, status, click_token, clicked_at) VALUES (?, ?, ?, 'clicked', ?, ?)")
                ->execute([$camp, $s, $token . '@x.test', $tok, $clickedAt]);
            $bid = $this->booking(self::U1, $token . '@x.test', $this->day(20), 'confirmed', $amount, $bookedAt);
            self::$pdo->prepare("INSERT INTO email_booking_attribution (booking_id, user_id, campaign_id, subscriber_id, click_token, amount, currency, credited_at, reversed_at)
                                 VALUES (?, ?, ?, ?, ?, ?, 'USD', ?, ?)")
                ->execute([$bid, self::U1, $camp, $s, $tok, $amount, $credited ? date('Y-m-d H:i:s') : null, $reversed ? date('Y-m-d H:i:s') : null]);
        };
        $mk('in1', $clicked, date('Y-m-d H:i:s', time() - 2 * 86400), 100);               // بعد الكليك بيوم: يتحسب
        $mk('late', date('Y-m-d H:i:s', time() - 20 * 86400), date('Y-m-d H:i:s'), 500);   // بعد 20 يوم: لا
        $mk('canc', $clicked, date('Y-m-d H:i:s'), 700, true, true);                       // اتلغى: لا
        $mk('pend', $clicked, date('Y-m-d H:i:s'), 900, false);                            // لسه مش مؤكد: لا

        $svc = new EmailCampaignRevenueService();
        $rows = $svc->perCampaign(self::U1);
        $this->assertCount(1, $rows);
        $this->assertSame(1, $rows[0]['bookings']);
        $this->assertEquals(100.0, $rows[0]['revenue']);
        $this->assertSame('estimated, last click', $svc->summary(self::U1)['label']['en']);
        $this->assertSame([], $svc->perCampaign(self::U2), 'other tenant sees nothing');
        $this->assertSame(1, $svc->forCampaign(self::U1, $camp)['bookings']);
        $this->assertSame(0, $svc->forCampaign(self::U2, $camp)['bookings']);
    }

    public function testAttributionWindowIsCappedAtSevenDays(): void
    {
        $this->assertSame(7, EmailPlatformBridge::ATTRIBUTION_MAX_DAYS);
        $r = (new EmailPlatformBridge())->saveSettings(self::U1, ['attribution_window_days' => 60]);
        if ($r['success']) {
            $this->assertSame(7, $r['settings']['attribution_window_days']);
            self::$pdo->exec("DELETE FROM email_platform_settings WHERE user_id = " . self::U1);
        }
        $this->assertSame(7, (new EmailPlatformBridge())->settings(self::U2)['attribution_window_days']);
    }

    // ------------------------------------------------------------ (5) hygiene

    public function testListBounceRateSeverityAndHealthCheck(): void
    {
        self::$pdo->exec("INSERT INTO email_lists (user_id, name) VALUES (" . self::U1 . ", 'Dirty list')");
        $list = (int) self::$pdo->lastInsertId();
        for ($i = 0; $i < 25; $i++) {
            $id = $this->sub(self::U1, "l$i@list.test", $i < 3 ? 'bounced' : 'subscribed');
            self::$pdo->exec("INSERT INTO email_list_subscriber (list_id, subscriber_id) VALUES ($list, $id)");
        }
        $rates = (new EmailListBounceService())->rates(self::U1);
        $this->assertCount(1, $rates);
        $this->assertSame(3, $rates[0]['bounced']);
        $this->assertSame('fail', $rates[0]['severity']); // 12%
        $this->assertSame([], (new EmailListBounceService())->rates(self::U2));
        $this->assertSame('ok', EmailListBounceService::severity(0.5, 10), 'tiny lists are ignored');
        $this->assertSame('warn', EmailListBounceService::severity(0.03, 100));

        $mail = (new PlatformHealthService())->mail();
        $ids = array_column($mail['checks'], 'key');
        $found = null;
        foreach ($mail['checks'] as $chk) {
            if (($chk['key'] ?? '') === 'email_list_bounce') {
                $found = $chk;
            }
        }
        $this->assertNotNull($found, 'PlatformHealthService::mail has the per-list bounce check: ' . implode(',', $ids));
        $this->assertSame('fail', $found['status']);
    }

    public function testSweepSuppressesCampaignBouncesStillMarkedSubscribed(): void
    {
        $s = $this->sub(self::U1, 'sweep@x.test');
        self::$pdo->exec("INSERT INTO email_campaigns (user_id, name, subject, status) VALUES (" . self::U1 . ", 'Sw', 'S', 'sent')");
        $camp = (int) self::$pdo->lastInsertId();
        self::$pdo->exec("INSERT INTO email_campaign_recipients (campaign_id, subscriber_id, email, status) VALUES ($camp, $s, 'sweep@x.test', 'bounced')");
        $svc = new EmailListBounceService();
        $this->assertSame(1, $svc->sweep(self::U1));
        $this->assertSame('bounced', self::$pdo->query("SELECT status FROM email_subscribers WHERE id = $s")->fetchColumn());
        $this->assertSame(0, $svc->sweep(self::U1), 'idempotent');
    }

    // ------------------------------------------------------------ wiring

    public function testRoutesCronAndCsrfWiring(): void
    {
        $root = dirname(__DIR__, 2);
        $schedule = require $root . '/cron/schedule.php';
        $this->assertSame('process_booking_drip.php', $schedule['email_booking_drip']['file']);
        $this->assertFileExists($root . '/cron/' . $schedule['email_booking_drip']['file']);

        $api = file_get_contents($root . '/app/routes/api.php');
        foreach (['audiencePreview', 'dripSettings', 'saveDripSettings', 'dripPreview', 'campaignRevenue', 'listHealth'] as $m) {
            $this->assertStringContainsString("'$m'", $api);
            $this->assertTrue(method_exists('EmailMarketingController', $m), $m);
        }
        $ctrl = file_get_contents($root . '/app/Controllers/EmailMarketingController.php');
        foreach (['audiencePreview', 'saveDripSettings'] as $m) {
            $this->assertMatchesRegularExpression('/function ' . $m . '\(.*?verifyCsrf\(\)/s', $ctrl, "$m checks CSRF");
        }
    }
}
